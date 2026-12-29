import {useEffect,useState} from 'react'
import {Briefcase,Plus,Download,Search,RotateCcw,Eye,Pencil,Trash2,ArrowLeft,Settings2,Clock,Network,Bot,Plug,Users,UserRound,Building2,Check,MessagesSquare} from 'lucide-react'
import {IconAction,DeskHeading,Initials} from './WorkspaceParts'
import {csv} from './AdminReports'
import './services.css'

const defaults={
 id:'',nome:'',ordem:0,criado_em:'',updated:'',description:'',code:'',closing:'',shift:'',questions:'',ai:'',
 targets:[] as string[],membros:[] as string[],recipients:[] as string[],synonyms:[] as string[],
 target:5,alert:10,mode:'load',closePending:0,closeQueue:0,pendingMinutes:0,resume:'keep',
 active:false,balance:false,transfer:false,direct:false,survey:false,note:false,fixed:false,withinHours:false,closeAtEnd:false
}
type Service=typeof defaults
type Data={
 queueStats?:Record<string,{waiting:number,pending:number,late:number,alerts:number}>
 unit:string;channels:{name:string,type:string}[];bots:{id:string,name:string}[]
 distribution:{batchSize?:number,ligada:boolean,limite:number,voltaParaQuem:boolean}
 closing:{ligada:boolean,texto:string}
 rows:Service[];members:{id:string,nome:string,role:string|null}[]
 groups:{id:string,name:string,slots:{days:number[],start:string,end:string}[],exceptions:string[]}[]
}
const tabs=[['Serviço',Briefcase],['Filas e SLA',Clock],['Transferências',Network],['Encerramento',MessagesSquare],['IA',Bot],['Dados externos',Plug],['Agentes',Users],['Usuários',UserRound],['Contas',Building2]] as const
type Tab=typeof tabs[number][0]
const path='/api/admin/agents/services'
const norm=(s:string)=>s.normalize('NFD').replace(/[\u0300-\u036f]/g,'').toLowerCase().trim()
const date=(s:string)=>new Date(s).toLocaleString('pt-BR',{timeZone:'America/Belem',dateStyle:'short',timeStyle:'short'})
const lines=(s:string)=>[...new Set(s.split(/[\n;,]/).map(v=>v.trim()).filter(Boolean))]
const toggle=(items:string[],key:string)=>items.includes(key)?items.filter(x=>x!==key):[...items,key]
const modified=(s:Service,base:Service)=>s.closeAtEnd!==base.closeAtEnd&&s.closeAtEnd||
 (s.closePending!==base.closePending&&s.closePending>0)||(s.closeQueue!==base.closeQueue&&s.closeQueue>0)
async function request(url:string,method='GET',body?:unknown){
 const res=await fetch(url,{method,cache:'no-store',headers:body?{'Content-Type':'application/json'}:undefined,body:body?JSON.stringify(body):undefined})
 const result=await res.json().catch(()=>null)
 if(!res.ok||!result)throw Error(result?.error||'Não foi possível concluir a operação. Atualize a lista.')
 return result
}

