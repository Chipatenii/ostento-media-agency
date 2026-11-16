<?php
/*
 * Ostento Academy settings. A TEMPLATE: copy it, do not fill it in here.
 *
 * 1. In cPanel File Manager, copy this file to your home folder, ONE LEVEL
 *    ABOVE public_html, and name it ostento-academy-config.php:
 *
 *        /home/<cpanel-user>/ostento-academy-config.php   <- here
 *        /home/<cpanel-user>/public_html/                 <- the website
 *
 *    Outside public_html the web server can never send it to anyone.
 * 2. Fill in the values below in that copy.
 * 3. Never commit the filled-in copy to git.
 *
 * Supabase keys: Supabase dashboard > Project Settings > API Keys.
 */
return [
    // The site's exact address, no trailing slash.
    'SITE_URL' => 'https://ostentomedia-agency.com',

    'SUPABASE_URL' => 'https://<project-ref>.supabase.co',
    'SUPABASE_PUBLISHABLE_KEY' => 'sb_publishable_...',

    // Server-only secret key. Required before accounts can open: the sign-in
    // throttle is stored with it. It must never appear in a page or script.
    'SUPABASE_SECRET_KEY' => '',

    // Leave false until email delivery is set up and tested in Supabase.
    // true lets anyone create a student account.
    'ACCOUNTS_ENABLED' => false,

    // true lets existing accounts sign in while ACCOUNTS_ENABLED is false, so
    // administrators can use the admin console before students are let in.
    // Nobody can create an account through it.
    'SIGN_IN_ENABLED' => false,

    // Lesson video, on Cloudflare Stream. Leave empty until video is set up;
    // lessons work without it. Cloudflare dashboard > Stream.
    'CLOUDFLARE_ACCOUNT_ID' => '',
    // An API token allowed "Stream: Edit" for this account only.
    'CLOUDFLARE_STREAM_API_TOKEN' => '',
    // A Stream signing key (Stream > Signing keys): its id, and the pem
    // exactly as Cloudflare returns it (base64).
    'CLOUDFLARE_STREAM_KEY_ID' => '',
    'CLOUDFLARE_STREAM_KEY_PEM' => '',
    // The customer-<code> part of your Stream delivery address.
    'CLOUDFLARE_STREAM_CUSTOMER_CODE' => '',
    // The secret Cloudflare shows when you set the webhook address to
    // https://ostentomedia-agency.com/academy/api/stream-webhook.php
    'CLOUDFLARE_STREAM_WEBHOOK_SECRET' => '',

    // Payments, through Lipila. Phase 1 is SANDBOX ONLY: real charging is
    // locked in academy/lib/payments.php until it has been verified.
    'PAYMENTS_ENABLED' => false,
    'LIPILA_ENVIRONMENT' => 'sandbox',
    'LIPILA_API_KEY' => '',
    // Current and previous webhook secrets (base64, 32 bytes), comma-separated.
    'LIPILA_WEBHOOK_SECRETS' => '',
    // Exact HTTPS host names of Lipila's card checkout pages, comma-separated.
    'LIPILA_CHECKOUT_HOSTS' => '',
    // A sandbox run must use a separate sandbox Supabase project: both
    // addresses are required, must differ, and SUPABASE_URL must be the sandbox.
    'COMMERCE_PRODUCTION_SUPABASE_URL' => '',
    'LIPILA_SANDBOX_SUPABASE_URL' => '',
    'LIPILA_SANDBOX_SITE_URL' => '',
];
