<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Message\AMQPMessage;
use RuntimeException;
use Throwable;

final class OutboxRelay
{
    private ?AMQPStreamConnection $connection = null;

    private ?AMQPChannel $channel = null;

    public function __construct(private readonly Connection $db) {}

    public function tick(): bool
    {
        $token = (string) Str::uuid();
        $row = $this->db->transaction(function () use ($token): ?object {
            $now = now();
            $row = $this->db->table('outbox')->whereNull('published_at')->where('available_at', '<=', $now)
                ->where(static fn ($query) => $query->whereNull('lease_until')->orWhere('lease_until', '<=', $now))
                ->orderBy('available_at')->orderBy('message_id')->lock('FOR UPDATE SKIP LOCKED')->first();
            if ($row !== null) {
                $this->db->table('outbox')->where('message_id', $row->message_id)
                    ->increment('attempts', 1, ['claim_token' => $token, 'lease_until' => $now->copy()->addSeconds(30)]);
            }

            return $row;
        }, 3);
        if ($row === null) {
            return false;
        }

        try {
            $this->publish($row->message_id, $row->payload);
            $this->db->table('outbox')->where('message_id', $row->message_id)->where('claim_token', $token)
                ->update(['published_at' => now(), 'lease_until' => null, 'claim_token' => null]);
            Log::info('outbox.published', ['message_id' => $row->message_id, 'order_id' => $row->order_id]);
        } catch (Throwable $error) {
            $this->disconnect();
            $delay = min(300, 2 ** min(9, $row->attempts + 1));
            $this->db->table('outbox')->where('message_id', $row->message_id)->where('claim_token', $token)
                ->update(['available_at' => now()->addSeconds($delay), 'lease_until' => null, 'claim_token' => null]);
            Log::warning('outbox.publish_failed', ['message_id' => $row->message_id, 'reason' => $error::class]);
        }

        return true;
    }

    private function publish(string $id, string $payload): void
    {
        $channel = $this->channel();
        $confirmed = false;
        $rejected = false;
        $channel->set_ack_handler(static function () use (&$confirmed): void {
            $confirmed = true;
        });
        $reject = static function () use (&$rejected): void {
            $rejected = true;
        };
        $channel->set_nack_handler($reject);
        $channel->set_return_listener($reject);
        $channel->basic_publish(new AMQPMessage($payload, [
            'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
            'content_type' => 'application/json', 'message_id' => $id, 'type' => RabbitConnection::ROUTE,
        ]), RabbitConnection::EXCHANGE, RabbitConnection::ROUTE, true);
        $channel->wait_for_pending_acks_returns(8);
        if (! $confirmed || $rejected) {
            throw new RuntimeException('Publish not confirmed and routed');
        }
    }

    private function channel(): AMQPChannel
    {
        if ($this->channel !== null) {
            return $this->channel;
        }

        $this->connection = RabbitConnection::open();
        $channel = $this->connection->channel();
        RabbitConnection::declareTopology($channel);
        $channel->confirm_select();

        return $this->channel = $channel;
    }

    private function disconnect(): void
    {
        try {
            $this->connection?->close();
        } catch (Throwable) {
            // The broker may already have closed the connection.
        } finally {
            $this->connection = null;
            $this->channel = null;
        }
    }
}
