<?php

declare(strict_types=1);

return [
    'default' => 'mysql',
    'redis' => [
        'client' => 'phpredis',
        'cache' => [
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'port' => env('REDIS_PORT', 6379),
            'password' => env('REDIS_PASSWORD'),
            'database' => (int) env('REDIS_CACHE_DB', 0),
            'timeout' => 0.3,
            'read_timeout' => 0.3,
            'max_retries' => 0,
        ],
    ],
    'connections' => [
        'mysql' => [
            'driver' => 'mysql',
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE'),
            'username' => env('DB_USERNAME'),
            'password' => env('DB_PASSWORD'),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_bin',
            'strict' => true,
            'timezone' => '+00:00',
        ],
    ],
];
