<?php

declare(strict_types=1);

use App\Application\Order\UseCases\ProcessInboundEvent;
use App\Infrastructure\Messaging\OutboxRelay;
use App\Infrastructure\Messaging\RabbitConnection;
use App\Presentation\Input\EventInput;
use App\Presentation\Input\ExactJson;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use PhpAmqpLib\Message\AMQPMessage;

require_once __DIR__.'/application.php';

it('republishes an expired outbox claim when the broker accepted an earlier publication', function () {
    if (getenv('RUN_INTEGRATION') !== '1') {
        $this->markTestSkipped('Set RUN_INTEGRATION=1 on a dedicated Compose project');
    }
    $app = $this->app;
    $db = $app->make(Connection::class);
    $orders = $app->make(ProcessInboundEvent::class);
    $id = 'relay-'.Str::uuid();
    foreach (['created', 'delivered'] as $type) {
        $body = json_encode(integrationEvent($id.'-'.$type, $id, $type), JSON_THROW_ON_ERROR);
        $orders->handle(EventInput::parse(ExactJson::decode($body), 'integration'));
    }

    $query = $db->table('outbox')->where('order_id', $id);
    $row = $query->first();
    // Simulate a crash immediately after a confirmed publish, before the database records it.
    $connection = RabbitConnection::open();
    try {
        $channel = $connection->channel();
        RabbitConnection::declareTopology($channel);
        $channel->confirm_select();
        $channel->basic_publish(new AMQPMessage($row->payload, ['delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT]),
            RabbitConnection::EXCHANGE, RabbitConnection::ROUTE, true);
        $channel->wait_for_pending_acks(8);
        $query->update(['attempts' => 1, 'claim_token' => (string) Str::uuid(), 'lease_until' => now()->subSecond(), 'available_at' => now()->subDay()]);

        expect($app->make(OutboxRelay::class)->tick())->toBeTrue()
            ->and($query->value('published_at'))->not->toBeNull()
            ->and((int) $query->value('attempts'))->toBe(2);

        $copies = [$channel->basic_get(RabbitConnection::QUEUE, true), $channel->basic_get(RabbitConnection::QUEUE, true)];
        expect(array_map(static fn (AMQPMessage $copy): string => json_decode($copy->getBody(), true, flags: JSON_THROW_ON_ERROR)['message_id'], $copies))
            ->toBe([$row->message_id, $row->message_id]);
    } finally {
        $connection->close();
    }
});
