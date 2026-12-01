<?php

declare(strict_types=1);

namespace App\Presentation\Http\Operations;

use App\Application\Order\Ports\OrderStore;
use App\Application\Order\UseCases\ProcessInboundEvent;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\ValueObjects\Money;
use App\Domain\Order\ValueObjects\OrderId;
use App\Infrastructure\Operations\OrderActionRecords;
use App\Infrastructure\Persistence\StoreCatalog;
use App\Presentation\Input\EventInput;
use App\Presentation\Input\JsonNumber;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use stdClass;

final readonly class OrderActions
{
    public function __construct(
        private OrderActionRecords $records,
        private OrderStore $orders,
        private StoreCatalog $stores,
        private ProcessInboundEvent $process,
    ) {}

    public function create(Request $request): JsonResponse
    {
        $data = $request->validate([
            'store_id' => ['required', 'integer', 'min:1'],
            'value' => ['required', 'string', 'max:21'],
            'order_id' => ['prohibited'],
            'occurred_at' => ['prohibited'],
        ]);

        try {
            $cents = Money::fromDecimal($data['value'])->cents;
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['value' => 'Informe um valor em reais válido com até duas casas decimais.']);
        }

        $storeId = (int) $data['store_id'];
        $store = $this->stores->name($storeId);
        if ($store === null) {
            throw ValidationException::withMessages(['store_id' => 'Selecione uma loja cadastrada.']);
        }

        return $this->run($request, ['create', $storeId, $cents], fn (): array => $this->apply(
            (string) Str::uuid(),
            OrderStatus::Created,
            (object) ['store' => $store, 'value' => new JsonNumber($data['value'])],
        ), 201);
    }

    public function changeStatus(Request $request, string $orderId): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::enum(OrderStatus::class)->except(OrderStatus::Created)],
            'store_id' => ['prohibited'],
            'store' => ['prohibited'],
            'occurred_at' => ['prohibited'],
        ]);
        $target = OrderStatus::from($data['status']);

        return $this->run($request, ['change_status', $orderId, $target->value], function () use ($orderId, $target): array {
            $id = new OrderId($orderId);
            $this->orders->lockOrder($id);
            abort_if($this->orders->order($id) === null, 404, 'Pedido não encontrado.');

            return $this->apply($orderId, $target, new stdClass);
        });
    }

    /**
     * @param  list<string|int>  $intent
     * @param  Closure(): array{order_id: string, occurred_at: string, status: string, reason: ?string}  $apply
     */
    private function run(Request $request, array $intent, Closure $apply, int $success = 200): JsonResponse
    {
        $header = Validator::make(['key' => $request->header('Idempotency-Key')], ['key' => ['required', 'uuid']], [
            'key.required' => 'Informe a chave de idempotência.',
            'key.uuid' => 'A chave de idempotência deve ser um UUID.',
        ])->validate();
        $key = hash('sha256', $request->user()?->getAuthIdentifier().':'.strtolower($header['key']));
        $fingerprint = hash('sha256', json_encode($intent, JSON_THROW_ON_ERROR));
        $result = $this->records->run($key, $fingerprint, $apply);
        if ($result === null) {
            return response()->json(['message' => 'Esta chave já foi usada em outra solicitação.'], 409);
        }

        return response()->json($result, $result['status'] === 'applied' ? $success : 200);
    }

    /** @return array{order_id: string, occurred_at: string, status: string, reason: ?string} */
    private function apply(string $orderId, OrderStatus $status, stdClass $payload): array
    {
        $time = now()->utc()->format('Y-m-d\\TH:i:s.u\\Z');
        $event = EventInput::parse((object) [
            'event_id' => 'ops-'.Str::uuid(),
            'order_id' => $orderId,
            'type' => $status->value,
            'occurred_at' => $time,
            'payload' => $payload,
        ], (string) Str::uuid());

        return ['order_id' => $orderId, 'occurred_at' => $time] + $this->process->handle($event);
    }
}
