<?php

declare(strict_types=1);

namespace App\Domain\Payment\Policies;

use App\Domain\Payment\Enums\GatewayOutcome;
use App\Domain\Payment\Enums\PaymentStatus;
use App\Domain\Payment\ValueObjects\GatewayResult;
use App\Domain\Payment\ValueObjects\PaymentDecision;
use Closure;

final readonly class RetryPolicy
{
    public const MAX_ATTEMPTS = 8;

    /** @param Closure(int, int): int $jitter */
    public function __construct(private Closure $jitter) {}

    public function delay(int $attempt, ?int $retryAfter): int
    {
        $ceiling = min(900, 5 * (2 ** max(0, min(8, $attempt - 1))));

        return max($retryAfter ?? 0, ($this->jitter)(1, $ceiling));
    }

    public function resolve(
        GatewayResult $result,
        int $attempt,
        bool $idempotent,
        bool $previouslyUncertain = false,
        int $limit = self::MAX_ATTEMPTS,
    ): PaymentDecision {
        if ($result->outcome === GatewayOutcome::Paid) {
            return new PaymentDecision(PaymentStatus::Paid, false);
        }

        $uncertain = $previouslyUncertain || $result->outcome === GatewayOutcome::Ambiguous;
        $canRetry = $attempt < $limit
            && $result->outcome !== GatewayOutcome::Permanent
            && (! $uncertain || $idempotent);
        if ($canRetry) {
            return new PaymentDecision(PaymentStatus::RetryScheduled, $uncertain, $this->delay($attempt, $result->retryAfter));
        }

        return new PaymentDecision($uncertain ? PaymentStatus::Unknown : PaymentStatus::FailedPermanent, $uncertain);
    }
}
