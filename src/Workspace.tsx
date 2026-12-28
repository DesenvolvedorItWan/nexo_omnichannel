import { usePageTitle } from './lib/usePageTitle'
import {NexoMark} from './components/NexoMark'
import {lazy,Suspense,useState} from 'react'
import type {AuthUser} from './components/AuthGate'
import {useRede} from './lib/rede'
const PainelOperacional=lazy(()=>import('./components/PainelOperacional').then(m=>({default:m.PainelOperacional})))
import {Navigation,Toolbar,areas,destinations} from './components/Navigation'


import {QuickReplies} from './components/QuickReplies'
const deskPages=new Map(Object.entries({'Sistema/Mensagens pré-definidas':'replies','Sistema/Classificação de contatos':'contactClasses','Sistema/Categoria':'categories','Sistema/Ver/editar classificações':'classes'}))
import type {DeskPage} from './components/AgentDesk'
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
import './operational-ui.css'
import './management.css'
import {ClassificationCenter,classificationKeys} from './components/ClassificationCenter'


const AgentDesk=lazy(()=>import('./components/AgentDesk').then(m=>({default:m.AgentDesk})))
const Flows=lazy(()=>import('./flows/Flows').then(m=>({default:m.Flows})))
const Privacy=lazy(()=>import('./components/Privacy'))
const Operations=lazy(()=>import('./components/Operations').then(m=>({default:m.Operations})))

export default function Workspace({user,logout,warn}:{user:AuthUser&{dono:boolean};logout:()=>Promise<void>;warn:(s:string)=>void}){
 const [page,view]=useState<DeskPage>('tickets')
 const [setting,configure]=useState('')
 const navigate=(id:string)=>{
  const name=id==='replies'?'Sistema/Mensagens pré-definidas':id
  if(deskPages.has(name)){configure(name);return}
  if(id==='privacy'||id==='operations'||id==='flows'){configure(id);return}
  if(destinations.includes(id)){configure('');view(id as DeskPage)}
 }
 const classification=classificationKeys.find(k=>k===deskPages.get(setting))
 const network=useRede()
 const company=network.empresaAtual?.nome
 const current=classification?'Sistema/Ver/editar classificações':setting||(page==='history'?'tickets':page)
 const area=areas.find(a=>a.links.some(([k])=>k===current))||areas[0]
 const section=area.links.find(([key])=>key===current)?.[1] ?? area.title
 usePageTitle(user.dono ? (page==='history'&&!setting?'Histórico':section) : undefined)
 if(!user.dono)return <PainelOperacional nome={user.name} sair={logout}/>
 return <div className="app-shell native-desk">
 <Navigation current={current} navigate={navigate} logout={logout}/>
 <div className="main-area" data-area={area.id}>
 <Toolbar area={area} name={user.name} warn={warn}/>
 <Suspense fallback={<main className="nx-area-loading" role="status" aria-label="Carregando área">
   <NexoMark/>
  </main>}>
 {classification?<ClassificationCenter key={network.unidadeAtual?.id} initial={classification}/>:setting==='flows'?<Flows key={network.unidadeAtual?.id}/>:setting==='privacy'?<Privacy key={network.unidadeAtual?.id}/>:setting==='operations'?<Operations/>:setting?<QuickReplies/>:<AgentDesk page={page} key={page} company={company} open={navigate}/>}
 </Suspense>
 </div></div>
}
