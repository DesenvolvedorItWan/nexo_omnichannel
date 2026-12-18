import {useEffect,useRef,useState,type FormEvent} from 'react'
import {Infinity as Meta,Instagram,MessagesSquare,Plus,RefreshCw,Check,Copy,ChevronDown,ChevronUp,Settings2,Send,ChartColumn,UsersRound,Phone,LockKeyhole} from 'lucide-react'
import {useRede,abrirUnidade} from '../lib/rede'
import {MetaTemplates} from './MetaTemplates'
import './meta-business.css'

type Channel='whatsapp'|'instagram'|'webchat'
type Row={masked?:Record<string,string|null>;capabilities?:string[];id:string;name:string;type?:Channel;active:boolean;service:string;survey:boolean;auto?:boolean;sign?:boolean;ref?:string;wa?:string;idPhone?:string;phone?:string;ready?:boolean;api?:{keys:string[];ready:boolean;label:string}}
type PhoneInfo={id:string;phone:string;name:string;quality?:string;status?:string;verified?:string}
type Account={id?:string;name?:string;phones?:PhoneInfo[];limit?:string;currency?:string;review?:string;at?:string;subscribed?:string;health?:{can_send_message:string;entities?:{entity_type:string;id:string;can_send_message:string;errors?:{error_description:string;possible_solution:string}[]}[]};page?:{name:string;id:string};billing?:{at:string;total:number};rateCurrency?:string;rates?:Record<string,number>}
type Data={unit:string;lines:Row[];account:Account;missing:string[];webhook:string;leadUrl:string;pageKey:string;pageReady:boolean;adsKey:string;adsReady:boolean;usage:{campaign:string;line:string;total:number;delivered:number;billed:number;category:string;unknown:number}[];sources:{name?:string;external:string;kind:string;ad:string;title:string;campaign:string;created:string;origin:string}[]}
type Company={company:{nome:string;id:string};unit:{id:string};destinations:{id:string;nome:string}[];channels:Row[]}
const base='/api/admin/company',path=base+'/business'
async function api(url:string,body?:object){
 const r=await fetch(url,{cache:'no-store',...(body?{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)}:{})})
 const data=await r.json().catch(()=>null)
 if(!r.ok||!data)throw Error(data?.error||'Não foi possível consultar a empresa.')
 return data
}
const stamp=(s?:string)=>s?new Date(s).toLocaleString('pt-BR'):'Ainda não sincronizado'
const quality=(q?:string)=>({GREEN:'Alta',YELLOW:'Média',RED:'Baixa',UNKNOWN:'Indisponível'}[q||'']||q||'Sem avaliação')
const tabs=['Conta e números','Consumo e custos','Leads e anúncios','Templates HSM']
const kinds={whatsapp:'WhatsApp',instagram:'Instagram',webchat:'Webchat'}
function Logo({kind}:{kind:Channel}){
 return <span className={'nx-logo '+kind}>{kind==='whatsapp'?<Phone fill="currentColor"/>:kind==='instagram'?<Instagram/>:<MessagesSquare/>}</span>
}
function Snippet({value}:{value:string}){
 const [msg,set]=useState('')
 return <div className="nx-copy"><code>{value}</code><button type="button" aria-label="Copiar" onClick={()=>navigator.clipboard?.writeText(value).then(()=>set('Copiado'),()=>set('Copie o texto manualmente'))}><Copy size={14}/>{msg}</button></div>
}
const values=(e:FormEvent<HTMLFormElement>)=>{e.preventDefault();return Object.fromEntries(new FormData(e.currentTarget))}
type Act=(action:string,b?:Record<string,unknown>,url?:string)=>Promise<string|boolean>
export function MetaBusiness({page,open}:{page:string;open:(page:string)=>void}){
 const network=useRede()
 const [tab,choose]=useState(page==='templates'?3:0),[data,set]=useState<Data>(),[company,save]=useState<Company>()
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
 <div>{network.empresas.length>1?<select aria-label="Empresa" disabled={busy} value={company?.company.id||''} onChange={e=>{
  const u=network.empresas.find(x=>x.id===e.target.value)?.unidades.filter(x=>x.status==='ativa')
  const target=u?.find(x=>x.principal)||u?.[0]
  if(target)void abrirUnidade(target.id,'dashboard').catch(()=>warn('Não foi possível trocar a empresa.'))
 }}>{network.empresas.map(e=><option key={e.id} value={e.id} disabled={!e.unidades.some(u=>u.status==='ativa')}>{e.nome}</option>)}</select>:<span>{company?.company.nome}</span>}<button disabled={busy} aria-label="Atualizar painel" onClick={()=>{warn('');refresh(i=>i+1)}}><RefreshCw size={16}/></button>
 <button onClick={()=>open(channels?'meta':'channels')}>{channels?'Meta Business':'Canais de atendimento'}</button></div></header>
 {!channels&&<nav>{[Meta,ChartColumn,UsersRound,Send].map((I,i)=><button key={i} aria-current={tab===i?'page':undefined} onClick={()=>{choose(i);warn('');notify('')}}><I size={16}/>{tabs[i]}</button>)}</nav>}
 {error&&<p role="alert">{error}</p>}{message&&<p role="status">{message} {busy&&message.startsWith('Conclua')&&<button onClick={()=>stop.current()}>Cancelar</button>}</p>}
 {!data&&!error&&<p>Carregando dados da conta…</p>}
 {data&&company&&a&&<fieldset className="nx-body" disabled={busy}>
 {channels?<Channels d={data} co={company} run={run} clear={()=>{warn('');notify('')}} open={open}/>:tab===3?<MetaTemplates channels={()=>open('channels')}/>:tab===0?<Overview d={data} run={run} connect={connect}/>:tab===1?<Costs d={data} run={run}/>:<Leads d={data} run={run}/>}
 </fieldset>}
 </main></div>
}
function Overview({d,run,connect}:{d:Data;run:Act;connect:()=>void}){
 const a=d.account
 const ids=Array.from(new Set([a.id,...d.lines.map(l=>l.wa)].filter(Boolean)))
 const [selected,pick]=useState(''),[operation,request]=useState<{name:string;phone?:PhoneInfo}>()
 const [pin,setPin]=useState('')
 const id=ids.includes(selected)?selected:ids[0]
 const actions:Record<string,string>={import:'Importar inativo',sms:'Enviar SMS',voice:'Receber ligação',verify:'Verificar código',register:'Registrar na Cloud API',subscribe:'Inscrever webhook'}
 return <>
 <div className="nx-tools"><div><h3>{a.name||'WhatsApp Business'}</h3><small>{a.id?'WABA '+a.id+' · '+stamp(a.at):'Autorize o acesso para consultar os números da empresa.'}</small></div>
 {ids.length>0&&<><select aria-label="Conta empresarial" value={id} onChange={e=>{pick(e.target.value);request(undefined)}}>{ids.map(i=><option key={i} value={i}>WABA {i}</option>)}</select><button onClick={async()=>{request(undefined);if(await run('sync',{waba:id}))pick('')}}>Sincronizar</button></>}
 <button className="nx-facebook" disabled={!!d.missing.length} onClick={()=>{pick('');request(undefined);connect()}}>Conectar com Facebook</button></div>
 {d.missing.length>0&&<details open={!a.id}><summary>Configurar o Embedded Signup</summary>Defina no servidor <code>{d.missing.join(', ')}</code>. Use a configuração do Login do Facebook para Empresas com cadastro incorporado do WhatsApp.</details>}
 <div className="nx-stats">{[['Números na conta',a.phones?.length],['Limite em 24 h',a.limit?.replace('TIER_','')],['Análise da conta',a.review],['Envio de mensagens',a.health?.can_send_message]].map(([k,v])=><div key={k}><small>{k}</small><strong>{v??'Sem dados'}</strong></div>)}</div>
 {a.health?.entities?.filter(x=>x.can_send_message!=='AVAILABLE'||x.errors?.length).map((x,i)=><p role="alert" key={i}>{x.entity_type} {x.id} · {x.can_send_message} {x.errors?.map(e=>[e.error_description,e.possible_solution].join(' ')).join(' ')}</p>)}
 <h3>Números da empresa</h3>
 {!a.phones?.length?<p>Conecte a conta para cadastrar números pelo Facebook ou sincronize uma WABA já vinculada.</p>:<div className="nx-table"><table><thead><tr>{['Telefone','Nome verificado','Qualidade','Status','Verificação','Ações'].map(v=><th key={v}>{v}</th>)}</tr></thead><tbody>
 {a.phones.map(p=><tr key={p.id}><td>{p.phone}<small>{p.id}</small></td><td>{p.name}</td><td>{quality(p.quality)}</td><td>{p.status||'—'}</td><td>{p.verified||'—'}</td><td>
 {d.lines.some(l=>l.idPhone===p.id)?<small>Importado</small>:<button onClick={()=>request({name:'import',phone:p})}>Importar</button>}
 <select value="" aria-label={'Validar '+p.phone} onChange={e=>{setPin('');request({name:e.target.value,phone:p})}}><option value="" disabled>Validar ou registrar</option>{['sms','voice','verify','register'].map(k=><option key={k} value={k}>{actions[k]}</option>)}</select></td></tr>)}</tbody></table></div>}
 {a.id&&<details><summary>Webhook do WhatsApp · {a.subscribed?'Inscrito em '+stamp(a.subscribed):'Configurar'}</summary><Snippet value={d.webhook}/><button onClick={()=>request({name:'subscribe'})}>Inscrever aplicativo nesta WABA</button></details>}
 {operation&&<form className="nx-review" onSubmit={async e=>{e.preventDefault();const ok=await run(operation.name,{phone:operation.phone?.id,pin,confirm:true});setPin('');if(ok)request(undefined)}}>
 <h3>{actions[operation.name]} · {operation.phone?.phone||a.name}</h3>
 {operation.name==='register'&&<p>O registro pode interromper o atendimento no provedor atual. Confirme que a migração desta linha foi autorizada.</p>}
 {operation.name==='subscribe'&&<p>Esta ação altera o destino de eventos desta WABA para o aplicativo configurado. Confira a URL e o provedor atual.</p>}
 {['verify','register'].includes(operation.name)&&<label>{operation.name==='verify'?'Código recebido':'PIN da verificação em duas etapas'} <input autoComplete="off" type="password" inputMode="numeric" pattern="[0-9]{6}" required maxLength={6} value={pin} onChange={e=>setPin(e.target.value)}/></label>}
 <button className="nx-primary">Confirmar</button> <button type="button" onClick={()=>{request(undefined);setPin('')}}>Cancelar</button></form>}
 </>
}

