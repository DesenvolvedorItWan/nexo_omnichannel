import {DeskHeading} from './WorkspaceParts'
import {useEffect,useState} from 'react'
import {ArrowLeft, CheckCircle2, FileText, Plus, RefreshCw, Smartphone} from 'lucide-react'
import './meta-templates.css'

type Model={id:string;name:string;category:string;language:string;body:string;buttons:string[];status:string;examples?:string[];revision?:number;waba?:string}
type Line={id:string;name:string;waba:string;phoneId:string;ready:boolean;signed:boolean;models:Model[];synced?:string;phone?:{display:string;name:string;quality:string;verification:string}}
type Catalog={numbers:Line[];drafts:Model[];message?:string}
const path='/api/admin/company'
const statuses:Record<string,string>={DRAFT:'Rascunho',APPROVED:'Aprovado',REJECTED:'Rejeitado',PENDING:'Em análise',SUBMITTING:'Enviando',CHECK:'Verificar na Meta',PAUSED:'Pausado',DISABLED:'Desativado'}
const categories:Record<string,string>={MARKETING:'Marketing',UTILITY:'Utilidade',AUTHENTICATION:'Autenticação'}
const empty:Model={id:'',name:'',category:'MARKETING',body:'',buttons:[],language:'pt_BR',status:'DRAFT',examples:[]}
const invitation:Model={...empty,name:'convite_jantar',body:'Olá, {{1}}! A Leal Moreira convida você para um jantar de apresentação do {{2}}.\n\nData e horário: {{3}}\nLocal: {{4}}\n\nPodemos confirmar sua presença?',examples:['Ana','Torre Verdant','15 de maio às 19h','Espaço de eventos'],buttons:['Confirmar presença','Não poderei comparecer','Mais informações']}
const vars=(s:string)=>Array.from(s.matchAll(/\{\{[1-9]\d*\}\}/g),m=>m[0])
async function request(url:string,body?:object){
  const response=await fetch(url,body?{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)}:{cache:'no-store'})
  const result=await response.json().catch(()=>null)
  if(!response.ok||!result)throw Error(result?.error||'Não foi possível acessar o catálogo.')
  return result
}
function Preview({model}:{model:Model}){
  const text=model.body.replace(/\{\{(\d+)\}\}/g,(key,i)=>model.examples?.[Number(i)-1]||key)
  return <aside className="mt-preview"><strong>Prévia do texto e das respostas</strong>
    <article>{text||'O texto da mensagem aparecerá aqui.'}</article>
    {model.buttons.filter(Boolean).map((b,i)=><span key={i}>{b}</span>)}
  </aside>
}
export function MetaTemplates({channels}:{channels:()=>void}){
  const [data,set]=useState<Catalog>(),[unit,scope]=useState(''),[number,select]=useState('')
  const [edit,form]=useState<Model>(),[selected,view]=useState<Model>()
  const [error,warn]=useState(''),[busy,lock]=useState(false),[remote,tab]=useState(false)
  const [query,search]=useState(''),[filter,status]=useState(''),[version,reload]=useState(0)
  useEffect(()=>{
    let active=true
    request(path).then(async company=>{
      const catalog=await request(path+'/meta')
      if(active){scope(company.unit.id);set(catalog);select(catalog.numbers[0]?.id||'')}
    }).catch(e=>{if(active)warn(e.message)})
    return ()=>{active=false}
  },[version])
  const line=data?.numbers.find(n=>n.id===number)
  const items=(remote?line?.models:data?.drafts)||[]
  const rows=items.filter(m=>(!filter||filter===m.status)&&(m.name+' '+m.body).toLowerCase().includes(query.toLowerCase().trim()))
  function switchTab(value:boolean){tab(value);view(undefined);status('');search('')}
  async function act(action:string,model?:Model){
    if(busy)return
    if(action==='submit'&&!confirm('Enviar o modelo '+model?.name+' para análise da Meta na conta '+line?.waba+'? Nenhuma mensagem será enviada aos clientes.'))return
    if(action==='remove'&&!confirm('Excluir o rascunho '+model?.name+'?'))return
    lock(true);warn('')
    try{
      const result=await request(path+'/meta',{...model,action,unit,number,confirm:action==='submit'})
      set(result);form(undefined);switchTab(action==='sync')
    }catch(e){warn((e as Error).message)}
    finally{lock(false)}
  }
  function start(m:Model){warn('');form({...m,buttons:[...m.buttons],examples:[...(m.examples||[])]});view(undefined)}
  return <div className="it-desk mt"><section>
    <DeskHeading icon={FileText} title="Templates HSM" hint="Modelos de mensagem e aprovações do WhatsApp oficial.">
      <button disabled={busy||!!edit} onClick={channels}><Smartphone size={15}/>Canais</button>
    </DeskHeading>
    {error&&<p role="alert">{error} {!edit&&<button disabled={busy} onClick={()=>{warn('');switchTab(false);reload(x=>x+1)}}>Atualizar</button>}</p>}
    {!error&&!edit&&data?.message&&<p role="status">{data.message}</p>}
    {!data&&!error&&<p>Carregando modelos…</p>}
    {edit?<form className="mt-editor" onSubmit={e=>{e.preventDefault();void act(edit.id?'edit':'create',edit)}}>
      <div className="mt-fields">
        <div className="it-actions"><button type="button" disabled={busy} onClick={()=>{form(undefined);warn('')}}><ArrowLeft size={15}/>Voltar</button><strong>{edit.id?'Editar rascunho':'Novo modelo · Português (Brasil)'}</strong></div>
        {!edit.id&&!edit.body&&<button type="button" onClick={()=>start(invitation)}>Usar exemplo de convite para jantar</button>}
        <label>Nome do modelo<input required pattern="[a-z0-9_]+" maxLength={128} placeholder="convite_jantar" value={edit.name} onChange={e=>form({...edit,name:e.target.value})}/></label>
        <label>Categoria<select value={edit.category} onChange={e=>form({...edit,category:e.target.value})}><option value="MARKETING">Marketing</option><option value="UTILITY">Utilidade</option></select></label>
        <label>Mensagem · {edit.body.length}/1024<textarea required rows={6} maxLength={1024} value={edit.body} onChange={e=>{
          const body=e.target.value
          form({...edit,body,examples:vars(body).map((_,i)=>edit.examples?.[i]||'')})
        }}/></label>
        <small>Use {'{{1}}'}, {'{{2}}'} e assim por diante. Preencha os exemplos com dados fictícios.</small>
        {vars(edit.body).map((v,i)=><label key={i}>Exemplo de {v}<input required maxLength={120} value={edit.examples?.[i]||''} onChange={e=>{const a=[...(edit.examples||[])];a[i]=e.target.value;form({...edit,examples:a})}}/></label>)}
        <fieldset><legend>Respostas rápidas opcionais</legend>{[0,1,2].map(i=><input key={i} aria-label={'Resposta '+(i+1)} placeholder={'Botão '+(i+1)} maxLength={25} value={edit.buttons[i]||''} onChange={e=>{const a=[...edit.buttons];a[i]=e.target.value;form({...edit,buttons:a})}}/>)}</fieldset>
        <button className="primary" disabled={busy}>Salvar rascunho</button>
      </div><Preview model={edit}/>
    </form>:data&&<>
      <div className="it-tools">
        {line?<label>Canal<select value={number} disabled={busy} onChange={e=>{select(e.target.value);switchTab(false)}}>{data.numbers.map(n=><option key={n.id} value={n.id}>{n.name}</option>)}</select></label>:<span>Cadastre um número oficial para sincronizar com a Meta.</span>}
        {line&&<button disabled={busy||!line.ready} onClick={()=>act('sync')}><RefreshCw size={15}/>Verificar e sincronizar</button>}
        <button className="primary" disabled={busy} onClick={()=>start(empty)}><Plus size={15}/>Novo modelo</button>
      </div>
      {line&&<div className="mt-info">
        <strong>WABA {line.waba||'não informada'}</strong>
        {!line.ready?'Complete o cadastro em Canais.':line.phone?<><CheckCircle2 size={15}/>{line.phone.display} · {line.phone.name} · Qualidade {line.phone.quality||'—'} · Verificação {line.phone.verification||'—'} · {new Date(line.synced!).toLocaleString('pt-BR')}</>:'Ainda sem sincronização.'}
        {!line.signed&&<span>App Secret ausente no canal.</span>}
      </div>}
      {busy&&<p role="status">Processando solicitação…</p>}
      <div className="it-tools">
        <div className="segmentado"><button className={!remote?'active':''} onClick={()=>switchTab(false)}>Meus modelos</button><button disabled={!line} className={remote?'active':''} onClick={()=>switchTab(true)}>Catálogo da Meta</button></div>
        <input type="search" aria-label="Buscar modelo" placeholder="Buscar modelo" value={query} onChange={e=>search(e.target.value)}/>
        <select aria-label="Filtrar por status" value={filter} onChange={e=>status(e.target.value)}><option value="">Todos os status</option>{[...new Set(items.map(x=>x.status))].map(x=><option key={x} value={x}>{statuses[x]||x}</option>)}</select>
      </div>
      {selected&&<div className="mt-details"><button onClick={()=>view(undefined)}>Fechar prévia</button><Preview model={selected}/></div>}
      <div className="it-table"><table><thead><tr><th>Modelo</th><th>Categoria</th><th>Status</th><th>Ações</th></tr></thead>
      <tbody>{rows.map(m=><tr key={m.id}><td>{m.name}<small>{m.language}{m.waba?' · WABA '+m.waba:''}</small></td><td>{categories[m.category]||m.category}</td><td><span className={m.status==='APPROVED'?'online':'it-badge'}>{statuses[m.status]||m.status}</span></td>
      <td><div className="it-actions"><button onClick={()=>view(m)}>Prévia</button>
      {!remote&&m.status==='DRAFT'&&<>
        <button disabled={busy} onClick={()=>start(m)}>Editar</button>
        <button disabled={busy} className="danger" onClick={()=>act('remove',m)}>Excluir</button>
        {line?.ready&&<button disabled={busy} onClick={()=>act('submit',m)}>Enviar para análise</button>}
      </>}
      {!remote&&m.status!=='DRAFT'&&<button disabled={busy} onClick={()=>start({...m,id:'',name:m.name+'_copia'})}>Duplicar</button>}
      </div></td></tr>)}</tbody></table>
      {!rows.length&&<p className="empty">{query||filter?'Nenhum resultado.':remote?'Nenhum modelo sincronizado.':'Crie um rascunho para preparar mensagens e convites.'}</p>}</div>
    </>}
  </section></div>
}
