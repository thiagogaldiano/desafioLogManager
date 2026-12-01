<?php

declare(strict_types=1);

namespace App\Application\Order\UseCases;

use App\Application\Order\DTOs\InboundEvent;
use App\Application\Order\Ports\OrderStore;
use App\Domain\Order\Entities\Order;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Events\OrderDelivered;
use App\Domain\Order\ValueObjects\Money;

final readonly class ProcessInboundEvent
{
    public function __construct(private OrderStore $store) {}

    /** @return array{status: string, reason: ?string} */
    public function handle(InboundEvent $event): array
    {
        return $this->store->transact(function () use ($event): array {
            $this->store->lockOrder($event->orderId);
            $hash = $this->store->existingHashOrInsert($event);

            if ($hash !== null) {
                $result = hash_equals($hash, $event->hash)
                    ? ['status' => 'ignored', 'reason' => 'duplicate_event']
                    : ['status' => 'rejected', 'reason' => 'event_id_conflict'];
            } else {
                $result = $this->process($event);
            }
            $this->store->receipt($event->id->value, $result['status'], $result['reason'], $event->correlationId);

            return $result;
        });
    }

    /** @return array{status: string, reason: ?string} */
    private function process(InboundEvent $event): array
    {
        $order = $this->store->order($event->orderId);
        if ($order !== null) {
            return $this->apply($event, $order);
        }
        if ($event->type !== OrderStatus::Created) {
            return $this->record($event, 'pending_dependency', null);
        }

        $this->store->createOrder($event);
        $order = new Order(
            OrderStatus::Created,
            $event->occurredAt,
            $event->valueCents ?? throw new \LogicException('Missing order amount'),
            $event->store ?? throw new \LogicException('Missing store'),
        );
        foreach ($this->store->pending($event->orderId) as $pending) {
            $this->apply($pending, $order);
        }

        return $this->record($event, 'applied', null);
    }

    /** @return array{status: string, reason: ?string} */
    private function apply(InboundEvent $event, Order $order): array
    {
        if ($event->occurredAt < $order->createdOccurredAt) {
            return $this->record($event, 'rejected', 'before_creation');
        }
        if ($event->type === OrderStatus::Created) {
            $reason = $order->valueCents === $event->valueCents && $order->store === $event->store
                ? ($order->status() === OrderStatus::Created ? 'already_in_state' : 'stale_transition')
                : 'created_conflict';

            return $this->record($event, 'ignored', $reason);
        }

        $result = $order->transitionTo($event->type);
        if ($result !== 'applied') {
            return $this->record($event, 'ignored', $result);
        }

        $this->store->advance($event, $order);
        if ($event->type === OrderStatus::Delivered) {
            $delivery = new OrderDelivered($event->orderId, Money::fromCents($order->valueCents)->tenPercent(), $event->occurredAt);
            $this->store->enqueueDelivery($delivery, $event->correlationId);
        }

        return $this->record($event, 'applied', null);
    }

    /** @return array{status: string, reason: ?string} */
    private function record(InboundEvent $event, string $status, ?string $reason): array
    {
        $this->store->finish($event->id, $status, $reason);

        return ['status' => $status, 'reason' => $reason];
    }
}
