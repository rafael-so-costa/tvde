import SaasCreditWalletPanel from "./SaasCreditWalletPanel";
import { useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { useAuth } from "../contexts/AuthContext";
import { useTenant } from "../contexts/TenantContext";
import api from "../lib/api";
import { downloadAuthenticatedFile } from "../lib/authenticatedFile";
import SaasAdvancePaymentPanel from "./SaasAdvancePaymentPanel";

type Payment = {
    id: string;
    method: string;
    status: string;
    amount: string;
    currency: string;
    entity: string | null;
    reference: string | null;
    expires_at: string | null;
    paid_at: string | null;
    mock: boolean;
    sandbox?: boolean;
};

type Charge = {
    id: string;
    number: string;
    description: string | null;
    status: string;
    subtotal: string;
    discount: string;
    total: string;
    currency: string;
    period_start: string | null;
    period_end: string | null;
    due_at: string | null;
    paid_at: string | null;
    created_at: string | null;
    free_coupon: boolean;
    advance_payment: boolean;
    payment_situation: string;
    payment_situation_label: string;
    receipt_available: boolean;
    settlement?: null | {
        kind: "monetary" | "free_coupon" | "full_credit" | "partial_credit";
        credit_cents: number;
        external_cents: number;
    };
    payments: Payment[];
};

type History = {
    tenant_id: string;

    subscription: null | {
        status: string;
        mode: string;
        plan_name: string | null;
        billing_cycle: string;
        price_amount: string | null;
        currency: string;
        current_period_starts_at: string | null;
        current_period_ends_at: string | null;
        trial_ends_at: string | null;
        cancels_at: string | null;
    };

    totals: {
        currency: string;
        settled: string;
        discount: string;
        pending: string;
        credit_used?: string;
        external_paid?: string;
        unverified_count?: number;
    }[];

    history: {
        items: Charge[];
        page: number;
        last_page: number;
        total: number;
    };
};

const panel =
    "rounded-2xl border border-slate-200 bg-white p-5";

const button =
    "rounded-xl border border-slate-200 bg-white px-4 py-2 text-sm font-semibold disabled:opacity-50";

const labels: Record<string, string> = {
    pending: "Pendente",
    paid: "Liquidado",
    canceled: "Cancelado",
    expired: "Expirado",
    refunded: "Reembolsado",
    failed: "Falhou",
    active: "Ativa",
    trialing: "Experimental",
    pending_payment: "A aguardar pagamento",
    past_due: "Em atraso",
    suspended: "Suspensa",
};

const label = (status: string) =>
    labels[status] ?? status;

function money(amount: string | null, currency: string) {
    if (amount === null) {
        return "Por configurar";
    }

    return new Intl.NumberFormat("pt-PT", {
        style: "currency",
        currency,
    }).format(Number(amount));
}

function date(value: string | null) {
    return value
        ? new Intl.DateTimeFormat("pt-PT", {
            dateStyle: "medium",
            timeZone: "Europe/Lisbon",
        }).format(new Date(value))
        : "—";
}

export default function SaasSubscriptionPage() {
    const { user } = useAuth();
    const { tenant, loading } = useTenant();

    const authorized =
        !!tenant &&
        !!user &&
        (
            user.super_admin ||
            user.roles?.some(
                role =>
                    role.codigo === "admin_empresa" &&
                    role.pivot?.tenant_id === tenant.id
            )
        );

    if (loading) {
        return <p>A carregar organização...</p>;
    }

    if (!tenant || !user || !authorized) {
        return (
            <div className={panel}>
                Acesso reservado à administração da empresa.
            </div>
        );
    }

    return (
        <SubscriptionHistory
            key={`${user.id}:${tenant.id}`}
            tenantId={tenant.id}
        />
    );
}

function SubscriptionHistory({
    tenantId,
}: {
    tenantId: string;
}) {
    const [page, setPage] = useState(1);
    const [status, setStatus] = useState("");

    const [downloading, setDownloading] = useState(false);
    const [downloadError, setDownloadError] = useState("");

    async function downloadDocument(chargeId?: string) {
        if (downloading) {
            return;
        }

        setDownloading(true);
        setDownloadError("");

        const params = new URLSearchParams({
            expected_tenant: tenantId,
        });

        if (!chargeId && status) {
            params.set("status", status);
        }

        const path = chargeId
            ? `/api/saas/renovacao/historico/${encodeURIComponent(chargeId)}/comprovativo`
            : "/api/saas/renovacao/historico/extrato";

        try {
            await downloadAuthenticatedFile(
                `${path}?${params.toString()}`,
                chargeId
                    ? "frotapro-comprovativo.pdf"
                    : "frotapro-extrato.csv"
            );
        } catch (error) {
            setDownloadError(
                error instanceof Error
                    ? error.message
                    : "Não foi possível descarregar o documento."
            );
        } finally {
            setDownloading(false);
        }
    }

    const query = useQuery({
        queryKey: [
            "saas-subscription-history",
            tenantId,
            status,
            page,
        ],

        queryFn: async ({ signal }) => {
            const response = await api.get(
                "/api/saas/renovacao/historico",
                {
                    params: {
                        page,
                        ...(status ? { status } : {}),
                    },
                    signal,
                }
            );

            const data = response.data.data as History;

            if (data.tenant_id !== tenantId) {
                throw new Error("Organização alterada.");
            }

            return data;
        },

        retry: false,
    });

    if (query.isLoading) {
        return <p>A carregar a subscrição...</p>;
    }

    if (query.isError || !query.data) {
        return (
            <div className={panel}>
                <p>Não foi possível consultar a subscrição.</p>

                <button
                    className={button}
                    onClick={() => query.refetch()}
                >
                    Tentar novamente
                </button>
            </div>
        );
    }

    const {
        subscription: sub,
        totals,
        history,
    } = query.data;

    return (
        <main className="mx-auto max-w-7xl space-y-6">

            <header className="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h1 className="text-3xl font-bold text-slate-950">
                        A minha subscrição
                    </h1>

                    <p className="mt-2 text-slate-500">
                        Pagamentos e utilização do FrotaPro.
                    </p>
                </div>

                <button
                    className={button}
                    disabled={query.isFetching}
                    onClick={() => query.refetch()}
                >
                    Atualizar
                </button>
            </header>

            <section className={panel}>
                <h2 className="text-lg font-semibold">
                    Plano e validade
                </h2>

                {sub ? (
                    <div className="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        <div>
                            <p className="text-sm text-slate-500">Plano</p>
                            <strong>{sub.plan_name ?? "FrotaPro"}</strong>
                        </div>

                        <div>
                            <p className="text-sm text-slate-500">Estado</p>
                            <strong>{label(sub.status)}</strong>
                        </div>

                        <div>
                            <p className="text-sm text-slate-500">
                                Preço por período
                            </p>

                            <strong>
                                {money(sub.price_amount, sub.currency)}
                            </strong>
                        </div>

                        <div>
                            <p className="text-sm text-slate-500">Válida até</p>

                            <strong>
                                {date(
                                    sub.status === "trialing"
                                        ? sub.trial_ends_at
                                        : sub.current_period_ends_at
                                )}
                            </strong>
                        </div>

                        <div>
                            <p className="text-sm text-slate-500">
                                Início do período atual
                            </p>

                            <strong>
                                {date(sub.current_period_starts_at)}
                            </strong>
                        </div>

                        {sub.cancels_at && (
                            <div>
                                <p className="text-sm text-slate-500">
                                    Cancelamento previsto
                                </p>

                                <strong>
                                    {date(sub.cancels_at)}
                                </strong>
                            </div>
                        )}
                    </div>
                ) : (
                    <p className="mt-3 text-slate-500">
                        Nenhuma subscrição associada.
                    </p>
                )}
            </section>

            {sub &&
                sub.mode === "active" &&
                ["active", "trialing"].includes(sub.status) &&
                !sub.cancels_at && (
                    <SaasAdvancePaymentPanel
                        key={[
                            tenantId,
                            sub.status,
                            sub.billing_cycle,
                            sub.price_amount,
                            sub.current_period_ends_at,
                            sub.trial_ends_at,
                        ].join(":")}
                        tenantId={tenantId}
                        billingCycle={sub.billing_cycle}
                        onRefresh={() => {
                            void query.refetch();
                        }}
                    />
                )}

            <SaasCreditWalletPanel
                key={tenantId}
                tenantId={tenantId}
            />

            {totals.map(total => (
                <section
                    key={total.currency}
                    className="grid gap-4 sm:grid-cols-3"
                >
                    {[
                        ["Valor nominal liquidado", total.settled],
                        ["Crédito utilizado (validado)", total.credit_used ?? null],
                        ["Pagamento monetário em cobranças (validado)", total.external_paid ?? null],
                        ["Descontos em cobranças liquidadas", total.discount],
                        ["Valor nominal pendente", total.pending],
                    ].map(([name, value]) => (
                        <div className={panel} key={name}>
                            <p className="text-sm text-slate-500">
                                {name}
                            </p>

                            <p className="mt-2 text-2xl font-bold">
                                {value === null ? "—" : money(value, total.currency)}
                            </p>
                        </div>
                    ))}
                    {!!total.unverified_count && (
                        <p className="text-xs text-amber-800 sm:col-span-3">
                            {total.unverified_count} cobrança(s) liquidada(s) sem comprovativo validado.
                        </p>
                    )}
                </section>
            ))}

            <p className="text-xs text-slate-500">
                Totais históricos por moeda. Liquidações simuladas
                não são contabilizadas. Crédito utilizado não representa nova entrada de dinheiro.
                As componentes validadas incluem apenas cobranças com comprovativo disponível,
                não pagamentos tardios por regularizar. Os valores pendentes podem
                incluir referências expiradas ou emissões por verificar.
                Não representam necessariamente dívida exigível
                nem constituem um extrato bancário.
            </p>

            <section className={panel}>

                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div className="flex flex-wrap items-center gap-3">
                        <h2 className="text-lg font-semibold">
                            Histórico de cobranças
                        </h2>

                        <button
                            type="button"
                            className={button}
                            disabled={downloading || history.total === 0}
                            onClick={() => {
                                void downloadDocument();
                            }}
                        >
                            {downloading
                                ? "A preparar..."
                                : "Exportar extrato CSV"}
                        </button>
                    </div>

                    <label className="text-sm">
                        Estado

                        <select
                            className="ml-2 rounded-xl border border-slate-200 p-2"
                            value={status}
                            onChange={event => {
                                setStatus(event.target.value);
                                setPage(1);
                            }}
                        >
                            <option value="">Todos</option>

                            {[
                                "pending",
                                "paid",
                                "expired",
                                "canceled",
                                "refunded",
                            ].map(value => (
                                <option value={value} key={value}>
                                    {label(value)}
                                </option>
                            ))}
                        </select>
                    </label>
                </div>

                {downloadError && (
                    <p
                        role="alert"
                        className="mt-3 text-sm text-red-700"
                    >
                        {downloadError}
                    </p>
                )}

                {history.items.length === 0 && (
                    <p className="mt-5 text-slate-500">
                        Não existem cobranças para apresentar.
                    </p>
                )}

                <div className="mt-4 space-y-3">
                    {history.items.map(charge => (
                        <details
                            key={charge.id}
                            className="rounded-xl border border-slate-200 p-4"
                        >
                            <summary className="cursor-pointer">
                                <span className="font-semibold">
                                    {charge.number}
                                </span>

                                <span className="ml-2 text-sm text-slate-500">
                                    {date(charge.created_at)}
                                    {" · "}
                                    {label(charge.status)}
                                    {" · "}
                                    {money(charge.total, charge.currency)}
                                </span>
                            </summary>

                            <div className="mt-4 space-y-3 text-sm">

                                <p>
                                    {charge.description ?? "Subscrição FrotaPro"}
                                </p>

                                <p>
                                    Período indicado na cobrança:
                                    {" "}
                                    {date(charge.period_start)}
                                    {" – "}
                                    {date(charge.period_end)}
                                </p>

                                <p>
                                    Subtotal:
                                    {" "}
                                    {money(charge.subtotal, charge.currency)}
                                    {" · "}
                                    Desconto:
                                    {" "}
                                    {money(charge.discount, charge.currency)}
                                </p>

                                <p>
                                    Vencimento: {date(charge.due_at)}
                                    {" · "}
                                    Liquidação: {date(charge.paid_at)}
                                </p>

                                <p className="font-medium text-slate-600">
                                    Situação: {charge.payment_situation_label}
                                </p>

                                {charge.advance_payment && (
                                    <p className="font-semibold text-indigo-700">
                                        Pagamento antecipado
                                    </p>
                                )}

                                {charge.settlement && (
                                    <div className="rounded-lg bg-indigo-50 p-3 space-y-1">
                                        <p className="font-semibold">
                                            {charge.settlement.kind === "full_credit" ? "Crédito comercial integral" :
                                                charge.settlement.kind === "partial_credit" ? "Crédito comercial + Multibanco" :
                                                charge.settlement.kind === "free_coupon" ? "Cupão integral" : "Multibanco"}
                                        </p>
                                        <p>
                                            Crédito utilizado: {money(
                                                (charge.settlement.credit_cents / 100).toFixed(2),
                                                charge.currency
                                            )}
                                        </p>
                                        <p>
                                            Pagamento monetário nesta cobrança: {money(
                                                (charge.settlement.external_cents / 100).toFixed(2),
                                                charge.currency
                                            )}
                                        </p>
                                    </div>
                                )}

                                {charge.receipt_available && (
                                    <button
                                        type="button"
                                        className={button}
                                        disabled={downloading}
                                        onClick={() => {
                                            void downloadDocument(charge.id);
                                        }}
                                    >
                                        Descarregar comprovativo PDF
                                    </button>
                                )}

                                {charge.free_coupon && (
                                    <p className="font-semibold text-emerald-700">
                                        Período gratuito por cupão
                                    </p>
                                )}

                                {charge.payments.map(payment => (
                                    <div
                                        key={payment.id}
                                        className="rounded-lg bg-slate-50 p-3 space-y-1"
                                    >
                                        <p className="font-medium">
                                            {
                                                payment.method === "multibanco"
                                                    ? "Multibanco"
                                                    : payment.method === "coupon"
                                                        ? "Cupão"
                                                        : payment.method === "credit"
                                                            ? "Crédito comercial"
                                                            : payment.method
                                            }
                                            {" · "}
                                            {label(payment.status)}
                                            {" · "}
                                            {money(payment.amount, payment.currency)}
                                        </p>

                                        {(payment.mock || payment.sandbox) && (
                                            <p className="text-amber-700">
                                                Simulação — não efetuar pagamento.
                                            </p>
                                        )}

                                        {payment.entity && (
                                            <p>Entidade: {payment.entity}</p>
                                        )}

                                        {payment.reference && (
                                            <p>Referência: {payment.reference}</p>
                                        )}

                                        <p>
                                            Validade: {date(payment.expires_at)}
                                            {" · "}
                                            {payment.method === "credit" ? "Liquidado em: " : "Pago em: "}{date(payment.paid_at)}
                                        </p>
                                    </div>
                                ))}
                            </div>
                        </details>
                    ))}
                </div>

                <div className="mt-5 flex flex-wrap items-center justify-between gap-2">
                    <button
                        className={button}
                        disabled={page <= 1}
                        onClick={() => setPage(value => value - 1)}
                    >
                        Anterior
                    </button>

                    <span className="text-sm">
                        Página {history.page} de {history.last_page}
                        {" · "}
                        {history.total} cobranças
                    </span>

                    <button
                        className={button}
                        disabled={page >= history.last_page}
                        onClick={() => setPage(value => value + 1)}
                    >
                        Seguinte
                    </button>
                </div>
            </section>

            <p className="text-xs text-slate-500">
                Esta consulta não substitui faturas ou recibos fiscais.
            </p>
        </main>
    );
}
