import { useRef, useState } from "react";
import {
    useMutation,
    useQuery,
    useQueryClient,
} from "@tanstack/react-query";
import {
    AlertTriangle,
    CheckCircle2,
    LoaderCircle,
    RefreshCcw,
} from "lucide-react";
import api from "../lib/api";
import SaasCreditWalletPanel from "./SaasCreditWalletPanel";

type ReviewState =
    | "reported"
    | "verified_for_manual_review"
    | "under_review"
    | "refund_requested"
    | "resolution_recorded";

type ReviewEvent = {
    action: string;
    at: string;
    by_user_id: string;
    notes: string;
    from_state: string;
    to_state: string;
    external_reference?: string;
    resolution_type?: string;
};

type RefundRequest = {
    id: string;
    amount_cents: number;
    currency: string;
    requested_at: string;
    requested_date: string;
    requested_by_user_id: string;
    notes: string;
    identity: {
        payment_id: string;
        charge_id: string;
        tenant_id: string;
    };
};

type LatePayment = {
    id: string;
    payment_status: string;
    credit_grant_eligible: boolean;
    amount: string;
    currency: string;
    reference: string | null;
    entity: string | null;
    expires_at: string | null;
    tenant: null | {
        id: string;
        nome: string;
        nif: string | null;
    };
    charge: null | {
        id: string;
        number: string;
        status: string;
        source_id: string;
        advance_payment: boolean;
        period_start: string | null;
        period_end: string | null;
    };
    review: {
        state: ReviewState;
        reported_at?: string;
        verified_at?: string;
        refund_request?: RefundRequest;
        resolution?: {
            type: string;
            external_reference: string;
            notes: string;
            recorded_at: string;
            recorded_by_user_id?: string;
            amount_cents?: number;
            currency?: string;
            refund_date?: string;
            provider_refund_verified?: boolean;
        };
        events?: ReviewEvent[];
    };
};

type LateResponse = {
    data: LatePayment[];
    meta: {
        current_page: number;
        last_page: number;
        total: number;
        per_page: number;
    };
};

const states: { value: string; label: string }[] = [
    { value: "", label: "Todos os estados" },
    { value: "reported", label: "Comunicação recebida" },
    {
        value: "verified_for_manual_review",
        label: "Verificado pela Ifthenpay",
    },
    { value: "under_review", label: "Em análise" },
    { value: "refund_requested", label: "Reembolso solicitado" },
    { value: "resolution_recorded", label: "Resolução documentada" },
];

function labelState(state: string) {
    return states.find(item => item.value === state)?.label ?? state;
}

function money(value: string, currency: string) {
    return new Intl.NumberFormat("pt-PT", {
        style: "currency",
        currency: currency || "EUR",
    }).format(Number(value));
}

function formatDate(value?: string | null) {
    return value
        ? new Date(value).toLocaleString("pt-PT")
        : "—";
}

function getErrorMessage(error: unknown): string {
    const response = error as {
        response?: {
            data?: {
                message?: string;
                errors?: Record<string, string[]>;
            };
        };
    };

    const data = response.response?.data;

    const validation = data?.errors
        ? Object.values(data.errors)[0]?.[0]
        : null;

    return validation ??
        data?.message ??
        "Não foi possível concluir a operação.";
}

type PendingAdvance = {
    id: string;
    number: string;
    total: string;
    currency: string;
    status: string;
    tenant: string | null;
    created_at: string | null;
    period_start: string | null;
    period_end: string | null;
    expires_at: string | null;
    has_reference: boolean;

    closure_kind:
        | "never_started"
        | "provider_confirmed"
        | null;
    payment_situation: string;
    payment_situation_label: string;
};

type PendingAdvanceResponse = {
    data: PendingAdvance[];
    meta: {
        current_page: number;
        last_page: number;
        total: number;
    };
};

