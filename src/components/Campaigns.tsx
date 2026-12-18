import {CompanySelect} from './CompanySelect'
import {csv} from './AdminReports'
import {DeskHeading, EmptyPanel} from './WorkspaceParts'
import {useEffect,useRef,useState} from 'react'
import {ArrowLeft,Megaphone,Plus,RefreshCw,Save} from 'lucide-react'
import './campaigns.css'

type Person={stage?:string;id:string;name:string;phone:string;origin?:string;number?:string;projects:string[];consent:null|{allowed:number;source:string;changed:string}}
type Model={header?:string;name:string;body:string;buttons:string[]}
type Draft={copies?:Record<string,number>;names?:Record<string,string>,file?:string,byCode?:boolean,duplicate?:string,updateName?:boolean,shift?:string;campaign?:string;skipOpen?:boolean;notify?:boolean;exportLog?:boolean;personalized?:boolean;header?:string;media?:string;origin?:string;stage?:string;projectName?:string;title:string;kind:string;number:string;project:string;date:string;model:string;values:string[];body:string;buttons:string[];targets:{id:string;copies:number;skipped:boolean;statuses:string[];reply?:string}[]}
type Batch={service:string;contacts:number;planned:number;ended?:string,changed:string;answered:number;id:string;total:number;revision:number;state:string;title:string;draft:Draft;counts:{status:string;total:number}[]}
type Data={dispatch?:boolean;company?:string;shifts:{id:string,name:string}[];campaigns:{id:string,name:string,description:string}[];unit:string;service:string;services:{id:string;nome:string;active:boolean}[];numbers:{id:string;name:string;models:Model[]}[];projects:{id:string;name:string}[];people:Person[];batches:Batch[]}
const empty:Draft={exportLog:true,duplicate:'keep',title:'',kind:'Divulgação',number:'',project:'',date:'',model:'',body:'',buttons:[],values:[],targets:[]}
const when=(s:string)=>s?new Date(s).toLocaleString('pt-BR',{timeZone:'America/Belem',dateStyle:'short',timeStyle:'short'}):'Sem data'
const local=(s:string)=>s?new Date(Date.parse(s)-3*3600000).toISOString().slice(0,16):''
const iso=(s:string)=>s?new Date(s+'-03:00').toISOString():''
const norm=(s:string)=>s.normalize('NFD').replace(/[\u0300-\u036f]/g,'').toLowerCase().trim()
const fields=new Map([['{primeiro_nome}','Primeiro nome'],['{nome}','Nome completo'],['{empreendimento}','Empreendimento']])
function render(d:Draft,p:Person|undefined,project?:string){
 const name=(p&&d.updateName&&d.names?.[p.id]||p?.name)?.trim().replace(/\s+/g,' ')||''
 return d.body.replace(/\{\{(\d+)\}\}/g,(m,n)=>{
  const value=d.values[Number(n)-1]
  if(d.personalized===false)return value||m
  if(value==='{nome}')return name||'«nome»'
  if(value==='{primeiro_nome}')return name.split(' ')[0]||'«primeiro nome»'
  if(value==='{empreendimento}')return project||'«selecione o empreendimento»'
  return value||m
 })
}
function Results({batch:b}:{batch:Batch}){
 const sum=(...states:string[])=>b.counts.reduce((s,c)=>s+(states.includes(c.status)?c.total:0),0)
 const metrics:[string,number][]=[['Entregues',sum('Entregue','Lida')],['Lidas',sum('Lida')],['Respostas',b.answered],['Falhas',sum('Falhou','recusado','erro')]]
 return <div className="cm-results">{metrics.map(([label,n])=><div key={label}>{label}<b>{n} <small>{b.total?Math.round(1000*n/b.total)/10:0}%</small></b></div>)}</div>
}
async function api(url:string,body?:object){
 const r=await fetch(url,body?{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)}:{cache:'no-store'})
 const j=await r.json().catch(()=>null)
 if(!r.ok||!j)throw Error(j?.error||'Não foi possível consultar as campanhas.')
 return j
}

