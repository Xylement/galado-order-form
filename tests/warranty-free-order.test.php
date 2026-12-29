<?php
/**
 * Free warranty replacements (v1.14.0): the RM 0 order itself, on a stub WooCommerce.
 * Run: php tests/warranty-free-order.test.php  (exits 1 on any failure)
 */
define('ABSPATH', __DIR__);
$GLOBALS['orders'] = []; $GLOBALS['row'] = null; $GLOBALS['log'] = [];
function get_userdata($id) { return (object) ['user_email' => 'aina@example.test', 'first_name' => 'Aina', 'last_name' => 'B']; }
function get_option($k, $d = false) { return $k === 'gwarr_shipping_product_id' ? 404846 : $d; }
function get_current_user_id() { return 1; }
function current_time($f) { return '2026-12-29 11:00:00'; }
function is_wp_error($x) { return false; }
function wc_get_product($id) { return new class { public function get_status() { return 'private'; } }; }
function wc_create_order($a) { $o = new Order(500 + count($GLOBALS['orders']) + 1); $GLOBALS['orders'][$o->id] = $o; return $o; }
function wc_get_order($id) { return $GLOBALS['orders'][$id] ?? null; }
class WC_Product_Simple {}
class WC_Order_Item_Product {
    public $d = []; public $meta = [];
    public function __call($n, $a) { if (strpos($n, 'set_') === 0) $this->d[substr($n, 4)] = $a[0]; }
    public function add_meta_data($k, $v, $u) { $this->meta[$k] = $v; }
}
class Order {
    public $id; public $d = ['status' => 'pending', 'total' => 0]; public $items = []; public $boom = false;
    public function __construct($id) { $this->id = $id; }
    public function get_id() { return $this->id; }
    public function get_created_via() { return $this->d["created_via"] ?? ""; }
    public function add_item($i) { $this->items[] = $i; }
    public function add_order_note($n) { $GLOBALS['log'][] = $n; }
    public function save() {}
    public function is_paid() { return $this->d['status'] === 'processing'; }
    public function get_meta($k) { return ''; }
    public function update_meta_data($k, $v) {}
    public function get_items($t = '') { return []; }
    public function update_status($s, $n = '') { $this->d['status'] = $s; if ($s === 'processing') $GLOBALS['log'][] = 'linked before processing: ' . ($GLOBALS['row']->shipping_order_id === $this->id ? 'yes' : 'no'); }
    public function __call($n, $a) { if (strpos($n, 'set_') === 0) $this->d[substr($n, 4)] = $a[0]; elseif (strpos($n, 'get_') === 0) return $this->d[substr($n, 4)] ?? ''; }
}
class GWARR_Lock { public static function run($n, $f) { return $f(); } }
class GWARR_DB { public static function mark_claimed($id) {} }
class WPDB2 {
    public $prefix = 'wp_'; public $last_error = '';
    public function prepare($q, ...$a) { return $q; }
    public function get_row($q) { return $GLOBALS['row'] ? clone $GLOBALS['row'] : null; }
    public function update($t, $set, $w, $f = null, $wf = null) { foreach ($set as $k => $v) $GLOBALS['row']->$k = $v; return 1; }
}
$GLOBALS['wpdb'] = new WPDB2();
require __DIR__ . '/../galado-warranty/includes/class-warranty-claims.php';

$failed = 0;
function check($label, $cond) { global $failed; echo ($cond ? '  ok   ' : '  FAIL ') . $label . "\n"; if (!$cond) $failed++; }
function fresh($label = 'Naked — Black iPhone Air') {
    $GLOBALS['orders'] = []; $GLOBALS['log'] = [];
    $GLOBALS['row'] = (object) ['id' => 9, 'status' => 'submitted', 'user_id' => 7, 'warranty_id' => 1, 'item_label' => $label, 'shipping_fee' => null, 'shipping_order_id' => null,
        'delivery_name' => 'Aina Binti', 'delivery_phone' => '0120000000', 'delivery_address_1' => '1 Jalan Test', 'delivery_address_2' => '', 'delivery_city' => 'Ipoh', 'delivery_state' => 'PRK', 'delivery_postcode' => '30000'];
}

