<?php
/*
 * Payments through Lipila, ported from the original Academy (Phase 1).
 *
 * The database owns the money rules: orders, membership invoices, payment
 * attempts and settlement live in SECURITY DEFINER functions, and an
 * enrolment or membership period is created only by settle_payment, which
 * checks the provider's evidence (reference, amount, currency, identifier)
 * against the attempt. This file only talks to Lipila and passes its
 * authenticated answers on.
 *
 * Charging is locked. Payments run only against Lipila's sandbox, with a
 * sandbox Supabase project that is not the production one, until
 * PRODUCTION_CHARGING_VERIFIED is changed in a reviewed release after real
 * sandbox testing. No real money can move while it is false.
 */
declare(strict_types=1);

// Change only in a reviewed release, after end-to-end sandbox evidence.
const PRODUCTION_CHARGING_VERIFIED = false;
const LIPILA_TIMEOUT_SECONDS = 15;

function commerce_ready(): bool
{
    if (setting('PAYMENTS_ENABLED') !== 'true' || !has_service_key()
        || setting('LIPILA_API_KEY') === '' || setting('LIPILA_WEBHOOK_SECRETS') === '') {
        return false;
    }
    if (setting('LIPILA_ENVIRONMENT') !== 'sandbox') {
        return PRODUCTION_CHARGING_VERIFIED;
    }
    // A sandbox run must point at a separate sandbox database and this exact site.
    $sandbox = setting('LIPILA_SANDBOX_SUPABASE_URL');
    $production = setting('COMMERCE_PRODUCTION_SUPABASE_URL');
    try {
        $origin = site_origin();
    } catch (RuntimeException) {
        return false;
    }
    return $sandbox !== '' && $production !== '' && $sandbox !== $production
        && $sandbox === setting('SUPABASE_URL') && setting('LIPILA_SANDBOX_SITE_URL') === $origin;
}

function payment_environment(): string
{
    return setting('LIPILA_ENVIRONMENT') === 'production' && PRODUCTION_CHARGING_VERIFIED ? 'production' : 'sandbox';
}

function service_rpc(string $name, array $body = []): mixed
{
    return db('rpc/' . $name, ['service' => true, 'method' => 'POST', 'body' => (object) $body]);
}

/* Five starts and twelve status checks a minute per student. */
function payment_limit(string $userId, string $action): bool
{
    try {
        return service_rpc('consume_rate_limit', ['p_bucket' => 'commerce:' . $action . ':' . $userId,
            'p_limit' => $action === 'start' ? 5 : 12, 'p_window_seconds' => 60]) !== false;
    } catch (SupabaseError) {
        return true;
    }
}

function money(int $minor, string $currency = 'ZMW'): string
{
    return $currency . ' ' . number_format($minor / 100, 2);
}

/* Kwacha amount from Lipila to ngwee, refusing anything that is not exact. */
function to_minor(mixed $amount): int
{
    if (!is_int($amount) && !is_float($amount)) {
        throw new RuntimeException('Invalid provider amount');
    }
    $minor = (int) round($amount * 100);
    if ($minor <= 0 || abs($amount * 100 - $minor) > 0.000001) {
        throw new RuntimeException('Invalid provider amount');
    }
    return $minor;
}

function checkout_hosts(): array
{
    return array_values(array_filter(array_map('trim', explode(',', setting('LIPILA_CHECKOUT_HOSTS')))));
}

/* Card checkout may only send a student to an approved Lipila host over HTTPS. */
function hosted_checkout_url(string $value): string
{
    $url = parse_url($value);
    if (($url['scheme'] ?? '') !== 'https' || isset($url['user']) || isset($url['pass']) || isset($url['port'])
        || !in_array($url['host'] ?? '', checkout_hosts(), true)) {
        throw new RuntimeException('Unexpected checkout host');
    }
    return $value;
}

