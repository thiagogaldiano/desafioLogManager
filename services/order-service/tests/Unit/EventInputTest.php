<?php

declare(strict_types=1);

use App\Presentation\Input\EventInput;
use App\Presentation\Input\ExactJson;

it('hashes equivalent JSON independently of property order and numeric formatting', function () {
    $first = '{"type":"created","event_id":"a","order_id":"A","occurred_at":"2026-11-26T08:00:00Z","payload":{"store":"Loja \\"012\\"","value":150.00}}';
    $second = '{"payload":{"value":150,"store":"Loja \\"012\\""},"occurred_at":"2026-11-26T08:00:00.000000+00:00","order_id":"A","event_id":"a","type":"created"}';
    $parsed = EventInput::parse(ExactJson::decode($first), 'test');
    expect($parsed->valueCents)->toBe(15000)
        ->and($parsed->store)->toBe('Loja "012"')
        ->and($parsed->hash)->toBe(EventInput::parse(ExactJson::decode($second), 'another')->hash);
});

it('validates amount lexemes without floating point', function (string $amount) {
    $input = '{"event_id":"evt","order_id":"PED","type":"created","occurred_at":"2026-11-26T08:00:00Z","payload":{"store":"A","value":'.$amount.'}}';
    expect(fn () => EventInput::parse(ExactJson::decode($input), 'test'))->toThrow(InvalidArgumentException::class, 'invalid_value');
})->with(['-0.01', '0.001', '92233720368547758.03', '"150.00"', '1e3']);

it('accepts the upper supported amount exactly', function () {
    $input = '{"event_id":"evt","order_id":"PED","type":"created","occurred_at":"2026-11-26T08:00:00Z","payload":{"store":"A","value":92233720368547758.02}}';
    expect(EventInput::parse(ExactJson::decode($input), 'test')->valueCents)->toBe(PHP_INT_MAX - 5);
});

it('rejects invalid and non UTC timestamps', function (string $time) {
    $input = '{"event_id":"evt","order_id":"PED","type":"delivered","occurred_at":"'.$time.'","payload":{}}';
    expect(fn () => EventInput::parse(ExactJson::decode($input), 'test'))->toThrow(InvalidArgumentException::class, 'invalid_timestamp');
})->with(['2026-02-30T08:00:00Z', '2026-11-26T08:00:00-03:00', '2026-11-26T24:00:00Z']);
