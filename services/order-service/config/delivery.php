<?php

declare(strict_types=1);

return [
    'rabbitmq' => [
        'host' => env('RABBITMQ_HOST', '127.0.0.1'),
        'port' => (int) env('RABBITMQ_PORT', 5672),
        'user' => env('RABBITMQ_USER', 'delivery'),
        'password' => env('RABBITMQ_PASSWORD'),
    ],
    'webhook_secret' => env('MARKETPLACE_WEBHOOK_SECRET', ''),
];
