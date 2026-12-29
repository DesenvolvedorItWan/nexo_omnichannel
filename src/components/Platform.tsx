import {useEffect, useRef, useState, type FormEvent} from 'react'
import {Pencil, Building2, LogOut, UserPlus, ShieldCheck, KeyRound, Ban, CircleCheck, Plus, Search, Infinity as Meta, X, Link2, RefreshCw, Cable} from 'lucide-react'
import {NexoMark} from './NexoMark'
import './platform.css'

type Company = {id:string,nome:string}
type Unit = Company & {empresa_id:string}
type Admin = {id:string,name:string,email:string,ativo:boolean,admin_company_id:string|null,session_version:number}
type Directory = {companies:Company[],units:Unit[],users:Admin[]}
type Connection = {account:{id?:string,name?:string,subscribed?:string},missing:string[],webhook:string}
const reason=(e:unknown)=>e instanceof Error?e.message:'Falha na solicitação.'

async function request(path:string, method='GET', data?:unknown){
 const response=await fetch(path,{method,headers:{'Content-Type':'application/json','Accept':'application/json'},body:JSON.stringify(data)})
 const result=await response.json()
 if(!response.ok)throw Error(Object.values(result.errors??{}).flat()[0] || result.message || 'Verifique os dados e tente novamente.')
 return result
}


function ConnectionPanel({units,company}:{units:Unit[],company:string}){
 const [selected,select]=useState('')
 const unit=units.find(u=>u.id===selected)??units[0]
 const [data,set]=useState<Connection>()
 const [message,notify]=useState('')
 const [busy,lock]=useState(false)
 const [revision,refresh]=useState(0)
 const cleanup=useRef(()=>{})
 const path='/api/platform/meta/'+encodeURIComponent(unit?.id??'')
 useEffect(()=>{
  let live=true
  set(undefined)
  if(unit)request(path).then(result=>{if(live)set(result)}).catch(e=>{if(live)notify(reason(e))})
  return ()=>{live=false;cleanup.current()}
 },[path,revision])
 async function action(name:string,params:object={}){
  lock(true)
  try{
   const result=await request(path,'POST',{action:name,unit:unit.id,waba:data?.account.id,...params})
   notify(result.message??'Configuração atualizada.')
   refresh(v=>v+1)
  }catch(e){notify(reason(e))}finally{lock(false)}
 }
 async function connect(){
  const popup=window.open('about:blank','_blank','popup,width=610,height=695')
  if(!popup)return notify('Permita a janela de autorização da Meta.')
  lock(true)
  try{
   const {state}=await request(path,'POST',{unit:unit.id,action:'start'})
   const bus=new BroadcastChannel('nx-meta-'+state)
   const timer=window.setTimeout(()=>{cleanup.current();lock(false);notify('Autorização expirada.')},600000)
   cleanup.current=()=>{clearTimeout(timer);bus.close();popup.close()}
   bus.onmessage=({data:result})=>{
    cleanup.current()
    if(result.error){notify(result.error);lock(false)}
    else void action('connect',{state,code:result.code,waba:result.waba})
   }
   popup.location.replace('/api/platform/meta/signup#'+state)
   notify('Conclua a autorização na janela da Meta.')
  }catch(e){popup.close();lock(false);notify(reason(e))}
 }
 return <section>
  <div className="pm-row"><i className="pm-meta"><Meta/></i><h2>Meta Business</h2>
  {units.length>1&&<select disabled={busy} aria-label="Unidade" value={unit.id} onChange={e=>{select(e.target.value);notify('')}}>{units.map(u=><option key={u.id} value={u.id}>{u.nome}</option>)}</select>}</div>
  {!unit&&<p>Empresa sem unidade ativa.</p>}
  {data&&<>
   <article><div><strong>{data.account.name||'WhatsApp Business'}</strong><small>{data.account.id?'WABA '+data.account.id:'Aguardando conexão'}</small></div>
   <button className="pm-blue" disabled={busy||!!data.missing.length} onClick={connect}><Link2/>{data.account.id?'Reconectar':'Conectar com Facebook'}</button>
   {data.account.id&&<button disabled={busy} onClick={()=>action('sync')}><RefreshCw/>Sincronizar</button>}</article>
   {data.missing.length>0&&<details><summary>Configuração do servidor pendente</summary><p>{data.missing.join(' · ')}</p></details>}
   {data.account.id&&<article><Cable/><div><strong>{data.account.subscribed?'Webhook inscrito':'Recebimento de eventos'}</strong><small>{data.webhook}</small></div>
   <button disabled={busy||!!data.missing.length} onClick={()=>{if(confirm('Alterar o recebimento de eventos da WABA '+data.account.id+' de '+company+' para o NEXO?'))void action('subscribe',{confirm:true})}}>Inscrever webhook</button></article>}
  </>}
  {message&&<p role="status">{message}</p>}
  {busy&&message.startsWith('Conclua')&&<button onClick={()=>{cleanup.current();lock(false);notify('')}}>Cancelar</button>}
 </section>
}

