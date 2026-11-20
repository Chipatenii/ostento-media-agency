<?php
/*
 * A small stand-in for Supabase, for local tests only. NEVER upload it.
 * Run: php -S 127.0.0.1:8771 tests/academy/mock_supabase.php
 *
 * It implements just enough of the Auth and REST APIs that academy/ uses, and
 * mimics row level security on profiles: a request only sees the row of the
 * user whose access token it carries. State lives in a JSON file so the test
 * runner can inspect it. Every confirmation code is 123456.
 */
declare(strict_types=1);

const PUBLISHABLE = 'sb_publishable_test';
const SECRET = 'sb_secret_test';
const CODE = '123456';
$stateFile = getenv('MOCK_STATE') ?: sys_get_temp_dir() . '/ostento-mock-supabase.json';

$state = is_file($stateFile) ? json_decode((string) file_get_contents($stateFile), true) : null;
$state = is_array($state) ? $state : ['users' => [], 'tokens' => [], 'refresh' => [], 'profiles' => [], 'limits' => [], 'log' => [],
    'courses' => seed_courses(), 'lessons' => seed_lessons(), 'reviews' => []];

function seed_courses(): array
{
    $courses = [];
    foreach ([['graphic-design', 'Graphic Design', 'DESIGN'], ['web-design-development', 'Web Design & Development', 'BUILD'],
                 ['digital-marketing', 'Digital Marketing', 'GROW']] as $i => [$slug, $title, $category]) {
        $id = 'c01e0000-0000-4000-8000-00000000000' . ($i + 1);
        $courses[$id] = ['id' => $id, 'slug' => $slug, 'title' => $title, 'category' => $category, 'level' => 'Foundation',
            'summary' => "Summary of $title.", 'description' => "Description of $title. It has two sentences.",
            'cover' => '/images/' . ($slug === 'web-design-development' ? 'web-development' : $slug) . '.webp',
            'outcomes' => ['Outcome one'], 'requirements' => ['A phone'], 'syllabus' => ['Part one', 'Part two'],
            'price_minor' => null, 'currency' => 'ZMW', 'access_days' => null, 'enrollment_open' => false,
            'is_published' => true, 'sort_order' => $i];
    }
    return $courses;
}

function seed_lessons(): array
{
    $lessons = [];
    foreach (seed_courses() as $course) {
        $id = '40000000-0000-4000-8000-' . substr($course['id'], -12);
        $lessons[$id] = ['id' => $id, 'course_id' => $course['id'], 'title' => 'Sample of ' . $course['title'],
            'module_title' => 'A taste of the course', 'position' => 1,
            'body' => "First paragraph.\n\nSecond paragraph with <b>markup</b>.", 'outcome' => 'Do one thing.',
            'practice' => ['Step one'], 'checklist' => ['Check one'], 'recall_question' => 'Why?', 'recall_answer' => 'Because.',
            'tools' => 'Paper.', 'video_asset_id' => null, 'is_required' => false, 'is_published' => true, 'is_sample' => true];
    }
    return $lessons;
}

function has_access(string $userId, string $courseId): bool
{
    global $state;
    $e = $state['enrollments'][$userId . '|' . $courseId] ?? null;
    if ($e && $e['status'] === 'active' && ($e['expires_at'] === null || strtotime($e['expires_at']) > time())) {
        return true;
    }
    return membership_for($userId, $courseId) !== null;
}

/* A live membership whose plan includes the course. */
function membership_for(string $userId, string $courseId): ?array
{
    global $state;
    foreach ($state['subscriptions'] ?? [] as $sub) {
        if ($sub['user_id'] === $userId && in_array($sub['status'], ['active', 'cancelled'], true)
            && $sub['current_period_end'] && strtotime($sub['current_period_end']) > time()
            && in_array($sub['plan_id'] . '|' . $courseId, $state['plan_courses'] ?? [], true)) {
            return $sub;
        }
    }
    return null;
}

function public_attempt(array $a): array
{
    unset($a['redirect_url']);
    return $a;
}

function service_only(): void
{
    global $apikey;
    if ($apikey !== SECRET) {
        reply(401, ['message' => 'permission denied']);
    }
}

function caller_is_admin(): bool
{
    global $state;
    $u = bearer_user();
    return $u && ($state['profiles'][$u['id']]['role'] ?? '') === 'admin';
}

/* PostgREST answers a raised exception with 400 and the message. */
function require_admin_rpc(): void
{
    if (!caller_is_admin()) {
        reply(400, ['code' => 'P0001', 'message' => 'Administrator access required']);
    }
}

function filtered(array $rows, array $query): array
{
    foreach ($query as $column => $condition) {
        if (in_array($column, ['select', 'order', 'limit'], true) || !is_string($condition) || !str_starts_with($condition, 'eq.')) {
            continue;
        }
        $value = substr($condition, 3);
        $rows = array_filter($rows, fn ($row) => var_export($row[$column] ?? null, true) === var_export(
            $value === 'true' ? true : ($value === 'false' ? false : $value), true) || (string) ($row[$column] ?? '') === $value);
    }
    $rows = array_values($rows);
    if (isset($query['order'])) {
        $key = explode('.', explode(',', $query['order'])[0])[0];
        usort($rows, fn ($a, $b) => $a[$key] <=> $b[$key]);
    }
    return $rows;
}

function new_id(string $prefix): string
{
    return $prefix . sprintf('-0000-4000-8000-%012x', random_int(0, 0xffffffffffff));
}

