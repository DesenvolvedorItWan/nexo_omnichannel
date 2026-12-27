import {WhatsAppPreview,type Sample} from './WhatsAppPreview'
import {TemplateUpload} from './TemplateUpload'
import {DeskHeading,IconAction} from './WorkspaceParts'
import {useEffect,useState} from 'react'
import {ArrowLeft, Eye, Copy, Trash2, Pencil, FileText, Plus, RefreshCw, Smartphone} from 'lucide-react'
import './meta-templates.css'

type Model={number?:string;header?:string;footer?:string;media?:string;rejected_reason?:string;id:string;name:string;category:string;language:string;body:string;buttons:string[];status:string;examples?:string[];revision?:number;waba?:string}
type Line={id:string;name:string;waba:string;phoneId:string;ready:boolean;signed:boolean;models:Model[];synced?:string;phone?:{display:string;name:string;quality:string;verification:string}}
type Catalog={testing?:boolean;numbers:Line[];drafts:Model[];message?:string}
const path='/api/admin/company'
const statuses:Record<string,string>={DRAFT:'Rascunho',APPROVED:'Aprovado',REJECTED:'Rejeitado',PENDING:'Em análise',SUBMITTING:'Enviando',CHECK:'Verificar na Meta',PAUSED:'Pausado',DISABLED:'Desativado'}
const categories:Record<string,string>={MARKETING:'Marketing',UTILITY:'Utilidade',AUTHENTICATION:'Autenticação'}
const empty:Model={id:'',name:'',category:'MARKETING',body:'',buttons:[],language:'pt_BR',status:'DRAFT',examples:[]}
const invitation:Model={...empty,name:'convite_jantar',body:'Olá, {{1}}! A Leal Moreira convida você para um jantar de apresentação do {{2}}.\n\nData e horário: {{3}}\nLocal: {{4}}\n\nPodemos confirmar sua presença?',examples:['Ana','Torre Verdant','15 de maio às 19h','Espaço de eventos'],buttons:['Confirmar presença','Não poderei comparecer','Mais informações']}
const vars=(s:string)=>Array.from(s.matchAll(/\{\{[1-9]\d*\}\}/g),m=>m[0])
async function request(url:string,body?:object){
  const response=await fetch(url,body?{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)}:{cache:'no-store'})
  const result=await response.json().catch(()=>null)
  if(!response.ok||!result)throw Error(result?.message||result?.error||'Não foi possível acessar o catálogo.')
  return result
}
export function MetaTemplates({channels}:{channels:()=>void}){
  const [sample,asset]=useState<Sample>()
  const [data,set]=useState<Catalog>(),[unit,scope]=useState(''),[number,select]=useState('')
  const [edit,form]=useState<Model>(),[selected,view]=useState<Model>()
  const [error,warn]=useState(''),[busy,lock]=useState(false),[remote,tab]=useState(false)
  const [query,search]=useState(''),[filter,status]=useState(''),[version,reload]=useState(0)
  useEffect(()=>{
    let active=true
    request(path).then(async company=>{
      const catalog=await request(path+'/meta')
      if(catalog.unit&&catalog.unit!==company.unit.id)throw Error('Conta alterada. Atualize a página.')
      if(active){scope(company.unit.id);set(catalog);select(catalog.numbers[0]?.id||'')}
    }).catch(e=>{if(active)warn(e.message)})
    return ()=>{active=false}
  },[version])
  const line=data?.numbers.find(n=>n.id===number)
  const items=(remote?line?.models:data?.drafts.filter(d=>!d.number||d.number===number))||[]
  const sender=line?.phone?.name||line?.name
  const rows=items.filter(m=>(!filter||filter===m.status)&&(m.name+' '+m.body).toLowerCase().includes(query.toLowerCase().trim()))
  function switchTab(value:boolean){tab(value);view(undefined);status('');search('')}
  async function act(action:string,model?:Model){
    if(busy)return
    if(action==='test'&&!confirm('Enviar mensagem real ao destinatário de homologação configurado no servidor?'))return
    if(action==='submit'&&!confirm('Enviar o modelo '+model?.name+' para análise da Meta na conta '+line?.waba+'? Nenhuma mensagem será enviada aos clientes.'))return
    if(action==='remove'&&!confirm('Excluir o rascunho '+model?.name+'?'))return
    lock(true);warn('')
    try{
      const result=await request(path+'/meta',{...model,action,unit,number,confirm:action==='submit'||action==='test',buttons:model?.buttons.filter(Boolean)})
      set(result);form(undefined);switchTab(action==='sync')
    }catch(e){warn((e as Error).message)}
    finally{lock(false)}
  }
  function start(m:Model){asset(undefined);warn('');if(m.number)select(m.number);form({...m,buttons:[...m.buttons],examples:[...(m.examples||[])]});view(undefined)}
  return <div className="it-desk mt"><section>
    <DeskHeading icon={FileText} title="Templates HSM" hint="Modelos de mensagem e aprovações do WhatsApp oficial.">
      <button disabled={busy||!!edit} onClick={channels}><Smartphone size={15}/>Canais</button>
    </DeskHeading>
    {error&&<p role="alert">{error} {!edit&&<button disabled={busy} onClick={()=>{warn('');switchTab(false);reload(x=>x+1)}}>Atualizar</button>}</p>}
    {!error&&!edit&&data?.message&&<p role="status">{data.message}</p>}
    {!data&&!error&&<p>Carregando modelos…</p>}
    {edit?<form className="mt-editor" onSubmit={e=>{e.preventDefault();if(edit.header&&edit.header!=='NONE'&&(!edit.media||!line))return;void act(edit.id?'edit':'create',edit)}}>
      <div className="mt-fields">
        <div className="it-actions"><button type="button" disabled={busy} onClick={()=>{if(confirm('Descartar alterações e voltar à lista?')){form(undefined);warn('')}}}><ArrowLeft size={15}/>Voltar</button><strong>{edit.id?'Editar rascunho':'Novo modelo · Português (Brasil)'}</strong></div>
        {!edit.id&&!edit.name&&!edit.body&&!edit.media&&!busy&&<button type="button" onClick={()=>start(invitation)}>Usar exemplo de convite para jantar</button>}
        <label>Nome do modelo<input required pattern="[a-z0-9_]+" maxLength={512} placeholder="convite_jantar" value={edit.name} onChange={e=>form({...edit,name:e.target.value})}/></label>
        <label>Categoria<select value={edit.category} onChange={e=>form({...edit,category:e.target.value})}><option value="MARKETING">Marketing</option><option value="UTILITY">Utilidade</option></select></label>
        <label>Idioma<select disabled value="pt_BR"><option value="pt_BR">Português (Brasil)</option></select></label>
        <label>Linha<select value={number} disabled={busy} onChange={e=>{select(e.target.value);asset(undefined);form({...edit,media:undefined})}}>{data?.numbers.map(n=><option key={n.id} value={n.id}>{n.name}</option>)}</select></label>
        <label>Cabeçalho<select value={edit.header||'NONE'} disabled={busy} onChange={e=>{asset(undefined);form({...edit,header:e.target.value,media:undefined})}}><option value="NONE">Sem mídia</option><option value="IMAGE">Imagem</option><option value="VIDEO">Vídeo MP4</option><option value="DOCUMENT">Documento PDF</option></select></label>
        {edit.header&&edit.header!=='NONE'&&<TemplateUpload sample={asset} key={number+edit.header} unit={unit} kind={edit.header} lock={lock} token={edit.media} onChange={media=>form(prev=>prev?{...prev,media}:prev)}/>}
        <label>Rodapé opcional<input maxLength={60} value={edit.footer||''} onChange={e=>form({...edit,footer:e.target.value})}/></label>
        <label>Mensagem · {edit.body.length}/1024<textarea required rows={6} maxLength={1024} value={edit.body} onChange={e=>{
          const body=e.target.value
          form({...edit,body,examples:vars(body).map((_,i)=>edit.examples?.[i]||'')})
        }}/></label>
        <small>Use {'{{1}}'}, {'{{2}}'} e assim por diante. Preencha os exemplos com dados fictícios.</small>
        {vars(edit.body).map((v,i)=><label key={i}>Exemplo de {v}<input required value={edit.examples?.[i]||''} onChange={e=>{const a=[...(edit.examples||[])];a[i]=e.target.value;form({...edit,examples:a})}}/></label>)}
        <fieldset><legend>Respostas rápidas opcionais</legend>{Array.from({length:Math.min(10,Math.max(3,edit.buttons.length+1))}).map((_,i)=><input key={i} aria-label={'Resposta '+(i+1)} placeholder={'Botão '+(i+1)} maxLength={25} value={edit.buttons[i]||''} onChange={e=>{const a=[...edit.buttons];a[i]=e.target.value;form({...edit,buttons:a})}}/>)}</fieldset>
        <button className="primary" disabled={busy||!!(edit.header&&edit.header!=='NONE'&&(!edit.media||!line))}>Salvar rascunho</button>
      </div><WhatsAppPreview model={edit} unit={unit} sender={sender} sample={sample}/>
    </form>:data&&<>
      <div className="it-tools">
        {line?<label>Canal<select value={number} disabled={busy} onChange={e=>{select(e.target.value);switchTab(false)}}>{data.numbers.map(n=><option key={n.id} value={n.id}>{n.name}</option>)}</select></label>:<span>Cadastre um número oficial para sincronizar com a Meta.</span>}
        {line&&<button disabled={busy||!line.ready} onClick={()=>act('sync')}><RefreshCw size={15}/>Verificar e sincronizar</button>}
        <button className="primary" disabled={busy} onClick={()=>start(empty)}><Plus size={15}/>Novo modelo</button>
      </div>
      {line&&<details className="mk-hsm-line"><summary><Smartphone size={16}/>{line.phone?.display||line.name}
        <span className="mk-tag" data-hue={line.ready&&line.synced?'green':'amber'}>{!line.ready?'Cadastro incompleto':line.synced?'Sincronizado':'Sem sincronização'}</span>
        {!line.signed&&<span className="mk-tag" data-hue="amber">App Secret ausente no canal.</span>}
       </summary>
       <div>WABA {line.waba||'não informada'}{!line.ready?' · Complete o cadastro em Canais.':line.phone&&<> · {line.phone.name} · Qualidade {line.phone.quality||'—'} · Verificação {line.phone.verification||'—'}</>}
       {line.synced&&<> · {new Date(line.synced).toLocaleString('pt-BR')}</>}</div>
      </details>}
      {busy&&<p role="status">Processando solicitação…</p>}
      <div className="it-tools">
        <div className="segmentado"><button className={!remote?'active':''} onClick={()=>switchTab(false)} aria-pressed={!remote}><FileText size={16}/>Meus modelos</button><button disabled={!line} className={remote?'active':''} onClick={()=>switchTab(true)} aria-pressed={remote}><Smartphone size={16}/>Catálogo da Meta</button></div>
        <input type="search" aria-label="Buscar modelo" placeholder="Buscar modelo" value={query} onChange={e=>search(e.target.value)}/>
        <select aria-label="Filtrar por status" value={filter} onChange={e=>status(e.target.value)}><option value="">Todos os status</option>{[...new Set(items.map(x=>x.status))].map(x=><option key={x} value={x}>{statuses[x]||x}</option>)}</select>
      </div>
      {selected&&<div className="mt-details"><button onClick={()=>view(undefined)}>Fechar prévia</button><WhatsAppPreview model={selected} unit={unit} sender={sender} sample={sample}/></div>}
      <div className="mk-grid">{rows.map(m=><article key={m.id} className="mk-card">
       <div className="mk-title"><i className="mk-icon" data-hue="green"><FileText size={19}/></i><h3>{m.name}</h3>
        <span className="mk-tag" data-hue={m.status==='APPROVED'?'green':m.status==='REJECTED'?'red':m.status==='DRAFT'?'gray':'amber'}>{statuses[m.status]||m.status}</span></div>
       <small>{categories[m.category]||m.category} · {m.language}{m.waba?' · WABA '+m.waba:''}</small>
       <p className="mk-excerpt">{m.body}</p>
       {m.status==='REJECTED'&&<span className="mk-tag" data-hue="red">{m.rejected_reason||'Motivo não informado pela Meta.'}</span>}
       <footer><button onClick={()=>{view(m);requestAnimationFrame(()=>document.querySelector<HTMLElement>('.mt-details button')?.focus())}}><Eye size={16}/>Prévia</button>
      {!remote&&m.status==='DRAFT'&&<>
        <IconAction icon={Pencil} label={'Editar '+m.name} disabled={busy} onClick={()=>start(m)}/>
        <IconAction icon={Trash2} label={'Excluir '+m.name} disabled={busy} onClick={()=>act('remove',m)}/>
        {line?.ready&&<button disabled={busy} onClick={()=>act('submit',m)}>Enviar para análise</button>}
      </>}
      {!remote&&m.status==='APPROVED'&&<button disabled={busy||!data.testing||m.number!==number} onClick={()=>act('test',m)}>Enviar teste</button>}
      {!remote&&m.status!=='DRAFT'&&<button disabled={busy} onClick={()=>start({...m,id:'',name:m.name+'_copia'})}><Copy size={15}/>Duplicar</button>}
      </footer></article>)}
      {!rows.length&&<p className="empty">{query||filter?'Nenhum resultado.':remote?'Nenhum modelo sincronizado.':'Crie um rascunho para preparar mensagens e convites.'}</p>}</div>
    </>}
  </section></div>
}
