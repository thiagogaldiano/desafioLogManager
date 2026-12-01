<?php

declare(strict_types=1);

namespace App\Application\Payment\UseCases;

use App\Application\Payment\Ports\DriverPaymentGateway;
use App\Application\Payment\Ports\PaymentStore;
use App\Domain\Payment\Enums\GatewayOutcome;
use App\Domain\Payment\Policies\RetryPolicy;
use App\Domain\Payment\ValueObjects\GatewayResult;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Throwable;

final readonly class ExecutePayment
{
    public function __construct(
        private PaymentStore $store,
        private DriverPaymentGateway $gateway,
        private RetryPolicy $policy,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {}

    public function tick(): bool
    {
        $idempotent = $this->gateway->supportsIdempotency();
        $now = $this->clock->now();
        if ($this->store->recoverExpired($now, $this->policy, $idempotent)) {
            return true;
        }
        $claim = $this->store->claimDue($now);
        if ($claim === null) {
            return false;
        }

        $started = hrtime(true);
        try {
            $result = $claim->uncertain && ! $idempotent
                ? new GatewayResult(GatewayOutcome::Ambiguous, 'unsafe_retry')
                : $this->gateway->pay($claim->request);
        } catch (Throwable) {
            $result = new GatewayResult(GatewayOutcome::Ambiguous, 'gateway_exception');
        }

        $duration = (hrtime(true) - $started) / 1_000_000;
        $decision = $this->policy->resolve($result, $claim->attempt, $idempotent, $claim->uncertain, $claim->limit);
        $saved = $this->store->finish($claim, $result, $decision, $this->clock->now());
        $context = [
            'order_id' => $claim->request->orderId, 'payment_id' => $claim->paymentId, 'attempt' => $claim->attempt,
            'status' => $decision->status->value, 'reason' => $saved ? $result->code : 'claim_lost',
            'duration_ms' => $duration, 'message_id' => $claim->messageId, 'correlation_id' => $claim->correlationId,
        ];
        if (! $saved || $decision->status->value === 'unknown' || $decision->status->value === 'failed_permanent') {
            $this->logger->warning('payment.attempt', $context);
        } else {
            $this->logger->info('payment.attempt', $context);
        }

        return true;
    }
}
