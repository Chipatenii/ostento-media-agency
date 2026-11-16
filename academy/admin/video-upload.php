<?php
/*
 * Gives the administrator's browser a one-time Cloudflare Stream upload
 * address for one lesson (assets/js/academy-admin.js). The video itself goes
 * straight from the browser to Stream, never through this hosting.
 */
declare(strict_types=1);
require __DIR__ . '/../lib/admin.php';

guard_json_request('POST');
renew_session();
$admin = current_student();
if ($admin === null || ($admin['profile']['role'] ?? '') !== 'admin') {
    json_response(['error' => 'Administrators only.'], 403);
}
try {
    $body = read_json_body();
    if (!hash_equals(form_token($admin), is_string($body['csrf'] ?? null) ? $body['csrf'] : '')) {
        json_response(['error' => 'This page has expired. Reload it and try again.'], 403);
    }
    if (!video_configured()) {
        json_response(['error' => 'Video hosting is not set up yet. Add the Cloudflare Stream settings first.'], 503);
    }
    $lessonId = valid_uuid($body['lesson_id'] ?? null);
    // Only a lesson the administrator can see in the database gets an upload.
    if (!$lessonId || !admin_read('lessons?select=id&id=eq.' . $lessonId, $admin)) {
        throw new InputError('That lesson does not exist.');
    }
    json_response(['upload_url' => stream_create_upload($lessonId)]);
} catch (InputError $error) {
    json_response(['error' => $error->getMessage()], 400);
} catch (SupabaseError $error) {
    json_response(['error' => admin_error($error)], 400);
}
