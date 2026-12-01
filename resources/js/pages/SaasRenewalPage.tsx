import { useEffect, useRef, useState } from "react";
import { Navigate } from "react-router-dom";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { AlertCircle, CheckCircle2, CreditCard, LoaderCircle, LockKeyhole } from "lucide-react";
import api from "../lib/api";
import SaasCreditWalletPanel from "./SaasCreditWalletPanel";
import { useTenant } from "../contexts/TenantContext";
import { useAuth } from "../contexts/AuthContext";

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
        partial_credit?: boolean;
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

type CreditMode = "full" | "mixed";

type CreditQuote = {
    tenant_id: string;
    request_id: string;
    expires_at: number;
    quote_key: string;
    currency: "EUR";
    plan_name: string;
    billing_cycle: "monthly" | "yearly";
    total_cents: number;
    credit_cents: number;
    remaining_cents: number;
    available_cents: string;
    balance_after_cents: string;
};

type SelectedCredit = {
    mode: CreditMode;
    quote: CreditQuote;
};

type MixedOperation = {
    tenant_id: string;
    request_id: string;
    charge_number: string;
    payment_id: string | null;
    state: string;
    status: string;
    currency: "EUR";
    settlement_kind: "partial_credit";
    total_cents: number;
    credit_cents: number;
    external_cents: number;
    remaining_cents: number;
    entity: string | null;
    reference: string | null;
    reference_expires_at: string | null;
};

type MixedStatus = {
    tenant_id: string;
    currency: "EUR";
    new_payments_enabled: boolean;
    operation: MixedOperation | null;
};

type CreditEligibility = {
    enabled: boolean;
    spending_enabled: boolean;
    partial_enabled: boolean;
    available_cents: string | null;
};

const creditBase = "/api/saas/renovacao/credito";

const creditButton =
    "rounded-xl border border-indigo-300 px-4 py-3 text-sm font-semibold text-indigo-800 disabled:opacity-50";

const creditPrimary =
    "rounded-xl bg-indigo-600 px-4 py-3 text-sm font-semibold text-white disabled:opacity-50";

function cents(value: unknown): value is number {
    return (
        typeof value === "number" &&
        Number.isSafeInteger(value) &&
        value >= 0
    );
}

function decimalCents(value: unknown): number | null {
    return (
        typeof value === "string" &&
        /^(0|[1-9]\d{0,9})\.\d{2}$/.test(value)
    )
        ? Number(value.replace(".", ""))
        : null;
}

function integerString(value: unknown): value is string {
    return (
        typeof value === "string" &&
        /^(0|[1-9]\d{0,19})$/.test(value)
    );
}

function creditMoney(value: number): string {
    if (!cents(value)) return "—";

    const digits = String(value).padStart(3, "0");

    return (
        digits.slice(0, -2)
            .replace(/\B(?=(\d{3})+(?!\d))/g, "\u00a0") +
        "," + digits.slice(-2) + " €"
    );
}

function validComposition(
    total: unknown,
    credit: unknown,
    external: unknown
): boolean {
    return (
        cents(total) &&
        cents(credit) &&
        cents(external) &&
        total > 0 &&
        credit > 0 &&
        credit <= total &&
        external === total - credit
    );
}

function validUuid(value: unknown): value is string {
    return (
        typeof value === "string" &&
        /^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i.test(value)
    );
}

function readCreditQuote(
    raw: unknown,
    tenantId: string,
    mode: CreditMode
): CreditQuote {
    const q = raw as CreditQuote;

    if (
        !q ||
        q.tenant_id !== tenantId ||
        q.currency !== "EUR" ||
        !validUuid(q.request_id) ||
        typeof q.quote_key !== "string" ||
        !/^[a-f0-9]{64}$/.test(q.quote_key) ||
        !cents(q.expires_at) ||
        q.expires_at * 1000 <= Date.now() ||
        !validComposition(
            q.total_cents,
            q.credit_cents,
            q.remaining_cents
        ) ||
        typeof q.plan_name !== "string" ||
        !["monthly", "yearly"].includes(q.billing_cycle) ||
        !integerString(q.available_cents) ||
        !integerString(q.balance_after_cents) ||
        BigInt(q.available_cents) !==
            BigInt(q.credit_cents) + BigInt(q.balance_after_cents) ||
        (mode === "full" && q.remaining_cents !== 0) ||
        (mode === "mixed" && (
            q.remaining_cents <= 0 ||
            q.balance_after_cents !== "0"
        ))
    ) {
        throw new Error("Cotação de crédito incompatível.");
    }

    return q;
}

