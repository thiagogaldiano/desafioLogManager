<?php

declare(strict_types=1);

namespace App\Domain\Order\Events;

use App\Domain\Order\ValueObjects\Money;
use App\Domain\Order\ValueObjects\OrderId;

final readonly class OrderDelivered
{
    public const TYPE = 'OrderDelivered.v1';

    public string $messageId;

    public function __construct(public OrderId $orderId, public Money $fee, public string $occurredAt)
    {
        $this->messageId = hash('sha256', self::TYPE.':'.$orderId->value);
    }
}
