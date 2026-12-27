import {Pencil,ChartColumn,Mail,Percent,TriangleAlert,Timer,CalendarClock,CalendarPlus,ClipboardCheck,Clock3,UsersRound,ContactRound,FilePenLine,Download,ShieldCheck,Search,CircleX,CirclePause,CheckCheck,Send,SlidersHorizontal,MessageSquareText,ChevronDown,CircleHelp,Eye,ArrowRight,RotateCcw} from 'lucide-react'
import {CampaignRecipients} from './CampaignRecipients'
import {WhatsAppPreview,type Sample} from './WhatsAppPreview'
import {TemplateUpload} from './TemplateUpload'
import {CompanySelect} from './CompanySelect'
import {csv} from './AdminReports'
import {IconAction,DeskHeading, EmptyPanel} from './WorkspaceParts'
import {useEffect,useRef,useState} from 'react'
import {ArrowLeft,Megaphone,Plus,RefreshCw,Save} from 'lucide-react'
import './campaigns.css'
import chatArt from '../art/chatting_5u5z.svg'

export type Person={code:string;stage?:string;id:string;name:string;phone:string;origin?:string;number?:string;projects:string[];consent:null|{allowed:number;source:string;changed:string}}
type Model={status:string;language:string;category:string;simple:boolean;header?:string;footer?:string;name:string;body:string;buttons:string[]}
type ReplyRoute={response_flow_id?:string|null;fallback_service_id?:string|null}
type Draft=ReplyRoute&{columns?:Record<string,Record<string,string>>;mapping?:string[];import?:string;copies?:Record<string,number>;names?:Record<string,string>,file?:string,byCode?:boolean,duplicate?:string,updateName?:boolean,shift?:string;campaign?:string;skipOpen?:boolean;notify?:boolean;exportLog?:boolean;personalized?:boolean;header?:string;footer?:string;media?:string;origin?:string;stage?:string;projectName?:string;title:string;kind:string;number:string;project:string;date:string;model:string;values:string[];body:string;buttons:string[];targets:{id:string;copies:number;skipped:boolean;statuses:string[];reply?:string}[]}
type Funnel={sent:number;delivered:number;read:number;responses:number;answeredSends:number;opened:number;active:number;closed:number;responseRate:number|null;conversionRate:number|null;outcomes:{name:string;total:number}[]}
type Batch=ReplyRoute&{funnel:Funnel;service:string;contacts:number;planned:number;ended?:string,changed:string;answered:number;id:string;total:number;revision:number;state:string;title:string;draft:Draft;counts:{status:string;total:number}[]}
type Data={responseFlows?:{id:string;name:string;services:string[]}[];fallbackServices?:{id:string;nome:string}[];limit?:number;more?:boolean;connectors?:{id:string;type:string;name?:string}[];attribution?:{attributed:number;unattributed:number;opened:number;closed:number;rate:number|null;reasons:Record<string,number>};dispatch?:boolean;company?:string;shifts:{id:string,name:string}[];campaigns:{id:string,name:string,description:string}[];unit:string;service:string;services:{id:string;nome:string;active:boolean}[];numbers:{id:string;name:string;official?:string;synced?:string;rejected?:string[];models:Model[]}[];projects:{id:string;name:string}[];people:Person[];batches:Batch[]}
const empty:Draft={exportLog:true,duplicate:'keep',title:'',kind:'Divulgação',number:'',project:'',date:'',model:'',body:'',buttons:[],values:[],targets:[]}
const when=(s:string)=>s?new Date(s).toLocaleString('pt-BR',{timeZone:'America/Belem',dateStyle:'short',timeStyle:'short'}):'Sem data'
const local=(s:string)=>s?new Date(Date.parse(s)-3*3600000).toISOString().slice(0,16):''
const iso=(s:string)=>s?new Date(s+'-03:00').toISOString():''
const norm=(s:string)=>s.normalize('NFD').replace(/[\u0300-\u036f]/g,'').toLowerCase().trim()
const fields=new Map([['{primeiro_nome}','Primeiro nome'],['{nome}','Nome completo'],['{empreendimento}','Empreendimento']])
function render(d:Draft,p:Person|undefined,project?:string){
 const name=(p&&d.updateName&&d.names?.[p.id]||p?.name)?.trim().replace(/\s+/g,' ')||''
 return d.body.replace(/\{\{(\d+)\}\}/g,(m,n)=>{
  const column=d.mapping?.[Number(n)-1]
  if(column)return p&&d.columns?.[p.id]?.[column]||'«'+column+'»'
  const value=d.values[Number(n)-1]
  if(d.personalized===false)return value||m
  if(value==='{nome}')return name||'«nome»'
  if(value==='{primeiro_nome}')return name.split(' ')[0]||'«primeiro nome»'
  if(value==='{empreendimento}')return project||'«selecione o empreendimento»'
  return value||m
 })
}
function deliveryStats(b:Batch){
 const count=(...states:string[])=>b.counts.reduce((sum,c)=>sum+(states.includes(c.status.toLowerCase())?c.total:0),0)
 const read=count('lida','lido','read')
 const delivered=read+count('entregue','delivered')
 const unconfirmed=count('enviada','enviado','sent')
 return {total:b.total,sent:delivered+unconfirmed,delivered,read,unconfirmed,
  failed:count('falhou','recusado','erro','failed'),blocked:count('bloqueado','bloqueada'),
  pending:count('agendado','enfileirado','processando'),review:count('revisar'),cancelled:count('cancelado')}
}
function ratio(value:number,base:number){
 return base?(value/base).toLocaleString('pt-BR',{style:'percent',minimumFractionDigits:2,maximumFractionDigits:2}):'—'
}
function DeliveryPanel({batch}:{batch:Batch}){
 const {total,sent,delivered,read,unconfirmed,failed,blocked,pending,review,cancelled}=deliveryStats(batch)
 const cards=[
  {title:'Total de mensagens',value:total,icon:Mail,tone:'pine',base:null,caption:contactsLabel(batch.contacts)},
  {title:'Enviadas',value:sent,icon:Send,tone:'blue',base:total,caption:'do total'},
  {title:'Entregues',value:delivered,icon:CheckCheck,tone:'green',base:sent,caption:'das enviadas'},
  {title:'Lidas',value:read,icon:Eye,tone:'teal',base:delivered,caption:'das entregues'},
  {title:'Taxa de leitura',value:read,icon:Percent,tone:'violet',base:sent,caption:'das enviadas'},
  {title:'Com erro',value:failed,icon:TriangleAlert,tone:'red',base:total,caption:'do total'},
 ]
 return <section className="hsm-stats" aria-label={'Estatísticas de '+batch.title}>
  <div className="hsm-stats-heading"><ChartColumn size={18}/><h3>Estatísticas do disparo</h3>
   {pending>0&&<span>{pending} na fila ou em processamento</span>}
   {blocked>0&&<span>Bloqueadas · {blocked}</span>}{review>0&&<span>Em revisão · {review}</span>}{cancelled>0&&<span>Canceladas · {cancelled}</span>}
  </div>
  <div className="hsm-stats-grid">{cards.map(({title,value,icon:Icon,tone,base,caption})=>{
   const rate=base===null?'':ratio(value,base)
   const isRate=tone==='violet'
   return <div key={title} data-tone={tone}>
    <Icon size={17} aria-hidden="true"/><span>{title}</span>
    <strong>{isRate?rate:value.toLocaleString('pt-BR')}</strong>
    <span>{!isRate&&rate&&<b>{rate} </b>}{caption}</span>
    {base!==null&&<progress aria-hidden="true" value={value} max={base||1}/>}
   </div>
  })}</div>
  <div className="hsm-unconfirmed"><Timer size={17}/><span>Sem confirmação de entrega</span><strong>{unconfirmed.toLocaleString('pt-BR')}</strong>
   <span>{ratio(unconfirmed,sent)} das enviadas</span><progress aria-hidden="true" value={unconfirmed} max={sent||1}/></div>
 </section>
}
function Results({batch:b}:{batch:Batch}){
 const f=b.funnel
 if(!f)return null
 const metrics:[string,number][]=[['Respostas atribuídas',f.responses],['Atendimentos iniciados',f.opened],['Em aberto',f.active],['Encerrados',f.closed]]
 return <><div className="cm-results">{metrics.map(([label,n])=><div key={label}>{label}<b>{n}</b></div>)}</div>
 <p>{f.answeredSends} envios com resposta · Taxa de resposta {percent(f.responseRate)} · Conversão em atendimento {percent(f.conversionRate)}</p>
 {f.outcomes.map(item=><span key={item.name}>{item.name} · {item.total} </span>)}</>
}
function percent(rate:number|null){return rate===null?'—':rate.toLocaleString('pt-BR')+'%'}
function Attribution({a}:{a:NonNullable<Data['attribution']>}){
 const labels:Record<string,string>={unsupported:'Evento sem resposta reconhecida',organic:'Sem disparo elegível',missing_context:'Sem referência ao HSM',ambiguous:'Ambígua',outside_window:'Fora da janela',unknown_context:'Referência sem correspondência',invalid_time:'Horário inválido',referral:'Anúncio',template_mismatch:'Modelo divergente',unconfirmed:'Envio não confirmado'}
 return <details className="cm-legend"><summary>WhatsApp da unidade · {a.attributed} mensagens atribuídas · {a.unattributed} sem atribuição · Taxa {percent(a.rate)}</summary>
 <p>Todos os serviços desde a implantação, independentemente dos filtros. Sem campanha de origem, {a.opened} atendimentos iniciados e {a.closed} encerrados.</p>
 {Object.entries(a.reasons).map(([k,v])=><div key={k}>{labels[k]||k} · {v}</div>)}</details>
}
async function api(url:string,body?:object){
 const r=await fetch(url,body?{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)}:{cache:'no-store'})
 const j=await r.json().catch(()=>null)
 if(!r.ok||!j)throw Error(j?.message||j?.error||'Não foi possível consultar as campanhas.')
 return j
}