export default function Platform({logout}:{logout:()=>Promise<void>}){
 const [directory,set]=useState<Directory>()
 const [selected,select]=useState('')
 const [tab,navigate]=useState('admins')
 const [form,open]=useState('')
 const [editing,edit]=useState<Admin>()
 const [busy,lock]=useState(false)
 const [message,notify]=useState('')
 const [query,search]=useState('')
 const dialog=useRef<HTMLDialogElement>(null)
 const company=directory?.companies.find(c=>c.id===selected)??directory?.companies[0]
 const users=directory?.users.filter(a=>a.admin_company_id===company?.id)??[]
 const matches=users.filter(a=>(a.name+' '+a.email).toLowerCase().includes(query.toLowerCase()))
 const pending=directory?.users.filter(a=>!a.admin_company_id)??[]
 async function load(){set(await request('/api/platform'))}
 useEffect(()=>{void load().catch(e=>notify(reason(e)))},[])
 function show(mode:string,user?:Admin){
  notify('');edit(user);open(mode);dialog.current?.showModal()
 }
 async function save(path:string,data:object,method='POST'){
  lock(true);notify('')
  try{
   const result=await request('/api/'+path,method,data)
   dialog.current?.close()
   if(path==='rede/empresas'){select(result.id);navigate('admins')}
   search('')
   await load()
   notify('Alteração salva.')
  }catch(e){notify(reason(e))}finally{lock(false)}
 }
 function update(user:Admin,params:object){
  return save('platform/users/'+encodeURIComponent(user.id),{active:user.ativo,version:user.session_version,...params},'PATCH')
 }
 function submit(event:FormEvent<HTMLFormElement>){
  event.preventDefault()
  const values=Object.fromEntries(new FormData(event.currentTarget))
  if(form==='rename'&&company)void save('platform/companies/'+encodeURIComponent(company.id),{nome:values.nome,previous:company.nome},'PATCH')
  else if(form==='company')void save('rede/empresas',values)
  else if(editing){
   if(!values.password)delete values.password
   void update(editing,values)
  }else void save('platform/users',{...values,company:company?.id})
 }
 return <div className="it-platform">
 <aside><NexoMark wordmark/><small>PAINEL MASTER</small>
 <button aria-current={tab==='admins'} onClick={()=>navigate('admins')}><ShieldCheck/>Administradores</button>
 <button aria-current={tab==='meta'} onClick={()=>navigate('meta')}><Meta/>Meta Business</button>
 <footer><img src="/itwan.svg" alt="ITWAN"/><button title="Sair" aria-label="Sair" onClick={logout}><LogOut/></button></footer></aside>
 <div className="pm-content"><header><Building2/><select aria-label="Empresa" disabled={busy} value={company?.id??''} onChange={e=>{select(e.target.value);search('');notify('')}}>
 {directory?.companies.map(c=><option key={c.id} value={c.id}>{c.nome}</option>)}</select>
 <button disabled={busy} onClick={()=>show('company')}><Plus/>Nova empresa</button><span>ITWAN</span></header>
 <main>
 {message&&!form&&<p role="status">{message}</p>}
 {company&&<><div className="pm-banner"><i><Building2/></i><div><small>EMPRESA SELECIONADA</small><h1>{company.nome} <button type="button" disabled={busy} aria-label="Editar nome da empresa" title="Editar nome da empresa" onClick={()=>show('rename')}><Pencil/></button></h1></div>
 {tab==='admins'&&<button className="pm-primary" disabled={busy} onClick={()=>show('admin')}><UserPlus/>Novo administrador</button>}</div>
 {tab==='meta'?<ConnectionPanel key={company.id} company={company.nome} units={directory!.units.filter(u=>u.empresa_id===company.id)}/>:<>
 {pending.map(user=><section key={user.id} className="pm-row"><div><strong>Administrador sem empresa</strong><small>{user.email}</small></div>
 <button disabled={busy} onClick={()=>{if(confirm('Vincular '+user.email+' a '+company.nome+'?'))void update(user,{company:company.id})}}>Vincular a {company.nome}</button></section>)}
 <section><div className="pm-row"><ShieldCheck/><h2>Administradores ({users.length})</h2>
 <label className="pm-search"><Search/><input type="search" aria-label="Buscar administrador" placeholder="Nome ou e-mail" value={query} onChange={e=>search(e.target.value)}/></label></div>
 {matches.map(user=><article key={user.id}><i>{user.name.slice(0,1).toUpperCase()}</i><div><strong>{user.name}</strong><small>{user.email}</small></div>
 <b data-active={user.ativo}>{user.ativo?'Ativo':'Suspenso'}</b>
 <button disabled={busy} title="Editar login" aria-label={'Editar login de '+user.name} onClick={()=>show('edit',user)}><KeyRound/></button>
 <button disabled={busy} title={user.ativo?'Suspender':'Reativar'} aria-label={(user.ativo?'Suspender ':'Reativar ')+user.name} onClick={()=>{if(confirm((user.ativo?'Suspender ':'Reativar ')+user.email+'?'))void update(user,{active:!user.ativo})}}>{user.ativo?<Ban/>:<CircleCheck/>}</button></article>)}
 {!matches.length&&<p>{query?'Nenhum resultado.':'Cadastre o primeiro administrador da empresa.'}</p>}</section></>}
 </>}
 {directory&&!company&&<section>Cadastre a primeira empresa para começar.</section>}
 </main></div>
 <dialog ref={dialog} onClose={()=>open('')} onCancel={e=>{if(busy)e.preventDefault()}}>
 {form&&<form onSubmit={submit}><fieldset disabled={busy}>
 <div className="pm-row"><h2>{form==='rename'?'Editar nome da empresa':form==='company'?'Nova empresa':editing?'Editar login':'Novo administrador'}</h2><button type="button" aria-label="Fechar" onClick={()=>dialog.current?.close()}><X/></button></div>
 {form==='company'||form==='rename'?<label>Nome da empresa<input defaultValue={form==='rename'?company?.nome:''} autoFocus required name="nome" minLength={2} maxLength={100}/></label>:<>
 <p>{company?.nome}{editing?' · '+editing.name:''}</p>
 {!editing&&<label>Nome completo<input required name="name" maxLength={120}/></label>}
 <label>E-mail de acesso<input name="email" type="email" required autoComplete="off" defaultValue={editing?.email}/></label>
 <label>{editing?'Nova senha (opcional)':'Senha inicial'}<input name="password" type="password" autoComplete="new-password" required={!editing} minLength={15} maxLength={72} placeholder="Mínimo de 15 caracteres"/></label>
 </>}
 {message&&<p role="alert">{message}</p>}<button className="pm-primary">Salvar</button>
 </fieldset></form>}
 </dialog></div>
}
