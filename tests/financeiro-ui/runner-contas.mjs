import assert from "node:assert/strict";
import fs from "node:fs";
import path from "node:path";
import { createRequire } from "node:module";
import { createServer } from "vite";
import react from "@vitejs/plugin-react";
import tailwindcss from "@tailwindcss/vite";
import { configurarApi } from "./fixtures.mjs";

const output = path.resolve(process.argv[2] ?? "");
assert.ok(process.argv[2] && fs.existsSync(output), "Relatorio ausente");

const require = createRequire(import.meta.url);

const { chromium } = require(path.join(
    process.env.LOCALAPPDATA,
    "FrotaPro/rgpd-playwright/node_modules/playwright"
));

const base = "/api/financeiro/contas";
const checks = [];

let server, browser, failure = null;

async function preparar(context, page, origin, nivel) {

    const fixture = await configurarApi(context, origin, nivel);

    const empresas = [
        { id: "10000000-0000-4000-8000-000000000001", nome_empresa: "Empresa Alfa", ativo: true },
        { id: "10000000-0000-4000-8000-000000000002", nome_empresa: "Empresa Beta", ativo: true },
        { id: "10000000-0000-4000-8000-000000000003", nome_empresa: "Empresa Antiga", ativo: false },
    ];

    const conta = (
        id, empresa_id, nome, saldo_inicial,
        ativo = true, tem_pagamentos = false
    ) => ({
        id, empresa_id, nome, tipo: "banco", moeda: "EUR",
        saldo_inicial, ativo, tem_pagamentos,
    });

    const contas = [
        conta("a", empresas[0].id, "Conta Alfa", "-12.30", true, true),
        conta("b", empresas[1].id, "Conta Beta", "50.00"),
        conta("c", empresas[2].id, "Conta Antiga", "0.00", false),
        conta("l", null, "Conta Legada", "0.00"),
    ];

    const writes = [], reads = [];
    const state = { unavailable: false };

    page.on("pageerror", error => fixture.erros.push(error.message));

    await page.route(url =>
        url.origin === origin &&
        (
            url.pathname === base ||
            url.pathname.startsWith(base + "/")
        ),
        async route => {

            const req = route.request();
            const url = new URL(req.url());
            const method = req.method();
            const answer = (json, status = 200) =>
                route.fulfill({ json, status });

            if (method === "GET") {

                reads.push(url.pathname);

                if (state.unavailable) return answer({}, 503);

                if (url.pathname === base) {
                    return answer({ data: contas });
                }

                if (url.pathname === base + "/empresas") {
                    return answer({ data: empresas });
                }

            } else {

                const dados = req.postDataJSON();

                writes.push({ method, path: url.pathname, dados });

                if (nivel !== "configurar") {
                    return answer({}, 403);
                }

                if (method === "POST" && url.pathname === base) {

                    if (contas.some(c => c.nome === dados.nome)) {
                        return answer({ message: "Nome duplicado" }, 422);
                    }

                    if (
                        !empresas.some(e => e.id === dados.empresa_id && e.ativo) ||
                        !/^-?\d{1,13}(\.\d{1,2})?$/.test(dados.saldo_inicial)
                    ) {
                        return answer({}, 422);
                    }

                    const c = {
                        ...conta("nova", dados.empresa_id, dados.nome, dados.saldo_inicial),
                        tipo: dados.tipo,
                    };

                    contas.push(c);
                    return answer({ data: c }, 201);
                }

                if (method === "PATCH") {

                    const c = contas.find(c =>
                        url.pathname === base + "/" + c.id
                    );

                    if (
                        !c || !c.empresa_id ||
                        Object.keys(dados).some(k => !["nome", "ativo"].includes(k))
                    ) {
                        return answer({}, 422);
                    }

                    if (
                        dados.ativo === true &&
                        !empresas.some(e => e.id === c.empresa_id && e.ativo)
                    ) {
                        return answer({}, 422);
                    }

                    Object.assign(c, dados);

                    return answer({ data: c });
                }
            }

            fixture.erros.push(
                `Pedido inesperado: ${method} ${url.pathname}`
            );

            return answer({}, 405);
        }
    );

    return { fixture, empresas, contas, writes, reads, state };
}

function pass(device, check) {
    checks.push({ device, check, status: "PASS" });
    console.log(`[PASS] FIN-CONTAS ${device} ${check}`);
}