function PendingAdvanceQueue() {
    const [page, setPage] = useState(1);

    const queryClient = useQueryClient();

    const recovery = useMutation({
        mutationFn: async ({
            id,
            missingReference,
        }: {
            id: string;
            missingReference: boolean;
        }) => {
            const action = missingReference
                ? "recuperar-sem-referencia"
                : "recuperar";

            const response = await api.post(
                `/api/backoffice/faturacao/pagamentos-tardios/antecipacoes/${id}/${action}`,
                {}
            );

            return response.data.message as string;
        },

        retry: false,

        onSuccess: async () => {
            setPage(1);

            await queryClient.invalidateQueries({
                queryKey: ["backoffice"],
            });
        },
    });

    const query = useQuery({
        queryKey: [
            "backoffice",
            "pending-advances",
            page,
        ],

        queryFn: async () => {
            const response = await api.get(
                "/api/backoffice/faturacao/pagamentos-tardios/antecipacoes-pendentes",
                {
                    params: { page },
                }
            );

            return response.data as PendingAdvanceResponse;
        },
    });

    const verification = useMutation({
        mutationFn: async (id: string) => {
            const response = await api.post(
                `/api/backoffice/faturacao/pagamentos-tardios/antecipacoes/${id}/verificar`,
                {}
            );

            return {
                id,
                message: response.data.message as string,
                result: response.data.data as {
                    outcome: string;
                    found: number;
                    matched: number;
                    checked_at: string;
                    financial_state_changed: boolean;
                },
            };
        },

        retry: false,
    });

    const closure = useMutation({
        mutationFn: async ({
            id,
            body,
        }: {
            id: string;
            body: {
                confirmation: string;
                notes: string;
                external_reference?: string;
                provider_confirmed?: boolean;
            };
        }) => {
            const response = await api.post(
                `/api/backoffice/faturacao/pagamentos-tardios/antecipacoes/${id}/encerrar`,
                body
            );

            return response.data.message as string;
        },

        retry: false,

        onSuccess: async () => {
            verification.reset();
            recovery.reset();
            setPage(1);

            await queryClient.invalidateQueries({
                queryKey: ["backoffice"],
            });
        },
    });

    function requestClosure(item: PendingAdvance) {
        if (
            !item.closure_kind ||
            closure.isPending ||
            recovery.isPending ||
            verification.isPending
        ) {
            return;
        }

        let externalReference: string | undefined;

        if (item.closure_kind === "provider_confirmed") {

            externalReference = window.prompt(
                "Indique o número do ticket ou referência da confirmação escrita da Ifthenpay de que esta referência não foi paga e já não pode receber pagamentos."
            )?.trim();

            if (!externalReference) {
                return;
            }

            if (!window.confirm(
                "Confirma que possui evidência externa de que a referência está definitivamente indisponível e não foi paga? Uma consulta sem resultados, por si só, não é suficiente."
            )) {
                return;
            }
        }

        const notes = window.prompt(
            "Justifique o encerramento da cobrança (mínimo de 15 caracteres)."
        )?.trim();

        if (!notes) {
            return;
        }

        const confirmation = window.prompt(
            `Para encerrar a cobrança, escreva exatamente: ${item.number}`
        )?.trim();

        if (confirmation !== item.number) {
            return;
        }

        closure.mutate({
            id: item.id,

            body: {
                confirmation,
                notes,

                ...(item.closure_kind === "provider_confirmed"
                    ? {
                        external_reference: externalReference,
                        provider_confirmed: true,
                    }
                    : {}),
            },
        });
    }

    const items = query.data?.data ?? [];

    return (
        <section className="rounded-2xl border border-slate-200 bg-white p-5 space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 className="text-lg font-bold text-slate-950">
                        Antecipações pendentes
                    </h2>

                    <p className="mt-1 text-sm text-slate-500">
                        Referências emitidas, expiradas e emissões por verificar.
                    </p>
                </div>

                <button
                    type="button"
                    disabled={query.isFetching || verification.isPending}
                    className="inline-flex items-center gap-2 rounded-xl border border-slate-300 px-4 py-2 text-sm font-semibold disabled:opacity-50"
                    onClick={() => {
                        verification.reset();
                        void query.refetch();
                    }}
                >
                    <RefreshCcw className="h-4 w-4" />
                    Atualizar
                </button>
            </div>

            {closure.data && (
                <p
                    role="status"
                    className="rounded-xl bg-emerald-50 p-3 text-sm text-emerald-800"
                >
                    {closure.data}
                </p>
            )}

            {closure.isError && (
                <p
                    role="alert"
                    className="rounded-xl bg-red-50 p-3 text-sm text-red-700"
                >
                    {getErrorMessage(closure.error)}
                </p>
            )}

            {recovery.data && (
                <p
                    role="status"
                    className="rounded-xl bg-emerald-50 p-3 text-sm text-emerald-800"
                >
                    {recovery.data}
                </p>
            )}

            {recovery.isError && (
                <p
                    role="alert"
                    className="rounded-xl bg-red-50 p-3 text-sm text-red-700"
                >
                    {getErrorMessage(recovery.error)}
                </p>
            )}

            {query.isLoading ? (
                <p className="text-sm text-slate-500">
                    A carregar antecipações...
                </p>
            ) : query.isError ? (
                <p role="alert" className="text-sm text-red-700">
                    Não foi possível carregar as antecipações.
                </p>
            ) : (
                <>
                    <p className="text-sm text-slate-500">
                        {query.data?.meta.total ?? 0} cobrança(s)
                    </p>

                    {items.length === 0 && (
                        <div className="rounded-xl bg-slate-50 p-5 text-sm text-slate-600">
                            Não existem antecipações pendentes nesta página.
                        </div>
                    )}

                    {items.map(item => (
                        <article
                            key={item.id}
                            className="rounded-xl border border-slate-200 p-4 space-y-3"
                        >
                            <div className="flex flex-wrap justify-between gap-3">
                                <div>
                                    <p className="font-semibold text-slate-950">
                                        {item.tenant ?? "Organização não associada"}
                                    </p>

                                    <p className="mt-1 break-all font-mono text-xs text-slate-500">
                                        {item.number}
                                    </p>
                                </div>

                                <div className="text-lg font-bold">
                                    {money(item.total, item.currency)}
                                </div>
                            </div>

                            <p className="text-sm font-semibold text-indigo-700">
                                {item.payment_situation_label}
                            </p>

                            <div className="grid gap-3 text-sm sm:grid-cols-2">
                                <div>
                                    <p className="text-slate-500">
                                        Início previsto
                                    </p>

                                    {formatDate(item.period_start)}
                                </div>

                                <div>
                                    <p className="text-slate-500">
                                        Fim previsto
                                    </p>

                                    {formatDate(item.period_end)}
                                </div>

                                <div>
                                    <p className="text-slate-500">
                                        Referência registada
                                    </p>

                                    {item.has_reference ? "Sim" : "Não"}
                                </div>

                                <div>
                                    <p className="text-slate-500">
                                        Validade registada
                                    </p>

                                    {formatDate(item.expires_at)}
                                </div>
                            </div>

                            <button
                                type="button"
                                disabled={
                                    verification.isPending ||
                                    recovery.isPending ||
                                    closure.isPending ||
                                    item.payment_situation === "simulation"
                                }
                                onClick={() => {
                                    verification.mutate(item.id);
                                }}
                                className="inline-flex items-center gap-2 rounded-xl bg-indigo-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50"
                            >
                                <RefreshCcw className="h-4 w-4" />

                                {verification.isPending &&
                                    verification.variables === item.id
                                    ? "A consultar..."
                                    : "Consultar pagamentos na Ifthenpay"}
                            </button>

                            {verification.data?.id === item.id && (
                                <div
                                    role="status"
                                    className="rounded-xl border border-slate-200 bg-slate-50 p-3 text-sm text-slate-700"
                                >
                                    <p className="font-semibold">
                                        {verification.data.message}
                                    </p>

                                    <p className="mt-2">
                                        Encontrados:
                                        {" "}
                                        {verification.data.result.found}
                                        {" · "}
                                        Correspondentes:
                                        {" "}
                                        {verification.data.result.matched}
                                    </p>

                                    <p className="mt-1 text-xs">
                                        Consulta:
                                        {" "}
                                        {formatDate(
                                            verification.data.result.checked_at
                                        )}
                                    </p>
                                </div>
                            )}

                            {verification.data?.id === item.id &&
                                ["match_found", "candidate_found"].includes(
                                    verification.data.result.outcome
                                ) && (
                                    <button
                                        type="button"
                                        disabled={
                                            recovery.isPending ||
                                            verification.isPending ||
                                            closure.isPending
                                        }
                                        className="rounded-xl bg-emerald-700 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50"
                                        onClick={() => {
                                            if (
                                                window.confirm(
                                                    "Confirmar nova consulta à Ifthenpay e regularizar esta subscrição se todos os dados coincidirem?"
                                                )
                                            ) {
                                                recovery.mutate({
                                                    id: item.id,
                                                    missingReference:
                                                        verification.data?.result.outcome === "candidate_found",
                                                });
                                            }
                                        }}
                                    >
                                        {recovery.isPending
                                            ? "A regularizar..."
                                            : verification.data?.result.outcome === "candidate_found"
                                                ? "Recuperar pagamento original"
                                                : "Confirmar pagamento e regularizar"}
                                    </button>
                                )}

                            {item.closure_kind && (
                                <div className="rounded-xl border border-slate-200 bg-slate-50 p-3">
                                    <p className="text-sm text-slate-700">
                                        {item.closure_kind === "never_started"
                                            ? "A tentativa não foi iniciada junto do prestador."
                                            : "O encerramento exige confirmação externa documentada e uma nova consulta sem pagamentos."}
                                    </p>

                                    <button
                                        type="button"
                                        disabled={
                                            closure.isPending ||
                                            recovery.isPending ||
                                            verification.isPending
                                        }
                                        onClick={() => requestClosure(item)}
                                        className="mt-3 rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-semibold disabled:opacity-50"
                                    >
                                        {closure.isPending &&
                                            closure.variables?.id === item.id
                                            ? "A encerrar..."
                                            : "Encerrar cobrança"}
                                    </button>
                                </div>
                            )}

                            {verification.isError &&
                                verification.variables === item.id && (
                                    <p
                                        role="alert"
                                        className="rounded-xl bg-red-50 p-3 text-sm text-red-700"
                                    >
                                        {getErrorMessage(verification.error)}
                                    </p>
                                )}
                        </article>
                    ))}

                    {query.data &&
                        query.data.meta.last_page > 1 && (
                            <div className="flex items-center justify-between gap-3">
                                <button
                                    type="button"
                                    disabled={
                                        page <= 1 ||
                                        verification.isPending
                                    }
                                    className="rounded-lg border px-3 py-2 disabled:opacity-40"
                                    onClick={() => {
                                        verification.reset();
                                        setPage(current => current - 1);
                                    }}
                                >
                                    Anterior
                                </button>

                                <span className="text-sm text-slate-500">
                                    {page} / {query.data.meta.last_page}
                                </span>

                                <button
                                    type="button"
                                    disabled={
                                        page >= query.data.meta.last_page ||
                                        verification.isPending
                                    }
                                    className="rounded-lg border px-3 py-2 disabled:opacity-40"
                                    onClick={() => {
                                        verification.reset();
                                        setPage(current => current + 1);
                                    }}
                                >
                                    Seguinte
                                </button>
                            </div>
                        )}
                </>
            )}

            <p className="text-xs leading-5 text-slate-500">
                A consulta simples não altera a subscrição.
                A recuperação exige confirmação adicional
                e nova verificação externa.
                A ausência de pagamentos não comprova a inexistência
                de uma referência válida.
            </p>
        </section>
    );
}

type MixedQueueStatus =
    | "prepared"
    | "issuance_uncertain"
    | "reference_ready"
    | "reference_expired"
    | "review";

type MixedQueueAction =
    | "cancel_prepared"
    | "recover_missing"
    | "close_issued";

