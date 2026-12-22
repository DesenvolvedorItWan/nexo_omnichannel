import {useEffect,useState} from 'react'
import {CheckCheck,FileText,ImageIcon,Play,Reply} from 'lucide-react'
import './whatsapp-preview.css'

export type Sample={token:string;file:File}
type Message={header?:string;media?:string;body:string;examples?:string[];buttons:string[];footer?:string}
type Props={model:Message;sender?:string;sample?:Sample;unit:string;admin?:boolean}
type Asset={token:string;filename?:string;image?:string;failed?:boolean}

export function WhatsAppPreview({model,sender,sample,unit,admin=true}:Props){
 const {header:kind,media:token}=model
 const [saved,set]=useState<Asset>()
 useEffect(()=>{
  set(undefined)
  if(!token?.startsWith('tm_')||!kind||kind==='NONE')return
  if(sample?.token===token){
   const image=kind==='IMAGE'?URL.createObjectURL(sample.file):undefined
   set({token,image,filename:sample.file.name})
   return ()=>{if(image)URL.revokeObjectURL(image)}
  }
  if(!admin)return
  const controller=new AbortController()
  fetch('/api/admin/company/meta/media/preview',{method:'POST',signal:controller.signal,headers:{'Content-Type':'application/json',Accept:'application/json'},body:JSON.stringify({unit,token,kind})})
   .then(async r=>{
    if(!r.ok)throw Error()
    const {filename,image}=await r.json()
    if(!filename||kind==='IMAGE'&&!/^data:image\/(jpeg|png);base64,/.test(image))throw Error()
    if(!controller.signal.aborted)set({token,filename,image})
   }).catch(()=>{if(!controller.signal.aborted)set({token,failed:true})})
  return ()=>controller.abort()
 },[token,kind,sample,unit,admin])
 const asset=saved?.token===token?saved:undefined
 const text=model.body.replace(/\{\{(\d+)\}\}/g,(key,i)=>model.examples?.[Number(i)-1]||key)
 const title=sender||'Conta comercial'
 return <aside className="wa-sim" aria-label="Pré-visualização do WhatsApp">
  <div className="wa-caption">Pré-visualização · WhatsApp</div>
  <div className="wa-device">
   <div className="wa-top"><div aria-hidden="true">{title.trim().slice(0,1).toUpperCase()}</div><div><b>{title}</b><small>Conta comercial</small></div></div>
   <div className="wa-chat">
    <div className="wa-day">Hoje</div>
    <div className="wa-bubble">
     {kind==='IMAGE'&&(asset?.image?<img alt="Amostra do cabeçalho" src={asset.image}/>:<div className="wa-cover"><ImageIcon/>Imagem</div>)}
     {kind==='VIDEO'&&<div className="wa-cover"><Play fill="currentColor"/>{asset?.filename||'Vídeo MP4'}</div>}
     {kind==='DOCUMENT'&&<div className="wa-doc"><FileText/>{asset?.filename||'Documento PDF'}</div>}
     {asset?.failed&&<small role="alert">Amostra indisponível. Confira o arquivo vinculado.</small>}
     <div className="wa-copy">{text||'O texto da mensagem aparecerá aqui.'}</div>
     {model.footer&&<div className="wa-foot">{model.footer}</div>}
     <div className="wa-time">14:32 <CheckCheck size={16} aria-label="Entrega simulada"/></div>
     {model.buttons.filter(Boolean).map((b,i)=><div className="wa-answer" key={i}><Reply size={16}/>{b}</div>)}
    </div>
   </div>
  </div>
  <div className="wa-note">Simulação visual. Horário e entrega ilustrativos.</div>
 </aside>
}
