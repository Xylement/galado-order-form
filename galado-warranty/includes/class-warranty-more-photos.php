<?php
/**
 * "Ask for a live video" (v1.15.0, Clement 2 Jan 2027).
 *
 * When something about a claim's photos looks odd, staff press one button in CP and the
 * customer gets one email. Its link needs no login and opens the camera inside our page:
 * a few seconds of the damage beside their claim number, with one small request on screen
 * while they film. There is no file to choose, because AI can write a number on paper
 * beside any damage (Clement). Where the camera cannot open (some phones and mail apps)
 * a file is taken instead, and CP tells staff which of the two it was. Nothing about
 * sending a claim changes, and nothing is ever asked or declined automatically.
 *
 * "Filmed live" is what the browser said, so it is a strong hint for a person, never proof.
 *
 * Kept per claim in an option (like the approval email's record), not autoloaded: token,
 * asked_at, ok (the email went out), prompt, received_at, media (the added files) and
 * live (which of them were filmed on the page, and what was asked).
 */

if (!defined('ABSPATH')) exit;

class GWARR_More_Photos {

    /** Files one claim can take this way, over all visits. */
    const MAX_FILES   = 8;
    /** The one request shown while filming, so a ready-made video cannot answer it. */
    const PROMPTS = [
        'touch'  => ['Now touch the damage with a finger', 'touch the damage with a finger'],
        'closer' => ['Now move slowly closer', 'move slowly closer'],
        'tilt'   => ['Now tilt the item a little', 'tilt the item a little'],
        'number' => ['Now point at the number', 'point at the number'],
    ];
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
            'live'       => array_map(function ($l) {
                return ['mediaId' => (int) $l['id'], 'asked' => self::PROMPTS[$l['prompt']][1] ?? ''];
            }, array_values((array) ($s['live'] ?? []))),
        ];
    }

    /**
     * Sends the request. The same link keeps working when staff ask again.
     * @return true|WP_Error
     */
    public static function ask($claim, $note = '') {
        if (!$claim || $claim->status !== 'submitted') {
            return new WP_Error('gwarr_claim_resolved', 'Only a claim still waiting for a decision can be asked for a video.', ['status' => 409]);
        }
        $id  = (int) $claim->id;
        $s   = self::state($id);
        if ($s && count((array) $s['media']) >= self::MAX_FILES) {
            return new WP_Error('gwarr_too_many', 'They have already sent as many files as one claim takes. Decide from those, or email them.', ['status' => 409]);
        }
        $now = time();
        if ($s && !empty($s['ok']) && $now - (int) $s['asked_ts'] < self::AGAIN_AFTER) {
            return new WP_Error('gwarr_just_asked', 'The customer was asked a few minutes ago. Give them a little time.', ['status' => 409]);
        }
        if (!$s) {
            $s = ['token' => bin2hex(random_bytes(16)), 'received_at' => '', 'media' => [], 'live' => []];
        }
        $s['asked_at'] = current_time('mysql');
        $s['asked_ts'] = $now;
        $s['ok']       = 1;
        $s['prompt']   = (string) array_rand(self::PROMPTS);
        // Saved only once the email is out: a failed second request must not hide the first and its video.
        if (!GWARR_Email::send_claim_more_photos($claim, self::link($id, $s['token']), $note)) {
            return new WP_Error('gwarr_email_failed', 'The email could not be sent, so the customer was not asked. Try again in a moment.', ['status' => 422]);
        }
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
    public static function add($claim_id, array $media_ids, $live = false) {
        $claim_id = (int) $claim_id;
        return GWARR_Lock::run('claim_' . $claim_id, function () use ($claim_id, $media_ids, $live) {
            global $wpdb;
            $claim = GWARR_Claims::find($claim_id);
            $s     = self::state($claim_id);
            if (!$claim || !$s || $claim->status !== 'submitted') {
                return new WP_Error('gwarr_claim_closed', 'This claim is closed, so it no longer takes videos.');
            }
            if (count((array) $s['media']) + count($media_ids) > self::MAX_FILES) {
                return new WP_Error('gwarr_too_many', 'We have enough for this claim now, thank you.');
            }
            $all = array_values(array_unique(array_merge(GWARR_Claims::media_ids($claim), $media_ids)));
            if (false === $wpdb->update(GWARR_Claims::table(), ['media_ids' => wp_json_encode($all)], ['id' => $claim_id], ['%s'], ['%d'])) {
                return new WP_Error('gwarr_save_failed', 'We could not save that. Please try again.');
            }
            $s['media']       = array_values(array_merge((array) $s['media'], $media_ids));
            $s['received_at'] = current_time('mysql');
            if ($live) {
                foreach ($media_ids as $mid) $s['live'][] = ['id' => $mid, 'prompt' => (string) ($s['prompt'] ?? '')];
                $s['prompt'] = (string) array_rand(self::PROMPTS);
            }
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
        header('Permissions-Policy: camera=(self), microphone=()');
        $claim_id = absint($_GET['gwarr_photo']);
        $token    = isset($_GET['k']) && is_string($_GET['k']) ? sanitize_text_field(wp_unslash($_GET['k'])) : '';
        $claim    = self::claim_for($claim_id, $token);
        if (!$claim) {
            status_header(404);
            self::page('This link does not work', '<p>Please open the newest email from us again, or reply to it.</p>');
            exit;
        }
        $error = '';
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            $done = self::receive($claim);
            if (strpos((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false) {
                status_header($done === true ? 200 : 422);
                header('Content-Type: application/json; charset=UTF-8');
                echo wp_json_encode($done === true ? ['ok' => true] : ['ok' => false, 'error' => $done->get_error_message()]);
                exit;
            }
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
            return new WP_Error('gwarr_claim_closed', 'This claim is closed, so it no longer takes videos.');
        }
        $s = self::state((int) $claim->id);
        if (count((array) $s['media']) >= self::MAX_FILES) {
            return new WP_Error('gwarr_too_many', 'We have enough for this claim now, thank you.');
        }
        if (empty($_FILES)) {
            // PHP drops everything when the whole upload is over the server's limit.
            return new WP_Error('gwarr_upload_too_big', 'That was too large to send. Please film a little shorter.');
        }
        $media = gwarr_handle_claim_uploads(self::PHOTO_BYTES);
        if (is_wp_error($media)) return $media;
        if (!$media) {
            return new WP_Error('gwarr_no_file', 'Please film the damage first.');
        }
        $live  = ($_POST['how'] ?? '') === 'live' && count($media) === 1 && strpos((string) get_post_mime_type($media[0]), 'video/') === 0;
        $added = self::add((int) $claim->id, $media, $live);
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
        $got    = !empty($s['received_at']) && $s['received_at'] >= $s['asked_at'];
        $full   = count((array) $s['media']) >= self::MAX_FILES;
        $prompt = self::PROMPTS[$s['prompt'] ?? ''][0] ?? self::PROMPTS['touch'][0];
        $body   = $error !== '' ? '<p class="err" role="alert">' . esc_html($error) . '</p>' : '';
        if ($got) {
            $body .= '<p>Thank you, we have it. Our team will finish checking your claim and email you.</p>';
            if (!$full) $body .= '<details' . ($error !== '' ? ' open' : '') . '><summary>Film it again</summary>' . self::form($prompt) . '</details>';
            self::page('Got it', $body, $item);
            return;
        }
        $body .= '<ol><li>Write <b class="num">' . $id . '</b> on a piece of paper.</li><li>Put it beside the damage.</li><li>Film both for a few seconds.</li></ol>' . self::form($prompt);
        self::page('One quick video', $body, $item);
    }

    private static function form($prompt) {
        return '<form method="post" enctype="multipart/form-data" data-prompt="' . esc_html($prompt) . '">'
            . '<button type="button" class="btn open">Open my camera</button>'
            . '<div class="alt"><p class="why"></p>'
            . '<label class="btn line"><input type="file" name="video" accept="video/*" capture="environment"><span>Film with my phone\'s camera</span></label>'
            . '<label class="btn line"><input type="file" name="photos[]" accept="image/*" capture="environment"><span>Take a photo instead</span></label>'
            . '<button type="submit" class="btn go" hidden>Send</button></div>'
            . '<button type="button" class="lib">Camera not opening?</button></form>';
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
.btn{display:block;width:100%;min-height:54px;margin:0 0 12px;border:0;border-radius:999px;background:#111;color:#fff;font:600 17px/54px Inter,-apple-system,sans-serif;text-align:center;cursor:pointer;position:relative}.btn[hidden]{display:none}.btn:disabled{opacity:.6}
.btn.line{background:#fff;color:#111;box-shadow:inset 0 0 0 1.5px #111}.btn input{position:absolute;inset:0;width:100%;height:100%;opacity:0;cursor:pointer}.btn:focus-visible,.btn:focus-within,.lib:focus-visible{outline:3px solid #E4002B;outline-offset:3px}
.btn.has{background:#E9F7EF;color:#146C43;box-shadow:none}.btn.go{background:#E4002B}.lib{display:block;margin:4px auto 0;padding:12px;border:0;background:none;color:#4A4A4A;font:400 15px/1.4 Inter,-apple-system,sans-serif;text-decoration:underline;cursor:pointer}
.alt{display:none}.js .alt.on{display:block}.why:empty{display:none}.why{color:#4A4A4A;font-size:15px}
.cam{position:fixed;inset:0;z-index:9;background:#111;color:#fff;display:flex;flex-direction:column}.cam video{flex:1;min-height:0;width:100%;object-fit:cover;background:#000}
.say{position:absolute;left:16px;right:16px;top:calc(16px + env(safe-area-inset-top));margin:0;padding:14px 18px;border-radius:16px;background:rgba(17,17,17,.82);font:600 19px/1.35 Inter,-apple-system,sans-serif;text-align:center}.say.now{background:#E4002B}
.bar{padding:16px 20px calc(18px + env(safe-area-inset-bottom));background:#111}.bar .btn{margin:0 0 10px}.bar .btn.line{background:transparent;color:#fff;box-shadow:inset 0 0 0 1.5px #fff}.bar .rec{background:#E4002B}.time{height:6px;border-radius:3px;background:#444;overflow:hidden;margin:0 0 14px}.time i{display:block;height:100%;width:100%;background:#fff;transform:scaleX(0);transform-origin:left}
.err{background:#FFE9EC;color:#B80023;border-radius:12px;padding:12px 16px}summary{cursor:pointer;text-decoration:underline;margin:18px 0 14px}
</style></head><body><main>
<img class="logo" src="<?php echo esc_url(GWARR_Email::WORDMARK); ?>" alt="GALADO" width="120">
<div class="card"><h1><?php echo esc_html($title); ?></h1>
<?php if ($item !== ''): ?><p class="item"><?php echo esc_html($item); ?></p><?php endif; ?>
<?php echo $body; // built and escaped above ?>
</div></main>
<script>
document.documentElement.className='js';
(function(){
var SECONDS=8,ASK_AT=3;
function el(tag,cls,text){var e=document.createElement(tag);if(cls)e.className=cls;if(text)e.textContent=text;if(tag==='button')e.type='button';return e}
document.querySelectorAll('form').forEach(function(f){
  var open=f.querySelector('.open'),alt=f.querySelector('.alt'),why=f.querySelector('.why'),lib=f.querySelector('.lib'),go=f.querySelector('.go'),files=f.querySelectorAll('input[type=file]');
  function fallback(text){why.textContent=text||'';alt.classList.add('on');lib.hidden=true;lib.style.display='none'}
  lib.addEventListener('click',function(){fallback('If you opened this inside a mail app, opening the link in Safari or Chrome often helps. Or use one of these:')});
  files.forEach(function(i){var t=i.nextElementSibling,was=t.textContent;i.addEventListener('change',function(){var has=i.files.length>0;t.textContent=has?(i.name==='video'?'Video ready':'Photo ready'):was;i.parentNode.classList.toggle('has',has);go.hidden=!Array.prototype.some.call(files,function(x){return x.files.length})})});
  f.addEventListener('submit',function(){go.disabled=true;go.textContent='Sending, please wait'});
  var can=navigator.mediaDevices&&navigator.mediaDevices.getUserMedia&&window.MediaRecorder;
  if(!can){open.hidden=true;fallback('');return}
  open.addEventListener('click',function(){
    open.disabled=true;
    navigator.mediaDevices.getUserMedia({audio:false,video:{facingMode:'environment',width:{ideal:1280},height:{ideal:720}}}).then(function(s){open.disabled=false;camera(s)},function(){open.disabled=false;fallback('The camera did not open here. Allow the camera and try again, or use one of these:')});
  });
  function camera(stream){
    var cam=el('div','cam'),v=el('video'),say=el('p','say','Show the damage and the number together'),bar=el('div','bar'),time=el('div','time'),fill=el('i'),main=el('button','btn rec','Start filming'),back=el('button','btn line','Cancel');
    cam.setAttribute('role','dialog');cam.setAttribute('aria-label','Camera');say.setAttribute('aria-live','assertive');
    v.muted=true;v.playsInline=true;v.setAttribute('playsinline','');v.srcObject=stream;time.appendChild(fill);bar.append(time,main,back);cam.append(v,say,bar);document.body.appendChild(cam);document.body.style.overflow='hidden';v.play().catch(function(){});main.focus();
    var rec=null,tick=null,clip=null,url='';
    function close(){clearInterval(tick);if(rec&&rec.state!=='inactive'){rec.onstop=null;rec.stop()}stream.getTracks().forEach(function(t){t.stop()});if(url)URL.revokeObjectURL(url);cam.remove();document.body.style.overflow='';open.focus()}
    function ready(){clip=null;v.controls=false;v.loop=false;if(url){URL.revokeObjectURL(url);url=''}v.removeAttribute('src');v.srcObject=stream;v.play().catch(function(){});say.className='say';say.hidden=false;say.textContent='Show the damage and the number together';fill.style.transform='scaleX(0)';main.hidden=false;main.disabled=false;main.textContent='Start filming';main.onclick=film;back.textContent='Cancel';back.onclick=close;back.hidden=false}
    function film(){
      var type=['video/mp4;codecs=avc1.42E01E','video/mp4','video/webm;codecs=vp9','video/webm;codecs=vp8','video/webm'].filter(function(t){return MediaRecorder.isTypeSupported(t)})[0],parts=[],from=Date.now();
      try{rec=new MediaRecorder(stream,type?{mimeType:type,videoBitsPerSecond:2500000}:{videoBitsPerSecond:2500000})}catch(e){close();fallback('Filming did not start on this phone. Please use one of these:');return}
      rec.ondataavailable=function(e){if(e.data&&e.data.size)parts.push(e.data)};
      rec.onstop=function(){clearInterval(tick);clip=new Blob(parts,{type:(rec.mimeType||type||'video/mp4').split(';')[0]});if(!clip.size){ready();return}review()};
      rec.start(500);main.hidden=true;back.hidden=true;say.textContent='Filming. Move slowly around the damage';
      tick=setInterval(function(){var t=(Date.now()-from)/1000;fill.style.transform='scaleX('+Math.min(1,t/SECONDS)+')';if(t>=ASK_AT&&!say.classList.contains('now')){say.className='say now';say.textContent=f.dataset.prompt}if(t>=SECONDS&&rec.state!=='inactive')rec.stop()},100);
    }
    function review(){url=URL.createObjectURL(clip);v.srcObject=null;v.src=url;v.loop=true;v.play().catch(function(){});say.className='say';say.textContent='Can you see the damage and the number?';main.hidden=false;main.textContent='Yes, send it';main.onclick=send;back.hidden=false;back.textContent='Film again';back.onclick=ready}
    function send(){
      main.disabled=true;back.hidden=true;main.textContent='Sending, please wait';
      var d=new FormData(),x=new XMLHttpRequest();d.append('how','live');d.append('video',clip,'live.'+(clip.type.indexOf('webm')>0?'webm':'mp4'));
      x.open('POST',location.href);x.timeout=120000;x.ontimeout=function(){bad('That took too long. Check your signal and try again.')};x.setRequestHeader('Accept','application/json');
      x.upload.onprogress=function(e){if(e.lengthComputable)fill.style.transform='scaleX('+e.loaded/e.total+')'};fill.style.transform='scaleX(0)';
      function bad(t){say.textContent=t;main.disabled=false;main.textContent='Send again';back.hidden=false}
      x.onerror=function(){bad('That did not send. Check your signal and try again.')};
      x.onload=function(){var j=null;try{j=JSON.parse(x.responseText)}catch(e){}if(j&&j.ok){location.replace(location.href)}else bad(j&&j.error?j.error:'That did not send. Please try again.')};
      x.send(d);
    }
    stream.getVideoTracks()[0].addEventListener('ended',function(){if(cam.isConnected&&!clip){close();fallback('The camera stopped. Please try again, or use one of these:')}});
    ready();
  }
});
})();
</script>
<noscript><style>.alt{display:block}.open,.lib{display:none}.btn.go[hidden]{display:block}</style></noscript>
</body></html><?php
    }
}
