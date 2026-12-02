<?php

declare(strict_types=1);

namespace App\Infrastructure\Operations;

use Closure;
use Illuminate\Support\Facades\Cache;
use RedisException;

final class OperationsCache
{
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
