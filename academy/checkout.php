<?php
/* Pay for one course: /academy/checkout.php?course=<slug>. */
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';

private_page_headers();
renew_session();
$slug = is_string($_GET['course'] ?? null) ? $_GET['course'] : '';
try {
    $course = preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $slug) ? find_course($slug) : null;
} catch (SupabaseError) {
    $course = null;
}
// An unknown course stays a 404 rather than becoming a sign-in redirect.
if ($course === null) {
    not_found_page('We could not find that course.');
}
$student = require_student();
try {
    $access = student_access($student);
    $orders = db('orders?select=*&course_id=eq.' . $course['id'] . '&user_id=eq.' . rawurlencode($student['user']['id'])
        . '&status=eq.pending&order=created_at.desc&limit=1', ['token' => $student['token']]) ?: [];
} catch (SupabaseError) {
    [$access, $orders] = [[], []];
}
$catalogue = plan_catalogue();
$included = (bool) array_filter($catalogue['courses'], fn ($m) => $m['course_id'] === $course['id']);
$pending = $orders[0] ?? null;
// A pending order keeps the price and access terms it was created with.
$price = $pending ? (int) $pending['amount_minor'] : ($course['price_minor'] === null ? null : (int) $course['price_minor']);
$days = $pending ? $pending['access_days'] : $course['access_days'];
$enrolled = isset($access[$course['id']]);

academy_page_start(['section' => 'learning', 'student' => $student, 'title' => 'Checkout: ' . $course['title'] . ' | Ostento Academy']);
?>
    <main id="main" class="standalone-main">
        <section class="section academy-page">
            <div class="container account-layout">
                <div>
                    <a class="back-link" href="<?= h(course_url($course)) ?>"><span aria-hidden="true">&larr;</span> Back to the course</a>
                    <span class="work-card__tag"><?= course_label($course) ?></span>
                    <h1 class="academy-title"><?= h($course['title']) ?></h1>
                    <p class="lede"><?= h($course['summary']) ?></p>
                </div>
                <div class="panel account-panel">
                    <span class="work-card__tag">Course enrolment</span>
                    <h2 class="account-heading"><?= $price === null ? h(course_price($course)) : h(money($price, $course['currency'])) ?></h2>
<?php if ($price !== null): ?>
                    <p class="form-note">One payment. <?= $days ? (int) $days . ' days of access from payment confirmation.' : 'No scheduled access expiry.' ?><?= $pending ? ' Your existing checkout terms are kept.' : '' ?></p>
<?php endif; ?>
<?php if ($included && !$enrolled): ?>
                    <p>Also included in a <a href="/academy/pricing.php">membership plan</a>.</p>
<?php endif; ?>
<?php if ($enrolled): ?>
                    <p>You already have access to this course.</p>
                    <a class="btn btn--primary" href="/academy/learn.php?course=<?= h(rawurlencode($course['slug'])) ?>">Go to the course</a>
<?php elseif ($price === null): ?>
                    <a class="btn btn--primary" href="/academy/enroll.php?course=<?= h(rawurlencode($course['slug'])) ?>">Enrol at no cost</a>
<?php elseif (!$course['enrollment_open']): ?>
                    <p class="form-message">Enrolment for this course opens soon.</p>
<?php else: ?>
<?php render_payment_form('course', $course['id'], $price, 'Pay ' . money($price, $course['currency']), commerce_ready()); ?>
                    <p class="form-note">Your access starts once Lipila confirms the payment. You can follow it under <a href="/academy/billing.php">Membership and billing</a>.</p>
<?php endif; ?>
                </div>
            </div>
        </section>
    </main>
<?php
academy_page_end(['assets/js/academy-payment.js']);
