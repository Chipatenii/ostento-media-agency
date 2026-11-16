<?php
/*
 * Payment actions from checkout.php and billing.php, as JSON:
 *   start  - prepare a course order or membership invoice and ask Lipila to collect
 *   status - ask Lipila how a payment stands and settle it if it has finished
 *   cancel - stop or resume a membership at the end of its paid period
 */
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';

guard_json_request('POST');
renew_session();
$student = current_student();
if ($student === null) {
    json_response(['error' => 'Please sign in again.'], 401);
}

try {
    $body = read_json_body();
    $action = $body['action'] ?? '';

    if ($action === 'cancel') {
        $id = valid_uuid($body['id'] ?? null);
        if (!$id || !is_bool($body['cancel'] ?? null)) {
            throw new InputError('Please try again.');
        }
        db('rpc/cancel_membership', ['method' => 'POST', 'token' => $student['token'], 'body' => ['p_id' => $id, 'p_cancel' => $body['cancel']]]);
        json_response(['ok' => true]);
    }

    if (!commerce_ready()) {
        json_response(['error' => 'Payments are not open yet. No money has been collected.'], 503);
    }

    if ($action === 'status') {
        $id = valid_uuid($body['id'] ?? null);
        $attempt = $id ? service_rpc('payment_attempt', ['p_id' => $id]) : null;
        if (!is_array($attempt) || ($attempt['user_id'] !== $student['user']['id'] && ($student['profile']['role'] ?? '') !== 'admin')) {
            json_response(['error' => 'Payment not found.'], 404);
        }
        if (!payment_limit($student['user']['id'], 'status')) {
            json_response(['error' => 'Please wait a moment before checking again.'], 429);
        }
        $result = $attempt['status'] === 'pending' ? reconcile_payment($attempt, 'status:' . bin2hex(random_bytes(16))) : ['status' => $attempt['status']];
        if (($result['status'] ?? '') === 'pending' && !empty($attempt['redirect_url'])) {
            $result['redirectUrl'] = hosted_checkout_url($attempt['redirect_url']);
        }
        json_response(['status' => $result['status'] ?? 'pending'] + array_intersect_key($result, ['redirectUrl' => 1]));
    }

    if ($action !== 'start') {
        throw new InputError('Unknown action.');
    }
    $kind = $body['kind'] ?? '';
    $id = valid_uuid($body['id'] ?? null);
    $method = $body['method'] ?? '';
    $amount = $body['amountMinor'] ?? null;
    $phone = is_string($body['phone'] ?? null) ? trim($body['phone']) : '';
    $card = [];
    foreach (['city' => 100, 'address' => 200, 'zip' => 20] as $field => $max) {
        $card[$field] = is_string($body[$field] ?? null) ? mb_substr(trim($body[$field]), 0, $max) : '';
    }
    if (!in_array($kind, ['course', 'membership'], true) || !$id || !in_array($method, ['mobile_money', 'card'], true)
        || !is_int($amount) || $amount < 1 || $amount > 1000000000) {
        throw new InputError('Please refresh the page and try again.');
    }
    if (!preg_match('/^260\d{9}$/', $phone)) {
        throw new InputError('Use a Zambian number starting with 260.');
    }
    if ($method === 'card' && in_array('', $card, true)) {
        throw new InputError('Enter the billing address for card checkout.');
    }
    if (!payment_limit($student['user']['id'], 'start')) {
        json_response(['error' => 'Please wait a moment before starting another payment.'], 429);
    }

    // The database prepares the order or invoice and refuses a changed price.
    $attempt = db('rpc/prepare_' . $kind . '_payment', ['method' => 'POST', 'token' => $student['token'], 'body' => [
        ($kind === 'course' ? 'p_course_id' : 'p_price_id') => $id, 'p_method' => $method,
        'p_environment' => payment_environment(), 'p_expected_amount' => $amount]]);
    if (!empty($attempt['created'])) {
        try {
            $collection = lipila_collect($attempt, $method, $phone, (string) ($student['user']['email'] ?? ''), $student, $card);
            service_rpc('bind_payment', ['p_id' => $attempt['id'], 'p_identifier' => $collection['identifier'], 'p_redirect' => $collection['redirect']]);
            $attempt['redirect_url'] = $collection['redirect'];
        } catch (RuntimeException | SupabaseError) {
            // The request may have reached Lipila; never start a second one blindly.
            json_response(['id' => $attempt['id'], 'status' => 'pending',
                'message' => 'Confirmation is delayed. Check this payment before trying again.'], 202);
        }
    }
    json_response(['id' => $attempt['id'], 'status' => $attempt['status'] ?? 'pending']
        + (!empty($attempt['redirect_url']) ? ['redirectUrl' => hosted_checkout_url($attempt['redirect_url'])] : []));
} catch (InputError $error) {
    json_response(['error' => $error->getMessage()], 400);
} catch (SupabaseError $error) {
    $detail = $error->detail;
    json_response(['error' => str_contains($detail, 'price changed') ? 'The price changed. Refresh the page before paying.'
        : (str_contains($detail, 'already have course access') ? 'You already have access to this course.'
        : 'We could not complete that request. Check your billing history before retrying.')], 409);
} catch (RuntimeException $error) {
    error_log('Academy payments: ' . $error->getMessage());
    json_response(['error' => 'We could not complete that request. Check your billing history before retrying.'], 409);
}
