import {test, expect} from '@playwright/test'

test('Abertura do NEXO e login em diferentes tamanhos', async ({page, baseURL}) => {
  let release
  const ready = new Promise(resolve => { release = resolve })
  await page.route('**/*', async route => {
    const url = new URL(route.request().url())
    if (url.origin !== baseURL) return route.abort()
    if (url.pathname === '/itwan.svg') return route.fulfill({path:'backend-laravel/public/itwan.svg',contentType:'image/svg+xml'})
    if (url.pathname === '/api/auth/status') {
      await ready
      return route.fulfill({json:{authenticated:false}})
    }
    return route.continue()
  })
  await page.setViewportSize({width:1366,height:660})
  await page.goto('/nexo-ui/')
  const boot = page.locator('.nx-boot')
  await expect(boot).toBeVisible()
  const signal = boot.locator('.nx-spinner')
  await expect(signal).toHaveCount(4)
  await expect(signal.first()).toHaveCSS('animation-name','nx-flight, nx-precess')
  const delays = await signal.evaluateAll(parts=>parts.map(part=>getComputedStyle(part).animationDelay))
  expect(new Set(delays).size).toBe(4)
  const channels=boot.locator('.nx-channel')
  await expect(channels).toHaveCount(8)
  const seek = time => boot.evaluate((el,t)=>el.getAnimations({subtree:true}).forEach(animation=>{
    animation.pause()
    animation.currentTime=t
  }),time)
  await seek(0)
  const tail = signal.nth(2).locator('.nx-tail')
  await expect(tail).toHaveCSS('stroke-dasharray',/^0px/)
  await seek(800)
  await expect(tail).toHaveCSS('stroke-dasharray',/^100px/)
  if (process.env.NEXO_LOGIN_SHOT) await page.screenshot({path:process.env.NEXO_LOGIN_SHOT+'-abertura.png'})
  // The first incoming point reaches the center before the next glyph expands.
  await seek(1370)
  const distance = await signal.nth(1).locator('circle').evaluate(dot=>{
    const matrix=dot.getCTM()
    const pt=new DOMPoint(110,110).matrixTransform(matrix)
    const center=new DOMPoint(110,110).matrixTransform(dot.ownerSVGElement.getCTM())
    return Math.hypot(pt.x-center.x,pt.y-center.y)
  })
  expect(distance).toBeLessThan(3)
  for(let index=0;index<8;index++){
    await seek(500+1650*index)
    await expect(channels.nth(index)).toHaveCSS('opacity','1')
    expect(await channels.evaluateAll(icons=>icons.filter(icon=>Number(getComputedStyle(icon).opacity)>0).length)).toBe(1)
    const fits=await signal.evaluateAll(groups=>groups.every(group=>{
      const box=group.querySelector('circle').getBoundingClientRect()
      const outer=group.ownerSVGElement.getBoundingClientRect()
      return box.left>=outer.left && box.top>=outer.top && box.bottom<=outer.bottom
    }))
    expect(fits).toBe(true)
  }
  await page.emulateMedia({reducedMotion:'reduce'})
  await expect(signal.first()).toHaveCSS('animation-name','none')
  await expect(channels.first()).toHaveCSS('opacity','1')
  await expect(channels.last()).toHaveCSS('opacity','0')
  release()
  await expect(boot).toBeHidden()
  await expect(page).toHaveTitle('NEXO | Login')
  expect(await page.locator('link[rel="icon"]').evaluate(async link=>{
    const img = new Image()
    img.src = link.href
    await img.decode()
    return img.naturalWidth > 0 && !link.href.endsWith('/itwan.svg')
  })).toBe(true)
  await expect(page.locator('.login-column')).toHaveCSS('animation-name','none')
  const mark = page.locator('.login-intro .nx-mark')
  await expect(mark).toHaveAccessibleName('NEXO')
  await expect(mark.locator('.nx-channel')).toHaveCount(8)
  await expect(mark.locator('.nx-spinner').first()).toHaveCSS('animation-name','none')
  await expect(page.locator('.login-intro h1 span')).toHaveText('Sistema de atendimento omnichannel')
  await expect(page.locator('.login-credit').getByRole('img',{name:'ITWAN'})).toBeVisible()
  await page.emulateMedia({reducedMotion:'no-preference'})
  await expect(mark.locator('.nx-spinner').first()).toHaveCSS('animation-name','nx-flight, nx-precess')
  await page.evaluate(() => document.fonts.ready)
  if (process.env.NEXO_LOGIN_SHOT) {
    await page.locator('.login-column').evaluate(el=>Promise.all(el.getAnimations().map(a=>a.finished)))
    await mark.evaluate(el=>el.getAnimations({subtree:true}).forEach(a=>{
      a.pause()
      a.currentTime=3800
    }))
    await page.screenshot({path: process.env.NEXO_LOGIN_SHOT+'-login.png'})
  }
  for(const [width,height] of [[1024,600],[1366,660],[1920,1080],[390,780]]){
    await page.setViewportSize({width,height})
    await expect(page.locator('.login-credit')).toBeInViewport({ratio:1})
    const {card,credit} = await page.locator('.login-column').evaluate(column=>({
      card:column.querySelector('.glass-card').getBoundingClientRect().toJSON(),
      credit:column.querySelector('.login-credit').getBoundingClientRect().toJSON()
    }))
    expect(credit.y - card.bottom).toBeCloseTo(14, 1)

    expect(credit.x + credit.width / 2).toBeCloseTo(card.x + card.width / 2, 0)
    await expect(page.locator('.glass-submit')).toBeInViewport({ratio:1})
    expect(await page.locator('.it-login').evaluate(el=>el.scrollHeight<=el.clientHeight && el.scrollWidth<=el.clientWidth)).toBe(true)
  }
  await page.getByRole('button',{name:'Mostrar senha'}).click()
  await expect(page.locator('#login-password')).toHaveAttribute('type','text')
  await page.getByRole('button',{name:'Esqueci minha senha'}).click()
  await expect(page.getByText(/solicite ajuda/)).toBeVisible()
})
