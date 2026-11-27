<?php
/* My learning: the student's home in the Academy. Their courses and progress,
   where to pick up, certificates, reviews, and courses to explore next. */
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';

private_page_headers();
renew_session();
$student = require_student();
$error = null;
$certificates = [];
try {
    $access = student_access($student);
    $lessons = $access ? student_lessons($student) : [];
    $progress = $access ? student_progress($student) : [];
    $reviews = $access ? student_reviews($student) : [];
    $courses = [];
    $explore = [];
    foreach (catalogue() as $course) {
        if (isset($access[$course['id']])) {
            $courses[] = $course;
        } else {
            $explore[] = $course;
        }
    }
    try {
        $certificates = student_certificates($student);
    } catch (SupabaseError) {
    }
} catch (SupabaseError) {
    [$access, $lessons, $progress, $reviews, $courses, $explore] = [[], [], [], [], [], []];
    $error = 'Your courses could not be loaded right now. Please try again in a few minutes.';
}
$notice = match ($_GET['notice'] ?? '') {
    'enrolled' => 'You are enrolled. Your first lesson is ready below.',
    'review' => 'Thank you. Your review will appear on the site once it is approved.',
    default => null,
};

// Each course's state, and the one to pick up first: one already started, else the first unfinished.
$states = [];
foreach ($courses as $course) {
    $own = array_values(array_filter($lessons, fn ($l) => $l['course_id'] === $course['id']));
    $states[$course['id']] = course_progress($own, $progress);
}
$resume = null;
foreach ([true, false] as $wantStarted) {
    foreach ($courses as $course) {
        $s = $states[$course['id']];
        if (!$resume && $s['next'] && !$s['complete'] && $s['started'] === $wantStarted) {
            $resume = $course;
        }
    }
}
$lessonsDone = count(array_filter($progress, fn ($p) => !empty($p['completed_at'])));

academy_page_start(['section' => 'learning', 'student' => $student, 'title' => 'My learning | Ostento Academy']);
?>
    <main id="main" class="standalone-main">
        <section class="section academy-page">
            <div class="container">
                <div class="dashboard-head">
                    <div>
                        <p class="work-card__tag">My learning</p>
                        <h1 class="academy-title"><?= $lessonsDone ? 'Keep going, ' : 'Welcome, ' ?><?= h(first_name($student)) ?>.</h1>
                        <p class="lede"><?= $lessonsDone ? 'A little progress today is a good place to start.' : 'Your learning starts here, one lesson at a time.' ?></p>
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

                <ul class="dashboard-stats" aria-label="Your learning so far">
                    <li><span class="dashboard-stats__icon"><?= icon('book') ?></span><strong><?= count($courses) ?></strong><span><?= count($courses) === 1 ? 'course' : 'courses' ?></span></li>
                    <li><span class="dashboard-stats__icon"><?= icon('check') ?></span><strong><?= $lessonsDone ?></strong><span><?= $lessonsDone === 1 ? 'lesson complete' : 'lessons complete' ?></span></li>
                    <li><span class="dashboard-stats__icon"><?= icon('award') ?></span><strong><?= count($certificates) ?></strong><span><?= count($certificates) === 1 ? 'certificate' : 'certificates' ?></span></li>
                </ul>

<?php if ($resume):
    $s = $states[$resume['id']]; ?>
                <section class="resume-card" aria-labelledby="resume-title">
                    <img src="<?= h(cover_url($resume['cover'])) ?>" alt="" width="1536" height="1024" decoding="async">
                    <div class="resume-card__body">
                        <p class="work-card__tag"><?= $s['started'] ? 'Pick up where you left off' : 'Ready when you are' ?></p>
                        <h2 id="resume-title"><?= h($s['next']['title']) ?></h2>
                        <p class="resume-card__course"><?= h($resume['title']) ?> &middot; <?= h($s['next']['module_title']) ?></p>
                        <?= progress_bar($s['percent'], $resume['title'] . ' progress') ?>
<?php if ($s['total']): ?>
                        <p class="form-note"><?= h($s['done'] . ' of ' . $s['total'] . ' required lessons complete') ?></p>
