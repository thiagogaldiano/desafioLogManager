<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

require_once __DIR__.'/application.php';

it('uses the raw signed body and handles invalid entries individually', function () {
    if (getenv('RUN_INTEGRATION') !== '1') {
        $this->markTestSkipped('Set RUN_INTEGRATION=1 on a dedicated Compose project');
    }
    $app = $this->app;
    $app['config']->set('delivery.webhook_secret', 'test-secret');
    $kernel = $app->make(Kernel::class);
    $id = 'http-'.Str::uuid();
    $body = '[{"type":"invalid"},{"event_id":"'.$id.'","order_id":"'.$id.'","type":"created","occurred_at":"2026-11-26T09:00:00Z","payload":{"store":"Loja","value":150.00}}]';
    $request = static fn (string $signature) => Request::create(
        '/api/webhooks/marketplace', 'POST', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_MARKETPLACE_SIGNATURE' => $signature,
        ], content: $body,
    );

    expect($kernel->handle($request('invalid'))->getStatusCode())->toBe(401);
    $response = $kernel->handle($request('sha256='.hash_hmac('sha256', $body, 'test-secret')));
    expect($response->getStatusCode())->toBe(200);
    $output = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    expect($output['summary'])->toBe(['rejected' => 1, 'applied' => 1]);
});
