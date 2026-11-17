<?php
/*
 * Enrol in a free course: /academy/enroll.php?course=<slug>. A signed-out
 * visitor is sent to sign in first and comes back here. The database decides
 * whether the course may be entered without payment; a priced or closed
 * course is refused there, and a priced one is sent to checkout instead.
 */
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';

private_page_headers();
renew_session();
$student = require_student();
$slug = is_string($_GET['course'] ?? null) ? $_GET['course'] : '';
try {
    $course = preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $slug) ? find_course($slug) : null;
    $access = $course ? student_access($student) : [];
} catch (SupabaseError) {
    $course = null;
    $access = [];
}
if ($course === null) {
    not_found_page('We could not find that course.');
}
if (isset($access[$course['id']])) {
    header('Location: /academy/learn.php?course=' . rawurlencode($course['slug']), true, 303);
    exit;
}
if ($course['price_minor'] !== null) {
    header('Location: /academy/checkout.php?course=' . rawurlencode($course['slug']), true, 303);
    exit;
}

$error = null;
if (form_posted($student)) {
    try {
        db('rpc/self_enroll', ['method' => 'POST', 'token' => $student['token'], 'body' => ['p_course_id' => $course['id']]]);
        header('Location: /academy/learn.php?course=' . rawurlencode($course['slug']), true, 303);
        exit;
    } catch (SupabaseError) {
        $error = "We couldn't complete your enrolment. Check that the course is open and try again.";
    }
}

academy_page_start(['section' => 'learning', 'student' => $student, 'title' => 'Enrol in ' . $course['title'] . ' | Ostento Academy']);
?>
    <main id="main" class="standalone-main">
        <section class="section academy-page">
            <div class="container">
                <a class="back-link" href="<?= h(course_url($course)) ?>"><span aria-hidden="true">&larr;</span> <?= h($course['title']) ?></a>
                <div class="enrol-confirm panel">
                    <img src="<?= h(cover_url($course['cover'])) ?>" alt="" width="1536" height="1024" decoding="async">
                    <div>
                        <span class="work-card__tag"><?= course_label($course) ?></span>
                        <h1 class="academy-title"><?= h($course['title']) ?></h1>
                        <p class="lede"><?= h($course['summary']) ?></p>
<?php if (!$course['enrollment_open']): ?>
                        <p class="form-message">Enrolment for this course opens soon.</p>
<?php else: ?>
                        <p>This course is free. <?= $course['access_days'] ? 'You will have access for ' . (int) $course['access_days'] . ' days.' : 'Your access does not expire.' ?></p>
<?php if ($error): ?>
                        <p class="form-message form-message--error" role="alert"><?= h($error) ?></p>
<?php endif; ?>
                        <form method="post">
                            <?= form_field($student) ?>
                            <button class="btn btn--primary btn--lg" type="submit">Enrol at no cost</button>
                        </form>
<?php endif; ?>
                    </div>
                </div>
            </div>
        </section>
    </main>
<?php
academy_page_end();
