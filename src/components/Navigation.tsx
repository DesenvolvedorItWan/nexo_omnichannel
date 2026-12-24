import {useEffect,useRef,useState} from 'react'
import {Activity,Bot,BriefcaseBusiness,Building2,CalendarClock,ChartColumn,ChevronDown,Clock3,ContactRound,DoorOpen,FileText,House,Infinity as Meta,Landmark,LogOut,Megaphone,MessagesSquare,Monitor,Network,Plug,Radio,Search,Settings2,ShieldCheck,Tags,TextQuote,UserRoundSearch,UsersRound,Workflow,X,type LucideIcon} from 'lucide-react'
import {NexoLogo} from './MarcaCorporativa'
import {Initials} from './WorkspaceParts'
import {abrirUnidade,useRede} from '../lib/rede'

type Link=[string,string,LucideIcon,string?]
type Area={id:string,title:string,icon:LucideIcon,links:Link[]}
export const areas:Area[]=[
 {id:'desk',title:'Operação',icon:MessagesSquare,links:[
  ['tickets','Atendimentos',MessagesSquare,'mesa histórico de conversas protocolos abertos encerrados'],['customers','Contatos',ContactRound],
  ['monitor','Monitoramento',Monitor,'supervisão'],['serviceBI','Indicadores e satisfação',ChartColumn,'relatórios csat']
 ]},
 {id:'marketing',title:'Marketing',icon:Megaphone,links:[
  ['campaigns','Campanhas',Megaphone],['scheduled','Disparos agendados',CalendarClock,'HSM'],['templates','Templates HSM',FileText,'modelos WhatsApp Meta']
 ]},
 {id:'estate',title:'Imobiliário',icon:House,links:[
  ['client360','Ficha do cliente',UserRoundSearch],['projects','Empreendimentos',Building2],['properties','Unidades imobiliárias',DoorOpen]
 ]},
 {id:'team',title:'Equipe e serviços',icon:UsersRound,links:[
  ['directory','Agentes',UsersRound],['profiles','Perfis de agentes',ShieldCheck],['services','Serviços',BriefcaseBusiness,'distribuição filas SLA'],['shifts','Grupos de horário',Clock3,'expediente turnos']
 ]},
 {id:'automation',title:'Automação',icon:Workflow,links:[
  ['flows','Fluxos',Workflow,'bot editor'],['Sistema/Mensagens pré-definidas','Mensagens pré-definidas',TextQuote,'respostas rápidas'],
  ['Sistema/Horário de Atendimento','Triagem anterior',Network,'horário de atendimento textos testar empreendimentos'],
  ['dialogflow','Dialogflow ES',Bot]
 ]},
 {id:'admin',title:'Administração',icon:Settings2,links:[
  ['accounts','Empresas',Landmark,'contas'],['channels','Canais de atendimento',Radio,'WhatsApp Instagram Webchat'],['meta','Meta Business',Meta],
  ['integrations','Integrações',Plug,'CV CRM Sienge'],['Sistema/Ver/editar classificações','Central de classificação',Tags,'categorias contatos atendimento'],['operations','Filas e infraestrutura',Activity,'servidor']
 ]}
]
export const destinations=areas.flatMap(a=>a.links.map(l=>l[0])).concat('history')
const normalize=(s:string)=>s.normalize('NFD').replace(/[\u0300-\u036f]/g,'').toLowerCase().trim()

