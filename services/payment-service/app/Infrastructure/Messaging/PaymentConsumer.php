<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging;

use App\Application\Payment\DTOs\OrderDelivered;
use App\Application\Payment\Ports\DeliveryInbox;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use JsonException;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;
use Psr\Clock\ClockInterface;
use Throwable;

final readonly class PaymentConsumer
{
    public function __construct(private DeliveryInbox $store, private ClockInterface $clock) {}

    public function run(bool $once): void
    {
        $connection = RabbitConnection::open();
        try {
            $channel = $connection->channel();
            RabbitConnection::declareTopology($channel);

            if ($once) {
                for ($count = 0; $count < 100; $count++) {
                    $message = $channel->basic_get(RabbitConnection::QUEUE);
                    if ($message === null) {
                        return;
                    }
                    $this->handle($message);
                }

                return;
            }

            $channel->basic_qos(0, 10, false);
            $channel->basic_consume(RabbitConnection::QUEUE, callback: $this->handle(...));
            while ($channel->is_consuming()) {
                try {
                    $channel->wait(timeout: 4);
                } catch (AMQPTimeoutException) {
                    // Let the channel send heartbeats when idle.
                }
            }
        } finally {
            $connection->close();
        }
    }

    private function handle(AMQPMessage $message): void
    {
        try {
            $event = OrderDelivered::fromJson($message->getBody());
        } catch (InvalidArgumentException|JsonException $error) {
            Log::warning('payments.invalid_message', ['reason' => $error instanceof JsonException ? 'invalid_json' : $error->getMessage()]);
            $message->reject(false);

            return;
        }

        try {
            $result = $this->store->receive($event, $this->clock->now());
        } catch (Throwable $error) {
            Log::error('payments.inbox_unavailable', ['message_id' => $event->messageId, 'reason' => $error::class]);
            $message->nack(true);

            // Exit this consumer and let the process supervisor restart the connection.
            throw new \RuntimeException('Payment inbox unavailable');
        }

        $context = [
            'message_id' => $event->messageId, 'order_id' => $event->orderId,
            'correlation_id' => $event->correlationId, 'reason' => $result,
        ];
        if ($result === 'message_id_conflict' || $result === 'amount_conflict') {
            Log::warning('payments.delivery_conflict', $context);
            $message->reject(false);

            return;
        }

        $message->ack();
        Log::info('payments.delivery_received', $context);
    }
}