type MixedQueueItem = {
    id: string;
    number: string;
    tenant: string | null;
    currency: string;
    total_cents: number | null;
    credit_cents: number | null;
    external_cents: number | null;
    status: MixedQueueStatus;
    action: MixedQueueAction | null;
    created_at: string | null;
    expires_at: string | null;
};

type MixedQueueResponse = {
    data: MixedQueueItem[];
    meta: {
        current_page: number;
        last_page: number;
        total: number;
    };
};

type MixedQueueMutation = {
    id: string;
    action: MixedQueueAction;
    body: Record<string, string | boolean>;
};

const mixedAdminBase =
    "/api/backoffice/faturacao/pagamentos-tardios";

const mixedQueueLabels: Record<MixedQueueStatus, string> = {
    prepared: "Preparação sem emissão",
    issuance_uncertain: "Emissão em verificação",
    reference_ready: "A aguardar pagamento",
    reference_expired: "Referência expirada",
    review: "Análise administrativa necessária",
};

const mixedQueueActions: Record<MixedQueueAction, string> = {
    cancel_prepared: "Encerrar preparação",
    recover_missing: "Consultar e recuperar pagamento",
    close_issued: "Encerrar referência expirada",
};

const mixedQueuePaths: Record<MixedQueueAction, string> = {
    cancel_prepared: "cancelar-preparacao",
    recover_missing: "recuperar-sem-referencia",
    close_issued: "encerrar",
};

function mixedQueueMoney(value: number | null): string {
    if (
        value === null ||
        !Number.isSafeInteger(value) ||
        value < 0
    ) {
        return "—";
    }

    const digits = String(value).padStart(3, "0");

    return (
        digits.slice(0, -2)
            .replace(/\B(?=(\d{3})+(?!\d))/g, "\u00a0") +
        "," + digits.slice(-2) + " €"
    );
}

function mixedQueueDate(value: string | null): string {
    if (!value || !Number.isFinite(Date.parse(value))) {
        return "—";
    }

    return new Intl.DateTimeFormat("pt-PT", {
        dateStyle: "medium",
        timeStyle: "short",
        timeZone: "Europe/Lisbon",
    }).format(new Date(value));
}

function readMixedQueue(raw: unknown): MixedQueueResponse {
    const result = raw as MixedQueueResponse;

    if (
        !result ||
        !Array.isArray(result.data) ||
        result.data.length > 15 ||
        !result.meta ||
        !Number.isSafeInteger(result.meta.current_page) ||
        result.meta.current_page < 1 ||
        !Number.isSafeInteger(result.meta.last_page) ||
        result.meta.last_page < 1 ||
        !Number.isSafeInteger(result.meta.total) ||
        result.meta.total < 0
    ) {
        throw new Error("Listagem de operações mistas incompatível.");
    }

    const validActions: Record<
        MixedQueueStatus,
        MixedQueueAction | null
    > = {
        prepared: "cancel_prepared",
        issuance_uncertain: "recover_missing",
        reference_ready: null,
        reference_expired: "close_issued",
        review: null,
    };

    const identifiers = new Set<string>();

    for (const item of result.data) {
        if (
            !item ||
            typeof item.id !== "string" ||
            !/^[a-f0-9-]{36}$/i.test(item.id) ||
            identifiers.has(item.id) ||
            typeof item.number !== "string" ||
            !item.number ||
            !Object.hasOwn(mixedQueueLabels, item.status) ||
            (
                item.action !== null &&
                item.action !== validActions[item.status]
            )
        ) {
            throw new Error("Operação mista inválida.");
        }

        identifiers.add(item.id);

        const total = item.total_cents;
        const credit = item.credit_cents;
        const external = item.external_cents;

        if (
            total !== null ||
            credit !== null ||
            external !== null
        ) {
            if (
                typeof total !== "number" ||
                typeof credit !== "number" ||
                typeof external !== "number" ||
                !Number.isSafeInteger(total) ||
                !Number.isSafeInteger(credit) ||
                !Number.isSafeInteger(external) ||
                item.currency !== "EUR" ||
                credit <= 0 ||
                external <= 0 ||
                credit >= total ||
                external !== total - credit
            ) {
                throw new Error("Composição financeira incompatível.");
            }
        } else if (
            item.status !== "review" ||
            item.action !== null
        ) {
            throw new Error("Operação sem composição financeira.");
        }
    }

    return result;
}

