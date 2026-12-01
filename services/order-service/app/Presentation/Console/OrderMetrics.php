<?php

declare(strict_types=1);

namespace App\Presentation\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Log;

final class OrderMetrics extends Command
{
    protected $signature = 'orders:metrics {--log : Write metrics and age alerts to the JSON log}';

    protected $description = 'Count received events, unresolved dependencies and unpublished deliveries';

    public function handle(Connection $db): int
    {
        $pending = $db->table('inbound_events')->where('status', 'pending_dependency');
        $outbox = $db->table('outbox')->whereNull('published_at');
        $metrics = [
            'event_receipts' => $db->table('event_receipts')->selectRaw('result, COUNT(*) AS total')
                ->groupBy('result')->pluck('total', 'result'),
            'pending_dependencies' => $pending->count(),
            'oldest_dependency_seconds' => (int) $pending->selectRaw('TIMESTAMPDIFF(SECOND, MIN(received_at), UTC_TIMESTAMP()) AS age')->first()?->age,
            'outbox_unpublished' => $outbox->count(),
            'oldest_unpublished_seconds' => (int) $outbox->selectRaw('TIMESTAMPDIFF(SECOND, MIN(created_at), UTC_TIMESTAMP()) AS age')->first()?->age,
        ];
        if ($this->option('log')) {
            Log::info('orders.metrics', $metrics);
            if ($metrics['oldest_dependency_seconds'] >= 3600) {
                Log::warning('orders.dependency_overdue', ['oldest_dependency_seconds' => $metrics['oldest_dependency_seconds']]);
            }
        }
        $this->line(json_encode($metrics, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
