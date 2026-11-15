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

export default function BackofficeLatePaymentsPage() {
    const queryClient = useQueryClient();

    const [filter, setFilter] = useState("");
    const [page, setPage] = useState(1);
    const [selectedId, setSelectedId] = useState<string | null>(null);
    const [notes, setNotes] = useState("");
    const [resolutionType, setResolutionType] = useState(
        "external_refund_declared"
    );
    const [externalReference, setExternalReference] = useState("");

    const query = useQuery({
        queryKey: ["backoffice", "late-payments", filter, page],
        queryFn: async () => {
            const response = await api.get(
                "/api/backoffice/faturacao/pagamentos-tardios",
                {
                    params: {
                        state: filter || undefined,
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
        mutationFn: async (action: "start_review" | "record_resolution") => {
            if (!selected) {
                throw new Error("Selecione um pagamento.");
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
        },
    });

    function selectPayment(id: string) {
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

            <div className="rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm leading-6 text-amber-900">
                <div className="flex items-center gap-2 font-semibold">
                    <AlertTriangle className="h-5 w-5" />
                    Gestão declarativa
                </div>
                O registo de uma resolução não executa reembolsos nem
                cria créditos automaticamente. Confirme a operação
                financeira e conserve a respetiva referência externa.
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

                    {selected.review.resolution && (
                        <div className="mt-6 rounded-xl bg-emerald-50 p-4 text-sm text-emerald-900">
                            <div className="flex items-center gap-2 font-semibold">
                                <CheckCircle2 className="h-5 w-5" />
                                Resolução declarada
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