function reply(int $status, mixed $body = null): never
{
    global $state, $stateFile;
    file_put_contents($stateFile, json_encode($state, JSON_PRETTY_PRINT));
    http_response_code($status);
    header('Content-Type: application/json');
    echo $body === null ? '' : json_encode($body);
    exit;
}

function b64(string $s): string
{
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}

function issue(string $userId): array
{
    global $state;
    // The test runner shortens this in the state file to exercise renewal.
    $exp = time() + (int) ($state['token_seconds'] ?? 3600);
    $access = b64('{"alg":"none"}') . '.' . b64(json_encode(['sub' => $userId, 'exp' => $exp])) . '.' . bin2hex(random_bytes(8));
    $refresh = bin2hex(random_bytes(12));
    $state['tokens'][$access] = $userId;
    $state['refresh'][$refresh] = $userId;
    return ['access_token' => $access, 'refresh_token' => $refresh, 'expires_in' => $exp - time(),
        'token_type' => 'bearer', 'user' => public_user($state['users'][$userId])];
}

function public_user(array $u): array
{
    return ['id' => $u['id'], 'email' => $u['email'], 'email_confirmed_at' => $u['confirmed'] ? '2026-11-16T00:00:00Z' : null,
        'is_anonymous' => false, 'user_metadata' => $u['data']];
}

function bearer_user(): ?array
{
    global $state;
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    $token = str_starts_with($auth, 'Bearer ') ? substr($auth, 7) : '';
    $id = $state['tokens'][$token] ?? null;
    if ($id === null) {
        return null;
    }
    $claims = json_decode(base64_decode(strtr(explode('.', $token)[1], '-_', '+/')), true);
    return ($claims['exp'] ?? 0) > time() ? $state['users'][$id] : null;
}

function find_user(string $email): ?array
{
    global $state;
    foreach ($state['users'] as $u) {
        if (strcasecmp($u['email'], $email) === 0) {
            return $u;
        }
    }
    return null;
}

$method = $_SERVER['REQUEST_METHOD'];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
parse_str((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_QUERY), $query);
$body = json_decode((string) file_get_contents('php://input'), true) ?: [];
$apikey = $_SERVER['HTTP_APIKEY'] ?? '';
$state['log'][] = ['method' => $method, 'path' => $path, 'query' => $query, 'apikey' => $apikey,
    'auth' => isset($_SERVER['HTTP_AUTHORIZATION'])];

// Cloudflare (/client/v4/) and Lipila (/api/v1/) requests carry their own keys.
if ((str_starts_with($path, '/auth/') || str_starts_with($path, '/rest/')) && !in_array($apikey, [PUBLISHABLE, SECRET], true)) {
    reply(401, ['message' => 'Invalid API key']);
}

