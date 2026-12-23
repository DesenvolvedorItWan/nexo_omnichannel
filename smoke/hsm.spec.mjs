import {test,expect} from '@playwright/test'
const png=Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=','base64')
const model={id:'m',name:'convite',header:'IMAGE',status:'APPROVED',category:'MARKETING',language:'pt_BR',simple:true,body:'Olá, {{1}}!',buttons:['Confirmar'],footer:'Leal Moreira'}
const rejected={...model,id:'r',name:'recusado',status:'REJECTED',rejected_reason:'Categoria incorreta'}
const file={name:'amostra.png',mimeType:'image/png',buffer:png}
async function setup(page,baseURL){
 const line={id:'line',name:'Comercial',official:'Leal Moreira',phone:{name:'Leal Moreira'},ready:true,synced:'2026-10-01',models:[model,rejected],rejected:['recusado']}
 const data={unit:'u',service:'s',services:[{id:'s',nome:'Comercial',active:true}],numbers:[line],dispatch:true,people:[],projects:[],shifts:[],campaigns:[{id:'c',name:'Evento'}],batches:[]}
 const uploads=[],errors=[]
 page.on('pageerror',e=>errors.push(e.message))
 await page.route('**/*',route=>{
  const req=route.request(),url=new URL(req.url())
  if(url.origin!==baseURL){errors.push(url.origin);return route.abort()}
  const send=json=>route.fulfill({json})
  if(url.pathname==='/itwan.svg')return route.fulfill({path:'backend-laravel/public/itwan.svg'})
  if(!url.pathname.startsWith('/api/'))return route.continue()
  if(url.pathname.endsWith('/meta/media')){
   const name=req.postDataBuffer().toString('latin1').match(/filename="([^"]+)"/)[1]
   uploads.push(name)
   if(name==='erro.png')return route.fulfill({status:422,json:{message:'Assinatura inválida.'}})
   return send({filename:name,token:'tm_'+uploads.length})
  }
  if(req.method()==='POST'){errors.push(url.pathname);return route.abort()}
  switch(url.pathname){
   case '/api/auth/status':return send({authenticated:true,user:{id:'a',name:'Administrador',dono:true}})
   case '/api/rede':return send({dono:true,unidadeAtual:{id:'u'},empresaAtual:{nome:'Teste'},empresas:[{nome:'Teste',unidades:[{id:'u'}]}]})
   case '/api/admin/company':return send({unit:{id:'u'},company:{nome:'Leal Moreira'},channels:[],flows:[],destinations:[]})
   case '/api/admin/company/business':return send({unit:'u',account:{},lines:[],missing:[],sources:[],usage:[]})
   case '/api/admin/company/meta':return send({numbers:[line],drafts:[rejected]})
   case '/api/admin/company/campaigns':return send(data)
   default:return send({enabled:false})
  }
 })
 await page.goto('/nexo-ui/')
 return {data,line,uploads,errors,button:name=>page.getByRole('button',{name,exact:true}),view:page.locator('.wa-sim'),upload:page.locator('.hsm-upload input')}
}
test('HSM · quatro cabeçalhos, exemplos, erros e prévia local',async({page,baseURL},info)=>{
 const {button,view,errors,uploads,upload}=await setup(page,baseURL)
 await button('Marketing').click()
 await button('Templates HSM').click()
 await expect(page.getByText('Categoria incorreta')).toBeVisible()
 await button('Novo modelo').click()
 await button('Usar exemplo de convite para jantar').click()
 await expect(view).toContainText('Olá, Ana!')
 await expect(view.locator('.wa-answer')).toHaveCount(3)
 await expect(view.locator('.wa-cover,.wa-doc,img')).toHaveCount(0)
 await page.getByLabel('Rodapé opcional').fill('Até lá!')
 await expect(view).toContainText('Até lá!')
 const header=page.getByLabel('Cabeçalho')
 await header.selectOption('IMAGE')
 await upload.setInputFiles({...file,name:'mal.svg'})
 await expect(page.getByRole('alert')).toContainText('arquivo válido')
 expect(uploads).toHaveLength(0)
 await upload.setInputFiles({...file,name:'erro.png'})
 await expect(page.getByRole('alert')).toContainText('Assinatura inválida')
 await expect(button('Salvar rascunho')).toBeDisabled()
 await upload.setInputFiles(file)
 await expect.poll(()=>view.locator('img').evaluateAll(a=>a[0]?.naturalWidth)).toBe(1)
 await header.selectOption('VIDEO')
 await expect(view.locator('img')).toHaveCount(0)
 await expect(button('Salvar rascunho')).toBeDisabled()
 await upload.setInputFiles({name:'filme.mp4',mimeType:'video/mp4',buffer:Buffer.from('mock')})
 await expect(view.locator('.wa-cover')).toContainText('filme.mp4')
 await header.selectOption('DOCUMENT')
 await upload.setInputFiles({name:'convite.pdf',mimeType:'application/pdf',buffer:Buffer.from('%PDF-1.4')})
 await expect(view.locator('.wa-doc')).toContainText('convite.pdf')
 await page.screenshot({path:info.outputPath('editor.png')})
 await page.setViewportSize({width:390,height:844})
 await view.scrollIntoViewIfNeeded()
 await expect(view.locator('.wa-doc')).toBeInViewport({ratio:1})
 expect(await view.evaluate(el=>el.scrollWidth<=el.clientWidth&&el.clientWidth>200&&el.getBoundingClientRect().right<=innerWidth)).toBe(true)
 await page.screenshot({path:info.outputPath('celular.png')})
 expect(errors).toEqual([])
})
test('Campanha · só aprovados, mídia e invalidação ao voltar à janela',async({page,baseURL},info)=>{
 const {button,view,line,errors,upload}=await setup(page,baseURL)
 await button('Marketing').click()
 await button('Disparos agendados').click()
 await button('Agendar disparo HSM').click()
 await page.getByLabel('WhatsApp oficial',{exact:false}).selectOption('line')
 const models=page.getByLabel('Modelo de marketing')
 await expect(models.locator('option')).toHaveCount(2)
 await expect(models.locator('option[value=""]')).toBeDisabled()
 await expect(models).not.toContainText('Texto de rascunho')
 await expect(page.locator('.cm-editor textarea[readonly]').first()).toBeVisible()
 await expect(button('Salvar e revisar rascunho')).toBeDisabled()
 await models.selectOption('convite')
 await page.getByPlaceholder('Texto para todos').fill('Clara')
 await expect(view).toContainText('Olá, Clara!')
 await expect(view).toContainText('Leal Moreira')
 await upload.setInputFiles(file)
 await expect(view.locator('img')).toBeVisible()
 await view.scrollIntoViewIfNeeded()
 await page.screenshot({path:info.outputPath('campanha.png')})
 let release
 const delayed=new Promise(resolve=>{release=resolve})
 await page.route('**/api/admin/company/meta/media',async route=>{
  await delayed
  await route.fulfill({json:{filename:'tardia.png',token:'tm_tardia'}}).catch(()=>{})
 })
 await upload.setInputFiles({...file,name:'tardia.png'})
 await expect(page.getByText('Validando arquivo…')).toBeVisible()
 line.models=[{...model,header:'DOCUMENT'}]
 await page.evaluate(()=>window.dispatchEvent(new Event('focus')))
 await expect(models).toHaveValue('')
 await expect(upload).toHaveCount(0)
 release()
 await expect(models).toBeEnabled()
 await expect(page.getByPlaceholder('Texto para todos')).toHaveCount(0)
 await models.selectOption('convite')
 await expect(upload).toHaveAttribute('required','')
 await expect(view.locator('img')).toHaveCount(0)
 line.models=[{...model,status:'REJECTED'}]
 line.rejected=['convite']
 await page.evaluate(()=>window.dispatchEvent(new Event('focus')))
 await expect(models).toBeDisabled()
 await expect(page.getByRole('alert').filter({hasText:/Modelo rejeitado pela Meta.*Selecione outro HSM aprovado/})).toBeVisible()
 await expect(button('Aprovar e agendar')).toHaveCount(0)
 expect(errors).toEqual([])
})