fresh();
GWARR_Claims::approve(9, '', 0, ['stock_sku' => 'NAKEDAIR']);
$o = reset($GLOBALS['orders']);
check('no fee: one RM 0 order, Processing and paid', count($GLOBALS['orders']) === 1 && $o->d['status'] === 'processing' && $o->d['total'] === 0.0 && $o->d['date_paid'] > 0);
check('to the claim\'s address, state as its code, made by us', $o->d['shipping_state'] === 'PRK' && $o->d['shipping_country'] === 'MY' && $o->d['billing_phone'] === '0120000000' && $o->d['created_via'] === 'galado-warranty');
check('the line says what to pack and carries the stock item', $o->items[0]->d['name'] === 'Replacement shipping: Naked — Black iPhone Air' && $o->items[0]->meta === ['_gwarr_stock_sku' => 'NAKEDAIR']);
check('the claim holds the order before it turns Processing', in_array('linked before processing: yes', $GLOBALS['log'], true) && $GLOBALS['row']->shipping_fee === 0);
check('the customer gets no RM 0 receipt', GWARR_Claims::free_order_customer_recipient('a@b.c', $o) === '');
GWARR_Claims::approve(9, '', 0);
check('approving again makes no second order', count($GLOBALS['orders']) === 1);
fresh();
GWARR_Claims::approve(9, '', 0, ['no_parcel' => true]);
check('no parcel: no order', !$GLOBALS['orders'] && $GLOBALS['row']->status === 'approved');
fresh();
GWARR_Claims::approve(9, '', 8, ['stock_sku' => 'NAKEDAIR']);
$o = reset($GLOBALS['orders']);
check('a fee still waits for payment, with the stock item on it', $o->d['status'] === 'pending' && $o->d['total'] === 8.0 && $o->items[0]->meta['_gwarr_stock_sku'] === 'NAKEDAIR' && empty($o->d['date_paid']));
check('and its customer emails are untouched', GWARR_Claims::free_order_customer_recipient('a@b.c', $o) === 'a@b.c');

// Woo's own trigger comes right after ours, on the same status change.
function WC() { return new class { public $session = 1; public $customer = 1; public $cart = 1; public function mailer() { return new class { public function get_emails() { return ['WC_Email_New_Order' => new class {
    public function trigger($id, $o) { $to = GWARR_Claims::new_order_recipient('shop@example.test', $o); if ($to !== '') $GLOBALS['sent'][] = $to; }
}]; } }; } }; }
class GWARR_Email { public static function claim_notify_email() { return 'claims@example.test'; } }
$GLOBALS['sent'] = [];
fresh();
GWARR_Claims::approve(9, '', 0);
$o = reset($GLOBALS['orders']); $o->id = 901; $GLOBALS['orders'] = [901 => $o];
GWARR_Claims::send_paid_notification(901);
WC()->mailer()->get_emails()['WC_Email_New_Order']->trigger(901, $o);
check('the store gets one New Order email, to both inboxes', $GLOBALS['sent'] === ['shop@example.test,claims@example.test']);

foreach ([
    'Rose Reverie Phone Charm — N/A' => 'Rose Reverie Phone Charm',
    'Naked — Black iPhone Air' => 'Naked — Black iPhone Air',
    'Glaze Clear - iPhone 17' => 'Glaze Clear — iPhone 17',
    'Inkyings - Always Hungry Club - iPhone 18 Pro, White (MagSafe)' => 'Inkyings - Always Hungry Club — iPhone 18 Pro, White (MagSafe)',
    'Inkyings - Always Hungry Club' => 'Inkyings - Always Hungry Club',
    'Galaxy Guard - iPhone Duo (Add text: Yes, Type your text: A - iPhone)' => 'Galaxy Guard — iPhone Duo (Add text: Yes, Type your text: A - iPhone)',
    'Clip-On Charm (360 Pink Clover)' => 'Clip-On Charm (360 Pink Clover)',
    '' => '',
] as $in => $want) {
    check("label '{$in}'", GWARR_Claims::order_line_label($in) === $want);
}
echo $failed ? "\n{$failed} FAILED\n" : "\nall passed\n";
exit($failed ? 1 : 0);
