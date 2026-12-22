import {useEffect,useState} from 'react'
import {createRoot} from 'react-dom/client'
import {AuthGate,type AuthUser} from './components/AuthGate'
import {PainelOperacional} from './components/PainelOperacional'
import {Navigation,Toolbar,areas,destinations} from './components/Navigation'
import {Flows} from './flows/Flows'
import {Operations} from './components/Operations'
import {LealSettings,lealPages} from './components/LealSettings'
import {AgentDesk,type DeskPage} from './components/AgentDesk'
import {carregarRede,useRede} from './lib/rede'
import {guardarUnidadeDaAba,instalarUnidadeDaAba} from './lib/unidade-da-aba'
import '@fontsource-variable/plus-jakarta-sans'
import './styles.css'
import './kit.css'
import './corporativo.css'
import './atendimento-visual.css'
import './itwan.css'
import './workspace.css'
import './nexo.css'
import './omnichannel.css'
import './desktop.css'
import './interface.css'
import {ClassificationCenter,classificationKeys} from './components/ClassificationCenter'

instalarUnidadeDaAba()
function Nexo(){
 const [microsoft,enableMicrosoft]=useState(false)
 const [user,set]=useState<(AuthUser&{dono:boolean})|null>(),[error,warn]=useState('')
 const [page,view]=useState<DeskPage>('tickets')
 const [setting,configure]=useState('')
 const navigate=(id:string)=>{
  const name=id==='hours'?'Sistema/Horário de Atendimento':id
  if(lealPages.has(name)){configure(name);return}
  if(id==='operations'||id==='flows'){configure(id);return}
  if(destinations.includes(id)){configure('');view(id as DeskPage)}
 }
 const classification=classificationKeys.find(k=>k===lealPages.get(setting))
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
 const current=classification?'Sistema/Ver/editar classificações':setting.startsWith('Flow/')?'Sistema/Horário de Atendimento':setting||(page==='history'?'tickets':page)
 const area=areas.find(a=>a.links.some(([k])=>k===current))||areas[0]
 return <div className="app-shell native-desk">
 <Navigation current={current} navigate={navigate} logout={logout}/>
 <div className="main-area" data-area={area.id}>
 <Toolbar area={area} name={user.name} warn={warn}/>
 {classification?<ClassificationCenter key={network.unidadeAtual?.id} initial={classification}/>:setting==='flows'?<Flows key={network.unidadeAtual?.id}/>:setting==='operations'?<Operations/>:setting?<LealSettings key={setting} name={setting} navigate={navigate} close={()=>configure('')}/>:<AgentDesk page={page} key={page} company={company} open={navigate}/>}
 </div></div>
}
createRoot(document.getElementById('root')!).render(<Nexo/>)
