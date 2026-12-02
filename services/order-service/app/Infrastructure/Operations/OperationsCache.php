<?php

declare(strict_types=1);

namespace App\Infrastructure\Operations;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RedisException;

final class OperationsCache
{
    private const STORE_GENERATION = 'ops:stores:generation';

    private const GENERATION_TTL = 86400;

    /**
     * @template T of array
     *
     * @param  Closure(): T  $load
     * @return T
     */
    public function stores(Closure $load): array
    {
        $store = config('cache.operations');
        if ($store === null) {
            return $load();
        }

        $cache = Cache::store($store);
        try {
            $generation = $cache->get(self::STORE_GENERATION);
            if ($generation === null) {
                $cache->add(self::STORE_GENERATION, (string) Str::uuid(), self::GENERATION_TTL);
                $generation = $cache->get(self::STORE_GENERATION);
            }
        } catch (RedisException) {
            return $load();
        }

        return is_string($generation)
            ? $this->remember('ops:stores:catalog:'.$generation, 60, $load)
            : $load();
    }

    public function invalidateStores(): void
    {
        $store = config('cache.operations');
        if ($store !== null) {
            try {
                // Readers already loading the previous generation can only populate its old key.
                Cache::store($store)->put(self::STORE_GENERATION, (string) Str::uuid(), self::GENERATION_TTL);
            } catch (RedisException) {
                // Any cached catalog expires on its own.
            }
        }
    }

    /**
     * @template T of array
     *
     * @param  Closure(): T  $load
     * @return T
     */
    public function remember(string $key, int $seconds, Closure $load): array
    {
        $store = config('cache.operations');
        if ($store === null) {
            return $load();
        }

        $cache = Cache::store($store);
        try {
            $value = $cache->get($key);
        } catch (RedisException) {
            return $load();
        }
        if (is_array($value)) {
            return $value;
        }

        $value = $load();
        try {
            $cache->put($key, $value, $seconds);
        } catch (RedisException) {
            // The database result can still be served.
        }

        return $value;
    }
}
