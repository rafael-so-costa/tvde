<?php

namespace App\Services;

use App\Models\Tenant;

class SaasEntitlementService
{
    public function feature(
        Tenant $tenant,
        string $feature,
        bool $default = false
    ): bool {
        $override = $this->featureOverride(
            $tenant,
            $feature
        );

        if ($override !== null) {
            return $override;
        }

        $planValue = data_get(
            $tenant->saasPlan?->features,
            $feature
        );

        if ($planValue !== null) {
            return (bool) $planValue;
        }

        $settings = $tenant->settings ?? [];

        if ($tenant->saas_plan_id === null) {
            $legacyValue = data_get(
                $settings,
                "features.{$feature}"
            );

            if ($legacyValue !== null) {
                return (bool) $legacyValue;
            }
        }

        if (
            $feature ===
            'multi_company'
        ) {
            return ! array_key_exists(
                'onboarding',
                $settings
            );
        }

        return $default;
    }

    public function featureOverride(
        Tenant $tenant,
        string $feature
    ): ?bool {
        $value = data_get(
            $tenant->settings ?? [],
            "saas_overrides.features.{$feature}"
        );

        if ($value === null) {
            return null;
        }

        return (bool) $value;
    }

    public function limit(
        Tenant $tenant,
        string $resource
    ): ?int {
        $override = $this->limitOverride(
            $tenant,
            $resource
        );

        if ($override !== null) {
            return $override;
        }

        $planLimit = data_get(
            $tenant->saasPlan?->limits,
            $resource
        );

        if ($planLimit !== null) {
            return max(
                0,
                (int) $planLimit
            );
        }

        if ($tenant->saas_plan_id === null) {
            $legacyLimit = data_get(
                $tenant->settings ?? [],
                "limits.{$resource}"
            );

            if ($legacyLimit !== null) {
                return max(
                    0,
                    (int) $legacyLimit
                );
            }
        }

        return null;
    }

    public function limitOverride(
        Tenant $tenant,
        string $resource
    ): ?int {
        $value = data_get(
            $tenant->settings ?? [],
            "saas_overrides.limits.{$resource}"
        );

        if ($value === null) {
            return null;
        }

        return max(
            0,
            (int) $value
        );
    }

    public function usage(
        Tenant $tenant,
        string $resource,
        bool $currentRead = false
    ): int {
        $query = match ($resource) {
            'empresas' => $tenant->empresas(),

            'veiculos' => $tenant->veiculos(),

            'motoristas' => $tenant->motoristas(),

            'utilizadores' => $tenant->tenantUsers()
                ->where('status', 'ativo'),

            default => null,
        };

        if ($query === null) {
            return 0;
        }

        // Locking reads avoid a stale transaction snapshot.
        // Use only inside a protected mutation transaction.
        return $currentRead
            ? $query->toBase()
                ->sharedLock()
                ->get(['id'])
                ->count()
            : $query->count();
    }

    public function canCreate(
        Tenant $tenant,
        string $resource
    ): bool {
        $limit = $this->limit(
            $tenant,
            $resource
        );

        if ($limit === null) {
            return true;
        }

        return $this->usage(
            $tenant,
            $resource
        ) < $limit;
    }

    public function effectiveLimit(
        Tenant $tenant,
        string $resource
    ): ?int {
        $limit = $this->limit($tenant, $resource);

        if (
            $resource === 'empresas' &&
            ! $this->multiCompanyEnabled($tenant)
        ) {
            return min($limit ?? 1, 1);
        }

        return $limit;
    }

    public function quota(
        Tenant $tenant,
        string $resource
    ): array {
        if (! in_array($resource, [
            'empresas',
            'motoristas',
            'veiculos',
            'utilizadores',
        ], true)) {
            throw new \InvalidArgumentException(
                'Recurso de quota inválido.'
            );
        }

        $limit = $this->effectiveLimit($tenant, $resource);
        $used = $this->usage($tenant, $resource);

        return [
            'tenant_id' => (string) $tenant->id,
            'resource' => $resource,
            'used' => $used,
            'limit' => $limit,
            'remaining' => $limit === null
                ? null
                : max(0, $limit - $used),
            'can_create' => $limit === null
                || $used < $limit,
            'excess' => $limit === null
                ? 0
                : max(0, $used - $limit),
        ];
    }

    public function multiCompanyEnabled(
        Tenant $tenant
    ): bool {
        return $this->feature(
            $tenant,
            'multi_company'
        );
    }
}
