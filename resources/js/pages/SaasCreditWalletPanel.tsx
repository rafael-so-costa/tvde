import { useState } from "react";
import { useQuery } from "@tanstack/react-query";
import api from "../lib/api";

type WalletScope = "tenant" | "backoffice";

type WalletView = "grants" | "movements";
type MovementKind = "grant" | "reserve" | "consume" | "release";

const movementLabels: Record<MovementKind, string> = {
    grant: "Crédito atribuído",
    reserve: "Crédito reservado",
    consume: "Crédito utilizado",
    release: "Reserva libertada",
};

const movementEffects: Record<MovementKind, string> = {
    grant: "Aumenta o saldo disponível",
    reserve: "Diminui o saldo disponível e aumenta o reservado",
    consume: "Transfere o reservado para consumido, sem novo débito disponível",
    release: "Devolve o reservado ao saldo disponível",
};

type WalletMovement = {
    id: string;
    kind: MovementKind;
    origin_charge_number?: string;
    amount_cents: string;
    charge_number: string;
    created_at: string;
};

type Wallet = {
    tenant_id: string;
    enabled: boolean;
    currency: "EUR";
    view: WalletView;

    total_granted_cents: string | null;
    reserved_cents: string | null;
    consumed_cents: string | null;
    available_cents: string | null;

    spending_enabled: boolean;
    partial_enabled: boolean;

    items: WalletMovement[];

    page: number;
    last_page: number;
    total: number;
};

type Props = {
    tenantId: string;
    scope?: WalletScope;
};

function isCents(value: unknown): value is string {
    return (
        typeof value === "string" &&
        /^(0|[1-9]\d*)$/.test(value) &&
        value.length <= 20
    );
}

function money(cents: string | null) {
    if (!isCents(cents)) {
        return "—";
    }

    const digits = cents.padStart(3, "0");

    const whole = digits
        .slice(0, -2)
        .replace(/\B(?=(\d{3})+(?!\d))/g, "\u00a0");

    return `${whole},${digits.slice(-2)} €`;
}

function validInteger(value: unknown): value is number {
    return (
        typeof value === "number" &&
        Number.isSafeInteger(value) &&
        value >= 0
    );
}

/**
 * Add decimal integer strings without converting
 * financial amounts to floating-point numbers.
 */
function addCents(left: string, right: string): string {
    let a = left.length - 1;
    let b = right.length - 1;
    let carry = 0;
    let result = "";

    while (a >= 0 || b >= 0 || carry > 0) {
        const x = a >= 0 ? Number(left[a--]) : 0;
        const y = b >= 0 ? Number(right[b--]) : 0;

        const sum = x + y + carry;

        result = String(sum % 10) + result;

        carry = Math.floor(sum / 10);
    }

    return result.replace(/^0+(?=\d)/, "") || "0";
}

function validateWallet(
    raw: unknown,
    tenantId: string,
    requestedPage: number,
    view: WalletView
): Wallet {
    if (!raw || typeof raw !== "object") {
        throw new Error("Resposta da carteira inválida.");
    }

    const data = raw as Wallet;

    if (
        data.tenant_id !== tenantId ||
        data.currency !== "EUR" ||
        data.view !== view ||
        typeof data.enabled !== "boolean" ||
        typeof data.spending_enabled !== "boolean" ||
        typeof data.partial_enabled !== "boolean" ||
        !Array.isArray(data.items) ||
        !validInteger(data.page) ||
        data.page < 1 ||
        (data.enabled ? data.page !== requestedPage : data.page !== 1) ||
        !validInteger(data.last_page) ||
        data.last_page < 1 ||
        !validInteger(data.total) ||
        data.items.length > 10
    ) {
        throw new Error("Carteira incompatível.");
    }

    if (!data.enabled) {
        if (
            data.total_granted_cents !== null ||
            data.reserved_cents !== null ||
            data.consumed_cents !== null ||
            data.available_cents !== null ||
            data.spending_enabled ||
            data.partial_enabled ||
            data.items.length !== 0
        ) {
            throw new Error("Estado da carteira incompatível.");
        }

        return data;
    }

    if (
        !isCents(data.total_granted_cents) ||
        !isCents(data.reserved_cents) ||
        !isCents(data.consumed_cents) ||
        !isCents(data.available_cents) ||
        (data.partial_enabled && !data.spending_enabled)
    ) {
        throw new Error("Saldos da carteira inválidos.");
    }

    const calculated = addCents(
        addCents(
            data.available_cents,
            data.reserved_cents
        ),
        data.consumed_cents
    );

    if (calculated !== data.total_granted_cents) {
        throw new Error("Composição do saldo incompatível.");
    }

    const identifiers = new Set<string>();

    for (const item of data.items) {
        if (
            !item ||
            typeof item.id !== "string" ||
            !item.id ||
            identifiers.has(item.id) ||
            !Object.hasOwn(movementLabels, item.kind) ||
            (view === "grants" && item.kind !== "grant") ||
            (view === "movements" && (
                !item.id.startsWith(`${item.kind}:`) ||
                typeof item.origin_charge_number !== "string" ||
                !item.origin_charge_number
            )) ||
            !isCents(item.amount_cents) ||
            item.amount_cents === "0" ||
            typeof item.charge_number !== "string" ||
            !item.charge_number ||
            typeof item.created_at !== "string" ||
            !Number.isFinite(Date.parse(item.created_at))
        ) {
            throw new Error("Movimento de crédito inválido.");
        }

        identifiers.add(item.id);
    }

    return data;
}

