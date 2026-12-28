import {test,expect} from '@playwright/test'

test('mesa recompõe a conversa após perda do socket sem repetir mensagens',async({page,baseURL},info)=>{
 const actor={id:'u',name:'Ana Simulada',dono:false}
 const contact={id:'c',code:'1',name:'Cliente de teste',phone:'5511999999999',protocolo:'p',protocolCode:'9',atendente_id:'u',setor_id:'s',canal:'Webchat',aberto_em:'2026-12-01T12:00:00Z',last_message_at:'2026-12-01T12:00:00Z',ultimo:'Olá'}
 let current,connections=0,phase='initial',allow=true
 const errors=[]
 page.on('pageerror',err=>errors.push(err.message))
 await page.routeWebSocket(/\/app\/demo/,socket=>{
   current=socket
   socket.onMessage(()=>{
    connections++
    socket.send(JSON.stringify({event:'pusher_internal:subscription_succeeded',channel:'private-test'}))
   })
   socket.send(JSON.stringify({event:'pusher:connection_established',data:JSON.stringify({socket_id:'1.2'})}))
 })
 await page.route('**/*',route=>{
  const url=new URL(route.request().url())
  if(url.origin!==baseURL)return route.abort()
  const send=json=>route.fulfill({json})
  switch(url.pathname){
   case '/itwan.svg':return route.fulfill({path:'backend-laravel/public/itwan.svg',contentType:'image/svg+xml'})
   case '/api/conversas/views':return send({views:[]})
   case '/api/auth/status':return send({authenticated:true,user:actor})
   case '/api/conversas/bilhete':return allow?send({enabled:true,key:'demo',url:baseURL.replace('http','ws'),channel:'private-test',auth:'mock'}):route.fulfill({status:503,json:{}})
   case '/api/conversas/painel':return send({perfil:'agente',eu:'u',contatos:[contact],setores:[{id:'s',nome:'Comercial',membros:['u']}],equipe:[],indicadores:[],envios:[{id:'utility_1',modelo:'lembrete_visita',data:'2032-05-12T18:00:00Z',total:1,status:'agendado'}],disponivel:true,limite:5,utilities:{},rules:{},replies:['Olá, {nome}!']})
   case '/api/contacts/c/messages':return send([{id:'m',sender:'client',body:'Mensagem '+phase,protocolo_id:'p',created_at:contact.aberto_em}])
   default:return url.pathname.startsWith('/api/')?send([]):route.continue()
  }
 })
 await page.goto('/nexo-ui/')
 await expect(page.getByRole('button',{name:'Alterar minha senha'})).toBeVisible()
 await expect.poll(()=>connections).toBeGreaterThan(0)
 await page.screenshot({path:info.outputPath('agente.png')})
 await page.locator('.op-row').first().click()
 await expect(page.getByText('Mensagem initial',{exact:false})).toBeVisible()
 await page.getByRole('button',{name:'Respostas rápidas'}).click()
 await page.getByRole('dialog').getByRole('button',{name:'Olá, Cliente!'}).click()
 await expect(page.getByLabel('Mensagem',{exact:true})).toHaveValue('Olá, Cliente!')
 await page.screenshot({path:info.outputPath('conversa.png')})
 allow=false
 await current.close()
 await page.waitForTimeout(500)
 phase='polling'
 await expect(page.getByText('Mensagem polling')).toBeVisible({timeout:8500})
 allow=true
 await page.evaluate(()=>window.dispatchEvent(new Event('online')))
 await expect.poll(()=>connections,{timeout:9000}).toBeGreaterThan(1)
 phase='retomada'
 for(let i=0;i<2;i++)current.send(JSON.stringify({event:'refresh',channel:'private-test'}))
 await expect(page.getByText('Mensagem retomada')).toHaveCount(1)
 expect(errors).toEqual([])
})

test('supervisão acompanha fila e gerencia a equipe sem alterar a presença',async({page,baseURL},info)=>{
 await page.setViewportSize({width:1440,height:900})
 const agent={id:'a',nome:'Ana Costa',perfil:'agente',online:true,services:['s'],presence:{status:'online'}}
 const service={id:'s',nome:'Comercial',membros:['a']}
 const contact={id:'c',code:1,name:'Contato de teste',phone:'5591900000000',protocolo:'p',protocolCode:12,setor_id:'s',canal:'WhatsApp',aberto_em:'2026-12-01T12:00:00Z',last_message_at:'2026-12-01T12:00:00Z',ultimo:'Olá'}
 const errors=[]
 page.on('pageerror',e=>errors.push(e.message))
 await page.route('**/*',route=>{
  const url=new URL(route.request().url())
  if(url.origin!==baseURL)return route.abort()
  const send=json=>route.fulfill({json})
  switch(url.pathname){
   case '/itwan.svg':return route.fulfill({path:'backend-laravel/public/itwan.svg',contentType:'image/svg+xml'})
   case '/api/conversas/views':return send({views:[]})
   case '/api/auth/status':return send({authenticated:true,user:{id:'sv',name:'Supervisora',dono:false}})
   case '/api/conversas/painel':return send({perfil:'supervisor',eu:'sv',contatos:[contact],setores:[service],equipe:[agent],indicadores:[],envios:[{id:'utility_1',modelo:'lembrete_visita',data:'2032-05-12T18:00:00Z',total:1,status:'agendado'}],disponivel:true,limite:5,utilities:{},rules:{}})
   case '/api/conversas/campanhas':return send({unit:'u',service:'s',services:[{...service,active:true}],people:[],projects:[],shifts:[],numbers:[],campaigns:[{id:'c',name:'Convite'}],batches:[{id:'b',title:'Jantar',service:'s',state:'rascunho',planned:50,total:50,counts:[],draft:{campaign:'c',date:'2032-05-12T18:00:00Z',targets:[]}}]})
   case '/api/conversas/gestao':return send({unit:'u',agents:[agent],loads:{a:1},services:[service],supervisors:[],accounts:[],contacts:[],profiles:[],pauseTypes:[],shifts:[]})
   default:return url.pathname.startsWith('/api/')?send({enabled:false}):route.continue()
  }
 })
 await page.goto('/nexo-ui/')
 await expect(page.getByRole('button',{name:'Alterar minha senha'})).toBeVisible()
 const nav=page.getByRole('navigation',{name:'Supervisão'})
 await expect(nav).toBeVisible()
 await expect(page.locator('.op-row').first()).toBeVisible()
 await page.screenshot({path:info.outputPath('supervisao.png')})
 await nav.getByRole('button',{name:'Agendamentos',exact:true}).click()
 await expect(page.getByRole('button',{name:'Cancelar envio lembrete_visita'})).toBeVisible()
 await page.screenshot({path:info.outputPath('agenda.png')})
 await nav.getByRole('button',{name:'Campanhas',exact:true}).click()
 await nav.getByRole('button',{name:'Disparos agendados'}).click()
 await expect(page.getByRole('button',{name:'Revisar'})).toBeVisible()
 await page.screenshot({path:info.outputPath('disparos-supervisao.png')})
 await nav.getByRole('button',{name:'Agentes',exact:true}).click()
 await nav.getByRole('button',{name:'Lista de agentes'}).click()
 await expect(page.getByRole('button',{name:'Suspender agente · Ana Costa'})).toBeVisible()
 await expect(page.getByRole('button',{name:'Adicionar agente'})).toHaveCount(0)
 await page.screenshot({path:info.outputPath('equipe.png')})
 expect(errors).toEqual([])
})
