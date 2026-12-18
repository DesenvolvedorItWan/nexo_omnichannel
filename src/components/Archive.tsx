import {CompanySelect} from './CompanySelect'
import {useEffect,useState} from 'react'
import {MessagesSquare,Instagram,Globe,MessageCircle,Download,Plus,Users} from 'lucide-react'
import {DeskHeading} from './WorkspaceParts'
import {csv} from './AdminReports'
type Row=Record<string,string>
import {numberOf} from '../lib/protocol'
export {numberOf} from '../lib/protocol'
export function Channel({name}:{name:string}){
 const key=name.toLowerCase()
 const Icon=key==='instagram'?Instagram:key==='webchat'?Globe:key==='whatsapp'?MessageCircle:MessagesSquare
 return <span title={name} aria-label={name} style={{display:'inline-flex',verticalAlign:'middle',marginRight:6,color:key==='instagram'?'#c33278':key==='whatsapp'?'#00875a':'#4179ac'}}><Icon size={17}/></span>
}
const show=(v:string)=>v&&/^\d{4}-\d\d-\d\dT/.test(v)?new Date(v).toLocaleString('pt-BR'):v||'—'
const day=(v:string)=>v?new Date(Date.parse(v)-10800000).toISOString().slice(0,10):''
const path='/api/admin/agents/archive'
async function load(url:string,body?:object,method='POST'){
 const r=await fetch(url,body?{method,headers:{'Content-Type':'application/json'},body:JSON.stringify(body)}:{cache:'no-store'})
 const j=await r.json().catch(()=>null)
 if(!r.ok||!j)throw Error(j?.error||'Falha ao consultar os registros.')
 return j
}
export function Archive({page,company}:{page:string,company:string}){
 const people=page==='customers',history=page==='history'
 const [rows,set]=useState<Row[]>([]),[classes,options]=useState<string[]>([]),[selected,select]=useState<Row>(),[thread,read]=useState<Row[]>([])
 const [filters,filter]=useState<Row>({}),[version,reload]=useState(0),[offset,move]=useState(0),[error,warn]=useState(''),[busy,lock]=useState(false)
 useEffect(()=>{
  let live=true
  function query(){load(path+'?contacts='+Number(people)).then(j=>{if(live){set(j.rows);options(j.classes);warn('')
    const id=history&&sessionStorage.getItem('nx-contact')
    if(id){sessionStorage.removeItem('nx-contact');const r=j.rows.find((row:Row)=>row.contact===id);if(r)select({...r,Protocolo:numberOf(r.ref)})}}}).catch(e=>{if(live)warn(e.message)})}
  query()
  const timer=setInterval(query,30000)
  return ()=>{live=false;clearInterval(timer)}
 },[version,people])
 useEffect(()=>{
  let live=true
  read([])
  if(selected?.ref)load(path+'/'+encodeURIComponent(selected.ref)).then(r=>{if(live)read(r)}).catch(e=>{if(live)warn(e.message)})
  return ()=>{live=false}
 },[selected])
 const cols=people?['Código','Contato','Telefone','Conta','Classificação','Última interação']:['Protocolo','Contato','Telefone','Conta','Canal','Status','Entrada','Término','Duração','Categoria','Classificação','Resultado','Responsável']
 const data:Row[]=rows.map(r=>{
  const sec=Math.max(0,Math.floor(((Date.parse(r.Término)||Date.now())-Date.parse(r.Entrada))/1000))
  return {...r,Conta:company,Protocolo:numberOf(r.ref||''),Duração:[Math.floor(sec/3600),Math.floor(sec/60)%60,sec%60].map(n=>String(n).padStart(2,'0')).join(':')}
 })
 const matches=data.filter(r=>Object.entries(filters).every(([k,v])=>!v||(k==='Busca'?Object.values(r).join(' ').toLowerCase().includes(v.toLowerCase()):['Entrada','Término'].includes(k)?day(r[k])===v:r[k]===v)))
 const change=(k:string,v:string)=>{filter({...filters,[k]:v});move(0)}
 const title=people?'Todos os contatos':history?'Histórico de conversas':'Atendimentos'
 async function save(form:HTMLFormElement){
  const b=Object.fromEntries(new FormData(form))
  lock(true)
  try{
   if(selected?.Código)await load('/api/admin/contact-labels/'+encodeURIComponent(selected.Código),{classification:b.classificacao},'PATCH')
   else await load('/api/customers',b)
   select(undefined);reload(v=>v+1)
  }catch(e){warn((e as Error).message)}finally{lock(false)}
 }
 return <div className="it-desk"><section>
 <DeskHeading icon={people?Users:MessagesSquare} title={title} hint={company}>
 {selected?<button onClick={()=>{select(undefined);warn('')}}>Voltar à lista</button>:<>
 {people&&<button className="primary" onClick={()=>select({})}><Plus size={15}/>Novo contato</button>}
 <button disabled={!matches.length} onClick={()=>csv(matches,cols,title)}><Download size={15}/>Exportar lista</button></>}
 </DeskHeading>
 {error&&<p role="alert">{error}</p>}
 {selected?people?<form className="it-editor" onSubmit={e=>{e.preventDefault();save(e.currentTarget)}}>
 <label>Nome<input name="name" required readOnly={!!selected.Código} defaultValue={selected.Contato}/></label>
 <label>Telefone com DDD<input name="phone" required type="tel" readOnly={!!selected.Código} defaultValue={selected.Telefone}/></label>
 <label>Classificação<select name="classificacao" defaultValue={selected.Classificação||''}><option value="">Sem classificação</option>{[...new Set([...classes,selected.Classificação])].filter(Boolean).map(x=><option key={x}>{x}</option>)}</select></label>
 <button disabled={busy} className="primary">Salvar contato</button></form>:<>
 <div className="it-tools"><strong>{selected.Contato}</strong><select aria-label="Protocolos do contato" value={selected.ref} onChange={e=>select(data.find(r=>r.ref===e.target.value))}>{data.filter(r=>r.contact===selected.contact).map(r=><option key={r.ref} value={r.ref}>{show(r.Entrada)} · {r.Protocolo} · {r.Status}</option>)}</select>
 <button disabled={!thread.length} onClick={()=>csv(thread.map(m=>({...m,Protocolo:selected.Protocolo,Contato:selected.Contato})),['Protocolo','Contato','Data','Autor','Mensagem','Origem','Anexo'],'Conversa-'+selected.Protocolo)}>Exportar conversa</button></div>
 <div className="it-thread">{thread.map((m,i)=>m.Origem==='evento'?<small key={i}>{show(m.Data)} · {m.Autor} · {m.Mensagem}</small>:<article key={i} className={m.Origem==='client'?'':'out'}><b>{m.Origem==='client'?selected.Contato:m.Autor}</b>{m.Mensagem||'Anexo'}{m.Anexo&&/^\/api\/(media|audio)\//.test(m.Anexo)&&<a href={m.Anexo} download>Baixar anexo</a>}<small>{show(m.Data)}</small></article>)}</div></>:<>
 <div className="it-tools"><input type="search" placeholder={people?'Nome ou telefone':'Contato, telefone ou protocolo'} value={filters.Busca||''} onChange={e=>change('Busca',e.target.value)}/>
 <CompanySelect/>{(people?['Classificação']:['Status','Canal']).map(k=><select key={k} aria-label={k} value={filters[k]||''} onChange={e=>change(k,e.target.value)}><option value="">{k}</option>{[...new Set(data.map(r=>r[k]))].filter(Boolean).map(v=><option key={v}>{v}</option>)}</select>)}
 {!people&&['Entrada','Término'].map(k=><label key={k}>{k}<input type="date" value={filters[k]||''} onChange={e=>change(k,e.target.value)}/></label>)}
 <button onClick={()=>{filter({});move(0)}}>Limpar</button></div>
 <div className="it-table"><table><thead><tr><th/> {cols.map(k=><th key={k}>{k}</th>)}</tr></thead><tbody>{matches.slice(offset,offset+50).map(r=><tr key={r.ref||r.Código}><td><button onClick={()=>select(r)}>{people?'Classificar':'Conversas'}</button></td>{cols.map(k=><td key={k}>{k==='Canal'&&<Channel name={r[k]}/>}{show(r[k])}</td>)}</tr>)}</tbody></table></div>
 <div className="it-tools">{matches.length} registros<button disabled={!offset} onClick={()=>move(offset-50)}>Anterior</button><button disabled={offset+50>=matches.length} onClick={()=>move(offset+50)}>Próxima</button></div></>}
 </section></div>
}