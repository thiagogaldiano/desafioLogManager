<?php

declare(strict_types=1);

use App\Domain\Payment\Enums\GatewayOutcome;
use App\Domain\Payment\Policies\RetryPolicy;
use App\Domain\Payment\ValueObjects\GatewayResult;

it('schedules a deterministic retry and respects a provider delay', function () {
    $policy = new RetryPolicy(fn (int $min, int $max): int => $max);
    expect($policy->delay(1, null))->toBe(5)
        ->and($policy->delay(3, 27))->toBe(27)
        ->and($policy->delay(20, null))->toBe(900);
});

it('treats ambiguous and exhausted attempts according to provider guarantees', function () {
    $policy = new RetryPolicy(fn (int $min, int $max): int => $min);
    $ambiguous = new GatewayResult(GatewayOutcome::Ambiguous, 'timeout');
    $rejected = new GatewayResult(GatewayOutcome::Retryable, 'unavailable');
    expect($policy->resolve($ambiguous, 1, false)->status->value)->toBe('unknown')
        ->and($policy->resolve($ambiguous, 1, true)->status->value)->toBe('retry_scheduled')
        ->and($policy->resolve($ambiguous, 8, true)->status->value)->toBe('unknown')
        ->and($policy->resolve($rejected, 8, true)->status->value)->toBe('failed_permanent');
});
