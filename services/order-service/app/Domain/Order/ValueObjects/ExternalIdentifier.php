<?php

declare(strict_types=1);

namespace App\Domain\Order\ValueObjects;

final class ExternalIdentifier
{
    public static function accepts(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/', $value) === 1;
    }
}
