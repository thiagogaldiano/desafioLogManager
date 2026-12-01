<?php

declare(strict_types=1);

namespace App\Presentation\Console;

use App\Infrastructure\Messaging\RabbitConnection;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Log;
use Throwable;

final class PaymentMetrics extends Command
{
    protected $signature = 'payments:metrics {--log : Write metrics to the JSON log}';

    protected $description = 'Count financial states, retries, message backlog and dead letters';

    public function handle(Connection $db): int
    {
        $metrics = [
            'payments_by_status' => $db->table('payments')->selectRaw('status, COUNT(*) AS total')
                ->groupBy('status')->pluck('total', 'status'),
            'retry_attempts' => $db->table('payment_attempts')->where('attempt_number', '>', 1)->count(),
            'messages_ready' => null,
            'dead_letters_ready' => null,
        ];
        try {
            $connection = RabbitConnection::open();
            try {
                $channel = $connection->channel();
                RabbitConnection::declareTopology($channel);
                [, $metrics['messages_ready']] = $channel->queue_declare(RabbitConnection::QUEUE, passive: true);
                [, $metrics['dead_letters_ready']] = $channel->queue_declare(RabbitConnection::QUEUE.'.dead', passive: true);
            } finally {
                $connection->close();
            }
        } catch (Throwable $error) {
            Log::warning('payments.broker_metrics_unavailable', ['reason' => $error::class]);
        }
        if ($this->option('log')) {
            Log::info('payments.metrics', $metrics);
        }
        $this->line(json_encode($metrics, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
