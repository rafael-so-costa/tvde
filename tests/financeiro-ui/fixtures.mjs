export async function configurarApi(context, origin, nivel = "visualizar") {
    const erros = [];
    const escritas = [];
    const eventos = [];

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

    rubricas.forEach((r, index) => {
        r.codigo ??= r.id;
        r.ordem ??= index;
    });

    const rubricaResposta = r => ({
        ...r,
        tem_movimentos: itens.some(i => i.rubrica_id === r.id),
    });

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

            if (
                method === "POST" &&
                p === "/api/financeiro/rubricas"
            ) {
                if (
                    typeof dados.nome !== "string" ||
                    !dados.nome.trim() ||
                    dados.nome.length > 120 ||
                    !/^[a-z][a-z0-9_]{1,62}$/.test(dados.codigo) ||
                    !["credito", "desconto"].includes(dados.natureza) ||
                    !Number.isInteger(dados.ordem) ||
                    dados.ordem < 0 ||
                    dados.ordem > 9999 ||
                    rubricas.some(r => r.codigo === dados.codigo)
                ) {
                    return answer({
                        message: "Rubrica invalida ou duplicada.",
                    }, 422);
                }

                const rubrica = {
                    id: "rubrica-nova-" + (rubricas.length + 1),
                    codigo: dados.codigo,
                    nome: dados.nome,
                    natureza: dados.natureza,
                    ordem: dados.ordem,
                    ativo: true,
                };

                rubricas.push(rubrica);

                return answer({
                    data: rubricaResposta(rubrica),
                }, 201);
            }

            const rubricaMatch = p.match(
                /^\/api\/financeiro\/rubricas\/([^/]+)$/
            );

            if (method === "PATCH" && rubricaMatch) {
                const rubrica = rubricas.find(
                    r => r.id === rubricaMatch[1]
                );

                if (!rubrica) {
                    return answer({}, 404);
                }

                const campos = Object.keys(dados);

                if (
                    !campos.length ||
                    campos.some(c =>
                        !["nome", "ordem", "ativo"].includes(c)
                    )
                ) {
                    return answer({}, 422);
                }

                if ("nome" in dados && (
                    typeof dados.nome !== "string" ||
                    !dados.nome.trim() ||
                    dados.nome.length > 120 ||
                    (
                        dados.nome !== rubrica.nome &&
                        rubricaResposta(rubrica).tem_movimentos
                    )
                )) {
                    return answer({}, 422);
                }

                if ("ordem" in dados && (
                    !Number.isInteger(dados.ordem) ||
                    dados.ordem < 0 ||
                    dados.ordem > 9999
                )) {
                    return answer({}, 422);
                }

                if ("ativo" in dados && typeof dados.ativo !== "boolean") {
                    return answer({}, 422);
                }

                Object.assign(rubrica, dados);

                return answer({
                    data: rubricaResposta(rubrica),
                });
            }

            const conferencia = p.match(
                /^\/api\/financeiro\/semanas\/([^/]+)\/conferencia$/
            );

            if (method === "POST" && conferencia) {
                const semana = semanas.find(
                    s => s.id === conferencia[1]
                );

                if (!semana) return answer({}, 404);

                const anterior = semana.estado;
                const motivo = String(dados.motivo ?? "").trim();

                if (
                    dados.acao === "iniciar" &&
                    anterior === "aberta"
                ) {
                    semana.estado = "em_conferencia";
                } else if (
                    dados.acao === "devolver" &&
                    anterior === "em_conferencia" &&
                    motivo
                ) {
                    semana.estado = "aberta";
                } else if (
                    dados.acao === "validar" &&
                    anterior === "em_conferencia"
                ) {
                    const movimentos = itens.filter(
                        i => i.semana_id === semana.id
                    );

                    if (
                        !movimentos.length ||
                        movimentos.some(i =>
                            !["pendente", "anulado"].includes(i.estado)
                        )
                    ) {
                        return answer({}, 422);
                    }

                    semana.estado = "validada";
                    semana.validada_em = new Date().toISOString();

                    for (const item of movimentos) {
                        if (item.estado === "pendente") {
                            item.estado = "validado";
                        }
                    }

                } else if (
                    dados.acao === "reverter_validacao" &&
                    anterior === "validada" &&
                    motivo
                ) {
                    semana.estado = "em_conferencia";
                    semana.validada_em = null;

                    for (const item of itens) {
                        if (
                            item.semana_id === semana.id &&
                            item.estado === "validado"
                        ) {
                            item.estado = "pendente";
                        }
                    }

                } else if (
                    dados.acao === "fechar" &&
                    anterior === "validada"
                ) {
                    semana.estado = "fechada";
                    semana.fechada_em = new Date().toISOString();

                } else {
                    return answer({}, 422);
                }

                eventos.unshift({
                    id: `evento-${eventos.length + 1}`,
                    semana_id: semana.id,
                    acao: {
                        iniciar: "conferencia_iniciada",
                        devolver: "devolvida_edicao",
                        validar: "semana_validada",
                        fechar: "semana_fechada",
                        reverter_validacao: "validacao_revertida",
                    }[dados.acao],
                    estado_anterior: anterior,
                    estado_novo: semana.estado,
                    motivo: motivo || null,
                    user_id: "user-teste",
                    created_at: new Date().toISOString(),
                });

                return answer({ data: semana });
            }

            const anular = p.match(
                /^\/api\/financeiro\/itens\/([^/]+)\/anular$/
            );

            if (method === "POST" && anular) {
                const item = itens.find(
                    i => i.id === anular[1]
                );

                if (!item) return answer({}, 404);

                const semana = semanas.find(
                    s => s.id === item.semana_id
                );

                if (
                    !["aberta", "em_conferencia"].includes(
                        semana?.estado
                    ) ||
                    item.estado !== "pendente" ||
                    item.origem_tipo !== "manual" ||
                    !String(dados.motivo ?? "").trim()
                ) {
                    return answer({}, 422);
                }

                item.estado = "anulado";

                return answer({ data: item });
            }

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
                    !["aberta", "em_conferencia"].includes(semana?.estado) ||
                    item.estado !== "pendente" ||
                    item.origem_tipo !== "manual"
                ) {
                    return answer({}, 422);
                }

                item.valor = Number(dados.valor).toFixed(2);
                item.descricao = dados.descricao;
                if (Object.hasOwn(dados, "detalhes")) {
                    item.detalhes = dados.detalhes;
                }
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
                return answer({
                    data: rubricas
                        .filter(r =>
                            !url.searchParams.get("natureza") ||
                            r.natureza === url.searchParams.get("natureza")
                        )
                        .slice()
                        .sort((a, b) => a.ordem - b.ordem ||
                            a.nome.localeCompare(b.nome, "pt-PT"))
                        .map(rubricaResposta),
                });

            case "/api/financeiro/semanas":
                return answer({
                    data: semanas.filter(s =>
                        String(s.ano_iso) === url.searchParams.get("ano")
                    ),
                });
        }

        const historico = p.match(
            /^\/api\/financeiro\/semanas\/([^/]+)\/historico$/
        );

        if (method === "GET" && historico) {
            const semana = semanas.find(
                s => s.id === historico[1]
            );

            if (!semana) return answer({}, 404);

            return answer({
                data: eventos.filter(
                    e => e.semana_id === semana.id
                ),
            });
        }

        const resumoMatch = p.match(
            /^\/api\/financeiro\/semanas\/([^/]+)\/resumo$/
        );

        if (resumoMatch) {
            const semana = semanas.find(
                s => s.id === resumoMatch[1]
            );

            if (!semana) return answer({}, 404);

            const cents = valor => {
                const [a, b = ""] = String(valor).split(".");
                return BigInt(a) * 100n + BigInt(b.padEnd(2, "0"));
            };

            const format = valor => {
                const negative = valor < 0n;
                const n = negative ? -valor : valor;

                return `${negative ? "-" : ""}${n / 100n}.${String(n % 100n).padStart(2, "0")}`;
            };

            let totalCreditos = 0n;
            let totalDescontos = 0n;

            const linhas = motoristas.flatMap(m => {
                const movimentos = itens.filter(i =>
                    i.semana_id === semana.id &&
                    i.motorista_id === m.id
                );

                if (!movimentos.length) return [];

                let creditos = 0n;
                let descontos = 0n;

                for (const i of movimentos) {
                    if (i.estado === "anulado") continue;

                    const r = rubricas.find(r => r.id === i.rubrica_id);

                    if (r?.natureza === "credito") {
                        creditos += cents(i.valor);
                    } else if (r?.natureza === "desconto") {
                        descontos += cents(i.valor);
                    }
                }

                totalCreditos += creditos;
                totalDescontos += descontos;

                return [{
                    apuramento_id: `${semana.id}-${m.id}`,
                    motorista_id: m.id,
                    motorista_nome: m.nome_completo,
                    creditos: format(creditos),
                    descontos: format(descontos),
                    saldo: format(creditos - descontos),
                }];
            });

            return answer({
                semana,
                totais: {
                    creditos: format(totalCreditos),
                    descontos: format(totalDescontos),
                    saldo: format(totalCreditos - totalDescontos),
                },
                motoristas: linhas,
                provisorio: !(
                    semana.validada_em &&
                    ["validada", "fechada"].includes(semana.estado)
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

    return { erros, escritas, semanas, rubricas, motoristas, itens, eventos };
}