import { useState, useEffect, useRef, type ReactNode } from "react";
import { useQuery, useMutation, useQueryClient } from "@tanstack/react-query";
import api from "../lib/api";
import { useTenant } from "../contexts/TenantContext";
import { useCurrentPermissions } from "../hooks/useCurrentPermissions";

type Natureza = "credito" | "desconto";

interface Semana {
    id: string;
    ano_iso: number;
    numero_semana: number;
    data_inicio: string;
    data_fim: string;
    estado: string;
}

interface Rubrica {
    id: string;
    nome: string;
    natureza: Natureza;
    ativo: boolean;
}

interface Motorista {
    id: string;
    nome_completo: string;
    ativo: boolean;
}

interface Item {
    data_referencia: string;
    origem_tipo: string;
    id: string;
    valor: string;
    descricao: string;
    estado: string;
}

interface Apuramento {
    motorista_id: string;
    itens: Item[];
}

function mesAtual() {
    const date = new Date();
    return `${date.getFullYear()}-${String(
        date.getMonth() + 1
    ).padStart(2, "0")}`;
}

function colunasDoMes(mes: string) {
    const [ano, numero] = mes.split("-").map(Number);

    const inicio = new Date(Date.UTC(ano, numero - 1, 1));
    const fim = new Date(Date.UTC(ano, numero, 0));

    inicio.setUTCDate(
        inicio.getUTCDate() - ((inicio.getUTCDay() + 6) % 7)
    );

    const colunas = [];

    while (inicio <= fim) {
        const domingo = new Date(inicio);
        domingo.setUTCDate(domingo.getUTCDate() + 6);

        const quinta = new Date(inicio);
        quinta.setUTCDate(quinta.getUTCDate() + 3);

        const anoIso = quinta.getUTCFullYear();
        const janeiro = Date.UTC(anoIso, 0, 1);

        const semana = Math.floor(
            (quinta.getTime() - janeiro) / 604800000
        ) + 1;

        colunas.push({
            chave: `${anoIso}-${semana}`,
            ano: anoIso,
            numero: semana,
            inicio: inicio.toISOString().slice(0, 10),
            fim: domingo.toISOString().slice(0, 10),
        });

        inicio.setUTCDate(inicio.getUTCDate() + 7);
    }

    return colunas;
}

function dataCurta(data: string) {
    return `${data.slice(8, 10)}/${data.slice(5, 7)}`;
}

function totalItens(itens: Item[]) {
    let total = 0;

    for (const item of itens) {
        if (item.estado === "anulado") continue;

        const [inteiro, decimal = ""] = item.valor.split(".");

        total += Number(inteiro) * 100
            + Number(decimal.padEnd(2, "0"));
    }

    if (!Number.isSafeInteger(total)) {
        return "Consultar";
    }

    const euros = Math.floor(total / 100);
    const centimos = String(total % 100).padStart(2, "0");

    return `${euros.toLocaleString("pt-PT")},${centimos} €`;
}

export default function FinanceiroPage() {
    const { tenant } = useTenant();
    const permissions = useCurrentPermissions();

    if (!tenant) {
        return <p>Selecione uma organização.</p>;
    }

    if (permissions.isLoading) {
        return <p>A verificar permissões...</p>;
    }

    if (!permissions.can("financeiro", "visualizar")) {
        return <p>Sem permissão para consultar o Financeiro.</p>;
    }

    return <FinanceiroGrelha key={tenant.id} tenantId={tenant.id} />;
}

