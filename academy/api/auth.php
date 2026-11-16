<?php
/*
 * Sign-in actions for academy/account.php, as JSON:
 * signup, login, verify, resend, recover, reset, accept, refresh, logout.
 * Ported from the original Academy's /api/auth, with the same limits and
 * the same messages.
 */
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';

const WINDOW_SECONDS = 15 * 60;
const TOO_MANY = 'Too many attempts. Please wait a few minutes and try again.';
// A six-digit code is guessable if verification is unthrottled, so verify is
// the tightest bucket. Session actions are not limited by address at all.
const ADDRESS_LIMITS = ['verify' => 20, 'login' => 30, 'signup' => 10, 'recover' => 10, 'resend' => 10, 'reset' => 10];
const EMAIL_LIMITS = ['verify' => 5, 'login' => 10, 'signup' => 3, 'recover' => 3, 'resend' => 3];
const ACTIONS = ['signup', 'login', 'verify', 'recover', 'reset', 'resend', 'logout', 'refresh', 'accept'];

const SIGN_UP_ACTIONS = ['signup', 'resend'];

guard_json_request('POST');
if (!supabase_configured() || (setting('ACCOUNTS_ENABLED') !== 'true' && setting('SIGN_IN_ENABLED') !== 'true')) {
    json_response(['error' => 'Student registration opens soon. You can explore the free lessons now.'], 503);
}
if (!has_service_key()) {
    json_response(['error' => 'Student accounts are not fully configured yet. Please try again later.'], 503);
}

