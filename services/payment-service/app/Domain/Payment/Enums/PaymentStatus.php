<?php

declare(strict_types=1);

namespace App\Domain\Payment\Enums;

enum PaymentStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case RetryScheduled = 'retry_scheduled';
    case Paid = 'paid';
    case Unknown = 'unknown';
    case FailedPermanent = 'failed_permanent';
}
