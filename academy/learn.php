<?php
/*
 * One lesson for an enrolled student: /academy/learn.php?course=<slug>&lesson=<id>.
 * The database returns the lesson only while the student has access to the
 * course, so this page never decides access itself.
 */
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';

private_page_headers();
renew_session();
$student = require_student();
$slug = is_string($_GET['course'] ?? null) ? $_GET['course'] : '';
$lessonId = valid_uuid($_GET['lesson'] ?? null);

try {
    $course = preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $slug) ? find_course($slug) : null;
    if ($course === null) {
        not_found_page('We could not find that course.');
    }
    $lessons = student_lessons($student, $course['id']);
} catch (SupabaseError) {
    not_found_page('This lesson could not be loaded right now. Please try again in a few minutes.');
}

if (!$lessons) {
    // No lessons visible: either no access, or nothing published yet.
    $access = [];
    try {
        $access = student_access($student);
    } catch (SupabaseError) {
    }
    academy_page_start(['section' => 'learning', 'student' => $student, 'title' => $course['title'] . ' | Ostento Academy']);
    ?>
    <main id="main" class="standalone-main">
        <section class="section">
            <div class="container">
                <div class="sec-head">
<?php if (isset($access[$course['id']])): ?>
                    <h1 class="sec-title">Your lessons are being prepared.</h1>
                    <p>You are enrolled in <?= h($course['title']) ?>. Lessons will appear here as soon as they are published.</p>
<?php else: ?>
                    <h1 class="sec-title">Enrol to start learning.</h1>
                    <p>The lessons in <?= h($course['title']) ?> open once you are enrolled.</p>
<?php endif; ?>
                </div>
                <div class="hero__actions">
                    <a class="btn btn--primary btn--lg" href="<?= h(course_url($course)) ?>">See the course</a>
                    <a class="btn btn--secondary btn--lg" href="/academy/dashboard.php">My learning</a>
                </div>
            </div>
        </section>
    </main>
    <?php
    academy_page_end();
    exit;
}

$index = 0;
foreach ($lessons as $i => $l) {
    if ($l['id'] === $lessonId) {
        $index = $i;
    }
}
if ($lessonId && $lessons[$index]['id'] !== $lessonId) {
    not_found_page('That lesson is not part of this course, or is not published yet.');
}
$lesson = $lessons[$index];
$nextLesson = $lessons[$index + 1] ?? null;
$prevLesson = $lessons[$index - 1] ?? null;
$here = lesson_url($course, $lesson);
$error = null;

try {
    $allProgress = student_progress($student);
} catch (SupabaseError) {
    $allProgress = [];
}
$progress = $allProgress[$lesson['id']] ?? null;
$completed = !empty($progress['completed_at']);

if (form_posted($student)) {
    // The checklist must be finished before a lesson can be completed.
    $ticked = is_array($_POST['check'] ?? null) ? array_map('intval', array_keys($_POST['check'])) : [];
    $all = count($lesson['checklist']) === 0
        || count(array_intersect(range(0, count($lesson['checklist']) - 1), $ticked)) === count($lesson['checklist']);
    if (!$all) {
        $error = 'Tick every item in the Practise checklist to complete this lesson.';
    } else {
        try {
            db('rpc/save_lesson_progress', ['method' => 'POST', 'token' => $student['token'], 'body' => [
                'p_lesson_id' => $lesson['id'], 'p_checklist_done' => array_fill(0, count($lesson['checklist']), true),
            ]]);
            $result = db('rpc/complete_lesson', ['method' => 'POST', 'token' => $student['token'],
                'body' => ['p_lesson_id' => $lesson['id']]]);
            $certificate = valid_uuid($result['certificate_id'] ?? null);
            header('Location: ' . $here . '&done=1' . ($certificate ? '&certificate=' . $certificate : ''), true, 303);
            exit;
        } catch (SupabaseError) {
            $error = "Your progress couldn't be saved. Check your course access and try again.";
        }
    }
}
$certificateId = valid_uuid($_GET['certificate'] ?? null);
$checked = $completed ? array_fill(0, count($lesson['checklist']), true) : ($progress['checklist_done'] ?? []);

