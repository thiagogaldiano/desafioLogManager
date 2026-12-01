<?php

declare(strict_types=1);

namespace App\Presentation\Console;

use App\Application\Payment\UseCases\ReconcileObligation;
use Illuminate\Console\Command;

final class ReconcilePayment extends Command
{
    protected $signature = 'payments:reconcile {orderId} {--actor=cli : Identity to record in the reconciliation history} {--retry-if-absent : Schedule one authorized retry after a conclusive lookup}';

    protected $description = 'Look up a payment at the provider and record the reconciliation decision';

    public function handle(ReconcileObligation $useCase): int
    {
        $decision = $useCase->handle((string) $this->argument('orderId'), (string) $this->option('actor'), (bool) $this->option('retry-if-absent'));
        $this->line($decision);

        return match ($decision) {
            'paid', 'manual_retry_scheduled' => self::SUCCESS,
            'retry_requires_named_actor_and_provider_idempotency' => self::INVALID,
            default => self::FAILURE,
        };
    }
}
