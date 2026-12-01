<?php

declare(strict_types=1);

namespace App\Application\Payment\Ports;

use App\Application\Payment\DTOs\OrderDelivered;
use DateTimeImmutable;

interface DeliveryInbox
{
    public function receive(OrderDelivered $event, DateTimeImmutable $now): string;
}
