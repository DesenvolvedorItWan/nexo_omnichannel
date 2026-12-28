import { useEffect, useState } from 'react'
import {
  Plus,
  Eye,
  Pencil,
  Download,
  Zap,
  Archive,
  Copy,
  Workflow,
  FileText,
  Variable,
  Search,
  X,
} from 'lucide-react'
import {
  api,
  download,
  components,
  latest,
  model,
  stamp,
  clean,
  type Flow,
  type Catalog,
  type Global,
  type Version,
  type Graph,
} from './model'
import { Editor } from './Editor'
import './flows.css'
import { Connections } from './Connections'
import { Plug } from 'lucide-react'
export function Flows({ initial = 'list' }: { initial?: string }) {
  const [data, set] = useState<Catalog>(),
    [error, warn] = useState(''),
    [tab, show] = useState(initial),
    [q, query] = useState(''),
    [create, modal] = useState(false)
  const [editing, open] = useState<{ flow: Flow; version: Version; read: boolean; testing: boolean }>()
  const refresh = async () => {
    const response = await api()
    set(response)
    return response as Catalog
  }
  useEffect(() => {
    refresh().catch((e) => warn(e.message))
  }, [])
  async function run(fn: () => Promise<void>) {
    warn('')
    try {
      await fn()
    } catch (e) {
      warn((e as Error).message)
    }
  }
  async function enter(f: Flow, read = false, testing = false) {
    const version = await latest(f.id)
    if (version.definition.nodes.some((node) => !Object.prototype.hasOwnProperty.call(components, node.type)))
      throw new Error('Este fluxo contém um componente removido. Baixe o JSON e revise a definição antes de importar uma nova versão.')
    open({ flow: f, version, read, testing })
    modal(false)
  }
  if (editing && data)
    return (
      <Editor
        key={editing.flow.id}
        {...editing}
        data={data}
        close={() => {
          open(undefined)
          void run(async () => {
            await refresh()
          })
        }}
        go={(id) => void run(async () => enter(data.flows.find((f) => f.id === id)!, true))}
      />
    )
  return (
    <div className="fx fx-screen">
      <header>
        <h1><Workflow aria-hidden="true" />Fluxos</h1>
        {tab === 'list' && (
          <button className="fx-primary" onClick={() => modal(true)}>
            <Plus />
            Criar fluxo
          </button>
        )}
      </header>
      <nav>
        {[
          ['list', 'Meus fluxos', Workflow],
          ['connections', 'Conexões', Plug],
          ['globals', 'Variáveis globais', Variable],
          ['messages', 'Edição de mensagens', FileText],
        ].map(([id, label, Icon]: any) => (
          <button
            key={id}
            aria-pressed={tab === id}
            onClick={() => {
              warn('')
              show(id)
            }}
          >
            <Icon />
            {label}
          </button>
        ))}
      </nav>
      {error && !create && <div role="alert">{error}</div>}
      {!data ? (
        <p>Carregando…</p>
      ) : tab === 'connections' ? (
        <Connections data={data} refresh={refresh} />
      ) : tab === 'globals' ? (
        <Globals
          data={data}
          save={async (d) => {
            await api('/globals', d, 'PUT')
            await refresh()
          }}
        />
      ) : tab === 'messages' ? (
        <Texts data={data} />
      ) : (
        <>
          <div className="fx-search">
            <Search />
            <input placeholder="Buscar por código ou nome" value={q} onChange={(e) => query(e.target.value)} />
          </div>
          <table>
            <thead>
              <tr>
                {['Código', 'Nome', 'Ativo', 'Utilizado', 'Atualizado em', 'Ações'].map((a) => (
                  <th key={a}>{a}</th>
                ))}
              </tr>
            </thead>
            <tbody>
              {data.flows
                .filter((f) => (f.code + ' ' + f.name).toLowerCase().includes(q.toLowerCase()))
                .map((f) => {
                  const used = f.channels.length + ' canais · ' + f.sessions + ' sessões'
                  const ask = (op: string) =>
                    run(async () => {
                      if (
                        op !== 'activate' &&
                        !confirm(
                          (op === 'archive' ? 'Arquivar ' : 'Inativar ') +
                            f.name +
                            '? ' +
                            used +
                            '. ' +
                            f.channels.join(', ') +
                            '. Novas conversas dos canais vinculados irão para atendimento humano.',
                        )
                      )
                        return
                      await api('/' + f.id + '/' + op, {})
                      await refresh()
                    })
                  const button = (name: string, Icon: typeof Eye, fn: () => Promise<void>) => (
                    <button title={name} aria-label={name} onClick={() => void run(fn)}>
                      <Icon />
                    </button>
                  )
                  return (
                    <tr key={f.id}>
                      <td>{f.code}</td>
                      <td>
                        <b>{f.name}</b>
                        <small>{f.description}</small>
                      </td>
                      <td>
                        {f.current_version_id ? (
                          <button
                            className={f.active ? 'fx-on' : ''}
                            title={f.active ? 'Inativar' : 'Ativar'}
                            onClick={() => ask(f.active ? 'deactivate' : 'activate')}
                          >
                            {f.active ? 'Sim' : 'Não'}
                          </button>
                        ) : (
                          <small>Rascunho</small>
                        )}
                      </td>
                      <td title={f.channels.join(', ')}>{used}</td>
                      <td>{stamp(f.updated_at)}</td>
                      <td>
                        <div className="fx-actions">
                          {button('Visualizar', Eye, () => enter(f, true))}
                          {button('Editar', Pencil, () => enter(f))}
                          {button('Baixar JSON', Download, async () =>
                            download(f.name, (await latest(f.id)).definition),
                          )}
                          {button('Testar', Zap, () => enter(f, true, true))}
                          {button('Clonar', Copy, async () => {
                            const r = await api('/' + f.id + '/duplicate', {})
                            await enter((await refresh()).flows.find((x) => x.id === r.id)!)
                          })}
                          {button('Arquivar', Archive, () => ask('archive'))}
                        </div>
                      </td>
                    </tr>
                  )
                })}
            </tbody>
          </table>
          {!data.flows.length && (
            <div className="fx-empty">
              <Workflow size={44} />
              <h2>Crie seu primeiro fluxo</h2>
              <p>Comece com um modelo ou desenhe o atendimento do zero.</p>
            </div>
          )}
          {create && (
            <Create
              data={data}
              error={error}
              close={() => {
                modal(false)
                warn('')
              }}
              submit={(name, g, id) =>
                run(async () => {
                  const result = id
                    ? await api('/' + id + '/duplicate', {})
                    : await api('', { name, definition: g })
                  const f = (await refresh()).flows.find((f) => f.id === result.id)!
                  await enter(f)
                })
              }
            />
          )}
        </>
      )}
    </div>
  )
}

