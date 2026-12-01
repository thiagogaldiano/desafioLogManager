<?php

declare(strict_types=1);

namespace App\Presentation\Console;

use App\Application\Payment\DTOs\OrderDelivered;
use App\Infrastructure\Messaging\RabbitConnection;
use Illuminate\Console\Command;
use InvalidArgumentException;
use JsonException;
use PhpAmqpLib\Message\AMQPMessage;

final class DeadLetter extends Command
{
    protected $signature = 'payments:dead-letter {--replay= : Replay the head message only when its SHA-256 matches}';

    protected $description = 'Inspect metadata for the queue head and optionally replay a validated message';

    public function handle(): int
    {
        $connection = RabbitConnection::open();
        try {
            $channel = $connection->channel();
            RabbitConnection::declareTopology($channel);
            $message = $channel->basic_get(RabbitConnection::QUEUE.'.dead');
            if ($message === null) {
                $this->line('empty');

                return self::SUCCESS;
            }

            $body = $message->getBody();
            $hash = hash('sha256', $body);
            try {
                $delivery = OrderDelivered::fromJson($body);
            } catch (JsonException|InvalidArgumentException) {
                $delivery = null;
            }
            $this->line(json_encode(['sha256' => $hash, 'valid' => $delivery !== null,
                'message_id' => $delivery?->messageId, 'order_id' => $delivery?->orderId], JSON_THROW_ON_ERROR));
            $expected = $this->option('replay');
            if ($expected === null) {
                return self::SUCCESS;
            }
            if ($delivery === null || ! hash_equals($hash, (string) $expected)) {
                $this->error('replay_requires_valid_message_and_matching_hash');

                return self::INVALID;
            }

            $channel->confirm_select();
            $confirmed = false;
            $returned = false;
            $channel->set_ack_handler(static function () use (&$confirmed): void {
                $confirmed = true;
            });
            $channel->set_return_listener(static function () use (&$returned): void {
                $returned = true;
            });
            $channel->basic_publish(new AMQPMessage($body, [
                'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT, 'message_id' => $delivery->messageId,
            ]), RabbitConnection::EXCHANGE, RabbitConnection::ROUTE, true);
            $channel->wait_for_pending_acks_returns(8);
            if (! $confirmed || $returned) {
                $this->error('replay_unconfirmed');

                return self::FAILURE;
            }

            $message->ack();

            return self::SUCCESS;
        } finally {
            // Closing without ACK requeues the inspected message.
            $connection->close();
        }
    }
}
