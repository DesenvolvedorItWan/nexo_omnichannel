import {prepararEmail} from '../lib/rascunhoAtendimento'
import {AdminMenu} from './AdminHome'
import {AgentDesk} from './AgentDesk'
import {Channel,numberOf} from './Archive'
import {InboxViews} from './InboxViews'
import {Initials,EmptyPanel} from './WorkspaceParts'
import {ChartColumn,Megaphone,Inbox,ArrowLeft} from 'lucide-react'
import {useEventosPainel} from './useEventosPainel'
import React, {useEffect,useState,useRef} from 'react';
import {NexoLogo} from './MarcaCorporativa';
import {Search, LogOut, MessageCircle, Clock, Send, Paperclip, Users, History, ArrowRightLeft, Bot, Power, Tag, Hourglass, Calendar} from 'lucide-react';
import './painel-operacional.css';
import {Insights} from './Insights'
import {Campaigns} from './Campaigns'
import {ConversationFile} from './RealEstate'

type Contato={wa_numero_id?:string;canal?:string;transferido?:boolean;naoLidas?:number;digitando?:boolean;provedor?:string;janela?:string;linha?:string;sla?:{minutes:number;target:number;late:boolean;alert:boolean};respondeu:number;id:string;name:string;phone:string;setor_id:string;atendente_id:string;atendente_nome:string;atendente_em:string;aberto_em:string;last_message_at:string;finalizada_em:string;protocolo:string;pendente:number;categoria:string;classificacao:string;ultimo:string};
type Dados={contactClasses?:string[];carteira?:Contato[];rules?:{pickup?:boolean;onDuty?:boolean;hsm?:boolean;finish?:boolean;transfer?:boolean;outbound?:number};replies?:string[];classes?:string[];categories?:string[];eu:string;perfil:string;disponivel:boolean;limite:number;contatos:Contato[];setores:{id:string;nome:string;questions?:string;requireNote?:boolean;active?:boolean;direct?:boolean;destinations?:string[];recipients?:string[];synonyms?:string[];membros:string[]}[];equipe:{id:string;nome:string;online:boolean;perfil:string}[];utilities?:Record<string,string[]>;envios:{id:string;lote:string;modelo:string;status:string;total:number;data:string}[]};
type Msg={entrega?:string;falha?:string;id:string;sender:string;agent_name:string;body:string;created_at:string;meta?:{sent?:boolean;reason?:string;wa?:{sent?:boolean;reason?:string};state?:string;videoUrl?:string;fileUrl?:string;fileName?:string;imageUrl?:string;audioUrl?:string}};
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


