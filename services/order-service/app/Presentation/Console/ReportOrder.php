<?php

declare(strict_types=1);

namespace App\Presentation\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Connection;

final class ReportOrder extends Command
{
    protected $signature = 'orders:report {orderId?} {--limit=100 : Maximum rows per section}';

    protected $description = 'Show order status, inbound events, receipts and outbox metadata';

    public function handle(Connection $db): int
    {
        $id = $this->argument('orderId');
        $limit = max(1, min(1000, (int) $this->option('limit')));
        $orders = $db->table('orders')->join('stores', 'stores.id', '=', 'orders.store_id')
            ->select('orders.*', 'stores.name as store');
        $events = $db->table('inbound_events')->select(['event_id', 'order_id', 'type', 'occurred_at', 'status', 'reason', 'attempts', 'processed_at']);
        $outbox = $db->table('outbox')->select(['order_id', 'message_id', 'type', 'attempts', 'published_at']);
        $receipts = $db->table('event_receipts');
        if ($id !== null) {
            foreach ([$orders, $events, $outbox] as $query) {
                $query->where('order_id', $id);
            }
            $receipts->whereIn('event_id', $db->table('inbound_events')->select('event_id')->where('order_id', $id));
        }

        $this->line(json_encode([
            'orders' => $orders->orderBy('order_id')->limit($limit)->get(),
            'inbound_events' => $events->orderBy('occurred_at')->orderBy('event_id')->limit($limit)->get(),
            'event_receipts' => $receipts->orderByDesc('id')->limit($limit)->get(),
            'outbox' => $outbox->orderBy('available_at')->limit($limit)->get(),
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

        return self::SUCCESS;
    }
}
