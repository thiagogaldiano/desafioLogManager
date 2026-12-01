<?php

declare(strict_types=1);

namespace App\Domain\Payment\ValueObjects;

use App\Domain\Payment\Enums\GatewayOutcome;

final readonly class GatewayResult
{
    public function __construct(
        public GatewayOutcome $outcome,
        public ?string $code = null,
        public ?string $reference = null,
        public ?int $retryAfter = null,
    ) {}
}
