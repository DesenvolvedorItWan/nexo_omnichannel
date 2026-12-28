import {useEffect,useState} from 'react'
import {Clock3,History,ScanSearch,ShieldCheck} from 'lucide-react'
import {DeskHeading} from './WorkspaceParts'
import './privacy.css'

const fields=['media','messages','contact'] as const
type Field=typeof fields[number]
const labels={media:'Anexos',messages:'Mensagens e notas',contact:'Dados do contato'}
const effects={media:'Excluir anexos e referências',messages:'Limpar textos, notas, resultados e dados do fluxo',contact:'Desidentificar cadastro e remover vínculos locais'}
type Policy={revision:number}&Partial<Record<Field,number>>
type Data={company:string;unit:string;unitName:string;policy:Policy;canApply:boolean;events:{at:string;event:string;actor:string;code?:number;after?:Policy;actions?:Field[]}[]}
type Plan={code:number;days:number|null;actions:Field[];blocked:string[];counts:Record<string,number>;ticket:string|null;revision:number}

async function request<T>(path='',body?:object):Promise<T>{
 const res=await fetch('/api/admin/privacy'+path,{cache:'no-store',...body&&{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)}})
 if(!res.ok)throw Error(({403:'Confira sua permissão e, ao aplicar, sua senha.',404:'Contato não encontrado nesta unidade.',409:'Dados alterados ou confirmação vencida. Atualize a página e simule novamente.',422:'Confira os prazos, o código e a confirmação.',429:'Muitas tentativas. Aguarde um minuto.'} as Record<number,string>)[res.status]||'Não foi possível confirmar o resultado. Confira o histórico antes de tentar novamente.')
 return res.json()
}

export default function Privacy(){
 const [data,set]=useState<Data>(),[plan,show]=useState<Plan>(),[busy,lock]=useState(false),[notice,notify]=useState(''),[dirty,edit]=useState(false)
 function run(task:()=>Promise<void>){
  lock(true);notify('')
  task().catch(e=>notify(e.message)).finally(()=>lock(false))
 }
 useEffect(()=>{run(async()=>set(await request<Data>()))},[])
 return <div className="it-desk nx-privacy"><section>
  <DeskHeading icon={ShieldCheck} title="Privacidade e retenção" hint={data?[data.company,data.unitName].join(' · '):'Administração'}>
   <strong>{data?.canApply?'Execução manual autorizada':'Somente simulação'}</strong>
  </DeskHeading>
  <div className="pr-body" aria-busy={busy}>
   {notice&&<p role="alert">{notice}</p>}
   {data?<><div className="pr-grid">
    <form key={data.policy.revision} onChange={()=>{edit(true);show(undefined)}} onSubmit={e=>{
     e.preventDefault()
     const fd=new FormData(e.currentTarget)
     const [media,messages,contact]=fields.map(k=>Number(fd.get(k)))
     if(media>messages||messages>contact)return notify('Defina os prazos em ordem crescente ou igual, dos anexos até o contato.')
     run(async()=>{
      await request('/policy',{unit:data.unit,revision:data.policy.revision,media,messages,contact})
      set(await request<Data>());edit(false);notify('Prazos salvos. Nenhuma limpeza foi executada.')
     })
    }}>
     <h3><Clock3/>Prazos da empresa</h3>
     <p>Dias desde a última atividade. Vale para todas as unidades de {data.company}. Salvar não programa exclusões.</p>
     <fieldset disabled={busy}>{fields.map(k=><label key={k}>{labels[k]}<input name={k} type="number" required min={1} max={36500} defaultValue={data.policy[k]}/>dias</label>)}
     <button disabled={!dirty}>Salvar prazos</button></fieldset>
    </form>
    <article>
     <h3><ScanSearch/>Simular impacto</h3>
     <p>Consulte um contato de {data.unitName} sem alterar seus dados.</p>
     <form onSubmit={e=>{
      e.preventDefault()
      const code=Number(new FormData(e.currentTarget).get('code'))
      show(undefined)
      run(async()=>{
       const result=await request<Plan>('/preview',{unit:data.unit,code})
       if(result.revision!==data.policy.revision)throw Error('Os prazos mudaram. Atualize a página.')
       show(result)
      })
     }}><fieldset disabled={busy||dirty}><label>Código do contato<input name="code" type="number" min={1} required onChange={()=>show(undefined)}/></label>
     <button>Simular</button></fieldset></form>
     {dirty&&<p>Salve os novos prazos antes de simular.</p>}
     {plan&&<div aria-live="polite">
      <p>Contato {plan.code} · {plan.days===null?'Data desconhecida':plan.days+' dias sem atividade'}</p>
      <p>{plan.counts.protocols} protocolos · {plan.counts.messages} mensagens · {plan.counts.notes} notas · {plan.counts.media} anexos</p>
      {plan.blocked.length?<div role="alert"><b>Operação bloqueada</b>{plan.blocked.map(m=><div key={m}>{m}</div>)}</div>:<><b>Ações previstas</b><ul>{plan.actions.map(k=><li key={k}>{effects[k]}</li>)}</ul></>}
      {data.canApply&&plan.ticket&&!plan.blocked.length&&<form onSubmit={e=>{
       e.preventDefault()
       if(!window.confirm('Aplicar as ações irreversíveis ao contato '+plan.code+' de '+data.unitName+'?'))return
       const values=Object.fromEntries(new FormData(e.currentTarget))
       show(undefined)
       run(async()=>{
        await request('/apply',{...values,unit:data.unit,ticket:plan.ticket,reviewed:true})
        set(await request<Data>());notify('Operação registrada no histórico.')
       })
      }}><fieldset disabled={busy}>
       <label>Motivo<select name="reason"><option value="retention">Prazo vencido</option><option value="request">Solicitação verificada</option></select></label>
       <label><input type="checkbox" required/>Revisei vínculos, backup e obrigações de guarda.</label>
       <label>Digite APLICAR {plan.code}<input name="confirm" autoComplete="off" required pattern={'APLICAR '+plan.code}/></label>
       <label>Sua senha<input type="password" name="current_password" autoComplete="current-password" required/></label>
       <button className="pr-danger">Aplicar em até 5 minutos</button>
      </fieldset></form>}
     </div>}
    </article>
   </div>
   <article><h3><History/>Histórico da unidade</h3>
    {!data.events.length&&<p>Nenhuma alteração registrada.</p>}
    {data.events.map((item,i)=><p key={i}><b>{item.event==='policy'?'Prazos atualizados · revisão '+item.after?.revision:'Contato '+item.code+' · '+item.actions?.map(k=>labels[k]).join(', ')}</b> · {new Date(item.at).toLocaleString('pt-BR')} · {item.actor}</p>)}
   </article></>:busy?'Consultando política…':null}
  </div>
 </section></div>
}
