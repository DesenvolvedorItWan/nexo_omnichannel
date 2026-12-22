import {
  Globe,
  Bot,
  Database,
  Sheet,
  Sparkles,
  MessagesSquare,
  Contact,
  ListChecks,
  GitBranch,
  Tags,
  FileUp,
  GalleryHorizontal,
  ShoppingBag,
  FunctionSquare,
  CornerDownLeft,
  FolderTree,
  Flag,
  Play,
  MessageSquareText,
  ListTree,
  Split,
  Variable,
  Forward,
  Headset,
  Timer,
  Clock3,
  CheckCheck,
  Square,
} from 'lucide-react'
export const components = {
  rest: ['API REST', Globe, 'Integrações'],
  bot: ['Robô / Dialogflow', Bot, 'Integrações'],
  mysql: ['MySQL', Database, 'Integrações'],
  sheets: ['Google Sheets', Sheet, 'Integrações'],
  morpheus: ['IA / Morpheus', Sparkles, 'Integrações'],
  genesys: ['Genesys Mobile Service', MessagesSquare, 'Integrações'],
  collect: ['Solicitar dados', Contact, 'Entrada'],
  dynamic: ['URA dinâmica', ListChecks, 'Entrada'],
  advanced: ['Decisão avançada', GitBranch, 'Ramificação'],
  categorize: ['Categorização', Tags, 'Ações'],
  file: ['Arquivo', FileUp, 'Ações'],
  cards: ['Rich Cards', GalleryHorizontal, 'Ações'],
  catalog: ['Catálogo', ShoppingBag, 'Integrações'],
  internal: ['Função interna', FunctionSquare, 'Integrações'],
  return: ['Retorno de função', CornerDownLeft, 'Integrações'],
  group: ['Grupo visual', FolderTree, 'Ações'],
  processEnd: ['Fim de processo', Flag, 'Fim'],
  start: ['Início', Play, 'Entrada'],
  message: ['Mensagem', MessageSquareText, 'Ações'],
  ura: ['URA', ListTree, 'Entrada'],
  decision: ['Decisão', Split, 'Ramificação'],
  hours: ['Grupo de horário', Clock3, 'Ramificação'],
  set: ['Setar variáveis', Variable, 'Ações'],
  wait: ['Espera', Timer, 'Ações'],
  redirect: ['Redirecionar', Forward, 'Integrações'],
  handoff: ['Serviço', Headset, 'Integrações'],
  finish: ['Finalização', CheckCheck, 'Fim'],
  end: ['Fim', Square, 'Fim'],
} as const
export type Kind = keyof typeof components
export type Point = { x: number; y: number }
export type Detail = { id: string; visible?: boolean; description?: string; extra?: string; synonyms?: string }
export type Config = Record<string, any>
export type Step = { type: Kind; id: string; config: Config; position: Point; group_id?: string; locked?: boolean }
export type Link = {
  id: string
  source: string
  source_port: string
  target: string
  label?: string
  target_port?: string
}
export type Group = {
  id: string
  note?: string
  title: string
  node_ids: string[]
  collapsed?: boolean
  locked?: boolean
  x?: number
  y?: number
  width?: number
  height?: number
  rotation?: number
}
export type Graph = { nodes: Step[]; edges: Link[]; groups: Group[]; counters?: Record<string, number> }
export type Flow = {
  id: string
  name: string
  code: string
  description?: string
  active: boolean
  current_version_id?: string
  channels: string[]
  sessions: number
  updated_at: string
}
export type Version = { id: string; status: string; version: number; created_at: string; definition: Graph }
export type Global = {
  name: string
  code: string
  active: boolean
  type: string
  value: string
  updated_at: string
}
export type Catalog = {
  unit?: string
  connections?: {
    id: string
    type: Kind
    name: string
    enabled: boolean
    active: boolean
    tested?: string
    result: string
    audit: Config[]
  }[]
  catalogs?: string[]
  flows: Flow[]
  globals: Global[]
  services: { id: string; nome: string }[]
  agents: { id: string; name: string }[]
  shifts: { id: string; name: string }[]
  registry: Record<Kind, { prefix: string; defaults: Config }>
}
export const types = Object.keys(components) as Kind[]
export const groupNames = ['Entrada', 'Ramificação', 'Ações', 'Integrações', 'Fim']
export const uid = () => crypto.randomUUID?.() || Math.random().toString(36).slice(2)
export const stamp = (value: string) =>
  new Date(value.replace(' ', 'T') + 'Z').toLocaleString('pt-BR', { dateStyle: 'short', timeStyle: 'short' })
