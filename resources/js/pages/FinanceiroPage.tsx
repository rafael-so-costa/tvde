import { MessageSquare } from "lucide-react";
import { useState, useEffect, useRef, type ReactNode } from "react";
import { useQuery, useMutation, useQueryClient } from "@tanstack/react-query";
import api from "../lib/api";
import FinanceiroExportar from "./FinanceiroExportar";
import FinanceiroObrigacoes from "./FinanceiroObrigacoes";
import FinanceiroImputacao from "./FinanceiroImputacao";
import FinanceiroContas from "./FinanceiroContas";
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
    codigo: string;
    ordem: number;
    tem_movimentos?: boolean;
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
    detalhes?: DetalhesItem | null;
    estado: string;
}

interface DetalhesItem {
    regularizacao?: {
        semana_id: string;
        apuramento_id: string;
        ano_iso: number;
        numero_semana: number;
        data_origem: string;
        motivo: string;
    };
    observacoes?: string;
    referencia_documental?: string;
    prestacao?: {
        numero: number;
        quantidade: number;
        valor_total: string;
    };
}

function formDetalhes(d?: DetalhesItem | null) {
    return {
        observacoes: d?.observacoes ?? "",
        referencia: d?.referencia_documental ?? "",
        parcelado: !!d?.prestacao,
        numero: String(d?.prestacao?.numero ?? 1),
        quantidade: String(d?.prestacao?.quantidade ?? ""),
        total: d?.prestacao?.valor_total ?? "",
    };
}

type FormDetalhes = ReturnType<typeof formDetalhes>;

function detalhesParaApi(
    d: FormDetalhes,
    valor: string
): DetalhesItem | null {
    const result: DetalhesItem = {};

    if (d.observacoes.trim()) {
        result.observacoes = d.observacoes.trim();
    }

    if (d.referencia.trim()) {
        result.referencia_documental = d.referencia.trim();
    }

    if (d.parcelado) {
        const numero = Number(d.numero);
        const quantidade = Number(d.quantidade);
        const total = d.total.trim().replace(",", ".");

        const centimos = (v: string) => {
            const [a, b = ""] = v.split(".");
            return BigInt(a) * 100n + BigInt(b.padEnd(2, "0"));
        };

        if (
            !Number.isInteger(numero) ||
            !Number.isInteger(quantidade) ||
            numero < 1 ||
            quantidade < numero ||
            quantidade > 2147483647 ||
            !/^\d{1,13}(\.\d{1,2})?$/.test(total) ||
            centimos(total) < centimos(valor)
        ) {
            throw new Error(
                "Verifique os dados da prestação e o valor total acordado."
            );
        }

        result.prestacao = {
            numero,
            quantidade,
            valor_total: total,
        };
    }

    return Object.keys(result).length ? result : null;
}

function CamposDetalhes({
    d, onChange,
}: {
    d: FormDetalhes;
    onChange: (d: FormDetalhes) => void;
}) {
    const cls =
        "w-full rounded-lg border border-slate-200 bg-white p-2";

    return (
        <div className="space-y-3 rounded-lg border p-3 sm:col-span-2">
            <p className="text-sm font-semibold">
                Informações complementares (opcionais)
            </p>

            <label className="block text-sm">
                Observações
                <textarea
                    className={cls}
                    maxLength={2000}
                    value={d.observacoes}
                    onChange={e => onChange({
                        ...d, observacoes: e.target.value,
                    })}
                />
            </label>

            <label className="block text-sm">
                Referência documental
                <input
                    className={cls}
                    maxLength={120}
                    value={d.referencia}
                    onChange={e => onChange({
                        ...d, referencia: e.target.value,
                    })}
                />
            </label>

            <label className="flex items-center gap-2 text-sm">
                <input
                    type="checkbox"
                    checked={d.parcelado}
                    onChange={e => onChange({
                        ...d, parcelado: e.target.checked,
                    })}
                />
                Identificar como prestação
            </label>

            {d.parcelado && (
                <div className="grid gap-3 sm:grid-cols-2">

                    <label className="text-sm">
                        Prestação atual
                        <input
                            className={cls}
                            type="number"
                            min="1"
                            step="1"
                            required
                            value={d.numero}
                            onChange={e => onChange({
                                ...d, numero: e.target.value,
                            })}
                        />
                    </label>

                    <label className="text-sm">
                        Total de prestações
                        <input
                            className={cls}
                            type="number"
                            min="1"
                            step="1"
                            required
                            value={d.quantidade}
                            onChange={e => onChange({
                                ...d, quantidade: e.target.value,
                            })}
                        />
                    </label>

                    <label className="text-sm sm:col-span-2">
                        Valor total acordado (€)
                        <input
                            className={cls}
                            inputMode="decimal"
                            required
                            value={d.total}
                            onChange={e => onChange({
                                ...d, total: e.target.value,
                            })}
                        />
                    </label>

                    <p className="text-xs text-slate-500 sm:col-span-2">
                        Não são criadas prestações futuras automaticamente.
                    </p>
                </div>
            )}
        </div>
    );
}

function IndicadorDetalhes({ itens }: { itens: Item[] }) {

    if (!itens.some(i => i.descricao?.trim() || i.detalhes)) {
        return null;
    }

    const prestacoes = itens.flatMap(i =>
        i.detalhes?.prestacao ? [i.detalhes.prestacao] : []
    );

    return (
        <span
            aria-hidden="true"
            title="Consultar informações do lançamento"
            className="mt-1 flex justify-center gap-1 text-xs text-indigo-600"
        >
            <MessageSquare className="h-3.5 w-3.5" />

            {prestacoes.length === 1
                ? `${prestacoes[0].numero}/${prestacoes[0].quantidade}`
                : prestacoes.length > 1
                    ? `${prestacoes.length} prestações`
                    : ""}
        </span>
    );
}

