<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

beforeEach(function () {
    if (getenv('RUN_INTEGRATION') !== '1') {
        $this->markTestSkipped('Set RUN_INTEGRATION=1 on a dedicated Compose project');
    }

    $token = Str::random(48);
    config(['cache.prefix' => 'test:'.Str::uuid().':', 'delivery.operations_token' => $token]);
    $this->withToken($token);
});

it('reuses the global payment summary across filtered requests', function () {
    $queries = 0;
    $this->app->make(Connection::class)->listen(static function (QueryExecuted $query) use (&$queries): void {
        if (str_contains($query->sql, 'SUM(amount_cents)')) {
            $queries++;
        }
    });

    $url = '/internal/operations/payments';
    $summary = $this->getJson($url)->assertOk()->json();
    $this->getJson($url.'?status=paid')->assertOk()
        ->assertJsonPath('counts', $summary['counts'])->assertJsonPath('paidCents', $summary['paidCents']);
    expect($queries)->toBe(1);
    $ttl = Redis::connection('cache')->ttl(config('cache.prefix').'ops:payments:summary');
    expect($ttl)->toBeBetween(1, 10);
});

it('queries the payment summary when Redis is unavailable', function () {
    config(['database.redis.cache.host' => '127.0.0.1', 'database.redis.cache.port' => 1]);

    $this->getJson('/internal/operations/payments')->assertOk()->assertJsonStructure(['items', 'counts', 'paidCents']);
});
