<?php
/*
 * The Academy's data and sign-in live in Supabase. These helpers call its REST
 * and Auth APIs over HTTPS. Every table is protected by row level security in
 * the database, so a request made with a student's own token can only ever
 * reach that student's rows; the secret key is used only where the original
 * Academy used it (the sign-in throttle).
 */
declare(strict_types=1);

final class SupabaseError extends RuntimeException
{
    /** @param string $detail The database's own message. Shown to administrators only. */
    public function __construct(
        public readonly int $status,
        string $message = "We couldn't complete that request. Please try again.",
        public readonly string $detail = ''
    ) {
        parent::__construct($message);
    }
}

function supabase_configured(): bool
{
    return setting('SUPABASE_URL') !== '' && setting('SUPABASE_PUBLISHABLE_KEY') !== '';
}

function has_service_key(): bool
{
    return setting('SUPABASE_SECRET_KEY') !== '';
}

/**
 * @return array{0:int,1:mixed} HTTP status and decoded JSON body (null if empty).
 * Throws SupabaseError(0) when Supabase cannot be reached at all.
 */
function supabase_http(string $method, string $url, array $headers, mixed $body = null): array
{
    $curl = curl_init($url);
    $lines = [];
    foreach ($headers as $name => $value) {
        $lines[] = $name . ': ' . $value;
    }
    curl_setopt_array($curl, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $lines,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
    ]);
    if ($body !== null) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_SLASHES));
    }
    $raw = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $failure = curl_error($curl);
    curl_close($curl);
    if ($raw === false) {
        error_log('Supabase unreachable: ' . $failure);
        throw new SupabaseError(0, 'The Academy service is not reachable right now. Please try again shortly.');
    }
    $decoded = $raw === '' ? null : json_decode($raw, true);
    return [$status, $decoded];
}

function supabase_key(bool $service): string
{
    return $service ? setting('SUPABASE_SECRET_KEY') : setting('SUPABASE_PUBLISHABLE_KEY');
}

/* The new-style publishable and secret keys go only in the apikey header. A
   legacy JWT key, or a student's own access token, also goes in Authorization. */
function supabase_headers(?string $token, bool $service): array
{
    $key = supabase_key($service);
    $headers = ['apikey' => $key, 'Content-Type' => 'application/json'];
    if ($token !== null && $token !== '') {
        $headers['Authorization'] = 'Bearer ' . $token;
    } elseif (str_starts_with($key, 'eyJ')) {
        $headers['Authorization'] = 'Bearer ' . $key;
    }
    return $headers;
}

/**
 * Call the REST API, e.g. db('profiles?select=*&id=eq.' . $id, ['token' => $t]).
 * Options: token, method, body, service.
 */
function db(string $path, array $options = []): mixed
{
    $service = !empty($options['service']);
    if (!supabase_configured() || ($service && !has_service_key())) {
        throw new SupabaseError(503, 'This service is not ready yet.');
    }
    $headers = supabase_headers($options['token'] ?? null, $service);
    $headers['Prefer'] = 'return=representation';
    [$status, $data] = supabase_http(
        $options['method'] ?? 'GET',
        setting('SUPABASE_URL') . '/rest/v1/' . $path,
        $headers,
        $options['body'] ?? null
    );
    if ($status < 200 || $status >= 300) {
        error_log('Database request failed ' . $status . ' ' . strtok($path, '?'));
        throw new SupabaseError($status, detail: is_array($data) ? (string) ($data['message'] ?? '') : '');
    }
    return $data;
}

/**
 * Call the Auth API, e.g. auth_api('POST', 'token', ['grant_type' => 'password'], $body).
 * @return array{0:int,1:mixed}
 */
function auth_api(string $method, string $path, array $query = [], mixed $body = null, ?string $token = null): array
{
    if (!supabase_configured()) {
        throw new SupabaseError(503, 'Student accounts open soon.');
    }
    $url = setting('SUPABASE_URL') . '/auth/v1/' . $path . ($query ? '?' . http_build_query($query) : '');
    return supabase_http($method, $url, supabase_headers($token, false), $body);
}
