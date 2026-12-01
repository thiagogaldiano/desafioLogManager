<?php

declare(strict_types=1);

namespace App\Presentation\Console;

use App\Presentation\Input\ExactJson;
use App\Presentation\Input\ProcessBatch;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use JsonException;

final class ImportOrders extends Command
{
    protected $signature = 'orders:process {file}';

    protected $description = 'Import a JSON array of marketplace events in arrival order';

    public function handle(ProcessBatch $batch): int
    {
        $contents = @file_get_contents((string) $this->argument('file'));
        if ($contents === false) {
            $this->error('unreadable_file');

            return 2;
        }
        try {
            $events = ExactJson::decode($contents);
        } catch (JsonException) {
            $this->error('invalid_json');

            return 2;
        }
        if (! is_array($events)) {
            $this->error('expected_json_array');

            return 2;
        }

        $result = $batch->run($events, (string) Str::uuid());
        foreach ($result['results'] as $row) {
            $this->line(json_encode($row, JSON_THROW_ON_ERROR));
        }
        $this->line(json_encode(['summary' => $result['summary']], JSON_THROW_ON_ERROR));

        return match (true) {
            isset($result['summary']['error']) => 1,
            isset($result['summary']['rejected']) => 2,
            default => 0,
        };
    }
}