function InfoDetalhes({ item }: { item: Item }) {
    const d = item.detalhes;

    if (!d) return null;

    return (
        <div className="mt-1 space-y-1 whitespace-pre-wrap break-words text-xs text-slate-600">

            {d.regularizacao && (
                <div data-testid="fin-regularizacao"
                    className="rounded border border-indigo-200 bg-indigo-50 p-2 text-indigo-900">
                    <p className="font-semibold">
                        Regularização — Semana {d.regularizacao.numero_semana}/{d.regularizacao.ano_iso}
                    </p>
                    <p>Data de origem: {d.regularizacao.data_origem}</p>
                    <p>Motivo: {d.regularizacao.motivo}</p>
                </div>
            )}

            {d.observacoes && <p>{d.observacoes}</p>}

            {d.referencia_documental && (
                <p>Ref.: {d.referencia_documental}</p>
            )}

            {d.prestacao && (
                <p>
                    Prestação {d.prestacao.numero} de{" "}
                    {d.prestacao.quantidade}
                    {" · Total: "}
                    {d.prestacao.valor_total.replace(".", ",")} €
                </p>
            )}
        </div>
    );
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

function centimosFinanceiros(valor: string): bigint | null {
    if (
        typeof valor !== "string" ||
        !/^-?\d+(\.\d{1,2})?$/.test(valor)
    ) {
        return null;
    }

    const negativo = valor.startsWith("-");
    const [inteiro, decimal = ""] =
        (negativo ? valor.slice(1) : valor).split(".");

    const total = BigInt(inteiro) * 100n
        + BigInt(decimal.padEnd(2, "0"));

    return negativo ? -total : total;
}

function formatarTotalFinanceiro(total: bigint | null): string {
    if (total === null) return "Consultar";

    const negativo = total < 0n;
    const absoluto = negativo ? -total : total;

    return `${negativo ? "-" : ""}${(absoluto / 100n).toLocaleString("pt-PT")},${String(absoluto % 100n).padStart(2, "0")} €`;
}

function totalItens(itens: Item[]) {
    let total = 0n;

    for (const item of itens) {
        if (item.estado === "anulado") continue;

        const valor = centimosFinanceiros(item.valor);

        if (valor === null || valor < 0n) {
            return "Consultar";
        }

        total += valor;
    }

    return formatarTotalFinanceiro(total);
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

    return <FinanceiroArea key={tenant.id} tenantId={tenant.id} canWrite={permissions.can("financeiro", "configurar")} />;
}

function FinanceiroArea({ tenantId, canWrite }: { tenantId: string; canWrite: boolean }) {
    const [contas, setContas] = useState(false);
    const classe = "rounded-lg border px-4 py-2 text-sm font-semibold";
    return (
        <div className="min-w-0 space-y-4">
            <nav aria-label="Áreas financeiras" className="flex flex-wrap gap-2">
                <button type="button" aria-pressed={!contas} className={`${classe} ${!contas ? "border-indigo-600 bg-indigo-600 text-white" : "border-slate-200 bg-white text-slate-700"}`} onClick={() => setContas(false)}>Apuramento semanal</button>
                <button type="button" aria-pressed={contas} className={`${classe} ${contas ? "border-indigo-600 bg-indigo-600 text-white" : "border-slate-200 bg-white text-slate-700"}`} onClick={() => setContas(true)}>Contas financeiras</button>
            </nav>
            <div hidden={contas}><FinanceiroGrelha tenantId={tenantId} /></div>
            {contas && <FinanceiroContas tenantId={tenantId} canWrite={canWrite} />}
        </div>
    );
}

const mesesFinanceiros = [
    "Janeiro",
    "Fevereiro",
    "Março",
    "Abril",
    "Maio",
    "Junho",
    "Julho",
    "Agosto",
    "Setembro",
    "Outubro",
    "Novembro",
    "Dezembro",
];

function periodoAdjacenteFinanceiro(
    periodo: string,
    passo: number
): string {
    const [ano, mes] = periodo.split("-").map(Number);

    const indice = ano * 12 + mes - 1 + passo;

    if (
        indice < 2001 * 12 ||
        indice > 2099 * 12 + 11
    ) {
        return periodo;
    }

    return `${Math.floor(indice / 12)}-${String(
        indice % 12 + 1
    ).padStart(2, "0")}`;
}

function FinanceiroPeriodo({
    periodo,
    onChange,
}: {
    periodo: string;
    onChange: (valor: string) => void;
}) {
    const [ano, mes] = periodo.split("-");

    const anterior = periodoAdjacenteFinanceiro(periodo, -1);
    const seguinte = periodoAdjacenteFinanceiro(periodo, 1);

    const campo =
        "h-10 rounded-lg border border-slate-200 bg-white " +
        "px-3 text-sm text-slate-800 shadow-sm " +
        "focus:border-indigo-400 focus:outline-none focus:ring-2 " +
        "focus:ring-indigo-100";

    const seta =
        "flex h-10 w-10 shrink-0 items-center justify-center " +
        "rounded-lg border border-slate-200 bg-white " +
        "text-slate-600 shadow-sm hover:bg-indigo-50 " +
        "hover:text-indigo-700 focus-visible:outline-indigo-500 " +
        "disabled:cursor-not-allowed disabled:opacity-40";

    return (
        <div
            data-testid="fin-periodo"
            className="flex max-w-full flex-wrap items-end gap-2"
        >
            <button
                type="button"
                aria-label="Mês anterior"
                title="Mês anterior"
                disabled={anterior === periodo}
                className={seta}
                onClick={() => onChange(anterior)}
            >
                <svg
                    aria-hidden="true"
                    width="18"
                    height="18"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    strokeWidth="2"
                    strokeLinecap="round"
                    strokeLinejoin="round"
                >
                    <path d="m15 18-6-6 6-6" />
                </svg>
            </button>

            <label className="flex min-w-0 flex-col gap-1">
                <span className="text-xs font-medium text-slate-500">
                    Mês
                </span>

                <select
                    aria-label="Mês financeiro"
                    className={`${campo} w-36`}
                    value={mes}
                    onChange={e =>
                        onChange(`${ano}-${e.target.value}`)
                    }
                >
                    {mesesFinanceiros.map((nome, index) => {
                        const valor = String(index + 1)
                            .padStart(2, "0");

                        return (
                            <option key={valor} value={valor}>
                                {nome}
                            </option>
                        );
                    })}
                </select>
            </label>

            <label className="flex flex-col gap-1">
                <span className="text-xs font-medium text-slate-500">
                    Ano
                </span>

                <select
                    aria-label="Ano financeiro"
                    className={`${campo} w-24`}
                    value={ano}
                    onChange={e =>
                        onChange(`${e.target.value}-${mes}`)
                    }
                >
                    {Array.from(
                        { length: 99 },
                        (_, index) => 2001 + index
                    ).map(valor => (
                        <option
                            key={valor}
                            value={String(valor)}
                        >
                            {valor}
                        </option>
                    ))}
                </select>
            </label>

            <button
                type="button"
                aria-label="Mês seguinte"
                title="Mês seguinte"
                disabled={seguinte === periodo}
                className={seta}
                onClick={() => onChange(seguinte)}
            >
                <svg
                    aria-hidden="true"
                    width="18"
                    height="18"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    strokeWidth="2"
                    strokeLinecap="round"
                    strokeLinejoin="round"
                >
                    <path d="m9 18 6-6-6-6" />
                </svg>
            </button>
        </div>
    );
}

function FinanceiroGestaoRubricas({
    tenantId, rubricas, onClose, onAlteracao,
}: {
    tenantId: string;
    rubricas: Rubrica[];
    onClose: () => void;
    onAlteracao: () => void;
}) {
    const queryClient = useQueryClient();

    const [filtro, setFiltro] =
        useState<"todas" | Natureza>("todas");

    const [modo, setModo] =
        useState<"nova" | "editar" | null>(null);

    const [id, setId] = useState("");
    const [nome, setNome] = useState("");
    const [codigo, setCodigo] = useState("");
    const [natureza, setNatureza] = useState<Natureza>("credito");
    const [ordem, setOrdem] = useState("0");
    const [ativo, setAtivo] = useState(true);
    const [mensagem, setMensagem] = useState("");

    const atual = rubricas.find(r => r.id === id);

    const nomeProtegido =
        modo === "editar" &&
        atual?.tem_movimentos !== false;

    const guardar = useMutation({
        mutationFn: async () => {
            if (modo === "nova") {
                await api.post("/api/financeiro/rubricas", {
                    nome: nome.trim(),
                    codigo: codigo.trim(),
                    natureza,
                    ordem: Number(ordem),
                });
            } else if (modo === "editar" && atual) {
                await api.patch(
                    `/api/financeiro/rubricas/${atual.id}`,
                    {
                        ...(!nomeProtegido
                            ? { nome: nome.trim() }
                            : {}),
                        ordem: Number(ordem),
                        ativo,
                    }
                );
            } else {
                throw new Error("Rubrica indisponível.");
            }
        },
        onSuccess: async () => {
            onAlteracao();

            await Promise.all([
                queryClient.invalidateQueries({
                    queryKey: ["financeiro-base", tenantId],
                }),
                queryClient.invalidateQueries({
                    queryKey: ["financeiro-itens", tenantId],
                }),
            ]);

            setModo(null);
            setMensagem("Rubrica guardada com sucesso.");
        },
    });

    const iniciar = (r?: Rubrica) => {
        guardar.reset();
        setMensagem("");
        setId(r?.id ?? "");
        setNome(r?.nome ?? "");
        setCodigo(r?.codigo ?? "");

        setNatureza(
            r?.natureza ??
            (filtro === "desconto" ? "desconto" : "credito")
        );

        setOrdem(String(r?.ordem ?? 0));
        setAtivo(r?.ativo ?? true);
        setModo(r ? "editar" : "nova");
    };

    const valido =
        !!modo &&
        !!nome.trim() &&
        nome.trim().length <= 120 &&
        /^\d+$/.test(ordem) &&
        Number(ordem) <= 9999 &&
        (modo === "nova"
            ? /^[a-z][a-z0-9_]{1,62}$/.test(codigo)
            : !!atual);

    const campo =
        "mt-1 w-full rounded-lg border border-slate-200 " +
        "bg-white p-2 text-sm disabled:bg-slate-100";

    const botao =
        "rounded-lg border border-slate-200 px-3 py-2 " +
        "text-sm font-semibold disabled:opacity-50";

    return (
        <section
            data-testid="fin-gestao-rubricas"
            className="space-y-3 rounded-xl border border-slate-200 bg-white p-4"
        >
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 className="font-semibold text-slate-900">
                        Gestão de rubricas
                    </h2>
                    <p className="text-xs text-slate-500">
                        Rubricas inativas permanecem disponíveis
                        para consulta histórica.
                    </p>
                </div>

                <div className="flex flex-wrap gap-2">
                    <button
                        type="button"
                        className={botao + " bg-indigo-600 text-white"}
                        disabled={guardar.isPending}
                        onClick={() => iniciar()}
                    >
                        Nova rubrica
                    </button>

                    <button
                        type="button"
                        className={botao}
                        disabled={guardar.isPending}
                        onClick={onClose}
                    >
                        Fechar gestão
                    </button>
                </div>
            </div>

            <label className="block max-w-xs text-sm">
                Filtrar rubricas
                <select
                    className={campo}
                    value={filtro}
                    onChange={e =>
                        setFiltro(e.target.value as typeof filtro)
                    }
                >
                    <option value="todas">Todas</option>
                    <option value="credito">Créditos</option>
                    <option value="desconto">Descontos</option>
                </select>
            </label>

            {mensagem && (
                <p role="status" className="text-sm text-emerald-700">
                    {mensagem}
                </p>
            )}

            {modo && (
                <form
                    data-testid="fin-rubrica-form"
                    className="space-y-3 rounded-lg border bg-slate-50 p-3"
                    onSubmit={e => {
                        e.preventDefault();
                        if (valido && !guardar.isPending) {
                            guardar.mutate();
                        }
                    }}
                >
                    <h3 className="font-semibold">
                        {modo === "nova"
                            ? "Criar rubrica"
                            : "Editar rubrica"}
                    </h3>

                    <fieldset
                        disabled={guardar.isPending}
                        className="grid min-w-0 gap-3 sm:grid-cols-2"
                    >
                        <label className="text-sm">
                            Designação da rubrica

                            <input
                                className={campo}
                                value={nome}
                                maxLength={120}
                                required
                                disabled={nomeProtegido}
                                onChange={e => {
                                    setNome(e.target.value);

                                    if (modo === "nova") {
                                        setCodigo(
                                            e.target.value
                                                .normalize("NFD")
                                                .replace(/[\u0300-\u036f]/g, "")
                                                .toLowerCase()
                                                .replace(/[^a-z0-9]+/g, "_")
                                                .replace(/^_+|_+$/g, "")
                                                .slice(0, 63)
                                        );
                                    }
                                }}
                            />
                        </label>

                        <label className="text-sm">
                            Código interno

                            <input
                                className={campo}
                                value={codigo}
                                required
                                maxLength={63}
                                pattern="[a-z][a-z0-9_]{1,62}"
                                disabled={modo === "editar"}
                                onChange={e =>
                                    setCodigo(e.target.value)
                                }
                            />
                        </label>

                        <label className="text-sm">
                            Natureza da rubrica

                            <select
                                className={campo}
                                value={natureza}
                                disabled={modo === "editar"}
                                onChange={e =>
                                    setNatureza(e.target.value as Natureza)
                                }
                            >
                                <option value="credito">Crédito</option>
                                <option value="desconto">Desconto</option>
                            </select>
                        </label>

                        <label className="text-sm">
                            Ordem de apresentação

                            <input
                                type="number"
                                className={campo}
                                value={ordem}
                                required
                                min={0}
                                max={9999}
                                step={1}
                                onChange={e =>
                                    setOrdem(e.target.value)
                                }
                            />
                        </label>

                        {modo === "editar" && (
                            <label className="flex items-center gap-2 text-sm">
                                <input
                                    type="checkbox"
                                    checked={ativo}
                                    onChange={e =>
                                        setAtivo(e.target.checked)
                                    }
                                />
                                Rubrica ativa
                            </label>
                        )}
                    </fieldset>

                    {nomeProtegido && (
                        <p className="text-xs text-slate-600">
                            Designação protegida por histórico ou
                            informação indisponível.
                        </p>
                    )}

                    {guardar.isError && (
                        <p role="alert" className="text-sm text-red-700">
                            Não foi possível guardar a rubrica.
                            Verifique o código, os campos e as
                            permissões e tente novamente.
                        </p>
                    )}

                    <div className="flex flex-wrap gap-2">
                        <button
                            type="submit"
                            disabled={!valido || guardar.isPending}
                            className={botao + " bg-indigo-600 text-white"}
                        >
                            {guardar.isPending
                                ? "A guardar..."
                                : "Guardar rubrica"}
                        </button>

                        <button
                            type="button"
                            className={botao}
                            disabled={guardar.isPending}
                            onClick={() => {
                                guardar.reset();
                                setModo(null);
                            }}
                        >
                            Cancelar
                        </button>
                    </div>
                </form>
            )}

            <div className="grid gap-2 md:grid-cols-2 xl:grid-cols-3">
                {rubricas.filter(r =>
                    filtro === "todas" || r.natureza === filtro
                ).map(r => (
                    <div
                        key={r.id}
                        data-testid={`fin-gerir-rubrica-${r.id}`}
                        className="flex min-w-0 flex-wrap items-center justify-between gap-2 rounded-lg border p-3"
                    >
                        <div className="min-w-0 break-words">
                            <p className="text-sm font-semibold">
                                {r.nome}
                            </p>

                            <p className="text-xs text-slate-500">
                                {r.natureza === "credito"
                                    ? "Crédito"
                                    : "Desconto"}
                                {" · Ordem "}{r.ordem}
                                {" · "}{r.ativo ? "Ativa" : "Inativa"}
                            </p>

                            {r.tem_movimentos && (
                                <p className="text-xs text-slate-500">
                                    Com histórico
                                </p>
                            )}
                        </div>

                        <button
                            type="button"
                            className={botao}
                            disabled={guardar.isPending}
                            onClick={() => iniciar(r)}
                        >
                            Editar rubrica
                        </button>
                    </div>
                ))}
            </div>

            {!rubricas.some(r =>
                filtro === "todas" || r.natureza === filtro
            ) && (
                <p className="text-sm text-slate-500">
                    Nenhuma rubrica neste filtro.
                </p>
            )}
        </section>
    );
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

    const [gestaoRubricas, setGestaoRubricas] = useState(false);
    const [mes, setMes] = useState(mesAtual);
    const [natureza, setNatureza] = useState<Natureza>("credito");
    const [rubricaId, setRubricaId] = useState("");
    const [pesquisa, setPesquisa] = useState("");
    const [novoAberto, setNovoAberto] = useState(false);
    const [resumoAberto, setResumoAberto] = useState(false);

    const [celulaSelecionada, setCelula] = useState<{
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

    const semanaDaCelula = semanas.find(
        s => s.id === celulaSelecionada?.semana.id
    );

    const celula =
        celulaSelecionada &&
        semanaDaCelula &&
        selecionada &&
        selecionada.id === celulaSelecionada.rubrica.id
            ? {
                ...celulaSelecionada,
                semana: semanaDaCelula,
                rubrica: selecionada,
            }
            : null;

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

    function itensDaCelula(
        motoristaId: string,
        coluna: ReturnType<typeof colunasDoMes>[number]
    ): Item[] {
        const semana = semanas.find(s =>
            s.ano_iso === coluna.ano &&
            s.numero_semana === coluna.numero
        );

        if (!semana) return [];

        return itens.data?.find(
            s => s.semanaId === semana.id
        )?.apuramentos.find(
            a => a.motorista_id === motoristaId
        )?.itens ?? [];
    }

    function totalMotorista(id: string) {
        return totalItens(
            colunas.flatMap(c => itensDaCelula(id, c))
        );
    }

    function totalSemana(c: ReturnType<typeof colunasDoMes>[number]) {
        return totalItens(
            motoristas.flatMap(m => itensDaCelula(m.id, c))
        );
    }

    function totalGeral() {
        return totalItens(
            motoristas.flatMap(m =>
                colunas.flatMap(c => itensDaCelula(m.id, c))
            )
        );
    }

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

            <div className="space-y-3">
                <div
                    data-testid="fin-filtros"
                    className="flex flex-wrap items-end gap-3"
                >
                    <FinanceiroPeriodo
                        periodo={mes}
                        onChange={periodo => {
                            if (periodo === mes) return;

                            setMes(periodo);
                            setCelula(null);
                            setNovoAberto(false);
                        }}
                    />

                    <label className="flex min-w-0 flex-1 flex-col gap-1 sm:max-w-xs">
                        <span className="text-xs font-medium text-slate-500">
                            Motorista
                        </span>

                        <input
                            aria-label="Pesquisar motorista"
                            placeholder="Pesquisar motorista..."
                            value={pesquisa}
                            onChange={e => setPesquisa(e.target.value)}
                            className="h-10 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm shadow-sm focus:border-indigo-400 focus:outline-none focus:ring-2 focus:ring-indigo-100"
                        />
                    </label>
                </div>

                <div
                    data-testid="fin-barra-acoes"
                    className="flex max-w-full flex-wrap items-center gap-2"
                >
                    {(["credito", "desconto"] as const).map(tipo => (
                        <button
                            key={tipo}
                            type="button"
                            aria-pressed={natureza === tipo}
                            onClick={() => {
                                setNatureza(tipo);
                                setCelula(null);
                                setNovoAberto(false);
                                setRubricaId("");
                            }}
                            className={`${botao} flex h-10 shrink-0 items-center whitespace-nowrap ${
                                natureza === tipo
                                    ? "border-indigo-600 bg-indigo-600 text-white"
                                    : "border-slate-200 bg-white text-slate-600 hover:bg-slate-50"
                            }`}
                        >
                            {tipo === "credito" ? "Créditos" : "Descontos"}
                        </button>
                    ))}

                    <button
                        type="button"
                        className={`${botao} flex h-10 shrink-0 items-center whitespace-nowrap border-indigo-200 bg-white text-indigo-700 hover:bg-indigo-50`}
                        aria-expanded={resumoAberto}
                        onClick={() => setResumoAberto(v => !v)}
                    >
                        {resumoAberto
                            ? "Ocultar resumo semanal"
                            : "Resumo semanal"}
                    </button>

                    {canWrite && dados.isSuccess && (
                        <button
                            type="button"
                            disabled={preparacao.isPending}
                            onClick={() =>
                                preparacao.mutate({ tipo: "rubricas" })
                            }
                            className="flex h-10 shrink-0 items-center whitespace-nowrap rounded-lg border border-indigo-200 bg-indigo-50 px-4 text-sm font-semibold text-indigo-700 hover:bg-indigo-100 disabled:opacity-50"
                        >
                            Inicializar rubricas padrão
                        </button>
                    )}
                    {canWrite && dados.isSuccess && (
                        <button
                            type="button"
                            data-testid="fin-abrir-rubricas"
                            aria-expanded={gestaoRubricas}
                            disabled={gestaoRubricas || preparacao.isPending}
                            className={`${botao} flex h-10 shrink-0 items-center whitespace-nowrap border-slate-200 bg-white text-slate-700 hover:bg-indigo-50 disabled:opacity-50`}
                            onClick={() => {
                                setCelula(null);
                                setNovoAberto(false);
                                setResumoAberto(false);
                                setGestaoRubricas(true);
                            }}
                        >
                            Gerir rubricas
                        </button>
                    )}
                </div>

                {canWrite && dados.isSuccess && gestaoRubricas && (
                    <FinanceiroGestaoRubricas
                        tenantId={tenantId}
                        rubricas={dados.data.rubricas}
                        onClose={() => setGestaoRubricas(false)}
                        onAlteracao={() => {
                            setCelula(null);
                            setNovoAberto(false);
                        }}
                    />
                )}

                {canWrite && dados.isSuccess &&
                 colunas.some(c =>
                    !semanas.some(s =>
                        s.ano_iso === c.ano &&
                        s.numero_semana === c.numero
                    )
                 ) && (
                    <div className="flex flex-wrap items-center gap-2">
                        <span className="text-xs font-medium text-slate-500">
                            Semanas por abrir:
                        </span>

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
                                className="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 hover:bg-slate-50 disabled:opacity-50"
                            >
                                Abrir semana {c.numero}
                            </button>
                        ))}
                    </div>
                )}
            </div>

            {resumoAberto && dados.isSuccess && (
                <FinanceiroResumoSemanal
                    key={`${tenantId}-${mes}`}
                    tenantId={tenantId}
                    semanas={semanas}
                    canWrite={canWrite}
                    onTransicao={() => {
                        setCelula(null);
                        setNovoAberto(false);
                    }}
                />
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

                                        <div className="mt-1 text-xs font-medium text-slate-600">
                                            {estadoFinanceiro(
                                                semanas.find(s =>
                                                    s.ano_iso === c.ano &&
                                                    s.numero_semana === c.numero
                                                )?.estado
                                            )}
                                        </div>
                                    </th>
                                ))}
                                <th className="min-w-36 border-l bg-indigo-50 p-3 text-right">
                                    Total
                                </th>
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
                                                        <IndicadorDetalhes itens={valores} />
                                                    </button>
                                                ) : (
                                                    valores.length
                                                        ? totalItens(valores)
                                                        : "—"
                                                )}
                                            </td>
                                        );
                                    })}
                                    <td
                                        data-testid={`fin-total-motorista-${m.id}`}
                                        className="border-l bg-indigo-50 p-3 text-right font-semibold tabular-nums"
                                    >
                                        {totalMotorista(m.id)}
                                    </td>
                                </tr>
                            ))}
                        </tbody>

                        <tfoot className="border-t-2 border-indigo-200 bg-slate-100 font-bold">
                            <tr>
                                <th className="sticky left-0 z-10 bg-slate-100 p-3 text-left">
                                    TOTAL VISÍVEL
                                </th>

                                {colunas.map(c => (
                                    <td
                                        key={c.chave}
                                        data-testid={`fin-total-semana-${c.chave}`}
                                        className="border-l p-3 text-right tabular-nums"
                                    >
                                        {semanas.some(s =>
                                            s.ano_iso === c.ano &&
                                            s.numero_semana === c.numero
                                        ) ? totalSemana(c) : "—"}
                                    </td>
                                ))}

                                <td
                                    data-testid="fin-total-geral"
                                    className="border-l bg-indigo-100 p-3 text-right tabular-nums"
                                >
                                    {totalGeral()}
                                </td>
                            </tr>
                        </tfoot>
                    </table>

                    <p className="border-t p-3 text-xs text-slate-500">
                        Totais dos motoristas visíveis e das semanas apresentadas.
                        Semanas que atravessam dois meses podem aparecer em ambas
                        as consultas. Não somar consultas mensais sobrepostas.
                    </p>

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

