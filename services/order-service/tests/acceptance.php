<?php

declare(strict_types=1);

use Illuminate\Database\Connection;

require __DIR__.'/../vendor/autoload.php';
require __DIR__.'/Integration/application.php';

$db = integrationApplication()->make(Connection::class);
$orders = $db->table('orders')->orderBy('order_id')->get()->map(static fn (object $row): array => [
    $row->order_id, $row->status, (int) $row->value_cents,
])->all();
$events = $db->table('inbound_events')->whereIn('event_id', ['evt-003', 'evt-012', 'evt-020'])
    ->orderBy('event_id')->get()->map(static fn (object $row): array => [$row->event_id, $row->status, $row->reason])->all();
$receipts = $db->table('event_receipts')->count();
$deliveries = $db->table('outbox')->whereNotNull('published_at')->count();
if ($orders !== [['PED-100', 'delivered', 15000], ['PED-200', 'cancelled', 8000], ['PED-300', 'delivered', 20000]]
    || $events !== [['evt-003', 'ignored', 'stale_transition'], ['evt-012', 'ignored', 'order_cancelled'], ['evt-020', 'applied', null]]
    || $receipts !== 20 || $deliveries !== 2) {
    throw new RuntimeException('Order states, delivery history or replay audit differ from the fixture');
}

echo json_encode(['orders' => $orders, 'receipts' => $receipts, 'deliveries' => $deliveries], JSON_THROW_ON_ERROR).PHP_EOL;
