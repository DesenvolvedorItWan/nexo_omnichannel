import {useEffect,useState} from 'react'
import {ChartColumn,MessagesSquare,Users,Megaphone,Search,ChevronRight,Monitor,Clock,Hourglass,ContactRound,CalendarDays,ShieldCheck,MessageCircle} from 'lucide-react'
import './admin-home.css'
const norm=(x:string)=>x.normalize('NFD').replace(/[\u0300-\u036f]/g,'').toLowerCase()
const supervisorMenu=[
 {name:'Atendimentos',Icon:MessagesSquare,items:['Monitoramento','Fila','Pendentes','Contatos','Agendamentos']},
 {name:'Agentes',Icon:Users,items:['Agentes','Perfis','Equipe']},
 {name:'Campanhas',Icon:Megaphone,items:['Disparos']},
 {name:'Estatísticas',Icon:ChartColumn,items:['Indicadores']}
]
const supervisorLabels:Record<string,string>={Indicadores:'Indicadores e satisfação',Agentes:'Lista de agentes',Perfis:'Perfil de agentes',Equipe:'Chat com agentes',Disparos:'Disparos agendados'}
export function AdminMenu({go,tab,company,supervision}:{go:(id:string)=>void,tab:string,company?:string,supervision?:Record<string,number>}){
 const itemsByRole=supervisorMenu
 const routeOf=(_:string,item:string)=>item
 const display=(_:string,item:string)=>(supervisorLabels[item]||item)+(supervision?.[item]?' · '+supervision[item]:'')
 const current=tab==='dashboard'?undefined:itemsByRole.find(g=>g.items.some(x=>routeOf(g.name,x)===tab))
 const [open,setOpen]=useState<string>(),[q,setQ]=useState('')

 useEffect(()=>{setOpen(current?.name)},[tab,current?.name])
 const search=norm(q.trim())
 const results=itemsByRole.map(g=>({...g,items:g.items.filter(x=>norm(g.name+' '+x+' '+display(g.name,x)).includes(search))})).filter(g=>g.items.length)
 return <nav className="zf-menu" aria-label="Supervisão">
 <div className="zf-pinned"><div className="zf-company"><Users size={17}/>{company||'Supervisão'}</div>
 <label className="zf-search"><Search size={16}/><input aria-label="Buscar no menu" type="search" placeholder="Buscar no menu" value={q} onChange={e=>setQ(e.target.value)} onKeyDown={e=>{if(e.key==='Escape')setQ('')}}/></label></div>
 {!results.length&&<p role="status">Nenhum item encontrado.</p>}
 {results.map(({name,items,Icon})=>{
 const expanded=(open??current?.name)===name||!!search
 const link=(x:string)=>{
   const route=routeOf(name,x)
   const Glyph=({Monitoramento:Monitor,Fila:Clock,Pendentes:Hourglass,Contatos:ContactRound,Agendamentos:CalendarDays,Agentes:Users,Perfis:ShieldCheck,Equipe:MessageCircle,Disparos:Megaphone,Indicadores:ChartColumn} as Record<string,typeof Monitor>)[x]||Icon
   return <button className="zf-sub" key={x} aria-current={route===tab&&route!=='dashboard'&&current?.name===name?'page':undefined} onClick={()=>{setOpen(name);setQ('');go(route)}}><Glyph size={16}/>{supervisorLabels[x]||x}{!!supervision?.[x]&&<b>{supervision[x]}</b>}</button>
 }
 return <div key={name}>
  <button aria-expanded={expanded} className={current?.name===name?'current':''} onClick={()=>setOpen(expanded?'':name)}><Icon size={18}/>{name}<ChevronRight size={15}/></button>
 {expanded&&<div className="zf-nested">{items.map(link)}</div>}
 </div>
 })}
 </nav>
}
