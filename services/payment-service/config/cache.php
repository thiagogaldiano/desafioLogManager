<?php

declare(strict_types=1);

return [
    'default' => 'file',
    'operations' => env('OPERATIONS_CACHE_STORE'),
    'prefix' => 'desafio:payment:',
    'stores' => [
        'redis' => ['driver' => 'redis', 'connection' => 'cache'],
        'file' => ['driver' => 'file', 'path' => storage_path('framework/cache/data')],
    ],
];