function Costs({d,run}:{d:Data;run:Act}){
 const a=d.account
 if(!a.id)return <p>Sincronize uma conta em Conta e números para consultar os custos.</p>
 return <>
 <div className="nx-tools"><div><h3>Consumo da WABA · últimos 30 dias</h3><small>{stamp(a.billing?.at)}</small></div>
 <strong>{a.billing?a.billing.total.toFixed(4)+' '+(a.currency||'· moeda não informada'):'Sem consulta'}</strong><button onClick={()=>run('cost')}>Consultar na Meta</button></div>
 <form className="nx-tools" key={a.id} onSubmit={e=>{const {currency,...rates}=values(e);void run('rates',{currency,rates})}}>
 {['marketing','utility','authentication'].map((k,i)=><label key={k}>{['Marketing','Utilidade','Autenticação'][i]}<input name={k} type="number" min="0" step="0.00000001" defaultValue={a.rates?.[k]}/></label>)}
 <label>Moeda<input name="currency" defaultValue={a.rateCurrency||a.currency||'BRL'} maxLength={3} required pattern="[A-Z]{3}"/></label><button>Salvar tarifas</button></form>
 <h3>Campanhas do NEXO · histórico por linha e categoria</h3>
 <p>Estimativa pelas tarifas atuais e pelos retornos de entrega. Preços por país, faixas de volume e impostos podem alterar a fatura.</p>
 <div className="nx-table"><table><thead><tr>{['Campanha','Linha','Categoria','Programadas','Entregues','Cobradas','Sem confirmação de preço','Estimativa'].map(k=><th key={k}>{k}</th>)}</tr></thead><tbody>
 {d.usage.map((r,i)=>{const price=a.rates?.[r.category];return <tr key={i}><td>{r.campaign}</td><td>{d.lines.find(l=>l.id===r.line)?.name}</td><td>{r.category||'—'}</td><td>{r.total}</td><td>{r.delivered}</td><td>{r.billed}</td><td>{r.unknown}</td><td>{r.unknown||!r.delivered?'Pendente':!r.billed?'Gratuita':price==null?'Sem tarifa':(price*r.billed).toFixed(4)+' '+a.rateCurrency}</td></tr>})}
 </tbody></table></div>{!d.usage.length&&<p>Aguardando disparos desta conta.</p>}</>
}
function Leads({d,run}:{d:Data;run:Act}){
 const p=d.account.page
 return <>
 <h3>Facebook Lead Ads {p?'· '+p.name:''}</h3>
 <p>Configure o evento leadgen da página e defina o token em <code>{d.pageKey}</code>. Os novos contatos com telefone entram em Comercial, sem autorização automática de marketing.</p>
 <Snippet value={d.leadUrl}/>
 <form className="nx-tools" onSubmit={e=>{void run('page',{...values(e),confirm:true})}}><label>ID da página<input name="page" required pattern="[0-9]+" defaultValue={p?.id}/></label>
 <label><input type="checkbox" required/> Confirmo a inscrição desta página</label><button disabled={!d.pageReady} className="nx-primary">Vincular página</button>{!d.pageReady&&<small>Token da página pendente</small>}</form>
 <div className="nx-tools"><div><h3>Origem dos contatos · últimos 200 eventos</h3><small>{d.adsReady?'Consulte até 30 anúncios sem campanha por vez.':'Para identificar campanhas pelo anúncio, configure '+d.adsKey+' com leitura de anúncios.'}</small></div><button disabled={!d.adsReady} onClick={()=>run('resolve')}>Identificar campanhas</button></div>
 <div className="nx-table"><table><thead><tr>{['Entrada','Origem','Contato','Campanha','ID do anúncio','Título','Formulário ou clique'].map(k=><th key={k}>{k}</th>)}</tr></thead><tbody>
 {d.sources.map(x=><tr key={x.kind+x.external}><td>{stamp(x.created)}</td><td>{x.kind}</td><td>{x.name||'Sem vínculo'}</td><td>{x.campaign||'Não informada'}</td><td>{x.ad||'—'}</td><td>{x.title}</td><td>{x.origin}</td></tr>)}
 </tbody></table></div>{!d.sources.length&&<p>Aguardando formulários do Facebook ou conversas iniciadas por anúncios.</p>}</>
}
function Channels({d,co,run,clear,open}:{open:(id:string)=>void;d:Data;co:Company;run:Act;clear:()=>void}){
 const [kind,change]=useState<Channel>('whatsapp'),[selected,pick]=useState(''),[version,reset]=useState(0)
 const wa=kind==='whatsapp'
 const list=co.channels.filter(c=>c.type===kind)
 const row=selected==='new'?undefined:list.find(x=>x.id===selected)||list[0]
 const p=d.account.phones?.find(x=>x.id===row?.idPhone)
 const choose=(v:string)=>{clear();pick(v);reset(i=>i+1)}
 return <div className="nx-channels">
 <aside>{(Object.keys(kinds) as Channel[]).map(k=><button key={k} title={kinds[k]} aria-label={kinds[k]} aria-pressed={k===kind} onClick={()=>{change(k);choose('')}}><Logo kind={k}/></button>)}</aside>
 <section className="nx-summary"><Logo kind={kind}/><h3>{kinds[kind]}</h3><small>{co.company.nome}</small>
 <div className="nx-help"><strong>Dados do canal</strong>
 {wa&&<div>Qualidade <b>{quality(p?.quality)}</b></div>}
 <div>Status <b>{!row?'Novo canal':row.active===false?'Inativo':wa?p?.status||(row.ready?'Configurado':'Incompleto'):row.api?.label}</b></div>
 <div>{wa?'WABA':'Identificador'} <b>{wa?row?.wa||'—':row?.id||'—'}</b></div></div>
 {list.map(l=><button className="nx-line" key={l.id} aria-pressed={l.id===row?.id} onClick={()=>choose(l.id)}><span>{l.name}</span><small>{l.active===false?'Inativo':'Ativo'}</small></button>)}
 <button className="nx-line" onClick={()=>choose('new')}><Plus size={15}/>Adicionar {wa?'número':'canal'}</button>
 <button className="nx-line" onClick={()=>open('hours')}>Horário de atendimento</button>
 {!['Comercial','CX','Relacionamento'].every(name=>co.destinations.some(s=>s.nome.toLowerCase()===name.toLowerCase()))&&<button className="nx-line" onClick={()=>run('services',{},base+'/services')}>Criar serviços ausentes</button>}</section>
 <ChannelForm key={[kind,row?.id,version].join('-')} {...{kind,row,co,d,run}} saved={(newId)=>{pick(newId||'');reset(v=>v+1)}}/>
 </div>
}
function ChannelForm({kind,row,co,d,run,saved}:{kind:Channel;row?:Row;co:Company;d:Data;run:Act;saved:(newId?:string)=>void}){
 const wa=kind==='whatsapp',ig=kind==='instagram'
 const [direct,setDirect]=useState(!!row?.service),[expanded,expand]=useState(true)
 const [active,activate]=useState(row?.active!==false),[survey,ask]=useState(row?.survey??true),[auto,bot]=useState(row?.auto??true),[sign,signature]=useState(!!row?.sign)
 const toggle=(name:string,value:boolean,set:(v:boolean)=>void)=><div className="nx-field"><span>{name}</span><button type="button" aria-label={name} role="switch" aria-checked={value} onClick={()=>set(!value)}>{value?'Sim':'Não'}</button></div>
 const id=row?.id
 const hook=wa?d.webhook:ig?location.origin+'/nexo/instagram/'+id+'?u='+encodeURIComponent(d.unit):'<script src="'+location.origin+'/nexo/chat.js" data-channel="'+id+'" data-unit="'+d.unit+'"></script>'
 return <form className="nx-lineform" onSubmit={async e=>{
  const vals=values(e)
  const ok=await run('line',{...vals,active,auto,sign,survey,service:direct?vals.service:'',type:kind,line:id,id},wa?path:base+'/connectors')
  if(ok)saved(typeof ok==='string'?ok:id)
 }}>
 <button type="button" className="nx-bar" onClick={()=>expand(!expanded)} aria-expanded={expanded}>{row?.name||'Novo canal · '+kinds[kind]}{expanded?<ChevronUp size={16}/>:<ChevronDown size={16}/>}</button>
 <div hidden={!expanded}>
 {toggle('Ativo',active,activate)}
 <label>Tipo de destino<select value={direct?'service':'flow'} onChange={e=>setDirect(e.target.value==='service')}><option value="flow">Flow</option><option value="service">Serviço</option></select></label>
 <label>Destino{direct?<select name="service" required defaultValue={row?.service||''}><option value="">Selecione o serviço</option>{co.destinations.map(x=><option key={x.id} value={x.id}>{x.nome}</option>)}</select>:<input readOnly value={'Fluxo de atendimento · '+co.company.nome}/>}</label>
 {toggle('Permitir pesquisa do serviço',survey,ask)}
 <label>Nome de referência *<input name="name" required minLength={2} maxLength={60} defaultValue={row?.name} placeholder={co.company.nome}/></label>
 <label>Tipo de API<input readOnly value={wa?'WhatsApp Cloud API':ig?'Instagram · Meta':'Webchat · NEXO'}/></label>
 <label>Conta<input readOnly value={co.company.nome}/></label>
 {wa?<>{row?.phone&&<label>Telefone<input readOnly value={row.phone}/></label>}
 <label>ID da WABA *<input name="waba" required readOnly={!!row?.wa} defaultValue={row?.wa||d.account.id} pattern="[0-9]+"/></label>
 <label>ID do telefone *<input required name="phone" readOnly={!!row?.idPhone} defaultValue={row?.idPhone} pattern="[0-9]+"/></label>
 {!direct&&toggle('Respostas automáticas do Flow',auto,bot)}
 {toggle('Assinar mensagens',sign,signature)}
 </>:<label>{ig?'ID da conta profissional *':'Origem do site *'}<input required name="ref" type={ig?'text':'url'} pattern={ig?'[0-9]{4,40}':'https://.+'} defaultValue={row?.ref} placeholder={ig?'ID numérico':'https://www.empresa.com.br'}/></label>}
 {(wa||ig)&&<details open={!id}><summary><LockKeyhole size={14}/> Credenciais da API</summary>
 {['token','secret','verify'].map((k,i)=><label key={k}>{['Token de acesso','Segredo do aplicativo','Token de verificação'][i]}<input name={k} type="password" autoComplete="new-password" required={wa&&!id&&!i} maxLength={i?300:4096} placeholder={row?.masked?.[k]?'•••••••• · deixe vazio para manter':'Não configurado'}/></label>)}
 {ig&&<small>O NEXO usa as credenciais do servidor nos campos sem valor salvo no painel.</small>}</details>}
 {(wa||id)&&<details><summary>{wa||ig?'URL do webhook':'Instalação no site'}</summary><Snippet value={hook}/>{ig&&<small>Chaves opcionais em NEXO_CONNECTOR_SECRETS e URL para mídias<br/>{row?.api?.keys.join(', ')} e NEXO_PUBLIC_URL</small>}</details>}
 <footer><button type="button" onClick={()=>saved(id)}>Cancelar</button><button className="nx-primary"><Check size={15}/>Salvar canal</button></footer>
 </div></form>
}
