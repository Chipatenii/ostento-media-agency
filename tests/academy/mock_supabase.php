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
$state = is_array($state) ? $state : ['users' => [], 'tokens' => [], 'refresh' => [], 'profiles' => [], 'limits' => [], 'log' => []];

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

if (!in_array($apikey, [PUBLISHABLE, SECRET], true)) {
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
