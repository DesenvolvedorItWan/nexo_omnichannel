import {PasswordMeter} from './AccountPassword'
import {lazy} from 'react'
const MetaTemplates=lazy(()=>import('./MetaTemplates').then(m=>({default:m.MetaTemplates})))
import {LogOut,Pencil,Copy,Eye,UsersRound,UserRoundCheck,BriefcaseBusiness,Gauge,ListOrdered,CalendarClock} from 'lucide-react'
import {AgentStatus,statusName,type Presence} from './AgentStatus'
import {useEventosPainel} from './useEventosPainel'
import {CompanySelect} from './CompanySelect'
const FlowConfig=lazy(()=>import('./FlowConfig').then(m=>({default:m.FlowConfig})))
const Services=lazy(()=>import('./Services').then(m=>({default:m.Services})))
import {ChannelBadge,Bubble,type BubbleMessage} from './ConversationUI'
import {Archive,numberOf} from './Archive'
import {WorkHours,type Shift} from './WorkHours'
import {IconAction,DeskHeading, Initials, EmptyPanel} from './WorkspaceParts'
import {useEffect,useState} from 'react'
import {Headphones,Users,SlidersHorizontal,Search,Plus,ArrowLeft,Settings,Building2,Radio,Plug,Clock,MessagesSquare,Sliders,KeyRound,ShieldCheck,Palette,ChevronRight} from 'lucide-react'
import './agent-desk.css'
const Insights=lazy(()=>import('./Insights').then(m=>({default:m.Insights})))
const Campaigns=lazy(()=>import('./Campaigns').then(m=>({default:m.Campaigns})))
const RealEstate=lazy(()=>import('./RealEstate').then(m=>({default:m.RealEstate})))

const MetaBusiness=lazy(()=>import('./MetaBusiness').then(m=>({default:m.MetaBusiness})))
const CompanyChannels=lazy(()=>import('./CompanyChannels').then(m=>({default:m.CompanyChannels})))
type Person={id:string,nome:string,requireNote?:boolean,questions?:string,destinations?:string[]}
type Agent=Person&{role?:string,presence?:Presence,shared?:boolean,priorities?:Record<string,number>,email?:string,password?:string,created_at?:string,shift?:string,alias?:string,services:string[],online:boolean,enabled?:boolean,balance?:boolean,account?:string,profile?:string,supervisor?:string}
type Profile={kind?:'agent'|'supervisor',start?:boolean,capacity?:number,receptive?:number,enabled?:boolean,balance?:boolean,accounts?:string[],services?:string[],priorities?:Record<string,number>,shared?:boolean,shift?:string,pickup?:boolean,id:string,name:string,inbound:number,outbound:number,signature:boolean,hsm:boolean,transfer:boolean,finish:boolean}
type Contact={code:string;protocolCode:string;channel?:string;sla?:{minutes:number;target:number;late:boolean;alert:boolean};id:string,name:string,phone:string,service:string,owner:string,ownerName:string,account:string,protocol:string,started:string,pending:number,answered:number}
type Team={loads?:Record<string,number>,paging?:{total:number},pauseTypes:string[],timezone:string,defaultShift:string,contactClasses?:string[],classes:string[],categories:string[],unit:string,revision:number,shifts:Shift[],agents:Agent[],services:Person[],accounts:Person[],supervisors:Agent[],profiles:Profile[],contacts:Contact[]}
type Message=BubbleMessage & {protocolo_id?:string}