/* No automatic retry of a POST: a timeout may come after money has started to move. */
function lipila_request(string $path, ?array $body = null): array
{
    $base = setting('LIPILA_API_BASE') ?: 'https://api.lipila.dev/api/v1';
    $headers = ['x-api-key' => setting('LIPILA_API_KEY'), 'accept' => 'application/json', 'Content-Type' => 'application/json'];
    if ($body !== null) {
        $headers['callbackUrl'] = site_origin() . '/academy/api/payments-webhook.php';
    }
    $curl = curl_init($base . $path);
    $lines = [];
    foreach ($headers as $k => $v) {
        $lines[] = $k . ': ' . $v;
    }
    curl_setopt_array($curl, [
        CURLOPT_CUSTOMREQUEST => $body === null ? 'GET' : 'POST',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $lines,
        CURLOPT_TIMEOUT => LIPILA_TIMEOUT_SECONDS,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_FOLLOWLOCATION => false,
    ]);
    if ($body !== null) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_SLASHES));
    }
    $raw = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if ($raw === false || $status < 200 || $status >= 300 || !is_array($data)) {
        throw new RuntimeException('Payment provider unavailable');
    }
    return $data;
}

/** Start a collection. @return array{identifier:string,redirect:?string} */
function lipila_collect(array $attempt, string $method, string $phone, string $email, array $student, array $card): array
{
    $names = preg_split('/\s+/', trim((string) $student['profile']['full_name'])) ?: ['Student'];
    $collection = ['referenceId' => $attempt['merchant_reference'], 'amount' => ((int) $attempt['amount_minor']) / 100,
        'currency' => $attempt['currency'], 'narration' => 'Ostento Academy learning', 'accountNumber' => $phone];
    if ($method === 'card') {
        $back = site_origin() . '/academy/billing.php?payment=' . rawurlencode($attempt['id']);
        $body = ['customerInfo' => ['firstName' => $names[0], 'lastName' => implode(' ', array_slice($names, 1)) ?: $names[0],
            'phoneNumber' => $phone, 'email' => $email, 'city' => $card['city'], 'country' => 'ZM',
            'address' => $card['address'], 'zip' => $card['zip']], 'collectionRequest' => $collection + ['backUrl' => $back]];
        $result = lipila_request('/collections/card', $body);
    } else {
        $result = lipila_request('/collections/mobile-money', $collection + ['email' => $email]);
    }
    $identifier = is_string($result['identifier'] ?? null) ? $result['identifier'] : '';
    if ($identifier === '' || strlen($identifier) > 200 || ($result['referenceId'] ?? '') !== $attempt['merchant_reference']) {
        throw new RuntimeException('Provider reference mismatch');
    }
    $redirect = null;
    if ($method === 'card') {
        if (!is_string($result['cardRedirectionUrl'] ?? null)) {
            throw new RuntimeException('Missing hosted checkout');
        }
        $redirect = hosted_checkout_url($result['cardRedirectionUrl']);
    }
    return ['identifier' => $identifier, 'redirect' => $redirect];
}

/* The provider's authenticated status of one collection, strictly checked. */
function lipila_status(string $reference): array
{
    $r = lipila_request('/collections/check-status?referenceId=' . rawurlencode($reference));
    if (($r['referenceId'] ?? '') !== $reference || !is_string($r['identifier'] ?? null) || $r['identifier'] === ''
        || ($r['currency'] ?? '') !== 'ZMW' || !in_array($r['status'] ?? '', ['Pending', 'Successful', 'Failed'], true)
        || ($r['type'] ?? '') !== 'Collection') {
        throw new RuntimeException('Unexpected provider status');
    }
    $r['amount_minor'] = to_minor($r['amount'] ?? null);
    return $r;
}

/* Only the provider's authenticated status settles, never the browser or a webhook body. */
function reconcile_payment(array $attempt, string $eventId): array
{
    if (($attempt['environment'] ?? '') !== payment_environment()) {
        throw new RuntimeException('Payment environment mismatch');
    }
    $s = lipila_status((string) $attempt['merchant_reference']);
    $result = service_rpc('settle_payment', ['p_id' => $attempt['id'], 'p_event_id' => $eventId,
        'p_environment' => $attempt['environment'], 'p_reference' => $s['referenceId'], 'p_identifier' => $s['identifier'],
        'p_external_id' => is_string($s['externalId'] ?? null) ? substr($s['externalId'], 0, 200) : null,
        'p_status' => $s['status'], 'p_amount' => $s['amount_minor'], 'p_currency' => $s['currency'], 'p_type' => $s['type']]);
    return is_array($result) ? $result : ['status' => 'pending'];
}

/* Lipila signs "id.timestamp.body" with HMAC-SHA256 keyed by a base64 32-byte
   secret, sent as "v1,<base64>". Several secrets may be live during rotation. */
