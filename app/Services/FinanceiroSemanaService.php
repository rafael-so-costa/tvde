<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

final class FinanceiroSemanaService
{
    public function periodo(string $data): array
    {
        if (
            preg_match('/^\d{4}-\d{2}-\d{2}$/D', $data) !== 1
        ) {
            throw ValidationException::withMessages([
                'data' => 'Data invalida. Utilize AAAA-MM-DD.',
            ]);
        }

        try {
            $dia = CarbonImmutable::createFromFormat(
                '!Y-m-d',
                $data
            );
        } catch (\Throwable) {
            $dia = null;
        }

        if (
            !$dia ||
            $dia->format('Y-m-d') !== $data
        ) {
            throw ValidationException::withMessages([
                'data' => 'Data de referencia invalida.',
            ]);
        }

        $inicio = $dia->startOfWeek(CarbonInterface::MONDAY);
        $fim = $inicio->addDays(6);

        return [
            'ano_iso' => (int) $inicio->isoWeekYear(),
            'numero_semana' => (int) $inicio->isoWeek(),
            'data_inicio' => $inicio->toDateString(),
            'data_fim' => $fim->toDateString(),
        ];
    }
}