function PendingMixedQueue() {
    const [page, setPage] = useState(1);

    const actionLock = useRef(false);

    const queryClient = useQueryClient();

    const query = useQuery({
        queryKey: ["backoffice", "pending-mixed", page],

        queryFn: async ({ signal }) => {
            const response = await api.get(
                `${mixedAdminBase}/mistos-pendentes`,
                {
                    signal,
                    params: { page },
                }
            );

            return readMixedQueue(response.data);
        },

        retry: false,
        refetchOnWindowFocus: true,
    });

    const mutation = useMutation({
        mutationFn: async ({
            id,
            action,
            body,
        }: MixedQueueMutation) => {

            const response = await api.post(
                `${mixedAdminBase}/mistos/${encodeURIComponent(id)}/${mixedQueuePaths[action]}`,
                body
            );

            return typeof response.data?.message === "string"
                ? response.data.message
                : "Pedido concluído. Consulte o estado atualizado.";
        },

        retry: false,

        onSettled: async () => {
            try {
                await Promise.allSettled([
                    queryClient.invalidateQueries({
                        queryKey: ["backoffice"],
                    }),

                    queryClient.invalidateQueries({
                        queryKey: ["saas-credit-wallet"],
                    }),

                    queryClient.invalidateQueries({
                        queryKey: ["saas-mixed-status"],
                    }),

                    queryClient.invalidateQueries({
                        queryKey: ["saas-renovacao"],
                    }),
                ]);
            } finally {
                actionLock.current = false;
            }
        },
    });

    function performAction(item: MixedQueueItem) {
        const action = item.action;

        if (
            !action ||
            actionLock.current ||
            mutation.isPending ||
            query.isFetching ||
            query.isError
        ) {
            return;
        }

        const body: Record<string, string | boolean> = {};

        if (action === "recover_missing") {
            if (!window.confirm(
                `Consultar o pagamento original da cobrança ${item.number} na Ifthenpay e regularizar apenas se toda a evidência corresponder? Nenhuma nova referência será emitida.`
            )) {
                return;
            }

        } else {
            if (action === "close_issued") {
                const externalReference = window.prompt(
                    "Indique o número do ticket ou referência da confirmação escrita de cancelamento definitivo pela Ifthenpay."
                )?.trim();

                if (
                    !externalReference ||
                    externalReference.length < 5 ||
                    externalReference.length > 150
                ) {
                    return;
                }

                if (!window.confirm(
                    "Confirma que possui evidência documental de que esta referência não foi paga e já não pode receber pagamentos? Uma consulta vazia não constitui prova de cancelamento."
                )) {
                    return;
                }

                body.external_reference = externalReference;
                body.provider_confirmed = true;
            }

            const notes = window.prompt(
                action === "cancel_prepared"
                    ? "Justifique o encerramento administrativo desta preparação sem emissão. Mínimo de 20 caracteres."
                    : "Justifique o encerramento definitivo da referência. Mínimo de 20 caracteres."
            )?.trim();

            if (
                !notes ||
                notes.length < 20 ||
                notes.length > 1000
            ) {
                return;
            }

            const confirmation = window.prompt(
                `Será solicitada a libertação de ${mixedQueueMoney(item.credit_cents)} de crédito reservado. Para confirmar, escreva exatamente: ${item.number}`
            )?.trim();

            if (confirmation !== item.number) {
                return;
            }

            body.notes = notes;
            body.confirmation = confirmation;
        }

        actionLock.current = true;

        mutation.mutate({
            id: item.id,
            action,
            body,
        });
    }

    const items = query.data?.data ?? [];

    return (
        <section
            className="space-y-4 rounded-2xl border border-slate-200 bg-white p-5"
            aria-label="Pagamentos mistos pendentes"
            aria-busy={query.isFetching || mutation.isPending}
        >
            <header className="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 className="text-lg font-bold text-slate-950">
                        Pagamentos mistos pendentes
                    </h2>

                    <p className="mt-1 text-sm text-slate-500">
                        Operações de renovação com créditos
                        comerciais e pagamento residual Multibanco.
                    </p>
                </div>

                <button
                    type="button"
                    disabled={query.isFetching || mutation.isPending}
                    className="inline-flex items-center gap-2 rounded-xl border border-slate-300 px-4 py-2 text-sm font-semibold disabled:opacity-50"
                    onClick={() => void query.refetch()}
                >
                    <RefreshCcw className="h-4 w-4" />
                    Atualizar
                </button>
            </header>

            {mutation.data && (
                <p
                    role="status"
                    className="rounded-xl bg-emerald-50 p-3 text-sm text-emerald-800"
                >
                    {mutation.data}
                </p>
            )}

            {mutation.isError && (
                <p
                    role="alert"
                    className="rounded-xl bg-red-50 p-3 text-sm text-red-700"
                >
                    {getErrorMessage(mutation.error)}
                    {" "}
                    Consulte o estado antes de repetir a operação.
                </p>
            )}

            {query.isLoading ? (
                <p role="status" className="text-sm text-slate-500">
                    A consultar pagamentos mistos...
                </p>
            ) : query.isError ? (
                <p role="alert" className="text-sm text-red-700">
                    Não foi possível consultar pagamentos mistos.
                </p>
            ) : (
                <>
                    <p className="text-sm text-slate-500">
                        {query.data?.meta.total ?? 0} operação(ões) pendente(s)
                    </p>

                    {items.length === 0 && (
                        <div className="rounded-xl bg-slate-50 p-4 text-sm text-slate-600">
                            Não existem pagamentos mistos pendentes
                            nesta página.
                        </div>
                    )}

                    {items.map(item => (
                        <article
                            key={item.id}
                            className="space-y-4 rounded-xl border border-slate-200 p-4"
                        >
                            <div className="flex flex-wrap items-start justify-between gap-3">
                                <div>
                                    <p className="font-semibold text-slate-950">
                                        {item.tenant ?? "Empresa não identificada"}
                                    </p>

                                    <p className="mt-1 break-all font-mono text-xs text-slate-500">
                                        {item.number}
                                    </p>
                                </div>

                                <p className="text-sm font-semibold text-indigo-700">
                                    {mixedQueueLabels[item.status]}
                                </p>
                            </div>

                            <dl className="grid gap-3 sm:grid-cols-3">
                                <div className="rounded-lg bg-slate-50 p-3">
                                    <dt className="text-xs text-slate-500">
                                        Total da subscrição
                                    </dt>
                                    <dd className="mt-1 font-bold">
                                        {mixedQueueMoney(item.total_cents)}
                                    </dd>
                                </div>

                                <div className="rounded-lg bg-slate-50 p-3">
                                    <dt className="text-xs text-slate-500">
                                        Componente de crédito
                                    </dt>
                                    <dd className="mt-1 font-bold text-indigo-700">
                                        {mixedQueueMoney(item.credit_cents)}
                                    </dd>
                                </div>

                                <div className="rounded-lg bg-slate-50 p-3">
                                    <dt className="text-xs text-slate-500">
                                        Componente Multibanco
                                    </dt>
                                    <dd className="mt-1 font-bold">
                                        {mixedQueueMoney(item.external_cents)}
                                    </dd>
                                </div>
                            </dl>

                            <dl className="grid gap-3 text-sm sm:grid-cols-2">
                                <div>
                                    <dt className="text-slate-500">
                                        Preparação
                                    </dt>
                                    <dd>{mixedQueueDate(item.created_at)}</dd>
                                </div>

                                <div>
                                    <dt className="text-slate-500">
                                        Validade da referência
                                    </dt>
                                    <dd>{mixedQueueDate(item.expires_at)}</dd>
                                </div>
                            </dl>

                            {item.status === "issuance_uncertain" && (
                                <p className="rounded-lg bg-amber-50 p-3 text-sm text-amber-900">
                                    A tentativa externa foi iniciada.
                                    Não é permitido libertar a reserva
                                    nem emitir uma referência substituta.
                                </p>
                            )}

                            {item.status === "reference_expired" && (
                                <p className="rounded-lg bg-amber-50 p-3 text-sm text-amber-900">
                                    A expiração não prova o cancelamento.
                                    Exija confirmação documental
                                    da Ifthenpay antes de encerrar.
                                </p>
                            )}

                            {item.status === "prepared" && !item.action && (
                                <p className="text-sm text-slate-600">
                                    A preparação existe, mas a operação
                                    de libertação está indisponível.
                                </p>
                            )}

                            {item.status === "review" && (
                                <p className="text-sm text-red-700">
                                    Os dados requerem validação técnica.
                                    Nenhuma ação financeira está disponível
                                    nesta listagem.
                                </p>
                            )}

                            {item.action && (
                                <button
                                    type="button"
                                    disabled={
                                        mutation.isPending ||
                                        query.isFetching
                                    }
                                    className="rounded-xl border border-indigo-300 px-4 py-2 text-sm font-semibold text-indigo-800 disabled:opacity-50"
                                    onClick={() => performAction(item)}
                                >
                                    {mutation.isPending &&
                                    mutation.variables?.id === item.id
                                        ? "A processar..."
                                        : mixedQueueActions[item.action]}
                                </button>
                            )}
                        </article>
                    ))}

                    {query.data &&
                    (query.data.meta.last_page > 1 || page > 1) && (
                        <nav
                            aria-label="Paginação de pagamentos mistos"
                            className="flex flex-wrap items-center justify-between gap-2 text-sm"
                        >
                            <button
                                type="button"
                                disabled={
                                    page <= 1 ||
                                    query.isFetching ||
                                    mutation.isPending
                                }
                                onClick={() =>
                                    setPage(value => Math.max(1, value - 1))
                                }
                                className="rounded-lg border px-3 py-2 disabled:opacity-40"
                            >
                                Anterior
                            </button>

                            <span>
                                {page} / {query.data.meta.last_page}
                            </span>

                            <button
                                type="button"
                                disabled={
                                    page >= query.data.meta.last_page ||
                                    query.isFetching ||
                                    mutation.isPending
                                }
                                onClick={() =>
                                    setPage(value => value + 1)
                                }
                                className="rounded-lg border px-3 py-2 disabled:opacity-40"
                            >
                                Seguinte
                            </button>
                        </nav>
                    )}
                </>
            )}

            <p className="text-xs leading-relaxed text-slate-500">
                A listagem não consulta a Ifthenpay,
                não cria pagamentos e não modifica reservas.
                Todas as ações financeiras são novamente
                validadas pelo servidor.
            </p>
        </section>
    );
}

type RefundForm = {
    notes: string;
    confirmation: string;
    amount: string;
    reference: string;
    date: string;
    executed: boolean;
    cancelAttested: boolean;
};

const emptyRefundForm = (): RefundForm => ({
    notes: "",
    confirmation: "",
    amount: "",
    reference: "",
    date: "",
    executed: false,
    cancelAttested: false,
});

function refundCents(value: unknown): number | null {
    if (typeof value !== "string") return null;

    const match =
        /^(0|[1-9][0-9]{0,9})(?:[.,]([0-9]{1,2}))?$/
            .exec(value.trim());

    if (!match) return null;

    const cents =
        Number(match[1]) * 100 +
        Number((match[2] ?? "").padEnd(2, "0"));

    return cents > 0 && Number.isSafeInteger(cents)
        ? cents
        : null;
}

