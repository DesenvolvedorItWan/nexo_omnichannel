import {useRef,useState} from 'react'
import {Clock3, PauseCircle, X, ShieldBan,ShieldCheck,Plus} from 'lucide-react'
import './agentStatus.css'

export type Presence={status:'online'|'offline'|'paused'|'suspended'|'unavailable',type?:string,reason?:string,until?:number}
const labels={online:'Online',offline:'Offline',paused:'Em pausa',suspended:'Suspenso',unavailable:'Indisponível'}
export const statusName=(p?:Presence)=>p?labels[p.status]:'Offline'
export function AgentStatus({presence:p,name,target,types,configure,send}:{presence?:Presence,name:string,target?:string,types:string[],configure?:boolean,send:(data:object)=>unknown}){
 const [options,change]=useState(types),[item,write]=useState('')
 const ref=useRef<HTMLDialogElement>(null)
 const suspended=p?.status==='suspended', paused=p?.status==='paused', live=p?.status==='online'
 const action=configure?'types':target?suspended?'release':'suspend':paused?'resume':live?'pause':'availability'
 const title=configure?'Tipos de pausa':target?suspended?'Retirar suspensão':'Suspender agente':statusName(p)
 const until=p?.until?new Date(p.until*1000).toLocaleString('pt-BR',{dateStyle:'short',timeStyle:'short'}):''
 const submit=(body:object)=>{ref.current?.close();send(body)}
 return <>
 <button type="button" className={configure||target?'nx-state-action':'oc-presence'} title={title} aria-label={target?title+' · '+name:undefined} data-action={action} onClick={()=>{change(types);write('');ref.current?.showModal()}}>
 {configure?<Clock3 size={16}/>:target?(suspended?<ShieldCheck size={17}/>:<ShieldBan size={17}/>):<i className={live?'op-live ativo':'op-live'}/>}
 {!configure&&!target&&<span className="oc-operator">{name} · </span>}{!target&&title}</button>
 <dialog ref={ref} className="nx-status-dialog" aria-label={title}>
 <form onSubmit={e=>{
 e.preventDefault()
 const values=new FormData(e.currentTarget)
 if(configure)submit({action,types:options})
 else if(action==='availability')submit({disponivel:true})
 else submit({action,target,...(action==='pause'||action==='suspend'?{reason:values.get('reason'),minutes:Number(values.get('minutes')),type:values.get('type')||undefined}:{})})
 }}>
 <div><strong>{title}</strong><button type="button" aria-label="Fechar" onClick={()=>ref.current?.close()}><X size={18}/></button></div>
  {configure?<section className="ux-pause-types">
 <label>Novo tipo de pausa<input maxLength={60} value={item} onChange={e=>write(e.target.value)} onKeyDown={e=>{if(e.key==='Enter'){e.preventDefault();e.currentTarget.closest('section')?.querySelector('button')?.click()}}}/></label>
 <button type="button" disabled={!item.trim()||options.length>=30||options.some(o=>o.toLowerCase()===item.trim().toLowerCase())} onClick={()=>{change([...options,item.trim()]);write('')}}><Plus size={16}/>Adicionar</button>
 <ul>{options.map(o=><li key={o}>{o}<button type="button" aria-label={'Excluir '+o} disabled={options.length<=1} onClick={()=>change(options.filter(i=>i!==o))}><X size={15}/></button></li>)}</ul></section>:<>
 <b>{name} · {statusName(p)}</b>
 {until&&<p>{p?.type} {p?.reason} · Até {until} (hora local)</p>}
 <p>{{suspend:'A suspensão bloqueia novos atendimentos pelo prazo informado.',release:'O agente poderá voltar a receber conversas conforme a disponibilidade.',pause:'Novas conversas ficam bloqueadas durante a pausa.',resume:'Você voltará a receber conversas se estiver no seu turno.',availability:suspended?'Apenas a supervisão pode retirar a suspensão.':'Fique online para receber novos atendimentos.',types:''}[action]}</p>
 {action==='pause'&&<label>Tipo de pausa<select name="type" required>{types.map(t=><option key={t}>{t}</option>)}</select></label>}
 {(action==='pause'||action==='suspend')&&<><label>Motivo<input name="reason" maxLength={250} required/></label><label>Duração em minutos<input type="number" name="minutes" required min={1} max={10080} defaultValue={15}/></label></>}
 </>}
 <div>{!target&&live&&!configure&&<button type="button" onClick={()=>submit({disponivel:false})}>Ficar indisponível</button>}
 {(!suspended||target||configure)&&<button disabled={configure&&(!options.length||!!item.trim())} className={action==="suspend"?"danger":"primary"}>{action==='pause'&&<PauseCircle size={16}/>}{({types:'Salvar',availability:'Ficar online',pause:'Pausar',resume:'Retomar',suspend:'Suspender',release:'Retirar suspensão'})[action]}</button>}</div>
 </form></dialog></>
}
