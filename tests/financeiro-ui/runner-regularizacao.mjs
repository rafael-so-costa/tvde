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
    pathToFileURL(path.join(root,"tests/financeiro-ui/fixtures.mjs")).href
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

    const origin = `http://127.0.0.1:${server.httpServer.address().port}`;

    browser = await chromium.launch({headless:true});

    for (const [device,viewport] of [
        ["desktop",{width:1440,height:900}],
        ["mobile",{width:390,height:844}]
    ]) {

        const context = await browser.newContext({
            viewport,
            locale:"pt-PT",
            timezoneId:"Europe/Lisbon",
            serviceWorkers:"block"
        });

        const api = await configurarApi(context,origin,"configurar");

        api.itens.find(i=>i.id==="item-1").detalhes = {
            regularizacao:{
                semana_id:"origem-46",
                apuramento_id:"apuramento-origem",
                ano_iso:2026,
                numero_semana:46,
                data_origem:"2026-11-12",
                motivo:"Acerto historico de teste"
            }
        };

        const page = await context.newPage();

        page.on("pageerror",e=>api.erros.push(e.message));
        page.setDefaultTimeout(15000);

        try {

            await page.goto(
                origin+"/tests/financeiro-ui/index.html",
                {waitUntil:"domcontentloaded",timeout:120000}
            );

            await page.getByLabel("Ano financeiro",{exact:true})
                .selectOption("2026",{timeout:120000});

            await page.getByLabel("Mês financeiro",{exact:true})
                .selectOption("11");

            const grid = page.locator("table").filter({
                has:page.getByRole("columnheader",{
                    name:"Motorista",exact:true
                })
            });

            async function cell(week) {

                const header = grid.getByRole("columnheader",{
                    name:new RegExp(`Semana ${week}\\b`)
                });

                await header.waitFor();

                const i = await header.evaluate(el=>el.cellIndex);

                return grid.getByRole("row").filter({
                    has:page.getByRole("cell",{
                        name:"Ana Teste",exact:true
                    })
                }).getByRole("cell").nth(i).getByRole("button");
            }

            await page.getByRole("button",{
                name:"Bolt",exact:true
            }).click();

            await (await cell(48)).click();

            await page.getByRole("button",{
                name:"Adicionar lançamento",exact:true
            }).click();

            const form = page.locator("dialog form");

            await form.waitFor();

            await form.getByLabel("Valor (€)",{exact:true})
                .fill("25,01");

            await form.getByLabel(
                "Regularização de semana fechada",{exact:true}
            ).check();

            await form.getByLabel(
                "Data da semana de origem",{exact:true}
            ).fill("2026-11-23");

            await form.getByLabel(
                "Motivo da regularização",{exact:true}
            ).fill("Acerto de receita");

            const save = form.getByRole("button",{
                name:"Guardar lançamento",exact:true
            });

            await save.click();

            await form.getByRole("alert").filter({
                hasText:"Indique uma data de origem anterior"
            }).waitFor();

            assert.equal(api.escritas.length,0);

            await form.getByLabel(
                "Data da semana de origem",{exact:true}
            ).fill("2026-11-20");

            await save.click();

            await page.locator("dialog").waitFor({state:"hidden"});

            assert.equal(api.escritas.length,1);

            assert.deepEqual(
                api.escritas[0].dados.regularizacao,
                {
                    data_origem:"2026-11-20",
                    motivo:"Acerto de receita"
                }
            );

            assert.equal(api.escritas[0].dados.valor,"25.01");
            assert.ok(api.escritas[0].dados.chave_idempotencia);

            results.push({
                device,
                check:"pedido-regularizacao",
                status:"PASS"
            });

            console.log(`[PASS] ${device}: pedido de regularizacao.`);

            await page.getByRole("button",{
                name:"Uber",exact:true
            }).click();

            await (await cell(47)).click();

            const info = page.getByTestId("fin-regularizacao");

            await info.waitFor();

            assert.match(
                await info.innerText(),
                /Regularização — Semana 46\/2026/
            );

            assert.match(
                await info.innerText(),
                /Acerto historico de teste/
            );

            assert.equal(
                await page.getByRole("button",{
                    name:"Adicionar lançamento",exact:true
                }).count(),
                0
            );

            assert.equal(
                await page.getByRole("button",{
                    name:"Editar",exact:true
                }).count(),
                0
            );

            assert.deepEqual(api.erros,[]);

            results.push({
                device,
                check:"consulta-historico",
                status:"PASS"
            });

            console.log(`[PASS] ${device}: consulta de historico.`);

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

    error=String(e);
    console.error(e);

} finally {

    if(browser) await browser.close();
    if(server) await server.close();
}

const approved=results.length===4 && !error;

fs.writeFileSync(
    path.join(report,"regularizacao-results.json"),
    JSON.stringify({results,approved,error},null,2)
);

if(!approved) process.exitCode=1;