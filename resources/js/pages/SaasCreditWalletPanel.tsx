import { useState } from "react";
import { useQuery } from "@tanstack/react-query";
import api from "../lib/api";

type Wallet = {
    tenant_id: string;
    enabled: boolean;
    currency: "EUR";
    total_granted_cents: string | null;
    items: {
        id: string;
        kind: "grant";
        amount_cents: string;
        charge_number: string;
        created_at: string;
    }[];
    page: number;
    last_page: number;
    total: number;
};

function money(cents: string) {
    if (!/^\d+$/.test(cents)) {
        return "—";
    }

    const digits = cents.padStart(3, "0");

    const whole = digits
        .slice(0, -2)
        .replace(/\B(?=(\d{3})+(?!\d))/g, "\u00a0");

    return `${whole},${digits.slice(-2)} €`;
}

export default function SaasCreditWalletPanel({
    tenantId,
    scope = "tenant",
}: {
    tenantId: string;
    scope?: "tenant" | "backoffice";
}) {
    const [page, setPage] = useState(1);

    const query = useQuery({
        queryKey: [
            "saas-credit-wallet",
            scope,
            tenantId,
            page,
        ],

        queryFn: async ({ signal }) => {
            const response = await api.get(
                scope === "backoffice"
                    ? `/api/backoffice/faturacao/pagamentos-tardios/creditos/${encodeURIComponent(tenantId)}`
                    : "/api/saas/renovacao/historico/creditos",
                {
                    signal,

                    params: scope === "tenant"
                        ? {
                            page,
                            expected_tenant: tenantId,
                        }
                        : { page },
                }
            );

            const data = response.data.data as Wallet;

            if (
                data.tenant_id !== tenantId ||
                data.currency !== "EUR"
            ) {
                throw new Error("Carteira incompatível.");
            }

            return data;
        },

        enabled: Boolean(tenantId),
        retry: false,
        refetchOnWindowFocus: true,
    });

    const wallet = query.data;

    return (
        <section
            className="space-y-4 rounded-2xl border border-slate-200 bg-white p-5"
            aria-label="Carteira comercial"
        >
            <div className="flex flex-wrap items-center justify-between gap-3">
                <h2 className="text-lg font-bold text-slate-950">
                    Carteira comercial FrotaPro
                </h2>

                <button
                    type="button"
                    disabled={query.isFetching}
                    onClick={() => void query.refetch()}
                    className="rounded-lg border px-3 py-2 text-sm font-semibold disabled:opacity-50"
                >
                    Atualizar
                </button>
            </div>

            {query.isLoading ? (
                <p>A consultar créditos...</p>
            ) : query.isError || !wallet ? (
                <p role="alert" className="text-sm text-red-700">
                    Não foi possível consultar a carteira.
                </p>
            ) : !wallet.enabled ? (
                <p className="text-sm text-slate-600">
                    Carteira comercial temporariamente indisponível.
                </p>
            ) : (
                <>
                    <div className="rounded-xl bg-slate-50 p-4">
                        <p className="text-sm text-slate-600">
                            Total de créditos atribuídos
                        </p>

                        <p className="mt-1 text-2xl font-bold text-slate-950">
                            {wallet.total_granted_cents === null
                                ? "—"
                                : money(wallet.total_granted_cents)}
                        </p>

                        <p className="mt-2 text-sm text-slate-600">
                            A utilização dos créditos em subscrições
                            ainda não está disponível.
                        </p>
                    </div>

                    <h3 className="font-semibold">
                        Movimentos de crédito
                    </h3>

                    {wallet.items.length === 0 ? (
                        <p className="text-sm text-slate-500">
                            Sem movimentos nesta página.
                        </p>
                    ) : (
                        <div className="divide-y divide-slate-200">
                            {wallet.items.map(item => (
                                <div
                                    key={item.id}
                                    className="flex flex-wrap items-center justify-between gap-2 py-3"
                                >
                                    <div className="min-w-0">
                                        <p className="font-medium">
                                            Crédito por regularização
                                        </p>

                                        <p className="break-all text-xs text-slate-500">
                                            {item.charge_number}
                                        </p>

                                        <p className="text-xs text-slate-500">
                                            {new Date(
                                                item.created_at
                                            ).toLocaleString("pt-PT", {
                                                timeZone: "Europe/Lisbon",
                                            })}
                                        </p>
                                    </div>

                                    <span className="font-semibold text-emerald-700">
                                        + {money(item.amount_cents)}
                                    </span>
                                </div>
                            ))}
                        </div>
                    )}

                    {(wallet.last_page > 1 || page > 1) && (
                        <div className="flex items-center justify-between gap-2 text-sm">
                            <button
                                type="button"
                                disabled={
                                    page <= 1 || query.isFetching
                                }
                                onClick={() => setPage(p => p - 1)}
                                className="rounded border px-3 py-2 disabled:opacity-40"
                            >
                                Anterior
                            </button>

                            <span>
                                {page} / {wallet.last_page}
                            </span>

                            <button
                                type="button"
                                disabled={
                                    page >= wallet.last_page ||
                                    query.isFetching
                                }
                                onClick={() => setPage(p => p + 1)}
                                className="rounded border px-3 py-2 disabled:opacity-40"
                            >
                                Seguinte
                            </button>
                        </div>
                    )}
                </>
            )}
        </section>
    );
}