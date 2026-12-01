<?php

declare(strict_types=1);

namespace App\Presentation\Console;

use App\Infrastructure\Messaging\PaymentConsumer;
use Illuminate\Console\Command;

final class ConsumePayments extends Command
{
    protected $signature = 'payments:work {--once : Consume up to 100 available messages and exit}';

    protected $description = 'Persist delivery messages and acknowledge them after commit';

    public function handle(PaymentConsumer $consumer): int
    {
        $consumer->run((bool) $this->option('once'));

        return self::SUCCESS;
    }
}
