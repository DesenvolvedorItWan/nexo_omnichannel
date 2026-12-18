import {useEffect,useState} from 'react'
import {Bot} from 'lucide-react'
import {DeskHeading} from './WorkspaceParts'
type Config={variable:string,bot:{project:string,contexts:string,enabled:boolean},ready:boolean}
export function FlowConfig(){
 const [data,set]=useState<Config>(),[status,tell]=useState(''),[busy,lock]=useState(false)
 useEffect(()=>{fetch('/api/admin/leal/flow').then(r=>r.json()).then(set).catch(()=>tell('Erro ao carregar o fluxo.'))},[])
 async function submit(form:HTMLFormElement){
  const b=Object.fromEntries(new FormData(form))
  lock(true)
  try{
   const r=await fetch('/api/admin/leal/dialogflow',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({...b,enabled:!!b.enabled})})
   const j=await r.json()
   if(!r.ok)throw Error(j.error)
   tell('Configuração salva.')
  }catch(e){tell((e as Error).message)}finally{lock(false)}
 }
 return <div className="it-desk"><section><DeskHeading icon={Bot} title="Dialogflow ES" hint="Português do Brasil · região global"/>
 {status&&<p role="status">{status}</p>}
 {data&&<form className="it-editor" onSubmit={e=>{e.preventDefault();submit(e.currentTarget)}}>
 <label>ID do projeto Google Cloud<input required name="project" defaultValue={data.bot.project}/></label>
 <label>Contextos de entrada separados por vírgula<input name="contexts" defaultValue={data.bot.contexts}/></label>
 <label><input type="checkbox" name="enabled" disabled={!data.ready} defaultChecked={data.bot.enabled&&data.ready}/>Ativar identificação por intenção</label>
 <p>{data.ready?'Credencial indicada no servidor.':'Configure o caminho do JSON da conta de serviço na variável '+data.variable+' do servidor.'} Intenções aceitas incluem Comercial, CX, Relacionamento e Atendimento. Em caso de falha, o fluxo local continua.</p>
 <div className="it-actions"><button disabled={busy} className="primary">Salvar configuração</button></div>
 </form>}</section></div>
}