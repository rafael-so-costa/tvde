import assert from "node:assert/strict";
import fs from "node:fs";
import path from "node:path";
import { createRequire } from "node:module";
import { fileURLToPath, pathToFileURL } from "node:url";
import { createServer } from "vite";
import react from "@vitejs/plugin-react";
import tailwindcss from "@tailwindcss/vite";

const root = process.env.FROTAPRO_FIN_UI_ROOT;
const report = process.env.FROTAPRO_FIN_UI_REPORT;

const { chromium } = createRequire(import.meta.url)(
    process.env.FROTAPRO_FIN_UI_PLAYWRIGHT
);

const { configurarApi } = await import(
    pathToFileURL(
        path.join(root, "tests/financeiro-ui/fixtures.mjs")
    ).href
);

const checks = [];

let server, browser, failure;

function pass(device, check) {
    checks.push({device, check, status: "PASS"});
    console.log(`[PASS] FIN-OBRIGACOES ${device} ${check}`);
}

const empresas = [
    {id: "alfa", nome_empresa: "Empresa Alfa", ativo: true},
    {id: "beta", nome_empresa: "Empresa Beta", ativo: false},
];

async function setup(context, origin, nivel, validated = false) {
    const base = await configurarApi(context, origin, nivel);

    base.itens.find(i => i.id === "item-1").valor = "650.00";

    base.itens.push({
        ...base.itens.find(i => i.id === "item-1"),
        id: "item-obrigacao-desconto",
        rubrica_id: "comissao",
        valor: "100.00",
    });

    if (validated) {
        base.semanas.find(
            s => s.id === "semana-48"
        ).estado = "validada";

        base.itens.find(
            i => i.id === "item-2"
        ).estado = "anulado";
    }

    const state = {
        reads: 0,
        writes: [],
        hash: "a".repeat(64),
        generated: false,
        reject: false,
        unavailable: false,
        missing: false,
    };

    await context.route(
        "**/api/financeiro/contas/empresas",
        async route => {
            if (
                new URL(route.request().url()).origin !== origin ||
                route.request().method() !== "GET"
            ) return route.abort();

            return route.fulfill({
                json: {data: empresas}
            });
        }
    );

    await context.route(
        "**/api/financeiro/semanas/*/obrigacoes",
        async route => {
            const req = route.request();
            const u = new URL(req.url());

            if (u.origin !== origin)
                return route.abort();

            const id = u.pathname.split("/")[4];

            const week = base.semanas.find(
                s => s.id === id
            );

            const answer = (json, status = 200) =>
                route.fulfill({json, status});

            if (!week) return answer({}, 404);

            const closed = id === "semana-47";

            const grupos = closed ? [
                {
                    apuramento_id: id + "-ana",
                    empresa_id: "alfa",
                    total_creditos: "650.00",
                    total_descontos: "0.00",
                    saldo_liquido: "650.00",
                    natureza: "a_pagar",
                    itens: [{item_id: "item-1"}],
                },
                {
                    apuramento_id: id + "-ana",
                    empresa_id: "beta",
                    total_creditos: "0.00",
                    total_descontos: "100.00",
                    saldo_liquido: "-100.00",
                    natureza: "a_receber",
                    itens: [{item_id: "item-obrigacao-desconto"}],
                },
            ] : [];

            const plan = () => ({
                tenant_id: "tenant-teste",
                semana_id: id,
                estado_semana: week.estado,
                plano_sha256: state.hash,
                pode_gerar: closed && nivel === "configurar",
                liquidacao_disponivel: false,
                total_creditos: closed ? "650.00" : "0.00",
                total_descontos: closed ? "100.00" : "0.00",
                saldo_liquido: closed ? "550.00" : "0.00",
                grupos,
                obrigacoes: closed && state.generated
                    ? grupos.map((g, i) => ({
                        id: `obrigacao-${i}`,
                        apuramento_id: g.apuramento_id,
                        empresa_id: g.empresa_id,
                    }))
                    : [],
            });

            if (req.method() === "GET") {
                state.reads++;

                if (state.unavailable)
                    return answer({}, 503);

                if (state.missing)
                    return answer({
                        errors: {
                            imputacao: ["Movimento sem imputacao"],
                        }
                    }, 422);

                return answer({data: plan()});
            }

            if (req.method() !== "POST")
                return answer({}, 405);

            const payload = req.postDataJSON();

            state.writes.push({id, payload});

            if (nivel !== "configurar" || !closed)
                return answer({}, 403);

            if (state.reject) {
                state.hash = "b".repeat(64);
                return answer({}, 422);
            }

            if (
                Object.keys(payload).length !== 1 ||
                payload.plano_sha256 !== state.hash
            ) {
                return answer({}, 422);
            }

            state.generated = true;

            return answer({data: plan()});
        }
    );

    const page = await context.newPage();

    page.setDefaultTimeout(15000);
    page.setDefaultNavigationTimeout(120000);

    page.on("pageerror", e => base.erros.push(e.message));

    await page.goto(
        origin + "/tests/financeiro-ui/index.html",
        {
            waitUntil: "domcontentloaded",
            timeout: 120000,
        }
    );

    await page.getByRole("button", {
        name: "Créditos", exact: true
    }).waitFor({timeout: 120000});

    await page.getByLabel("Ano financeiro", {
        exact: true,
    }).selectOption("2026");

    await page.getByLabel("Mês financeiro", {
        exact: true,
    }).selectOption("11");

    await page.getByRole("button", {
        name: "Resumo semanal",
        exact: true,
    }).click();

    const resumo = page.getByTestId("fin-resumo-semanal");

    await resumo.getByLabel("Semana do resumo", {
        exact: true,
    }).selectOption("semana-48");

    await resumo.getByTestId("fin-resumo-saldo").waitFor();

    return {base, state, page, resumo};
}

