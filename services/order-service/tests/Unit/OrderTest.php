<?php

declare(strict_types=1);

use App\Domain\Order\Entities\Order;
use App\Domain\Order\Enums\OrderStatus;

it('accepts progression and ignores stale or repeated statuses', function () {
    $order = new Order(OrderStatus::Created, '2026-11-26T08:00:00.000000Z', 15000, 'Loja');
    expect($order->transitionTo(OrderStatus::ReadyToShip))->toBe('applied')
        ->and($order->transitionTo(OrderStatus::ReadyToShip))->toBe('already_in_state')
        ->and($order->transitionTo(OrderStatus::Created))->toBe('stale_transition')
        ->and($order->transitionTo(OrderStatus::Shipped))->toBe('applied')
        ->and($order->transitionTo(OrderStatus::Delivered))->toBe('applied');
});

it('allows direct delivery and preserves the first terminal decision', function () {
    $order = new Order(OrderStatus::Created, '2026-11-26T08:00:00.000000Z', 20000, 'Loja');
    expect($order->transitionTo(OrderStatus::Delivered))->toBe('applied')
        ->and($order->transitionTo(OrderStatus::Shipped))->toBe('stale_transition')
        ->and($order->transitionTo(OrderStatus::Cancelled))->toBe('terminal_conflict');

    $cancelled = new Order(OrderStatus::Created, '2026-11-26T08:00:00.000000Z', 8000, 'Loja');
    expect($cancelled->transitionTo(OrderStatus::Cancelled))->toBe('applied')
        ->and($cancelled->transitionTo(OrderStatus::Shipped))->toBe('order_cancelled')
        ->and($cancelled->transitionTo(OrderStatus::Delivered))->toBe('terminal_conflict');
});
