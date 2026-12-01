<?php

declare(strict_types=1);

use App\Application\Payment\DTOs\OrderDelivered;
use App\Application\Payment\Ports\DriverPaymentGateway;
use App\Application\Payment\UseCases\ExecutePayment;
use App\Domain\Payment\Enums\GatewayOutcome;
use App\Domain\Payment\Enums\PaymentStatus;
use App\Domain\Payment\Policies\RetryPolicy;
use App\Domain\Payment\ValueObjects\GatewayResult;
use App\Infrastructure\Gateways\HttpPaymentGateway;
use App\Infrastructure\Messaging\PaymentConsumer;
use App\Infrastructure\Messaging\RabbitConnection;
use App\Infrastructure\Persistence\SqlPaymentStore;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use PhpAmqpLib\Message\AMQPMessage;
use Psr\Clock\ClockInterface;
use Symfony\Component\Process\Process;

require_once __DIR__.'/application.php';

beforeEach(function () {
    if (getenv('RUN_INTEGRATION') !== '1') {
        $this->markTestSkipped('Set RUN_INTEGRATION=1 on a dedicated Compose project');
    }
});

function deliveryBody(string $messageId, string $orderId, int $amount = 1500): string
{
    return json_encode([
        'message_id' => $messageId, 'order_id' => $orderId, 'amount_cents' => $amount,
        'currency' => 'BRL', 'occurred_at' => '2026-11-26T11:00:00Z', 'correlation_id' => 'integration',
        'type' => 'OrderDelivered.v1',
    ], JSON_THROW_ON_ERROR);
}