interface EventoFinanceiroSemana {
    id: string;
    acao: string;
    estado_anterior: string;
    estado_novo: string;
    motivo: string | null;
    user_id: string | null;
    created_at: string;
}

function estadoFinanceiro(estado?: string): string {
    if (!estado) return "Não registada";

    const nomes: Record<string, string> = {
        aberta: "Aberta",
        em_conferencia: "Em conferência",
        validada: "Validada",
        fechada: "Fechada",
        arquivada: "Arquivada",
    };

    return nomes[estado] ?? estado;
}

function useFinanceiroHistorico(
    tenantId: string | undefined,
    semanaId: string,
    enabled = true
) {
    return useQuery({
        queryKey: [
            "financeiro-itens",
            tenantId,
            "historico",
            semanaId,
        ],
        enabled: !!tenantId && enabled,
        retry: false,
        queryFn: async ({ signal }) => {
            const response = await api.get(
                `/api/financeiro/semanas/${semanaId}/historico`,
                { signal }
            );

            if (!Array.isArray(response.data.data)) {
                throw new Error("Histórico financeiro inválido.");
            }

            return response.data.data as EventoFinanceiroSemana[];
        },
    });
}

function FinanceiroConferencia({
    semana, tenantId, canWrite, onTransicao,
}: {
    semana: Semana;
    tenantId: string;
    canWrite: boolean;
    onTransicao: () => void;
}) {
    const queryClient = useQueryClient();

    const [acao, setAcao] = useState<
        "iniciar" | "devolver" | "validar" | "fechar" | "reverter_validacao" | null
    >(null);

    const [motivo, setMotivo] = useState("");
    const [verHistorico, setVerHistorico] = useState(false);

    const historico = useFinanceiroHistorico(
        tenantId, semana.id
    );

    const transicao = useMutation({
        mutationFn: async (dados: {
            acao: "iniciar" | "devolver" | "validar" | "fechar" | "reverter_validacao";
            motivo?: string;
        }) => {
            await api.post(
                `/api/financeiro/semanas/${semana.id}/conferencia`,
                dados
            );
        },
        onSuccess: () => {
            setAcao(null);
            setMotivo("");
            onTransicao();
        },
        onSettled: async () => {
            await Promise.all([
                queryClient.invalidateQueries({
                    queryKey: ["financeiro-base", tenantId],
                }),
                queryClient.invalidateQueries({
                    queryKey: ["financeiro-itens", tenantId],
                }),
            ]);
        },
    });

    const exigeMotivo =
        acao === "devolver" ||
        acao === "reverter_validacao";

    const acaoValida =
        acao === "iniciar"
            ? semana.estado === "aberta"
            : acao === "validar"
                ? semana.estado === "em_conferencia"
                : acao === "devolver"
                    ? semana.estado === "em_conferencia" &&
                      motivo.trim().length > 0
                    : acao === "fechar"
                        ? semana.estado === "validada"
                        : acao === "reverter_validacao"
                            ? semana.estado === "validada" &&
                              motivo.trim().length > 0
                            : false;

    const mensagensConfirmacao = {
        iniciar: "Confirma o início da conferência? A introdução de novos movimentos será bloqueada.",
        devolver: "Indique o motivo da devolução à edição.",
        validar: "Confirma a validação de todos os apuramentos? Os totais serão consolidados e os movimentos ficarão bloqueados.",
        fechar: "Confirma o fecho da semana? Os valores ficarão protegidos contra alterações. O fecho não representa uma liquidação.",
        reverter_validacao: "A validação anterior ficará preservada no histórico. A semana regressará à conferência.",
    };

    const rotulosConfirmacao = {
        iniciar: "Confirmar início",
        devolver: "Confirmar devolução",
        validar: "Confirmar validação",
        fechar: "Confirmar fecho",
        reverter_validacao: "Confirmar reversão",
    };

    const rotulosEventos: Record<string, string> = {
        conferencia_iniciada: "Conferência iniciada",
        devolvida_edicao: "Devolvida à edição",
        semana_validada: "Semana validada",
        semana_fechada: "Semana fechada",
        validacao_revertida: "Validação revertida",
    };

    const operacaoDisponivel =
        canWrite &&
        historico.isSuccess &&
        !historico.isFetching;

    const botao =
        "rounded-lg border px-3 py-2 text-sm font-medium disabled:opacity-50";

    return (
        <section
            data-testid="fin-conferencia"
            className="space-y-3 rounded-xl border bg-slate-50 p-4"
        >
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h3 className="font-semibold">
                    Conferência financeira
                </h3>

                <span
                    data-testid="fin-estado-semana"
                    className={
                        "rounded-full px-3 py-1 text-xs font-semibold " +
                        (semana.estado === "aberta"
                            ? "bg-emerald-100 text-emerald-800"
                            : semana.estado === "em_conferencia"
                                ? "bg-amber-100 text-amber-800"
                                : "bg-slate-200 text-slate-700")
                    }
                >
                    {estadoFinanceiro(semana.estado)}
                </span>
            </div>

            {semana.estado === "aberta" && (
                <p className="text-sm text-slate-600">
                    A semana permite novos lançamentos.
                </p>
            )}

            {semana.estado === "em_conferencia" && (
                <p className="rounded-lg bg-amber-50 p-3 text-sm text-amber-900">
                    Novos lançamentos bloqueados.
                    Os movimentos manuais pendentes podem ser
                    corrigidos ou anulados.
                </p>
            )}

            {semana.estado === "validada" && (
                <div className="space-y-1 rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-900">
                    <p className="font-semibold">
                        Apuramento validado
                    </p>
                    <p>
                        Os totais foram consolidados.
                        Pode fechar a semana ou reverter a validação
                        mediante indicação do motivo.
                    </p>
                </div>
            )}

            {semana.estado === "fechada" && (
                <div
                    data-testid="fin-fecho-protegido"
                    className="space-y-1 rounded-lg border border-slate-200 bg-white p-3 text-sm"
                >
                    <p className="font-semibold text-slate-800">
                        Apuramento fechado e protegido
                    </p>
                    <p className="text-slate-600">
                        Os movimentos e totais estão bloqueados.
                        Eventuais ajustes deverão ser efetuados
                        nas rubricas correspondentes de uma semana
                        posterior aberta.
                    </p>
                    <p className="text-xs text-slate-500">
                        O fecho não confirma o pagamento aos motoristas.
                    </p>
                </div>
            )}

            {historico.isError && (
                <div className="rounded-lg border bg-white p-3 text-sm">
                    A conferência ou o histórico estão temporariamente
                    indisponíveis. As consultas financeiras continuam
                    disponíveis.

                    <button
                        type="button"
                        className="ml-2 underline"
                        onClick={() => void historico.refetch()}
                    >
                        Tentar novamente
                    </button>
                </div>
            )}

            <div className="flex flex-wrap gap-2">
                {operacaoDisponivel &&
                 semana.estado === "aberta" && (
                    <button
                        type="button"
                        disabled={transicao.isPending}
                        className={botao + " bg-indigo-600 text-white"}
                        onClick={() => {
                            transicao.reset();
                            setAcao("iniciar");
                            setMotivo("");
                        }}
                    >
                        Iniciar conferência
                    </button>
                )}

                {operacaoDisponivel &&
                 semana.estado === "em_conferencia" && (
                    <button
                        type="button"
                        disabled={transicao.isPending}
                        className={botao + " bg-white"}
                        onClick={() => {
                            transicao.reset();
                            setAcao("devolver");
                            setMotivo("");
                        }}
                    >
                        Devolver à edição
                    </button>
                )}

                {operacaoDisponivel &&
                 semana.estado === "em_conferencia" && (
                    <button
                        type="button"
                        disabled={transicao.isPending}
                        className={botao + " bg-indigo-600 text-white"}
                        onClick={() => {
                            transicao.reset();
                            setAcao("validar");
                            setMotivo("");
                        }}
                    >
                        Validar semana
                    </button>
                )}

                {operacaoDisponivel &&
                 semana.estado === "validada" && (
                    <>
                        <button
                            type="button"
                            disabled={transicao.isPending}
                            className={botao + " bg-indigo-600 text-white"}
                            onClick={() => {
                                transicao.reset();
                                setAcao("fechar");
                                setMotivo("");
                            }}
                        >
                            Fechar semana
                        </button>

                        <button
                            type="button"
                            disabled={transicao.isPending}
                            className={botao + " border-amber-200 bg-white text-amber-800"}
                            onClick={() => {
                                transicao.reset();
                                setAcao("reverter_validacao");
                                setMotivo("");
                            }}
                        >
                            Reverter validação
                        </button>
                    </>
                )}

                {historico.isSuccess && (
                    <button
                        type="button"
                        aria-expanded={verHistorico}
                        className={botao + " bg-white"}
                        onClick={() => setVerHistorico(v => !v)}
                    >
                        {verHistorico
                            ? "Ocultar histórico"
                            : "Consultar histórico"}
                    </button>
                )}
            </div>

            {acao && canWrite && (
                <form
                    data-testid="fin-form-conferencia"
                    className="space-y-3 rounded-lg border bg-white p-3"
                    onSubmit={e => {
                        e.preventDefault();

                        if (
                            !acaoValida ||
                            !operacaoDisponivel ||
                            transicao.isPending
                        ) return;

                        transicao.mutate(
                            exigeMotivo
                                ? {
                                    acao,
                                    motivo: motivo.trim(),
                                }
                                : { acao }
                        );
                    }}
                >
                    <p className="text-sm">
                        {mensagensConfirmacao[acao]}
                    </p>

                    {exigeMotivo && (
                        <label className="block text-sm">
                            {acao === "devolver"
                                ? "Motivo da devolução"
                                : "Motivo da reversão"}

                            <textarea
                                aria-label={
                                    acao === "devolver"
                                        ? "Motivo da devolução"
                                        : "Motivo da reversão"
                                }
                                className="mt-1 w-full rounded-lg border p-2"
                                required
                                maxLength={2000}
                                disabled={transicao.isPending}
                                value={motivo}
                                onChange={e => setMotivo(e.target.value)}
                            />
                        </label>
                    )}

                    <div className="flex flex-wrap gap-2">
                        <button
                            type="submit"
                            className={botao + " bg-indigo-600 text-white"}
                            disabled={
                                !acaoValida ||
                                !operacaoDisponivel ||
                                transicao.isPending
                            }
                        >
                            {transicao.isPending
                                ? "A processar..."
                                : rotulosConfirmacao[acao]}
                        </button>

                        <button
                            type="button"
                            className={botao}
                            disabled={transicao.isPending}
                            onClick={() => {
                                setAcao(null);
                                setMotivo("");
                                transicao.reset();
                            }}
                        >
                            Cancelar
                        </button>
                    </div>
                </form>
            )}

            {transicao.isError && (
                <p role="alert" className="text-sm text-red-700">
                    Não foi possível alterar o estado da semana.
                    Confirme o estado atual e as permissões.
                    {Boolean(
                        (
                            transicao.error as {
                                response?: {
                                    data?: {
                                        errors?: Record<string, unknown>;
                                    };
                                };
                            } | null
                        )?.response?.data?.errors?.imputacao
                    ) && (
                        <span className="block mt-1">
                            Existem lançamentos sem empresa atribuída.
                            Consulte os detalhes dos créditos e descontos
                            e complete as imputações antes de continuar.
                        </span>
                    )}
                </p>
            )}

            {verHistorico && historico.isSuccess && (
                <div
                    data-testid="fin-historico-semana"
                    className="space-y-2 rounded-lg border bg-white p-3"
                >
                    <h4 className="font-semibold">Histórico semanal</h4>

                    {historico.data.length === 0 && (
                        <p className="text-sm text-slate-500">
                            Nenhum evento registado.
                        </p>
                    )}

                    {historico.data.map(evento => (
                        <article
                            key={evento.id}
                            className="space-y-1 border-t py-2 text-sm"
                        >
                            <p className="font-medium">
                                {rotulosEventos[evento.acao] ?? evento.acao}
                            </p>

                            <p>
                                {estadoFinanceiro(evento.estado_anterior)}
                                {" → "}
                                {estadoFinanceiro(evento.estado_novo)}
                            </p>

                            {evento.motivo && (
                                <p className="whitespace-pre-wrap break-words">
                                    Motivo: {evento.motivo}
                                </p>
                            )}

                            <p className="break-all text-xs text-slate-500">
                                {evento.created_at}
                                {evento.user_id &&
                                    ` · Utilizador: ${evento.user_id}`}
                            </p>
                        </article>
                    ))}
                </div>
            )}
        </section>
    );
}

