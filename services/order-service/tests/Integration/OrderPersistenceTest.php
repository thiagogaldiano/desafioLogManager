<?php

declare(strict_types=1);

use App\Application\Order\UseCases\ProcessInboundEvent;
use App\Presentation\Input\EventInput;
use App\Presentation\Input\ExactJson;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

require_once __DIR__.'/application.php';

beforeEach(function () {
    if (getenv('RUN_INTEGRATION') !== '1') {
        $this->markTestSkipped('Set RUN_INTEGRATION=1 on a dedicated Compose project');
    }
});

it('serializes concurrent delivery and creation with a single result for the event', function () {
    $app = $this->app;
    $db = $app->make(Connection::class);
    $id = 'it-'.Str::uuid();
    $created = integrationEvent($id.'-created', $id, 'created');
    $delivery = integrationEvent($id.'-delivered', $id, 'delivered');
    $otherDelivery = integrationEvent($id.'-other', $id, 'delivered');

    $processes = [];
    $paths = [];
    try {
        // Start all processes before waiting for any of their results.
        foreach ([[$delivery], [$created], [$delivery], [$otherDelivery]] as $batch) {
            $file = tempnam(sys_get_temp_dir(), 'orders-');
            $paths[] = $file;
            file_put_contents($file, json_encode($batch, JSON_THROW_ON_ERROR));
            $process = new Process([PHP_BINARY, 'artisan', 'orders:process', $file], dirname(__DIR__, 2), timeout: 15);
            $process->start();
            $processes[] = $process;
        }
        foreach ($processes as $process) {
            expect($process->wait())->toBe(0, $process->getErrorOutput());
        }
    } finally {
        foreach ($paths as $file) {
            unlink($file);
        }
    }

    expect($db->table('order_keys')->where('order_id', $id)->count())->toBe(1)
        ->and($db->table('orders')->where('order_id', $id)->value('status'))->toBe('delivered')
        ->and($db->table('outbox')->where('order_id', $id)->count())->toBe(1)
        ->and($db->table('inbound_events')->where('order_id', $id)->count())->toBe(3)
        ->and($db->table('event_receipts')->where('event_id', $id.'-delivered')->count())->toBe(2)
        ->and($db->table('event_receipts')->where('event_id', $id.'-delivered')->where('reason', 'duplicate_event')->count())->toBe(1);
});

it('rolls back the aggregate and outbox together', function () {
    $app = $this->app;
    $db = $app->make(Connection::class);
    $service = $app->make(ProcessInboundEvent::class);
    $id = 'it-'.Str::uuid();
    $handle = static fn (array $input): array => $service->handle(
        EventInput::parse(ExactJson::decode(json_encode($input, JSON_THROW_ON_ERROR)), 'integration'),
    );
    $handle(integrationEvent($id.'-created', $id, 'created'));
    $db->beginTransaction();
    try {
        $handle(integrationEvent($id.'-delivered', $id, 'delivered'));
        expect($db->table('outbox')->where('order_id', $id)->count())->toBe(1);
    } finally {
        $db->rollBack();
    }

    expect($db->table('orders')->where('order_id', $id)->value('status'))->toBe('created')
        ->and($db->table('outbox')->where('order_id', $id)->count())->toBe(0)
        ->and($db->table('inbound_events')->where('event_id', $id.'-delivered')->count())->toBe(0);
});
