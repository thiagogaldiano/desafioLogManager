<?php

declare(strict_types=1);

namespace App\Domain\Order\ValueObjects;

use InvalidArgumentException;

final readonly class OrderId
{
    public function __construct(public string $value)
    {
        if (! ExternalIdentifier::accepts($value)) {
            throw new InvalidArgumentException('invalid_order_id');
        }
    }
}
