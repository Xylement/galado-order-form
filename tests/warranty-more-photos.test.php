<?php
/**
 * galado-warranty: "Ask for another photo" (v1.15.0).
 * Run: php tests/warranty-more-photos.test.php  (exits 1 on any failure)
 * With an output folder, also writes the email and the page: php ... <folder>
 */
define('ABSPATH', __DIR__);
define('GWARR_CLAIM_PHOTO_BYTES', 5242880);
$GLOBALS['options'] = []; $GLOBALS['mail'] = []; $GLOBALS['mail_ok'] = true; $GLOBALS['deleted'] = []; $GLOBALS['clock'] = '2027-01-02 22:00:00';
function add_action() {}
function get_option($k, $d = false) { return $GLOBALS['options'][$k] ?? $d; }
function update_option($k, $v, $a = null) { $GLOBALS['options'][$k] = $v; return true; }
function home_url($p = '') { return 'https://galado.com.my' . $p; }
function add_query_arg($a, $u) { return $u . '?' . http_build_query($a); }
function current_time($f) { return $GLOBALS['clock']; }
function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES); }
function esc_url($s) { return htmlspecialchars((string) $s, ENT_QUOTES); }
function absint($v) { return abs((int) $v); }
function is_wp_error($x) { return $x instanceof WP_Error; }
function wp_json_encode($v) { return json_encode($v); }
function trailingslashit($s) { return rtrim($s, '/') . '/'; }
function get_bloginfo($x) { return 'GALADO'; }
function get_post_mime_type($id) { return $id >= 70 ? 'video/mp4' : 'image/jpeg'; }
function wp_delete_attachment($id, $f) { $GLOBALS['deleted'][] = $id; }
function get_userdata($id) { return (object) ['ID' => $id, 'first_name' => 'Aina <b>', 'display_name' => 'Aina', 'user_email' => 'aina@example.test', 'user_login' => 'aina']; }
function wp_mail($to, $s, $b, $h) { $GLOBALS['mail'][] = compact('to', 's', 'b'); return $GLOBALS['mail_ok']; }
class WP_Error {
    private $c; private $m; private $d;
    public function __construct($c, $m, $d = []) { $this->c = $c; $this->m = $m; $this->d = $d; }
    public function get_error_code() { return $this->c; }
    public function get_error_message() { return $this->m; }
    public function get_error_data() { return $this->d; }
}
class GWARR_Marketplaces { public static function label($m) { return 'Shopee'; } }
class GWARR_DB { public static function find($id) { return (object) ['source' => 'marketplace', 'marketplace' => 'shopee', 'order_number' => '2612AB', 'product_text' => 'Clear Guard']; } }
class GWARR_Lock { public static $busy = false; public static function run($n, $fn) { return self::$busy ? new WP_Error('gwarr_busy', 'busy') : $fn(); } }
class GWARR_Photo_Match { public static $seen = []; public static $boom = false; public static function fingerprint_claim_media(array $m) { if (self::$boom) throw new RuntimeException('x'); self::$seen = array_merge(self::$seen, $m); } }
class GWARR_Claims {
    public static $rows = [];
    public static function table() { return 'claims'; }
    public static function find($id) { return isset(self::$rows[$id]) ? clone self::$rows[$id] : null; }
    public static function media_ids($c) { return json_decode($c->media_ids, true) ?: []; }
}
class FakeDb { public function update($t, $d, $w, $a, $b) { GWARR_Claims::$rows[$w['id']]->media_ids = $d['media_ids']; return 1; } }
$GLOBALS['wpdb'] = new FakeDb();
$GLOBALS['upload'] = [];
function gwarr_handle_claim_uploads($bytes) { $GLOBALS['bytes'] = $bytes; return $GLOBALS['upload']; }
require __DIR__ . '/../galado-warranty/includes/class-warranty-email.php';
require __DIR__ . '/../galado-warranty/includes/class-warranty-more-photos.php';

