import React,{useEffect,useState} from 'react'
import {createRoot} from 'react-dom/client'
import {AuthGate,type AuthUser} from './components/AuthGate'
import {PainelOperacional} from './components/PainelOperacional'
import {Operations} from './components/Operations'
import {LealSettings,lealPages} from './components/LealSettings'
import {AgentDesk,type DeskPage} from './components/AgentDesk'
import {NexoLogo} from './components/MarcaCorporativa'
import {carregarRede,useRede,abrirUnidade} from './lib/rede'
import {guardarUnidadeDaAba,instalarUnidadeDaAba} from './lib/unidade-da-aba'
import {Plug,Building2,DoorOpen,ChartColumn,Megaphone,CalendarClock,Monitor,FileText,MessagesSquare,UsersRound,Infinity as Meta,Settings2,History,BriefcaseBusiness,ContactRound,LogOut} from 'lucide-react'
import '@fontsource-variable/plus-jakarta-sans'
import './styles.css'
import './kit.css'
import './corporativo.css'
import './atendimento-visual.css'
import './itwan.css'
import './workspace.css'
import './nexo.css'

instalarUnidadeDaAba()
const pages=[
 ['tickets','Atendimentos',MessagesSquare],['history','Histórico de conversas',History],['customers','Contatos',ContactRound],
 ['monitor','Monitoramento',Monitor],['serviceBI','Indicadores e satisfação',ChartColumn],
 ['client360','Ficha do cliente',ContactRound],['projects','Empreendimentos',Building2],['properties','Unidades imobiliárias',DoorOpen],
 ['campaigns','Campanhas',Megaphone],['scheduled','Disparos agendados',CalendarClock],['templates','Templates HSM',FileText],
 ['accounts','Empresas',Building2],['integrations','Integrações',Plug],['dialogflow','Dialogflow ES',MessagesSquare],['directory','Agentes',UsersRound],['profiles','Perfis de agentes',UsersRound],['shifts','Grupos de horário',History],['services','Serviços',BriefcaseBusiness],['channels','Canais de atendimento',Settings2],['meta','Meta Business',Meta]
] as const

const groups:Partial<Record<DeskPage,string>>={tickets:'Operação',client360:'Imobiliário',campaigns:'Marketing',accounts:'Configurações'}
function Nexo(){
 const [microsoft,enableMicrosoft]=useState(false)
 const [user,set]=useState<(AuthUser&{dono:boolean})|null>(),[error,warn]=useState('')
 const [page,view]=useState<DeskPage>('tickets')
 const [setting,configure]=useState('')
 const navigate=(id:string)=>{
  const name=id==='hours'?'Sistema/Horário de Atendimento':id
  if(lealPages.has(name)){configure(name);return}
  if(pages.some(([k])=>k===id)){configure('');view(id as DeskPage)}
 }
 const network=useRede()
 const logout=async()=>{
  const res=await fetch('/api/auth/logout',{method:'POST',headers:{'Content-Type':'application/json'},body:'{}'})
  if(!res.ok){warn('Não foi possível encerrar a sessão.');return}
  guardarUnidadeDaAba(null);location.assign('/')
 }
 useEffect(()=>{void fetch('/api/auth/status').then(async r=>{
  if(!r.ok)throw Error('Servidor indisponível.')
  const s=await r.json()
  enableMicrosoft(Boolean(s.microsoft))
  if(!s.authenticated){set(null);return}
  await carregarRede()
  set(s.user)
 }).catch(e=>warn(e.message))},[])
 if(error)return <main role="alert">{error} <button onClick={()=>location.reload()}>Tentar novamente</button></main>
 if(user===undefined)return <main>Carregando NEXO…</main>
 if(!user)return <AuthGate microsoft={microsoft} onAuthenticated={()=>{guardarUnidadeDaAba(null);location.reload()}}/>
 if(!user.dono)return <PainelOperacional nome={user.name} sair={logout}/>
 const company=network.empresaAtual?.nome
 return <div className="app-shell native-desk"><aside>
  <div><NexoLogo size={29}/></div>
  <select aria-label="Empresa" value={network.unidadeAtual?.id} onChange={e=>void abrirUnidade(e.target.value).catch(e=>warn(e.message))}>
   {network.empresas.flatMap(c=>c.unidades.map(u=><option key={u.id} value={u.id}>{c.nome}</option>))}
  </select>
  {pages.map(([k,name,Icon])=><React.Fragment key={k}>{groups[k]&&<small>{groups[k]}</small>}<button aria-current={!setting&&page===k?'page':undefined} onClick={()=>navigate(k)}><Icon size={17}/>{name}</button></React.Fragment>)}
  <small>Atendimento e automação</small>
  {[...lealPages].map(([name,id])=><button key={name} aria-current={setting===name?'page':undefined} onClick={()=>navigate(name)}><Settings2 size={17}/>{id==='classes'?'Classificações':id==='hours'?'Horário e triagem':name.split('/')[1]}</button>)}
  <small>Administração</small>
  <button aria-current={setting==='operations'?'page':undefined} onClick={()=>configure('operations')}><Monitor size={17}/>Filas e infraestrutura</button>
  <button onClick={logout}><LogOut size={16}/>Sair</button>
 </aside><div className="main-area">
 <div className="native-heading"><strong>NEXO</strong><span>{user.name}</span></div>
 {setting==='operations'?<Operations/>:setting?<LealSettings key={setting} name={setting} close={()=>configure('')}/>:<AgentDesk page={page} key={page} company={company} open={navigate}/>}
 </div></div>
}
createRoot(document.getElementById('root')!).render(<Nexo/>)
