<?php

declare(strict_types=1);

namespace App\Presentation\Console;

use App\Application\Payment\UseCases\ExecutePayment;
use Illuminate\Console\Command;

final class RunPayments extends Command
{
    protected $signature = 'payments:retry-due {--limit=4 : Maximum claims or lease recoveries in this cycle}';

    protected $description = 'Recover expired leases and pay due obligations';

    public function handle(ExecutePayment $execute): int
    {
        $limit = max(1, min(100, (int) $this->option('limit')));
        for ($count = 0; $count < $limit && $execute->tick(); $count++) {
            // Process one bounded batch.
        }

        return self::SUCCESS;
    }
}
