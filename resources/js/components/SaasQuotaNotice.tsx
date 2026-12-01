import type { SaasQuota } from '../lib/useSaasQuota';

interface Props {
    quota?: SaasQuota;
    loading: boolean;
    failed: boolean;
    onRetry: () => void;
}

export default function SaasQuotaNotice({
    quota,
    loading,
    failed,
    onRetry,
}: Props) {
    const labels = {
        empresas: 'empresas',
        motoristas: 'motoristas',
        veiculos: 'veículos',
        utilizadores: 'utilizadores',
    };

    if (loading && !quota) {
        return (
            <section
                aria-live="polite"
                data-quota-state="loading"
                className="mb-6 rounded-2xl border border-slate-200 bg-white p-5 text-sm text-slate-500"
            >
                A consultar os limites do plano...
            </section>
        );
    }

    if (failed || !quota) {
        return (
            <section
                role="status"
                data-quota-state="unavailable"
                className="mb-6 rounded-2xl border border-amber-200 bg-amber-50 p-5"
            >
                <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div className="min-w-0">
                        <p className="text-sm font-semibold text-amber-900">
                            Informação do plano indisponível
                        </p>
                        <p className="mt-1 text-sm text-amber-800">
                            Não foi possível consultar os limites ou não possui
                            autorização para esta consulta.
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={onRetry}
                        disabled={loading}
                        className="shrink-0 rounded-lg border border-amber-300 bg-white px-4 py-2 text-sm font-semibold text-amber-900 disabled:opacity-50"
                    >
                        Tentar novamente
                    </button>
                </div>
            </section>
        );
    }

    const unlimited = quota.limit === null;
    const exceeded = quota.excess > 0;
    const blocked = !quota.can_create;

    const percentage = quota.limit === null
        ? 0
        : quota.limit === 0
            ? 100
            : Math.min(100, Math.max(
                0, quota.used / quota.limit * 100
            ));

    const state = unlimited
        ? 'unlimited'
        : exceeded
            ? 'exceeded'
            : blocked
                ? 'reached'
                : 'available';

    const description = unlimited
        ? 'O seu plano não tem limite definido para este recurso.'
        : exceeded
            ? 'Utilização acima do limite contratado.'
            : blocked
                ? 'Limite do plano atingido.'
                : `${quota.remaining} vagas disponíveis.`;

    return (
        <section
            aria-live="polite"
            aria-busy={loading}
            data-quota-state={state}
            className="mb-6 rounded-2xl border border-slate-200 bg-white p-5"
        >
            <div className="flex flex-wrap items-center justify-between gap-3">
                <h2 className="text-sm font-semibold text-slate-700">
                    Utilização do plano — {labels[quota.resource].charAt(0).toUpperCase() + labels[quota.resource].slice(1)}
                </h2>
                <span className="font-semibold tabular-nums text-slate-900">
                    {quota.used} / {quota.limit ?? '∞'}
                </span>
            </div>

            {!unlimited && (
                <div
                    role="progressbar"
                    aria-label={`Utilização de ${labels[quota.resource]}`}
                    aria-valuemin={0}
                    aria-valuemax={100}
                    aria-valuenow={Math.round(percentage)}
                    className="mt-3 h-2 overflow-hidden rounded-full bg-slate-100"
                >
                    <div
                        className={`h-full rounded-full ${
                            blocked
                                ? 'bg-red-500'
                                : 'bg-emerald-500'
                        }`}
                        style={{ width: `${percentage}%` }}
                    />
                </div>
            )}

            <p className={`mt-3 text-sm font-medium ${
                blocked
                    ? 'text-red-700'
                    : 'text-emerald-700'
            }`}>
                {description}
            </p>

            {blocked && (
                <p className="mt-1 text-sm text-slate-500">
                    {quota.resource === 'utilizadores'
                        ? 'As operações que necessitem de uma nova vaga de acesso estão bloqueadas. Os registos sem acesso e as operações que não consumam quota continuam disponíveis, de acordo com as suas permissões.'
                        : 'Novos registos que consumam quota estão bloqueados. Os registos existentes permanecem disponíveis, de acordo com as suas permissões.'}
                </p>
            )}

            {loading && (
                <p className="mt-2 text-xs text-slate-500">
                    A atualizar a utilização...
                </p>
            )}
        </section>
    );
}