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

    browser = await chromium.launch({
        headless: true,
    });

    for (const [nome, viewport] of [
        ["desktop", { width: 1440, height: 900 }],
        ["mobile", { width: 390, height: 844 }],
    ]) {
        const context = await browser.newContext({
            viewport,
            locale: "pt-PT",
            timezoneId: "Europe/Lisbon",
            serviceWorkers: "block",
        });

        const api = await configurarApi(
            context, origin, "visualizar"
        );

        const page = await context.newPage();

        page.on("pageerror", error =>
            api.erros.push(error.message)
        );

        try {
            await page.goto(
                origin + "/tests/financeiro-ui/index.html"
            );

            await page.getByRole("heading", {
                name: "Financeiro", exact: true,
            }).waitFor();

            await page.getByLabel(
                "Mês financeiro"
            ).fill("2026-11");

            await page.getByText(
                "Ana Teste", { exact: true }
            ).waitFor();

            await page.getByText(
                "Bruno Teste", { exact: false }
            ).waitFor();

            await page.getByRole("button", {
                name: "785,50 €", exact: true,
            }).waitFor();

            await page.getByRole("button", {
                name: "250,00 €", exact: true,
            }).waitFor();

            await page.screenshot({
                path: `${output}/${nome}-grelha.png`,
                fullPage: true,
            });

            await page.getByRole("button", {
                name: "785,50 €", exact: true,
            }).click();

            await page.getByText(
                "Viagens semanais", { exact: true }
            ).waitFor();

            assert.equal(await page.getByRole("button", {
                name: "Editar", exact: true,
            }).count(), 0);

            await page.screenshot({
                path: `${output}/${nome}-detalhes.png`,
                fullPage: true,
            });

            await page.getByRole("button", {
                name: "Fechar detalhes",
            }).click();

            await page.getByRole("button", {
                name: "250,00 €", exact: true,
            }).click();

            await page.getByText(
                "Viagens em curso", { exact: true }
            ).waitFor();

            assert.equal(await page.getByRole("button", {
                name: "Editar", exact: true,
            }).count(), 0);

            assert.equal(await page.getByRole("button", {
                name: "Inicializar rubricas padrão",
            }).count(), 0);

            await page.getByRole("button", {
                name: "Descontos", exact: true,
            }).click();

            await page.getByRole("button", {
                name: "Comissão", exact: true,
            }).waitFor();

            await page.getByRole("button", {
                name: "Portagens", exact: true,
            }).waitFor();

            await page.screenshot({
                path: `${output}/${nome}-descontos.png`,
                fullPage: true,
            });

            assert.deepEqual(api.escritas, []);
            assert.deepEqual(api.erros, []);

            console.log(`[PASS] ${nome}: grelha financeira`);
            console.log(`[PASS] ${nome}: consulta de lancamentos`);
            console.log(`[PASS] ${nome}: permissao de leitura`);
            console.log(`[PASS] ${nome}: creditos e descontos`);

        } catch (error) {
            await page.screenshot({
                path: `${output}/${nome}-erro.png`,
                fullPage: true,
            });

            throw error;

        } finally {
            await context.close();
        }
    }

    console.log("[OK] Dois cenarios aprovados.");
    console.log("Capturas: " + path.resolve(output));

} finally {
    if (browser) await browser.close();
    if (server) await server.close();
}