type Campaign=Data['campaigns'][number]
type Props={admin?:boolean;catalog?:boolean;company?:string}
const root='/api/admin/company/campaigns'
const states=[
 ['rascunho','Rascunhos',FilePenLine,'blue'],
 ['agendada','Agendados',CalendarClock,'green'],
 ['pausada','Pausados',CirclePause,'amber'],
 ['concluída','Concluídos',CheckCheck,'purple']
] as const
const stateName:Record<string,string>={rascunho:'Rascunho',agendada:'Agendado',pausada:'Pausado',concluída:'Concluído',cancelada:'Cancelado'}
function BatchStatus({value}:{value:string}){
 const entry=states.find(([k])=>k===value)
 const Icon=entry?.[2]??(value==='cancelada'?CircleX:Clock3)
 return <span className="mk-tag" data-hue={entry?.[3]??'gray'}><Icon size={14}/>{stateName[value]||value}</span>
}
const sections=[
 ['setup','Agendamento',CalendarClock],['rules','Regras',SlidersHorizontal],['template','Modelo HSM',MessageSquareText],['audience','Destinatários',UsersRound]
] as const
function EditorNav(){
 return <div className="mk-jump cm-wide" role="group" aria-label="Ir para seção">{sections.map(([id,title,Icon])=><button type="button" key={id} onClick={e=>{
  const heading=e.currentTarget.form?.querySelector<HTMLElement>('#mk-'+id)
  heading?.focus({preventScroll:true})
  heading?.scrollIntoView({block:'start'})
 }}><Icon size={16}/>{title}</button>)}</div>
}
function Chapter({step}:{step:number}){
 const [id,title,Icon]=sections[step]
 return <h3 className="mk-section cm-wide" id={'mk-'+id} tabIndex={-1}><Icon size={18}/>{title}</h3>
}
const repetition=(rule?:string)=>rule==='keep'?'Manter envio repetido de mensagem':rule==='reject'?'Recusar arquivo com repetição':'Enviar apenas uma vez'
const contactsLabel=(n:number)=>n+(n===1?' contato':' contatos')
const messagesLabel=(n:number)=>n+(n===1?' mensagem':' mensagens')
const required=<b className="cm-required" aria-hidden="true">*</b>

export function Campaigns({admin=false,catalog=false,company='Conta atual'}:Props){
 if(catalog&&admin)return <CampaignCatalog company={company}/>
 return <Scheduler admin={admin} company={company}/>
}
function CampaignCatalog({company}:{company:string}){
 const [data,set]=useState<Pick<Data,'campaigns'|'company'|'unit'>>()
 const [editing,edit]=useState<Campaign>(),[selected,schedule]=useState<string>('')
 const [busy,lock]=useState(false),[error,warn]=useState(''),[message,tell]=useState('')
 const [q,search]=useState(''),[version,refresh]=useState(0)
 useEffect(()=>{
  let active=true
  api(root+'?catalog=1').then(d=>{if(active)set(d)}).catch(e=>{if(active)warn(e.message)})
  return ()=>{active=false}
 },[version])
 async function save(form:HTMLFormElement){
  if(!data||!editing||busy)return
  lock(true);warn('');tell('')
  try{
   const result=await api(root,{action:editing.id?'editCampaign':'createCampaign',unit:data.unit,id:editing.id,previous:data.campaigns.find(c=>c.id===editing.id),...Object.fromEntries(new FormData(form))})
   edit(undefined);tell(result.message);search('');refresh(v=>v+1)
  }catch(e){warn((e as Error).message)}finally{lock(false)}
 }
 if(selected)return <Scheduler admin company={company} initial={selected} exit={()=>schedule('')}/>
 const rows=data?.campaigns.filter(c=>norm(c.name+' '+c.description).includes(norm(q)))||[]
 return <div className="it-desk campaigns"><section>
  <DeskHeading icon={Megaphone} title={editing?editing.id?'Editar campanha':'Nova campanha':'Campanhas'} hint={data?.company||company}>
   {editing?<button disabled={busy} onClick={()=>{edit(undefined);warn('')}}><ArrowLeft size={15}/>Voltar</button>:
    <button className="primary" disabled={!data} onClick={()=>{edit({id:'',name:'',description:''});tell('');warn('')}}><Plus size={16}/>Nova campanha</button>}
  </DeskHeading>
  {error&&<p role="alert">{error} <button onClick={()=>{warn('');refresh(v=>v+1)}}>Atualizar lista</button></p>}
  {message&&<p role="status">{message}</p>}
  {editing?<form className="cm-catalog" onSubmit={e=>{e.preventDefault();void save(e.currentTarget)}}>
   <label><span>Nome da campanha {required}</span><input required maxLength={100} name="name" autoFocus placeholder="Ex. Lançamento de empreendimento" defaultValue={editing.name}/></label>
   {editing.id?<label>Conta<input readOnly value={data?.company||company}/></label>:<CompanySelect editing required/>}
   <label className="cm-wide">Descrição<textarea rows={3} placeholder="Objetivo e público da campanha" maxLength={1500} name="description" defaultValue={editing.description}/></label>
   <div className="it-actions"><button type="button" disabled={busy} onClick={()=>{edit(undefined);warn('')}}>Cancelar</button><button className="primary" disabled={!data||busy}><Save size={15}/>Salvar campanha</button></div>
  </form>:<>
   <div className="it-tools mk-toolbar"><label className="mk-search"><Search size={16}/><input type="search" value={q} placeholder="Buscar campanha" aria-label="Buscar campanha" onChange={e=>search(e.target.value)}/></label><CompanySelect/><span className="mk-tag" data-hue="amber">{rows.length} {rows.length===1?'campanha':'campanhas'}</span></div>
   {!data&&!error?<p role="status">Carregando campanhas…</p>:rows.length?<div className="mk-grid">
    {rows.map(c=><article key={c.id} className="mk-card">
     <div className="mk-title"><i className="mk-icon" data-hue="amber"><Megaphone size={20}/></i><h3>{c.name}</h3>
     <IconAction icon={Pencil} label={'Editar '+c.name} onClick={()=>{edit(c);tell('');warn('')}}/></div>
     {c.description&&<p>{c.description}</p>}
     <footer><button onClick={()=>{schedule(c.id);tell('')}}><CalendarPlus size={16}/>Agendar disparo HSM<ArrowRight size={15}/></button></footer>
    </article>)}
   </div>:data&&<div className="mk-blank"><img src={chatArt} alt=""/><div><h3>{q?'Nenhum resultado':'Crie sua primeira campanha'}</h3>
    {q?<button onClick={()=>search('')}>Limpar busca</button>:<p>Agrupe os disparos de um evento, lançamento ou divulgação.</p>}</div></div>}
  </>}
 </section></div>
}