function FinanceiroGrelha({ tenantId }: { tenantId: string }) {

    const queryClient = useQueryClient();
    const permissions = useCurrentPermissions();

    const canWrite = permissions.can(
        "financeiro", "configurar"
    );

    const preparacao = useMutation({
        mutationFn: async (
            operacao:
                | { tipo: "rubricas" }
                | { tipo: "semana"; data: string }
        ) => {
            if (operacao.tipo === "rubricas") {
                await api.post(
                    "/api/financeiro/rubricas/inicializar",
                    {}
                );
            } else {
                await api.post(
                    "/api/financeiro/semanas",
                    { data: operacao.data }
                );
            }
        },
        onSettled: async () => {
            await queryClient.invalidateQueries({
                queryKey: ["financeiro-base", tenantId],
            });

            await queryClient.invalidateQueries({
                queryKey: ["financeiro-itens", tenantId],
            });
        },
    });

    const [mes, setMes] = useState(mesAtual);
    const [natureza, setNatureza] = useState<Natureza>("credito");
    const [rubricaId, setRubricaId] = useState("");
    const [pesquisa, setPesquisa] = useState("");
    const [novoAberto, setNovoAberto] = useState(false);

    const [celula, setCelula] = useState<{
        semana: Semana;
        motorista: Motorista;
        rubrica: Rubrica;
    } | null>(null);


    const colunas = colunasDoMes(mes);
    const anos = [...new Set(colunas.map(c => c.ano))];

    const dados = useQuery({
        queryKey: ["financeiro-base", tenantId, mes],
        queryFn: async ({ signal }) => {
            const [motoristas, rubricas, semanas] = await Promise.all([
                api.get("/api/financeiro/motoristas", { signal }),
                api.get("/api/financeiro/rubricas", { signal }),
                Promise.all(anos.map(ano =>
                    api.get("/api/financeiro/semanas", {
                        params: { ano }, signal,
                    })
                )),
            ]);

            return {
                motoristas: motoristas.data.data as Motorista[],
                rubricas: rubricas.data.data as Rubrica[],
                semanas: semanas.flatMap(
                    r => r.data.data as Semana[]
                ),
            };
        },
    });

    const rubricas = (dados.data?.rubricas ?? [])
        .filter(r => r.natureza === natureza);

    const selecionada = rubricas.find(r => r.id === rubricaId)
        ?? rubricas[0];

    const semanas = (dados.data?.semanas ?? []).filter(s =>
        colunas.some(c =>
            c.ano === s.ano_iso && c.numero === s.numero_semana
        )
    );

    const itens = useQuery({
        queryKey: [
            "financeiro-itens", tenantId, mes,
            selecionada?.id, semanas.map(s => s.id),
        ],
        enabled: !!selecionada && dados.isSuccess,
        queryFn: async ({ signal }) => Promise.all(
            semanas.map(async semana => {
                const resposta = await api.get(
                    `/api/financeiro/semanas/${semana.id}/itens`,
                    {
                        params: { rubrica_id: selecionada?.id },
                        signal,
                    }
                );

                return {
                    semanaId: semana.id,
                    apuramentos: resposta.data.apuramentos as Apuramento[],
                };
            })
        ),
    });

    const motoristas = (dados.data?.motoristas ?? []).filter(m =>
        m.nome_completo.toLowerCase().includes(pesquisa.toLowerCase())
    );

    const botao = "rounded-lg px-4 py-2 text-sm font-semibold border";

    return (
        <section className="min-w-0 space-y-5">
            <header>
                <h1 className="text-2xl font-bold text-slate-900">
                    Financeiro
                </h1>
                <p className="text-sm text-slate-500">
                    Apuramento financeiro semanal dos motoristas
                </p>
            </header>

            <div className="flex flex-wrap items-center gap-3">
                <input
                    aria-label="Mês financeiro"
                    type="month"
                    min="2001-01"
                    max="2099-12"
                    value={mes}
                    onChange={e => {
                        if (e.target.value && e.target.validity.valid) {
                            setMes(e.target.value); setCelula(null);
                        }
                    }}
                    className="rounded-lg border border-slate-200 bg-white p-2"
                />

                <input
                    placeholder="Pesquisar motorista..."
                    value={pesquisa}
                    onChange={e => setPesquisa(e.target.value)}
                    className="rounded-lg border border-slate-200 bg-white p-2"
                />
            </div>

            <div className="flex gap-2">
                {(["credito", "desconto"] as const).map(tipo => (
                    <button
                        key={tipo}
                        onClick={() => {
                            setNatureza(tipo); setCelula(null);
                            setRubricaId("");
                        }}
                        className={`${botao} ${
                            natureza === tipo
                                ? "bg-indigo-600 text-white"
                                : "bg-white text-slate-600"
                        }`}
                    >
                        {tipo === "credito" ? "Créditos" : "Descontos"}
                    </button>
                ))}
            </div>

            {canWrite && dados.isSuccess && (
                <div className="flex flex-wrap items-center gap-2">
                    <button
                        type="button"
                        disabled={preparacao.isPending}
                        onClick={() =>
                            preparacao.mutate({ tipo: "rubricas" })
                        }
                        className="rounded-lg border border-indigo-200 bg-indigo-50 px-4 py-2 text-sm font-semibold text-indigo-700 disabled:opacity-50"
                    >
                        Inicializar rubricas padrão
                    </button>

                    {colunas.filter(c =>
                        !semanas.some(s =>
                            s.ano_iso === c.ano &&
                            s.numero_semana === c.numero
                        )
                    ).map(c => (
                        <button
                            key={c.chave}
                            type="button"
                            disabled={preparacao.isPending}
                            onClick={() =>
                                preparacao.mutate({
                                    tipo: "semana",
                                    data: c.inicio,
                                })
                            }
                            className="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 disabled:opacity-50"
                        >
                            Abrir semana {c.numero}
                        </button>
                    ))}
                </div>
            )}

            {preparacao.isPending && (
                <p className="text-sm text-indigo-600">
                    A preparar dados financeiros...
                </p>
            )}

            {preparacao.isSuccess && (
                <p className="text-sm text-green-700" role="status">
                    Operação concluída com sucesso.
                </p>
            )}

            {preparacao.isError && (
                <p className="text-sm text-red-700" role="alert">
                    Não foi possível concluir a operação.
                    Verifique as permissões e tente novamente.
                </p>
            )}

            <div className="flex gap-2 overflow-x-auto pb-2">
                {rubricas.map(r => (
                    <button
                        key={r.id}
                        onClick={() => { setRubricaId(r.id); setCelula(null); }}
                        className={`${botao} whitespace-nowrap ${
                            selecionada?.id === r.id
                                ? "bg-indigo-50 text-indigo-700 border-indigo-300"
                                : "bg-white text-slate-600 border-slate-200"
                        }`}
                    >
                        {r.nome}
                        {!r.ativo && " (inativa)"}
                    </button>
                ))}
            </div>

            {dados.isLoading && <p>A carregar dados financeiros...</p>}

            {(dados.isError || itens.isError) && (
                <p className="rounded-lg bg-red-50 p-4 text-red-700">
                    Não foi possível carregar os dados financeiros.
                </p>
            )}

            {dados.isSuccess && !selecionada && (
                <p className="rounded-lg border bg-white p-4">
                    Ainda não existem rubricas configuradas.
                </p>
            )}

            {celula && (
                <FinanceiroDetalhes key={`detalhes-${celula.semana.id}-${celula.motorista.id}-${celula.rubrica.id}`}
                    motorista={celula.motorista}
                    semana={celula.semana}
                    rubrica={celula.rubrica}
                    itens={itens.data?.find(
                        s => s.semanaId === celula.semana.id
                    )?.apuramentos.find(
                        a => a.motorista_id === celula.motorista.id
                    )?.itens ?? []}
                    onClose={() => setCelula(null)}
                />
            )}

            {celula && canWrite &&
                celula.semana.estado === "aberta" &&
                celula.rubrica.ativo && (
                    <button
                        type="button"
                        onClick={() => setNovoAberto(true)}
                        className="rounded-lg bg-indigo-600 px-4 py-2 text-white"
                    >
                        Adicionar lançamento
                    </button>
            )}

            {novoAberto && celula && canWrite &&
                celula.semana.estado === "aberta" &&
                celula.rubrica.ativo && (
                <FinanceiroNovoItem
                    key={`novo-${celula.semana.id}-${celula.motorista.id}-${celula.rubrica.id}`}
                    semana={celula.semana}
                    motorista={celula.motorista}
                    rubrica={celula.rubrica}
                    tenantId={tenantId}
                    onClose={() => setCelula(null)}
                />
            )}

            {selecionada && itens.isSuccess && (
                <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white">
                    <table className="w-full min-w-max border-collapse text-sm">
                        <thead className="bg-slate-100">
                            <tr>
                                <th className="sticky left-0 z-10 min-w-52 bg-slate-100 p-3 text-left">
                                    Motorista
                                </th>

                                {colunas.map(c => (
                                    <th key={c.chave}
                                        className="min-w-36 border-l border-slate-200 p-3 text-center">
                                        Semana {c.numero}
                                        <div className="text-xs font-normal text-slate-500">
                                            {dataCurta(c.inicio)} – {dataCurta(c.fim)}
                                        </div>
                                    </th>
                                ))}
                            </tr>
                        </thead>

                        <tbody>
                            {motoristas.map(m => (
                                <tr key={m.id} className="border-t border-slate-200">
                                    <td className="sticky left-0 bg-white p-3 font-medium">
                                        {m.nome_completo}
                                        {!m.ativo && (
                                            <span className="block text-xs text-slate-400">
                                                Inativo
                                            </span>
                                        )}
                                    </td>

                                    {colunas.map(c => {
                                        const semana = semanas.find(s =>
                                            s.ano_iso === c.ano &&
                                            s.numero_semana === c.numero
                                        );

                                        const apuramento = itens.data?.find(
                                            s => s.semanaId === semana?.id
                                        )?.apuramentos.find(
                                            a => a.motorista_id === m.id
                                        );

                                        const valores = apuramento?.itens.filter(
                                            i => i.estado !== "anulado"
                                        ) ?? [];

                                        return (
                                            <td key={c.chave}
                                                className="border-l border-slate-200 p-3 text-center tabular-nums">
                                                {semana ? (
                                                    <button
                                                        type="button"
                                                        onClick={() => {
                                                            setNovoAberto(false);
                                                            setCelula({
                                                                semana,
                                                                motorista: m,
                                                                rubrica: selecionada,
                                                            });
                                                        }}
                                                        className="w-full rounded-md px-2 py-2 text-indigo-700 hover:bg-indigo-50"
                                                    >
                                                        {valores.length
                                                            ? totalItens(valores)
                                                            : (canWrite && semana.estado === "aberta" && selecionada.ativo ? "+ Adicionar" : "Consultar")}
                                                    </button>
                                                ) : (
                                                    valores.length
                                                        ? totalItens(valores)
                                                        : "—"
                                                )}
                                            </td>
                                        );
                                    })}
                                </tr>
                            ))}
                        </tbody>
                    </table>

                    {motoristas.length === 0 && (
                        <p className="p-5 text-center text-slate-500">
                            Nenhum motorista encontrado.
                        </p>
                    )}
                </div>
            )}
        </section>
    );
}

