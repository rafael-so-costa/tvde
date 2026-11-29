import { useState } from "react";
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
        resolution?: {
            type: string;
            external_reference: string;
            notes: string;
            recorded_at: string;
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

export default function BackofficeLatePaymentsPage() {
    const queryClient = useQueryClient();

    const [filter, setFilter] = useState("");
    const [advanceOnly, setAdvanceOnly] = useState(false);
    const [page, setPage] = useState(1);
    const [selectedId, setSelectedId] = useState<string | null>(null);
    const [notes, setNotes] = useState("");
    const [resolutionType, setResolutionType] = useState(
        "external_refund_declared"
    );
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

    const mutation = useMutation({
        mutationFn: async (
            action: "start_review" | "record_resolution" | "grant_credit"
        ) => {
            if (!selected) {
                throw new Error("Selecione um pagamento.");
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

            await api.post(
                `/api/backoffice/faturacao/pagamentos-tardios/${selected.id}/acao`,
                {
                    action,
                    notes,
                    ...(action === "record_resolution" ? {
                        resolution_type: resolutionType,
                        external_reference: externalReference,
                    } : {}),
                },
            );
        },
        onSuccess: async () => {
            setNotes("");
            setExternalReference("");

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

    function selectPayment(id: string) {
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
                            disabled={mutation.isPending}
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
                            disabled={page <= 1}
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
                            disabled={page >= query.data.meta.last_page}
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

                    {selected.review.resolution && (
                        <div className="mt-6 rounded-xl bg-emerald-50 p-4 text-sm text-emerald-900">
                            <div className="flex items-center gap-2 font-semibold">
                                <CheckCircle2 className="h-5 w-5" />
                                {selected.review.resolution.type === "internal_credit_granted"
                                    ? "Crédito interno atribuído"
                                    : "Resolução declarada"}
                            </div>
                            <p className="mt-2">
                                Referência: {selected.review.resolution.external_reference}
                            </p>
                            <p className="mt-1">
                                {selected.review.resolution.notes}
                            </p>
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
                                            {event.action} · {formatDate(event.at)}
                                        </p>
                                        <p className="mt-1 text-slate-600">
                                            {event.notes}
                                        </p>
                                    </div>
                                ))}
                            </div>
                        </div>
                    )}

                    {(
                        selected.review.state === "verified_for_manual_review" ||
                        selected.review.state === "under_review"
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

                            {selected.review.state === "under_review" &&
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
                                                mutation.isPending ||
                                                verification.isPending ||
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

                            {selected.review.state === "under_review" && (
                                <div className="grid gap-4 sm:grid-cols-2">
                                    <label className="block text-sm font-semibold">
                                        Tipo de resolução
                                        <select
                                            value={resolutionType}
                                            onChange={event => setResolutionType(event.target.value)}
                                            className="mt-2 w-full rounded-xl border border-slate-300 p-3"
                                        >
                                            <option value="external_refund_declared">
                                                Reembolso externo declarado
                                            </option>
                                            <option value="external_credit_declared">
                                                Crédito externo declarado
                                            </option>
                                        </select>
                                    </label>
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
                                    mutation.isPending ||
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

                            {mutation.isError && (
                                <p className="text-sm text-red-600">
                                    {getErrorMessage(mutation.error)}
                                </p>
                            )}
                        </div>
                    )}
                </section>
            )}
        </div>
    );
}