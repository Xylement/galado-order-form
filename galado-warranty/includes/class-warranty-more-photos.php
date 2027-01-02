<?php
/**
 * "Ask for another photo" (v1.15.0, Clement 2 Jan 2027).
 *
 * When something about a claim's photos looks odd, staff press one button in CP and
 * the customer gets one email: a new photo or short video of the damage beside their
 * claim number on paper. An AI picture or someone else's photo cannot easily show that;
 * a genuine customer takes it in a minute. The link needs no login, opens the phone's
 * camera, and the file lands on the same claim. Nothing about sending a claim changes,
 * and nothing is ever asked or declined automatically.
 *
 * Kept per claim in an option (like the approval email's record), not autoloaded:
 * token, asked_at, ok (the email went out), received_at, media (the added files).
 */

if (!defined('ABSPATH')) exit;

class GWARR_More_Photos {

    /** Files one claim can take this way, over all visits. */
    const MAX_FILES   = 8;
    /** A new camera's full-size photo passes 5 MB, and this one is taken on the spot. */
    const PHOTO_BYTES = 20971520;
    /** A second press this soon is a double click or a second person, not a second request. */
    const AGAIN_AFTER = 600;

    public static function init() {
        add_action('template_redirect', [__CLASS__, 'maybe_page'], 1);
    }

    private static function key($claim_id) {
        return 'gwarr_claim_more_' . (int) $claim_id;
    }

    /** What was asked and came back for this claim, or null when nobody asked. */
    public static function state($claim_id) {
        $s = get_option(self::key($claim_id), null);
        return is_array($s) && !empty($s['token']) ? $s : null;
    }

    public static function link($claim_id, $token) {
        return add_query_arg(['gwarr_photo' => (int) $claim_id, 'k' => $token], home_url('/'));
    }

    /** For CP: when it was asked, whether the email went out, when photos came and which. Never the token. */
    public static function view($claim_id) {
        $s = self::state($claim_id);
        if (!$s) return null;
        return [
            'askedAt'    => (string) $s['asked_at'],
            'emailSent'  => !empty($s['ok']),
            'receivedAt' => !empty($s['received_at']) ? (string) $s['received_at'] : null,
            'mediaIds'   => array_map('intval', (array) ($s['media'] ?? [])),
        ];
    }

    /**
     * Sends the request. The same link keeps working when staff ask again.
     * @return true|WP_Error
     */
    public static function ask($claim, $note = '') {
        if (!$claim || $claim->status !== 'submitted') {
            return new WP_Error('gwarr_claim_resolved', 'Only a claim still waiting for a decision can be asked for a photo.', ['status' => 409]);
        }
        $id  = (int) $claim->id;
        $s   = self::state($id);
        $now = time();
        if ($s && !empty($s['ok']) && $now - (int) $s['asked_ts'] < self::AGAIN_AFTER) {
            return new WP_Error('gwarr_just_asked', 'The customer was asked a few minutes ago. Give them a little time.', ['status' => 409]);
        }
        if (!$s) {
            $s = ['token' => bin2hex(random_bytes(16)), 'received_at' => '', 'media' => []];
        }
        $s['asked_at'] = current_time('mysql');
        $s['asked_ts'] = $now;
        $s['ok']       = 0;
        update_option(self::key($id), $s, false);
        if (!GWARR_Email::send_claim_more_photos($claim, self::link($id, $s['token']), $note)) {
            return new WP_Error('gwarr_email_failed', 'The email could not be sent, so the customer was not asked. Try again in a moment.', ['status' => 422]);
        }
        $s['ok'] = 1;
        update_option(self::key($id), $s, false);
        return true;
    }

    /** The claim a link opens, or null. */
    private static function claim_for($claim_id, $token) {
        $s = $claim_id > 0 ? self::state($claim_id) : null;
        if (!$s || !is_string($token) || !hash_equals((string) $s['token'], $token)) return null;
        return GWARR_Claims::find($claim_id);
    }

