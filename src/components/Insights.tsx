import {IconAction,DeskHeading} from './WorkspaceParts'
import {useEffect,useState} from 'react'
import {ChartColumn,RefreshCw} from 'lucide-react'
type Row={id:string|null;nome:string;closed:number;resolved:number;duration:number|null;first:number|null;replied:number;invited:number;answered:number;satisfied:number;low:number}
type Data={timezone?:string;rows:Row[];unit:string;enabled:boolean;question:string}
const percent=(n:number,d:number)=>d?Math.round(100*n/d)+'%':'—'
const time=(n:number|null)=>n===null?'—':Math.floor(n/60)+'min '+n%60+'s'
const today=()=>new Date(Date.now()-10800000).toISOString().slice(0,10)

export function Insights({admin=false}:{admin?:boolean}){
 const url=admin?'/api/admin/company/insights':'/api/conversas/indicadores'
 const [from,start]=useState(today().slice(0,8)+'01'),[to,end]=useState(today)
 const [version,refresh]=useState(0),[data,set]=useState<Data>(),[error,warn]=useState(''),[busy,lock]=useState(false)
 useEffect(()=>{
  let live=true
  warn('');set(undefined)
  fetch(url+'?'+new URLSearchParams({from,to}),{cache:'no-store'}).then(async r=>{
   const result=await r.json()
   if(!r.ok)throw Error(result.error||'Falha ao consultar indicadores.')
   if(live)set(result)
  }).catch(e=>{if(live)warn(e.message)})
  return ()=>{live=false}
 },[url,from,to,version])
 async function toggle(){
  if(!data||busy)return
  if(!data.enabled&&!confirm('Incluir a pesquisa nas próximas finalizações com mensagem, mesmo se a despedida estiver desligada?'))return
  lock(true);warn('')
  try{
   const r=await fetch(url,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({unit:data.unit,enabled:!data.enabled})})
   if(!r.ok)throw Error()
   refresh(v=>v+1)
  }catch{warn('Não foi possível alterar a pesquisa. Atualize a tela.')}finally{lock(false)}
 }
 const rows=data?.rows||[]
 const sum=(field:'closed'|'resolved'|'invited'|'answered'|'satisfied')=>rows.reduce((n,r)=>n+r[field],0)
 return <div className="it-desk campaigns"><section>
  <DeskHeading icon={ChartColumn} title="Indicadores e satisfação" hint="Resultados por serviço no período selecionado."/>
  <div className="it-tools"><label>De<input disabled={busy} type="date" value={from} onChange={e=>start(e.target.value)}/></label>
   <label>Até<input disabled={busy} type="date" value={to} onChange={e=>end(e.target.value)}/></label>
   <IconAction icon={RefreshCw} label="Atualizar" disabled={busy} onClick={()=>refresh(v=>v+1)}/>
   <span>Por data de encerramento · {data?.timezone||'Fuso da unidade'}</span>
  </div>
  {error&&<p role="alert">{error}</p>}
  {!data&&!error&&<p>Carregando indicadores…</p>}
  {data&&<>
   <div className="it-kpis">
    {Object.entries({'Encerrados':sum('closed'),'Marcados como resolvidos':sum('resolved'),'Respostas à pesquisa':sum('answered')+' de '+sum('invited'),'Satisfação (CSAT)':percent(sum('satisfied'),sum('answered'))}).map(([title,v])=><div key={title}>{title}<strong style={{display:'block',fontSize:24,marginTop:4}}>{v}</strong></div>)}
   </div>
   <div className="nx-hours"><strong>Resolução por serviço</strong>{!rows.length&&<span>Nenhum atendimento encerrado no período.</span>}{rows.map(r=><label key={r.id||'history'}>{r.nome}<meter max={r.closed||1} value={r.resolved}/>{percent(r.resolved,r.closed)}</label>)}</div>
   <div className="it-table"><table><thead><tr>{['Serviço','Encerrados','Resolvidos','1ª resposta média','Duração média','Respostas / enviadas','Notas 1 e 2','CSAT'].map(h=><th key={h}>{h}</th>)}</tr></thead>
    <tbody>{rows.map(r=><tr key={r.id||'history'}><td>{r.nome}</td><td>{r.closed}</td><td>{r.resolved}</td><td>{time(r.first)}</td><td>{time(r.duration)}</td><td>{r.answered} / {r.invited}</td><td>{r.low}</td><td><b>{percent(r.satisfied,r.answered)}</b></td></tr>)}</tbody></table>
   </div>
   <details><summary>Como os indicadores são calculados</summary><p>A primeira resposta considera os minutos de expediente até a primeira mensagem humana, inclusive durante pendências. A duração inclui a espera até o encerramento. O CSAT mostra o percentual de notas 4 e 5 entre as respostas. O traço indica ausência de dados.</p></details>
   {admin&&<details><summary>Pesquisa após o atendimento · {data.enabled?'Ativa':'Desativada'}</summary>
    <p>{data.question}</p>
    <div className="it-tools"><button disabled={busy} onClick={toggle}>{data.enabled?'Desativar pesquisa':'Ativar pesquisa'}</button>
    <span>Uma avaliação por protocolo. Encerramentos sem mensagem não recebem pesquisa.</span></div>
   </details>}
  </>}
 </section></div>
}
