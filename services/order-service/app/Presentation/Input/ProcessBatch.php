<?php

declare(strict_types=1);

namespace App\Presentation\Input;

use App\Application\Order\Ports\OrderStore;
use App\Application\Order\UseCases\ProcessInboundEvent;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use stdClass;
use Throwable;

final readonly class ProcessBatch
{
    public function __construct(private ProcessInboundEvent $process, private OrderStore $store) {}

    /** @param list<mixed> $events
     * @return array{results: list<array{event_id: ?string, status: string, reason: ?string}>, summary: array<string, int>}
     */
    public function run(array $events, string $correlationId): array
    {
        $results = [];
        $summary = [];
        foreach ($events as $input) {
            $id = $input instanceof stdClass && EventInput::validId($input->event_id ?? null) ? $input->event_id : null;
            $started = hrtime(true);
            try {
                $result = $this->process->handle(EventInput::parse($input, $correlationId));
            } catch (InvalidArgumentException $error) {
                $result = ['status' => 'rejected', 'reason' => $error->getMessage()];
                try {
                    $this->store->receipt($id, $result['status'], $result['reason'], $correlationId);
                } catch (Throwable) {
                    $result = ['status' => 'error', 'reason' => 'processing_unavailable'];
                }
            } catch (Throwable) {
                $result = ['status' => 'error', 'reason' => 'processing_unavailable'];
            }

            $context = ['event_id' => $id, 'correlation_id' => $correlationId,
                'duration_ms' => (hrtime(true) - $started) / 1_000_000] + $result;
            if ($input instanceof stdClass && EventInput::validId($input->order_id ?? null)) {
                $context['order_id'] = $input->order_id;
            }
            match ($result['reason']) {
                'event_id_conflict', 'terminal_conflict', 'created_conflict' => Log::warning('order.event_processed', $context),
                'processing_unavailable' => Log::error('order.event_processed', $context),
                default => Log::info('order.event_processed', $context),
            };

            $results[] = ['event_id' => $id] + $result;
            $summary[$result['status']] = ($summary[$result['status']] ?? 0) + 1;
        }

        return ['results' => $results, 'summary' => $summary];
    }
}
