import { test, expect } from '@playwright/test'
import { readFileSync } from 'node:fs'

const js = readFileSync('backend-laravel/resources/js/webchat.js', 'utf8')
test('Webchat instalado em HTML estático carrega mudanças sem trocar o código', async ({ page }) => {
  // Allow the test locator to traverse the otherwise closed widget root.
  await page.addInitScript(() => {
    const attach = Element.prototype.attachShadow
    Element.prototype.attachShadow = function (options) {
      return attach.call(this, { ...options, mode: 'open' })
    }
  })
  page.setDefaultTimeout(4500)
  let title = 'Site de teste'
  const sent = []
  const snippet =
    '<script defer src="https://nexo.example.org/nexo/chat.js" data-widget="alpha.conn_1"></script>'
  await page.route('**/*', async (route) => {
    const r = route.request(),
      url = new URL(r.url())
    if (url.hostname === 'site.example.org')
      return route.fulfill({
        contentType: 'text/html',
        body: '<!doctype html><html><body>' + snippet + '</body></html>',
      })
    if (url.pathname === '/nexo/chat.js')
      return route.fulfill({ contentType: 'application/javascript; charset=utf-8', body: js })
    if (url.pathname !== '/nexo/chat/conn_1' || url.search !== '?u=alpha') return route.abort()
    const headers = {
      'Access-Control-Allow-Origin': 'https://site.example.org',
      'Access-Control-Allow-Headers': 'Content-Type',
      'Access-Control-Allow-Methods': 'POST, OPTIONS',
    }
    if (r.method() === 'OPTIONS') return route.fulfill({ status: 204, headers })
    const body = r.postDataJSON()
    if (body.widget)
      return route.fulfill({
        headers,
        json: {
          config: {
            title,
            shape: 'circle',
            track: true,
            fields: [{ key: 'email', label: 'E-mail', required: true }],
            pages: [{ project: 'Verdant', path: '/torre' }],
            welcome: 'Conheça {empreendimento}',
            shortcuts: ['Visita'],
          },
        },
      })
    if (body.text) sent.push(body)
    return route.fulfill({ headers, json: { messages: [] } })
  })
  await page.goto('https://site.example.org/torre?utm_campaign=jantar&secret=private')
  await page.getByRole('button', { name: 'Abrir conversa · Site de teste' }).click()
  await expect(page.getByText('Conheça Verdant')).toBeVisible()
  await page.getByRole('button', { name: 'Visita' }).click()
  await page.getByLabel('E-mail').fill('teste@example.org')
  await page.getByRole('button', { name: 'Visita' }).click()
  await expect.poll(() => sent.length).toBe(1)
  expect(sent[0]).toMatchObject({
    text: 'Visita',
    profile: { email: 'teste@example.org' },
    page: '/torre',
    utm: { utm_campaign: 'jantar' },
  })
  expect(JSON.stringify(sent)).not.toContain('private')
  title = 'Canal alterado'
  await page.reload()
  await expect(page.getByRole('button', { name: 'Abrir conversa · Canal alterado' })).toBeVisible()
})
