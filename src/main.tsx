import {lazy,Suspense,useEffect,useState} from 'react'
import {createRoot} from 'react-dom/client'
import {AuthGate,type AuthUser} from './components/AuthGate'
import {carregarRede} from './lib/rede'
import {guardarUnidadeDaAba,instalarUnidadeDaAba} from './lib/unidade-da-aba'
import '@fontsource-variable/plus-jakarta-sans'
const Workspace=lazy(()=>import('./Workspace'))

instalarUnidadeDaAba()
function Nexo(){
 const [microsoft,enableMicrosoft]=useState(false)
 const [user,set]=useState<(AuthUser&{dono:boolean})|null>(),[error,warn]=useState('')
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
 return <Suspense fallback={<main role="status">Carregando NEXO…</main>}><Workspace user={user} logout={logout} warn={warn}/></Suspense>
}
createRoot(document.getElementById('root')!).render(<Nexo/>)
