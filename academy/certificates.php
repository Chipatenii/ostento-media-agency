<?php
/* The student's certificates. */
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';

private_page_headers();
renew_session();
$student = require_student();
try {
    $certificates = student_certificates($student);
    $error = null;
} catch (SupabaseError) {
    $certificates = [];
    $error = 'Your certificates could not be loaded right now. Please try again in a few minutes.';
}

portal_page_start(['section' => 'certificates', 'student' => $student, 'title' => 'Your certificates | Ostento Academy']);
?>
    <main id="main" class="standalone-main">
        <section class="section academy-page">
            <div class="container">
                <a class="back-link" href="/academy/dashboard.php"><span aria-hidden="true">&larr;</span> My learning</a>
                <h1 class="academy-title">Your certificates</h1>
                <p class="lede">A record of the courses you&rsquo;ve completed with Ostento Academy.</p>
<?php if ($error): ?>
                <p class="form-message form-message--error" role="alert"><?= h($error) ?></p>
<?php elseif (!$certificates): ?>
                <div class="panel dashboard-empty">
                    <h2>No certificates yet</h2>
                    <p>Complete every required lesson and its checklist in a course, and your certificate appears here.</p>
                    <a class="btn btn--primary" href="/academy/dashboard.php">Continue learning</a>
                </div>
<?php else: ?>
                <div class="certificate-list">
<?php foreach ($certificates as $c): ?>
                    <article class="panel">
                        <span class="work-card__tag">Completed <?= h(lusaka_date($c['issued_at'])) ?></span>
                        <h2><?= h($c['course_title']) ?></h2>
                        <a class="studio-text-link" href="/academy/certificate.php?id=<?= h($c['id']) ?>">View certificate <span aria-hidden="true">&rarr;</span></a>
                    </article>
<?php endforeach; ?>
                </div>
<?php endif; ?>
            </div>
        </section>
    </main>
<?php
portal_page_end();
