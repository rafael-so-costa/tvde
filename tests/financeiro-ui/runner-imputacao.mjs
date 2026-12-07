import assert from "node:assert/strict";
import path from "node:path";
import fs from "node:fs";
import { fileURLToPath, pathToFileURL } from "node:url";
import { createRequire } from "node:module";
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

const ids = [
    "10000000-0000-4000-8000-000000000001",
    "10000000-0000-4000-8000-000000000002",
    "10000000-0000-4000-8000-000000000003",
];

const empresas = ids.map((id, i) => ({
    id,
    nome_empresa: ["Alfa", "Beta", "Inativa"][i],
    ativo: i !== 2,
    tipos_contrato_encontrados:
        i === 0 ? ["prestacao_servicos"] : [],
}));

const checks = [];

let server, browser, failure;

function pass(device, check) {
    checks.push({device, check, status: "PASS"});
    console.log(`[PASS] FIN-IMPUTACAO ${device} ${check}`);
}

async function setup(context, origin, nivel) {
    const base = await configurarApi(context, origin, nivel);

    const state = {
        reads: 0,
        writes: [],
        unavailable: false,
        reject: false,
        rows: {
            "item-1": {
                id: "imp-fechada",
                empresa_id: ids[0],
                motivo: "Histórico confirmado",
            },
            "item-2": null,
        },
    };

    await context.route(
        "**/api/financeiro/itens/*/imputacao",
        async route => {
            const req = route.request();
            const url = new URL(req.url());

            if (url.origin !== origin)
                return route.abort();

            const item = url.pathname.split("/")[4];

            const answer = (json, status = 200) =>
                route.fulfill({ json, status });

            if (!Object.hasOwn(state.rows, item))
                return answer({}, 404);

            const editavel =
                nivel === "configurar" && item === "item-2";

            if (req.method() === "GET") {
                state.reads++;

                if (state.unavailable)
                    return answer({}, 503);

                return answer({
                    data: {
                        item_id: item,
                        data_referencia:
                            item === "item-1"
                                ? "2026-11-20"
                                : "2026-11-23",
                        estado_semana:
                            item === "item-1" ? "fechada" : "aberta",
                        editavel,
                        empresas,
                        imputacao: state.rows[item],
                        confirmacao_manual_obrigatoria: true,
                    },
                });
            }

            if (req.method() !== "PATCH")
                return answer({}, 405);

            const payload = req.postDataJSON();

            state.writes.push({item, payload});

            if (!editavel)
                return answer({}, 403);

            if (
                state.reject ||
                !empresas.some(
                    e => e.id === payload.empresa_id && e.ativo
                ) ||
                !payload.motivo?.trim()
            ) {
                return answer({}, 422);
            }

            state.rows[item] = {
                id: "imp-aberta",
                ...payload,
            };

            return answer({data: state.rows[item]});
        }
    );

    const page = await context.newPage();

    page.setDefaultTimeout(15000);
    page.setDefaultNavigationTimeout(120000);

    page.on("pageerror", error => base.erros.push(error.message));

    await page.goto(
        origin + "/tests/financeiro-ui/index.html",
        {
            waitUntil: "domcontentloaded",
            timeout: 120000,
        }
    );

    await page.getByRole("button", {
        name: "Créditos", exact: true,
    }).waitFor({timeout: 120000});

    await page.getByLabel("Ano financeiro", {
        exact: true,
    }).selectOption("2026");

    await page.getByLabel("Mês financeiro", {
        exact: true,
    }).selectOption("11");

    await page.getByRole("button", {
        name: "Uber", exact: true,
    }).click();

    return {base, state, page};
}

async function openItem(page, week, id, amount) {
    const grid = page.locator("table").filter({
        has: page.getByRole("columnheader", {
            name: "Motorista", exact: true,
        }),
    });

    const header = grid.getByRole("columnheader", {
        name: new RegExp(`Semana ${week}\\b`),
    });

    await header.waitFor();

    const index = await header.evaluate(el => el.cellIndex);

    const row = grid.getByRole("row").filter({
        has: page.getByRole("cell", {
            name: "Ana Teste", exact: true,
        }),
    });

    const cell = row.getByRole("cell").nth(index)
        .getByRole("button");

    await cell.filter({hasText: amount}).waitFor();
    await cell.click();

    await page.getByTestId(`fin-empresa-item-${id}`).click();

    return page.getByTestId("fin-imputacao");
}

async function close(panel) {
    await panel.getByRole("button", {
        name: "Fechar imputação", exact: true,
    }).click();

    await panel.waitFor({state: "hidden"});
}

