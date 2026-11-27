<?php
/* One certificate, laid out to print or save as PDF from the browser. */
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';

private_page_headers();
renew_session();
$student = require_student();
$id = valid_uuid($_GET['id'] ?? null);
try {
    // Row level security returns only the student's own certificates.
    $rows = $id ? db('certificates?select=*&id=eq.' . $id . '&revoked_at=is.null', ['token' => $student['token']]) : [];
} catch (SupabaseError) {
    $rows = [];
}
$certificate = $rows[0] ?? null;
if (!$certificate) {
    not_found_page('We could not find that certificate.');
}

portal_page_start(['section' => 'certificates', 'student' => $student, 'title' => 'Certificate: ' . $certificate['course_title'] . ' | Ostento Academy']);
?>
    <main id="main" class="standalone-main">
        <section class="section academy-page">
            <div class="container">
                <a class="back-link no-print" href="/academy/certificates.php"><span aria-hidden="true">&larr;</span> Your certificates</a>
                <article class="certificate">
                    <img class="certificate__logo" src="/assets/images/ostento-logo.webp" alt="Ostento Media Agency" width="480" height="445">
                    <p class="work-card__tag">Ostento Academy</p>
                    <h1>Certificate of Completion</h1>
                    <p>This certifies that</p>
                    <p class="certificate__name"><?= h($certificate['student_name']) ?></p>
                    <p>has completed the required learning activities for</p>
                    <p class="certificate__course"><?= h($certificate['course_title']) ?></p>
                    <dl class="certificate__meta">
                        <div><dt>Student number</dt><dd><?= h($certificate['student_number']) ?></dd></div>
                        <div><dt>Completed</dt><dd><?= h(lusaka_date($certificate['issued_at'])) ?></dd></div>
                        <div><dt>Certificate ID</dt><dd><?= h($certificate['id']) ?></dd></div>
                    </dl>
                </article>
                <p class="certificate-actions no-print">
                    <button class="btn btn--primary btn--lg" type="button" data-print>Print or save as PDF</button>
                </p>
            </div>
        </section>
    </main>
    <script>document.querySelector("[data-print]").addEventListener("click", function () { window.print(); });</script>
<?php
portal_page_end();
