<?php

namespace App\Http\Controllers;

use App\Services\Billing\SaasCreditGrantService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class BackofficeSaasCreditController extends Controller
{
    public function store(
        Request $request,
        string $id,
        SaasCreditGrantService $credits
    ): JsonResponse {
        abort_unless(
            $request->user()?->isSuperAdmin(),
            403
        );

        abort_unless(
            config('billing.credits.enabled', false) === true,
            503
        );

        $input = $request->validate([
            'notes' => [
                'required',
                'string',
                'min:20',
                'max:2000',
            ],
        ]);

        if (array_diff(
            array_keys($request->all()),
            ['notes']
        )) {
            throw ValidationException::withMessages([
                'request' =>
                    'Parâmetros não permitidos.',
            ]);
        }

        $grant = $credits->grant(
            $id,
            $request->user(),
            $input['notes']
        );

        return response()->json([
            'message' =>
                'Crédito interno registado. Nenhum período foi atribuído.',

            'data' => $grant,
        ], 201)->header(
            'Cache-Control',
            'private, no-store'
        );
    }
}