export async function api(path = '', body?: unknown, method = body ? 'POST' : 'GET') {
  const file = body instanceof FormData
  const r = await fetch('/api/admin/flows' + path, {
    method,
    cache: 'no-store',
    headers: { Accept: 'application/json', ...(!file && body ? { 'Content-Type': 'application/json' } : {}) },
    body: file ? body : JSON.stringify(body),
  })
  const data = await r.json().catch(() => null)
  if (!r.ok || !data)
    throw new Error(
      r.status === 409
        ? 'Outra revisão foi salva. Baixe sua cópia antes de reabrir.'
        : String(
            Object.values(data?.errors ?? {}).flat()[0] ||
              data?.error ||
              data?.message ||
              'Falha ao acessar fluxos.',
          ),
    )
  return data
}
export function clean(g: Graph): Graph {
  const withoutEmpty = (item: Config) =>
    Object.fromEntries(Object.entries(item).filter(([, v]) => v !== '' && v != null))
  return {
    ...g,
    nodes: g.nodes.map((n) => ({
      ...n,
      config: withoutEmpty({
        ...n.config,
        details: n.config.details?.map(withoutEmpty),
        cards: n.config.cards?.map(withoutEmpty),
      }),
    })),
    edges: g.edges.map(({ label, ...e }) => (label ? { ...e, label } : e)),
  }
}
export const latest = async (id: string): Promise<Version> => (await api('/' + id + '/versions')).data[0]
export function download(name: string, g: Graph) {
  const a = document.createElement('a')
  a.href = URL.createObjectURL(
    new Blob([JSON.stringify({ schema: 'nexo.flow/1', name, definition: clean(g) }, null, 2)], {
      type: 'application/json',
    }),
  )
  a.download = name + '.json'
  a.click()
  setTimeout(() => URL.revokeObjectURL(a.href), 1000)
}
export const vars = (data: Catalog, g: Graph) =>
  Array.from(
    new Set(
      [
        'nome',
        'primeiro_nome',
        'empreendimento',
        'canal',
        'dia',
        'hora',
        'protocolo',
        'contato_codigo',
        'entrada',
        ...g.nodes.flatMap((n) => [
          n.config.statusVar,
          ...String(n.config.mapping || '')
            .split('\n')
            .map((s) => s.split('=')[1]?.trim()),
        ]),
        'tags',
        'servico',
        'categoria',
        ...data.globals.filter((x) => x.active).map((x) => x.name),
        ...g.nodes
          .filter((n) => ['set', 'ura', 'collect', 'dynamic', 'cards', 'internal', 'return'].includes(n.type))
          .flatMap((n) => [n.config.variable, ...(n.config.assignments ?? []).map((a: Config) => a.variable)]),
      ].filter(Boolean),
    ),
  )