type Campaign=Data['campaigns'][number]
type Props={admin?:boolean;catalog?:boolean;company?:string}
const root='/api/admin/company/campaigns'
const repetition=(rule?:string)=>rule==='keep'?'Manter envio repetido de mensagem':rule==='reject'?'Recusar arquivo com repetição':'Enviar apenas uma vez'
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
   const result=await api(root,{action:editing.id?'editCampaign':'createCampaign',unit:data.unit,id:editing.id,previous:editing,...Object.fromEntries(new FormData(form))})
   edit(undefined);tell(result.message);search('');refresh(v=>v+1)
  }catch(e){warn((e as Error).message)}finally{lock(false)}
 }
 if(selected)return <Scheduler admin company={company} initial={selected} exit={()=>schedule('')}/>
 const rows=data?.campaigns.filter(c=>norm(c.name+' '+c.description).includes(norm(q)))||[]
 return <div className="it-desk campaigns"><section>
  <DeskHeading icon={Megaphone} title={editing?editing.id?'Editar campanha':'Nova campanha':'Campanha'} hint={data?.company||company}>
   {editing?<button disabled={busy} onClick={()=>{edit(undefined);warn('')}}><ArrowLeft size={15}/>Voltar</button>:
    <button className="primary" disabled={!data} onClick={()=>{edit({id:'',name:'',description:''});tell('');warn('')}}><Plus size={16}/>Nova campanha</button>}
  </DeskHeading>
  {error&&<p role="alert">{error} <button onClick={()=>{warn('');refresh(v=>v+1)}}>Atualizar lista</button></p>}
  {message&&<p role="status">{message}</p>}
  {editing?<form className="cm-catalog" onSubmit={e=>{e.preventDefault();void save(e.currentTarget)}}>
   <label><span>Nome da campanha {required}</span><input required maxLength={100} name="name" defaultValue={editing.name}/></label>
   {editing.id?<label>Conta<input readOnly value={data?.company||company}/></label>:<CompanySelect editing required/>}
   <label className="cm-wide">Descrição<textarea rows={4} maxLength={2000} name="description" defaultValue={editing.description}/></label>
   <div className="it-actions"><button type="button" disabled={busy} onClick={()=>{edit(undefined);warn('')}}>Cancelar</button><button className="primary" disabled={!data||busy}><Save size={15}/>Salvar campanha</button></div>
  </form>:<>
   <div className="it-tools"><input type="search" value={q} placeholder="Buscar campanha" aria-label="Buscar campanha" onChange={e=>search(e.target.value)}/><CompanySelect/><span>{rows.length} campanha(s)</span></div>
   {!data&&!error?<p>Carregando campanhas…</p>:rows.length?<div className="it-table"><table><thead><tr><th>Campanha</th><th>Conta</th><th>Descrição</th><th>Ações</th></tr></thead>
    <tbody>{rows.map(c=><tr key={c.id}><td>{c.name}</td><td>{data?.company||company}</td><td className="cm-description">{c.description||'—'}</td><td><div className="it-actions"><button onClick={()=>{edit(c);tell('');warn('')}}>Editar</button><button onClick={()=>{schedule(c.id);tell('')}}>Agendar disparo HSM</button></div></td></tr>)}</tbody>
   </table></div>:<EmptyPanel icon={Megaphone} title="Nenhuma campanha encontrada">{q?'Revise a busca.':'Cadastre uma campanha para vincular seus disparos.'}</EmptyPanel>}
  </>}
 </section></div>
}

