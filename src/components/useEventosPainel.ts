import {useEffect,useState} from 'react'

export function useEventosPainel(atualizar: (fn:(n:number)=>number)=>void,enabled=true){
  const [online,conectar]=useState(false)
  useEffect(()=>{
    if(!enabled){conectar(false);return}
    let ativo=true, espera=1000, socket:WebSocket|undefined
    let retry=0, timer=0, limite=0
    function mudou(){
      if(!ativo||timer)return
      timer=window.setTimeout(()=>{timer=0;atualizar(n=>n+1)},180)
    }
    function repetir(){
      if(!ativo)return
      conectar(false)
      clearTimeout(limite)
      clearTimeout(retry)
      retry=window.setTimeout(abrir,espera)
      espera=Math.min(30000,espera*2)
    }
    async function abrir(){
      try{
        const ticket=async(body:object)=>{
          const res=await fetch('/api/conversas/bilhete',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body),cache:'no-store',signal:AbortSignal.timeout(8000)})
          if(!res.ok)throw Error()
          return res.json()
        }
        const {enabled,url,key,channel}=await ticket({})
        if(!ativo||!enabled)return
        const endpoint=new URL('/app/'+encodeURIComponent(key),url)
        endpoint.search='protocol=7&client=nexo&version=1.0'
        const ws=socket=new WebSocket(endpoint)
        limite=window.setTimeout(()=>ws.close(),12000)
        ws.onmessage=async e=>{
          if(!ativo||ws!==socket)return
          try{
            const msg=JSON.parse(e.data)
            if(msg.event==='pusher:connection_established'){
              const {socket_id}=JSON.parse(msg.data)
              const {auth}=await ticket({socket_id})
              if(ativo&&socket===ws&&ws.readyState===WebSocket.OPEN)ws.send(JSON.stringify({event:'pusher:subscribe',data:{auth,channel}}))
            }else if(msg.event==='pusher:ping'){
              ws.send(JSON.stringify({event:'pusher:pong',data:{}}))
            }else if(msg.event==='pusher:error')ws.close()
            else if(msg.channel===channel&&msg.event==='pusher_internal:subscription_succeeded'){
              clearTimeout(limite);espera=1000;conectar(true);mudou()
            }else if(msg.channel===channel&&msg.event==='refresh')mudou()
          }catch{ws.close()}
        }
        ws.onerror=()=>ws.close()
        ws.onclose=()=>{if(socket===ws)repetir()}
      }catch{repetir()}
    }
    function recover(){
      mudou()
      if(socket?.readyState===WebSocket.CLOSED){clearTimeout(retry);abrir()}
    }
    function disconnect(){conectar(false);socket?.close()}
    window.addEventListener('online',recover)
    window.addEventListener('offline',disconnect)
    abrir()
    document.addEventListener('visibilitychange',mudou)
    return ()=>{
      ativo=false
      window.removeEventListener('online',recover)
      window.removeEventListener('offline',disconnect)
      document.removeEventListener('visibilitychange',mudou)
      clearTimeout(retry);clearTimeout(timer);clearTimeout(limite)
      socket?.close()
    }
  },[atualizar,enabled])
  return online
}