type Pending={action:string;prompt:string;item:Batch}
function Scheduler({admin=false,company='Conta atual',initial='',exit}:Props&{initial?:string;exit?:()=>void}){
 const url=admin?root:'/api/conversas/campanhas'
 const [data,set]=useState<Data>(),[service,select]=useState(''),[version,refresh]=useState(0)
 const [error,warn]=useState(''),[message,tell]=useState(''),[busy,lock]=useState(false)
 const [screen,show]=useState<'list'|'edit'|'review'|'people'>(initial?'edit':'list')
 const [catalogError,failedCatalog]=useState(false)
 const [fileSample,asset]=useState<Sample>(),[issue,alertModel]=useState('')
 const [draft,change]=useState<Draft>({...empty,campaign:initial}),[batch,choose]=useState<Batch>()
 const [sample,preview]=useState(''),[target,loadTarget]=useState('')
 const [ids,mark]=useState<string[]>([]),[q,search]=useState(''),[person,focus]=useState<Person>()
 const [pending,confirmAction]=useState<Pending>(),[filter,filterBy]=useState(''),[status,setStatus]=useState(''),[group,groupBy]=useState(''),[term,find]=useState('')
 const [seen,dismiss]=useState<string[]>([])
 const [page,go]=useState(1),[directory,listPage]=useState<Person[]>(),[more,nextPage]=useState(false)
 const limit=data?.limit||5000
 const columnOptions=[...new Set(Object.values(draft.columns||{}).flatMap(row=>Object.keys(row)))]
 const [importing,reading]=useState(false)
 const area=useRef<HTMLDivElement>(null)
 const jump=()=>{area.current?.scrollTo({top:0});area.current?.querySelector('header')?.scrollIntoView({block:'nearest'})}
 const listing=screen==='list',reviewing=screen==='review'
 const endpoint=url+(listing?'?overview=1':'?service='+encodeURIComponent(service)+(target?'&batch='+encodeURIComponent(target):'&form=1'))
 useEffect(()=>{
  let live=true,running=false
  set(undefined)
  async function load(first:boolean){
   if(running||(!first&&document.hidden))return
   running=true
   try{
    const d:Data=await api(endpoint)
    if(!live)return
    if(target){
     const row=d.batches.find(b=>b.id===target)
     if(!row){back();warn('Disparo indisponível neste serviço.');return}
     choose(row);change({...row.draft,response_flow_id:row.response_flow_id,fallback_service_id:row.fallback_service_id,duplicate:row.draft.duplicate||'skip',skipOpen:!!row.draft.skipOpen,copies:Object.fromEntries(row.draft.targets.map(t=>[t.id,t.copies]))})
     mark(row.draft.targets.map(t=>t.id))
    }
    set(d)
   }catch(e){if(live){set(undefined);warn((e as Error).message)}}
   finally{running=false}
  }
  void load(true)
  const timer=listing||reviewing?setInterval(()=>void load(false),20000):undefined
  return ()=>{live=false;clearInterval(timer)}
 },[endpoint,target,version,screen])
 function back(){
  listPage(undefined);go(1);failedCatalog(false);asset(undefined);alertModel('')
  set(undefined);show('list');preview('');focus(undefined);warn('');tell('');search('');choose(undefined);confirmAction(undefined);loadTarget('');mark([]);jump()
 }
 function start(b?:Batch,review=false){
  back();select(b?.service||filter);loadTarget(b?.id||'');change({...empty,campaign:group});show(review?'review':'edit')
 }
 async function post(action:string,body:object={},item=batch){
  if(!data||busy)return
  lock(true);warn('');tell('')
  try{
   const result=await api(url,{action,service:item?.service||data.service,unit:data.unit,id:item?.id,revision:item?.revision,...body,...(action==='save'?{response_flow_id:draft.response_flow_id||null,fallback_service_id:draft.fallback_service_id||null}:{})})
   if(action==='consent'||action==='mergeAudience'){focus(undefined);listPage(undefined);go(1)}
   else if(action==='reopen')start(item)
   else if(action==='save'){
    set(undefined);select(data.service);loadTarget(result.id);show('review');jump()
   }else back()
   tell(result.message);refresh(v=>v+1)
  }catch(e){warn((e as Error).message);jump()}finally{lock(false);confirmAction(undefined)}
 }
 function operate(action:string,prompt:string,item=batch){
  if(item){confirmAction({action,prompt,item});jump()}
 }
 async function exportTickets(){
  if(!data||!batch||busy)return
  lock(true);warn('');tell('')
  try{
   const result=await api(endpoint+'&export='+encodeURIComponent(batch.id))
   if(result.unit!==data.unit)throw Error('A conta mudou. Atualize a página.')
   if(!result.rows.length){tell('Nenhum protocolo associado a uma resposta direta neste serviço.');jump();return}
   const rows=result.rows.map((r:Record<string,string>)=>({Protocolo:r.protocolCode,Código:r.contactCode,Campanha:r.campaign_name,Agendamento:r.batch_name,Modelo:r.template_name,Situação:r.status,Resposta:r.created_at,Encerramento:r.encerrado_em,Resultado:r.resultado}))
   csv(rows,Object.keys(rows[0]),'Atendimentos')
  }catch(e){warn((e as Error).message);jump()}finally{lock(false)}
 }
 const flows=data?.responseFlows??[],queues=data?.fallbackServices??[]
 function replyRoute(route:ReplyRoute){
  const flow=flows.find(f=>f.id===route.response_flow_id)
  const fallback=queues.find(q=>q.id===route.fallback_service_id)
  const invalid=!!route.response_flow_id&&!flow||!!route.fallback_service_id&&!fallback
  return {flow,fallback,invalid,
   name:flow?.name||(route.response_flow_id?'Fluxo indisponível':'Fluxo do canal'),
   destination:flow?flow.services.map(id=>queues.find(q=>q.id===id)?.nome).join(' / ')||'Sem transferência direta':route.response_flow_id?'Contingência':'Conforme o canal',
   queue:fallback?.nome||(route.fallback_service_id?'Fila indisponível':flow?'Selecione uma fila':'Fila do canal')}
 }
 const {flow,fallback,invalid}=replyRoute(draft)
 const routeBlock=invalid?'Revise o fluxo e a fila de contingência deste disparo.':flow&&!fallback?'Selecione uma fila de contingência para este fluxo.':''
 function routeSummary(route:ReplyRoute){
  const {name,destination,queue,invalid}=replyRoute(route)
  return <div className="mk-route" aria-live="polite"><MessageSquareText size={16}/><span>{name}</span><ArrowRight size={16}/>
   <strong>{destination}</strong><span className="mk-tag" data-hue={invalid?'red':'amber'}>Contingência · {queue}</span></div>
 }
 const patch=(fields:Partial<Draft>)=>change(d=>({...d,...fields}))
 const channel=data?.numbers.find(n=>n.id===draft.number)
 const matching=(p:Person)=>norm([p.code,p.name,p.phone,p.origin].join(' ')).includes(norm(q))
 const approved=channel?.synced?channel.models.filter(m=>m.status==='APPROVED'&&m.language==='pt_BR'&&m.category==='MARKETING'&&m.simple):[]
 const current=approved.find(m=>m.name===draft.model)
 const stale=!!(data&&draft.model&&(!current||current.body!==draft.body||(current.header||'NONE')!==(draft.header||'NONE')||(current.footer||'')!==(draft.footer||'')||JSON.stringify(current.buttons)!==JSON.stringify(draft.buttons)))
 const reason=channel?.rejected?.includes(draft.model)?'Modelo rejeitado pela Meta.':'Modelo desatualizado ou indisponível nesta linha.'
 const needsFile=!!draft.header&&draft.header!=='NONE'&&!draft.media?.startsWith('tm_')
 useEffect(()=>{
  if(screen!=='edit'||!stale)return
  alertModel(reason+' Selecione outro HSM aprovado. A mídia e as variáveis anteriores foram desvinculadas.')
  asset(undefined)
  change(d=>({...d,body:'',model:'',mapping:[],header:'',footer:'',media:'',buttons:[],values:[]}))
 },[screen,stale,reason])
 useEffect(()=>{
  if(screen!=='edit'&&screen!=='review')return
  let live=true,revision=0
  const refresh=()=>{
   const request=++revision
   void api(endpoint).then((next:Data)=>{
    if(!live||request!==revision)return
    if(next.unit!==data?.unit){failedCatalog(true);return}
    failedCatalog(false)
    set(old=>old&&old.unit===next.unit?{...old,numbers:next.numbers,dispatch:next.dispatch}:old)
   }).catch(()=>{if(live&&request===revision)failedCatalog(true)})
  }
  window.addEventListener('focus',refresh)
  return ()=>{live=false;window.removeEventListener('focus',refresh)}
 },[screen,endpoint,data?.unit])
 const eligible=(data?.people||[]).filter(p=>(!draft.origin||p.origin===draft.origin)&&(!draft.stage||p.stage===draft.stage)&&p.consent?.allowed===1&&(!draft.project||p.projects.includes(draft.project))&&(!draft.number||!p.number||p.number===draft.number))
 const eligibleIds=new Set(eligible.map(p=>p.id))
 const visible=directory?directory.filter(p=>eligibleIds.has(p.id)):eligible.filter(matching).slice(0,100)
 useEffect(()=>{
  if(!data?.service||!['edit','people'].includes(screen))return
  let live=true
  const timer=setTimeout(()=>{void api(url+'?directory=1&service='+encodeURIComponent(data.service)+'&page='+page+'&q='+encodeURIComponent(q)).then(res=>{
   if(!live||!Array.isArray(res.people))return
   listPage(res.people);nextPage(res.more)
   set(old=>old?{...old,people:[...new Map([...old.people.filter(p=>ids.includes(p.id)),...res.people].map(p=>[p.id,p])).values()]}:old)
  }).catch(()=>{if(live)warn('Não foi possível atualizar os contatos.')})},350)
  return ()=>{live=false;clearTimeout(timer)}
 },[data?.service,screen,url,q,page,ids,version])
 const pager=<div className="it-actions"><button type="button" disabled={page===1} onClick={()=>go(page-1)}>Página anterior</button>Página {page}<button type="button" disabled={!more} onClick={()=>go(page+1)}>Próxima página</button></div>

 const missingColumn=draft.mapping?.find(k=>k&&ids.some(id=>!draft.columns?.[id]?.[k]?.trim()))
 const clearMappings=()=>draft.values.map((value,i)=>draft.mapping?.[i]?'':value)
 const countFor=(id:string)=>draft.duplicate==='keep'?draft.copies?.[id]||1:1
 const messages=ids.reduce((n,id)=>n+countFor(id),0)
 function clearPeople(next:string[]=[]){
  mark(next);warn('');patch({names:{},copies:{},file:'',values:clearMappings(),columns:{},mapping:[],import:undefined,updateName:false});tell('')
 }
 const people=new Map(data?.people.map(p=>[p.id,p]))
 const recipient=people.get(ids.includes(sample)?sample:ids[0])
 const project=reviewing?draft.projectName:data?.projects.find(p=>p.id===draft.project)?.name
 const sampleView=<div className="cm-wide cm-sample">
   <label>Prévia por destinatário<select disabled={!ids.length} value={recipient?.id||''} onChange={e=>preview(e.target.value)}>
    {!ids.length&&<option value="">Selecione o público</option>}
    {ids.map(id=><option key={id} value={id}>{people.get(id)?.name}</option>)}
   </select></label>
   <WhatsAppPreview admin={admin} sample={fileSample} unit={data?.unit||''} sender={channel?.official||channel?.name} model={{...draft,body:render({...draft,personalized:!reviewing||!!draft.personalized},recipient,project)}}/>
   {catalogError&&<p role="alert">Falha ao atualizar modelos. Verifique a conexão e reabra o disparo antes de agendar.</p>}
   {stale&&<p className="hsm-warning" role="alert">{reason} Revise o disparo antes de agendar.</p>}
   <small>Prévia gratuita. A Meta pode cobrar por mensagem entregue no envio real.</small>
 </div>
 const account=data?.company||company
 const active=data?.services.find(s=>s.id===data.service)?.active
 const campaignName=(b:Batch)=>data?.campaigns.find(c=>c.id===b.draft.campaign)?.name||'—'
 const matchingBatches=(listing&&data?data.batches:[]).filter(b=>(!filter||b.service===filter)&&(!group||b.draft.campaign===group)&&norm([b.title,b.draft.model,campaignName(b)].join(' ')).includes(norm(term)))
 const clearFilters=()=>{find('');filterBy('');groupBy('');setStatus('')}
 const filtered=status?matchingBatches.filter(b=>b.state===status):matchingBatches
 const [statsId,showStats]=useState<string>()
 const schedules=filtered.map(b=>{
  const {sent,delivered,read,failed,unconfirmed}=deliveryStats(b)
  const reply=replyRoute(b)
  return {'Nome agendamento':b.title,'Fluxo de resposta':reply.name,'Destinos previstos':reply.destination,'Fila de contingência':reply.queue,'Data inicial':when(b.draft.date),'Qtd. mensagens':b.total,'Qtde. mensagens enviadas':sent,'% Enviadas':ratio(sent,b.total),'Entregues':delivered,'% Entregues das enviadas':ratio(delivered,sent),
   'Lidas':read,'% Lidas das entregues':ratio(read,delivered),'Taxa de leitura':ratio(read,sent),'Com erro':failed,'Sem confirmação de entrega':unconfirmed,
   Conta:account,Campanha:campaignName(b),Tipo:b.draft.kind,Status:b.state,'Data encerramento':b.state==='cancelada'?when(b.changed):b.ended?when(b.ended):'—',
   Serviço:data?.services.find(s=>s.id===b.service)?.nome||'—',Notificação:b.draft.notify?'Painel':'Não',Exportar:b.draft.exportLog?'Sim':'Não',
   'Atendimento aberto':b.draft.skipOpen?'Ignorar contato':'Manter envio','Repetição de contato':repetition(b.draft.duplicate),'Atualizar contato':b.draft.updateName?'Sim':'Não',
   'Identificação por telefone':b.draft.byCode?'Não':'Sim','Grupo horário':data?.shifts.find(g=>g.id===b.draft.shift)?.name||'Livre',Arquivo:b.draft.file||b.draft.media||'—'}
 })
 const serviceOptions=data?.services.map(s=><option key={s.id} value={s.id} disabled={!listing&&!s.active&&screen==='edit'}>{s.nome}{!s.active?' (inativo)':''}</option>)
 const campaignOptions=data?.campaigns.map(c=><option key={c.id} value={c.id}>{c.name}</option>)
 const excluded=batch?.draft.targets.reduce((n,t)=>n+(t.skipped?t.copies:0),0)||0
 const missing=batch&&ids.length<batch.contacts
 const modelBlock=catalogError?'Atualize o catálogo de modelos antes de continuar.':
  stale?reason:!current?'Selecione um HSM de marketing aprovado e sincronizado para esta linha.':
  needsFile?'Anexe '+(draft.header==='DOCUMENT'?'o PDF':draft.header==='VIDEO'?'o vídeo':'a imagem')+' para o cabeçalho do HSM.':''
 const dispatchBlock='Os disparos estão desabilitados neste ambiente.'
 const scheduleBlock=routeBlock||modelBlock||(!active?'O serviço está inativo. Escolha um serviço ativo.':
  !data?.campaigns.some(c=>c.id===draft.campaign)?'Selecione uma campanha cadastrada nesta conta.':
  !batch||!ids.length||missing||batch.planned<=excluded||!ids.every(id=>eligibleIds.has(id))?'Revise os destinatários. Confira consentimento, bloqueios e atendimentos abertos.':
  !draft.date||!(Date.parse(draft.date)>Date.now())?'Escolha uma data e hora futuras.':
  data.dispatch!==true?dispatchBlock:'')
 const canSchedule=!scheduleBlock

 return <div ref={area} className="it-desk campaigns"><section>
  <DeskHeading icon={reviewing?ClipboardCheck:screen==='people'?ShieldCheck:CalendarClock} hint={listing?account+' · WhatsApp oficial':reviewing?account+' · '+(data?.services.find(s=>s.id===data.service)?.nome||''):account} title={screen==='people'?'Permissões de marketing':screen==='edit'?'Agendamento de disparo HSM':reviewing?'Revisar disparo':'Disparos agendados'}>
   {listing&&data&&data.services.length>0&&<button className="primary" disabled={busy||!data.campaigns.length} onClick={()=>start()}><Plus size={16}/>Agendar disparo HSM</button>}
   {!listing?<button disabled={busy||importing} onClick={initial&&!target&&exit?exit:back}><ArrowLeft size={15}/>Voltar</button>:exit?<button onClick={exit}><ArrowLeft size={15}/>Campanhas</button>:null}
  </DeskHeading>
  {message&&<p role="status">{message}</p>}
  {error&&<p role="alert">{error} {!data&&<button onClick={()=>{warn('');refresh(v=>v+1)}}>Tentar novamente</button>}</p>}
  {!data&&!error&&<p>Carregando…</p>}
  {data&&(data.services.length===0?<EmptyPanel icon={ShieldCheck} title="Nenhum serviço disponível">{admin?'Vincule um serviço ativo à conta em Equipe e serviços.':'Peça ao administrador acesso ao serviço de destino.'}</EmptyPanel>:<>
   {pending&&<div className="cm-confirm" role="group" aria-label="Confirmar ação">
    <div><strong>{pending.item.title}</strong><div>{pending.prompt}</div></div>
    <button disabled={busy} onClick={()=>confirmAction(undefined)}>Voltar</button>
    <button className={pending.action==='cancel'?'danger':'primary'} disabled={busy||(pending.action==='approve'&&(!canSchedule||pending.item.revision!==batch?.revision))} onClick={()=>post(pending.action,{confirm:true,confirmCopies:pending.item.planned},pending.item)}>{pending.action==='cancel'?'Confirmar cancelamento':pending.action==='reopen'?'Retirar da fila':'Confirmar envio'}</button>
   </div>}
   {listing&&<>
    <div className="mk-stats" role="group" aria-label="Filtrar por situação">{states.map(([v,label,Icon,hue])=><button key={v} type="button" data-hue={hue} aria-pressed={status===v} onClick={()=>setStatus(status===v?'':v)}>
     <Icon size={18}/><span>{label}</span><strong>{matchingBatches.filter(b=>b.state===v).length}</strong>
    </button>)}</div>
    <div className="it-tools mk-tools">
     <label className="mk-search"><Search size={16}/><input type="search" placeholder="Buscar disparo ou HSM" aria-label="Buscar disparos" value={term} onChange={e=>find(e.target.value)}/></label>
     <select aria-label="Filtrar serviço" value={filter} onChange={e=>filterBy(e.target.value)}><option value="">Todos os serviços</option>{serviceOptions}</select>
     <select aria-label="Filtrar campanha" value={group} onChange={e=>groupBy(e.target.value)}><option value="">Campanhas</option>{campaignOptions}</select>
     <select aria-label="Filtrar status" value={status} onChange={e=>setStatus(e.target.value)}><option value="">Todos os status</option>{Object.entries(stateName).map(([v,n])=><option key={v} value={v}>{n}</option>)}</select>
    </div>
    <div className="mk-line">
     <strong>{filtered.length} {filtered.length===1?'disparo':'disparos'}</strong>
     {(filter||status||group||term)&&<IconAction icon={RotateCcw} label="Limpar filtros" onClick={clearFilters}/>}
     <div className="mk-actions">
      <button disabled={busy} onClick={()=>{back();select(filter);show('people')}}><ShieldCheck size={16}/>Permissões de marketing</button>
      <IconAction icon={Download} label="Exportar CSV" disabled={busy||!schedules.length} onClick={()=>csv(schedules,Object.keys(schedules[0]),'Agendamentos')}/>
      <IconAction icon={RefreshCw} label="Atualizar lista" disabled={busy} onClick={()=>{back();refresh(v=>v+1)}}/>
     </div>
    </div>
    {filtered.filter(b=>b.draft.notify&&b.state==='concluída'&&!seen.includes(b.id)).map(b=><div key={b.id} className="cm-notice" role="status">Processamento concluído · {b.title}<button onClick={()=>dismiss([...seen,b.id])}>Dispensar</button></div>)}
    {!filtered.length?<EmptyPanel icon={Megaphone} title="Nenhum disparo encontrado">{data.batches.length?'Revise os filtros de busca.':!data.campaigns.length
       ?admin?'Em Campanhas, cadastre uma campanha para esta conta antes de agendar o primeiro disparo.':'Solicite ao administrador o cadastro de uma campanha nesta conta para preparar o primeiro disparo.'
       :admin?'Crie um agendamento e revise os destinatários antes da aprovação.':'Prepare um rascunho para aprovação do administrador.'}</EmptyPanel>:
     <div className="mk-jobs" role="region" aria-label="Disparos agendados">
      {filtered.map((b,i)=>{
       const editable=b.state==='rascunho',queued=['agendada','pausada'].includes(b.state)
       const unstarted=queued&&b.counts.every(c=>c.status==='agendado')
       const row=schedules[i],sent=row['Qtde. mensagens enviadas']
       return <article key={b.id} className="mk-job" aria-label={b.title}>
        <div className="mk-job-header"><BatchStatus value={b.state}/><strong>{b.title}</strong><div className="mk-actions">
         {!editable&&<button className="mk-view" aria-expanded={statsId===b.id} onClick={()=>showStats(statsId===b.id?undefined:b.id)}><ChartColumn size={16}/>Estatísticas</button>}
         <button className="mk-view"  disabled={busy} onClick={()=>start(b,true)}>{editable?<ClipboardCheck size={16}/>:<Eye size={16}/>}{editable?'Revisar':'Detalhes'}</button>
         {editable&&<IconAction icon={Pencil} label={'Editar '+b.title} disabled={busy} onClick={()=>start(b)}/>}
         {admin&&unstarted&&<IconAction icon={Pencil} label={'Retirar da fila para editar '+b.title} disabled={busy} onClick={()=>operate('reopen','Retirar da fila para editar? O disparo exigirá nova aprovação.',b)}/>}
         {(editable||queued)&&<IconAction icon={CircleX} label={'Cancelar disparo '+b.title} disabled={busy} onClick={()=>operate('cancel','Cancelar este disparo? As mensagens já em processamento podem ser entregues.',b)}/>}
        </div></div>
        <div className="mk-summary">
         <div><small><Megaphone size={14}/>Campanha</small>{row.Campanha}</div>
         <div><small><CalendarClock size={14}/>Início em Belém</small>{row['Data inicial']}</div>
         <div><small><ContactRound size={14}/>Serviço</small>{row.Serviço}</div>
         <div><small><Send size={14}/>{editable?'Previstas':'Enviadas'}</small>{editable?b.planned:sent+' de '+b.total}
          {!editable&&b.total>0&&<progress aria-label="Mensagens enviadas" value={sent} max={b.total}/>}</div>
        </div>
        {routeSummary(b)}
        {!editable&&statsId===b.id&&<DeliveryPanel batch={b}/>}
        <details><summary><ChevronDown size={14}/>Mais informações</summary>
         <dl>{Object.entries(row).map(([k,v])=><div key={k}><dt>{k}</dt><dd>{v}</dd></div>)}</dl>
         <small>Entregues incluem lidas. O aceite de envio não confirma entrega.</small>
        </details>
       </article>
      })}</div>}
    {data.attribution&&<Attribution a={data.attribution}/>}
   </>}
   {screen==='people'&&<div className="it-tools"><label>Serviço<select disabled={busy} value={data.service} onChange={e=>{focus(undefined);select(e.target.value);search('');tell('');warn('')}}>{serviceOptions}</select></label></div>}
   {screen==='people'&&<>{pager}
    {admin&&!person&&<details><summary>Unificar cadastros duplicados</summary>
     <form onSubmit={e=>{e.preventDefault();const f=new FormData(e.currentTarget)
      if(confirm('Vincular o duplicado ao principal? O histórico será mantido e o duplicado sairá das listas de campanha.'))void post('mergeAudience',{primary:f.get('primary'),alias:f.get('alias'),confirm:true})
     }}>
      <label>Código principal<input name="primary" required pattern="[1-9][0-9]*"/></label>
      <label>Código duplicado<input name="alias" required pattern="[1-9][0-9]*"/></label>
      <small>Os dois registros devem ter o mesmo telefone, linha e serviço. Esta ação fica registrada.</small>
      <button disabled={busy}>Unificar contatos</button>
     </form>
    </details>}
    {!person?<><div className="it-tools"><input type="search" aria-label="Buscar contato" placeholder="Código, nome, telefone ou origem" value={q} onChange={e=>{go(1);search(e.target.value)}}/><span>Somente contatos autorizados entram nas campanhas. SAIR cancela a autorização.</span></div>
    <div className="it-table"><table><thead><tr><th>Código</th><th>Contato</th><th>Telefone</th><th>Permissão</th><th>Origem da decisão</th><th>Ação</th></tr></thead>
     <tbody>{(directory||data.people.filter(matching)).map(p=><tr key={p.id}><td>{p.code}</td><td>{p.name}</td><td>{p.phone}</td><td>{!p.consent?'Não registrada':p.consent.allowed?'Autorizado':'Descadastrado'}</td>
      <td>{p.consent? p.consent.source+' · '+when(p.consent.changed):'—'}</td><td><button onClick={()=>{focus(p);tell('')}}>Registrar</button></td></tr>)}</tbody></table>
     <p className="empty">Nenhum contato encontrado.</p></div></>:
    <form onSubmit={e=>{
     e.preventDefault();const f=new FormData(e.currentTarget)
     void post('consent',{contact:person.id,phone:person.phone,previous:person.consent?.changed,allowed:f.get('allowed')==='yes',source:f.get('source')})
    }}><h3>{person.name} · {person.phone}</h3>
     <label>Decisão do cliente<select name="allowed" required defaultValue=""><option disabled value="">Selecione</option>
      <option value="no">Não quer receber</option>{(person.consent?.allowed!==0)&&<option value="yes">Autorizou mensagens de marketing</option>}</select></label>
     <label>Origem e data da decisão<input name="source" minLength={3} maxLength={160} placeholder="Ex. formulário da visita, 12/12/2026" required/></label>
     <div className="it-actions"><button className="primary" disabled={busy}>Salvar decisão</button><button type="button" onClick={()=>focus(undefined)}>Cancelar</button></div>
    </form>}
   </>}
   {screen==='edit'&&<form className="cm-editor" onSubmit={e=>{e.preventDefault();if(!!routeBlock||!!modelBlock||busy||importing||missingColumn)return;if(!draft.byCode){void post('save',{...draft,targets:undefined,ids,names:Object.fromEntries(ids.flatMap(id=>draft.names?.[id]?[[id,draft.names[id]]]:[])),copies:Object.fromEntries(ids.map(id=>[id,countFor(id)]))});return}
    const codes=ids.map(id=>people.get(id)?.code)
    if(codes.some(code=>!code))return warn('Revise os contatos do serviço.')
    const copies=Object.fromEntries(ids.map((id,i)=>[codes[i]!,countFor(id)]))
    const names=Object.fromEntries(ids.flatMap((id,i)=>draft.names?.[id]?[[codes[i]!,draft.names[id]]]:[]))
    void post('save',{...draft,targets:undefined,codes,copies,names})}}>
    {!active&&<span role="alert" className="cm-wide">O serviço está inativo. É necessário um serviço ativo para salvar o agendamento.</span>}
    {missing&&<span className="cm-wide" role="alert">Há contatos fora do serviço. Ao salvar, a lista ficará restrita à seleção atual.</span>}
    <EditorNav/>
    <Chapter step={0}/>
    <label className="cm-wide"><span>Nome do Agendamento {required}</span><input required maxLength={100} placeholder="Nome do Agendamento" value={draft.title} onChange={e=>patch({title:e.target.value})}/></label>
    <div className="cm-account">{admin&&!batch?<CompanySelect editing required/>:<label><span>Conta {required}</span><select value={data.unit} disabled><option value={data.unit}>{account}</option></select></label>}</div>
    <label><span>Serviço {required} <span className="mk-help" title="O serviço define quais contatos e permissões estarão disponíveis. A troca limpa a seleção de destinatários."><CircleHelp size={14}/></span></span>
     <select required disabled={!!batch||importing} value={data.service} onChange={e=>{select(e.target.value);clearPeople();patch({origin:'',stage:''});search('');warn('')}}>{serviceOptions}</select></label>
    <label><span>Campanha {required}</span><select required disabled={importing} value={draft.campaign||''} onChange={e=>{if(draft.import)clearPeople();patch({campaign:e.target.value})}}><option value="">Selecione</option>{campaignOptions}</select></label>
    <label>Tipo<select value={draft.kind} onChange={e=>patch({kind:e.target.value})}>{['Divulgação','Convite','Lançamento'].map(k=><option key={k}>{k}</option>)}</select></label>
    <label>Data inicial · horário de Belém<input type="datetime-local" value={local(draft.date)} onChange={e=>patch({date:iso(e.target.value)})}/></label>
    <label>Grupo de horário<select value={draft.shift||''} onChange={e=>patch({shift:e.target.value})}><option value="">Sem restrição</option>{data.shifts.map(g=><option key={g.id} value={g.id}>{g.name}</option>)}</select></label>
    {draft.shift&&<small className="cm-wide">Fora do horário selecionado, a fila aguarda o próximo período disponível.</small>}
   <div className="cm-wide mk-sheet">
    <h3><MessageSquareText size={18}/>Respostas do WhatsApp</h3>
    <div className="mk-routing">
     <label>Fluxo de resposta<select value={draft.response_flow_id||''} onChange={e=>patch({response_flow_id:e.target.value})}>
      <option value="">Usar fluxo do canal</option>
      {!!draft.response_flow_id&&!flow&&<option value={draft.response_flow_id} disabled>Fluxo indisponível</option>}
      {flows.map(f=><option key={f.id} value={f.id}>{f.name}</option>)}
     </select></label>
     <label>Fila de contingência<select required={!!draft.response_flow_id} value={draft.fallback_service_id||''} onChange={e=>patch({fallback_service_id:e.target.value})}>
      <option value="">{draft.response_flow_id?'Selecione um serviço ativo':'Usar fila do canal'}</option>
      {!!draft.fallback_service_id&&!fallback&&<option disabled value={draft.fallback_service_id}>Serviço indisponível</option>}
      {queues.map(q=><option key={q.id} value={q.id}>{q.nome}</option>)}
     </select></label>
    </div>
    {routeSummary(draft)}
    {routeBlock&&<p role="alert">{routeBlock}</p>}
    <small>Destinos possíveis para respostas identificadas. Atendimentos humanos em andamento continuam com a equipe atual.</small>
   </div>
    <Chapter step={1}/>
    <label className="cm-switch mk-switch"><input type="checkbox" role="switch" checked={!!draft.notify} onChange={e=>patch({notify:e.target.checked})}/>Avisar ao concluir o disparo</label>
    <label className="cm-switch mk-switch"><input type="checkbox" role="switch" checked={!!draft.exportLog} onChange={e=>patch({exportLog:e.target.checked})}/>Permitir exportação de atendimentos</label>
    <label><span>Atendimento em aberto {required}</span><select required value={draft.skipOpen===undefined?'':draft.skipOpen?'skip':'include'} onChange={e=>patch({skipOpen:e.target.value==='skip'})}><option value="" disabled>Selecione</option><option value="include">Manter envio de mensagem</option><option value="skip">Ignorar contato na aprovação e no envio</option></select></label>
    <label><span>Contato repetido {required}</span><select required disabled={importing} value={draft.duplicate} onChange={e=>{if(draft.file)clearPeople();patch({duplicate:e.target.value})}}>{['keep','skip','reject'].map(rule=><option value={rule} key={rule}>{repetition(rule)}</option>)}</select></label>
    <Chapter step={2}/>
    <label>WhatsApp oficial<select disabled={importing||busy} value={draft.number} onChange={e=>{clearPeople();alertModel('');asset(undefined);patch({number:e.target.value,header:'',footer:'',media:'',model:'',body:draft.model?'':draft.body,values:[],buttons:[]})}}><option value="">Definir depois</option>{data.numbers.map(n=><option value={n.id} key={n.id}>{n.name}</option>)}</select></label>
    <label>Modelo de marketing<select required disabled={!approved.length||busy||importing} value={draft.model} onChange={e=>{
     alertModel('');asset(undefined);const m=approved.find(x=>x.name===e.target.value)
     patch({mapping:[],header:m?.header||'',footer:m?.footer||'',media:'',model:m?.name||'',body:m?.body||draft.body,values:Array(m?.body.match(/\{\{\d+\}\}/g)?.length||0).fill(''),buttons:m?.buttons||[]})
    }}><option value="" disabled>Selecione um HSM aprovado</option>{approved.map(m=><option key={m.name} value={m.name}>{m.name}{m.header==='IMAGE'?' · Imagem':m.header==='DOCUMENT'?' · PDF':m.header==='VIDEO'?' · Vídeo':''}</option>)}</select></label>
    {needsFile&&<p className="cm-wide hsm-warning" role="status">{modelBlock}</p>}
    {issue&&<p role="alert" className="cm-wide hsm-warning">{issue}</p>}
    {channel&&!approved.length&&<p className="cm-wide hsm-warning" role="status">{!channel.synced?'Linha sem sincronização. Sincronize em Templates HSM.':'Nenhum modelo de marketing aprovado e compatível em português do Brasil.'}</p>}
    {!!channel?.rejected?.length&&<small className="cm-wide">Rejeitados pela Meta e indisponíveis para envio: {channel.rejected.join(', ')}</small>}
    {draft.header&&draft.header!=='NONE'&&<TemplateUpload sample={asset} key={draft.number+draft.model+draft.header} unit={data.unit} kind={draft.header} lock={lock} token={draft.media?.startsWith('tm_')?draft.media:''} onChange={media=>patch({media})}/>}
    {draft.footer&&<small>{draft.footer}</small>}
    <label className="cm-wide">Mensagem<textarea required maxLength={1024} readOnly rows={4} value={draft.body} placeholder="Selecione o modelo para visualizar a mensagem."/></label>
    {draft.values.map((v,i)=><label key={i}>Variável {i+1}
     <select aria-label={'Origem da variável '+(i+1)} value={draft.mapping?.[i]?'col:'+draft.mapping[i]:fields.has(v)?v:''} onChange={e=>{
      const value=e.target.value,column=value.startsWith('col:')?value.slice(4):''
      patch({mapping:draft.values.map((_,j)=>j===i?column:draft.mapping?.[j]||''),values:draft.values.map((x,j)=>i===j?column?'['+column+']':value:x)})
     }}>
      <option value="">Texto fixo</option>{columnOptions.map(k=><option key={k} value={'col:'+k}>Coluna · {k}</option>)}{[...fields].map(([key,label])=><option key={key} value={key}>{label}</option>)}
     </select>
     {!draft.mapping?.[i]&&!fields.has(v)&&<input required maxLength={200} value={v} placeholder="Texto para todos" onChange={e=>patch({values:draft.values.map((x,j)=>i===j?e.target.value:x)})}/>}</label>)}
    {!draft.model&&<small className="cm-wide">Escolha um modelo aprovado em português para salvar o rascunho.</small>}
    {draft.body&&sampleView}
    <Chapter step={3}/>
    <label>Empreendimento<select disabled={importing} value={draft.project} onChange={e=>{clearPeople();patch({project:e.target.value})}}><option value="">Todos</option>{data.projects.map(p=><option key={p.id} value={p.id}>{p.name}</option>)}</select></label>
    {(['origin','stage'] as const).map(k=><label key={k}>{k==='origin'?'Origem do contato':'Etapa comercial'}
      <select disabled={importing} value={draft[k]||''} onChange={e=>{clearPeople();patch({[k]:e.target.value})}}>
        <option value="">Todas</option>{[...new Set(data.people.map(p=>p[k]).filter(Boolean))].sort().map(v=><option key={v} value={v}>{v}</option>)}
      </select></label>)}
    <label>Identificação do contato<select value={draft.byCode?'code':'phone'} disabled={importing} onChange={e=>{clearPeople();patch({byCode:e.target.value==='code'})}}><option value="phone">Telefone com DDI</option><option value="code">Código do contato</option></select></label>
    <CampaignRecipients key={[data.unit,data.service,draft.campaign,draft.number,draft.model,draft.duplicate].join(':')} url={url} unit={data.unit} service={data.service} campaign={draft.campaign||''} number={draft.number} model={draft.model} variables={draft.values.length} connectors={data.connectors||[]} duplicate={draft.duplicate||'skip'} limit={limit} busy={importing||busy} lock={reading} apply={(result,file)=>{
     set({...data,people:[...new Map([...data.people,...result.people].map(p=>[p.id,p])).values()]})
     go(1);search('');listPage(result.people.slice(0,100));mark(result.people.map(p=>p.id))
     patch({import:result.import,file,names:result.names,copies:result.copies,columns:result.columns,values:clearMappings(),mapping:[],updateName:false,origin:'',stage:'',project:''})
     preview('');warn('')
    }}/>
    {draft.file&&<label className="cm-wide cm-switch"><input type="checkbox" role="switch" checked={!!draft.updateName} onChange={e=>patch({updateName:e.target.checked})}/>Atualizar nomes na aprovação · {draft.file}</label>}
    {missingColumn&&<p className="cm-wide" role="alert">A coluna {missingColumn} não está preenchida para todos os destinatários. Corrija a planilha ou altere a origem da variável.</p>}
    {messages>ids.length&&<span className="cm-wide" role="alert">{messages-ids.length} repetições incluídas. Cada linha repetida gera uma nova mensagem.</span>}
    <fieldset><legend>{messagesLabel(messages)} · {ids.length} de {eligible.length} com autorização</legend>
     <input type="search" placeholder="Código, nome, telefone ou origem" aria-label="Buscar destinatário" className="cm-find" value={q} onChange={e=>{go(1);search(e.target.value)}}/>
     <button disabled={importing||!visible.length||visible.length>limit} type="button" onClick={()=>clearPeople(visible.map(p=>p.id))}>Selecionar resultados</button>
     {pager}<button type="button" disabled={importing} onClick={()=>clearPeople()}>Limpar seleção</button>
     <div className="cm-people">{visible.map(p=><label key={p.id}><input type="checkbox" checked={ids.includes(p.id)} disabled={importing||messages+countFor(p.id)>limit&&!ids.includes(p.id)} onChange={e=>mark(e.target.checked?[...ids,p.id]:ids.filter(x=>x!==p.id))}/>{p.code} · {p.name} · {p.phone} {p.origin} {countFor(p.id)>1?' × '+countFor(p.id):''}</label>)}
      {!visible.length&&<span>Nenhum contato autorizado para este filtro. Revise as permissões de marketing.</span>}

      {ids.some(id=>!eligibleIds.has(id))&&<span role="alert">O público mudou. Limpe a seleção e revise os contatos.</span>}
     </div>
    </fieldset>
    <div className="it-actions cm-wide mk-save"><span><UsersRound size={16}/>{contactsLabel(ids.length)} · {messagesLabel(messages)}</span><button className="primary" disabled={!!routeBlock||!!modelBlock||!!missingColumn||busy||importing||!active||messages>limit}><Save size={15}/>Salvar e revisar rascunho</button><button type="button" disabled={busy||importing} onClick={back}>Cancelar</button></div>
   </form>}
   {reviewing&&batch&&<div className="cm-review">
    <div className="mk-review-head"><BatchStatus value={batch.state}/><h3>{draft.title}</h3>
     {batch.state==='rascunho'&&data.dispatch===false&&<span className="mk-tag" data-hue="amber"><ShieldCheck size={14}/>Envios desativados · somente revisão</span>}
    </div>
    {batch.counts.some(c=>c.status==='bloqueado'&&c.total>0)&&<div className="cm-notice" role="alert">Há envios bloqueados. Confira as permissões de disparo, sincronize o modelo e verifique a mídia e a linha. Antes de reagendar, exclua os destinatários já atendidos pelo lote.</div>}
    {batch.state!=='rascunho'&&<DeliveryPanel batch={batch}/>}
    <div className="mk-summary mk-facts">
     <div><small><Megaphone size={15}/>Campanha</small>{campaignName(batch)}</div>
     <div><small><CalendarClock size={15}/>Início em Belém</small>{when(draft.date)}</div>
     <div><small><UsersRound size={15}/>Seleção original</small>{contactsLabel(batch.contacts)}</div>
     <div><small><Send size={15}/>Mensagens</small>{batch.state==='rascunho'?batch.planned:batch.total}</div>
    </div>
    {batch.planned>batch.contacts&&<div role="alert">A seleção contém {batch.planned-batch.contacts} mensagens repetidas.</div>}
    {!!excluded&&<div>{excluded} mensagem(ns) {batch.state==='rascunho'?'com atendimento aberto agora. A regra será conferida novamente na aprovação.':'fora da fila por atendimento aberto.'}</div>}
    {routeSummary(batch)}
    <div className="mk-review-body">
     <div className="mk-sheet"><h3><SlidersHorizontal size={17}/>Configuração do disparo</h3>
      <dl>{[
       ['WhatsApp',channel?.name||'Número pendente'],['Modelo',draft.model||'Modelo pendente'],['Tipo',draft.kind],
       ['Empreendimento',data.projects.find(p=>p.id===draft.project)?.name||'Todos'],['Origem',draft.origin||'Todas'],['Etapa',draft.stage||'Todas'],
       ['Grupo de horário',data.shifts.find(s=>s.id===draft.shift)?.name||'Sem restrição'],
       ['Repetições',repetition(draft.duplicate)],['Atendimento aberto',draft.skipOpen?'Ignorar contato':'Manter envio']
      ].map(([k,v])=><div key={k}><dt>{k}</dt><dd>{v||'—'}</dd></div>)}</dl>
     </div>
     {sampleView}
    </div>
    {batch.counts.length>0&&<><Results batch={batch}/><small>Conversão indica abertura de atendimento a partir do disparo.</small></>}
    {draft.targets.some(t=>t.reply)&&<div>Respostas vinculadas · {draft.targets.filter(t=>t.reply).length}</div>}
    {draft.updateName&&<details><summary>Atualizações de nome ao aprovar</summary>{Object.entries(draft.names||{}).map(([id,name])=><p key={id}>{people.get(id)?.name} → {name}</p>)}</details>}
    {draft.exportLog&&<div className="it-actions"><button disabled={busy||!batch.funnel.responses} onClick={exportTickets}>Exportar atendimentos</button><button onClick={()=>csv(draft.targets.map(t=>({Código:people.get(t.id)?.code||'—',Contato:people.get(t.id)?.name||'—',Mensagens:t.copies,Situação:t.skipped?'Atendimento aberto':t.statuses.join(' / ')||batch.state,Resposta:t.reply||'—'})),['Código','Contato','Mensagens','Situação','Resposta'],'Destinatários')}>Exportar destinatários</button></div>}
    <details><summary>Público no serviço ({ids.length} de {batch.contacts})</summary><div className="cm-people">{draft.targets.map(({id,reply,statuses,copies,skipped})=>{
     const p=data.people.find(x=>x.id===id)
     return <span key={id}>{p?p.code+' · '+p.name+' · '+p.phone+' × '+copies+(skipped?' · Atendimento aberto':statuses.length?' · '+statuses.join(' / '):'')+(reply?' · '+reply:''):'Fora do serviço'}</span>
    })}</div></details>
    {batch.counts.length>0&&<div>{batch.counts.map(c=>c.status+' · '+c.total).join(' / ')}</div>}
    {batch.state==='rascunho'&&(!admin?<span>A aprovação e o agendamento são feitos pelo administrador.</span>:!canSchedule&&!stale&&!catalogError&&!(data.dispatch===false&&scheduleBlock===dispatchBlock)&&<span role="status">{scheduleBlock}</span>)}
    <div className="it-actions">
     {batch.state==='rascunho'&&<button disabled={busy} onClick={()=>start(batch)}><Pencil size={16}/>Editar rascunho</button>}
     {batch.state==='rascunho'&&admin&&<button className="primary" disabled={!canSchedule||busy} onClick={()=>operate('approve','Confirmar o envio real de até '+batch.planned+' mensagem(ns) para '+ids.length+' contato(s) em '+when(draft.date)+' (Belém)?'+(batch.planned>batch.contacts?' Inclui '+(batch.planned-batch.contacts)+' envio(s) repetido(s).':''))}><CalendarPlus size={16}/>Aprovar e agendar</button>}
     {batch.state==='agendada'&&<button disabled={busy} onClick={()=>post('pause')}>Pausar</button>}
     {batch.state==='pausada'&&admin&&<button disabled={busy} onClick={()=>operate('resume','Retomar envios pendentes, inclusive os já vencidos?')}>Retomar</button>}
     {['rascunho','agendada','pausada'].includes(batch.state)&&<button disabled={busy} onClick={()=>operate('cancel','Cancelar este disparo e todos os envios ainda na fila?')}><CircleX size={16}/>Cancelar disparo</button>}
    </div>
   </div>}
  </>)}
 </section></div>
}