export function ports(n: Step): Record<string, string> {
  const c = n.config
  switch (n.type) {
    case 'rest':
    case 'mysql':
    case 'sheets':
    case 'bot':
    case 'genesys':
    case 'morpheus':
    case 'collect':
    case 'cards':
      return { next: 'Sucesso', error: 'Erro', timeout: 'Tempo de espera' }
    case 'dynamic':
      return { next: 'Seleção', default: 'Padrão', error: 'Erro', timeout: 'Tempo de espera' }
    case 'advanced':
      return {
        ...Object.fromEntries(
          (c.rules || []).map((rule: string, i: number) => ['rule_' + (i + 1), i + 1 + ' · ' + rule]),
        ),
        else: 'Senão',
      }
    case 'file':
      return { next: 'Enviado', unsupported: 'Sem suporte', error: 'Erro' }
    case 'catalog':
      return { next: 'Catálogo', unsupported: 'Indisponível' }
    case 'internal':
    case 'return':
      return { next: 'Resultado', error: 'Erro' }
    case 'categorize':
    case 'group':
      return { next: 'Próximo' }
    case 'ura':
      return {
        ...Object.fromEntries(
          (c.options || []).map((o: string, i: number) => [
            'option_' + (i + 1),
            [o, c.details?.[i]?.description].filter(Boolean).join(' · '),
          ]),
        ),
        invalid: 'Inválido',
        timeout: 'Tempo de espera',
      }
    case 'hours':
      return { inside: 'Dentro', outside: 'Fora' }
    case 'decision':
      return {
        yes:
          [
            c.variable,
            ({ eq: '=', ne: '≠', gt: '>', lt: '<', gte: '≥', lte: '≤', contains: 'contém' } as Config)[c.operator],
            c.value,
          ]
            .filter(Boolean)
            .join(' ') || 'Opção',
        else: 'Padrão',
      }
    case 'start':
    case 'message':
    case 'set':
    case 'wait':
      return { next: 'Próximo' }
    default:
      return {}
  }
}
export function choice(i: number, description = ''): Detail {
  return { id: uid(), visible: true, description }
}
export function initial(k: Kind, data: Catalog): Config {
  const defaults = data.registry[k]?.defaults
  const extra: Partial<Record<Kind, Config>> = {
    rest: { mapping: 'results.0.email=correio' },
    mysql: { mapping: 'results.0.id=registro' },
    sheets: { mapping: 'results.0.email=correio' },
    bot: { mapping: 'intent=intencao\nmessage=resposta_bot' },
    morpheus: { mapping: 'text=resposta_ia' },
    genesys: { mapping: 'sessionId=sessao_externa' },
    collect: { variable: 'resposta', validation: 'email', timeout: 120, mask: 'hidden' },
    dynamic: {
      source: 'list',
      items: 'vendas|Vendas\nsuporte|Suporte',
      label: '{#CONT}',
      variable: 'selecao',
      timeout: 120,
    },
    advanced: { rules: ['{#entrada} == "1"'] },
    internal: { variable: 'resultado', action: 'days' },
    return: { variable: 'retorno', resultType: 'text' },
    group: { title: 'Etapa' },
    processEnd: { closing: 'queue' },
    cards: { variable: 'escolha', timeout: 120, cards: [{ text: '', buttons: [] }] },
    catalog: { catalog: data.catalogs?.[0] },
    ura: { options: ['1'], details: [choice(1)], timeout: 120, variable: 'opcao' },
    decision: { variable: 'entrada', operator: 'eq' },
    wait: { seconds: 0 },
    handoff: { service: data.services[0]?.id },
    message: { text: '' },
  }
  return { ...defaults, ...extra[k] }
}
export function model(n: string, data: Catalog): Graph {
  const nodes: Step[] = [],
    edges: Link[] = []
  const add = (id: string, type: Kind, x: number, y: number, config: Config = {}) =>
    nodes.push({ id, type, position: { x, y }, config: { ...initial(type, data), ...config } })
  const link = (source: string, target: string, source_port = 'next') =>
    edges.push({ id: uid(), source, target, source_port })
  add('start_1', 'start', 0, 150)
  if (n !== 'empty') {
    const labels =
      n === 'sales'
        ? ['Conhecer empreendimentos', 'Agendar uma visita']
        : n === 'support'
          ? ['Assistência técnica', 'Boletos e contratos']
          : ['Comercial', 'Relacionamento']
    add('ura_1', 'ura', 310, 100, {
      text:
        n === 'sales'
          ? 'Qual é o seu interesse?'
          : n === 'support'
            ? 'Qual assunto deseja resolver?'
            : 'Olá, {#primeiro_nome}! Como podemos ajudar?',
      options: ['1', '2'],
      details: labels.map((v, i) => choice(i, v)),
    })
    link('start_1', 'ura_1')
    const wants =
      n === 'sales'
        ? ['comercial', 'comercial']
        : n === 'support'
          ? ['cx', 'relacionamento']
          : ['comercial', 'relacionamento']
    wants.forEach((s, i) => {
      const id = 'svc_' + (i + 1)
      add(id, 'handoff', 730, 20 + i * 180, {
        service: data.services.find((a) => a.nome.toLowerCase().includes(s))?.id,
        message: 'Vou encaminhar você para {#servico}.',
      })
      link('ura_1', id, 'option_' + (i + 1))
    })
    add('msg_1', 'message', 730, 380, { text: 'Não entendi. Vou encaminhar para nossa equipe.' })
    add('end_1', 'end', 1060, 420)
    link('ura_1', 'msg_1', 'invalid')
    link('ura_1', 'end_1', 'timeout')
    link('msg_1', 'end_1')
  }
  return { nodes, edges, groups: [] }
}
