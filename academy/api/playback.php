<?php
/*
 * A short-lived player address for one lesson's video. The database decides:
 * lesson_playback re-runs the same access rules that guard the lesson, so a
 * token is only ever signed for a student it has already let in.
 */
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';

guard_json_request('POST');
renew_session();
$student = current_student();
if ($student === null) {
    json_response(['error' => 'Please sign in to watch this lesson.'], 401);
}
if (!video_configured()) {
    json_response(['error' => 'Video is not available yet.'], 503);
}
try {
    $lessonId = valid_uuid(read_json_body()['lesson_id'] ?? null);
    if (!$lessonId) {
        throw new InputError('This lesson could not be found.');
    }
    $asset = db('rpc/lesson_playback', ['method' => 'POST', 'token' => $student['token'], 'body' => ['p_lesson_id' => $lessonId]]);
} catch (InputError | SupabaseError) {
    json_response(['error' => "This lesson's video is not available for your account."], 403);
}
if (empty($asset['provider_asset_id'])) {
    json_response(['error' => 'This lesson has no video.'], 404);
}
if (empty($asset['ready'])) {
    json_response(['error' => 'This video is still being prepared. Try again shortly.'], 409);
}
if (($asset['provider'] ?? '') !== VIDEO_PROVIDER) {
    json_response(['error' => 'Video is not available yet.'], 503);
}
try {
    json_response(stream_sign_playback((string) $asset['provider_asset_id']));
} catch (RuntimeException $error) {
    error_log('Academy playback: ' . $error->getMessage());
    json_response(['error' => 'Video is not available yet.'], 503);
}
