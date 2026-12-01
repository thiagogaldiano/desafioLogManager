<?php

declare(strict_types=1);

namespace App\Infrastructure\Operations;

use Closure;
use Illuminate\Database\Connection;
use LogicException;
use stdClass;

final readonly class OrderActionRecords
{
    public function __construct(private Connection $db) {}

    /**
     * @param  Closure(): array{order_id: string, occurred_at: string, status: string, reason: ?string}  $apply
     * @return array{order_id: string, occurred_at: string, status: string, reason: ?string}|null
     */
    public function run(string $key, string $fingerprint, Closure $apply): ?array
    {
        return $this->db->transaction(function () use ($key, $fingerprint, $apply): ?array {
            $this->db->table('operator_order_actions')->upsert([
                'action_key' => $key, 'fingerprint' => $fingerprint,
            ], ['action_key'], ['action_key']);

            $row = $this->db->table('operator_order_actions')->where('action_key', $key)->lockForUpdate()->first();
            if (! $row instanceof stdClass) {
                throw new LogicException('Order action record missing');
            }
            if (! hash_equals($row->fingerprint, $fingerprint)) {
                return null;
            }
            if ($row->result !== null) {
                return json_decode($row->result, true, flags: JSON_THROW_ON_ERROR);
            }

            $result = $apply();
            $this->db->table('operator_order_actions')->where('action_key', $key)
                ->update(['result' => json_encode($result, JSON_THROW_ON_ERROR)]);

            return $result;
        }, 3);
    }
}
