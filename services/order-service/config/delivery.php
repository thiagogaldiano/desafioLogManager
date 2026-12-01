<?php

declare(strict_types=1);

return [
    'demo_operator' => env('OPS_DEMO_USER', false),
    'payment_operations_url' => env('PAYMENT_OPERATIONS_URL'),
    'operations_token' => env('OPS_INTERNAL_TOKEN'),
    'rabbitmq' => [
        'host' => env('RABBITMQ_HOST', '127.0.0.1'),
        'port' => (int) env('RABBITMQ_PORT', 5672),
        'user' => env('RABBITMQ_USER', 'delivery'),
        'password' => env('RABBITMQ_PASSWORD'),
    ],
    'webhook_secret' => env('MARKETPLACE_WEBHOOK_SECRET', ''),
];
