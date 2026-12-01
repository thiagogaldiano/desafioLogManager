<?php

declare(strict_types=1);

namespace App\Presentation\Http\Operations;

use App\Infrastructure\Operations\Operator;
use App\Infrastructure\Operations\PaymentOperationsClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final readonly class PaymentOperations
{
    public function __construct(private PaymentOperationsClient $payments) {}

    public function index(Request $request): JsonResponse
    {
        return $this->payments->request('GET', '/internal/operations/payments', $request->only('q', 'status', 'page'));
    }

    public function show(string $orderId): JsonResponse
    {
        return $this->payments->request('GET', '/internal/operations/payments/'.rawurlencode($orderId));
    }

    public function reconcile(Request $request, string $orderId): JsonResponse
    {
        $request->validate(['retry' => ['required', 'boolean']]);
        $operator = $request->user();
        abort_unless($operator instanceof Operator, 401);

        return $this->payments->request('POST', '/internal/operations/payments/'.rawurlencode($orderId).'/reconcile', [
            'actor' => $operator->username, 'retry' => $request->boolean('retry'),
        ]);
    }
}
