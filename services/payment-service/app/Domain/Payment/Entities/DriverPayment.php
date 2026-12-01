<?php

declare(strict_types=1);

namespace App\Domain\Payment\Entities;

use App\Domain\Payment\Enums\PaymentStatus;

final readonly class DriverPayment
{
    public function __construct(
        public string $id,
        public string $orderId,
        public int $amountCents,
        public string $idempotencyKey,
        public PaymentStatus $status,
        public int $attempts,
    ) {}

    public static function keyFor(string $orderId): string
    {
        return 'driver-payment:'.$orderId.':v1';
    }

    public function canReconcile(): bool
    {
        return $this->status === PaymentStatus::Unknown || $this->status === PaymentStatus::FailedPermanent;
    }
}