function Create({
  data,
  submit,
  close,
  error,
}: {
  data: Catalog
  submit: (name: string, g?: Graph, id?: string) => Promise<void>
  close: () => void
  error: string
}) {
  const [mode, choose] = useState('empty'),
    [msg, warn] = useState(''),
    [busy, lock] = useState(false)
  return (
    <div className="fx-overlay">
      <form
        role="dialog"
        className="fx-fields"
        onSubmit={async (e) => {
          e.preventDefault()
          lock(true)
          warn('')
          const fields = new FormData(e.currentTarget)
          try {
            let graph = model(mode, data)
            if (mode === 'import') {
              const file = fields.get('file') as File
              if (file.size > 2000000) throw Error('Limite de 2 MB.')
              const payload = JSON.parse(await file.text())
              if (payload?.schema !== 'nexo.flow/1' || !payload.definition)
                throw Error('Selecione um JSON NEXO versão 1.')
              graph = payload.definition
            }
            await submit(String(fields.get('name')), graph, fields.get('source') as string)
          } catch (ex) {
            warn((ex as Error).message)
          } finally {
            lock(false)
          }
        }}
      >
        <header>
          <h2>Novo fluxo</h2>
          <button type="button" onClick={close}>
            <X />
          </button>
        </header>
        <label>
          Começar com
          <select value={mode} onChange={(e) => choose(e.target.value)}>
            <option value="empty">Vazio</option>
            <optgroup label="Modelos">
              <option value="triage">Triagem simples</option>
              <option value="sales">Vendas imobiliárias</option>
              <option value="support">Suporte</option>
            </optgroup>
            <option value="import">Importar JSON</option>
            <option value="clone">Clonar existente</option>
          </select>
        </label>
        {mode === 'clone' ? (
          <label>
            Fluxo de origem
            <select required name="source">
              {data.flows.map((f) => (
                <option key={f.id} value={f.id}>
                  {f.name}
                </option>
              ))}
            </select>
          </label>
        ) : (
          <label>
            Nome do fluxo
            <input required maxLength={160} name="name" autoFocus />
          </label>
        )}
        {mode === 'import' && <input required type="file" name="file" accept=".json,application/json" />}
        {(error || msg) && <p role="alert">{msg || error}</p>}
        <button disabled={busy} className="fx-primary">
          Criar e editar
        </button>
      </form>
    </div>
  )
}

