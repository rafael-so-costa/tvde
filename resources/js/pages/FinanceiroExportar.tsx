import { useEffect, useRef, useState } from "react";
import api from "../lib/api";

type Formato = "xlsx" | "pdf";

export default function FinanceiroExportar({ semana }: {
    semana: {
        id: string;
        ano_iso: number;
        numero_semana: number;
    };
}) {
    const [ocupado, setOcupado] = useState<Formato | null>(null);
    const [erro, setErro] = useState("");
    const pedido = useRef<AbortController | null>(null);

    useEffect(() => () => {
        pedido.current?.abort();
    }, []);

    async function exportar(formato: Formato) {

        if (pedido.current) return;

        const controller = new AbortController();

        pedido.current = controller;

        setOcupado(formato);
        setErro("");

        try {

            const r = await api.get(
                `/api/financeiro/semanas/${semana.id}/exportar/${formato}`,
                {
                    responseType: "blob",
                    signal: controller.signal,
                }
            );

            const mime = formato === "xlsx"
                ? "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                : "application/pdf";

            if (controller.signal.aborted) return;

            if (
                !(r.data instanceof Blob) ||
                !r.data.size ||
                r.data.type.split(";")[0] !== mime
            ) {
                throw new Error("Formato inválido");
            }

            const url = URL.createObjectURL(r.data);
            const a = document.createElement("a");

            a.href = url;

            a.download =
                `frotapro-semana-${semana.ano_iso}-${String(semana.numero_semana).padStart(2,"0")}.${formato}`;

            document.body.appendChild(a);

            a.click();
            a.remove();

            window.setTimeout(
                () => URL.revokeObjectURL(url),
                1000
            );

        } catch {

            if (!controller.signal.aborted) {
                setErro(
                    "Não foi possível exportar. Para extratos muito extensos, utilize Excel."
                );
            }

        } finally {

            if (pedido.current === controller) {

                pedido.current = null;

                if (!controller.signal.aborted) {
                    setOcupado(null);
                }
            }
        }
    }

    return (
        <div className="space-y-2">
            <div className="flex flex-wrap gap-2">
                {(["xlsx", "pdf"] as const).map(f => (
                    <button
                        key={f}
                        type="button"
                        disabled={ocupado !== null}
                        onClick={() => void exportar(f)}
                        className="rounded-lg border border-indigo-200 bg-white px-3 py-2 text-sm font-semibold text-indigo-700 disabled:opacity-50"
                    >
                        {ocupado === f
                            ? "A exportar…"
                            : f === "xlsx"
                                ? "Exportar Excel"
                                : "Exportar PDF"}
                    </button>
                ))}
            </div>

            {erro && (
                <p role="alert" className="text-sm text-red-700">
                    {erro}
                </p>
            )}
        </div>
    );
}