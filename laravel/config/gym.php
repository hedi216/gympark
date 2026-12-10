<?php

$list = fn (?string $value) => array_values(array_filter(array_map('trim', explode(',', (string) $value))));

return [
    // Signing secret of the access cookie. At least 32 bytes in production.
    'jwt_key' => env('GYMPARK_JWT_KEY'),
    // Secure cookie: leave empty to follow the environment (on in production, off in local/testing).
    'secure_cookie' => env('GYMPARK_SECURE_COOKIE'),
    // Exact browser origins allowed to call the API.
    'origins' => $list(env('FRONTEND_ORIGINS', 'http://localhost:5180,http://localhost:5181,http://localhost:5182')),
    // Base URL written in credential e-mails (https://app.gympark.tn in production).
    'public_url' => env('FRONTEND_PUBLIC_URL'),
    'temporary_password_hours' => env('GYMPARK_TEMPORARY_PASSWORD_HOURS', 72),
    'require_active_subscription' => filter_var(env('BOOKING_REQUIRE_ACTIVE_SUBSCRIPTION', false), FILTER_VALIDATE_BOOLEAN),
    'login_rate_limit' => (int) env('GYMPARK_LOGIN_RATE_LIMIT', 20),
    // First installation only (php artisan gym:install). Remove the password afterwards.
    'bootstrap_email' => env('GYMPARK_BOOTSTRAP_ADMIN_EMAIL'),
    'bootstrap_password' => env('GYMPARK_BOOTSTRAP_ADMIN_TEMP_PASSWORD'),
    // Version-controlled business facts shared with the React build (copied into the package).
    'config_path' => env('GYMPARK_CONFIG_PATH'),
    // Reverse proxies allowed to provide the client address (Cloudflare ranges), comma separated.
    'trusted_proxies' => $list(env('TRUSTED_PROXIES')),
];
