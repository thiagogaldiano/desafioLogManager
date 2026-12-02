<?php

declare(strict_types=1);

namespace App\Presentation\Http\Operations;

use App\Domain\Order\Enums\OrderStatus;
use App\Infrastructure\Operations\OperationsCache;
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
    public function __construct(private Connection $db, private OperationsCache $cache) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:128'],
            'status' => ['nullable', Rule::enum(OrderStatus::class)],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);
        $query = $this->db->table('orders')->join('stores', 'stores.id', '=', 'orders.store_id')
            ->select(['orders.order_id', 'orders.store_id', 'stores.name as store', 'orders.value_cents', 'orders.status', 'orders.updated_at']);
        if (isset($filters['q'])) {
            $query->where(static fn ($builder) => $builder->whereRaw('LOCATE(?, order_id) > 0', [$filters['q']])
                ->orWhereRaw('LOCATE(?, stores.name) > 0', [$filters['q']]));
        }
        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        $page = $query->orderByDesc('orders.updated_at')->orderBy('order_id')->paginate(12);
        $page->through(static function (stdClass $row): stdClass {
            $row->value_cents = (string) $row->value_cents;
            $row->store_id = (string) $row->store_id;

            return $row;
        });

        return response()->json([
            'items' => $page->items(), 'page' => $page->currentPage(), 'lastPage' => $page->lastPage(), 'total' => $page->total(),
            'counts' => $this->cache->remember('ops:orders:counts', 10, fn (): array => $this->db->table('orders')
                ->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status')->all()),
        ]);
    }

    public function show(string $orderId): JsonResponse
    {
        $order = $this->db->table('orders')->join('stores', 'stores.id', '=', 'orders.store_id')
            ->select('orders.*', 'stores.name as store')->where('orders.order_id', $orderId)->first();
        if ($order === null) {
            return response()->json(['message' => 'Pedido não encontrado.'], 404);
        }
        $order->value_cents = (string) $order->value_cents;
        $order->store_id = (string) $order->store_id;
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
