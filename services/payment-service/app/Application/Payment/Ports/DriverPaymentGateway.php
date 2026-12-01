<?php

declare(strict_types=1);

namespace App\Application\Payment\Ports;

use App\Application\Payment\DTOs\PaymentRequest;
use App\Domain\Payment\ValueObjects\GatewayResult;

interface DriverPaymentGateway
{
    public function pay(PaymentRequest $request): GatewayResult;

    public function supportsIdempotency(): bool;

    public function lookup(PaymentRequest $request): GatewayResult;
}
