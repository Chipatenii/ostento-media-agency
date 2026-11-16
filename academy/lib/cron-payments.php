<?php
/*
 * Scheduled job: moves memberships past their period on (grace, expiry,
 * renewal invoices) and settles payments still pending, in case a webhook
 * never arrived. Runs from cPanel's Cron Jobs every 10 minutes:
 *
 *     php /home/<cpanel-user>/public_html/academy/lib/cron-payments.php
 *
 * Command line only. This folder is blocked from the web by its .htaccess,
 * and the script refuses to run if it is ever reached through the web anyway.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/bootstrap.php';

if (!commerce_ready()) {
    fwrite(STDOUT, "Payments are not enabled; nothing to do.\n");
    exit(0);
}
try {
    service_rpc('refresh_memberships');
    $pending = service_rpc('pending_payments') ?: [];
} catch (SupabaseError $error) {
    fwrite(STDERR, 'Database unavailable: ' . $error->getMessage() . "\n");
    exit(1);
}
$settled = 0;
foreach ($pending as $attempt) {
    try {
        reconcile_payment($attempt, 'reconcile:' . bin2hex(random_bytes(16)));
        $settled++;
    } catch (Throwable $error) {
        error_log('Academy reconcile ' . ($attempt['id'] ?? '?') . ': ' . $error->getMessage());
    }
}
fwrite(STDOUT, sprintf("Checked %d pending payment(s), reconciled %d.\n", count($pending), $settled));
