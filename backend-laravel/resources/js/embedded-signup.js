// Documento isolado. O SDK não é carregado na mesa ou nas telas administrativas.
(() => {
 const state=location.hash.slice(1)
 if(!/^[a-f0-9]{48}$/.test(state))return
 history.replaceState(null,'',location.pathname+location.search)
 const channel=new BroadcastChannel('nx-meta-'+state)
 const {app,config}=document.currentScript.dataset
 const button=document.querySelector('button'),info=document.querySelector('#info')
 let code,waba,finished=false,started=false
 function complete(error){
  if(finished||!error&&(!code||!waba))return
  finished=true
  channel.postMessage(error?{error}:{code,waba})
  info.textContent=error||'Retorne ao NEXO para conferir os números importados.'
  channel.close()
  window.close()
 }
 window.addEventListener('message',event=>{
  if(!started||!['https://www.facebook.com','https://web.facebook.com','https://business.facebook.com'].includes(event.origin))return
  let msg
  try{msg=typeof event.data==='string'?JSON.parse(event.data):event.data}catch{return}
  if(msg?.type!=='WA_EMBEDDED_SIGNUP')return
  if(['CANCEL','ERROR'].includes(msg.event))return complete('Cadastro interrompido pela Meta.')
  if(!['FINISH','FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING','FINISH_ONLY_WABA'].includes(msg.event))return
  waba=msg.data?.waba_id||msg.data?.messaging_account_ids?.[0]||msg.data?.waba_ids?.[0]
  complete()
 })
 window.fbAsyncInit=()=>{
  FB.init({appId:app,version:'v25.0',xfbml:false,cookie:false,autoLogAppEvents:false})
  button.disabled=false
  button.onclick=()=>{
   started=true
   button.disabled=true
   info.textContent='Conclua a autorização na janela do Facebook.'
   FB.login(response=>{
    code=response.authResponse?.code
    complete(code?null:'A autorização não foi concluída.')
   },{config_id:config,response_type:'code',override_default_response_type:true,extras:{setup:{}}})
  }
 }
 const sdk=document.createElement('script')
 sdk.src='https://connect.facebook.net/pt_BR/sdk.js'
 sdk.onerror=()=>complete('Falha ao carregar o SDK da Meta.')
 document.head.appendChild(sdk)
 setTimeout(()=>complete('Cadastro expirado. Tente novamente.'),600000)
})()