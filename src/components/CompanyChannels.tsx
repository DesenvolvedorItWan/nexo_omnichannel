import {IconAction,DeskHeading} from './WorkspaceParts'
import {useState,useEffect} from 'react'
import {Building2,Plus,Plug,Radio,Search,Pencil,Settings2,Play,CloudDownload,UsersRound,Landmark,ArrowRight,LockKeyhole,Save} from 'lucide-react'
import {useRede,carregarRede,abrirUnidade,type Empresa} from '../lib/rede'


const types={cvcrm:'CV CRM · Leads',sienge:'Sienge · Relacionamento'}
type Connector={service?:string;type:keyof typeof types;id:string;name:string;ref:string;api?:{label:string;ready:boolean;tenant:string;keys:string[]}}
type Sample={source:Connector;page:number;demo?:boolean;more:boolean;skipped:number[];ref?:string;rows:{id:string;nome:string;telefone:string;empreendimento:string}[]}
const report=(r:{created:number;updated:number;conflicts:number[]})=>r.created+' novos · '+r.updated+' atualizados · '+r.conflicts.length+' conflitos ignorados'
type Unit={id:string;nome:string}
type Data={company:Unit;unit:Unit;integrations:Connector[];services:string[];destinations:{id:string;nome:string}[]}
const url='/api/admin/company'
async function api(path:string,body?:object,method="POST"){
 const r=await fetch(path,body?{method,headers:{'Content-Type':'application/json'},body:JSON.stringify(body)}:{cache:'no-store'})
 const j=await r.json().catch(()=>null)
 if(!r.ok||!j)throw Error(j?.error||'Não foi possível concluir a operação.')
 return j
}
export function CompanyChannels({page,open}:{page:string;open:(id:string)=>void}){
 const network=useRede()
 const [data,set]=useState<Data>(),[item,edit]=useState<Connector>(),[message,tell]=useState(''),[busy,lock]=useState(false)
 const [version,refresh]=useState(0),[source,select]=useState(''),[rows,preview]=useState<unknown[]>([])
 const [sample,display]=useState<Sample>()
 const [company,setCompany]=useState<Pick<Empresa,'id'|'nome'|'segmento'>>()
 const [query,filter]=useState('')

 useEffect(()=>{
  let alive=true
  Promise.all([api(url),carregarRede()]).then(([d])=>{if(alive)set(d)}).catch(e=>{if(alive)tell(e.message)})
  return ()=>{alive=false}
 },[version])
 async function run(fn:()=>Promise<string>){
  lock(true);tell('')
  try{tell(await fn());refresh(v=>v+1)}catch(e){tell((e as Error).message)}finally{lock(false)}
 }
 const sources=data?.integrations||[]
 const destinationName=(c:Connector)=>c.service?data?.destinations.find(x=>x.id===c.service)?.nome||'Serviço indisponível':c.type==='cvcrm'?'Comercial':'Relacionamento'
 const options:Connector[]=['cvcrm','sienge'].flatMap(type=>{
  const configured=sources.filter(s=>s.type===type)
  return configured.length?configured:[{id:'',name:type==='cvcrm'?'CV CRM':'Sienge',type:type as Connector['type'],ref:''}]
 })
 async function consult(c:Connector,demo=false,page=1){
  lock(true);tell('');display(undefined)
  try{
   const result=await api(url+'/preview',{unit:data?.unit.id,connector:c.id,demo:demo?c.type:undefined,page})
   display({...result,source:c})
  }catch(e){tell((e as Error).message)}finally{lock(false)}
 }

 const integrations=page==='integrations'

 const Icon=integrations?Plug:page==='accounts'?Building2:Radio
 // O identificador interno continua separando os dados das contas já cadastradas.
 const destination=(e:Empresa)=>e.unidades.find(u=>u.status==='ativa'&&u.principal)??e.unidades.find(u=>u.status==='ativa')
 const switchTo=async(id:string)=>{
  const target=network.empresas.find(e=>e.id===id)
  const unit=target&&destination(target)
  if(!unit||id===data?.company.id)return
  lock(true)
  try{await abrirUnidade(unit.id,'dashboard')}catch(e){tell((e as Error).message);lock(false)}
 }
 const companies=network.empresas.filter(e=>[e.nome,e.segmento].join(' ').toLowerCase().includes(query.trim().toLowerCase()))
 return <div className="it-desk company-panel"><section>
 <DeskHeading icon={Icon} title={integrations?"Integrações":"Empresas"} hint={integrations?"Fontes de contatos e serviços de destino.":"Empresas e ambientes de atendimento."}/>
 {message&&<p role="status">{message}</p>}
 {!data&&!message&&<p role="status">Carregando dados da empresa…</p>}
 {data&&(page==='accounts'?<>
 <div className="it-tools"><Search size={16}/><input type="search" aria-label="Buscar empresa" placeholder="Nome ou segmento" value={query} onChange={e=>filter(e.target.value)}/>
 <button disabled={busy||!!company} className="primary" onClick={()=>setCompany({nome:'',segmento:'',id:''})}><Plus size={16}/>Nova empresa</button></div>
 {company&&<form className="mk-settings" key={company.id} onSubmit={e=>{
  e.preventDefault()
  void run(async()=>{
   const nome=company.nome.trim(),segmento=(company.segmento||'').trim()
   if(nome.length<2)throw Error('Informe o nome da empresa.')
   if(company.id)await api('/api/rede/empresas/'+encodeURIComponent(company.id),{nome,segmento},'PATCH')
   else await api('/api/rede/empresas',{nome,segmento,cor:'#00734d'})
   setCompany(undefined);filter('')
   return company.id?'Empresa atualizada.':'Empresa criada. Abra a empresa para configurar seus canais.'
  })
 }}>
 <h3>{company.id?'Editar empresa':'Nova empresa'}</h3>
 <label>Nome da empresa<input autoFocus required minLength={2} maxLength={100} value={company.nome} onChange={e=>setCompany({...company,nome:e.target.value})}/></label>
 <label>Segmento (opcional)<input maxLength={100} value={company.segmento} onChange={e=>setCompany({...company,segmento:e.target.value})}/></label>
 <div className="it-actions"><button disabled={busy} className="primary">Salvar empresa</button><button type="button" disabled={busy} onClick={()=>setCompany(undefined)}>Cancelar</button></div>
 </form>}
 <div className="mk-grid">
 {companies.map(e=><article className="mk-card" key={e.id}>
  <div className="mk-title"><i className="mk-icon" data-hue="blue"><Building2 size={20}/></i><h3>{e.nome}</h3>
   <IconAction icon={Pencil} label={'Editar '+e.nome} disabled={busy||!!company} onClick={()=>setCompany(e)}/></div>
  {e.segmento&&<p>{e.segmento}</p>}
  <footer>{e.id===data.company.id?<><span className="mk-tag" data-hue="green">Conta atual</span><button disabled={busy||!!company} onClick={()=>open('channels')}><Radio size={16}/>Canais</button></>:<button disabled={busy||!!company||!destination(e)} onClick={()=>switchTo(e.id)}>{destination(e)?'Abrir empresa':'Indisponível'}<ArrowRight size={15}/></button>}</footer>
 </article>)}
 {!companies.length&&<p>Nenhuma empresa encontrada.</p>}</div>
 </>:<>
 <div className="it-tools nx-connect-tools">
 <button className="primary" disabled={busy||!!item} onClick={()=>{display(undefined);edit({type:"cvcrm",name:"",ref:"",id:""})}}><Plus size={15}/>Nova integração</button></div>

 {item&&<form className="mk-settings" onSubmit={e=>{e.preventDefault();void run(async()=>{await api(url+'/connectors',{...item,unit:data.unit.id});edit(undefined);return 'Configuração salva. Nenhum dado foi consultado.'})}}>
 <h3>{item.id?'Editar integração':'Nova integração'}</h3>
 <label>Tipo<select disabled={!!item.id} value={item.type} onChange={e=>edit({...item,ref:'',type:e.target.value as Connector['type']})}>{Object.entries(types).filter(([id])=>integrations===['cvcrm','sienge'].includes(id)).map(([id,title])=><option key={id} value={id}>{title}</option>)}</select></label>
 <label>Nome<input required maxLength={120} value={item.name} onChange={e=>edit({...item,name:e.target.value})}/></label>
 <label>Serviço de destino<select value={item.service||''} onChange={e=>edit({...item,service:e.target.value})}><option value="">Padrão · {item.type==='cvcrm'?'Comercial':'Relacionamento'}</option>{data.destinations.map(s=><option key={s.id} value={s.id}>{s.nome}</option>)}</select></label>
 <label>Endereço da empresa (opcional)<input placeholder={item.type==="cvcrm"?"https://empresa.cvcrm.com.br":"https://empresa.sienge.com.br"} type="url" maxLength={300} value={item.ref} onChange={e=>edit({...item,ref:e.target.value})}/></label>
 <small>O endereço é opcional. Mantenha tokens e senhas no servidor.</small>
 {integrations&&<details><summary><LockKeyhole size={15}/>Configuração no servidor</summary>
  <span>{item.type==='cvcrm'?'CV CRM · E-mail e token de leitura de leads':'Sienge · Usuário e senha da API de clientes'}</span>
  {item.api?<div style={{overflowWrap:'anywhere'}}>{item.api.keys.map((k,i)=><div key={k}><code>{k}</code>{i===0&&item.api?.tenant?' = '+item.api.tenant:''}</div>)}</div>:<span>Salve e abra a configuração para ver os nomes das variáveis desta integração.</span>}
 </details>}



 <div className="it-actions"><button disabled={busy} className="primary"><Save size={16}/>Salvar</button><button type="button" disabled={busy} onClick={()=>edit(undefined)}>Cancelar</button></div></form>}
 <div className="mk-grid">
 {options.map(c=><article key={c.id||c.type} className="mk-card">
  <div className="mk-title">
   <i className="mk-icon" data-hue={c.type==='cvcrm'?'blue':'purple'}>{c.type==='cvcrm'?<UsersRound size={20}/>:<Landmark size={20}/>}</i>
   <h3>{c.name}</h3>
   <span className="mk-tag" data-hue={c.api?.ready?'green':'amber'}>{c.api?.label||'Não configurada'}</span>
  </div>
  <div className="mk-route"><span>{c.type==='cvcrm'?'Leads':'Clientes'}</span><ArrowRight size={16}/><strong>{destinationName(c)}</strong></div>
  <footer>
   <button disabled={busy||!!item} aria-label={'Configurar '+c.name} onClick={()=>{display(undefined);tell('');edit(c)}}><Settings2 size={15}/>Configurar</button>
   <IconAction icon={Play} label={'Simular '+c.name} disabled={busy||!!item} onClick={()=>consult(c,true)}/>
   <button title={!c.api?.ready?'Configure as credenciais para consultar a API.':undefined} disabled={busy||!!item||!c.api?.ready} onClick={()=>consult(c)}><CloudDownload size={15}/>Consultar API</button>
  </footer></article>)}
 </div>
 {integrations&&sample&&<>
  <div className="it-tools"><strong>{sample.demo?'Simulação local':'Prévia · Página '+sample.page} · {sample.source.name}</strong>
   {sample.demo?<span>Dados fictícios. Nenhuma consulta ou gravação.</span>:<span>{sample.rows.length} registros válidos · {sample.skipped.length} inativos ou incompletos</span>}
   <button disabled={busy} onClick={()=>display(undefined)}>Fechar</button>
  </div>
  {!!sample.rows.length&&<div className="it-table"><table><thead><tr><th>ID</th><th>Nome</th><th>Telefone</th><th>Empreendimento</th></tr></thead>
   <tbody>{sample.rows.map((r,i)=><tr key={i}><td>{r.id}</td><td>{r.nome}</td><td>{r.telefone}</td><td>{r.empreendimento||'—'}</td></tr>)}</tbody>
  </table></div>}
  {!sample.demo&&<div className="it-tools">
   {sample.page>1&&<button disabled={busy} onClick={()=>consult(sample.source,false,sample.page-1)}>Anterior</button>}
   {sample.more&&<button disabled={busy} onClick={()=>consult(sample.source,false,sample.page+1)}>Próxima página</button>}
   <span>Contatos com vínculo conflitante serão ignorados. Nenhuma mensagem será enviada.</span>
   {data.services.some(s=>s.toLowerCase()===destinationName(sample.source).toLowerCase())?
    <button className="primary" disabled={busy||!sample.rows.length} onClick={()=>run(async()=>{
     const result=await api(url+'/import',{unit:data.unit.id,connector:sample.source.id,rows:sample.rows,ref:sample.ref})
     display(undefined);return report(result)
    })}>Importar esta página</button>:<strong>Cadastre o serviço {destinationName(sample.source)} para importar.</strong>}
  </div>}
 </>}

 {integrations&&!sample&&!item&&!!sources.length&&<details><summary>Importar contatos do CV CRM ou Sienge</summary>
 <p>JSON com até 500 registros. Cada registro deve ter id, nome, telefone e, opcionalmente, empreendimento. Nenhuma mensagem será enviada.</p>
 <div className="it-tools"><select aria-label="Origem da importação" value={source} onChange={e=>{select(e.target.value);preview([])}}><option value="">Selecione a origem</option>{sources.map(s=><option key={s.id} value={s.id}>{s.name} · {types[s.type]}</option>)}</select>
 <input key={source} disabled={!source||busy} type="file" accept=".json" onChange={async e=>{
  preview([]);const file=e.target.files?.[0];if(!file)return
  try{if(file.size>500000)throw Error();const records=JSON.parse(await file.text());if(!Array.isArray(records)||records.length>500||!records.length)throw Error();preview(records)}
  catch{tell('Use uma lista JSON de 1 a 500 itens com até 500 KB.')}
 }}/>
 <button disabled={busy||!rows.length} onClick={()=>run(async()=>{const r=await api(url+'/import',{unit:data.unit.id,connector:source,rows});preview([]);return r.created+' novos · '+r.updated+' atualizados · Linhas com conflito: '+(r.conflicts.join(', ')||'nenhuma')})}>Importar {rows.length} registros</button></div></details>}
 </>)}
 </section></div>
}