    /**
     * Puts uploaded files on the claim. Under the claim's lock, so an approval at the
     * same moment and a second tab cannot lose a file.
     * @return true|WP_Error
     */
    public static function add($claim_id, array $media_ids) {
        $claim_id = (int) $claim_id;
        return GWARR_Lock::run('claim_' . $claim_id, function () use ($claim_id, $media_ids) {
            global $wpdb;
            $claim = GWARR_Claims::find($claim_id);
            $s     = self::state($claim_id);
            if (!$claim || !$s || $claim->status !== 'submitted') {
                return new WP_Error('gwarr_claim_closed', 'This claim is closed, so it no longer takes photos.');
            }
            if (count((array) $s['media']) + count($media_ids) > self::MAX_FILES) {
                return new WP_Error('gwarr_too_many', 'We have enough photos for this claim now, thank you.');
            }
            $all = array_values(array_unique(array_merge(GWARR_Claims::media_ids($claim), $media_ids)));
            if (false === $wpdb->update(GWARR_Claims::table(), ['media_ids' => wp_json_encode($all)], ['id' => $claim_id], ['%s'], ['%d'])) {
                return new WP_Error('gwarr_save_failed', 'We could not save that. Please try again.');
            }
            $s['media']       = array_values(array_merge((array) $s['media'], $media_ids));
            $s['received_at'] = current_time('mysql');
            update_option(self::key($claim_id), $s, false);
            // Repeat-photo check, as on a new claim: a failure never costs the customer their upload.
            try {
                GWARR_Photo_Match::fingerprint_claim_media($media_ids);
            } catch (Throwable $e) {
                error_log('[galado-warranty] photo fingerprint failed for claim ' . $claim_id . ': ' . $e->getMessage());
            }
            return true;
        });
    }

    // ------------------------------------------------------------ the page

