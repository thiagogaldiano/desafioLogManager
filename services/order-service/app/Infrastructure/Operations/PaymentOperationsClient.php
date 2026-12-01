<?php

declare(strict_types=1);

namespace App\Infrastructure\Operations;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Http;

final class PaymentOperationsClient
{
    /** @param array<string, mixed> $data */
    public function request(string $method, string $path, array $data = []): JsonResponse
    {
        $token = (string) config('delivery.operations_token');
        $url = (string) config('delivery.payment_operations_url');
        if (strlen($token) < 32 || $url === '') {
            return response()->json(['message' => 'Configure OPS_INTERNAL_TOKEN para acessar pagamentos.'], 503);
        }

        try {
            $client = Http::baseUrl($url)->withToken($token)->acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(20);
            $response = $method === 'POST' ? $client->post($path, $data) : $client->get($path, $data);
        } catch (ConnectionException) {
            return response()->json(['message' => 'O serviço de pagamentos está indisponível.'], 503);
        }

        $body = $response->json();
        if (! is_array($body) || $response->serverError() || in_array($response->status(), [401, 403], true)) {
            return response()->json(['message' => 'O serviço de pagamentos está indisponível.'], 503);
        }

        return response()->json($body, $response->status());
    }
}
