import {readFile} from 'node:fs/promises'
import {test,expect} from '@playwright/test'

test('login, acesso ao monitoramento e encerramento de sessão',async({page,baseURL})=>{
 const errors=[]
 page.on('pageerror',error=>errors.push(error.name))
 let authenticated=false, requests=0, suspended=false
 const user={id:'synthetic',name:'Admin Simulado',dono:true}
 await page.route('**/*',async route=>{
   const url=new URL(route.request().url())
   if(url.origin!==baseURL)return route.abort()
   if(!url.pathname.startsWith('/api/'))return route.continue()
   const send=(json,status=200)=>route.fulfill({json,status})
   switch(url.pathname){
    case '/api/auth/status':return send({authenticated,user:authenticated?user:null})
    case '/api/auth/password':
      authenticated=false
      return send({ok:true})
    case '/api/auth/login':
      expect(route.request().method()).toBe('POST')
      if(!requests++)return send({error:'Acesso recusado'},401)
      authenticated=true
      return send({user})
    case '/api/rede':return send({dono:true,unidadeAtual:{id:'u'},empresaAtual:{nome:'Empresa de teste'}})
    case '/api/admin/agents':return send({unit:'u',contacts:[],agents:[{id:'a',nome:'Ana',services:[],online:!suspended,presence:{status:suspended?'suspended':'online'}}],supervisors:[],services:[],shifts:[],profiles:[],pauseTypes:['Intervalo']})
    case '/api/conversas/presenca':{
      const body=route.request().postDataJSON()
      expect(body).toMatchObject({unit:'u',target:'a',action:'suspend',minutes:15,reason:'Simulação'})
      suspended=true
      return send({ok:true})
    }
    case '/api/admin/agents/archive':return send({classes:[],rows:['18','19'].filter(code=>!url.searchParams.get('protocolCode')||code===url.searchParams.get('protocolCode')).map((code,i)=>({
     contact:'cnt_abcdef',ref:'AT-abcdef'+i,Código:'7',code:'7',protocolCode:code,Contato:'Teste',Canal:'WhatsApp',Status:'Fechado',Entrada:'2025-01-01T12:00:00Z'
    }))})
    case '/api/admin/agents/services':return send({unit:'u',groups:[],channels:[],members:[],bots:[],rows:[{id:'s',nome:'Comercial',ordem:7}],queueStats:{s:{waiting:3,pending:1,late:2,alerts:1}},distribution:{ligada:true},closing:{ligada:false}})
    case '/api/admin/operations':return send({driver:'redis',redis:true,queues:[{name:'campaigns',count:1400}]})
    case '/api/auth/logout':authenticated=false;return send({ok:true})
    default:return send({enabled:false},404)
   }
 })
 await page.goto('/nexo-ui/')
 await expect(page.getByRole('heading',{name:'Login'})).toBeVisible()
 await page.locator('#login-email').fill('synthetic@example.invalid')
 await page.locator('#login-password').fill('synthetic-only')
 const enter=page.locator('button[type=submit]')
 await enter.click()
 await expect(page.getByText('Acesso recusado')).toBeVisible()
 await enter.click()
 const brand=page.locator('.nx-menu-brand')
 await expect(brand).toBeVisible()
 await expect(brand.locator('.nx-spinner')).toHaveCount(4)
 await expect(brand.locator('.nx-spinner').first()).toHaveCSS('animation-name','nx-flight, nx-precess')
 await expect(brand.locator('.nx-channel')).toHaveCount(8)
 if(process.env.NEXO_LOGIN_SHOT)await brand.locator('..').screenshot({path:process.env.NEXO_LOGIN_SHOT+'-menu.png'})
 await page.getByRole('button',{name:'Monitoramento',exact:true}).click()
 await expect(page).toHaveTitle('NEXO | Monitoramento')
 await page.getByRole('button',{name:'Suspender agente'}).click()
 await page.getByLabel('Motivo',{exact:true}).fill('Simulação')
 await page.getByRole('button',{name:'Suspender',exact:true}).click()
 await expect(page.getByRole('button',{name:'Retirar suspensão'})).toBeVisible()
 await page.getByRole('button',{name:'Equipe e serviços',exact:true}).click()
 await page.getByRole('button',{name:'Serviços',exact:true}).click()
 await expect(page.getByRole('row').filter({hasText:'Comercial'})).toContainText('2 em atraso')
 await page.getByRole('button',{name:'Editar Comercial'}).click()
 const tabs=page.locator('.nx-services .nx-tabs')
 await expect(tabs.locator('button')).toHaveCount(9)
 expect(await tabs.evaluate(el=>el.scrollHeight<=el.clientHeight+1&&el.scrollWidth<=el.clientWidth+1)).toBe(true)
 await tabs.getByRole('tab',{name:'Filas e SLA'}).click()
 await expect(page.getByText('SLA de resposta',{exact:true})).toBeVisible()
 await page.getByRole('button',{name:'Atendimentos',exact:true}).click()
 await page.getByRole('button',{name:'Filtros',exact:true}).click()
 await page.getByLabel('Código do contato',{exact:true}).fill('7')
 await page.getByLabel('Número do protocolo',{exact:true}).fill('19')
 await expect(page.getByText('Protocolo 19 · Contato 7')).toBeVisible()
 await expect(page.getByText('Protocolo 18 · Contato 7')).toHaveCount(0)
 const pending=page.waitForEvent('download')
 await page.getByRole('button',{name:'Exportar lista'}).click()
 const csv=await readFile(await (await pending).path(),'utf8')
 expect(csv).toContain('"19";"7";"Teste"')
 expect(csv).not.toMatch(/AT-|cnt_|"18"/)
 await page.getByRole('button',{name:'Administração',exact:true}).click()
 await page.getByRole('button',{name:'Filas e infraestrutura'}).click()
 await expect(page.getByRole('row').filter({hasText:'campaigns'})).toContainText('1400')
 await page.getByRole('button',{name:'Sair',exact:true}).click()
 await expect(page.locator('#login-email')).toBeVisible()
 expect(authenticated).toBe(false)
 authenticated=true
 await page.goto('/nexo-ui/')
 await page.getByRole('button',{name:'Alterar minha senha'}).click()
 const modal=page.getByRole('dialog',{name:'Alterar minha senha'})
 const change=modal.getByRole('button',{name:'Alterar senha'})
 const next=crypto.randomUUID()
 await modal.getByLabel('Senha atual').fill(crypto.randomUUID())
 await modal.getByLabel('Nova senha',{exact:true}).fill(next)
 await expect(modal.getByText(/Boa extensão/)).toBeVisible()
 await modal.getByLabel('Confirmar nova senha').fill(crypto.randomUUID())
 await change.click()
 await expect(modal.getByRole('alert')).toContainText('não corresponde')
 await modal.getByLabel('Confirmar nova senha').fill(next)
 await change.click()
 await expect(page.locator('#login-email')).toBeVisible()
 expect(authenticated).toBe(false)
 expect(errors).toEqual([])
})

test('sessão revogada volta ao login ao receber o aviso do servidor',async({page,baseURL})=>{
 let active=true
 await page.route('**/*',route=>{
  const url=new URL(route.request().url())
  if(url.origin!==baseURL)return route.abort()
  if(url.pathname==='/api/auth/status')return route.fulfill({json:{authenticated:active,user:{id:'a',name:'Agente'}}})
  if(url.pathname==='/api/rede'){
   active=false
   return route.fulfill({status:401,headers:{'X-Nexo-Session':'ended'},json:{message:'Sessão encerrada'}})
  }
  return route.continue()
 })
 await page.goto('/',{waitUntil:'commit'})
 await expect(page.locator('#login-email')).toBeVisible()
 expect(active).toBe(false)
})
