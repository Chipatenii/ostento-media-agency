<?php
/*
 * Student sessions. Supabase issues an access token (about an hour) and a
 * refresh token; both are kept in HttpOnly cookies that page scripts cannot
 * read, scoped to /academy/. renew_session() runs at the start of every
 * account page and endpoint, so a returning student with a valid refresh
 * token is never shown a signed-out page.
 */
declare(strict_types=1);

const ACCESS_COOKIE = 'oa_access';
const REFRESH_COOKIE = 'oa_refresh';
const SESSION_SECONDS = 60 * 60 * 24 * 30;
const RENEW_WITHIN_SECONDS = 60;

function cookie_options(int $lifetime): array
{
    return [
        'expires' => $lifetime > 0 ? time() + $lifetime : time() - 3600,
        'path' => '/academy/',
        'secure' => secure_cookies(),
        'httponly' => true,
        'samesite' => 'Lax',
    ];
}

function save_session(array $session): void
{
    $access = (string) ($session['access_token'] ?? '');
    $refresh = (string) ($session['refresh_token'] ?? '');
    if ($access === '' || $refresh === '') {
        throw new SupabaseError(502, 'Please sign in again.');
    }
    $expires = max(60, (int) ($session['expires_in'] ?? 3600));
    setcookie(ACCESS_COOKIE, $access, cookie_options($expires));
    setcookie(REFRESH_COOKIE, $refresh, cookie_options(SESSION_SECONDS));
    // This request sees the new tokens straight away.
    $_COOKIE[ACCESS_COOKIE] = $access;
    $_COOKIE[REFRESH_COOKIE] = $refresh;
}

function clear_session(): void
{
    setcookie(ACCESS_COOKIE, '', cookie_options(0));
    setcookie(REFRESH_COOKIE, '', cookie_options(0));
    unset($_COOKIE[ACCESS_COOKIE], $_COOKIE[REFRESH_COOKIE]);
}

/* Unverified on purpose: this only decides whether to spend a refresh call.
   current_student() still validates the token with Supabase before trusting it. */
function token_needs_renewal(?string $token): bool
{
    if (!$token) {
        return true;
    }
    $parts = explode('.', $token);
    if (count($parts) < 2) {
        return true;
    }
    $claims = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/'), true), true);
    if (!is_array($claims) || !is_int($claims['exp'] ?? null)) {
        return true;
    }
    return $claims['exp'] - time() < RENEW_WITHIN_SECONDS;
}

function renew_session(): void
{
    $refresh = $_COOKIE[REFRESH_COOKIE] ?? '';
    if ($refresh === '' || !supabase_configured() || !token_needs_renewal($_COOKIE[ACCESS_COOKIE] ?? null)) {
        return;
    }
    try {
        [$status, $data] = auth_api('POST', 'token', ['grant_type' => 'refresh_token'], ['refresh_token' => $refresh]);
    } catch (SupabaseError) {
        // Supabase unreachable: keep the cookies so a later request can retry
        // rather than signing the student out over a transient failure.
        return;
    }
    if ($status >= 400 && $status < 500) {
        clear_session();
        return;
    }
    if ($status === 200 && is_array($data) && !empty($data['access_token']) && !empty($data['refresh_token'])) {
        save_session($data);
    }
}

/**
 * The signed-in, email-verified student, or null. Memoised for the request.
 * @return array{user:array,profile:array,token:string}|null
 */
function current_student(): ?array
{
    static $memo = false;
    if ($memo !== false) {
        return $memo;
    }
    $memo = null;
    $token = $_COOKIE[ACCESS_COOKIE] ?? '';
    if ($token === '' || !supabase_configured()) {
        return null;
    }
    try {
        [$status, $user] = auth_api('GET', 'user', [], null, $token);
        if ($status !== 200 || !is_array($user) || empty($user['id'])
            || empty($user['email_confirmed_at']) || !empty($user['is_anonymous'])) {
            return null;
        }
        $profiles = db('profiles?select=*&id=eq.' . rawurlencode($user['id']), ['token' => $token]);
        if (!is_array($profiles) || empty($profiles[0])) {
            return null;
        }
        $memo = ['user' => $user, 'profile' => $profiles[0], 'token' => $token];
    } catch (SupabaseError) {
        return null;
    }
    return $memo;
}

/* Gated pages call this, so a visitor is sent to sign in and never receives
   the page. The destination travels along so they land where they were going. */
function require_student(): array
{
    $student = current_student();
    if ($student === null) {
        $next = safe_next($_SERVER['REQUEST_URI'] ?? '');
        header('Location: ' . academy_url('account.php') . '?next=' . rawurlencode($next), true, 303);
        exit;
    }
    return $student;
}
