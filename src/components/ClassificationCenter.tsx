import {useEffect,useRef,useState} from 'react'
import {Tags,Save,ContactRound,Folders,ListChecks,Pencil,Trash2,Plus,TextQuote,Search,X,Check,MessagesSquare,BriefcaseBusiness,Radio,AlertCircle,Tag,Inbox} from 'lucide-react'
import {DeskHeading,IconAction} from './WorkspaceParts'
import chatArt from '../art/chatting_5u5z.svg'

export const classificationKeys=['contactClasses','categories','classes'] as const
type Key=typeof classificationKeys[number]
type ListKey=Key|'replies'
const lists={
 contactClasses:{name:'Classificação de contatos',hint:'Opções usadas no cadastro de contatos',icon:ContactRound,label:'classificação',example:'Ex. Cliente'},
 categories:{name:'Categoria de atendimento',hint:'Assuntos disponíveis no protocolo',icon:Folders,label:'categoria',example:'Ex. Financeiro'},
 classes:{name:'Classificação de atendimento',hint:'Opções de encerramento do atendimento',icon:ListChecks,label:'classificação',example:'Ex. Solicitação resolvida'},
 replies:{name:'Mensagens pré-definidas',hint:'Disponíveis na mesa de atendimento',icon:TextQuote,label:'mensagem',example:'Escreva a resposta que a equipe poderá usar…'}
}
type Values=Record<ListKey,string[]>
const url='/api/admin/desk-options'
const channels=['WhatsApp','Instagram','Webchat']
function parse(raw:string){
 const m=raw.match(/^\[([^|\]]+)\|([^\]]+)\]\s*([\s\S]*)$/)
 return {service:m?.[1].trim()||'*',channel:channels.find(v=>v.toLowerCase()===m?.[2].trim().toLowerCase())||m?.[2]||'*',body:m?.[3]??raw}
}
export function ClassificationCenter({initial}:{initial:Key}){return <OptionLibrary initial={initial}/>}
export function OptionLibrary({initial}:{initial:ListKey}){
 const [key,choose]=useState(initial),[data,set]=useState<Values>(),[services,load]=useState<string[]>([])
 const [q,search]=useState(''),[filter,select]=useState(''),[notice,tell]=useState(''),[error,warn]=useState(''),[version,reload]=useState(0)
 const [draft,edit]=useState({service:'*',channel:'*',body:''}),[index,pick]=useState(-1),[deleting,remove]=useState(false),[busy,wait]=useState(false),[failure,fail]=useState('')
 const dialog=useRef<HTMLDialogElement>(null),field=useRef<HTMLTextAreaElement>(null)
 const replies=key==='replies',cfg=lists[key],entries=data?.[key]??[]
 const rows=entries.map((text,i)=>({i,...(replies?parse(text):{body:text,service:'*',channel:'*'})})).filter(r=>(!filter||r.channel===filter)&&[r.body,r.service,r.channel].join(' ').toLocaleLowerCase().includes(q.trim().toLocaleLowerCase()))
 useEffect(()=>{
  const c=new AbortController()
  warn('')
  fetch(url,{signal:c.signal,cache:'no-store'}).then(async r=>{
   if(!r.ok)throw Error()
   const values=await r.json()
   if(!c.signal.aborted)set(values)
  }).catch(()=>{if(!c.signal.aborted)warn('Não foi possível carregar os itens.')})
  if(initial==='replies')fetch('/api/admin/agents/services',{signal:c.signal}).then(async r=>{
   if(!r.ok)throw Error()
   const v=await r.json()
   load(v.rows.map((s:{nome:string})=>s.nome))
  }).catch(()=>{if(!c.signal.aborted)warn('Não foi possível carregar os serviços.')})
  return ()=>c.abort()
 },[version,initial])
 function open(i=-1,del=false){
  fail('');tell('');pick(i);remove(del)
  const text=entries[i]??''
  edit(replies?parse(text):{body:text,service:'*',channel:'*'})
  dialog.current?.showModal()
  requestAnimationFrame(()=>{if(!del)field.current?.focus()})
 }
 const scoped=replies&&(draft.service!=='*'||draft.channel!=='*')
 const value=(scoped?'['+draft.service+'|'+draft.channel+'] ':'')+draft.body.trim()
 async function save(){
  if(!data||busy)return
  if(!deleting){
   if(!draft.body.trim())return fail('Preencha o conteúdo.')
   if(value.length>1000)return fail('Reduza o conteúdo para até 1.000 caracteres, incluindo o destino.')
   if(replies&&(/^\[[^\]]*\|/.test(draft.body.trim())||/[|\]]/.test(draft.service)||!['*',...channels].includes(draft.channel)))return fail('Use os seletores de serviço e canal para definir o destino.')
   if(entries.some((s,i)=>i!==index&&s.toLowerCase()===value.toLowerCase()))return fail('Já existe um item com esse conteúdo.')
  }
  const next=[...entries]
  if(deleting)next.splice(index,1)
  else if(index<0)next.push(value)
  else next[index]=value
  wait(true);fail('')
  try{
   const r=await fetch(url,{method:'POST',headers:{'Content-Type':'application/json',Accept:'application/json'},body:JSON.stringify({[key]:next})})
   if(!r.ok)throw Error()
   const result=await r.json()
   set({...data,[key]:result[key]})
   tell(deleting?'Item excluído.':'Alterações salvas.')
   search('');select('');dialog.current?.close()
  }catch{fail('Não foi possível salvar. Confira o conteúdo e tente de novo.')}finally{wait(false)}
 }
 return <div className="it-desk nx-library"><section>
  <DeskHeading icon={replies?TextQuote:Tags} title={replies?cfg.name:'Central de classificação'} hint={cfg.hint}>
   <button className="primary" disabled={!data||entries.length>=200} onClick={()=>open()}><Plus size={17}/>Nova {cfg.label}</button>
  </DeskHeading>
  {!replies&&<div className="lib-tabs" role="tablist" aria-label="Listas de classificação">{classificationKeys.map((k,i)=>{
   const Icon=lists[k].icon
   return <button key={k} id={'tab-'+k} role="tab" aria-selected={k===key} aria-controls="lib-panel" tabIndex={k===key?0:-1} onClick={()=>{choose(k);search('');tell('')}} onKeyDown={e=>{
    const j=({ArrowRight:(i+1)%3,ArrowLeft:(i+2)%3,Home:0,End:2} as Record<string,number>)[e.key]
    if(j===undefined)return
    e.preventDefault();const b=document.getElementById('tab-'+classificationKeys[j]);b?.click();b?.focus()
   }}><Icon size={17}/>{lists[k].name}<b>{data?.[k]?.length??0}</b></button>
  })}</div>}
  <div className="lib-body" id="lib-panel" role={replies?undefined:'tabpanel'} aria-labelledby={replies?undefined:'tab-'+key}>
   {error&&<p role="alert">{error} <button onClick={()=>reload(version+1)}>Tentar novamente</button></p>}
   {!data&&!error&&<p role="status">Carregando…</p>}
   {data&&<>
    <div className="lib-tools"><label><Search size={16}/><input type="search" aria-label="Pesquisar itens" placeholder={replies?'Buscar mensagem ou serviço':'Buscar '+cfg.label} value={q} onChange={e=>search(e.target.value)}/></label>
    {replies&&<select aria-label="Filtrar por destino" value={filter} onChange={e=>select(e.target.value)}><option value="">Todos os destinos</option><option value="*">Sem restrição de canal</option>{channels.map(c=><option key={c}>{c}</option>)}</select>}
    <small>{rows.length} de {entries.length} · Limite 200</small></div>
    {notice&&<div role="status" className="lib-notice"><Check size={16}/>{notice}</div>}
    {!!rows.length?<div className={'lib-rows '+(replies?'lib-replies':'')}>
    {rows.map(({i,body,service,channel})=><article key={i}>
     <div className="ux-mark">{replies?<MessagesSquare size={18}/>:<Tag size={17}/>}</div>
     <div><strong>{body}</strong>{replies?<div className="lib-tags"><span><BriefcaseBusiness size={13}/>{service==='*'?'Todos os serviços':service}</span><span><Radio size={13}/>{channel==='*'?'Todos os canais':channel}</span></div>:null}</div>
     <div className="lib-actions"><IconAction icon={Pencil} label={'Editar '+body.slice(0,50)} onClick={()=>open(i)}/><IconAction icon={Trash2} label={'Excluir '+body.slice(0,50)} onClick={()=>open(i,true)} disabled={entries.length===1&&(key==='categories'||key==='classes')}/></div>
    </article>)}</div>:<div className="lib-empty">
      {replies?<img alt="" src={chatArt}/>:<Inbox size={36}/>}
      <h3>{entries.length?'Nenhum resultado':'Nenhuma '+cfg.label+' cadastrada'}</h3>
      {entries.length?<button onClick={()=>{search('');select('')}}>Limpar filtros</button>:<button onClick={()=>open()}><Plus size={16}/>Criar primeira {cfg.label}</button>}
    </div>}
   </>}
  </div>
  <dialog ref={dialog} className="lib-dialog" aria-labelledby="lib-title" onCancel={e=>{if(busy)e.preventDefault()}}>
   <form onSubmit={e=>{e.preventDefault();void save()}}>
    <header><strong id="lib-title">{deleting?'Excluir':index<0?'Nova':'Editar'} {cfg.label}</strong><IconAction icon={X} label="Fechar" disabled={busy} onClick={()=>dialog.current?.close()}/></header>
    {deleting?<><blockquote>{draft.body}</blockquote><p>Este item deixará de aparecer nas opções da equipe. O histórico será mantido.</p></>:<>
     {replies&&<div className="lib-pair"><label>Serviço<select value={draft.service} onChange={e=>edit({...draft,service:e.target.value})}><option value="*">Todos os serviços</option>{Array.from(new Set([...services,draft.service])).filter(s=>s&&s!=='*').map(s=><option key={s}>{s}</option>)}</select></label>
     <label>Canal<select value={draft.channel} onChange={e=>edit({...draft,channel:e.target.value})}><option value="*">Todos os canais</option>{channels.map(c=><option key={c}>{c}</option>)}</select></label></div>}
     <label>{replies?'Mensagem':'Nome'}<textarea required ref={field} disabled={busy} maxLength={1000} placeholder={cfg.example} rows={replies?4:1} value={draft.body} onKeyDown={e=>{if(!replies&&e.key==='Enter'){e.preventDefault();e.currentTarget.form?.requestSubmit()}}} onChange={e=>edit({...draft,body:e.target.value.replace(/\r?\n/g,' ')})}/></label>
     <small>{value.length} / 1.000</small>
     <div className="lib-example"><small>{replies?'Prévia na conversa':cfg.hint}</small><div>{!replies&&<Tag size={15}/>}{draft.body.trim()||cfg.example}</div></div>
    </>}
    {failure&&<p role="alert"><AlertCircle size={16}/>{failure}</p>}
    <footer><button type="button" disabled={busy} onClick={()=>dialog.current?.close()}>Cancelar</button><button className={deleting?'danger':'primary'} disabled={busy}>{deleting?<Trash2 size={16}/>:<Save size={16}/>}{busy?'Salvando…':deleting?'Confirmar exclusão':'Salvar'}</button></footer>
   </form>
  </dialog>
 </section></div>
}
