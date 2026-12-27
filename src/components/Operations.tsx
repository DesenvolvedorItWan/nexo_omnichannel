import {RefreshCw,Database,Radio,Layers,Server,ExternalLink,ListOrdered} from 'lucide-react'
import {useEffect,useState} from 'react'
import {Activity} from 'lucide-react'
import {IconAction,DeskHeading} from './WorkspaceParts'
import {useEventosPainel} from './useEventosPainel'
type Status={driver:string;redis:boolean;horizon:boolean;session:string;cache:string;queues:{name:string;count:number|null}[]}
export function Operations(){
 const [data,set]=useState<Status>(), [version,refresh]=useState(0), [error,warn]=useState(false)
 const [,signal]=useState(0)
 const online=useEventosPainel(signal)
 useEffect(()=>{
  let live=true
  async function check(){
   try{
    const res=await fetch('/api/admin/operations',{cache:'no-store'})
    if(!res.ok)throw Error()
    const status=await res.json()
    if(live){set(status);warn(false)}
   }catch{if(live)warn(true)}
  }
  void check()
  const interval=setInterval(check,30000)
  return ()=>{live=false;clearInterval(interval)}
 },[version])
 return <div className="it-desk mk-operations"><section>
  <DeskHeading icon={Activity} title="Filas e infraestrutura" hint="Ambiente compartilhado pelas empresas · atualização a cada 30 segundos"><IconAction icon={RefreshCw} label="Atualizar" onClick={()=>refresh(v=>v+1)}/>
  {data?.horizon&&<a href="/horizon" target="_blank" rel="noreferrer"><ExternalLink size={15}/>Abrir Horizon</a>}</DeskHeading>
  {error?<p role="alert">Não foi possível consultar a infraestrutura.</p>:!data?<p>Consultando serviços…</p>:<>
   <div className="mk-systems">
    {([
      [Database,'Redis',data.redis?'Conectado':data.driver==='redis'?'Sem conexão':'Fora da configuração local',data.redis?'green':data.driver==='redis'?'amber':'gray'],
      [Radio,'Reverb',online?'Canal conectado':'Atualização periódica',online?'green':'blue'],
      [Layers,'Horizon',data.horizon?'Em execução':'Sem supervisor ativo',data.horizon?'green':'amber'],
      [Server,'Sessões e cache',[data.session,data.cache].filter(Boolean).join(' · ')||'Sem dados','purple']
    ] as const).map(([Icon,label,state,tone])=><div key={label}><i className="mk-icon" data-hue={tone}><Icon size={19}/></i><div><strong>{label}</strong><small>{state}</small></div></div>)}
   </div>
   <div className="mk-queues"><h3><ListOrdered size={18}/>Filas de processamento<span className="mk-tag" data-hue="blue">{data.driver}</span></h3>
    {!!data.queues.length&&<table aria-label="Filas de processamento">
     <thead><tr><th scope="col">Fila</th><th scope="col">Trabalhos na fila</th></tr></thead>
     <tbody>{data.queues.map(q=><tr key={q.name}><th scope="row">{q.name}</th><td><span className="mk-tag" data-hue={q.count==null?'gray':q.count?'blue':'green'}>{q.count==null?'Indisponível':q.count===0?'Vazia':q.count+' na fila'}</span></td></tr>)}</tbody>
    </table>}
    {!data.queues.length&&<p>Nenhuma fila retornada.</p>}
   </div>
  </>}
 </section></div>
}