try {
    server = await createServer({
        root,
        configFile: false,
        publicDir: false,
        plugins: [react(), tailwindcss()],
        cacheDir: fileURLToPath(
            new URL("./vite-obrigacoes-cache", import.meta.url)
        ),
        server: {
            host: "127.0.0.1",
            port: 0,
            strictPort: true,
            hmr: false,
        },
    });

    await server.listen();

    const address = server.httpServer.address();

    assert.ok(address && typeof address === "object");

    const origin = `http://127.0.0.1:${address.port}`;

    browser = await chromium.launch({headless: true});

    for (const [device, width, height] of [
        ["desktop", 1440, 900],
        ["mobile", 390, 844],
    ]) {
        const opts = {
            viewport: {width, height},
            locale: "pt-PT",
            timezoneId: "Europe/Lisbon",
            serviceWorkers: "block",
        };

        const ctx = await browser.newContext(opts);

        try {
            const {base, state, resumo} =
                await setup(ctx, origin, "configurar");

            const antes = JSON.stringify(base.itens);

            assert.equal(
                await resumo.getByTestId("fin-obrigacoes").count(),
                0
            );

            assert.equal(state.reads, 0);

            pass(device, "aberta-sem-consulta");

            await resumo.getByLabel("Semana do resumo", {
                exact: true,
            }).selectOption("semana-47");

            const area = resumo.getByTestId("fin-obrigacoes");

            await area.getByRole("button", {
                name: "Consultar obrigações",
                exact: true,
            }).waitFor();

            assert.equal(state.reads, 0);

            await area.getByRole("button", {
                name: "Consultar obrigações",
                exact: true,
            }).click();

            const panel = area.getByTestId("fin-plano-obrigacoes");

            const gerar = panel.getByRole("button", {
                name: "Gerar obrigações",
                exact: true,
            });

            const check = panel.getByRole("checkbox", {
                name: "Confirmo as obrigações por empresa e motorista",
            });

            await gerar.waitFor();

            assert.ok(await gerar.isDisabled());

            for (const [key, val] of [
                ["pagar", "650,00 €"],
                ["receber", "100,00 €"],
                ["saldo", "550,00 €"],
            ]) {
                assert.equal(
                    await panel.getByTestId(
                        `fin-obrigacoes-${key}`
                    ).innerText(),
                    val
                );
            }

            assert.equal(
                await panel.getByTestId("fin-obrigacao-grupo").count(),
                2
            );

            await panel.getByText("Empresa Alfa", {
                exact: true,
            }).waitFor();

            await panel.getByText("Empresa Beta", {
                exact: true,
            }).waitFor();

            assert.equal(
                await panel.getByText("Ana Teste", {
                    exact: true,
                }).count(),
                2
            );

            assert.ok(await panel.evaluate(el =>
                el.scrollWidth <= el.clientWidth + 1 &&
                el.getBoundingClientRect().width <= innerWidth
            ));

            pass(device, "plano-multiempresa");

            state.reject = true;

            await check.check();
            await gerar.click();

            await panel.getByRole("alert").filter({
                hasText: "desatualizado",
            }).waitFor();

            assert.equal(await gerar.count(), 0);
            assert.equal(state.generated, false);

            state.reject = false;

            await panel.getByRole("button", {
                name: "Atualizar plano",
                exact: true,
            }).click();

            await gerar.waitFor();

            assert.equal(await check.isChecked(), false);
            assert.ok(await gerar.isDisabled());

            pass(device, "hash-rejeitado-nova-confirmacao");

            await check.check();
            await gerar.click();

            await panel.getByText(
                "Obrigações geradas. Consulte a liquidação de cada obrigação.",
                {exact: true}
            ).waitFor();

            assert.deepEqual(state.writes, [
                {
                    id: "semana-47",
                    payload: {
                        plano_sha256: "a".repeat(64),
                    },
                },
                {
                    id: "semana-47",
                    payload: {
                        plano_sha256: "b".repeat(64),
                    },
                },
            ]);

            assert.equal(await gerar.count(), 0);

            pass(device, "geracao-confirmada");

            await area.getByRole("button", {
                name: "Ocultar obrigações",
                exact: true,
            }).click();

            await area.getByRole("button", {
                name: "Consultar obrigações",
                exact: true,
            }).click();

            await panel.getByText(
                "Obrigações geradas. Consulte a liquidação de cada obrigação.",
                {exact: true}
            ).waitFor();

            assert.equal(state.writes.length, 2);
            assert.equal(await gerar.count(), 0);

            pass(device, "consulta-sem-duplicacao");

            state.unavailable = true;

            await panel.getByRole("button", {
                name: "Atualizar plano",
                exact: true,
            }).click();

            await panel.getByRole("alert").filter({
                hasText: "temporariamente indisponíveis",
            }).waitFor();

            assert.equal(await gerar.count(), 0);

            state.unavailable = false;
            state.missing = true;

            await panel.getByRole("button", {
                name: "Atualizar plano",
                exact: true,
            }).click();

            await panel.getByRole("alert").filter({
                hasText: "sem imputação válida",
            }).waitFor();

            state.missing = false;

            await panel.getByRole("button", {
                name: "Atualizar plano",
                exact: true,
            }).click();

            await panel.getByText(
                "Obrigações geradas. Consulte a liquidação de cada obrigação.",
                {exact: true}
            ).waitFor();

            assert.equal(JSON.stringify(base.itens), antes);
            assert.equal(base.escritas.length, 0);
            assert.deepEqual(base.erros, []);

            pass(device, "503-e-imputacao-recuperacao");

        } finally {
            await ctx.close();
        }

        const pre = await browser.newContext(opts);

        try {
            const {base, state, resumo} =
                await setup(pre, origin, "configurar", true);

            const area = resumo.getByTestId("fin-obrigacoes");

            await area.getByRole("button", {
                name: "Consultar obrigações",
                exact: true,
            }).click();

            await area.getByText(
                "Pré-visualização. A geração exige o fecho da semana.",
                {exact: true}
            ).waitFor();

            await area.getByText(
                "Sem obrigações a gerar.",
                {exact: true}
            ).waitFor();

            assert.equal(
                await area.getByRole("button", {
                    name: "Gerar obrigações",
                    exact: true,
                }).count(),
                0
            );

            assert.equal(state.writes.length, 0);
            assert.deepEqual(base.erros, []);

            pass(device, "validada-e-zero");

        } finally {
            await pre.close();
        }

        const read = await browser.newContext(opts);

        try {
            const {base, state, resumo} =
                await setup(read, origin, "visualizar");

            await resumo.getByLabel("Semana do resumo", {
                exact: true,
            }).selectOption("semana-47");

            const area = resumo.getByTestId("fin-obrigacoes");

            await area.getByRole("button", {
                name: "Consultar obrigações",
                exact: true,
            }).click();

            await area.getByText("Apenas consulta.", {
                exact: true,
            }).waitFor();

            assert.equal(
                await area.getByRole("button", {
                    name: "Gerar obrigações",
                    exact: true,
                }).count(),
                0
            );

            assert.equal(state.writes.length, 0);
            assert.deepEqual(base.erros, []);

            pass(device, "permissoes-consulta");

        } finally {
            await read.close();
        }
    }

    assert.equal(checks.length, 16);

} catch (e) {

    failure = String(e);
    console.error(e);

} finally {

    if (browser) await browser.close();
    if (server) await server.close();

    fs.writeFileSync(
        path.join(report, "obrigacoes-results.json"),
        JSON.stringify({
            approved: !failure && checks.length === 16,
            checks,
            failure,
        }, null, 2),
        "utf8"
    );
}

if (failure || checks.length !== 16)
    process.exitCode = 1;
