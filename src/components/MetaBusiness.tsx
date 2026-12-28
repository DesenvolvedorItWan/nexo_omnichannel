import {WebchatEditor,type Widget} from './WebchatEditor'
import {useEffect,useRef,useState,type FormEvent} from 'react'
import {Infinity as Meta,MessagesSquare,Plus,RefreshCw,Check,Copy,ChevronDown,ChevronUp,Settings2,ChartColumn,UsersRound,LockKeyhole} from 'lucide-react'
import {CloudDownload,Phone,ShieldCheck,Plug,Radio,ServerCog,ArrowRight,AlertTriangle,Clock3,Download,BadgeCheck,Wallet,KeyRound,Archive,Power,Activity} from 'lucide-react'
import chatArt from '../art/chatting_5u5z.svg'
import './meta-business.css'

type Channel='whatsapp'|'instagram'|'webchat'
type Row={widget?:Widget;flow_id?:string|null;enabled?:boolean;configured?:boolean;connected?:boolean;healthy?:boolean;missing?:string[];archived?:boolean;health?:string;lastError?:string;timestamps?:Record<string,string|null>;masked?:Record<string,string|null>;capabilities?:string[];id:string;name:string;type?:Channel;active:boolean;service:string;survey:boolean;auto?:boolean;sign?:boolean;ref?:string;wa?:string;idPhone?:string;phone?:string;ready?:boolean;api?:{keys:string[];ready:boolean;label:string}}
type PhoneInfo={id:string;phone:string;name:string;quality?:string;status?:string;verified?:string}
type Account={id?:string;name?:string;phones?:PhoneInfo[];limit?:string;currency?:string;review?:string;at?:string;subscribed?:string;health?:{can_send_message:string;entities?:{entity_type:string;id:string;can_send_message:string;errors?:{error_description:string;possible_solution:string}[]}[]};page?:{name:string;id:string};billing?:{at:string;total:number};rateCurrency?:string;rates?:Record<string,number>}
type Data={unit:string;lines:Row[];account:Account;missing:string[];webhook:string;leadUrl:string;pageKey:string;pageReady:boolean;adsKey:string;adsReady:boolean;usage:{campaign:string;line:string;total:number;delivered:number;billed:number;category:string;unknown:number}[];sources:{name?:string;external:string;kind:string;ad:string;title:string;campaign:string;created:string;origin:string}[]}
type Company={webchatShifts?:{id:string;name:string}[];flows:{id:string;name:string}[];company:{nome:string;id:string};unit:{id:string};destinations:{id:string;nome:string}[];channels:Row[]}
const base='/api/admin/company',path=base+'/business'
async function api(url:string,body?:object){
 const r=await fetch(url,{cache:'no-store',...(body?{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)}:{})})
 const data=await r.json().catch(()=>null)
 if(!r.ok||!data)throw Error(data?.error||'Não foi possível consultar a empresa.')
 return data
}
const stamp=(s?:string)=>s?new Date(s).toLocaleString('pt-BR'):'Ainda não sincronizado'
const quality=(q?:string)=>({GREEN:'Alta',YELLOW:'Média',RED:'Baixa',UNKNOWN:'Indisponível'}[q||'']||q||'Sem avaliação')
const tabs=['Conta e números','Consumo e custos','Leads e anúncios']
const kinds={whatsapp:'WhatsApp',instagram:'Instagram',webchat:'Webchat'}
function Logo({kind}:{kind:Channel}){
 return <span className={'nx-logo '+kind}>{kind==='webchat'?<MessagesSquare/>:<img alt="" src={kind==='whatsapp'?new URL('../whatsapp.svg',import.meta.url).href:new URL('../instagram.svg',import.meta.url).href}/>}</span>
}
function Snippet({value}:{value:string}){
 const [msg,set]=useState('')
 return <div className="nx-copy"><code>{value}</code><button type="button" aria-label="Copiar" onClick={()=>navigator.clipboard?.writeText(value).then(()=>set('Copiado'),()=>set('Copie o texto manualmente'))}><Copy size={14}/>{msg}</button></div>
}
const values=(e:FormEvent<HTMLFormElement>)=>{e.preventDefault();return Object.fromEntries(new FormData(e.currentTarget))}
type Act=(action:string,b?:Record<string,unknown>,url?:string)=>Promise<string|boolean>
export function MetaBusiness({page,open}:{page:string;open:(page:string)=>void}){
 const [tab,choose]=useState(0),[data,set]=useState<Data>(),[company,save]=useState<Company>()
 const [busy,lock]=useState(false),[message,notify]=useState(''),[error,warn]=useState('')
 const [rev,refresh]=useState(0),stop=useRef<()=>void>(()=>{})
 useEffect(()=>()=>stop.current(),[])
 useEffect(()=>{
  let live=true
  Promise.all([api(path),api(base)]).then(([d,c])=>{
   if(!live)return
   if(d.unit!==c.unit.id)throw Error('Empresa alterada. Atualize a página.')
   set(d);save(c)
  }).catch(e=>{if(live)warn(e.message)})
  return ()=>{live=false}
 },[rev])
 const run:Act=async(action,b={},url=path)=>{
  lock(true);warn('');notify('')
  try{
   const result=await api(url,{action,waba:data?.account.id,...b,unit:data?.unit})
   notify(result.message||'Configuração salva.');refresh(i=>i+1);return result.id||true
  }catch(e){warn((e as Error).message);return false}finally{lock(false)}
 }
 async function connect(){
  lock(true);warn('');notify('')
  const popup=window.open('about:blank','_blank','popup,width=610,height=695')
  if(!popup){warn('Permita a abertura da janela da Meta neste site.');lock(false);return}
  try{
   const {state}=await api(path,{unit:data?.unit,action:'start'})
   const bus=new BroadcastChannel('nx-meta-'+state)
   const timer=window.setTimeout(()=>{stop.current();warn('Autorização expirada.')},600000)
   stop.current=()=>{bus.close();clearTimeout(timer);lock(false);notify('');stop.current=()=>{}}
   bus.onmessage=({data:d})=>{stop.current();if(d.error)warn(d.error);else void run('connect',{state,code:d.code,waba:d.waba})}
   notify('Conclua a autorização na janela do Facebook.')
   popup.location.replace(path+'/signup?u='+encodeURIComponent(data!.unit)+'#'+state)
  }catch(e){popup.close();stop.current();lock(false);warn((e as Error).message)}
 }
 const channels=page==='channels',a=data?.account
 return <div className="nx-business"><main>
 <header><div>{channels?<Settings2/>:<Meta/>}<h2>{channels?'Canais de atendimento':'Meta Business'}</h2></div>
 <div><button disabled={busy} title="Atualizar painel" aria-label="Atualizar painel" onClick={()=>{warn('');refresh(i=>i+1)}}><RefreshCw size={16}/></button>
 <button onClick={()=>open(channels?'meta':'channels')}>{channels?<Meta size={17}/>:<Radio size={16}/>}{channels?'Meta Business':'Canais de atendimento'}</button></div></header>
 {!channels&&<nav>{[Meta,ChartColumn,UsersRound].map((I,i)=><button key={i} aria-current={tab===i?'page':undefined} onClick={()=>{choose(i);warn('');notify('')}}><I size={16}/>{tabs[i]}</button>)}</nav>}
 {error&&<p role="alert">{error}</p>}{message&&<p role="status">{message} {busy&&message.startsWith('Conclua')&&<button onClick={()=>stop.current()}>Cancelar</button>}</p>}
 {!data&&!error&&<p>Carregando dados da conta…</p>}
 {data&&company&&a&&<fieldset className="nx-body" disabled={busy}>
 {channels?<Channels d={data} co={company} run={run} clear={()=>{warn('');notify('')}} open={open}/>:tab===0?<Overview open={open} d={data} run={run} connect={connect}/>:tab===1?<Costs d={data} run={run}/>:<Leads d={data} run={run}/>}
 </fieldset>}
 </main></div>
}
function Overview({d,run,connect,open}:{open:(page:string)=>void;d:Data;run:Act;connect:()=>void}){
 const a=d.account
 const ids=Array.from(new Set([a.id,...d.lines.map(l=>l.wa)].filter(Boolean)))
 const [selected,pick]=useState(''),[operation,request]=useState<{name:string;phone?:PhoneInfo}>()
 const [pin,setPin]=useState('')
 const id=ids.includes(selected)?selected:ids[0]
 const actions:Record<string,string>={import:'Importar inativo',sms:'Enviar SMS',voice:'Receber ligação',verify:'Verificar código',register:'Registrar na Cloud API',subscribe:'Inscrever webhook'}
 const phones=a.phones||[]
 const lineFor=(p:PhoneInfo)=>d.lines.find(l=>l.idPhone===p.id&&l.wa===a.id)
 const imported=phones.filter(p=>lineFor(p))
 const connected=imported.filter(p=>lineFor(p)?.connected)
 const ready=!d.missing.length
 const review=useRef<HTMLFormElement>(null)
 useEffect(()=>{if(operation){review.current?.scrollIntoView({block:'nearest'});review.current?.focus({preventScroll:true})}},[operation])
 const state=(s?:string)=>({AVAILABLE:'Disponível',BLOCKED:'Bloqueado',LIMITED:'Limitado',APPROVED:'Aprovada',PENDING:'Em análise',REJECTED:'Rejeitada',CONNECTED:'Conectado',DISCONNECTED:'Desconectado',VERIFIED:'Verificado',NOT_VERIFIED:'Não verificado'}[s||'']||s||'Sem dados')
 return <div className="mb-overview">
 <div className="mb-hero"><div className="mb-symbol"><Meta size={38}/></div>
  <div><small>WhatsApp Business</small><h3>{a.name||(a.id?'Conta vinculada':'Vincule sua conta Meta')}</h3>
   <span>{a.id?(a.at?'Última sincronização · '+stamp(a.at):'Sincronize para consultar os números da empresa.'):ids.length?'Escolha uma conta já vinculada e sincronize os números.':ready?'Autorize o NEXO para consultar os números da empresa.':'Conclua a configuração do servidor para liberar o acesso.'}</span>
  </div>
  <div className="mb-connect">
   {ids.length>0&&<div>{(ids.length>1||!a.id)&&<select aria-label="Conta empresarial" title={id} value={id} onChange={e=>{pick(e.target.value);request(undefined)}}>{ids.map(i=><option key={i} value={i}>{i===a.id&&a.name?a.name:'WABA '+i}</option>)}</select>}
   <button className="mb-sync" title="Sincronizar conta" aria-label="Sincronizar números" onClick={async()=>{request(undefined);if(await run('sync',{waba:id}))pick('')}}><CloudDownload size={17}/>Sincronizar números</button></div>}
   <button type="button" className={ids.length?'mb-reconnect':'nx-facebook'} disabled={!ready} onClick={()=>{pick('');request(undefined);connect()}}><Meta size={19}/>{a.id?'Reconectar':'Conectar com Facebook'}</button>
  </div>
 </div>
 <ol className="mb-steps">{([
   [ShieldCheck,'Conta Meta',a.id?'Vinculada':ready?'Aguardando autorização':'Configuração pendente',!!a.id],
   [Phone,'Números',phones.length?imported.length+' de '+phones.length+' importados':'Nenhum sincronizado',!!imported.length],
   [Radio,'Atendimento',connected.length?connected.length+' com conexão ativa':imported.length?'Verificar canais':'Aguardando importação',!!connected.length]
 ] as const).map(([Icon,label,info,ok])=><li key={label} data-ok={ok}><i className="ux-mark">{ok?<BadgeCheck size={20}/>:<Icon size={19}/>}</i><div><strong>{label}</strong><small>{info}</small></div></li>)}</ol>
 {!ready&&<details className="mb-warning"><summary><ServerCog size={17}/>Configuração do servidor · {d.missing.length} pendência(s)</summary>
 <p>Peça à equipe de TI para configurar o cadastro incorporado do WhatsApp no servidor.</p>{d.missing.map(k=><code key={k}>{k}</code>)}</details>}
 {a.id&&<details><summary><Activity size={17}/>Diagnóstico da conta</summary><small>Identificador da conta WhatsApp Business (WABA) · {a.id}</small>
 <div className="nx-stats">{[['Limite em 24 h',a.limit?.replace('TIER_','')],['Análise da conta',state(a.review)],['Envio de mensagens',state(a.health?.can_send_message)]].map(([k,v])=><div key={k}><small>{k}</small><strong>{v??'Sem dados'}</strong></div>)}</div></details>}
 {a.health?.entities?.filter(x=>x.can_send_message!=='AVAILABLE'||x.errors?.length).map((x,i)=><p role="alert" key={i}><AlertTriangle size={16}/> {x.entity_type} {x.id} · {state(x.can_send_message)} {x.errors?.map(e=>[e.error_description,e.possible_solution].join(' ')).join(' ')}</p>)}
 <div className="mb-heading"><h3>Números da empresa</h3>{!!imported.length&&<button onClick={()=>open('channels')}>Configurar canais<ArrowRight size={16}/></button>}</div>
 {!phones.length?<div className="mb-empty"><img alt="" src={chatArt}/><div><strong>Nenhum número sincronizado</strong><small>{ids.length?'Use Sincronizar para consultar os números.':'Os números aparecerão aqui após a conexão.'}</small></div></div>:
 phones.map(p=>{
 const line=lineFor(p)
 return <div key={p.id} className="mb-phone"><Logo kind="whatsapp"/><div><strong>{p.phone}</strong><small>{p.name}</small></div>
 <div><small>Qualidade</small><b>{quality(p.quality)}</b></div>
 <div><small>Status na Meta</small><b>{state(p.status)}</b></div>
 <div><small>No NEXO</small>{line?<span className="nx-state" data-state={line.connected?'ok':'pending'}>{line.archived?'Arquivado':!line.active?'Inativo':line.connected?'Conectado':'Verificar canal'}</span>:<button onClick={()=>request({name:'import',phone:p})}><Download size={16}/>Importar inativo</button>}</div>
 <details><summary><KeyRound size={16}/>Verificação</summary><small>ID {p.id} · {state(p.verified)}</small>
 <div>{['sms','voice','verify','register'].map(k=><button key={k} onClick={()=>{setPin('');request({name:k,phone:p})}}>{actions[k]}</button>)}</div></details>
 </div>})}
 {a.id&&<details><summary><Plug size={17}/>Recebimento de eventos · {a.subscribed?'Inscrito em '+stamp(a.subscribed):'Configurar webhook'}</summary><Snippet value={d.webhook}/><button onClick={()=>request({name:'subscribe'})}>Inscrever aplicativo nesta WABA</button></details>}
 {operation&&<form ref={review} tabIndex={-1} className="nx-review" onSubmit={async e=>{e.preventDefault();const ok=await run(operation.name,{phone:operation.phone?.id,pin,confirm:true});setPin('');if(ok)request(undefined)}}>
 <h3>{actions[operation.name]} · {operation.phone?.phone||a.name}</h3>
 {operation.name==='import'&&<p>O canal ficará inativo. Configure o destino e teste a conexão antes de ativá-lo.</p>}
 {operation.name==='register'&&<p>O registro pode interromper o atendimento no provedor atual. Confirme que a migração desta linha foi autorizada.</p>}
 {operation.name==='subscribe'&&<p>Esta ação altera o destino de eventos desta WABA para o aplicativo configurado. Confira a URL e o provedor atual.</p>}
 {['verify','register'].includes(operation.name)&&<label>{operation.name==='verify'?'Código recebido':'PIN da verificação em duas etapas'} <input autoComplete="off" type="password" inputMode="numeric" pattern="[0-9]{6}" required maxLength={6} value={pin} onChange={e=>setPin(e.target.value)}/></label>}
 <button className="nx-primary">Confirmar</button> <button type="button" onClick={()=>{request(undefined);setPin('')}}>Cancelar</button></form>}
 </div>
}

