<?php

declare(strict_types=1);

namespace App\Infrastructure\Gateways;

use App\Application\Payment\DTOs\PaymentRequest;
use App\Application\Payment\Ports\DriverPaymentGateway;
use App\Domain\Payment\Enums\GatewayOutcome;
use App\Domain\Payment\ValueObjects\GatewayResult;

final readonly class LegacyGatewayAdapter implements DriverPaymentGateway
{
    public function __construct(private PaymentGateway $legacy, private bool $deduplicatesByOrderId = false) {}

    public function pay(PaymentRequest $request): GatewayResult
    {
        $this->legacy->pay($request->orderId, $request->amountCents / 100);

        return new GatewayResult(GatewayOutcome::Paid);
    }

    public function supportsIdempotency(): bool
    {
        return $this->deduplicatesByOrderId;
    }

    public function lookup(PaymentRequest $request): GatewayResult
    {
        return new GatewayResult(GatewayOutcome::Ambiguous, 'lookup_unsupported');
    }
}
