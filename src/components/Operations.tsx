import {RefreshCw} from 'lucide-react'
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
 return <div className="it-desk"><section>
  <DeskHeading icon={Activity} title="Filas e infraestrutura" hint="Ambiente compartilhado pelas empresas · atualização a cada 30 segundos"/>
  <div className="it-tools"><IconAction icon={RefreshCw} label="Atualizar" onClick={()=>refresh(v=>v+1)}/>
  {data?.horizon&&<a href="/horizon" target="_blank" rel="noreferrer">Abrir Horizon</a>}</div>
  {error?<p role="alert">Não foi possível consultar a infraestrutura.</p>:!data?<p>Consultando serviços…</p>:<>
   <div className="it-table"><table><thead><tr><th>Serviço</th><th>Situação</th></tr></thead><tbody>
   <tr><td>Redis</td><td>{data.redis?'Conectado':data.driver==='redis'?'Sem conexão':'Fora da configuração local'}</td></tr>
   <tr><td>Reverb</td><td>{online?'Canal conectado':'Atualização periódica'}</td></tr>
   <tr><td>Horizon</td><td>{data.horizon?'Em execução':'Sem supervisor ativo'}</td></tr>
   <tr><td>Sessões e cache</td><td>{data.session} · {data.cache}</td></tr>
   </tbody></table></div>
   <h3>Filas de processamento</h3>
   <div className="it-table"><table><thead><tr><th>Fila</th><th>Driver</th><th>Trabalhos na fila</th></tr></thead>
   <tbody>{data.queues.map(q=><tr key={q.name}><td>{q.name}</td><td>{data.driver}</td><td>{q.count??'Indisponível'}</td></tr>)}</tbody></table></div>
  </>}
 </section></div>
}