test('Revisão bloqueia aprovação após rejeição mesmo com público e data elegíveis',async({page,baseURL})=>{
 const {button,data,line,errors}=await setup(page,baseURL)
 data.people=[{id:'p',code:'1',name:'Ana',phone:'000',projects:[],consent:{allowed:1}}]
 line.models=[{...model,header:'NONE'}]
 data.batches=[{id:'b',service:'s',state:'rascunho',planned:1,contacts:1,total:1,counts:[],title:'Convite',changed:new Date().toISOString(),draft:{campaign:'c',title:'Convite',number:'line',model:model.name,body:model.body,buttons:model.buttons,footer:model.footer,header:'NONE',values:['Ana'],date:new Date(Date.now()+86400000).toISOString(),targets:[{id:'p',copies:1,statuses:[]}]}}]
 await button('Marketing').click()
 await button('Disparos agendados').click()
 await button('Revisar').click()
 await expect(button('Aprovar e agendar')).toBeEnabled()
 await button('Aprovar e agendar').click()
 await expect(button('Confirmar envio')).toBeEnabled()
 line.models=[]
 line.rejected=['convite']
 await page.evaluate(()=>window.dispatchEvent(new Event('focus')))
 await expect(button('Confirmar envio')).toBeDisabled()
 await expect(button('Aprovar e agendar')).toBeDisabled()
 await expect(page.getByRole('alert').filter({hasText:/Modelo rejeitado pela Meta.*Revise o disparo antes de agendar/})).toBeVisible()
 expect(errors).toEqual([])
})

