<?php
/*
 * Cloudflare Stream calls this when an uploaded video changes state. Set it
 * as the Stream webhook: https://ostentomedia-agency.com/academy/api/stream-webhook.php
 *
 * No origin check: this is not a browser request. Stream's signature is the
 * only thing that authorises it, so it is verified before the body is read.
 */
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    json_response(['error' => 'Method not allowed.'], 405);
}
if (!has_service_key()) {
    json_response(['error' => 'Not configured.'], 503);
}
$raw = (string) file_get_contents('php://input', false, null, 0, 262144);
if (!stream_verify_webhook($_SERVER['HTTP_WEBHOOK_SIGNATURE'] ?? null, $raw)) {
    json_response(['error' => 'Invalid signature.'], 401);
}
$event = json_decode($raw, true);
$uid = is_array($event) && is_string($event['uid'] ?? null) ? $event['uid'] : '';
if ($uid === '' || !preg_match('/^[a-zA-Z0-9]{8,64}$/', $uid)) {
    json_response(['ok' => true, 'ignored' => true]);
}
try {
    db('rpc/record_video_asset', ['service' => true, 'method' => 'POST', 'body' => [
        'p_lesson_id' => valid_uuid($event['meta']['lessonId'] ?? null),
        'p_provider' => VIDEO_PROVIDER,
        'p_provider_asset_id' => $uid,
        'p_protection' => 'signed',
        'p_ready' => ($event['readyToStream'] ?? false) === true || ($event['status']['state'] ?? '') === 'ready',
    ]]);
} catch (SupabaseError) {
    // A failure asks Stream to retry, which is what we want.
    error_log('Could not record video asset ' . $uid);
    json_response(['error' => 'Not recorded.'], 500);
}
json_response(['ok' => true]);
