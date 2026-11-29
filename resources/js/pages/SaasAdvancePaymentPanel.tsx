import { useState, useRef } from "react";
import { useMutation } from "@tanstack/react-query";
import api from "../lib/api";
import SaasCreditWalletPanel from "./SaasCreditWalletPanel";

type Quote = {
    tenant_id: string;
    periods: number;
    unit_price: string;
    total: string;
    currency: string;
    period_start: string;
    period_end: string;
    quote_key: string;
    issuance_enabled: boolean;
};

type Payment = {
    tenant_id: string;
    charge_number: string;
    status: string;
    amount: string;
    currency: string;
    entity: string | null;
    reference: string | null;
    expires_at: string | null;
    mock: boolean;
};

const control =
    "rounded-xl border border-slate-200 px-4 py-2 text-sm font-semibold disabled:opacity-50";

const primary =
    "rounded-xl bg-indigo-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50";

const formatMoney = (amount: string, currency: string) =>
    new Intl.NumberFormat("pt-PT", {
        style: "currency",
        currency,
    }).format(Number(amount));

const formatDate = (value: string | null) =>
    value
        ? new Intl.DateTimeFormat("pt-PT", {
            dateStyle: "medium",
            timeStyle: "short",
            timeZone: "Europe/Lisbon",
        }).format(new Date(value))
        : "—";

function message(error: unknown) {
    const response = (error as {
        response?: {
            status?: number;
            data?: {
                errors?: Record<string, string[]>;
            };
        };
    })?.response;

    if (response?.status === 422) {
        return Object.values(
            response.data?.errors ?? {}
        ).flat().find(v => typeof v === "string")
            ?? "Verifique as condições da subscrição.";
    }

    if (response?.status === 503) {
        return "Emissão antecipada temporariamente indisponível.";
    }

    return "Não foi possível concluir a operação. Consulte o histórico antes de tentar novamente.";
}

