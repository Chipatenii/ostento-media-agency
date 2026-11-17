<?php
/*
 * Saves a student's review of a course they can access, from the form on
 * the dashboard. Reviews wait for approval in the admin console.
 */
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';

private_page_headers();
renew_session();
$student = require_student();
if (!form_posted($student)) {
    header('Location: /academy/dashboard.php', true, 303);
    exit;
}
$courseId = valid_uuid(post_text('course_id'));
$rating = (int) post_text('rating');
$comment = post_text('comment');
$error = null;
if (!$courseId || $rating < 1 || $rating > 5) {
    $error = 'Choose a rating from 1 to 5.';
} elseif (mb_strlen($comment) < 20) {
    $error = 'Write at least 20 characters about your experience.';
} elseif (mb_strlen($comment) > 800) {
    $error = 'Keep your review under 800 characters.';
} else {
    try {
        db('rpc/submit_course_review', ['method' => 'POST', 'token' => $student['token'],
            'body' => ['p_course_id' => $courseId, 'p_rating' => $rating, 'p_comment' => $comment]]);
        header('Location: /academy/dashboard.php?notice=review', true, 303);
        exit;
    } catch (SupabaseError) {
        $error = "We couldn't save your review. Check it and try again.";
    }
}

academy_page_start(['section' => 'learning', 'student' => $student, 'title' => 'Your review | Ostento Academy']);
?>
    <main id="main" class="standalone-main">
        <section class="section">
            <div class="container">
                <div class="sec-head">
                    <h1 class="sec-title">Your review was not saved</h1>
                    <p class="form-message form-message--error" role="alert"><?= h($error) ?></p>
                </div>
                <a class="btn btn--primary" href="/academy/dashboard.php">Back to my learning</a>
            </div>
        </section>
    </main>
<?php
academy_page_end();