function validRefundRequest(payment: LatePayment): RefundRequest | null {
    const r = payment.review.refund_request;

    if (
        !r ||
        typeof r !== "object" ||
        !payment.charge ||
        !payment.tenant ||
        typeof r.id !== "string" ||
        !/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i.test(r.id) ||
        r.currency !== "EUR" ||
        payment.currency !== "EUR" ||
        !Number.isSafeInteger(r.amount_cents) ||
        r.amount_cents <= 0 ||
        r.amount_cents !== refundCents(payment.amount) ||
        r.identity?.payment_id !== payment.id ||
        r.identity?.charge_id !== payment.charge.id ||
        r.identity?.tenant_id !== payment.tenant.id ||
        typeof r.requested_date !== "string" ||
        !/^\d{4}-\d{2}-\d{2}$/.test(r.requested_date) ||
        typeof r.requested_at !== "string" ||
        !Number.isFinite(Date.parse(r.requested_at)) ||
        typeof r.requested_by_user_id !== "string" ||
        !r.requested_by_user_id ||
        typeof r.notes !== "string"
    ) {
        return null;
    }

    return r;
}

function refundPayload(
    payment: LatePayment,
    form: RefundForm,
    today: string
) {
    if (form.cancelAttested) return null;

    const confirmation = form.confirmation.trim();
    const notes = form.notes.trim();

    if (
        !payment.charge ||
        !payment.tenant ||
        payment.currency !== "EUR" ||
        payment.payment_status !== "expired" ||
        payment.charge.status !== "expired" ||
        !refundCents(payment.amount) ||
        confirmation !== payment.charge.number ||
        notes.length < 20 ||
        notes.length > 2000 ||
        payment.review.resolution != null
    ) {
        return null;
    }

    if (
        payment.review.state === "under_review" &&
        payment.review.refund_request == null
    ) {
        return {
            action: "request_refund" as const,
            confirmation,
            notes,
        };
    }

    const r = validRefundRequest(payment);
    const amount = refundCents(form.amount);
    const reference = form.reference.trim();

    if (
        payment.review.state !== "refund_requested" ||
        !r ||
        amount !== r.amount_cents ||
        !/^[A-Za-z0-9][A-Za-z0-9._\/-]{4,119}$/.test(reference) ||
        !/^\d{4}-\d{2}-\d{2}$/.test(form.date) ||
        form.date < r.requested_date ||
        form.date > today ||
        form.executed !== true
    ) {
        return null;
    }

    return {
        action: "confirm_refund" as const,
        confirmation,
        notes,
        refund_request_id: r.id,
        refund_amount_cents: amount,
        external_reference: reference,
        refund_date: form.date,
        refund_executed: true,
    };
}

function cancelRefundPayload(
    payment: LatePayment,
    form: RefundForm
) {
    const r = validRefundRequest(payment);
    const notes = form.notes.trim();
    const confirmation = form.confirmation.trim();

    if (
        !r ||
        payment.review.state !== "refund_requested" ||
        payment.review.resolution != null ||
        payment.payment_status !== "expired" ||
        payment.charge?.status !== "expired" ||
        confirmation !== payment.charge?.number ||
        notes.length < 20 ||
        notes.length > 2000 ||
        form.cancelAttested !== true ||
        form.executed ||
        form.amount.trim() ||
        form.reference.trim() ||
        form.date
    ) {
        return null;
    }

    return {
        action: "cancel_refund" as const,
        confirmation,
        notes,
        refund_request_id: r.id,
        no_transfer_started: true,
    };
}

function refundToday(): string {
    return new Intl.DateTimeFormat("sv-SE", {
        timeZone: "Europe/Lisbon",
        year: "numeric",
        month: "2-digit",
        day: "2-digit",
    }).format(new Date());
}