export function Navigation({current,navigate,logout}:{current:string,navigate:(id:string)=>void,logout:()=>void}){
 const active=areas.find(a=>a.links.some(([id])=>current===id))
 const [expanded,toggle]=useState(''),[query,search]=useState('')
 const input=useRef<HTMLInputElement>(null),nav=useRef<HTMLElement>(null)
 const term=normalize(query)
 const groups=areas.map(a=>({...a,links:a.links.filter(([,title,,keywords])=>normalize([a.title,title,keywords].join(' ')).includes(term))})).filter(a=>a.links.length)
 useEffect(()=>{
  const find=(e:KeyboardEvent)=>{
   if((e.ctrlKey||e.metaKey)&&e.key.toLowerCase()==='k'){
    if(document.querySelector('dialog[open],[aria-modal="true"]'))return
    e.preventDefault();input.current?.focus();input.current?.select()
   }
  }
  window.addEventListener('keydown',find)
  return ()=>window.removeEventListener('keydown',find)
 },[])
 useEffect(()=>{toggle(active?.id||'')},[active,current])
 useEffect(()=>{
  const container=nav.current
  if(!container)return
  if(term||expanded==='desk'){container.scrollTop=0;return}
  const group=container.querySelector('button[aria-expanded=true]')?.closest('section')
  if(group)group.scrollIntoView({block:'nearest'})
 },[term,expanded])
 function go(id:string){
  if(query)toggle(areas.find(a=>a.links.some(([key])=>key===id))?.id||'')
  search('');navigate(id)
  if(query)setTimeout(()=>nav.current?.querySelector<HTMLButtonElement>('[aria-current=page]')?.focus(),0)
 }
 return <aside className="nx-rail" aria-label="Menu principal">
  <header><MessagesSquare size={25} strokeWidth={2.2}/><strong>NEXO</strong></header>
  <label className="rail-search"><Search size={16}/><input ref={input} aria-label="Buscar no menu" aria-keyshortcuts="Control+k Meta+k" placeholder="Buscar no menu" value={query} onChange={e=>search(e.target.value)}
   onKeyDown={e=>{if(e.key==='Escape')search('');if(e.key==='Enter'&&groups.length)go(groups[0].links[0][0])}}/>
   {query?<button type="button" title="Limpar busca" aria-label="Limpar busca" onClick={()=>{search('');input.current?.focus()}}><X size={15}/></button>:<kbd>Ctrl K</kbd>}
  </label>
  <nav aria-label="Áreas" ref={nav}>
   {groups.map(({id,title,icon:Icon,links})=>{
    const fixed=id==='desk'||!!term,opened=fixed||expanded===id
    return <section key={id} data-area={id}>
     {fixed?<h3>{title}</h3>:<button className="rail-group" aria-expanded={opened} aria-controls={'links-'+id} data-active={active?.id===id} onClick={()=>toggle(opened?'':id)}>
      <Icon size={18}/>{title}<ChevronDown size={15}/></button>}
     <div id={'links-'+id} hidden={!opened}>
      {links.map(([key,name,Glyph])=><button key={key} aria-current={current===key?'page':undefined} onClick={()=>go(key)}><Glyph size={16}/>{name}</button>)}
     </div>
    </section>
   })}
   {!groups.length&&<p role="status">Nenhuma opção encontrada.</p>}
  </nav>
  <footer><NexoLogo size={16}/><button title="Sair" aria-label="Sair" onClick={logout}><LogOut size={18}/></button></footer>
 </aside>
}

export function Toolbar({name,area,warn}:{name:string,area:Area,warn:(msg:string)=>void}){
 const network=useRede()
 const units=network.empresas.flatMap(c=>{
  const choices=c.unidades.filter(u=>u.status!=='arquivada'||u.id===network.unidadeAtual?.id)
  return choices.map(u=>({id:u.id,name:choices.length>1&&u.nome?c.nome+' · '+u.nome:c.nome}))
 })
 return <header className="native-heading">
  {units.length>1?<label className="nx-unit"><Building2 size={18}/><select aria-label="Empresa" value={network.unidadeAtual?.id} onChange={e=>void abrirUnidade(e.target.value).catch(e=>warn(e.message))}>
   {units.map(u=><option key={u.id} value={u.id}>{u.name}</option>)}
  </select><ChevronDown size={14}/></label>:<span className="nx-company"><Building2 size={18}/>{units[0]?.name||network.empresaAtual?.nome}</span>}
  <span className="nx-area-label">{area.title}</span>
  <span className="nx-user">{name}<Initials name={name}/></span>
 </header>
}
