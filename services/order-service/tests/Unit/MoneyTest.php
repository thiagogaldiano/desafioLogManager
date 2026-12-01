<?php

declare(strict_types=1);

use App\Domain\Order\ValueObjects\Money;

it('rounds ten percent half up', function (int $value, int $fee) {
    expect(Money::fromCents($value)->tenPercent()->cents)->toBe($fee);
})->with([[15000, 1500], [20000, 2000], [105, 11], [104, 10], [0, 0]]);

it('rejects negative values and overflow', function (int $value) {
    expect(fn () => Money::fromCents($value))->toThrow(InvalidArgumentException::class);
})->with([-1, PHP_INT_MAX]);
