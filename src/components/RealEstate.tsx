import {Pencil,UserRoundSearch} from 'lucide-react'
import {IconAction,DeskHeading, EmptyPanel} from './WorkspaceParts'
import {useEffect,useState,type FormEvent} from 'react'
import {ArrowLeft,Building2,ContactRound,DoorOpen,Plus,Save,Search} from 'lucide-react'
import './real-estate.css'

type Project={available:number;total:number;id:string;name:string;code:string;location:string;phase:string;delivery:string;broker:string;material:string;cv:string;sienge:string}
type Property={id:string;project:string;tower:string;number:string;floor:string;layout:string;area:number|null;parking:number|null;price:number|null;status:string;owner:string;contract:string}
type Client={code:string;id:string;name:string;phone:string;stage:string;origin:string;imported:string;broker:string;service:string;agent:string;last_message_at:string}
type FileData=Client&{interests:Pick<Project,'id'|'name'|'broker'|'material'>[];properties:{name:string;tower:string;number:string;contract:string}[];notes:string;protocols:{id:string;code:string;aberto_em:string;resultado:string}[]}
type Data={unit:string;projects:Project[];properties:Property[];clients:Client[]}
type Page='projects'|'properties'|'client360'
const path='/api/admin/company/estate'
const phases=['Pré-lançamento','Lançamento','Em obras','Entregue']
const statuses=['Disponível','Reservada','Vendida','Indisponível']
const currency=new Intl.NumberFormat('pt-BR',{style:'currency',currency:'BRL'})
const date=(s:string)=>s?new Date(s).toLocaleDateString('pt-BR'):'—'
const unitLabel=(p:{tower:string;number:string})=>[p.tower,p.number].filter(Boolean).join(' · ')
const normalize=(s:string)=>s.normalize('NFD').replace(/[\u0300-\u036f]/g,'').trim().toLowerCase()
async function request<T>(url:string,body?:object):Promise<T>{
 const res=await fetch(url,body?{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)}:{cache:'no-store'})
 const data=await res.json().catch(()=>null)
 if(!res.ok||!data)throw Error(data?.error||(res.status===403?'Sem acesso a esta ficha.':'Não foi possível concluir a operação.'))
 return data
}

function Summary({file:f,admin=false}:{file:FileData;admin?:boolean}){
 return <div className="estate-summary">
  <div><strong>{f.name||f.phone} · Contato {f.code}</strong> · {f.phone}</div>
  <div>Serviço <b>{f.service||'—'}</b> · Agente <b>{f.agent||'—'}</b> · Última mensagem <b>{date(f.last_message_at)}</b></div>
  <div>Origem <b>{String(f.origin||'—')}</b> · Etapa <b>{f.stage}</b>{f.imported&&<> · Empreendimento informado <b>{String(f.imported)}</b></>}</div>
  <h4>Unidades do cliente</h4>
  {f.properties.map((u,i)=><div key={i}>{u.name} · {unitLabel(u)}{u.contract&&' · '+u.contract}</div>)}
  {!f.properties.length&&<span>Nenhuma unidade vinculada.</span>}
  {admin?<><h4>Últimos atendimentos</h4>
   {f.protocols.map(p=><div key={p.id}>{date(p.aberto_em)} · Protocolo {p.code} · {p.resultado||'Aberto'}</div>)}
   {!f.protocols.length&&<span>Sem atendimentos registrados.</span>}</>:<>
   <h4>Interesses</h4>
   {f.interests.map(p=><div key={p.id}>{p.name}{p.broker&&' · '+p.broker} {p.material&&<a target="_blank" rel="noreferrer" href={p.material}>Material comercial</a>}</div>)}
   {!f.interests.length&&<span>Sem interesses registrados.</span>}
   {f.broker&&<div>Corretor do cliente <b>{f.broker}</b></div>}
   {f.notes&&<div><h4>Observações</h4>{f.notes}</div>}
  </>}
 </div>
}

