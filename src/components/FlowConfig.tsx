import {useEffect,useState} from 'react'
import {Bot,KeyRound,Save} from 'lucide-react'
import {DeskHeading} from './WorkspaceParts'
type Config={services:{id:string;nome:string}[],variable:string,bot:{project:string,contexts:string,enabled:boolean},ready:boolean}
export function FlowConfig(){
 const [data,set]=useState<Config>(),[status,tell]=useState(''),[busy,lock]=useState(false)
 const [service,select]=useState('')
 useEffect(()=>{
  const abort=new AbortController()
  set(undefined)
  fetch('/api/admin/dialogflow?service='+encodeURIComponent(service),{signal:abort.signal})
   .then(r=>{if(!r.ok)throw Error();return r.json()})
   .then(value=>{if(!abort.signal.aborted)set(value)})
   .catch(()=>{if(!abort.signal.aborted)tell('Erro ao carregar o fluxo.')})
  return ()=>abort.abort()
 },[service])
 async function submit(form:HTMLFormElement){
  const b=Object.fromEntries(new FormData(form))
  lock(true)
  try{
   const r=await fetch('/api/admin/dialogflow',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({...b,service,enabled:!!b.enabled})})
   const j=await r.json()
   if(!r.ok)throw Error(j.error)
   set(j);tell('Configuração salva.')
  }catch(e){tell((e as Error).message)}finally{lock(false)}
 }
 return <div className="it-desk"><section><DeskHeading icon={Bot} title="Dialogflow ES" hint="Português do Brasil · região global"/>
 {status&&<p role="status">{status}</p>}
 {data&&<form key={service} className="mk-settings" onSubmit={e=>{e.preventDefault();submit(e.currentTarget)}}>
 <h3><KeyRound size={17}/>Conta de serviço<span className="mk-tag" data-hue={data.ready?'green':'amber'}>{data.ready?'Credencial configurada':'Credencial pendente'}</span></h3>
 <label>Aplicar a<select disabled={busy} value={service} onChange={e=>{tell('');select(e.target.value)}}><option value="">Configuração da empresa</option>{data.services.map(s=><option key={s.id} value={s.id}>{s.nome}</option>)}</select></label>
 <label>ID do projeto Google Cloud<input required name="project" defaultValue={data.bot.project}/></label>
 <label>Contextos de entrada separados por vírgula<input name="contexts" defaultValue={data.bot.contexts}/></label>
 <label><input type="checkbox" name="enabled" disabled={!data.ready} defaultChecked={data.bot.enabled&&data.ready}/>Habilitar a integração</label>
 <details><summary>Credenciais e roteamento</summary>
 {!data.ready&&<p>Configure o caminho do JSON da conta de serviço em <code>{data.variable}</code> no servidor.</p>}
 <p>Salvar aqui não ativa o roteamento automático. O nó Robô usa uma conexão própria.</p></details>
 <div className="it-actions"><button disabled={busy} className="primary"><Save size={16}/>Salvar configuração</button></div>
 </form>}</section></div>
}