function readMixedOperation(
    raw: unknown,
    tenantId: string
): MixedOperation {
    const op = raw as MixedOperation;

    const states: Record<string, string> = {
        prepared: "prepared",
        issuance_uncertain: "started",
        reference_ready: "issued",
        reference_expired: "issued",
        reference_review: "issued",
        paid: "settled",
        closed: "closed",
    };

    if (
        !op ||
        op.tenant_id !== tenantId ||
        op.currency !== "EUR" ||
        op.settlement_kind !== "partial_credit" ||
        !validUuid(op.request_id) ||
        typeof op.charge_number !== "string" ||
        !op.charge_number ||
        !Object.hasOwn(states, op.status) ||
        states[op.status] !== op.state ||
        !validComposition(
            op.total_cents,
            op.credit_cents,
            op.external_cents
        ) ||
        op.external_cents <= 0 ||
        op.remaining_cents !== (
            ["paid", "closed"].includes(op.status)
                ? 0
                : op.external_cents
        ) ||
        (
            op.payment_id !== null &&
            !validUuid(op.payment_id)
        )
    ) {
        throw new Error("Operação mista incompatível.");
    }

    if (op.status === "reference_ready") {
        if (
            !op.payment_id ||
            typeof op.entity !== "string" ||
            !/^\d{5}$/.test(op.entity) ||
            typeof op.reference !== "string" ||
            !/^\d{9}$/.test(op.reference) ||
            typeof op.reference_expires_at !== "string" ||
            !Number.isFinite(Date.parse(op.reference_expires_at))
        ) {
            throw new Error("Referência Multibanco incompatível.");
        }
    } else if (op.entity !== null || op.reference !== null) {
        throw new Error("Referência divulgada num estado incompatível.");
    }

    return op;
}

function readMixedStatus(
    raw: unknown,
    tenantId: string
): MixedStatus {
    const state = raw as MixedStatus;

    if (
        !state ||
        state.tenant_id !== tenantId ||
        state.currency !== "EUR" ||
        typeof state.new_payments_enabled !== "boolean"
    ) {
        throw new Error("Estado da renovação incompatível.");
    }

    const operation = state.operation === null
        ? null
        : readMixedOperation(state.operation, tenantId);

    if (
        operation &&
        ["paid", "closed"].includes(operation.status)
    ) {
        throw new Error("Operação pendente incompatível.");
    }

    return { ...state, operation };
}

function creditPath(mode: CreditMode, action: string) {
    return creditBase +
        (mode === "mixed" ? "/misto/" : "/") +
        action;
}

function confirmationBody(q: CreditQuote) {
    return {
        expected_tenant: q.tenant_id,
        request_id: q.request_id,
        expires_at: q.expires_at,
        quote_key: q.quote_key,
        confirmed: true,
    };
}

function lisbonDate(value: string | number) {
    return new Intl.DateTimeFormat("pt-PT", {
        dateStyle: "medium",
        timeStyle: "short",
        timeZone: "Europe/Lisbon",
    }).format(new Date(value));
}

