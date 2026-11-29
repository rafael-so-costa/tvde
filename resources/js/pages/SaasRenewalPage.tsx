import { useState } from "react";
import { Navigate } from "react-router-dom";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { AlertCircle, CheckCircle2, CreditCard, LoaderCircle, LockKeyhole } from "lucide-react";
import api from "../lib/api";
import SaasCreditWalletPanel from "./SaasCreditWalletPanel";
import { useTenant } from "../contexts/TenantContext";

type Plan = {
    codigo: string;
    nome: string;
    descricao: string | null;
    limits: {
        empresas: number | null;
        veiculos: number | null;
        motoristas: number | null;
        utilizadores: number | null;
    };
    features: {
        multi_company: boolean;
        integracoes: boolean;
        relatorios_avancados: boolean;
    };
    prices: {
        monthly: string | null;
        yearly: string | null;
        currency: string;
    };
};

type InitialCouponQuote = {
    code: string;
    subtotal: string;
    discount: string;
    total: string;
    currency: string;
};

type PaymentState = {
    coupons_enabled: boolean;
    mode: "initial" | "renewal" | "active" | "manual" | "none";
    needs_payment: boolean;
    can_manage: boolean;
    subscription: null | {
        status: string;
        plan_code: string | null;
        plan_name: string | null;
        billing_cycle: string;
        price_amount: string | null;
        currency: string;
        current_period_ends_at: string | null;
    };
    charge: null | {
        number: string;
        total: string;
        currency: string;
        status: string;
        payment: null | {
            status: string;
            entity: string | null;
            reference: string | null;
            amount: string;
            expires_at: string | null;
            mock: boolean;
        };
    };
    plans: Plan[];
};

function money(value: string | null | undefined) {
    if (value == null || value === "") return "Por configurar";

    return new Intl.NumberFormat("pt-PT", {
        style: "currency",
        currency: "EUR",
    }).format(Number(value));
}

function hasPrice(value: string | null | undefined): boolean {
    if (value == null || value === "") return false;

    const amount = Number(value);

    return Number.isFinite(amount) && amount > 0;
}

function limitText(value: number | null): string {
    return value === null ? "Sem limite" : String(value);
}

function date(value: string | null | undefined) {
    if (!value) return "—";

    return new Date(value).toLocaleDateString("pt-PT");
}

function errorText(error: unknown) {
    const response = error as {
        response?: {
            data?: {
                message?: string;
                errors?: Record<string, string[]>;
            };
        };
        message?: string;
    };

    const data = response?.response?.data;
    const first = data?.errors
        ? Object.values(data.errors)[0]?.[0]
        : undefined;

    return first ?? data?.message ?? response?.message ?? "Não foi possível emitir o pagamento.";
}

