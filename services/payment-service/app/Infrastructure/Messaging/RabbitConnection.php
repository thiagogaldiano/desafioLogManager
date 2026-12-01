<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging;

use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Wire\AMQPTable;

final readonly class RabbitConnection
{
    public const EXCHANGE = 'orders.events';

    public const QUEUE = 'payments.order-delivered.v1';

    public const ROUTE = 'OrderDelivered.v1';

    public static function open(): AMQPStreamConnection
    {
        return new AMQPStreamConnection(
            (string) config('delivery.rabbitmq.host'),
            (int) config('delivery.rabbitmq.port'),
            (string) config('delivery.rabbitmq.user'),
            (string) config('delivery.rabbitmq.password'),
            '/', false, 'AMQPLAIN', null, 'en_US', 3.0, 15.0, null, false, 5,
        );
    }

    public static function declareTopology(AMQPChannel $channel): void
    {
        $channel->exchange_declare(self::EXCHANGE, 'direct', false, true, false);
        $channel->exchange_declare('orders.dead', 'direct', false, true, false);
        $channel->queue_declare(self::QUEUE.'.dead', false, true, false, false);
        $channel->queue_bind(self::QUEUE.'.dead', 'orders.dead', self::ROUTE);
        $channel->queue_declare(self::QUEUE, false, true, false, false, false, new AMQPTable([
            'x-dead-letter-exchange' => 'orders.dead',
            'x-dead-letter-routing-key' => self::ROUTE,
        ]));
        $channel->queue_bind(self::QUEUE, self::EXCHANGE, self::ROUTE);
    }
}
