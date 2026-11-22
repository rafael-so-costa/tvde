import {
    createContext,
    ReactNode,
    useContext,
    useEffect,
    useState,
} from 'react';
import {
    useQueryClient,
} from '@tanstack/react-query';
import axios from 'axios';
import api from '../lib/api';
import type {
    Tenant,
} from '../types/auth';
import {
    useAuth,
} from './AuthContext';

interface TenantContextValue {
    tenants: Tenant[];
    tenant: Tenant | null;
    loading: boolean;
    error: string | null;
    selectTenant: (
        tenantId: string
    ) => Promise<void>;
    clearTenant: () => Promise<void>;
    refreshTenant: () => Promise<void>;
}

const TenantContext =
    createContext<TenantContextValue | null>(
        null
    );

export function TenantProvider({
    children,
}: {
    children: ReactNode;
}) {
    const {
        user,
    } = useAuth();

    const queryClient =
        useQueryClient();

    const [tenants, setTenants] =
        useState<Tenant[]>([]);

    const [tenant, setTenant] =
        useState<Tenant | null>(null);

    const [loading, setLoading] =
        useState(true);

    const [error, setError] = useState<string | null>(null);

    async function refreshTenant(): Promise<void> {
        if (!user) {
            setTenants([]);
            setTenant(null);
            setError(null);
            setLoading(false);
            return;
        }

        setLoading(true);
        setError(null);

        try {
            const response = await api.get(
                "/api/tenant-options"
            );

            const options: Tenant[] =
                response.data.data ?? [];

            setTenants(options);

            try {
                const context = await api.get(
                    "/api/tenant-context"
                );

                const tenantId: string | null =
                    context.data.tenant_id ?? null;

                setTenant(
                    options.find(
                        item => item.id === tenantId
                    ) ?? null
                );
            } catch (exception) {
                setTenant(null);

                if (
                    !axios.isAxiosError(exception) ||
                    exception.response?.status !== 403
                ) {
                    setError(
                        "Não foi possível validar a organização selecionada."
                    );
                }
            }
        } catch {
            setTenants([]);
            setTenant(null);
            setError(
                "Não foi possível consultar as organizações associadas."
            );
        } finally {
            setLoading(false);
        }
    }

    async function selectTenant(
        tenantId: string
    ): Promise<void> {
        await api.get(
            '/sanctum/csrf-cookie'
        );

        const response =
            await api.post(
                '/api/tenant-context',
                {
                    tenant_id:
                        tenantId,
                }
            );

        setTenant(
            response.data.data
        );

        queryClient.clear();
    }

    async function clearTenant(): Promise<void> {
        await api.get(
            '/sanctum/csrf-cookie'
        );

        await api.delete(
            '/api/tenant-context'
        );

        setTenant(null);

        queryClient.clear();
    }

    useEffect(() => {
        refreshTenant();
    }, [user?.id]);

    return (
        <TenantContext.Provider
            value={{
                tenants,
                tenant,
                loading,
                error,
                selectTenant,
                clearTenant,
                refreshTenant,
            }}
        >
            {children}
        </TenantContext.Provider>
    );
}

export function useTenant(): TenantContextValue {
    const context =
        useContext(TenantContext);

    if (!context) {
        throw new Error(
            'useTenant deve ser usado dentro de TenantProvider.'
        );
    }

    return context;
}
