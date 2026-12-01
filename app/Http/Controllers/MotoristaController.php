<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreMotoristaRequest;
use App\Http\Requests\UpdateMotoristaRequest;
use App\Http\Requests\UpdateMotoristaStatusRequest;
use App\Models\Motorista;
use App\Models\Tenant;
use App\Services\SaasQuotaGuard;
use App\Services\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class MotoristaController extends Controller
{
    public function __construct(
        private TenantContext $tenantContext
    ) {}

    public function index(): JsonResponse
    {
        $motoristas = Motorista::query()
            ->where('tenant_id', $this->tenantId())
            ->latest()
            ->get();

        return response()->json([
            'data' => $motoristas,
        ]);
    }

    public function store(
        StoreMotoristaRequest $request,
        SaasQuotaGuard $quota
    ): JsonResponse {
        return $quota->create(
            $this->tenantId(),
            'motoristas',
            function (Tenant $tenant) use ($request): JsonResponse {
                $motorista = new Motorista(
                    $request->validated()
                );

                $motorista->tenant_id = $tenant->id;
                $motorista->sincronizarCadastro();
                $motorista->save();

                return response()->json([
                    'message' => 'Motorista criado com sucesso.',
                    'data' => $motorista,
                ], 201);
            }
        );
    }

    public function show(string $id): JsonResponse
    {
        return response()->json([
            'data' => $this->findMotorista($id),
        ]);
    }

    public function update(
        UpdateMotoristaRequest $request,
        string $id
    ): JsonResponse {
        $motorista = $this->findMotorista($id);

        $motorista->fill($request->validated());
        $motorista->sincronizarCadastro();
        $motorista->save();

        return response()->json([
            'message' => 'Motorista atualizado com sucesso.',
            'data' => $motorista,
        ]);
    }

    public function status(
        UpdateMotoristaStatusRequest $request,
        string $id
    ): JsonResponse {
        $motorista = $this->findMotorista($id);

        if (
            $request->boolean('ativo') &&
            ! $motorista->cadastroCompleto()
        ) {
            return response()->json([
                'message' => 'O motorista possui cadastro incompleto e não pode ser ativado.',
            ], 422);
        }

        $motorista->ativo = $request->boolean('ativo');
        $motorista->save();

        return response()->json([
            'message' => $motorista->ativo
                ? 'Motorista ativado com sucesso.'
                : 'Motorista inativado com sucesso.',
            'data' => $motorista,
        ]);
    }

    public function destroy(string $id): Response
    {
        $motorista = $this->findMotorista($id);

        $fotoPath = $motorista->getRawOriginal(
            'foto_perfil_url'
        );

        $motorista->delete();

        if (
            filled($fotoPath) &&
            ! Str::startsWith(
                $fotoPath,
                [
                    'http://',
                    'https://',
                ]
            )
        ) {
            Storage::disk('local')
                ->delete($fotoPath);
        }

        return response()->noContent();
    }

    private function findMotorista(string $id): Motorista
    {
        return Motorista::query()
            ->where('tenant_id', $this->tenantId())
            ->findOrFail($id);
    }

    private function tenantId(): string
    {
        if (! $this->tenantContext->hasTenant()) {
            abort(
                403,
                'Selecione uma organização para aceder a este recurso.'
            );
        }

        return $this->tenantContext->requireId();
    }
}
