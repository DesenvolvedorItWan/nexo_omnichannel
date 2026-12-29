import {test,expect} from '@playwright/test'

test('Master ITWAN administra empresas, logins administrativos e Meta',async({page,baseURL})=>{
 const requests=[]
 await page.route('**/*',async route=>{
  const url=new URL(route.request().url())
  if(url.origin!==baseURL)return route.abort()
  if(!url.pathname.startsWith('/api/'))return route.continue()
  requests.push(url.pathname)
  if(url.pathname==='/api/auth/status')return route.fulfill({json:{authenticated:true,user:{platform:true,dono:false}}})
  if(url.pathname==='/api/platform')return route.fulfill({json:{companies:[{id:'a',nome:'Leal Moreira'}],units:[{id:'u',empresa_id:'a',nome:'Sede'}],users:[{id:'1',name:'Administrador',email:'teste@example.org',ativo:true,admin_company_id:'a'}]}})
  if(url.pathname==='/api/platform/meta/u')return route.fulfill({json:{account:{},missing:['NEXO_META_APP_ID']}})
  return route.fulfill({status:403,json:{}})
 })
 await page.goto('/nexo-ui/')
 await page.getByRole('button',{name:'Novo administrador'}).click()
 await expect(page.getByLabel('E-mail de acesso')).toBeVisible()
 await expect(page.getByLabel('Perfil')).toHaveCount(0)
 await page.keyboard.press('Escape')
 await page.getByRole('button',{name:'Editar login de Administrador'}).click()
 await expect(page.getByLabel('Nova senha')).toBeVisible()
 await page.keyboard.press('Escape')
 await page.getByRole('button',{name:'Nova empresa'}).click()
 await expect(page.getByLabel('Nome da empresa')).toBeVisible()
 await page.keyboard.press('Escape')
 await page.getByRole('button',{name:'Meta Business'}).click()
 await expect(page.getByRole('button',{name:'Conectar com Facebook'})).toBeDisabled()
 expect(requests).toEqual(['/api/auth/status','/api/platform','/api/platform/meta/u'])
})
