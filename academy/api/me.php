<?php
/*
 * Who is signed in, for the Academy bar and the "continue learning" state on
 * public pages (assets/js/academy-ui.js). Public pages are cached and never
 * print the student themselves, so they ask here after loading.
 *
 * GET only, never cached. The cookies are SameSite=Lax and the response has
 * no CORS headers, so another site can neither send them nor read this.
 */
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    json_response(['error' => 'Method not allowed.'], 405);
}
if (($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin') === 'cross-site') {
    json_response(['error' => 'Not available.'], 403);
}
header('Vary: Cookie');

renew_session();
$student = current_student();
if ($student === null) {
    json_response(['signed_in' => false]);
}

$courses = [];
try {
    $access = student_access($student);
    if ($access) {
        $lessons = student_lessons($student);
        $progress = student_progress($student);
        foreach (catalogue() as $course) {
            if (!isset($access[$course['id']])) {
                continue;
            }
            $own = array_values(array_filter($lessons, fn ($l) => $l['course_id'] === $course['id']));
            $state = course_progress($own, $progress);
            $courses[$course['slug']] = [
                'percent' => $state['percent'],
                'done' => $state['done'],
                'total' => $state['total'],
                'complete' => $state['complete'],
                'started' => $state['started'],
                'url' => $state['next'] ? lesson_url($course, $state['next']) : '/academy/dashboard.php',
            ];
        }
    }
} catch (SupabaseError) {
    // The bar still shows the student; course states are simply left out.
}

json_response([
    'signed_in' => true,
    'first_name' => first_name($student),
    'initials' => initials($student),
    'admin' => ($student['profile']['role'] ?? '') === 'admin',
    'courses' => (object) $courses,
]);
