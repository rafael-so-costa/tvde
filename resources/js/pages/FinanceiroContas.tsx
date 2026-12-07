import { useState } from "react";
import { useQuery, useMutation, useQueryClient } from "@tanstack/react-query";
import api from "../lib/api";

type Empresa = { id: string; nome_empresa: string; ativo: boolean };

type Conta = {
    id: string; empresa_id: string | null; nome: string; tipo: string;
    moeda: string; saldo_inicial: string; ativo: boolean; tem_pagamentos: boolean;
};

type NovaConta = {
    empresa_id: string; nome: string; tipo: string; saldo_inicial: string;
};

type Alteracao = { nome?: string; ativo?: boolean };

type Operacao =
    | { tipo: "criar"; dados: NovaConta }
    | { tipo: "editar"; id: string; dados: Alteracao };

type Editor = {
    original: Conta | null;
    empresa: string;
    nome: string;
    tipo: string;
    saldo: string;
    ativo: boolean;
};

const tipos: Record<string, string> = {
    banco: "Banco", caixa: "Caixa", outro: "Outro",
};

const campo = "mt-1 block w-full min-w-0 rounded-lg border border-slate-200 bg-white p-2 text-sm";
const botao = "rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-medium disabled:opacity-50";
const principal = "rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50";

function erroConta(error: unknown): string {
    const e = error as { response?: { status?: number } } | undefined;

    switch (e?.response?.status) {
        case 401: return "A sessão terminou. Volte a iniciar sessão.";
        case 403: return "Não tem permissão para esta operação.";
        case 404: return "A conta ou empresa já não está disponível.";
        case 422: return "Dados inválidos ou nome duplicado. Verifique a empresa, o nome e os valores.";
        case 503: return "Gestão de contas temporariamente indisponível. A configuração financeira pode estar pendente.";
        default: return "Não foi possível concluir a operação. Tente novamente.";
    }
}

function saldoInicial(valor: string, moeda: string): string {

    if (
        typeof valor !== "string" ||
        !/^-?\d{1,13}(\.\d{1,2})?$/.test(valor)
    ) return "Consultar";

    const negativo = valor.startsWith("-");
    const [a, b = ""] = (negativo ? valor.slice(1) : valor).split(".");
    const n = BigInt(a) * 100n + BigInt(b.padEnd(2, "0"));

    return `${negativo && n !== 0n ? "-" : ""}${(n / 100n).toLocaleString("pt-PT")},${String(n % 100n).padStart(2, "0")} ${moeda === "EUR" ? "€" : moeda}`;
}

