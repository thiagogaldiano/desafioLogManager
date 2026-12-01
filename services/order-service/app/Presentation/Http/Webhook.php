<?php

declare(strict_types=1);

namespace App\Presentation\Http;

use App\Presentation\Input\EventInput;
use App\Presentation\Input\ExactJson;
use App\Presentation\Input\ProcessBatch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use JsonException;

final readonly class Webhook
{
    public function __construct(private ProcessBatch $batch) {}

    public function __invoke(Request $request): JsonResponse
    {
        $body = $request->getContent();
        $secret = (string) config('delivery.webhook_secret');
        if ($secret === '' && ! app()->environment('local', 'testing')) {
            return response()->json(['reason' => 'signature_unconfigured'], 503);
        }
        if ($secret !== '' && ! hash_equals('sha256='.hash_hmac('sha256', $body, $secret), (string) $request->header('X-Marketplace-Signature'))) {
            return response()->json(['reason' => 'invalid_signature'], 401);
        }

        try {
            $input = ExactJson::decode($body);
        } catch (JsonException) {
            return response()->json(['reason' => 'invalid_json'], 400);
        }

        $correlationId = $request->header('X-Correlation-Id');
        if (! EventInput::validId($correlationId)) {
            $correlationId = (string) Str::uuid();
        }
        $results = $this->batch->run(is_array($input) ? $input : [$input], (string) $correlationId);

        $status = match (true) {
            isset($results['summary']['error']) => 503,
            is_array($input) => 200,
            isset($results['summary']['pending_dependency']) => 202,
            ($results['results'][0]['reason'] ?? null) === 'event_id_conflict' => 409,
            isset($results['summary']['rejected']) => 422,
            default => 200,
        };

        return response()->json($results, $status)->header('X-Correlation-Id', (string) $correlationId);
    }
}
