<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $status
 * @property string $created_occurred_at
 * @property int $value_cents
 * @property string $store
 */
final class OrderRecord extends Model
{
    protected $table = 'orders';

    protected $primaryKey = 'order_id';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $casts = ['value_cents' => 'integer'];
}
