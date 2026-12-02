<?php

declare(strict_types=1);

namespace App\Presentation\Http;

use App\Application\Payment\UseCases\ReconcileObligation;
use App\Domain\Payment\Enums\PaymentStatus;
use App\Infrastructure\Operations\OperationsCache;
use Illuminate\Database\Connection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use stdClass;

final readonly class PaymentOperations
{
    public function __construct(private Connection $db, private OperationsCache $cache) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:128'],
            'status' => ['nullable', Rule::enum(PaymentStatus::class)],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);
        $query = $this->db->table('payments')->select(['order_id', 'status', 'amount_cents', 'attempts', 'updated_at']);
        if (isset($filters['q'])) {
            $query->whereRaw('LOCATE(?, order_id) > 0', [$filters['q']]);
        }
        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        $page = $query->orderByDesc('updated_at')->orderBy('order_id')->paginate(12);
        $page->through(static function (stdClass $row): stdClass {
            $row->amount_cents = (string) $row->amount_cents;

            return $row;
        });
        $summary = $this->cache->remember('ops:payments:summary', 10, function (): array {
            $stats = $this->db->table('payments')->selectRaw('status, COUNT(*) AS total, SUM(amount_cents) AS amount')
                ->groupBy('status')->get()->keyBy('status');

            return [
                'counts' => $stats->pluck('total', 'status')->all(),
                'paidCents' => (string) ($stats->get('paid')->amount ?? '0'),
            ];
        });

        return response()->json([
            'items' => $page->items(), 'page' => $page->currentPage(), 'lastPage' => $page->lastPage(), 'total' => $page->total(),
            ...$summary,
        ]);
    }

    public function show(string $orderId): JsonResponse
    {
        $payment = $this->db->table('payments')->where('order_id', $orderId)->first();
        if ($payment === null) {
            return response()->json(['message' => 'Pagamento não encontrado.'], 404);
        }
        $payment->amount_cents = (string) $payment->amount_cents;
        $attempts = $this->db->table('payment_attempts')->where('payment_id', $payment->id)->orderByDesc('attempt_number')->limit(50)->get();
        $reconciliations = $this->db->table('payment_reconciliations')->where('payment_id', $payment->id)->latest('id')->limit(25)->get();
        unset($payment->claim_token);

        return response()->json(compact('payment', 'attempts', 'reconciliations'));
    }

    public function reconcile(Request $request, string $orderId, ReconcileObligation $useCase): JsonResponse
    {
        $payload = $request->validate(['actor' => ['required', 'string', 'max:128'], 'retry' => ['required', 'boolean']]);
        $result = $useCase->handle($orderId, $payload['actor'], $request->boolean('retry'));
        $status = match ($result) {
            'payment_not_found' => 404,
            'retry_requires_named_actor_and_provider_idempotency' => 422,
            default => 200,
        };

        return response()->json(['result' => $result], $status);
    }
}
