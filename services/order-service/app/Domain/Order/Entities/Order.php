<?php

declare(strict_types=1);

namespace App\Domain\Order\Entities;

use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\ValueObjects\Money;

final class Order
{
    public function __construct(
        private OrderStatus $status,
        public readonly string $createdOccurredAt,
        public readonly int $valueCents,
        public readonly string $store,
    ) {
        Money::fromCents($valueCents);
        if (trim($store) === '') {
            throw new \InvalidArgumentException('invalid_store');
        }
    }

    public function status(): OrderStatus
    {
        return $this->status;
    }

    public function transitionTo(OrderStatus $target): string
    {
        if ($this->status === OrderStatus::Cancelled) {
            return $target === OrderStatus::Delivered ? 'terminal_conflict' : 'order_cancelled';
        }
        if ($target === $this->status) {
            return 'already_in_state';
        }
        if ($this->status === OrderStatus::Delivered && $target === OrderStatus::Cancelled) {
            return 'terminal_conflict';
        }
        if ($target !== OrderStatus::Cancelled && $target->rank() < $this->status->rank()) {
            return 'stale_transition';
        }

        $this->status = $target;

        return 'applied';
    }
}