export default function BackofficeLatePaymentsPage() {
    const queryClient = useQueryClient();

    const [filter, setFilter] = useState("");
    const [advanceOnly, setAdvanceOnly] = useState(false);
    const [page, setPage] = useState(1);
    const [selectedId, setSelectedId] = useState<string | null>(null);
    const [notes, setNotes] = useState("");
    const [refundForm, setRefundForm] = useState(emptyRefundForm);
    const [externalReference, setExternalReference] = useState("");

    const query = useQuery({
        queryKey: ["backoffice", "late-payments", filter, advanceOnly, page],
        queryFn: async () => {
            const response = await api.get(
                "/api/backoffice/faturacao/pagamentos-tardios",
                {
                    params: {
                        state: filter || undefined,
                        advance_only: advanceOnly ? 1 : undefined,
                        page,
                        per_page: 15,
                    },
                },
            );

            return response.data as LateResponse;
        },
    });

    const selected = query.data?.data.find(
        item => item.id === selectedId
    );

    const reviewOpen =
        selected?.review.state === "under_review" &&
        selected.review.refund_request == null &&
        selected.review.resolution == null;

    const refundRequest =
        selected ? validRefundRequest(selected) : null;

    const pendingRefundPayload =
        selected
            ? refundPayload(selected, refundForm, refundToday())
            : null;

    const pendingCancelPayload =
        selected ? cancelRefundPayload(selected, refundForm) : null;

    const mutation = useMutation({
        mutationFn: async (
            action: "start_review" | "record_resolution" | "grant_credit" | "request_refund" | "confirm_refund" | "cancel_refund"
        ) => {
            if (!selected || query.isFetching || query.isError) {
                throw new Error("Atualize e selecione um pagamento.");
            }

            if (action === "cancel_refund") {
                if (!pendingCancelPayload) {
                    throw new Error("Cancelamento inválido.");
                }

                const response = await api.post(
                    `/api/backoffice/faturacao/pagamentos-tardios/${selected.id}/acao`,
                    pendingCancelPayload
                );

                return response.data.message as string;
            }

            if (action === "request_refund" || action === "confirm_refund") {
                if (
                    !pendingRefundPayload ||
                    pendingRefundPayload.action !== action
                ) {
                    throw new Error("Confirmação de reembolso inválida.");
                }

                const response = await api.post(
                    `/api/backoffice/faturacao/pagamentos-tardios/${selected.id}/acao`,
                    pendingRefundPayload
                );

                return response.data.message as string;
            }

            if (action !== "start_review" && !reviewOpen) {
                throw new Error("Regularização incompatível.");
            }

            if (action === "grant_credit") {

                if (!selected.credit_grant_eligible) {
                    throw new Error(
                        "Pagamento não elegível para crédito."
                    );
                }

                const response = await api.post(
                    `/api/backoffice/faturacao/pagamentos-tardios/${selected.id}/atribuir-credito`,
                    {
                        notes: notes.trim(),
                    }
                );

                return response.data.message as string;
            }

            const response = await api.post(
                `/api/backoffice/faturacao/pagamentos-tardios/${selected.id}/acao`,
                {
                    action,
                    notes,
                    ...(action === "record_resolution" ? {
                        resolution_type: "external_credit_declared",
                        external_reference: externalReference,
                    } : {}),
                },
            );
            return response.data.message as string;
        },
        retry: false,

        onSuccess: (_message, action) => {
            setNotes("");
            setExternalReference("");
            setRefundForm(emptyRefundForm());

            if (action === "cancel_refund") {
                setFilter("under_review");
                setPage(1);
            }

            if (
                action === "request_refund" ||
                action === "confirm_refund"
            ) {
                setFilter(
                    action === "request_refund"
                        ? "refund_requested"
                        : "resolution_recorded"
                );

                setPage(1);
            }
        },

        onSettled: async () => {
            await queryClient.invalidateQueries({
                queryKey: ["backoffice", "late-payments"],
            });

            await queryClient.invalidateQueries({
                queryKey: ["saas-credit-wallet"],
            });
        },
    });

    const verification = useMutation({
        mutationFn: async (paymentId: string) => {
            const response = await api.post(
                `/api/backoffice/faturacao/pagamentos-tardios/${paymentId}/verificar`,
                {}
            );

            return {
                id: paymentId,
                message: response.data.message as string,
                result: response.data.data as {
                    checked: number;
                    verified: number;
                    unconfirmed: number;
                    errors: number;
                },
            };
        },

        retry: false,

        onSuccess: async () => {
            await queryClient.invalidateQueries({
                queryKey: ["backoffice"],
            });
        },
    });

    const busy =
        mutation.isPending ||
        verification.isPending ||
        query.isFetching ||
        query.isError;

    function selectPayment(id: string) {
        if (mutation.isPending || verification.isPending) return;

        setRefundForm(emptyRefundForm());
        verification.reset();
        setSelectedId(id);
        setNotes("");
        setExternalReference("");
        mutation.reset();
    }

    return (
        <div className="mx-auto max-w-7xl space-y-6">
            <header>
                <p className="text-sm font-semibold text-indigo-600">
                    Gestão financeira
                </p>
                <h1 className="mt-2 text-3xl font-bold text-slate-950">
                    Regularizações de pagamentos
                </h1>
                <p className="mt-2 text-slate-600">
                    Análise de pagamentos Multibanco comunicados após a
                    expiração da referência.
                </p>
            </header>

            <PendingAdvanceQueue />

            <PendingMixedQueue />

            {mutation.data && (
                <p
                    role="status"
                    className="rounded-xl bg-emerald-50 p-4 text-sm text-emerald-800"
                >
                    {mutation.data}
                </p>
            )}

            {selected?.tenant && (
                <SaasCreditWalletPanel
                    key={selected.tenant.id}
                    tenantId={selected.tenant.id}
                    scope="backoffice"
                />
            )}

            <div className="rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm leading-6 text-amber-900">
                <div className="flex items-center gap-2 font-semibold">
                    <AlertTriangle className="h-5 w-5" />
                    Confirmação e regularização financeira
                </div>
                Verifique os pagamentos diretamente na Ifthenpay
                antes de iniciar a análise.
                A confirmação externa não altera automaticamente
                a subscrição.
                Os reembolsos e créditos efetuados fora do FrotaPro
                devem ser documentados com a respetiva referência.
            </div>

            <section className="rounded-2xl border border-slate-200 bg-white p-5">
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <label className="text-sm font-semibold text-slate-700">
                        Estado
                        <select
                            value={filter}
                            disabled={mutation.isPending || verification.isPending}
                            onChange={event => {
                                setFilter(event.target.value);
                                setPage(1);
                                setSelectedId(null);
                            }}
                            className="ml-3 rounded-xl border border-slate-300 px-3 py-2"
                        >
                            {states.map(state => (
                                <option key={state.value} value={state.value}>
                                    {state.label}
                                </option>
                            ))}
                        </select>
                    </label>

                    <label className="flex items-center gap-2 text-sm font-semibold text-slate-700">
                        <input
                            type="checkbox"
                            checked={advanceOnly}
                            disabled={mutation.isPending || verification.isPending}
                            onChange={event => {
                                setAdvanceOnly(event.target.checked);
                                setPage(1);
                                setSelectedId(null);
                                setNotes("");
                                setExternalReference("");
                            }}
                        />

                        Apenas pagamentos antecipados
                    </label>

                    <button
                        type="button"
                        onClick={() => query.refetch()}
                        className="inline-flex items-center gap-2 rounded-xl border border-slate-300 px-4 py-2 text-sm font-semibold"
                    >
                        <RefreshCcw className="h-4 w-4" />
                        Atualizar
                    </button>
                </div>

                <p className="mt-4 text-sm text-slate-500">
                    {query.data?.meta.total ?? 0} registo(s)
                </p>

                {query.isLoading ? (
                    <div className="flex justify-center py-12">
                        <LoaderCircle className="h-8 w-8 animate-spin text-indigo-600" />
                    </div>
                ) : query.isError ? (
                    <p className="py-8 text-red-600">
                        Não foi possível carregar as regularizações.
                    </p>
                ) : query.data?.data.length === 0 ? (
                    <p className="py-8 text-slate-500">
                        Não existem pagamentos neste estado.
                    </p>
                ) : (
                    <div className="mt-4 overflow-x-auto">
                        <table className="w-full text-left text-sm">
                            <thead className="border-b text-slate-500">
                                <tr>
                                    <th className="py-3 pr-3">Empresa</th>
                                    <th className="py-3 pr-3">Cobrança</th>
                                    <th className="py-3 pr-3">Valor</th>
                                    <th className="py-3 pr-3">Estado</th>
                                    <th className="py-3">Ação</th>
                                </tr>
                            </thead>
                            <tbody>
                                {query.data?.data.map(item => (
                                    <tr
                                        key={item.id}
                                        className="border-b border-slate-100"
                                    >
                                        <td className="py-4 pr-3">
                                            {item.tenant?.nome ?? "Sem empresa associada"}
                                        </td>
                                        <td className="py-4 pr-3 font-mono text-xs">
                                            {item.charge?.number}

                                            {item.charge?.advance_payment && (
                                                <p className="mt-1 font-sans font-semibold text-indigo-700">
                                                    Pagamento antecipado
                                                </p>
                                            )}
                                        </td>
                                        <td className="py-4 pr-3 font-semibold">
                                            {money(item.amount, item.currency)}
                                        </td>
                                        <td className="py-4 pr-3">
                                            {labelState(item.review.state)}
                                        </td>
                                        <td className="py-4">
                                            <button
                                                type="button"
                                                disabled={busy}
                                                onClick={() => selectPayment(item.id)}
                                                className="rounded-lg bg-indigo-50 px-3 py-2 font-semibold text-indigo-700"
                                            >
                                                Analisar
                                            </button>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}

                {query.data && query.data.meta.last_page > 1 && (
                    <div className="mt-5 flex items-center justify-between gap-3">
                        <button
                            type="button"
                            disabled={busy || page <= 1}
                            onClick={() => {
                                setPage(current => current - 1);
                                setSelectedId(null);
                            }}
                            className="rounded-lg border px-4 py-2 disabled:opacity-40"
                        >
                            Anterior
                        </button>
                        <span className="text-sm text-slate-600">
                            Página {page} de {query.data.meta.last_page}
                        </span>
                        <button
                            type="button"
                            disabled={busy || page >= query.data.meta.last_page}
                            onClick={() => {
                                setPage(current => current + 1);
                                setSelectedId(null);
                            }}
                            className="rounded-lg border px-4 py-2 disabled:opacity-40"
                        >
                            Seguinte
                        </button>
                    </div>
                )}
            </section>

            {mutation.isError && (
                <p
                    role="alert"
                    className="rounded-xl bg-red-50 p-4 text-sm text-red-700"
                >
                    {getErrorMessage(mutation.error)}
                    {" "}Consulte o estado atualizado antes de repetir.
                </p>
            )}

            {selected && (
                <section className="rounded-2xl border border-slate-200 bg-white p-6">
                    <h2 className="text-xl font-bold text-slate-950">
                        Detalhe da regularização
                    </h2>

                    {selected.charge?.advance_payment && (
                        <div className="mt-4 rounded-xl border border-indigo-200 bg-indigo-50 p-4 text-sm text-indigo-900">
                            <p className="font-semibold">
                                Pagamento antecipado
                            </p>

                            <p className="mt-2">
                                Início do período registado:
                                {" "}
                                {formatDate(selected.charge.period_start)}
                            </p>

                            <p>
                                Fim do período registado:
                                {" "}
                                {formatDate(selected.charge.period_end)}
                            </p>

                            <p className="mt-2">
                                Estas datas não comprovam a atribuição
                                de um período de acesso.
                                A resolução é exclusivamente declarativa.
                            </p>
                        </div>
                    )}

                    <dl className="mt-5 grid gap-4 sm:grid-cols-2">
                        <div>
                            <dt className="text-sm text-slate-500">Empresa</dt>
                            <dd className="font-semibold">
                                {selected.tenant?.nome ?? "—"}
                            </dd>
                        </div>
                        <div>
                            <dt className="text-sm text-slate-500">Referência</dt>
                            <dd className="font-mono">
                                {selected.entity} / {selected.reference}
                            </dd>
                        </div>
                        <div>
                            <dt className="text-sm text-slate-500">Montante</dt>
                            <dd className="font-semibold">
                                {money(selected.amount, selected.currency)}
                            </dd>
                        </div>
                        <div>
                            <dt className="text-sm text-slate-500">Vencimento</dt>
                            <dd>{formatDate(selected.expires_at)}</dd>
                        </div>
                        <div>
                            <dt className="text-sm text-slate-500">Estado da análise</dt>
                            <dd>{labelState(selected.review.state)}</dd>
                        </div>
                        <div>
                            <dt className="text-sm text-slate-500">Confirmação externa</dt>
                            <dd>{formatDate(selected.review.verified_at)}</dd>
                        </div>
                    </dl>

                    {selected.review.state === "reported" && (
                        <div className="mt-5 rounded-xl border border-slate-200 p-4">
                            <h3 className="font-semibold text-slate-900">
                                Verificação na Ifthenpay
                            </h3>

                            <p className="mt-2 text-sm text-slate-600">
                                Consulte a existência do pagamento
                                e confirme a correspondência com
                                a referência e o montante registados.
                            </p>

                            <button
                                type="button"
                                className="mt-4 inline-flex items-center gap-2 rounded-xl bg-indigo-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50"
                                disabled={
                                    verification.isPending ||
                                    mutation.isPending
                                }
                                onClick={() => {
                                    verification.mutate(selected.id);
                                }}
                            >
                                <RefreshCcw
                                    className={
                                        verification.isPending
                                            ? "h-4 w-4 animate-spin"
                                            : "h-4 w-4"
                                    }
                                />

                                {verification.isPending
                                    ? "A verificar pagamento..."
                                    : "Verificar pagamento na Ifthenpay"}
                            </button>
                        </div>
                    )}

                    {verification.data?.id === selected.id && (
                        <div
                            role="status"
                            className={
                                verification.data.result.verified === 1
                                    ? "mt-4 rounded-xl bg-emerald-50 p-4 text-sm text-emerald-800"
                                    : "mt-4 rounded-xl bg-amber-50 p-4 text-sm text-amber-800"
                            }
                        >
                            <p className="font-semibold">
                                {verification.data.message}
                            </p>

                            <p className="mt-2">
                                Verificados:
                                {" "}
                                {verification.data.result.verified}
                                {" · "}
                                Não confirmados:
                                {" "}
                                {verification.data.result.unconfirmed}
                                {" · "}
                                Erros:
                                {" "}
                                {verification.data.result.errors}
                            </p>
                        </div>
                    )}

                    {verification.isError &&
                        verification.variables === selected.id && (
                            <p
                                role="alert"
                                className="mt-4 rounded-xl bg-red-50 p-4 text-sm text-red-700"
                            >
                                {getErrorMessage(verification.error)}
                            </p>
                        )}

                    {selected.review.refund_request && (
                        <div className="mt-5 space-y-2 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm">
                            <h3 className="font-semibold">
                                Pedido de reembolso
                            </h3>

                            {refundRequest ? (
                                <>
                                    <p>
                                        Montante monetário:{" "}
                                        <strong>
                                            {money(
                                                String(refundRequest.amount_cents / 100),
                                                "EUR"
                                            )}
                                        </strong>
                                    </p>

                                    <p>
                                        Pedido em: {formatDate(refundRequest.requested_at)}
                                    </p>

                                    <p className="break-all">
                                        Registado por: {refundRequest.requested_by_user_id}
                                    </p>

                                    <p>{refundRequest.notes}</p>
                                </>
                            ) : (
                                <p role="alert">
                                    Pedido inconsistente. Não prossiga com a devolução.
                                </p>
                            )}

                            {selected.review.state === "refund_requested" && (
                                <p className="font-medium">
                                    Aguarda declaração da devolução externa.
                                    O FrotaPro não executa transferências.
                                </p>
                            )}
                        </div>
                    )}

                    {(reviewOpen || selected.review.state === "refund_requested") && (
                        <fieldset
                            disabled={busy}
                            className="mt-6 space-y-4 rounded-xl border border-indigo-200 p-4 disabled:opacity-70"
                        >
                            <legend className="px-2 font-semibold text-indigo-900">
                                {reviewOpen
                                    ? "Solicitar reembolso"
                                    : "Documentar devolução realizada"}
                            </legend>

                            <p className="text-sm text-slate-700">
                                {reviewOpen
                                    ? "Será consultado novamente o recebimento na Ifthenpay. O pedido bloqueia a atribuição de crédito."
                                    : "Confirme apenas depois de conferir o comprovativo da devolução efetivamente executada fora do FrotaPro."}
                            </p>

                            <p className="text-sm">
                                Montante monetário registado:{" "}
                                <strong>
                                    {money(selected.amount, selected.currency)}
                                </strong>
                            </p>

                            <label className="block text-sm font-semibold">
                                Justificação (mínimo 20 caracteres)

                                <textarea
                                    rows={3}
                                    maxLength={2000}
                                    value={refundForm.notes}
                                    onChange={e =>
                                        setRefundForm(f => ({
                                            ...f,
                                            notes: e.target.value,
                                        }))
                                    }
                                    className="mt-2 w-full rounded-lg border p-3"
                                />
                            </label>

                            <label className="block text-sm font-semibold">
                                Digite o número da cobrança:{" "}
                                {selected.charge?.number ?? "—"}

                                <input
                                    value={refundForm.confirmation}
                                    maxLength={50}
                                    autoComplete="off"
                                    onChange={e =>
                                        setRefundForm(f => ({
                                            ...f,
                                            confirmation: e.target.value,
                                        }))
                                    }
                                    className="mt-2 w-full rounded-lg border p-3"
                                />
                            </label>

                            {!reviewOpen && (
                                <>
                                    <div className="grid gap-3 sm:grid-cols-2">

                                        <label className="block text-sm font-semibold">
                                            Montante efetivamente devolvido (EUR)

                                            <input
                                                inputMode="decimal"
                                                value={refundForm.amount}
                                                maxLength={13}
                                                onChange={e =>
                                                    setRefundForm(f => ({
                                                        ...f,
                                                        amount: e.target.value,
                                                    }))
                                                }
                                                className="mt-2 w-full rounded-lg border p-3"
                                            />
                                        </label>

                                        <label className="block text-sm font-semibold">
                                            Data da devolução

                                            <input
                                                type="date"
                                                value={refundForm.date}
                                                min={refundRequest?.requested_date}
                                                max={refundToday()}
                                                onChange={e =>
                                                    setRefundForm(f => ({
                                                        ...f,
                                                        date: e.target.value,
                                                    }))
                                                }
                                                className="mt-2 w-full rounded-lg border p-3"
                                            />
                                        </label>
                                    </div>

                                    <label className="block text-sm font-semibold">
                                        Identificador do comprovativo externo

                                        <input
                                            value={refundForm.reference}
                                            maxLength={120}
                                            autoComplete="off"
                                            onChange={e =>
                                                setRefundForm(f => ({
                                                    ...f,
                                                    reference: e.target.value,
                                                }))
                                            }
                                            className="mt-2 w-full rounded-lg border p-3"
                                        />
                                    </label>

                                    <label className="flex items-start gap-2 text-sm">
                                        <input
                                            type="checkbox"
                                            checked={refundForm.executed}
                                            onChange={e =>
                                                setRefundForm(f => ({
                                                    ...f,
                                                    executed: e.target.checked,
                                                }))
                                            }
                                        />

                                        Declaro que conferi o comprovativo e que
                                        a devolução foi efetivamente realizada.
                                    </label>
                                </>
                            )}

                            {!reviewOpen && refundRequest && (
                                <div className="space-y-3 rounded-lg border border-amber-300 p-3">
                                    <h4 className="font-semibold">
                                        Cancelar pedido sem devolução
                                    </h4>

                                    <p className="text-sm">
                                        Não cancele se houver transferência iniciada,
                                        pendente, executada ou de estado desconhecido.
                                        Limpe os campos de execução externa antes de cancelar.
                                    </p>

                                    <label className="flex items-start gap-2 text-sm">
                                        <input
                                            type="checkbox"
                                            checked={refundForm.cancelAttested}
                                            onChange={e =>
                                                setRefundForm(f => ({
                                                    ...f,
                                                    cancelAttested: e.target.checked,
                                                }))
                                            }
                                        />

                                        Declaro que nenhuma devolução foi iniciada,
                                        está pendente ou foi executada.
                                        A análise pode ser reaberta.
                                    </label>

                                    <button
                                        type="button"
                                        disabled={busy || !pendingCancelPayload}
                                        onClick={() => {
                                            if (
                                                pendingCancelPayload &&
                                                window.confirm(
                                                    "Cancelar o pedido e reabrir a análise, sem alterar valores?"
                                                )
                                            ) {
                                                mutation.mutate("cancel_refund");
                                            }
                                        }}
                                        className="rounded-lg border border-amber-700 px-3 py-2 text-sm font-semibold disabled:opacity-50"
                                    >
                                        Cancelar pedido de reembolso
                                    </button>
                                </div>
                            )}

                            <button
                                type="button"
                                disabled={busy || !pendingRefundPayload}
                                onClick={() => {
                                    if (
                                        pendingRefundPayload &&
                                        window.confirm(
                                            reviewOpen
                                                ? "Registar pedido de reembolso sem executar transferência?"
                                                : "Registar definitivamente a declaração de devolução externa?"
                                        )
                                    ) {
                                        mutation.mutate(
                                            pendingRefundPayload.action
                                        );
                                    }
                                }}
                                className="rounded-xl bg-indigo-700 px-4 py-3 text-sm font-semibold text-white disabled:opacity-50"
                            >
                                {reviewOpen
                                    ? "Registar pedido de reembolso"
                                    : "Registar execução externa"}
                            </button>
                        </fieldset>
                    )}

                    {selected.review.resolution && (
                        <div className="mt-6 rounded-xl bg-emerald-50 p-4 text-sm text-emerald-900">
                            <div className="flex items-center gap-2 font-semibold">
                                <CheckCircle2 className="h-5 w-5" />
                                {selected.review.resolution.type === "internal_credit_granted"
                                    ? "Crédito interno atribuído"
                                    : selected.review.resolution.type === "external_refund_execution_declared"
                                        ? "Devolução declarada administrativamente"
                                        : selected.review.resolution.type === "external_refund_declared"
                                            ? "Declaração histórica de reembolso"
                                            : "Resolução declarada"}
                            </div>
                            <p className="mt-2">
                                Referência: {selected.review.resolution.external_reference}
                            </p>
                            <p className="mt-1">
                                {selected.review.resolution.notes}
                            </p>

                            {selected.review.resolution.type === "external_refund_execution_declared" && (
                                <div className="mt-2 space-y-1">
                                    <p>
                                        Montante declarado:{" "}
                                        {selected.review.resolution.currency === "EUR" &&
                                        Number.isSafeInteger(selected.review.resolution.amount_cents) &&
                                        (selected.review.resolution.amount_cents ?? 0) > 0
                                            ? money(
                                                String(selected.review.resolution.amount_cents! / 100),
                                                "EUR"
                                            )
                                            : "—"}
                                    </p>

                                    <p>
                                        Data da devolução:{" "}
                                        {selected.review.resolution.refund_date ?? "—"}
                                    </p>

                                    <p>
                                        Registo: {formatDate(selected.review.resolution.recorded_at)}
                                    </p>

                                    <p className="break-all">
                                        Autoria: {selected.review.resolution.recorded_by_user_id ?? "—"}
                                    </p>

                                    <p>
                                        Sem confirmação independente da devolução
                                        pela instituição financeira.
                                    </p>
                                </div>
                            )}
                        </div>
                    )}

                    {selected.review.events && selected.review.events.length > 0 && (
                        <div className="mt-6">
                            <h3 className="font-semibold">Histórico da análise</h3>
                            <div className="mt-3 space-y-3">
                                {selected.review.events.map((event, index) => (
                                    <div
                                        key={`${event.at}-${index}`}
                                        className="rounded-xl bg-slate-50 p-4 text-sm"
                                    >
                                        <p className="font-semibold">
                                            {event.action === "request_refund"
                                                ? "Pedido de reembolso"
                                                : event.action === "confirm_refund"
                                                    ? "Execução externa declarada"
                                                                                                        : event.action === "cancel_refund"
                                                        ? "Pedido cancelado sem devolução declarada"
                                                        : event.action}
                                            {" · "}{formatDate(event.at)}
                                        </p>
                                        <p className="mt-1 text-slate-600">
                                            {event.notes}
                                        </p>

                                        <p className="break-all text-xs text-slate-500">
                                            Autoria: {event.by_user_id}
                                        </p>
                                    </div>
                                ))}
                            </div>
                        </div>
                    )}

                    {(
                        selected.review.state === "verified_for_manual_review" ||
                        reviewOpen
                    ) && (
                        <div className="mt-6 space-y-4 border-t pt-6">
                            <label className="block text-sm font-semibold">
                                Justificação obrigatória
                                <textarea
                                    value={notes}
                                    onChange={event => setNotes(event.target.value)}
                                    rows={4}
                                    maxLength={2000}
                                    className="mt-2 w-full rounded-xl border border-slate-300 p-3"
                                    placeholder="Documente a análise e as evidências utilizadas, sem incluir dados bancários sensíveis."
                                />
                            </label>

                            {reviewOpen &&
                                selected.credit_grant_eligible && (
                                    <div className="rounded-xl border border-emerald-200 bg-emerald-50 p-4 space-y-3">
                                        <h3 className="font-semibold text-emerald-950">
                                            Crédito comercial interno
                                        </h3>

                                        <p className="text-sm text-emerald-900">
                                            Montante do crédito:
                                            {" "}
                                            <strong>
                                                {money(
                                                    selected.amount,
                                                    selected.currency
                                                )}
                                            </strong>
                                        </p>

                                        <p className="text-sm text-emerald-900">
                                            O pagamento será novamente
                                            verificado na Ifthenpay.
                                            O crédito pertence exclusivamente
                                            à empresa associada.
                                        </p>

                                        <button
                                            type="button"
                                            disabled={
                                                busy ||
                                                notes.trim().length < 20
                                            }
                                            onClick={() => {
                                                if (window.confirm(
                                                    `Confirma a atribuição de ${money(selected.amount, selected.currency)} em crédito comercial, após nova verificação externa?`
                                                )) {
                                                    mutation.mutate(
                                                        "grant_credit"
                                                    );
                                                }
                                            }}
                                            className="rounded-xl bg-emerald-700 px-5 py-3 text-sm font-semibold text-white disabled:opacity-50"
                                        >
                                            {mutation.isPending &&
                                                mutation.variables === "grant_credit"
                                                ? "A verificar e atribuir..."
                                                : "Atribuir crédito interno"}
                                        </button>
                                    </div>
                                )}

                            {reviewOpen && (
                                <div className="grid gap-4 sm:grid-cols-2">
                                    <p className="text-sm font-semibold">
                                        Crédito externo declarado
                                        (não é crédito da carteira FrotaPro).
                                    </p>
                                    <label className="block text-sm font-semibold">
                                        Referência externa
                                        <input
                                            value={externalReference}
                                            onChange={event => setExternalReference(event.target.value)}
                                            maxLength={120}
                                            className="mt-2 w-full rounded-xl border border-slate-300 p-3"
                                            placeholder="Identificador do comprovativo"
                                        />
                                    </label>
                                </div>
                            )}

                            <button
                                type="button"
                                disabled={
                                    busy ||
                                    notes.trim().length < 20 ||
                                    (
                                        selected.review.state === "under_review" &&
                                        externalReference.trim().length === 0
                                    )
                                }
                                onClick={() => mutation.mutate(
                                    selected.review.state === "verified_for_manual_review"
                                        ? "start_review"
                                        : "record_resolution"
                                )}
                                className="rounded-xl bg-indigo-600 px-5 py-3 font-semibold text-white disabled:opacity-50"
                            >
                                {mutation.isPending
                                    ? "A guardar..."
                                    : selected.review.state === "verified_for_manual_review"
                                        ? "Iniciar análise"
                                        : "Documentar resolução externa"}
                            </button>

                        </div>
                    )}
                </section>
            )}
        </div>
    );
}
