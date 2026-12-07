import FinanceiroLiquidacao from "./FinanceiroLiquidacao";
import { useRef, useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import api from "../lib/api";

type Grupo = {
    apuramento_id: string; empresa_id: string;
    total_creditos: string; total_descontos: string; saldo_liquido: string;
    natureza: "a_pagar" | "a_receber" | "saldo_zero";
    itens: unknown[];
};

type Plano = {
    tenant_id: string; semana_id: string; estado_semana: string;
    plano_sha256: string; pode_gerar: boolean; liquidacao_disponivel: boolean;
    total_creditos: string; total_descontos: string; saldo_liquido: string;
    grupos: Grupo[];
    obrigacoes: Array<{id: string; apuramento_id: string; empresa_id: string}>;
};

type Empresa = {
    id: string;
    nome_empresa: string;
    ativo: boolean;
};

type Motorista = {
    apuramento_id: string;
    motorista_id: string;
    motorista_nome: string | null;
};

type Props = {
    tenantId: string;
    semanaId: string;
    estado: string;
    canWrite: boolean;
    motoristas: Motorista[];
};

function cents(v: string): bigint {
    if (
        typeof v !== "string" ||
        !/^-?\d{1,13}\.\d{2}$/.test(v)
    ) {
        throw new Error("Montante inválido.");
    }

    return BigInt(v.replace(".", ""));
}

function euros(v: bigint): string {
    const n = v < 0n ? -v : v;

    return `${v < 0n ? "-" : ""}${(n / 100n).toLocaleString("pt-PT")},${String(n % 100n).padStart(2, "0")} €`;
}

function grupoKey(g: {
    apuramento_id: string;
    empresa_id: string;
}) {
    return `${g.apuramento_id}:${g.empresa_id}`;
}

function validarPlano(raw: unknown, p: Props): Plano {
    const r = raw as Plano;

    if (
        !r ||
        r.tenant_id !== p.tenantId ||
        r.semana_id !== p.semanaId ||
        r.estado_semana !== p.estado ||
        !/^[a-f0-9]{64}$/.test(r.plano_sha256) ||
        typeof r.pode_gerar !== "boolean" ||
        r.liquidacao_disponivel !== false ||
        !Array.isArray(r.grupos) ||
        !Array.isArray(r.obrigacoes)
    ) {
        throw new Error("Plano inválido.");
    }

    let c = 0n, d = 0n;
    const keys = new Set<string>();

    for (const g of r.grupos) {
        const gc = cents(g.total_creditos);
        const gd = cents(g.total_descontos);
        const s = cents(g.saldo_liquido);

        if (
            !g.apuramento_id ||
            !g.empresa_id ||
            keys.has(grupoKey(g)) ||
            gc < 0n ||
            gd < 0n ||
            gc - gd !== s ||
            g.natureza !== (
                s > 0n ? "a_pagar"
                    : s < 0n ? "a_receber"
                    : "saldo_zero"
            ) ||
            !Array.isArray(g.itens)
        ) {
            throw new Error("Grupo inválido.");
        }

        keys.add(grupoKey(g));
        c += gc;
        d += gd;
    }

    if (
        c !== cents(r.total_creditos) ||
        d !== cents(r.total_descontos) ||
        c - d !== cents(r.saldo_liquido)
    ) {
        throw new Error("Totais divergentes.");
    }

    const obligations = new Set(
        r.obrigacoes.map(grupoKey)
    );

    if (
        r.obrigacoes.length && (
            p.estado !== "fechada" ||
            r.obrigacoes.length !== keys.size ||
            obligations.size !== keys.size ||
            r.obrigacoes.some(o =>
                !o.id || !keys.has(grupoKey(o))
            ) ||
            new Set(
                r.obrigacoes.map(o => o.id)
            ).size !== keys.size
        )
    ) {
        throw new Error("Obrigações divergentes.");
    }

    return r;
}

function erro(e: unknown): string {
    const r = (
        e as {
            response?: {
                status?: number;
                data?: {
                    errors?: Record<string, unknown>;
                };
            };
        } | null
    )?.response;

    if (r?.status === 503)
        return "Obrigações financeiras temporariamente indisponíveis.";

    if (r?.status === 401 || r?.status === 403)
        return "Não tem autorização para esta operação.";

    if (
        r?.status === 422 &&
        r.data?.errors?.imputacao
    ) {
        return "Existem lançamentos sem imputação válida. Consulte os detalhes dos movimentos.";
    }

    if (r?.status === 422)
        return "O plano foi rejeitado ou está desatualizado. Consulte novamente antes de confirmar.";

    return "Não foi possível confirmar os dados. Consulte novamente.";
}

export default function FinanceiroObrigacoes(p: Props) {
    const [aberto, setAberto] = useState(false);

    if (!["validada", "fechada"].includes(p.estado))
        return null;

    return (
        <section
            className="min-w-0 space-y-3 rounded-lg border p-3"
            data-testid="fin-obrigacoes"
        >
            <button
                type="button"
                className="rounded-lg border px-3 py-2 text-sm"
                aria-expanded={aberto}
                onClick={() => setAberto(v => !v)}
            >
                {aberto
                    ? "Ocultar obrigações"
                    : "Consultar obrigações"}
            </button>

            {aberto && <PlanoObrigacoes {...p} />}
        </section>
    );
}

function PlanoObrigacoes(p: Props) {
    const client = useQueryClient();

    const chave = [
        "financeiro-obrigacoes",
        p.tenantId,
        p.semanaId,
        p.estado
    ] as const;

    const url = `/api/financeiro/semanas/${encodeURIComponent(p.semanaId)}/obrigacoes`;

    const [confirmacao, setConfirmacao] = useState("");
    const envio = useRef(false);

    const consulta = useQuery({
        queryKey: chave,
        retry: false,
        gcTime: 0,
        refetchOnMount: "always",
        refetchOnWindowFocus: false,
        refetchOnReconnect: false,

        queryFn: async ({signal}) => {
            const [a, b] = await Promise.all([
                api.get(url, {signal}),
                api.get("/api/financeiro/contas/empresas", {signal})
            ]);

            const plano = validarPlano(a.data.data, p);
            const empresas = b.data.data as Empresa[];

            if (
                !Array.isArray(empresas) ||
                empresas.some(e =>
                    !e.id || typeof e.nome_empresa !== "string"
                ) ||
                new Set(
                    empresas.map(e => e.id)
                ).size !== empresas.length
            ) {
                throw new Error("Empresas inválidas.");
            }

            return {plano, empresas};
        }
    });

    const plano = consulta.data?.plano;

    const gerar = useMutation({
        retry: false,

        mutationFn: async (hash: string) => {
            const {data} = await api.post(url, {
                plano_sha256: hash
            });

            const r = validarPlano(data.data, p);

            if (
                r.plano_sha256 !== hash ||
                !r.grupos.length ||
                r.obrigacoes.length !== r.grupos.length
            ) {
                throw new Error("Confirmação inválida.");
            }

            return r;
        },

        onSuccess: r => {
            client.setQueryData<{
                plano: Plano;
                empresas: Empresa[];
            }>(
                chave,
                old => old ? {...old, plano: r} : old
            );
        },

        onSettled: () => {
            envio.current = false;
            setConfirmacao("");
        }
    });

    const nomeEmpresa = (id: string) =>
        consulta.data?.empresas.find(
            e => e.id === id
        )?.nome_empresa;

    const nomeMotorista = (id: string) =>
        p.motoristas.find(
            m => m.apuramento_id === id
        )?.motorista_nome;

    const nomesOk = plano?.grupos.every(g =>
        !!nomeEmpresa(g.empresa_id)?.trim() &&
        !!nomeMotorista(g.apuramento_id)?.trim()
    ) === true;

    const gerado = !!plano?.obrigacoes.length;

    const podeGerar =
        p.canWrite &&
        p.estado === "fechada" &&
        plano?.pode_gerar === true &&
        !!plano.grupos.length &&
        !gerado &&
        nomesOk &&
        !consulta.isError &&
        !consulta.isFetching &&
        !gerar.isError &&
        !gerar.isPending;

    const pagar = plano?.grupos.reduce(
        (a, g) => a + (
            g.natureza === "a_pagar"
                ? cents(g.saldo_liquido)
                : 0n
        ),
        0n
    ) ?? 0n;

    const receber = plano?.grupos.reduce(
        (a, g) => a + (
            g.natureza === "a_receber"
                ? -cents(g.saldo_liquido)
                : 0n
        ),
        0n
    ) ?? 0n;

    return (
        <div
            className="min-w-0 space-y-3"
            data-testid="fin-plano-obrigacoes"
        >
            <p className="text-sm">
                A geração de obrigações não executa pagamentos.
                Não existe compensação automática entre empresas.
            </p>

            {consulta.isFetching && (
                <p role="status">A consultar plano...</p>
            )}

            {(consulta.isError || gerar.isError) && (
                <p role="alert" className="text-red-700 text-sm">
                    {erro(
                        consulta.isError
                            ? consulta.error
                            : gerar.error
                    )}
                </p>
            )}

            <button
                type="button"
                className="rounded-lg border px-3 py-2 text-sm"
                disabled={consulta.isFetching || gerar.isPending}
                onClick={() => {
                    setConfirmacao("");
                    gerar.reset();
                    void consulta.refetch();
                }}
            >
                Atualizar plano
            </button>

            {plano && !consulta.isError && (
                <>
                    <div className="grid gap-2 sm:grid-cols-3 text-sm">

                        <div className="rounded-lg bg-slate-50 p-3">
                            A pagar aos motoristas
                            <strong
                                className="block"
                                data-testid="fin-obrigacoes-pagar"
                            >
                                {euros(pagar)}
                            </strong>
                        </div>

                        <div className="rounded-lg bg-slate-50 p-3">
                            A receber dos motoristas
                            <strong
                                className="block"
                                data-testid="fin-obrigacoes-receber"
                            >
                                {euros(receber)}
                            </strong>
                        </div>

                        <div className="rounded-lg bg-slate-50 p-3">
                            Saldo consolidado
                            <strong
                                className="block"
                                data-testid="fin-obrigacoes-saldo"
                            >
                                {euros(cents(plano.saldo_liquido))}
                            </strong>
                        </div>
                    </div>

                    {plano.grupos.map(g => (
                        <article
                            key={grupoKey(g)}
                            data-testid="fin-obrigacao-grupo"
                            className="min-w-0 break-words rounded-lg border p-3 text-sm"
                        >
                            <p className="font-semibold">
                                {nomeEmpresa(g.empresa_id)
                                    ?? `Empresa ${g.empresa_id}`}
                            </p>

                            <p>
                                {nomeMotorista(g.apuramento_id)
                                    ?? `Apuramento ${g.apuramento_id}`}
                            </p>

                            <p>
                                Créditos: {euros(cents(g.total_creditos))}
                                {" · "}
                                Descontos: {euros(cents(g.total_descontos))}
                            </p>

                            <p className="font-semibold">
                                {g.natureza === "a_pagar"
                                    ? "A pagar"
                                    : g.natureza === "a_receber"
                                        ? "A receber"
                                        : "Saldo zero"}
                                {": "}
                                {euros(
                                    g.natureza === "a_receber"
                                        ? -cents(g.saldo_liquido)
                                        : cents(g.saldo_liquido)
                                )}
                            </p>

                            <p>{g.itens.length} movimento(s)</p>

                            {gerado && <p>Obrigação registada</p>}
                {gerado && <FinanceiroLiquidacao
                    key={`${p.tenantId}:${grupoKey(g)}`}
                    tenantId={p.tenantId}
                    obrigacaoId={plano.obrigacoes.find(o=>grupoKey(o)===grupoKey(g))!.id}
                    empresaId={g.empresa_id}
                    natureza={g.natureza}
                    total={g.saldo_liquido.replace(/^-/,"")}
                    canWrite={p.canWrite && nomesOk}
                />}
                        </article>
                    ))}

                    {!nomesOk && (
                        <p role="alert">
                            Não foi possível identificar todas as empresas
                            ou motoristas. Atualize o plano.
                        </p>
                    )}

                    {!plano.grupos.length && (
                        <p>Sem obrigações a gerar.</p>
                    )}

                    {gerado ? (
                        <p role="status" className="text-green-700">
                            Obrigações geradas. Consulte a liquidação de cada obrigação.
                        </p>
                    ) : p.estado !== "fechada" ? (
                        <p>
                            Pré-visualização. A geração exige o fecho da semana.
                        </p>
                    ) : !p.canWrite || !plano.pode_gerar ? (
                        <p>Apenas consulta.</p>
                    ) : null}

                    {podeGerar && (
                        <form
                            className="space-y-2"
                            onSubmit={e => {
                                e.preventDefault();

                                if (
                                    !podeGerar ||
                                    confirmacao !== plano.plano_sha256 ||
                                    envio.current
                                ) return;

                                envio.current = true;
                                gerar.mutate(plano.plano_sha256);
                            }}
                        >
                            <label className="flex gap-2 items-start text-sm">
                                <input
                                    type="checkbox"
                                    checked={
                                        confirmacao === plano.plano_sha256
                                    }
                                    onChange={e => setConfirmacao(
                                        e.target.checked
                                            ? plano.plano_sha256
                                            : ""
                                    )}
                                />
                                Confirmo as obrigações por empresa e motorista
                            </label>

                            <button
                                type="submit"
                                disabled={
                                    confirmacao !== plano.plano_sha256
                                }
                                className="rounded-lg bg-indigo-600 px-4 py-2 text-white disabled:opacity-50"
                            >
                                Gerar obrigações
                            </button>
                        </form>
                    )}

                    {gerar.isPending && (
                        <p role="status">A gerar obrigações...</p>
                    )}
                </>
            )}
        </div>
    );
}
