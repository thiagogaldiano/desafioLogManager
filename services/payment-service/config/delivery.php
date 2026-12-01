<?php

declare(strict_types=1);

return [
    'operations_token' => env('OPS_INTERNAL_TOKEN'),
    'rabbitmq' => [
        'host' => env('RABBITMQ_HOST', '127.0.0.1'),
        'port' => (int) env('RABBITMQ_PORT', 5672),
        'user' => env('RABBITMQ_USER', 'delivery'),
        'password' => env('RABBITMQ_PASSWORD'),
    ],
    'gateway' => [
        'url' => env('PAYMENT_GATEWAY_URL'),
        'idempotent' => env('PAYMENT_GATEWAY_IDEMPOTENT', false),
        'lookup' => env('PAYMENT_GATEWAY_LOOKUP', false),
    ],
];