export function ConversationFile({id}:{id:string}){
 const [sales,update]=useState<{name:string,partial:boolean,contracts:{number:string,status:string,date:string}[]}>(),[notice,tell]=useState(''),[loading,lock]=useState(false)
 async function consult(){
  lock(true);tell('');update(undefined)
  try{update(await request<NonNullable<typeof sales>>('/api/conversas/'+encodeURIComponent(id)+'/sienge'))}
  catch(e){tell((e as Error).message)}finally{lock(false)}
 }
 const [file,set]=useState<FileData>(),[error,warn]=useState('')
 useEffect(()=>{
  let live=true
  request<FileData>('/api/conversas/'+encodeURIComponent(id)+'/ficha').then(f=>{if(live)set(f)}).catch(e=>{if(live)warn(e.message)})
  return ()=>{live=false}
 },[id])
 return error?<p role="alert">{error}</p>:file?<><Summary file={file}/><div className="it-tools"><button disabled={loading} onClick={consult}>{loading?'Consultando…':'Consultar cadastro e contratos no Sienge'}</button>{notice&&<span role="status">{notice}</span>}</div>
 {sales&&<section><h3>{sales.name} · Sienge</h3>{sales.contracts.map((r,i)=><p key={i}>Contrato {r.number} · {r.status} · {r.date}</p>)}{sales.partial?<small>Consulta parcial. Apenas contratos com titularidade confirmada são exibidos.</small>:!sales.contracts.length&&<p>Nenhum contrato encontrado.</p>}</section>}</>:<p>Carregando ficha…</p>
}

function ProjectFields({item:p,names}:{item?:Project;names:string[]}){
 return <>
  <label>Nome do empreendimento<input required name="name" list="estate-names" maxLength={120} defaultValue={p?.name}/></label>
  <datalist id="estate-names">{names.map(n=><option key={n} value={n}/>)}</datalist>
  <label>Código<input name="code" maxLength={40} defaultValue={p?.code||''}/></label>
  <label>Bairro e cidade<input name="location" maxLength={120} defaultValue={p?.location}/></label>
  <label>Fase da obra<select name="phase" required defaultValue={p?.phase||''}><option disabled value="">Selecione</option>{phases.map(x=><option key={x}>{x}</option>)}</select></label>
  <label>Entrega prevista<input type="month" name="delivery" defaultValue={p?.delivery}/></label>
  <label>Equipe ou corretor responsável<input name="broker" maxLength={120} defaultValue={p?.broker}/></label>
  <label className="estate-wide">Link de plantas e materiais comerciais<input type="url" name="material" maxLength={1000} placeholder="https://" defaultValue={p?.material}/></label>
  <label>ID no CV CRM<input name="cv" maxLength={120} defaultValue={p?.cv}/></label>
  <label>ID no Sienge<input name="sienge" maxLength={120} defaultValue={p?.sienge}/></label>
 </>
}

function PropertyFields({item:p,data,project}:{item?:Property;data:Data;project:string}){
 const [status,set]=useState(p?.status||'')
 const [owner,link]=useState(p?.owner||'')
 return <>
  <label>Empreendimento<select required name="project" defaultValue={p?.project||project}><option disabled value="">Selecione</option>{data.projects.map(x=><option key={x.id} value={x.id}>{x.name}</option>)}</select></label>
  <label>Torre ou bloco<input name="tower" maxLength={40} defaultValue={p?.tower}/></label>
  <label>Número da unidade<input required name="number" maxLength={40} defaultValue={p?.number}/></label>
  <label>Andar<input name="floor" maxLength={20} defaultValue={p?.floor}/></label>
  <label>Tipologia<input name="layout" maxLength={120} placeholder="Ex. 3 quartos, 1 suíte" defaultValue={p?.layout}/></label>
  <label>Área (m²)<input type="number" step="0.01" min="0.01" name="area" defaultValue={p?.area??''}/></label>
  <label>Vagas<input type="number" min="0" name="parking" defaultValue={p?.parking??''}/></label>
  <label>Valor (R$)<input type="number" min="0" step="0.01" name="price" defaultValue={p?.price??''}/></label>
  <label>Situação<select name="status" required value={status} onChange={e=>set(e.target.value)}><option disabled value="">Selecione</option>{statuses.map(x=><option key={x}>{x}</option>)}</select></label>
  <div className="estate-wide estate-pair" hidden={status!=='Vendida'}>
   <label>Proprietário<select name="owner" disabled={status!=='Vendida'} value={owner} onChange={e=>link(e.target.value)}><option value="">Sem vínculo</option>{data.clients.map(x=><option key={x.id} value={x.id}>{x.code} · {x.name} · {x.phone}</option>)}</select></label>
   <label>Situação contratual<input name="contract" disabled={status!=='Vendida'} maxLength={120} defaultValue={p?.contract}/></label>
  </div>
 </>
}
function ClientFields({file,projects}:{file:FileData;projects:Project[]}){
 return <>
  <Summary file={file} admin/>
  <fieldset><legend>Empreendimentos de interesse</legend>
   {projects.map(p=><label key={p.id}><input type="checkbox" name="interests" value={p.id} defaultChecked={file.interests.some(i=>i.id===p.id)}/>{p.name}</label>)}
   {!projects.length&&<span>Cadastre um empreendimento para marcar interesses.</span>}
  </fieldset>
  <label>Corretor do cliente<input name="broker" maxLength={120} defaultValue={file.broker||''}/></label>
  <label className="estate-wide">Observações para o atendimento<textarea name="notes" rows={3} maxLength={1000} defaultValue={file.notes}/></label>
 </>
}