$failed = 0;
function check($label, $cond) { global $failed; echo ($cond ? '  PASS ' : '  FAIL ') . $label . "\n"; if (!$cond) $failed++; }
function claimRow($id, $status = 'submitted') { GWARR_Claims::$rows[$id] = (object) ['id' => $id, 'user_id' => 7, 'warranty_id' => 1, 'status' => $status, 'media_ids' => '[3]', 'item_label' => 'Clear Guard <i>']; return GWARR_Claims::find($id); }
function private_call($m, ...$a) { $r = new ReflectionMethod('GWARR_More_Photos', $m); if (PHP_VERSION_ID < 80100) $r->setAccessible(true); return $r->invoke(null, ...$a); }
function html($m, ...$a) { ob_start(); @private_call($m, ...$a); return ob_get_clean(); }
$code = function ($r) { return is_wp_error($r) ? $r->get_error_code() : $r; };

echo "Asking\n";
$c = claimRow(125);
check('nothing asked: CP sees nothing', GWARR_More_Photos::view(125) === null);
check('asks', GWARR_More_Photos::ask($c, 'Please show the <clasp>.') === true);
$m = $GLOBALS['mail'][0];
$s = GWARR_More_Photos::state(125);
check('one email, to the customer', count($GLOBALS['mail']) === 1 && $m['to'] === 'aina@example.test' && $m['s'] === 'One quick video for your warranty claim');
check('it carries the claim number and the link', strpos($m['b'], '>125</strong>') !== false && strpos($m['b'], 'gwarr_photo=125') !== false && strpos($m['b'], $s['token']) !== false);
check('names and the staff note are escaped', strpos($m['b'], '<clasp>') === false && strpos($m['b'], 'Aina <b>') === false && strpos($m['b'], '&lt;clasp&gt;') !== false);
check('no long dash, and no accusation', !preg_match('/\x{2014}|\x{2013}|\bAI\b|fake|fraud|suspicious/iu', strip_tags($m['b'])));
check('CP never gets the token', strpos(json_encode(GWARR_More_Photos::view(125)), $s['token']) === false && GWARR_More_Photos::view(125)['emailSent'] === true);
check('a second press is refused', $code(GWARR_More_Photos::ask($c)) === 'gwarr_just_asked' && count($GLOBALS['mail']) === 1);
$GLOBALS['options']['gwarr_claim_more_125']['asked_ts'] -= 700;
check('later it can be asked again, with the same link', GWARR_More_Photos::ask($c) === true && GWARR_More_Photos::state(125)['token'] === $s['token']);
check('a decided claim is never asked', $code(GWARR_More_Photos::ask(claimRow(9, 'approved'))) === 'gwarr_claim_resolved');
$GLOBALS['mail_ok'] = false;
check('a failed email says so, and nothing was asked', $code(GWARR_More_Photos::ask(claimRow(10))) === 'gwarr_email_failed' && GWARR_More_Photos::view(10) === null);
$before = GWARR_More_Photos::state(125); $GLOBALS['options']['gwarr_claim_more_125']['asked_ts'] -= 700;
check('a failed second request leaves the first as it was', $code(GWARR_More_Photos::ask($c)) === 'gwarr_email_failed' && GWARR_More_Photos::state(125)['asked_at'] === $before['asked_at']);
$GLOBALS['mail_ok'] = true;
check('tried again', GWARR_More_Photos::ask(GWARR_Claims::find(10)) === true);

echo "The link\n";
check('opens its own claim', private_call('claim_for', 125, $s['token'])->id === 125);
check('not another, not a guess, not empty', private_call('claim_for', 10, $s['token']) === null && private_call('claim_for', 125, 'x') === null && private_call('claim_for', 125, '') === null && private_call('claim_for', 999, '') === null);