function date(value: string) {
    return new Intl.DateTimeFormat("pt-PT", {
        dateStyle: "medium",
        timeStyle: "short",
        timeZone: "Europe/Lisbon",
    }).format(new Date(value));
}

function BalanceCard({
    label,
    value,
    description,
    emphasis = false,
}: {
    label: string;
    value: string | null;
    description: string;
    emphasis?: boolean;
}) {
    return (
        <div
            className={
                emphasis
                    ? "rounded-xl border border-emerald-200 bg-emerald-50 p-4"
                    : "rounded-xl border border-slate-200 bg-slate-50 p-4"
            }
        >
            <p className="text-sm font-medium text-slate-600">
                {label}
            </p>

            <p
                className={
                    emphasis
                        ? "mt-2 break-all text-2xl font-bold text-emerald-800"
                        : "mt-2 break-all text-xl font-bold text-slate-950"
                }
            >
                {money(value)}
            </p>

            <p className="mt-2 text-xs leading-relaxed text-slate-600">
                {description}
            </p>
        </div>
    );
}

export default function SaasCreditWalletPanel({
    tenantId,
    scope = "tenant",
}: Props) {
    // A change of tenant resets pagination and local state.
    return (
        <WalletContent
            key={`${scope}:${tenantId}`}
            tenantId={tenantId}
            scope={scope}
        />
    );
}

