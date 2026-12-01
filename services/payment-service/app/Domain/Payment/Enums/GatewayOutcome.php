<?php

declare(strict_types=1);

namespace App\Domain\Payment\Enums;

enum GatewayOutcome: string
{
    case Paid = 'paid';
    case Retryable = 'retryable';
    case Permanent = 'permanent';
    case Ambiguous = 'ambiguous';
}