echo "Receiving\n";
$_FILES = [];
check('an upload PHP dropped is explained', $code(private_call('receive', GWARR_Claims::find(125))) === 'gwarr_upload_too_big');
$_FILES = ['photos' => 1];
check('an empty send is explained', $code(private_call('receive', GWARR_Claims::find(125))) === 'gwarr_no_file');
$GLOBALS['clock'] = '2027-01-02 22:30:00';
$GLOBALS['upload'] = [41, 42];
check('lands on the claim beside the first photo', private_call('receive', GWARR_Claims::find(125)) === true && GWARR_Claims::$rows[125]->media_ids === '[3,41,42]');
check('a full-size phone photo is allowed here', $GLOBALS['bytes'] === 20971520);
check('checked for repeats like any claim photo', GWARR_Photo_Match::$seen === [41, 42]);
check('CP sees when and which', GWARR_More_Photos::view(125)['receivedAt'] === '2027-01-02 22:30:00' && GWARR_More_Photos::view(125)['mediaIds'] === [41, 42]);
GWARR_Photo_Match::$boom = true; $GLOBALS['upload'] = [43];
check('a failed repeat check never costs the upload', private_call('receive', GWARR_Claims::find(125)) === true && GWARR_Claims::$rows[125]->media_ids === '[3,41,42,43]');
GWARR_Photo_Match::$boom = false;
GWARR_Lock::$busy = true; $GLOBALS['upload'] = [44];
check('busy: asked to send again, and no file left behind', $code(private_call('receive', GWARR_Claims::find(125))) === 'gwarr_busy' && $GLOBALS['deleted'] === [44]);
GWARR_Lock::$busy = false; $GLOBALS['upload'] = [51, 52, 53, 54, 55, 56];
check('never more than eight files', $code(private_call('receive', GWARR_Claims::find(125))) === 'gwarr_too_many' && GWARR_Claims::$rows[125]->media_ids === '[3,41,42,43]');
$GLOBALS['options']['gwarr_claim_more_125']['media'] = range(41, 48); $GLOBALS['options']['gwarr_claim_more_125']['asked_ts'] = 1;
check('a full claim is not asked again', $code(GWARR_More_Photos::ask(GWARR_Claims::find(125))) === 'gwarr_too_many');
$GLOBALS['options']['gwarr_claim_more_125']['media'] = [41, 42, 43];
GWARR_Claims::$rows[125]->status = 'approved';
check('a closed claim takes nothing', $code(private_call('receive', GWARR_Claims::find(125))) === 'gwarr_claim_closed' && $code(GWARR_More_Photos::add(125, [60])) === 'gwarr_claim_closed');
GWARR_Claims::$rows[125]->status = 'submitted';

echo "Filmed live or a file\n";
$c12 = claimRow(12); GWARR_More_Photos::ask($c12); $p12 = GWARR_More_Photos::state(12)['prompt'];
$GLOBALS['upload'] = [70]; $_POST = ['how' => 'live'];
private_call('receive', GWARR_Claims::find(12));
check('a live film is marked, with what was asked', GWARR_More_Photos::view(12)['live'] === [['mediaId' => 70, 'asked' => GWARR_More_Photos::PROMPTS[$p12][1]]]);
$GLOBALS['upload'] = [71]; $_POST = [];
private_call('receive', GWARR_Claims::find(12));
$GLOBALS['upload'] = [45]; $_POST = ['how' => 'live'];
private_call('receive', GWARR_Claims::find(12));
check('a chosen file and a photo never are', count(GWARR_More_Photos::view(12)['live']) === 1 && GWARR_More_Photos::view(12)['mediaIds'] === [70, 71, 45]);
$_POST = [];

echo "The page\n";
$ask = html('render', GWARR_Claims::find(10), GWARR_More_Photos::state(10), '');
check('shows the number and opens the camera', strpos($ask, '<b class="num">10</b>') !== false && strpos($ask, 'Open my camera') !== false && strpos($ask, 'data-prompt="Now ') !== false);
check('holds no customer details, and the item is escaped', strpos($ask, 'aina@') === false && strpos($ask, 'Aina') === false && strpos($ask, '<i>') === false);
$got = html('render', GWARR_Claims::find(125), GWARR_More_Photos::state(125), '');
check('says thank you after', strpos($got, 'Thank you, we have it') !== false);
$closed = html('render', claimRow(11, 'rejected'), ['media' => [], 'asked_at' => ''], '');
check('a closed claim has no form', strpos($closed, '<form') === false);

if (!empty($argv[1])) {
    file_put_contents($argv[1] . '/email.html', str_replace('Aina &lt;b&gt;', 'Aina', $GLOBALS['mail'][1]['b']));
    file_put_contents($argv[1] . '/page.html', str_replace(' &lt;i&gt;', '', $ask));
    file_put_contents($argv[1] . '/thanks.html', str_replace(' &lt;i&gt;', '', $got));
}
echo $failed ? "\n{$failed} FAILED\n" : "\nAll passed\n";
exit($failed ? 1 : 0);
