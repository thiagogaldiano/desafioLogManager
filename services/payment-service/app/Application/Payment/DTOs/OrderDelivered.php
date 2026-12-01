<?php

declare(strict_types=1);

namespace App\Application\Payment\DTOs;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final readonly class OrderDelivered
{
    public function __construct(
        public string $messageId,
        public string $orderId,
        public int $amountCents,
        public string $correlationId,
        public string $hash,
    ) {}

    public static function fromJson(string $body): self
    {
        $payload = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($payload) || count($payload) !== 7
            || ($payload['type'] ?? null) !== 'OrderDelivered.v1'
            || ($payload['currency'] ?? null) !== 'BRL'
            || ! is_int($payload['amount_cents'] ?? null) || $payload['amount_cents'] < 0
            || $payload['amount_cents'] > intdiv(PHP_INT_MAX, 10)) {
            throw new InvalidArgumentException('invalid_delivery');
        }

        foreach (['message_id', 'order_id', 'correlation_id'] as $field) {
            if (! is_string($payload[$field] ?? null) || preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/', $payload[$field]) !== 1) {
                throw new InvalidArgumentException('invalid_delivery_id');
            }
        }

        $time = $payload['occurred_at'] ?? null;
        if (! is_string($time) || preg_match('/\A([1-9][0-9]{3}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2})(?:\.([0-9]{1,6}))?Z\z/', $time, $parts) !== 1) {
            throw new InvalidArgumentException('invalid_delivery_timestamp');
        }
        $canonical = $parts[1].'.'.str_pad($parts[2] ?? '', 6, '0').'Z';
        $format = 'Y-m-d\\TH:i:s.u\\Z';
        $parsed = DateTimeImmutable::createFromFormat('!'.$format, $canonical, new DateTimeZone('UTC'));
        if ($parsed === false || $parsed->format($format) !== $canonical) {
            throw new InvalidArgumentException('invalid_delivery_timestamp');
        }

        $payload['occurred_at'] = $canonical;
        ksort($payload, SORT_STRING);

        return new self(
            $payload['message_id'], $payload['order_id'], $payload['amount_cents'], $payload['correlation_id'],
            hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR)),
        );
    }
}
