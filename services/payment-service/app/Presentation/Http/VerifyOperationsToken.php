<?php

declare(strict_types=1);

namespace App\Presentation\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class VerifyOperationsToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) config('delivery.operations_token');
        if (strlen($token) < 32 || ! hash_equals($token, (string) $request->bearerToken())) {
            return response()->json(['message' => 'Acesso negado.'], 403);
        }

        return $next($request);
    }
}
