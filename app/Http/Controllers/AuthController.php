<?php

namespace App\Http\Controllers;

use App\Http\Requests\LoginRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    private const MAX_LOGIN_ATTEMPTS = 5;

    private const LOGIN_DECAY_SECONDS = 300;

    private const MAX_LOGIN_FAILURES_PER_IP = 100;

    private const IP_DECAY_SECONDS = 600;

    public function login(LoginRequest $request): JsonResponse
    {
        $credentials = [
            'email' => $request->string('email')->toString(),
            'password' => $request->string('password')->toString(),
            'ativo' => true,
        ];

        $throttleKey = $this->throttleKey($request);
        $ipKey = 'login-falhas-ip|'.$request->ip();

        if (
            RateLimiter::tooManyAttempts($throttleKey, self::MAX_LOGIN_ATTEMPTS)
            || RateLimiter::tooManyAttempts($ipKey, self::MAX_LOGIN_FAILURES_PER_IP)
        ) {
            $seconds = max(
                RateLimiter::availableIn($throttleKey),
                RateLimiter::availableIn($ipKey)
            );

            return response()->json([
                'message' => "Demasiadas tentativas de acesso. Tente novamente em {$seconds} segundos.",
            ], 429)->header('Retry-After', (string) $seconds);
        }

        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            RateLimiter::hit($throttleKey, self::LOGIN_DECAY_SECONDS);
            RateLimiter::hit($ipKey, self::IP_DECAY_SECONDS);

            return response()->json([
                'message' => 'E-mail ou senha inválidos.',
            ], 422);
        }

        RateLimiter::clear($throttleKey);

        $request->session()->regenerate();

        $user = $request->user();

        $user->forceFill([
            'last_login_at' => now(),
        ])->save();

        return response()->json([
            'message' => 'Autenticação realizada com sucesso.',
            'user' => $this->userData($request),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json([
            'user' => $this->userData($request),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json([
            'message' => 'Sessão encerrada com sucesso.',
        ]);
    }

    private function throttleKey(Request $request): string
    {
        return Str::transliterate(
            Str::lower($request->string('email')->toString()).'|'.$request->ip()
        );
    }

    private function userData(Request $request): array
    {
        $user = $request->user();

        $user->load([
            'profile',
            'tenants',
            'roles',
        ]);

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'ativo' => $user->ativo,
            'last_login_at' => $user->last_login_at,
            'profile' => $user->profile,
            'tenants' => $user->tenants,
            'roles' => $user->roles,
            'super_admin' => $user->isSuperAdmin(),
        ];
    }
}