export function Services({company}:{company?:string}){
 const [data,set]=useState<Data>(),[q,search]=useState(''),[filter,status]=useState('all')
 const [current,select]=useState<Service>(),[view,inspect]=useState(false),[removing,remove]=useState<Service>()
 const [notice,notify]=useState(''),[error,warn]=useState(''),[version,refresh]=useState(0),[busy,lock]=useState(false)
 const [settings,preferences]=useState(false)
 const account=company||'Conta atual'
 useEffect(()=>{
  let live=true
  request(path).then((d:Data)=>{if(live)set({...d,rows:d.rows.map(r=>({...defaults,...r}))})})
   .catch(e=>{if(live)warn(e.message)})
  return ()=>{live=false}
 },[version])
 function back(){select(undefined);remove(undefined);preferences(false);warn('');notify('')}
 function start(s:Service,preview=false){back();select(s);inspect(preview)}
 async function commit(url:string,method:string,body:unknown,message:string){
  if(busy)return
  lock(true);warn('')
  try{
   await request(url,method,body)
   back();notify(message);set(undefined);refresh(n=>n+1)
  }catch(e){warn((e as Error).message)}finally{lock(false)}
 }
 useEffect(()=>{
  if(current||settings||removing)return
  const timer=setInterval(()=>{if(!document.hidden)refresh(v=>v+1)},30000)
  return ()=>clearInterval(timer)
 },[current,settings,removing])
 const rows=(data?.rows||[]).filter(s=>(filter==='all'||s.active===(filter==='on'))&&norm([s.nome,s.ordem,s.code].join(' ')).includes(norm(q))).sort((a,b)=>b.ordem-a.ordem)
 const list=rows.map(s=>({Código:s.ordem||'',Fila:data?.queueStats?.[s.id]?.waiting??0,Pendentes:data?.queueStats?.[s.id]?.pending??0,'SLA vencido':data?.queueStats?.[s.id]?.late??0,Serviço:s.nome,Ativo:s.active?'Sim':'Não',Cadastro:s.criado_em,'SLA (min)':s.target,'Alerta (min)':s.alert,Grupo:data?.groups.find(g=>g.id===s.shift)?.name||'Conta',Membros:s.membros.length,'Código externo':s.code,Conta:account}))
 const title=current?(view?'Detalhes do serviço':current.id?'Editar serviço':'Novo serviço'):settings?'Regras da conta':'Serviços'
 return <div className="it-desk nx-services"><section>
 <DeskHeading icon={Briefcase} title={title} hint={[account,current?.id&&current.nome].filter(Boolean).join(' · ')}>
 {current||settings?<><button disabled={busy} onClick={back}><ArrowLeft size={15}/>Voltar</button>
 {view&&current&&<button className="primary" onClick={()=>inspect(false)}><Pencil size={15}/>Editar</button>}</>:
 <><button disabled={!data||busy} onClick={()=>{back();preferences(true)}}><Settings2 size={16}/>Regras da conta</button>
 <IconAction icon={Download} label="Exportar CSV" disabled={!rows.length} onClick={()=>csv(list,Object.keys(list[0]),'Serviços')}/>
 <button className="primary" disabled={!data||busy} onClick={()=>start(defaults)}><Plus size={16}/>Adicionar serviço</button></>}
 </DeskHeading>
 {notice&&<p role="status">{notice}</p>}{error&&<p role="alert">{error}</p>}
 {!data?error?<button onClick={()=>{warn('');refresh(v=>v+1)}}>Recarregar</button>:<p>Carregando serviços…</p>:
 settings?<AccountRules data={data} busy={busy} save={(route,body)=>commit('/api/conversas/'+route,'PATCH',{...body,unit:data.unit},'Regras da conta atualizadas.')}/>:
 current?<Editor key={current.id+String(view)} initial={current} data={data} company={account} readOnly={view} busy={busy} cancel={back}
 save={form=>commit(path,'POST',{...form,unit:data.unit,previousMembers:[...current.membros].sort()},'Serviço salvo.')}/>:
 <>
 <div className="it-tools"><Search size={16}/><input aria-label="Pesquisar serviços" type="search" placeholder="Nome ou código" value={q} onChange={e=>search(e.target.value)}/>
 <select aria-label="Situação" value={filter} onChange={e=>status(e.target.value)}><option value="all">Todos os serviços</option><option value="on">Ativos</option><option value="off">Inativos</option></select>
 <button title="Limpar filtros" aria-label="Limpar filtros" onClick={()=>{search('');status('all')}}><RotateCcw size={15}/></button>
 <button type="button" onClick={()=>refresh(v=>v+1)}>Atualizar fila</button>
 <span>{rows.length} de {data.rows.length} · Distribuição automática {data.distribution.ligada?'ativa':'desativada'}</span></div>
 {removing&&<div className="it-tools nx-confirm"><strong>Excluir {removing.nome}?</strong> Essa ação é permanente.
 <button disabled={busy} onClick={()=>remove(undefined)}>Cancelar</button>
 <button disabled={busy} className="danger" onClick={()=>commit(path+'/'+encodeURIComponent(removing.id)+'?unit='+encodeURIComponent(data.unit),'DELETE',undefined,'Serviço excluído.')}>Confirmar exclusão</button></div>}
 <div className="it-table"><table><thead><tr>{['Ações','Cód.','Serviço','Situação','Grupo de horário','Fila','Pendentes','SLA','Membros','Data de cadastro'].map(k=><th key={k}>{k}</th>)}</tr></thead>
 <tbody>{rows.map(s=><tr key={s.id}><td><div className="it-actions">
 <button title="Visualizar" aria-label={'Ver '+s.nome} onClick={()=>start(s,true)}><Eye size={16}/></button>
 <button title="Editar" aria-label={'Editar '+s.nome} onClick={()=>start(s)}><Pencil size={15}/></button>
 <button disabled={busy} title="Excluir" aria-label={'Excluir '+s.nome} onClick={()=>{warn('');remove(s)}}><Trash2 size={15}/></button></div></td>
 <td>{s.ordem||'—'}</td><td><strong>{s.nome}</strong></td><td><span className={s.active?'online':'it-badge'}>{s.active?'Ativo':'Inativo'}</span></td>
 <td>{data.groups.find(g=>g.id===s.shift)?.name||'Conta'}</td><td>{data.queueStats?.[s.id]?.waiting??0}</td><td>{data.queueStats?.[s.id]?.pending??0}</td><td>{s.target} min
 <small className={(data.queueStats?.[s.id]?.late??0)>0?'nx-breach':''}>{data.queueStats?.[s.id]?.late??0} em atraso · {data.queueStats?.[s.id]?.alerts??0} alertas</small></td><td>{s.membros.length}</td><td>{date(s.criado_em)}</td></tr>)}</tbody></table>
 {!rows.length&&<p>{data.rows.length?'Nenhum serviço corresponde aos filtros.':'Adicione o primeiro serviço desta conta.'}</p>}</div></>}
 </section></div>
}

