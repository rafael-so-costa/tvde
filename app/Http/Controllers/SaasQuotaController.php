<?php

namespace App\Http\Controllers;

use App\Models\Tenant;
use App\Services\PermissionService;
use App\Services\SaasEntitlementService;
use App\Services\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SaasQuotaController extends Controller
{
    public function __construct(
        private TenantContext $tenantContext,
        private SaasEntitlementService $entitlements,
        private PermissionService $permissions
    ) {}

    public function show(
        Request $request,
        string $resource
    ): JsonResponse {
        abort_unless(in_array($resource, [
            'empresas',
            'motoristas',
            'veiculos',
            'utilizadores',
        ], true), 404);

        $tenantId = $this->tenantContext->requireId();
        $user = $request->user();

        abort_unless($user, 401);

        $request->validate([
            'tenant_id' => ['prohibited'],
        ]);

        if ($resource === 'utilizadores') {
            abort_unless(
                $user->isSuperAdmin() ||
                $user->hasRole('admin_empresa', $tenantId),
                403
            );
        } else {
            abort_unless(
                $this->permissions->allows(
                    $user,
                    $resource,
                    'configurar',
                    $tenantId
                ),
                403
            );
        }

        $tenant = Tenant::query()
            ->with('saasPlan')
            ->findOrFail($tenantId);

        return response()->json([
            'data' => $this->entitlements->quota(
                $tenant,
                $resource
            ),
        ])->header('Cache-Control', 'private, no-store');
    }
}