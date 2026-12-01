<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Order\DTOs\InboundEvent;
use App\Application\Order\Ports\OrderStore;
use App\Domain\Order\Entities\Order;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Events\OrderDelivered;
use App\Domain\Order\ValueObjects\EventId;
use App\Domain\Order\ValueObjects\OrderId;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use RuntimeException;

final readonly class SqlOrderStore implements OrderStore
{
    public function __construct(private Connection $db, private StoreCatalog $stores) {}

    public function transact(Closure $work): mixed
    {
        return $this->db->transaction($work, 3);
    }

    public function lockOrder(OrderId $orderId): void
    {
        $this->db->table('order_keys')->upsert(['order_id' => $orderId->value], ['order_id'], ['order_id']);
        $this->db->table('order_keys')->where('order_id', $orderId->value)->lockForUpdate()->first();
    }

    public function existingHashOrInsert(InboundEvent $event): ?string
    {
        try {
            $this->db->table('inbound_events')->insert([
                'event_id' => $event->id->value, 'order_id' => $event->orderId->value, 'type' => $event->type->value,
                'occurred_at' => self::sqlTime($event->occurredAt), 'payload' => $event->payload,
                'payload_hash' => $event->hash, 'correlation_id' => $event->correlationId,
                'status' => 'received', 'received_at' => now()->format('Y-m-d H:i:s.u'),
            ]);

            return null;
        } catch (QueryException $error) {
            if (($error->errorInfo[1] ?? null) !== 1062) {
                throw $error;
            }
            $row = $this->db->table('inbound_events')->where('event_id', $event->id->value)->lockForUpdate()->first();

            return $row->payload_hash ?? throw new RuntimeException('Duplicate event row missing', previous: $error);
        }
    }

    public function order(OrderId $id): ?Order
    {
        $row = $this->orderRecord()->newQuery()->join('stores', 'stores.id', '=', 'orders.store_id')
            ->select('orders.*', 'stores.name as store')->find($id->value);

        return $row === null ? null : new Order(
            OrderStatus::from($row->status),
            self::isoTime($row->created_occurred_at),
            $row->value_cents,
            $row->store,
        );
    }

    public function createOrder(InboundEvent $event): void
    {
        $this->orderRecord()->forceFill([
            'order_id' => $event->orderId->value,
            'store_id' => $this->stores->resolve($event->store ?? throw new \LogicException('Created order requires a store')),
            'value_cents' => $event->valueCents,
            'status' => OrderStatus::Created->value, 'created_occurred_at' => self::sqlTime($event->occurredAt),
            'last_occurred_at' => self::sqlTime($event->occurredAt), 'version' => 1, 'updated_at' => now(),
        ])->save();
    }

    public function pending(OrderId $orderId): iterable
    {
        // Read the snapshot before changing statuses so updates cannot move candidates between result pages.
        foreach ($this->db->table('inbound_events')->where('order_id', $orderId->value)->where('status', 'pending_dependency')
            ->orderBy('occurred_at')->orderBy('event_id')->get() as $row) {
            yield new InboundEvent(
                new EventId($row->event_id), new OrderId($row->order_id), OrderStatus::from($row->type), self::isoTime($row->occurred_at),
                $row->payload, $row->payload_hash, $row->correlation_id, null, null,
            );
        }
    }

    public function advance(InboundEvent $event, Order $order): void
    {
        $this->db->table('orders')->where('order_id', $event->orderId->value)->increment('version', 1, [
            'status' => $order->status()->value,
            'last_occurred_at' => self::sqlTime($event->occurredAt),
            'updated_at' => now(),
        ]);
    }

    public function enqueueDelivery(OrderDelivered $delivery, string $correlationId): void
    {
        $payload = [
            'message_id' => $delivery->messageId,
            'type' => OrderDelivered::TYPE, 'order_id' => $delivery->orderId->value,
            'amount_cents' => $delivery->fee->cents, 'currency' => 'BRL',
            'occurred_at' => $delivery->occurredAt, 'correlation_id' => $correlationId,
        ];
        $this->db->table('outbox')->insert([
            'message_id' => $payload['message_id'], 'order_id' => $delivery->orderId->value, 'type' => $payload['type'],
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'available_at' => now(), 'created_at' => now(),
        ]);
    }

    public function finish(EventId $eventId, string $status, ?string $reason = null): void
    {
        $this->db->table('inbound_events')->where('event_id', $eventId->value)->increment('attempts', 1, [
            'status' => $status, 'reason' => $reason,
            'processed_at' => $status === 'pending_dependency' ? null : now(),
        ]);
        if ($reason === 'terminal_conflict') {
            $this->db->afterCommit(static fn () => Log::warning('order.requires_reconciliation', ['event_id' => $eventId->value, 'reason' => $reason]));
        }
    }

    public function receipt(?string $eventId, string $status, ?string $reason, string $correlationId): void
    {
        $this->db->table('event_receipts')->insert([
            'event_id' => $eventId, 'result' => $status, 'reason' => $reason,
            'received_at' => now()->format('Y-m-d H:i:s.u'), 'correlation_id' => $correlationId,
        ]);
    }

    private function orderRecord(): OrderRecord
    {
        return (new OrderRecord)->setConnection($this->db->getName());
    }

    private static function sqlTime(string $time): string
    {
        return str_replace('T', ' ', substr($time, 0, -1));
    }

    private static function isoTime(string $time): string
    {
        return str_replace(' ', 'T', str_pad($time, 26, '0')).'Z';
    }
}
