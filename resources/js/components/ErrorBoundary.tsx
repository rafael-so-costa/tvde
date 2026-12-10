import { Component, type ErrorInfo, type ReactNode } from "react";
import { useLocation } from "react-router-dom";

import { appBasePath } from "../lib/runtime";

// Textos com escapes unicode para nao dependerem da codificacao do editor.
const TEXTOS = {
    titulo: "Algo correu mal",
    corpo: "Ocorreu um erro inesperado ao mostrar esta p\u00e1gina. Tente recarregar. Se o problema continuar, contacte o suporte.",
    tituloVersao: "Nova vers\u00e3o dispon\u00edvel",
    corpoVersao: "A aplica\u00e7\u00e3o foi atualizada enquanto esta p\u00e1gina estava aberta. Recarregue a p\u00e1gina para continuar.",
    recarregar: "Recarregar a p\u00e1gina",
    inicio: "Ir para o in\u00edcio",
};

// Um deploy apaga os ficheiros com hash antigos: quem tinha a pagina aberta
// falha ao carregar o modulo da proxima pagina (lazy).
const PADRAO_ERRO_DE_VERSAO =
    /Failed to fetch dynamically imported module|Importing a module script failed|error loading dynamically imported module|Loading chunk .* failed|ChunkLoadError/i;

export function erroDeVersaoNova(error: unknown): boolean {
    if (!(error instanceof Error)) {
        return false;
    }

    return PADRAO_ERRO_DE_VERSAO.test(`${error.name} ${error.message}`);
}

type Props = {
    children: ReactNode;
    resetKey?: string;
};

type State = {
    error: Error | null;
};

export default class ErrorBoundary extends Component<Props, State> {
    state: State = { error: null };

    static getDerivedStateFromError(error: Error): State {
        return { error };
    }

    componentDidCatch(error: Error, info: ErrorInfo): void {
        console.error("[ErrorBoundary]", error, info.componentStack);
    }

    componentDidUpdate(anterior: Props): void {
        if (this.state.error && anterior.resetKey !== this.props.resetKey) {
            this.setState({ error: null });
        }
    }

    render(): ReactNode {
        const { error } = this.state;

        if (!error) {
            return this.props.children;
        }

        const versaoNova = erroDeVersaoNova(error);

        return (
            <div
                role="alert"
                className="flex min-h-screen items-center justify-center bg-slate-50 p-6"
            >
                <div className="max-w-md rounded-lg border border-slate-200 bg-white p-6 text-center shadow-sm">
                    <h1 className="text-lg font-semibold text-slate-900">
                        {versaoNova ? TEXTOS.tituloVersao : TEXTOS.titulo}
                    </h1>
                    <p className="mt-2 text-sm text-slate-600">
                        {versaoNova ? TEXTOS.corpoVersao : TEXTOS.corpo}
                    </p>
                    <div className="mt-5 flex justify-center gap-3">
                        <button
                            type="button"
                            onClick={() => window.location.reload()}
                            className="rounded-md bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700"
                        >
                            {TEXTOS.recarregar}
                        </button>
                        <a
                            href={appBasePath || "/"}
                            className="rounded-md border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50"
                        >
                            {TEXTOS.inicio}
                        </a>
                    </div>
                </div>
            </div>
        );
    }
}

// Repoe-se ao mudar de rota (por exemplo com o botao Voltar do browser).
export function RouteErrorBoundary({ children }: { children: ReactNode }) {
    const location = useLocation();

    return (
        <ErrorBoundary resetKey={location.pathname}>{children}</ErrorBoundary>
    );
}