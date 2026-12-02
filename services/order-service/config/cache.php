<?php

declare(strict_types=1);

return [
    'default' => 'file',
    'limiter' => env('CACHE_LIMITER', 'file'),
    'operations' => env('OPERATIONS_CACHE_STORE'),
    'prefix' => 'desafio:order:',
    'stores' => [
        'redis' => ['driver' => 'redis', 'connection' => 'cache'],
        'file' => ['driver' => 'file', 'path' => storage_path('framework/cache/data')],
    ],
];
