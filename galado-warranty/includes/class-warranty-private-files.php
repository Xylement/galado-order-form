<?php
/**
 * Claim photos and videos are between the customer and staff (v1.14.3, 2 Jan 2027).
 *
 * They live in the media library, whose public feed (/wp-json/wp/v2/media) listed every
 * one of them to anyone, and whose attachment pages opened them. Both now leave them out
 * for everyone who cannot work with the library. A file's own address still opens, as the
 * claim emails, wp-admin and CP need, so new uploads get a name nobody can guess.
 *
 * A claim file is known by its fingerprint record (GWARR_Photo_Match::META), which every
 * one has; a new upload gets an empty one at once, before the picture is even looked at.
 */

if (!defined('ABSPATH')) exit;

class GWARR_Private_Files {
    const META = '_gwarr_fp';

    public static function init() {
        add_filter('rest_attachment_query', [__CLASS__, 'hide_from_list'], 99);
        add_filter('rest_request_before_callbacks', [__CLASS__, 'hide_one'], 99, 3);
        add_action('template_redirect', [__CLASS__, 'hide_page'], 1);
    }

    private static function staff() {
        return current_user_can('upload_files');
    }

    public static function is_claim_file($id) {
        return metadata_exists('post', (int) $id, self::META);
    }

    public static function mark($id) {
        if (!self::is_claim_file($id)) {
            update_post_meta((int) $id, self::META, ['v' => 0]);
        }
    }

    public static function hide_from_list($args) {
        if (self::staff()) return $args;
        $mine = ['key' => self::META, 'compare' => 'NOT EXISTS'];
        $args['meta_query'] = empty($args['meta_query']) ? [$mine] : ['relation' => 'AND', $args['meta_query'], $mine];
        return $args;
    }

    /** Before the media route runs: its own code cannot take an error from a later filter. */
    public static function hide_one($response, $handler, $request) {
        if (!preg_match('#^/wp/v2/media/(\d+)#', (string) $request->get_route(), $m)) return $response;
        if (self::staff() || !self::is_claim_file((int) $m[1])) return $response;
        return new WP_Error('rest_post_invalid_id', 'Invalid post ID.', ['status' => 404]);
    }

    public static function hide_page() {
        if (!is_attachment() || self::staff() || !self::is_claim_file(get_queried_object_id())) return;
        global $wp_query;
        $wp_query->set_404();
        status_header(404);
        nocache_headers();
    }

    /** "IMG_1234.jpg" becomes "claim-<32 random letters and digits>.jpg". */
    public static function unguessable($file) {
        $ext = preg_replace('/[^a-z0-9]/', '', strtolower((string) pathinfo((string) $file['name'], PATHINFO_EXTENSION)));
        $file['name'] = 'claim-' . bin2hex(random_bytes(16)) . ($ext !== '' ? '.' . $ext : '');
        return $file;
    }
}
