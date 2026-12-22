import {test,expect} from '@playwright/test'

test('mesa recompõe a conversa após perda do socket sem repetir mensagens',async({page,baseURL})=>{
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
   case '/api/auth/status':return send({authenticated:true,user:actor})
   case '/api/conversas/bilhete':return allow?send({enabled:true,key:'demo',url:baseURL.replace('http','ws'),channel:'private-test',auth:'mock'}):route.fulfill({status:503,json:{}})
   case '/api/conversas/painel':return send({perfil:'agente',eu:'u',contatos:[contact],setores:[{id:'s',nome:'Comercial',membros:['u']}],equipe:[],indicadores:[],envios:[],disponivel:true,limite:5,utilities:{},rules:{},replies:[]})
   case '/api/contacts/c/messages':return send([{id:'m',sender:'client',body:'Mensagem '+phase,protocolo_id:'p',created_at:contact.aberto_em}])
   default:return url.pathname.startsWith('/api/')?send([]):route.continue()
  }
 })
 await page.goto('/nexo-ui/')
 await expect.poll(()=>connections).toBeGreaterThan(0)
 await page.locator('.op-row').first().click()
 await expect(page.getByText('Mensagem initial',{exact:false})).toBeVisible()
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