export function PainelOperacional({nome,sair}:{nome:string;sair:()=>void}){
  const [d,set]=useState<Dados & {indicadores:{setor_id:string;encerrados:number;tma:number;primeira:number|null}[]}>(),[id,abrir]=useState(''),[q,buscar]=useState(''),[aba,trocar]=useState(''),[erro,avisar]=useState('');
  const [status,situacao]=useState('all'),[sort,ordenar]=useState('newest')
  const [resumo,resumir]=useState('');
  const [monitorId,monitorar]=useState('');
  const [servico,filtrar]=useState(''),[versao,atualizar]=useState(0),[ocupado,ocupar]=useState(false);
  const online=useEventosPainel(atualizar)
  const [mensagens,ler]=useState<{id:string;lista:Msg[]}>(),[itens,mostrar]=useState<Record<string,string>[]>([]);
  const [rascunhos,editar]=useState<Record<string,string>>({}),[nota,anotar]=useState(false);
  const [upload,chooseUpload]=useState<{file:File;context:string}>()
  const fim=useRef<HTMLDivElement>(null);
  const [,tick]=useState(0);
  useEffect(()=>{const t=setInterval(()=>tick(n=>n+1),1000);return ()=>clearInterval(t)},[]);
  useEffect(()=>{
    let vivo=true;
    const carregar=()=>api(base+'painel').then(j=>{if(vivo)set(j)}).catch(e=>{if(vivo){set(undefined);avisar(e.message)}});
    carregar();const t=setInterval(carregar,online?25000:6000);return ()=>{vivo=false;clearInterval(t)};
  },[versao,online]);
  const supervisor=d?.perfil==='supervisor';
  const filtro=servico||d?.setores[0]?.id||'';
  const lista=[...(d?.contatos||[]),...(d?.carteira||[])].filter(c=>(!servico||c.setor_id===servico)&&[c.name,c.phone,c.protocolo,numberOf(c.protocolo||''),c.linha].join(' ').toLowerCase().includes(q.toLowerCase()));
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
  const contexto=[id,c?.protocolo,c?.setor_id,c?.atendente_id].join(':');
  const msgs=autorizado&&mensagens?.id===contexto?mensagens.lista:[];
  const normalizePhrase=(s:string)=>s.normalize('NFD').replace(/[\u0300-\u036f]/g,'').toLowerCase().replace(/[.!?,]+$/g,'').trim()
  const suggestedEnd=msgs.at(-1)?.sender==='client'&&setor?.synonyms?.some(x=>normalizePhrase(x)===normalizePhrase(msgs.at(-1)?.body||''))
  const chave=contexto+(nota?':nota':':whatsapp');
  const attachment=upload?.context===chave?upload.file:null
  const conversa=base+id+'/atendimento';
  useEffect(()=>{
    let vivo=true;
    const carregar=async()=>{
      try {
        if(aba==='Equipe' && filtro){const j=await api(base+'equipe?setor='+encodeURIComponent(filtro));if(vivo)mostrar(j)}
        else if(c&&autorizado){
          const j=await api(url+'messages?notas=1');if(vivo)ler({id:contexto,lista:j});
          if(aba==='Histórico'){const h=await api(url+'messages/protocolos');if(vivo)mostrar(h)}
        }
      }catch(e){if(vivo){ler(undefined);mostrar([]);avisar((e as Error).message)}}
    };
    mostrar([]);carregar();const t=setInterval(carregar,online?25000:4500);return ()=>{vivo=false;clearInterval(t)};
  },[contexto,autorizado,aba,filtro,versao,online]);
  useEffect(()=>{fim.current?.scrollIntoView({block:'nearest'})},[id,msgs.length]);
  const [alerta,alertar]=useState('')
  const anterior=useRef<Dados|undefined>(undefined)
  const ultimaDigitacao=useRef({contexto:'',quando:0})
  useEffect(()=>{
    const antes=anterior.current
    anterior.current=d
    if(!antes||!d||antes.eu!==d.eu)return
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
  function selecionar(x:string){resumir('');ler(undefined);abrir(x);trocar('');anotar(false);avisar('');mostrar([])}
  async function enviar(destino:string,body:object,fechar=false){
    if(ocupado)return;
    ocupar(true);avisar('');
    try{
      const vinculado=destino===conversa||destino.startsWith(url)||destino===base+id+'/estado';
      const j=await api(destino,vinculado?{...body,protocolo:c?.protocolo??null}:body);
      if(destino===url+'attachment')chooseUpload(undefined)
      if(destino===base+'contato'){buscar('');selecionar(j.id)}
      if(j.sent===false||j.sentViaWhatsApp===false||j.wa?.sent===false)avisar(j.wa?.reason||j.reason||'Registrado localmente. Entrega no WhatsApp não confirmada.');
      if(destino===url+'send'||destino===url+'notas')editar(r=>({...r,[chave]:''}));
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
  if(!d)return <div className="op">{erro||'Abrindo atendimentos…'}{erro&&<button onClick={sair}>Sair</button>}</div>;
  const painel=aba||(!c?(supervisor?'Monitoramento':'Meus atendimentos'):'');
  const baseLista=painel==='Fila'?fila:painel==='Pendentes'?pendentes:painel==='Contatos'?lista:painel==='Monitoramento'?ativas.filter(a=>!monitorId||a.atendente_id===monitorId):status==='pending'?pendentes.filter(x=>x.atendente_id===d.eu):minhas;
  const linhas=baseLista.filter(x=>status==='all'||(status==='unread'&&x.naoLidas)||(status==='late'&&x.sla?.late)||
    (status==='waiting'&&x.ultimo==='client'&&!x.finalizada_em)||(status==='pending'&&x.pendente))
    .sort((a,b)=>(sort==='oldest'?1:-1)*((Date.parse(a.last_message_at)||0)-(Date.parse(b.last_message_at)||0)))
  const opcoes=(s:string)=>{if(s==='Fila'||s==='Pendentes')situacao('all');trocar(aba===s?'':s);mostrar([]);avisar('')};
  const manage=supervisor&&['Agentes','Perfis'].includes(aba)
  const sidebar=supervisor&&<aside className="nx-super-menu">
    <div className="nx-brand"><NexoLogo size={24}/></div>
    <AdminMenu company="Supervisão" supervision={{Fila:fila.length,Pendentes:pendentes.length}} tab={painel||'Monitoramento'}
     go={item=>{if(item!==painel){abrir('');opcoes(item)}}}/>
    <button className="nx-logout" onClick={sair}><LogOut size={16}/>Sair</button>
  </aside>
  return <div className={supervisor?'nx-super':'nx-agent'}>{sidebar}{manage?<AgentDesk key={aba} page={aba==='Agentes'?'directory':'profiles'} supervised open={()=>{}}/>:<main className="op">
    <header><button onClick={()=>selecionar('')}><NexoLogo size={20}/><i className={online?'op-live ativo':'op-live'} title={online?'Tempo real':'Atualização periódica'}/> {supervisor?'Supervisor':'Agente'}</button>
      {!supervisor&&<>
      <button aria-pressed={aba==='Contatos'} onClick={()=>opcoes('Contatos')}><Users/> Contatos</button>
      <button aria-pressed={aba==='Equipe'} onClick={()=>opcoes('Equipe')}><MessageCircle/> Equipe</button>
      <button aria-pressed={aba==='Agendamentos'} onClick={()=>opcoes('Agendamentos')}><Calendar/> Agenda</button>
      <button className="op-right" aria-pressed={aba==='Fila'} onClick={()=>opcoes('Fila')}><Clock/> Fila {fila.length}</button>
      <button aria-pressed={aba==='Pendentes'} onClick={()=>opcoes('Pendentes')}><Hourglass/> Pendentes {pendentes.length}</button>
      </>}
      <button onClick={()=>enviar(base+'presenca',{disponivel:!d.disponivel})}><i className={d.disponivel?'op-live ativo':'op-live'}/> {nome} · {d.disponivel?'Disponível':'Ausente'}</button>
      <button title="Sair" onClick={sair}><LogOut/></button>
    </header>
    {d.rules?.onDuty===false&&<div className="op-off">Fora do turno · Você pode concluir atendimentos já iniciados.</div>}
    {alerta&&<div className="op-alerta" role="status">{alerta}</div>}
    <section className={c&&!supervisor&&!aba?"op-body nx-thread":"op-body"}>
      {painel!=='Disparos'&&painel!=='Indicadores'&&<><div className="op-search">{c&&!aba&&<button className="op-back" onClick={()=>selecionar('')}><ArrowLeft/>Voltar à lista</button>}<Search/><input placeholder="Buscar cliente, telefone ou protocolo" value={q} onChange={e=>buscar(e.target.value)}/>
        <select aria-label="Serviço" value={servico} onChange={e=>{monitorar('');filtrar(e.target.value);selecionar('')}}>
          <option value="">Todos os serviços</option>{d.setores.map(s=><option key={s.id} value={s.id}>{s.nome}</option>)}
        </select></div>
      {c&&!aba&&minhas.length>0&&<nav aria-label="Alternar atendimento">{minhas.map(x=><button key={x.id} aria-pressed={x.id===id} onClick={()=>selecionar(x.id)}>
        <b><Initials name={x.name||x.phone}/>{x.name||x.phone} {!!x.naoLidas&&<em className="op-count">{x.naoLidas}</em>}</b><span><Channel name={x.canal||(x.linha?'WhatsApp':'Canal não identificado')}/>{x.linha&&x.linha+' · '}{x.ultimo==='client'?'Aguardando resposta':x.canal||'Atendimento'}</span>
        <small>Atendimento {tempo(x.atendente_em||x.aberto_em)}</small>{x.sla&&<strong className={x.sla.late?'sla-late':''}>SLA {x.sla.minutes}/{x.sla.target} min</strong>}<small>Última mensagem {tempo(x.last_message_at)}</small>
      </button>)}</nav>}</>}
      {erro&&<p role="alert">{erro}</p>}
      {!d.setores.length?<p>Nenhum serviço vinculado. Solicite o vínculo ao administrador.</p>:
      ['Meus atendimentos','Monitoramento','Contatos','Fila','Pendentes'].includes(painel)?<div className="op-scroll op-list">
        <h2>{painel} <span className="op-count">{linhas.length}</span></h2>
        <InboxViews criteria={{status,sort,service:servico}} services={d.setores.map(s=>s.id)} apply={v=>{
          if(v.service!==servico)monitorar('')
          situacao(v.status);ordenar(v.sort);filtrar(v.service)
          if(v.status==='all'&&!v.service&&v.sort==='newest'){buscar('');monitorar('')}
        }}/>
        {painel==='Contatos'&&d.rules?.onDuty!==false&&d.rules?.outbound!==0&&<details><summary>Novo atendimento</summary>
          <form onSubmit={e=>{e.preventDefault();enviar(base+'contato',Object.fromEntries(new FormData(e.currentTarget)))}}>
            <input required name="nome" placeholder="Nome do contato"/><input required name="telefone" placeholder="Telefone com DDD"/>
            <select name="setor" defaultValue={filtro}>{d.setores.filter(s=>s.active!==false).map(s=><option key={s.id} value={s.id}>{s.nome}</option>)}</select>
            <button disabled={ocupado}>Cadastrar e abrir</button>
          </form></details>}
        {['Monitoramento','Meus atendimentos'].includes(painel)&&d.indicadores.filter(i=>!servico||i.setor_id===servico).map(i=><p className="op-metric" key={i.setor_id}>{d.setores.find(s=>s.id===i.setor_id)?.nome} · {i.encerrados} encerrados hoje · Duração média {i.tma==null?'—':i.tma+'s'} · Primeira resposta humana {i.primeira===null?'—':i.primeira+'s'}</p>)}
        {painel==='Monitoramento'&&<>{linhas.some(x=>x.sla?.alert)&&<p role="alert">Sem primeira resposta acima do limite de alerta · {linhas.filter(x=>x.sla?.alert).length}</p>}<div className="it-tools"><label>Agente <select value={monitorId} onChange={e=>monitorar(e.target.value)}><option value="">Todos os agentes</option>{d.equipe.filter(a=>a.perfil==='agente'&&d.setores.some(s=>(!servico||s.id===servico)&&s.membros.includes(a.id))).map(a=><option key={a.id} value={a.id}>{a.nome} · {a.online?'Online':'Offline'} · {ativas.filter(c=>c.atendente_id===a.id).length} abertos</option>)}</select></label></div><table><thead><tr><th>Serviço</th><th>Na fila</th><th>Em atendimento</th><th>Pendentes</th><th>Equipe disponível</th></tr></thead><tbody>
          {d.setores.filter(s=>!servico||s.id===servico).map(s=><tr key={s.id}><td>{s.nome}</td><td>{fila.filter(x=>x.setor_id===s.id).length}</td><td>{ativas.filter(x=>x.setor_id===s.id&&x.atendente_id&&!x.pendente).length}</td><td>{pendentes.filter(x=>x.setor_id===s.id).length}</td><td>{d.equipe.filter(a=>s.membros.includes(a.id)&&a.perfil==='agente'&&a.online).map(a=>a.nome).join(', ')||'—'}</td></tr>)}
        </tbody></table><h2>Conversas</h2></>}
        {!!linhas.length&&<div className="op-columns"><span>Cliente</span><span>Serviço</span><span>Responsável ou situação</span><span>Protocolo e última interação</span></div>}
        {linhas.map(x=><button key={x.id} className="op-row" onClick={()=>selecionar(x.id)}><b><Initials name={x.name||x.phone}/><Channel name={x.canal||(x.linha?'WhatsApp':'Canal não identificado')}/>{x.name||x.phone}{x.linha&&' · '+x.linha} {!!x.naoLidas&&<em className="op-count" aria-label={x.naoLidas+' não lidas'}>{x.naoLidas}</em>}</b><span>{d.setores.find(s=>s.id===x.setor_id)?.nome}</span><span>{x.digitando?'Digitando…':x.finalizada_em?'Finalizado':!x.protocolo?'Carteira':x.pendente?'Pendente':x.atendente_nome||'Na fila'}</span><small>{x.protocolo?numberOf(x.protocolo)+' · '+tempo(x.last_message_at):x.phone.startsWith('social:')?x.canal:x.phone}{x.sla&&<strong className={x.sla.late?'sla-late':''}> · {x.sla.alert?'Alerta · ':''}SLA {x.sla.minutes}/{x.sla.target} min</strong>}</small></button>)}
        {!linhas.length&&<EmptyPanel icon={Inbox} title="Nenhuma conversa nesta seleção">{q||status!=='all'||servico||monitorId?'Altere os filtros ou limpe a busca.':'Novos atendimentos aparecerão aqui automaticamente.'}</EmptyPanel>}
      </div>:painel==='Equipe'?<div className="op-scroll"><h2>Chat do serviço · {d.setores.find(s=>s.id===filtro)?.nome}</h2>
        {!itens.length&&<EmptyPanel icon={MessageCircle} title="Conversa interna">Envie uma mensagem para a equipe deste serviço.</EmptyPanel>}
        {itens.map(m=><p key={m.id}><b>{m.nome}</b> {m.texto}</p>)}
        <form key={filtro} onSubmit={e=>{e.preventDefault();const f=e.currentTarget;enviar(base+'equipe?setor='+encodeURIComponent(filtro),{texto:new FormData(f).get('texto')});f.reset()}}><input name="texto" required placeholder="Mensagem interna"/><button>Enviar à equipe</button></form></div>:
      painel==='Agendamentos'?<div className="op-scroll"><h2>Meus agendamentos</h2>{!d.envios.length&&<EmptyPanel icon={Calendar} title="Nenhum envio agendado">Os envios agendados aparecerão aqui.</EmptyPanel>}{d.envios.map((e,i)=><p key={i}>{data(e.data)} · {e.modelo} · {e.total} · {e.status} {e.status==='agendado'&&e.id.startsWith('utility_')&&<button onClick={()=>confirm('Cancelar este envio?')&&enviar(base+'agendamentos/'+e.id+'/cancelar',{})}>Cancelar</button>}</p>)}</div>:
      painel==='Indicadores'&&supervisor?<Insights/>:
      painel==='Disparos'&&supervisor?<Campaigns/>:
      painel==='Agendar HSM'&&c?<form className="op-scroll" onSubmit={e=>{
        e.preventDefault()
        const f=new FormData(e.currentTarget)
        if(confirm('Agendar mensagem de utilidade para este contato?'))enviar(base+'campanha',{setor:c.setor_id,modelo:f.get('modelo'),data:new Date(String(f.get('data'))).toISOString(),ids:[id]})
      }}><h2>Agendar HSM · {c.name}</h2>
      <select required name="modelo" aria-label="Modelo de utilidade" defaultValue=""><option disabled value="">Selecione um modelo aprovado</option>{(d.utilities?.[c.wa_numero_id||'']||[]).map(model=><option key={model}>{model}</option>)}</select>{!d.utilities?.[c.wa_numero_id||'']?.length&&<p>Sincronize os modelos de utilidade em português sem variáveis no menu Meta.</p>}<input name="data" type="datetime-local" required/><button disabled={ocupado}>Agendar</button></form>:
      c&&<>
        <div className="op-info"><span><Channel name={c.canal||(c.linha?'WhatsApp':'Canal não identificado')}/>Cliente <b>{c.name}</b></span>{c.phone.startsWith('social:')?<span>Canal <b>{c.canal}</b></span>:<span>Telefone <b>{c.phone}</b></span>}{c.linha&&<span>Linha <b>{c.linha}</b></span>}<span>Serviço <b>{setor?.nome}</b></span><span>Protocolo <b>{numberOf(c.protocolo||'—')}</b></span><span>Agente <b>{c.atendente_nome||(c.protocolo?'Na fila':'Carteira')}</b></span><span>Classificação <b>{c.classificacao||'—'}</b></span><span>Categoria <b>{c.categoria||'—'}</b></span></div>
        <div className="op-scroll">
        {!autorizado?<p>{c.protocolo?'Assuma o atendimento para consultar as mensagens.':'Inicie o atendimento para acessar a conversa.'}</p>:aba==='Ficha'&&(meu||supervisor)?<ConversationFile id={id} key={id}/>:aba==='Histórico'?itens.map(p=><p key={p.id}>{numberOf(p.id)} · {data(p.aberto_em)} · {p.resultado||'Aberto'}</p>):msgs.map(m=><article key={m.id} className={m.sender}><small>{m.sender==='client'?c.name:m.agent_name||m.sender} · {data(m.created_at)}{m.entrega&&' · '+m.entrega}{m.falha&&' · '+m.falha}{!m.entrega&&m.sender!=='client'&&(m.meta?.sent===false||m.meta?.wa?.sent===false)&&' · '+(m.meta?.state==='queued'?'Na fila de envio':m.meta?.reason||m.meta?.wa?.reason||'Envio não confirmado')}</small>{m.body}
          {m.meta?.fileUrl?.startsWith('/api/media/')&&<a href={m.meta.fileUrl} download={m.meta.fileName}>Baixar {m.meta.fileName}</a>}
          {m.meta?.audioUrl?.startsWith('/api/media/')&&<audio controls preload="none" src={m.meta.audioUrl}/>}
          {m.meta?.videoUrl?.startsWith('/api/media/')&&<video controls preload="metadata" style={{maxWidth:'100%'}} src={m.meta.videoUrl}/>}
          {(m.meta?.imageUrl?.startsWith('/api/media/')||m.meta?.imageUrl?.startsWith('data:image/'))&&<img loading="lazy" src={m.meta.imageUrl} alt="Anexo"/>}
          {!!setor?.recipients?.length&&(m.meta?.fileUrl||m.meta?.imageUrl||m.meta?.audioUrl)&&<button type="button" title="Baixar o rascunho com o anexo e os destinatários do serviço para revisar no Outlook" onClick={()=>void prepararEmail(setor.recipients!,numberOf(c.protocolo||''),m.meta?.fileUrl||m.meta?.imageUrl||m.meta?.audioUrl||'').catch(e=>avisar(e.message))}>Preparar e-mail com anexo</button>}
          {m.meta?.audioUrl&&/^\/api\/(audio|media)\//.test(m.meta.audioUrl)&&<audio controls src={m.meta.audioUrl}/>}</article>)}<div ref={fim}/></div>
        {suggestedEnd&&meu&&!c.finalizada_em&&d.rules?.finish!==false&&aba!=='Finalizar'&&<div className="it-tools">A última mensagem indica encerramento.<button onClick={()=>opcoes('Finalizar')}>Classificar e finalizar</button></div>}
        {aba==='Transferir'&&<div>{setor?.direct!==false&&<select value="" aria-label="Transferir para agente" onChange={e=>enviar(conversa,{acao:'transferir',userId:e.target.value},true)}><option value="" disabled>Transferir para agente</option>{d.equipe.filter(a=>a.perfil!=='supervisor'&&setor?.membros.includes(a.id)&&a.id!==c.atendente_id).map(a=><option key={a.id} value={a.id}>{a.nome}</option>)}</select>}
        <input maxLength={500} placeholder="Resumo para o destino (opcional)" aria-label="Resumo para o serviço de destino" value={resumo} onChange={e=>resumir(e.target.value)}/> <select value="" aria-label="Transferir serviço" onChange={e=>enviar(conversa,{acao:'setor',setorId:e.target.value,resumo},true)}><option value="" disabled>Transferir serviço</option>{d.setores.filter(s=>s.id!==c.setor_id&&(!setor?.destinations?.length||setor.destinations.includes(s.id))).map(s=><option key={s.id} value={s.id}>{s.nome}</option>)}</select></div>}
        {aba==='Classificar'&&<form onSubmit={e=>{e.preventDefault();enviar(base+id+'/estado',{...Object.fromEntries(new FormData(e.currentTarget)),pendente:c.pendente})}}><datalist id="lm-classes">{d.classes?.map(v=><option key={v} value={v}/>)}</datalist><datalist id="lm-categories">{d.categories?.map(v=><option key={v} value={v}/>)}</datalist><select name="contatoClasse"><option value="">Manter classificação do contato</option>{d.contactClasses?.map(x=><option key={x}>{x}</option>)}</select><input list="lm-classes" name="classificacao" placeholder="Classificação" defaultValue={c.classificacao}/><input list="lm-categories" name="categoria" placeholder="Categoria" defaultValue={c.categoria}/><button>Salvar</button></form>}
        {c.digitando&&<small role="status">{c.atendente_nome} está digitando…</small>}
        {meu&&fechada&&c.protocolo&&<small>Janela de 24 horas fechada. {c.provedor==='meta'&&d.rules?.hsm!==false?'Use Agendar HSM para enviar um modelo aprovado.':'Aguarde uma nova mensagem do cliente.'}</small>}
        {meu&&!c.finalizada_em&&!c.pendente&&<form className="op-compose" onSubmit={e=>{e.preventDefault();if(attachment){sendAttachment(attachment);return}enviar(url+(nota?'notas':'send'),nota?{texto:rascunhos[chave]}:{text:rascunhos[chave],mode:'human'})}}>
          {!nota&&!!d.replies?.length&&<select style={{maxWidth:'30%'}} aria-label="Mensagens pré-definidas" value="" onChange={e=>editar({...rascunhos,[chave]:[rascunhos[chave],e.target.value.replaceAll('{nome}',c.name?.split(' ')[0]||'')].filter(Boolean).join('\n').slice(0,4000)})}><option value="">Respostas rápidas</option>{d.replies.map(x=><option key={x}>{x}</option>)}</select>}
          {attachment&&<div role="status" className="nx-attachment"><Paperclip size={16}/><strong>{attachment.name}</strong><span>{Math.ceil(attachment.size/1024)} KB</span><button type="button" disabled={ocupado} onClick={()=>chooseUpload(undefined)}>Remover</button></div>}
          {!attachment&&<textarea maxLength={4000} placeholder={nota?'Nota interna · somente equipe':'Escreva uma mensagem'} value={rascunhos[chave]||''} onChange={e=>digitar(e.target.value)}/>}
          <div><button type="button" onClick={()=>anotar(!nota)}>{nota?'Voltar à conversa':'Nota interna'}</button>
          {!nota&&!fechada&&<label title="Até 5 MB · JPG, PNG, PDF, MP3, OGG, M4A ou MP4"><Paperclip/> {attachment?'Trocar':'Anexar'}<input type="file" disabled={ocupado} hidden accept=".jpg,.jpeg,.png,.pdf,.mp3,.ogg,.m4a,.mp4" onChange={e=>{attach(e.target.files?.[0]);e.target.value=''}}/></label>}
          <button disabled={ocupado||(!nota&&fechada)||(!attachment&&!rascunhos[chave]?.trim())}><Send/>{nota?'Salvar nota':attachment?'Enviar anexo':'Enviar'}</button></div></form>}
        {aba==='Finalizar'&&!c.finalizada_em&&(supervisor||(meu&&d.rules?.finish!==false))&&<form key={c.protocolo} className="it-tools" onSubmit={e=>{e.preventDefault();enviar(conversa,{acao:'finalizar',...Object.fromEntries(new FormData(e.currentTarget))},true)}}>
 <strong>{c.respondeu?'Encerrar atendimento':'Sem resposta humana'}</strong>
 <select name="categoria" required defaultValue={c.categoria||''}><option value="">Categoria</option>{d.categories?.map(v=><option key={v}>{v}</option>)}</select>
 <select name="classificacao" required defaultValue={c.classificacao||''}><option value="">Classificação do atendimento</option>{d.classes?.map(v=><option key={v}>{v}</option>)}</select>
 <select name="contatoClasse"><option value="">Manter classificação do contato</option>{d.contactClasses?.map(v=><option key={v}>{v}</option>)}</select>
 {setor?.questions?.split('\n').filter(Boolean).map((question,i)=><label key={i}>{question}<input required maxLength={500} name={'answer'+i}/></label>)}
 <input required={setor?.requireNote} name="observacao" placeholder={setor?.requireNote?'Observação obrigatória':'Observação'} maxLength={1000}/>
 <select name="resultado"><option value="resolvido">Resolvido</option><option value="encerrado">Sem resolução confirmada</option></select>
 <button disabled={ocupado}>Confirmar encerramento</button></form>}
        <footer>{(meu||supervisor)&&<button aria-pressed={aba==='Ficha'} onClick={()=>opcoes('Ficha')}><Users/> {aba==='Ficha'?'Voltar à conversa':'Ficha do cliente'}</button>}{autorizado&&<button aria-pressed={aba==='Histórico'} onClick={()=>opcoes('Histórico')}><History/> Histórico</button>}
        {!c.finalizada_em&&<>{!c.atendente_id&&d.rules?.onDuty!==false&&(c.protocolo?d.rules?.pickup!==false:d.rules?.outbound!==0)&&<button onClick={()=>enviar(conversa,{acao:'assumir'})}>{c.protocolo?'Assumir':'Iniciar atendimento'}</button>}
        {c.protocolo&&(supervisor||(meu&&d.rules?.transfer!==false))&&<button aria-pressed={aba==='Transferir'} onClick={()=>opcoes('Transferir')}><ArrowRightLeft/> Transferir</button>}
        {meu&&<><button onClick={()=>enviar(base+id+'/estado',{...c,pendente:!c.pendente},!c.pendente)}><Hourglass/>{c.pendente?'Retomar':'Pendência'}</button>
        <button aria-pressed={aba==='Classificar'} onClick={()=>opcoes('Classificar')}><Tag/> Classificar</button>
        {c.provedor==='meta'&&d.rules?.hsm!==false&&<button aria-pressed={aba==='Agendar HSM'} onClick={()=>opcoes('Agendar HSM')}><Calendar/> Agendar HSM</button>}
        <button onClick={()=>confirm('Retomar respostas automáticas?')&&enviar(url+'automation',{paused:false})}><Bot/> Automático</button>
        <button onClick={()=>enviar(conversa,{acao:'liberar'},true)}>Devolver à fila</button></>}
        {c.protocolo&&(supervisor||(meu&&d.rules?.finish!==false))&&<button className="op-end" onClick={()=>opcoes('Finalizar')}><Power/> Finalizar</button>}</>}
        </footer>
      </>}
    </section>
  </main>}</div>
}