academy_page_start(['section' => 'learning', 'student' => $student, 'title' => $lesson['title'] . ' | ' . $course['title'] . ' | Ostento Academy', 'noscript_css' => LESSON_NOSCRIPT_CSS]);
?>
    <main id="main" class="standalone-main">
        <section class="section academy-page">
            <div class="container">
                <nav class="breadcrumb" aria-label="Breadcrumb">
                    <ol>
                        <li><a href="/academy/dashboard.php">My learning</a></li>
                        <li><a href="<?= h(course_url($course)) ?>"><?= h($course['title']) ?></a></li>
                        <li><span aria-current="page">Lesson <?= $index + 1 ?></span></li>
                    </ol>
                </nav>
<?php if ($certificateId): ?>
                <p class="form-message" role="status">Course complete. <a href="/academy/certificate.php?id=<?= h($certificateId) ?>">View your certificate</a></p>
<?php elseif (isset($_GET['done'])): ?>
                <p class="form-message" role="status">Lesson complete.<?= $nextLesson ? ' On to the next one when you are ready.' : '' ?></p>
<?php endif; ?>
                <div class="lesson-layout">
                    <article class="lesson-detail">
                        <p class="work-card__tag"><?= h($lesson['module_title']) ?> &middot; Lesson <?= $index + 1 ?> of <?= count($lessons) ?></p>
                        <h1 class="academy-title"><?= h($lesson['title']) ?></h1>
                        <p class="lede"><?= h($lesson['outcome']) ?></p>
<?php if (!empty($lesson['video_asset_id'])): ?>
<?php render_lesson_video($lesson); ?>
<?php endif; ?>
<?php
ob_start();
?>
                            <form method="post" action="<?= h($here) ?>" class="lesson-complete" data-lesson="<?= h($lesson['id']) ?>">
                                <?= form_field($student) ?>
<?php if ($lesson['checklist']): ?>
                                <fieldset class="lesson-checks">
                                    <legend>Check your work</legend>
<?php foreach ($lesson['checklist'] as $i => $item): ?>
                                    <label><input type="checkbox" name="check[<?= $i ?>]" value="1"<?= !empty($checked[$i]) ? ' checked' : '' ?><?= $completed ? ' disabled' : '' ?>><span><?= h($item) ?></span></label>
<?php endforeach; ?>
                                </fieldset>
                                <p class="form-note">Tick each item after trying the exercise, then mark the lesson complete. Your ticks are saved as you go.</p>
<?php endif; ?>
<?php if ($error): ?>
                                <p class="form-message form-message--error" role="alert"><?= h($error) ?></p>
<?php endif; ?>
<?php if ($completed): ?>
                                <p class="lesson-done">Lesson complete</p>
<?php else: ?>
                                <button class="btn btn--primary btn--lg" type="submit">Mark lesson complete</button>
<?php endif; ?>
                            </form>
<?php
render_lesson_tabs($lesson, (string) ob_get_clean());
?>
                        <nav class="lesson-pager" aria-label="Lessons">
<?php if ($prevLesson): ?>
                            <a class="lesson-pager__link" href="<?= h(lesson_url($course, $prevLesson)) ?>" rel="prev"><span><?= icon('back') ?> Previous</span><strong><?= h($prevLesson['title']) ?></strong></a>
<?php else: ?>
                            <span></span>
<?php endif; ?>
<?php if ($nextLesson): ?>
                            <a class="lesson-pager__link lesson-pager__link--next" href="<?= h(lesson_url($course, $nextLesson)) ?>" rel="next"><span>Next lesson <?= icon('arrow') ?></span><strong><?= h($nextLesson['title']) ?></strong></a>
<?php else: ?>
                            <a class="lesson-pager__link lesson-pager__link--next" href="/academy/dashboard.php"><span>Finished here <?= icon('arrow') ?></span><strong>Back to my learning</strong></a>
<?php endif; ?>
                        </nav>
                    </article>
<?php render_lesson_aside($lesson, fn () => render_course_contents($course, $lessons, $allProgress, $lesson['id'])); ?>
                </div>
            </div>
        </section>
    </main>
<?php
academy_page_end(['assets/js/academy-lesson.js']);