type AccountProps={data:Data,busy:boolean,save:(route:string,body:object)=>void}
function AccountRules({data,busy,save}:AccountProps){
 const [tab,go]=useState<'distribuicao'|'encerramento'>('distribuicao')
 const [d,change]=useState(data.distribution),[c,set]=useState(data.closing)
 return <><div className="nx-tabs">{(['distribuicao','encerramento'] as const).map(k=><button key={k} aria-pressed={tab===k} onClick={()=>go(k)}>{k==='distribuicao'?<Network size={16}/>:<MessagesSquare size={16}/>}{k==='distribuicao'?'Distribuição':'Encerramento'}</button>)}</div>
 <form className="nx-form" onSubmit={e=>{e.preventDefault();save(tab,tab==='distribuicao'?d:c)}}>
 {tab==='distribuicao'?<>
 <label><input type="checkbox" checked={d.ligada} onChange={e=>change({...d,ligada:e.target.checked})}/>Distribuir automaticamente para agentes disponíveis</label>
 <label><input type="checkbox" checked={d.voltaParaQuem} onChange={e=>change({...d,voltaParaQuem:e.target.checked})}/>Priorizar o último atendente</label>
 <label>Atendimentos avaliados por ciclo<input type="number" min={1} max={100} required value={d.batchSize??25} onChange={e=>change({...d,batchSize:+e.target.value})}/><small>Limita o trabalho em cada execução. A fila continua no próximo ciclo.</small></label>
 <label>Limite geral por agente<input type="number" min={0} max={99} required value={d.limite} onChange={e=>change({...d,limite:+e.target.value})}/><small>Zero remove o limite geral. O limite do perfil continua valendo.</small></label>
 </>:<>
 <label className="wide"><input type="checkbox" checked={c.ligada} onChange={e=>set({...c,ligada:e.target.checked})}/>Enviar mensagem ao finalizar manualmente</label>
 <label className="wide">Mensagem padrão<textarea maxLength={1000} rows={4} value={c.texto} onChange={e=>set({...c,texto:e.target.value})}/></label></>}
 <div className="nx-save"><button className="primary" disabled={busy}>Salvar {tab==='distribuicao'?'distribuição':'encerramento'}</button></div>
 </form></>
}
type EditorProps={data:Data,initial:Service,readOnly:boolean,busy:boolean,company:string,cancel:()=>void,save:(s:Service)=>void}
function Editor({data,initial,readOnly,busy,company,cancel,save}:EditorProps){
 const [form,edit]=useState(initial),[tab,go]=useState<Tab>('Serviço'),[query,search]=useState('')
 const [emails,setEmails]=useState(initial.recipients.join('; ')),[words,setWords]=useState(initial.synonyms.join('\n'))
 const [problem,warn]=useState(''),[confirmed,confirm]=useState(false)
 const patch=(changes:Partial<Service>)=>{edit({...form,...changes});confirm(false);warn('')}
 const group=data.groups.find(g=>g.id===form.shift)
 const members=data.members.filter(m=>(tab==='Agentes'?m.role==='agente':m.role!=='agente')&&norm(m.nome).includes(norm(query)))
 function submit(){
  const fail=(t:Tab,error:string)=>{go(t);warn(error)}
  if(!form.nome.trim())return fail('Serviço','Informe o nome do serviço.')
  if((form.withinHours||form.closeAtEnd)&&!group)return fail('Serviço','Selecione o grupo de horário para estas regras.')
  if(form.alert<form.target||form.target<1||form.alert>1440)return fail('Filas e SLA','O alerta deve ser igual ou posterior ao SLA, até 1.440 minutos.')
  if([form.pendingMinutes,form.closeQueue,form.closePending,form.alert,form.target].some(n=>n<0||!Number.isInteger(n))||form.pendingMinutes>1440||Math.max(form.closeQueue,form.closePending)>43200)return fail('Filas e SLA','Confira os prazos. Use minutos inteiros dentro dos limites indicados.')
  if(modified(form,initial)&&!confirmed){confirm(true);return}
  save({...form,nome:form.nome.trim(),code:form.code.trim(),recipients:lines(emails),synonyms:lines(words)})
 }
 function flag(k:'active'|'survey'|'fixed'|'balance'|'closeAtEnd'|'direct'|'transfer'|'withinHours'|'note',title:string,hint=''){
  return <label><input type="checkbox" role="switch" checked={form[k]} onChange={e=>patch({[k]:e.target.checked})}/><span>{title}{hint&&<small>{hint}</small>}</span></label>
 }
 function duration(k:'closePending'|'closeQueue'|'pendingMinutes'|'alert'|'target',label:string){
  const sla=k==='target'||k==='alert'
  return <label>{label}<input type="number" min={sla?1:0} max={sla||k==='pendingMinutes'?1440:43200} required value={form[k]} onChange={e=>patch({[k]:Number(e.target.value)})}/></label>
 }
 return <>
 <div className="nx-tabs" role="tablist" aria-label="Configuração do serviço">{tabs.map(([k,Icon],i)=><button type="button" role="tab" aria-selected={tab===k} tabIndex={tab===k?0:-1} id={'svc-'+i} aria-controls="service-panel" key={k} onKeyDown={e=>{
 const i=tabs.findIndex(([name])=>name===k),n=tabs.length
 const index=({ArrowLeft:(i+n-1)%n,ArrowRight:(i+1)%n,Home:0,End:n-1} as Record<string,number>)[e.key]
 if(index===undefined)return
 e.preventDefault();const b=document.getElementById('svc-'+index);b?.click();b?.focus()
 }} onClick={()=>{go(k);search('')}}><Icon size={15}/>{k}</button>)}</div>
 {problem&&<p role="alert">{problem}</p>}
 <form id="service-panel" role="tabpanel" aria-labelledby={'svc-'+tabs.findIndex(([k])=>k===tab)} className="nx-form" onSubmit={e=>{e.preventDefault();if(!readOnly)submit()}}>
 <fieldset disabled={readOnly||busy} className="nx-fields">
 {tab==='Serviço'?<>
 <label>Nome do serviço<input required maxLength={80} placeholder="Ex. Comercial" value={form.nome} onChange={e=>patch({nome:e.target.value})}/></label>
 <label>Grupo de horário<select value={form.shift} onChange={e=>patch({shift:e.target.value})}><option value="">Horário da conta</option>{data.groups.map(g=><option key={g.id} value={g.id}>{g.name}</option>)}</select></label>
 {group&&<div className="wide nx-hours-summary">{group.slots.map((r,i)=><span key={i}>{r.days.map(d=>['Dom','Seg','Ter','Qua','Qui','Sex','Sáb'][d]).join(', ')} · {r.start} às {r.end}</span>)}<span>{group.exceptions.length} exceções · Fuso da unidade</span></div>}
 <label className="wide">Descrição<textarea rows={2} maxLength={2000} value={form.description} onChange={e=>patch({description:e.target.value})}/></label>
 <h3><Briefcase size={16}/>Disponibilidade</h3>
 {flag('active','Serviço ativo','Permite novas entradas e transferências.')}
 {flag('balance','Incluir na fila de balanceamento',data.distribution.ligada?'A distribuição da conta está ativa.':'Ative também a distribuição nas regras da conta.')}
 {flag('fixed','Respeitar carteira fixa','Aguarda o responsável pela carteira quando houver vínculo.')}
 {flag('survey','Permitir pesquisa de satisfação','Depende da pesquisa ativa na conta.')}
 </>:tab==='Filas e SLA'?<>
 <label>Distribuição<select value={form.mode} onChange={e=>patch({mode:e.target.value})}><option value="load">Menor carga</option><option value="rotate">Alternada</option></select></label>
 <label>Ao receber mensagem em uma pendência<select value={form.resume} onChange={e=>patch({resume:e.target.value})}>
 <option value="keep">Manter pendência</option><option value="agent">Retomar com o agente</option><option value="offline">Fila prioritária se o agente estiver offline</option><option value="queue">Sempre enviar à fila prioritária</option><option value="flow">Retornar ao Flow</option>
 </select>{form.resume==='flow'&&<small>O retorno usa o fluxo publicado do canal. Sem fluxo ativo, segue para a fila humana.</small>}</label>
 <h3><Clock size={16}/>Primeira resposta · minutos de expediente</h3>
 <small className="wide">A pendência impede distribuição. O SLA continua durante o expediente até a primeira resposta humana.</small>
 {duration('target','SLA de resposta')}{duration('alert','Exibir alerta após')}
 <h3><Settings2 size={16}/>Automação · minutos corridos</h3>
 <small className="wide">Use zero para desativar cada prazo. O tempo conta a partir da última atividade no protocolo.</small>
 {duration('pendingMinutes','Marcar pendência após resposta do agente')}
 {duration('closePending','Encerrar pendência por inatividade')}
 {duration('closeQueue','Encerrar espera na fila sem agente')}
 {flag('closeAtEnd','Encerrar fila ao terminar o expediente','Somente no fim do último turno do grupo.')}
 </>:tab==='Transferências'?<>
 {flag('transfer','Receber transferências de agentes')}
 {flag('direct','Permitir transferência direta a outro agente')}
 {flag('withinHours','Exibir como destino apenas no expediente do grupo')}
 <h3><Network size={16}/>Destinos permitidos</h3><small className="wide">Sem seleção, todos os destinos autorizados pelo perfil e horário ficam disponíveis.</small>
 {data.rows.filter(s=>s.id!==form.id).map(s=><label key={s.id}><input type="checkbox" checked={form.targets.includes(s.id)} onChange={()=>patch({targets:toggle(form.targets,s.id)})}/>{s.nome}{!s.active?' · Inativo':''}</label>)}
 </>:tab==='Encerramento'?<>
 {flag('note','Observação obrigatória')}
 <label className="wide">Frase de encerramento<textarea maxLength={500} rows={3} placeholder={data.closing.texto} value={form.closing} onChange={e=>patch({closing:e.target.value})}/><small>{data.closing.ligada?'Em branco, usa a mensagem da conta.':'O envio de encerramento está desligado nas regras da conta.'}</small></label>
 <label>Sinônimos de encerramento<textarea rows={4} value={words} placeholder={'Pode encerrar\nProblema resolvido'} onChange={e=>setWords(e.target.value)}/><small>Uma expressão por linha. Sugere a finalização ao agente, que confirma e classifica.</small></label>
 <label>Formulário de encerramento<textarea rows={4} maxLength={800} placeholder="Ex. Qual foi a solução oferecida?" value={form.questions} onChange={e=>patch({questions:e.target.value})}/><small>Uma pergunta obrigatória por linha. Deixe vazio para usar só a classificação.</small></label>
 </>:tab==='IA'?<>
 <label>Agente de IA<select value={form.ai} onChange={e=>patch({ai:e.target.value})}><option value="">Padrão da conta</option>{data.bots.map(b=><option key={b.id} value={b.id}>{b.name}</option>)}</select><small>Aplica-se quando a automação está habilitada na conversa.</small></label>
 </>:tab==='Dados externos'?<>
 <label>Código externo<input maxLength={80} value={form.code} onChange={e=>patch({code:e.target.value})}/><small>Identificador exclusivo nesta conta.</small></label>
 <label>E-mails para envio de arquivos<textarea rows={3} placeholder="equipe@empresa.com.br" value={emails} onChange={e=>setEmails(e.target.value)}/><small>Separe por ponto e vírgula. O agente prepara o e-mail e anexa os arquivos manualmente.</small></label>
 </>:tab==='Contas'?<>
 <h3>{company}</h3>
 <small className="wide">Este serviço pertence à conta ativa. Para cadastrar em outra empresa, abra a conta pelo menu lateral antes de iniciar o cadastro.</small>
 {data.channels.map((n,i)=><div key={i} className="nx-channel"><strong>{n.name}</strong><small>{n.type}</small></div>)}
 {!data.channels.length&&<p>Nenhum canal cadastrado nesta conta.</p>}
 </>:<>
 <h3>{tab} · {form.membros.filter(id=>data.members.some(m=>m.id===id&&(m.role==='agente')===(tab==='Agentes'))).length} vinculados</h3>
 <input className="wide" type="search" aria-label="Buscar por nome" placeholder="Buscar por nome" value={query} onChange={e=>search(e.target.value)}/>
 {members.map(m=><label key={m.id}><input type="checkbox" checked={form.membros.includes(m.id)} onChange={()=>patch({membros:toggle(form.membros,m.id)})}/><Initials name={m.nome}/><span>{m.nome}<small>{m.role==='supervisor'?'Supervisor':m.role==='agente'?'Agente':'Usuário'}</small></span></label>)}
 {!members.length&&<small>Nenhum registro encontrado.</small>}
 </>}
 </fieldset>
 {!readOnly&&<div className="nx-save">
 {confirmed&&<span role="alert">Os prazos de encerramento também afetam conversas abertas. Confirme para aplicar.</span>}
 <button disabled={busy} type="button" onClick={cancel}>Cancelar</button><button className="primary" disabled={busy}><Check size={16}/>{busy?'Salvando…':confirmed?'Confirmar e salvar':'Salvar serviço'}</button>
 </div>}
 </form></>
}
