<?php

declare(strict_types=1);

use App\Infrastructure\Operations\Operator;
use App\Infrastructure\Persistence\StoreCatalog;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

beforeEach(function () {
    if (getenv('RUN_INTEGRATION') !== '1') {
        $this->markTestSkipped('Set RUN_INTEGRATION=1 on a dedicated Compose project');
    }

    config(['cache.prefix' => 'test:'.Str::uuid().':', 'app.key' => 'base64:'.base64_encode(random_bytes(32))]);
    $this->withSession(['_token' => 'operator-test-csrf']);
    $this->withHeader('X-CSRF-TOKEN', 'operator-test-csrf');
});

it('caches the catalog and invalidates it after committed writes from the panel and ingestion', function () {
    $this->actingAs(new Operator(['username' => 'cache-test']));
    $key = 'ops:stores:generation';
    $cache = Cache::store('redis');
    $this->getJson('/api/operations/stores')->assertOk();
    $original = $cache->get($key);
    expect($original)->toBeString();
    $ttl = Redis::connection('cache')->ttl(config('cache.prefix').'ops:stores:catalog:'.$original);
    expect($ttl)->toBeBetween(1, 60);

    $name = 'Painel '.Str::uuid();
    $this->postJson('/api/operations/stores', ['name' => $name])->assertCreated();
    $this->getJson('/api/operations/stores')->assertOk()->assertJsonFragment(['name' => $name]);
    $generation = $cache->get($key);
    expect($generation)->not->toBe($original);

    $store = 'Ingestão '.Str::uuid();
    $db = $this->app->make(Connection::class);
    $catalog = $this->app->make(StoreCatalog::class);
    $db->transaction(function () use ($catalog, $cache, $key, $generation, $store) {
        $catalog->resolve($store);
        expect($cache->get($key))->toBe($generation);
    });

    expect($cache->get($key))->not->toBe($generation);
    $this->getJson('/api/operations/stores')->assertOk()->assertJsonFragment(['name' => $store]);

    $current = $cache->get($key);
    $db->beginTransaction();
    $rolledBack = 'Rollback '.Str::uuid();
    $catalog->resolve($rolledBack);
    $db->rollBack();
    expect($cache->get($key))->toBe($current);
    $this->getJson('/api/operations/stores')->assertOk()->assertJsonMissing(['name' => $rolledBack]);
});

it('reuses the global order counts across filtered requests', function () {
    $this->actingAs(new Operator(['username' => 'cache-test']));
    $queries = 0;
    $this->app->make(Connection::class)->listen(static function (QueryExecuted $query) use (&$queries): void {
        if (str_contains($query->sql, 'COUNT(*) AS total')) {
            $queries++;
        }
    });

    $url = '/api/operations/orders';
    $counts = $this->getJson($url)->assertOk()->json('counts');
    $this->getJson($url.'?status=delivered')->assertOk()->assertJsonPath('counts', $counts);
    expect($queries)->toBe(1);
    $ttl = Redis::connection('cache')->ttl(config('cache.prefix').'ops:orders:counts');
    expect($ttl)->toBeBetween(1, 10);
});

it('uses shared Redis counters to limit operator login', function () {
    $username = 'cache-test-'.Str::uuid();
    $credentials = ['username' => $username, 'password' => 'wrong-password'];

    for ($attempt = 0; $attempt < 5; $attempt++) {
        $this->postJson('/api/operations/login', $credentials)->assertUnprocessable();
    }

    $key = 'operator-login:'.$username.'|127.0.0.1';
    expect((int) Cache::store('redis')->get($key))->toBe(5);
    expect(Redis::connection('cache')->ttl(config('cache.prefix').$key))->toBeBetween(1, 60);
    $this->postJson('/api/operations/login', $credentials)->assertStatus(429);
});

it('reads stores and order totals from MySQL and blocks new logins when Redis is unavailable', function () {
    config(['database.redis.cache.host' => '127.0.0.1', 'database.redis.cache.port' => 1]);
    $this->postJson('/api/operations/login', ['username' => 'cache-test', 'password' => 'wrong'])
        ->assertStatus(503);

    $this->actingAs(new Operator(['username' => 'cache-test']));
    $name = 'Fallback '.Str::uuid();
    $this->postJson('/api/operations/stores', ['name' => $name])->assertCreated();
    $this->getJson('/api/operations/stores')->assertOk()->assertJsonFragment(['name' => $name]);
    $this->getJson('/api/operations/orders')->assertOk()->assertJsonStructure(['items', 'counts']);
});