function FinanceiroNovoItem({
    semana, motorista, rubrica, tenantId, onClose,
}: {
    semana: Semana;
    motorista: Motorista;
    rubrica: Rubrica;
    tenantId: string;
    onClose: () => void;
}) {
    const queryClient = useQueryClient();

    const [valor, setValor] = useState("");
    const [descricao, setDescricao] = useState("");
    const [data, setData] = useState(semana.data_inicio);
    const [erro, setErro] = useState("");

    const [chave] = useState(() =>
        Array.from(crypto.getRandomValues(new Uint8Array(16)))
            .map(n => n.toString(16).padStart(2, "0"))
            .join("")
    );

    const [tentado, setTentado] = useState(false);

    const salvar = useMutation({
        mutationFn: async () => {
            const montante = valor.trim().replace(",", ".");

            if (!/^\d{1,13}(\.\d{1,2})?$/.test(montante)
                || !/[1-9]/.test(montante)) {
                throw new Error("Informe um valor superior a zero.");
            }

            await api.post(
                `/api/financeiro/semanas/${semana.id}/itens`,
                {
                    motorista_id: motorista.id,
                    rubrica_id: rubrica.id,
                    valor: montante,
                    descricao: descricao.trim(),
                    data_referencia: data,
                    chave_idempotencia: chave,
                }
            );
        },
        onSuccess: async () => {
            await queryClient.invalidateQueries({
                queryKey: ["financeiro-itens", tenantId],
            });

            onClose();
        },
        onError: () => {
            setErro(
                "Não foi possível confirmar o lançamento. " +
                "Pode repetir o pedido sem duplicar o registo."
            );
        },
    });

    const inputClass =
        "w-full rounded-lg border border-slate-200 bg-white p-2";

    return (
        <FinanceiroDialog busy={salvar.isPending} onClose={onClose}>
        <form
            className="space-y-4 rounded-xl border border-indigo-200 bg-white p-5"
            onSubmit={e => {
                e.preventDefault();

                if (salvar.isPending) return;

                const montante = valor.trim().replace(",", ".");

                if (!/^\d{1,13}(\.\d{1,2})?$/.test(montante)
                    || !/[1-9]/.test(montante)
                    || !descricao.trim()) {
                    setErro("Preencha um valor válido e uma descrição.");
                    return;
                }

                setErro("");
                setTentado(true);
                salvar.mutate();
            }}
        >
            <div>
                <h2 className="font-bold text-slate-900">
                    Novo lançamento — {rubrica.nome}
                </h2>

                <p className="text-sm text-slate-500">
                    {motorista.nome_completo} · Semana {semana.numero_semana}
                </p>
            </div>

            <fieldset disabled={tentado || salvar.isPending}
                className="grid gap-3 sm:grid-cols-2">

                <label className="text-sm font-medium">
                    Valor (€)
                    <input
                        required
                        inputMode="decimal"
                        placeholder="0,00"
                        value={valor}
                        onChange={e => setValor(e.target.value)}
                        className={inputClass}
                    />
                </label>

                <label className="text-sm font-medium">
                    Data de referência
                    <input
                        required
                        type="date"
                        min={semana.data_inicio}
                        max={semana.data_fim}
                        value={data}
                        onChange={e => setData(e.target.value)}
                        className={inputClass}
                    />
                </label>

                <label className="text-sm font-medium sm:col-span-2">
                    Descrição
                    <textarea
                        required
                        maxLength={255}
                        value={descricao}
                        onChange={e => setDescricao(e.target.value)}
                        className={inputClass}
                    />
                </label>
            </fieldset>

            {erro && (
                <p role="alert" className="text-sm text-red-600">
                    {erro}
                </p>
            )}

            <div className="flex flex-wrap gap-2">
                <button
                    type="submit"
                    disabled={salvar.isPending}
                    className="rounded-lg bg-indigo-600 px-4 py-2 font-medium text-white disabled:opacity-50"
                >
                    {salvar.isPending
                        ? "A guardar..."
                        : tentado
                            ? "Repetir pedido"
                            : "Guardar lançamento"}
                </button>

                <button
                    type="button"
                    disabled={salvar.isPending}
                    onClick={onClose}
                    className="rounded-lg border px-4 py-2"
                >
                    Fechar
                </button>
            </div>
        </form>
        </FinanceiroDialog>
    );
}


