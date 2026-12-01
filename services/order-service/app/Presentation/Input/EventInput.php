<?php

declare(strict_types=1);

namespace App\Presentation\Input;

use App\Application\Order\DTOs\InboundEvent;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\ValueObjects\EventId;
use App\Domain\Order\ValueObjects\ExternalIdentifier;
use App\Domain\Order\ValueObjects\Money;
use App\Domain\Order\ValueObjects\OrderId;
use DateTimeImmutable;
use InvalidArgumentException;
use stdClass;

final class EventInput
{
    public static function validId(mixed $id): bool
    {
        return ExternalIdentifier::accepts($id);
    }

    public static function parse(mixed $input, string $correlationId): InboundEvent
    {
        if (! $input instanceof stdClass
            || ! is_string($input->event_id ?? null) || ! self::validId($input->event_id)
            || ! is_string($input->order_id ?? null) || ! self::validId($input->order_id)
            || ! is_string($input->type ?? null)
            || ! ($input->payload ?? null) instanceof stdClass) {
            throw new InvalidArgumentException('invalid_event');
        }

        $type = OrderStatus::tryFrom($input->type) ?? throw new InvalidArgumentException('invalid_type');
        $time = self::timestamp($input->occurred_at ?? null);
        $store = null;
        $cents = null;
        if ($type === OrderStatus::Created) {
            $store = $input->payload->store ?? null;
            if (! is_string($store) || trim($store) === '' || mb_strlen($store) > 255) {
                throw new InvalidArgumentException('invalid_store');
            }
            $value = $input->payload->value ?? null;
            if (! $value instanceof JsonNumber) {
                throw new InvalidArgumentException('invalid_value');
            }
            $cents = Money::fromDecimal($value->literal)->cents;
        }

        $canonical = clone $input;
        $canonical->occurred_at = $time;

        return new InboundEvent(
            new EventId($input->event_id), new OrderId($input->order_id), $type, $time, ExactJson::canonical($input->payload),
            hash('sha256', ExactJson::canonical($canonical)), $correlationId, $store, $cents,
        );
    }

    private static function timestamp(mixed $value): string
    {
        if (! is_string($value) || preg_match('/\A([1-9][0-9]{3}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2})(?:\.([0-9]{1,6}))?(?:Z|\+00:00)\z/', $value, $parts) !== 1) {
            throw new InvalidArgumentException('invalid_timestamp');
        }

        $normalized = $parts[1].'.'.str_pad($parts[2] ?? '', 6, '0').'Z';
        $format = 'Y-m-d\\TH:i:s.u\\Z';
        $date = DateTimeImmutable::createFromFormat('!'.$format, $normalized, new \DateTimeZone('UTC'));
        if ($date === false || $date->format($format) !== $normalized) {
            throw new InvalidArgumentException('invalid_timestamp');
        }

        return $normalized;
    }
}
