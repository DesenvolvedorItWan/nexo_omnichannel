const { chromium } = require('playwright-core')
const assert = require('node:assert/strict')
const base = process.env.NEXO_UI_URL || 'http://127.0.0.1:8184'
async function desk(profile = 'agente') {
    const browser = await chromium.launch({ channel: 'chrome', headless: true })
    try {
        const page = await browser.newPage({ viewport: { width: 1366, height: 768 }, locale: 'pt-BR' })
        page.setDefaultTimeout(9000)
        const errors = []
        page.on('pageerror', (e) => errors.push(e.message))
        const now = (min) => new Date(Date.now() - min * 60000).toISOString()
        const contatos = [
            'Mariana Lima',
            'João Ferreira',
            'Helena Costa',
            'Carlos Araújo',
            'Paula Melo',
            'Pedro Lopes',
        ].map((name, i) => ({
            id: 'c' + i,
            protocolo: 'AT-123456789ABCD' + i,
            name,
            phone: i % 3 ? 'social:fixture' : '5591999990000',
            canal: ['WhatsApp', 'Instagram', 'Webchat'][i % 3],
            provedor: ['meta', 'instagram', 'webchat'][i % 3],
            linha: ['Leal Moreira', '@lealmoreira', 'Site Leal Moreira'][i % 3],
            channel_id: 'line' + i,
            channel_type: ['whatsapp', 'instagram', 'webchat'][i % 3],
            setor_id: i % 2 ? 'cx' : 'com',
            atendente_id: profile === 'supervisor' && i % 2 ? 'a2' : 'a',
            atendente_nome: profile === 'supervisor' && i % 2 ? 'Caio' : 'Ana Martins',
            aberto_em: now(12 + i * 3),
            last_message_at: now(i + 1),
            janela: now(-500),
            naoLidas: i % 2,
            ultimo: [
                'Podemos agendar a visita para amanhã?',
                'Gostaria de conhecer as plantas da Torre Verdant.',
                'Preciso da segunda via do meu boleto.',
            ][i % 3],
            lastSender: i % 2 ? 'client' : 'human',
            campaign: i === 0 ? 'Visita ao decorado' : null,
            username: i % 3 === 1 ? 'joaoferreira' : null,
            pendente: 0,
        }))
        const panel = {
            eu: 'a',
            perfil: profile,
            limite: 8,
            disponivel: true,
            contatos,
            setores: [
                { id: 'com', nome: 'Comercial', membros: ['a', 'a2'] },
                { id: 'cx', nome: 'CX', membros: ['a', 'a2'] },
            ],
            equipe: [
                { id: 'a', nome: 'Ana Martins', perfil: 'agente', online: true },
                { id: 'a2', nome: 'Caio', perfil: 'agente', online: true },
            ],
            indicadores: [{ setor_id: 'com', encerrados: 18, tma: 320, primeira: 58 }],
            rules: {},
            envios: [],
            replies: ['Olá, {nome}! Posso ajudar?'],
        }
        await page.route('**/api/**', (route) => {
            const path = new URL(route.request().url()).pathname
            const id = path.split('/')[3]
            const contact = contatos.find((x) => x.id === id) || contatos[0]
            const msgs = [
                'Olá, gostaria de conhecer o apartamento decorado.',
                'Olá, Mariana! Temos horários disponíveis nesta semana. Prefere manhã ou tarde?',
                contact.ultimo,
            ].map((body, i) => ({
                body,
                id: String(i),
                sender: i === 1 ? 'human' : 'client',
                agent_name: i === 1 ? 'Ana Martins' : '',
                entrega: i === 1 ? 'Lida' : null,
                created_at: now(9 - i * 3),
                protocolo_id: contact.protocolo,
                channel_id: contact.channel_id,
                status: i === 1 ? 'read' : 'received',
                ...(i === 0 && contact.campaign
                    ? {
                          openingOrigin: true,
                          attribution: 'direct',
                          campaignOrigin: {
                              campaign: contact.campaign,
                              batch: 'Dezembro',
                              template: 'convite',
                              send: 'hs1',
                          },
                      }
                    : {}),
            }))
            if (path.endsWith('/archive')) {
                const rows = contatos.map((x, i) => ({
                    ref: x.protocolo,
                    contact: x.id,
                    Contato: x.name,
                    Telefone: i % 3 ? '' : x.phone,
                    Canal: x.canal,
                    Responsável: 'Ana Martins',
                    Campanha: x.campaign,
                    Entrada: x.aberto_em,
                    Serviço: i % 2 ? 'CX' : 'Comercial',
                    Status: 'Em atendimento',
                }))
                return route.fulfill({ json: { rows, classes: [] } })
            }
            if (path.includes('/archive/'))
                return route.fulfill({
                    json: msgs.map((m) => ({
                        Data: m.created_at,
                        Origem: m.sender,
                        Autor: m.agent_name,
                        Mensagem: m.body,
                        Entrega: m.entrega,
                        Campanha: m.campaignOrigin?.campaign,
                    })),
                })
            const json = path.endsWith('/status')
                ? { authenticated: true, user: { dono: profile === 'admin', id: 'a', name: 'Ana Martins' } }
                : path.endsWith('/rede')
                  ? {
                        empresas: [
                            {
                                id: 'company',
                                nome: 'Leal Moreira',
                                unidades: [{ id: 'one', status: 'ativa', principal: true }],
                            },
                        ],
                        empresaAtual: { id: 'company', nome: 'Leal Moreira' },
                        unidadeAtual: { id: 'one' },
                    }
                  : path.endsWith('/painel')
                    ? panel
                    : path.endsWith('/views')
                      ? { views: [] }
                      : path.endsWith('/protocolos')
                        ? [{ id: contact.protocolo, aberto_em: now(10), canal: contact.canal }]
                        : path.endsWith('/messages')
                          ? msgs
                          : { enabled: false }
            return route.fulfill({ json })
        })
        await page.goto(base)
        const capture = async (name) => {
            if (process.env.NEXO_CAPTURE) await page.screenshot({ path: profile + '-' + name + '.png' })
        }
        if (profile === 'admin') {
            await page.getByRole('button', { name: 'Histórico de conversas', exact: true }).click()
            const rows = page.locator('.it-table tbody tr')
            await rows.first().waitFor()
            assert.equal(await rows.count(), 6)
            for (const [name, value] of Object.entries({
                Canal: 'WhatsApp',
                Status: 'Em atendimento',
                Serviço: 'Comercial',
                Responsável: 'Ana Martins',
                Campanha: 'Visita ao decorado',
            })) {
                await page.getByRole('combobox', { name, exact: true }).selectOption({ label: value })
            }
            assert.equal(await rows.count(), 1)
            await page.getByLabel('De', { exact: true }).fill('2099-01-01')
            assert.equal(await rows.count(), 0)
            await page.getByLabel('De', { exact: true }).fill('')
            await page.getByLabel('De', { exact: true }).blur()
            assert.ok(await page.locator('.oc-archive').evaluate((el) => el.scrollWidth <= el.clientWidth + 1))
            await capture('historico')
            await page.getByRole('button', { name: /Detalhes do protocolo/ }).click()
            await page.locator('.oc-archive dl').waitFor()
            await rows.first().getByRole('button', { name: 'Conversas' }).click()
            await page.getByText('Lida', { exact: true }).waitFor()
            await page.locator('.oc-log .oc-source').first().waitFor()
            await capture('protocolo')
            assert.deepEqual(errors, [])
            console.log('admin ok')
            return
        }
        const rows = page.locator('.op-row')
        await rows.first().waitFor()
        assert.equal(await rows.count(), 6)
        for (const name of ['WhatsApp', 'Instagram', 'Webchat']) {
            await page.getByRole('button', { name, exact: true }).click()
            assert.equal(await rows.count(), 2)
            assert.equal(await rows.locator('.oc-badge').first().textContent(), name)
        }
        await page.getByRole('button', { name: 'Todos os canais' }).click()
        await page.getByLabel('Situação', { exact: true }).selectOption('waiting')
        assert.equal(await rows.count(), 3)
        await page.getByLabel('Situação', { exact: true }).selectOption('all')
        await page.getByRole('button', { name: 'Filtros', exact: true }).click()
        await page
            .getByRole('combobox', { name: 'Campanha de origem', exact: true })
            .selectOption({ label: 'Visita ao decorado' })
        assert.equal(await rows.count(), 1)
        await page.getByLabel('Abertura de').fill('2099-01-01')
        assert.equal(await rows.count(), 0)
        await page.getByRole('button', { name: 'Limpar filtros' }).click()
        if (profile === 'supervisor') {
            await page.getByRole('combobox', { name: 'Agente', exact: true }).selectOption('a2')
            assert.equal(await rows.count(), 3)
            await page.getByLabel('Serviço', { exact: true }).selectOption('cx')
            assert.equal(await rows.count(), 3)
            await page.getByRole('button', { name: 'Limpar filtros' }).click()
        }
        await page.locator('[aria-controls="oc-advanced"]').click()
        await capture('lista')
        await rows.first().click()
        await page.locator('article').first().waitFor()
        await page.getByText('Lida', { exact: true }).waitFor()
        const end = await page.getByRole('button', { name: 'Finalizar', exact: true }).boundingBox()
        assert.ok(
            end && end.y + end.height <= page.viewportSize().height,
            'Encerramento acessível sem rolar a mesa',
        )
        await capture('mesa')
        await page.setViewportSize({ width: 1280, height: 720 })
        const width = await page.locator('.oc-thread').evaluate((el) => el.scrollWidth - el.clientWidth)
        assert.ok(width <= 1, 'A conversa deve caber em um notebook')
        await page.setViewportSize({ width: 1366, height: 768 })
        await page.getByRole('button', { name: 'Histórico', exact: true }).click()
        await page.locator('.oc-log summary').first().click()
        await page.locator('.oc-log .oc-message').first().waitFor()
        await page.getByRole('button', { name: 'Histórico', exact: true }).click()
        if (profile === 'agente') {
            await page.getByLabel('Respostas rápidas').selectOption({ index: 1 })
            assert.match(
                await page.getByRole('textbox', { name: 'Mensagem', exact: true }).inputValue(),
                /Mariana/,
            )
            await page.locator('.oc-contacts button').nth(1).click()
            await page.locator('.oc-head .instagram').waitFor()
            assert.equal(await page.getByRole('textbox', { name: 'Mensagem', exact: true }).inputValue(), '')
        }
        await page.setViewportSize({ width: 390, height: 844 })
        await page.locator('.oc-thread-back button').waitFor()
        await capture('mobile')
        assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth))
        await page.locator('.oc-thread-back button').click()
        await rows.first().waitFor()
        await capture('lista-mobile')
        assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth))
        console.log(profile, 'ok')
        assert.deepEqual(errors, [])
    } finally {
        await browser.close()
    }
}
desk()
    .then(() => desk('supervisor'))
    .then(() => desk('admin'))
    .catch((e) => {
        console.error(e)
        process.exitCode = 1
    })