function WalletContent({
    tenantId,
    scope = "tenant",
}: Props) {
    const [page, setPage] = useState(1);
    const [view, setView] = useState<WalletView>("movements");

    const query = useQuery({
        queryKey: [
            "saas-credit-wallet",
            scope,
            tenantId,
            page,
            view,
        ],

        queryFn: async ({ signal }) => {
            const response = await api.get(
                scope === "backoffice"
                    ? `/api/backoffice/faturacao/pagamentos-tardios/creditos/${encodeURIComponent(tenantId)}`
                    : "/api/saas/renovacao/historico/creditos",
                {
                    signal,

                    params:
                        scope === "tenant"
                            ? {
                                page,
                                view,
                                expected_tenant: tenantId,
                            }
                            : { page, view },
                }
            );

            return validateWallet(
                response.data.data,
                tenantId,
                page,
                view
            );
        },

        enabled: Boolean(tenantId),
        retry: false,
        refetchOnWindowFocus: true,
    });

    const wallet = query.data;

    return (
        <section
            className="space-y-5 rounded-2xl border border-slate-200 bg-white p-5"
            aria-label="Carteira comercial"
            aria-busy={query.isFetching}
        >
            <header className="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 className="text-lg font-bold text-slate-950">
                        Carteira comercial FrotaPro
                    </h2>

                    <p className="mt-1 text-sm text-slate-500">
                        Créditos comerciais e respetiva utilização
                        na subscrição.
                    </p>
                </div>

                <button
                    type="button"
                    disabled={query.isFetching}
                    onClick={() => void query.refetch()}
                    className="rounded-lg border px-3 py-2 text-sm font-semibold disabled:opacity-50"
                >
                    {query.isFetching
                        ? "A atualizar..."
                        : "Atualizar"}
                </button>
            </header>

            {query.isLoading ? (
                <p role="status" className="text-sm text-slate-600">
                    A consultar a carteira comercial...
                </p>
            ) : query.isError || !wallet ? (
                <p role="alert" className="text-sm text-red-700">
                    Não foi possível consultar a carteira.
                    Atualize para tentar novamente.
                </p>
            ) : !wallet.enabled ? (
                <p className="text-sm text-slate-600">
                    Carteira comercial temporariamente indisponível.
                </p>
            ) : (
                <>
                    <div
                        className="grid gap-3 sm:grid-cols-2"
                        aria-label="Saldos da carteira comercial"
                    >
                        <BalanceCard
                            label="Saldo disponível"
                            value={wallet.available_cents}
                            description="Crédito não reservado nem consumido."
                            emphasis
                        />

                        <BalanceCard
                            label="Crédito reservado"
                            value={wallet.reserved_cents}
                            description="Associado a operações ainda não concluídas."
                        />

                        <BalanceCard
                            label="Crédito consumido"
                            value={wallet.consumed_cents}
                            description="Utilizado em subscrições liquidadas."
                        />

                        <BalanceCard
                            label="Total de créditos atribuídos"
                            value={wallet.total_granted_cents}
                            description="Total histórico de créditos comerciais."
                        />
                    </div>

                    {!wallet.spending_enabled ? (
                        <p className="rounded-lg border border-slate-200 bg-slate-50 p-3 text-sm text-slate-600">
                            A utilização de novos créditos em
                            subscrições ainda não está disponível.
                            Os movimentos e saldos existentes
                            permanecem preservados.
                        </p>
                    ) : (
                        <p className="rounded-lg border border-slate-200 bg-slate-50 p-3 text-sm text-slate-600">
                            A utilização de créditos depende da
                            elegibilidade da renovação.
                            {" "}
                            {wallet.partial_enabled
                                ? "Pode estar disponível a combinação de crédito e Multibanco."
                                : "A modalidade de pagamento misto está desativada."}
                        </p>
                    )}

                    <p className="text-xs leading-relaxed text-slate-500">
                        Os créditos apresentados são créditos
                        comerciais internos do FrotaPro.
                        Não constituem saldo bancário nem um
                        comprovativo de pagamento fiscal.
                    </p>

                    <div>
                        <h3 className="font-semibold text-slate-950">
                            Extrato de créditos comerciais
                        </h3>

                        <p className="mt-1 text-xs text-slate-500">
                            Os movimentos são históricos, não entradas de dinheiro.
                            Cada reserva pode terminar em consumo ou libertação.
                        </p>
                    </div>

                    <div className="flex flex-wrap gap-2" aria-label="Tipo de extrato">
                        {(["movements", "grants"] as const).map(option => (
                            <button
                                key={option}
                                type="button"
                                aria-pressed={view === option}
                                onClick={() => {
                                    setPage(1);
                                    setView(option);
                                }}
                                className={view === option
                                    ? "rounded-lg bg-indigo-600 px-3 py-2 text-sm text-white"
                                    : "rounded-lg border px-3 py-2 text-sm"}
                            >
                                {option === "movements"
                                    ? "Todos os movimentos"
                                    : "Apenas atribuições"}
                            </button>
                        ))}
                    </div>

                    {wallet.items.length === 0 ? (
                        <p className="text-sm text-slate-500">
                            Sem movimentos de crédito nesta página.
                        </p>
                    ) : (
                        <div className="divide-y divide-slate-200">
                            {wallet.items.map(item => (
                                <div
                                    key={item.id}
                                    className="flex flex-wrap items-center justify-between gap-2 py-3"
                                >
                                    <div className="min-w-0">
                                        <p className="font-medium">
                                            {movementLabels[item.kind]}
                                        </p>

                                        <p className="break-all text-xs text-slate-500">
                                            Cobrança: {item.charge_number}
                                        </p>

                                        {item.kind !== "grant" && item.origin_charge_number && (
                                            <p className="break-all text-xs text-slate-500">
                                                Crédito de origem: {item.origin_charge_number}
                                            </p>
                                        )}

                                        <p className="text-xs text-slate-500">
                                            {movementEffects[item.kind]}
                                        </p>

                                        <p className="text-xs text-slate-500">
                                            {date(item.created_at)}
                                        </p>
                                    </div>

                                    <span className={
                                        item.kind === "grant" || item.kind === "release"
                                            ? "font-semibold text-emerald-700"
                                            : "font-semibold text-slate-900"
                                    }>
                                        {item.kind === "grant" || item.kind === "release"
                                            ? "+ "
                                            : item.kind === "reserve"
                                                ? "− "
                                                : ""}
                                        {money(item.amount_cents)}
                                    </span>
                                </div>
                            ))}
                        </div>
                    )}

                    {(wallet.last_page > 1 || page > 1) && (
                        <nav
                            aria-label="Paginação do extrato de créditos"
                            className="flex flex-wrap items-center justify-between gap-2 text-sm"
                        >
                            <button
                                type="button"
                                disabled={
                                    page <= 1 || query.isFetching
                                }
                                onClick={() =>
                                    setPage(value => Math.max(1, value - 1))
                                }
                                className="rounded border px-3 py-2 disabled:opacity-40"
                            >
                                Anterior
                            </button>

                            <span>
                                {page} / {wallet.last_page}
                                {" · "}
                                {wallet.total} movimentos
                            </span>

                            <button
                                type="button"
                                disabled={
                                    page >= wallet.last_page ||
                                    query.isFetching
                                }
                                onClick={() =>
                                    setPage(value => value + 1)
                                }
                                className="rounded border px-3 py-2 disabled:opacity-40"
                            >
                                Seguinte
                            </button>
                        </nav>
                    )}
                </>
            )}
        </section>
    );
}
