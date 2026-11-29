<?php

namespace App\Http\Controllers;

use App\Http\Requests\PublicMarkExpedienteRequest;
use App\Services\ExpedienteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class ExpedientePublicController extends Controller
{
    private const MAX_FAILED_ATTEMPTS = 30;

    private const FAILURE_DECAY_SECONDS = 300;

    public function __construct(private ExpedienteService $service) {}

    public function marcar(PublicMarkExpedienteRequest $request): JsonResponse
    {
        $data = $request->validated();

        $failureKey = 'expediente-publico-falhas|'.$request->ip();

        if (RateLimiter::tooManyAttempts($failureKey, self::MAX_FAILED_ATTEMPTS)) {
            $seconds = RateLimiter::availableIn($failureKey);

            return response()->json([
                'message' => "Demasiadas tentativas. Tente novamente em {$seconds} segundos.",
            ], 429)->header('Retry-After', (string) $seconds);
        }

        try {
            $registo = $this->service->markPublic(
                $data['nif'],
                $data['tenant_id'] ?? null,
                $request->ip(),
                $request->userAgent()
            );
        } catch (ValidationException $exception) {
            RateLimiter::hit($failureKey, self::FAILURE_DECAY_SECONDS);

            throw $exception;
        }

        return response()->json([
            'message' => $registo->tipo === 'entrada'
                ? 'Início de expediente registado.'
                : 'Fim de expediente registado.',
            'data' => [
                'id' => $registo->id,
                'tipo' => $registo->tipo,
                'data_hora' => $registo->data_hora,
                'data_local' => $registo->data_local,
            ],
        ], 201);
    }
}
