// Widget para sites autorizados na configuração do canal.
;(()=>{
 const script=document.currentScript,origin=new URL(script.src).origin
 const {unit,channel}=script.dataset
 if(!unit||!channel||document.getElementById('nexo-webchat'))return
 const endpoint=origin+'/nexo/chat/'+encodeURIComponent(channel)+'?u='+encodeURIComponent(unit)
 const key='nexo:'+endpoint
 let session=sessionStorage.getItem(key)
 if(!session){
  session=Array.from(crypto.getRandomValues(new Uint8Array(32)),n=>n.toString(16).padStart(2,'0')).join('')
  sessionStorage.setItem(key,session)
 }
 const host=document.createElement('div')
 host.id='nexo-webchat'
 const root=host.attachShadow({mode:'closed'})
 root.innerHTML=`<style>
 :host{position:fixed;z-index:2147483000;right:20px;bottom:20px;color:#17372d;font:14px/1.5 system-ui,sans-serif}
 *{box-sizing:border-box}section{width:min(365px,90vw);background:white;border:1px solid #d7e3de;box-shadow:0 12px 60px #122e2426;border-radius:16px;overflow:hidden}
 header,footer{display:flex;gap:8px;align-items:center;padding:12px}header{background:#00684c;color:white;justify-content:space-between}
 button{font:inherit;border:0;border-radius:12px;background:#00684c;color:white;padding:10px 14px;cursor:pointer}button:disabled{opacity:.6}
 main{display:flex;flex-direction:column;gap:10px;overflow:auto;background:#f1f6f4;height:min(45vh,400px);padding:14px}
 article{white-space:pre-wrap;overflow-wrap:anywhere;padding:10px 14px;background:white;border-radius:12px;max-width:90%;align-self:flex-start}
 article.mine{align-self:flex-end;background:#d0f8e7}input,textarea{border:1px solid #ceddd7;border-radius:8px;font:inherit;min-width:0;padding:8px;resize:none;width:100%}
 label{cursor:pointer;font-size:18px}img,audio{max-width:100%;display:block}small{display:block;padding:0 12px}
 </style><button id="open">Atendimento</button><section hidden><header><b>Atendimento</b><button aria-label="Fechar">✕</button></header>
 <main role="log" aria-live="polite"></main><form><input name="name" maxlength="80" placeholder="Seu nome" aria-label="Seu nome">
 <footer><label title="Anexar imagem">＋<input hidden type="file" accept="image/png,image/jpeg,image/webp"></label>
 <textarea rows="2" maxlength="3000" aria-label="Mensagem" placeholder="Escreva sua mensagem"></textarea><button>Enviar</button></footer>
 <small role="status"></small></form></section>`
 document.body.append(host)
 const el=s=>root.querySelector(s),log=el('main'),panel=el('section'),form=el('form'),text=el('textarea'),file=el('[type=file]'),status=el('small')
 let cursor=0,pending=false,last
 function toggle(){
  panel.hidden=!panel.hidden;el('#open').hidden=!panel.hidden
  if(!panel.hidden){void sync();text.focus()}
 }
 el('#open').onclick=el('header button').onclick=toggle
 file.onchange=()=>{status.textContent=file.files[0]?.name||''}
 const encode=f=>new Promise((resolve,reject)=>{const reader=new FileReader();reader.onload=()=>resolve(reader.result);reader.onerror=reject;reader.readAsDataURL(f)})
 async function sync(send=false){
  if(panel.hidden||pending||(!send&&document.hidden))return
  pending=true
  const button=el('footer button')
  if(send)button.disabled=true
  try{
   const payload={session,cursor}
   if(send){
    if(!text.value.trim()&&!file.files.length)return
    if(file.files[0]?.size>3145728){status.textContent='A imagem deve ter até 3 MB.';return}
    const body={text:text.value.trim(),name:form.elements.namedItem('name').value,file:file.files[0]?await encode(file.files[0]):undefined}
    const signature=JSON.stringify(body)
    if(last?.signature!==signature)last={event:crypto.randomUUID(),signature}
    Object.assign(payload,body,{event:last.event})
   }
   const response=await fetch(endpoint,{method:'POST',credentials:'omit',headers:{'Content-Type':'application/json'},body:JSON.stringify(payload),signal:AbortSignal.timeout(25000)})
   if(!response.ok)throw Error()
   const {messages}=await response.json()
   for(const m of messages){
    const bubble=document.createElement('article')
    bubble.textContent=m.body
    if(m.sender==='client')bubble.className='mine'
    if(m.image||m.file){
     const tag=({audio:'audio',video:'video',document:'a'})[m.kind]||'img'
     const attachment=document.createElement(tag)
     if(tag==='a'){attachment.textContent='Baixar documento';attachment.href=origin+m.file}
     else{attachment.controls=true;attachment.src=m.image||origin+m.file;attachment.style.maxWidth='100%'}
     bubble.append(attachment)
    }
    log.append(bubble);cursor=m.seq
   }
   if(messages.length){el('[name=name]').hidden=true;log.scrollTop=log.scrollHeight}
   if(send){last=null;text.value='';file.value='';status.textContent=''}
   else if(status.textContent==='Reconectando…')status.textContent=''
  }catch{status.textContent=send?'Não foi possível confirmar o envio. Tente novamente.':'Reconectando…'}
  finally{pending=false;button.disabled=false}
 }
 form.onsubmit=e=>{e.preventDefault();if(!pending)void sync(true);else status.textContent='Aguarde um instante e envie novamente.'}
 text.onkeydown=e=>{if(e.key==='Enter'&&!e.shiftKey){e.preventDefault();form.requestSubmit()}}
 setInterval(()=>void sync(),4000)
})()
