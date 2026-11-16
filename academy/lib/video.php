<?php
/*
 * Lesson video on Cloudflare Stream, ported from the original Academy.
 *
 * - Upload: the console asks Stream for a one-time upload address and the
 *   administrator's browser sends the file straight to Stream. The file never
 *   passes through this hosting.
 * - Ready: Stream calls api/stream-webhook.php, signed with a shared secret,
 *   and the video is attached to its lesson in the database.
 * - Playback: only after the database's lesson_playback has confirmed the
 *   student's access does api/playback.php sign a two-hour token. Videos are
 *   uploaded with signed URLs required, so the token is the only way in, and
 *   it never authorises a download.
 */
declare(strict_types=1);

const PLAYBACK_TTL_SECONDS = 2 * 60 * 60;
const WEBHOOK_MAX_AGE_SECONDS = 5 * 60;
const VIDEO_PROVIDER = 'cloudflare-stream';

function video_configured(): bool
{
    foreach (['CLOUDFLARE_ACCOUNT_ID', 'CLOUDFLARE_STREAM_API_TOKEN', 'CLOUDFLARE_STREAM_KEY_ID',
                 'CLOUDFLARE_STREAM_KEY_PEM', 'CLOUDFLARE_STREAM_CUSTOMER_CODE'] as $name) {
        if (setting($name) === '') {
            return false;
        }
    }
    return true;
}

function base64url(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

/** A one-time address the administrator's browser uploads one video to. */
function stream_create_upload(string $lessonId): string
{
    $api = setting('CLOUDFLARE_API_BASE') ?: 'https://api.cloudflare.com/client/v4';
    [$status, $body] = supabase_http('POST', $api . '/accounts/' . rawurlencode(setting('CLOUDFLARE_ACCOUNT_ID')) . '/stream/direct_upload',
        ['Authorization' => 'Bearer ' . setting('CLOUDFLARE_STREAM_API_TOKEN'), 'Content-Type' => 'application/json'],
        [
            'maxDurationSeconds' => 3 * 60 * 60,
            // Without this anyone holding the video id could watch it.
            'requireSignedURLs' => true,
            // Comes back on the webhook, which is how the video finds its lesson.
            'meta' => ['lessonId' => $lessonId],
            'expiry' => gmdate('Y-m-d\TH:i:s\Z', time() + 30 * 60),
        ]);
    $url = is_array($body) ? ($body['result']['uploadURL'] ?? '') : '';
    if ($status < 200 || $status >= 300 || empty($body['success']) || !is_string($url) || !str_starts_with($url, 'https://')) {
        $message = is_array($body) ? ($body['errors'][0]['message'] ?? '') : '';
        throw new InputError('Cloudflare Stream refused the upload' . ($message ? ': ' . $message : '.'));
    }
    return $url;
}

/** @return array{embed_url:string,expires_in:int} */
function stream_sign_playback(string $videoId): array
{
    $pem = setting('CLOUDFLARE_STREAM_KEY_PEM');
    // Cloudflare hands the signing key back base64-encoded.
    $pem = str_contains($pem, 'BEGIN') ? $pem : (string) base64_decode($pem, true);
    $key = openssl_pkey_get_private($pem);
    if ($key === false) {
        throw new RuntimeException('The Stream signing key could not be read.');
    }
    $now = time();
    $header = base64url(json_encode(['alg' => 'RS256', 'kid' => setting('CLOUDFLARE_STREAM_KEY_ID'), 'typ' => 'JWT']));
    $payload = base64url(json_encode([
        'sub' => $videoId,
        'kid' => setting('CLOUDFLARE_STREAM_KEY_ID'),
        'nbf' => $now - 30,
        'exp' => $now + PLAYBACK_TTL_SECONDS,
        'downloadable' => false,
    ]));
    if (!openssl_sign($header . '.' . $payload, $signature, $key, OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('The playback token could not be signed.');
    }
    $token = $header . '.' . $payload . '.' . base64url($signature);
    // With signed delivery the token takes the video id's place in the address.
    return [
        'embed_url' => 'https://customer-' . rawurlencode(setting('CLOUDFLARE_STREAM_CUSTOMER_CODE')) . '.cloudflarestream.com/' . $token . '/iframe',
        'expires_in' => PLAYBACK_TTL_SECONDS,
    ];
}

/* Stream signs each webhook as "time=<unix>,sig1=<hex hmac>" over "<time>.<body>".
   An old delivery is refused even with a valid signature, so it cannot be replayed. */
function stream_verify_webhook(?string $header, string $raw): bool
{
    $secret = setting('CLOUDFLARE_STREAM_WEBHOOK_SECRET');
    if ($secret === '' || !$header) {
        return false;
    }
    $parts = [];
    foreach (explode(',', $header) as $pair) {
        [$k, $v] = array_pad(explode('=', trim($pair), 2), 2, '');
        $parts[$k] = $v;
    }
    $time = ctype_digit($parts['time'] ?? '') ? (int) $parts['time'] : 0;
    $sent = $parts['sig1'] ?? '';
    if ($time === 0 || $sent === '' || abs(time() - $time) > WEBHOOK_MAX_AGE_SECONDS) {
        return false;
    }
    return hash_equals(hash_hmac('sha256', $time . '.' . $raw, $secret), $sent);
}

/* The lesson's video area. academy-lesson.js asks api/playback.php for a
   token and puts the player in; without JS it says so. */
function render_lesson_video(array $lesson): void
{
    ?>
                        <div class="lesson-video" data-video-lesson="<?= h($lesson['id']) ?>">
                            <p class="lesson-video__status" role="status">Loading the lesson video&hellip;</p>
                            <noscript><p class="lesson-video__status">Turn on JavaScript to watch this lesson&rsquo;s video.</p></noscript>
                        </div>
    <?php
}
