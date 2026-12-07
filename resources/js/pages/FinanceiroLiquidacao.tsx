import {useEffect,useRef,useState} from "react";
import api from "../lib/api";
import {useQuery,useQueryClient} from "@tanstack/react-query";

type Pagamento = {
    id:string;
    conta_id:string;
    valor:string;
    data_pagamento:string;
    metodo:string;
    referencia:string|null;
    observacoes:string|null;
    idempotency_key:string|null;
};

type Conta={id:string;nome:string;tipo:string};
type Natureza="a_pagar"|"a_receber"|"saldo_zero";

type Props={
    tenantId:string;
    obrigacaoId:string;
    empresaId:string;
    natureza:Natureza;
    total:string;
    canWrite:boolean;
};

type Dados={
    obrigacao_id:string;
    empresa_id:string;
    natureza:Natureza;
    total:string;
    liquidado:string;
    pendente:string;
    estado:string;
    pode_liquidar:boolean;
    pagamentos:Pagamento[];
    contas:Conta[];
    pagamento_id:string|null;
    repetido:boolean;
};

type Pending={key:string;hash:string};

type Proof={
    id:string;
    mime:string;
    bytes:number;
    sha256:string;
    created_at:string;
};

const metodos={
    transferencia:"Transferência bancária",
    numerario:"Numerário",
    mbway:"MB WAY",
    outro:"Outro",
};

function cents(s:string):bigint {
    if(typeof s!=="string"||!/^\d{1,13}\.\d{2}$/.test(s))
        throw Error("Valor inválido");

    return BigInt(s.replace(".",""));
}

function money(s:string){
    const n=cents(s);

    return `${(n/100n).toLocaleString("pt-PT")},${String(n%100n).padStart(2,"0")} €`;
}

function canonical(s:string){
    const m=/^(\d{1,13})(?:[,.](\d{1,2}))?$/.exec(s.trim());

    return m?`${BigInt(m[1])}.${(m[2]??"").padEnd(2,"0")}`:null;
}

function today(){
    return new Intl.DateTimeFormat("sv-SE",{
        timeZone:"Europe/Lisbon",
        year:"numeric",month:"2-digit",day:"2-digit",
    }).format(new Date());
}

function validated(raw:unknown,p:Props):Dados {

    const r=raw as Dados;

    if(!r||
        r.obrigacao_id!==p.obrigacaoId||
        r.empresa_id!==p.empresaId||
        r.natureza!==p.natureza||
        r.total!==p.total||
        !Array.isArray(r.pagamentos)||
        !Array.isArray(r.contas)||
        typeof r.pode_liquidar!=="boolean"
    ) throw Error("Resposta inválida");

    const t=cents(r.total),l=cents(r.liquidado),n=cents(r.pendente);

    const sum=r.pagamentos.reduce((a,x)=>{
        if(!x.id||!x.conta_id||cents(x.valor)<=0n)
            throw Error("Pagamento inválido");

        return a+cents(x.valor);
    },0n);

    if(l+n!==t||sum!==l||
        new Set(r.pagamentos.map(x=>x.id)).size!==r.pagamentos.length||
        r.estado!==(t===0n?"saldo_zero":n===0n?"liquidado":l>0n?"parcial":"pendente")||
        r.contas.some(x=>!x.id||typeof x.nome!=="string")||
        new Set(r.contas.map(x=>x.id)).size!==r.contas.length
    ) throw Error("Totais divergentes");

    return r;
}

function status(e:unknown){
    return (e as {response?:{status?:number}})?.response?.status;
}

function message(e:unknown){
    const s=status(e);

    return s===403?"Não tem autorização.":
        s===503?"Serviço temporariamente indisponível.":
        s===422?"Dados rejeitados. Verifique os valores e a conta.":
        "Não foi possível confirmar a operação.";
}

function stored(key:string):Pending|null {
    const s=sessionStorage.getItem(key);

    if(!s)return null;

    const p=JSON.parse(s) as Pending;

    if(!/^[a-f0-9-]{36}$/.test(p.key)||
        !/^[a-f0-9]{64}$/.test(p.hash))
        throw Error("Pedido pendente inválido.");

    return p;
}

async function fingerprint(s:string){
    return Array.from(new Uint8Array(
        await crypto.subtle.digest("SHA-256",new TextEncoder().encode(s))
    )).map(x=>x.toString(16).padStart(2,"0")).join("");
}

async function fingerprintBytes(b:Blob){
    return Array.from(new Uint8Array(
        await crypto.subtle.digest("SHA-256",await b.arrayBuffer())
    )).map(x=>x.toString(16).padStart(2,"0")).join("");
}

