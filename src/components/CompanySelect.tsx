import {useRede,abrirUnidade} from '../lib/rede'
import {useState} from 'react'
export function CompanySelect({editing=false,required=false}:{editing?:boolean;required?:boolean}){
 const network=useRede()
 const [busy,lock]=useState(false),[error,warn]=useState('')
 const [pending,requestChange]=useState('')
 const choices=network.empresas.map(e=>({name:e.nome,id:e.id,unit:e.unidades.find(u=>u.principal&&u.status==='ativa')||e.unidades.find(u=>u.status==='ativa')})).filter(e=>e.unit)
 async function change(id:string,confirmed=false){
  const target=choices.find(c=>c.id===id)
  if(!target?.unit||id===network.empresaAtual?.id)return
  if(editing&&required&&!confirmed){requestChange(id);return}
  if(editing&&!required&&!window.confirm('Trocar a conta ativa e descartar alterações não salvas?'))return
  lock(true)
  try{await abrirUnidade(target.unit.id,'dashboard')}catch(e){lock(false);warn((e as Error).message)}
 }
 return <><label><span>Conta{required&&<b className="cm-required" aria-hidden="true"> *</b>}</span><select required={required} aria-label="Conta" disabled={busy||choices.length<2} value={network.empresaAtual?.id||''} onChange={e=>change(e.target.value)}>
 {choices.map(c=><option key={c.id} value={c.id}>{c.name}</option>)}
 </select>{error&&<span role="alert">{error}</span>}</label>
 {pending&&<div className="cm-confirm"><div>Trocar para {choices.find(c=>c.id===pending)?.name} e descartar as alterações desta tela?</div>
  <button type="button" disabled={busy} onClick={()=>requestChange('')}>Permanecer</button>
  <button type="button" disabled={busy} onClick={()=>void change(pending,true)}>Trocar conta</button>
 </div>}</>
}