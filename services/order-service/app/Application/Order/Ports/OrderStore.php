<?php

declare(strict_types=1);

namespace App\Application\Order\Ports;

use App\Application\Order\DTOs\InboundEvent;
use App\Domain\Order\Entities\Order;
use App\Domain\Order\Events\OrderDelivered;
use App\Domain\Order\ValueObjects\EventId;
use App\Domain\Order\ValueObjects\OrderId;
use Closure;

interface OrderStore
{
    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function transact(Closure $work): mixed;

    public function lockOrder(OrderId $orderId): void;

    public function existingHashOrInsert(InboundEvent $event): ?string;

    public function order(OrderId $id): ?Order;

    public function createOrder(InboundEvent $event): void;

    /** @return iterable<InboundEvent> */
    public function pending(OrderId $orderId): iterable;

    public function advance(InboundEvent $event, Order $order): void;

    public function enqueueDelivery(OrderDelivered $delivery, string $correlationId): void;

    public function finish(EventId $eventId, string $status, ?string $reason = null): void;

    public function receipt(?string $eventId, string $status, ?string $reason, string $correlationId): void;
}