function CreditAmounts({
    total,
    credit,
    external,
}: {
    total: number;
    credit: number;
    external: number;
}) {
    return (
        <dl className="space-y-3 rounded-xl bg-slate-50 p-4">
            <div className="flex justify-between gap-3">
                <dt>Valor total da renovação</dt>
                <dd className="font-semibold">
                    {creditMoney(total)}
                </dd>
            </div>

            <div className="flex justify-between gap-3">
                <dt>Crédito aplicado</dt>
                <dd className="font-semibold text-emerald-700">
                    −{creditMoney(credit)}
                </dd>
            </div>

            <div className="flex justify-between gap-3 border-t pt-3">
                <dt className="font-medium">
                    A pagar por Multibanco
                </dt>
                <dd className="text-xl font-bold">
                    {creditMoney(external)}
                </dd>
            </div>
        </dl>
    );
}
export default function SaasRenewalPage() {
    const { user } = useAuth();
    const { tenant } = useTenant();

    return (
        <RenewalContent
            key={`${user?.id ?? "anonymous"}:${tenant?.id ?? "none"}`}
            actorKey={String(user?.id ?? "")}
        />
    );
}

function RenewalContent({
    actorKey,
}: {
    actorKey: string;
}) {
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

    const [creditSelection, setCreditSelection] =
        useState<SelectedCredit | null>(null);

    const [creditBusy, setCreditBusy] = useState(false);
    const [creditAttempted, setCreditAttempted] = useState(false);
    const [creditDone, setCreditDone] = useState(false);
    const [creditError, setCreditError] = useState("");
    const [clock, setClock] = useState(Date.now());

    const creditLock = useRef(false);

    useEffect(() => {
        const timer = window.setInterval(
            () => setClock(Date.now()),
            1000
        );

        return () => window.clearInterval(timer);
    }, []);

    const tenantId = tenant?.id ?? "";

    const checkCredit = Boolean(
        tenantId &&
        actorKey &&
        data?.subscription &&
        data.can_manage &&
        ["renewal", "manual"].includes(data.mode)
    );

    const mixedStatus = useQuery({
        queryKey: ["saas-mixed-status", tenantId, actorKey],
        enabled: checkCredit,
        retry: false,
        refetchInterval: 15_000,
        refetchOnWindowFocus: true,
        gcTime: 0,

        queryFn: async ({ signal }) => {
            const response = await api.get(
                `${creditBase}/misto/estado`,
                {
                    signal,
                    params: { expected_tenant: tenantId },
                }
            );

            return readMixedStatus(
                response.data.data,
                tenantId
            );
        },
    });

    const mixedOperation = mixedStatus.data?.operation ?? null;

    const statusVerified =
        mixedStatus.isSuccess && !mixedStatus.isError;

    const creditExclusive = Boolean(
        data?.charge?.partial_credit ||
        (
            checkCredit && (
                !statusVerified ||
                mixedOperation ||
                creditSelection ||
                creditBusy ||
                creditAttempted ||
                creditDone
            )
        )
    );

    const eligibility = useQuery({
        queryKey: ["saas-credit-eligibility", tenantId, actorKey],

        enabled: Boolean(
            checkCredit &&
            data?.mode === "renewal" &&
            !data.charge &&
            statusVerified &&
            !mixedOperation
        ),

        retry: false,
        refetchOnWindowFocus: true,

        queryFn: async ({ signal }) => {
            const response = await api.get(
                "/api/saas/renovacao/historico/creditos",
                {
                    signal,
                    params: {
                        expected_tenant: tenantId,
                        page: 1,
                    },
                }
            );

            const wallet = response.data.data;

            if (
                wallet?.tenant_id !== tenantId ||
                wallet.currency !== "EUR" ||
                typeof wallet.enabled !== "boolean" ||
                typeof wallet.spending_enabled !== "boolean" ||
                typeof wallet.partial_enabled !== "boolean" ||
                (
                    wallet.enabled &&
                    !integerString(wallet.available_cents)
                ) ||
                (
                    !wallet.enabled &&
                    (
                        wallet.available_cents !== null ||
                        wallet.spending_enabled ||
                        wallet.partial_enabled
                    )
                )
            ) {
                throw new Error("Carteira incompatível.");
            }

            return {
                enabled: wallet.enabled,
                spending_enabled: wallet.spending_enabled,
                partial_enabled: wallet.partial_enabled,
                available_cents: wallet.available_cents,
            } as CreditEligibility;
        },
    });

    const priceCents =
        data?.subscription?.currency === "EUR"
            ? decimalCents(data.subscription.price_amount)
            : null;

    const available =
        eligibility.isSuccess &&
        !eligibility.isError &&
        eligibility.data?.enabled &&
        eligibility.data.spending_enabled &&
        integerString(eligibility.data.available_cents)
            ? BigInt(eligibility.data.available_cents)
            : 0n;

    const eligibleMode: CreditMode | null =
        priceCents !== null && priceCents > 0 && available > 0n
            ? available >= BigInt(priceCents)
                ? "full"
                : eligibility.data?.partial_enabled &&
                    mixedStatus.data?.new_payments_enabled
                    ? "mixed"
                    : null
            : null;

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
        !creditExclusive &&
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
            if (creditExclusive || creditLock.current) {
                throw new Error(
                    "Existe uma operação de crédito ou uma consulta pendente."
                );
            }

            if (
                data?.mode === "renewal" &&
                data.can_manage
            ) {
                const current = await mixedStatus.refetch();

                if (
                    !current.isSuccess ||
                    current.isError ||
                    current.data?.operation ||
                    data.charge?.partial_credit
                ) {
                    throw new Error(
                        "Não é possível emitir outra referência. Confira o estado da renovação."
                    );
                }
            }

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

    async function refreshCreditState() {
        await Promise.allSettled([
            mixedStatus.refetch(),

            queryClient.invalidateQueries({
                queryKey: ["saas-renovacao", tenantId],
            }),

            queryClient.invalidateQueries({
                queryKey: ["saas-credit-wallet", "tenant", tenantId],
            }),

            queryClient.invalidateQueries({
                queryKey: ["saas-credit-eligibility", tenantId],
            }),

            queryClient.invalidateQueries({
                queryKey: ["saas-subscription-history", tenantId],
            }),
        ]);
    }

    async function requestCreditQuote(mode: CreditMode) {
        if (
            creditLock.current ||
            mutation.isPending ||
            creditExclusive ||
            couponCode ||
            !statusVerified ||
            data?.mode !== "renewal" ||
            data.charge ||
            eligibleMode !== mode
        ) return;

        creditLock.current = true;
        setCreditBusy(true);
        setCreditError("");

        try {
            const current = await mixedStatus.refetch();

            if (
                !current.isSuccess ||
                current.isError ||
                current.data?.operation
            ) {
                throw new Error(
                    "Já existe uma operação ou não foi possível verificar o estado."
                );
            }

            const response = await api.post(
                creditPath(mode, "cotacao"),
                { expected_tenant: tenantId }
            );

            const q = readCreditQuote(
                response.data.data,
                tenantId,
                mode
            );

            setCreditSelection({ mode, quote: q });
            setCreditAttempted(false);

        } catch (error) {
            setCreditError(errorText(error));

        } finally {
            creditLock.current = false;
            setCreditBusy(false);
        }
    }

    async function executeCredit(cancel = false) {
        const selection = creditSelection;

        if (
            !selection ||
            creditLock.current ||
            mutation.isPending ||
            !statusVerified
        ) return;

        const { mode, quote: q } = selection;

        const preparedOriginal =
            mode === "mixed" &&
            mixedOperation?.status === "prepared" &&
            mixedOperation.request_id === q.request_id;

        if (cancel && !preparedOriginal) return;

        if (
            !cancel &&
            mixedOperation &&
            !preparedOriginal
        ) return;

        if (
            !cancel &&
            !creditAttempted &&
            q.expires_at * 1000 <= Date.now()
        ) {
            setCreditError("Cotação expirada. Solicite outra cotação.");
            return;
        }

        creditLock.current = true;
        setCreditBusy(true);
        setCreditAttempted(true);
        setCreditError("");

        try {
            const current = await mixedStatus.refetch();

            if (!current.isSuccess || current.isError) {
                throw new Error(
                    "Não foi possível confirmar o estado atual."
                );
            }

            const operation = current.data?.operation;

            if (
                operation &&
                (
                    mode !== "mixed" ||
                    operation.request_id !== q.request_id ||
                    operation.status !== "prepared"
                )
            ) {
                throw new Error(
                    "Existe uma operação em curso. Consulte o seu estado."
                );
            }

            if (
                cancel &&
                (
                    !operation ||
                    operation.status !== "prepared" ||
                    operation.request_id !== q.request_id
                )
            ) {
                throw new Error(
                    "A preparação já não pode ser cancelada."
                );
            }

            const response = await api.post(
                creditPath(
                    mode,
                    cancel ? "cancelar" : "confirmar"
                ),
                confirmationBody(q)
            );

            if (mode === "full") {
                const result = response.data.data;

                if (
                    result?.tenant_id !== tenantId ||
                    result.currency !== "EUR" ||
                    result.status !== "paid" ||
                    result.settlement_kind !== "full_credit" ||
                    decimalCents(result.amount) !== q.total_cents
                ) {
                    throw new Error(
                        "Não foi possível confirmar a liquidação integral."
                    );
                }

                setCreditDone(true);
                setCreditSelection(null);
                setCreditAttempted(false);

            } else {
                const result = readMixedOperation(
                    response.data.data,
                    tenantId
                );

                if (
                    result.request_id !== q.request_id ||
                    result.total_cents !== q.total_cents ||
                    result.credit_cents !== q.credit_cents ||
                    result.external_cents !== q.remaining_cents
                ) {
                    throw new Error(
                        "Resposta incompatível com a cotação."
                    );
                }

                if (cancel && result.status !== "closed") {
                    throw new Error(
                        "O encerramento ainda não foi confirmado."
                    );
                }

                if (result.status === "paid") {
                    setCreditDone(true);
                    setCreditSelection(null);
                    setCreditAttempted(false);
                }

                if (result.status === "closed") {
                    setCreditSelection(null);
                    setCreditAttempted(false);
                }

                // For pending or uncertain operations retain
                // the original proof in memory.
                // Never create another quote automatically.
            }

        } catch (error) {
            setCreditError(
                errorText(error) +
                " Consulte o estado antes de efetuar outro pagamento."
            );

        } finally {
            await refreshCreditState();

            creditLock.current = false;
            setCreditBusy(false);
        }
    }

    function discardCreditQuote() {
        if (creditBusy || creditAttempted) return;

        setCreditSelection(null);
        setCreditError("");
    }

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

                    {couponUnavailable && data.can_manage && !creditExclusive && (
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

                        <p className="text-sm text-slate-500">
                            {creditExclusive
                                ? "Valor nominal da renovação"
                                : "Valor da cobrança"}
                        </p>
                        <p className="mt-1 text-3xl font-bold text-slate-950">
                            {money(
                                data.charge?.total ?? initialCouponQuote?.total ??
                                (isInitial ? selectedPrice : data.subscription?.price_amount)
                            )}
                        </p>
                    </div>
                </section>

                {checkCredit && (
                    <section
                        className="space-y-4 rounded-3xl border border-slate-200 bg-white p-6 shadow-sm sm:p-8"
                        aria-label="Renovação por créditos"
                        aria-busy={creditBusy || mixedStatus.isFetching}
                    >
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <h2 className="text-lg font-bold text-slate-900">
                                Renovação por créditos
                            </h2>

                            <button
                                type="button"
                                className={creditButton}
                                disabled={creditBusy || mixedStatus.isFetching}
                                onClick={() => void refreshCreditState()}
                            >
                                Atualizar estado
                            </button>
                        </div>

                        {!statusVerified ? (
                            <p role="status" className="text-sm text-amber-800">
                                {mixedStatus.isError
                                    ? "Não foi possível verificar operações pendentes. A emissão de novos pagamentos está temporariamente bloqueada."
                                    : "A verificar se existe uma operação pendente..."}
                            </p>
                        ) : creditDone ? (
                            <p role="status" className="font-semibold text-emerald-700">
                                Renovação liquidada. A atualizar o acesso à subscrição.
                            </p>
                        ) : mixedOperation ? (
                            <>
                                <p className="break-all text-xs text-slate-500">
                                    Cobrança: {mixedOperation.charge_number}
                                </p>

                                <CreditAmounts
                                    total={mixedOperation.total_cents}
                                    credit={mixedOperation.credit_cents}
                                    external={mixedOperation.external_cents}
                                />

                                {mixedOperation.status === "reference_ready" &&
                                mixedOperation.reference_expires_at &&
                                Date.parse(mixedOperation.reference_expires_at) > clock &&
                                data.mode === "renewal" ? (
                                    <div className="space-y-3 rounded-xl border border-indigo-200 bg-indigo-50 p-4">
                                        <p className="font-semibold text-indigo-900">
                                            Referência Multibanco original
                                        </p>

                                        <dl className="grid gap-3 sm:grid-cols-2">
                                            <div>
                                                <dt className="text-sm text-slate-600">
                                                    Entidade
                                                </dt>
                                                <dd className="text-lg font-bold">
                                                    {mixedOperation.entity}
                                                </dd>
                                            </div>

                                            <div>
                                                <dt className="text-sm text-slate-600">
                                                    Referência
                                                </dt>
                                                <dd className="text-lg font-bold">
                                                    {mixedOperation.reference?.replace(
                                                        /(\d{3})(\d{3})(\d{3})/,
                                                        "$1 $2 $3"
                                                    )}
                                                </dd>
                                            </div>

                                            <div>
                                                <dt className="text-sm text-slate-600">
                                                    Montante
                                                </dt>
                                                <dd className="font-bold">
                                                    {creditMoney(
                                                        mixedOperation.external_cents
                                                    )}
                                                </dd>
                                            </div>

                                            <div>
                                                <dt className="text-sm text-slate-600">
                                                    Válida até
                                                </dt>
                                                <dd className="font-semibold">
                                                    {lisbonDate(
                                                        mixedOperation.reference_expires_at
                                                    )}
                                                </dd>
                                            </div>
                                        </dl>

                                        <p className="text-sm text-indigo-900">
                                            Pague apenas o valor restante.
                                            O crédito será consumido após
                                            confirmação da liquidação.
                                        </p>
                                    </div>
                                ) : (
                                    <div role="status" className="space-y-3 rounded-xl bg-amber-50 p-4 text-sm text-amber-900">
                                        <p>
                                            {mixedOperation.status === "prepared"
                                                ? "Existe uma preparação com crédito reservado."
                                                : mixedOperation.status === "issuance_uncertain"
                                                    ? "Emissão em verificação. Não efetue outro pedido de pagamento."
                                                    : mixedOperation.status === "reference_review" || data.mode === "manual"
                                                        ? "A operação necessita de análise administrativa."
                                                        : "A referência expirou. Aguarde a regularização antes de emitir outro pagamento."}
                                        </p>

                                        {mixedOperation.status === "prepared" &&
                                        creditSelection?.mode === "mixed" &&
                                        creditSelection.quote.request_id === mixedOperation.request_id ? (
                                            <div className="flex flex-wrap gap-2">
                                                {data.mode === "renewal" &&
                                                mixedStatus.data?.new_payments_enabled && (
                                                    <button
                                                        type="button"
                                                        className={creditPrimary}
                                                        disabled={creditBusy}
                                                        onClick={() => void executeCredit()}
                                                    >
                                                        Continuar preparação original
                                                    </button>
                                                )}

                                                <button
                                                    type="button"
                                                    className={creditButton}
                                                    disabled={creditBusy}
                                                    onClick={() => void executeCredit(true)}
                                                >
                                                    Cancelar preparação
                                                </button>
                                            </div>
                                        ) : (
                                            <p>
                                                Contacte a administração do
                                                FrotaPro se precisar de
                                                regularizar esta operação.
                                            </p>
                                        )}
                                    </div>
                                )}

                                <p className="text-xs text-slate-500">
                                    A consulta não emite novas referências
                                    nem liberta créditos reservados.
                                </p>
                            </>
                        ) : data.charge?.partial_credit ? (
                            <p role="status" className="text-sm text-amber-800">
                                A atualizar os dados da cobrança mista.
                                Não efetue outro pagamento.
                            </p>
                        ) : creditSelection ? (
                            <>
                                <p className="font-semibold">
                                    {creditSelection.quote.plan_name}
                                    {" · "}
                                    {creditSelection.quote.billing_cycle === "yearly"
                                        ? "Anual"
                                        : "Mensal"}
                                </p>

                                <CreditAmounts
                                    total={creditSelection.quote.total_cents}
                                    credit={creditSelection.quote.credit_cents}
                                    external={creditSelection.quote.remaining_cents}
                                />

                                <p className="text-xs text-slate-500">
                                    Cotação válida até{" "}
                                    {lisbonDate(
                                        creditSelection.quote.expires_at * 1000
                                    )}
                                </p>

                                <p className="text-sm">
                                    {creditSelection.mode === "full"
                                        ? "Ao confirmar, o crédito será consumido para renovar a subscrição."
                                        : "Ao confirmar, o crédito será reservado e será solicitada uma referência apenas pelo montante restante."}
                                </p>

                                {creditAttempted && (
                                    <p role="status" className="text-sm text-amber-800">
                                        Já foi iniciada uma confirmação.
                                        Qualquer repetição utilizará
                                        a mesma identidade de operação.
                                    </p>
                                )}

                                <div className="flex flex-wrap gap-2">
                                    <button
                                        type="button"
                                        className={creditPrimary}
                                        disabled={
                                            creditBusy ||
                                            data.mode !== "renewal" ||
                                            (
                                                !creditAttempted &&
                                                creditSelection.quote.expires_at * 1000 <= clock
                                            )
                                        }
                                        onClick={() => void executeCredit()}
                                    >
                                        {creditBusy
                                            ? "A confirmar..."
                                            : creditAttempted
                                                ? "Consultar ou repetir confirmação original"
                                                : creditSelection.mode === "full"
                                                    ? "Confirmar renovação por créditos"
                                                    : "Confirmar crédito e Multibanco"}
                                    </button>

                                    {!creditAttempted && (
                                        <button
                                            type="button"
                                            className={creditButton}
                                            disabled={creditBusy}
                                            onClick={discardCreditQuote}
                                        >
                                            Voltar
                                        </button>
                                    )}
                                </div>
                            </>
                        ) : data.mode === "renewal" &&
                            !data.charge &&
                            eligibleMode &&
                            !couponCode ? (
                            <>
                                <p className="text-sm text-slate-600">
                                    Existe saldo comercial que poderá
                                    ser utilizado nesta renovação.
                                </p>

                                <button
                                    type="button"
                                    className={creditButton}
                                    disabled={
                                        creditBusy ||
                                        mutation.isPending ||
                                        !statusVerified
                                    }
                                    onClick={() =>
                                        void requestCreditQuote(eligibleMode)
                                    }
                                >
                                    {creditBusy
                                        ? "A calcular..."
                                        : eligibleMode === "full"
                                            ? "Renovar com crédito comercial"
                                            : "Combinar crédito e Multibanco"}
                                </button>
                            </>
                        ) : (
                            <p className="text-sm text-slate-600">
                                {couponCode
                                    ? "Remova o cupão para consultar uma modalidade de crédito."
                                    : "Não existe atualmente uma modalidade de renovação por créditos disponível."}
                            </p>
                        )}

                        {creditError && (
                            <p role="alert" className="rounded-xl bg-red-50 p-3 text-sm text-red-700">
                                {creditError}
                            </p>
                        )}
                    </section>
                )}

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
                ) : creditExclusive ? null : (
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