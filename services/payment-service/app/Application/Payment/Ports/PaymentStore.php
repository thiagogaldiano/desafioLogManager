<?php

declare(strict_types=1);

namespace App\Application\Payment\Ports;

use App\Application\Payment\DTOs\PaymentClaim;
use App\Domain\Payment\Policies\RetryPolicy;
use App\Domain\Payment\ValueObjects\GatewayResult;
use App\Domain\Payment\ValueObjects\PaymentDecision;
use DateTimeImmutable;

interface PaymentStore
{
    public function claimDue(DateTimeImmutable $now): ?PaymentClaim;

    public function recoverExpired(DateTimeImmutable $now, RetryPolicy $policy, bool $idempotent): bool;

    public function finish(PaymentClaim $claim, GatewayResult $result, PaymentDecision $decision, DateTimeImmutable $now): bool;
}