const titles={dialogflow:'Dialogflow ES',services:'Serviços',scheduled:'Disparos agendados',history:'Histórico de conversas',customers:'Contatos',shifts:'Grupos de horário',accounts:'Contas',channels:'Canais de atendimento',integrations:'Integrações',meta:'Meta',templates:'Templates HSM',sla:'Filas e SLA',projects:'Empreendimentos',properties:'Unidades imobiliárias',client360:'Ficha do cliente',campaigns:'Campanhas',serviceBI:'Indicadores e satisfação',monitor:'Monitoramento de agentes',directory:'Agentes',profiles:'Perfil de agentes',tickets:'Atendimentos',settings:'Configurações'}
export type DeskPage=keyof typeof titles
const fresh:Profile={enabled:false,balance:false,start:false,pickup:false,id:'',name:'',inbound:10,outbound:5,signature:false,hsm:false,transfer:false,finish:false}
async function request(url:string,body?:object){
 const r=await fetch(url,body?{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)}:{cache:'no-store'})
 const result=await r.json().catch(()=>null)
 if(!r.ok||!result)throw Error(r.status===503&&url.endsWith('/edit')?'Não foi possível verificar a nova senha. Tente novamente mais tarde.':result?.error||'Não foi possível carregar ou salvar os dados.')
 return result
}
export function AgentDesk({page,open,company,supervised=false}:{supervised?:boolean,company?:string,page:DeskPage,open:(s:string)=>void}){
 const path=supervised?'/api/conversas/gestao':'/api/admin/agents'
 const [data,set]=useState<Team>(),[q,search]=useState(''),[service,filter]=useState(''),[person,select]=useState(''),[ticket,view]=useState('')
 const [agent,edit]=useState<Agent>(),[profile,configure]=useState<Profile>(),[error,warn]=useState(''),[busy,lock]=useState(false)
 const [version,refresh]=useState(0),[messages,read]=useState<Message[]>([]),[online,only]=useState(false)
 useEventosPainel(refresh, page==='monitor'||page==='directory')
 const [notice,notify]=useState('')
 const [part,turn]=useState(1)
 useEffect(()=>turn(1),[person,service,q])
 const current=data?.contacts.find(c=>c.id===ticket)
 useEffect(()=>{
  let active=true
  async function load(){
   try{
    const result=await request(path+'?'+new URLSearchParams({summary:person?'0':'1',service,agent:person,q:person?q:'',page:String(part)}))
    if(!Array.isArray(result.shifts))throw Error('O servidor está com uma versão anterior. Reinicie o serviço de atendimento para carregar as novas configurações.')
    if(active){set(result);if(ticket&&!result.contacts.some((c:Contact)=>c.id===ticket))view('')}
   }catch(e){if(active){set(undefined);warn((e as Error).message)}}
  }
  if(['dialogflow','services','scheduled','history','customers','tickets','settings','accounts','channels','integrations','meta','templates','sla','projects','properties','client360','campaigns','serviceBI'].includes(page))return
  if(agent||profile)return ()=>{active=false}
  load()
  if(page==='shifts'){const timer=setInterval(load,60000);return ()=>{active=false;clearInterval(timer)}}
  const timer=setInterval(load,8000)
  return ()=>{active=false;clearInterval(timer)}
 },[page,version,ticket,!!agent,!!profile,person,service,person?q:'',part])
 useEffect(()=>{
  read([])
  if(!current)return
  let active=true
  request('/api/contacts/'+encodeURIComponent(current.id)+'/messages').then(rows=>{if(active)read(rows)}).catch(e=>{if(active)warn(e.message)})
  return ()=>{active=false}
 },[current])
 async function save(url:string,body:object){
  lock(true);warn('');notify('')
  try{await request(url,url.startsWith(path+'/')?{...body,unit:data?.unit,revision:data?.revision}:body);edit(undefined);configure(undefined);view('');refresh(x=>x+1);notify('Alterações salvas.');return true}
  catch(e){warn((e as Error).message);return false}finally{lock(false)}
 }
 if(page==='shifts')return <div className="it-desk"><section>
 {error&&<p role="alert">{error}</p>}{notice&&<p role="status">{notice}</p>}
 {data?<WorkHours timezone={data.timezone} defaultShift={data.defaultShift} rows={data.shifts} busy={busy} save={g=>save(path+'/shifts',g)} counts={id=>{
 const profiles=data.profiles.filter(p=>p.shift===id)
 const total=data.agents.filter(a=>a.shift?a.shift===id:profiles.some(p=>p.id===a.profile)).length
 return profiles.length+(profiles.length===1?' perfil':' perfis')+' · '+total+(total===1?' agente':' agentes')
 }}/>:!error&&<p>Carregando grupos…</p>}</section></div>
 if(['history','customers','tickets'].includes(page))return <Archive page={page} company={company||data?.unit||'Empresa atual'}/>
 if(page==='dialogflow')return <FlowConfig/>
 if(page==='services'||page==='sla')return <Services company={company}/>
 if(page==='serviceBI')return <Insights admin/>
 if(page==='campaigns'||page==='scheduled')return <Campaigns key={page} admin company={company} catalog={page==='campaigns'}/>
 if(page==='projects'||page==='properties'||page==='client360')return <RealEstate page={page} open={open}/>

 if(page==='templates')return <MetaTemplates channels={()=>open('channels')}/>
 if(page==='channels'||page==='meta')return <MetaBusiness key={page} page={page} open={open}/>
 if(page==='accounts'||page==='integrations')return <CompanyChannels open={open} page={page}/>
 const Icon=page==='settings'?Settings:page==='profiles'?SlidersHorizontal:page==='directory'?Users:Headphones
 const matches=(...values:unknown[])=>values.join(' ').toLowerCase().includes(q.trim().toLowerCase())
 const contacts=data?.contacts.filter(c=>(!service||c.service===service)&&(!person||person===c.owner)&&matches(c.name,c.phone,c.code,c.protocolCode,c.ownerName))||[]
 const roster=data?[...data.agents,...(page==='directory'?data.supervisors:[])].filter(a=>(!online||a.online)&&(!service||a.services.includes(service))&&matches(a.alias,a.nome,a.email,a.id)):[]
 const options=(people:Person[])=>people.map(a=><option key={a.id} value={a.id}>{a.nome}</option>)
 const name=(people:Person[],id?:string)=>people.find(p=>p.id===id)?.nome||'—'
 const action=(body:object)=>save('/api/conversas/'+encodeURIComponent(ticket)+'/atendimento',body)
 const shiftOptions=data?.shifts.map(g=><option key={g.id} value={g.id}>{g.name}</option>)
 const back=()=>{notify('');edit(undefined);configure(undefined);view('');warn('')}
 return <div className="it-desk" data-view={page}><section>
 <DeskHeading icon={Icon} title={titles[page]} hint={{history:'',customers:'',directory:'Vínculos, perfis e disponibilidade da equipe.',monitor:'Disponibilidade e carga de atendimento por agente.',profiles:'Limites e permissões para cada função da equipe.',tickets:'Protocolos em andamento, responsáveis e prazos de resposta.',settings:'Organização, atendimento e preferências do sistema.'}[page]||''}>{(agent||profile||current)&&<button onClick={back}><ArrowLeft size={15}/> Voltar</button>}</DeskHeading>
 {error&&<p role="alert">{error}</p>}
 {notice&&!agent&&!profile&&!current&&<p role="status">{notice}</p>}
 {page==='settings'?<div className="it-settings">{([
 ['accounts','Empresas','Cadastro e seleção da empresa',Building2],['channels','Canais de atendimento','WhatsApp, Instagram e Webchat',Radio],['integrations','Integrações','CV CRM e Sienge',Plug],
 ['directory','Agentes','Serviços, supervisor e distribuição',Users],['profiles','Perfis de agentes','Limites e permissões',SlidersHorizontal],['shifts','Grupos de horário','Turnos e folgas da equipe',Clock],
 ['replies','Respostas rápidas','Mensagens pré-definidas da equipe',MessagesSquare],['services','Serviços e distribuição','Filas, horários e SLA',Sliders],
 ['roles','Permissões de acesso','Cargos e acessos administrativos',ShieldCheck],['chaves','API e chaves','Credenciais de integração',KeyRound],['tema','Tema','Aparência do sistema',Palette]
 ] as const).map(([id,label,hint,Glyph])=>{
 return <button key={id} onClick={()=>open(id)}><Glyph size={19}/><span><b>{label}</b>{hint}</span><ChevronRight size={15}/></button>
 })}</div>:
 !data?<p>{!error&&'Carregando…'}</p>:agent?<form className="it-editor mk-agent-edit" onSubmit={e=>{e.preventDefault();save(path+'/edit',agent)}}>
 <h3><UserRoundCheck size={18}/>{agent.id?agent.nome:'Adicionar agente'} · {company||'Conta atual'}</h3>
 {!supervised&&!agent.id&&<CompanySelect editing/>}
 {!agent.id&&<><label>Função<select value={agent.role||'agente'} onChange={e=>edit({...agent,role:e.target.value,profile:'',supervisor:''})}><option value="agente">Agente</option><option value="supervisor">Supervisor</option></select></label>
 <label>Nome completo<input required value={agent.nome} onChange={e=>edit({...agent,nome:e.target.value})}/></label>
 <label>E-mail de login<input type="email" required autoComplete="off" onChange={e=>edit({...agent,email:e.target.value})}/></label>
 <div><label>Senha inicial<input type="password" autoComplete="new-password" required minLength={15} onChange={e=>edit({...agent,password:e.target.value})}/></label><PasswordMeter value={agent.password||''}/></div></>}
 <label>Nome de atendimento<input maxLength={80} value={agent.alias} onChange={e=>edit({...agent,alias:e.target.value})}/></label>
 <label>Perfil<select value={agent.profile||''} onChange={e=>edit({...agent,profile:e.target.value})}><option value="">Padrão da empresa</option>{data.profiles.filter(p=>(!p.shared||agent.profile===p.id)&&((p.kind==='supervisor')===(agent.role==='supervisor'))).map(p=><option value={p.id} key={p.id}>{p.name}</option>)}</select></label>
 {!supervised&&<label>Supervisor responsável<select value={agent.supervisor||''} onChange={e=>edit({...agent,supervisor:e.target.value})}><option value="">Sem vínculo</option>{options(data.supervisors)}</select></label>}
 {!supervised&&<label>Canal WhatsApp da conta<select value={agent.account||''} onChange={e=>edit({...agent,account:e.target.value})}><option value="">Todos os canais</option>{options(data.accounts)}</select></label>}
 <label>Grupo de horário<select value={agent.shift||''} onChange={e=>edit({...agent,shift:e.target.value})}><option value="">Herdar do perfil</option>{shiftOptions}</select></label>
 <div className="it-hint"><CalendarClock size={17}/>{agent.shift?'O turno individual prevalece sobre o perfil.':'Horário herdado do perfil, serviço ou unidade.'}</div>
 <fieldset className="it-services"><legend><BriefcaseBusiness size={16}/>Serviços · prioridade 1 é a maior</legend>{data.services.map(s=><label key={s.id}><input type="checkbox" checked={agent.services.includes(s.id)} onChange={e=>edit({...agent,services:e.target.checked?[...agent.services,s.id]:agent.services.filter(x=>x!==s.id)})}/>{s.nome}{agent.services.includes(s.id)&&<input style={{width:72}} aria-label={'Prioridade '+s.nome} type="number" min="1" max="99" required value={agent.priorities?.[s.id]??5} onChange={e=>edit({...agent,priorities:{...agent.priorities,[s.id]:Number(e.target.value)}})}/>}</label>)}{!data.services.length&&'Cadastre primeiro os serviços da empresa.'}</fieldset>
 <fieldset className="it-switches"><legend><UserRoundCheck size={16}/>Disponibilidade</legend><label><input type="checkbox" checked={agent.enabled} onChange={e=>edit({...agent,enabled:e.target.checked})}/>Validado para atender</label>
 <label><input type="checkbox" checked={agent.balance} onChange={e=>edit({...agent,balance:e.target.checked})}/>Participa do balanceamento automático</label>
 </fieldset><div className="it-actions"><button type="button" disabled={busy} onClick={back}>Cancelar</button><button disabled={busy} className="primary">Salvar agente</button></div>
 </form>:profile?<form className="it-editor mk-agent-edit" onSubmit={e=>{e.preventDefault();save(path+'/profile',profile)}}>
 <h3><ShieldCheck size={18}/>{profile.id?'Editar perfil':'Novo perfil'}</h3>
 <label>Nome do perfil<input required maxLength={70} placeholder="Ex. Comercial" value={profile.name} onChange={e=>configure({...profile,name:e.target.value})}/></label>
 <label>Grupo de horário<select value={profile.shift||''} onChange={e=>configure({...profile,shift:e.target.value})}><option value="">Herdar do serviço ou da unidade</option>{shiftOptions}</select></label>
 <label>Função do perfil<select value={profile.kind||'agent'} onChange={e=>configure({...profile,kind:e.target.value as Profile['kind']})}><option value="agent">Agente</option><option value="supervisor">Supervisor</option></select></label>
 <small className="it-hint"><ShieldCheck size={16}/>Os privilégios de supervisão dependem do cargo de acesso.</small>
 {(['accounts','services'] as const).map(k=><fieldset className="it-switches" key={k}><legend>{k==='accounts'?<Building2 size={16}/>:<BriefcaseBusiness size={16}/>}{k==='accounts'?'Contas autorizadas':'Serviços permitidos'}</legend>
 <small className="mk-scope">{profile[k]?.length?'Seleção atual · '+profile[k]?.length:data[k].length?'Sem seleção, prevalecem os vínculos individuais.':k==='accounts'?'Nenhuma conta disponível.':'Nenhum serviço disponível.'}</small>
 {data[k].map(o=><label key={o.id}><input type="checkbox" checked={profile[k]?.includes(o.id)||false} onChange={e=>configure({...profile,[k]:e.target.checked?[...(profile[k]||[]),o.id]:profile[k]?.filter(x=>x!==o.id)})}/>{o.nome}</label>)}</fieldset>)}
 <fieldset className="it-capacity"><legend><ListOrdered size={16}/>Prioridade por serviço · 1 é a maior</legend>
 {data.services.map(o=><label key={o.id}>{o.nome}<input type="number" min="1" max="99" required value={profile.priorities?.[o.id]??5} onChange={e=>configure({...profile,priorities:{...profile.priorities,[o.id]:Number(e.target.value)}})}/></label>)}</fieldset>
 <fieldset className="it-capacity"><legend><Gauge size={16}/>Capacidade</legend>
 {(['capacity','receptive'] as const).map(k=><label key={k}>{k==='capacity'?'Total simultâneo':'Novos recebidos por minuto'}<input type="number" required min={0} max={999} value={profile[k]??999} onChange={e=>configure({...profile,[k]:Number(e.target.value)})}/></label>)}
 {(['inbound','outbound'] as const).map(k=><label key={k}>{k==='inbound'?'Limite para receber':'Limite para iniciar'}<input type="number" required min={0} max={999} value={profile[k]} onChange={e=>configure({...profile,[k]:Number(e.target.value)})}/></label>)}<small>Use zero para bloquear novas entradas desse tipo.</small></fieldset>
 <fieldset className="it-switches"><legend><ShieldCheck size={16}/>Permissões de atendimento</legend>
 {([['enabled','Perfil habilitado'],['balance','Participar do balanceamento'],['start','Iniciar conversas'],['pickup','Assumir conversas da fila'],['signature','Iniciar mensagens de texto com o nome do agente'],['hsm','Agendar HSM'],['transfer','Transferir atendimentos'],['finish','Finalizar atendimentos']] as const).map(([k,label])=><label key={k}><input type="checkbox" checked={profile[k]!==false} onChange={e=>configure({...profile,[k]:e.target.checked})}/>{label}</label>)}
 </fieldset><div className="it-actions"><button type="button" disabled={busy} onClick={back}>Cancelar</button><button disabled={busy} className="primary">Salvar perfil</button></div></form>:
 current?<><div className="it-tools">{current.channel&&<ChannelBadge name={current.channel}/>}<b>{current.name} · Contato {current.code}</b>{current.phone?.startsWith('social:')?'':current.phone} · {numberOf(current.protocolCode)} · {name(data.services,current.service)}
 <select aria-label="Transferir para agente" value="" disabled={busy} onChange={e=>action({acao:'transferir',userId:e.target.value})}><option value="" disabled>Transferir para agente</option>{options(data.agents.filter(a=>a.enabled!==false&&a.id!==current.owner&&a.services.includes(current.service)&&(!a.account||a.account===current.account)))}</select>
 <select aria-label="Transferir para serviço" value="" disabled={busy} onChange={e=>action({acao:'setor',setorId:e.target.value})}><option value="" disabled>Transferir para serviço</option>{options(data.services.filter(s=>s.id!==current.service&&(!data.services.find(r=>r.id===current.service)?.destinations?.length||data.services.find(r=>r.id===current.service)?.destinations?.includes(s.id))))}</select>
 <details><summary>Finalizar</summary><form onSubmit={e=>{e.preventDefault();action({acao:'finalizar',...Object.fromEntries(new FormData(e.currentTarget))})}}>
 <select name="categoria" required><option value="">Categoria</option>{data.categories.map(x=><option key={x}>{x}</option>)}</select>
 <select name="classificacao" required><option value="">Classificação</option>{data.classes.map(x=><option key={x}>{x}</option>)}</select>
 {data.services.find(s=>s.id===current.service)?.questions?.split('\n').filter(Boolean).map((question,i)=><label key={i}>{question}<input required maxLength={500} name={'answer'+i}/></label>)}
 <select name="contatoClasse"><option value="">Manter classificação do contato</option>{data.contactClasses?.map(x=><option key={x}>{x}</option>)}</select>
 <input name="observacao" maxLength={1000} required={data.services.find(s=>s.id===current.service)?.requireNote} placeholder="Observação"/><button disabled={busy} className="danger">Confirmar encerramento</button></form></details></div>
 <div className="it-thread oc-log">{messages.filter(m=>m.protocolo_id===current.protocol).map(m=><Bubble key={m.id} client={current.name} m={m}/>)}</div></>:
 <><div className="it-tools"><Search size={16}/><input type="search" aria-label="Buscar registros" placeholder={page==='tickets'||person?'Cliente ou protocolo':page==='profiles'?'Buscar perfil':'Buscar agente'} value={q} onChange={e=>search(e.target.value)}/>
 {page!=='profiles'&&<select aria-label="Serviço" value={service} onChange={e=>filter(e.target.value)}><option value="">Todos os serviços</option>{options(data.services)}</select>}
 {!supervised&&page==='profiles'&&<AgentStatus configure name="" types={data.pauseTypes} send={body=>save('/api/conversas/presenca',{...body,unit:data.unit})}/>}
 {!supervised&&page==='profiles'&&<button className="primary" onClick={()=>configure(fresh)}><Plus size={15}/>Novo perfil</button>}
 {!supervised&&page==='directory'&&<button className="primary" onClick={()=>edit({id:'',nome:'',alias:'',services:[],online:false,enabled:false,balance:false})}><Plus size={16}/>Adicionar agente</button>}
 {page==='monitor'&&!person&&<label><input type="checkbox" checked={online} onChange={e=>only(e.target.checked)}/> Somente online</label>}
 {person&&data.paging&&data.paging.total>50&&<><button disabled={part===1} onClick={()=>turn(part-1)}>Anterior</button>{part} / {Math.ceil(data.paging.total/50)}<button disabled={part*50>=data.paging.total} onClick={()=>turn(part+1)}>Próxima</button></>}
 {person&&<button onClick={()=>{select('');search('')}}><ArrowLeft size={16}/>Todos os agentes · {name(data.agents,person)}</button>}
 </div>
 {(page==='monitor'||page==='directory')&&!person?<div className="ux-agents">
 <div className="ux-team-totals">
 <div><i className="ux-mark"><UsersRound size={18}/></i><span>Equipe filtrada</span><strong>{roster.length}</strong></div>
 <div><i className="ux-mark"><UserRoundCheck size={18}/></i><span>Online</span><strong>{roster.filter(a=>a.enabled!==false&&(a.presence?a.presence.status==='online':a.online)).length}</strong></div>
 <div><i className="ux-mark"><MessagesSquare size={18}/></i><span>Em aberto</span><strong>{data.loads?roster.reduce((n,a)=>n+(data.loads?.[a.id]??0),0):'—'}</strong></div></div>
 <div className="ux-agent-grid">{roster.map(a=>{
 const profile=data.profiles.find(p=>p.id===a.profile)
 const status=a.enabled===false?'disabled':a.presence?.status||(a.online?'online':'offline')
 return <article key={a.id} data-state={status}>
  <header><Initials name={a.nome}/><div><strong>{a.nome}</strong><small><ShieldCheck size={13}/>{profile?.name||'Padrão'}</small></div>
  <span className="ux-presence">{status==='disabled'?'Desativado':statusName(a.presence??{status})}</span></header>
  <div className="ux-agent-meta"><BriefcaseBusiness size={15}/>{a.services.map(id=>name(data.services,id)).join(' · ')||'Sem serviço'}</div>
  {a.supervisor&&<small>Supervisor · {name(data.supervisors,a.supervisor)}</small>}
  {page==='directory'&&<details><summary>Dados de cadastro</summary><dl>{[['Login',a.email],['Exibição',a.alias||a.nome],['Cadastro',a.created_at&&new Date(a.created_at).toLocaleDateString('pt-BR')],['Código',a.id]].map(([label,value])=><div key={label}><dt>{label}</dt><dd>{value||'—'}</dd></div>)}</dl></details>}
  <footer>
   {page==='monitor'?<button onClick={()=>{select(a.id);search('')}}><MessagesSquare size={16}/>Atendimentos <b>{data.loads?.[a.id]??0}</b><ChevronRight size={15}/></button>:<span>{data.loads?.[a.id]??0} em aberto</span>}
   {page==='directory'&&!supervised&&<IconAction icon={LogOut} disabled={busy} label={'Desconectar '+a.nome+' de todos os dispositivos'} onClick={async ()=>{
    if(busy||!window.confirm('Encerrar todas as sessões de '+a.nome+' em todas as unidades? O usuário precisará entrar novamente. Os atendimentos serão mantidos.'))return
    if(await save(path+'/revoke-sessions',{id:a.id,confirm:true}))notify('Sessões revogadas. O próximo acesso exigirá novo login.')
   }}/>}
   {page==='directory'&&!supervised&&(a.shared?<small>Compartilhado</small>:<IconAction icon={Pencil} label={'Editar '+a.nome} onClick={()=>edit({enabled:true,balance:true,alias:a.nome,...a})}/>)}
   {(page==='monitor'||supervised)&&<AgentStatus name={a.nome} target={a.id} presence={a.presence} types={data.pauseTypes} send={body=>save('/api/conversas/presenca',{...body,unit:data.unit})}/>}
  </footer>
 </article>
 })}</div>
 {!roster.length&&<EmptyPanel icon={UsersRound} title={q||service||online?'Nenhum resultado':'Nenhum agente cadastrado'}>{q||service||online?'Ajuste os filtros.':'Os agentes vinculados aparecerão aqui.'}</EmptyPanel>}
 </div>:<div className="it-table"><table>
 {page==='profiles'?<><thead><tr><th>Perfil</th><th>Receptivos</th><th>Ativos</th><th>Turno</th><th>Assinatura</th><th>HSM</th><th>Agentes</th><th/></tr></thead><tbody>
 {data.profiles.filter(p=>matches(p.name)).map(p=><tr key={p.id}><td>{p.name}</td><td>{p.inbound}</td><td>{p.outbound}</td><td>{data.shifts.find(g=>g.id===p.shift)?.name||'Herdado'}</td><td>{p.signature?'Sim':'Não'}</td><td>{p.hsm?'Sim':'Não'}</td><td>{data.agents.filter(a=>a.profile===p.id).length}</td><td><div className="it-actions">{supervised?<span>Consulta</span>:p.shared?<span title="Também utilizado por outra equipe">Compartilhado</span>:<IconAction icon={Pencil} label={'Editar '+p.name} onClick={()=>configure(p)}/>}{!supervised&&<IconAction icon={Copy} label={'Duplicar '+p.name} onClick={()=>configure({...p,id:'',name:p.name.slice(0,60)+' (cópia)'})}/>}</div></td></tr>)}</tbody></>:
 page==='tickets'||person?<><thead><tr>{['Cliente','Protocolo','Serviço','Agente','Entrada','1ª resposta','Status',''].map(x=><th key={x}>{x}</th>)}</tr></thead><tbody>{contacts.map(c=><tr key={c.id}><td><span className="it-identity"><Initials name={c.name}/>{c.name} · {c.code}{c.channel&&<ChannelBadge compact name={c.channel}/>}</span></td><td><code>{numberOf(c.protocolCode)}</code></td><td>{name(data.services,c.service)}</td><td>{c.ownerName||'—'}</td><td>{new Date(c.started).toLocaleString('pt-BR')}</td><td>{c.sla?<strong className={c.sla.late?'sla-late':''}>{c.sla.alert?'Alerta · ':''}{c.sla.minutes}/{c.sla.target} min</strong>:c.answered?'Respondido':'—'}</td><td><span className={c.pending?'it-badge pending':c.owner?'online':'it-badge'}>{c.pending?'Pendente':c.owner?'Em atendimento':'Na fila'}</span></td><td><IconAction icon={Eye} label={'Visualizar atendimento de '+c.name} onClick={()=>view(c.id)}/></td></tr>)}</tbody></>:
 null}
 </table><EmptyPanel icon={Icon} title={q||service||online?'Nenhum resultado':page==='profiles'?'Nenhum perfil cadastrado':page==='tickets'||person?'Sem atendimentos abertos':'Nenhum agente cadastrado'}>{q||service||online?'Ajuste a busca ou os filtros para ver outros registros.':page==='profiles'?'Crie um perfil para definir limites e permissões.':page==='tickets'||person?'Novas conversas aparecerão aqui.':'Cadastre um usuário com acesso de agente.'}</EmptyPanel></div>}</>}
 </section></div>
}
