<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $order_id
 * @property int $amount_cents
 * @property int $attempts
 * @property string $idempotency_key
 * @property string $status
 */
final class PaymentRecord extends Model
{
    protected $table = 'payments';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $casts = ['amount_cents' => 'integer', 'attempts' => 'integer'];
}
