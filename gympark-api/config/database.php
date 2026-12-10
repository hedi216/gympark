<?php

// MariaDB 10.3.39+ or MySQL 8.0.16+ (CHECK constraints must be enforced).
$mysql = [
    'driver' => env('DB_CONNECTION', 'mysql'),
    'host' => env('DB_HOST', 'localhost'),
    'port' => env('DB_PORT', '3306'),
    'database' => env('DB_DATABASE', 'gympark'),
    'username' => env('DB_USERNAME', 'gympark'),
    'password' => env('DB_PASSWORD', ''),
    'unix_socket' => env('DB_SOCKET', ''),
    'charset' => env('DB_CHARSET', 'utf8mb4'),
    // Binary collation: same case/accent sensitive comparisons and ordering as the former PostgreSQL database.
    'collation' => env('DB_COLLATION', 'utf8mb4_bin'),
    'prefix' => '',
    'strict' => true,
    'engine' => 'InnoDB',
    'timezone' => '+00:00',
    // PostgreSQL default isolation; reads after a row lock must see the latest committed data.
    'isolation_level' => 'READ COMMITTED',
    'options' => extension_loaded('pdo_mysql') ? [
        // Report matched rows (as PostgreSQL does), not only changed rows.
        PDO::MYSQL_ATTR_FOUND_ROWS => true,
    ] : [],
];

return [
    'default' => env('DB_CONNECTION', 'mysql'),
    'connections' => [
        'mysql' => ['driver' => 'mysql'] + $mysql,
        'mariadb' => ['driver' => 'mariadb'] + $mysql,
    ],
    'migrations' => ['table' => 'migrations', 'update_date_on_publish' => true],
];
