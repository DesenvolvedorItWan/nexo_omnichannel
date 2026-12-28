import {test,expect} from '@playwright/test'

test('retenção em modo de simulação não oferece execução',async({page,baseURL})=>{
 const calls=[]
 const data={unit:'u',unitName:'Unidade teste',company:'Empresa teste',policy:{revision:1,media:30,messages:60,contact:90},events:[],canApply:false}
 await page.route('**/*',route=>{
  const url=new URL(route.request().url())
  if(url.origin!==baseURL)return route.abort()
  if(!url.pathname.startsWith('/api/'))return route.continue()
  const send=json=>route.fulfill({json})
  if(url.pathname.includes('/privacy'))calls.push(url.pathname)
  switch(url.pathname){
   case '/api/auth/status':return send({authenticated:true,user:{id:'owner',name:'Admin',dono:true}})
   case '/api/rede':return send({dono:true,unidadeAtual:{id:'u'},empresaAtual:{nome:'Empresa teste'}})
   case '/api/admin/agents':return send({unit:'u',contacts:[],agents:[],supervisors:[],services:[],shifts:[],profiles:[],pauseTypes:[]})
   case '/api/admin/privacy':return send(data)
   case '/api/admin/privacy/preview':{
    const {code}=route.request().postDataJSON()
    return send({code,revision:1,days:95,counts:{protocols:1,messages:4,notes:0,media:2},blocked:code===1?['Existe atendimento aberto.']:[],actions:['media','messages','contact'],ticket:null})
   }
   default:return send({})
  }
 })
 await page.goto('/nexo-ui/')
 const click=name=>page.getByRole('button',{name,exact:true}).click()
 await click('Administração')
 await click('Privacidade e retenção')
 await expect(page.getByText('Somente simulação')).toBeVisible()
 const code=page.getByLabel('Código do contato')
 await code.fill('1')
 await click('Simular')
 await expect(page.getByText('Existe atendimento aberto.')).toBeVisible()
 await code.fill('2')
 await click('Simular')
 await expect(page.getByText('Excluir anexos e referências')).toBeVisible()
 await expect(page.getByRole('button',{name:/Aplicar/})).toHaveCount(0)
 await page.locator('input[name=media]').fill('31')
 await expect(page.getByRole('button',{name:'Simular'})).toBeDisabled()
 expect(calls.filter(x=>x.endsWith('/preview'))).toHaveLength(2)
 expect(calls.some(x=>x.endsWith('/apply')||x.endsWith('/policy'))).toBeFalsy()
})
