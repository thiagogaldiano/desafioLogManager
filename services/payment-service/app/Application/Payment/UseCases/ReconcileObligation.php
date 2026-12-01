<?php

declare(strict_types=1);

namespace App\Application\Payment\UseCases;

use App\Application\Payment\DTOs\PaymentRequest;
use App\Application\Payment\Ports\DriverPaymentGateway;
use App\Application\Payment\Ports\ReconciliationStore;
use App\Domain\Payment\Enums\PaymentStatus;
use Psr\Clock\ClockInterface;

final readonly class ReconcileObligation
{
    public function __construct(
        private ReconciliationStore $store,
        private DriverPaymentGateway $gateway,
        private ClockInterface $clock,
    ) {}

    public function handle(string $orderId, string $actor, bool $retry): string
    {
        $payment = $this->store->find($orderId);
        if ($payment === null) {
            return 'payment_not_found';
        }
        if ($payment->status === PaymentStatus::Paid) {
            return 'paid';
        }
        if (! $payment->canReconcile()) {
            return $payment->status->value;
        }
        if (trim($actor) === '' || mb_strlen($actor) > 128 || ($retry && ($actor === 'cli' || ! $this->gateway->supportsIdempotency()))) {
            return 'retry_requires_named_actor_and_provider_idempotency';
        }

        $result = $this->gateway->lookup(new PaymentRequest($payment->orderId, $payment->amountCents, $payment->idempotencyKey));

        return $this->store->reconcile($payment, $result, $actor, $retry, $this->clock->now());
    }
}
