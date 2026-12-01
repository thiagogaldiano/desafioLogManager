<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Payment\DTOs\OrderDelivered;
use App\Application\Payment\DTOs\PaymentClaim;
use App\Application\Payment\DTOs\PaymentRequest;
use App\Application\Payment\Ports\DeliveryInbox;
use App\Application\Payment\Ports\PaymentStore;
use App\Application\Payment\Ports\ReconciliationStore;
use App\Domain\Payment\Entities\DriverPayment;
use App\Domain\Payment\Enums\GatewayOutcome;
use App\Domain\Payment\Enums\PaymentStatus;
use App\Domain\Payment\Policies\RetryPolicy;
use App\Domain\Payment\ValueObjects\GatewayResult;
use App\Domain\Payment\ValueObjects\PaymentDecision;
use DateInterval;
use DateTimeImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

final readonly class SqlPaymentStore implements DeliveryInbox, PaymentStore, ReconciliationStore
{
    public function __construct(private Connection $db) {}

    public function receive(OrderDelivered $event, DateTimeImmutable $now): string
    {
        return $this->db->transaction(function () use ($event, $now): string {
            try {
                $this->db->table('inbox')->insert([
                    'message_id' => $event->messageId, 'payload_hash' => $event->hash, 'received_at' => self::time($now),
                ]);
            } catch (QueryException $error) {
                self::onlyDuplicate($error);
                $original = $this->db->table('inbox')->where('message_id', $event->messageId)->lockForUpdate()->first();
                if ($original === null) {
                    throw new RuntimeException('Duplicate message row missing', previous: $error);
                }

                if (! hash_equals($original->payload_hash, $event->hash)) {
                    return 'message_id_conflict';
                }

                return $original->result === 'amount_conflict' ? 'amount_conflict' : 'duplicate_message';
            }

            try {
                $this->db->table('payments')->insert([
                    'id' => (string) Str::uuid(), 'order_id' => $event->orderId, 'message_id' => $event->messageId,
                    'correlation_id' => $event->correlationId, 'amount_cents' => $event->amountCents,
                    'status' => PaymentStatus::Pending->value, 'idempotency_key' => DriverPayment::keyFor($event->orderId),
                    'next_attempt_at' => self::time($now), 'created_at' => self::time($now), 'updated_at' => self::time($now),
                ]);
            } catch (QueryException $error) {
                self::onlyDuplicate($error);
                $payment = $this->db->table('payments')->where('order_id', $event->orderId)->lockForUpdate()->first();
                if ($payment === null) {
                    throw new RuntimeException('Duplicate payment row missing', previous: $error);
                }

                $result = (int) $payment->amount_cents === $event->amountCents ? 'duplicate_obligation' : 'amount_conflict';
                $this->db->table('inbox')->where('message_id', $event->messageId)->update(['result' => $result]);

                return $result;
            }

            return 'created';
        }, 3);
    }

    public function claimDue(DateTimeImmutable $now): ?PaymentClaim
    {
        return $this->db->transaction(function () use ($now): ?PaymentClaim {
            $row = $this->db->table('payments')
                ->whereIn('status', [PaymentStatus::Pending->value, PaymentStatus::RetryScheduled->value])
                ->where('next_attempt_at', '<=', self::time($now))->whereColumn('attempts', '<', 'attempt_limit')
                ->orderBy('next_attempt_at')->orderBy('id')->lock('FOR UPDATE SKIP LOCKED')->first();
            if ($row === null) {
                return null;
            }
            $token = (string) Str::uuid();
            $attempt = (int) $row->attempts + 1;
            $this->db->table('payments')->where('id', $row->id)->update([
                'attempts' => $attempt, 'status' => PaymentStatus::Processing->value, 'claim_token' => $token,
                'lease_until' => self::time($now->add(new DateInterval('PT60S'))), 'next_attempt_at' => null,
                'updated_at' => self::time($now),
            ]);
            $this->db->table('payment_attempts')->insert([
                'payment_id' => $row->id, 'attempt_number' => $attempt, 'outcome' => 'processing', 'started_at' => self::time($now),
            ]);

            return self::claim($row, $token, $attempt);
        }, 3);
    }

    public function recoverExpired(DateTimeImmutable $now, RetryPolicy $policy, bool $idempotent): bool
    {
        return $this->db->transaction(function () use ($now, $policy, $idempotent): bool {
            $row = $this->db->table('payments')->where('status', PaymentStatus::Processing->value)
                ->where('lease_until', '<=', self::time($now))->orderBy('lease_until')->orderBy('id')
                ->lock('FOR UPDATE SKIP LOCKED')->first();
            if ($row === null) {
                return false;
            }
            $claim = self::claim($row, $row->claim_token, (int) $row->attempts);
            $result = new GatewayResult(GatewayOutcome::Ambiguous, 'lease_expired');
            $decision = $policy->resolve($result, $claim->attempt, $idempotent, $claim->uncertain, $claim->limit);
            $this->record($claim, $result, $decision, $now);
            $this->db->afterCommit(static fn () => Log::warning('payment.lease_expired', [
                'payment_id' => $row->id, 'order_id' => $row->order_id, 'attempt' => $claim->attempt,
                'status' => $decision->status->value,
            ]));

            return true;
        }, 3);
    }

    public function finish(PaymentClaim $claim, GatewayResult $result, PaymentDecision $decision, DateTimeImmutable $now): bool
    {
        return $this->db->transaction(fn (): bool => $this->record($claim, $result, $decision, $now, true), 3);
    }

    private function record(
        PaymentClaim $claim,
        GatewayResult $result,
        PaymentDecision $decision,
        DateTimeImmutable $now,
        bool $requireActiveLease = false,
    ): bool {
        $query = $this->db->table('payments')->where('id', $claim->paymentId)
            ->where('status', PaymentStatus::Processing->value)->where('claim_token', $claim->token);
        if ($requireActiveLease) {
            $query->where('lease_until', '>', self::time($now));
        }
        $changed = $query->update([
            'status' => $decision->status->value, 'uncertain' => $decision->uncertain,
            'lease_until' => null, 'claim_token' => null, 'last_error' => $result->code,
            'next_attempt_at' => $decision->delay === null ? null : self::time($now->add(new DateInterval('PT'.$decision->delay.'S'))),
            'paid_at' => $decision->status === PaymentStatus::Paid ? self::time($now) : null,
            'provider_reference' => $result->reference, 'updated_at' => self::time($now),
        ]);
        if ($changed !== 1) {
            return false;
        }

        $this->db->table('payment_attempts')->where('payment_id', $claim->paymentId)->where('attempt_number', $claim->attempt)
            ->update([
                'outcome' => $result->outcome->value, 'error_code' => $result->code, 'finished_at' => self::time($now),
            ]);

        return true;
    }

    public function find(string $orderId): ?DriverPayment
    {
        $row = (new PaymentRecord)->setConnection($this->db->getName())->newQuery()->where('order_id', $orderId)->first();

        return $row === null ? null : new DriverPayment(
            $row->id, $row->order_id, $row->amount_cents, $row->idempotency_key, PaymentStatus::from($row->status), $row->attempts,
        );
    }

    public function reconcile(DriverPayment $payment, GatewayResult $result, string $actor, bool $retry, DateTimeImmutable $now): string
    {
        return $this->db->transaction(function () use ($payment, $result, $actor, $retry, $now): string {
            $query = $this->db->table('payments')->where('id', $payment->id);
            $row = (clone $query)->lockForUpdate()->first();
            if ($row === null || $row->status !== $payment->status->value || (int) $row->attempts !== $payment->attempts || ! $payment->canReconcile()) {
                return 'state_changed';
            }

            $decision = $result->code ?? $result->outcome->value;
            if ($result->outcome === GatewayOutcome::Paid) {
                $query->update([
                    'status' => PaymentStatus::Paid->value, 'uncertain' => false, 'last_error' => null,
                    'provider_reference' => $result->reference, 'paid_at' => self::time($now), 'updated_at' => self::time($now),
                ]);
                $decision = 'paid';
            } elseif ($retry && $result->code === 'not_found') {
                $query->update([
                    'status' => PaymentStatus::RetryScheduled->value, 'uncertain' => false,
                    'attempt_limit' => (int) $row->attempts + 1,
                    'next_attempt_at' => self::time($now), 'updated_at' => self::time($now),
                ]);
                $decision = 'manual_retry_scheduled';
            }

            $this->db->table('payment_reconciliations')->insert([
                'payment_id' => $payment->id, 'actor' => $actor, 'result' => $decision,
                'provider_reference' => $result->reference, 'created_at' => self::time($now),
            ]);

            return $decision;
        }, 3);
    }

    private static function claim(object $row, string $token, int $attempt): PaymentClaim
    {
        return new PaymentClaim(
            $row->id, new PaymentRequest($row->order_id, (int) $row->amount_cents, $row->idempotency_key),
            $token, $attempt, (int) $row->attempt_limit, (bool) $row->uncertain, $row->message_id, $row->correlation_id,
        );
    }

    private static function onlyDuplicate(QueryException $error): void
    {
        if (($error->errorInfo[1] ?? null) !== 1062) {
            throw $error;
        }
    }

    private static function time(DateTimeImmutable $time): string
    {
        return $time->format('Y-m-d H:i:s.u');
    }
}
