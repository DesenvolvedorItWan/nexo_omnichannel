import {Fragment,useEffect,useState} from 'react'
import {MessagesSquare,Download,Plus,Users,ChevronDown,Megaphone,SlidersHorizontal,Inbox,History,Layers,RotateCcw,Search,ChevronLeft,ChevronRight} from 'lucide-react'
import {IconAction,DeskHeading,EmptyPanel} from './WorkspaceParts'
import {csv} from './AdminReports'
type Row=Record<string,string>
import {numberOf} from '../lib/protocol'
export {numberOf} from '../lib/protocol'
import {Bubble,ChannelBadge,type FilePart} from './ConversationUI'
export function Channel({name}:{name:string}){return <ChannelBadge name={name} compact/>}
type Entry=Row & {files?:FilePart[]}
const show=(v:string)=>v&&/^\d{4}-\d\d-\d\dT/.test(v)?new Date(v).toLocaleString('pt-BR'):v||'—'
const path='/api/admin/agents/archive'
async function load(url:string,body?:object,method='POST'){
 const r=await fetch(url,body?{method,headers:{'Content-Type':'application/json'},body:JSON.stringify(body)}:{cache:'no-store'})
 const j=await r.json().catch(()=>null)
 if(!r.ok||!j)throw Error(j?.error||'Falha ao consultar os registros.')
 return j
}
export function Archive({page,company}:{page:string,company:string}){
 const people=page==='customers',history=page==='history'
 const [rows,set]=useState<Row[]>([]),[classes,options]=useState<string[]>([]),[selected,select]=useState<Row>(),[thread,read]=useState<Entry[]>([])
 const [expanded,expand]=useState('')
 const [filters,filter]=useState<Row>({}),[version,reload]=useState(0),[offset,move]=useState(0),[error,warn]=useState(''),[busy,lock]=useState(false)
 const [advanced,moreFilters]=useState(false)
 const applied=Object.keys(filters).filter(k=>filters[k]&&k!=='Busca'&&k!=='scope')
 const [total,count]=useState(0),[loading,pending]=useState(false)
 const params=new URLSearchParams({contacts:String(Number(people)),q:filters.Busca||'',contactCode:filters.Código||'',protocolCode:filters.Protocolo||'',status:filters.Status||'',scope:filters.scope||'',service:filters.Serviço||'',agent:filters.Responsável||'',campaign:filters.Campanha||'',channel:filters.Canal||'',classification:filters.Classificação||'',from:filters.De||'',to:filters.Até||''}).toString()
 useEffect(()=>{
  let live=true,seq=0
  pending(true)
  async function query(){
   const token=++seq
   try{
    const j=await load(path+'?'+params+'&page='+(1+offset/50))
    if(!live||seq!==token)return
    set(j.rows);options(j.classes);warn('');count(j.paging?.total??j.rows.length)
    const id=!people&&sessionStorage.getItem('nx-contact')
    if(id){sessionStorage.removeItem('nx-contact');const r=j.rows.find((row:Row)=>row.contact===id);if(r)select({...r,Protocolo:numberOf(r.protocolCode)})}
   }catch(e){if(live){set([]);count(0);warn((e as Error).message)}}finally{if(live)pending(false)}
  }
  const delay=setTimeout(query,180),timer=setInterval(query,30000)
  return ()=>{live=false;clearTimeout(delay);clearInterval(timer)}
 },[version,params,offset,people])
 useEffect(()=>{
  let live=true
  read([])
  if(selected?.ref)load(path+'/'+encodeURIComponent(selected.ref)).then(r=>{if(live)read(r)}).catch(e=>{if(live)warn(e.message)})
  return ()=>{live=false}
 },[selected])
 const cols=people?['Código','Contato','Telefone','Conta','Classificação','Última interação']:['Protocolo','Código','Contato','Canal','Status','Serviço','Responsável','Campanha','Entrada','Término','Duração','Categoria','Classificação','Resultado','Telefone','Conta']
 const format=(r:Row):Row=>{
  const sec=Math.max(0,Math.floor(((Date.parse(r.Término)||Date.now())-Date.parse(r.Entrada))/1000))
  return {...r,Conta:company,Protocolo:numberOf(r.protocolCode),Duração:[Math.floor(sec/3600),Math.floor(sec/60)%60,sec%60].map(n=>String(n).padStart(2,'0')).join(':')}
 }
 const data=rows.map(format),matches=loading?[]:data
 async function exportList(){
  lock(true)
  try{
   const all=new Map<string,Row>()
   for(let page=1;page<=Math.ceil(total/100);page++){
    const result=await load(path+'?'+params+'&size=100&page='+page)
    for(const row of result.rows)all.set(row.ref||row.contact,format(row))
   }
   if(all.size!==total)throw Error('A lista mudou durante a exportação. Atualize e tente novamente.')
   csv([...all.values()],cols,title)
  }catch(e){warn((e as Error).message)}finally{lock(false)}
 }
 const change=(k:string,v:string)=>{filter({...filters,[k]:v});move(0)}
 const title=people?'Todos os contatos':history?'Histórico de conversas':'Atendimentos'
 async function save(form:HTMLFormElement){
  const b=Object.fromEntries(new FormData(form))
  lock(true)
  try{
   if(selected?.Código)await load('/api/admin/contact-labels/'+encodeURIComponent(selected.contact),{classification:b.classificacao},'PATCH')
   else await load('/api/customers',b)
   select(undefined);reload(v=>v+1)
  }catch(e){warn((e as Error).message)}finally{lock(false)}
 }
 return <div className="it-desk"><section>
 <DeskHeading icon={people?Users:MessagesSquare} title={title} hint={selected?company:''}>
 {selected?<button onClick={()=>{select(undefined);warn('')}}>Voltar à lista</button>:<>
 {people&&<button className="primary" onClick={()=>select({})}><Plus size={15}/>Novo contato</button>}
 <IconAction icon={Download} label="Exportar lista" disabled={busy||!matches.length} onClick={exportList}/></>}
 </DeskHeading>
 {error&&<p role="alert">{error}</p>}
 {selected?people?<form className="it-editor" onSubmit={e=>{e.preventDefault();save(e.currentTarget)}}>
 <label>Nome<input name="name" required readOnly={!!selected.Código} defaultValue={selected.Contato}/></label>
 <label>Telefone com DDD<input name="phone" required type="tel" readOnly={!!selected.Código} defaultValue={selected.Telefone}/></label>
 <label>Classificação<select name="classificacao" defaultValue={selected.Classificação||''}><option value="">Sem classificação</option>{[...new Set([...classes,selected.Classificação])].filter(Boolean).map(x=><option key={x}>{x}</option>)}</select></label>
 <button disabled={busy} className="primary">Salvar contato</button></form>:<>
 <div className="it-tools"><ChannelBadge name={selected.Canal}/><strong>{selected.Contato}</strong>{selected.Campanha&&<span>{selected.Campanha}</span>}<select aria-label="Protocolos do contato" value={selected.ref} onChange={e=>{read([]);select(data.find(r=>r.ref===e.target.value))}}>{data.filter(r=>r.contact===selected.contact).map(r=><option key={r.ref} value={r.ref}>{r.Canal} · {show(r.Entrada)} · {r.Protocolo} · {r.Status}</option>)}</select>
 <button disabled={!thread.length} onClick={()=>csv(thread.map(m=>({Data:m.Data,Autor:m.Autor,Mensagem:m.Mensagem,Origem:m.Origem,Anexo:m.Anexo,Entrega:m.Entrega,Campanha:m.Campanha,Protocolo:selected.Protocolo,Código:selected.Código,Contato:selected.Contato})),['Protocolo','Código','Contato','Data','Autor','Mensagem','Origem','Anexo','Entrega','Campanha'],'Conversa-'+selected.Protocolo)}>Exportar conversa</button></div>
 <div className="it-thread oc-log">{thread.map((m,i)=>m.Origem==='evento'?<small key={i}>{show(m.Data)} · {m.Autor} · {m.Mensagem}</small>:
 <Bubble key={i} client={selected.Contato} m={{id:String(i),created_at:m.Data,sender:m.Origem,body:m.Mensagem,agent_name:m.Autor,entrega:m.Entrega,falha:m.Falha,campaignOrigin:m.Campanha?{campaign:m.Campanha}:undefined,meta:{files:m.files,imageUrl:m.imageUrl}}}/>)}</div></>:<>
 {!people&&<nav className="nx-tabs" aria-label="Situação dos protocolos">
 {([['','Todos',Layers],['open','Abertos',Inbox],['closed','Encerrados',History]] as const).map(([scope,label,Icon])=>
  <button key={scope} aria-pressed={(filters.scope||'')===scope} onClick={()=>{filter({...filters,scope,Status:''});move(0)}}><Icon size={16}/>{label}</button>)}
 </nav>}
 <div className="it-tools oc-archive-tools"><Search size={16} aria-hidden="true"/><input type="search" aria-label="Buscar no histórico" placeholder={people?'Código, nome ou telefone':'Código, contato, telefone ou protocolo'} value={filters.Busca||''} onChange={e=>change('Busca',e.target.value)}/>
 <button aria-expanded={advanced} aria-controls="archive-filters" onClick={()=>moreFilters(!advanced)}><SlidersHorizontal size={16}/>Filtros{applied.length>0&&<b>{applied.length}</b>}</button>
 {(applied.length>0||filters.Busca)&&<button aria-label="Limpar filtros" title="Limpar filtros" onClick={()=>{filter({scope:filters.scope||''});move(0)}}><RotateCcw size={16}/></button>}
 </div>
 <div id="archive-filters" hidden={!advanced}>
 <input type="search" inputMode="numeric" aria-label="Código do contato"  placeholder="Código do contato" value={filters.Código||''} onChange={e=>change('Código',e.target.value.trim())}/>
 {!people&&<input type="search" inputMode="numeric" aria-label="Número do protocolo" placeholder="Protocolo" value={filters.Protocolo||''} onChange={e=>change('Protocolo',e.target.value.trim())}/>}
 {(people?['Classificação']:['Status','Canal','Serviço','Responsável','Campanha']).map(k=><select key={k} aria-label={k} value={filters[k]||''} onChange={e=>change(k,e.target.value)}><option value="">{k}</option>{k==='Campanha'&&<option value="__none">Sem campanha</option>}{[...new Set([filters[k],...data.map(r=>r[k]),...(k==='Canal'?['WhatsApp','Instagram','Webchat']:k==='Status'?['Fechado','Em atendimento','Pendente','Na fila','Aberto']:[])])].filter(v=>v&&(k!=='Status'||!filters.scope||(filters.scope==='closed')===(v==='Fechado'))).map(v=><option key={v}>{v}</option>)}</select>)}
 {!people&&['De','Até'].map(k=><label key={k}>{k}<input type="date" value={filters[k]||''} onChange={e=>change(k,e.target.value)}/></label>)}
 </div>
 {!loading&&!total&&!error&&<EmptyPanel icon={people?Users:MessagesSquare} title={applied.length||filters.Busca?'Nenhum resultado':people?'Nenhum contato':'Nenhum atendimento'}>
 {applied.length||filters.Busca?'Tente outro termo ou limpe os filtros.':people?'Use Novo contato para iniciar o cadastro.':'Os protocolos desta seleção aparecerão aqui.'}
 </EmptyPanel>}
 {people?<div className="it-table" ><table><thead><tr><th/> {cols.map(k=><th key={k}>{k}</th>)}</tr></thead><tbody>{matches.map(r=><tr key={r.ref||r.Código}><td><button onClick={()=>{read([]);select(r)}}>{people?'Classificar':'Conversas'}</button></td>{cols.map(k=><td key={k}>{k==='Canal'?<ChannelBadge name={r[k]}/>:show(r[k])}</td>)}</tr>)}</tbody></table></div>:
 <div className="it-table oc-archive"><table aria-label="Atendimentos por protocolo">
 <thead><tr><th>Contato e protocolo</th><th>Canal e origem</th><th>Serviço e agente</th><th>Situação</th><th>Entrada</th><th>Ações</th></tr></thead>
 <tbody>{matches.map(r=><Fragment key={r.ref}>
 <tr>
 <td><strong>{r.Contato}</strong><small>Protocolo {r.Protocolo} · Contato {r.Código}</small></td>
 <td><ChannelBadge name={r.Canal}/>{r.Campanha&&<small><Megaphone size={13} aria-hidden="true"/> {r.Campanha}</small>}</td>
 <td>{r.Serviço||'Triagem'}<small>{r.Responsável||'Sem responsável'}</small></td>
 <td><span className="nx-state" data-state={r.Status}>{r.Status}</span><small>{r.Resultado||r.Duração}</small></td>
 <td>{show(r.Entrada).split(', ')[0]}<small>{show(r.Entrada).split(', ')[1]}</small></td>
 <td><div className="oc-archive-actions">
 <IconAction icon={MessagesSquare} label={'Abrir conversa '+r.Protocolo} onClick={()=>{read([]);select(r)}}/>
 <button title="Detalhes do protocolo" aria-label={'Detalhes do protocolo '+r.Protocolo} aria-expanded={expanded===r.ref} onClick={()=>expand(expanded===r.ref?'':r.ref)}><ChevronDown size={16}/></button>
 </div></td></tr>
 {expanded===r.ref&&<tr><td colSpan={6}><dl>{['Telefone','Conta','Categoria','Classificação','Término','Duração','Resultado'].map(k=><div key={k}><dt>{k}</dt><dd>{show(r[k])}</dd></div>)}</dl></td></tr>}
 </Fragment>)}</tbody></table></div>}
 {(loading||total>0)&&<div className="it-tools nx-pages" aria-live="polite">
 <span>{loading?'Carregando…':(offset+1)+'–'+Math.min(offset+50,total)+' de '+total+(total===1?' registro':' registros')}</span>
 {total>50&&<><button aria-label="Página anterior" title="Página anterior" disabled={!offset} onClick={()=>move(offset-50)}><ChevronLeft size={16}/></button>
 <button aria-label="Próxima página" title="Próxima página" disabled={offset+50>=total} onClick={()=>move(offset+50)}><ChevronRight size={16}/></button></>}
 </div>}</>}
 </section></div>
}