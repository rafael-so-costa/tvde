import { useState } from "react";
import { Navigate } from "react-router-dom";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { AlertCircle, CheckCircle2, CreditCard, LoaderCircle, LockKeyhole } from "lucide-react";
import api from "../lib/api";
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

type PaymentState = {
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

    const mutation = useMutation({
        mutationFn: async () => {
            if (data?.mode === "initial" && !data?.charge) {
                await api.post("/api/saas/checkout", {
                    plan_code: selectedPlanCode,
                    billing_cycle: selectedBillingCycle,
                });
            }

            await api.post("/api/saas/renovacao/referencia");
        },
        onSuccess: async () => {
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
                            ? "Escolha o plano e emita a referência Multibanco para ativar o acesso."
                            : "O período da subscrição terminou. Os dados da empresa continuam guardados. A gestão será libertada após confirmação do pagamento."}
                    </p>
                </div>

                <section className="rounded-3xl border border-slate-200 bg-white p-6 shadow-sm sm:p-8">
                    <h2 className="text-lg font-bold text-slate-900">
                        {isInitial ? "Escolha do plano" : "Dados da renovação"}
                    </h2>

                    {isInitial && !data.charge && data.can_manage ? (
                        <div className="mt-5 grid gap-4 sm:grid-cols-2">
                            <label className="block text-sm font-medium text-slate-700">
                                Plano
                                <select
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
                                <select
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

                    <div className="mt-6 rounded-2xl bg-slate-50 p-5">
                        <p className="text-sm text-slate-500">Valor da cobrança</p>
                        <p className="mt-1 text-3xl font-bold text-slate-950">
                            {money(
                                data.charge?.total ??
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
                                Pagamento Multibanco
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
                                    disabled={mutation.isPending || (
                                        isInitial && !data.charge &&
                                        (!selectedPrice || Number(selectedPrice) <= 0)
                                    )}
                                    onClick={() => mutation.mutate()}
                                    className="flex w-full items-center justify-center gap-2 rounded-xl bg-indigo-600 px-5 py-3 font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50"
                                >
                                    {mutation.isPending && <LoaderCircle className="h-5 w-5 animate-spin" />}
                                    {expiredReference
                                        ? "Gerar nova referência Multibanco"
                                        : "Gerar referência Multibanco"}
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
                    A emissão da referência não representa pagamento. A ativação depende da liquidação confirmada pelo prestador.
                </p>
            </div>
        </main>
    );
}