it('deduplicates message redelivery after commit, preserves conflicts and sends poison to the DLQ', function () {
    $app = $this->app;
    $store = $app->make(SqlPaymentStore::class);
    $db = $app->make(Connection::class);
    $id = 'it-'.Str::uuid();
    $message = deliveryBody($id.'-msg', $id);
    $connection = RabbitConnection::open();
    $channel = $connection->channel();
    RabbitConnection::declareTopology($channel);
    $channel->confirm_select();
    $conflict = deliveryBody($id.'-conflict', $id, 100);
    foreach ([$message, $message, $conflict, $conflict, 'invalid-json'] as $body) {
        $channel->basic_publish(new AMQPMessage($body, ['delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT]),
            RabbitConnection::EXCHANGE, RabbitConnection::ROUTE, true);
    }
    $channel->wait_for_pending_acks(8);
    $first = $channel->basic_get(RabbitConnection::QUEUE);
    expect($first?->getBody())->toBe($message);
    $store->receive(OrderDelivered::fromJson($first->getBody()), new DateTimeImmutable('now', new DateTimeZone('UTC')));
    $connection->close(); // Leave the committed message unacknowledged.

    $app->make(PaymentConsumer::class)->run(true);
    expect($db->table('payments')->where('order_id', $id)->count())->toBe(1)
        ->and((int) $db->table('payments')->where('order_id', $id)->value('amount_cents'))->toBe(1500)
        ->and($db->table('inbox')->where('message_id', $id.'-msg')->count())->toBe(1)
        ->and($db->table('inbox')->where('message_id', $id.'-conflict')->value('result'))->toBe('amount_conflict');

    $connection = RabbitConnection::open();
    try {
        $channel = $connection->channel();
        $payloads = [];
        for ($attempt = 0; $attempt < 20 && count($payloads) < 3; $attempt++) {
            while (($dead = $channel->basic_get(RabbitConnection::QUEUE.'.dead', true)) !== null) {
                $payloads[] = $dead->getBody();
            }
            if (count($payloads) < 3) {
                usleep(50_000);
            }
        }
        expect($payloads)->toBe([$conflict, $conflict, 'invalid-json']);
    } finally {
        $connection->close();
        $db->table('payments')->where('order_id', $id)->delete();
    }
});

it('survives a crash after the gateway effect and rejects the expired worker result', function () {
    $app = $this->app;
    $store = $app->make(SqlPaymentStore::class);
    $gateway = $app->make(DriverPaymentGateway::class);
    $db = $app->make(Connection::class);
    $start = new DateTimeImmutable('2026-11-26T00:00:00Z');
    $id = 'crash-'.Str::uuid();
    $policy = new RetryPolicy(static fn (int $min, int $max): int => 1);
    expect($store->receive(OrderDelivered::fromJson(deliveryBody($id.'-msg', $id)), $start))->toBe('created');

    $claim = $store->claimDue($start);
    expect($claim?->request->orderId)->toBe($id);
    $result = $gateway->pay($claim->request);
    // The default simulator rejects the first request before charging.
    if ($result->outcome === GatewayOutcome::Retryable) {
        $store->finish($claim, $result, $policy->resolve($result, 1, true), $start);
        $start = $start->modify('+5 seconds');
        $claim = $store->claimDue($start);
        $result = $gateway->pay($claim->request);
    }
    if (getenv('EXPECT_LOST_RESPONSE') === '1') {
        expect($result->outcome)->toBe(GatewayOutcome::Ambiguous);
    } else {
        expect($result->outcome)->toBe(GatewayOutcome::Paid);
    }
    expect($gateway->lookup($claim->request)->outcome)->toBe(GatewayOutcome::Paid);

    $expired = $start->modify('+61 seconds');
    expect($store->recoverExpired($expired, $policy, true))->toBeTrue()
        ->and($store->finish($claim, new GatewayResult(GatewayOutcome::Paid), $policy->resolve(new GatewayResult(GatewayOutcome::Paid), 1, true), $expired))->toBeFalse();

    $now = $expired->modify('+5 seconds');
    $replacement = $store->claimDue($now);
    expect($replacement?->request)->toEqual($claim->request);
    $replayed = $gateway->pay($replacement->request);
    expect($replayed->outcome)->toBe(GatewayOutcome::Paid)
        ->and($store->finish($replacement, $replayed, $policy->resolve($replayed, $replacement->attempt, true), $now))->toBeTrue()
        ->and($store->find($id)?->status)->toBe(PaymentStatus::Paid);
    expect($db->table('payment_attempts')->where('payment_id', $claim->paymentId)->where('error_code', 'lease_expired')->count())->toBe(1);
});

it('preserves the obligation and attempt history after exhausting confirmed failures', function () {
    $app = $this->app;
    $store = $app->make(SqlPaymentStore::class);
    $db = $app->make(Connection::class);
    $now = new DateTimeImmutable('2026-11-26T00:00:00Z');
    $id = 'exhaust-'.Str::uuid();
    $store->receive(OrderDelivered::fromJson(deliveryBody($id.'-msg', $id)), $now);
    $policy = new RetryPolicy(static fn (int $min, int $max): int => 1);
    $result = new GatewayResult(GatewayOutcome::Retryable, 'unavailable_before_payment');
    for ($number = 1; $number <= 8; $number++) {
        $claim = $store->claimDue($now);
        expect($claim?->attempt)->toBe($number);
        $store->finish($claim, $result, $policy->resolve($result, $number, true), $now);
        $now = $now->modify('+1 second');
    }
    $payment = $store->find($id);
    expect($payment?->status)->toBe(PaymentStatus::FailedPermanent)
        ->and($payment?->amountCents)->toBe(1500)
        ->and($store->claimDue($now))->toBeNull()
        ->and($db->table('payment_attempts')->where('payment_id', $payment->id)->count())->toBe(8);
});

it('enforces one obligation across concurrent transactions with different message IDs', function () {
    $app = $this->app;
    $db = $app->make(Connection::class);
    $id = 'race-'.Str::uuid();
    $script = <<<'PHP'
        require 'vendor/autoload.php';
        require 'tests/Integration/application.php';
        $event = App\Application\Payment\DTOs\OrderDelivered::fromJson($argv[1]);
        echo integrationApplication()->make(App\Infrastructure\Persistence\SqlPaymentStore::class)
            ->receive($event, new DateTimeImmutable('now', new DateTimeZone('UTC')));
        PHP;
    $workers = [];
    foreach (['one', 'two'] as $suffix) {
        $worker = new Process(
            [PHP_BINARY, '-r', $script, deliveryBody($id.'-'.$suffix, $id)], dirname(__DIR__, 2), timeout: 15,
        );
        $worker->start();
        $workers[] = $worker;
    }
    $outcomes = [];
    foreach ($workers as $worker) {
        expect($worker->wait())->toBe(0, $worker->getErrorOutput());
        $outcomes[] = $worker->getOutput();
    }
    sort($outcomes);

    expect($outcomes)->toBe(['created', 'duplicate_obligation'])
        ->and($db->table('payments')->where('order_id', $id)->count())->toBe(1)
        ->and($db->table('inbox')->whereIn('message_id', [$id.'-one', $id.'-two'])->count())->toBe(2);
    $db->table('payments')->where('order_id', $id)->delete();
});

it('reconciles a lost response without calling a non-idempotent gateway again', function () {
    if (getenv('EXPECT_LOST_RESPONSE') !== '1') {
        $this->markTestSkipped('The simulator must run in lose_first mode');
    }
    $app = $this->app;
    $db = $app->make(Connection::class);
    $store = $app->make(SqlPaymentStore::class);
    $id = 'unknown-'.Str::uuid();
    $gatewayUrl = (string) $app['config']->get('delivery.gateway.url');
    $app->instance(DriverPaymentGateway::class, new HttpPaymentGateway($gatewayUrl, false, true));
    $clock = new class implements ClockInterface
    {
        public function now(): DateTimeImmutable
        {
            return new DateTimeImmutable('2025-01-01T00:00:00Z');
        }
    };
    $app->instance(ClockInterface::class, $clock);
    $now = $clock->now();
    $store->receive(OrderDelivered::fromJson(deliveryBody($id.'-msg', $id)), $now);

    $before = json_decode(file_get_contents($gatewayUrl.'/stats'), true, flags: JSON_THROW_ON_ERROR);
    $execute = $app->make(ExecutePayment::class);
    expect($execute->tick())->toBeTrue()
        ->and($store->find($id)?->status)->toBe(PaymentStatus::Unknown)
        ->and($execute->tick())->toBeFalse();

    $kernel = $app->make(Kernel::class);
    expect($kernel->call('payments:reconcile', ['orderId' => $id, '--actor' => 'integration']))->toBe(0)
        ->and($store->find($id)?->status)->toBe(PaymentStatus::Paid);
    $payment = $store->find($id);
    expect($db->table('payment_reconciliations')->where('payment_id', $payment->id)->value('result'))->toBe('paid');

    $after = json_decode(file_get_contents($gatewayUrl.'/stats'), true, flags: JSON_THROW_ON_ERROR);
    expect($after['calls'] - $before['calls'])->toBe(1)
        ->and($after['effects'] - $before['effects'])->toBe(1);
});
