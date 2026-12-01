<?php

declare(strict_types=1);

namespace App\Application\Payment\DTOs;

final readonly class PaymentClaim
{
    public function __construct(
        public string $paymentId,
        public PaymentRequest $request,
        public string $token,
        public int $attempt,
        public int $limit,
        public bool $uncertain,
        public ?string $messageId = null,
        public ?string $correlationId = null,
    ) {}
}
