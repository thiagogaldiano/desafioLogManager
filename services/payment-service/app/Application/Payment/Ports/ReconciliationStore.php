<?php

declare(strict_types=1);

namespace App\Application\Payment\Ports;

use App\Domain\Payment\Entities\DriverPayment;
use App\Domain\Payment\ValueObjects\GatewayResult;
use DateTimeImmutable;

interface ReconciliationStore
{
    public function find(string $orderId): ?DriverPayment;

    public function reconcile(DriverPayment $payment, GatewayResult $result, string $actor, bool $retry, DateTimeImmutable $now): string;
}