export default function SaasAdvancePaymentPanel({
    tenantId,
    billingCycle,
    onRefresh,
}: {
    tenantId: string;
    billingCycle: string;
    onRefresh: () => void;
}) {
    const [periods, setPeriods] = useState(1);
    const [confirmed, setConfirmed] = useState(false);
    const lock = useRef(false);

    const quote = useMutation({
        mutationFn: async (count: number) => {
            const response = await api.post(
                "/api/saas/renovacao/antecipacao/cotacao",
                { periods: count }
            );

            const data = response.data.data as Quote;

            if (
                data.tenant_id !== tenantId ||
                data.periods !== count
            ) {
                throw new Error("Cotação incompatível.");
            }

            return data;
        },

        retry: false,
    });

    const issue = useMutation({
        mutationFn: async (q: Quote) => {
            const response = await api.post(
                "/api/saas/renovacao/antecipacao/referencia",
                {
                    periods: q.periods,
                    quote_key: q.quote_key,
                }
            );

            const data = response.data.data as Payment;

            if (data.tenant_id !== tenantId) {
                throw new Error("Organização alterada.");
            }

            return data;
        },

        retry: false,

        onSettled: () => {
            lock.current = false;
            onRefresh();
        },
    });

    const q = quote.data;
    const p = issue.data;

    const busy = quote.isPending || issue.isPending;

    const allowed =
        billingCycle === "monthly"
            ? [1, 3, 6, 12]
            : [1];

    const supported =
        ["monthly", "yearly"].includes(billingCycle);

    return (
        <>
        <SaasCreditWalletPanel
            key={tenantId}
            tenantId={tenantId}
        />

        <section className="rounded-2xl border border-slate-200 bg-white p-5 space-y-4">
            <h2 className="text-lg font-semibold">
                Antecipar pagamento
            </h2>

            <p className="text-sm text-slate-500">
                Adquira períodos adicionais pelo preço contratado.
                A validade só é prolongada após a confirmação do pagamento.
            </p>

            {!supported ? (
                <p>
                    Periodicidade por configurar.
                    Contacte o suporte.
                </p>
            ) : (
                <>
                    <div className="flex flex-wrap items-end gap-3">
                        <label className="text-sm">
                            Períodos a adquirir

                            <select
                                className="block mt-1 rounded-xl border border-slate-200 p-2"
                                value={periods}
                                disabled={busy || !!p}
                                onChange={e => {
                                    setPeriods(Number(e.target.value));
                                    setConfirmed(false);
                                    quote.reset();
                                    issue.reset();
                                }}
                            >
                                {allowed.map(n => (
                                    <option key={n} value={n}>
                                        {
                                            billingCycle === "yearly"
                                                ? "1 período anual"
                                                : n === 1
                                                    ? "1 mês"
                                                    : `${n} meses`
                                        }
                                    </option>
                                ))}
                            </select>
                        </label>

                        <button
                            type="button"
                            className={control}
                            disabled={busy || !!p}
                            onClick={() => {
                                setConfirmed(false);
                                issue.reset();
                                quote.mutate(periods);
                            }}
                        >
                            {quote.isPending
                                ? "A calcular..."
                                : "Calcular valor"}
                        </button>
                    </div>

                    {quote.isError && (
                        <p
                            role="alert"
                            className="text-sm text-red-700"
                        >
                            {message(quote.error)}
                        </p>
                    )}

                    {q && !quote.isPending && !quote.isError && (
                        <div className="rounded-xl bg-slate-50 p-4 space-y-3">

                            <div className="grid gap-3 sm:grid-cols-2">
                                <div>
                                    <p className="text-sm text-slate-500">
                                        Preço por período
                                    </p>

                                    <strong>
                                        {formatMoney(q.unit_price, q.currency)}
                                    </strong>
                                </div>

                                <div>
                                    <p className="text-sm text-slate-500">
                                        Total a pagar
                                    </p>

                                    <strong className="text-xl">
                                        {formatMoney(q.total, q.currency)}
                                    </strong>
                                </div>

                                <div>
                                    <p className="text-sm text-slate-500">
                                        Início previsto do período adquirido
                                    </p>

                                    <strong>
                                        {formatDate(q.period_start)}
                                    </strong>
                                </div>

                                <div>
                                    <p className="text-sm text-slate-500">
                                        Nova validade prevista
                                    </p>

                                    <strong>
                                        {formatDate(q.period_end)}
                                    </strong>
                                </div>
                            </div>

                            {!q.issuance_enabled ? (
                                <p className="text-sm text-amber-700">
                                    Cotação disponível.
                                    A emissão de referências antecipadas
                                    ainda está desativada.
                                </p>
                            ) : !p && (
                                <>
                                    <label className="flex items-start gap-2 text-sm">
                                        <input
                                            type="checkbox"
                                            checked={confirmed}
                                            disabled={busy}
                                            onChange={e =>
                                                setConfirmed(e.target.checked)
                                            }
                                        />

                                        Confirmo o valor e os períodos apresentados.
                                    </label>

                                    <button
                                        type="button"
                                        className={primary}
                                        disabled={
                                            !confirmed ||
                                            busy ||
                                            issue.isError
                                        }
                                        onClick={() => {
                                            if (
                                                lock.current ||
                                                !confirmed ||
                                                !q.issuance_enabled
                                            ) {
                                                return;
                                            }

                                            lock.current = true;

                                            issue.mutate(q);
                                        }}
                                    >
                                        {issue.isPending
                                            ? "A preparar referência..."
                                            : "Gerar referência Multibanco"}
                                    </button>
                                </>
                            )}
                        </div>
                    )}

                    {issue.isError && (
                        <p
                            role="alert"
                            className="text-sm text-red-700"
                        >
                            {message(issue.error)}
                            {" "}
                            Consulte o histórico;
                            não repita uma emissão incerta.
                        </p>
                    )}

                    {p && (
                        <div
                            className="rounded-xl border border-slate-200 p-4 space-y-2"
                            aria-live="polite"
                        >
                            <p className="font-semibold">
                                Cobrança {p.charge_number}
                            </p>

                            <p>
                                Montante: {formatMoney(p.amount, p.currency)}
                            </p>

                            {p.mock ? (
                                <p className="text-amber-700">
                                    Simulação — não efetuar pagamento.
                                </p>
                            ) : p.status === "paid" ? (
                                <p>Pagamento já confirmado.</p>
                            ) : p.status === "pending" && p.entity && p.reference ? (
                                <>
                                    <p>Entidade: {p.entity}</p>
                                    <p>Referência: {p.reference}</p>
                                    <p>Validade: {formatDate(p.expires_at)}</p>
                                    <p>A aguardar confirmação do pagamento.</p>
                                </>
                            ) : (
                                <p>
                                    Consulte o histórico para verificar o estado.
                                </p>
                            )}

                            <button
                                type="button"
                                className={control}
                                onClick={onRefresh}
                            >
                                Atualizar histórico
                            </button>
                        </div>
                    )}
                </>
            )}
        </section>
        </>
    );
}