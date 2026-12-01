<?php

namespace App\Services;

use App\Models\Tenant;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Exceptions\HttpResponseException;

class SaasQuotaGuard
{
    public function __construct(
        private SaasEntitlementService $entitlements
    ) {}

    public function withinTenant(string $tenantId, Closure $callback): mixed
    {
        return DB::transaction(function () use ($tenantId, $callback) {
            $tenant = Tenant::query()->lockForUpdate()->findOrFail($tenantId);

            return $callback($tenant);
        });
    }

    public function create(string $tenantId, string $resource, Closure $callback): mixed
    {
        return $this->withinTenant($tenantId, function (Tenant $tenant) use ($resource, $callback) {
            $this->assertAvailable($tenant, $resource);

            return $callback($tenant);
        });
    }

    // Invoke inside withinTenant, before increasing resource usage.
    public function assertAvailable(Tenant $tenant, string $resource, ?string $userId = null): void
    {
        if (! in_array($resource, ['empresas', 'veiculos', 'motoristas', 'utilizadores'], true)) {
            throw new \InvalidArgumentException('Recurso de quota inválido.');
        }

        // Refresh the plan while holding the tenant lock.
        // A shared plan lock serializes quota checks against
        // changes to the commercial plan definition.
        $tenant->setRelation(
            'saasPlan',
            $tenant->saas_plan_id === null
                ? null
                : $tenant->saasPlan()
                    ->sharedLock()
                    ->firstOrFail()
        );

        if ($resource === 'utilizadores' && $userId !== null &&
            $tenant->tenantUsers()
                ->where('user_id', $userId)
                ->where('status', 'ativo')
                ->sharedLock()
                ->first(['id']) !== null) {
            return;
        }

        $limit = $this->entitlements->effectiveLimit($tenant, $resource);
        $used = $this->entitlements->usage($tenant, $resource, true);
        $singleCompany = $resource === 'empresas' && ! $this->entitlements->multiCompanyEnabled($tenant);

        if ($limit !== null && $used >= $limit) {
            $message = $singleCompany && $limit === 1
                ? 'O plano atual permite apenas uma empresa.'
                : 'Atingiu o limite de '.$resource.' do seu plano.';

            throw new HttpResponseException(response()->json([
                'message' => $message,
                'code' => 'SAAS_PLAN_LIMIT_REACHED',
                'resource' => $resource,
                'limit' => $limit,
                'used' => $used,
            ], 403));
        }
    }
}
