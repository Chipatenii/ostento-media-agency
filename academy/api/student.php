<?php
/* Saves the signed-in student's name and contact number (academy/account.php). */
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';

guard_json_request('POST');
renew_session();
$student = current_student();
if ($student === null) {
    json_response(['error' => 'Please sign in again.'], 401);
}
try {
    $profile = valid_profile(read_json_body());
    // Row level security limits this update to the student's own profile.
    db('profiles?id=eq.' . rawurlencode($student['user']['id']), [
        'token' => $student['token'],
        'method' => 'PATCH',
        'body' => $profile,
    ]);
    json_response(['ok' => true, 'message' => 'Your contact details are saved.']);
} catch (InputError $error) {
    json_response(['error' => $error->getMessage()], 400);
} catch (SupabaseError) {
    json_response(['error' => 'Check your name and contact number, then try again.'], 400);
}
