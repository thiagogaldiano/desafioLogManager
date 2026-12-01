<?php

declare(strict_types=1);

namespace App\Infrastructure\Gateways;

use App\Application\Payment\DTOs\PaymentRequest;
use App\Application\Payment\Ports\DriverPaymentGateway;
use App\Domain\Payment\Enums\GatewayOutcome;
use App\Domain\Payment\ValueObjects\GatewayResult;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

final readonly class HttpPaymentGateway implements DriverPaymentGateway
{
    public function __construct(private string $url, private bool $idempotent, private bool $lookups) {}

    public function supportsIdempotency(): bool
    {
        return $this->idempotent;
    }

    public function pay(PaymentRequest $request): GatewayResult
    {
        if ($this->url === '') {
            return new GatewayResult(GatewayOutcome::Permanent, 'gateway_unconfigured');
        }
        try {
            $response = $this->client($request)->post('/payments', [
                'order_id' => $request->orderId, 'amount_cents' => $request->amountCents, 'currency' => 'BRL',
            ]);
        } catch (ConnectionException|TransferException) {
            return new GatewayResult(GatewayOutcome::Ambiguous, 'connection_lost');
        }

        $paid = $this->confirmed($response, $request);
        if ($paid !== null) {
            return $paid;
        }
        $retryAfter = $this->retryAfter($response->header('Retry-After'));

        return match (true) {
            $response->status() === 503 && $response->json('code') === 'unavailable_before_payment' => new GatewayResult(GatewayOutcome::Retryable, 'unavailable_before_payment', retryAfter: $retryAfter),
            in_array($response->status(), [400, 422], true) && $response->json('code') === 'validation_failed' => new GatewayResult(GatewayOutcome::Permanent, 'validation_failed'),
            default => new GatewayResult(GatewayOutcome::Ambiguous, 'gateway_http_'.$response->status(), retryAfter: $retryAfter),
        };
    }

    public function lookup(PaymentRequest $request): GatewayResult
    {
        if (! $this->lookups || $this->url === '') {
            return new GatewayResult(GatewayOutcome::Ambiguous, 'lookup_unsupported');
        }
        try {
            $response = $this->client($request)->get('/payments/lookup');
        } catch (ConnectionException|TransferException) {
            return new GatewayResult(GatewayOutcome::Ambiguous, 'lookup_unavailable');
        }

        return $this->confirmed($response, $request) ?? new GatewayResult(
            GatewayOutcome::Ambiguous,
            $response->status() === 404 && $response->json('code') === 'not_found' ? 'not_found' : 'lookup_unconfirmed',
        );
    }

    private function confirmed(Response $response, PaymentRequest $request): ?GatewayResult
    {
        $reference = $response->json('reference');
        if ($response->successful() && $response->json('status') === 'paid'
            && $response->json('order_id') === $request->orderId
            && $response->json('amount_cents') === $request->amountCents
            && $response->json('currency') === 'BRL' && is_string($reference)
            && $reference !== '' && strlen($reference) <= 255) {
            return new GatewayResult(GatewayOutcome::Paid, reference: $reference);
        }

        return null;
    }

    private function client(PaymentRequest $request): PendingRequest
    {
        return Http::baseUrl($this->url)->acceptJson()->withHeaders(['Idempotency-Key' => $request->idempotencyKey])
            ->withoutRedirecting()->connectTimeout(3)->timeout(15);
    }

    private function retryAfter(?string $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (ctype_digit($value)) {
            // Prevent a malformed remote header from scheduling beyond the database date range.
            return strlen(ltrim($value, '0')) > 10 ? null : (int) $value;
        }
        $date = \DateTimeImmutable::createFromFormat(DATE_RFC7231, $value, new \DateTimeZone('UTC'));

        return $date === false ? null : max(0, $date->getTimestamp() - time());
    }
}