type Pending={action:string;prompt:string;item:Batch}
function Scheduler({admin=false,company='Conta atual',initial='',exit}:Props&{initial?:string;exit?:()=>void}){
 const url=admin?root:'/api/conversas/campanhas'
 const [data,set]=useState<Data>(),[service,select]=useState(''),[version,refresh]=useState(0)
 const [error,warn]=useState(''),[message,tell]=useState(''),[busy,lock]=useState(false)
 const [screen,show]=useState<'list'|'edit'|'review'|'people'>(initial?'edit':'list')
 const [draft,change]=useState<Draft>({...empty,campaign:initial}),[batch,choose]=useState<Batch>()
 const [sample,preview]=useState(''),[target,loadTarget]=useState('')
 const [ids,mark]=useState<string[]>([]),[q,search]=useState(''),[person,focus]=useState<Person>()
 const [pending,confirmAction]=useState<Pending>(),[filter,filterBy]=useState(''),[status,setStatus]=useState(''),[group,groupBy]=useState(''),[term,find]=useState('')
 const [seen,dismiss]=useState<string[]>([])
 const [importError,failImport]=useState(false)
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
     choose(row);change({...row.draft,duplicate:row.draft.duplicate||'skip',skipOpen:!!row.draft.skipOpen,copies:Object.fromEntries(row.draft.targets.map(t=>[t.id,t.copies]))})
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
  set(undefined);show('list');failImport(false);preview('');focus(undefined);warn('');tell('');search('');choose(undefined);confirmAction(undefined);loadTarget('');mark([]);jump()
 }
 function start(b?:Batch,review=false){
  back();select(b?.service||filter);loadTarget(b?.id||'');change({...empty,campaign:group});show(review?'review':'edit')
 }
 async function post(action:string,body:object={},item=batch){
  if(!data||busy)return
  lock(true);warn('');tell('')
  try{
   const result=await api(url,{action,service:item?.service||data.service,unit:data.unit,id:item?.id,revision:item?.revision,...body})
   if(action==='consent')focus(undefined)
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
   csv(result.rows,Object.keys(result.rows[0]),'Atendimentos-'+batch.id)
  }catch(e){warn((e as Error).message);jump()}finally{lock(false)}
 }
 const patch=(fields:Partial<Draft>)=>change(d=>({...d,...fields}))
 const channel=data?.numbers.find(n=>n.id===draft.number)
 const matching=(p:Person)=>norm([p.name,p.phone,p.origin].join(' ')).includes(norm(q))
 const eligible=(data?.people||[]).filter(p=>(!draft.origin||p.origin===draft.origin)&&(!draft.stage||p.stage===draft.stage)&&p.consent?.allowed===1&&(!draft.project||p.projects.includes(draft.project))&&(!draft.number||!p.number||p.number===draft.number))
 const visible=eligible.filter(matching)
 const countFor=(id:string)=>draft.duplicate==='keep'?draft.copies?.[id]||1:1
 const messages=ids.reduce((n,id)=>n+countFor(id),0)
 function clearPeople(next:string[]=[]){
  mark(next);warn('');failImport(false);patch({names:{},copies:{},file:'',updateName:false});tell('')
 }
 async function importPeople(file:File){
  warn('');tell('');failImport(true)
  if(file.size>1000000)return warn('O arquivo deve ter até 1 MB.')
  if(!/\.csv$/i.test(file.name))return warn('Selecione um arquivo CSV.')
  const key=(v:string)=>draft.byCode?v.trim():v.replace(/\D/g,'').replace(/^55(?=\d{10,11}$)/,'')
  const options=new Map<string,Person[]>()
  for(const p of eligible){
   const k=key(draft.byCode?p.id:p.phone)
   options.set(k,[...options.get(k)||[],p])
  }
  try{
   reading(true)
   const lines=(await file.text()).split(/\r?\n/).filter(x=>x.trim())
   const selected=new Set<string>(),names:Record<string,string>={}
   const copies:Record<string,number>={}
   let ignored=0,total=0
   if(/^(telefone|codigo|código|id)(;|$)/i.test(lines[0]?.replaceAll('"','').trim()||''))lines.shift()
   for(const line of lines){
    const row=line.match(/^(?:"((?:[^"]|"")*)"|([^;"]*))(?:;(?:"((?:[^"]|"")*)"|([^;"]*)))?;?$/)
    if(!row)return warn('Formato inválido. Use uma coluna de identificação e uma coluna opcional de nome, separadas por ponto e vírgula.')
    const value=(row[1]??row[2]).trim(),name=(row[3]??row[4]??'').replaceAll('""','"').trim()
    if(!draft.byCode&&!/^[+() 0-9.-]+$/.test(value)){ignored++;continue}
    const found=options.get(key(value))
    if(!found||found.length!==1){ignored++;continue}
    const p=found[0]
    if(selected.has(p.id)&&draft.duplicate!=='keep'){
     if(draft.duplicate==='reject')return warn('Há contatos repetidos. Corrija o arquivo e tente novamente.')
     ignored++;continue
    }
    if(++total>900)return warn('O arquivo ultrapassa 900 mensagens com as repetições. Revise a lista.')
    copies[p.id]=(copies[p.id]||0)+1
    selected.add(p.id)
    if(name&&draft.duplicate==='keep'&&names[p.id]&&names[p.id]!==name)return warn('Um contato repetido tem nomes diferentes. Revise o arquivo.')
    if(name.length>120)return warn('O nome de um contato ultrapassa 120 caracteres. Revise o arquivo.')
    if(name)names[p.id]=name
   }
   if(!selected.size||selected.size>900)return warn('Selecione de 1 a 900 contatos com autorização no serviço.')
   failImport(false);mark([...selected]);patch({file:file.name,names,copies,updateName:false})
   tell(selected.size+' contatos selecionados · '+total+' mensagens · '+ignored+' linhas ignoradas.')
  }catch{warn('Erro na leitura do CSV. Confira a codificação UTF-8.')}finally{reading(false)}
 }

 const people=new Map(data?.people.map(p=>[p.id,p]))
 const recipient=people.get(ids.includes(sample)?sample:ids[0])
 const project=reviewing?draft.projectName:data?.projects.find(p=>p.id===draft.project)?.name
 const sampleView=<div className="cm-wide cm-sample">
   <label>Prévia por destinatário<select disabled={!ids.length} value={recipient?.id||''} onChange={e=>preview(e.target.value)}>
    {!ids.length&&<option value="">Selecione o público</option>}
    {ids.map(id=><option key={id} value={id}>{people.get(id)?.name}</option>)}
   </select></label>
   {draft.media&&/^https:\/\//i.test(draft.media)&&<a href={draft.media} target="_blank" rel="noopener noreferrer">Abrir {draft.header==='IMAGE'?'imagem':'PDF'} do convite</a>}
   <blockquote>{render({...draft,personalized:!reviewing||!!draft.personalized},recipient,project)}{draft.buttons.length>0&&<strong>{draft.buttons.join(' · ')}</strong>}</blockquote>
 </div>
 const account=data?.company||company
 const active=data?.services.find(s=>s.id===data.service)?.active
 const campaignName=(b:Batch)=>data?.campaigns.find(c=>c.id===b.draft.campaign)?.name||'—'
 const filtered=(listing&&data?data.batches:[]).filter(b=>(!filter||b.service===filter)&&(!status||b.state===status)&&(!group||b.draft.campaign===group)&&norm([b.title,b.id,b.draft.model,campaignName(b)].join(' ')).includes(norm(term)))
 const schedules=filtered.map(b=>{
  const total=(...states:string[])=>b.counts.reduce((n,c)=>n+(states.includes(c.status)?c.total:0),0)
  const sent=total('Enviada','Entregue','Lida','enviado','Enviado'),delivered=total('Entregue','Lida')
  const pct=(v:number)=>b.total?(100*v/b.total).toLocaleString('pt-BR',{maximumFractionDigits:1})+'%':'—'
  return {'Cód.':b.id,'Nome agendamento':b.title,'Data inicial':when(b.draft.date),'Qtd. mensagens':b.total,'Qtde. mensagens enviadas':sent,'% Enviadas':pct(sent),'% Entregues':pct(delivered),
   Conta:account,Campanha:campaignName(b),Tipo:b.draft.kind,Status:b.state,'Data encerramento':b.state==='cancelada'?when(b.changed):b.ended?when(b.ended):'—',
   Serviço:data?.services.find(s=>s.id===b.service)?.nome||'—',Notificação:b.draft.notify?'Painel':'Não',Exportar:b.draft.exportLog?'Sim':'Não',
   'Atendimento aberto':b.draft.skipOpen?'Ignorar contato':'Manter envio','Repetição de contato':repetition(b.draft.duplicate),'Atualizar contato':b.draft.updateName?'Sim':'Não',
   'Identificação por telefone':b.draft.byCode?'Não':'Sim','Grupo horário':data?.shifts.find(g=>g.id===b.draft.shift)?.name||'Livre',Arquivo:b.draft.file||b.draft.media||'—'}
 })
 const serviceOptions=data?.services.map(s=><option key={s.id} value={s.id} disabled={!listing&&!s.active&&screen==='edit'}>{s.nome}{!s.active?' (inativo)':''}</option>)
 const campaignOptions=data?.campaigns.map(c=><option key={c.id} value={c.id}>{c.name}</option>)
 const excluded=batch?.draft.targets.reduce((n,t)=>n+(t.skipped?t.copies:0),0)||0
 const missing=batch&&ids.length<batch.contacts
 const canSchedule=data?.dispatch!==false&&!!(active&&draft.campaign&&draft.date&&Date.parse(draft.date)>Date.now()&&ids.length&&!missing&&batch&&batch.planned>excluded&&draft.model&&channel?.models.some(m=>m.name===draft.model&&m.body===draft.body&&(m.header||'')===(draft.header||''))&&ids.every(id=>eligible.some(c=>c.id===id)))
 return <div ref={area} className="it-desk campaigns"><section>
  <DeskHeading icon={Megaphone} hint={listing?account+' · WhatsApp oficial':reviewing?account+' · '+(data?.services.find(s=>s.id===data.service)?.nome||''):account} title={screen==='people'?'Permissões de marketing':screen==='edit'?'Agendamento de disparo HSM':reviewing?'Revisar disparo':'Disparos agendados'}>
   {!listing?<button disabled={busy||importing} onClick={initial&&!target&&exit?exit:back}><ArrowLeft size={15}/>Voltar</button>:exit?<button onClick={exit}><ArrowLeft size={15}/>Campanhas</button>:null}
  </DeskHeading>
  {message&&<p role="status">{message}</p>}
  {error&&<p role="alert">{error} {!data&&<button onClick={()=>{warn('');refresh(v=>v+1)}}>Tentar novamente</button>}</p>}
  {!data&&!error&&<p>Carregando…</p>}
  {data&&(data.services.length===0?<p>Nenhum serviço disponível para este perfil.</p>:<>
   {pending&&<div className="cm-confirm" role="group" aria-label="Confirmar ação">
    <div><strong>{pending.item.title}</strong><div>{pending.prompt}</div></div>
    <button disabled={busy} onClick={()=>confirmAction(undefined)}>Voltar</button>
    <button className={pending.action==='cancel'?'danger':'primary'} disabled={busy} onClick={()=>post(pending.action,{confirm:true,confirmCopies:pending.item.planned},pending.item)}>{pending.action==='cancel'?'Confirmar cancelamento':pending.action==='reopen'?'Retirar da fila':'Confirmar envio'}</button>
   </div>}
   {listing&&<>
    <div className="it-tools">
     <input type="search" placeholder="Nome, código ou modelo" aria-label="Buscar disparos" value={term} onChange={e=>find(e.target.value)}/>
     <select aria-label="Filtrar serviço" value={filter} onChange={e=>filterBy(e.target.value)}><option value="">Todos os serviços</option>{serviceOptions}</select>
     <select aria-label="Filtrar campanha" value={group} onChange={e=>groupBy(e.target.value)}><option value="">Todas as campanhas</option>{campaignOptions}</select>
     <select aria-label="Filtrar status" value={status} onChange={e=>setStatus(e.target.value)}><option value="">Todos os status</option>{['rascunho','agendada','pausada','concluída','cancelada'].map(s=><option key={s} value={s}>{s}</option>)}</select>
     <span>{filtered.length} disparo(s)</span>
     <button title="Atualizar lista" aria-label="Atualizar lista" disabled={busy} onClick={()=>{back();refresh(v=>v+1)}}><RefreshCw size={15}/></button>
     <button disabled={busy||!schedules.length} onClick={()=>csv(schedules,Object.keys(schedules[0]),'Agendamentos')}>Exportar CSV</button>
     <button disabled={busy} onClick={()=>{back();select(filter);show('people')}}>Permissões de marketing</button>
     <button className="primary" disabled={busy||!data.campaigns.length} onClick={()=>start()}><Plus size={16}/>Agendar disparo HSM</button>
    </div>
    {filtered.filter(b=>b.draft.notify&&b.state==='concluída'&&!seen.includes(b.id)).map(b=><div key={b.id} className="cm-notice" role="status">Processamento concluído · {b.title}<button onClick={()=>dismiss([...seen,b.id])}>Dispensar</button></div>)}
    {filtered.length>0&&<small className="cm-legend">Os percentuais usam o total de mensagens do lote. O aceite inicial da Meta aguarda confirmação de envio. Role a tabela para ver todas as colunas.</small>}
    {!filtered.length?<EmptyPanel icon={Megaphone} title="Nenhum disparo encontrado">{data.batches.length?'Revise os filtros de busca.':!data.campaigns.length
       ?admin?'Em Campanhas, cadastre uma campanha para esta conta antes de agendar o primeiro disparo.':'Solicite ao administrador o cadastro de uma campanha nesta conta para preparar o primeiro disparo.'
       :admin?'Crie um agendamento e revise os destinatários antes da aprovação.':'Prepare um rascunho para aprovação do administrador.'}</EmptyPanel>:
     <div className="it-table cm-schedules" tabIndex={0} aria-label="Disparos agendados"><table><thead><tr><th>Ações</th>{Object.keys(schedules[0]).map(k=><th key={k}>{k}</th>)}</tr></thead>
      <tbody>{filtered.map((b,i)=>{
       const editable=b.state==='rascunho',queued=['agendada','pausada'].includes(b.state)
       const unstarted=queued&&b.counts.every(c=>c.status==='agendado')
       return <tr key={b.id}><td><div className="it-actions">
        <button disabled={busy} onClick={()=>start(b,true)}>{editable?'Revisar':'Detalhes'}</button>
        {editable&&<button disabled={busy} onClick={()=>start(b)}>Editar</button>}
        {admin&&unstarted&&<button disabled={busy} onClick={()=>operate('reopen','Retirar da fila para editar? O disparo exigirá nova aprovação.',b)}>Editar</button>}
        {(editable||queued)&&<button className="danger" disabled={busy} onClick={()=>operate('cancel','Cancelar este disparo? As mensagens já em processamento podem ser entregues.',b)}>Cancelar</button>}</div></td>
        {Object.entries(schedules[i]).map(([k,v])=><td key={k}>{k==='Status'?<span className={v==='agendada'||v==='concluída'?'online':'it-badge'}>{v}</span>:v}</td>)}</tr>
      })}</tbody></table></div>}
   </>}
   {screen==='people'&&<div className="it-tools"><label>Serviço<select disabled={busy} value={data.service} onChange={e=>{focus(undefined);select(e.target.value);search('');tell('');warn('')}}>{serviceOptions}</select></label></div>}
   {screen==='people'&&<>
    {!person?<><div className="it-tools"><input type="search" aria-label="Buscar contato" placeholder="Nome, telefone ou origem" value={q} onChange={e=>search(e.target.value)}/><span>Somente contatos autorizados entram nas campanhas. SAIR cancela a autorização.</span></div>
    <div className="it-table"><table><thead><tr><th>Contato</th><th>Telefone</th><th>Permissão</th><th>Origem da decisão</th><th>Ação</th></tr></thead>
     <tbody>{data.people.filter(matching).map(p=><tr key={p.id}><td>{p.name}</td><td>{p.phone}</td><td>{!p.consent?'Não registrada':p.consent.allowed?'Autorizado':'Descadastrado'}</td>
      <td>{p.consent? p.consent.source+' · '+when(p.consent.changed):'—'}</td><td><button onClick={()=>{focus(p);tell('')}}>Registrar</button></td></tr>)}</tbody></table>
     <p className="empty">Nenhum contato encontrado.</p></div></>:
    <form onSubmit={e=>{
     e.preventDefault();const f=new FormData(e.currentTarget)
     void post('consent',{contact:person.id,phone:person.phone,previous:person.consent?.changed,allowed:f.get('allowed')==='yes',source:f.get('source')})
    }}><h3>{person.name} · {person.phone}</h3>
     <label>Decisão do cliente<select name="allowed" required defaultValue=""><option disabled value="">Selecione</option>
      <option value="no">Não quer receber</option>{(admin||person.consent?.allowed!==0)&&<option value="yes">Autorizou mensagens de marketing</option>}</select></label>
     <label>Origem e data da decisão<input name="source" minLength={3} maxLength={160} placeholder="Ex. formulário da visita, 12/12/2026" required/></label>
     <div className="it-actions"><button className="primary" disabled={busy}>Salvar decisão</button><button type="button" onClick={()=>focus(undefined)}>Cancelar</button></div>
    </form>}
   </>}
   {screen==='edit'&&<form className="cm-editor" onSubmit={e=>{e.preventDefault();void post('save',{...draft,targets:undefined,ids})}}>
    {!active&&<span role="alert" className="cm-wide">O serviço está inativo. É necessário um serviço ativo para salvar o agendamento.</span>}
    {missing&&<span className="cm-wide" role="alert">Há contatos fora do serviço. Ao salvar, a lista ficará restrita à seleção atual.</span>}
    <label className="cm-wide"><span>Nome do Agendamento {required}</span><input required maxLength={100} placeholder="Nome do Agendamento" value={draft.title} onChange={e=>patch({title:e.target.value})}/></label>
    <div className="cm-wide cm-account">{admin&&!batch?<CompanySelect editing required/>:<label><span>Conta {required}</span><select value={data.unit} disabled><option value={data.unit}>{account}</option></select></label>}</div>
    <label className="cm-wide"><span>Serviço {required} <span className="cm-help" title="O serviço define quais contatos e permissões estarão disponíveis. A troca limpa a seleção de destinatários.">?</span></span>
     <select required disabled={!!batch||importing} value={data.service} onChange={e=>{select(e.target.value);clearPeople();patch({origin:'',stage:''});search('');warn('')}}>{serviceOptions}</select></label>
    <label className="cm-wide cm-switch"><input type="checkbox" role="switch" checked={!!draft.notify} onChange={e=>patch({notify:e.target.checked})}/>Notificação?<small>Avisar no painel quando a fila terminar.</small></label>
    <label className="cm-wide cm-switch"><input type="checkbox" role="switch" checked={!!draft.exportLog} onChange={e=>patch({exportLog:e.target.checked})}/>Exportar Atendimentos?<small>Disponibilizar os protocolos das respostas em CSV.</small></label>
    <label className="cm-wide"><span>Se existir atendimento aberto para o contato {required}</span><select required value={draft.skipOpen===undefined?'':draft.skipOpen?'skip':'include'} onChange={e=>patch({skipOpen:e.target.value==='skip'})}><option value="" disabled>Selecione</option><option value="include">Manter envio de mensagem</option><option value="skip">Ignorar contato na aprovação e no envio</option></select></label>
    <label className="cm-wide"><span>Se existir repetição de um contato no agendamento {required}</span><select required disabled={importing} value={draft.duplicate} onChange={e=>{if(draft.file)clearPeople();patch({duplicate:e.target.value})}}>{['keep','skip','reject'].map(rule=><option value={rule} key={rule}>{repetition(rule)}</option>)}</select></label>
    <h3>Campanha e horário</h3>
    <label><span>Campanha {required}</span><select required value={draft.campaign||''} onChange={e=>patch({campaign:e.target.value})}><option value="">Selecione</option>{campaignOptions}</select></label>
    <label>Tipo<select value={draft.kind} onChange={e=>patch({kind:e.target.value})}>{['Divulgação','Convite','Lançamento'].map(k=><option key={k}>{k}</option>)}</select></label>
    <label>Data inicial · horário de Belém<input type="datetime-local" value={local(draft.date)} onChange={e=>patch({date:iso(e.target.value)})}/></label>
    <label>Grupo de horário<select value={draft.shift||''} onChange={e=>patch({shift:e.target.value})}><option value="">Sem restrição</option>{data.shifts.map(g=><option key={g.id} value={g.id}>{g.name}</option>)}</select></label>
    {draft.shift&&<small className="cm-wide">Fora do horário selecionado, a fila aguarda o próximo período disponível.</small>}
    <h3>Modelo HSM</h3>
    <label>WhatsApp oficial<select disabled={importing} value={draft.number} onChange={e=>{clearPeople();patch({number:e.target.value,header:'',media:'',model:'',values:[],buttons:[]})}}><option value="">Definir depois</option>{data.numbers.map(n=><option value={n.id} key={n.id}>{n.name}</option>)}</select></label>
    <label>Modelo de marketing<select disabled={!channel} value={draft.model} onChange={e=>{
     const m=channel?.models.find(x=>x.name===e.target.value)
     patch({header:m?.header||'',media:'',model:m?.name||'',body:m?.body||draft.body,values:Array(m?.body.match(/\{\{\d+\}\}/g)?.length||0).fill(''),buttons:m?.buttons||[]})
    }}><option value="">Texto de rascunho</option>{channel?.models.map(m=><option key={m.name} value={m.name}>{m.name}{m.header==='IMAGE'?' · Imagem':m.header==='DOCUMENT'?' · PDF':''}</option>)}</select></label>
    {draft.header&&<label className="cm-wide">Link HTTPS público · {draft.header==='IMAGE'?'JPG ou PNG':'PDF'}<input type="url" required maxLength={2048} value={draft.media||''} onChange={e=>patch({media:e.target.value})} placeholder="Link direto do material de divulgação"/></label>}
    <label className="cm-wide">Mensagem<textarea required maxLength={1024} readOnly={!!draft.model} rows={4} value={draft.body} placeholder="Escreva a mensagem para revisar com a equipe." onChange={e=>patch({body:e.target.value})}/></label>
    {draft.values.map((v,i)=><label key={i}>Variável {i+1}
     <select aria-label={'Origem da variável '+(i+1)} value={fields.has(v)?v:''} onChange={e=>patch({values:draft.values.map((x,j)=>i===j?e.target.value:x)})}>
      <option value="">Texto fixo</option>{[...fields].map(([key,label])=><option key={key} value={key}>{label}</option>)}
     </select>
     {!fields.has(v)&&<input required maxLength={200} value={v} placeholder="Texto para todos" onChange={e=>patch({values:draft.values.map((x,j)=>i===j?e.target.value:x)})}/>}</label>)}
    {!draft.model&&<small className="cm-wide">O envio exige um modelo de marketing aprovado em português, sincronizado em Meta → Templates HSM.</small>}
    <h3>Destinatários</h3>
    <label>Empreendimento<select disabled={importing} value={draft.project} onChange={e=>{clearPeople();patch({project:e.target.value})}}><option value="">Todos</option>{data.projects.map(p=><option key={p.id} value={p.id}>{p.name}</option>)}</select></label>
    {(['origin','stage'] as const).map(k=><label key={k}>{k==='origin'?'Origem do contato':'Etapa comercial'}
      <select disabled={importing} value={draft[k]||''} onChange={e=>{clearPeople();patch({[k]:e.target.value})}}>
        <option value="">Todas</option>{[...new Set(data.people.map(p=>p[k]).filter(Boolean))].sort().map(v=><option key={v} value={v}>{v}</option>)}
      </select></label>)}
    <label>Identificação do contato<select value={draft.byCode?'code':'phone'} disabled={importing} onChange={e=>{clearPeople();patch({byCode:e.target.value==='code'})}}><option value="phone">Telefone com DDD</option><option value="code">Código do contato</option></select></label>
    <label>Arquivo CSV<input type="file" accept=".csv,text/csv" disabled={importing} onChange={e=>{const file=e.target.files?.[0];if(file)void importPeople(file).finally(jump);e.target.value=''}}/></label>
    <small className="cm-wide">CSV UTF-8 de até 1 MB, com {draft.byCode?'código':'telefone'} e nome opcional separados por ponto e vírgula. Importar substitui a seleção. Alterar filtros ou regras de importação limpa a lista importada.</small>
    {importError&&<span className="cm-wide" role="alert">O arquivo não foi importado. Escolha outro arquivo ou limpe a seleção para continuar.</span>}
    {draft.file&&<label className="cm-wide cm-switch"><input type="checkbox" role="switch" checked={!!draft.updateName} onChange={e=>patch({updateName:e.target.checked})}/>Atualizar nomes na aprovação · {draft.file}</label>}
    {messages>ids.length&&<span className="cm-wide" role="alert">{messages-ids.length} repetições incluídas. Cada linha repetida gera uma nova mensagem.</span>}
    <fieldset><legend>{messages} mensagens · {ids.length} de {eligible.length} contatos autorizados</legend>
     <input type="search" placeholder="Nome, telefone ou origem" aria-label="Buscar destinatário" className="cm-find" value={q} onChange={e=>search(e.target.value)}/>
     <button disabled={importing||!visible.length||visible.length>900} type="button" onClick={()=>clearPeople(visible.map(p=>p.id))}>Selecionar resultados</button>
     <button type="button" disabled={importing} onClick={()=>clearPeople()}>Limpar seleção</button>
     <div className="cm-people">{visible.map(p=><label key={p.id}><input type="checkbox" checked={ids.includes(p.id)} disabled={importing||messages+countFor(p.id)>900&&!ids.includes(p.id)} onChange={e=>mark(e.target.checked?[...ids,p.id]:ids.filter(x=>x!==p.id))}/>{p.name} · {p.phone} {p.origin} {countFor(p.id)>1?' × '+countFor(p.id):''}</label>)}
      {!visible.length&&<span>Nenhum contato autorizado para este filtro. Revise as permissões de marketing.</span>}
      {visible.length>900&&<span>Refine a busca para selecionar até 900 pessoas.</span>}
      {ids.some(id=>!eligible.some(p=>p.id===id))&&<span role="alert">O público mudou. Limpe a seleção e revise os contatos.</span>}
     </div>
    </fieldset>
    {draft.body&&sampleView}
    <div className="it-actions cm-wide"><button className="primary" disabled={busy||importing||importError||!active||messages>900}><Save size={15}/>Salvar e revisar rascunho</button><button type="button" disabled={busy||importing} onClick={back}>Cancelar</button></div>
   </form>}
   {reviewing&&batch&&<div className="cm-review">
    <h3>{draft.title} · {batch.state}</h3>
    <div>{campaignName(batch)} · {batch.total} mensagens · {batch.contacts} contatos na seleção original</div>
    <div>{repetition(draft.duplicate)} · {draft.skipOpen?'Ignorar quem tiver atendimento aberto':'Manter envio com atendimento aberto'} · {data.shifts.find(s=>s.id===draft.shift)?.name||'Sem restrição de horário'}</div>
    {batch.planned>batch.contacts&&<div role="alert">A seleção contém {batch.planned-batch.contacts} mensagens repetidas.</div>}
    {!!excluded&&<div>{excluded} mensagem(ns) {batch.state==='rascunho'?'com atendimento aberto agora. A regra será conferida novamente na aprovação.':'fora da fila por atendimento aberto.'}</div>}
    <div>{draft.kind} · {data.projects.find(p=>p.id===draft.project)?.name||'Todos os empreendimentos'} · {when(draft.date)}{draft.date?' (Belém)':''}</div>
    <div>{channel?.name||'Número pendente'} · {draft.model||'Modelo pendente'}</div>
    <div>Origem · {draft.origin||'Todas'} &nbsp; Etapa · {draft.stage||'Todas'}</div>
    {sampleView}
    {batch.counts.length>0&&<><Results batch={batch}/><small>Percentuais sobre as mensagens agendadas. As entregas incluem as leituras. Respostas contabilizam os contatos que responderam diretamente ao convite.</small></>}
    {draft.targets.some(t=>t.reply)&&<div>Respostas vinculadas · {draft.targets.filter(t=>t.reply).length}</div>}
    {draft.updateName&&<details><summary>Atualizações de nome ao aprovar</summary>{Object.entries(draft.names||{}).map(([id,name])=><p key={id}>{people.get(id)?.name} → {name}</p>)}</details>}
    {draft.exportLog&&<div className="it-actions"><button disabled={busy||!batch.answered} onClick={exportTickets}>Exportar atendimentos</button><button onClick={()=>csv(draft.targets.map(t=>({Contato:people.get(t.id)?.name||'—',Mensagens:t.copies,Situação:t.skipped?'Atendimento aberto':t.statuses.join(' / ')||batch.state,Resposta:t.reply||'—'})),['Contato','Mensagens','Situação','Resposta'],'Destinatários')}>Exportar destinatários</button></div>}
    <details><summary>Público no serviço ({ids.length} de {batch.contacts})</summary><div className="cm-people">{draft.targets.map(({id,reply,statuses,copies,skipped})=>{
     const p=data.people.find(x=>x.id===id)
     return <span key={id}>{p?p.name+' · '+p.phone+' × '+copies+(skipped?' · Atendimento aberto':statuses.length?' · '+statuses.join(' / '):'')+(reply?' · '+reply:''):'Fora do serviço'}</span>
    })}</div></details>
    {batch.counts.length>0&&<div>{batch.counts.map(c=>c.status+' · '+c.total).join(' / ')}</div>}
    {batch.state==='rascunho'&&data.dispatch===false&&<p>Envios externos desativados. Você pode preparar e revisar rascunhos.</p>}
    {batch.state==='rascunho'&&(!admin?<span>A aprovação e o agendamento são feitos pelo administrador.</span>:!canSchedule&&<span>Para agendar, confirme a campanha, o serviço ativo, os contatos autorizados, o modelo aprovado e uma data futura.</span>)}
    <div className="it-actions">
     {batch.state==='rascunho'&&<button disabled={busy} onClick={()=>start(batch)}>Editar rascunho</button>}
     {batch.state==='rascunho'&&admin&&<button className="primary" disabled={!canSchedule||busy} onClick={()=>operate('approve','Confirmar o envio real de até '+batch.planned+' mensagem(ns) para '+ids.length+' contato(s) em '+when(draft.date)+' (Belém)?'+(batch.planned>batch.contacts?' Inclui '+(batch.planned-batch.contacts)+' envio(s) repetido(s).':''))}>Aprovar e agendar</button>}
     {batch.state==='agendada'&&<button disabled={busy} onClick={()=>post('pause')}>Pausar</button>}
     {batch.state==='pausada'&&admin&&<button disabled={busy} onClick={()=>operate('resume','Retomar envios pendentes, inclusive os já vencidos?')}>Retomar</button>}
     {['rascunho','agendada','pausada'].includes(batch.state)&&<button disabled={busy} onClick={()=>operate('cancel','Cancelar este disparo e todos os envios ainda na fila?')}>Cancelar disparo</button>}
    </div>
   </div>}
  </>)}
 </section></div>
}