try {
    server = await createServer({
        root,
        configFile: false,
        publicDir: false,
        plugins: [react(), tailwindcss()],
        cacheDir: fileURLToPath(
            new URL("./vite-imputacao-cache", import.meta.url)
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
        const options = {
            viewport: {width, height},
            locale: "pt-PT",
            timezoneId: "Europe/Lisbon",
            serviceWorkers: "block",
        };

        const context = await browser.newContext(options);

        try {
            const {base, state, page} =
                await setup(context, origin, "configurar");

            const before = JSON.stringify(base.itens);
            const baseWrites = base.escritas.length;

            assert.equal(state.reads, 0);

            let panel = await openItem(
                page, 48, "item-2", "250,00 €"
            );

            await panel.getByText("Sem empresa atribuída", {
                exact: true,
            }).waitFor();

            assert.equal(state.reads, 1);

            assert.ok(await panel.evaluate(el =>
                el.scrollWidth <= el.clientWidth + 1 &&
                el.getBoundingClientRect().width <= innerWidth
            ));

            pass(device, "consulta-sem-atribuicao");

            let select = panel.getByLabel("Empresa responsável", {
                exact: true,
            });

            let reason = panel.getByLabel("Motivo da atribuição", {
                exact: true,
            });

            let save = panel.getByRole("button", {
                name: "Confirmar empresa", exact: true,
            });

            assert.equal(await select.inputValue(), "");

            assert.ok(
                await select.locator(
                    `option[value="${ids[2]}"]`
                ).evaluate(el => el.disabled)
            );

            await select.selectOption(ids[0]);

            await panel.getByTestId("fin-imputacao-evidencia")
                .filter({hasText: "prestacao_servicos"}).waitFor();

            await reason.fill("   ");

            assert.ok(await save.isDisabled());
            assert.equal(state.writes.length, 0);

            pass(device, "validacao-e-indicios");

            await reason.fill("Contrato confirmado");

            state.reject = true;

            await save.click();

            await panel.getByRole("alert")
                .filter({hasText: "rejeitada"}).waitFor();

            assert.equal(
                await reason.inputValue(),
                "Contrato confirmado"
            );

            assert.equal(state.rows["item-2"], null);

            pass(device, "rejeicao-preserva-dados");

            state.reject = false;

            await save.click();

            await panel.getByText("Empresa atribuída com sucesso.", {
                exact: true,
            }).waitFor();

            assert.equal(state.writes.length, 2);

            assert.deepEqual(state.writes[1], {
                item: "item-2",
                payload: {
                    empresa_id: ids[0],
                    motivo: "Contrato confirmado",
                },
            });

            assert.equal(JSON.stringify(base.itens), before);

            pass(device, "guardar-sem-alterar-valores");

            await close(panel);

            await page.getByTestId("fin-empresa-item-item-2").click();

            panel = page.getByTestId("fin-imputacao");

            await panel.getByTestId("fin-imputacao-atual")
                .getByText("Alfa", {exact: true}).waitFor();

            select = panel.getByLabel("Empresa responsável", {
                exact: true,
            });

            reason = panel.getByLabel("Motivo da atribuição", {
                exact: true,
            });

            save = panel.getByRole("button", {
                name: "Confirmar empresa", exact: true,
            });

            await select.selectOption(ids[1]);

            assert.equal(await reason.inputValue(), "");
            assert.ok(await save.isDisabled());

            await panel.getByTestId("fin-imputacao-evidencia")
                .filter({hasText: "Sem relação contratual"}).waitFor();

            await reason.fill("Documentação complementar");

            await save.click();

            await panel.getByTestId("fin-imputacao-atual")
                .getByText("Beta", {exact: true}).waitFor();

            assert.deepEqual(state.writes[2], {
                item: "item-2",
                payload: {
                    empresa_id: ids[1],
                    motivo: "Documentação complementar",
                },
            });

            pass(device, "alteracao-justificada");

            await close(panel);

            panel = await openItem(
                page, 47, "item-1", "785,50 €"
            );

            await panel.getByText("Apenas consulta.", {
                exact: true,
            }).waitFor();

            assert.equal(await panel.locator("form").count(), 0);

            await panel.getByText("Histórico confirmado", {
                exact: true,
            }).waitFor();

            pass(device, "semana-fechada");

            await close(panel);

            state.unavailable = true;

            await page.getByTestId("fin-empresa-item-item-1").click();

            panel = page.getByTestId("fin-imputacao");

            await panel.getByRole("alert")
                .filter({
                    hasText: "temporariamente indisponível",
                }).waitFor();

            assert.equal(await panel.locator("form").count(), 0);

            state.unavailable = false;

            await panel.getByRole("button", {
                name: "Repetir consulta", exact: true,
            }).click();

            await panel.getByText("Histórico confirmado", {
                exact: true,
            }).waitFor();

            assert.equal(state.writes.length, 3);
            assert.equal(base.escritas.length, baseWrites);
            assert.equal(JSON.stringify(base.itens), before);
            assert.deepEqual(base.erros, []);

            pass(device, "503-recuperacao");

        } finally {
            await context.close();
        }

        const readonly = await browser.newContext(options);

        try {
            const {base, state, page} =
                await setup(readonly, origin, "visualizar");

            const panel = await openItem(
                page, 48, "item-2", "250,00 €"
            );

            await panel.getByText("Apenas consulta.", {
                exact: true,
            }).waitFor();

            assert.equal(await panel.locator("form").count(), 0);
            assert.equal(state.writes.length, 0);
            assert.equal(base.escritas.length, 0);
            assert.deepEqual(base.erros, []);

            pass(device, "permissoes-consulta");

        } finally {
            await readonly.close();
        }
    }

    assert.equal(checks.length, 16);

} catch (error) {
    failure = String(error);
    console.error(error);

} finally {
    if (browser) await browser.close();
    if (server) await server.close();

    fs.writeFileSync(
        path.join(report, "imputacao-results.json"),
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
