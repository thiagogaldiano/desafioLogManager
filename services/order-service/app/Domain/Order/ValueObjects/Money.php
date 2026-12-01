<?php

declare(strict_types=1);

namespace App\Domain\Order\ValueObjects;

use InvalidArgumentException;

final readonly class Money
{
    private function __construct(public int $cents) {}

    public static function fromCents(int $cents): self
    {
        if ($cents < 0 || $cents > PHP_INT_MAX - 5) {
            throw new InvalidArgumentException('invalid_value');
        }

        return new self($cents);
    }

    public static function fromDecimal(string $value): self
    {
        if (preg_match('/\A(0|[1-9][0-9]*)(?:\.([0-9]{1,2}))?\z/', $value, $parts) !== 1) {
            throw new InvalidArgumentException('invalid_value');
        }

        $digits = ltrim($parts[1].str_pad($parts[2] ?? '', 2, '0'), '0');
        $limit = (string) (PHP_INT_MAX - 5);
        if (strlen($digits) > strlen($limit) || (strlen($digits) === strlen($limit) && strcmp($digits, $limit) > 0)) {
            throw new InvalidArgumentException('invalid_value');
        }

        return self::fromCents((int) $digits);
    }

    public function tenPercent(): self
    {
        return self::fromCents(intdiv($this->cents + 5, 10));
    }
}