try {

    server = await createServer({
        configFile: false,
        publicDir: false,
        plugins: [react(), tailwindcss()],
        cacheDir: path.join(output, "vite-cache"),
        server: {
            host: "127.0.0.1",
            port: 0,
            strictPort: true,
            hmr: false,
        },
    });

    await server.listen();

    const origin = `http://127.0.0.1:${server.httpServer.address().port}`;

    browser = await chromium.launch({ headless: true });

    for (const [device, viewport] of [
        ["desktop", { width: 1440, height: 900 }],
        ["mobile", { width: 390, height: 844 }],
    ]) {

        for (const nivel of ["configurar", "visualizar"]) {

            const context = await browser.newContext({
                viewport,
                locale: "pt-PT",
                timezoneId: "Europe/Lisbon",
                serviceWorkers: "block",
            });

            const page = await context.newPage();

            page.setDefaultTimeout(15000);
            page.setDefaultNavigationTimeout(120000);

            try {

                const a = await preparar(context, page, origin, nivel);

                const btn = name => page.getByRole("button", {
                    name, exact: true,
                });

                const card = id => page.getByTestId(`fin-conta-${id}`);
                const panel = page.getByTestId("fin-contas");
                const form = panel.locator("form");

                const nome = () => form.getByLabel("Nome da conta", { exact: true });
                const saldo = () => form.getByLabel("Saldo inicial (€)", { exact: true });
                const estado = () => form.getByLabel("Estado da conta", { exact: false });
                const empresa = () => form.getByLabel("Empresa da conta", { exact: false });

                const guardar = () => form.getByRole("button", {
                    name: "Guardar conta",
                    exact: true,
                }).click();

                page.on("requestfailed", request => {
                    const url = new URL(request.url());

                    if (url.origin === origin) {
                        console.warn(
                            "[REQUEST FAILED]",
                            url.pathname,
                            request.failure()?.errorText
                        );
                    }
                });

                page.on("pageerror", error => {
                    console.error("[PAGE ERROR]", error.message);
                });

                console.log(`[BOOT] ${device}/${nivel}: iniciar navegacao`);

                const bootStart = Date.now();

                await page.goto(
                    origin + "/tests/financeiro-ui/index.html",
                    {
                        waitUntil: "domcontentloaded",
                        timeout: 120000,
                    }
                );

                console.log(`[BOOT] DOM: ${Date.now() - bootStart}ms`);

                await page.getByRole("heading", {
                    name: "Financeiro", exact: true,
                }).waitFor({
                    state: "visible",
                    timeout: 120000,
                });

                console.log(`[BOOT] React pronto: ${Date.now() - bootStart}ms`);

                await page.getByLabel("Ano financeiro").selectOption("2026");
                await page.getByLabel("Mês financeiro").selectOption("11");
                await page.getByLabel("Pesquisar motorista").fill("Ana");

                await btn("250,00 €").waitFor();

                assert.deepEqual(a.reads, []);

                if (nivel === "configurar") {
                    pass(device, "grelha-inicial");
                }

                await btn("Contas financeiras").click();

                await card("a").getByText("-12,30 €", {
                    exact: true,
                }).waitFor();

                await card("l").getByText(
                    "Conta histórica sem empresa. Não elegível para liquidação."
                ).waitFor();

                if (nivel === "visualizar") {

                    assert.equal(await panel.getByRole("button", {
                        name: "Nova conta", exact: true,
                    }).count(), 0);

                    assert.equal(await panel.getByRole("button", {
                        name: "Editar conta", exact: true,
                    }).count(), 0);

                    assert.deepEqual(a.writes, []);
                    assert.deepEqual(a.fixture.erros, []);
                    assert.deepEqual(a.fixture.escritas, []);

                    pass(device, "consulta-sem-escrita");
                    continue;
                }

                assert.equal(await card("l").getByRole("button", {
                    name: "Editar conta",
                }).count(), 0);

                pass(device, "consulta-e-legado");

                await panel.getByLabel("Filtrar por empresa")
                    .selectOption(a.empresas[1].id);

                await card("b").waitFor();
                await card("a").waitFor({ state: "hidden" });

                await panel.getByLabel("Filtrar por empresa")
                    .selectOption("sem-empresa");

                await card("l").waitFor();
                await card("b").waitFor({ state: "hidden" });

                await panel.getByLabel("Filtrar por empresa").selectOption("");

                await panel.getByLabel("Filtrar por estado")
                    .selectOption("inativas");

                await card("c").waitFor();
                await card("a").waitFor({ state: "hidden" });

                await panel.getByLabel("Filtrar por estado")
                    .selectOption("todas");

                pass(device, "filtros");

                await btn("Nova conta").click();

                assert.equal(await empresa().locator(
                    `option[value="${a.empresas[2].id}"]`
                ).evaluate(option => option instanceof HTMLOptionElement && option.disabled), true);

                await empresa().selectOption(a.empresas[0].id);
                await nome().fill("Conta Alfa");
                await saldo().fill("1,234");
                await guardar();

                await form.getByText(
                    "Indique um saldo com até duas casas decimais.",
                    { exact: true }
                ).waitFor();

                assert.equal(a.writes.length, 0);

                pass(device, "validacao-local");

                await saldo().fill("-25,50");
                await guardar();

                await form.getByText(
                    /Dados inválidos ou nome duplicado/
                ).waitFor();

                assert.equal(a.writes.length, 1);
                assert.equal(a.contas.length, 4);

                pass(device, "duplicacao");

                await nome().fill("Conta Nova");

                await form.getByLabel("Tipo de conta")
                    .selectOption("caixa");

                await guardar();

                await card("nova").getByText("-25,50 €", {
                    exact: true,
                }).waitFor();

                assert.deepEqual(a.writes[1].dados, {
                    empresa_id: a.empresas[0].id,
                    nome: "Conta Nova",
                    tipo: "caixa",
                    saldo_inicial: "-25.50",
                });

                pass(device, "criacao");

                await card("nova").getByRole("button", {
                    name: "Editar conta",
                }).click();

                assert.equal(await saldo().count(), 0);
                assert.equal(await empresa().count(), 0);

                await nome().fill("Conta Renomeada");
                await estado().selectOption("inativa");

                await guardar();

                await card("nova").getByText("Inativa", {
                    exact: true,
                }).waitFor();

                assert.deepEqual(a.writes[2].dados, {
                    nome: "Conta Renomeada",
                    ativo: false,
                });

                pass(device, "edicao-desativacao");

                await card("nova").getByRole("button", {
                    name: "Editar conta",
                }).click();

                await estado().selectOption("ativa");

                await guardar();

                await card("nova").getByText("Ativa", {
                    exact: true,
                }).waitFor();

                assert.deepEqual(a.writes[3].dados, {
                    ativo: true,
                });

                await card("c").getByRole("button", {
                    name: "Editar conta",
                }).click();

                assert.equal(await estado().locator(
                    'option[value="ativa"]'
                ).evaluate(option => option instanceof HTMLOptionElement && option.disabled), true);

                await form.getByRole("button", {
                    name: "Cancelar", exact: true,
                }).click();

                pass(device, "reativacao-protecao");

                a.state.unavailable = true;

                await btn("Atualizar contas").click();

                await panel.getByText(
                    /Gestão de contas temporariamente indisponível/
                ).waitFor();

                await card("nova").waitFor({ state: "hidden" });

                assert.equal(await panel.getByRole("button", {
                    name: "Nova conta", exact: true,
                }).count(), 0);

                a.state.unavailable = false;

                await btn("Atualizar contas").click();
                await card("nova").waitFor();

                pass(device, "503-recuperacao");

                assert.ok(await panel.evaluate(
                    el => el.scrollWidth <= el.clientWidth + 1
                ));

                pass(device, "responsividade");

                await btn("Apuramento semanal").click();
                await btn("250,00 €").waitFor();

                assert.equal(
                    await page.getByLabel("Mês financeiro").inputValue(),
                    "11"
                );

                assert.equal(
                    await page.getByLabel("Ano financeiro").inputValue(),
                    "2026"
                );

                assert.equal(
                    await page.getByLabel("Pesquisar motorista").inputValue(),
                    "Ana"
                );

                assert.equal(a.writes.length, 4);
                assert.deepEqual(a.fixture.escritas, []);
                assert.deepEqual(a.fixture.erros, []);

                pass(device, "grelha-preservada");

            } finally {

                await context.close();
            }
        }
    }

    assert.equal(checks.length, 24);

} catch (error) {

    failure = error instanceof Error ? error.message : String(error);

    console.error(error);
    process.exitCode = 1;

} finally {

    try {

        if (browser) await browser.close();
        if (server) await server.close();

    } finally {

        fs.writeFileSync(
            path.join(output, "contas-results.json"),
            JSON.stringify({
                approved: failure === null && checks.length === 24,
                checks,
                failure,
            }, null, 2)
        );
    }
}
