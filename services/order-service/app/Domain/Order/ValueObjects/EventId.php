<?php

declare(strict_types=1);

namespace App\Domain\Order\ValueObjects;

use InvalidArgumentException;

final readonly class EventId
{
    public function __construct(public string $value)
    {
        if (! ExternalIdentifier::accepts($value)) {
            throw new InvalidArgumentException('invalid_event_id');
        }
    }
}
