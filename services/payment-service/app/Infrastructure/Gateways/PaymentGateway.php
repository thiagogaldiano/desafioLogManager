<?php

declare(strict_types=1);

namespace App\Infrastructure\Gateways;

interface PaymentGateway
{
    public function pay(string $orderId, float $amount): void;
}
