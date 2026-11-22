import {
    Navigate,
    Outlet,
    useLocation,
} from "react-router-dom";

import {
    AlertCircle,
    LoaderCircle,
} from "lucide-react";

import {
    useQuery,
} from "@tanstack/react-query";

import api from "../lib/api";
import MissingTenantPage from "./MissingTenantPage";

import {
    useTenant,
} from "../contexts/TenantContext";

interface OnboardingStatus {
    required: boolean;
    completed_at: string | null;
}

export default function TenantOnboardingGate() {
    const location =
        useLocation();

    const {
        tenant,
        loading: tenantLoading,
    } = useTenant();

    const query =
        useQuery({
            queryKey: [
                "saas-onboarding",
                tenant?.id,
            ],

            enabled:
                Boolean(
                    tenant?.id
                ),

            queryFn: async () => {
                const response =
                    await api.get(
                        "/api/onboarding"
                    );

                return response.data
                    .data as OnboardingStatus;
            },
        });

    const paymentQuery = useQuery({
        queryKey: ["saas-renovacao", tenant?.id],
        enabled: Boolean(tenant?.id),
        queryFn: async () => {
            const response = await api.get("/api/saas/renovacao");

            return response.data.data as {
                mode: string;
                needs_payment: boolean;
            };
        },
        staleTime: 5000,
        refetchOnWindowFocus: true,
    });

    if (tenantLoading) {
        return (
            <div className="min-h-screen flex items-center justify-center bg-slate-50">
                <LoaderCircle className="w-8 h-8 animate-spin text-indigo-600" />
            </div>
        );
    }

    if (!tenant) {
        return <MissingTenantPage />;
    }

    if (query.isLoading || paymentQuery.isLoading) {
        return (
            <div className="min-h-screen flex items-center justify-center bg-slate-50">
                <LoaderCircle className="w-8 h-8 animate-spin text-indigo-600" />
            </div>
        );
    }

    if (query.isError || paymentQuery.isError) {
        return (
            <div className="min-h-screen flex items-center justify-center bg-slate-50 px-6">
                <div className="w-full max-w-md rounded-2xl border border-slate-200 bg-white p-8 text-center">
                    <AlertCircle className="w-10 h-10 mx-auto text-red-500" />

                    <h1 className="mt-4 text-lg font-bold text-slate-950">
                        Não foi possível validar a configuração
                    </h1>

                    <p className="mt-2 text-sm text-slate-500">
                        Não foi possível consultar o estado inicial da organização.
                    </p>

                    <button
                        type="button"
                        onClick={() =>
                            query.refetch()
                        }
                        className="mt-6 h-10 px-4 rounded-xl bg-indigo-600 text-sm font-semibold text-white"
                    >
                        Tentar novamente
                    </button>
                </div>
            </div>
        );
    }

    const required = query.data?.required ?? false;

    const payment = paymentQuery.data;

    const paymentPath =
        payment?.mode === "initial"
            ? "/checkout"
            : "/renovacao";

    if (
        payment?.needs_payment &&
        location.pathname !== paymentPath
    ) {
        return (
            <Navigate to={paymentPath} replace />
        );
    }

    if (
        (
            location.pathname === "/checkout" ||
            location.pathname === "/renovacao"
        ) &&
        !payment?.needs_payment
    ) {
        return (
            <Navigate
                to={required ? "/onboarding" : "/painel"}
                replace
            />
        );
    }

    if (
        location.pathname === "/checkout" ||
        location.pathname === "/renovacao"
    ) {
        return <Outlet />;
    }

    if (
        required &&
        location.pathname !==
            "/onboarding"
    ) {
        return (
            <Navigate
                to="/onboarding"
                replace
            />
        );
    }



    return <Outlet />;
}
