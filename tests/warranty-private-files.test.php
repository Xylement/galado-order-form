<?php
/** galado-warranty: claim files stay out of the public media feed (v1.14.3). Run: php tests/warranty-private-files.test.php */
define('ABSPATH', sys_get_temp_dir() . '/gwarr-private-' . getmypid() . '/');
$GLOBALS['staff'] = false; $GLOBALS['meta'] = []; $GLOBALS['attachment'] = 0; $GLOBALS['status'] = 200; $GLOBALS['filters'] = []; $GLOBALS['deleted'] = []; $GLOBALS['next'] = 100; $GLOBALS['names'] = [];
function add_action() {}
function add_filter($h, $f) { $GLOBALS['filters'][$h] = $f; }
function remove_filter($h, $f) { unset($GLOBALS['filters'][$h]); }
function current_user_can($c) { return $GLOBALS['staff']; }
function metadata_exists($t, $id, $k) { return isset($GLOBALS['meta'][$id][$k]); }
function update_post_meta($id, $k, $v) { $GLOBALS['meta'][$id][$k] = $v; }
function is_attachment() { return $GLOBALS['attachment'] > 0; }
function get_queried_object_id() { return $GLOBALS['attachment']; }
function status_header($c) { $GLOBALS['status'] = $c; }
function nocache_headers() {}
function is_wp_error($x) { return $x instanceof WP_Error; }
function wp_delete_attachment($id, $f) { $GLOBALS['deleted'][] = $id; }
function wp_check_filetype_and_ext($t, $n) { $m = ['jpg' => 'image/jpeg', 'mp4' => 'video/mp4', 'php' => false]; return ['type' => $m[pathinfo($n, PATHINFO_EXTENSION)] ?? false]; }
function media_handle_upload($field, $p) {
    $f = $GLOBALS['filters']['wp_handle_upload_prefilter'] ?? null;
    $GLOBALS['names'][] = $f ? call_user_func($f, $_FILES[$field])['name'] : $_FILES[$field]['name'];
    return $GLOBALS['next']++;
}
class WP_Error { public $c; public function __construct($c, $m = '', $d = []) { $this->c = $c; } public function get_error_code() { return $this->c; } }
foreach (['file', 'media', 'image'] as $f) { @mkdir(ABSPATH . 'wp-admin/includes', 0777, true); file_put_contents(ABSPATH . "wp-admin/includes/$f.php", '<?php'); }
require __DIR__ . '/../galado-warranty/includes/class-warranty-private-files.php';
require __DIR__ . '/../galado-warranty/public/claim-form.php';
class Req { private $r; function __construct($r) { $this->r = $r; } function get_route() { return $this->r; } }
$failed = 0;
function check($l, $c) { global $failed; echo ($c ? '  PASS ' : '  FAIL ') . $l . "\n"; if (!$c) $failed++; }
$P = 'GWARR_Private_Files';

$GLOBALS['meta'][5]['_gwarr_fp'] = ['v' => 1, 'sha' => 'x'];
$q = $P::hide_from_list(['post_type' => 'attachment']);
check('the public list leaves claim files out', $q['meta_query'] === [['key' => '_gwarr_fp', 'compare' => 'NOT EXISTS']] && $q['post_type'] === 'attachment');
$q = $P::hide_from_list(['meta_query' => [['key' => 'a']]]);
check('beside a filter that was there', $q['meta_query'][0] === [['key' => 'a']] && $q['meta_query'][1]['key'] === '_gwarr_fp');
check('one claim file is not found, a product photo is', is_wp_error($P::hide_one(null, [], new Req('/wp/v2/media/5'))) && is_wp_error($P::hide_one(null, [], new Req('/wp/v2/media/5/edit'))) && $P::hide_one(null, [], new Req('/wp/v2/media/6')) === null);
check('other routes are left alone', $P::hide_one('r', [], new Req('/wp/v2/posts/5')) === 'r' && $P::hide_one('r', [], new Req('/wp/v2/media')) === 'r');
$GLOBALS['wp_query'] = new class { public $n = 0; function set_404() { $this->n++; } };
$GLOBALS['attachment'] = 6; $P::hide_page(); check('a product photo page opens', $GLOBALS['status'] === 200);
$GLOBALS['attachment'] = 5; $P::hide_page(); check('a claim file page does not', $GLOBALS['status'] === 404 && $GLOBALS['wp_query']->n === 1);
$GLOBALS['staff'] = true;
check('staff see everything', $P::hide_from_list(['x' => 1]) === ['x' => 1] && $P::hide_one('r', [], new Req('/wp/v2/media/5')) === 'r');
$GLOBALS['staff'] = false;

function photos(...$names) { $n = count($names); return ['name' => $names, 'type' => array_fill(0, $n, ''), 'tmp_name' => array_fill(0, $n, 't'), 'error' => array_fill(0, $n, 0), 'size' => array_fill(0, $n, 10)]; }
$_FILES = ['photos' => photos('IMG_1.jpg', 'IMG_2.JPG'), 'video' => ['name' => 'me.mp4', 'type' => '', 'tmp_name' => 't', 'error' => 0, 'size' => 10]];
$_FILES['photos']['name'][1] = 'IMG_2.jpg';
$ids = gwarr_handle_claim_uploads();
check('a normal claim keeps all its files', $ids === [100, 101, 102] && $GLOBALS['deleted'] === []);
check('under names nobody can guess', count(array_unique($GLOBALS['names'])) === 3 && preg_match('/^claim-[0-9a-f]{32}\.jpg$/', $GLOBALS['names'][0]) && preg_match('/^claim-[0-9a-f]{32}\.mp4$/', $GLOBALS['names'][2]));
check('hidden from the first moment', $P::is_claim_file(100) && $P::is_claim_file(102));
check('other uploads keep their own names', $GLOBALS['filters'] === []);
$_FILES = ['photos' => photos('a.jpg', 'b.jpg', 'c.php')];
check('one bad file: refused, and nothing left behind', is_wp_error(gwarr_handle_claim_uploads()) && $GLOBALS['deleted'] === [103, 104] && $GLOBALS['filters'] === []);
$_FILES = [];
check('no files is still fine', gwarr_handle_claim_uploads() === []);
check('an odd name is safe', preg_match('/^claim-[0-9a-f]{32}$/', $P::unguessable(['name' => '../../x'])['name']) === 1);
foreach (['file', 'media', 'image'] as $f) @unlink(ABSPATH . "wp-admin/includes/$f.php");
@rmdir(ABSPATH . 'wp-admin/includes'); @rmdir(ABSPATH . 'wp-admin'); @rmdir(ABSPATH);
echo $failed ? "\n{$failed} FAILED\n" : "\nAll passed\n";
exit($failed ? 1 : 0);
