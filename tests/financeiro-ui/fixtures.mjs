export async function configurarApi(context, origin, nivel = "visualizar") {
    const erros = [];
    const escritas = [];

    const tenant = {
        id: "tenant-teste",
        nome: "Frota Teste",
        ativo: true,
    };

    const semanas = [
        {
            id: "semana-47",
            ano_iso: 2026,
            numero_semana: 47,
            data_inicio: "2026-11-16",
            data_fim: "2026-11-22",
            estado: "fechada",
        },
        {
            id: "semana-48",
            ano_iso: 2026,
            numero_semana: 48,
            data_inicio: "2026-11-23",
            data_fim: "2026-11-29",
            estado: "aberta",
        },
    ];

    const rubricas = [
        { id: "uber", nome: "Uber", natureza: "credito", ativo: true },
        { id: "bolt", nome: "Bolt", natureza: "credito", ativo: true },
        { id: "pop", nome: "POP", natureza: "credito", ativo: true },
        { id: "comissao", nome: "Comissão", natureza: "desconto", ativo: true },
        { id: "portagens", nome: "Portagens", natureza: "desconto", ativo: true },
    ];

    const motoristas = [
        { id: "ana", nome_completo: "Ana Teste", ativo: true },
        { id: "bruno", nome_completo: "Bruno Teste", ativo: false },
    ];

    const itens = [
        {
            id: "item-1",
            semana_id: "semana-47",
            motorista_id: "ana",
            rubrica_id: "uber",
            valor: "785.50",
            descricao: "Viagens semanais",
            data_referencia: "2026-11-20",
            origem_tipo: "manual",
            estado: "validado",
        },
        {
            id: "item-2",
            semana_id: "semana-48",
            motorista_id: "ana",
            rubrica_id: "uber",
            valor: "250.00",
            descricao: "Viagens em curso",
            data_referencia: "2026-11-23",
            origem_tipo: "manual",
            estado: "pendente",
        },
    ];

    await context.route("**/*", async route => {
        const request = route.request();
        const url = new URL(request.url());

        if (url.origin !== origin) {
            return route.abort();
        }

        const p = url.pathname;
        const method = request.method();

        const answer = (json, status = 200) =>
            route.fulfill({ status, json });

        if (!p.startsWith("/api/")) {
            if (method !== "GET") {
                return route.abort();
            }

            return route.continue();
        }

        if (method !== "GET") {
            escritas.push({
                path: p,
                method,
                dados: request.postDataJSON(),
            });

            if (nivel !== "configurar") {
                return answer({}, 403);
            }

            const dados = request.postDataJSON();

            const criar = p.match(
                /^\/api\/financeiro\/semanas\/([^/]+)\/itens$/
            );

            if (method === "POST" && criar) {
                const semana = semanas.find(
                    s => s.id === criar[1]
                );

                if (!semana || semana.estado !== "aberta") {
                    return answer({}, 422);
                }

                const rubrica = rubricas.find(
                    r => r.id === dados.rubrica_id && r.ativo
                );

                if (!rubrica || !motoristas.some(
                    m => m.id === dados.motorista_id
                )) {
                    return answer({}, 422);
                }

                const existente = itens.find(i =>
                    i.chave_idempotencia === dados.chave_idempotencia
                    && dados.chave_idempotencia
                );

                if (existente) {
                    return answer({ data: existente });
                }

                const item = {
                    ...dados,
                    id: "item-teste-" + (itens.length + 1),
                    semana_id: semana.id,
                    valor: Number(dados.valor).toFixed(2),
                    origem_tipo: "manual",
                    estado: "pendente",
                };

                itens.push(item);

                return answer({ data: item }, 201);
            }

            const editar = p.match(
                /^\/api\/financeiro\/itens\/([^/]+)$/
            );

            if (method === "PATCH" && editar) {
                const item = itens.find(
                    i => i.id === editar[1]
                );

                if (!item) {
                    return answer({}, 404);
                }

                const semana = semanas.find(
                    s => s.id === item.semana_id
                );

                if (
                    semana?.estado !== "aberta" ||
                    item.estado !== "pendente" ||
                    item.origem_tipo !== "manual"
                ) {
                    return answer({}, 422);
                }

                item.valor = Number(dados.valor).toFixed(2);
                item.descricao = dados.descricao;
                item.data_referencia = dados.data_referencia;

                return answer({ data: item });
            }

            return answer({}, 404);
        }

        switch (p) {
            case "/api/user":
                return answer({
                    user: {
                        id: "user-teste",
                        name: "Utilizador Teste",
                        roles: [],
                        super_admin: false,
                    },
                });

            case "/api/tenant-options":
                return answer({ data: [tenant] });

            case "/api/tenant-context":
                return answer({ tenant_id: tenant.id });

            case "/api/permissoes-atuais":
                return answer({
                    data: { financeiro: nivel },
                    capabilities: {
                        manage_employee_permissions: false,
                    },
                });

            case "/api/financeiro/motoristas":
                return answer({ data: motoristas });

            case "/api/financeiro/rubricas":
                return answer({ data: rubricas });

            case "/api/financeiro/semanas":
                return answer({
                    data: semanas.filter(s =>
                        String(s.ano_iso) === url.searchParams.get("ano")
                    ),
                });
        }

        const match = p.match(
            /^\/api\/financeiro\/semanas\/([^/]+)\/itens$/
        );

        if (match) {
            const semana = semanas.find(s => s.id === match[1]);

            if (!semana) {
                return answer({}, 404);
            }

            return answer({
                semana,
                apuramentos: motoristas.map(m => ({
                    motorista_id: m.id,
                    itens: itens.filter(i =>
                        i.semana_id === semana.id &&
                        i.motorista_id === m.id &&
                        i.rubrica_id === url.searchParams.get("rubrica_id")
                    ),
                })),
            });
        }

        erros.push("API inesperada: " + p);

        return answer({}, 404);
    });

    return { erros, escritas, semanas, rubricas, motoristas, itens };
}