function FinanceiroAnularItem({
    item, tenantId,
}: {
    item: Item;
    tenantId: string;
}) {
    const queryClient = useQueryClient();
    const [aberto, setAberto] = useState(false);
    const [motivo, setMotivo] = useState("");

    const anular = useMutation({
        mutationFn: async (texto: string) => {
            await api.post(
                `/api/financeiro/itens/${item.id}/anular`,
                { motivo: texto }
            );
        },
        onSuccess: () => {
            setAberto(false);
            setMotivo("");
        },
        onSettled: async () => {
            await Promise.all([
                queryClient.invalidateQueries({
                    queryKey: ["financeiro-itens", tenantId],
                }),
                queryClient.invalidateQueries({
                    queryKey: ["financeiro-base", tenantId],
                }),
            ]);
        },
    });

    return (
        <div
            data-testid={`fin-anular-${item.id}`}
            className="mt-2"
        >
            {!aberto ? (
                <button
                    type="button"
                    className="rounded-lg border border-red-200 px-3 py-1.5 text-red-700"
                    onClick={() => {
                        anular.reset();
                        setAberto(true);
                    }}
                >
                    Anular movimento
                </button>
            ) : (
                <form
                    className="w-60 space-y-2 whitespace-normal rounded-lg border border-red-200 bg-red-50 p-3"
                    onSubmit={e => {
                        e.preventDefault();

                        if (
                            !motivo.trim() ||
                            anular.isPending
                        ) return;

                        anular.mutate(motivo.trim());
                    }}
                >
                    <p className="text-xs text-red-800">
                        O movimento será preservado no histórico,
                        mas deixará de integrar os totais.
                    </p>

                    <label className="block text-sm">
                        Motivo da anulação
                        <textarea
                            aria-label="Motivo da anulação"
                            className="mt-1 w-full rounded border bg-white p-2"
                            value={motivo}
                            maxLength={2000}
                            required
                            disabled={anular.isPending}
                            onChange={e => setMotivo(e.target.value)}
                        />
                    </label>

                    <button
                        type="submit"
                        disabled={
                            !motivo.trim() ||
                            anular.isPending
                        }
                        className="rounded-lg bg-red-700 px-3 py-2 text-white disabled:opacity-50"
                    >
                        {anular.isPending
                            ? "A anular..."
                            : "Confirmar anulação"}
                    </button>

                    <button
                        type="button"
                        disabled={anular.isPending}
                        className="ml-2 text-sm underline"
                        onClick={() => {
                            setAberto(false);
                            setMotivo("");
                            anular.reset();
                        }}
                    >
                        Cancelar
                    </button>

                    {anular.isError && (
                        <p role="alert" className="text-xs text-red-700">
                            Não foi possível anular o movimento.
                            Confirme o seu estado atual.
                        </p>
                    )}
                </form>
            )}
        </div>
    );
}