test('Destinatários · baixar CSV, conferir, consentir e mapear na prévia',async({page,baseURL},info)=>{
 const {button,data,view,errors}=await setup(page,baseURL)
 await page.setViewportSize({width:1440,height:1100})
 data.limit=5000
 const person={id:'p',code:'1',name:'Clara',phone:'5591988888888',projects:[],consent:{allowed:1}}
 const posted=[]
 await page.route('**/api/admin/company/campaigns',route=>{
  const req=route.request()
  if(req.method()!=='POST')return route.fallback()
  if(req.headers()['content-type'].includes('multipart/form-data')){
   posted.push('preview')
   return route.fulfill({json:{token:'x',sample:[{line:2,name:'Clara',phone:person.phone,state:'Sem consentimento',fields:{mesa:'Mesa 4'}}],errors:[],stats:{total:1,valid:1,new:1,existing:0,without:1,invalid:0,duplicates:0,blocked:0}}})
  }
  const v=req.postDataJSON()
  posted.push(v.action)
  expect(v.declare).toBe(true)
  expect(v.reference).toBe('evento-1')
  return route.fulfill({json:{people:[person],columns:{p:{mesa:'Mesa 4'}},import:'imp',names:{},copies:{p:1},stats:{imported:1,blocked:0}}})
 })
 await button('Marketing').click()
 await button('Disparos agendados').click()
 await button('Agendar disparo HSM').click()
 await page.locator('.cm-editor label').filter({hasText:/^Campanha/}).locator('select').selectOption('c')
 await page.getByLabel('WhatsApp oficial').selectOption('line')
 await page.getByLabel('Modelo de marketing').selectOption('convite')
 await button('Planilha').click()
 const download=page.waitForEvent('download')
 await button('Baixar modelo CSV do HSM').click()
 const stream=await (await download).createReadStream()
 let header=''
 for await(const part of stream)header+=part.toString()
 expect(header).toContain('telefone;codigo;nome;variavel_1;outras_informacoes')
 await page.getByLabel('Planilha CSV ou XLSX').setInputFiles({name:'contatos.csv',mimeType:'text/csv',buffer:Buffer.from('telefone;nome;mesa\n5591988888888;Clara;Mesa 4')})
 await button('Conferir destinatários').click()
 const declaration=page.getByLabel(/Declaro possuir/)
 await expect(declaration).not.toBeChecked()
 await declaration.check()
 await expect(button('Confirmar importação')).toBeDisabled()
 await page.getByLabel('Base e origem da autorização').fill('Formulário do evento')
 await page.getByLabel('Referência da evidência').fill('evento-1')
 await page.locator('.nx-audience').evaluate(el=>el.scrollIntoView({block:'center'}))
 await page.locator('.nx-audience').screenshot({path:info.outputPath('destinatarios.png')})
 page.once('dialog',d=>d.accept())
 await button('Confirmar importação').click()
 await page.getByLabel('Origem da variável 1').selectOption('col:mesa')
 await expect(view).toContainText('Olá, Mesa 4!')
 expect(posted).toEqual(['preview','acceptAudience'])
 expect(errors).toEqual([])
})
