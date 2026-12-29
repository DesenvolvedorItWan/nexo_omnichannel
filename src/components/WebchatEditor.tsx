import { useState, useMemo, type FormEvent } from 'react'
import {
  Palette,
  MessageCircle,
  MessagesSquare,
  UserRound,
  Settings2,
  Code2,
  Copy,
  Check,
  Plus,
  Trash2,
  Monitor,
  Smartphone,
  RotateCcw,
  Save,
  Eye,
  House,
  Headset,
} from 'lucide-react'
import widget from '../../backend-laravel/resources/js/webchat.js?raw'
import './webchat-editor.css'

type Field = { key: string; label: string; required: boolean }
type Page = { path: string; project: string }
const initial = {
  title: 'Atendimento',
  welcome: 'Olá! Como podemos ajudar?',
  label: 'Fale conosco',
  color: '#00694e',
  background: '#f1f6f5',
  font: 'system',
  radius: 18,
  width: 382,
  logo: '',
  avatar: '',
  shape: 'circle',
  position: 'right',
  icon: 'chat',
  size: 56,
  offset: 16,
  animation: true,
  banner: '',
  privacy: '',
  shortcuts: [] as string[],
  fields: [{ key: 'name', label: 'Seu nome', required: false }] as Field[],
  track: false,
  pages: [] as Page[],
  session: 'tab',
  delay: null as number | null,
  attachments: true,
  notify: false,
  shift: '',
  offline: 'Estamos fora do horário. Deixe sua mensagem para nossa equipe.',
  origins: [] as string[],
}
export type Widget = typeof initial
type Item = { id: string; name: string }
type Props = {
  row?: {
    id: string
    name: string
    ref?: string
    active: boolean
    survey: boolean
    service: string
    flow_id?: string | null
    widget?: Widget
  }
  unit: string
  services: { id: string; nome: string }[]
  flows: Item[]
  shifts: Item[]
  onSave: (data: Record<string, unknown>) => Promise<void>
}
const tabs = [
  ['Aparência', Palette],
  ['Botão', MessageCircle],
  ['Início', MessagesSquare],
  ['Visitante', UserRound],
  ['Comportamento', Settings2],
  ['Instalação', Code2],
] as const
const labels: Record<string, string> = {
  name: 'Nome',
  email: 'E-mail',
  phone: 'Telefone',
  project: 'Empreendimento',
  extra1: 'Campo 1',
  extra2: 'Campo 2',
  extra3: 'Campo 3',
  extra4: 'Campo 4',
}
function preview(config: Widget, previewOpen: boolean, working: boolean, previewPath: string) {
  const data = JSON.stringify({ ...config, working, previewPath, previewOpen })
    .replaceAll('&', '&amp;')
    .replaceAll('"', '&quot;')
    .replaceAll('<', '&lt;')
  return (
    '<!doctype html><html lang="pt-BR"><meta charset="utf-8"><meta name="referrer" content="no-referrer"><meta http-equiv="Content-Security-Policy" content="connect-src \'none\';object-src \'none\';form-action \'none\';img-src https:"><body style="margin:0;background:linear-gradient(145deg,#e3f2eb,#f8faf9);font:14px system-ui;color:#67867d"><div style="padding:24px"><div style="height:12px;background:#c3dcd4;width:33%;border-radius:6px"></div><div style="border-radius:16px;height:146px;background:#d4e7e1;margin:24px 0"></div><div style="height:10px;background:#cbdfda;width:65%;border-radius:7px"></div></div><script data-unit="preview" data-channel="mock" data-preview="' +
    data +
    '">' +
    widget +
    '</script></body></html>'
  )
}
export function WebchatEditor({ row, unit, services, flows, shifts, onSave }: Props) {
  const [config, set] = useState<Widget>(
    () =>
      Object.fromEntries(
        Object.entries(row ? initial : { ...initial, animation: false, attachments: false }).map(([k, v]) => [k, row?.widget?.[k as keyof Widget] ?? v]),
      ) as Widget,
  )
  const [name, setName] = useState(row?.name || ''),
    [ref, setRef] = useState(row?.ref?.replace(/\/$/, '') || '')
  const [active, enable] = useState(row?.active === true),
    [survey, ask] = useState(row?.survey === true)
  const [flow, setFlow] = useState(row?.flow_id || ''),
    [service, setService] = useState(row?.service || '')
  const [direct, route] = useState(!flow),
    [tab, select] = useState(0),
    [expanded, expand] = useState(true)
  const [working, hours] = useState(true),
    [mobile, phone] = useState(false),
    [page, choose] = useState(0)
  const [busy, lock] = useState(false),
    [error, warn] = useState(''),
    [copied, copy] = useState(false)
  const put = (patch: Partial<Widget>) => set((old) => ({ ...old, ...patch }))
  const source = useMemo(
    () => preview(config, expanded, working, config.pages[page]?.path || '/'),
    [config, expanded, working, page],
  )
  const snippet = row
    ? '<script defer src="' +
      location.origin +
      '/nexo/chat.js" data-widget="' +
      unit +
      '.' +
      row.id +
      '"></script>'
    : ''
  const toggle = (label: string, value: boolean, change: (value: boolean) => void) => (
    <button
      type="button"
      className="wc-switch"
      role="switch"
      aria-checked={value}
      onClick={() => change(!value)}
    >
      {label}
      <span />
    </button>
  )
  const range = (key: 'width' | 'radius' | 'size' | 'offset', label: string, min: number, max: number) => (
    <label>
      {label} · {config[key]} px
      <input
        type="range"
        min={min}
        max={max}
        value={config[key]}
        onChange={(e) => put({ [key]: +e.target.value })}
      />
    </label>
  )
  const text = (
    key: 'label' | 'title' | 'avatar' | 'logo' | 'banner' | 'privacy',
    label: string,
    max = 500,
  ) => (
    <label>
      {label}
      <input
        maxLength={max}
        value={config[key]}
        placeholder={max === 500 ? 'https://…' : ''}
        onChange={(e) => put({ [key]: e.target.value })}
      />
    </label>
  )
  const go = (n: number) => {
    select(n)
    expand(n !== 1)
    warn('')
  }
  function fail(n: number, message: string) {
    go(n)
    warn(message)
  }
  async function submit(e: FormEvent) {
    e.preventDefault()
    if (name.trim().length < 2) return fail(0, 'Informe o nome do canal.')
    if (!config.title.trim()) return fail(0, 'Informe o título da conversa.')
    if ([config.logo, config.avatar].some((u) => u && !/^https:\/\/[^?#@\s]+$/.test(u)))
      return fail(0, 'Use imagens HTTPS públicas sem parâmetros.')
    if (
      config.shortcuts.some((x) => !x.trim()) ||
      new Set(config.shortcuts).size !== config.shortcuts.length ||
      config.pages.some((x) => !x.project.trim() || !x.path.startsWith('/')) ||
      new Set(config.pages.map((p) => p.path)).size !== config.pages.length
    )
      return fail(2, 'Confira os atalhos e caminhos. Evite itens vazios ou duplicados.')
    if (config.fields.some((x) => !x.label.trim())) return fail(3, 'Dê um nome aos campos do formulário.')
    if (direct ? !services.some((s) => s.id === service) : !flows.some((f) => f.id === flow))
      return fail(4, 'Escolha um serviço ou fluxo publicado.')
    if (![ref, ...config.origins].every((u) => /^https:\/\/[a-z0-9.-]+(:\d{1,5})?$/i.test(u)))
      return fail(5, 'Informe as origens HTTPS sem caminho. Exemplo: https://www.empresa.com.br')
    lock(true)
    try {
      await onSave({
        name,
        ref,
        active,
        survey,
        service: direct ? service : '',
        flow_id: direct ? '' : flow,
        destination: direct ? 'service' : 'flow',
        widget: config,
      })
    } finally {
      lock(false)
    }
  }
  return (
    <form className="wc-editor" onSubmit={submit} noValidate>
      <div className="wc-top">
        <strong>{name || 'Novo Webchat'}</strong>
        <button type="submit" disabled={busy}>
          <Save size={16} />
          {busy ? 'Salvando…' : 'Salvar canal'}
        </button>
      </div>
      <nav aria-label="Personalizar Webchat">
        {tabs.map(([title, Icon], i) => (
          <button type="button" key={title} aria-pressed={i === tab} onClick={() => go(i)}>
            <Icon size={16} />
            {title}
          </button>
        ))}
      </nav>
      {error && <div role="alert">{error}</div>}
      <div className="wc-columns">
        <div className="wc-settings">
          {tab === 0 && (
            <>
              <h3>Identidade do canal</h3>
              <label>
                Nome interno
                <input
                  value={name}
                  maxLength={60}
                  onChange={(e) => setName(e.target.value)}
                  placeholder="Site institucional"
                />
              </label>
              {text('title', 'Título da conversa', 56)}
              <div className="wc-pair">
                {(['color', 'background'] as const).map((key, i) => (
                  <label key={key}>
                    {i ? 'Fundo' : 'Marca'}
                    <span className="wc-color">
                      <input
                        type="color"
                        value={config[key]}
                        onChange={(e) => put({ [key]: e.target.value })}
                      />
                      {config[key]}
                    </span>
                  </label>
                ))}
              </div>
              {text('logo', 'Logo no cabeçalho')}
              {text('avatar', 'Avatar de boas-vindas')}
              <label>
                Tipografia
                <select value={config.font} onChange={(e) => put({ font: e.target.value })}>
                  <option value="system">Sistema</option>
                  <option value="rounded">Trebuchet</option>
                  <option value="serif">Georgia</option>
                </select>
              </label>
              {range('width', 'Largura', 320, 480)}
              {range('radius', 'Cantos', 0, 32)}
            </>
          )}
          {tab === 1 && (
            <>
              <h3>Botão flutuante</h3>
              <div className="wc-options">
                {(
                  [
                    ['chat', MessagesSquare, 'Conversa'],
                    ['home', House, 'Casa'],
                    ['headset', Headset, 'Atendimento'],
                  ] as const
                ).map(([icon, Icon, label]) => (
                  <button
                    type="button"
                    key={icon}
                    title={label}
                    aria-label={label}
                    aria-pressed={config.icon === icon}
                    onClick={() => put({ icon })}
                  >
                    <Icon size={22} />
                  </button>
                ))}
              </div>
              <label>
                Formato
                <select value={config.shape} onChange={(e) => put({ shape: e.target.value })}>
                  <option value="circle">Circular</option>
                  <option value="square">Quadrado</option>
                  <option value="pill">Ícone com texto</option>
                </select>
              </label>
              {config.shape === 'pill' && text('label', 'Texto do botão', 40)}
              <label>
                Posição
                <select value={config.position} onChange={(e) => put({ position: e.target.value })}>
                  <option value="left">Inferior esquerdo</option>
                  <option value="right">Inferior direito</option>
                </select>
              </label>
              {range('size', 'Tamanho', 44, 80)}
              {range('offset', 'Distância da borda', 8, 56)}
              {toggle('Animar entrada', config.animation, (animation) => put({ animation }))}
            </>
          )}
          {tab === 2 && (
            <>
              <h3>Primeira impressão</h3>
              {text('banner', 'Chamada de destaque', 160)}
              <label>
                Boas-vindas
                <textarea
                  rows={3}
                  maxLength={320}
                  value={config.welcome}
                  onChange={(e) => put({ welcome: e.target.value })}
                />
              </label>
              <small>Use {'{empreendimento}'} para inserir o nome associado à página.</small>
              <h3>Atalhos de conversa</h3>
              {config.shortcuts.map((v, i) => (
                <div className="wc-line" key={i}>
                  <input
                    aria-label={'Atalho ' + (i + 1)}
                    maxLength={80}
                    value={v}
                    onChange={(e) =>
                      put({ shortcuts: config.shortcuts.map((x, j) => (i === j ? e.target.value : x)) })
                    }
                  />
                  <button
                    type="button"
                    aria-label="Excluir atalho"
                    onClick={() => put({ shortcuts: config.shortcuts.filter((_, j) => i !== j) })}
                  >
                    <Trash2 size={15} />
                  </button>
                </div>
              ))}
              <button
                disabled={config.shortcuts.length >= 8}
                type="button"
                onClick={() => put({ shortcuts: [...config.shortcuts, ''] })}
              >
                <Plus size={16} />
                Novo atalho
              </button>
              <small>
                Cada atalho envia o texto escolhido ao destino do canal. Use as opções do seu fluxo.
              </small>
              <h3>Empreendimentos por página</h3>
              {config.pages.map((v, i) => (
                <div className="wc-rule" key={i}>
                  <input
                    placeholder="/empreendimentos/verdant"
                    aria-label="Caminho exato"
                    maxLength={250}
                    value={v.path}
                    onChange={(e) =>
                      put({
                        pages: config.pages.map((x, j) => (i === j ? { ...x, path: e.target.value } : x)),
                      })
                    }
                  />
                  <div className="wc-line">
                    <input
                      aria-label="Empreendimento da página"
                      placeholder="Torre Verdant"
                      maxLength={90}
                      value={v.project}
                      onChange={(e) =>
                        put({
                          pages: config.pages.map((x, j) =>
                            i === j ? { ...x, project: e.target.value } : x,
                          ),
                        })
                      }
                    />
                    <button
                      type="button"
                      aria-label="Excluir página"
                      onClick={() => put({ pages: config.pages.filter((_, j) => i !== j) })}
                    >
                      <Trash2 size={15} />
                    </button>
                  </div>
                </div>
              ))}
              <button
                disabled={config.pages.length >= 30}
                type="button"
                onClick={() => {
                  choose(config.pages.length)
                  put({ pages: [...config.pages, { path: '/', project: '' }] })
                }}
              >
                <Plus size={16} />
                Vincular página
              </button>
            </>
          )}
          {tab === 3 && (
            <>
              <h3>Pré-atendimento</h3>
              <small>Os campos aparecem antes da primeira mensagem da sessão.</small>
              {config.fields.map((f, i) => (
                <div key={f.key} className="wc-rule">
                  <small>{labels[f.key]}</small>
                  <div className="wc-line">
                    <input
                      aria-label={'Rótulo ' + labels[f.key]}
                      value={f.label}
                      maxLength={50}
                      onChange={(e) =>
                        put({
                          fields: config.fields.map((v, j) =>
                            i === j ? { ...v, label: e.target.value } : v,
                          ),
                        })
                      }
                    />
                    <button
                      type="button"
                      aria-label={'Remover ' + labels[f.key]}
                      onClick={() => put({ fields: config.fields.filter((_, j) => j !== i) })}
                    >
                      <Trash2 size={15} />
                    </button>
                  </div>
                  {toggle('Obrigatório', f.required, (required) =>
                    put({ fields: config.fields.map((v, j) => (i === j ? { ...v, required } : v)) }),
                  )}
                </div>
              ))}
              <label>
                Adicionar campo
                <select
                  value=""
                  onChange={(e) =>
                    put({
                      fields: [
                        ...config.fields,
                        { key: e.target.value, label: labels[e.target.value], required: false },
                      ],
                    })
                  }
                >
                  <option value="" disabled>
                    Escolha o campo
                  </option>
                  {Object.entries(labels)
                    .filter(([key]) => !config.fields.some((f) => f.key === key))
                    .map(([key, label]) => (
                      <option key={key} value={key}>
                        {label}
                      </option>
                    ))}
                </select>
              </label>
              {text('privacy', 'Aviso de privacidade', 200)}
              {toggle('Registrar página e UTMs', config.track, (track) => put({ track }))}
              <small>
                Informe ao visitante quais dados serão coletados. Não solicite senhas ou documentos.
              </small>
            </>
          )}
          {tab === 4 && (
            <>
              <h3>Atendimento</h3>
              {toggle('Canal ativo', active, enable)}
              <label>
                Destino
                <select
                  value={direct ? 'service' : 'flow'}
                  onChange={(e) => route(e.target.value === 'service')}
                >
                  <option value="service">Serviço</option>
                  <option value="flow">Fluxo publicado</option>
                </select>
              </label>
              {direct ? (
                <label>
                  Serviço
                  <select value={service} onChange={(e) => setService(e.target.value)}>
                    <option value="">Selecione</option>
                    {services.map((s) => (
                      <option key={s.id} value={s.id}>
                        {s.nome}
                      </option>
                    ))}
                  </select>
                </label>
              ) : (
                <label>
                  Fluxo
                  <select value={flow} onChange={(e) => setFlow(e.target.value)}>
                    <option value="">Selecione</option>
                    {flows.map((f) => (
                      <option key={f.id} value={f.id}>
                        {f.name}
                      </option>
                    ))}
                  </select>
                </label>
              )}
              <label>
                Horário da saudação
                <select value={config.shift} onChange={(e) => put({ shift: e.target.value })}>
                  <option value="">Padrão da unidade</option>
                  {shifts.map((s) => (
                    <option value={s.id} key={s.id}>
                      {s.name}
                    </option>
                  ))}
                </select>
              </label>
              <label>
                Fora do expediente
                <textarea
                  value={config.offline}
                  maxLength={240}
                  onChange={(e) => put({ offline: e.target.value })}
                />
              </label>
              <small>A distribuição segue o horário do serviço.</small>
              {toggle('Pesquisa do serviço', survey, ask)}
              {toggle('Permitir anexos', config.attachments, (attachments) => put({ attachments }))}
              {toggle('Som ao receber sem foco', config.notify, (notify) => put({ notify }))}
              {toggle('Abrir automaticamente', config.delay != null, (v) => put({ delay: v ? 10 : null }))}
              {config.delay != null && (
                <label>
                  Após quantos segundos
                  <input
                    type="number"
                    min={0}
                    max={300}
                    value={config.delay}
                    onChange={(e) => put({ delay: Math.max(0, Math.min(300, +e.target.value)) })}
                  />
                </label>
              )}
              <label>
                Manter conversa
                <select value={config.session} onChange={(e) => put({ session: e.target.value })}>
                  <option value="tab">Nesta aba · até 24 h</option>
                  <option value="local">Neste navegador · até 24 h</option>
                </select>
              </label>
            </>
          )}
          {tab === 5 && (
            <>
              <h3>Sites autorizados</h3>
              <label>
                Origem principal
                <input
                  type="url"
                  value={ref}
                  placeholder="https://www.empresa.com.br"
                  onChange={(e) => setRef(e.target.value.trim().replace(/\/$/, '').toLowerCase())}
                />
              </label>
              {config.origins.map((o, i) => (
                <div key={i} className="wc-line">
                  <input
                    aria-label="Outra origem"
                    value={o}
                    onChange={(e) =>
                      put({
                        origins: config.origins.map((x, j) =>
                          i === j ? e.target.value.trim().toLowerCase() : x,
                        ),
                      })
                    }
                  />
                  <button
                    type="button"
                    aria-label="Excluir origem"
                    onClick={() => put({ origins: config.origins.filter((_, j) => i !== j) })}
                  >
                    <Trash2 size={15} />
                  </button>
                </div>
              ))}
              <button
                type="button"
                disabled={config.origins.length >= 10}
                onClick={() => put({ origins: [...config.origins, ''] })}
              >
                <Plus size={15} />
                Adicionar domínio
              </button>
              <h3>Instalação no site</h3>
              {snippet ? (
                <>
                  <small>
                    Cole uma vez antes de &lt;/body&gt;. As alterações salvas entram na próxima carga da
                    página.
                  </small>
                  <code>{snippet}</code>
                  <button
                    type="button"
                    onClick={async () => {
                      try {
                        await navigator.clipboard.writeText(snippet)
                        copy(true)
                      } catch {
                        warn('Selecione e copie o código acima.')
                      }
                    }}
                  >
                    {copied ? <Check size={16} /> : <Copy size={16} />}
                    {copied ? 'Copiado' : 'Copiar código'}
                  </button>
                  {location.protocol !== 'https:' && (
                    <small>Ambiente local. Gere o código no NEXO hospedado em HTTPS antes de publicar.</small>
                  )}
                  {!row?.active && <small>Ative o canal para exibir o botão.</small>}
                </>
              ) : (
                <small>Salve o canal para gerar o código de instalação.</small>
              )}
              <button
                type="button"
                onClick={() => {
                  expand(true)
                  hours(true)
                }}
              >
                <Eye size={15} />
                Simular atendimento
              </button>
            </>
          )}
        </div>
        <div className="wc-preview">
          <div className="wc-tools">
            <b>Prévia</b>
            <button type="button" aria-label="Computador" aria-pressed={!mobile} onClick={() => phone(false)}>
              <Monitor size={16} />
            </button>
            <button type="button" aria-label="Celular" aria-pressed={mobile} onClick={() => phone(true)}>
              <Smartphone size={16} />
            </button>
            <button
              type="button"
              aria-label="Reiniciar prévia"
              onClick={() => {
                const f = document.querySelector<HTMLIFrameElement>('.wc-preview iframe')
                if (f) f.srcdoc = source
              }}
            >
              <RotateCcw size={15} />
            </button>
          </div>
          <div className="wc-line">
            <select
              aria-label="Simular expediente"
              value={working ? 'on' : 'off'}
              onChange={(e) => hours(e.target.value === 'on')}
            >
              <option value="on">Em horário</option>
              <option value="off">Fora do horário</option>
            </select>
            {config.pages.length > 0 && (
              <select aria-label="Simular página" value={page} onChange={(e) => choose(+e.target.value)}>
                {config.pages.map((p, i) => (
                  <option key={i} value={i}>
                    {p.project || p.path}
                  </option>
                ))}
              </select>
            )}
          </div>
          <iframe
            title="Simulador do Webchat"
            sandbox="allow-scripts allow-forms"
            style={{ maxWidth: mobile ? 360 : '100%' }}
            srcDoc={source}
          />
          <small>Simulação local · sem envio a clientes</small>
        </div>
      </div>
    </form>
  )
}
