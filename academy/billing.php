<?php
/*
 * Membership and billing: the student's membership, renewals due, and every
 * payment. ?plan=<price id> offers to join a plan; ?payment=<id> is where a
 * card payment returns, and checks that payment's status.
 */
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';

private_page_headers();
renew_session();
$student = require_student();
$token = $student['token'];
try {
    $catalogue = plan_catalogue($student);
    $subscriptions = db('subscriptions?select=*&user_id=eq.' . rawurlencode($student['user']['id']) . '&order=created_at.desc', ['token' => $token]) ?: [];
    $invoices = db('subscription_invoices?select=*&order=created_at.desc', ['token' => $token]) ?: [];
    $payments = db('rpc/payment_history', ['method' => 'POST', 'token' => $token, 'body' => (object) []]) ?: [];
    $orders = db('orders?select=*&user_id=eq.' . rawurlencode($student['user']['id']) . '&order=created_at.desc', ['token' => $token]) ?: [];
    $error = null;
} catch (SupabaseError) {
    [$catalogue, $subscriptions, $invoices, $payments, $orders] = [['plans' => [], 'prices' => [], 'courses' => []], [], [], [], []];
    $error = 'Your billing details could not be loaded right now. Please try again in a few minutes.';
}
$own = array_values(array_filter($payments, fn ($p) => $p['user_id'] === $student['user']['id']));
usort($own, fn ($a, $b) => strcmp($b['created_at'], $a['created_at']));
$plans = array_column($catalogue['plans'], null, 'id');
$prices = array_column($catalogue['prices'], null, 'id');
$titles = array_column(catalogue(), 'title', 'id');
$orderCourse = array_column($orders, 'course_id', 'id');
$ready = commerce_ready();

$selectedPrice = $prices[valid_uuid($_GET['plan'] ?? null) ?? ''] ?? null;
$selectedPlan = $selectedPrice && !empty($selectedPrice['is_active']) ? ($plans[$selectedPrice['plan_id']] ?? null) : null;
$returning = valid_uuid($_GET['payment'] ?? null);

function membership_state(array $s): string
{
    $end = $s['current_period_end'] ? strtotime($s['current_period_end']) : null;
    if ($end === null) {
        return $s['status'] === 'pending' ? 'Waiting for payment' : ucfirst($s['status']);
    }
    if ($end > time()) {
        return $s['cancel_at_period_end'] ? 'Ends at the end of this period' : 'Active';
    }
    if ($s['cancel_at_period_end']) {
        return 'Cancelled';
    }
    return $s['grace_ends_at'] && strtotime($s['grace_ends_at']) > time() ? 'Payment overdue' : 'Expired';
}

academy_page_start(['section' => 'account', 'student' => $student, 'title' => 'Membership and billing | Ostento Academy']);
?>
    <main id="main" class="standalone-main">
        <section class="section academy-page">
            <div class="container">
                <a class="back-link" href="/academy/dashboard.php"><span aria-hidden="true">&larr;</span> My learning</a>
                <h1 class="academy-title">Membership and billing</h1>
                <p class="lede">Your access, payments and next steps, together.</p>
<?php if ($error): ?>
                <p class="form-message form-message--error" role="alert"><?= h($error) ?></p>
<?php endif; ?>
<?php if ($returning): ?>
                <div class="panel billing-card" data-payment-status data-id="<?= h($returning) ?>">
                    <h2>Your payment</h2>
                    <p class="form-message" role="status" aria-live="polite" data-pay-status>Checking your payment&hellip;</p>
                </div>
<?php endif; ?>
<?php if ($selectedPrice && $selectedPlan): ?>
                <section class="panel billing-card" aria-labelledby="join-title">
                    <h2 id="join-title">Join <?= h($selectedPlan['name']) ?></h2>
                    <p><?= h(price_label($selectedPrice)) ?>. You pay each renewal yourself; nothing is taken automatically.</p>
<?php render_payment_form('membership', $selectedPrice['id'], (int) $selectedPrice['price_minor'], 'Pay ' . money((int) $selectedPrice['price_minor']), $ready); ?>
                </section>
<?php endif; ?>

                <section class="billing-section" aria-labelledby="membership-title">
                    <h2 id="membership-title">Your membership</h2>
