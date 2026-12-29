import { test, expect } from '@playwright/test'
test.use({ viewport: { width: 1650, height: 950 } })
test('editor de fluxos e destino do canal', async ({ page, baseURL }) => {
  test.setTimeout(50000)
  page.setDefaultTimeout(4500)
  page.on('console', (m) => {
    if (m.type() === 'error' && !m.text().includes('Failed to load')) console.log(m.text().slice(0, 130))
  })
  const errors = []
  page.on('pageerror', (e) => {
    errors.push(e.message)
    console.log(e.message.slice(0, 180))
  })
  const user = { name: 'Teste', dono: true },
    unit = { id: 'u' },
    company = { id: 'c', nome: 'Teste' }
  const flows = [],
    versions = {},
    bindings = []
  const registry = Object.fromEntries(
    Object.entries({
      rest: 'rest',
      collect: 'ask',
      advanced: 'cond',
      cards: 'cards',
      message: 'msg',
      ura: 'ura',
      handoff: 'svc',
      end: 'end',
      decision: 'dec',
      start: 'start',
      redirect: 'jump',
    }).map(([k, prefix]) => [k, { prefix, defaults: {} }]),
  )
  const services = [{ id: 's', nome: 'Comercial' }]
  await page.route('**/*', async (route) => {
    const req = route.request(),
      url = new URL(req.url()),
      path = url.pathname
    if (url.origin !== baseURL) return route.abort()
    if (!path.startsWith('/api')) return route.continue()
    const send = (json) => route.fulfill({ json })
    const body = req.postDataJSON() || {}
    if (path === '/api/auth/status') return send({ authenticated: true, user })
    if (path === '/api/rede') return send({ dono: true, empresaAtual: company, unidadeAtual: unit })
    if (path === '/api/admin/agents')
      return send({ contacts: [], agents: [], services: [], shifts: [], profiles: [] })
    if (path === '/api/admin/company')
      return send({
        unit,
        company,
        channels: [],
        flows: flows.filter((f) => f.active),
        destinations: services,
      })
    if (path === '/api/admin/company/business' || path === '/api/admin/company/connectors') {
      if (req.method() === 'POST') {
        bindings.push(body)
        return send({ id: 'line' })
      }
      return send({
        unit: 'u',
        lines: [],
        account: { id: '123' },
        missing: [],
        webhook: 'test',
        pageReady: false,
      })
    }
    if (path.startsWith('/api/admin/flows')) {
      const [, id, action] = path.slice('/api/admin/flows'.length).split('/')
      if (req.method() === 'GET')
        return send(
          id
            ? { data: [versions[id]], last_page: 1 }
            : { flows, registry, services, globals: [], agents: [], shifts: [] },
        )
      if (id === 'validate') return send({ valid: true })
      if (id === 'simulate')
        return send({
          events: [
            { kind: 'message', text: 'Escolha', config: { options: ['1'] } },
            ...(body.inputs.length ? [{ kind: 'handoff', service: 's' }] : []),
          ],
          state: { current_node_id: 'ura_1', status: body.inputs.length ? 'handoff' : 'menu' },
          variables: { entrada: 'teste' },
          trace: { schema: 'nexo.trace/1', path: [] },
          details: [{ name: 'teste_ausente', origin: 'Fluxo', missing: true }],
          requests: [
            {
              key: 'principal/rest_1',
              method: 'GET',
              url: 'https://example.org/…',
              result: 'teste',
              status: body.mocks?.['principal/rest_1']?.status ?? 200,
              ms: 50,
              body: { id: 1 },
            },
          ],
        })
      if (!id)
        flows.push({
          name: body.name,
          id: 'f' + (flows.length + 1),
          channels: [],
          sessions: 0,
          code: '001',
          updated_at: '2026-01-01 00:00:00',
        })
      const flow = id ? flows.find((f) => f.id === id) : flows.at(-1)
      if (action === 'publish') Object.assign(flow, { active: true, current_version_id: 'v' })
      if (id) expect(body.revision).toBe(versions[id].version)
      versions[flow.id] = {
        id: 'v',
        status: action === 'publish' ? 'published' : 'draft',
        version: (versions[flow.id]?.version || 0) + 1,
        definition: body.definition,
      }
      return send({ ...versions[flow.id], id: flow.id })
    }
    return route.fulfill({ status: 404, json: {} })
  })
  const btn = (name) => page.getByRole('button', { name, exact: true })
  const click = async (name) => btn(name).first().click({ timeout: 4500 })
  const node = (id) => page.locator('.react-flow__node[data-id="' + id + '"]')
  const drag = async (name, x, y) => {
    await page
      .locator('.fx-library')
      .getByRole('button', { name, exact: true })
      .dragTo(page.locator('.fx-canvas'), { targetPosition: { x, y }, timeout: 4500 })
  }
  const point = async (loc) => {
    await expect(loc).toBeVisible({ timeout: 3000 })
    const r = await loc.boundingBox()
    return [r.x + r.width / 2, r.y + r.height / 2]
  }
  async function connect(from, to, index = 0) {
    const a = await point(node(from).locator('.react-flow__handle.source').nth(index)),
      b = await point(node(to).locator('.react-flow__handle.target').first())
    await page.mouse.move(...a)
    await page.mouse.down()
    await page.mouse.move(...b, { steps: 18 })
    await page.mouse.up()
  }
  await page.goto('/nexo-ui/')
  await click('Automação')
  await click('Fluxos')
  await click('Conexões')
  await click('Nova conexão')
  await page.getByRole('combobox', { name: 'Autorização', exact: true }).selectOption('bearer')
  await expect(page.getByLabel('Token, senha ou chave')).toHaveAttribute('type', 'password')
  await page.getByLabel('Token, senha ou chave').fill('ficticio')
  await page
    .getByRole('dialog', { name: 'Configurar conexão' })
    .getByRole('button', { name: 'Fechar' })
    .click()
  await click('Nova conexão')
  await page.getByRole('combobox', { name: 'Autorização', exact: true }).selectOption('bearer')
  await expect(page.getByLabel('Token, senha ou chave')).toHaveValue('')
  await page
    .getByRole('dialog', { name: 'Configurar conexão' })
    .getByRole('button', { name: 'Fechar' })
    .click()
  await click('Meus fluxos')
  await click('Criar fluxo')
  await page.getByLabel('Nome do fluxo').fill('Recepção')
  await click('Criar e editar')
  await expect(node('start_1')).toBeVisible()
  await page.waitForTimeout(350)
  await expect(btn('Code')).toBeDisabled()
  await page.setViewportSize({ width: 1024, height: 680 })
  await expect(page.getByRole('button', { name: 'Publicar', exact: true })).toBeInViewport({ ratio: 1 })
  await expect(page.locator('.fx-checklist')).toContainText('1 saída sem destino')
  await page.locator('.fx-checklist button').click()
  await expect(page.locator('.fx-detail')).toContainText('start_1')
  await page.setViewportSize({ width: 1650, height: 950 })
  await click('Ajustar visão')
  const search = page.getByLabel('Buscar componente', { exact: true })
  await page.keyboard.press('/')
  await expect(search).toBeFocused()
  await search.fill('atendente')
  await expect(btn('Serviço')).toBeVisible()
  await expect(btn('Mensagem')).toHaveCount(0)
  await click('Limpar busca')
  await click('Categoria Entrada')
  await expect(btn('URA')).toHaveCount(0)
  await click('Categoria Entrada')
  await expect(btn('URA')).toBeVisible()
  await click('API REST')
  await page.getByRole('combobox', { name: 'Método', exact: true }).selectOption('POST')
  await expect(page.getByLabel('Chave de idempotência')).toBeVisible()
  await click('Excluir')
  await click('Solicitar dados')
  await page.getByLabel('Validar resposta').selectOption('regex')
  await page.getByLabel('Padrão restrito').fill('[0-9]{4}')
  await expect(node('ask_1')).toBeVisible()
  await click('Excluir')
  await click('Decisão avançada')
  await click('Adicionar regra')
  await expect(page.getByLabel('Regra 2')).toBeVisible()
  await click('Excluir')
  await click('Rich Cards')
  await click('Novo cartão')
  await expect(page.getByText('Cartão 2', { exact: true })).toBeVisible()
  await click('Excluir')
  await expect(btn('Catálogo')).toBeDisabled()
  const origin = await point(node('start_1'))
  await page.mouse.move(...origin)
  await page.mouse.down()
  await page.mouse.move(340, 240, { steps: 12 })
  await page.mouse.up()
  await drag('Mensagem', 480, 160)
  await page.getByLabel('Texto da mensagem', { exact: true }).fill('Olá {#nome}')
  if (process.env.NEXO_FLOW_SHOT) await page.screenshot({ path: process.env.NEXO_FLOW_SHOT + '-msg.png' })
  await connect('start_1', 'msg_1')
  await expect(page.locator('.react-flow__edge')).toHaveCount(1)
  await drag('URA', 840, 140)
  await page.getByLabel('Mensagem obrigatória', { exact: true }).fill('Escolha')
  await page.getByLabel('Descrição', { exact: true }).fill('Comercial')
  await connect('msg_1', 'ura_1')
  await drag('Serviço', 860, 600)
  await drag('Fim', 430, 620)
  for (const i of [0, 1, 2]) await connect('ura_1', i === 0 ? 'svc_1' : 'end_1', i)
  await expect(page.locator('.react-flow__edge')).toHaveCount(5)
  if (process.env.NEXO_FLOW_SHOT) await page.screenshot({ path: process.env.NEXO_FLOW_SHOT + '-graph.png' })
  const invalid = page.locator('.react-flow__edge').filter({ hasText: 'Inválido' })
  await invalid.getByText('Inválido').click({ force: true, timeout: 3500 })
  await page.getByLabel('Destino da conexão').selectOption('svc_1', { timeout: 3500 })
  await expect(page.locator('.fx-inspect')).toContainText('Inválido')
  await expect(page.locator('.react-flow__edge').filter({ hasText: '1 · Comercial' })).toHaveCount(1)
  await drag('Decisão', 155, 475)
  await page.getByLabel('Valor da opção').fill('Sim')
  await node('dec_1').click()
  await page.keyboard.press('Control+d')
  await expect(node('dec_2')).toHaveCount(1)
  await click('Desfazer')
  await expect(node('dec_2')).toHaveCount(0)
  await click('Refazer')
  await expect(node('dec_2')).toHaveCount(1)
  await node('dec_2').click()
  await click('Excluir')
  await node('dec_1').click()
  await click('Excluir')
  await node('msg_1').click()
  await page.keyboard.press('Control+c')
  await page.keyboard.press('Control+v')
  await expect(node('msg_2')).toContainText('Olá')
  await click('Excluir')
  await node('msg_1').click()
  await node('ura_1').click({ modifiers: ['Control'] })
  await click('Agrupar')
  await page.getByLabel('Título do grupo').fill('Entrada')
  await expect(page.locator('.fx-frame')).toContainText('Entrada')
  await page.locator('.react-flow__controls button').first().click()
  await click('Ajustar visão')
  await click('Salvar')
  await expect(page.locator('.fx-editor [role=status]')).toContainText('Salvo')
  const snapshot = structuredClone(versions.f1.definition)
  expect(snapshot.groups[0].node_ids).toHaveLength(2)
  expect(snapshot.edges.find((e) => e.source_port === 'invalid').target).toBe('svc_1')
  await click('Voltar à lista')
  await click('Editar')
  await expect(node('msg_1')).toContainText('Olá')
  await click('Publicar')
  await expect(page.locator('.fx-editor [role=status]')).toContainText('Publicado')
  expect(versions.f1.definition).toEqual(snapshot)
  await expect(node('ura_1')).toBeInViewport()
  await click('Testar')
  const emulator = page.locator('.fx-emulator')
  await emulator.getByRole('button', { name: 'Requisições' }).click()
  await expect(emulator).toContainText('200 · 50 ms')
  await emulator.getByLabel('Status').fill('503')
  await click('Aplicar e repetir conversa')
  await expect(emulator).toContainText('503 · 50 ms')
  const downloading = page.waitForEvent('download')
  await click('Exportar trace JSON')
  expect((await downloading).suggestedFilename()).toBe('nexo-trace.json')
  await emulator.getByRole('button', { name: 'Variáveis' }).click()
  await expect(emulator).toContainText('Ausente')
  await emulator.getByRole('button', { name: 'Configurações' }).click()
  await emulator.getByRole('combobox', { name: 'Canal' }).selectOption('instagram')
  await click('Iniciar conversa')
  await click('1 · Comercial')
  await expect(page.locator('.fx-inspect')).toContainText('Transferência · Comercial')
  await click('Voltar à lista')
  await click('Criar fluxo')
  await page.getByLabel('Começar com').selectOption('sales')
  await page.getByLabel('Nome do fluxo').fill('Lançamentos')
  await click('Criar e editar')
  await expect(node('ura_1')).toContainText('Qual é o seu interesse?')
  await expect(page.locator('.fx-auto').first()).toBeVisible()
  await expect(node('ura_1').locator('.fx-direct').first()).toBeVisible()
  if (process.env.NEXO_FLOW_SHOT) await page.screenshot({ path: process.env.NEXO_FLOW_SHOT + '-sales.png' })
  await node('ura_1').locator('.fx-direct').first().click()
  await expect(page.locator('.fx-detail')).toContainText('end_1')
  await click('Ajustar visão')
  await click('Vista organizada')
  await expect(page.locator('.fx-auto')).toHaveCount(0)
  await click('Redirecionar')
  await page.getByLabel('Componente de destino').selectOption('svc_1')
  await expect(node('jump_1')).toContainText('svc_1')
  await node('ura_1').click()
  await page.getByText('Destinos sem arrastar').click()
  await page.locator('.fx-destinations select').first().selectOption('jump_1')
  await click('Salvar')
  await expect(page.locator('.fx-editor [role=status]')).toContainText('Salvo')
  expect(versions.f2.definition.nodes.find((n) => n.id === 'jump_1').config.node_id).toBe('svc_1')
  expect(versions.f2.definition.edges.some((e) => e.source === 'jump_1')).toBeFalsy()
  expect(versions.f2.definition.edges.some((e) => e.target === 'jump_1')).toBeTruthy()
  await click('Voltar à lista')
  await expect(page.getByText('Lançamentos', { exact: true })).toBeVisible()
  await click('Administração')
  await click('Canais de atendimento')
  await click('Webchat')
  const editor = page.locator('.wc-editor')
  const preview = page.frameLocator('iframe[title="Simulador do Webchat"]')
  await editor.getByLabel('Nome interno').fill('Canal de teste')
  await editor.getByLabel('Título da conversa').fill('Converse conosco')
  await expect(preview.locator('#title')).toHaveText('Converse conosco')
  await editor.getByRole('button', { name: 'Botão' }).click()
  await expect(preview.locator('#open')).toBeVisible()
  await editor.getByLabel('Posição').selectOption('left')
  await expect(preview.locator('#open')).toHaveCSS('width', '56px')
  await editor.getByRole('button', { name: 'Início' }).click()
  await editor.getByRole('button', { name: 'Novo atalho' }).click()
  await editor.getByLabel('Atalho 1').fill('Agendar visita')
  await editor.getByLabel('Chamada de destaque').fill('Bem-vindo à Leal Moreira')
  await editor
    .getByLabel('Boas-vindas')
    .fill('Olá! Quer conhecer nossos empreendimentos ou falar com a equipe?')
  await editor.getByRole('button', { name: 'Novo atalho' }).click()
  await editor.getByLabel('Atalho 2').fill('Conhecer empreendimentos')
  await expect(preview.getByRole('button', { name: 'Conhecer empreendimentos' })).toBeVisible()
  await editor.getByLabel('Atalho 2').blur()
  if (process.env.NEXO_WEBCHAT_SHOT)
    await page.screenshot({ path: process.env.NEXO_WEBCHAT_SHOT, fullPage: true })
  await preview.getByRole('button', { name: 'Agendar visita' }).click()
  await expect(preview.locator('main')).toContainText('Nenhum envio real')
  await editor.getByRole('button', { name: 'Visitante' }).click()
  await editor.getByLabel('Adicionar campo').selectOption('email')
  await expect(preview.getByLabel('E-mail')).toBeVisible()
  await editor.getByRole('button', { name: 'Comportamento' }).click()
  for (const name of ['Canal ativo', 'Pesquisa do serviço', 'Permitir anexos']) {
    await expect(editor.getByRole('switch', { name })).toHaveAttribute('aria-checked', 'false')
  }
  await editor.getByRole('combobox', { name: 'Destino', exact: true }).selectOption('flow')
  await editor.getByRole('combobox', { name: 'Fluxo', exact: true }).selectOption('f1')
  await editor.getByRole('button', { name: 'Instalação' }).click()
  await editor.getByLabel('Origem principal').fill('https://example.org')
  await click('Salvar canal')
  await expect.poll(() => bindings.at(-1)?.flow_id).toBe('f1')
  expect(bindings.at(-1).widget.position).toBe('left')
  expect(errors).toEqual([])
})