<?php endif; ?>
                        <a class="btn btn--primary btn--lg" href="<?= h(lesson_url($resume, $s['next'])) ?>"><?= icon('play') ?> <?= $s['started'] ? 'Resume lesson' : 'Start your first lesson' ?></a>
                    </div>
                </section>
<?php endif; ?>

                <div class="dashboard-grid">
                    <div class="dashboard-courses">
                        <h2 class="dashboard-section-title">Your courses</h2>
<?php if (!$courses && !$error): ?>
                        <div class="panel dashboard-empty">
                            <h2>Your next chapter is waiting.</h2>
                            <p>The courses you enrol in will appear here with your progress. Start with a free lesson, or choose a course below.</p>
                            <a class="btn btn--primary" href="/academy.html#courses">Find your course</a>
                        </div>
<?php endif; ?>
<?php foreach ($courses as $course):
    $s = $states[$course['id']];
    $row = $access[$course['id']];
    $review = $reviews[$course['id']] ?? null;
?>
                        <article class="panel learning-card">
                            <img src="<?= h(cover_url($course['cover'])) ?>" alt="" width="330" height="220" loading="lazy" decoding="async">
                            <div class="learning-card__body">
                                <span class="work-card__tag"><?= course_label($course) ?></span>
                                <h2><?= h($course['title']) ?></h2>
                                <p class="form-note"><?= $row['access_source'] === 'subscription' ? 'Included in your membership' : 'Your course enrolment' ?><?= $row['expires_at'] ? ' &middot; Access until ' . h(lusaka_date($row['expires_at'])) : '' ?></p>
                                <div class="learning-card__progress">
                                    <?= progress_bar($s['percent'], $course['title'] . ' progress') ?>
                                    <span><?= $s['total'] ? $s['percent'] . '%' : '' ?></span>
                                </div>
                                <p><?= $s['total'] ? h($s['done'] . ' of ' . $s['total'] . ' required lessons complete') : ($s['lessons'] ? h(plural($s['lessons'], 'lesson') . ' ready so far. More are on the way.') : 'Your lessons are being prepared.') ?></p>
                                <div class="learning-card__actions">
<?php if ($s['next']): ?>
                                    <a class="btn btn--primary" href="<?= h(lesson_url($course, $s['next'])) ?>"><?= $s['complete'] ? 'Revisit your learning' : ($s['started'] ? 'Continue learning' : 'Start learning') ?></a>
<?php endif; ?>
<?php if ($s['complete']): ?>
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
                    <aside class="dashboard-aside">
                        <div class="panel">
                            <h2>One lesson. One small project.</h2>
                            <p>Choose a small task you can finish today. Leave yourself a note about what to try next time.</p>
                            <ol>
                                <li>Pick one idea to focus on.</li>
                                <li>Make something with it.</li>
                                <li>Explain what you learned without your notes.</li>
                            </ol>
                            <ul class="dashboard-links">
                                <li><a href="/academy/certificates.php"><?= icon('award') ?> Your certificates</a></li>
                                <li><a href="/academy/billing.php"><?= icon('chart') ?> Membership and billing</a></li>
                                <li><a href="/academy/account.php"><?= icon('phone') ?> Your account</a></li>
                                <li><a href="/academy.html#courses"><?= icon('list') ?> All courses</a></li>
                            </ul>
                        </div>
                    </aside>
                </div>

<?php if ($explore): ?>
                <section class="dashboard-explore" aria-labelledby="explore-title">
                    <h2 class="dashboard-section-title" id="explore-title"><?= $courses ? 'Explore more courses' : 'Choose your first course' ?></h2>
                    <div class="course-grid">
<?php foreach ($explore as $course) {
    try {
        $hasSample = (bool) course_sample($course['slug']);
    } catch (SupabaseError) {
        $hasSample = false;
    }
    render_course_card($course, $hasSample);
} ?>
                    </div>
                </section>
<?php endif; ?>
            </div>
        </section>
    </main>
<?php
academy_page_end();
