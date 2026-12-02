<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Infrastructure\Operations\OperationsCache;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use LogicException;
use stdClass;

final readonly class StoreCatalog
{
    public function __construct(private Connection $db, private OperationsCache $cache) {}

    /** @return Collection<int, stdClass> */
    public function list(): Collection
    {
        return $this->db->table('stores')->select('id', 'name', 'created_at')->orderBy('name')->get();
    }

    public function name(int $id): ?string
    {
        return $this->db->table('stores')->where('id', $id)->value('name');
    }

    public function register(string $name): ?int
    {
        try {
            $id = $this->db->table('stores')->insertGetId([
                'name' => $name,
                'created_at' => now()->utc()->format('Y-m-d H:i:s.u'),
            ]);
        } catch (QueryException $error) {
            if (($error->errorInfo[1] ?? null) !== 1062) {
                throw $error;
            }

            return null;
        }

        if ($this->db->transactionLevel() > 0) {
            $this->db->afterCommit($this->cache->invalidateStores(...));
        } else {
            $this->cache->invalidateStores();
        }

        return $id;
    }

    public function resolve(string $name): int
    {
        $query = $this->db->table('stores')->where('name', $name);
        $existing = $query->value('id');
        if ($existing !== null) {
            return (int) $existing;
        }

        return $this->register($name)
            ?? (int) ($query->lockForUpdate()->value('id') ?? throw new LogicException('Store missing after registration'));
    }
}
