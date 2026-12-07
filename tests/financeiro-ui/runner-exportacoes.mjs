import assert from "node:assert/strict";
import fs from "node:fs";
import path from "node:path";
import { createRequire } from "node:module";
import { pathToFileURL } from "node:url";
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
        path.join(root,"tests/financeiro-ui/fixtures.mjs")
    ).href
);

const results = [];

let server, browser, error = null;

try {

    server = await createServer({
        root,
        configFile:false,
        publicDir:false,
        plugins:[react(),tailwindcss()],
        cacheDir:path.join(report,"vite-cache"),
        server:{
            host:"127.0.0.1",
            port:0,
            strictPort:true,
            hmr:false
        }
    });

    await server.listen();

    const origin =
        `http://127.0.0.1:${server.httpServer.address().port}`;

    browser = await chromium.launch({headless:true});

    for (const [device,viewport] of [
        ["desktop",{width:1440,height:900}],
        ["mobile",{width:390,height:844}]
    ]) {

        const context = await browser.newContext({
            viewport,
            locale:"pt-PT",
            timezoneId:"Europe/Lisbon",
            serviceWorkers:"block",
            acceptDownloads:true
        });

        const api = await configurarApi(
            context,origin,"visualizar"
        );

        const page = await context.newPage();

        page.on("pageerror",e=>api.erros.push(e.message));

        page.setDefaultTimeout(15000);

        const requests = [];
        let fail = false;

        const bodies = {
            xlsx:Buffer.from("PK\x03\x04TEST-XLSX","binary"),
            pdf:Buffer.from("%PDF-1.7\nTEST-PDF")
        };

        const mimes = {
            xlsx:"application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
            pdf:"application/pdf"
        };

        await page.route(
            "**/api/financeiro/semanas/*/exportar/*",
            async route => {

                const request = route.request();
                const p = new URL(request.url()).pathname;

                const match = p.match(
                    /\/semanas\/([^/]+)\/exportar\/(xlsx|pdf)$/
                );

                assert.ok(match);
                assert.equal(request.method(),"GET");

                const [,week,format] = match;

                requests.push({week,format});

                if(fail) {
                    await route.fulfill({
                        status:503,
                        contentType:"application/json",
                        body:JSON.stringify({
                            message:"Exportacao indisponivel."
                        })
                    });

                    return;
                }

                await route.fulfill({
                    status:200,
                    contentType:mimes[format],
                    body:bodies[format]
                });
            }
        );

        try {

            await page.goto(
                origin+"/tests/financeiro-ui/index.html",
                {
                    waitUntil:"domcontentloaded",
                    timeout:120000
                }
            );

            await page.getByLabel(
                "Ano financeiro",{exact:true}
            ).selectOption("2026",{timeout:120000});

            await page.getByLabel(
                "Mês financeiro",{exact:true}
            ).selectOption("11");

            await page.getByRole("button",{
                name:"Resumo semanal",
                exact:true
            }).click();

            const panel = page.getByTestId(
                "fin-resumo-semanal"
            );

            await panel.getByLabel(
                "Semana do resumo",
                {exact:true}
            ).selectOption("semana-47");

            for (const [format,label] of [
                ["xlsx","Exportar Excel"],
                ["pdf","Exportar PDF"]
            ]) {

                const button = panel.getByRole("button",{
                    name:label,
                    exact:true
                });

                const [download] = await Promise.all([
                    page.waitForEvent("download"),
                    button.click()
                ]);

                assert.equal(
                    download.suggestedFilename(),
                    `frotapro-semana-2026-47.${format}`
                );

                assert.equal(await download.failure(),null);

                const bytes = fs.readFileSync(
                    await download.path()
                );

                assert.deepEqual(bytes,bodies[format]);

                assert.deepEqual(
                    requests.at(-1),
                    {week:"semana-47",format}
                );

                results.push({
                    device,
                    check:format,
                    status:"PASS"
                });

                console.log(`[PASS] ${device}: ${format}`);
            }

            fail = true;

            await panel.getByRole("button",{
                name:"Exportar PDF",
                exact:true
            }).click();

            await panel.getByRole("alert").filter({
                hasText:"Não foi possível exportar"
            }).waitFor();

            assert.equal(requests.length,3);
            assert.deepEqual(api.escritas,[]);
            assert.deepEqual(api.erros,[]);

            results.push({
                device,
                check:"erro-controlado",
                status:"PASS"
            });

            console.log(`[PASS] ${device}: erro controlado.`);

        } catch(e) {

            fs.writeFileSync(
                path.join(report,device+"-erro.html"),
                await page.content().catch(()=>""),
                "utf8"
            );

            throw e;

        } finally {

            await context.close();
        }
    }

} catch(e) {

    error = String(e);
    console.error(e);

} finally {

    if(browser) await browser.close();
    if(server) await server.close();
}

const approved = results.length===6 && !error;

fs.writeFileSync(
    path.join(report,"exportacoes-results.json"),
    JSON.stringify({results,approved,error},null,2)
);

if(!approved) process.exitCode=1;