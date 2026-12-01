<?php

declare(strict_types=1);

namespace App\Presentation\Http\Operations;

use App\Domain\Order\Enums\OrderStatus;
use App\Presentation\Input\ExactJson;
use App\Presentation\Input\ProcessBatch;
use Illuminate\Database\Connection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use JsonException;
use stdClass;

final readonly class OrderOperations
{
    public function __construct(private Connection $db) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:128'],
            'status' => ['nullable', Rule::enum(OrderStatus::class)],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);
        $query = $this->db->table('orders')->select(['order_id', 'store', 'value_cents', 'status', 'updated_at']);
        if (isset($filters['q'])) {
            $query->where(static fn ($builder) => $builder->whereRaw('LOCATE(?, order_id) > 0', [$filters['q']])
                ->orWhereRaw('LOCATE(?, store) > 0', [$filters['q']]));
        }
        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        $page = $query->orderByDesc('updated_at')->orderBy('order_id')->paginate(12);
        $page->through(static function (stdClass $row): stdClass {
            $row->value_cents = (string) $row->value_cents;

            return $row;
        });

        return response()->json([
            'items' => $page->items(), 'page' => $page->currentPage(), 'lastPage' => $page->lastPage(), 'total' => $page->total(),
            'counts' => $this->db->table('orders')->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status'),
        ]);
    }

    public function show(string $orderId): JsonResponse
    {
        $order = $this->db->table('orders')->where('order_id', $orderId)->first();
        if ($order === null) {
            return response()->json(['message' => 'Pedido não encontrado.'], 404);
        }
        $order->value_cents = (string) $order->value_cents;
        $events = $this->db->table('inbound_events')->where('order_id', $orderId);
        $history = (clone $events)->select('event_id', 'type', 'status', 'reason', 'occurred_at')
            ->latest('received_at')->orderByDesc('event_id')->limit(50)->get();
        $ignored = $this->db->table('event_receipts')->whereIn('event_id', $events->select('event_id'))
            ->whereIn('reason', ['duplicate_event', 'event_id_conflict'])
            ->select('event_id', 'result', 'reason', 'received_at')->latest('id')->limit(25)->get();

        return response()->json(['order' => $order, 'history' => $history, 'receipts' => $ignored]);
    }

    public function submit(Request $request, ProcessBatch $batch): JsonResponse
    {
        try {
            $input = ExactJson::decode($request->getContent());
        } catch (JsonException) {
            return response()->json(['message' => 'JSON inválido.'], 400);
        }
        if (! $input instanceof stdClass) {
            return response()->json(['message' => 'Envie um evento por vez.'], 422);
        }
        $result = $batch->run([$input], (string) Str::uuid());

        return response()->json($result, isset($result['summary']['error']) ? 503 : 200);
    }
}
