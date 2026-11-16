<?php
/*
 * Lipila calls this when a collection changes. The callback address is sent
 * with every collection request. The signature is verified before anything
 * else, and even then the body only names the payment: settlement still asks
 * Lipila for the payment's status with the API key.
 */
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';

function reply_text(int $status, string $text): never
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo $text;
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    reply_text(405, 'Method not allowed');
}
if (!commerce_ready()) {
    reply_text(503, 'Unavailable');
}
$raw = (string) file_get_contents('php://input', false, null, 0, 65537);
if (strlen($raw) > 65536) {
    reply_text(413, 'Too large');
}
$secrets = array_values(array_filter(array_map('trim', explode(',', setting('LIPILA_WEBHOOK_SECRETS')))));
if (!lipila_verify_webhook($raw, $_SERVER, $secrets)) {
    reply_text(401, 'Invalid signature');
}
$body = json_decode($raw, true);
$reference = is_array($body) && is_string($body['referenceId'] ?? null) ? substr($body['referenceId'], 0, 200) : '';
$identifier = is_array($body) && is_string($body['identifier'] ?? null) ? substr($body['identifier'], 0, 200) : '';
if ($reference === '' && $identifier === '') {
    reply_text(400, 'Unreadable payload');
}
try {
    $attempt = service_rpc('find_payment', ['p_reference' => $reference, 'p_identifier' => $identifier]);
    if (!is_array($attempt)) {
        reply_text(200, 'Ignored');
    }
    reconcile_payment($attempt, 'webhook:' . substr((string) $_SERVER['HTTP_WEBHOOK_ID'], 0, 200));
    reply_text(200, 'OK');
} catch (SupabaseError | RuntimeException) {
    // A failure asks Lipila to retry; the reconcile job catches anything missed.
    reply_text(503, 'Reconciliation pending');
}
