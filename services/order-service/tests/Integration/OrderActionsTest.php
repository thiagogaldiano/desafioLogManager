<?php

declare(strict_types=1);

use App\Infrastructure\Operations\Operator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

beforeEach(function () {
    if (getenv('RUN_INTEGRATION') !== '1') {
        $this->markTestSkipped('Set RUN_INTEGRATION=1 on a dedicated Compose project');
    }
    $this->withSession(['_token' => 'operator-test-csrf']);
    $this->withHeader('X-CSRF-TOKEN', 'operator-test-csrf');
});

it('assigns a UUID and UTC timestamps and preserves the original result on retries', function () {
    $operator = Operator::query()->create(['username' => 'test-'.Str::uuid(), 'password' => 'unused-test-hash']);
    $this->actingAs($operator);
    $this->travelTo(CarbonImmutable::parse('2026-11-26T09:00:00.120000Z'));
    $createKey = ['Idempotency-Key' => (string) Str::uuid()];
    $payload = ['store' => 'Loja API', 'value' => '120.00'];
    $created = $this->postJson('/api/operations/orders', $payload, $createKey)
        ->assertCreated()->assertJsonPath('status', 'applied')
        ->assertJsonPath('occurred_at', '2026-11-26T09:00:00.120000Z')->json();
    expect(Str::isUuid($created['order_id']))->toBeTrue();

    $this->travelTo(CarbonImmutable::parse('2026-11-26T09:20:03.456000Z'));
    $this->postJson('/api/operations/orders', $payload, $createKey)->assertCreated()->assertExactJson($created);
    $this->postJson('/api/operations/orders', ['store' => 'Outra loja', 'value' => '120.00'], $createKey)->assertConflict();

    $statusUrl = '/api/operations/orders/'.$created['order_id'].'/status';
    $statusKey = ['Idempotency-Key' => (string) Str::uuid()];
    $updated = $this->postJson($statusUrl, ['status' => 'shipped'], $statusKey)
        ->assertOk()->assertJsonPath('status', 'applied')
        ->assertJsonPath('occurred_at', '2026-11-26T09:20:03.456000Z')->json();

    $this->travelTo(CarbonImmutable::parse('2026-11-26T09:25:00Z'));
    $this->postJson($statusUrl, ['status' => 'shipped'], $statusKey)->assertOk()->assertExactJson($updated);
    $this->getJson('/api/operations/orders/'.$created['order_id'])->assertOk()
        ->assertJsonPath('order.created_occurred_at', '2026-11-26 09:00:00.120000')
        ->assertJsonPath('order.last_occurred_at', '2026-11-26 09:20:03.456000')
        ->assertJsonPath('order.status', 'shipped')->assertJsonCount(2, 'history');
});

it('rejects a client-supplied order identity or timestamp on automatic creation', function () {
    $operator = Operator::query()->create(['username' => 'test-'.Str::uuid(), 'password' => 'unused-test-hash']);
    $this->actingAs($operator);
    $this->postJson('/api/operations/orders', [
        'store' => 'Loja API', 'value' => '120.00', 'order_id' => 'external-id', 'occurred_at' => '2026-11-26T09:00:00Z',
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertUnprocessable()
        ->assertJsonValidationErrors(['order_id', 'occurred_at']);
});
