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

async function mockLiquidacao(context,origin,nivel){

    const payments={"obrigacao-0":[],"obrigacao-1":[]};
    const proofs=new Map();
    const posts=[];
    let lost=false;

    const bytes=Buffer.from("%PDF-1.4\n%%EOF\n");
    const hash="14bcd090baf31edba64e9cbd8cdfc15f943344aa72cb3675ad8e91bfcbce03ad";
    const fmt=n=>(n/100).toFixed(2);

    await context.route("**/api/financeiro/obrigacoes/*/liquidacao",async route=>{

        const req=route.request(),u=new URL(req.url());

        if(u.origin!==origin)return route.abort();

        const id=u.pathname.split("/")[4],items=payments[id];

        if(!items)return route.fulfill({status:404,json:{}});

        const alpha=id==="obrigacao-0";
        const total=alpha?65000:10000;
        const conta=alpha?"conta-alfa":"conta-beta";

        let payment=null,repeated=false;

        const sum=()=>items.reduce((a,x)=>a+Math.round(Number(x.valor)*100),0);

        if(req.method()==="POST"){

            if(nivel!=="configurar")
                return route.fulfill({status:403,json:{}});

            const d=req.postDataJSON();
            posts.push({id,d});

            payment=items.find(x=>x.idempotency_key===d.idempotency_key);

            if(payment){
                repeated=true;
            }else{
                if(d.conta_id!==conta||!/^\d+\.\d{2}$/.test(d.valor)||
                    Number(d.valor)<=0||Math.round(Number(d.valor)*100)>total-sum())
                    return route.fulfill({status:422,json:{}});

                payment={
                    ...d,
                    id:`${id}-p${items.length+1}`,
                    created_by:"gestor",
                    created_at:"2026-12-06",
                };

                items.push(payment);
            }

            if(lost){
                lost=false;
                return route.abort("failed");
            }

        }else if(req.method()!=="GET"){

            return route.fulfill({status:405,json:{}});
        }

        const l=sum();

        return route.fulfill({json:{data:{
            obrigacao_id:id,
            empresa_id:alpha?"alfa":"beta",
            natureza:alpha?"a_pagar":"a_receber",
            total:fmt(total),
            liquidado:fmt(l),
            pendente:fmt(total-l),
            estado:l===total?"liquidado":l?"parcial":"pendente",
            pode_liquidar:nivel==="configurar"&&l<total,
            pagamentos:items,
            contas:[{id:conta,nome:alpha?"Banco Alfa":"Banco Beta",tipo:"banco"}],
            pagamento_id:payment?.id??null,
            repetido:repeated,
        }}});
    });

    await context.route(
        /\/api\/financeiro\/obrigacoes\/[^/]+\/pagamentos\/[^/]+\/comprovativo(?:\/ficheiro)?$/,
        async route=>{

            const req=route.request(),u=new URL(req.url());

            if(u.origin!==origin)return route.abort();

            const parts=u.pathname.split("/");
            const id=parts[4],pid=parts[6];

            if(!payments[id]?.some(x=>x.id===pid))
                return route.fulfill({status:404,json:{}});

            if(parts[8]==="ficheiro")
                return proofs.has(pid)
                    ?route.fulfill({contentType:"application/pdf",body:bytes})
                    :route.fulfill({status:404,json:{}});

            if(req.method()==="POST"){

                if(nivel!=="configurar")
                    return route.fulfill({status:403,json:{}});

                assert.ok(req.postDataBuffer()?.includes(bytes));

                proofs.set(pid,{
                    id:"prova-1",
                    mime:"application/pdf",
                    bytes:bytes.length,
                    sha256:hash,
                    created_at:"2026-12-06",
                });
            }

            return route.fulfill({json:{data:proofs.get(pid)??null}});
        }
    );

    return {payments,proofs,posts,bytes,lose:()=>{lost=true;}};
}

