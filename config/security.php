<?php

declare(strict_types=1);

return [
    'session' => [
        'name' => (string) env('SESSION_NAME', 'hd_session'),
        'lifetime' => (int) env('SESSION_LIFETIME', 120),
        'absolute_lifetime' => (int) env('SESSION_ABSOLUTE_LIFETIME', 720),
        'secure' => (bool) env('SESSION_SECURE', false),
        'same_site' => 'Lax',
        'path' => '/',
        'save_path' => BASE_PATH . '/storage/framework/sessions',
    ],

    'headers' => [
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'DENY',
        'Referrer-Policy' => 'strict-origin-when-cross-origin',
        'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=()',
        'Cross-Origin-Opener-Policy' => 'same-origin',
        'Content-Security-Policy' => "default-src 'self'; base-uri 'self'; frame-ancestors 'none'; "
            . "object-src 'none'; img-src 'self' data:; style-src 'self'; script-src 'self'; "
            . "form-action 'self'; connect-src 'self'",
    ],

    'tracking' => [
        // A tracking link stops working this many days after its ticket is closed. 0 keeps links forever.
        'closed_link_days' => (int) env('TRACKING_CLOSED_LINK_DAYS', 90),
    ],

    'signup' => [
        // New workspaces one IP address can create per window. 0 turns the cap off.
        // Behind a proxy or Cloudflare every visitor shares the proxy's address,
        // so check how the app sees client IPs before relying on this.
        'max_per_ip' => (int) env('REGISTER_MAX_PER_IP', 3),
        'window_hours' => (int) env('REGISTER_WINDOW_HOURS', 24),
        // How long the "confirm your email" link works.
        'verification_hours' => (int) env('EMAIL_VERIFY_HOURS', 48),
        // mail:purge-held deletes a never-confirmed workspace's held emails
        // this many days after its last link expired.
        'held_mail_days' => (int) env('HELD_MAIL_DAYS', 7),
    ],

    // Only enable behind HTTPS. Browsers ignore HSTS received over plain HTTP.
    'hsts' => (bool) env('SECURITY_HSTS', false),
];
