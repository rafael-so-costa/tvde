import { useState } from "react";
import { Link, useNavigate } from "react-router-dom";
import { Building2, LoaderCircle, RefreshCw } from "lucide-react";
import { useAuth } from "../contexts/AuthContext";
import { useTenant } from "../contexts/TenantContext";
import { resolvePortalDestination } from "../lib/portal";
import { appUrl } from "../lib/runtime";

export default function MissingTenantPage() {
    const { user, logout } = useAuth();

    const {
        tenants,
        error: tenantError,
        selectTenant,
        refreshTenant,
    } = useTenant();

    const navigate = useNavigate();

    const [selected, setSelected] = useState("");
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState("");

    const currentId = tenants.some(item => item.id === selected)
        ? selected
        : tenants.length === 1
            ? tenants[0].id
            : "";

    async function handleSelect() {
        if (!currentId || busy) return;

        setBusy(true);
        setError("");

        try {
            await selectTenant(currentId);

            const path = await resolvePortalDestination("/painel");

            navigate(path, { replace: true });
        } catch {
            setError("Não foi possível selecionar a organização.");
        } finally {
            setBusy(false);
        }
    }

    async function handleRegister() {
        setBusy(true);
        setError("");

        try {
            await logout();
            window.location.assign(appUrl("/registar"));
        } catch {
            setError("Não foi possível terminar a sessão.");
            setBusy(false);
        }
    }

    async function handleRefresh() {
        setBusy(true);
        setError("");

        try {
            await refreshTenant();
        } catch {
            setError("Não foi possível atualizar as organizações.");
        } finally {
            setBusy(false);
        }
    }

    const hasOrganizations = tenants.length > 0;

    return (
        <main className="min-h-screen bg-slate-50 px-4 py-10">
            <section className="mx-auto max-w-xl rounded-3xl border border-slate-200 bg-white p-8 shadow-sm">
                <div className="mb-5 flex h-14 w-14 items-center justify-center rounded-2xl bg-indigo-100 text-indigo-700">
                    <Building2 className="h-7 w-7" />
                </div>

                <h1 className="text-2xl font-bold text-slate-950">
                    {tenantError
                        ? "Não foi possível carregar as organizações"
                        : hasOrganizations
                            ? "Selecione uma organização"
                            : "Nenhuma organização associada"}
                </h1>

                <p className="mt-4 leading-7 text-slate-600">
                    {tenantError
                        ? tenantError
                        : hasOrganizations
                            ? "Selecione a empresa para verificar a subscrição e continuar para o checkout ou painel."
                            : "Esta conta não possui nenhuma organização ativa disponível. O pagamento só pode ser apresentado quando existe uma empresa associada."}
                </p>

                {!tenantError && hasOrganizations && (
                    <div className="mt-7 space-y-4">
                        <label
                            htmlFor="tenant-choice"
                            className="block text-sm font-semibold text-slate-700"
                        >
                            Organização
                        </label>

                        <select
                            id="tenant-choice"
                            value={currentId}
                            disabled={busy}
                            onChange={event =>
                                setSelected(event.target.value)
                            }
                            className="h-12 w-full rounded-xl border border-slate-300 bg-white px-4"
                        >
                            {tenants.length > 1 && (
                                <option value="">
                                    Selecionar organização
                                </option>
                            )}

                            {tenants.map(item => (
                                <option key={item.id} value={item.id}>
                                    {item.nome}
                                </option>
                            ))}
                        </select>

                        <button
                            type="button"
                            onClick={handleSelect}
                            disabled={busy || !currentId}
                            className="w-full rounded-xl bg-indigo-600 px-5 py-3 font-semibold text-white disabled:opacity-50"
                        >
                            Continuar
                        </button>
                    </div>
                )}

                {!tenantError &&
                    !hasOrganizations &&
                    !user?.super_admin && (
                        <div className="mt-6 rounded-xl bg-slate-50 p-5">
                            <p className="text-sm text-slate-700">
                                Caso já pertença a uma empresa, peça ao
                                administrador que verifique a sua associação.
                            </p>

                            <button
                                type="button"
                                disabled={busy}
                                onClick={handleRegister}
                                className="mt-4 w-full rounded-xl bg-indigo-600 px-4 py-3 font-semibold text-white disabled:opacity-50"
                            >
                                Sair e registar nova empresa
                            </button>
                        </div>
                    )}

                {user?.super_admin && (
                    <Link
                        to="/backoffice"
                        className="mt-6 block rounded-xl bg-slate-900 px-5 py-3 text-center font-semibold text-white"
                    >
                        Aceder ao Backoffice SaaS
                    </Link>
                )}

                {error && (
                    <p role="alert" className="mt-5 rounded-xl bg-red-50 p-4 text-sm text-red-700">
                        {error}
                    </p>
                )}

                <button
                    type="button"
                    onClick={handleRefresh}
                    disabled={busy}
                    className="mt-5 flex w-full items-center justify-center gap-2 rounded-xl border border-slate-200 px-4 py-3 text-sm font-semibold text-slate-700 disabled:opacity-50"
                >
                    {busy
                        ? <LoaderCircle className="h-4 w-4 animate-spin" />
                        : <RefreshCw className="h-4 w-4" />}
                    Atualizar organizações
                </button>
            </section>
        </main>
    );
}