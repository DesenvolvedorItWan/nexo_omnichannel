import {test,expect} from '@playwright/test'

for(const [width,height] of [[1024,768],[1440,900],[1920,1080]]){
 test('desktop ITWAN '+width,async({page,baseURL},info)=>{
  test.setTimeout(85000)
  await page.setViewportSize({width,height})
  const errors=[],updates=[]
  const lists={days:[1,2,3,4,5],start:'08:00',end:'18:00',projects:[],globals:[],replies:[],contactClasses:['Lead','Cliente'],categories:['Comercial'],classes:['Solicitação']}
  let session=false
  page.on('pageerror',e=>errors.push(e.message))
  await page.route('**/*',route=>{
   const u=new URL(route.request().url())
   if(u.origin!==baseURL)return route.abort()
   const send=json=>route.fulfill({json})
   switch(u.pathname){
    case '/api/auth/status':return send({authenticated:session,microsoft:false,user:session?{id:'owner',name:'Administrador',dono:true}:null})
    case '/itwan.svg':return route.fulfill({path:'backend-laravel/public/itwan.svg',contentType:'image/svg+xml'})
    case '/api/rede':return send({dono:true,empresas:[{id:'c',nome:'Conta de teste',unidades:[{id:'u',status:'ativa'}]}],unidadeAtual:{id:'u'},empresaAtual:{nome:'Conta de teste'}})
    case '/api/admin/agents':return send({agents:[],supervisors:[],accounts:[],contacts:[],profiles:[],pauseTypes:[],shifts:[],services:[{id:'s',nome:'Comercial'}],timezone:'America/Belem',unit:'u'})
    case '/api/admin/agents/services':return send({unit:'u',groups:[],rows:[{id:'s',nome:'Comercial',ordem:1}],channels:[],members:[],bots:[],distribution:{ligada:true},closing:{ligada:false}})
    case '/api/admin/agents/archive':return send({rows:[],classes:[],paging:{total:0}})
    case '/api/admin/company/estate':return send({unit:'u',projects:[],properties:[],clients:[]})
    case '/api/admin/company/insights':return send({unit:'u',rows:[],timezone:'America/Belem'})
    case '/api/admin/company/campaigns':return send({unit:'u',service:'s',services:[],numbers:[],people:[],projects:[],shifts:[],campaigns:[],batches:[]})
    case '/api/admin/company/meta':return send({numbers:[],drafts:[]})
    case '/api/admin/operations':return send({queues:[],driver:'redis'})
    case '/api/admin/leal/flow':return send({services:[],bot:{},variable:'DIALOGFLOW_CREDENTIALS',ready:false})
    case '/api/admin/flows':return send({flows:[],registry:{},services:[],globals:[],agents:[],shifts:[]})
    case '/api/admin/leal':
      if(route.request().method()==='POST'){const body=route.request().postDataJSON();updates.push(body);Object.assign(lists,body)}
      return send(lists)
    case '/api/admin/company/business':return send({unit:'u',account:{phones:[]},lines:[],missing:[],sources:[],usage:[]})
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
  await expect(button('Entrar com a Microsoft')).toBeDisabled()
  await expect(button('Entrar com a Microsoft')).toBeInViewport()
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
  const field=page.locator('#class-items')
  await expect(field).toHaveValue('Solicitação')
  await page.getByRole('tab',{name:'Classificação de contatos'}).click()
  await field.fill('Lead\nCliente\nParceiro')
  await page.getByRole('tab',{name:/Classificação de contatos/}).focus()
  await page.keyboard.press('ArrowRight')
  await expect(field).toHaveValue('Comercial')
  await page.keyboard.press('ArrowLeft')
  await expect(field).toHaveValue(/Parceiro/)
  await button('Salvar lista').click()
  await expect(page.getByText('Lista salva.')).toBeVisible()
  expect(updates).toEqual([{contactClasses:['Lead','Cliente','Parceiro']}])
  await screen('classificacao')
  await button('Equipe e serviços').click()
  for(const [tab,action] of [['Agentes','Adicionar agente'],['Perfis de agentes','Novo perfil'],['Grupos de horário','Novo grupo'],['Contatos','Novo contato']]){
   await button(tab).click()
   await button(action).click()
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
  await expect(button('Autorizar no Meta Business')).toBeFocused()
  await expect(button('Autorizar no Meta Business')).toBeInViewport({ratio:1})
  await screen('credenciais')
  const rail=page.getByRole('navigation',{name:'Áreas'})
  for(const [group,links] of [
   ['', ['Monitoramento','Indicadores e satisfação']],
   ['Marketing',['Campanhas','Disparos agendados','Templates HSM']],
   ['Imobiliário',['Ficha do cliente','Empreendimentos','Unidades imobiliárias']],
   ['Automação',['Fluxos','Mensagens pré-definidas','Triagem anterior','Dialogflow ES']],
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
    await screen(name)
    if(name==='Triagem anterior'){
     for(const caption of ['Mensagens','Empreendimentos e variáveis','Testar triagem']){
      await button(caption).click()
      await expect(page.locator('.lm-settings form')).toBeVisible()
      await screen(caption)
     }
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
