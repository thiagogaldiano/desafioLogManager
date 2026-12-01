<?php

declare(strict_types=1);

namespace App\Domain\Payment\ValueObjects;

use App\Domain\Payment\Enums\PaymentStatus;

final readonly class PaymentDecision
{
    public function __construct(public PaymentStatus $status, public bool $uncertain, public ?int $delay = null) {}
}
