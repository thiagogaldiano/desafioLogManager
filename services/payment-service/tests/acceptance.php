<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use Psr\Clock\ClockInterface;

require __DIR__.'/../vendor/autoload.php';
require __DIR__.'/Integration/application.php';

$app = integrationApplication();
$db = $app->make(Connection::class);
$phase = $argv[1] ?? '';

function verify(bool $condition, string $reason): void
{
    if (! $condition) {
        throw new RuntimeException($reason);
    }
}

if ($phase === 'run') {
    $clock = new class implements ClockInterface
    {
        public DateTimeImmutable $current;

        public function __construct()
        {
            $this->current = new DateTimeImmutable('+1 second', new DateTimeZone('UTC'));
        }

        public function now(): DateTimeImmutable
        {
            return $this->current;
        }
    };
    $app->instance(ClockInterface::class, $clock);
    $kernel = $app->make(Kernel::class);
    verify($kernel->call('payments:retry-due') === 0, 'initial payment cycle failed');
    verify($db->table('payments')->where('status', 'retry_scheduled')->count() === 2, 'two payments must remain pending after the initial failure');
    $clock->current = $clock->current->modify('+6 seconds');
    verify($kernel->call('payments:retry-due') === 0, 'retry payment cycle failed');
} elseif ($phase !== 'check') {
    throw new InvalidArgumentException('usage: php tests/acceptance.php run|check');
}

$payments = $db->table('payments')->orderBy('order_id')->get()->map(static fn (object $row): array => [
    $row->order_id, $row->status, (int) $row->amount_cents, (int) $row->attempts,
])->all();
verify($payments === [['PED-100', 'paid', 1500, 2], ['PED-300', 'paid', 2000, 2]], 'unexpected payment rows');
verify($db->table('payment_attempts')->count() === 4, 'unexpected number of recorded attempts');

$url = rtrim((string) config('delivery.gateway.url'), '/').'/stats';
$stats = json_decode(file_get_contents($url) ?: '', true, flags: JSON_THROW_ON_ERROR);
verify($stats === ['calls' => 4, 'effects' => 2, 'total_cents' => 3500], 'unexpected number or value of gateway effects');

echo json_encode(['payments' => $payments, 'gateway' => $stats], JSON_THROW_ON_ERROR).PHP_EOL;