function lipila_verify_webhook(string $raw, array $server, array $secrets): bool
{
    $id = (string) ($server['HTTP_WEBHOOK_ID'] ?? '');
    $timestamp = (string) ($server['HTTP_WEBHOOK_TIMESTAMP'] ?? '');
    $signatures = preg_split('/\s+/', trim((string) ($server['HTTP_WEBHOOK_SIGNATURE'] ?? ''))) ?: [];
    if ($id === '' || strlen($id) > 200 || !preg_match('/^\d{10,12}$/', $timestamp) || abs(time() - (int) $timestamp) > 300) {
        return false;
    }
    foreach ($secrets as $secret) {
        $key = base64_decode($secret, true);
        if ($key === false || strlen($key) !== 32 || base64_encode($key) !== $secret) {
            continue;
        }
        $digest = hash_hmac('sha256', $id . '.' . $timestamp . '.' . $raw, $key, true);
        foreach ($signatures as $signature) {
            $parts = explode(',', $signature);
            if (count($parts) === 2 && $parts[0] === 'v1' && hash_equals($digest, (string) base64_decode($parts[1], true))) {
                return true;
            }
        }
    }
    return false;
}

/** Public membership catalogue: active plans, their active prices and courses. */
function plan_catalogue(?array $student = null): array
{
    $load = function () use ($student) {
        $opt = $student ? ['token' => $student['token']] : [];
        return [
            'plans' => db('subscription_plans?select=*&order=sort_order.asc', $opt) ?: [],
            'prices' => db('plan_prices?select=*&order=created_at.desc', $opt) ?: [],
            'courses' => db('subscription_plan_courses?select=*', $opt) ?: [],
        ];
    };
    try {
        return $student ? $load() : cached('plans', $load);
    } catch (SupabaseError) {
        return ['plans' => [], 'prices' => [], 'courses' => []];
    }
}

function price_label(array $price): string
{
    $count = (int) $price['interval_count'];
    return money((int) $price['price_minor'], $price['currency']) . ' / ' . ($count > 1 ? $count . ' ' : '') . $price['interval_unit'] . ($count > 1 ? 's' : '');
}

/* The payment form, shared by checkout (a course) and billing (a membership). */
function render_payment_form(string $kind, string $id, int $amountMinor, string $label, bool $enabled): void
{
    // Unique field ids: billing.php can show more than one form.
    $f = 'pay-' . substr(hash('sha256', $kind . $id), 0, 8);
    ?>
                        <form class="payment-form" data-payment-form data-kind="<?= h($kind) ?>" data-id="<?= h($id) ?>" data-amount="<?= $amountMinor ?>">
<?php if (!$enabled): ?>
                            <p class="form-message">Payments are not open yet. No money will be collected.</p>
<?php endif; ?>
                            <fieldset class="rating payment-method">
                                <legend>Pay with</legend>
                                <label><input type="radio" name="method" value="mobile_money" checked> Mobile money</label>
                                <label><input type="radio" name="method" value="card"> Card</label>
                            </fieldset>
                            <div class="field">
                                <label for="<?= $f ?>-phone">Mobile number</label>
                                <input id="<?= $f ?>-phone" name="phone" type="tel" inputmode="numeric" required pattern="260[0-9]{9}" placeholder="260971234567" aria-describedby="<?= $f ?>-phone-note">
                                <span class="form-note" id="<?= $f ?>-phone-note">A Zambian number starting with 260. For mobile money, approve the prompt on this phone.</span>
                            </div>
                            <div class="payment-card" data-card-fields hidden>
                                <div class="field"><label for="<?= $f ?>-address">Billing address</label><input id="<?= $f ?>-address" name="address" maxlength="200" autocomplete="street-address"></div>
                                <div class="form-grid">
                                    <div class="field"><label for="<?= $f ?>-city">City</label><input id="<?= $f ?>-city" name="city" maxlength="100" autocomplete="address-level2"></div>
                                    <div class="field"><label for="<?= $f ?>-zip">Postal code</label><input id="<?= $f ?>-zip" name="zip" maxlength="20" autocomplete="postal-code"></div>
                                </div>
                                <p class="form-note">You will finish a card payment on Lipila's secure page.</p>
                            </div>
                            <p class="form-message" role="status" aria-live="polite" data-pay-status hidden></p>
                            <button class="btn btn--primary btn--lg" type="submit" data-needs-js<?= $enabled ? '' : ' disabled' ?>><?= h($label) ?></button>
                            <noscript><p class="form-note">Paying needs JavaScript.</p></noscript>
                        </form>
    <?php
}
