<?php

declare(strict_types=1);

use App\Application\Order\DTOs\InboundEvent;
use App\Application\Order\Ports\OrderStore;
use App\Application\Order\UseCases\ProcessInboundEvent;
use App\Domain\Order\Entities\Order;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Events\OrderDelivered;
use App\Domain\Order\ValueObjects\EventId;
use App\Domain\Order\ValueObjects\OrderId;
use App\Presentation\Input\EventInput;
use App\Presentation\Input\ExactJson;

final class InMemoryOrderStore implements OrderStore
{
    public array $events = [];

    public array $orders = [];

    public array $finished = [];

    public array $outbox = [];

    public array $receipts = [];

    public function transact(Closure $work): mixed
    {
        return $work();
    }

    public function lockOrder(OrderId $orderId): void {}

    public function existingHashOrInsert(InboundEvent $event): ?string
    {
        if (isset($this->events[$event->id->value])) {
            return $this->events[$event->id->value]->hash;
        }
        $this->events[$event->id->value] = $event;

        return null;
    }

    public function order(OrderId $id): ?Order
    {
        return $this->orders[$id->value] ?? null;
    }

    public function createOrder(InboundEvent $event): void
    {
        $this->orders[$event->orderId->value] = new Order(OrderStatus::Created, $event->occurredAt, $event->valueCents, $event->store);
    }

    public function pending(OrderId $orderId): iterable
    {
        $events = array_filter($this->events, fn (InboundEvent $e) => $e->orderId->value === $orderId->value && ($this->finished[$e->id->value][0] ?? null) === 'pending_dependency');
        usort($events, static fn (InboundEvent $a, InboundEvent $b) => [$a->occurredAt, $a->id->value] <=> [$b->occurredAt, $b->id->value]);

        return $events;
    }

    public function advance(InboundEvent $event, Order $order): void
    {
        $this->orders[$event->orderId->value] = $order;
    }

    public function enqueueDelivery(OrderDelivered $delivery, string $correlationId): void
    {
        $this->outbox[] = [$delivery->orderId->value, $delivery->fee->cents];
    }

    public function finish(EventId $eventId, string $status, ?string $reason = null): void
    {
        $this->finished[$eventId->value] = [$status, $reason];
    }

    public function receipt(?string $eventId, string $status, ?string $reason, string $correlationId): void
    {
        $this->receipts[] = [$eventId, $status, $reason];
    }
}

function inbound(string $id, string $order, string $type, string $time = '10:00:00', int $value = 200): InboundEvent
{
    $payload = $type === 'created' ? ['store' => 'Loja', 'value' => $value] : (object) [];
    $body = json_encode(['event_id' => $id, 'order_id' => $order, 'type' => $type,
        'occurred_at' => '2026-11-26T'.$time.'Z', 'payload' => $payload], JSON_THROW_ON_ERROR);

    return EventInput::parse(ExactJson::decode($body), 'test');
}

it('replays dependencies with stable order and records a single delivery for each order', function () {
    $store = new InMemoryOrderStore;
    $process = new ProcessInboundEvent($store);
    $delivery = inbound('B', 'PED-300', 'delivered');
    expect($process->handle($delivery)['status'])->toBe('pending_dependency')
        ->and($process->handle(inbound('C', 'PED-300', 'cancelled'))['status'])->toBe('pending_dependency')
        ->and($process->handle(inbound('D', 'another', 'delivered'))['status'])->toBe('pending_dependency');

    $process->handle(inbound('A', 'PED-300', 'created', '09:00:00'));
    expect($store->orders['PED-300']->status())->toBe(OrderStatus::Delivered)
        ->and($store->finished['C'])->toBe(['ignored', 'terminal_conflict'])
        ->and($store->finished['D'])->toBe(['pending_dependency', null])
        ->and($process->handle($delivery)['reason'])->toBe('duplicate_event')
        ->and($process->handle(inbound('B', 'other', 'delivered'))['reason'])->toBe('event_id_conflict')
        ->and($process->handle(inbound('E', 'PED-300', 'created', '10:10:00', 250))['reason'])->toBe('created_conflict')
        ->and($store->outbox)->toBe([['PED-300', 2000]])
        ->and($store->receipts)->toHaveCount(7);
});

it('rejects a dependency that predates creation', function () {
    $store = new InMemoryOrderStore;
    $process = new ProcessInboundEvent($store);
    $process->handle(inbound('B', 'P', 'delivered', '08:00:00'));
    $process->handle(inbound('A', 'P', 'created', '09:00:00'));
    expect($store->finished['B'])->toBe(['rejected', 'before_creation'])
        ->and($store->outbox)->toBeEmpty();
});
