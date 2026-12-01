import { useQuery, useQueryClient } from '@tanstack/react-query';
import axios from 'axios';
import api from './api';
import { useAuth } from '../contexts/AuthContext';
import { useTenant } from '../contexts/TenantContext';

export type QuotaResource =
    | 'empresas'
    | 'motoristas'
    | 'veiculos'
    | 'utilizadores';

export interface SaasQuota {
    tenant_id: string;
    resource: QuotaResource;
    used: number;
    limit: number | null;
    remaining: number | null;
    can_create: boolean;
    excess: number;
}

function isCount(value: unknown): value is number {
    return typeof value === 'number'
        && Number.isSafeInteger(value)
        && value >= 0;
}

export function parseSaasQuota(
    value: unknown,
    tenantId: string,
    resource: QuotaResource,
): SaasQuota {
    if (!value || typeof value !== 'object') {
        throw new Error('Informação de quota inválida.');
    }

    const q = value as Record<string, unknown>;

    if (
        q.tenant_id !== tenantId ||
        q.resource !== resource ||
        !isCount(q.used) ||
        !(q.limit === null || isCount(q.limit)) ||
        !(q.remaining === null || isCount(q.remaining)) ||
        !isCount(q.excess) ||
        typeof q.can_create !== 'boolean'
    ) {
        throw new Error('Informação de quota inválida.');
    }

    const remaining = q.limit === null
        ? null
        : Math.max(0, q.limit - q.used);

    const excess = q.limit === null
        ? 0
        : Math.max(0, q.used - q.limit);

    const available = q.limit === null
        || q.used < q.limit;

    if (
        q.remaining !== remaining ||
        q.excess !== excess ||
        q.can_create !== available
    ) {
        throw new Error('Informação de quota inconsistente.');
    }

    return {
        tenant_id: tenantId,
        resource,
        used: q.used,
        limit: q.limit,
        remaining: q.remaining,
        can_create: q.can_create,
        excess: q.excess,
    };
}

export function isSaasQuotaError(
    error: unknown,
    resource?: QuotaResource,
): boolean {
    if (!axios.isAxiosError(error)) {
        return false;
    }

    const data = error.response?.data;

    return error.response?.status === 403
        && data?.code === 'SAAS_PLAN_LIMIT_REACHED'
        && (resource === undefined || data?.resource === resource);
}

export function useSaasQuota(
    resource: QuotaResource,
    enabled = true,
) {
    const { user, loading: authLoading } = useAuth();
    const { tenant, loading: tenantLoading } = useTenant();
    const queryClient = useQueryClient();

    const userId = user?.id;
    const tenantId = tenant?.id;

    const queryKey = [
        'saas-quota',
        userId,
        tenantId,
        resource,
    ] as const;

    const active = Boolean(
        enabled &&
        userId &&
        tenantId &&
        !authLoading &&
        !tenantLoading
    );

    const query = useQuery({
        queryKey,
        enabled: active,
        queryFn: async ({ signal }) => {
            if (!tenantId || !userId) {
                throw new Error('Organização indisponível.');
            }

            const response = await api.get(
                `/api/saas/quotas/${resource}`,
                { signal },
            );

            return parseSaasQuota(
                response.data?.data,
                tenantId,
                resource,
            );
        },
        staleTime: 0,
        gcTime: 0,
        refetchOnMount: 'always',
        refetchOnWindowFocus: true,
        refetchOnReconnect: true,
        retry: (count, error) => {
            if (axios.isAxiosError(error)) {
                const status = error.response?.status;

                if (status && status >= 400 && status < 500) {
                    return false;
                }
            }

            return count < 1;
        },
    });

    const quota = active && !query.isError
        ? query.data
        : undefined;

    async function refreshQuota(): Promise<void> {
        if (!active) {
            return;
        }

        await queryClient.invalidateQueries({
            queryKey,
            exact: true,
        });
    }

    return {
        ...query,
        quota,
        quotaAvailable: quota !== undefined,
        canCreate: quota?.can_create === true,
        refreshQuota,
    };
}