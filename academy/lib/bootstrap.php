<?php
/*
 * Shared setup for every Academy PHP page and endpoint.
 *
 * The secrets (Supabase keys and, later, payment and video credentials) live
 * in a settings file OUTSIDE public_html, so the web server can never serve
 * it. See config.example.php for the file and where it goes.
 */
declare(strict_types=1);

require __DIR__ . '/supabase.php';
require __DIR__ . '/session.php';
require __DIR__ . '/validate.php';
require __DIR__ . '/layout.php';
require __DIR__ . '/catalogue.php';
require __DIR__ . '/learning.php';
require __DIR__ . '/ui.php';
require __DIR__ . '/shell.php';
require __DIR__ . '/video.php';
require __DIR__ . '/payments.php';

function academy_config(): array
{
    static $config = null;
    if ($config === null) {
        // public_html/academy/lib -> three levels up is the account home folder.
        $path = getenv('OSTENTO_ACADEMY_CONFIG') ?: dirname(__DIR__, 3) . '/ostento-academy-config.php';
        $loaded = is_file($path) ? require $path : [];
        $config = is_array($loaded) ? $loaded : [];
    }
    return $config;
}

function setting(string $name): string
{
    $value = academy_config()[$name] ?? '';
    if (is_bool($value)) {
        return $value ? 'true' : 'false';
    }
    return is_scalar($value) ? trim((string) $value) : '';
}

/* Accounts stay closed until they are switched on in the settings file. The
   secret key is required as well: the sign-in throttling is stored with it,
   and a silently disabled limiter is worse than none. */
function accounts_enabled(): bool
{
    return setting('ACCOUNTS_ENABLED') === 'true' && supabase_configured() && has_service_key();
}

/* SIGN_IN_ENABLED lets existing accounts (the administrators) sign in while
   student registration is still closed. New accounts need ACCOUNTS_ENABLED. */
function sign_in_enabled(): bool
{
    return accounts_enabled()
        || (setting('SIGN_IN_ENABLED') === 'true' && supabase_configured() && has_service_key());
}

/* No fallback on purpose. A wrong origin breaks every form submission and
   points verification emails at the wrong address, so a missing one is loud. */
function site_origin(): string
{
    $parts = parse_url(setting('SITE_URL'));
    if (empty($parts['scheme']) || empty($parts['host'])) {
        throw new RuntimeException('SITE_URL is not set in the Academy settings file.');
    }
    return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
}

/* Secure cookies everywhere except a plain-HTTP local test server. */
function secure_cookies(): bool
{
    return !str_starts_with(setting('SITE_URL'), 'http://');
}

/* Root-relative address of an Academy page, e.g. academy_url('account.php'). */
function academy_url(string $page): string
{
    return '/academy/' . ltrim($page, '/');
}

function h(?string $text): string
{
    return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/* Every account page is personal: never cached, never framed, never indexed. */
function private_page_headers(): void
{
    header('Cache-Control: private, no-store');
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('X-Robots-Tag: noindex, nofollow');
}
