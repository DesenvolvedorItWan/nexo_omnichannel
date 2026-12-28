import { usePageTitle } from '../lib/usePageTitle'
import {AccountPassword} from './AccountPassword'
import {createPortal} from 'react-dom'
import {Zap,X,AlarmClock,MailOpen,PanelTop,CheckCircle2} from 'lucide-react'
import {lazy} from 'react'
import {AgentStatus,statusName,type Presence} from './AgentStatus'
import {prepararEmail} from '../lib/rascunhoAtendimento'
import {AdminMenu} from './AdminHome'
const AgentDesk=lazy(()=>import('./AgentDesk').then(m=>({default:m.AgentDesk})))
import {Bubble,ChannelBadge,channels,inPeriod} from './ConversationUI'
import {SlidersHorizontal,ChevronRight,NotebookPen,PanelRight,Inbox as AllChats,Undo2,Menu} from 'lucide-react'
import {numberOf} from './Archive'
import {InboxViews} from './InboxViews'
import {Initials,EmptyPanel} from './WorkspaceParts'
import {ChartColumn,Megaphone,Inbox,ArrowLeft} from 'lucide-react'
import {useEventosPainel} from './useEventosPainel'
import {useEffect,useState,useRef} from 'react';
import {NexoLogo} from './MarcaCorporativa';
import {Search, LogOut, MessageCircle, Clock, Send, Paperclip, Users, History, ArrowRightLeft, Bot, Power, Tag, Hourglass, Calendar} from 'lucide-react';
import './painel-operacional.css';
const Insights=lazy(()=>import('./Insights').then(m=>({default:m.Insights})))
const Campaigns=lazy(()=>import('./Campaigns').then(m=>({default:m.Campaigns})))
import {ConversationFile} from './RealEstate'

type Contato={code:string;protocolCode:string;username?:string;channel_id?:string;channel_type?:string;campaign?:string;campaign_id?:string;lastSender?:string;wa_numero_id?:string;canal?:string;transferido?:boolean;naoLidas?:number;digitando?:boolean;provedor?:string;janela?:string;linha?:string;sla?:{minutes:number;target:number;late:boolean;alert:boolean};respondeu:number;id:string;name:string;phone:string;setor_id:string;atendente_id:string;atendente_nome:string;atendente_em:string;aberto_em:string;last_message_at:string;finalizada_em:string;protocolo:string;pendente:number;categoria:string;classificacao:string;ultimo:string};
function ReplyPicker({items,insert}:{items:string[],insert:(body:string)=>void}){
 const dialog=useRef<HTMLDialogElement>(null)
 const [q,search]=useState('')
 const choices=items.filter(t=>t.toLowerCase().includes(q.trim().toLowerCase()))
 function use(text:string){dialog.current?.close();insert(text)}
 return <><button type="button" title="Respostas rápidas" aria-label="Respostas rápidas" onClick={()=>{search('');dialog.current?.showModal()}}><Zap/></button>
 {createPortal(<dialog className="ux-picker" ref={dialog} aria-label="Escolher resposta rápida">
  <header><Zap size={19}/>Respostas rápidas<button type="button" aria-label="Fechar" onClick={()=>dialog.current?.close()}><X size={18}/></button></header>
  <label><Search size={16}/><input type="search" autoFocus aria-label="Pesquisar respostas" placeholder="Buscar por palavra" value={q} onChange={e=>search(e.target.value)} onKeyDown={e=>{if(e.key==='Enter'&&choices.length){e.preventDefault();use(choices[0])}}}/></label>
  <div>{choices.map((v,i)=><button key={i} type="button" onClick={()=>use(v)}>{v}<ChevronRight size={16}/></button>)}
   {!choices.length&&<p>Nenhuma resposta encontrada.</p>}</div>
  <small>Selecione para inserir no rascunho.</small>
 </dialog>,document.body)}</>
}
type Dados={queryKey?:string,paging?:{page:number,size:number,total:number,counts:{waiting:number,pending:number}},presence?:Presence,pauseTypes?:string[],quickReplies?:{text:string;service:string;channel:string}[];contactClasses?:string[];carteira?:Contato[];rules?:{pickup?:boolean;onDuty?:boolean;hsm?:boolean;finish?:boolean;transfer?:boolean;outbound?:number};replies?:string[];classes?:string[];categories?:string[];eu:string;perfil:string;disponivel:boolean;limite:number;contatos:Contato[];setores:{id:string;nome:string;questions?:string;requireNote?:boolean;active?:boolean;direct?:boolean;destinations?:string[];recipients?:string[];synonyms?:string[];membros:string[]}[];equipe:{id:string;nome:string;online:boolean;perfil:string}[];utilities?:Record<string,string[]>;envios:{id:string;lote:string;modelo:string;status:string;total:number;data:string}[]};
type Msg={openingOrigin?:boolean;campaignOrigin?:{campaign:string;batch:string;template:string;send:string};attribution?:string;protocolo_id?:string;entrega?:string;falha?:string;id:string;sender:string;agent_name:string;body:string;created_at:string;meta?:{files?:Array<{status:string;name?:string;url?:string;kind?:string}>;sent?:boolean;reason?:string;wa?:{sent?:boolean;reason?:string};state?:string;videoUrl?:string;fileUrl?:string;fileName?:string;imageUrl?:string;audioUrl?:string}};
const base='/api/conversas/';
async function api(url:string,body?:object){
  const r=await fetch(url,body?{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)}:{cache:'no-store'});
  if(r.status===401) location.reload();
  const j=await r.json();
  if(!r.ok) throw Error(j.error||'Falha ao consultar atendimento');
  return j;
}
const data=(v:string)=>new Date(v).toLocaleString('pt-BR');
function tempo(v:string){
  if(!v)return '—';
  const t=Math.max(0,Math.floor((Date.now()-Date.parse(v))/1000));
  return [Math.floor(t/3600),Math.floor(t/60)%60,t%60].map(n=>String(n).padStart(2,'0')).join(':');
}