    public static function maybe_page() {
        if (empty($_GET['gwarr_photo'])) return;
        if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
        nocache_headers();
        header('X-Robots-Tag: noindex, nofollow');
        header('Referrer-Policy: no-referrer'); // the link is the key
        $claim_id = absint($_GET['gwarr_photo']);
        $token    = isset($_GET['k']) && is_string($_GET['k']) ? sanitize_text_field(wp_unslash($_GET['k'])) : '';
        $claim    = self::claim_for($claim_id, $token);
        if (!$claim) {
            status_header(404);
            self::page('This link does not work', '<p>Please open the newest email from us again, or reply to it with your photo.</p>');
            exit;
        }
        $error = '';
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            $done = self::receive($claim);
            if ($done === true) {
                wp_safe_redirect(self::link($claim_id, $token), 303);
                exit;
            }
            $error = $done->get_error_message();
        }
        self::render($claim, self::state($claim_id), $error);
        exit;
    }

    /** @return true|WP_Error */
    private static function receive($claim) {
        if ($claim->status !== 'submitted') {
            return new WP_Error('gwarr_claim_closed', 'This claim is closed, so it no longer takes photos.');
        }
        $s = self::state((int) $claim->id);
        if (count((array) $s['media']) >= self::MAX_FILES) {
            return new WP_Error('gwarr_too_many', 'We have enough photos for this claim now, thank you.');
        }
        if (empty($_FILES)) {
            // PHP drops everything when the whole upload is over the server's limit.
            return new WP_Error('gwarr_upload_too_big', 'That was too large to send. Please try one photo, or a shorter video.');
        }
        $media = gwarr_handle_claim_uploads(self::PHOTO_BYTES);
        if (is_wp_error($media)) return $media;
        if (!$media) {
            return new WP_Error('gwarr_no_file', 'Please take a photo or a video first.');
        }
        $added = self::add((int) $claim->id, $media);
        if (is_wp_error($added)) {
            foreach ($media as $mid) wp_delete_attachment($mid, true);
            return $added->get_error_code() === 'gwarr_busy' ? new WP_Error('gwarr_busy', 'We were busy for a moment. Please send it again.') : $added;
        }
        return true;
    }

    private static function render($claim, $s, $error) {
        $id   = (int) $claim->id;
        $item = trim((string) ($claim->item_label ?? ''));
        if ($claim->status !== 'submitted') {
            self::page('Claim #' . $id . ' is closed', '<p>We have already looked at this claim, so there is nothing more to send. See our email for the outcome.</p>');
            return;
        }
        $got  = !empty($s['received_at']) && $s['received_at'] >= $s['asked_at'];
        $full = count((array) $s['media']) >= self::MAX_FILES;
        $body = '';
        if ($error !== '') $body .= '<p class="err" role="alert">' . esc_html($error) . '</p>';
        if ($got) {
            $body .= '<p>Thank you, we have it. Our team will finish checking your claim and email you.</p>';
            if (!$full) $body .= '<details' . ($error !== '' ? ' open' : '') . '><summary>Send another photo</summary>' . self::form() . '</details>';
            self::page('Got it', $body, $item);
            return;
        }
        $body .= '<ol><li>Write <b class="num">' . $id . '</b> on a piece of paper.</li><li>Put it beside the damage.</li><li>Take a photo or a short video that shows both.</li></ol>' . self::form();
        self::page('One quick photo', $body, $item);
    }

    private static function form() {
        return '<form method="post" enctype="multipart/form-data">'
            . '<label class="pick"><input type="file" name="photos[]" accept="image/*" capture="environment"><span>Take a photo</span></label>'
            . '<label class="pick alt"><input type="file" name="video" accept="video/*" capture="environment"><span>Take a short video</span></label>'
            . '<button type="button" class="lib">Choose one from my phone instead</button>'
            . '<button type="submit" class="go" hidden>Send</button></form>';
    }

    /** A page of its own, without the shop's theme: fast on a phone, and no cache or login in the way. */
    private static function page($title, $body, $item = '') {
        header('Content-Type: text/html; charset=UTF-8');
        ?><!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">
<title><?php echo esc_html($title); ?> | GALADO</title>
<style>
@import url('https://fonts.googleapis.com/css2?family=Archivo:wght@800&family=Inter:wght@400;600&display=swap');
*{box-sizing:border-box}body{margin:0;background:#F5F5F3;color:#111;font:400 17px/1.55 Inter,-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif}
main{max-width:460px;margin:0 auto;padding:28px 20px 48px}.logo{display:block;width:120px;height:auto;margin:0 0 24px}
.card{background:#fff;border:1px solid #E7E7E7;border-radius:20px;padding:28px 24px}h1{font:800 27px/1.15 Archivo,'Arial Black',sans-serif;margin:0 0 6px}
.item{color:#6B6B6B;font-size:15px;margin:0 0 16px}ol{margin:16px 0 24px;padding-left:22px}li{margin:0 0 10px}.num{font:800 21px/1 Archivo,'Arial Black',sans-serif;background:#F5F5F3;border-radius:8px;padding:3px 9px}
.pick,.go{display:block;width:100%;min-height:54px;margin:0 0 12px;border:0;border-radius:999px;background:#111;color:#fff;font:600 17px/54px Inter,-apple-system,sans-serif;text-align:center;cursor:pointer;position:relative}
.pick.alt{background:#fff;color:#111;box-shadow:inset 0 0 0 1.5px #111}.pick input{position:absolute;inset:0;width:100%;height:100%;opacity:0;cursor:pointer}.pick:focus-within,.go:focus-visible,.lib:focus-visible{outline:3px solid #E4002B;outline-offset:3px}
.pick.has{background:#E9F7EF;color:#146C43;box-shadow:none}.go{background:#E4002B}.go[hidden]{display:none}.go:disabled{opacity:.6}.lib{display:block;margin:4px auto 16px;padding:10px;border:0;background:none;color:#4A4A4A;font:400 15px/1.4 Inter,-apple-system,sans-serif;text-decoration:underline;cursor:pointer}
.err{background:#FFE9EC;color:#B80023;border-radius:12px;padding:12px 16px}summary{cursor:pointer;text-decoration:underline;margin:18px 0 14px}
</style></head><body><main>
<img class="logo" src="<?php echo esc_url(GWARR_Email::WORDMARK); ?>" alt="GALADO" width="120">
<div class="card"><h1><?php echo esc_html($title); ?></h1>
<?php if ($item !== ''): ?><p class="item"><?php echo esc_html($item); ?></p><?php endif; ?>
<?php echo $body; // built and escaped above ?>
</div></main>
<script>
document.querySelectorAll('form').forEach(function(f){var go=f.querySelector('.go');
f.querySelectorAll('input[type=file]').forEach(function(i){var t=i.nextElementSibling,was=t.textContent;i.addEventListener('change',function(){var has=i.files.length>0;t.textContent=has?(i.name==='video'?'Video ready':'Photo ready'):was;i.parentNode.classList.toggle('has',has);go.hidden=!Array.prototype.some.call(f.querySelectorAll('input[type=file]'),function(x){return x.files.length})})});
f.querySelector('.lib').addEventListener('click',function(){f.querySelectorAll('input[type=file]').forEach(function(i){i.removeAttribute('capture');i.nextElementSibling.textContent=i.name==='video'?'Choose a video':'Choose a photo'});this.remove()});
f.addEventListener('submit',function(){go.disabled=true;go.textContent='Sending, please wait'})});
</script>
<noscript><style>.go[hidden]{display:block}</style></noscript>
</body></html><?php
    }
}
