<?php

declare(strict_types=1);

use App\Application\Payment\DTOs\PaymentClaim;
use App\Application\Payment\DTOs\PaymentRequest;
use App\Application\Payment\Ports\DriverPaymentGateway;
use App\Application\Payment\Ports\PaymentStore;
use App\Application\Payment\UseCases\ExecutePayment;
use App\Domain\Payment\Entities\DriverPayment;
use App\Domain\Payment\Enums\GatewayOutcome;
use App\Domain\Payment\Enums\PaymentStatus;
use App\Domain\Payment\Policies\RetryPolicy;
use App\Domain\Payment\ValueObjects\GatewayResult;
use App\Domain\Payment\ValueObjects\PaymentDecision;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;

final class TestPaymentClock implements ClockInterface
{
    public DateTimeImmutable $time;

    public function __construct()
    {
        $this->time = new DateTimeImmutable('2026-11-26T00:00:00Z');
    }

    public function now(): DateTimeImmutable
    {
        return $this->time;
    }
}

final class TestClaimStore implements PaymentStore
{
    public PaymentStatus $status = PaymentStatus::Pending;

    public ?DateTimeImmutable $due;

    public int $attempt = 0;

    public bool $uncertain = false;

    public bool $ignoreClaim = false;

    public function __construct()
    {
        $this->due = new DateTimeImmutable('2026-11-26T00:00:00Z');
    }

    public function claimDue(DateTimeImmutable $now): ?PaymentClaim
    {
        if ($this->due === null || $now < $this->due) {
            return null;
        }
        $this->due = null;
        $this->status = PaymentStatus::Processing;

        return new PaymentClaim(
            'payment', new PaymentRequest('PED', 1500, DriverPayment::keyFor('PED')),
            'token-'.(++$this->attempt), $this->attempt, 8, $this->uncertain,
        );
    }

    public function recoverExpired(DateTimeImmutable $now, RetryPolicy $policy, bool $idempotent): bool
    {
        return false;
    }

    public function finish(PaymentClaim $claim, GatewayResult $result, PaymentDecision $decision, DateTimeImmutable $now): bool
    {
        if ($this->ignoreClaim) {
            return false;
        }
        $this->status = $decision->status;
        $this->uncertain = $decision->uncertain;
        $this->due = $decision->delay === null ? null : $now->modify('+'.$decision->delay.' seconds');

        return true;
    }
}

final class TestDriverGateway implements DriverPaymentGateway
{
    public array $calls = [];

    public function __construct(public array $results, private bool $idempotent = false) {}

    public function pay(PaymentRequest $request): GatewayResult
    {
        $this->calls[] = $request;

        return array_shift($this->results) ?? throw new LogicException('Unexpected call');
    }

    public function supportsIdempotency(): bool
    {
        return $this->idempotent;
    }

    public function lookup(PaymentRequest $request): GatewayResult
    {
        throw new LogicException('Unexpected lookup');
    }
}

it('retries with the original key and amount and never calls a paid obligation again', function () {
    $store = new TestClaimStore;
    $clock = new TestPaymentClock;
    $gateway = new TestDriverGateway([
        new GatewayResult(GatewayOutcome::Retryable, 'failed_before_payment'),
        new GatewayResult(GatewayOutcome::Paid, reference: 'confirmed'),
    ]);
    $execute = new ExecutePayment($store, $gateway, new RetryPolicy(fn ($min, $max) => $max), $clock, new NullLogger);

    expect($execute->tick())->toBeTrue()
        ->and($store->status)->toBe(PaymentStatus::RetryScheduled)
        ->and($execute->tick())->toBeFalse();
    $clock->time = $clock->time->modify('+5 seconds');
    expect($execute->tick())->toBeTrue()
        ->and($store->status)->toBe(PaymentStatus::Paid)
        ->and($execute->tick())->toBeFalse()
        ->and($gateway->calls[0])->toEqual($gateway->calls[1])
        ->and($gateway->calls[1]->idempotencyKey)->toBe('driver-payment:PED:v1')
        ->and($gateway->calls)->toHaveCount(2);
});

it('persists ambiguous and permanent errors without a new gateway call', function (GatewayOutcome $outcome, PaymentStatus $status) {
    $store = new TestClaimStore;
    $clock = new TestPaymentClock;
    $gateway = new TestDriverGateway([new GatewayResult($outcome, 'test_error')]);
    $execute = new ExecutePayment($store, $gateway, new RetryPolicy(fn ($min, $max) => $max), $clock, new NullLogger);
    expect($execute->tick())->toBeTrue()->and($store->status)->toBe($status);
    $clock->time = $clock->time->modify('+1 day');
    expect($execute->tick())->toBeFalse()->and($gateway->calls)->toHaveCount(1);
})->with([
    [GatewayOutcome::Permanent, PaymentStatus::FailedPermanent],
    [GatewayOutcome::Ambiguous, PaymentStatus::Unknown],
]);

it('preserves prior uncertainty if a later attempt fails conclusively', function () {
    $policy = new RetryPolicy(fn ($min, $max) => $max);
    $result = new GatewayResult(GatewayOutcome::Permanent, 'validation_failed');
    expect($policy->resolve($result, 2, true, previouslyUncertain: true)->status)->toBe(PaymentStatus::Unknown);
});
