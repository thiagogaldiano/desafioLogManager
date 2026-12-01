<?php

declare(strict_types=1);

namespace App\Presentation\Console;

use App\Infrastructure\Messaging\OutboxRelay;
use Illuminate\Console\Command;

final class RelayOutbox extends Command
{
    protected $signature = 'outbox:relay {--once : Publish up to 100 eligible messages and exit}';

    protected $description = 'Publish eligible outbox messages with publisher confirms';

    private bool $stopping = false;

    public function handle(OutboxRelay $relay): int
    {
        if ($this->option('once')) {
            for ($count = 0; $count < 100 && $relay->tick(); $count++) {
                // Drain one bounded batch.
            }

            return self::SUCCESS;
        }

        $this->trap([SIGINT, SIGTERM], function (): void {
            $this->stopping = true;
        });
        while (! $this->stopping) {
            if (! $relay->tick()) {
                usleep(250_000);
            }
        }

        return self::SUCCESS;
    }
}
