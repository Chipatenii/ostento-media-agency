<?php
/*
 * Saves a half-finished checklist as the student ticks it (academy-lesson.js).
 * It can never complete a lesson or issue a certificate; only the "Mark
 * lesson complete" form on learn.php does that, through complete_lesson.
 */
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';

guard_json_request('POST');
renew_session();
$student = current_student();
if ($student === null) {
    json_response(['error' => 'Please sign in again to save your progress.'], 401);
}
try {
    $body = read_json_body();
    $lessonId = valid_uuid($body['lesson_id'] ?? null);
    $checks = $body['checklist_done'] ?? null;
    if (!$lessonId || !is_array($checks) || count($checks) > 200 || array_filter($checks, fn ($c) => !is_bool($c))) {
        throw new InputError("Your progress couldn't be saved.");
    }
    $result = db('rpc/save_lesson_progress', ['method' => 'POST', 'token' => $student['token'],
        'body' => ['p_lesson_id' => $lessonId, 'p_checklist_done' => array_values($checks)]]);
    json_response(['ok' => true, 'practice_done' => (bool) ($result['practice_done'] ?? false)]);
} catch (InputError | SupabaseError) {
    json_response(['error' => "Your progress couldn't be saved."], 400);
}