export default function FinanceiroContas({
    tenantId, canWrite,
}: {
    tenantId: string;
    canWrite: boolean;
}) {
    const client = useQueryClient();
    const key = ["financeiro-contas", tenantId];

    const [empresaFiltro, setEmpresaFiltro] = useState("");
    const [estadoFiltro, setEstadoFiltro] = useState("todas");
    const [editor, setEditor] = useState<Editor | null>(null);
    const [erro, setErro] = useState("");
    const [aviso, setAviso] = useState("");

    const dados = useQuery({
        queryKey: key,
        retry: false,

        queryFn: async ({ signal }) => {
            const [contas, empresas] = await Promise.all([
                api.get<{ data: Conta[] }>("/api/financeiro/contas", { signal }),
                api.get<{ data: Empresa[] }>("/api/financeiro/contas/empresas", { signal }),
            ]);

            return {
                contas: contas.data.data,
                empresas: empresas.data.data,
            };
        },
    });

    const empresas = dados.data?.empresas ?? [];

    const nomeEmpresa = (id: string | null) =>
        id === null
            ? "Sem empresa atribuída"
            : empresas.find(e => e.id === id)?.nome_empresa ?? "Empresa indisponível";

    const contas = (dados.data?.contas ?? []).filter(c =>
        (
            empresaFiltro === "" ||
            (
                empresaFiltro === "sem-empresa"
                    ? c.empresa_id === null
                    : c.empresa_id === empresaFiltro
            )
        ) &&
        (
            estadoFiltro === "todas" ||
            c.ativo === (estadoFiltro === "ativas")
        )
    );

    const salvar = useMutation({
        retry: false,

        mutationFn: async (op: Operacao) => {
            if (op.tipo === "criar") {
                await api.post("/api/financeiro/contas", op.dados);
            } else {
                await api.patch(`/api/financeiro/contas/${op.id}`, op.dados);
            }
        },

        onSuccess: async () => {
            setEditor(null);
            setErro("");
            setAviso("Conta guardada.");

            await client.invalidateQueries({
                queryKey: key,
                exact: true,
            });
        },

        onError: error => setErro(erroConta(error)),
    });

    const busy = salvar.isPending;
    const podeCriar = canWrite && dados.isSuccess && empresas.some(e => e.ativo);

    function abrir(c: Conta | null) {

        setErro("");
        setAviso("");

        setEditor(c ? {
            original: c,
            empresa: c.empresa_id ?? "",
            nome: c.nome,
            tipo: c.tipo,
            saldo: c.saldo_inicial,
            ativo: c.ativo,
        } : {
            original: null,
            empresa: "",
            nome: "",
            tipo: "banco",
            saldo: "0,00",
            ativo: true,
        });
    }

    function guardar() {

        if (!editor || !canWrite || !dados.isSuccess || busy) return;

        setErro("");
        setAviso("");

        const nome = editor.nome.trim();

        if (!nome || nome.length > 120) {
            setErro("Indique um nome válido.");
            return;
        }

        if (editor.original) {

            const mudancas: Alteracao = {};

            if (nome !== editor.original.nome) {
                mudancas.nome = nome;
            }

            if (editor.ativo !== editor.original.ativo) {
                mudancas.ativo = editor.ativo;
            }

            if (!Object.keys(mudancas).length) {
                setEditor(null);
                return;
            }

            if (
                mudancas.ativo === true &&
                !empresas.some(e => e.id === editor.empresa && e.ativo)
            ) {
                setErro("A empresa responsável está inativa ou indisponível.");
                return;
            }

            salvar.mutate({
                tipo: "editar",
                id: editor.original.id,
                dados: mudancas,
            });

        } else {

            const saldo = editor.saldo.trim().replace(",", ".");

            if (!empresas.some(e => e.id === editor.empresa && e.ativo)) {
                setErro("Selecione uma empresa ativa.");
                return;
            }

            if (!/^-?\d{1,13}(\.\d{1,2})?$/.test(saldo)) {
                setErro("Indique um saldo com até duas casas decimais.");
                return;
            }

            salvar.mutate({
                tipo: "criar",
                dados: {
                    empresa_id: editor.empresa,
                    nome,
                    tipo: editor.tipo,
                    saldo_inicial: saldo,
                },
            });
        }
    }

    return (
        <section data-testid="fin-contas" className="min-w-0 space-y-4">

            <header className="flex flex-wrap items-start justify-between gap-3">
                <div className="min-w-0">
                    <h1 className="text-2xl font-bold text-slate-900">
                        Contas financeiras
                    </h1>
                    <p className="text-sm text-slate-500">
                        Gestão dos meios financeiros de cada empresa.
                    </p>
                </div>

                <div className="flex flex-wrap gap-2">
                    <button
                        type="button"
                        className={botao}
                        disabled={dados.isFetching || busy}
                        onClick={() => void dados.refetch()}
                    >
                        Atualizar contas
                    </button>

                    {canWrite && dados.isSuccess && (
                        <button
                            type="button"
                            className={principal}
                            disabled={!podeCriar || busy || !!editor}
                            onClick={() => abrir(null)}
                        >
                            Nova conta
                        </button>
                    )}
                </div>
            </header>

            <p className="rounded-lg border border-slate-200 bg-slate-50 p-3 text-sm text-slate-600">
                O saldo inicial não representa o saldo bancário atual.
                As contas não executam transferências.
            </p>

            {dados.isPending && <p role="status">A carregar contas...</p>}

            {dados.isError && (
                <p role="alert" className="rounded-lg border border-red-200 p-3 text-sm text-red-700">
                    {erroConta(dados.error)}
                </p>
            )}

            {dados.isSuccess && <>

                {!canWrite && (
                    <p className="text-sm text-slate-500">
                        Acesso apenas de consulta.
                    </p>
                )}

                {canWrite && !podeCriar && (
                    <p className="text-sm text-slate-600">
                        É necessária uma empresa ativa para criar contas.
                    </p>
                )}

                <div className="grid gap-3 sm:grid-cols-2">

                    <label className="min-w-0 text-sm font-medium">
                        Filtrar por empresa
                        <select
                            className={campo}
                            value={empresaFiltro}
                            onChange={e => setEmpresaFiltro(e.target.value)}
                        >
                            <option value="">Todas as empresas</option>

                            {empresas.map(e => (
                                <option key={e.id} value={e.id}>
                                    {e.nome_empresa}{!e.ativo ? " (inativa)" : ""}
                                </option>
                            ))}

                            <option value="sem-empresa">Sem empresa atribuída</option>
                        </select>
                    </label>

                    <label className="text-sm font-medium">
                        Filtrar por estado

                        <select
                            className={campo}
                            value={estadoFiltro}
                            onChange={e => setEstadoFiltro(e.target.value)}
                        >
                            <option value="todas">Todas</option>
                            <option value="ativas">Ativas</option>
                            <option value="inativas">Inativas</option>
                        </select>
                    </label>
                </div>

                {aviso && (
                    <p role="status" className="text-sm text-emerald-700">
                        {aviso}
                    </p>
                )}

                {editor && canWrite && (
                    <form
                        className="space-y-3 rounded-xl border border-indigo-200 bg-indigo-50 p-4"
                        onSubmit={e => {
                            e.preventDefault();
                            guardar();
                        }}
                    >
                        <h2 className="font-bold">
                            {editor.original ? "Editar conta" : "Nova conta financeira"}
                        </h2>

                        <fieldset disabled={busy} className="grid gap-3 sm:grid-cols-2">

                            {editor.original ? (
                                <p className="min-w-0 break-words text-sm sm:col-span-2">
                                    {nomeEmpresa(editor.empresa)}
                                    {" · "}
                                    {tipos[editor.tipo] ?? editor.tipo}
                                    {" · Saldo inicial: "}
                                    {saldoInicial(editor.saldo, editor.original.moeda)}
                                    {" (campos protegidos)"}
                                </p>
                            ) : <>

                                <label className="min-w-0 text-sm">
                                    Empresa da conta
                                    <select
                                        required
                                        className={campo}
                                        value={editor.empresa}
                                        onChange={e => setEditor({
                                            ...editor, empresa: e.target.value,
                                        })}
                                    >
                                        <option value="">Selecione uma empresa</option>
                                        {empresas.map(e => (
                                            <option key={e.id} value={e.id} disabled={!e.ativo}>
                                                {e.nome_empresa}{!e.ativo ? " (inativa)" : ""}
                                            </option>
                                        ))}
                                    </select>
                                </label>

                                <label className="text-sm">
                                    Tipo de conta
                                    <select
                                        className={campo}
                                        value={editor.tipo}
                                        onChange={e => setEditor({
                                            ...editor, tipo: e.target.value,
                                        })}
                                    >
                                        {Object.entries(tipos).map(([v, n]) => (
                                            <option key={v} value={v}>{n}</option>
                                        ))}
                                    </select>
                                </label>

                                <label className="text-sm">
                                    Saldo inicial (€)
                                    <input
                                        required
                                        inputMode="decimal"
                                        className={campo}
                                        value={editor.saldo}
                                        onChange={e => setEditor({
                                            ...editor, saldo: e.target.value,
                                        })}
                                    />
                                </label>
                            </>}

                            <label className="min-w-0 text-sm">
                                Nome da conta
                                <input
                                    required
                                    maxLength={120}
                                    className={campo}
                                    value={editor.nome}
                                    onChange={e => setEditor({
                                        ...editor, nome: e.target.value,
                                    })}
                                />
                            </label>

                            {editor.original && (
                                <label className="text-sm">
                                    Estado da conta
                                    <select
                                        className={campo}
                                        value={editor.ativo ? "ativa" : "inativa"}
                                        onChange={e => setEditor({
                                            ...editor, ativo: e.target.value === "ativa",
                                        })}
                                    >
                                        <option
                                            value="ativa"
                                            disabled={
                                                !editor.original.ativo &&
                                                !empresas.some(e => e.id === editor.empresa && e.ativo)
                                            }
                                        >
                                            Ativa
                                        </option>

                                        <option value="inativa">Inativa</option>
                                    </select>
                                </label>
                            )}

                        </fieldset>

                        {erro && (
                            <p role="alert" className="text-sm text-red-700">
                                {erro}
                            </p>
                        )}

                        <div className="flex flex-wrap gap-2">
                            <button type="submit" disabled={busy} className={principal}>
                                {busy ? "A guardar..." : "Guardar conta"}
                            </button>

                            <button
                                type="button"
                                disabled={busy}
                                className={botao}
                                onClick={() => {
                                    setEditor(null);
                                    setErro("");
                                }}
                            >
                                Cancelar
                            </button>
                        </div>
                    </form>
                )}

                <div className="grid gap-3 lg:grid-cols-2">

                    {contas.map(c => (
                        <article
                            data-testid={`fin-conta-${c.id}`}
                            key={c.id}
                            className="min-w-0 space-y-2 rounded-xl border border-slate-200 bg-white p-4"
                        >
                            <div className="flex flex-wrap justify-between gap-2">
                                <h2 className="min-w-0 break-words font-semibold">
                                    {c.nome}
                                </h2>

                                <span className={c.ativo ? "text-sm text-emerald-700" : "text-sm text-slate-500"}>
                                    {c.ativo ? "Ativa" : "Inativa"}
                                </span>
                            </div>

                            <p className="break-words text-sm text-slate-600">
                                {nomeEmpresa(c.empresa_id)} · {tipos[c.tipo] ?? c.tipo}
                            </p>

                            <p className="text-xs text-slate-500">Saldo inicial</p>

                            <p className="break-all font-semibold tabular-nums">
                                {saldoInicial(c.saldo_inicial, c.moeda)}
                            </p>

                            <p className="text-xs text-slate-500">
                                {c.tem_pagamentos
                                    ? "Com pagamentos registados"
                                    : "Sem pagamentos registados"}
                            </p>

                            {c.empresa_id === null ? (
                                <p className="text-xs text-amber-700">
                                    Conta histórica sem empresa. Não elegível para liquidação.
                                </p>
                            ) : canWrite && (
                                <button
                                    type="button"
                                    disabled={busy || !!editor}
                                    className={botao}
                                    onClick={() => abrir(c)}
                                >
                                    Editar conta
                                </button>
                            )}

                        </article>
                    ))}
                </div>

                {!contas.length && (
                    <p className="rounded-lg border bg-white p-4 text-sm text-slate-500">
                        Nenhuma conta neste filtro.
                    </p>
                )}

            </>}

        </section>
    );
}
