<?php

declare(strict_types=1);
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;

function integrationApplication(): Application
{
    $app = require __DIR__.'/../../bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();

    return $app;
}

function integrationEvent(string $id, string $orderId, string $type): array
{
    return [
        'event_id' => $id, 'order_id' => $orderId, 'type' => $type,
        'occurred_at' => $type === 'created' ? '2026-11-26T09:00:00Z' : '2026-11-26T11:00:00Z',
        'payload' => $type === 'created' ? ['store' => 'Loja', 'value' => 150] : (object) [],
    ];
}
