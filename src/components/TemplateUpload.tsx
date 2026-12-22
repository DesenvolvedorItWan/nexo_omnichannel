import type {Sample} from './WhatsAppPreview'
import {useEffect,useRef,useState} from 'react'
import {Upload} from 'lucide-react'

type Props={unit:string;kind:string;token?:string;sample:(s?:Sample)=>void;onChange:(token:string)=>void;lock:(v:boolean)=>void}
export function TemplateUpload({unit,kind,token,onChange,lock,sample}:Props){
 const [error,setError]=useState(''),[name,setName]=useState('')
 const active=useRef<AbortController|null>(null)
 useEffect(()=>()=>{if(active.current){active.current.abort();active.current=null;lock(false)}},[lock])
 const [pending,wait]=useState(false)
 const [accept,limit]=kind==='IMAGE'?['.jpg,.jpeg,.png',5]:kind==='VIDEO'?['.mp4',16]:['.pdf',100]
 async function upload(file:File){
 setError('');setName('');onChange('');sample()
 const ext='.'+file.name.split('.').pop()?.toLowerCase()
 if(!file.size||!accept.split(',').includes(ext)){setError('Selecione um arquivo válido em '+accept+'.');return}
 if(file.size>limit*1000000){setError('Arquivo acima de '+limit+' MB.');return}
 const body=new FormData()
 body.append('unit',unit);body.append('kind',kind);body.append('file',file)
 const controller=new AbortController()
 active.current=controller
 wait(true);lock(true)
 try{
 const r=await fetch('/api/admin/company/meta/media',{method:'POST',signal:controller.signal,headers:{Accept:'application/json'},body})
 const v=await r.json().catch(()=>null)
 if(controller.signal.aborted)return
 if(!r.ok||!v?.token)throw Error(v?.message||v?.error||'Confira o tipo e o limite de upload do servidor.')
 sample({file,token:v.token});setName(v.filename);onChange(v.token)
 }catch(e){if(!controller.signal.aborted)setError((e as Error).message)}finally{if(active.current===controller){active.current=null;wait(false);lock(false)}}
 }
 return <div className="cm-wide hsm-upload"><label><span><Upload size={14}/> Arquivo privado · {accept} · até {limit} MB</span>
 <input type="file" disabled={pending} required={!token} accept={accept} onChange={e=>{const f=e.target.files?.[0];e.target.value='';if(f)void upload(f)}}/></label>
 {pending&&<small role="status">Validando arquivo…</small>}{token&&<small>{name||'Arquivo vinculado'}</small>}{error&&<p role="alert">{error}</p>}</div>
}