try {

    server=await createServer({
        root,
        configFile:false,
        publicDir:false,
        plugins:[react(),tailwindcss()],
        cacheDir:fileURLToPath(new URL("./vite-liquidacao-cache",import.meta.url)),
        server:{host:"127.0.0.1",port:0,strictPort:true,hmr:false},
    });

    await server.listen();

    const address=server.httpServer.address();

    assert.ok(address&&typeof address==="object");

    const origin=`http://127.0.0.1:${address.port}`;

    browser=await chromium.launch({headless:true});

    for(const [device,width,height] of [
        ["desktop",1440,900],
        ["mobile",390,844],
    ]){

        const opts={
            viewport:{width,height},
            locale:"pt-PT",
            timezoneId:"Europe/Lisbon",
            serviceWorkers:"block",
            acceptDownloads:true,
        };

        const ctx=await browser.newContext(opts);

        try {

            const {base,state,page,resumo}=await setup(ctx,origin,"configurar");

            state.generated=true;

            const m=await mockLiquidacao(ctx,origin,"configurar");

            await resumo.getByLabel("Semana do resumo",{exact:true}).selectOption("semana-47");

            await resumo.getByRole("button",{
                name:"Consultar obrigações",exact:true,
            }).click();

            const groups=resumo.getByTestId("fin-obrigacao-grupo");

            await groups.first().waitFor();

            await groups.first().getByRole("button",{
                name:"Consultar liquidação",exact:true,
            }).click();

            const panel=groups.first().getByTestId("fin-liquidacao-painel");

            await panel.getByTestId("fin-pendente").waitFor();

            assert.equal(await panel.getByTestId("fin-pendente").innerText(),"650,00 €");

            const conta=panel.getByLabel("Conta financeira",{exact:false});
            const valor=panel.getByLabel("Valor da liquidação",{exact:true});

            const confirm=panel.getByRole("checkbox",{
                name:"Confirmo que o movimento foi efetivamente realizado",
            });

            const submit=panel.getByRole("button",{
                name:"Registar liquidação",exact:true,
            });

            assert.deepEqual(
                await conta.locator("option").evaluateAll(a=>a.map(x=>x.value)),
                ["","conta-alfa"]
            );

            assert.ok(await panel.evaluate(
                el=>el.scrollWidth<=el.clientWidth+1&&el.getBoundingClientRect().width<=innerWidth
            ));

            pass(device,"consulta-conta-e-layout");

            await conta.selectOption("conta-alfa");
            await valor.fill("650,01");
            await confirm.check();

            assert.ok(await submit.isDisabled());

            await valor.fill("123,45");

            assert.equal(await confirm.isChecked(),false);
            assert.ok(await submit.isDisabled());

            await confirm.check();
            await submit.click();

            await panel.getByText("Liquidação registada.",{exact:true}).waitFor();

            assert.equal(await panel.getByTestId("fin-pendente").innerText(),"526,55 €");
            assert.equal(m.posts[0].d.valor,"123.45");
            assert.equal(m.payments["obrigacao-0"].length,1);

            pass(device,"confirmacao-parcial-e-excedente");

            const proof=panel.getByTestId("fin-pagamento").first();

            await proof.getByRole("button",{name:"Comprovativo",exact:true}).click();
            await proof.getByText("Sem comprovativo",{exact:true}).waitFor();

            await proof.locator('input[type="file"]').setInputFiles({
                name:"prova.pdf",
                mimeType:"application/pdf",
                buffer:m.bytes,
            });

            await proof.getByRole("button",{
                name:"Anexar comprovativo",exact:true,
            }).click();

            await proof.getByText("Comprovativo anexado",{exact:true}).waitFor();

            assert.equal(m.proofs.size,1);

            const download=page.waitForEvent("download");

            await proof.getByRole("button",{
                name:"Descarregar comprovativo",exact:true,
            }).click();

            const d=await download;

            assert.deepEqual(fs.readFileSync(await d.path()),m.bytes);

            pass(device,"comprovativo-anexo-download");

            m.lose();

            await valor.fill("26,55");
            await confirm.check();
            await submit.click();

            await panel.getByText("Pagamento confirmado no histórico.",{
                exact:true,
            }).waitFor();

            assert.equal(await panel.getByTestId("fin-liquidado").innerText(),"150,00 €");
            assert.equal(m.payments["obrigacao-0"].length,2);

            assert.equal(await page.evaluate(
                ()=>Object.keys(sessionStorage).filter(
                    k=>k.startsWith("frotapro:liquidacao:")
                ).length
            ),0);

            pass(device,"resposta-perdida-reconciliada");

            await panel.getByRole("button",{name:"Liquidar total",exact:true}).click();
            await confirm.check();
            await submit.click();

            await panel.getByTestId("fin-liquidacao-estado")
                .filter({hasText:/^Liquidado$/}).waitFor();

            assert.equal(await panel.getByTestId("fin-pendente").innerText(),"0,00 €");
            await panel.locator("form").waitFor({state:"detached"});
            assert.equal(await panel.getByTestId("fin-liquidacao-estado").innerText(),"Liquidado");
            assert.equal(await panel.getByTestId("fin-liquidado").innerText(),"650,00 €");
            assert.equal(await submit.count(),0);
            assert.equal(m.payments["obrigacao-0"].length,3);
            assert.equal(m.posts.filter(x=>x.id==="obrigacao-0").length,3);
            assert.equal(m.posts.filter(x=>x.id==="obrigacao-0")[2].d.valor,"500.00");
            assert.equal(new Set(m.payments["obrigacao-0"].map(x=>x.idempotency_key)).size,3);

            pass(device,"liquidacao-integral");

            await groups.nth(1).getByRole("button",{
                name:"Consultar liquidação",exact:true,
            }).click();

            const other=groups.nth(1).getByTestId("fin-liquidacao-painel");

            await other.getByLabel("Conta financeira",{exact:false})
                .selectOption("conta-beta");

            await other.getByRole("button",{name:"Liquidar total",exact:true}).click();

            await other.getByRole("checkbox").check();

            await other.getByRole("button",{
                name:"Registar liquidação",exact:true,
            }).click();

            await other.getByText("Liquidação registada.",{exact:true}).waitFor();

            assert.equal(await other.getByTestId("fin-pendente").innerText(),"0,00 €");
            assert.equal(m.payments["obrigacao-1"].length,1);
            assert.equal(m.posts.length,4);

            assert.deepEqual(base.erros,[]);
            assert.equal(base.escritas.length,0);

            pass(device,"recebimento-separado");

        }finally{
            await ctx.close();
        }

        const read=await browser.newContext(opts);

        try{

            const {base,state,resumo}=await setup(read,origin,"visualizar");

            state.generated=true;

            const m=await mockLiquidacao(read,origin,"visualizar");

            await resumo.getByLabel("Semana do resumo",{exact:true})
                .selectOption("semana-47");

            await resumo.getByRole("button",{
                name:"Consultar obrigações",exact:true,
            }).click();

            await resumo.getByTestId("fin-obrigacao-grupo").first()
                .getByRole("button",{name:"Consultar liquidação",exact:true}).click();

            await resumo.getByTestId("fin-liquidacao-painel")
                .getByTestId("fin-pendente").waitFor();

            assert.equal(await resumo.getByRole("button",{
                name:"Registar liquidação",exact:true,
            }).count(),0);

            assert.equal(m.posts.length,0);
            assert.deepEqual(base.erros,[]);

            pass(device,"perfil-consulta");

        }finally{
            await read.close();
        }
    }

    assert.equal(checks.length,14);

}catch(e){

    failure=String(e);
    console.error(e);

}finally{

    if(browser)await browser.close();
    if(server)await server.close();

    fs.writeFileSync(
        path.join(report,"liquidacao-results.json"),
        JSON.stringify({
            approved:!failure&&checks.length===14,
            checks,failure,
        },null,2),
        "utf8"
    );
}

if(failure||checks.length!==14)process.exitCode=1;