function FinanceiroDetalhes({
    motorista, semana, rubrica, itens, onClose,
}: {
    motorista: Motorista;
    semana: Semana;
    rubrica: Rubrica;
    itens: Item[];
    onClose: () => void;
}) {
    const { tenant } = useTenant();
    const permissions = useCurrentPermissions();
    const [editarId, setEditarId] = useState<string | null>(null);

    const canEdit =
        permissions.can("financeiro", "configurar") &&
        semana.estado === "aberta" &&
        rubrica.ativo;

    const itemEditar = itens.find(i =>
        i.id === editarId &&
        i.estado === "pendente" &&
        i.origem_tipo === "manual"
    );

    const estados: Record<string, string> = {
        pendente: "Pendente",
        validado: "Validado",
        anulado: "Anulado",
        rejeitado: "Rejeitado",
    };

    const origens: Record<string, string> = {
        manual: "Manual",
        integracao: "Integração",
        ficheiro: "Importação",
    };

    return (
        <section className="space-y-4 rounded-xl border border-slate-200 bg-white p-5">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 className="font-bold text-slate-900">
                        Lançamentos — {rubrica.nome}
                    </h2>

                    <p className="text-sm text-slate-500">
                        {motorista.nome_completo} · Semana {semana.numero_semana}
                    </p>
                </div>

                <button
                    type="button"
                    onClick={onClose}
                    className="rounded-lg border px-3 py-2 text-sm"
                >
                    Fechar detalhes
                </button>
            </div>

            {canEdit && itemEditar && tenant && (
                <FinanceiroEditarItem
                    key={itemEditar.id}
                    item={itemEditar}
                    semana={semana}
                    tenantId={tenant.id}
                    onClose={() => setEditarId(null)}
                />
            )}

            <div className="rounded-lg bg-slate-50 p-4">
                <p className="text-sm text-slate-500">
                    Total da célula
                </p>

                <p className="text-xl font-bold text-slate-900">
                    {totalItens(itens)}
                </p>
            </div>

            {itens.length === 0 ? (
                <p className="text-sm text-slate-500">
                    Nenhum lançamento registado.
                </p>
            ) : (
                <div className="overflow-x-auto">
                    <table className="w-full min-w-max text-sm">
                        <thead className="bg-slate-100 text-left">
                            <tr>
                                <th className="p-3">Data</th>
                                <th className="p-3">Descrição</th>
                                <th className="p-3">Origem</th>
                                <th className="p-3">Estado</th>
                                <th className="p-3 text-right">Valor</th>
                                <th className="p-3">Ações</th>
                            </tr>
                        </thead>

                        <tbody>
                            {itens.map(item => (
                                <tr key={item.id}
                                    className="border-b border-slate-100">
                                    <td className="p-3">
                                        {dataCurta(item.data_referencia)}
                                    </td>
                                    <td className="p-3">
                                        {item.descricao}
                                    </td>
                                    <td className="p-3">
                                        {origens[item.origem_tipo] ?? item.origem_tipo}
                                    </td>
                                    <td className="p-3">
                                        {estados[item.estado] ?? item.estado}
                                    </td>
                                    <td className="p-3 text-right tabular-nums">
                                        {item.valor.replace(".", ",")} €
                                    </td>

                                    <td className="p-3">
                                        {canEdit &&
                                         item.estado === "pendente" &&
                                         item.origem_tipo === "manual" && (
                                            <button
                                                type="button"
                                                onClick={() => setEditarId(item.id)}
                                                className="rounded-lg border border-indigo-200 px-3 py-1.5 text-indigo-700 hover:bg-indigo-50"
                                            >
                                                Editar
                                            </button>
                                        )}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </section>
    );
}


function FinanceiroEditarItem({
    item, semana, tenantId, onClose,
}: {
    item: Item;
    semana: Semana;
    tenantId: string;
    onClose: () => void;
}) {
    const queryClient = useQueryClient();

    const [valor, setValor] = useState(item.valor);
    const [descricao, setDescricao] = useState(item.descricao);
    const [data, setData] = useState(
        item.data_referencia.slice(0, 10)
    );
    const [erro, setErro] = useState("");

    const salvar = useMutation({
        mutationFn: async () => {
            await api.patch(
                `/api/financeiro/itens/${item.id}`,
                {
                    valor: valor.trim().replace(",", "."),
                    descricao: descricao.trim(),
                    data_referencia: data,
                }
            );
        },
        onSuccess: async () => {
            await queryClient.invalidateQueries({
                queryKey: ["financeiro-itens", tenantId],
            });

            onClose();
        },
        onError: () => {
            setErro(
                "Não foi possível guardar a alteração. " +
                "Verifique se o lançamento continua editável."
            );
        },
    });

    const inputClass =
        "w-full rounded-lg border border-slate-200 bg-white p-2";

    return (
        <FinanceiroDialog busy={salvar.isPending} onClose={onClose}>
        <form
            className="space-y-4 rounded-xl border border-indigo-200 bg-indigo-50 p-4"
            onSubmit={e => {
                e.preventDefault();

                if (salvar.isPending) return;

                const montante = valor.trim().replace(",", ".");

                if (
                    !/^\d{1,13}(\.\d{1,2})?$/.test(montante) ||
                    !/[1-9]/.test(montante) ||
                    !descricao.trim() ||
                    data < semana.data_inicio ||
                    data > semana.data_fim
                ) {
                    setErro("Verifique o valor, a descrição e a data.");
                    return;
                }

                setErro("");
                salvar.mutate();
            }}
        >
            <h3 className="font-bold text-slate-900">
                Editar lançamento
            </h3>

            <fieldset
                disabled={salvar.isPending}
                className="grid gap-3 sm:grid-cols-2"
            >
                <label className="text-sm font-medium">
                    Valor (€)
                    <input
                        required
                        inputMode="decimal"
                        value={valor}
                        onChange={e => setValor(e.target.value)}
                        className={inputClass}
                    />
                </label>

                <label className="text-sm font-medium">
                    Data de referência
                    <input
                        required
                        type="date"
                        min={semana.data_inicio}
                        max={semana.data_fim}
                        value={data}
                        onChange={e => setData(e.target.value)}
                        className={inputClass}
                    />
                </label>

                <label className="text-sm font-medium sm:col-span-2">
                    Descrição
                    <textarea
                        required
                        maxLength={255}
                        value={descricao}
                        onChange={e => setDescricao(e.target.value)}
                        className={inputClass}
                    />
                </label>
            </fieldset>

            {erro && (
                <p role="alert" className="text-sm text-red-700">
                    {erro}
                </p>
            )}

            <div className="flex flex-wrap gap-2">
                <button
                    type="submit"
                    disabled={salvar.isPending}
                    className="rounded-lg bg-indigo-600 px-4 py-2 text-white disabled:opacity-50"
                >
                    {salvar.isPending
                        ? "A guardar..."
                        : "Guardar alterações"}
                </button>

                <button
                    type="button"
                    disabled={salvar.isPending}
                    onClick={onClose}
                    className="rounded-lg border bg-white px-4 py-2"
                >
                    Cancelar
                </button>
            </div>
        </form>
        </FinanceiroDialog>
    );
}


function FinanceiroDialog({
    children, busy, onClose,
}: {
    children: ReactNode;
    busy: boolean;
    onClose: () => void;
}) {
    const ref = useRef<HTMLDialogElement>(null);

    useEffect(() => {
        const dialog = ref.current;

        if (dialog && !dialog.open) {
            dialog.showModal();
        }

        return () => {
            if (dialog?.open) dialog.close();
        };
    }, []);

    return (
        <dialog
            ref={ref}
            aria-label="Lançamento financeiro"
            className="m-auto w-11/12 max-w-2xl max-h-[90vh] overflow-y-auto rounded-xl bg-white p-0 backdrop:bg-slate-950/50"
            onCancel={e => {
                e.preventDefault();
                if (!busy) onClose();
            }}
        >
            {children}
        </dialog>
    );
}