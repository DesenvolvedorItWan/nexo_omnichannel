import {Save,RotateCcw,Clock3,MessagesSquare,Building2,Play,X,Network,TextQuote} from 'lucide-react'
import {DeskHeading} from './WorkspaceParts'
const triage=[
 ['Sistema/Horário de Atendimento','Horário',Clock3],
 ['Flow/Textos da triagem anterior','Mensagens',MessagesSquare],
 ['Flow/Empreendimentos da triagem','Empreendimentos e variáveis',Building2],
 ['Flow/Testar triagem anterior','Testar triagem',Play]
] as const
import {useEffect,useState} from 'react'
export const lealPages=new Map(Object.entries({
 'Sistema/Horário de Atendimento':'hours','Sistema/Mensagens pré-definidas':'replies',
 'Sistema/Classificação de contatos':'contactClasses','Sistema/Categoria':'categories','Sistema/Ver/editar classificações':'classes',
 'Flow/Textos da triagem anterior':'texts','Flow/Testar triagem anterior':'test','Flow/Empreendimentos da triagem':'projects'
}))
type Config={enabled:boolean;start:string;end:string;days:number[];direct:string;[k:string]:string|boolean|number[]|string[]}
const url='/api/admin/leal',days=['Dom','Seg','Ter','Qua','Qui','Sex','Sáb']
export function LealSettings({name,close,navigate}:{name:string;navigate:(name:string)=>void;close:()=>void}){

 const [c,set]=useState<Config>(),[msg,status]=useState(''),[stage,change]=useState('welcome')
 const [session,reset]=useState(()=>crypto.randomUUID?.()||Math.random().toString(36).slice(2))
 const [chat,log]=useState<string[]>([])
 const page=lealPages.get(name)!
 useEffect(()=>{

  fetch(url,{cache:'no-store'}).then(r=>{if(!r.ok)throw Error();return r.json()}).then(set).catch(()=>status('Falha ao carregar configurações.'))

 },[])
 async function submit(form:HTMLFormElement){
  const data=new FormData(form)
  const body:Record<string,unknown>=Object.fromEntries(data)
  if(page==='hours'){
   body.days=data.getAll('days').map(Number)
   body.enabled=data.has('enabled')
   body.escalate=data.has('escalate')
   body.projectInfo=data.has('projectInfo')
  }else if(page==='projects'){
   body.projects=String(body.projects).split('\n').map(x=>x.trim()).filter(Boolean)
   body.globals=String(body.globals).split('\n').map(x=>x.trim()).filter(Boolean)
  }else if(page==='test'){
   body.day=Number(body.day);body.stage=stage;body.session=session
  }else if(page!=='texts')body[page]=String(body[page]).split('\n').map(x=>x.trim()).filter(Boolean)
  status('Aguarde…')
  try{
   const r=await fetch(url+(page==='test'?'/test':''),{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)})
   const result=await r.json().catch(()=>null)
   if(!r.ok||!result)throw Error(result?.error||'Confira os campos, dias e horários.')
   if(page==='test'){
    log(lines=>[...lines,String(body.text),result.reply]);change(result.stage)
    status([result.engine,result.link].filter(Boolean).join(' · ')+' · '+(result.service||'Assistente')+(result.project?' · '+result.project:'')+' · '+(result.open?'Dentro do horário':'Fora do horário'))
    ;(form.elements.namedItem('text') as HTMLInputElement).select()
   }else{if(page==='hours')window.dispatchEvent(new Event('itwan:hours'));set(result);status('Configuração salva para esta empresa.')}
  }catch(e){status((e as Error).message)}
 }
 const legacy=triage.some(([key])=>key===name)
 return <div className="it-desk"><section className="lm-settings" aria-label={name}>
 <DeskHeading icon={legacy?Network:TextQuote} title={legacy?'Triagem anterior':'Mensagens pré-definidas'} hint={legacy?'Triagem Leal Moreira · independente do editor de fluxos.':'Respostas rápidas para a equipe.'}>
 <button onClick={close} aria-label="Fechar" title="Fechar"><X size={17}/></button></DeskHeading>
 {legacy&&<nav className="nx-tabs" aria-label="Triagem anterior">{triage.map(([key,label,Icon])=><button key={key} aria-pressed={key===name} onClick={()=>navigate(key)}><Icon size={16}/>{label}</button>)}</nav>}
 {c&&<form data-kind={page} onSubmit={e=>{e.preventDefault();void submit(e.currentTarget)}}>
 {page==='projects'&&<>
 <p>Use as variáveis entre chaves nas respostas do Flow. Para a conta atual, o expediente é de {String(c.start)} às {String(c.end)}.</p>
 <code>{'{nome} · {canal} · {dia} · {hora} · {periodo} · {saudacao} · {inicio} · {fim} · {servico} · {empreendimento}'}</code>
 <label>Variáveis de texto da empresa · uma por linha<textarea rows={4} name="globals" placeholder="empresa=Leal Moreira" defaultValue={(c.globals as string[]).join('\n')}/></label>
 <small>Use apenas textos públicos. Esses valores podem aparecer nas mensagens enviadas ao cliente.</small>
 </>}
 {page==='hours'?<>
 <label><input name="enabled" type="checkbox" defaultChecked={c.enabled}/> Ativar triagem Leal Moreira nesta empresa</label>
 <small>Aplica-se a novas conversas sem agente ou serviço. Defina o fuso em Grupos de horário.</small>
 <div className="nx-week" role="group" aria-label="Dias de atendimento">{days.map((d,i)=><label key={d}><input type="checkbox" name="days" value={i} defaultChecked={c.days.includes(i)}/>{d} </label>)}</div>
 <div><label>Início <input required type="time" name="start" defaultValue={c.start}/></label><label> Fim <input required type="time" name="end" defaultValue={c.end}/></label></div>
 <label><input name="escalate" type="checkbox" defaultChecked={!!c.escalate}/> Transferir após duas mensagens seguidas sem entendimento</label>
 <label><input name="projectInfo" type="checkbox" defaultChecked={!!c.projectInfo}/> Mostrar localização, fase e materiais nas consultas comerciais</label>
 <small>Ative somente se os links cadastrados nos empreendimentos forem públicos.</small>
 <label>Destino para “Falar com atendente” <select name="direct" defaultValue={c.direct}>{['Relacionamento','Comercial','CX'].map(x=><option key={x}>{x}</option>)}</select></label>
 </>:page==='test'?<>
 <small>O teste usa o fluxo salvo e não envia mensagens ao cliente.</small>
 <div><select aria-label="Canal" name="channel"><option>WhatsApp</option><option>Instagram</option><option>Webchat</option></select>
</div>
 <div className="it-thread" aria-live="polite">{chat.map((line,i)=><article key={i} className={i%2?'':'out'} style={{whiteSpace:'pre-wrap'}}><b>{i%2?'NEXO':'Você'}</b>{line}</article>)}</div>
 <div><select aria-label="Dia" name="day" defaultValue="1">{days.map((d,i)=><option value={i} key={d}>{d}</option>)}</select><input required aria-label="Hora" type="time" name="time" defaultValue="10:00"/></div>
 <input name="name" aria-label="Nome fictício" placeholder="Nome fictício" maxLength={100}/><input required name="text" aria-label="Mensagem de teste" placeholder="Mensagem de teste" maxLength={500}/>
 <button type="button" onClick={()=>{reset(crypto.randomUUID?.()||Math.random().toString(36).slice(2));change('welcome');log([]);status('')}}><RotateCcw size={16}/>Reiniciar conversa</button>
 </>:page==='texts'?Object.entries({welcome:'Boas-vindas',client:'Já sou cliente',handoff:'Transferência · {servico}',away:'Fora do horário · {inicio} e {fim}',fallback:'Não entendi'}).map(([k,label])=><label key={k}>{label}<textarea rows={3} required name={k} defaultValue={String(c[k])}/></label>):
 <label>{page==='projects'?'Empreendimentos do Comercial':page==='replies'?'Respostas rápidas · use {nome} para personalizar':'Sugestões para o agente'} · uma por linha<textarea rows={12} name={page} required={['classes','categories'].includes(page)} defaultValue={(c[page] as string[]).join('\n')}/></label>}
 {page==='replies'&&<details><summary>Personalizar por serviço ou canal</summary><p>Comece a linha com o serviço e o canal. Exemplo <code>[Comercial|WhatsApp] Olá, {'{nome}'}! Podemos agendar uma visita?</code> Use * para todos, como em <code>[*|Instagram]</code>. Sem prefixo, a resposta é geral.</p></details>}
 <button className="primary" disabled={msg==='Aguarde…'}>{page==='test'?<><Play size={16}/>Simular</>:<><Save size={16}/>Salvar</>}</button>
 </form>}
 {msg&&<p style={{whiteSpace:'pre-wrap'}} role="status">{msg}</p>}</section></div>
}
