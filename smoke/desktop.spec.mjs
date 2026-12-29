import {test,expect} from '@playwright/test'

for(const [width,height] of [[1024,768],[1440,900],[1920,1080]]){
 test('desktop ITWAN '+width,async({page,baseURL},info)=>{
  test.setTimeout(115000)
  page.setDefaultTimeout(9500)
  const revocations=[]
  await page.setViewportSize({width,height})
  const errors=[],updates=[]
  const lists={days:[1,2,3,4,5],start:'08:00',end:'18:00',projects:[],globals:[],replies:[],contactClasses:['Lead','Cliente'],categories:['Comercial'],classes:['Solicitação']}
  const client={id:'client',name:'Carlos Eduardo (Exemplo)',phone:'5591999990002',code:'2',last_message_at:'2026-12-14T14:00:00Z',stage:'qualificacao',service:'Comercial',agent:'Ana Costa',origin:'WhatsApp'}
  const hsm={id:'mod',number:'line',name:'convite_jantar',header:'NONE',status:'APPROVED',category:'MARKETING',language:'pt_BR',simple:true,body:'Olá! Você é nosso convidado para um jantar de apresentação da Torre Verdant. Podemos confirmar sua presença?',buttons:['Confirmar','Mais informações']}
  const line={id:'line',name:'Comercial',official:'Conta de teste',waba:'1000',ready:true,signed:true,synced:'2026-12-16',models:[hsm]}
  const campaigns=[{id:'c1',name:'Jantar de lançamento',description:'Convites e confirmação de presença para a apresentação da Torre Verdant.'},{id:'c2',name:'Visita ao decorado',description:'Agendamento de visitas com a equipe comercial.'}]
  const batches=['rascunho','agendada','pausada','concluída'].map((state,i)=>({
    response_flow_id:i===0?'f':null,fallback_service_id:i===0?'s':null,
    id:'batch'+i,title:['Convite para jantar','Visitas de sábado','Lembrete de visita','Confirmação de presença'][i],
    state,changed:'2026-12-15T15:00:00Z',service:'s',contacts:i===3?324:1,planned:i===3?324:1,total:i===3?324:1,
    counts:i===3?[{status:'Enviada',total:22},{status:'Entregue',total:134},{status:'Lida',total:136},{status:'Falhou',total:32}]:i?[{status:'agendado',total:1}]:[],
    draft:{title:'Convite para jantar',date:'2032-05-15T20:00:00Z',kind:'Convite',number:'line',model:hsm.name,body:hsm.body,buttons:hsm.buttons,header:'NONE',values:[],campaign:!i||i===3?'c1':'c2',targets:[{id:'client',copies:1,statuses:[]}]}
  }))
  let session=false,linked=false
  page.on('pageerror',e=>errors.push(e.message))
  await page.route('**/*',route=>{
   const u=new URL(route.request().url())
   if(u.origin!==baseURL)return route.abort()
   const send=json=>route.fulfill({json})
   switch(u.pathname){
    case '/api/auth/status':return send({authenticated:session,user:session?{id:'owner',name:'Administrador',dono:true}:null})
    case '/itwan.svg':return route.fulfill({path:'backend-laravel/public/itwan.svg',contentType:'image/svg+xml'})
    case '/api/rede':return send({dono:true,empresas:[{id:'c',nome:'Conta de teste',unidades:[{id:'u',status:'ativa'}]}],unidadeAtual:{id:'u'},empresaAtual:{nome:'Conta de teste'}})
    case '/api/admin/agents/revoke-sessions':revocations.push(route.request().postDataJSON());return send({ok:true})
    case '/api/admin/agents':return send({agents:[{id:'a',nome:'Ana Costa',online:false,services:['s'],presence:{status:'offline'}},{id:'b',nome:'Bruno Lima',online:true,services:['s'],presence:{status:'online'}}],loads:{a:1,b:3},supervisors:[],accounts:[],contacts:[],profiles:[],pauseTypes:[],shifts:[],services:[{id:'s',nome:'Comercial'}],timezone:'America/Belem',unit:'u'})
    case '/api/admin/agents/services':return send({unit:'u',groups:[],rows:[{id:'s',nome:'Comercial',ordem:1}],channels:[],members:[],bots:[],distribution:{ligada:true},closing:{ligada:false}})
    case '/api/admin/agents/archive':return send({rows:[],classes:[],paging:{total:0}})
    case '/api/admin/company/estate':return send({unit:'u',projects:[],properties:[],clients:[client]})
    case '/api/admin/company/estate/clients/client':return send({...client,properties:[],interests:[],protocols:[{id:'p',code:'2',aberto_em:client.last_message_at}]})
    case '/api/admin/company/insights':return send({unit:'u',rows:[],timezone:'America/Belem'})
    case '/api/admin/company/campaigns':return send({unit:'u',service:'s',services:[{id:'s',nome:'Comercial',active:true}],numbers:[line],people:[{...client,projects:[],consent:{allowed:1}}],projects:[],shifts:[],campaigns,batches,dispatch:false,responseFlows:[{id:'f',name:'Triagem de convites',services:['s']}],fallbackServices:[{id:'s',nome:'Comercial',active:true}]})
    case '/api/admin/company/meta':return send({numbers:[line],drafts:[hsm,{...hsm,id:'draft',name:'visita_decorado',status:'DRAFT',body:'Que tal conhecer nosso apartamento decorado? Escolha o melhor horário para a sua visita.'},{...hsm,id:'pending',name:'lembrete_visita',status:'PENDING',body:'Sua visita está chegando. Podemos confirmar o horário?'}]})
    case '/api/admin/operations':return send({queues:[{name:'campaigns',count:18},{name:'default',count:0},{name:'webhooks',count:2}],driver:'redis',cache:'redis',session:'redis',redis:true,horizon:true})
    case '/api/admin/dialogflow':return send({services:[],bot:{},variable:'DIALOGFLOW_CREDENTIALS',ready:false})
    case '/api/admin/flows':return send({flows:[],registry:{},services:[],globals:[],agents:[],shifts:[]})
    case '/api/admin/desk-options':
      if(route.request().method()==='POST'){const body=route.request().postDataJSON();updates.push(body);Object.assign(lists,body)}
      return send(lists)
    case '/api/admin/company/business':return send({
     unit:'u',missing:[],sources:[],usage:[],webhook:'https://example.test/events',
     account:linked?{id:'101',name:'Conta de teste',at:'2026-12-20T12:00:00Z',review:'APPROVED',phones:[
      {id:'1001',phone:'+55 91 90000-0001',name:'Comercial',status:'CONNECTED',quality:'GREEN'},
      {id:'1002',phone:'+55 91 90000-0002',name:'Relacionamento',status:'PENDING'}
     ]}:{phones:[]},
     lines:linked?[{id:'w',wa:'101',idPhone:'1001',active:true,connected:true}]:[]
    })
    case '/api/admin/company':return send({unit:{id:'u'},company:{id:'c',nome:'Conta de teste'},channels:[{type:'whatsapp',id:'w',name:'Comercial',active:true,enabled:true,connected:false,service:'s'}],destinations:[{id:'s',nome:'Comercial'}],flows:[]})
    default:return u.pathname.startsWith('/api/')?send({enabled:false}):route.continue()
   }
  })
  const button=name=>page.getByRole('button',{name,exact:true})
  const screen=async name=>{
   await page.evaluate(()=>document.fonts.ready)
   const problems=await page.evaluate(()=>{
    const issues=[]
    if(document.documentElement.scrollWidth>innerWidth+1)issues.push('viewport')
    for(const el of document.querySelectorAll('.main-area,.nx-tabs,.nx-fields,.it-tools,.it-editor,.nx-lineform,.nx-summary,.it-heading,.glass-card,.nx-class form,.nx-channels')){
      if(el.scrollWidth>el.clientWidth+2)issues.push(el.className+' '+el.scrollWidth+'/'+el.clientWidth)
    }
    for(const search of document.querySelectorAll('.mk-search')){
     const parent=search.getBoundingClientRect(),input=search.querySelector('input').getBoundingClientRect()
     if(input.bottom>parent.bottom+1||input.right>parent.right+1)issues.push('Busca fora do campo')
    }
    for(const el of document.querySelectorAll('button,input:not([type=hidden]),select,textarea')){
     if(el.closest('details:not([open])')||!el.getClientRects().length||el.closest('.it-table'))continue
     const b=el.getBoundingClientRect()
     if(b.right>innerWidth+2||b.left< -2)issues.push(el.outerHTML.slice(0,65))
     for(let p=el.parentElement;p;p=p.parentElement){
      const box=p.getBoundingClientRect(),style=getComputedStyle(p)
      if(['auto','scroll'].includes(style.overflowY))break
      if(style.overflowY==='hidden'&&b.bottom>box.bottom+2){issues.push('vertical '+p.className+' '+el.outerHTML.slice(0,100)+' '+b.bottom+'/'+box.bottom);break}
     }
    }
    return issues
   })
   expect.soft(problems,name).toEqual([])
   await page.screenshot({path:info.outputPath(name+'.png'),animations:'disabled'})
  }
  await page.goto('/nexo-ui/')
  await expect(page.getByText(/Microsoft/i)).toHaveCount(0)
  await expect(button('Entrar')).toBeInViewport()
  const password=page.locator('#login-password')
  await password.pressSequentially('abc123')
  await expect(page.locator('.glass-password button')).toHaveCount(1)
  await page.locator('.glass-password').screenshot({path:info.outputPath('senha.png')})
  await button('Mostrar senha').click()
  await expect(password).toHaveAttribute('type','text')
  await button('Ocultar senha').click()
  await expect(password).toHaveAttribute('type','password')
  await password.clear()
  await password.blur()
  await screen('login')
  session=true;await page.reload()
  await expect(page.locator('aside[aria-label="Menu principal"] img')).toHaveJSProperty('complete',true)
  await expect.poll(()=>page.locator('aside[aria-label="Menu principal"] img').evaluate(el=>el.naturalWidth)).toBeGreaterThan(0)
  await expect(button('Todos')).toHaveAttribute('aria-pressed','true')
  await expect(page.locator('#archive-filters')).toBeHidden()
  await expect(page.getByText('Nenhum atendimento',{exact:true})).toBeVisible()
  await screen('menu')
  await button('Encerrados').click()
  await expect(button('Encerrados')).toHaveAttribute('aria-pressed','true')
  await button('Filtros').click()
  await page.getByLabel('Código do contato',{exact:true}).fill('13')
  await screen('filtros')
  await button('Limpar filtros').click()
  await expect(page.getByLabel('Código do contato',{exact:true})).toHaveValue('')
  await page.keyboard.press('Control+k')
  const search=page.getByRole('textbox',{name:'Buscar no menu'})
  await expect(search).toBeFocused()
  await search.fill('servicos')
  await expect(button('Serviços')).toBeVisible()
  await search.fill('zzz-inexistente')
  await expect(page.getByText('Nenhuma opção encontrada.')).toBeVisible()
  await search.press('Escape')
  await button('Equipe e serviços').focus()
  await page.keyboard.press('Enter')
  await expect(button('Equipe e serviços')).toHaveAttribute('aria-expanded','true')
  await button('Serviços').click()
  await button('Editar Comercial').click()
  const tabs=page.locator('.nx-services [role=tab]')
  await expect(tabs).toHaveCount(9)
  await tabs.first().focus()
  await page.keyboard.press('Home')
  for(let i=0;i<9;i++){
   if(i)await page.keyboard.press('ArrowRight')
   await expect(tabs.nth(i)).toBeFocused()
   await expect(tabs.nth(i)).toBeInViewport({ratio:1})
   expect(await tabs.nth(i).evaluate(el=>getComputedStyle(el).outlineStyle)).not.toBe('none')
  }
  await page.keyboard.press('Home')
  await expect(tabs.first()).toBeFocused()
  await page.keyboard.press('Tab')
  await expect(page.locator('#service-panel :focus')).toHaveCount(1)
  await screen('servicos')
  await button('Administração').click()
  await button('Central de classificação').click()
  const panel=page.getByRole('tabpanel')
  await expect(panel.getByText('Solicitação')).toBeVisible()
  await page.getByRole('tab',{name:/Classificação de contatos/}).click()
  await button('Nova classificação').click()
  await page.getByRole('dialog').getByLabel('Nome',{exact:true}).fill('Parceiro')
  await page.getByRole('dialog').getByRole('button',{name:'Salvar'}).click()
  await expect(panel.getByText('Alterações salvas.')).toBeVisible()
  await page.getByRole('tab',{name:/Classificação de contatos/}).focus()
  await page.keyboard.press('ArrowRight')
  await expect(panel.getByText('Comercial',{exact:true})).toBeVisible()
  await page.keyboard.press('ArrowLeft')
  await expect(panel.getByText('Parceiro',{exact:true})).toBeVisible()
  expect(updates).toEqual([{contactClasses:['Lead','Cliente','Parceiro']}])
  await screen('classificacao')
  await button('Equipe e serviços').click()
  for(const [tab,action] of [['Agentes','Adicionar agente'],['Perfis de agentes','Novo perfil'],['Grupos de horário','Novo grupo'],['Contatos','Novo contato']]){
   await button(tab).click()
   if(tab==='Agentes' && width===1440){
    const revoke=button('Desconectar Ana Costa de todos os dispositivos')
    page.once('dialog',dialog=>dialog.dismiss())
    await revoke.click()
    expect(revocations).toHaveLength(0)
    page.once('dialog',dialog=>dialog.accept())
    await revoke.click()
    await expect.poll(()=>revocations.length).toBe(1)
    expect(revocations[0]).toMatchObject({id:'a',confirm:true})
   }
   await button(action).click()
   if(tab==='Perfis de agentes'||tab==='Agentes')await expect(page.locator('.mk-agent-edit input[type=checkbox]:checked, .it-switches input:checked')).toHaveCount(0)
   await screen(tab)
  }
  await button('Administração').click()
  await button('Canais de atendimento').click()
  await expect(page.getByText('Não confirmada',{exact:true})).toBeVisible()
  await screen('canais')
  await page.locator('.nx-help summary').filter({hasText:'Reconectar'}).click()
  await page.locator('.nx-lineform summary').filter({hasText:'Credenciais da API'}).click()
  await page.locator('.nx-help summary').filter({hasText:'Reconectar'}).focus()
  await page.keyboard.press('Tab')
  await expect(button('Consultar Meta Business')).toBeFocused()
  await expect(button('Consultar Meta Business')).toBeInViewport({ratio:1})
  await screen('credenciais')
  await button('Adicionar número').click()
  for(const name of ['Ativo','Pesquisa do serviço','Assinar mensagens']){
   await expect(page.getByRole('switch',{name,exact:true})).toHaveAttribute('aria-checked','false')
  }
  const rail=page.getByRole('navigation',{name:'Áreas'})
  for(const [group,links] of [
   ['', ['Monitoramento','Indicadores e satisfação']],
   ['Marketing',['Campanhas','Disparos agendados','Templates HSM']],
   ['Imobiliário',['Ficha do cliente','Empreendimentos','Unidades imobiliárias']],
   ['Automação',['Fluxos','Mensagens pré-definidas','Dialogflow ES']],
   ['Administração',['Empresas','Integrações','Meta Business','Filas e infraestrutura']]
  ]){
   if(group){
    await rail.getByRole('button',{name:group,exact:true}).click()
    await expect(rail.getByRole('button',{name:links.at(-1),exact:true})).toBeInViewport({ratio:1})
   }
   for(const name of links){
    const item=rail.getByRole('button',{name,exact:true})
    await item.click()
    await expect(item).toHaveAttribute('aria-current','page')
    await expect(page.locator('.main-area').locator('h1,h2,.fx-screen>header').first()).toBeVisible()
    await expect(page.locator('.main-area [role=alert]')).toHaveCount(0)
    if(name==='Campanhas'){
     await page.getByLabel('Buscar campanha').fill('Visita')
     await expect(page.locator('.mk-card')).toHaveCount(1)
     await page.getByLabel('Buscar campanha').clear()
     await expect(button('Agendar disparo HSM').first()).toBeVisible()
     await button('Nova campanha').click()
     await expect(page.getByRole('combobox',{name:'Fluxo de resposta'})).toHaveCount(0)
     await screen('nova-campanha')
     await button('Cancelar').click()
    }
    if(name==='Disparos agendados'){
     const jobs=page.locator('.mk-job')
     await expect(jobs).toHaveCount(4)
     await expect(jobs.filter({hasText:'Convite para jantar'}).locator('.mk-route')).toContainText('Triagem de convites')
     const done=jobs.filter({hasText:'Confirmação de presença'})
     const stats=done.getByRole('button',{name:'Estatísticas'})
     await stats.click()
     const panel=done.locator('.hsm-stats')
     await expect(panel.locator('strong')).toHaveText(['324','292','270','136','46,58%','32','22'])
     for(const number of ['90,12%','92,47%','50,37%','9,88%','7,53%'])await expect(panel).toContainText(number)
     await expect(panel.locator('.hsm-stats-grid>div')).toHaveCount(6)
     await panel.scrollIntoViewIfNeeded()
     await done.screenshot({path:info.outputPath('estatisticas.png')})
     await stats.click()
     const scheduled=jobs.filter({hasText:'Visitas de sábado'})
     await scheduled.getByRole('button',{name:'Estatísticas'}).click()
     await expect(panel).toHaveCount(0)
     await expect(scheduled.locator('.hsm-stats strong')).toHaveText(['1','0','0','0','—','0','0'])
     await expect(scheduled.locator('.hsm-stats')).not.toContainText(/NaN|Infinity/)
     await page.getByRole('button',{name:/^Pausados/}).click()
     await expect(jobs).toHaveCount(1)
     await button('Limpar filtros').click()
     await jobs.first().locator('summary').click()
     await expect(jobs.first().getByText('Fila de contingência',{exact:true})).toBeVisible()
     await expect(jobs.first().getByText('Data inicial',{exact:true})).toBeVisible()
     await jobs.first().locator('summary').click()
     await button('Revisar').click()
     await expect(button('Aprovar e agendar')).toBeDisabled()
     await expect(page.locator('.mk-route')).toContainText('Triagem de convites')
     await screen('revisao')
     await button('Editar rascunho').click()
     await expect(page.locator('#mk-setup')).toBeVisible()
     const flow=page.getByRole('combobox',{name:'Fluxo de resposta'})
     await expect(flow).toHaveValue('f')
     await flow.selectOption('')
     await page.getByRole('combobox',{name:'Fila de contingência'}).selectOption('')
     await flow.selectOption('f')
     const fallback=page.getByRole('combobox',{name:'Fila de contingência'})
     await expect(fallback).toHaveAttribute('required','')
     await fallback.selectOption('s')
     await expect(page.locator('.mk-route strong')).toHaveText('Comercial')
     await screen('agendamento')
     await button('Destinatários').click()
     await expect(page.locator('#mk-audience')).toBeFocused()
     await expect(page.locator('#mk-audience')).toBeInViewport()
     await screen('publico')
     await button('Voltar').click()
     await expect(jobs).toHaveCount(4)
    }
    if(name==='Templates HSM'){
     await expect(button('Editar visita_decorado')).toBeVisible()
     await button('Catálogo da Meta').click()
     await expect(page.locator('.mk-card')).toHaveCount(1)
     await button('Meus modelos').click()
    }
    if(name==='Integrações'){
     await button('Configurar CV CRM').click()
     await screen('configurar-integracao')
     await button('Cancelar').click()
    }
    if(name==='Monitoramento'){
     const control=button('Suspender agente · Ana Costa')
     await expect(control).toBeVisible()
     await control.click()
     await expect(page.getByRole('dialog').getByLabel('Motivo')).toBeVisible()
     await page.keyboard.press('Escape')
    }
    if(name==='Ficha do cliente'){
     await button('Abrir ficha de Carlos Eduardo (Exemplo)').click()
     await expect(page.getByText('Protocolo #2')).toBeVisible()
    }
    if(name==='Mensagens pré-definidas'){
     await button('Nova mensagem').click()
     const modal=page.getByRole('dialog')
     await modal.getByRole('combobox',{name:'Serviço',exact:true}).selectOption({label:'Comercial'})
     await modal.getByRole('combobox',{name:'Canal',exact:true}).selectOption({label:'WhatsApp'})
     await modal.getByLabel('Mensagem',{exact:true}).fill('Olá, {nome}! Como posso ajudar?')
     await modal.getByRole('button',{name:'Salvar'}).click()
     await expect(page.locator('.lib-rows')).toContainText('Como posso ajudar')
     expect(updates.at(-1)).toEqual({replies:['[Comercial|WhatsApp] Olá, {nome}! Como posso ajudar?']})
    }
    if(name==='Meta Business'){
     await expect(page.getByText('Conexão gerenciada pela ITWAN')).toBeVisible()
     await expect(button('Conectar com Facebook')).toHaveCount(0)
     await button('Consumo e custos').click()
     await expect(page.getByText('Consumo indisponível')).toBeVisible()
     await button('Leads e anúncios').click()
     await button('Conta e números').click()
    }
    await screen(name)
    if(name==='Meta Business'){
     linked=true
     await button('Atualizar painel').click()
     await expect(page.getByText('1 de 2 importados')).toBeVisible()
     await expect(page.getByText('1 com conexão ativa')).toBeVisible()
     await screen('meta-conectada')
     await button('Importar inativo').click()
     await expect(button('Confirmar')).toBeVisible()
     await button('Cancelar').click()
     await button('Consumo e custos').click()
     await expect(page.getByText('Nenhum disparo nesta conta')).toBeVisible()
     await button('Leads e anúncios').click()
     await screen('meta-leads')
    }
   }
  }
  await page.keyboard.press('Control+k')
  await search.fill('historico')
  await search.press('Enter')
  await expect(rail.getByRole('button',{name:'Atendimentos',exact:true})).toBeFocused()
  await expect(button('Encerrados')).toBeVisible()
  expect(errors).toEqual([])
 })
}
