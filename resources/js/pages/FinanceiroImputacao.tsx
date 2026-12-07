import { useEffect, useRef, useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import api from "../lib/api";

type Empresa = {
    id: string;
    nome_empresa: string;
    ativo: boolean;
    tipos_contrato_encontrados: string[];
};

type Imputacao = {
    id: string;
    empresa_id: string;
    motivo: string;
};

type Contexto = {
    item_id: string;
    data_referencia: string;
    estado_semana: string;
    editavel: boolean;
    empresas: Empresa[];
    imputacao: Imputacao | null;
    confirmacao_manual_obrigatoria: boolean;
};

type Dados = {
    empresa_id: string;
    motivo: string;
};

function mensagemErro(error: unknown): string {
    const status = (
        error as { response?: { status?: number } } | null
    )?.response?.status;

    if (status === 503)
        return "Imputação financeira temporariamente indisponível.";

    if (status === 403 || status === 401)
        return "Não tem autorização para esta operação.";

    if (status === 404)
        return "Movimento ou empresa indisponível.";

    if (status === 422)
        return "A atribuição foi rejeitada. Verifique a empresa, o motivo e o estado do movimento.";

    return "Não foi possível concluir a operação. Pode tentar novamente.";
}

export default function FinanceiroImputacao({
    tenantId, itemId, descricao, valor, canEdit, onClose,
}: {
    tenantId: string;
    itemId: string;
    descricao: string;
    valor: string;
    canEdit: boolean;
    onClose: () => void;
}) {
    const dialog = useRef<HTMLDialogElement>(null);
    const emEnvio = useRef(false);

    const client = useQueryClient();

    const key = [
        "financeiro-imputacao", tenantId, itemId
    ] as const;

    const url = `/api/financeiro/itens/${encodeURIComponent(itemId)}/imputacao`;

    const [draft, setDraft] = useState<Dados | null>(null);
    const [confirmado, setConfirmado] = useState(false);

    const contexto = useQuery({
        queryKey: key,
        retry: false,
        gcTime: 0,
        refetchOnMount: "always",
        refetchOnWindowFocus: false,

        queryFn: async ({ signal }): Promise<Contexto> => {
            const { data } = await api.get(url, { signal });
            const c = data.data as Contexto;

            if (
                !c ||
                c.item_id !== itemId ||
                !Array.isArray(c.empresas) ||
                c.confirmacao_manual_obrigatoria !== true ||
                typeof c.editavel !== "boolean"
            ) {
                throw new Error("Contexto inválido.");
            }

            return c;
        },
    });

    const c = contexto.data;
    const atual = c?.imputacao;

    const dados = draft ?? {
        empresa_id: atual?.empresa_id ?? "",
        motivo: atual?.motivo ?? "",
    };

    const empresa = c?.empresas.find(
        e => e.id === dados.empresa_id
    );

    const podeEditar =
        canEdit &&
        c?.editavel === true &&
        !contexto.isError;

    const guardar = useMutation({
        retry: false,

        mutationFn: async (payload: Dados): Promise<Imputacao> => {
            const { data } = await api.patch(url, payload);
            const r = data.data as Imputacao;

            if (
                !r ||
                r.empresa_id !== payload.empresa_id ||
                r.motivo !== payload.motivo ||
                !r.id
            ) {
                throw new Error("Resposta inválida.");
            }

            return r;
        },

        onSuccess: r => {
            client.setQueryData<Contexto>(
                key,
                old => old ? { ...old, imputacao: r } : old
            );

            setDraft(null);
            setConfirmado(true);
        },

        onSettled: () => {
            emEnvio.current = false;
        },
    });

    const podeGuardar =
        podeEditar &&
        empresa?.ativo === true &&
        dados.motivo.trim().length > 0 &&
        dados.motivo.trim().length <= 2000 &&
        !guardar.isPending &&
        !contexto.isFetching;

    useEffect(() => {
        const el = dialog.current;

        if (el && !el.open) el.showModal();

        return () => {
            if (el?.open) el.close();
        };
    }, []);

    const inputClass =
        "mt-1 block w-full min-w-0 rounded-lg border border-slate-300 p-2 text-sm";

    return (
        <dialog
            ref={dialog}
            aria-label="Empresa do lançamento"
            data-testid="fin-imputacao"
            className="m-auto w-11/12 max-w-xl max-h-[90vh] overflow-y-auto rounded-xl bg-white p-4 sm:p-6 backdrop:bg-slate-950/50"
            onCancel={e => {
                e.preventDefault();
                if (!emEnvio.current) onClose();
            }}
        >
            <div className="space-y-4 min-w-0">

                <div className="flex flex-wrap items-start justify-between gap-2">
                    <h2 className="font-bold text-lg">
                        Empresa do lançamento
                    </h2>

                    <button
                        type="button"
                        disabled={guardar.isPending}
                        onClick={() => {
                            if (!emEnvio.current) onClose();
                        }}
                        className="rounded-lg border px-3 py-2 text-sm"
                    >
                        Fechar imputação
                    </button>
                </div>

                <p className="break-words text-sm">
                    {descricao || "Lançamento financeiro"} · {valor.replace(".", ",")} €
                </p>

                {contexto.isPending && (
                    <p>A consultar empresas...</p>
                )}

                {contexto.isError && (
                    <div role="alert" className="space-y-2 text-red-700">
                        <p>{mensagemErro(contexto.error)}</p>

                        <button
                            type="button"
                            disabled={contexto.isFetching}
                            onClick={() => void contexto.refetch()}
                            className="rounded-lg border px-3 py-2"
                        >
                            Repetir consulta
                        </button>
                    </div>
                )}

                {c && !contexto.isError && (
                    <>
                        <p className="text-sm text-slate-600">
                            Data de referência: {c.data_referencia}
                        </p>

                        <div
                            className="rounded-lg bg-slate-100 p-3 break-words"
                            data-testid="fin-imputacao-atual"
                        >
                            <p className="text-sm font-medium">
                                Empresa atribuída
                            </p>

                            <p>
                                {atual
                                    ? c.empresas.find(
                                        e => e.id === atual.empresa_id
                                    )?.nome_empresa ?? atual.empresa_id
                                    : "Sem empresa atribuída"}
                            </p>

                            {atual && (
                                <p className="text-sm">{atual.motivo}</p>
                            )}
                        </div>

                        <p className="text-sm text-slate-600">
                            As relações contratuais são indicativas.
                            Confirme a responsabilidade financeira antes de guardar.
                        </p>

                        {!podeEditar && (
                            <p className="text-sm">Apenas consulta.</p>
                        )}

                        {podeEditar && (
                            <form
                                className="space-y-3"
                                onSubmit={e => {
                                    e.preventDefault();

                                    if (!podeGuardar || emEnvio.current)
                                        return;

                                    emEnvio.current = true;
                                    setConfirmado(false);

                                    guardar.mutate({
                                        empresa_id: dados.empresa_id,
                                        motivo: dados.motivo.trim(),
                                    });
                                }}
                            >
                                <fieldset
                                    disabled={guardar.isPending || contexto.isFetching}
                                    className="min-w-0 space-y-3"
                                >
                                    <label
                                        className="block text-sm font-medium"
                                        htmlFor="fin-imputacao-empresa"
                                    >
                                        Empresa responsável
                                    </label>

                                    <select
                                        id="fin-imputacao-empresa"
                                        className={inputClass}
                                        required
                                        value={dados.empresa_id}
                                        onChange={e => {
                                            setDraft({
                                                empresa_id: e.target.value,
                                                motivo: "",
                                            });

                                            setConfirmado(false);
                                            guardar.reset();
                                        }}
                                    >
                                        <option value="">
                                            Selecione uma empresa
                                        </option>

                                        {c.empresas.map(e => (
                                            <option
                                                key={e.id}
                                                value={e.id}
                                                disabled={!e.ativo}
                                            >
                                                {e.nome_empresa}
                                                {!e.ativo
                                                    ? " (inativa)"
                                                    : e.tipos_contrato_encontrados.length
                                                        ? " (relação contratual)"
                                                        : " (sem contrato encontrado)"}
                                            </option>
                                        ))}
                                    </select>

                                    {empresa && (
                                        <p
                                            className="break-words text-sm"
                                            data-testid="fin-imputacao-evidencia"
                                        >
                                            {empresa.tipos_contrato_encontrados.length
                                                ? `Tipos de contrato encontrados: ${empresa.tipos_contrato_encontrados.join(", ")}`
                                                : "Sem relação contratual encontrada. Confirme com documentação complementar."}
                                        </p>
                                    )}

                                    <label
                                        className="block text-sm font-medium"
                                        htmlFor="fin-imputacao-motivo"
                                    >
                                        Motivo da atribuição
                                    </label>

                                    <textarea
                                        id="fin-imputacao-motivo"
                                        className={inputClass}
                                        required
                                        maxLength={2000}
                                        rows={3}
                                        value={dados.motivo}
                                        onChange={e => {
                                            setDraft({
                                                ...dados,
                                                motivo: e.target.value,
                                            });

                                            setConfirmado(false);
                                            guardar.reset();
                                        }}
                                    />
                                </fieldset>

                                <button
                                    type="submit"
                                    disabled={!podeGuardar}
                                    className="rounded-lg bg-indigo-600 px-4 py-2 text-white disabled:opacity-50"
                                >
                                    {guardar.isPending
                                        ? "A guardar..."
                                        : "Confirmar empresa"}
                                </button>
                            </form>
                        )}

                        {guardar.isError && (
                            <p role="alert" className="text-sm text-red-700">
                                {mensagemErro(guardar.error)}
                            </p>
                        )}

                        {confirmado && (
                            <p role="status" className="text-sm text-green-700">
                                Empresa atribuída com sucesso.
                            </p>
                        )}
                    </>
                )}
            </div>
        </dialog>
    );
}