interface TotaisFinanceiros {
    creditos: string;
    descontos: string;
    saldo: string;
}

interface ResumoFinanceiro {
    semana: Semana;
    totais: TotaisFinanceiros;
    motoristas: Array<TotaisFinanceiros & {
        apuramento_id: string;
        motorista_id: string;
        motorista_nome: string | null;
    }>;
    provisorio: boolean;
}

function ValorFinanceiro({
    valor, saldo = false,
}: {
    valor: string;
    saldo?: boolean;
}) {
    const total = centimosFinanceiros(valor);

    const cor = saldo && total !== null
        ? total < 0n ? "text-red-700"
            : total > 0n ? "text-emerald-700"
            : "text-slate-700"
        : "";

    return (
        <span className={cor}>
            {formatarTotalFinanceiro(total)}
        </span>
    );
}

function FinanceiroResumoSemanal({
    tenantId, semanas, canWrite, onTransicao,
}: {
    tenantId: string;
    semanas: Semana[];
    canWrite: boolean;
    onTransicao: () => void;
}) {
    const [selecionada, setSelecionada] = useState("");

    const ordenadas = [...semanas].sort(
        (a, b) => b.data_inicio.localeCompare(a.data_inicio)
    );

    const semana = ordenadas.find(s => s.id === selecionada)
        ?? ordenadas[0];

    const resumo = useQuery({
        queryKey: [
            "financeiro-itens",
            tenantId,
            "resumo",
            semana?.id,
        ],
        enabled: !!semana,
        queryFn: async ({ signal }) => {
            if (!semana) throw new Error("Semana indisponível.");

            const response = await api.get(
                `/api/financeiro/semanas/${semana.id}/resumo`,
                { signal }
            );

            const data = response.data as ResumoFinanceiro;

            if (
                data.semana?.id !== semana.id ||
                !data.totais ||
                !Array.isArray(data.motoristas) ||
                typeof data.provisorio !== "boolean"
            ) {
                throw new Error("Resumo financeiro inválido.");
            }

            return data;
        },
        staleTime: 0,
    });

    const campos = [
        ["creditos", "Créditos", "Total de créditos"],
        ["descontos", "Descontos", "Total de descontos"],
        ["saldo", "Saldo", "Saldo líquido"],
    ] as const;

    return (
        <section
            data-testid="fin-resumo-semanal"
            className="min-w-0 space-y-4 rounded-xl border border-slate-200 bg-white p-4"
        >
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 className="font-bold text-slate-900">
                        Resumo financeiro semanal
                    </h2>
                    <p className="text-xs text-slate-500">
                        Apuramento de toda a organização.
                    </p>
                </div>

                {semana && (
                    <label className="text-sm">
                        Semana do resumo
                        <select
                            aria-label="Semana do resumo"
                            className="ml-2 rounded-lg border p-2"
                            value={semana.id}
                            onChange={e => setSelecionada(e.target.value)}
                        >
                            {ordenadas.map(s => (
                                <option key={s.id} value={s.id}>
                                    Semana {s.numero_semana}/{s.ano_iso}
                                    {" · "}
                                    {dataCurta(s.data_inicio)}
                                    {" – "}
                                    {dataCurta(s.data_fim)}
                                </option>
                            ))}
                        </select>
                    </label>
                )}
            </div>

            {!semana && (
                <p className="text-sm text-slate-500">
                    Não existem semanas financeiras registadas neste período.
                </p>
            )}

            {semana && (
                <FinanceiroConferencia
                    key={semana.id}
                    semana={semana}
                    tenantId={tenantId}
                    canWrite={canWrite}
                    onTransicao={onTransicao}
                />
            )}

            {semana && (
                <FinanceiroObrigacoes
                    key={`${tenantId}-${semana.id}-${semana.estado}`}
                    tenantId={tenantId}
                    semanaId={semana.id}
                    estado={semana.estado}
                    canWrite={canWrite}
                    motoristas={resumo.data?.motoristas ?? []}
                />
            )}

            {semana && resumo.isPending && (
                <p>A carregar resumo semanal...</p>
            )}

            {resumo.isError && (
                <div role="alert" className="rounded-lg bg-red-50 p-3 text-sm text-red-700">
                    Não foi possível consultar o resumo financeiro.
                    <button
                        type="button"
                        className="ml-2 underline"
                        onClick={() => void resumo.refetch()}
                    >
                        Tentar novamente
                    </button>
                </div>
            )}

            {resumo.isSuccess && (
                <>
                    {semana && (
                        <FinanceiroExportar
                            key={`${tenantId}:${semana.id}`}
                            semana={semana}
                        />
                    )}
                    <p className="text-sm font-medium text-slate-600">
                        {resumo.data.provisorio
                            ? "Apuramento provisório"
                            : "Apuramento consolidado"}
                        {" · "}
                        {resumo.isFetching
                            ? "A atualizar..."
                            : `Semana ${resumo.data.semana.numero_semana}`}
                    </p>

                    <div className="grid gap-3 sm:grid-cols-3">
                        {campos.map(([campo, , titulo]) => (
                            <div
                                key={campo}
                                className="rounded-lg border bg-slate-50 p-3"
                            >
                                <p className="text-sm text-slate-500">
                                    {titulo}
                                </p>
                                <p
                                    data-testid={`fin-resumo-${campo}`}
                                    className="break-words text-xl font-bold"
                                >
                                    <ValorFinanceiro
                                        valor={resumo.data.totais[campo]}
                                        saldo={campo === "saldo"}
                                    />
                                </p>
                            </div>
                        ))}
                    </div>

                    <div className="overflow-x-auto rounded-lg border">
                        <table className="w-full min-w-max text-sm">
                            <thead className="bg-slate-100">
                                <tr>
                                    <th className="sticky left-0 bg-slate-100 p-3 text-left">
                                        Motorista
                                    </th>
                                    {campos.map(([campo, titulo]) => (
                                        <th key={campo} className="p-3 text-right">
                                            {titulo}
                                        </th>
                                    ))}
                                </tr>
                            </thead>

                            <tbody>
                                {resumo.data.motoristas.map(m => (
                                    <tr
                                        key={m.apuramento_id}
                                        data-testid={`fin-resumo-motorista-${m.motorista_id}`}
                                        className="border-t"
                                    >
                                        <td className="sticky left-0 bg-white p-3 font-medium">
                                            {m.motorista_nome ?? m.motorista_id}
                                        </td>

                                        {campos.map(([campo]) => (
                                            <td
                                                key={campo}
                                                data-testid={`fin-resumo-${m.motorista_id}-${campo}`}
                                                className="p-3 text-right tabular-nums"
                                            >
                                                <ValorFinanceiro
                                                    valor={m[campo]}
                                                    saldo={campo === "saldo"}
                                                />
                                            </td>
                                        ))}
                                    </tr>
                                ))}
                            </tbody>

                            <tfoot className="border-t bg-indigo-50 font-bold">
                                <tr>
                                    <th className="p-3 text-left">TOTAL</th>

                                    {campos.map(([campo]) => (
                                        <td key={campo} className="p-3 text-right">
                                            <ValorFinanceiro
                                                valor={resumo.data.totais[campo]}
                                                saldo={campo === "saldo"}
                                            />
                                        </td>
                                    ))}
                                </tr>
                            </tfoot>
                        </table>
                    </div>

                    {resumo.data.motoristas.length === 0 && (
                        <p className="text-sm text-slate-500">
                            Ainda não existem apuramentos nesta semana.
                        </p>
                    )}
                </>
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
    const [detalhes, setDetalhes] = useState(() => formDetalhes());
    const [regularizacao, setRegularizacao] = useState(false);
    const [dataOrigem, setDataOrigem] = useState("");
    const [motivoRegularizacao, setMotivoRegularizacao] = useState("");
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
                    detalhes: detalhesParaApi(detalhes, montante),
                    data_referencia: data,
                    chave_idempotencia: chave,
                    ...(regularizacao ? {
                        regularizacao: {
                            data_origem: dataOrigem,
                            motivo: motivoRegularizacao.trim(),
                        },
                    } : {}),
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

                if (!/^\d{1,13}(\.\d{1,2})?$/.test(montante) || !/[1-9]/.test(montante)) {
                    setErro("Preencha um valor válido.");
                    return;
                }

                try {
                    detalhesParaApi(detalhes, montante);
                } catch (e) {
                    setErro(e instanceof Error ? e.message : "Detalhes inválidos.");
                    return;
                }

                if (regularizacao && (
                    !dataOrigem ||
                    dataOrigem >= semana.data_inicio ||
                    !motivoRegularizacao.trim()
                )) {
                    setErro("Indique uma data de origem anterior e o motivo da regularização.");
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
                    Descrição (opcional)
                    <textarea
                        maxLength={255}
                        value={descricao}
                        onChange={e => setDescricao(e.target.value)}
                        className={inputClass}
                    />
                </label>
                <CamposDetalhes d={detalhes} onChange={setDetalhes} />
                <div className="space-y-2 rounded-lg border border-indigo-200 p-3 sm:col-span-2">
                    <label className="flex items-center gap-2 text-sm font-medium">
                        <input
                            type="checkbox"
                            checked={regularizacao}
                            onChange={e => setRegularizacao(e.target.checked)}
                        />
                        Regularização de semana fechada
                    </label>

                    {regularizacao && (
                        <>
                            <p className="text-xs text-slate-600">
                                O ajuste é lançado nesta semana.
                                A semana de origem permanece inalterada.
                                Atribua depois o movimento à empresa responsável.
                            </p>

                            <label className="block text-sm font-medium">
                                Data da semana de origem
                                <input
                                    type="date"
                                    required
                                    value={dataOrigem}
                                    onChange={e => setDataOrigem(e.target.value)}
                                    className={inputClass}
                                />
                            </label>

                            <label className="block text-sm font-medium">
                                Motivo da regularização
                                <textarea
                                    required
                                    maxLength={2000}
                                    value={motivoRegularizacao}
                                    onChange={e => setMotivoRegularizacao(e.target.value)}
                                    className={inputClass}
                                />
                            </label>
                        </>
                    )}
                </div>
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
    const [imputacaoId, setImputacaoId] = useState<string | null>(null);
    const itemImputacao = itens.find(i => i.id === imputacaoId);

    const canEdit =
        permissions.can("financeiro", "configurar") &&
        ["aberta", "em_conferencia"].includes(semana.estado);

    const historico = useFinanceiroHistorico(
        tenant?.id,
        semana.id,
        canEdit
    );

    const canAnular =
        canEdit &&
        !!tenant &&
        historico.isSuccess &&
        !historico.isFetching;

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

            {tenant && itemImputacao && (
                <FinanceiroImputacao
                    key={`${tenant.id}-${itemImputacao.id}`}
                    tenantId={tenant.id}
                    itemId={itemImputacao.id}
                    descricao={itemImputacao.descricao}
                    valor={itemImputacao.valor}
                    canEdit={canEdit && itemImputacao.estado === "pendente"}
                    onClose={() => setImputacaoId(null)}
                />
            )}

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
                                        {item.descricao || "—"}
                                        <InfoDetalhes item={item} />

                                        {tenant && (
                                            <div className="mt-2">
                                                <button
                                                    type="button"
                                                    data-testid={`fin-empresa-item-${item.id}`}
                                                    onClick={() => setImputacaoId(item.id)}
                                                    className="rounded-md border border-slate-200 px-2 py-1 text-xs text-indigo-700 hover:bg-indigo-50"
                                                >
                                                    Empresa do lançamento
                                                </button>
                                            </div>
                                        )}
                                    </td>
                                    <td className="p-3">
                                        {origens[item.origem_tipo] ?? item.origem_tipo}
                                    </td>
                                    <td
                                        data-testid={`fin-estado-item-${item.id}`}
                                        className="p-3"
                                    >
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

                                        {canAnular &&
                                         tenant &&
                                         item.estado === "pendente" &&
                                         item.origem_tipo === "manual" && (
                                            <FinanceiroAnularItem
                                                item={item}
                                                tenantId={tenant.id}
                                            />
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
    const [descricao, setDescricao] = useState(item.descricao ?? "");
    const [detalhes, setDetalhes] = useState(() => formDetalhes(item.detalhes));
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
                    detalhes: detalhesParaApi(detalhes, valor.trim().replace(",", ".")),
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
                    data < semana.data_inicio ||
                    data > semana.data_fim
                ) {
                    setErro("Verifique o valor e a data.");
                    return;
                }

                try {
                    detalhesParaApi(detalhes, montante);
                } catch (e) {
                    setErro(e instanceof Error ? e.message : "Detalhes inválidos.");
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
                    Descrição (opcional)
                    <textarea
                        maxLength={255}
                        value={descricao}
                        onChange={e => setDescricao(e.target.value)}
                        className={inputClass}
                    />
                </label>
                <CamposDetalhes d={detalhes} onChange={setDetalhes} />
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
