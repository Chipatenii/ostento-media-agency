<?php
/* My learning: the courses a student can access, their progress, and reviews. */
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';

private_page_headers();
renew_session();
$student = require_student();
$error = null;
try {
    $access = student_access($student);
    $lessons = $access ? student_lessons($student) : [];
    $progress = $access ? student_progress($student) : [];
    $reviews = $access ? student_reviews($student) : [];
    $courses = [];
    foreach (catalogue() as $course) {
        if (isset($access[$course['id']])) {
            $courses[] = $course;
        }
    }
} catch (SupabaseError) {
    [$access, $lessons, $progress, $reviews, $courses] = [[], [], [], [], []];
    $error = 'Your courses could not be loaded right now. Please try again in a few minutes.';
}
$notice = match ($_GET['notice'] ?? '') {
    'enrolled' => 'You are enrolled. Your first lesson is below.',
    'review' => 'Thank you. Your review will appear on the site once it is approved.',
    default => null,
};
$firstName = explode(' ', trim((string) $student['profile']['full_name']))[0];

academy_page_start(['title' => 'My learning | Ostento Academy']);
?>
    <main id="main" class="standalone-main">
        <section class="section academy-page">
            <div class="container">
                <div class="dashboard-head">
                    <div>
                        <p class="work-card__tag">My learning</p>
                        <h1 class="academy-title">Keep going, <?= h($firstName) ?>.</h1>
                        <p class="lede">A little progress today is a good place to start.</p>
                    </div>
                    <div class="student-number">
                        <span>Student number</span>
                        <strong><?= h($student['profile']['student_number'] ?? '') ?></strong>
                    </div>
                </div>
<?php if ($error): ?>
                <p class="form-message form-message--error" role="alert"><?= h($error) ?></p>
<?php elseif ($notice): ?>
                <p class="form-message" role="status"><?= h($notice) ?></p>
<?php endif; ?>
                <div class="dashboard-grid">
                    <div class="dashboard-courses">
<?php if (!$courses && !$error): ?>
                        <div class="panel dashboard-empty">
                            <h2>Your next chapter is waiting.</h2>
                            <p>The courses you enrol in will appear here. Explore the course outlines to find your starting point.</p>
                            <a class="btn btn--primary" href="/academy.html#courses">Find your course</a>
                        </div>
<?php endif; ?>
<?php foreach ($courses as $course):
    $courseLessons = array_values(array_filter($lessons, fn ($l) => $l['course_id'] === $course['id']));
    $required = array_values(array_filter($courseLessons, fn ($l) => !empty($l['is_required'])));
    $done = count(array_filter($required, fn ($l) => !empty($progress[$l['id']]['completed_at'])));
    $percent = $required ? (int) round($done / count($required) * 100) : 0;
    $next = null;
    foreach ($courseLessons as $l) {
        if (empty($progress[$l['id']]['completed_at'])) {
            $next = $l;
            break;
        }
    }
    $next ??= $courseLessons[0] ?? null;
    $row = $access[$course['id']];
    $review = $reviews[$course['id']] ?? null;
?>
                        <article class="panel learning-card">
                            <img src="<?= h(cover_url($course['cover'])) ?>" alt="" width="330" height="220" loading="lazy" decoding="async">
                            <div class="learning-card__body">
                                <span class="work-card__tag"><?= course_label($course) ?></span>
                                <h2><?= h($course['title']) ?></h2>
                                <p class="form-note"><?= $row['access_source'] === 'subscription' ? 'Included in your membership' : 'Your course enrolment' ?><?= $row['expires_at'] ? ' &middot; Access until ' . h(lusaka_date($row['expires_at'])) : '' ?></p>
                                <p><?= $required ? $done . ' of ' . count($required) . ' required lessons complete' : 'Your lessons are being prepared.' ?></p>
                                <div class="progress" role="progressbar" aria-label="<?= h($course['title']) ?> progress" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $percent ?>"><span style="width: <?= $percent ?>%"></span></div>
                                <div class="learning-card__actions">
<?php if ($next): ?>
                                    <a class="btn btn--primary" href="<?= h(lesson_url($course, $next)) ?>"><?= $percent === 100 ? 'Revisit your learning' : ($done ? 'Continue learning' : 'Start learning') ?></a>
<?php endif; ?>
<?php if ($percent === 100): ?>
                                    <a class="studio-text-link" href="/academy/certificates.php">Your certificate <span aria-hidden="true">&rarr;</span></a>
<?php endif; ?>
                                </div>
                                <details class="review-box">
                                    <summary><?= $review ? 'Your review' . ($review['status'] === 'pending' ? ' (waiting for approval)' : ($review['status'] === 'approved' ? ' (published)' : ' (not published)')) : 'Review this course' ?></summary>
                                    <form method="post" action="/academy/review.php" class="review-form">
                                        <?= form_field($student) ?>
                                        <input type="hidden" name="course_id" value="<?= h($course['id']) ?>">
                                        <fieldset class="rating">
                                            <legend>Your rating</legend>
<?php for ($n = 5; $n >= 1; $n--): ?>
                                            <label><input type="radio" name="rating" value="<?= $n ?>" required<?= (int) ($review['rating'] ?? 0) === $n ? ' checked' : '' ?>> <?= $n ?> <span class="visually-hidden">out of 5</span></label>
<?php endfor; ?>
                                        </fieldset>
                                        <div class="field">
                                            <label for="comment-<?= h($course['id']) ?>">What was it like?</label>
                                            <textarea id="comment-<?= h($course['id']) ?>" name="comment" required minlength="20" maxlength="800" rows="3"><?= h($review['comment'] ?? '') ?></textarea>
                                            <span class="form-note">Your first name is shown with an approved review.</span>
                                        </div>
                                        <button class="btn btn--secondary" type="submit"><?= $review ? 'Update my review' : 'Send my review' ?></button>
                                    </form>
                                </details>
                            </div>
                        </article>
<?php endforeach; ?>
                    </div>
                    <aside class="panel dashboard-aside">
                        <h2>One lesson. One small project.</h2>
                        <p>Choose a small task you can finish today. Leave yourself a note about what to try next time.</p>
                        <ol>
                            <li>Pick one idea to focus on.</li>
                            <li>Make something with it.</li>
                            <li>Explain what you learned without your notes.</li>
                        </ol>
                        <ul class="dashboard-links">
                            <li><a href="/academy/certificates.php">Your certificates</a></li>
                            <li><a href="/academy/billing.php">Membership and billing</a></li>
                            <li><a href="/academy/account.php">Your account</a></li>
                            <li><a href="/academy.html#courses">All courses</a></li>
                        </ul>
                    </aside>
                </div>
            </div>
        </section>
    </main>
<?php
academy_page_end();