function Globals({ data, save }: { data: Catalog; save: (d: Partial<Global>) => Promise<void> }) {
  const [f, filter] = useState<Record<string, string>>({}),
    [item, set] = useState<Partial<Global>>(),
    [msg, warn] = useState('')
  const keys = ['code', 'name', 'value', 'active', 'updated_at', 'type']
  const labels = ['Código', 'Nome', 'Valor', 'Ativo', 'Data', 'Tipo']
  const names: Record<string, string> = { agent: 'Agente', flow: 'Fluxo', text: 'Texto' }
  const display = (v: Global, k: string) =>
    k === 'value'
      ? v.type === 'text'
        ? v.value
        : (v.type === 'agent' ? data.agents : data.flows).find((a) => a.id === v.value)?.name || 'Indisponível'
      : k === 'type'
        ? names[v.type]
        : k === 'active'
          ? v.active
            ? 'Sim'
            : 'Não'
          : k === 'updated_at'
            ? v.updated_at.slice(0, 10)
            : (v[k as keyof Global] as string)
  return (
    <>
      <div className="fx-row">
        <h2>Variáveis Globais Flow</h2>
        <button onClick={() => set({ type: 'text', active: true })}>
          <Plus />
          Nova variável
        </button>
      </div>
      <table>
        <thead>
          <tr>
            {keys.map((k, i) => (
              <th key={k}>
                <label>
                  {labels[i]}
                  <input
                    type={k === 'updated_at' ? 'date' : 'search'}
                    value={f[k] || ''}
                    onChange={(e) => filter({ ...f, [k]: e.target.value })}
                  />
                </label>
              </th>
            ))}
            <th />
          </tr>
        </thead>
        <tbody>
          {data.globals
            .filter((v) =>
              keys.every((k) =>
                display(v, k)
                  .toLowerCase()
                  .includes((f[k] || '').toLowerCase()),
              ),
            )
            .map((v) => (
              <tr key={v.code}>
                {keys.map((k) => (
                  <td key={k}>{display(v, k)}</td>
                ))}
                <td>
                  <button aria-label="Editar variável" onClick={() => set(v)}>
                    <Pencil />
                  </button>
                </td>
              </tr>
            ))}
        </tbody>
      </table>
      {item && (
        <div className="fx-overlay">
          <form
            role="dialog"
            className="fx-fields"
            onSubmit={async (e) => {
              e.preventDefault()
              try {
                await save(item)
                set(undefined)
                warn('')
              } catch (e) {
                warn((e as Error).message)
              }
            }}
          >
            <div className="fx-row">
              <b>Variável global</b>
              <button type="button" onClick={() => set(undefined)}>
                <X />
              </button>
            </div>
            <label>
              Nome
              <input
                readOnly={!!item.code}
                pattern="[A-Za-z][A-Za-z0-9_]{0,63}"
                required
                value={item.name || ''}
                onChange={(e) => set({ ...item, name: e.target.value })}
              />
            </label>
            <small>Comece por uma letra sem acento. Use letras, números e sublinhado.</small>
            <label>
              Tipo
              <select value={item.type} onChange={(e) => set({ ...item, type: e.target.value, value: '' })}>
                {Object.entries(names).map(([k, v]) => (
                  <option key={k} value={k}>
                    {v}
                  </option>
                ))}
              </select>
            </label>
            <label>
              Valor
              {item.type === 'text' ? (
                <input
                  required
                  value={item.value || ''}
                  onChange={(e) => set({ ...item, value: e.target.value })}
                />
              ) : (
                <select
                  required
                  value={item.value || ''}
                  onChange={(e) => set({ ...item, value: e.target.value })}
                >
                  <option value="">Selecione</option>
                  {(item.type === 'agent' ? data.agents : data.flows.filter((x) => x.active)).map((v) => (
                    <option key={v.id} value={v.id}>
                      {v.name}
                    </option>
                  ))}
                </select>
              )}
            </label>
            <label className="fx-check">
              <input
                type="checkbox"
                checked={!!item.active}
                onChange={(e) => set({ ...item, active: e.target.checked })}
              />
              Ativo
            </label>
            {msg && <p role="alert">{msg}</p>}
            <button className="fx-primary">Salvar</button>
          </form>
        </div>
      )}
    </>
  )
}
function Texts({ data }: { data: Catalog }) {
  const [id, pick] = useState(''),
    [v, load] = useState<Version>(),
    [q, search] = useState(''),
    [page, turn] = useState(0),
    [target, edit] = useState(''),
    [msg, tell] = useState('')
  useEffect(() => {
    let live = true
    load(undefined)
    turn(0)
    tell('')
    if (id)
      latest(id)
        .then((x) => {
          if (live) load(x)
        })
        .catch((e) => tell(e.message))
    return () => {
      live = false
    }
  }, [id])
  const all = v?.definition.nodes.filter((n) => ['message', 'ura', 'handoff'].includes(n.type)) || []
  const rows = all.filter((n) => (n.id + ' ' + JSON.stringify(n.config)).toLowerCase().includes(q.toLowerCase()))
  const chosen = all.find((n) => n.id === target)
  return (
    <>
      <div className="fx-row">
        <select aria-label="Escolher fluxo" value={id} onChange={(e) => pick(e.target.value)}>
          <option value="">Escolha o fluxo</option>
          {data.flows.map((f) => (
            <option key={f.id} value={f.id}>
              {f.name}
            </option>
          ))}
        </select>
        <input
          placeholder="Buscar ID ou texto"
          value={q}
          onChange={(e) => {
            search(e.target.value)
            turn(0)
          }}
        />
        <small>
          {rows.length} de {all.length} componentes
        </small>
      </div>
      {msg && !chosen && <p>{msg}</p>}
      <table>
        <thead>
          <tr>
            <th>ID</th>
            <th>Texto</th>
            <th>Conexões de entrada</th>
            <th />
          </tr>
        </thead>
        <tbody>
          {rows.slice(page * 10, page * 10 + 10).map((n) => (
            <tr key={n.id}>
              <td>{n.id}</td>
              <td>{n.config.text || n.config.message || n.config.hsm}</td>
              <td>{v?.definition.edges.filter((e) => e.target === n.id).length}</td>
              <td>
                <button
                  onClick={() => {
                    edit(n.id)
                    tell('')
                  }}
                >
                  Editar
                </button>
              </td>
            </tr>
          ))}
        </tbody>
      </table>
      <div className="fx-row">
        <button disabled={!page} onClick={() => turn(page - 1)}>
          Anterior
        </button>
        {page + 1}
        <button disabled={(page + 1) * 10 >= rows.length} onClick={() => turn(page + 1)}>
          Próxima
        </button>
      </div>
      {chosen && v && (
        <div className="fx-overlay">
          <form
            role="dialog"
            className="fx-fields"
            onSubmit={async (e) => {
              e.preventDefault()
              const config = { ...chosen.config, ...Object.fromEntries(new FormData(e.currentTarget)) }
              try {
                const definition = clean({
                  ...v.definition,
                  nodes: v.definition.nodes.map((n) => (n === chosen ? { ...n, config } : n)),
                })
                const result = await api('/' + id, { revision: v.version, definition }, 'PUT')
                load({ ...v, version: result.version, definition: result.definition })
                edit('')
                tell('Rascunho salvo. Publique o fluxo para aplicar.')
              } catch (err) {
                tell((err as Error).message)
              }
            }}
          >
            <header>
              <b>{target}</b>
              <button type="button" onClick={() => edit('')}>
                <X />
              </button>
            </header>
            {(chosen.type === 'handoff'
              ? ['message', 'away']
              : chosen.type === 'ura'
                ? ['title', 'text', 'alternate', 'footer']
                : ['text']
            ).map((a) => (
              <label key={a}>
                {
                  (
                    {
                      message: 'Transferência',
                      away: 'Fora de horário',
                      text: 'Mensagem',
                      title: 'Título',
                      footer: 'Rodapé',
                      alternate: 'Alternativa',
                    } as Record<string, string>
                  )[a]
                }
                <textarea name={a} defaultValue={chosen.config[a]} />
              </label>
            ))}
            {msg && <p role="alert">{msg}</p>}
            <button className="fx-primary">Salvar rascunho</button>
          </form>
        </div>
      )}
    </>
  )
}
