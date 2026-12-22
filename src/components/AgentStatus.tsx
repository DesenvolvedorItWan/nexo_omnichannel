import {useRef} from 'react'
import {Clock3, PauseCircle, X} from 'lucide-react'
import './agentStatus.css'

export type Presence={status:'online'|'offline'|'paused'|'suspended'|'unavailable',type?:string,reason?:string,until?:number}
const labels={online:'Online',offline:'Offline',paused:'Em pausa',suspended:'Suspenso',unavailable:'Indisponível'}
export const statusName=(p?:Presence)=>p?labels[p.status]:'Offline'
export function AgentStatus({presence:p,name,target,types,configure,send}:{presence?:Presence,name:string,target?:string,types:string[],configure?:boolean,send:(data:object)=>unknown}){
 const ref=useRef<HTMLDialogElement>(null)
 const suspended=p?.status==='suspended', paused=p?.status==='paused', live=p?.status==='online'
 const action=configure?'types':target?suspended?'release':'suspend':paused?'resume':live?'pause':'availability'
 const title=configure?'Tipos de pausa':target?suspended?'Retirar suspensão':'Suspender agente':statusName(p)
 const until=p?.until?new Date(p.until*1000).toLocaleString('pt-BR',{dateStyle:'short',timeStyle:'short'}):''
 const submit=(body:object)=>{ref.current?.close();send(body)}
 return <>
 <button type="button" className={configure||target?'nx-state-action':'oc-presence'} onClick={()=>ref.current?.showModal()}>
 {configure?<Clock3 size={16}/>:target?null:<i className={live?'op-live ativo':'op-live'}/>}
 {!configure&&!target&&<span className="oc-operator">{name} · </span>}{title}</button>
 <dialog ref={ref} className="nx-status-dialog" aria-label={title}>
 <form onSubmit={e=>{
 e.preventDefault()
 const values=new FormData(e.currentTarget)
 if(configure)submit({action,types:String(values.get('types')).split('\n').map(x=>x.trim()).filter(Boolean)})
 else if(action==='availability')submit({disponivel:true})
 else submit({action,target,...(action==='pause'||action==='suspend'?{reason:values.get('reason'),minutes:Number(values.get('minutes')),type:values.get('type')||undefined}:{})})
 }}>
 <div><strong>{title}</strong><button type="button" aria-label="Fechar" onClick={()=>ref.current?.close()}><X size={18}/></button></div>
 {configure?<label>Um tipo por linha<textarea name="types" required rows={6} defaultValue={types.join('\n')}/></label>:<>
 <b>{name} · {statusName(p)}</b>
 {until&&<p>{p?.type} {p?.reason} · Até {until} (hora local)</p>}
 <p>Online permite receber conversas. Pausa e suspensão bloqueiam novas entradas até o prazo. Apenas a gestão pode retirar uma suspensão. Indisponível é uma escolha manual. Offline indica ausência de sinal há 90 segundos.</p>
 {action==='pause'&&<label>Tipo de pausa<select name="type" required>{types.map(t=><option key={t}>{t}</option>)}</select></label>}
 {(action==='pause'||action==='suspend')&&<><label>Motivo<input name="reason" maxLength={250} required/></label><label>Duração em minutos<input type="number" name="minutes" required min={1} max={10080} defaultValue={15}/></label></>}
 </>}
 <div>{!target&&live&&!configure&&<button type="button" onClick={()=>submit({disponivel:false})}>Ficar indisponível</button>}
 {(!suspended||target||configure)&&<button className="primary">{action==='pause'&&<PauseCircle size={16}/>}{({types:'Salvar',availability:'Ficar online',pause:'Pausar',resume:'Retomar',suspend:'Suspender',release:'Retirar suspensão'})[action]}</button>}</div>
 </form></dialog></>
}