function Costs({d,run}:{d:Data;run:Act}){
 const a=d.account
 if(!a.id)return <div className="mb-empty"><i className="ux-mark"><Wallet/></i><div><strong>Consumo indisponível</strong><small>Sincronize uma conta em Conta e números.</small></div></div>
 return <>
 <div className="nx-tools"><div><h3>Consumo da conta · últimos 30 dias</h3><small>{stamp(a.billing?.at)}</small></div>
 <strong>{a.billing?a.billing.total.toFixed(4)+' '+(a.currency||'· moeda não informada'):'Sem consulta'}</strong><button onClick={()=>run('cost')}>Consultar na Meta</button></div>
 <details><summary><Settings2 size={16}/>Tarifas para estimativas</summary>
 <form className="nx-tools" key={a.id} onSubmit={e=>{const {currency,...rates}=values(e);void run('rates',{currency,rates})}}>
 {['marketing','utility','authentication'].map((k,i)=><label key={k}>{['Marketing','Utilidade','Autenticação'][i]}<input name={k} type="number" min="0" step="0.00000001" defaultValue={a.rates?.[k]}/></label>)}
 <label>Moeda<input name="currency" defaultValue={a.rateCurrency||a.currency||'BRL'} maxLength={3} required pattern="[A-Z]{3}"/></label><button>Salvar tarifas</button></form></details>
 <h3>Histórico por campanha</h3>
 <p>Estimativa baseada nas entregas e tarifas cadastradas. A fatura pode variar.</p>
 {d.usage.length>0&&<div className="nx-table"><table><thead><tr>{['Campanha','Linha','Categoria','Programadas','Entregues','Cobradas','Sem confirmação de preço','Estimativa'].map(k=><th key={k}>{k}</th>)}</tr></thead><tbody>
 {d.usage.map((r,i)=>{const price=a.rates?.[r.category];return <tr key={i}><td>{r.campaign}</td><td>{d.lines.find(l=>l.id===r.line)?.name}</td><td>{r.category||'—'}</td><td>{r.total}</td><td>{r.delivered}</td><td>{r.billed}</td><td>{r.unknown}</td><td>{r.unknown||!r.delivered?'Pendente':!r.billed?'Gratuita':price==null?'Sem tarifa':(price*r.billed).toFixed(4)+' '+a.rateCurrency}</td></tr>})}
 </tbody></table></div>}{!d.usage.length&&<div className="mb-empty"><i className="ux-mark"><ChartColumn/></i><strong>Nenhum disparo nesta conta</strong></div>}</>
}
function Leads({d,run}:{d:Data;run:Act}){
 const p=d.account.page
 return <>
 <div className="mb-heading"><h3>Facebook Lead Ads</h3><span className="nx-state" data-state={p?'ok':'pending'}>{p?.name||'Página não vinculada'}</span></div>
 <details><summary><Plug size={16}/>Configurar recebimento de leads</summary><p>Ative o evento leadgen e configure o token no servidor em <code>{d.pageKey}</code>.</p>{!d.adsReady&&<p>Para identificar campanhas, configure <code>{d.adsKey}</code> com leitura de anúncios.</p>}<Snippet value={d.leadUrl}/></details>
 <form className="nx-tools" onSubmit={e=>{void run('page',{...values(e),confirm:true})}}><label>ID da página<input name="page" required pattern="[0-9]+" defaultValue={p?.id}/></label>
 <label><input type="checkbox" required/> Confirmo a inscrição desta página</label><button disabled={!d.pageReady} className="nx-primary">Vincular página</button>{!d.pageReady&&<small>Token da página pendente</small>}<small className="mb-note">Contatos com telefone entram em Comercial, sem autorização automática de marketing.</small></form>
 <div className="nx-tools"><div><h3>Origem dos contatos · últimos 200 eventos</h3><small>{d.adsReady?'Consulte até 30 anúncios sem campanha por vez.':'Leitura de anúncios pendente'}</small></div><button disabled={!d.adsReady} onClick={()=>run('resolve')}>Identificar campanhas</button></div>
 {d.sources.length>0&&<div className="nx-table"><table><thead><tr>{['Entrada','Origem','Contato','Campanha','ID do anúncio','Título','Formulário ou clique'].map(k=><th key={k}>{k}</th>)}</tr></thead><tbody>
 {d.sources.map(x=><tr key={x.kind+x.external}><td>{stamp(x.created)}</td><td>{x.kind}</td><td>{x.name||'Sem vínculo'}</td><td>{x.campaign||'Não informada'}</td><td>{x.ad||'—'}</td><td>{x.title}</td><td>{x.origin}</td></tr>)}
 </tbody></table></div>}{!d.sources.length&&<div className="mb-empty"><i className="ux-mark"><UsersRound/></i><strong>Nenhum contato recebido por anúncios</strong></div>}</>
}
const diagnostics:Record<string,string>={unknown:'Não testado',expired:'Token expirado',revoked:'Token inválido ou revogado',connection:'Timeout ou falha de conexão',rate_limit:'Limite da API',denied:'Permissão negada',incomplete:'Configuração incompleta',provider:'Falha do provedor',mismatch:'Conta divergente',local:'Origem HTTPS configurada',valid:'Identidade válida',webhook:'Webhook recusado',send:'Falha no envio'}
function ChannelAudit({row,unit}:{row:Row;unit:string}){
 const [events,set]=useState<{action:string;actor_id:string;occurred_at:string}[]>([])
 const [error,fail]=useState(false)
 return <details onToggle={async e=>{
   if(!e.currentTarget.open)return
   try{fail(false);set((await api(path,{unit,type:row.type,id:row.id,action:'audit'})).events)}catch{fail(true)}
 }}><summary>Últimas alterações</summary>{error?'Não foi possível consultar.':events.map((e,i)=><p key={i}>{stamp(e.occurred_at.replace(' ','T')+'Z')} · {e.actor_id} · {e.action}</p>)}</details>
}
function Channels({d,co,run,clear,open}:{open:(id:string)=>void;d:Data;co:Company;run:Act;clear:()=>void}){
 const [kind,change]=useState<Channel>('whatsapp'),[selected,pick]=useState(''),[version,reset]=useState(0)
 const [archived,showArchived]=useState(false)
 const wa=kind==='whatsapp'
 const list=co.channels.filter(c=>c.type===kind&&!!c.archived===archived)
 const row=selected==='new'?undefined:list.find(x=>x.id===selected)||list[0]
 const p=d.account.phones?.find(x=>x.id===row?.idPhone)
 const choose=(v:string)=>{clear();pick(v);reset(i=>i+1)}
 return <div className="nx-channels">
 <aside>{(Object.keys(kinds) as Channel[]).map(k=><button key={k} title={kinds[k]} aria-label={kinds[k]} aria-pressed={k===kind} onClick={()=>{change(k);showArchived(false);choose('')}}><Logo kind={k}/></button>)}</aside>
 <section className="nx-summary"><Logo kind={kind}/><h3>{kinds[kind]}</h3><small>{co.company.nome}</small>
 {list.length>1&&<label className="mb-select">Selecionar canal<select value={row?.id||''} onChange={e=>choose(e.target.value)}>{!row&&<option value="">Novo canal</option>}{list.map(l=><option value={l.id} key={l.id}>{l.name}</option>)}</select></label>}
 <div className="nx-help"><strong>{row?.name||'Novo canal'}</strong>
 {row&&<div>Status <b>{row.archived?'Arquivado':row.active?'Ativo':'Inativo'}</b></div>}
 {row&&<>
 <div>Configuração <b className="nx-state" data-state={row.configured?'ok':'pending'}>{row.configured?'Completa':'Pendente'}</b></div>
 <div>Conexão <b className="nx-state" data-state={row.connected?'ok':'pending'}>{row.connected?'Confirmada':'Não confirmada'}</b></div>
 <div>Saúde <b className="nx-state" data-state={row.healthy?'ok':'pending'}>{row.healthy?'Saudável':'Verificar'}</b></div>
 {!!row.missing?.length && <div>Pré-requisitos <b>{row.missing.join(', ')}</b></div>}
 <details><summary>Diagnóstico e atividade</summary>
 {wa&&<div>Qualidade <b>{quality(p?.quality)}</b></div>}
 <div>{wa?'WABA':'Identificador'} <b>{wa?row.wa||'—':row.id}</b></div>
 <small>Ativar permite usar o canal. A conexão exige validação.</small><div>Diagnóstico <b>{diagnostics[row.health||'unknown']}</b></div>
 {Object.entries({checked_at:'Último teste',last_webhook_at:'Última entrada',verified_at:'Verificação',last_error_at:'Último erro',token_expires_at:'Expiração'}).map(([k,label])=><div key={k}>{label} <b>{row.timestamps?.[k]?stamp(row.timestamps[k]!.replace(' ','T')+'Z'):'—'}</b></div>)}
 </details>{row.lastError&&<p>{diagnostics[row.lastError]}</p>}
 {archived?<button type="button" onClick={async()=>{if(await run('restore',{type:kind,id:row.id})){showArchived(false);pick(row.id)}}}>Restaurar inativo</button>:<>
 <div className="mb-line-actions"><button type="button" onClick={()=>run('health',{type:kind,id:row.id})}><Activity size={15}/>{wa||kind==='instagram'?'Testar credenciais':'Verificar origem'}</button>
 <button type="button" aria-label={row.active?'Desativar canal':'Ativar canal'} title={row.active?'Desativar canal':'Ativar canal'} onClick={()=>run(row.active?'disable':'activate',{type:kind,id:row.id})}><Power size={16}/></button> <button type="button" aria-label="Arquivar canal" title="Arquivar canal" onClick={async()=>{if(confirm('Arquivar '+row.name+'? O canal será desativado e arquivado. O histórico será preservado.')&&await run('archive',{type:kind,id:row.id,confirm:true}))pick('')}}><Archive size={16}/></button></div>
 {kind!=='webchat'&&<details><summary>Reconectar</summary>
 <small>Atualize o token em Credenciais da API, salve e teste.</small>
 {wa&&<><button type="button" onClick={()=>open('meta')}>Autorizar no Meta Business</button>
 {p&&row.wa===d.account.id&&<button type="button" onClick={()=>run('reconnect',{type:kind,id:row.id})}>Aplicar autorização à linha</button>}</>}
 {!wa&&<button type="button" onClick={()=>{const token=document.querySelector<HTMLInputElement>('.nx-lineform input[name=token]');if(token){token.closest('details')!.open=true;token.focus()}}}>Atualizar token do Instagram</button>}</details>}
</>}
 <ChannelAudit key={row.id+row.timestamps?.updated_at} row={row} unit={d.unit}/></>}
 </div>
 {!row&&list.length>0&&<button className="nx-line" onClick={()=>choose(list[0].id)}>Voltar para {list[0].name}</button>}
 <button className="nx-line" onClick={()=>{showArchived(!archived);choose('')}}><Archive size={16}/>{archived?'Voltar aos canais':'Ver arquivados'}</button>
 <button hidden={archived} className="nx-line" onClick={()=>choose('new')}><Plus size={15}/>Adicionar {wa?'número':'canal'}</button>
 <button className="nx-line" onClick={()=>open('shifts')}><Clock3 size={16}/>Horário de atendimento</button>
 {!['Comercial','CX','Relacionamento'].every(name=>co.destinations.some(s=>s.nome.toLowerCase()===name.toLowerCase()))&&<button className="nx-line" onClick={()=>run('services',{},base+'/services')}>Criar serviços ausentes</button>}</section>
 {archived?<div className="mb-empty"><Archive/><strong>{row?'Restaure o canal para editar.':'Nenhum canal arquivado'}</strong></div>:<ChannelForm key={[kind,row?.id,row?.active,version].join('-')} {...{kind,row,co,d,run}} saved={(newId)=>{pick(newId||'');reset(v=>v+1)}}/>}
 </div>
}
function ChannelForm({kind,row,co,d,run,saved}:{kind:Channel;row?:Row;co:Company;d:Data;run:Act;saved:(newId?:string)=>void}){
 const wa=kind==='whatsapp',ig=kind==='instagram'
 const [flowId,setFlow]=useState(row?.flow_id||'')
 const [destination,setDestination]=useState(row?.flow_id?'flow':row?.service?'service':row?'service':'flow'),[expanded,expand]=useState(true)
 const direct=destination==='service'
 const [active,activate]=useState(row?.active!==false),[survey,ask]=useState(row?.survey??true),[sign,signature]=useState(!!row?.sign)
 const toggle=(name:string,value:boolean,set:(v:boolean)=>void)=><div className="nx-field"><span>{name}</span><button type="button" aria-label={name} role="switch" aria-checked={value} onClick={()=>set(!value)}>{value?'Sim':'Não'}</button></div>
 const id=row?.id
 if(kind==='webchat') return <WebchatEditor row={row} unit={d.unit} services={co.destinations} flows={co.flows} shifts={co.webchatShifts||[]} onSave={async payload=>{
   const ok=await run('line',{...payload,type:kind,id},base+'/connectors')
   if(ok)saved(typeof ok==='string'?ok:id)
 }}/>
 const hook=wa?d.webhook:location.origin+'/nexo/instagram/'+id+'?u='+encodeURIComponent(d.unit)
 return <form className="nx-lineform" onSubmit={async e=>{
  const vals=values(e)
  if(vals.expiresAt)vals.expiresAt=new Date(String(vals.expiresAt)).toISOString().replace('.000Z','Z')
  const ok=await run('line',{...vals,active,destination,auto:destination==='flow',sign,survey,flow_id:destination==='flow'?flowId:'',service:direct?vals.service:'',type:kind,line:id,id},wa?path:base+'/connectors')
  if(ok)saved(typeof ok==='string'?ok:id)
 }}>
 <button type="button" className="nx-bar" onClick={()=>expand(!expanded)} aria-expanded={expanded}>{row?.name||'Novo canal · '+kinds[kind]}{expanded?<ChevronUp size={16}/>:<ChevronDown size={16}/>}</button>
 <div hidden={!expanded}>
 <div className="mb-routing">
 <label>Nome de referência *<input name="name" required minLength={2} maxLength={60} defaultValue={row?.name} placeholder={co.company.nome}/></label>
 {toggle('Ativo',active,activate)}
 <label>Tipo de destino<select value={destination} onChange={e=>setDestination(e.target.value)}><option value="flow">Flow</option><option value="service">Serviço</option></select></label>
 <label>Destino{direct?<select name="service" required defaultValue={row?.service||''}><option value="">Selecione o serviço</option>{co.destinations.map(x=><option key={x.id} value={x.id}>{x.nome}</option>)}</select>:<select required value={flowId} onChange={e=>setFlow(e.target.value)}>
  <option value="">Selecione o fluxo publicado</option>
  {flowId&&!co.flows.some(f=>f.id===flowId)&&<option disabled value={flowId}>Fluxo indisponível · escolha outro destino</option>}
  {co.flows.map(f=><option key={f.id} value={f.id}>{f.name}</option>)}
 </select>}</label>
 </div>
 <div className="mb-switches">{toggle('Pesquisa do serviço',survey,ask)}{wa&&toggle('Assinar mensagens',sign,signature)}</div>
 <div className="mb-caption"><Radio size={17}/>{wa?'WhatsApp Cloud API':'Instagram · Meta'}</div>
 <div className="mb-routing">
 {wa?<>{row?.phone&&<label>Telefone<input readOnly value={row.phone}/></label>}
 <label>ID da WABA *<input name="waba" required readOnly={!!row?.wa} defaultValue={row?.wa||d.account.id} pattern="[0-9]+"/></label>
 <label>ID do telefone *<input required name="phone" readOnly={!!row?.idPhone} defaultValue={row?.idPhone} pattern="[0-9]+"/></label>
 </>:<label>{ig?'ID da conta profissional *':'Origem do site *'}<input required name="ref" type={ig?'text':'url'} pattern={ig?'[0-9]{4,40}':'https://.+'} defaultValue={row?.ref} placeholder={ig?'ID numérico':'https://www.empresa.com.br'}/></label>}
 </div>
 {(wa||ig)&&<details open={!id}><summary><LockKeyhole size={14}/> Credenciais da API</summary>
 <label>Expiração do token (hora local, opcional)<input type="datetime-local" name="expiresAt"/></label>
 {['token','secret','verify'].map((k,i)=><label key={k}>{['Token de acesso','Segredo do aplicativo','Token de verificação'][i]}<input name={k} type="password" autoComplete="new-password" required={wa&&!id&&!i} maxLength={i?300:4096} placeholder={row?.masked?.[k]?'•••••••• · deixe vazio para manter':'Não configurado'}/></label>)}
 {ig&&<small>O NEXO usa as credenciais do servidor nos campos sem valor salvo no painel.</small>}</details>}
 {(wa||id)&&<details><summary>URL do webhook</summary><Snippet value={hook}/>{ig&&<small>Chaves opcionais em NEXO_CONNECTOR_SECRETS e URL para mídias<br/>{row?.api?.keys.join(', ')} e NEXO_PUBLIC_URL</small>}</details>}
 <footer><button type="button" onClick={()=>saved(id)}>Cancelar</button><button className="nx-primary"><Check size={15}/>Salvar canal</button></footer>
 </div></form>
}
