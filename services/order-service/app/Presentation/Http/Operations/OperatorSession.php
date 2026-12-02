<?php

declare(strict_types=1);

namespace App\Presentation\Http\Operations;

use App\Infrastructure\Operations\Operator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use RedisException;

final class OperatorSession
{
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'user' => $user instanceof Operator ? ['username' => $user->username] : null,
            'csrfToken' => $request->session()->token(),
        ])->header('Cache-Control', 'no-store');
    }

    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'username' => ['required', 'string', 'max:80'],
            'password' => ['required', 'string'],
        ]);
        $key = 'operator-login:'.Str::lower($credentials['username']).'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return response()->json(['message' => 'Muitas tentativas. Aguarde um minuto.'], 429);
        }
        if (strlen($credentials['password']) > 72 || ! Auth::attempt($credentials)) {
            RateLimiter::hit($key, 60);

            return response()->json(['message' => 'Usuário ou senha inválidos.'], 422);
        }

        try {
            RateLimiter::clear($key);
        } catch (RedisException $exception) {
            Auth::logout();
            $request->session()->invalidate();

            throw $exception;
        }
        $request->session()->regenerate();

        return $this->show($request);
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return $this->show($request);
    }
}
