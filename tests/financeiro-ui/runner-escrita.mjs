import assert from "node:assert/strict";
import path from "node:path";
import fs from "node:fs";
import { createRequire } from "node:module";
import { createServer } from "vite";
import { configurarApi } from "./fixtures.mjs";

const require = createRequire(import.meta.url);

const { chromium } = require(path.join(
    process.env.LOCALAPPDATA,
    "FrotaPro/rgpd-playwright/node_modules/playwright"
));

const origin = "http://127.0.0.1:5181";
const output = "storage/app/preview-audit/financeiro-ui";

fs.mkdirSync(output, { recursive: true });

let server;
let browser;

try {
    server = await createServer({
        configFile: path.resolve(
            "tests/rgpd-ui/vite.config.mjs"
        ),
        server: {
            host: "127.0.0.1",
            port: 5181,
            strictPort: true,
        },
    });

    await server.listen();

    browser = await chromium.launch({ headless: true });

    const context = await browser.newContext({
        viewport: { width: 1440, height: 900 },
        locale: "pt-PT",
        timezoneId: "Europe/Lisbon",
        serviceWorkers: "block",
    });

    const api = await configurarApi(
        context, origin, "configurar"
    );

    const page = await context.newPage();

    page.on("pageerror", error =>
        api.erros.push(error.message)
    );

    const celula = valor => page.getByRole("button", {
        name: valor, exact: true,
    });

    try {
        await page.goto(
            origin + "/tests/financeiro-ui/index.html"
        );

        await page.getByLabel("Mês financeiro").fill("2026-11");

        // 1. Criar lançamento

        await celula("250,00 €").click();
        await page.getByRole("button", { name: "Adicionar lançamento", exact: true }).click();

        const novo = page.locator("form").filter({
            has: page.getByRole("heading", {
                name: "Novo lançamento — Uber",
            }),
        });

        await novo.getByLabel("Valor (€)").fill("50,25");

        await novo.getByLabel("Descrição").fill(
            "Bonus de teste"
        );

        await novo.getByLabel("Data de referência").fill(
            "2026-11-24"
        );

        await novo.getByRole("button", {
            name: "Guardar lançamento",
        }).click();

        await celula("300,25 €").waitFor();

        assert.equal(api.itens.length, 3);
        assert.equal(api.escritas[0].method, "POST");
        assert.ok(api.escritas[0].dados.chave_idempotencia);

        console.log("[PASS] Criacao de lancamento");
        console.log("[PASS] Total atualizado para 300,25 EUR");

        // 2. Corrigir lançamento original

        await celula("300,25 €").click();

        const descricaoOriginal = page.getByRole("cell", {
            name: "Viagens em curso",
            exact: true,
        });

        await descricaoOriginal.first().waitFor({ state: "visible" });

        const linhaOriginal = descricaoOriginal.locator(
            'xpath=ancestor::*[self::tr or @role="row"][1]'
        );

        const paineisUber = page.getByRole("heading", {
            name: "Lan\u00e7amentos \u2014 Uber",
            exact: true,
        });

        assert.equal(await paineisUber.count(), 1, "Deve existir um unico painel Uber");
        assert.equal(await linhaOriginal.count(), 1, "O lancamento original deve aparecer uma vez");

        await linhaOriginal.getByRole("button", {
            name: "Editar",
            exact: true,
        }).click();

        const nomeGuardar = "Guardar altera\u00e7\u00f5es";
        const editar = page.locator("form").filter({
            has: page.getByRole("button", {
                name: nomeGuardar,
                exact: true,
            }),
        });
        const valorEdicao = editar.getByLabel("Valor (\u20ac)", { exact: true });

        try {
            await valorEdicao.waitFor({ state: "visible", timeout: 5000 });

            const valorOriginal = (await valorEdicao.inputValue()).trim();
            assert.match(
                valorOriginal,
                /^250(?:[.,]0{1,2})?$/,
                `O editor deve abrir com o valor original de 250 EUR: ${valorOriginal}`
            );

            await valorEdicao.fill("275,00");
            await editar.getByRole("button", {
                name: nomeGuardar,
                exact: true,
            }).click();
        } catch (error) {
            const estadoEditor = await page.evaluate(() => {
                const visiveis = seletor => [...document.querySelectorAll(seletor)]
                    .filter(elemento => elemento.getClientRects().length > 0 &&
                        getComputedStyle(elemento).visibility === "visible");

                const texto = elemento =>
                    elemento.getAttribute("aria-label") ||
                    elemento.textContent.trim();

                return {
                    titulos: visiveis("h1, h2, h3, h4, [role=heading]").map(texto),
                    botoes: [...new Set(visiveis("button, [role=button]").map(texto))]
                        .filter(Boolean),
                    formularios: visiveis("form").map(form => ({
                        titulos: [...form.querySelectorAll("h1, h2, h3, h4")].map(texto),
                        campos: [...form.querySelectorAll("label")].map(texto),
                        botoes: [...form.querySelectorAll("button")].map(texto),
                    })),
                };
            }).catch(erroDiagnostico => ({ erro: erroDiagnostico.message }));

            console.error("[ESTADO DO EDITOR]", JSON.stringify(estadoEditor, null, 2));
            throw error;
        }

        await celula("325,25 €").waitFor();

        assert.equal(api.escritas[1].method, "PATCH");
        assert.equal(api.escritas[1].path, "/api/financeiro/itens/item-2");
        assert.equal(api.itens.length, 3);

        console.log("[PASS] Edicao de lancamento");
        console.log("[PASS] Total atualizado para 325,25 EUR");

        await page.screenshot({
            path: `${output}/escrita-aprovada.png`,
            fullPage: true,
        }).catch(error => {
                console.warn(
                    "[AVISO] Screenshot indisponivel:",
                    error.message
                );
            });

        // 3. Verificar semana fechada

        await celula("785,50 €").click();

        await page.getByText("Viagens semanais", {
            exact: true,
        }).waitFor();

        assert.equal(await page.getByRole("button", {
            name: "Editar", exact: true,
        }).count(), 0);

        assert.equal(await page.getByRole("button", {
            name: "Guardar lançamento",
        }).count(), 0);

        assert.equal(api.escritas.length, 2);
        assert.deepEqual(api.erros, []);

        console.log("[PASS] Semana fechada protegida");
        console.log("[PASS] Nenhum erro JavaScript");

    } catch (error) {
        console.error("[ERRO ORIGINAL]", error);
        await page.screenshot({
            path: `${output}/escrita-erro.png`,
            fullPage: true,
        }).catch(error => {
                console.warn(
                    "[AVISO] Screenshot indisponivel:",
                    error.message
                );
            });

        throw error;
    } finally {
        await context.close();
    }

} finally {
    if (browser) await browser.close();
    if (server) await server.close();
}