function proofData(raw:unknown):Proof|null {
    if(raw===null)return null;

    const p=raw as Proof;

    if(!p||!p.id||
        !["application/pdf","image/png","image/jpeg"].includes(p.mime)||
        !Number.isInteger(p.bytes)||
        p.bytes<1||p.bytes>2097152||
        !/^[a-f0-9]{64}$/.test(p.sha256))
        throw Error("Comprovativo inválido");

    return p;
}

function Comprovativo({url,tenantId,canWrite}:{
    url:string;tenantId:string;canWrite:boolean;
}) {

    const [open,setOpen]=useState(false);
    const [busy,setBusy]=useState(false);
    const [file,setFile]=useState<File|null>(null);
    const [err,setErr]=useState("");

    const guard=useRef(false),client=useQueryClient();
    const key=["financeiro-comprovativo",tenantId,url] as const;

    const q=useQuery({
        queryKey:key,
        enabled:open,
        retry:false,
        gcTime:0,
        queryFn:async({signal})=>proofData(
            (await api.get(url,{signal})).data.data
        ),
    });

    async function send(){

        if(!file||guard.current||!canWrite||
            q.data!==null||q.isError)return;

        guard.current=true;
        setBusy(true);
        setErr("");

        try {
            const fd=new FormData();
            fd.append("ficheiro",file);

            const p=proofData((await api.post(url,fd,{
                headers:{"Content-Type":"multipart/form-data"},
            })).data.data);

            if(!p)throw Error("Resposta inválida");

            client.setQueryData(key,p);
            setFile(null);

        }catch(e){
            setErr(message(e));
            await q.refetch();

        }finally{
            guard.current=false;
            setBusy(false);
        }
    }

    async function download(){

        const proof=q.data;

        if(!proof||guard.current)return;

        guard.current=true;
        setBusy(true);
        setErr("");

        try {

            const r=await api.get(`${url}/ficheiro`,{responseType:"blob"});
            const blob=r.data as Blob;

            if(!(blob instanceof Blob)||
                blob.type!==proof.mime||
                blob.size!==proof.bytes||
                await fingerprintBytes(blob)!==proof.sha256)
                throw Error("Ficheiro divergente");

            const u=URL.createObjectURL(blob);
            const a=document.createElement("a");

            a.href=u;

            a.download=`comprovativo.${blob.type==="application/pdf"?"pdf":blob.type==="image/png"?"png":"jpg"}`;

            a.click();

            window.setTimeout(()=>URL.revokeObjectURL(u),1000);

        }catch(e){
            setErr(message(e));

        }finally{
            guard.current=false;
            setBusy(false);
        }
    }

    return <div className="space-y-2">

        <button type="button" className="rounded border px-2 py-1"
            disabled={busy} onClick={()=>setOpen(!open)}>
            {open?"Ocultar comprovativo":"Comprovativo"}
        </button>

        {open&&<div className="space-y-2">

            <p role="status">
                {q.isFetching?"A consultar comprovativo...":
                    q.isError?"Comprovativo indisponível.":
                    q.data?"Comprovativo anexado":"Sem comprovativo"}
            </p>

            {err&&<p role="alert">{err}</p>}

            {q.isError&&<button type="button"
                onClick={()=>void q.refetch()}>Tentar novamente</button>}

            {q.data?
                <button type="button"
                    className="rounded border px-2 py-1"
                    disabled={busy}
                    onClick={()=>void download()}>
                    Descarregar comprovativo
                </button>:
                canWrite&&q.data===null&&!q.isFetching&&!q.isError?<>
                    <label className="block">
                        Ficheiro PDF, PNG ou JPEG (até 2 MB)
                        <input className="block w-full min-w-0"
                            type="file"
                            accept="application/pdf,image/png,image/jpeg"
                            disabled={busy}
                            onChange={e=>{
                                const f=e.target.files?.[0];
                                setFile(f&&f.size<=2097152?f:null);
                                setErr(f&&f.size>2097152?"Limite de 2 MB excedido.":"");
                            }}/>
                    </label>

                    <button type="button" disabled={!file||busy}
                        className="rounded border px-2 py-1 disabled:opacity-50"
                        onClick={()=>void send()}>
                        Anexar comprovativo
                    </button>
                </>:null}
        </div>}
    </div>;
}

export default function FinanceiroLiquidacao(p:Props){

    const [open,setOpen]=useState(false);

    return <div className="space-y-2 pt-2" data-testid="fin-liquidacao">

        <button type="button" className="rounded border px-3 py-2"
            onClick={()=>setOpen(!open)}>
            {open?"Ocultar liquidação":"Consultar liquidação"}
        </button>

        {open&&<Painel {...p}/>}
    </div>;
}

