const { chromium } = require('playwright-core')
const assert = require('node:assert/strict')
const { execFileSync } = require('node:child_process')
const path = require('node:path')
const base = process.env.NEXO_UI_URL || 'http://127.0.0.1:8184'
const id = crypto.randomUUID()
const bridge = (arg) =>
    execFileSync(
        process.env.PHP_BINARY || 'php',
        [path.join(__dirname, 'reverb.php'), id, ...(arg ? [arg] : [])],
        { encoding: 'utf8' },
    )
async function test(live) {
    const browser = await chromium.launch({ channel: 'chrome', headless: true })
    try {
        const page = await browser.newPage({ viewport: { width: 400, height: 710 } })
        page.setDefaultTimeout(12000)
        // Open only in the isolated test page so Playwright can inspect its accessible controls.
        await page.addInitScript(() => {
            window.WebSocket = class extends WebSocket {
                constructor(...args) {
                    super(...args)
                    window.testSocket = this
                }
            }
            const attach = Element.prototype.attachShadow
            Element.prototype.attachShadow = function (opts) {
                return attach.call(this, { ...opts, mode: 'open' })
            }
        })
        let session
        if (process.env.DEBUG_WS)
            page.on('websocket', (ws) => {
                ws.on('framesent', (e) => console.log('sent', JSON.parse(e.payload).event))
                ws.on('framereceived', (e) => console.log('received', JSON.parse(e.payload).event))
                ws.on('socketerror', () => console.log('socket error'))
                ws.on('close', () => console.log('socket closed'))
            })
        const errors = [],
            messages = []
        page.on('pageerror', (e) => errors.push(e.message))
        const info = live ? JSON.parse(bridge()) : { enabled: false }
        if (live) assert.equal(info.enabled, true)
        const mount = () =>
            page.setContent(
                '<html lang="pt-BR"><meta charset="utf-8"><body><script data-unit="fixture" data-channel="test" data-title="Leal Moreira" data-session="local" src="/nexo/chat.js"></script></body></html>',
            )
        await page.route('**/nexo/chat/test?*', (route) => {
            const body = route.request().postDataJSON()
            if (body.widget) return route.fulfill({ json: {config:{}} })
            if (!session) session = body.session
            assert.equal(session, body.session)
            if (body.socket_id) return route.fulfill({ json: JSON.parse(bridge(body.socket_id)) })
            if (body.text)
                messages.push({
                    id: body.event,
                    seq: messages.length + 1,
                    sender: 'client',
                    body: body.text,
                    at: new Date().toISOString(),
                })
            return route.fulfill({ json: { realtime: info, messages: messages.slice(body.cursor) } })
        })
        await page.goto(base + '/nexo/chat.js')
        await mount()
        const open = () => page.getByRole('button', { name: 'Leal Moreira' }).click()
        await open()
        await page.getByText(live ? 'Tempo real' : 'Atualização periódica').waitFor()
        await page.getByLabel('Mensagem', { exact: true }).fill('Quero marcar uma visita.')
        await page.getByRole('button', { name: 'Enviar mensagem' }).click()
        await page.getByText('Quero marcar uma visita.').waitFor()
        const reply = 'Temos horários disponíveis amanhã. Você prefere manhã ou tarde?'
        messages.push({ id: 'm2', seq: 2, sender: 'human', body: reply, at: new Date().toISOString() })
        const start = Date.now()
        if (live) bridge('refresh')
        await page.getByText(reply).waitFor()
        console.log(live ? 'Reverb' : 'Fallback', Date.now() - start, 'ms')
        if (live) assert.ok(Date.now() - start < 5000)
        if (process.env.NEXO_CAPTURE) await page.screenshot({ path: 'widget-' + live + '.png' })
        if (live) {
            await page.evaluate(() => window.testSocket.close())
            await page.getByText('Atualização periódica').waitFor()
            await page.getByText('Tempo real').waitFor()
            assert.equal(await page.getByText(reply).count(), 1)
            console.log('Reconexão ok')
        }
        const path = '/api/media/fixture/example?signature=fake'
        messages.push({
            id: 'm3',
            seq: 3,
            sender: 'human',
            kind: 'image',
            file: path,
            image: path,
            body: '[Anexo]',
            at: new Date().toISOString(),
        })
        await page.route('**/api/media/fixture/*', (route) =>
            route.fulfill({
                contentType: 'image/png',
                body: Buffer.from(
                    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
                    'base64',
                ),
            }),
        )
        await page.reload()
        await mount()
        await open()
        await page.getByText(reply).waitFor()
        assert.equal(await page.getByRole('img', { name: 'Imagem anexada' }).getAttribute('src'), base + path)
        assert.equal(await page.getByText(reply).count(), 1)
        assert.deepEqual(errors, [])
    } finally {
        await browser.close()
    }
}
;(process.env.DEBUG_WS ? Promise.resolve() : test(false))
    .then(() => (process.env.NEXO_REVERB_TEST ? test(true) : undefined))
    .catch((e) => {
        console.error(e)
        process.exitCode = 1
    })
