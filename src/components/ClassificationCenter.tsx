import {useEffect,useState} from 'react'
import {Tags,Save,ContactRound,Folders,ListChecks} from 'lucide-react'
import {DeskHeading} from './WorkspaceParts'
export const classificationKeys=['contactClasses','categories','classes'] as const
type Key=typeof classificationKeys[number]
type Values=Record<Key,string>
const labels={
 contactClasses:['Classificação de contatos','Identifica o relacionamento no cadastro do contato.','Lead, Cliente, Perdido'],
 categories:['Categoria de atendimento','Define o assunto de cada protocolo.','Comercial, CX, Relacionamento'],
 classes:['Classificação de atendimento','Motivo ou resultado obrigatório no encerramento.','Informação, Solicitação, Reclamação']
}
const url='/api/admin/leal'
export function ClassificationCenter({initial}:{initial:Key}){
 const [key,choose]=useState<Key>(initial)
 const [draft,edit]=useState<Values>(),[saved,record]=useState<Values>()
 const [busy,wait]=useState(false),[error,warn]=useState(''),[notice,tell]=useState(''),[version,reload]=useState(0)
 useEffect(()=>{
  const controller=new AbortController()
  warn('')
  fetch(url,{signal:controller.signal,cache:'no-store'}).then(async r=>{
   if(!r.ok)throw Error()
   const payload=await r.json()
   const values=Object.fromEntries(classificationKeys.map(k=>[k,payload[k].join('\n')])) as Values
   if(!controller.signal.aborted){edit(values);record(values)}
  }).catch(()=>{if(!controller.signal.aborted)warn('Não foi possível carregar as listas.')})
  return ()=>controller.abort()
 },[version])
 const entries=(draft?.[key]||'').split('\n').map(v=>v.trim()).filter(Boolean)
 const dirty=draft?.[key]!==saved?.[key]
 async function save(){
  if(!draft||!saved||busy)return
  warn('');tell('')
  if(entries.length>200||new Set(entries).size!==entries.length||entries.some(v=>v.length>1000)){warn('Use até 200 opções distintas com até 1.000 caracteres cada.');return}
  if(!entries.length&&(key!=='contactClasses'||!confirm('Remover todas as sugestões de classificação de contatos?')))return
  wait(true)
  try{
   const res=await fetch(url,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({[key]:entries})})
   if(!res.ok)throw Error()
   const value=(await res.json())[key].join('\n')
   record({...saved,[key]:value});edit({...draft,[key]:value});tell('Lista salva.')
  }catch{warn('Não foi possível salvar. Confira as opções e tente novamente.')}finally{wait(false)}
 }
 return <div className="it-desk nx-class"><section>
  <DeskHeading icon={Tags} title="Central de classificação" hint="Configure as opções disponíveis no cadastro e no encerramento."/>
  <div className="nx-tabs" role="tablist" aria-label="Listas de classificação">
   {classificationKeys.map((k,i)=><button key={k} id={'tab-'+k} type="button" role="tab" aria-selected={k===key} aria-controls="class-panel" tabIndex={k===key?0:-1} disabled={busy} onClick={()=>{choose(k);tell('');if(draft)warn('')}} onKeyDown={e=>{
    const j=({ArrowRight:(i+1)%3,ArrowLeft:(i+2)%3,Home:0,End:2} as Record<string,number>)[e.key]
    if(j===undefined)return
    e.preventDefault();const b=document.getElementById('tab-'+classificationKeys[j]);b?.click();b?.focus()
   }}>{[<ContactRound size={16}/>,<Folders size={16}/>,<ListChecks size={16}/>][i]}{labels[k][0]}{draft?.[k]!==saved?.[k]&&<small>Alterada</small>}</button>)}
  </div>
  <div id="class-panel" role="tabpanel" aria-labelledby={'tab-'+key}>
   {error&&<p role="alert">{error} {!draft&&<button onClick={()=>reload(v=>v+1)}>Tentar novamente</button>}</p>}
   {!draft?!error&&<p role="status">Carregando listas…</p>:<form onSubmit={e=>{e.preventDefault();save()}}>
    <p>{labels[key][1]}</p>
    <label htmlFor="class-items">Opções disponíveis · {entries.length} de 200</label>
    <small id="class-help">Uma por linha. Exemplos incluem {labels[key][2]}.</small>
    <textarea aria-describedby="class-help" id="class-items" rows={9} disabled={busy} required={key!=='contactClasses'} value={draft[key]} onChange={e=>{edit({...draft,[key]:e.target.value});tell('');warn('')}}/>
    {!entries.length&&key!=='contactClasses'&&<p role="alert">Inclua pelo menos uma opção.</p>}
    <div className="it-actions"><span role="status">{notice||(dirty?'Alterações não salvas':'')}</span><button type="button" disabled={!dirty||busy} onClick={()=>{if(saved)edit({...draft,[key]:saved[key]});warn('')}}>Desfazer</button>
    <button className="primary" disabled={!dirty||busy||(!entries.length&&key!=='contactClasses')}><Save size={16}/>{busy?'Salvando…':'Salvar lista'}</button></div>
   </form>}
  </div>
 </section></div>
}