function Painel(p:Props){

    const url=`/api/financeiro/obrigacoes/${encodeURIComponent(p.obrigacaoId)}/liquidacao`;
    const cache=["financeiro-liquidacao",p.tenantId,p.obrigacaoId] as const;
    const storage=`frotapro:liquidacao:${p.tenantId}:${p.obrigacaoId}`;

    const client=useQueryClient(),guard=useRef(false);

    const [conta,setConta]=useState("");
    const [valor,setValor]=useState("");
    const [data,setData]=useState(today);

    const [metodo,setMetodo]=useState<keyof typeof metodos>("transferencia");

    const [ref,setRef]=useState("");
    const [obs,setObs]=useState("");
    const [confirm,setConfirm]=useState(false);
    const [busy,setBusy]=useState(false);
    const [err,setErr]=useState("");
    const [notice,setNotice]=useState("");

    const [pending,setPending]=useState<Pending|null>(()=>{
        try{return stored(storage);}catch{return null;}
    });

    const q=useQuery({
        queryKey:cache,
        retry:false,
        gcTime:0,
        refetchOnMount:"always",
        refetchOnWindowFocus:false,
        queryFn:async({signal})=>validated(
            (await api.get(url,{signal})).data.data,p
        ),
    });

    const r=q.data;

    useEffect(()=>{
        if(!busy&&pending&&r?.pagamentos.some(
            x=>x.idempotency_key===pending.key
        )){
            try{
                if(stored(storage)?.key===pending.key)
                    sessionStorage.removeItem(storage);

                setPending(null);
                setNotice("Pagamento confirmado no histórico.");

            }catch{
                setErr("Não foi possível reconciliar o pedido neste navegador.");
            }
        }
    },[busy,pending,r,storage]);

    const amount=canonical(valor);

    const eligible=!!r&&!q.isError&&!q.isFetching&&p.canWrite&&
        (r.pode_liquidar||pending!==null)&&
        r.contas.some(x=>x.id===conta)&&
        !!amount&&cents(amount)>0n&&
        (pending!==null||cents(amount)<=cents(r.pendente))&&
        data!==""&&data<=today();

    async function submit(){

        if(!eligible||!confirm||guard.current||!amount)return;

        guard.current=true;

        setBusy(true);
        setErr("");
        setNotice("");

        let sent=false;
        let first=false;
        let attempt:Pending|null=null;

        try {

            const body={
                conta_id:conta,
                valor:amount,
                data_pagamento:data,
                metodo,
                referencia:ref.trim()||null,
                observacoes:obs.trim()||null,
            };

            const h=await fingerprint(JSON.stringify(body));
            const old=stored(storage);

            first=!old;

            if(old&&old.hash!==h){
                setPending(old);
                throw Error("Repita exatamente os dados do pedido pendente.");
            }

            attempt=old??{key:crypto.randomUUID(),hash:h};

            sessionStorage.setItem(storage,JSON.stringify(attempt));
            setPending(attempt);

            sent=true;

            const res=validated(
                (await api.post(url,{
                    ...body,idempotency_key:attempt.key,
                })).data.data,p
            );

            if(!res.pagamentos.some(
                x=>x.idempotency_key===attempt?.key&&x.id===res.pagamento_id
            ))throw Error("Confirmação divergente");

            client.setQueryData(cache,res);

            if(stored(storage)?.key===attempt.key)
                sessionStorage.removeItem(storage);

            setPending(null);
            setValor("");
            setRef("");
            setObs("");
            setNotice("Liquidação registada.");

        }catch(e){

            if(sent&&attempt&&status(e)===422&&first){
                if(stored(storage)?.key===attempt.key)
                    sessionStorage.removeItem(storage);

                setPending(null);
            }

            setErr(sent?message(e):
                e instanceof Error?e.message:"Não foi possível preparar o pedido.");

            if(sent)await q.refetch();

        }finally{
            guard.current=false;
            setBusy(false);
            setConfirm(false);
        }
    }

    return <section className="min-w-0 space-y-3 rounded-lg border p-3"
        data-testid="fin-liquidacao-painel">

        {q.isFetching&&<p role="status">A consultar liquidação...</p>}
        {q.isError&&<p role="alert">{message(q.error)}</p>}
        {err&&<p role="alert">{err}</p>}
        {notice&&<p role="status">{notice}</p>}

        <button type="button" disabled={busy||q.isFetching}
            className="rounded border px-2 py-1"
            onClick={()=>void q.refetch()}>
            Atualizar liquidação
        </button>

        {pending&&<p role="alert">
            Pedido por confirmar. Consulte o histórico ou repita exatamente os mesmos dados.
            Não inicie outro pagamento.
        </p>}

        {r&&!q.isError&&<>

            <div className="grid gap-2 sm:grid-cols-3">
                <p>Total <strong className="block">{money(r.total)}</strong></p>
                <p>Liquidado <strong className="block" data-testid="fin-liquidado">{money(r.liquidado)}</strong></p>
                <p>Pendente <strong className="block" data-testid="fin-pendente">{money(r.pendente)}</strong></p>
            </div>

            <p data-testid="fin-liquidacao-estado">
                {({
                    pendente:"Pendente",
                    parcial:"Parcialmente liquidado",
                    liquidado:"Liquidado",
                    saldo_zero:"Saldo zero",
                } as Record<string,string>)[r.estado]}
            </p>

            {p.canWrite&&(r.pode_liquidar||pending)&&
                <form className="space-y-2"
                    onSubmit={e=>{e.preventDefault();void submit();}}>

                    <fieldset disabled={busy}
                        onChange={()=>setConfirm(false)}
                        className="space-y-2 min-w-0">

                        <legend>
                            Registar {p.natureza==="a_pagar"?"pagamento":"recebimento"} realizado
                        </legend>

                        <label className="block">
                            Conta financeira
                            <select className="block w-full rounded border p-2"
                                value={conta} onChange={e=>setConta(e.target.value)}>
                                <option value="">Selecione</option>
                                {r.contas.map(c=>
                                    <option key={c.id} value={c.id}>{c.nome}</option>
                                )}
                            </select>
                        </label>

                        <label className="block">
                            Valor da liquidação
                            <input className="block w-full rounded border p-2"
                                inputMode="decimal" value={valor}
                                onChange={e=>setValor(e.target.value)} required/>
                        </label>

                        <button type="button" className="rounded border px-2 py-1"
                            onClick={()=>{
                                setValor(r.pendente.replace(".",","));
                                setConfirm(false);
                            }}>
                            Liquidar total
                        </button>

                        <label className="block">
                            Data do movimento
                            <input type="date" max={today()}
                                className="block w-full rounded border p-2"
                                value={data} onChange={e=>setData(e.target.value)} required/>
                        </label>

                        <label className="block">
                            Método de pagamento
                            <select className="block w-full rounded border p-2"
                                value={metodo}
                                onChange={e=>setMetodo(e.target.value as keyof typeof metodos)}>
                                {Object.entries(metodos).map(([v,n])=>
                                    <option key={v} value={v}>{n}</option>
                                )}
                            </select>
                        </label>

                        <label className="block">
                            Referência
                            <input className="block w-full rounded border p-2"
                                maxLength={120} value={ref}
                                onChange={e=>setRef(e.target.value)}/>
                        </label>

                        <label className="block">
                            Observações
                            <textarea className="block w-full rounded border p-2"
                                maxLength={2000} value={obs}
                                onChange={e=>setObs(e.target.value)}/>
                        </label>

                    </fieldset>

                    <label className="flex gap-2">
                        <input type="checkbox" checked={confirm} disabled={busy}
                            onChange={e=>setConfirm(e.target.checked)}/>
                        Confirmo que o movimento foi efetivamente realizado
                    </label>

                    <button type="submit"
                        disabled={!eligible||!confirm||busy}
                        className="rounded bg-indigo-600 px-3 py-2 text-white disabled:opacity-50">
                        {busy?"A registar...":pending?"Repetir pedido":"Registar liquidação"}
                    </button>
                </form>}

            {p.canWrite&&!r.contas.length&&cents(r.pendente)>0n&&
                <p>Configure uma conta ativa da empresa em EUR.</p>}

            <h4 className="font-semibold">Histórico de liquidações</h4>

            {!r.pagamentos.length&&<p>Sem liquidações registadas.</p>}

            {r.pagamentos.map(x=>
                <article key={x.id} className="break-words rounded border p-2"
                    data-testid="fin-pagamento">

                    <p>{money(x.valor)} · {x.data_pagamento} · {metodos[x.metodo as keyof typeof metodos]??x.metodo}</p>

                    <p>Conta: {r.contas.find(c=>c.id===x.conta_id)?.nome??x.conta_id}</p>

                    {x.referencia&&<p>Referência: {x.referencia}</p>}
                    {x.observacoes&&<p>{x.observacoes}</p>}

                    <Comprovativo
                        key={`${p.tenantId}:${x.id}`}
                        tenantId={p.tenantId}
                        url={url.replace(/\/liquidacao$/,`/pagamentos/${encodeURIComponent(x.id)}/comprovativo`)}
                        canWrite={p.canWrite}/>
                </article>
            )}
        </>}
    </section>;
}
