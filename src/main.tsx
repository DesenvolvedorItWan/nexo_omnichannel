import {lazy,Suspense,useEffect,useState} from 'react'
import {createRoot} from 'react-dom/client'
import {AuthGate,type AuthUser} from './components/AuthGate'
import {carregarRede} from './lib/rede'
import {guardarUnidadeDaAba,instalarUnidadeDaAba} from './lib/unidade-da-aba'
import '@fontsource-variable/plus-jakarta-sans'
const Platform=lazy(()=>import('./components/Platform'))
const Workspace=lazy(()=>import('./Workspace'))

instalarUnidadeDaAba()
function Nexo(){
 const [user,set]=useState<(AuthUser&{dono:boolean;platform?:boolean})|null>(),[error,warn]=useState('')
 const logout=async()=>{
  const res=await fetch('/api/auth/logout',{method:'POST',headers:{'Content-Type':'application/json'},body:'{}'})
  if(!res.ok){warn('Não foi possível encerrar a sessão.');return}
  guardarUnidadeDaAba(null);location.assign('/')
 }
 useEffect(()=>{void fetch('/api/auth/status').then(async r=>{
  if(!r.ok)throw Error('Servidor indisponível.')
  const s=await r.json()
  if(!s.authenticated){set(null);return}
  if(!s.user.platform)await carregarRede()
  set(s.user)
 }).catch(e=>warn(e.message))},[])
 if(error)return <main role="alert">{error} <button onClick={()=>location.reload()}>Tentar novamente</button></main>
 if(user===undefined)return null
 if(!user)return <AuthGate onAuthenticated={()=>{guardarUnidadeDaAba(null);location.reload()}}/>
 if(user.platform)return <Suspense fallback={null}><Platform logout={logout}/></Suspense>
 return <Suspense fallback={null}><Workspace user={user} logout={logout} warn={warn}/></Suspense>
}
createRoot(document.getElementById('root')!).render(<Nexo/>)
