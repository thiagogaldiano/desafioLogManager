<?php

declare(strict_types=1);

use App\Application\Payment\DTOs\OrderDelivered;

it('validates the internal delivery schema', function () {
    $base = [
        'message_id' => 'msg-01', 'order_id' => 'PED-1', 'amount_cents' => 1500, 'currency' => 'BRL',
        'occurred_at' => '2026-11-26T11:00:00Z', 'correlation_id' => 'correlation', 'type' => 'OrderDelivered.v1',
    ];
    $encode = static fn (array $fields) => json_encode($fields, JSON_THROW_ON_ERROR);
    $delivery = OrderDelivered::fromJson($encode($base));
    expect($delivery->amountCents)->toBe(1500)
        ->and($delivery->hash)->toBe(OrderDelivered::fromJson($encode(array_reverse($base)))->hash)
        ->and(fn () => OrderDelivered::fromJson($encode(['amount_cents' => '1500'] + $base)))->toThrow(InvalidArgumentException::class)
        ->and(fn () => OrderDelivered::fromJson($encode(['occurred_at' => '2026-02-30T11:00:00Z'] + $base)))->toThrow(InvalidArgumentException::class)
        ->and(fn () => OrderDelivered::fromJson($encode($base + ['other' => true])))->toThrow(InvalidArgumentException::class);
});