try {
    $body = read_json_body();
    $action = $body['action'] ?? '';
    if (!in_array($action, ACTIONS, true)) {
        throw new InputError('Please try again.');
    }
    if (in_array($action, SIGN_UP_ACTIONS, true) && !accounts_enabled()) {
        json_response(['error' => 'Student registration opens soon. You can explore the free lessons now.'], 503);
    }

    // Per address first, so one attacker cannot spend every student's budget,
    // then per email, so a botnet cannot spread a guessing run across addresses.
    $perAddress = ADDRESS_LIMITS[$action] ?? null;
    if ($perAddress && !within_limit(bucket_key('ip:' . $action, client_address()), $perAddress, WINDOW_SECONDS)) {
        json_response(['error' => TOO_MANY], 429);
    }

    $redirectTo = site_origin() . academy_url('account.php');

    if ($action === 'logout') {
        $token = $_COOKIE[ACCESS_COOKIE] ?? '';
        if ($token !== '') {
            try {
                auth_api('POST', 'logout', [], null, $token);
            } catch (SupabaseError) {
                // Signing out locally still matters if Supabase is unreachable.
            }
        }
        clear_session();
        json_response(['redirect' => academy_url('account.php')]);
    }

    if ($action === 'refresh') {
        $refresh = $_COOKIE[REFRESH_COOKIE] ?? '';
        if ($refresh === '') {
            json_response(['error' => 'Please sign in to continue.'], 401);
        }
        [$status, $data] = auth_api('POST', 'token', ['grant_type' => 'refresh_token'], ['refresh_token' => $refresh]);
        if ($status !== 200 || empty($data['user']['email_confirmed_at'])) {
            clear_session();
            json_response(['error' => 'Please sign in again.'], 401);
        }
        save_session($data);
        json_response(['ok' => true]);
    }

    if ($action === 'accept') {
        // The email link lands on account.php with the tokens in the URL
        // fragment, which only the browser sees; the page posts them here.
        $access = is_string($body['access_token'] ?? null) ? $body['access_token'] : '';
        $refresh = is_string($body['refresh_token'] ?? null) ? $body['refresh_token'] : '';
        if ($access === '' || $refresh === '' || strlen($access) > 8192 || strlen($refresh) > 8192) {
            throw new InputError('This email link is invalid or has expired. Request a new one.');
        }
        [$status, $user] = auth_api('GET', 'user', [], null, $access);
        if ($status !== 200 || empty($user['email_confirmed_at'])) {
            clear_session();
            throw new InputError('This email link is invalid or has expired. Request a new one.');
        }
        save_session(['access_token' => $access, 'refresh_token' => $refresh, 'expires_in' => 3600]);
        json_response(($body['type'] ?? '') === 'recovery'
            ? ['mode' => 'reset', 'message' => 'Email verified. Choose your new password.']
            : ['redirect' => safe_next($body['next'] ?? null)]);
    }

    if ($action === 'reset') {
        $student = current_student();
        if ($student === null) {
            json_response(['error' => 'Verify your recovery code first.'], 401);
        }
        $password = valid_new_password($body['password'] ?? null);
        [$status] = auth_api('PUT', 'user', [], ['password' => $password], $student['token']);
        if ($status !== 200) {
            throw new InputError("We couldn't change your password. Please try again.");
        }
        // Every other device signs in again with the new password. The password
        // has already changed, so an unreachable Supabase must not report failure.
        try {
            auth_api('POST', 'logout', ['scope' => 'global'], null, $student['token']);
        } catch (SupabaseError) {
        }
        clear_session();
        json_response(['message' => 'Password changed. Sign in with your new password.', 'mode' => 'login']);
    }

    $email = valid_email($body['email'] ?? null);
    $perEmail = EMAIL_LIMITS[$action] ?? null;
    if ($perEmail && !within_limit(bucket_key('email:' . $action, strtolower($email)), $perEmail, WINDOW_SECONDS)) {
        json_response(['error' => TOO_MANY], 429);
    }

    if ($action === 'signup') {
        $profile = valid_profile($body);
        [$status] = auth_api('POST', 'signup', ['redirect_to' => $redirectTo], [
            'email' => $email,
            'password' => valid_new_password($body['password'] ?? null),
            'data' => $profile,
        ]);
        if ($status < 200 || $status >= 300) {
            throw new InputError($status === 429
                ? 'Please wait a minute before trying again.'
                : "We couldn't create your account. Check your details or try signing in.");
        }
        json_response([
            'message' => 'Check your email and use the verification link or enter the code below to finish creating your account.',
            'mode' => 'verify',
        ]);
    }

    if ($action === 'resend') {
        [$status] = auth_api('POST', 'resend', ['redirect_to' => $redirectTo], ['type' => 'signup', 'email' => $email]);
        if ($status < 200 || $status >= 300) {
            throw new InputError('Please wait a minute before requesting another code.');
        }
        json_response(['message' => 'If your account needs verification, a new code is on its way.', 'mode' => 'verify']);
    }

    if ($action === 'recover') {
        [$status] = auth_api('POST', 'recover', ['redirect_to' => $redirectTo], ['email' => $email]);
        if ($status < 200 || $status >= 300) {
            throw new InputError("We couldn't send a recovery code. Please try again later.");
        }
        json_response([
            'message' => "If an account exists for this email, we'll send a recovery link and code.",
            'mode' => 'recovery-verify',
        ]);
    }

    if ($action === 'verify') {
        $recovery = ($body['recovery'] ?? false) === true;
        $code = is_string($body['code'] ?? null) ? trim($body['code']) : '';
        if (!preg_match('/^\d{6,10}$/', $code)) {
            throw new InputError('Enter the code from your email.');
        }
        [$status, $data] = auth_api('POST', 'verify', [], [
            'email' => $email,
            'token' => $code,
            'type' => $recovery ? 'recovery' : 'email',
        ]);
        if ($status !== 200 || empty($data['access_token']) || empty($data['user']['email_confirmed_at'])) {
            throw new InputError('This code is invalid or has expired. Request a new code.');
        }
        save_session($data);
        json_response($recovery
            ? ['mode' => 'reset', 'message' => 'Email verified. Choose your new password.']
            : ['redirect' => safe_next($body['next'] ?? null)]);
    }

    // login
    $password = is_string($body['password'] ?? null) ? $body['password'] : '';
    if ($password === '' || strlen($password) > 128) {
        throw new InputError('The email or password you entered is incorrect.');
    }
    [$status, $data] = auth_api('POST', 'token', ['grant_type' => 'password'], ['email' => $email, 'password' => $password]);
    if ($status !== 200 || empty($data['access_token']) || empty($data['user']['email_confirmed_at'])) {
        throw new InputError('The email or password you entered is incorrect.');
    }
    save_session($data);
    json_response(['redirect' => safe_next($body['next'] ?? null)]);
} catch (InputError $error) {
    json_response(['error' => $error->getMessage()], 400);
} catch (SupabaseError $error) {
    json_response(['error' => $error->getMessage()], $error->status === 0 ? 503 : 400);
} catch (Throwable $error) {
    error_log('Academy auth failed: ' . $error->getMessage());
    json_response(['error' => 'Please try again.'], 500);
}
