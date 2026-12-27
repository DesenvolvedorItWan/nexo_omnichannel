import {useEffect,useState} from 'react'
import {BookmarkPlus,Trash2,RotateCcw} from 'lucide-react'

type View={id:string,name:string,criteria:{service:string,status:string,sort:string,channel?:string,agent?:string,from?:string,to?:string,campaign?:string}}
type Props={criteria:View['criteria'],apply:(c:View['criteria'])=>void,services:string[]}
const endpoint='/api/conversas/views'

export function InboxViews({criteria,apply,services}:Props){
 const [items,set]=useState<View[]>([]), [title,name]=useState(''), [editing,edit]=useState(false)
 const [busy,wait]=useState(false),[error,warn]=useState('')
 const selected=items.find(v=>(Object.keys(criteria) as (keyof View['criteria'])[]).every(k=>(v.criteria[k]||'')===(criteria[k]||'')))
 async function sync(body?:object,signal?:AbortSignal){
  wait(true);warn('')
  try{
   const res=await fetch(endpoint,body?{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)}:{cache:'no-store',signal})
   const data=await res.json()
   if(!res.ok||!Array.isArray(data.views))throw Error(data.error||'Visualizações indisponíveis.')
   set(data.views);edit(false);name('')
  }catch(e){if(!signal?.aborted)warn((e as Error).message)}
  finally{if(!signal?.aborted)wait(false)}
 }
 useEffect(()=>{const ac=new AbortController();void sync(undefined,ac.signal);return ()=>ac.abort()},[])
 return <div className="op-filters">
  <select aria-label="Situação" value={criteria.status} onChange={e=>apply({...criteria,status:e.target.value})}>
   <option value="all">Todas as situações</option><option value="unread">Não lidas</option>
   <option value="waiting">Aguardando resposta</option><option value="late">SLA vencido</option><option value="pending">Pendentes</option><option value="queue">Na fila</option><option value="assigned">Em atendimento</option>
  </select>
  <select aria-label="Ordenação" value={criteria.sort} onChange={e=>apply({...criteria,sort:e.target.value})}>
   <option value="newest">Mais recentes</option><option value="oldest">Mais antigas</option>
  </select>
  <button title="Limpar filtros" aria-label="Limpar filtros" onClick={()=>apply({service:'',status:'all',sort:'newest'})}><RotateCcw/></button>
  <span className="op-right"/>
  {!!items.length&&<select aria-label="Visualizações salvas" value={selected?.id||''} onChange={e=>{
    const item=items.find(v=>v.id===e.target.value)
    if(item)apply({...item.criteria,service:item.criteria.service||''})
  }}><option value="" disabled>Minhas visualizações</option>
  {items.map(v=><option key={v.id} value={v.id} disabled={!!v.criteria.service&&!services.includes(v.criteria.service)}>{v.name}</option>)}</select>}
  {selected&&<button title="Excluir visualização" disabled={busy} onClick={()=>{if(confirm('Excluir a visualização “'+selected.name+'”?'))void sync({action:'delete',id:selected.id})}}><Trash2/></button>}
  {!editing?<button disabled={busy} aria-label="Salvar filtros" title="Salvar filtros" onClick={()=>edit(true)}><BookmarkPlus/></button>:
   <form onSubmit={e=>{e.preventDefault();void sync({action:'save',name:title,criteria})}}>
    <input autoFocus aria-label="Nome da visualização" placeholder="Nome da visualização" maxLength={50} required value={title} onChange={e=>name(e.target.value)}/>
    <button disabled={busy||!title.trim()}>Salvar</button><button type="button" onClick={()=>edit(false)}>Cancelar</button>
   </form>}
  {error&&<small role="alert">{error}</small>}
 </div>
}