export function RealEstate({page,open}:{page:Page;open:(s:string)=>void}){
 const [data,set]=useState<Data>(),[names,suggest]=useState<string[]>([])
 const [id,edit]=useState<string>(),[file,view]=useState<FileData>()
 const [error,warn]=useState(''),[busy,lock]=useState(false),[saved,done]=useState(false)
 const [q,search]=useState(''),[project,filter]=useState(''),[status,choose]=useState('')
 const [limit,more]=useState(50)
 const listUrl=path+'?page='+page
 const projects=page==='projects',clients=page==='client360'
 const Icon=projects?Building2:clients?ContactRound:DoorOpen
 const title=projects?'Empreendimentos':clients?'Ficha do cliente':'Unidades imobiliárias'
 useEffect(()=>{
  let live=true
  request<Data>(listUrl).then(d=>{if(live)set(d)}).catch(e=>{if(live)warn(e.message)})
  if(projects)request<{projects:string[]}>('/api/admin/leal').then(d=>{if(live)suggest(d.projects)}).catch(()=>{})
  return ()=>{live=false}
 },[projects,listUrl])
 if(!data)return <div className="it-desk"><section>{error?<p role="alert">{error}</p>:<p>Carregando…</p>}</section></div>
 const estate=data
 const property=estate.properties.find(p=>p.id===id)
 const projectMap=new Map(estate.projects.map(x=>[x.id,x]))
 const clientMap=new Map(estate.clients.map(x=>[x.id,x]))
 async function start(value:string){
  warn('');done(false);lock(true)
  try{
   if(clients)view(await request<FileData>(path+'/clients/'+encodeURIComponent(value)))
   edit(value)
  }catch(e){warn((e as Error).message)}finally{lock(false)}
 }
 async function save(e:FormEvent<HTMLFormElement>){
  e.preventDefault()
  const f=new FormData(e.currentTarget)
  if(property?.owner&&property.owner!==f.get('owner')&&!confirm('Alterar o vínculo do proprietário atual desta unidade?'))return
  lock(true);warn('')
  try{
   await request(path+'/'+(clients?'clients':page),{...Object.fromEntries(f),id,unit:estate.unit,interests:f.getAll('interests')})
   edit(undefined);done(true)
   set(await request<Data>(listUrl))
  }catch(e){warn((e as Error).message)}finally{lock(false)}
 }
 const matches=(...values:(string|null|undefined)[])=>normalize(values.join(' ')).includes(normalize(q))
 const rows=projects?estate.projects.filter(p=>matches(p.name,p.code,p.location,p.broker)).map(p=>{

  return {id:p.id,cells:[p.name,p.location,p.phase,p.delivery?.split('-').reverse().join('/'),p.available+' de '+p.total,p.material?<a href={p.material} target="_blank" rel="noreferrer">Materiais</a>:null]}
 }):clients?estate.clients.filter(c=>matches(c.code,c.name,c.phone,c.service,c.broker)).map(c=>({id:c.id,cells:[c.code,c.name,c.phone,c.service,c.broker,date(c.last_message_at)]})):
 estate.properties.filter(u=>(!project||u.project===project)&&(!status||u.status===status)&&matches(u.number,u.tower,u.layout,projectMap.get(u.project)?.name,clientMap.get(u.owner)?.name))
 .map(u=>({id:u.id,cells:[projectMap.get(u.project)?.name,unitLabel(u),u.layout,u.area?u.area+' m²':null,u.price==null?null:currency.format(u.price),u.status,clientMap.get(u.owner)?.name]}))
 const columns=projects?['Nome','Localização','Fase','Entrega','Disponíveis','Arquivos']:clients?['Código','Cliente','Telefone','Serviço','Corretor','Última mensagem']:['Empreendimento','Torre / unidade','Tipologia','Área','Valor','Situação','Proprietário']
 return <div className="it-desk estate"><section>
  <DeskHeading icon={Icon} title={title} hint={projects?'Localização, fase da obra e materiais de divulgação.':clients?'Contatos, interesses e imóveis vinculados.':'Disponibilidade, valores e proprietários por empreendimento.'}>{id!==undefined&&<button disabled={busy} onClick={()=>{edit(undefined);warn('')}}><ArrowLeft size={16}/>Voltar</button>}</DeskHeading>
  {id!==undefined?<form onSubmit={save}>
   {projects?<ProjectFields item={projectMap.get(id)} names={names}/>:clients?file&&<ClientFields file={file} projects={estate.projects}/>:<PropertyFields item={property} data={estate} project={project}/>}
   {error&&<span className="estate-wide" role="alert">{error}</span>}
   <div className="it-actions estate-wide"><button className="primary" disabled={busy}><Save size={16}/>Salvar</button><button type="button" disabled={busy} onClick={()=>{edit(undefined);warn('')}}>Cancelar</button></div>
  </form>:<>
   <div className="it-tools">
    <Search size={16}/><input type="search" aria-label={'Buscar em '+title} placeholder={clients?'Código, nome, telefone ou serviço':projects?'Nome, código ou bairro':'Unidade, torre ou proprietário'} value={q} onChange={e=>search(e.target.value)}/>
    {page==='properties'&&<><select aria-label="Filtrar empreendimento" value={project} onChange={e=>filter(e.target.value)}><option value="">Todos os empreendimentos</option>{estate.projects.map(x=><option key={x.id} value={x.id}>{x.name}</option>)}</select>
    <select aria-label="Filtrar situação" value={status} onChange={e=>choose(e.target.value)}><option value="">Todas as situações</option>{statuses.map(x=><option key={x}>{x}</option>)}</select></>}
    {!clients&&(projects||estate.projects.length?<button disabled={busy} className="primary" onClick={()=>start('')}><Plus size={16}/>{projects?'Novo empreendimento':'Nova unidade'}</button>:<button className="primary" onClick={()=>open('projects')}>Cadastrar empreendimento</button>)}
   </div>
   {saved&&<p role="status">Alterações salvas.</p>}
   {error&&<p role="alert">{error}</p>}
   <div className="it-table"><table><thead><tr>{columns.map(t=><th key={t}>{t}</th>)}<th>Ações</th></tr></thead>
    <tbody>{rows.slice(0,limit).map(r=><tr key={r.id}>{r.cells.map((v,i)=><td key={i}>{v||'—'}</td>)}<td><IconAction icon={clients?UserRoundSearch:Pencil} label={(clients?'Abrir ficha de ':'Editar ')+r.cells[0]} disabled={busy} onClick={()=>start(r.id)}/></td></tr>)}</tbody>
   </table></div>
   {!rows.length&&<EmptyPanel icon={Icon} title={q||project||status?'Nenhum resultado':'Sem registros em '+title.toLowerCase()}>{q||project||status?'Nenhum resultado para esses filtros.':projects?'Cadastre o primeiro empreendimento. O nome também será usado na triagem comercial.':clients?'Os contatos cadastrados aparecerão aqui.':estate.projects.length?'Nenhuma unidade cadastrada.':'Cadastre o empreendimento antes de adicionar unidades.'}</EmptyPanel>}
   {rows.length>limit&&<div className="it-tools"><button onClick={()=>more(limit+50)}>Mostrar mais</button></div>}
  </>}
 </section></div>
}
