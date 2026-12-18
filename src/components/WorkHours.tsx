import {useState} from 'react'
import {CalendarDays, Copy, Plus, Trash2, X} from 'lucide-react'
import {DeskHeading,EmptyPanel} from './WorkspaceParts'

type Period={days:number[],start:string,end:string}
export type Shift={id:string,name:string,slots:Period[],exceptions:string[],active?:boolean}
type Props={rows:Shift[],busy:boolean,save:(row:Shift)=>Promise<boolean>,counts:(id:string)=>string}
const week=['Dom','Seg','Ter','Qua','Qui','Sex','Sáb']
const weekday=[1,2,3,4,5]
const fresh=():Shift=>({name:'',id:'',slots:[{days:weekday,start:'08:00',end:'18:00'}],exceptions:[]})

export function WorkHours({rows,busy,save,counts}:Props){
 const [draft,set]=useState<Shift>()
 const [day,date]=useState('')
 const start=(s?:Shift)=>{date('');set(s)}
 const patch=(i:number,change:Partial<Period>)=>{
  if(draft)set({...draft,slots:draft.slots.map((r,j)=>i===j?{...r,...change}:r)})
 }
 return <>
  <DeskHeading icon={CalendarDays} title={draft?draft.id?'Editar grupo de horário':'Novo grupo de horário':'Grupos de horário'}
    hint="Fuso de Belém · Os horários limitam novas atribuições. Conversas em andamento permanecem disponíveis.">
    {!draft&&<button className="primary" onClick={()=>start(fresh())}><Plus size={16}/>Novo grupo</button>}
  </DeskHeading>
  {draft?<form className="it-editor" onSubmit={async e=>{
    e.preventDefault()
    if(await save({...draft,exceptions:[...new Set([...draft.exceptions,...(day?[day]:[])])]}))start()
  }}>
   <label>Nome do grupo<input required maxLength={70} value={draft.name} placeholder="Ex. Comercial • Plantão" onChange={e=>set({...draft,name:e.target.value})}/></label>
   <div className="it-hint">{draft.id?counts(draft.id):'Depois de salvar, vincule o grupo a um perfil ou agente.'}</div>
   <fieldset className="it-periods"><legend>Expediente semanal</legend>
    {draft.slots.map((slot,i)=><div key={i} className="it-period">
     <div className="it-days" role="group" aria-label={'Dias do período '+(i+1)}>
      {week.map((label,n)=><button type="button" key={n} aria-pressed={slot.days.includes(n)} onClick={()=>patch(i,{days:slot.days.includes(n)?slot.days.filter(x=>x!==n):[...slot.days,n].sort()})}>{label}</button>)}
     </div>
     <label>Início<input type="time" required value={slot.start} onChange={e=>patch(i,{start:e.target.value})}/></label>
     <label>Fim<input type="time" required value={slot.end} onChange={e=>patch(i,{end:e.target.value})}/></label>
     <button type="button" aria-label={'Remover período '+(i+1)} disabled={draft.slots.length===1} onClick={()=>set({...draft,slots:draft.slots.filter((_,j)=>j!==i)})}><Trash2 size={16}/></button>
    </div>)}
    <div className="it-actions"><button type="button" disabled={draft.slots.length>=21} onClick={()=>set({...draft,slots:[...draft.slots,{days:[],start:'13:00',end:'18:00'}]})}><Plus size={15}/>Adicionar período</button>
    <small>Para incluir uma pausa, crie um período antes e outro depois dela.</small></div>
   </fieldset>
   <fieldset className="it-exceptions"><legend>Feriados e folgas</legend>
    <input type="date" value={day} aria-label="Data sem expediente" onChange={e=>date(e.target.value)}/>
    <button type="button" disabled={!day||draft.exceptions.includes(day)} onClick={()=>{set({...draft,exceptions:[...draft.exceptions,day].sort()});date('')}}>Adicionar data</button>
    {draft.exceptions.map(d=><button key={d} type="button" title="Remover data" onClick={()=>set({...draft,exceptions:draft.exceptions.filter(x=>x!==d)})}>{d.split('-').reverse().join('/')}<X size={14}/></button>)}
   </fieldset>
   <div className="it-actions"><button type="button" disabled={busy} onClick={()=>start()}>Cancelar</button><button className="primary" disabled={busy}>Salvar grupo</button></div>
  </form>:!rows.length?<EmptyPanel icon={CalendarDays} title="Nenhum grupo de horário">Crie um grupo para definir turnos da equipe. O horário de triagem do bot continua em Sistema.</EmptyPanel>:
  <div className="it-table"><table><thead><tr><th>Grupo</th><th>Expediente</th><th>Vínculos</th><th>Agora</th><th/></tr></thead>
  <tbody>{rows.map(g=><tr key={g.id}><td><b>{g.name}</b></td>
    <td>{g.slots.map((r,i)=><div key={i}>{r.days.map(d=>week[d]).join(', ')} · {r.start} – {r.end}</div>)}{g.exceptions.length>0&&<small>{g.exceptions.length} datas sem expediente</small>}</td>
    <td>{counts(g.id)}</td><td><span className={g.active?'online':'it-badge'}>{g.active?'Em turno':'Fora do turno'}</span></td>
    <td><div className="it-actions"><button onClick={()=>start(g)}>Editar</button><button title="Duplicar grupo" aria-label={'Duplicar '+g.name} onClick={()=>start({...g,id:'',name:(g.name.slice(0,60)+' (cópia)')})}><Copy size={15}/></button></div></td></tr>)}</tbody></table></div>}
 </>
}
