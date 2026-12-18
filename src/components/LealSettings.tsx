import {useEffect,useState} from 'react'
export const lealPages=new Map(Object.entries({
 'Sistema/Horário de Atendimento':'hours','Sistema/Mensagens pré-definidas':'replies',
 'Sistema/Classificação de contatos':'contactClasses','Sistema/Categoria':'categories','Sistema/Ver/editar classificações':'classes',
 'Flow/Edição de Mensagens':'texts','Flow/Emulador do Flow':'test','Flow/Variáveis Globais Flow':'projects'
}))
type Config={enabled:boolean;start:string;end:string;days:number[];direct:string;[k:string]:string|boolean|number[]|string[]}
const url='/api/admin/leal',days=['Dom','Seg','Ter','Qua','Qui','Sex','Sáb']
export function LealSettings({name,close}:{name:string;close:()=>void}){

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
 return <section className="it-report nx-inline lm-settings" aria-label={name}>
 <header>{page==='test'?'Testar Flow':page==='projects'?'Variáveis globais':page==='classes'?'Classificações de atendimento':name.replace('/',' › ')}<button onClick={close} aria-label="Fechar">×</button></header>
 {c&&<form onSubmit={e=>{e.preventDefault();void submit(e.currentTarget)}}>
 {page==='projects'&&<>
 <p>Use as variáveis entre chaves nas respostas do Flow. Para a conta atual, o expediente é de {String(c.start)} às {String(c.end)}.</p>
 <code>{'{nome} · {canal} · {dia} · {hora} · {periodo} · {saudacao} · {inicio} · {fim} · {servico} · {empreendimento}'}</code>
 <label>Variáveis de texto da empresa · uma por linha<textarea rows={4} name="globals" placeholder="empresa=Leal Moreira" defaultValue={(c.globals as string[]).join('\n')}/></label>
 <small>Use apenas textos públicos. Esses valores podem aparecer nas mensagens enviadas ao cliente.</small>
 </>}
 {page==='hours'?<>
 <label><input name="enabled" type="checkbox" defaultChecked={c.enabled}/> Ativar triagem Leal Moreira nesta empresa</label>
 <small>Ao ativar, a triagem assume as novas conversas automáticas sem agente ou serviço. Fuso de Belém.</small>
 <div>{days.map((d,i)=><label key={d}><input type="checkbox" name="days" value={i} defaultChecked={c.days.includes(i)}/>{d} </label>)}</div>
 <div><label>Início <input required type="time" name="start" defaultValue={c.start}/></label><label> Fim <input required type="time" name="end" defaultValue={c.end}/></label></div>
 <label><input name="escalate" type="checkbox" defaultChecked={!!c.escalate}/> Encaminhar após duas mensagens seguidas sem entendimento</label>
 <label><input name="projectInfo" type="checkbox" defaultChecked={!!c.projectInfo}/> Informar localização, fase e link de materiais nas consultas comerciais</label>
 <small>Ative somente se os links cadastrados nos empreendimentos forem públicos.</small>
 <label>Destino para “Falar com atendente” <select name="direct" defaultValue={c.direct}>{['Relacionamento','Comercial','CX'].map(x=><option key={x}>{x}</option>)}</select></label>
 </>:page==='test'?<>
 <small>O teste usa o fluxo salvo e não envia mensagens ao cliente.</small>
 <div><select aria-label="Canal" name="channel"><option>WhatsApp</option><option>Instagram</option><option>Webchat</option></select>
</div>
 <div className="it-thread">{chat.map((line,i)=><article key={i} className={i%2?'':'out'} style={{whiteSpace:'pre-wrap'}}><b>{i%2?'NEXO':'Você'}</b>{line}</article>)}</div>
 <div><select aria-label="Dia" name="day" defaultValue="1">{days.map((d,i)=><option value={i} key={d}>{d}</option>)}</select><input required aria-label="Hora" type="time" name="time" defaultValue="10:00"/></div>
 <input name="name" placeholder="Nome fictício" maxLength={100}/><input required name="text" placeholder="Mensagem de teste" maxLength={500}/>
 <button type="button" onClick={()=>{reset(crypto.randomUUID?.()||Math.random().toString(36).slice(2));change('welcome');log([]);status('')}}>Reiniciar conversa</button>
 </>:page==='texts'?Object.entries({welcome:'Boas-vindas',client:'Já sou cliente',handoff:'Transferência · {servico}',away:'Fora do horário · {inicio} e {fim}',fallback:'Não entendi'}).map(([k,label])=><label key={k}>{label}<textarea rows={3} required name={k} defaultValue={String(c[k])}/></label>):
 <label>{page==='projects'?'Empreendimentos do Comercial':page==='replies'?'Respostas rápidas · use {nome} para personalizar':'Sugestões para o agente'} · uma por linha<textarea rows={12} name={page} required={['classes','categories'].includes(page)} defaultValue={(c[page] as string[]).join('\n')}/></label>}
 <button className="btn btn-acao" disabled={msg==='Aguarde…'}>{page==='test'?'Simular':'Salvar'}</button>
 </form>}
 <p style={{whiteSpace:'pre-wrap'}} role="status">{msg}</p></section>
}