<?php if (!$subscriptions): ?>
                    <p class="muted">You have no membership. <a href="/academy/pricing.php">See the plans</a>.</p>
<?php endif; ?>
<?php foreach ($subscriptions as $s):
    $due = null;
    foreach ($invoices as $i) {
        if ($i['subscription_id'] === $s['id'] && in_array($i['status'], ['open', 'pending', 'failed'], true)) {
            $due = $i;
        }
    }
    $expired = $s['current_period_end'] && strtotime($s['current_period_end']) <= time();
    $amount = $due['amount_minor'] ?? ($prices[$s['plan_price_id']]['price_minor'] ?? null);
?>
                    <article class="panel billing-card">
                        <h3><?= h($plans[$s['plan_id']]['name'] ?? 'Membership') ?></h3>
                        <p><span class="badge<?= membership_state($s) === 'Active' ? ' badge--live' : '' ?>"><?= h(membership_state($s)) ?></span></p>
<?php if ($s['current_period_end']): ?>
                        <p><?= $s['cancel_at_period_end'] ? 'Paid access ends' : 'Next payment due' ?>: <?= h(lusaka_date($s['current_period_end'])) ?></p>
<?php endif; ?>
<?php if (membership_state($s) === 'Payment overdue'): ?>
                        <p>Grace access ends <?= h(lusaka_date($s['grace_ends_at'])) ?>. Pay your renewal to keep learning.</p>
<?php endif; ?>
                        <p class="form-note">No automatic debit. Your course purchases and saved progress stay if your membership ends.</p>
<?php if ((!$s['current_period_end'] || $expired) && $amount && !$s['cancel_at_period_end'] && in_array($s['status'], ['pending', 'active', 'past_due'], true)): ?>
<?php render_payment_form('membership', $s['plan_price_id'], (int) $amount, 'Pay ' . money((int) $amount), $ready); ?>
<?php endif; ?>
<?php if ($s['current_period_end'] && !$expired && in_array($s['status'], ['active', 'past_due', 'cancelled'], true)): ?>
                        <button class="btn btn--secondary" type="button" data-cancel-membership="<?= h($s['id']) ?>" data-cancel="<?= $s['cancel_at_period_end'] ? 'false' : 'true' ?>" data-needs-js><?= $s['cancel_at_period_end'] ? 'Keep my membership' : 'Cancel at the end of this period' ?></button>
<?php endif; ?>
                    </article>
<?php endforeach; ?>
                </section>

                <section class="billing-section" aria-labelledby="history-title">
                    <h2 id="history-title">Payment history</h2>
<?php if (!$own): ?>
                    <p class="muted">No payments yet.</p>
<?php else: ?>
                    <div class="admin-table-wrap">
                        <table class="admin-table">
                            <thead><tr><th scope="col">Date</th><th scope="col">For</th><th scope="col">Amount</th><th scope="col">Status</th></tr></thead>
                            <tbody>
<?php foreach ($own as $p): ?>
                                <tr>
                                    <td><?= h(lusaka_date($p['created_at'])) ?></td>
                                    <td><?= isset($p['order_id']) ? h($titles[$orderCourse[$p['order_id']] ?? ''] ?? 'Course') : 'Membership' ?><span class="admin-sub"><?= $p['payment_method'] === 'card' ? 'Card' : 'Mobile money' ?></span></td>
                                    <td><?= h(money((int) $p['amount_minor'], $p['currency'])) ?></td>
                                    <td>
                                        <span class="badge<?= $p['status'] === 'successful' ? ' badge--live' : '' ?>"><?= h(['successful' => 'Paid', 'failed' => 'Failed', 'pending' => 'Waiting'][$p['status']] ?? $p['status']) ?></span>
<?php if ($p['status'] === 'pending'): ?>
                                        <button class="btn-text" type="button" data-check-payment="<?= h($p['id']) ?>" data-needs-js>Check now</button>
<?php endif; ?>
                                    </td>
                                </tr>
<?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
<?php endif; ?>
                </section>
            </div>
        </section>
    </main>
<?php
academy_page_end(['assets/js/academy-payment.js']);