const initialsTime=(v:string)=>v?new Date(v).toLocaleTimeString('pt-BR',{hour:'2-digit',minute:'2-digit'}):''
const where=(x:Contato)=>x.canal||(x.wa_numero_id?'WhatsApp':'Canal não identificado')
const situation=(x:Contato)=>x.finalizada_em?'Finalizado':!x.protocolo?'Carteira':x.pendente?'Pendente':!x.atendente_id?'Na fila':x.lastSender==='client'?'Aguardando resposta':'Em atendimento'
const preview=(x:Contato)=>x.digitando?'Digitando…':x.ultimo||(!x.atendente_id&&x.protocolo?'Aguardando atendimento':'Sem mensagens')
const menus=['Meus atendimentos','Monitoramento','Contatos','Fila','Pendentes']
export function PainelOperacional({nome,sair}:{nome:string;sair:()=>void}){
  const [d,set]=useState<Dados & {indicadores:{setor_id:string;encerrados:number;tma:number;primeira:number|null}[]}>(),[id,abrir]=useState(''),[q,buscar]=useState(''),[aba,trocar]=useState(''),[erro,avisar]=useState('');
  const [status,situacao]=useState('all'),[sort,ordenar]=useState('newest')
  const [resumo,resumir]=useState('');
  const [monitorId,monitorar]=useState('')
  const [canal,porCanal]=useState(''),[de,inicio]=useState(''),[ate,final]=useState(''),[origemId,porOrigem]=useState('')
  const [expand,showFilters]=useState(false),[showInfo,details]=useState(false),[drawer,menu]=useState(false)
  const [returnTo,back]=useState('')
  const editor=useRef<HTMLTextAreaElement>(null)
  const extraCount=[de,ate,monitorId,origemId].filter(Boolean).length
  const channelsAvailable=[...(d?.contatos||[]),...(d?.carteira||[])]
  const campaigns=new Map(channelsAvailable.filter(x=>x.campaign).map(x=>[x.campaign_id||x.campaign!,x.campaign!]))

  const [servico,filtrar]=useState(''),[versao,atualizar]=useState(0),[ocupado,ocupar]=useState(false);
  const online=useEventosPainel(atualizar)
  const [mensagens,ler]=useState<{id:string;lista:Msg[]}>(),[itens,mostrar]=useState<Record<string,string>[]>([]);
  const [rascunhos,editar]=useState<Record<string,string>>({}),[nota,anotar]=useState(false);
  const [upload,chooseUpload]=useState<{file:File;context:string}>()
  const fim=useRef<HTMLDivElement>(null);
  const [,tick]=useState(0);
  useEffect(()=>{const t=setInterval(()=>tick(n=>n+1),1000);return ()=>clearInterval(t)},[]);
  const [page,move]=useState(1),[loading,pending]=useState(true)
  const section=menus.includes(aba)?aba:id?returnTo:''
  const areaKey=section==='Fila'?'queue':section==='Pendentes'?'pending':section==='Contatos'||section==='Monitoramento'||(!section&&d?.perfil==='supervisor')?'all':'mine'
  const params=new URLSearchParams({area:areaKey,status,sort,service:servico,agent:monitorId,channel:canal,from:de,to:ate,campaign:origemId,q}).toString()
  useEffect(()=>{move(1)},[params])
  useEffect(()=>{
    let vivo=true,seq=0
    const carregar=async()=>{
     const token=++seq
     try{
      const j=await api(base+'painel?'+params+'&page='+page+'&focus='+encodeURIComponent(id))
      if(vivo&&token===seq){
       if(j.paging&&page>1&&j.paging.total<=(page-1)*j.paging.size){move(1);return}
       set({...j,queryKey:params+page})
      }
     }catch(e){if(vivo&&token===seq){set(undefined);avisar((e as Error).message)}}
     finally{if(vivo&&token===seq)pending(false)}
    }
    const delay=setTimeout(carregar,q?120:0),timer=setInterval(carregar,online?25000:6000)
    return ()=>{vivo=false;clearTimeout(delay);clearInterval(timer)}
  },[params,page,id,versao,online])
  useEffect(()=>{pending(true)},[params,page])
  const supervisor=d?.perfil==='supervisor';
  usePageTitle(aba || (id ? 'Atendimento' : supervisor ? 'Monitoramento' : 'Meus atendimentos'))
  const filtro=servico||d?.setores[0]?.id||'';
  const lista=d?.paging?channelsAvailable:channelsAvailable.filter(x=>(!servico||x.setor_id===servico)
    &&(!monitorId||x.atendente_id===monitorId)
    &&inPeriod(x.aberto_em,de,ate)
    &&(!origemId||(origemId==='none'?!x.campaign:(x.campaign_id||x.campaign)===origemId))
    &&[x.name,x.username,x.phone,x.campaign,x.code,x.protocolCode,x.linha].join(' ').toLowerCase().includes(q.toLowerCase()))
  const ativas=lista.filter(c=>!!c.protocolo&&!c.finalizada_em);
  const minhas=ativas.filter(c=>c.atendente_id===d?.eu&&!c.pendente);
  const fila=ativas.filter(c=>!c.atendente_id);
  const pendentes=ativas.filter(c=>c.pendente);
  const c=d?.contatos.find(x=>x.id===id) || d?.carteira?.find(x=>x.id===id);
  const setor=d?.setores.find(s=>s.id===c?.setor_id);
  const fechada=!!c&&['meta','instagram'].includes(c.provedor||'')&&!(Date.parse(c.janela||'')>Date.now())
  const meu=c && c.atendente_id===d?.eu;
  const url='/api/contacts/'+id+'/';
  const autorizado=Boolean(c&&(supervisor||meu));
  const contexto=[id,c?.channel_type,c?.channel_id,c?.protocolo,c?.setor_id,c?.atendente_id].join(':');
  const history=autorizado&&mensagens?.id===contexto?mensagens.lista:[]
  const msgs=history.filter(m=>!m.protocolo_id||m.protocolo_id===c?.protocolo)
  const quick=d?.quickReplies?.filter(x=>(x.service==='*'||x.service===c?.setor_id)&&(x.channel==='*'||x.channel===c?.canal?.toLowerCase())).map(x=>x.text)??d?.replies??[]

  const origem=msgs.find(m=>m.openingOrigin&&m.protocolo_id===c?.protocolo)?.campaignOrigin;
  const normalizePhrase=(s:string)=>s.normalize('NFD').replace(/[\u0300-\u036f]/g,'').toLowerCase().replace(/[.!?,]+$/g,'').trim()
  const suggestedEnd=msgs.at(-1)?.sender==='client'&&setor?.synonyms?.some(x=>normalizePhrase(x)===normalizePhrase(msgs.at(-1)?.body||''))
  const chave=contexto+(nota?':nota':':resposta');
  const attachment=upload?.context===chave?upload.file:null
  const conversa=base+id+'/atendimento';
  useEffect(()=>{
    let vivo=true,sequence=0;
    const carregar=async()=>{
      const token=++sequence
      try {
        if(aba==='Equipe' && filtro){const j=await api(base+'equipe?setor='+encodeURIComponent(filtro));if(vivo)mostrar(j)}
        else if(c&&autorizado){
          const j=await api(url+'messages?notas=1'+(aba==='Histórico'?'&history=1':''));if(vivo&&sequence===token)ler({id:contexto,lista:j});
          if(aba==='Histórico'){const h=await api(url+'messages/protocolos');if(vivo&&sequence===token)mostrar(h)}
        }
      }catch(e){if(vivo&&sequence===token){ler(undefined);mostrar([]);avisar((e as Error).message)}}
    };
    carregar();const t=setInterval(carregar,online?25000:4500);return ()=>{vivo=false;clearInterval(t)};
  },[contexto,autorizado,aba,filtro,versao,online]);
  useEffect(()=>{fim.current?.scrollIntoView({block:'nearest'})},[id,msgs.length]);
  const [alerta,alertar]=useState('')
  const anterior=useRef<Dados|undefined>(undefined)
  const ultimaDigitacao=useRef({contexto:'',quando:0})
  useEffect(()=>{
    const antes=anterior.current
    anterior.current=d
    if(!antes||!d||antes.eu!==d.eu||antes.queryKey!==d.queryKey)return
    const anteriores=new Map(antes.contatos.map(x=>[x.protocolo,x]))
    const avisos:string[]=[]
    for(const x of d.contatos){
      if(!x.protocolo||x.finalizada_em)continue
      const velho=anteriores.get(x.protocolo)
      const area=d.setores.find(s=>s.id===x.setor_id)?.nome||'Atendimento'
      if(x.atendente_id===d.eu&&velho?.atendente_id!==d.eu)avisos.push((x.transferido?'Atendimento transferido para você · ':'Atendimento atribuído a você · ')+area)
      else if(!velho&&!x.atendente_id)avisos.push((x.transferido?'Transferência para a fila · ':'Novo atendimento na fila · ')+area)
      else if(velho&&(x.atendente_id!==velho.atendente_id||x.setor_id!==velho.setor_id))avisos.push('Atendimento transferido · '+area)
      else if(x.id!==id&&(x.naoLidas||0)>(velho?.naoLidas||0))avisos.push('Nova mensagem · '+area)
    }
    if(avisos.length)alertar(avisos[0]+(avisos.length>1?' (+'+(avisos.length-1)+')':''))
  },[d,id])
  useEffect(()=>{
    const t=setTimeout(()=>alertar(''),5500)
    return ()=>clearTimeout(t)
  },[alerta])
  const lastStatus=useRef('')
  useEffect(()=>{
   if(!d?.presence)return
   const status=d.presence.status
   if(lastStatus.current&&lastStatus.current!==status)alertar('Seu estado mudou para '+statusName(d.presence))
   lastStatus.current=status
  },[d?.presence?.status])
  function digitar(texto:string){
    editar({...rascunhos,[chave]:texto})
    if(nota||!meu||!c?.protocolo||fechada)return
    const last=ultimaDigitacao.current
    if(texto&&last.contexto===contexto&&Date.now()-last.quando<1800)return
    ultimaDigitacao.current={contexto,quando:texto?Date.now():0}
    void api(base+id+'/digitacao',{protocolo:c.protocolo,ativo:!!texto}).catch(()=>{})
  }
  const ultima=msgs.filter(m=>m.sender==='client').at(-1)?.id
  useEffect(()=>{
    if(!autorizado||aba||!ultima||!c?.protocolo||!c.naoLidas)return
    const protocolo=c.protocolo
    const marcar=()=>{
      if(document.visibilityState==='visible')
        void api(base+id+'/leitura',{protocolo,mensagem:ultima}).catch(()=>{})
    }
    marcar()
    document.addEventListener('visibilitychange',marcar)
    return ()=>document.removeEventListener('visibilitychange',marcar)
  },[id,autorizado,aba,ultima,c?.protocolo,c?.naoLidas])
  function selecionar(x:string){menu(false);if(x&&(!id||menus.includes(aba)))back(aba);details(false);resumir('');ler(undefined);abrir(x);trocar('');anotar(false);avisar('');mostrar([])}
  async function enviar(destino:string,body:object,fechar=false){
    if(ocupado)return;
    ocupar(true);avisar('');
    try{
      const vinculado=destino===conversa||destino.startsWith(url)||destino===base+id+'/estado';
      const j=await api(destino,vinculado?{...body,protocolo:c?.protocolo??null}:body);
      if(destino===url+'attachment')chooseUpload(undefined)
      if(destino===base+'contato'){buscar('');selecionar(j.id)}
      if(j.sent===false||j.sentViaWhatsApp===false||j.wa?.sent===false)avisar(j.wa?.reason||j.reason||'Registrado localmente. Entrega no WhatsApp não confirmada.');
      if(destino===url+'send'||destino===url+'notas')editar(r=>r[chave]===rascunhos[chave]?{...r,[chave]:''}:r);
      if(fechar)selecionar('');
      if(aba!=='Equipe')trocar('');
      atualizar(n=>n+1);
    }catch(e){avisar((e as Error).message)}finally{ocupar(false)}
  }
  function attach(file?:File){
    if(!file)return
    if(file.size===0||file.size>5*1024*1024){avisar('Escolha um arquivo de até 5 MB.');return}
    if(c?.provedor==='instagram'&&file.type==='application/pdf'){avisar('PDF indisponível no Instagram.');return}
    avisar('')
    chooseUpload({file,context:chave})
  }
  function sendAttachment(file:File){
    const reader=new FileReader()
    reader.onerror=()=>avisar('Não foi possível ler o arquivo.')
    reader.onload=()=>void enviar(url+'attachment',{filename:file.name,dataUrl:reader.result})
    reader.readAsDataURL(file)
  }
  if(!d&&loading)return <div role="status">Carregando atendimentos…</div>
  if(!d)return erro?<div className="op" role="alert">{erro}<button onClick={sair}>Sair</button></div>:null;
  const painel=(!c&&['Ficha','Histórico','Classificar','Transferir','Finalizar','Agendar HSM'].includes(aba)?'':aba)||(!c?(supervisor?'Monitoramento':'Meus atendimentos'):'');
  const thread=!!c&&!menus.includes(painel)&&!['Equipe','Agendamentos','Disparos','Indicadores','Agendar HSM'].includes(painel)
  const area=thread?returnTo|| (supervisor?'Monitoramento':'Meus atendimentos'):painel
  const baseLista=area==='Fila'?fila:area==='Pendentes'?pendentes:area==='Contatos'?lista:area==='Monitoramento'?ativas:status==='pending'?pendentes.filter(x=>x.atendente_id===d.eu):status==='queue'?fila:minhas

  const results=baseLista.filter(x=>status==='all'||(status==='unread'&&x.naoLidas)||(status==='late'&&x.sla?.late)||
    (status==='waiting'&&x.lastSender==='client'&&!x.finalizada_em)||(status==='pending'&&x.pendente)||(status==='queue'&&!x.atendente_id&&x.protocolo)||(status==='assigned'&&x.atendente_id&&!x.pendente))
    .sort((a,b)=>(sort==='oldest'?1:-1)*((Date.parse(a.last_message_at)||0)-(Date.parse(b.last_message_at)||0)))
  const linhas=loading?[]:results.filter(x=>!canal||where(x)===canal)
  const total=d.paging?.total??linhas.length
  const pager=<div className="it-tools" aria-live="polite">{loading?'Carregando…':total+(total===1?' atendimento':' atendimentos')}{total>50&&<><button disabled={page<=1} onClick={()=>move(page-1)}>Anterior</button><span>{page} / {Math.ceil(total/50)}</span><button disabled={page*50>=total} onClick={()=>move(page+1)}>Próxima</button></>}</div>
  const opcoes=(s:string)=>{menu(false);details(false);if(s==='Fila'||s==='Pendentes')situacao('all');trocar(aba===s?'':s);mostrar([]);avisar('')};
  const manage=supervisor&&['Agentes','Perfis'].includes(aba)
  const search=<label className="oc-search"><Search size={16}/><input aria-label="Buscar conversas" placeholder={thread?'Buscar conversas':'Código, nome, telefone, perfil ou protocolo'} value={q} onChange={e=>buscar(e.target.value)}/></label>
  const channelButtons=<div className="oc-tabs" role="group" aria-label="Filtrar por canal">
    {['',...channels].map(k=><button type="button" key={k} aria-pressed={canal===k} aria-label={k||'Todos os canais'} title={k||'Todos os canais'} onClick={()=>porCanal(k)}>
    {k?<ChannelBadge name={k} compact/>:<AllChats/>}<span>{k||'Todos'}</span><b>{results.filter(x=>!k||where(x)===k).length}</b></button>)}
  </div>
  const sidebar=supervisor&&<aside className="nx-super-menu">
    <div className="nx-brand"><NexoLogo size={24}/></div>
    <AdminMenu company="Supervisão" supervision={{Fila:d.paging?.counts.waiting??fila.length,Pendentes:d.paging?.counts.pending??pendentes.length}} tab={painel||'Monitoramento'}
     go={item=>{if(item!==painel){abrir('');opcoes(item)}}}/>
    <button className="nx-logout" onClick={sair}><LogOut size={16}/>Sair</button>
  </aside>
  return <div className={'oc-root '+(supervisor?'nx-super':'nx-agent')+(drawer?' oc-open':'')}>{sidebar}{manage?<AgentDesk key={aba} page={aba==='Agentes'?'directory':'profiles'} supervised open={()=>{}}/>:<main className="op" onKeyDown={e=>{if(e.key==='Escape'){menu(false);details(false)}}}>
    <header><button aria-label={supervisor?"Menu de supervisão":"Menu de atendimento"} className="oc-menu" aria-expanded={drawer} onClick={()=>menu(!drawer)}><Menu/></button><button className="oc-brand" aria-label="Início do NEXO" onClick={()=>selecionar('')}><NexoLogo size={20}/><b>NEXO</b><i className={online?'op-live ativo':'op-live'} title={online?'Tempo real':'Atualização periódica'}/> <span className="oc-role">{supervisor?'Supervisor':'Agente'}</span></button>
      {!supervisor&&<div className="oc-tools">
      <button aria-pressed={aba==='Contatos'} onClick={()=>opcoes('Contatos')}><Users/> Contatos</button>
      <button aria-pressed={aba==='Equipe'} onClick={()=>opcoes('Equipe')}><MessageCircle/> Equipe</button>
      <button aria-pressed={aba==='Agendamentos'} onClick={()=>opcoes('Agendamentos')}><Calendar/> Agenda</button>
      <button className="op-right" aria-pressed={aba==='Fila'} onClick={()=>opcoes('Fila')}><Clock/> Fila {d.paging?.counts.waiting??fila.length}</button>
      <button aria-pressed={aba==='Pendentes'} onClick={()=>opcoes('Pendentes')}><Hourglass/> Pendentes {d.paging?.counts.pending??pendentes.length}</button>
      </div>}
      <AgentStatus name={nome} presence={d.presence??{status:d.disponivel?'online':'unavailable'}} types={d.pauseTypes||[]} send={body=>enviar(base+'presenca',body)}/>
      <AccountPassword/>
      <button aria-label="Sair" title="Sair" onClick={sair}><LogOut/></button>
    </header>
    {d.rules?.onDuty===false&&<div className="op-off">Fora do turno · Você pode concluir atendimentos já iniciados.</div>}
    {alerta&&<div className="op-alerta" role="status">{alerta}</div>}
    <section className={'op-body '+(thread?'oc-thread':'')+(showInfo?' oc-expanded':'')}>
      {thread&&<nav className="oc-inbox" aria-label="Alternar atendimento">
        <button type="button" className="oc-back" onClick={()=>{selecionar('');trocar(returnTo)}}><ArrowLeft/> {area}</button>
        {search}{channelButtons}
        <div className="oc-contacts">
          {linhas.map(x=><button key={x.id} aria-pressed={x.id===id} onClick={()=>selecionar(x.id)}>
           <Initials name={x.name||x.phone}/>
           <span className="oc-preview"><b>{x.name||x.phone}</b><span>{preview(x)}</span>
           <small><ChannelBadge name={where(x)} compact/>{d.setores.find(s=>s.id===x.setor_id)?.nome}{x.sla?.late&&<strong>SLA</strong>}</small></span>
           <span className="oc-when">{initialsTime(x.last_message_at)}{!!x.naoLidas&&<em>{x.naoLidas}</em>}</span>
          </button>)}
          {!linhas.length&&<p>Nenhuma conversa neste filtro.</p>}
        </div>
      </nav>}
      {thread&&<div className="oc-thread-back"><button type="button" onClick={()=>{selecionar('');trocar(returnTo)}}><ArrowLeft/>Voltar</button></div>}
      {painel==='Equipe'&&<select aria-label="Serviço da equipe" value={filtro} onChange={e=>filtrar(e.target.value)}>{d.setores.map(s=><option key={s.id} value={s.id}>{s.nome}</option>)}</select>}
      {erro&&<p role="alert">{erro}</p>}
      {!d.setores.length?<p>Nenhum serviço vinculado. Solicite o vínculo ao administrador.</p>:
      ['Meus atendimentos','Monitoramento','Contatos','Fila','Pendentes'].includes(painel)?<div className="op-scroll op-list">
        <div className="oc-title"><h2><i className="ux-mark">{supervisor?<PanelTop size={19}/>:<AllChats size={19}/>}</i>{painel} <span className="op-count">{total}</span></h2>{search}</div>
        {['Monitoramento','Meus atendimentos'].includes(painel)&&<div className="ux-priorities">
         <button aria-pressed={status==='waiting'} onClick={()=>situacao(status==='waiting'?'all':'waiting')}><MailOpen/>Aguardando resposta</button>
         <button aria-pressed={status==='late'} onClick={()=>situacao(status==='late'?'all':'late')}><AlarmClock/>SLA vencido</button>
         <button onClick={()=>opcoes('Fila')}><Clock/>Na fila<b>{d.paging?.counts.waiting??fila.length}</b></button>
         <button onClick={()=>opcoes('Pendentes')}><Hourglass/>Pendentes<b>{d.paging?.counts.pending??pendentes.length}</b></button>
        </div>}
        {channelButtons}
        <div className="oc-controls">
        <select aria-label="Serviço" value={servico} onChange={e=>{monitorar('');filtrar(e.target.value)}}>
          <option value="">Todos os serviços</option>{d.setores.map(s=><option key={s.id} value={s.id}>{s.nome}</option>)}
        </select>
        <button aria-expanded={expand} aria-controls="oc-advanced" onClick={()=>showFilters(!expand)}><SlidersHorizontal/>Filtros {extraCount||''}</button>
        <InboxViews criteria={{status,sort,service:servico,channel:canal,agent:monitorId,from:de,to:ate,campaign:origemId}} services={d.setores.map(s=>s.id)} apply={v=>{
          situacao(v.status);ordenar(v.sort);filtrar(v.service);monitorar(v.agent||'');porCanal(v.channel||'')
          inicio(v.from||'');final(v.to||'');porOrigem(v.campaign||'')
          if(!('channel' in v))buscar('')
        }}/></div>
        <div className="oc-advanced" id="oc-advanced" hidden={!expand}>
          {supervisor&&<label>Agente<select value={monitorId} onChange={e=>monitorar(e.target.value)}><option value="">Todos os agentes</option>{d.equipe.filter(a=>!servico||d.setores.find(s=>s.id===servico)?.membros.includes(a.id)).map(a=><option key={a.id} value={a.id}>{a.nome}</option>)}</select></label>}
          <label>Abertura de<input type="date" value={de} max={ate||undefined} onChange={e=>inicio(e.target.value)}/></label>
          <label>Até<input type="date" value={ate} min={de||undefined} onChange={e=>final(e.target.value)}/></label>
          <label>Campanha de origem<select value={origemId} onChange={e=>porOrigem(e.target.value)}><option value="">Todas as origens</option><option value="none">Sem campanha</option>{Array.from(campaigns).map(([k,v])=><option key={k} value={k}>{v}</option>)}</select></label>
        </div>
        {painel==='Contatos'&&d.rules?.onDuty!==false&&d.rules?.outbound!==0&&<details><summary><ChevronRight aria-hidden="true" className="oc-disclosure"/>Novo atendimento</summary>
          <form onSubmit={e=>{e.preventDefault();enviar(base+'contato',Object.fromEntries(new FormData(e.currentTarget)))}}>
            <input required name="nome" placeholder="Nome do contato"/><input required name="telefone" placeholder="Telefone com DDD"/>
            <select name="setor" defaultValue={filtro}>{d.setores.filter(s=>s.active!==false).map(s=><option key={s.id} value={s.id}>{s.nome}</option>)}</select>
            <button disabled={ocupado}>Cadastrar e abrir</button>
          </form></details>}
        {['Monitoramento','Meus atendimentos'].includes(painel)&&!!d.indicadores.length&&<details className="oc-metrics"><summary><ChevronRight aria-hidden="true" className="oc-disclosure"/><ChartColumn/>Indicadores de hoje</summary>{d.indicadores.filter(i=>!servico||i.setor_id===servico).map(i=><div className="ux-metric" key={i.setor_id}><strong>{d.setores.find(s=>s.id===i.setor_id)?.nome}</strong><span><CheckCircle2/>Encerrados <b>{i.encerrados}</b></span><span><Clock/>Duração média <b>{i.tma==null?'—':i.tma+'s'}</b></span><span><MessageCircle/>1ª resposta <b>{i.primeira==null?'—':i.primeira+'s'}</b></span></div>)}</details>}
        {painel==='Monitoramento'&&<>{linhas.some(x=>x.sla?.alert)&&<p role="alert">Sem primeira resposta acima do limite de alerta · {linhas.filter(x=>x.sla?.alert).length}</p>}<details className="oc-metrics"><summary><ChevronRight aria-hidden="true" className="oc-disclosure"/><Users/>Distribuição por serviço</summary><table><thead><tr><th>Serviço</th><th>Na fila</th><th>Em atendimento</th><th>Pendentes</th><th>Equipe disponível</th></tr></thead><tbody>
          {d.setores.filter(s=>!servico||s.id===servico).map(s=><tr key={s.id}><td>{s.nome}</td><td>{fila.filter(x=>x.setor_id===s.id).length}</td><td>{ativas.filter(x=>x.setor_id===s.id&&x.atendente_id&&!x.pendente).length}</td><td>{pendentes.filter(x=>x.setor_id===s.id).length}</td><td>{d.equipe.filter(a=>s.membros.includes(a.id)&&a.perfil==='agente'&&a.online).map(a=>a.nome).join(', ')||'—'}</td></tr>)}
        </tbody></table></details></>}
        {pager}{!!linhas.length&&<div className="op-columns"><span>Contato e última mensagem</span><span>Canal</span><span>Serviço</span><span>Situação e agente</span><span>Última interação</span></div>}
        {linhas.map(x=><button key={x.id} className="op-row" onClick={()=>selecionar(x.id)}>
          <span className="oc-person"><Initials name={x.name||x.phone}/><span className="oc-preview"><b>{x.name||x.phone}{!!x.naoLidas&&<em className="op-count">{x.naoLidas}</em>}</b><span>{preview(x)}</span></span></span>
          <span className="oc-channel"><ChannelBadge name={where(x)}/><small>{x.username?'@'+x.username:x.linha}</small></span>
          <span className="oc-area">{d.setores.find(s=>s.id===x.setor_id)?.nome||'Triagem'}{x.campaign&&<small title={x.campaign}><Megaphone/>{x.campaign}</small>}</span>
          <span className="oc-state" data-state={situation(x)}><b>{situation(x)}</b><small>{x.atendente_nome||(x.atendente_id?(x.atendente_id===d.eu?'Você':'Atribuído'):'Sem responsável')}</small></span>
          <span className="oc-time"><time title={data(x.last_message_at)}>{initialsTime(x.last_message_at)}</time>{x.sla&&<small className={x.sla.late?'sla-late':''}>SLA {x.sla.minutes}/{x.sla.target} min</small>}<small>{x.protocolo?'#'+numberOf(x.protocolCode):''}</small></span>
        </button>)}
        {!loading&&!linhas.length&&<EmptyPanel icon={Inbox} title="Nenhuma conversa nesta seleção">{q||status!=='all'||servico||extraCount||canal?'Altere os filtros ou limpe a busca.':'Novos atendimentos aparecerão aqui automaticamente.'}</EmptyPanel>}
      </div>:painel==='Equipe'?<div className="op-scroll"><h2>Chat do serviço · {d.setores.find(s=>s.id===filtro)?.nome}</h2>
        {!itens.length&&<EmptyPanel icon={MessageCircle} title="Conversa interna">Envie uma mensagem para a equipe deste serviço.</EmptyPanel>}
        {itens.map(m=><p key={m.id}><b>{m.nome}</b> {m.texto}</p>)}
        <form key={filtro} onSubmit={e=>{e.preventDefault();const f=e.currentTarget;enviar(base+'equipe?setor='+encodeURIComponent(filtro),{texto:new FormData(f).get('texto')});f.reset()}}><input name="texto" required placeholder="Mensagem interna"/><button>Enviar à equipe</button></form></div>:
      painel==='Agendamentos'?<div className="op-scroll mk-agenda">
        <div className="mk-title"><i className="mk-icon" data-hue="green"><Calendar size={19}/></i><h2>Meus agendamentos</h2><span className="mk-tag" data-hue="blue">{d.envios.length}</span></div>
        {!d.envios.length&&<EmptyPanel icon={Calendar} title="Nenhum envio agendado">Os envios agendados aparecerão aqui.</EmptyPanel>}
        {d.envios.map(e=><article key={e.id}>
         <div><strong>{e.modelo}</strong><small><AlarmClock size={14}/>{data(e.data)}</small></div>
         <span>{e.total} {e.total===1?'mensagem':'mensagens'}</span>
         <span className="mk-tag" data-hue={e.status==='agendado'?'blue':e.status==='cancelado'?'gray':'purple'}>{e.status}</span>
         {e.status==='agendado'&&e.id.startsWith('utility_')&&<button type="button" aria-label={'Cancelar envio '+e.modelo} title="Cancelar envio" onClick={()=>confirm('Cancelar este envio?')&&enviar(base+'agendamentos/'+e.id+'/cancelar',{})}><X size={16}/></button>}
        </article>)}</div>:
      painel==='Indicadores'&&supervisor?<Insights/>:
      painel==='Disparos'&&supervisor?<Campaigns/>:
      painel==='Agendar HSM'&&c?<form className="op-scroll mk-utility" onSubmit={e=>{
        e.preventDefault()
        const f=new FormData(e.currentTarget)
        if(confirm('Agendar mensagem de utilidade para este contato?'))enviar(base+'campanha',{setor:c.setor_id,modelo:f.get('modelo'),data:new Date(String(f.get('data'))).toISOString(),ids:[id]})
      }}><button type="button" onClick={()=>opcoes('Agendar HSM')}><ArrowLeft/> Voltar à conversa</button><h2><Calendar size={19}/>Agendar HSM · {c.name}</h2>
      <label>Modelo de utilidade<select required name="modelo" aria-label="Modelo de utilidade" defaultValue=""><option disabled value="">Selecione um modelo aprovado</option>{(d.utilities?.[c.wa_numero_id||'']||[]).map(model=><option key={model}>{model}</option>)}</select></label>{!d.utilities?.[c.wa_numero_id||'']?.length&&<p>Peça ao administrador para sincronizar um modelo de utilidade em português sem variáveis.</p>}<label>Data e hora locais<input name="data" type="datetime-local" required/></label><button className="primary" disabled={ocupado||!d.utilities?.[c.wa_numero_id||'']?.length}>Agendar</button></form>:
      c&&<>
        <div className="oc-head">
         <Initials name={c.name||c.phone}/>
         <div><strong>{c.name||c.phone}</strong><small>{[c.username?'@'+c.username:c.linha,setor?.nome].filter(Boolean).join(' · ')}</small></div>
         <ChannelBadge name={where(c)}/>
         <button className="oc-details-toggle" aria-label="Detalhes e ações" aria-expanded={showInfo} onClick={()=>details(!showInfo)}><PanelRight/></button>
        </div>
        <div className="op-scroll oc-log" role="region" aria-label={aba==='Histórico'?'Histórico':'Conversa'}>
        {!autorizado?<p>{c.protocolo?'Assuma o atendimento para consultar as mensagens.':'Inicie o atendimento para acessar a conversa.'}</p>:aba==='Ficha'&&(meu||supervisor)?<ConversationFile id={id} key={id}/>:aba==='Histórico'?itens.map(p=>{
            const lista=history.filter(m=>m.protocolo_id===p.id);
            const resumo=<><ChannelBadge name={p.canal||where(c)}/>{numberOf(p.code)} · {data(p.aberto_em)} · {p.resultado||'Aberto'}{p.campaign&&' · '+p.campaign}</>;
            return <details key={p.id}><summary><ChevronRight aria-hidden="true" className="oc-disclosure"/>{resumo}</summary>{!lista.length&&<p>Nenhuma mensagem disponível.</p>}{lista.map(m=><Bubble key={m.id} client={c.name} m={m}/>)}</details>
          }):msgs.map(m=><Bubble key={m.id} m={m} client={c.name}>
          {!!setor?.recipients?.length&&(m.meta?.fileUrl||m.meta?.imageUrl||m.meta?.audioUrl)&&<button type="button" title="Baixar o rascunho com o anexo e os destinatários do serviço para revisar no Outlook" onClick={()=>void prepararEmail(setor.recipients!,numberOf(c.protocolCode),m.meta?.fileUrl||m.meta?.imageUrl||m.meta?.audioUrl||'').catch(e=>avisar(e.message))}>Preparar e-mail com anexo</button>}
          </Bubble>)}<div ref={fim}/></div>
        {suggestedEnd&&meu&&!c.finalizada_em&&d.rules?.finish!==false&&aba!=='Finalizar'&&<div className="it-tools">A última mensagem indica encerramento.<button onClick={()=>opcoes('Finalizar')}>Classificar e finalizar</button></div>}
        {aba==='Transferir'&&<div>{setor?.direct!==false&&<select value="" aria-label="Transferir para agente" onChange={e=>enviar(conversa,{acao:'transferir',userId:e.target.value},true)}><option value="" disabled>Transferir para agente</option>{d.equipe.filter(a=>a.perfil!=='supervisor'&&setor?.membros.includes(a.id)&&a.id!==c.atendente_id).map(a=><option key={a.id} value={a.id}>{a.nome}</option>)}</select>}
        <input maxLength={500} placeholder="Resumo para o destino (opcional)" aria-label="Resumo para o serviço de destino" value={resumo} onChange={e=>resumir(e.target.value)}/> <select value="" aria-label="Transferir serviço" onChange={e=>enviar(conversa,{acao:'setor',setorId:e.target.value,resumo},true)}><option value="" disabled>Transferir serviço</option>{d.setores.filter(s=>s.id!==c.setor_id&&(!setor?.destinations?.length||setor.destinations.includes(s.id))).map(s=><option key={s.id} value={s.id}>{s.nome}</option>)}</select></div>}
        {aba==='Classificar'&&<form onSubmit={e=>{e.preventDefault();enviar(base+id+'/estado',{...Object.fromEntries(new FormData(e.currentTarget)),pendente:c.pendente})}}><datalist id="lm-classes">{d.classes?.map(v=><option key={v} value={v}/>)}</datalist><datalist id="lm-categories">{d.categories?.map(v=><option key={v} value={v}/>)}</datalist><select name="contatoClasse"><option value="">Manter classificação do contato</option>{d.contactClasses?.map(x=><option key={x}>{x}</option>)}</select><input list="lm-classes" name="classificacao" placeholder="Classificação" defaultValue={c.classificacao}/><input list="lm-categories" name="categoria" placeholder="Categoria" defaultValue={c.categoria}/><button>Salvar</button></form>}
        {c.digitando&&<small role="status">{c.atendente_nome} está digitando…</small>}
        {meu&&fechada&&c.protocolo&&<small>Janela de 24 horas fechada. {c.provedor==='meta'&&d.rules?.hsm!==false?'Use Agendar HSM para enviar um modelo aprovado.':'Aguarde uma nova mensagem do cliente.'}</small>}
        {!aba&&meu&&!c.finalizada_em&&!c.pendente&&<form className={nota?"op-compose oc-note":"op-compose"} onSubmit={e=>{e.preventDefault();if(attachment){sendAttachment(attachment);return}enviar(url+(nota?'notas':'send'),nota?{texto:rascunhos[chave]}:{text:rascunhos[chave],mode:'human'})}}>
          {!attachment&&<textarea ref={editor} aria-label={nota?'Nota interna':'Mensagem'} disabled={!nota&&fechada} rows={2} maxLength={4000} placeholder={nota?'Nota interna · somente equipe':'Escreva uma mensagem'} value={rascunhos[chave]||''} onChange={e=>digitar(e.target.value)} onKeyDown={e=>{if(e.key==='Enter'&&(e.ctrlKey||e.metaKey)&&!e.nativeEvent.isComposing&&rascunhos[chave]?.trim()){e.preventDefault();e.currentTarget.form?.requestSubmit()}}}/>}
          {attachment&&<div role="status" className="nx-attachment"><Paperclip size={16}/><strong>{attachment.name}</strong><span>{Math.ceil(attachment.size/1024)} KB</span><button type="button" disabled={ocupado} onClick={()=>chooseUpload(undefined)}>Remover</button></div>}
          <div className="oc-compose-actions">
          {!nota&&!attachment&&!fechada&&!!quick.length&&<ReplyPicker items={quick.map(v=>v.replaceAll('{nome}',c.name?.split(' ')[0]||''))} insert={text=>{
           const draft=[rascunhos[chave],text].filter(Boolean).join('\n')
           if(draft.length>4000){avisar('A resposta excede o limite de 4.000 caracteres. Reduza o rascunho.');return}
           digitar(draft);editor.current?.focus()
          }}/>}
          <button type="button" aria-pressed={nota} title={nota?'Voltar à conversa':'Nota interna'} aria-label={nota?'Voltar à conversa':'Nota interna'} onClick={()=>anotar(!nota)}>{nota?<MessageCircle/>:<NotebookPen/>}</button>
          {!nota&&!fechada&&<label className="oc-upload" title="Anexar arquivo · Até 5 MB · JPG, PNG, PDF, MP3, OGG, M4A ou MP4"><Paperclip/><input type="file" aria-label="Anexar arquivo" disabled={ocupado} className="oc-visually-hidden" accept=".jpg,.jpeg,.png,.pdf,.mp3,.ogg,.m4a,.mp4" onChange={e=>{attach(e.target.files?.[0]);e.target.value=''}}/></label>}
          <button title="Enviar (Ctrl + Enter)" disabled={ocupado||(!nota&&fechada)||(!attachment&&!rascunhos[chave]?.trim())}><Send/>{nota?'Salvar nota':attachment?'Enviar anexo':'Enviar'}</button></div></form>}
        {aba==='Finalizar'&&!c.finalizada_em&&(supervisor||(meu&&d.rules?.finish!==false))&&<form key={c.protocolo} className="it-tools" onSubmit={e=>{e.preventDefault();enviar(conversa,{acao:'finalizar',...Object.fromEntries(new FormData(e.currentTarget))},true)}}>
 <strong>{c.respondeu?'Encerrar atendimento':'Sem resposta humana'}</strong>
 <select name="categoria" required defaultValue={c.categoria||''}><option value="">Categoria</option>{d.categories?.map(v=><option key={v}>{v}</option>)}</select>
 <select name="classificacao" required defaultValue={c.classificacao||''}><option value="">Classificação do atendimento</option>{d.classes?.map(v=><option key={v}>{v}</option>)}</select>
 <select name="contatoClasse"><option value="">Manter classificação do contato</option>{d.contactClasses?.map(v=><option key={v}>{v}</option>)}</select>
 {setor?.questions?.split('\n').filter(Boolean).map((question,i)=><label key={i}>{question}<input required maxLength={500} name={'answer'+i}/></label>)}
 <input required={setor?.requireNote} name="observacao" placeholder={setor?.requireNote?'Observação obrigatória':'Observação'} maxLength={1000}/>
 <select name="resultado"><option value="resolvido">Resolvido</option><option value="encerrado">Sem resolução confirmada</option></select>
 <button disabled={ocupado}>Confirmar encerramento</button></form>}
        <footer className="oc-context">
         <div className="oc-details"><h3>Atendimento</h3>
          <dl>
           <dt>Código do contato</dt><dd>{numberOf(c.code)}</dd><dt>Protocolo</dt><dd>{numberOf(c.protocolCode)}</dd>
           <dt>Serviço</dt><dd>{setor?.nome||'Triagem'}</dd>
           <dt>Agente</dt><dd>{c.atendente_nome||(meu?'Você':c.atendente_id?'Atribuído':'Na fila')}</dd>
           {!c.phone.startsWith('social:')&&<><dt>Telefone</dt><dd>{c.phone}</dd></>}
           {c.username&&<><dt>Perfil</dt><dd>@{c.username}</dd></>}
           {c.categoria&&<><dt>Categoria</dt><dd>{c.categoria}</dd></>}
           {c.classificacao&&<><dt>Classificação</dt><dd>{c.classificacao}</dd></>}
           {c.aberto_em&&<><dt>Tempo aberto</dt><dd>{tempo(c.aberto_em)}</dd></>}
          </dl>
          {(origem||c.campaign)&&<div className="oc-campaign"><Megaphone/>Campanha de origem<b>{origem?.campaign||c.campaign}</b>{origem?.batch}</div>}
          <h3>Ações</h3>
         </div>
         {(meu||supervisor)&&<button aria-pressed={aba==='Ficha'} onClick={()=>opcoes('Ficha')}><Users/> {aba==='Ficha'?'Voltar à conversa':'Ficha do cliente'}</button>}{autorizado&&<button aria-pressed={aba==='Histórico'} onClick={()=>opcoes('Histórico')}><History/> Histórico</button>}
        {!c.finalizada_em&&<>{!c.atendente_id&&d.rules?.onDuty!==false&&(c.protocolo?d.rules?.pickup!==false:d.rules?.outbound!==0)&&<button onClick={()=>enviar(conversa,{acao:'assumir'})}>{c.protocolo?'Assumir':'Iniciar atendimento'}</button>}
        {c.protocolo&&(supervisor||(meu&&d.rules?.transfer!==false))&&<button aria-pressed={aba==='Transferir'} onClick={()=>opcoes('Transferir')}><ArrowRightLeft/> Transferir</button>}
        {meu&&<><button onClick={()=>enviar(base+id+'/estado',{...c,pendente:!c.pendente},!c.pendente)}><Hourglass/>{c.pendente?'Retomar':'Pendência'}</button>
        <button aria-pressed={aba==='Classificar'} onClick={()=>opcoes('Classificar')}><Tag/> Classificar</button>
        {c.provedor==='meta'&&d.rules?.hsm!==false&&<button aria-pressed={aba==='Agendar HSM'} onClick={()=>opcoes('Agendar HSM')}><Calendar/> Agendar HSM</button>}
        <button onClick={()=>confirm('Retomar respostas automáticas?')&&enviar(url+'automation',{paused:false})}><Bot/> Automático</button>
        <button onClick={()=>enviar(conversa,{acao:'liberar'},true)}><Undo2/>Devolver à fila</button></>}
        {c.protocolo&&(supervisor||(meu&&d.rules?.finish!==false))&&<button className="op-end" onClick={()=>opcoes('Finalizar')}><Power/> Finalizar</button>}</>}
        </footer>
      </>}
    </section>
  </main>}</div>
}