switch (true) {
    case $method === 'POST' && $path === '/auth/v1/signup':
        if (find_user($body['email'] ?? '')) {
            reply(200, ['id' => 'obfuscated']); // Supabase does not reveal existing accounts
        }
        $id = sprintf('%08x-0000-4000-8000-%012x', random_int(0, 0xffffffff), random_int(0, 0xffffffffffff));
        $state['users'][$id] = ['id' => $id, 'email' => $body['email'], 'password' => $body['password'],
            'confirmed' => false, 'data' => $body['data'] ?? []];
        reply(200, ['id' => $id]);

    case $method === 'POST' && $path === '/auth/v1/verify':
        $u = find_user($body['email'] ?? '');
        if (!$u || ($body['token'] ?? '') !== CODE) {
            reply(403, ['msg' => 'Token has expired or is invalid']);
        }
        if (!$u['confirmed']) {
            $state['users'][$u['id']]['confirmed'] = true;
            // The database trigger that creates the student profile.
            $state['profiles'][$u['id']] = ['id' => $u['id'], 'full_name' => $u['data']['full_name'] ?? '',
                'phone' => $u['data']['phone'] ?? '', 'student_number' => 'OA-' . (1000 + count($state['profiles'])), 'role' => 'student'];
        }
        reply(200, issue($u['id']));

    case $method === 'POST' && $path === '/auth/v1/token' && ($query['grant_type'] ?? '') === 'password':
        $u = find_user($body['email'] ?? '');
        if (!$u || $u['password'] !== ($body['password'] ?? null)) {
            reply(400, ['error' => 'invalid_grant']);
        }
        if (!$u['confirmed']) {
            reply(400, ['error' => 'email_not_confirmed']);
        }
        reply(200, issue($u['id']));

    case $method === 'POST' && $path === '/auth/v1/token' && ($query['grant_type'] ?? '') === 'refresh_token':
        $id = $state['refresh'][$body['refresh_token'] ?? ''] ?? null;
        if ($id === null) {
            reply(400, ['error' => 'invalid_grant']);
        }
        unset($state['refresh'][$body['refresh_token']]); // refresh tokens are single use
        reply(200, issue($id));

    case $method === 'GET' && $path === '/auth/v1/user':
        $u = bearer_user();
        $u ? reply(200, public_user($u)) : reply(401, ['msg' => 'invalid JWT']);

    case $method === 'PUT' && $path === '/auth/v1/user':
        $u = bearer_user();
        if (!$u) {
            reply(401, ['msg' => 'invalid JWT']);
        }
        $state['users'][$u['id']]['password'] = $body['password'];
        reply(200, public_user($u));

    case $method === 'POST' && $path === '/auth/v1/logout':
        $u = bearer_user();
        if ($u) {
            foreach (['tokens', 'refresh'] as $kind) {
                $state[$kind] = array_filter($state[$kind], fn ($id) => $id !== $u['id']);
            }
        }
        reply(204);

    case $method === 'POST' && in_array($path, ['/auth/v1/recover', '/auth/v1/resend'], true):
        reply(200, (object) []);

    case $method === 'POST' && $path === '/rest/v1/rpc/consume_rate_limit':
        if ($apikey !== SECRET) {
            reply(401, ['message' => 'permission denied']);
        }
        $bucket = $body['p_bucket'];
        $state['limits'][$bucket] = ($state['limits'][$bucket] ?? 0) + 1;
        reply(200, $state['limits'][$bucket] <= $body['p_limit']);

    case $method === 'GET' && $path === '/rest/v1/courses':
        // Row level security: visitors and students see published courses only.
        $rows = caller_is_admin() ? $state['courses'] : array_filter($state['courses'], fn ($c) => $c['is_published']);
        reply(200, filtered($rows, $query));

    case $method === 'GET' && $path === '/rest/v1/lessons':
        // Published lessons of courses the caller can access; everything for an administrator.
        $u = bearer_user();
        $rows = caller_is_admin() ? $state['lessons'] : array_filter($state['lessons'],
            fn ($l) => $u && $l['is_published'] && has_access($u['id'], $l['course_id']));
        reply(200, filtered($rows, $query));

    case $method === 'GET' && $path === '/rest/v1/course_reviews':
        $u = bearer_user();
        $rows = caller_is_admin() ? $state['reviews'] : array_filter($state['reviews'],
            fn ($r) => $r['status'] === 'approved' || ($u && $r['student_id'] === $u['id']));
        reply(200, filtered($rows, $query));

    case $method === 'GET' && in_array($path, ['/rest/v1/lesson_progress', '/rest/v1/certificates'], true):
        $u = bearer_user();
        $table = $path === '/rest/v1/certificates' ? 'certificates' : 'progress';
        $rows = $u ? array_filter($state[$table] ?? [], fn ($r) => $r['user_id'] === $u['id']) : [];
        unset($query['revoked_at']);
        reply(200, filtered($rows, $query));

    case $method === 'POST' && preg_match('#^/client/v4/accounts/([^/]+)/stream/direct_upload$#', $path, $m) === 1:
        // Cloudflare Stream, for the video tests.
        if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer cf_test_token' || $m[1] !== 'cf_account') {
            reply(403, ['success' => false, 'errors' => [['message' => 'Authentication error']]]);
        }
        $state['stream_uploads'][] = $body;
        reply(200, ['success' => true, 'result' => ['uploadURL' => 'https://upload.videodelivery.net/test-upload', 'uid' => 'abc123def456']]);

    case $method === 'POST' && $path === '/rest/v1/rpc/lesson_playback':
        $u = bearer_user() ?? reply(400, ['message' => 'Verified sign-in required']);
        $l = $state['lessons'][$body['p_lesson_id']] ?? null;
        if (!$l || !$l['is_published'] || !has_access($u['id'], $l['course_id'])) {
            reply(400, ['message' => 'Course access required']);
        }
        $v = $state['videos'][$l['video_asset_id'] ?? ''] ?? reply(400, ['message' => 'This lesson has no video']);
        reply(200, ['provider' => $v['provider'], 'provider_asset_id' => $v['uid'], 'protection' => 'signed', 'ready' => $v['ready']]);

    case $method === 'POST' && $path === '/rest/v1/rpc/record_video_asset':
        if ($apikey !== SECRET) {
            reply(401, ['message' => 'permission denied']);
        }
        $vid = 'v-' . $body['p_provider_asset_id'];
        $state['videos'][$vid] = ['provider' => $body['p_provider'], 'uid' => $body['p_provider_asset_id'], 'ready' => $body['p_ready']];
        if ($body['p_lesson_id']) {
            $state['lessons'][$body['p_lesson_id']]['video_asset_id'] = $vid;
        }
        reply(200, ['video_asset_id' => $vid]);

    // ---------- Lipila, for the payment tests ----------
    case str_starts_with($path, '/api/v1/collections/'):
        if (($_SERVER['HTTP_X_API_KEY'] ?? '') !== 'lipila_test') {
            reply(401, ['message' => 'Invalid API key']);
        }
        if ($method === 'GET' && $path === '/api/v1/collections/check-status') {
            $c = $state['lipila'][$query['referenceId'] ?? ''] ?? reply(404, ['message' => 'Not found']);
            reply(200, ['referenceId' => $query['referenceId'], 'identifier' => $c['identifier'], 'amount' => $c['amount'],
                'currency' => 'ZMW', 'status' => $c['status'], 'type' => 'Collection', 'externalId' => 'EXT-1']);
        }
        $request = $path === '/api/v1/collections/card' ? $body['collectionRequest'] : $body;
        $ref = $request['referenceId'];
        $state['lipila'][$ref] = ['identifier' => 'LP-' . substr(md5($ref), 0, 10), 'amount' => $request['amount'], 'status' => 'Pending',
            'kind' => basename($path), 'callback' => $_SERVER['HTTP_CALLBACKURL'] ?? null, 'request' => $body];
        $out = ['identifier' => $state['lipila'][$ref]['identifier'], 'referenceId' => $ref];
        if ($path === '/api/v1/collections/card') {
            $out['cardRedirectionUrl'] = ($state['card_host'] ?? 'https://checkout.lipila.test') . '/pay/' . $ref;
        }
        reply(200, $out);

    // ---------- Payment database functions ----------
    case $method === 'POST' && $path === '/rest/v1/rpc/prepare_course_payment':
        $u = bearer_user() ?? reply(400, ['message' => 'Verified sign-in required']);
        $c = $state['courses'][$body['p_course_id']] ?? null;
        if (!$c || !$c['is_published'] || !$c['enrollment_open'] || $c['price_minor'] === null) {
            reply(400, ['message' => 'Course is not available to purchase']);
        }
        if (has_access($u['id'], $c['id'])) {
            reply(400, ['message' => 'You already have course access']);
        }
        $order = null;
        foreach ($state['orders'] ?? [] as $o) {
            if ($o['user_id'] === $u['id'] && $o['course_id'] === $c['id'] && $o['status'] === 'pending') {
                $order = $o;
            }
        }
        if (!$order) {
            $order = ['id' => new_id('0de70000'), 'user_id' => $u['id'], 'course_id' => $c['id'], 'amount_minor' => $c['price_minor'],
                'currency' => 'ZMW', 'status' => 'pending', 'access_days' => $c['access_days'], 'created_at' => date(DATE_ATOM)];
            $state['orders'][$order['id']] = $order;
        }
        if ($order['amount_minor'] !== $body['p_expected_amount']) {
            reply(400, ['message' => 'The price changed. Refresh checkout before paying']);
        }
        foreach ($state['attempts'] ?? [] as $a) {
            if (($a['order_id'] ?? '') === $order['id'] && $a['status'] === 'pending') {
                reply(200, $a + ['created' => false]);
            }
        }
        $a = ['id' => new_id('a7700000'), 'user_id' => $u['id'], 'order_id' => $order['id'], 'environment' => $body['p_environment'],
            'merchant_reference' => sprintf('%08x-0000-4000-8000-%012x', random_int(0, 0xffffffff), random_int(0, 0xffffffffffff)),
            'provider_identifier' => null, 'payment_method' => $body['p_method'], 'status' => 'pending',
            'amount_minor' => $order['amount_minor'], 'currency' => 'ZMW', 'redirect_url' => null, 'created_at' => date(DATE_ATOM)];
        $state['attempts'][$a['id']] = $a;
        reply(200, $a + ['created' => true]);

    case $method === 'POST' && $path === '/rest/v1/rpc/prepare_membership_payment':
        $u = bearer_user() ?? reply(400, ['message' => 'Verified sign-in required']);
        $price = $state['prices'][$body['p_price_id']] ?? reply(400, ['message' => 'Plan unavailable']);
        $sub = null;
        foreach ($state['subscriptions'] ?? [] as $x) {
            if ($x['user_id'] === $u['id'] && in_array($x['status'], ['pending', 'active', 'past_due'], true)) {
                $sub = $x;
            }
        }
        if (!$sub) {
            $sub = ['id' => new_id('5ab00000'), 'user_id' => $u['id'], 'plan_id' => $price['plan_id'], 'plan_price_id' => $price['id'],
                'status' => 'pending', 'current_period_start' => null, 'current_period_end' => null, 'grace_ends_at' => null,
                'cancel_at_period_end' => false, 'created_at' => date(DATE_ATOM)];
            $state['subscriptions'][$sub['id']] = $sub;
        }
        if ($sub['current_period_end'] && strtotime($sub['current_period_end']) > time()) {
            reply(400, ['message' => 'Your renewal is not due yet']);
        }
        $inv = null;
        foreach ($state['invoices'] ?? [] as $i) {
            if ($i['subscription_id'] === $sub['id'] && in_array($i['status'], ['open', 'pending', 'failed'], true)) {
                $inv = $i;
            }
        }
        if (!$inv) {
            $inv = ['id' => new_id('1e700000'), 'subscription_id' => $sub['id'], 'amount_minor' => $price['price_minor'], 'currency' => 'ZMW',
                'status' => 'open', 'period_start' => date(DATE_ATOM), 'period_end' => date(DATE_ATOM, strtotime('+1 month')),
                'due_at' => date(DATE_ATOM), 'paid_at' => null, 'created_at' => date(DATE_ATOM)];
            $state['invoices'][$inv['id']] = $inv;
        }
        if ($inv['amount_minor'] !== $body['p_expected_amount']) {
            reply(400, ['message' => 'The price changed. Refresh billing before paying']);
        }
        $a = ['id' => new_id('a7710000'), 'user_id' => $u['id'], 'invoice_id' => $inv['id'], 'environment' => $body['p_environment'],
            'merchant_reference' => sprintf('%08x-0000-4000-8000-%012x', random_int(0, 0xffffffff), random_int(0, 0xffffffffffff)),
            'provider_identifier' => null, 'payment_method' => $body['p_method'], 'status' => 'pending',
            'amount_minor' => $inv['amount_minor'], 'currency' => 'ZMW', 'redirect_url' => null, 'created_at' => date(DATE_ATOM)];
        $state['attempts'][$a['id']] = $a;
        $state['invoices'][$inv['id']]['status'] = 'pending';
        reply(200, $a + ['created' => true]);

    case $method === 'POST' && $path === '/rest/v1/rpc/bind_payment':
        service_only();
        $state['attempts'][$body['p_id']]['provider_identifier'] = $body['p_identifier'];
        $state['attempts'][$body['p_id']]['redirect_url'] = $body['p_redirect'];
        reply(204);

    case $method === 'POST' && $path === '/rest/v1/rpc/payment_attempt':
        service_only();
        reply(200, $state['attempts'][$body['p_id']] ?? null);

    case $method === 'POST' && $path === '/rest/v1/rpc/find_payment':
        service_only();
        foreach ($state['attempts'] ?? [] as $a) {
            if (in_array($a['merchant_reference'], [$body['p_reference'], $body['p_identifier']], true)
                || in_array($a['provider_identifier'], [$body['p_reference'], $body['p_identifier']], true)) {
                reply(200, $a);
            }
        }
        reply(200, null);

    case $method === 'POST' && $path === '/rest/v1/rpc/pending_payments':
        service_only();
        reply(200, array_values(array_filter($state['attempts'] ?? [], fn ($a) => $a['status'] === 'pending')));

    case $method === 'POST' && $path === '/rest/v1/rpc/refresh_memberships':
        service_only();
        $state['memberships_refreshed'] = ($state['memberships_refreshed'] ?? 0) + 1;
        reply(204);

    case $method === 'POST' && $path === '/rest/v1/rpc/settle_payment':
        service_only();
        $a = $state['attempts'][$body['p_id']] ?? reply(400, ['message' => 'Unknown payment']);
        if ($body['p_reference'] !== $a['merchant_reference'] || $body['p_environment'] !== $a['environment']
            || $body['p_amount'] !== $a['amount_minor'] || $body['p_currency'] !== 'ZMW' || $body['p_type'] !== 'Collection') {
            reply(400, ['message' => 'Payment evidence mismatch']);
        }
        if (isset($state['events'][$body['p_event_id']])) {
            reply(200, ['status' => $a['status']]);  // a replayed event changes nothing
        }
        $state['events'][$body['p_event_id']] = $body['p_status'];
        if ($a['status'] !== 'pending' || $body['p_status'] === 'Pending') {
            reply(200, ['status' => $a['status']]);
        }
        if ($body['p_status'] === 'Successful') {
            if (isset($a['order_id'])) {
                $o = $state['orders'][$a['order_id']];
                $state['enrollments'][$o['user_id'] . '|' . $o['course_id']] = ['user_id' => $o['user_id'], 'course_id' => $o['course_id'],
                    'status' => 'active', 'source' => 'payment', 'created_at' => date(DATE_ATOM),
                    'expires_at' => $o['access_days'] ? date(DATE_ATOM, strtotime('+' . $o['access_days'] . ' days')) : null];
                $state['orders'][$o['id']]['status'] = 'paid';
            } else {
                $inv = $state['invoices'][$a['invoice_id']];
                $state['invoices'][$inv['id']]['status'] = 'paid';
                $sid = $inv['subscription_id'];
                $state['subscriptions'][$sid] = array_merge($state['subscriptions'][$sid], ['status' => 'active',
                    'current_period_start' => date(DATE_ATOM), 'current_period_end' => date(DATE_ATOM, strtotime('+1 month')),
                    'grace_ends_at' => date(DATE_ATOM, strtotime('+1 month +3 days'))]);
            }
        } elseif (isset($a['invoice_id'])) {
            $state['invoices'][$a['invoice_id']]['status'] = 'failed';
        }
        $state['attempts'][$a['id']]['status'] = $body['p_status'] === 'Successful' ? 'successful' : 'failed';
        reply(200, ['status' => $state['attempts'][$a['id']]['status']]);

    case $method === 'POST' && $path === '/rest/v1/rpc/payment_history':
        $u = bearer_user() ?? reply(400, ['message' => 'Verified sign-in required']);
        reply(200, array_values(array_map('public_attempt', array_filter($state['attempts'] ?? [], fn ($a) => $a['user_id'] === $u['id']))));

    case $method === 'POST' && $path === '/rest/v1/rpc/cancel_membership':
        $u = bearer_user() ?? reply(400, ['message' => 'Verified sign-in required']);
        if (($state['subscriptions'][$body['p_id']]['user_id'] ?? '') !== $u['id']) {
            reply(400, ['message' => 'Membership unavailable']);
        }
        $state['subscriptions'][$body['p_id']]['cancel_at_period_end'] = $body['p_cancel'];
        reply(204);

    case $method === 'POST' && $path === '/rest/v1/rpc/set_course_access_days':
        require_admin_rpc();
        $state['courses'][$body['p_id']]['access_days'] = $body['p_days'];
        reply(204);

    case $method === 'POST' && $path === '/rest/v1/rpc/save_membership_plan':
        require_admin_rpc();
        $id = $body['p_id'] ?? new_id('91a00000');
        $state['plans'][$id] = ['id' => $id, 'slug' => $state['plans'][$id]['slug'] ?? $body['p_slug'], 'name' => $body['p_name'],
            'description' => $body['p_description'], 'features' => $body['p_features'], 'is_active' => $body['p_active'],
            'grace_days' => $body['p_grace'], 'sort_order' => 0];
        $state['plan_courses'] = array_values(array_filter($state['plan_courses'] ?? [], fn ($pc) => !str_starts_with($pc, $id . '|')));
        foreach ($body['p_courses'] as $courseId) {
            $state['plan_courses'][] = $id . '|' . $courseId;
        }
        if ($body['p_price'] !== null) {
            foreach ($state['prices'] ?? [] as $pid => $pr) {
                if ($pr['plan_id'] === $id) {
                    $state['prices'][$pid]['is_active'] = false;
                }
            }
            $pid = new_id('9a1c0000');
            $state['prices'][$pid] = ['id' => $pid, 'plan_id' => $id, 'price_minor' => $body['p_price'], 'currency' => 'ZMW',
                'interval_unit' => $body['p_unit'], 'interval_count' => $body['p_count'], 'is_active' => true, 'created_at' => date(DATE_ATOM)];
        }
        reply(200, $id);

    case $method === 'GET' && in_array($path, ['/rest/v1/subscription_plans', '/rest/v1/plan_prices', '/rest/v1/subscription_plan_courses'], true):
        $admin = caller_is_admin();
        if ($path === '/rest/v1/subscription_plans') {
            $rows = array_filter($state['plans'] ?? [], fn ($p) => $admin || $p['is_active']);
        } elseif ($path === '/rest/v1/plan_prices') {
            $rows = array_filter($state['prices'] ?? [], fn ($p) => $admin || ($p['is_active'] && ($state['plans'][$p['plan_id']]['is_active'] ?? false)));
        } else {
            $rows = [];
            foreach ($state['plan_courses'] ?? [] as $pc) {
                [$planId, $courseId] = explode('|', $pc);
                if ($admin || ($state['plans'][$planId]['is_active'] ?? false)) {
                    $rows[] = ['plan_id' => $planId, 'course_id' => $courseId];
                }
            }
        }
        reply(200, filtered($rows, $query));

    case $method === 'GET' && in_array($path, ['/rest/v1/orders', '/rest/v1/subscriptions', '/rest/v1/subscription_invoices'], true):
        $u = bearer_user();
        $own = $u ? $u['id'] : '-';
        $rows = match ($path) {
            '/rest/v1/orders' => array_filter($state['orders'] ?? [], fn ($o) => $o['user_id'] === $own),
            '/rest/v1/subscriptions' => array_filter($state['subscriptions'] ?? [], fn ($x) => $x['user_id'] === $own),
            default => array_filter($state['invoices'] ?? [], fn ($i) => ($state['subscriptions'][$i['subscription_id']]['user_id'] ?? '') === $own),
        };
        reply(200, filtered($rows, $query));

    case $method === 'POST' && $path === '/rest/v1/rpc/effective_course_access':
        $u = bearer_user() ?? reply(400, ['message' => 'Verified sign-in required']);
        $rows = [];
        foreach ($state['enrollments'] ?? [] as $e) {
            if ($e['user_id'] === $u['id'] && $e['status'] === 'active' && ($e['expires_at'] === null || strtotime($e['expires_at']) > time())) {
                $rows[$e['course_id']] = ['course_id' => $e['course_id'], 'access_source' => $e['source'] === 'payment' ? 'purchase' : 'grant',
                    'expires_at' => $e['expires_at'], 'plan_id' => null];
            }
        }
        foreach ($state['plan_courses'] ?? [] as $pc) {
            [$planId, $courseId] = explode('|', $pc);
            $sub = membership_for($u['id'], $courseId);
            if ($sub && !isset($rows[$courseId])) {
                $rows[$courseId] = ['course_id' => $courseId, 'access_source' => 'subscription', 'expires_at' => $sub['current_period_end'], 'plan_id' => $planId];
            }
        }
        reply(200, array_values($rows));

    case $method === 'POST' && $path === '/rest/v1/rpc/self_enroll':
        $u = bearer_user() ?? reply(400, ['message' => 'Verified sign-in required']);
        $c = $state['courses'][$body['p_course_id']] ?? null;
        if (!$c || !$c['is_published'] || !$c['enrollment_open']) {
            reply(400, ['message' => 'Course is not open for enrolment']);
        }
        if ($c['price_minor'] !== null) {
            reply(400, ['message' => 'This course requires payment']);
        }
        $state['enrollments'][$u['id'] . '|' . $c['id']] ??= ['user_id' => $u['id'], 'course_id' => $c['id'],
            'status' => 'active', 'source' => 'grant', 'expires_at' => null, 'created_at' => date(DATE_ATOM)];
        reply(200, ['created' => true]);

    case $method === 'POST' && $path === '/rest/v1/rpc/grant_enrollment':
        require_admin_rpc();
        $key = $body['p_user_id'] . '|' . $body['p_course_id'];
        $state['enrollments'][$key] = array_merge($state['enrollments'][$key] ?? ['source' => 'grant', 'created_at' => date(DATE_ATOM)],
            ['user_id' => $body['p_user_id'], 'course_id' => $body['p_course_id'], 'status' => 'active', 'expires_at' => $body['p_expires_at']]);
        reply(200, ['user_id' => $body['p_user_id']]);

    case $method === 'POST' && $path === '/rest/v1/rpc/revoke_enrollment':
        require_admin_rpc();
        $key = $body['p_user_id'] . '|' . $body['p_course_id'];
        if (($state['enrollments'][$key]['status'] ?? '') !== 'active') {
            reply(400, ['message' => 'This student has no active enrolment in that course']);
        }
        $state['enrollments'][$key]['status'] = 'revoked';
        reply(200, ['status' => 'revoked']);

    case $method === 'POST' && $path === '/rest/v1/rpc/find_students':
        require_admin_rpc();
        $q = strtolower(trim($body['p_query'] ?? ''));
        $found = [];
        foreach ($state['profiles'] as $p) {
            $email = strtolower($state['users'][$p['id']]['email']);
            if ($email === $q || strtolower($p['student_number']) === $q || str_contains(strtolower($p['full_name']), $q)) {
                $found[] = $p + ['email' => $email, 'created_at' => '2026-11-16T00:00:00Z', 'enrollments' => array_values(array_filter(
                    $state['enrollments'] ?? [], fn ($e) => $e['user_id'] === $p['id']))];
            }
        }
        reply(200, $found);

    case $method === 'POST' && $path === '/rest/v1/rpc/save_lesson_progress':
        $u = bearer_user() ?? reply(400, ['message' => 'Verified sign-in required']);
        $l = $state['lessons'][$body['p_lesson_id']] ?? null;
        if (!$l || !$l['is_published'] || !has_access($u['id'], $l['course_id'])) {
            reply(400, ['message' => 'Course access required']);
        }
        $key = $u['id'] . '|' . $l['id'];
        $state['progress'][$key] = array_merge($state['progress'][$key] ?? ['user_id' => $u['id'], 'lesson_id' => $l['id'],
            'completed_at' => null], ['checklist_done' => $body['p_checklist_done']]);
        reply(200, ['practice_done' => !in_array(false, $body['p_checklist_done'], true)]);

    case $method === 'POST' && $path === '/rest/v1/rpc/complete_lesson':
        $u = bearer_user() ?? reply(400, ['message' => 'Verified sign-in required']);
        $l = $state['lessons'][$body['p_lesson_id']] ?? null;
        if (!$l || !$l['is_published'] || !has_access($u['id'], $l['course_id'])) {
            reply(400, ['message' => 'Course access required']);
        }
        $key = $u['id'] . '|' . $l['id'];
        $state['progress'][$key] = array_merge($state['progress'][$key] ?? ['user_id' => $u['id'], 'lesson_id' => $l['id'],
            'checklist_done' => []], ['completed_at' => $state['progress'][$key]['completed_at'] ?? date(DATE_ATOM)]);
        $required = array_filter($state['lessons'], fn ($x) => $x['course_id'] === $l['course_id'] && $x['is_required'] && $x['is_published']);
        $left = array_filter($required, fn ($x) => empty($state['progress'][$u['id'] . '|' . $x['id']]['completed_at']));
        $certificate = null;
        if ($required && !$left) {
            $ckey = $u['id'] . '|' . $l['course_id'];
            $state['certificates'][$ckey] ??= ['id' => sprintf('ce000000-0000-4000-8000-%012x', random_int(0, 0xffffffffffff)),
                'user_id' => $u['id'], 'course_id' => $l['course_id'], 'student_name' => $state['profiles'][$u['id']]['full_name'],
                'student_number' => $state['profiles'][$u['id']]['student_number'],
                'course_title' => $state['courses'][$l['course_id']]['title'], 'issued_at' => date(DATE_ATOM)];
            $certificate = $state['certificates'][$ckey]['id'];
        }
        reply(200, ['completed' => true, 'certificate_id' => $certificate]);

    case $method === 'POST' && $path === '/rest/v1/rpc/submit_course_review':
        $u = bearer_user() ?? reply(400, ['message' => 'Verified sign-in required']);
        if (!has_access($u['id'], $body['p_course_id'])) {
            reply(400, ['message' => 'Course access required']);
        }
        $id = sprintf('7e000000-0000-4000-8000-%012x', crc32($u['id'] . $body['p_course_id']));
        $state['reviews'][$id] = ['id' => $id, 'course_id' => $body['p_course_id'], 'student_id' => $u['id'],
            'rating' => $body['p_rating'], 'comment' => trim($body['p_comment']), 'status' => 'pending',
            'reviewer_name' => explode(' ', $state['profiles'][$u['id']]['full_name'])[0], 'created_at' => date(DATE_ATOM)];
        reply(200, ['id' => $id, 'status' => 'pending']);

    case $method === 'POST' && $path === '/rest/v1/rpc/course_outline':
        // Like the migration: titles and order only, for a published course's published lessons.
        if (!empty($state['no_outline'])) {
            reply(404, ['message' => 'Could not find the function public.course_outline']);
        }
        $out = [];
        foreach ($state['courses'] as $c) {
            if ($c['slug'] === ($body['p_course_slug'] ?? '') && $c['is_published']) {
                foreach ($state['lessons'] as $l) {
                    if ($l['course_id'] === $c['id'] && $l['is_published']) {
                        $out[] = ['title' => $l['title'], 'module_title' => $l['module_title'], 'position' => $l['position'],
                            'is_sample' => !empty($l['is_sample']), 'has_video' => !empty($l['video_asset_id'])];
                    }
                }
            }
        }
        usort($out, fn ($a, $b) => $a['position'] <=> $b['position']);
        reply(200, $out);

    case $method === 'POST' && $path === '/rest/v1/rpc/sample_lesson':
        foreach ($state['courses'] as $c) {
            if ($c['slug'] === ($body['p_course_slug'] ?? '') && $c['is_published']) {
                foreach ($state['lessons'] as $l) {
                    if ($l['course_id'] === $c['id'] && $l['is_sample'] && $l['is_published']) {
                        unset($l['video_asset_id'], $l['is_required'], $l['is_published']);
                        reply(200, $l);
                    }
                }
            }
        }
        reply(200, null);

    case $method === 'POST' && $path === '/rest/v1/rpc/save_course':
        require_admin_rpc();
        foreach ($state['courses'] as $c) {
            if ($c['slug'] === $body['p_slug'] && $c['id'] !== $body['p_id']) {
                reply(400, ['code' => 'P0001', 'message' => 'Another course already uses that web address']);
            }
        }
        if (!preg_match('#^(/images/|uploads/covers/)[a-z0-9_-]+\.(webp|jpg|jpeg|png)$#', (string) $body['p_cover'])) {
            reply(400, ['code' => 'P0001', 'message' => 'Upload a cover image']);
        }
        $id = $body['p_id'] ?? new_id('c0ffee00');
        $existing = $state['courses'][$id] ?? ['id' => $id, 'is_published' => false, 'enrollment_open' => false,
            'price_minor' => null, 'currency' => 'ZMW', 'access_days' => null];
        $state['courses'][$id] = array_merge($existing, ['slug' => $body['p_slug'], 'title' => $body['p_title'],
            'category' => $body['p_category'], 'level' => $body['p_level'] ?: 'Foundation', 'summary' => $body['p_summary'],
            'description' => $body['p_description'], 'cover' => $body['p_cover'], 'outcomes' => $body['p_outcomes'],
            'requirements' => $body['p_requirements'], 'syllabus' => $body['p_syllabus'], 'sort_order' => $body['p_sort_order']]);
        reply(200, ['id' => $id]);

    case $method === 'POST' && $path === '/rest/v1/rpc/upsert_course':
        require_admin_rpc();
        if ($body['p_enrollment_open'] && !$body['p_is_published']) {
            reply(400, ['code' => '23514', 'message' => 'new row for relation "courses" violates check constraint "courses_check"']);
        }
        $state['courses'][$body['p_id']] = array_merge($state['courses'][$body['p_id']], ['title' => $body['p_title'],
            'summary' => $body['p_summary'], 'price_minor' => $body['p_price_minor'],
            'is_published' => $body['p_is_published'], 'enrollment_open' => $body['p_enrollment_open']]);
        reply(200, ['id' => $body['p_id']]);

    case $method === 'POST' && in_array($path, ['/rest/v1/rpc/create_lesson', '/rest/v1/rpc/update_lesson'], true):
        require_admin_rpc();
        $id = $body['p_lesson_id'] ?? new_id('4e550000');
        $courseId = $body['p_course_id'] ?? $state['lessons'][$id]['course_id'];
        foreach ($state['lessons'] as $l) {
            if ($l['course_id'] === $courseId && $l['position'] === $body['p_position'] && $l['id'] !== $id) {
                reply(400, ['code' => 'P0001', 'message' => 'Another lesson in this course already has that position']);
            }
        }
        $state['lessons'][$id] = array_merge($state['lessons'][$id] ?? ['id' => $id, 'course_id' => $courseId,
            'video_asset_id' => null, 'is_required' => true, 'is_published' => false, 'is_sample' => false], [
            'title' => $body['p_title'], 'module_title' => $body['p_module_title'], 'position' => $body['p_position'],
            'body' => $body['p_body'], 'outcome' => $body['p_outcome'], 'practice' => $body['p_practice'],
            'checklist' => $body['p_checklist'], 'recall_question' => $body['p_recall_question'],
            'recall_answer' => $body['p_recall_answer'], 'tools' => $body['p_tools']]
            + (array_key_exists('p_is_required', $body) ? ['is_required' => $body['p_is_required']] : []));
        reply(200, ['id' => $id]);

    case $method === 'POST' && $path === '/rest/v1/rpc/publish_lesson':
        require_admin_rpc();
        $state['lessons'][$body['p_lesson_id']]['is_published'] = $body['p_is_published'];
        reply(200, ['id' => $body['p_lesson_id']]);

    case $method === 'POST' && $path === '/rest/v1/rpc/set_sample_lesson':
        require_admin_rpc();
        foreach ($state['lessons'] as $id => $l) {
            if ($l['course_id'] === $body['p_course_id']) {
                $state['lessons'][$id]['is_sample'] = $id === $body['p_lesson_id'];
            }
        }
        reply(200, ['course_id' => $body['p_course_id']]);

    case $method === 'POST' && $path === '/rest/v1/rpc/moderate_course_review':
        require_admin_rpc();
        $state['reviews'][$body['p_review_id']]['status'] = $body['p_status'];
        reply(200, ['id' => $body['p_review_id']]);

    case $path === '/rest/v1/profiles':
        // Row level security: only the caller's own profile is visible.
        $u = bearer_user();
        $own = $u && isset($state['profiles'][$u['id']]) ? $u['id'] : null;
        $wanted = isset($query['id']) ? substr($query['id'], 3) : null;
        $rows = ($own !== null && ($wanted === null || $wanted === $own)) ? [$state['profiles'][$own]] : [];
        if ($method === 'GET') {
            reply(200, $rows);
        }
        if ($method === 'PATCH') {
            foreach ($rows as $row) {
                $state['profiles'][$row['id']] = array_merge($row, array_intersect_key($body, ['full_name' => 1, 'phone' => 1]));
            }
            reply(200, array_values(array_map(fn ($r) => $state['profiles'][$r['id']], $rows)));
        }
}

reply(404, ['message' => 'mock: no route for ' . $method . ' ' . $path]);
