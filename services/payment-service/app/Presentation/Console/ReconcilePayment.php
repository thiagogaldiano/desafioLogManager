<?php

declare(strict_types=1);

namespace App\Presentation\Console;

use App\Application\Payment\DTOs\PaymentRequest;
use App\Application\Payment\Ports\DriverPaymentGateway;
use App\Domain\Payment\Enums\PaymentStatus;
use App\Infrastructure\Persistence\SqlPaymentStore;
use Illuminate\Console\Command;
use Psr\Clock\ClockInterface;

final class ReconcilePayment extends Command
{
    protected $signature = 'payments:reconcile {orderId} {--actor=cli : Identity to record in the reconciliation history} {--retry-if-absent : Schedule one authorized retry after a conclusive lookup}';

    protected $description = 'Look up a payment at the provider and record the reconciliation decision';

    public function handle(SqlPaymentStore $store, DriverPaymentGateway $gateway, ClockInterface $clock): int
    {
        $payment = $store->find((string) $this->argument('orderId'));
        if ($payment === null) {
            $this->error('payment_not_found');

            return self::FAILURE;
        }
        if ($payment->status === PaymentStatus::Paid) {
            $this->line('paid');

            return self::SUCCESS;
        }
        if (! $payment->canReconcile()) {
            $this->error($payment->status->value);

            return self::FAILURE;
        }

        $retry = (bool) $this->option('retry-if-absent');
        $actor = (string) $this->option('actor');
        if (trim($actor) === '' || mb_strlen($actor) > 128 || ($retry && ($actor === 'cli' || ! $gateway->supportsIdempotency()))) {
            $this->error('retry_requires_named_actor_and_provider_idempotency');

            return self::INVALID;
        }
        $result = $gateway->lookup(new PaymentRequest($payment->orderId, $payment->amountCents, $payment->idempotencyKey));
        $decision = $store->reconcile($payment, $result, $actor, $retry, $clock->now());
        $this->line($decision);

        return in_array($decision, ['paid', 'manual_retry_scheduled'], true) ? self::SUCCESS : self::FAILURE;
    }
}
