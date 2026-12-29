import {Pencil} from 'lucide-react'
import {useState} from 'react'
import {CalendarDays, Copy, Plus, Trash2, X} from 'lucide-react'
import {IconAction,DeskHeading,EmptyPanel} from './WorkspaceParts'

type Period={days:number[],start:string,end:string}
type Exception={type:'date'|'annual'|'range',date:string,until?:string,start?:string,end?:string}
export type Shift={id:string,name:string,slots:Period[],exceptions:Exception[],active?:boolean,openNow?:boolean,nextOpen?:string,timezone?:string,defaultGroup?:boolean}
type Props={timezone:string,defaultShift:string,rows:Shift[],busy:boolean,save:(row:Shift)=>Promise<boolean>,counts:(id:string)=>string}
const week=['Dom','Seg','Ter','Qua','Qui','Sex','Sáb']
const weekday=[1,2,3,4,5]
const fresh=():Shift=>({active:false,name:'',id:'',slots:[{days:weekday,start:'08:00',end:'18:00'}],exceptions:[]})

export function WorkHours({timezone,defaultShift,rows,busy,save,counts}:Props){
 const [draft,set]=useState<Shift>()
 const start=(s?:Shift)=>set(s?{...s,timezone,defaultGroup:!!s.id&&s.id===defaultShift}:undefined)
 const change=(i:number,row:Exception)=>draft&&set({...draft,exceptions:draft.exceptions.map((e,j)=>i===j?row:e)})
 const patch=(i:number,change:Partial<Period>)=>{
  if(draft)set({...draft,slots:draft.slots.map((r,j)=>i===j?{...r,...change}:r)})
 }
 return <>
  <DeskHeading icon={CalendarDays} title={draft?draft.id?'Editar grupo de horário':'Novo grupo de horário':'Grupos de horário'}
    hint={timezone+' · Turnos para novas atribuições. Conversas em andamento continuam disponíveis.'}>
    {!draft&&<button className="primary" onClick={()=>start(fresh())}><Plus size={16}/>Novo grupo</button>}
  </DeskHeading>
  {draft?<form className="it-editor" onSubmit={async e=>{
    e.preventDefault()
    if(await save(draft))start()
  }}>
   <label>Nome do grupo<input required maxLength={70} value={draft.name} placeholder="Ex. Comercial • Plantão" onChange={e=>set({...draft,name:e.target.value})}/></label>
   <div className="it-hint">{draft.id?counts(draft.id):'Depois de salvar, vincule o grupo a um perfil ou agente.'}</div>
   <div className="it-actions nx-timezone">
   <label>Fuso da unidade<input required list="nx-timezones" value={draft.timezone} onChange={e=>set({...draft,timezone:e.target.value})}/></label>
   <datalist id="nx-timezones">{(Intl.supportedValuesOf('timeZone').concat(['UTC',timezone])).map((z,i)=><option key={i} value={z}/>)}</datalist>
   <label><input type="checkbox" checked={draft.defaultGroup} onChange={e=>set({...draft,defaultGroup:e.target.checked})}/> Padrão da unidade</label>
   <label><input type="checkbox" checked={draft.active!==false} onChange={e=>set({...draft,active:e.target.checked})}/> Grupo ativo</label>
   </div>
   <small className="nx-inheritance">Prioridade do horário {['Agente','Perfil','Serviço','Unidade'].map((label,i)=><span key={label}><b>{i+1}</b>{label}</span>)}</small>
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
    <small>Fim anterior ao início indica virada de dia. Para uma pausa, crie dois períodos.</small></div>
   </fieldset>
   <fieldset className="it-periods"><legend>Feriados, recessos e horários especiais</legend>
    <details className="mk-guide"><summary>Como as exceções funcionam?</summary>Data específica prevalece sobre intervalo, feriado anual e semana. A exceção substitui o dia inteiro, inclusive a madrugada.</details>
    {draft.exceptions.map((x,i)=><div className="it-actions" key={i}>
     <label>Regra<select value={x.type} onChange={e=>change(i,{type:e.target.value as Exception['type'],date:''})}>
      <option value="date">Data específica</option><option value="annual">Anual</option><option value="range">Intervalo</option>
     </select></label>
     <label>{x.type==='annual'?'Data de referência (repete dia e mês)':x.type==='range'?'De':'Data'}<input required type="date" value={x.date} onChange={e=>change(i,{...x,date:e.target.value})}/></label>
     {x.type==='range'&&<label>Até (inclusive)<input type="date" required min={x.date} value={x.until||''} onChange={e=>change(i,{...x,until:e.target.value})}/></label>}
     <label>Expediente<select value={x.start!==undefined?'special':'closed'} onChange={e=>change(i,{...x,...(e.target.value==='special'?{start:'08:00',end:'12:00'}:{start:undefined,end:undefined})})}><option value="closed">Fechado</option><option value="special">Horário especial</option></select></label>
     {x.start!==undefined&&<><label>Início<input type="time" required value={x.start} onChange={e=>change(i,{...x,start:e.target.value})}/></label><label>Fim<input type="time" required value={x.end} onChange={e=>change(i,{...x,end:e.target.value})}/></label></>}
     <button aria-label="Remover exceção" type="button" onClick={()=>set({...draft,exceptions:draft.exceptions.filter((_,j)=>i!==j)})}><X size={16}/></button>
    </div>)}
    <button type="button" onClick={()=>set({...draft,exceptions:[...draft.exceptions,{type:'date',date:''}]})}><Plus size={16}/>Adicionar exceção</button>
   </fieldset>
   <div className="it-actions"><button type="button" disabled={busy} onClick={()=>start()}>Cancelar</button><button className="primary" disabled={busy}>Salvar grupo</button></div>
  </form>:!rows.length?<EmptyPanel icon={CalendarDays} title="Nenhum grupo de horário">Crie um grupo para definir turnos da equipe. Sem expediente configurado, os atendimentos aguardam na fila.</EmptyPanel>:
  <div className="it-table"><table><thead><tr><th>Grupo</th><th>Expediente</th><th>Vínculos</th><th>Agora</th><th/></tr></thead>
  <tbody>{rows.map(g=><tr key={g.id}><td><b>{g.name}</b>{defaultShift===g.id&&<small>Padrão da unidade</small>}</td>
    <td>{g.slots.map((r,i)=><div key={i}>{r.days.map(d=>week[d]).join(', ')} · {r.start} – {r.end}</div>)}{g.exceptions.length>0&&<small>{g.exceptions.length} exceções</small>}</td>
    <td>{counts(g.id)}</td><td><span className={g.openNow?'online':'it-badge'}>{g.active===false?'Inativo':g.openNow?'Aberto agora':'Fechado'}</span>{g.nextOpen&&<small>Abre em {g.nextOpen}</small>}</td>
    <td><div className="it-actions"><IconAction icon={Pencil} label={'Editar '+g.name} onClick={()=>start(g)}/><button title="Duplicar grupo" aria-label={'Duplicar '+g.name} onClick={()=>start({...g,id:'',name:(g.name.slice(0,60)+' (cópia)')})}><Copy size={15}/></button></div></td></tr>)}</tbody></table></div>}
 </>
}
