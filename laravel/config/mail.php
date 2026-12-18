<?php

return [
    'default' => env('MAIL_MAILER', 'smtp'),
    'mailers' => [
        'smtp' => [
            'transport' => 'smtp',
            // smtp = STARTTLS (port 587), smtps = implicit TLS (port 465).
            'scheme' => env('MAIL_SCHEME') ?: 'smtp',
            'host' => env('MAIL_HOST'),
            'port' => env('MAIL_PORT', 587),
            'username' => env('MAIL_USERNAME'),
            'password' => env('MAIL_PASSWORD'),
            'timeout' => 15,
            // Refuse to send credentials in clear text unless explicitly disabled (local SMTP stub).
            'require_tls' => filter_var(env('MAIL_REQUIRE_TLS', true), FILTER_VALIDATE_BOOLEAN),
            'auto_tls' => filter_var(env('MAIL_REQUIRE_TLS', true), FILTER_VALIDATE_BOOLEAN),
        ],
        'array' => ['transport' => 'array'],
    ],
    'from' => ['address' => env('MAIL_FROM_ADDRESS'), 'name' => env('MAIL_FROM_NAME')],
];
