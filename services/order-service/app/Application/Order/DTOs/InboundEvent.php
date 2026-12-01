<?php

declare(strict_types=1);

namespace App\Application\Order\DTOs;

use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\ValueObjects\EventId;
use App\Domain\Order\ValueObjects\OrderId;

final readonly class InboundEvent
{
    public function __construct(
        public EventId $id,
        public OrderId $orderId,
        public OrderStatus $type,
        public string $occurredAt,
        public string $payload,
        public string $hash,
        public string $correlationId,
        public ?string $store,
        public ?int $valueCents,
    ) {}
}
