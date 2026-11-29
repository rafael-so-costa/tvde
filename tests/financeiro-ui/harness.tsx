import ReactDOM from "react-dom/client";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { AuthProvider } from "../../resources/js/contexts/AuthContext";
import { TenantProvider } from "../../resources/js/contexts/TenantContext";
import FinanceiroPage from "../../resources/js/pages/FinanceiroPage";
import "../../resources/css/app.css";

const client = new QueryClient({
    defaultOptions: {
        queries: {
            retry: false,
            refetchOnWindowFocus: false,
        },
    },
});

ReactDOM.createRoot(document.getElementById("app")!).render(
    <QueryClientProvider client={client}>
        <AuthProvider>
            <TenantProvider>
                <main className="min-w-0 p-4 bg-slate-50 min-h-screen">
                    <FinanceiroPage />
                </main>
            </TenantProvider>
        </AuthProvider>
    </QueryClientProvider>
);