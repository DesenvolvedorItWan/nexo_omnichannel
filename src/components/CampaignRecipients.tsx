import {useState} from 'react'
import {Download,FileSpreadsheet,ClipboardList,Database} from 'lucide-react'
import type {Person} from './Campaigns'
type Connector={id:string;type:string;name?:string}
type Row={id:string;nome:string;telefone:string;empreendimento:string}
type Source={invalidPhones:number;ref:string;rows:Row[];page:number;more:boolean;skipped:number[]}
type Selection={people:Person[];columns:Record<string,Record<string,string>>;import:string;names:Record<string,string>;copies:Record<string,number>}
type Report={token:string;sample:{line:number;name:string;phone:string;state:string;fields:Record<string,string>}[];stats:Record<string,number>;errors:{line:number;reason:string}[]}
type Props={url:string;unit:string;service:string;campaign:string;number:string;limit:number;model:string;variables:number;duplicate:string;connectors:Connector[];busy:boolean;lock:(on:boolean)=>void;apply:(data:Selection,file:string)=>void}
export function CampaignRecipients({url,unit,service,campaign,number,limit,model,variables,duplicate,connectors,busy,lock,apply}:Props){
 const [mode,change]=useState('manual'),[text,type]=useState(''),[sheet,pick]=useState<File>()
 const [connector,choose]=useState(''),[source,show]=useState<Source>(),[pages,store]=useState<Record<string,{ref:string;ids:string[]}>>({}),[query,search]=useState('')
 const [report,set]=useState<Report>(),[error,warn]=useState(''),[message,tell]=useState('')
 const [declare,consent]=useState(false),[basis,describe]=useState(''),[reference,refer]=useState('')
 function reset(){set(undefined);warn('');tell('');consent(false);describe('');refer('')}
 async function request(action:string,extra:object={}){
  const data={unit,service,campaign,number,action,originType:mode,duplicate,connector,...extra}
  let body:FormData|string=JSON.stringify(data)
  if(action==='previewAudience'&&mode==='file'&&sheet){
   body=new FormData()
   for(const [k,v] of Object.entries(data))body.append(k,String(v))
   body.append('sheet',sheet)
  }
  const r=await fetch(url,{method:'POST',headers:{Accept:'application/json',...(typeof body==='string'?{'Content-Type':'application/json'}:{})},body})
  const v=await r.json().catch(()=>null)
  if(!r.ok||!v)throw Error(v?.message||v?.error||'Confira a conexão, o tamanho e o formato da lista.')
  return v
 }
 async function run(work:()=>Promise<void>){
  lock(true);warn('');tell('')
  try{await work()}catch(e){warn((e as Error).message)}finally{lock(false)}
 }
 function page(n:number){reset();void run(async()=>{const next:Source=await request('sourcePage',{page:n});show(next)})}
 const rows=source?.rows.filter(r=>[r.nome,r.telefone,r.empreendimento].join(' ').toLowerCase().includes(query.toLowerCase()))||[]
 async function allPages(){
  reset()
  await run(async()=>{
   const result:typeof pages={}
   let total=0,skipped=0,invalid=0
   for(let i=1;i<=100;i++){
    const v:Source=await request('sourcePage',{page:i})
    const ids=v.rows.filter(r=>[r.nome,r.telefone,r.empreendimento].join(' ').toLowerCase().includes(query.toLowerCase())).map(row=>row.id)
    total+=ids.length;skipped+=v.skipped.length;invalid+=v.invalidPhones||0
    if(total>limit||i===100&&v.more)throw Error('Há mais páginas ou contatos que o limite. Selecione as páginas individualmente.')
    result[i]={ref:v.ref,ids};tell('Consultando página '+i+' · '+total+' selecionados')
    if(!v.more){show(v);break}
   }
   store(result);tell(total+' encontrados · '+skipped+' ignorados na origem · '+invalid+' telefones inválidos')
  })
 }
 const chosen=source?pages[source.page]?.ids||[]:[]
 const count=Object.values(pages).reduce((total,p)=>total+p.ids.length,0)
 function check(ids:string[]){
  if(!source)return
  reset();store({...pages,[source.page]:{ref:source.ref,ids}})
 }
 function download(){
  const header=['telefone','codigo','nome',...Array.from({length:variables},(_,i)=>'variavel_'+(i+1)),'outras_informacoes']
  const a=document.createElement('a')
  a.href=URL.createObjectURL(new Blob(['\ufeff'+header.join(';')+'\r\n'],{type:'text/csv;charset=utf-8'}))
  a.download=model+'.csv';a.click();setTimeout(()=>URL.revokeObjectURL(a.href),1000)
 }
 const stats=report?.stats
 return <fieldset disabled={busy} className="cm-wide nx-audience">
  <legend>Adicionar destinatários</legend>
  <div className="it-actions">{([['manual','Entrada manual',ClipboardList],['file','Planilha',FileSpreadsheet],['connector','CV CRM e Sienge',Database]] as const).map(([value,title,I])=><button key={value} type="button" aria-pressed={mode===value} onClick={()=>{if(mode!==value){change(value);pick(undefined);reset()}}}><I size={16}/>{title}</button>)}</div>
  {mode==='manual'?<label>Telefones com DDI<textarea rows={4} placeholder="+5591988888888; +5511988888888" value={text} onChange={e=>{type(e.target.value);reset()}}/><small>Separe números completos com ponto e vírgula, espaço ou quebra de linha. Repetições manuais serão removidas.</small></label>:mode==='file'?<>
   <button type="button" disabled={!model} onClick={download}><Download size={16}/>Baixar modelo CSV do HSM</button>
   <label>Planilha CSV ou XLSX<input type="file" accept=".xlsx,.csv" onChange={e=>{pick(e.target.files?.[0]);reset()}}/></label>
   <small>CSV UTF-8 separado por ponto e vírgula ou XLSX de uma aba, até 5 MB. Informe telefone com DDI ou código. Use texto para telefones e inclua colunas extras sem fórmulas ou links.</small>
  </>:<>
   <label>Integração<select value={connector} onChange={e=>{choose(e.target.value);store({});show(undefined);reset()}}><option value="">Selecione</option>{connectors.map(c=><option key={c.id} value={c.id}>{c.type==='cvcrm'?'CV CRM':'Sienge'} · {c.name}</option>)}</select></label>
   {!connectors.length&&<small>Ative a integração para este serviço em Integrações e configure as credenciais no servidor.</small>}
   <button type="button" disabled={!connector} onClick={()=>page(1)}>Consultar clientes</button>
   {source&&<>
    <input type="search" aria-label="Filtrar clientes desta página" placeholder="Nome, telefone ou empreendimento nesta página" value={query} onChange={e=>search(e.target.value)}/>
    <div className="it-actions"><button type="button" disabled={source.page===1} onClick={()=>page(source.page-1)}>Anterior</button>Página {source.page}<button type="button" disabled={!source.more} onClick={()=>page(source.page+1)}>Próxima</button>
    <button type="button" onClick={()=>check([...new Set([...chosen,...rows.map(v=>v.id)])])}>Selecionar página</button><button type="button" onClick={()=>void allPages()}>Selecionar filtro em todas as páginas</button></div>
    <small>{rows.length} encontrados nesta página · {source.skipped.length} ignorados na origem ({source.invalidPhones} por telefone inválido) · {count} selecionados em todas as páginas</small>
    <div className="cm-people">{rows.map(v=><label key={v.id}><input type="checkbox" checked={chosen.includes(v.id)} onChange={e=>check(e.target.checked?[...chosen,v.id]:chosen.filter(id=>id!==v.id))}/>{v.nome} · {v.telefone} · {v.empreendimento}</label>)}</div>
   </>}
  </>}
  <small>Até {limit.toLocaleString('pt-BR')} mensagens. Selecione campanha, linha e modelo antes de conferir. A importação substitui a seleção atual.</small>
  <button type="button" disabled={!campaign||!number||!model||(mode==='file'?!sheet:mode==='manual'?!text.trim():!count)} onClick={()=>void run(async()=>set(await request('previewAudience',mode==='manual'?{text}:mode==='connector'?{pages:Object.fromEntries(Object.values(pages).filter(p=>p.ids.length).map(p=>[p.ref,p.ids]))}:{})))}>Conferir destinatários</button>
  {error&&<p role="alert">{error}</p>}{message&&<div role="status">{message}</div>}
  {report&&stats&&<>
   <div role="status">Linhas {stats.total} · Válidos {stats.valid} · Existentes {stats.existing} · Novos {stats.new} · Inválidos {stats.invalid} · Duplicados {stats.duplicates} · Sem consentimento {stats.without} · Descadastrados {stats.blocked}</div>
   <div className="it-table"><table><thead><tr><th>Linha</th><th>Nome</th><th>Telefone</th><th>Marketing</th><th>Prévia das colunas (até 30 linhas)</th></tr></thead><tbody>{report.sample.map(v=><tr key={v.line}><td>{v.line}</td><td>{v.name}</td><td>{v.phone}</td><td>{v.state}</td><td>{Object.entries(v.fields).map(([k,x])=>k+' = '+x).join(' · ')}</td></tr>)}</tbody></table></div>
   {!!report.errors.length&&<details><summary>Conferir ocorrências por linha</summary>{report.errors.map(v=><div key={v.line}>{v.line} · {v.reason}</div>)}</details>}
   {!!stats.without&&<><label className="cm-switch"><input type="checkbox" checked={declare} onChange={e=>consent(e.target.checked)}/>Declaro possuir autorização comprovável para marketing por WhatsApp {stats.without===1?'do contato sem registro':'dos '+stats.without+' contatos sem registro'}.</label>
   {declare&&<><label>Base e origem da autorização<input value={basis} maxLength={120} onChange={e=>describe(e.target.value)}/></label><label>Referência da evidência<input maxLength={160} value={reference} onChange={e=>refer(e.target.value)}/></label></>}</>}
   <small>Descadastros são preservados. Confirmar pode criar contatos e registrar autorizações, mesmo se o rascunho for descartado.</small>
   <button type="button" disabled={declare&&(basis.trim().length<5||reference.trim().length<3)} onClick={()=>{if(confirm('Confirmar importação e substituir a seleção?'+(declare?' Registrar as autorizações declaradas?':'')))void run(async()=>{
    const v=await request('acceptAudience',{token:report.token,confirm:true,declare,basis,reference})
    apply(v,mode==='file'?sheet!.name:mode==='manual'?'Lista manual':'Integração')
    reset();tell('Importados '+v.stats.imported+' · Descadastrados excluídos '+v.stats.blocked+'.')
   })}}>Confirmar importação</button>
  </>}
 </fieldset>
}
