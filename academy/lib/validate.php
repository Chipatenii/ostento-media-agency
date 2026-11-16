<?php
/*
 * Input checks, request guards and the sign-in throttle. The rules match the
 * original Academy exactly, so the two never disagree about what is valid.
 */
declare(strict_types=1);

/* A message that is safe to show the student as it is. */
final class InputError extends RuntimeException
{
}

function valid_email(mixed $value): string
{
    $email = is_string($value) ? trim($value) : '';
    if ($email === '' || strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        throw new InputError('Enter a valid email address.');
    }
    return $email;
}

function valid_new_password(mixed $value): string
{
    $password = is_string($value) ? $value : '';
    if (mb_strlen($password) < 12) {
        throw new InputError('Use at least 12 characters.');
    }
    if (mb_strlen($password) > 128) {
        throw new InputError('Use no more than 128 characters.');
    }
    return $password;
}

/** @return array{full_name:string,phone:string} */
function valid_profile(array $input): array
{
    $name = is_string($input['full_name'] ?? null) ? trim($input['full_name']) : '';
    $phone = is_string($input['phone'] ?? null) ? trim($input['phone']) : '';
    if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
        throw new InputError('Enter your full name.');
    }
    if (!preg_match('/^\+?[0-9 ()-]{7,22}$/', $phone)) {
        throw new InputError('Enter a valid contact number.');
    }
    return ['full_name' => $name, 'phone' => $phone];
}

function valid_uuid(mixed $value): ?string
{
    return is_string($value) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value)
        ? strtolower($value) : null;
}

/* Where a student may be sent after signing in. Anything else, including
   another site or a protocol-relative address, falls back to the default. */
const DEFAULT_NEXT = '/academy/dashboard.php';
const NEXT_PAGES = [
    '/academy/account.php',
    '/academy/dashboard.php',
    '/academy/certificates.php',
    '/academy/certificate.php',
    '/academy/billing.php',
    '/academy/checkout.php',
    '/academy/learn.php',
    '/academy/enroll.php',
];

function safe_next(mixed $value): string
{
    if (!is_string($value) || !str_starts_with($value, '/') || str_starts_with($value, '//')
        || preg_match('/[\\\\\r\n]/', $value)) {
        return DEFAULT_NEXT;
    }
    $path = strtok($value, '?#');
    return in_array($path, NEXT_PAGES, true) || preg_match('#^/academy/admin/([a-z-]+\.php)?$#', $path)
        ? $value : DEFAULT_NEXT;
}

/* Forms may only be submitted from this site. */
function same_origin(): bool
{
    try {
        return ($_SERVER['HTTP_ORIGIN'] ?? '') === site_origin();
    } catch (RuntimeException) {
        return false;
    }
}

/* cPanel hosting puts a proxy in front of Apache. REMOTE_ADDR is the visitor
   unless it is the proxy itself, in which case the forwarded address is used.
   None of these is trustworthy alone, which is why emails are throttled too. */
function client_address(): string
{
    $remote = $_SERVER['REMOTE_ADDR'] ?? '';
    $public = filter_var($remote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    if ($public === false) {
        foreach (['HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR'] as $header) {
            $candidate = trim(explode(',', $_SERVER[$header] ?? '')[0]);
            if (filter_var($candidate, FILTER_VALIDATE_IP)) {
                return $candidate;
            }
        }
    }
    return $remote !== '' ? $remote : 'unknown';
}

/* The counter only has to recognise the same subject again, so it stores a
   digest, never the address or email itself. */
function bucket_key(string $scope, string $subject): string
{
    return $scope . ':' . substr(hash('sha256', $subject), 0, 32);
}

function within_limit(string $bucket, int $limit, int $windowSeconds): bool
{
    try {
        $allowed = db('rpc/consume_rate_limit', [
            'service' => true,
            'method' => 'POST',
            'body' => ['p_bucket' => $bucket, 'p_limit' => $limit, 'p_window_seconds' => $windowSeconds],
        ]);
        return $allowed !== false;
    } catch (SupabaseError) {
        // A counter outage must not lock every student out. Supabase Auth
        // still throttles underneath.
        error_log('Rate limit check failed ' . strtok($bucket, ':'));
        return true;
    }
}

function json_response(array $body, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function read_json_body(): array
{
    $raw = file_get_contents('php://input', false, null, 0, 32768);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($data)) {
        throw new InputError('Please try again.');
    }
    return $data;
}

/* A per-account form token for classic HTML forms, on top of the
   same-origin check. It cannot be computed without the server's secret key. */
function form_token(array $account): string
{
    $key = setting('SUPABASE_SECRET_KEY') ?: setting('SUPABASE_PUBLISHABLE_KEY');
    return hash_hmac('sha256', 'academy-form|' . $account['user']['id'], $key);
}

function form_field(array $account): string
{
    return '<input type="hidden" name="csrf" value="' . h(form_token($account)) . '">';
}

/* True for a genuine form submission from this site by this account. */
function form_posted(array $account): bool
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        return false;
    }
    $token = is_string($_POST['csrf'] ?? null) ? $_POST['csrf'] : '';
    if (!same_origin() || !hash_equals(form_token($account), $token)) {
        http_response_code(403);
        exit('This form has expired. Go back, reload the page and try again.');
    }
    return true;
}

function post_text(string $name): string
{
    $value = $_POST[$name] ?? '';
    return is_string($value) ? trim(str_replace("\r\n", "\n", $value)) : '';
}

/** One item per line, blank lines dropped. */
function post_lines(string $name): array
{
    return array_values(array_filter(array_map('trim', explode("\n", post_text($name))), 'strlen'));
}

function post_flag(string $name): bool
{
    return ($_POST[$name] ?? '') === '1';
}

/* Guards shared by every JSON endpoint. */
function guard_json_request(string ...$methods): void
{
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', $methods, true)) {
        json_response(['error' => 'Method not allowed.'], 405);
    }
    if (!same_origin()) {
        json_response(['error' => 'Please submit this form from the Ostento website.'], 403);
    }
}
