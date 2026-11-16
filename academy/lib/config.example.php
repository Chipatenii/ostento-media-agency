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
];