export default function SaasRenewalPage() {
    const { tenant } = useTenant();
    const queryClient = useQueryClient();

    const [planCode, setPlanCode] = useState("");
    const [billingCycle, setBillingCycle] = useState("monthly");
    const [couponInput, setCouponInput] = useState("");
    const [appliedKey, setAppliedKey] = useState("");

    const query = useQuery({
        queryKey: ["saas-renovacao", tenant?.id],
        enabled: Boolean(tenant?.id),
        queryFn: async () => {
            const response = await api.get("/api/saas/renovacao");
            return response.data.data as PaymentState;
        },
        refetchInterval: 10_000,
        refetchOnWindowFocus: true,
    });

    const data = query.data;

    const selectedPlan =
        data?.plans.find(item => item.codigo === planCode) ??
        data?.plans.find(
            item => item.codigo === data.subscription?.plan_code
        ) ??
        data?.plans[0];

    const selectedPlanCode = selectedPlan?.codigo ?? "";

    const annualAvailable = hasPrice(
        selectedPlan?.prices.yearly
    );

    const selectedBillingCycle =
        billingCycle === "yearly" && annualAvailable
            ? "yearly"
            : "monthly";

    const selectedPrice =
        selectedBillingCycle === "yearly"
            ? selectedPlan?.prices.yearly
            : selectedPlan?.prices.monthly;

    const couponCode = couponInput.trim().toUpperCase();
    const canQuote = Boolean(
        tenant?.id && data?.coupons_enabled && data?.can_manage &&
        (data.mode === "initial" || data.mode === "renewal") && !data.charge
    );
    const quoteKey = JSON.stringify([
        tenant?.id,
        data?.mode,
        data?.subscription?.current_period_ends_at,
        data?.mode === "renewal"
            ? data.subscription?.plan_code
            : selectedPlanCode,
        data?.mode === "renewal"
            ? data.subscription?.billing_cycle
            : selectedBillingCycle,
        data?.mode === "renewal"
            ? data.subscription?.price_amount
            : selectedPrice,
        couponCode,
    ]);
    const quoteMatches = canQuote && couponCode !== "" && appliedKey === quoteKey;

    const quoteQuery = useQuery({
        queryKey: ["saas-coupon-quote", quoteKey],
        enabled: quoteMatches,
        retry: false,
        refetchOnWindowFocus: false,
        queryFn: async () => {
            if (data?.mode === "renewal") {
                const response = await api.post(
                    "/api/saas/renovacao/cupao/cotacao",
                    { coupon_code: couponCode }
                );

                return response.data.data as InitialCouponQuote;
            }

            const response = await api.post("/api/saas/checkout/cupao/cotacao", {
                plan_code: selectedPlanCode,
                billing_cycle: selectedBillingCycle,
                coupon_code: couponCode,
            });
            return response.data.data as InitialCouponQuote;
        },
    });

    const initialCouponQuote = quoteMatches && quoteQuery.isSuccess && !quoteQuery.isFetching
        ? quoteQuery.data
        : undefined;
    const couponUnavailable = Boolean(couponCode) && !canQuote;
    const couponNeedsQuote = Boolean(couponCode) && (!canQuote || !initialCouponQuote);

    const freeCheckout = Boolean(
        initialCouponQuote && initialCouponQuote.total === "0.00"
    );

    const mutation = useMutation({
        mutationFn: async () => {
            if (couponUnavailable) {
                throw new Error("O cup\u00e3o deixou de estar dispon\u00edvel. Remova-o e confirme novamente o valor.");
            }

            if (
                data?.mode === "renewal" &&
                canQuote &&
                couponCode
            ) {
                if (!initialCouponQuote || !freeCheckout) {
                    throw new Error(
                        "Aplique um cup\u00e3o integral antes de renovar."
                    );
                }

                const response = await api.post(
                    "/api/saas/renovacao/cupao/ativar",
                    { coupon_code: initialCouponQuote.code }
                );

                const settlement = response.data.data;

                if (
                    settlement.status !== "paid" ||
                    settlement.settlement_kind !== "free_coupon" ||
                    settlement.provider !== "internal_coupon" ||
                    String(settlement.amount) !== "0.00"
                ) {
                    await queryClient.invalidateQueries({
                        queryKey: ["saas-renovacao", tenant?.id],
                    });

                    throw new Error(
                        "N\u00e3o foi poss\u00edvel confirmar a renova\u00e7\u00e3o gratuita."
                    );
                }

                // Nunca emitir referencia depois desta operacao.
                return;
            }

            if (data?.mode === "initial" && !data?.charge) {
                if (couponNeedsQuote) {
                    throw new Error("Aplique o cup\u00e3o antes de emitir a refer\u00eancia.");
                }
                const prepared = await api.post("/api/saas/checkout", {
                    plan_code: selectedPlanCode,
                    billing_cycle: selectedBillingCycle,
                    ...(initialCouponQuote ? { coupon_code: initialCouponQuote.code } : {}),
                });

                const preparedCharge = prepared.data.data;

                // Uma liquidacao interna concluida nunca deve
                // solicitar uma referencia ao prestador externo.
                if (
                    preparedCharge.status === "paid" &&
                    preparedCharge.settlement_kind === "free_coupon" &&
                    String(preparedCharge.total) === "0.00"
                ) {
                    return;
                }

                if (
                    preparedCharge.status !== "pending" ||
                    !Number.isFinite(Number(preparedCharge.total)) ||
                    Number(preparedCharge.total) <= 0
                ) {
                    await queryClient.invalidateQueries({
                        queryKey: ["saas-renovacao", tenant?.id],
                    });

                    throw new Error(
                        "A cobran\u00e7a n\u00e3o permite emitir uma refer\u00eancia."
                    );
                }

                if (initialCouponQuote &&
                    Number(prepared.data.data.total) !== Number(initialCouponQuote.total)) {
                    await queryClient.invalidateQueries({
                        queryKey: ["saas-renovacao", tenant?.id],
                    });
                    throw new Error("O total mudou. Confira o valor da cobran\u00e7a antes de emitir.");
                }
            }

            if (data?.charge && (
                data.charge.status !== "pending" ||
                !Number.isFinite(Number(data.charge.total)) ||
                Number(data.charge.total) <= 0
            )) {
                await queryClient.invalidateQueries({
                    queryKey: ["saas-renovacao", tenant?.id],
                });

                throw new Error(
                    "Esta cobran\u00e7a n\u00e3o permite emitir uma refer\u00eancia."
                );
            }

            await api.post("/api/saas/renovacao/referencia");
        },
        onSuccess: async () => {
            setCouponInput("");
            setAppliedKey("");
            await queryClient.invalidateQueries({
                queryKey: ["saas-renovacao", tenant?.id],
            });
        },
    });

    if (query.isLoading) {
        return (
            <div className="min-h-screen flex items-center justify-center bg-slate-50">
                <LoaderCircle className="h-8 w-8 animate-spin text-indigo-600" />
            </div>
        );
    }

    if (query.isError || !data) {
        return (
            <div className="min-h-screen flex items-center justify-center p-6">
                <button onClick={() => query.refetch()} className="rounded-xl bg-indigo-600 px-5 py-3 text-white">
                    Tentar novamente
                </button>
            </div>
        );
    }

    if (data.mode === "active" || data.mode === "none") {
        return <Navigate to="/painel" replace />;
    }

    const payment = data.charge?.payment;
    const validReference = payment?.status === "pending";
    const expiredReference = payment?.status === "expired";
    const isInitial = data.mode === "initial";

    return (
        <main className="min-h-screen bg-slate-50 px-4 py-10 sm:px-6">
            <div className="mx-auto max-w-2xl space-y-6">
                <div className="rounded-3xl bg-slate-950 p-7 text-white sm:p-9">
                    <div className="mb-4 flex h-12 w-12 items-center justify-center rounded-2xl bg-white/10">
                        <LockKeyhole className="h-6 w-6" />
                    </div>
                    <h1 className="text-2xl font-bold sm:text-3xl">
                        {isInitial ? "Ativar o FrotaPro" : "Regularizar a subscrição"}
                    </h1>
                    <p className="mt-3 leading-7 text-slate-300">
                        {isInitial
                            ? "Escolha o plano e conclua a contrata\u00e7\u00e3o para ativar o acesso."
                            : "O período da subscrição terminou. Os dados da empresa continuam guardados. A gestão será libertada após confirmação do pagamento."}
                    </p>
                </div>

                {tenant?.id && data.can_manage && (
                    <SaasCreditWalletPanel
                        key={tenant.id}
                        tenantId={tenant.id}
                    />
                )}

                <section className="rounded-3xl border border-slate-200 bg-white p-6 shadow-sm sm:p-8">
                    <h2 className="text-lg font-bold text-slate-900">
                        {isInitial ? "Escolha do plano" : "Dados da renovação"}
                    </h2>

                    {isInitial && !data.charge && data.can_manage ? (
                        <div className="mt-5 grid gap-4 sm:grid-cols-2">
                            <label className="block text-sm font-medium text-slate-700">
                                Plano
                                <select disabled={mutation.isPending}
                                    value={selectedPlanCode}
                                    onChange={e => {
                                        setPlanCode(e.target.value);
                                        setBillingCycle("monthly");
                                    }}
                                    className="mt-2 w-full rounded-xl border border-slate-300 px-3 py-3"
                                >
                                    {data.plans.map(plan => (
                                        <option key={plan.codigo} value={plan.codigo}>
                                            {plan.nome}
                                        </option>
                                    ))}
                                </select>
                            </label>
                            <label className="block text-sm font-medium text-slate-700">
                                Periodicidade
                                <select disabled={mutation.isPending}
                                    value={selectedBillingCycle}
                                    onChange={e => setBillingCycle(e.target.value)}
                                    className="mt-2 w-full rounded-xl border border-slate-300 px-3 py-3"
                                >
                                    <option value="monthly">Mensal</option>
                                    <option
                                        value="yearly"
                                        disabled={!annualAvailable}
                                    >
                                        {annualAvailable
                                            ? "Anual"
                                            : "Anual — indisponível neste plano"}
                                    </option>
                                </select>
                            </label>
                        </div>
                    ) : (
                        <dl className="mt-5 grid gap-4 sm:grid-cols-2">
                            <div>
                                <dt className="text-sm text-slate-500">Plano</dt>
                                <dd className="mt-1 font-semibold text-slate-900">
                                    {data.subscription?.plan_name ?? "—"}
                                </dd>
                            </div>
                            <div>
                                <dt className="text-sm text-slate-500">Periodicidade</dt>
                                <dd className="mt-1 font-semibold text-slate-900">
                                    {data.subscription?.billing_cycle === "yearly" ? "Anual" : "Mensal"}
                                </dd>
                            </div>
                            <div>
                                <dt className="text-sm text-slate-500">Termo do período anterior</dt>
                                <dd className="mt-1 font-semibold text-slate-900">
                                    {date(data.subscription?.current_period_ends_at)}
                                </dd>
                            </div>
                        </dl>
                    )}

                    {isInitial && !data.charge && !selectedPlan && (
                        <p
                            role="alert"
                            className="mt-5 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900"
                        >
                            Não existem planos com preço mensal configurado.
                            Contacte a administração do FrotaPro.
                        </p>
                    )}

                    {isInitial && selectedPlan && (
                        <div className="mt-6 rounded-2xl border border-slate-200 p-5">
                            <h3 className="text-base font-bold text-slate-900">
                                O que inclui o plano {selectedPlan.nome}
                            </h3>

                            <p className="mt-2 text-sm leading-6 text-slate-600">
                                {selectedPlan.descricao ||
                                    "Consulte os limites e funcionalidades incluídos."}
                            </p>

                            <h4 className="mt-5 text-sm font-bold text-slate-800">
                                Limites do plano
                            </h4>

                            <ul className="mt-3 grid gap-2 text-sm text-slate-700 sm:grid-cols-2">
                                <li>
                                    Empresas: {limitText(selectedPlan.limits.empresas)}
                                </li>
                                <li>
                                    Veículos: {limitText(selectedPlan.limits.veiculos)}
                                </li>
                                <li>
                                    Motoristas: {limitText(selectedPlan.limits.motoristas)}
                                </li>
                                <li>
                                    Utilizadores: {limitText(selectedPlan.limits.utilizadores)}
                                </li>
                            </ul>

                            <h4 className="mt-5 text-sm font-bold text-slate-800">
                                Funcionalidades
                            </h4>

                            <ul className="mt-3 space-y-2 text-sm text-slate-700">
                                <li>
                                    Multiempresa: {selectedPlan.features.multi_company
                                        ? "Incluído"
                                        : "Não incluído"}
                                </li>
                                <li>
                                    Integrações externas: {selectedPlan.features.integracoes
                                        ? "Incluído"
                                        : "Não incluído"}
                                </li>
                                <li>
                                    Relatórios avançados: {selectedPlan.features.relatorios_avancados
                                        ? "Incluído"
                                        : "Não incluído"}
                                </li>
                            </ul>
                        </div>
                    )}

                    {couponUnavailable && data.can_manage && (
                        <div
                            role="alert"
                            className="mt-5 space-y-3 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900"
                        >
                            <p>
                                {"O cup\u00e3o deixou de estar dispon\u00edvel. Confirme o valor atualizado antes de continuar."}
                            </p>
                            <button
                                type="button"
                                disabled={mutation.isPending}
                                className="rounded-xl border border-amber-300 px-4 py-2 font-semibold"
                                onClick={() => {
                                    setCouponInput("");
                                    setAppliedKey("");
                                }}
                            >
                                {"Remover cup\u00e3o e continuar"}
                            </button>
                        </div>
                    )}

                    {canQuote && (
                        <fieldset disabled={mutation.isPending} className="mt-5 space-y-2">
                            <label htmlFor="initial-coupon" className="block text-sm font-medium text-slate-700">
                                Cupão promocional
                            </label>
                            <div className="flex flex-wrap gap-2">
                                <input
                                    id="initial-coupon"
                                    type="text"
                                    maxLength={64}
                                    value={couponInput}
                                    autoCapitalize="characters"
                                    spellCheck={false}
                                    onChange={event => {
                                        setAppliedKey("");
                                        setCouponInput(event.target.value);
                                    }}
                                    className="min-w-0 flex-1 rounded-xl border border-slate-300 px-3 py-2"
                                />
                                <button type="button"
                                    disabled={
                                        !couponCode ||
                                        (data.mode === "initial" && !selectedPrice) ||
                                        quoteQuery.isFetching
                                    }
                                    onClick={() => {
                                        if (quoteMatches) void quoteQuery.refetch();
                                        else setAppliedKey(quoteKey);
                                    }}
                                    className="rounded-xl border border-indigo-300 px-4 py-2 text-indigo-700 disabled:opacity-50"
                                >
                                    Aplicar
                                </button>
                                {couponInput && (
                                    <button type="button" onClick={() => {
                                        setCouponInput("");
                                        setAppliedKey("");
                                    }} className="px-2 text-sm text-slate-600">
                                        Remover
                                    </button>
                                )}
                            </div>
                            <div aria-live="polite" className="text-sm">
                                {quoteMatches && quoteQuery.isFetching && <p>A validar...</p>}
                                {quoteMatches && quoteQuery.isError && (
                                    <p className="text-red-700">{errorText(quoteQuery.error)}</p>
                                )}
                                {initialCouponQuote && (
                                    <p className="text-emerald-700">
                                        {initialCouponQuote.code} aplicado. Subtotal {money(initialCouponQuote.subtotal)}.
                                        {" "}Desconto {money(initialCouponQuote.discount)}.
                                    </p>
                                )}
                            </div>
                        </fieldset>
                    )}

                    <div className="mt-6 rounded-2xl bg-slate-50 p-5">
                        {freeCheckout && (
                            <div className="mb-4 rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-900">
                                <p className="font-semibold">
                                    {"Subscri\u00e7\u00e3o gratuita neste ciclo"}
                                </p>
                                <p className="mt-1">
                                    {"Nenhum pagamento ser\u00e1 solicitado. O cup\u00e3o ser\u00e1 consumido ao confirmar a ativa\u00e7\u00e3o."}
                                </p>
                                <p className="mt-2">
                                    {"Pr\u00f3ximo ciclo, sem novo desconto: "}
                                    <strong>
                                        {money(
                                            data.mode === "renewal"
                                                ? initialCouponQuote?.subtotal
                                                : selectedPrice
                                        )}
                                    </strong>
                                    {(data.mode === "renewal"
                                        ? data.subscription?.billing_cycle
                                        : selectedBillingCycle) === "yearly"
                                        ? " / ano."
                                        : " / m\u00eas."}
                                </p>
                            </div>
                        )}

                        <p className="text-sm text-slate-500">Valor da cobrança</p>
                        <p className="mt-1 text-3xl font-bold text-slate-950">
                            {money(
                                data.charge?.total ?? initialCouponQuote?.total ??
                                (isInitial ? selectedPrice : data.subscription?.price_amount)
                            )}
                        </p>
                    </div>
                </section>

                {data.mode === "manual" ? (
                    <div className="rounded-2xl border border-amber-200 bg-amber-50 p-6 text-amber-900">
                        <AlertCircle className="mb-3 h-6 w-6" />
                        Esta subscrição está suspensa ou cancelada. Contacte o administrador do FrotaPro para regularizar a situação.
                    </div>
                ) : !data.can_manage ? (
                    <div className="rounded-2xl border border-amber-200 bg-amber-50 p-6 text-amber-900">
                        <AlertCircle className="mb-3 h-6 w-6" />
                        Apenas o administrador da empresa pode emitir referências de pagamento.
                    </div>
                ) : (
                    <section className="rounded-3xl border border-slate-200 bg-white p-6 shadow-sm sm:p-8">
                        <div className="flex items-center gap-3">
                            <CreditCard className="h-6 w-6 text-indigo-600" />
                            <h2 className="text-lg font-bold text-slate-900">
                                {freeCheckout
                                    ? "Ativa\u00e7\u00e3o gratuita"
                                    : "Pagamento Multibanco"}
                            </h2>
                        </div>

                        {validReference ? (
                            <div className="mt-5 space-y-4 rounded-2xl border border-indigo-100 bg-indigo-50 p-5">
                                <div className="flex items-center gap-2 text-sm font-semibold text-indigo-800">
                                    <CheckCircle2 className="h-5 w-5" />
                                    Referência emitida
                                </div>
                                <div className="grid grid-cols-2 gap-4">
                                    <div>
                                        <p className="text-xs text-slate-500">Entidade</p>
                                        <p className="mt-1 text-xl font-bold">{payment?.entity}</p>
                                    </div>
                                    <div>
                                        <p className="text-xs text-slate-500">Referência</p>
                                        <p className="mt-1 text-xl font-bold">{payment?.reference}</p>
                                    </div>
                                    <div>
                                        <p className="text-xs text-slate-500">Montante</p>
                                        <p className="mt-1 font-bold">{money(payment?.amount)}</p>
                                    </div>
                                    <div>
                                        <p className="text-xs text-slate-500">Validade</p>
                                        <p className="mt-1 font-bold">{date(payment?.expires_at)}</p>
                                    </div>
                                </div>
                                {payment?.mock && (
                                    <p className="text-sm font-semibold text-amber-700">
                                        Referência de ambiente de testes.
                                    </p>
                                )}
                                <p className="text-sm text-indigo-900">
                                    Após o pagamento, o FrotaPro confirma automaticamente a liquidação e restabelece o acesso. Esta página consulta o estado periodicamente.
                                </p>
                            </div>
                        ) : (
                            <div className="mt-5 space-y-4">
                                {expiredReference && (
                                    <p className="rounded-xl bg-amber-50 p-4 text-sm text-amber-900">
                                        A referência anterior expirou. Pode emitir uma nova.
                                    </p>
                                )}
                                <button
                                    type="button"
                                    disabled={mutation.isPending || couponNeedsQuote || (
                                        isInitial && !data.charge &&
                                        (!selectedPrice || Number(selectedPrice) <= 0)
                                    )}
                                    onClick={() => mutation.mutate()}
                                    className="flex w-full items-center justify-center gap-2 rounded-xl bg-indigo-600 px-5 py-3 font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50"
                                >
                                    {mutation.isPending && <LoaderCircle className="h-5 w-5 animate-spin" />}
                                    {freeCheckout
                                        ? data.mode === "renewal"
                                            ? "Renovar subscri\u00e7\u00e3o gratuitamente"
                                            : "Ativar subscri\u00e7\u00e3o gratuitamente"
                                        : expiredReference
                                            ? "Gerar nova refer\u00eancia Multibanco"
                                            : "Gerar refer\u00eancia Multibanco"}
                                </button>
                            </div>
                        )}

                        {mutation.isError && (
                            <p className="mt-4 rounded-xl bg-red-50 p-4 text-sm text-red-700">
                                {errorText(mutation.error)}
                            </p>
                        )}
                    </section>
                )}

                <p className="text-center text-sm text-slate-500">
                    {freeCheckout
                        ? "A ativa\u00e7\u00e3o depende da valida\u00e7\u00e3o definitiva do cup\u00e3o pelo FrotaPro."
                        : "A emiss\u00e3o da refer\u00eancia n\u00e3o representa pagamento. A ativa\u00e7\u00e3o depende da liquida\u00e7\u00e3o confirmada pelo prestador."}
                </p>
            </div>
        </main>
    );
}