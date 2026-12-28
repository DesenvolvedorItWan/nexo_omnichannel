import { useState, useEffect, useRef } from 'react'
import { Tile } from './BlockKit'
import { ReactFlowProvider, useReactFlow } from '@xyflow/react'
import {
  ArrowLeft,
  Save,
  Undo2,
  Redo2,
  Copy,
  Clipboard,
  Scissors,
  CopyPlus,
  Trash2,
  Group as GroupIcon,
  Ungroup,
  Lock,
  Unlock,
  Zap,
  UploadCloud,
  Download,
  History,
  X,
  Focus,
  StickyNote,
  Workflow,
  SlidersHorizontal,
  CircleDashed,
  CheckCircle2,
  MousePointer2,
  Cable,
  Search,
} from 'lucide-react'
import {
  api,
  clean,
  download,
  ports,
  components,
  initial,
  uid,
  stamp,
  type Catalog,
  type Kind,
  type Graph,
  type Flow,
  type Version,
  type Step,
  type Point,
  type Config,
  type Group,
} from './model'
import { Properties } from './Properties'
import { Canvas, box } from './Canvas'
type Props = {
  data: Catalog
  flow: Flow
  version: Version
  read: boolean
  testing: boolean
  close: () => void
  go: (id: string) => void
}
export function Editor(props: Props) {
  return (
    <ReactFlowProvider>
      <Workspace {...props} />
    </ReactFlowProvider>
  )
}
function Workspace({ data, flow, version, read, testing, close, go }: Props) {
  const canvas = useReactFlow()
  const [g, set] = useState(version.definition),
    [ids, select] = useState<string[]>(
      read ? [version.definition.nodes.find((n) => n.type === 'start')!.id] : [],
    ),
    [edge, link] = useState(''),
    [error, warn] = useState('')
  const [sim, simulate] = useState(testing),
    [history, showHistory] = useState(false),
    [freeze, lock] = useState(false)
  const [name, rename] = useState(flow.name),
    [revision, rev] = useState(version.version),
    [saved, status] = useState('Salvo'),
    [busy, saving] = useState(false)
  const undo = useRef<Graph[]>([]),
    redo = useRef<Graph[]>([]),
    clip = useRef<Graph | undefined>(undefined),
    limit = useRef({ ...g.counters })
  const baseline = useRef(JSON.stringify([name, g])),
    dirty = baseline.current !== JSON.stringify([name, g])
  const [compact, compactView] = useState(version.definition.nodes.length > 1)
  const locked = read || freeze,
    base = '/' + flow.id
  const node = g.nodes.find((n) => n.id === ids[0]),
    group = g.groups.find((f) => f.id === ids[0])
  const e = g.edges.find((a) => a.id === edge),
    source = g.nodes.find((n) => n.id === e?.source)
  const pick = (a: string[]) => {
    select((old) => (old.join('|') === a.join('|') ? old : a))
    link('')
  }
  const destination = g.nodes.find((n) => n.id === e?.target)
  const selectEdge = (id: string) => {
    link(id)
    select((old) => (old.length ? [] : old))
  }
  function edit(next: Graph) {
    if (locked || JSON.stringify(next) === JSON.stringify(g)) return
    undo.current.push(g)
    if (undo.current.length > 80) undo.current.shift()
    redo.current = []
    set(next)
    warn('')
    status('Alterações pendentes')
  }
  function travel(back: boolean) {
    const prev = (back ? undo : redo).current.pop()
    if (!prev || locked) return
    ;(back ? redo : undo).current.push(g)
    set(prev)
    pick([])
    warn('')
    status('Revisado')
  }
  const next = (type: Kind) => {
    const prefix = data.registry[type].prefix,
      counts = limit.current
    counts[prefix] =
      Math.max(
        counts[prefix] || 0,
        ...g.nodes.map((n) => (n.type === type ? Number(n.id.split('_')[1]) || 0 : 0)),
      ) + 1
    return prefix + '_' + counts[prefix]
  }
  function add(kind: Kind, position: Point) {
    const id = next(kind)
    edit({ ...g, nodes: [...g.nodes, { id, type: kind, position, config: initial(kind, data) }] })
    pick([id])
  }
  const affected = g.nodes
    .filter((n) => ids.includes(n.id) || ids.includes(n.group_id || ''))
    .filter((n) => n.type !== 'start')
  function copy() {
    const has = (id: string) => affected.some((n) => n.id === id)
    if (affected.length)
      clip.current = structuredClone({
        nodes: affected,
        edges: g.edges.filter((a) => has(a.source) && has(a.target)),
        groups: g.groups.filter((f) => f.node_ids.length && f.node_ids.every(has)),
      })
  }
  function paste() {
    if (!clip.current || locked) return
    const batch = structuredClone(clip.current)
    const offset = (p: Point) => ({ x: p.x + 50, y: p.y + 80 })
    const map = new Map(batch.nodes.map((n) => [n.id, next(n.type)]))
    const groups = batch.groups.map((f) => ({
      ...f,
      id: uid(),
      node_ids: f.node_ids.map((id) => map.get(id)!),
      ...offset(box(f, batch)),
    }))
    const nodes = batch.nodes.map((n) => {
      const id = map.get(n.id)!
      if (n.type === 'redirect' && map.has(n.config.node_id)) n.config.node_id = map.get(n.config.node_id)
      if (n.config.details) n.config.details = n.config.details.map((d: Config) => ({ ...d, id: uid() }))
      return {
        ...n,
        id,
        group_id: groups.find((f) => f.node_ids.includes(id))?.id,
        position: offset(n.position),
      }
    })
    const edges = batch.edges.map((a) => ({
      ...a,
      id: uid(),
      source: map.get(a.source)!,
      target: map.get(a.target)!,
    }))
    edit({
      ...g,
      nodes: [...g.nodes, ...nodes],
      edges: [...g.edges, ...edges],
      groups: [...g.groups, ...groups],
    })
    clip.current = structuredClone({ nodes, edges, groups })
    pick(nodes.map((n) => n.id))
  }
  function remove() {
    const cut = affected
      .filter((n) => !n.locked && !g.groups.find((f) => f.id === n.group_id)?.locked)
      .map((n) => n.id)
    if (g.nodes.some((n) => n.type === 'redirect' && cut.includes(n.config.node_id) && !cut.includes(n.id))) {
      warn('Altere o redirecionamento antes de excluir o bloco de destino.')
      return
    }
    const groups = g.groups
      .filter((f) => !ids.includes(f.id) || f.locked)
      .map((f) => ({ ...f, node_ids: f.node_ids.filter((id) => !cut.includes(id)) }))
      .filter((f) => f.node_ids.length || f.note)
    edit({
      ...g,
      nodes: g.nodes
        .filter((n) => !cut.includes(n.id))
        .map((n) => ({ ...n, group_id: groups.find((f) => f.node_ids.includes(n.id))?.id })),
      groups,
      edges: g.edges.filter((a) => a.id !== edge && !cut.includes(a.source) && !cut.includes(a.target)),
    })
    pick([])
  }
  function note() {
    const id = 'note_' + uid(),
      pos = canvas.screenToFlowPosition({ x: innerWidth / 2 - 130, y: innerHeight / 2 - 60 })
    edit({
      ...g,
      groups: [
        ...g.groups,
        { id, title: 'Anotação', note: 'Escreva sua nota', node_ids: [], ...pos, width: 245, height: 150 },
      ],
    })
    pick([id])
  }
  function groupNodes() {
    const items = g.nodes.filter((n) => ids.includes(n.id) && !n.group_id && !n.locked)
    if (!items.length) return
    const id = 'grp_' + uid(),
      f = { id, title: 'Caixa ' + (g.groups.length + 1), node_ids: items.map((n) => n.id) }
    edit({
      ...g,
      nodes: g.nodes.map((n) => (items.includes(n) ? { ...n, group_id: id } : n)),
      groups: [...g.groups, { ...f, ...box(f, g) }],
    })
    pick([id])
  }
  function patchGroup(v: Partial<Group>) {
    edit({ ...g, groups: g.groups.map((f) => (f === group ? { ...f, ...v } : f)) })
  }
  function split() {
    const id = group?.id || node?.group_id
    edit({
      ...g,
      groups: g.groups.filter((f) => f.id !== id),
      nodes: g.nodes.map((n) => (n.group_id === id ? { ...n, group_id: undefined } : n)),
    })
    pick([])
  }
  function apply(config: Config, remove?: number) {
    if (!node) return
    const edges =
      remove === undefined
        ? g.edges.filter(
            (a) =>
              a.source !== node.id ||
              !a.source_port.startsWith('rule_') ||
              Number(a.source_port.slice(5)) <= config.rules?.length,
          )
        : g.edges.flatMap((a) => {
            if (a.source !== node.id || !a.source_port.startsWith('option_')) return [a]
            const i = Number(a.source_port.slice(7))
            return i === remove + 1 ? [] : [i > remove + 1 ? { ...a, source_port: 'option_' + (i - 1) } : a]
          })
    edit({ ...g, edges, nodes: g.nodes.map((n) => (n === node ? { ...n, config } : n)) })
  }
  async function save(publish = false, restore?: string) {
    if (busy || read) return
    saving(true)
    warn('')
    status('Salvando…')
    try {
      const payload = clean(g)
      if (publish) await api('/validate', { definition: payload })
      const result = await api(
        base + (publish ? '/publish' : ''),
        { name, revision, ...(restore ? { restore } : { definition: payload }) },
        publish ? 'POST' : 'PUT',
      )
      rev(result.version)
      baseline.current = JSON.stringify([name, restore ? result.definition : g])
      if (restore) {
        set(result.definition)
        pick([])
        showHistory(false)
        undo.current = []
        redo.current = []
        limit.current = result.definition.counters
      }
      status(publish ? 'Publicado' : restore ? 'Restaurado como rascunho' : 'Salvo')
    } catch (err) {
      warn((err as Error).message)
      status('Não salvo')
    } finally {
      saving(false)
    }
  }
  useEffect(() => {
    if (!dirty || busy || read || error) return
    const timer = setTimeout(() => void save(), 1400)
    return () => clearTimeout(timer)
  }, [g, name, busy, dirty, error])
  function leave(fn: () => void) {
    if (!dirty || confirm('Descartar as alterações ainda não salvas?')) fn()
  }
  useEffect(() => {
    const before = (ev: BeforeUnloadEvent) => {
      if (dirty) ev.preventDefault()
    }
    const keys = (ev: KeyboardEvent) => {
      if (locked || (ev.target as HTMLElement)?.closest('input,textarea,select,[contenteditable]')) return
      const acts: Record<string, () => void> = {
        d: () => {
          if (affected.length) {
            copy()
            paste()
          }
        },
        c: copy,
        x: () => {
          copy()
          remove()
        },
        v: paste,
        z: () => travel(!ev.shiftKey),
        y: () => travel(false),
        s: () => void save(),
        g: groupNodes,
      }
      const act = ev.ctrlKey || ev.metaKey ? acts[ev.key.toLowerCase()] : ev.key === 'Delete' ? remove : null
      if (act) {
        ev.preventDefault()
        act()
      }
    }
    window.addEventListener('beforeunload', before)
    window.addEventListener('keydown', keys)
    return () => {
      window.removeEventListener('beforeunload', before)
      window.removeEventListener('keydown', keys)
    }
  })
  const tool = (name: string, Icon: typeof Save, fn: () => void, disabled = false) => (
    <button disabled={disabled} title={name} aria-label={name} onClick={fn}>
      <Icon />
    </button>
  )
  const connected = new Set(g.edges.map((edge) => edge.source + ':' + edge.source_port))
  const pending = g.nodes.flatMap((n) => {
    if (n.type === 'redirect' && !n.config.variable && !n.config.flow_id && !n.config.node_id)
      return [{ n, port: 'jump', label: 'Escolher destino' }]
    return Object.entries(ports(n))
      .filter(([port]) => !connected.has(n.id + ':' + port))
      .map(([port, label]) => ({ n, port, label }))
  })
  const inspect = (n: Step) => {
    const frame = g.groups.find((f) => f.id === n.group_id && f.collapsed)
    const id = frame?.id || n.id
    pick([id])
    void canvas.fitView({ nodes: [{ id }], maxZoom: 1.1, padding: 0.32, duration: 180 })
  }
  const patchNode = (v: Partial<Step>) =>
    edit({ ...g, nodes: g.nodes.map((n) => (n === node ? { ...n, ...v } : n)) })
  return (
    <div className="fx fx-editor miolo-flush">
      <header>
        {tool('Voltar à lista', ArrowLeft, () => leave(close))}
        <button
          className="fx-layout"
          aria-pressed={compact}
          aria-label="Vista organizada"
          title="Caixas automáticas e atalhos nas conexões longas"
          onClick={() => compactView(!compact)}
        >
          <GroupIcon />
          Organizar
        </button>
        <Workflow className="fx-workflow" size={21} aria-hidden="true" />
        <input
          aria-label="Nome do fluxo"
          className="fx-name"
          value={name}
          disabled={read}
          onChange={(ev) => {
            rename(ev.target.value)
            warn('')
          }}
        />
        <small role="status" className={dirty ? 'fx-unsaved' : ''}>
          v{revision} · {read ? 'Somente leitura' : busy ? saved : dirty ? 'Não salvo' : saved}
        </small>
        {tool('Baixar JSON', Download, () => download(name, g))}
        {tool('Versões', History, () => showHistory(true))}
        <button className="fx-test" aria-pressed={sim} onClick={() => simulate(!sim)}>
          <Zap />
          Testar
        </button>
        {!read && (
          <>
            <button disabled={busy} onClick={() => save()}>
              <Save />
              Salvar
            </button>
            <button className="fx-primary" disabled={busy} onClick={() => save(true)}>
              <UploadCloud />
              Publicar
            </button>
          </>
        )}
      </header>
      {!read && (
        <div className="fx-tools">
          {tool('Desfazer', Undo2, () => travel(true), !undo.current.length)}
          {tool('Refazer', Redo2, () => travel(false), !redo.current.length)}
          {tool(
            'Duplicar',
            CopyPlus,
            () => {
              copy()
              paste()
            },
            !affected.length,
          )}
          {tool('Copiar', Copy, copy, !affected.length)}
          {tool(
            'Recortar',
            Scissors,
            () => {
              copy()
              remove()
            },
            !affected.length,
          )}
          {tool('Colar', Clipboard, paste)}
          {tool('Excluir', Trash2, remove, !edge && !affected.length && !group)}
          {tool('Anotação', StickyNote, note)}
          <button
            aria-label="Agrupar"
            title="Criar caixa com a seleção (Ctrl+G)"
            disabled={!ids.some((id) => g.nodes.some((n) => n.id === id && !n.group_id && !n.locked))}
            onClick={groupNodes}
          >
            <GroupIcon />
            Criar caixa
          </button>
          {tool('Desagrupar', Ungroup, split, !!group?.note || (!group && !node?.group_id))}
          {tool(freeze ? 'Desbloquear painel' : 'Bloquear painel', freeze ? Unlock : Lock, () =>
            lock(!freeze),
          )}
          {tool('Ajustar visão', Focus, () => void canvas.fitView({ padding: 0.2, maxZoom: 1.2 }))}
          {pending.length > 0 && !sim && !locked && (
            <button className="fx-open-ports" onClick={() => pick([])} title="Mostrar saídas sem destino">
              <CircleDashed />
              {pending.length} sem destino
            </button>
          )}
          <small>
            {g.nodes.length}/200 nós · {g.edges.length}/500 conexões
          </small>
        </div>
      )}
      {error && (
        <div role="alert">
          {error}
          <button onClick={() => warn('')}>
            <X />
          </button>
        </div>
      )}
      <div className="fx-body">
        <Canvas
          compact={compact}
          inspect={inspect}
          services={data.services}
          catalogEnabled={!!data.catalogs?.length}
          {...{ g, edit, locked, selected: ids, pick, edge, selectEdge, add }}
        />
        {sim ? (
          <Simulation g={g} data={data} close={() => simulate(false)} />
        ) : (
          <section className="fx-inspect">
            <div className="fx-row">
              <SlidersHorizontal size={16} />
              <strong>{e ? 'Conexão' : group ? 'Grupo' : 'Propriedades'}</strong>
              {(ids.length > 0 || e) && tool('Limpar seleção', X, () => pick([]))}
            </div>
            <fieldset disabled={locked}>
              {e && source ? (
                <div className="fx-fields">
                  <div className="fx-route">
                    <div className="fx-detail">
                      <Tile kind={source.type} />
                      <div>
                        <strong>{components[source.type][0]}</strong>
                        <small>{source.id}</small>
                      </div>
                    </div>
                    <b>{ports(source)[e.source_port]}</b>
                    {destination && (
                      <div className="fx-detail">
                        <Tile kind={destination.type} />
                        <div>
                          <strong>{components[destination.type][0]}</strong>
                          <small>{destination.id}</small>
                        </div>
                      </div>
                    )}
                  </div>
                  {source.type === 'start' && g.nodes.find((n) => n.id === e.target)?.type === 'message' ? (
                    <p>Início → Mensagem · sem configuração adicional.</p>
                  ) : (
                    <label>
                      Destino da conexão
                      <select
                        value={e.target}
                        onChange={(ev) =>
                          edit({
                            ...g,
                            edges: g.edges.map((a) => (a === e ? { ...a, target: ev.target.value } : a)),
                          })
                        }
                      >
                        {g.nodes
                          .filter((n) => n.type !== 'start')
                          .map((n) => (
                            <option value={n.id} key={n.id}>
                              {components[n.type][0]} · {n.id}
                            </option>
                          ))}
                      </select>
                    </label>
                  )}
                </div>
              ) : group ? (
                <div className="fx-fields">
                  <label>
                    Título do grupo
                    <input value={group.title} onChange={(ev) => patchGroup({ title: ev.target.value })} />
                  </label>
                  {group.note !== undefined && (
                    <label>
                      Texto da anotação
                      <textarea value={group.note} onChange={(ev) => patchGroup({ note: ev.target.value })} />
                    </label>
                  )}
                  <button onClick={() => patchGroup({ collapsed: !group.collapsed })}>
                    {group.collapsed ? 'Expandir grupo' : 'Recolher grupo'}
                  </button>
                  <button onClick={() => patchGroup({ locked: !group.locked })}>
                    {group.locked ? 'Desbloquear grupo' : 'Bloquear grupo'}
                  </button>
                  {(['width', 'height', 'rotation'] as const).map((a, i) => (
                    <label key={a}>
                      {['Largura', 'Altura', 'Rotação em graus'][i]}
                      <input
                        disabled={group.locked}
                        type="number"
                        value={Math.round(group[a] || 0)}
                        onChange={(ev) => patchGroup({ [a]: Number(ev.target.value) })}
                      />
                    </label>
                  ))}
                </div>
              ) : ids.length > 1 ? (
                <p>{ids.length} componentes selecionados</p>
              ) : node ? (
                <>
                  <div className="fx-detail">
                    <Tile kind={node.type} />
                    <div>
                      <strong>{components[node.type][0]}</strong>
                      <small>{node.id}</small>
                    </div>
                    {tool(node.locked ? 'Desbloquear nó' : 'Bloquear nó', node.locked ? Lock : Unlock, () =>
                      patchNode({ locked: !node.locked }),
                    )}
                  </div>
                  <fieldset disabled={node.locked}>
                    {Object.keys(ports(node)).length > 0 && (
                      <details className="fx-destinations" key={node.id}>
                        <summary>Destinos sem arrastar</summary>
                        {Object.entries(ports(node)).map(([port, label]) => {
                          const current = g.edges.find((a) => a.source === node.id && a.source_port === port)
                          return (
                            <label key={port}>
                              {label}
                              <select
                                value={current?.target || ''}
                                onChange={(ev) => {
                                  const target = ev.target.value
                                  const edges = g.edges.filter((a) => a !== current)
                                  if (target)
                                    edges.push({
                                      id: current?.id || uid(),
                                      source: node.id,
                                      source_port: port,
                                      target,
                                    })
                                  edit({ ...g, edges })
                                }}
                              >
                                <option value="">Sem destino</option>
                                {g.nodes
                                  .filter(
                                    (n) =>
                                      n.type !== 'start' && (n.id !== node.id || current?.target === n.id),
                                  )
                                  .map((n) => (
                                    <option key={n.id} value={n.id}>
                                      {components[n.type][0]} · {n.id}
                                    </option>
                                  ))}
                              </select>
                            </label>
                          )
                        })}
                      </details>
                    )}
                    <Properties
                      locate={inspect}
                      key={node.id}
                      {...{ n: node, g, data, apply, fail: warn, go: (id) => leave(() => go(id)) }}
                    />
                  </fieldset>
                </>
              ) : (
                <div className="fx-guide">
                  <div className="fx-checklist">
                    <strong>
                      {pending.length ? <CircleDashed size={17} /> : <CheckCircle2 size={17} />}
                      {pending.length
                        ? pending.length === 1
                          ? '1 saída sem destino'
                          : pending.length + ' saídas sem destino'
                        : 'Todas as saídas conectadas'}
                    </strong>
                    {pending.map(({ n, port, label }) => (
                      <button
                        key={n.id + ':' + port}
                        onClick={() => inspect(n)}
                        title={'Localizar ' + n.id + ' · ' + label}
                      >
                        <Tile kind={n.type} />
                        <span>
                          {components[n.type][0]} · {n.id}
                          <small>{label}</small>
                        </span>
                        <Focus />
                      </button>
                    ))}
                  </div>
                  <strong>Como editar</strong>
                  <p>
                    <Search />
                    Use / para buscar um bloco.
                  </p>
                  <p>
                    <MousePointer2 />
                    Clique para inserir ou arraste até a posição desejada.
                  </p>
                  <p>
                    <Cable />
                    Ligue a saída à entrada do próximo bloco.
                  </p>
                </div>
              )}
            </fieldset>
          </section>
        )}
      </div>
      {history && (
        <HistoryPanel
          {...{
            flow,
            g,
            read,
            restore: (id) => leave(() => void save(false, id)),
            close: () => showHistory(false),
          }}
        />
      )}
    </div>
  )
}

function HistoryPanel({
  flow,
  g,
  read,
  restore,
  close,
}: {
  flow: Flow
  g: Graph
  read: boolean
  restore: (id: string) => void
  close: () => void
}) {
  const [page, change] = useState(1),
    [data, set] = useState<{ data: Version[]; last_page: number }>(),
    [error, warn] = useState('')
  useEffect(() => {
    api('/' + flow.id + '/versions?page=' + page)
      .then(set)
      .catch((e) => warn(e.message))
  }, [page])
  return (
    <div className="fx-overlay">
      <section role="dialog">
        <header>
          <h2>Histórico de versões</h2>
          <button onClick={close}>
            <X />
          </button>
        </header>
        {error}
        {data?.data.map((v) => {
          const diff = (['nodes', 'edges', 'groups'] as const).flatMap((key) => {
            const a = new Map(g[key].map((item) => [item.id, JSON.stringify(item)])),
              b = new Map(v.definition[key].map((item) => [item.id, JSON.stringify(item)]))
            return Array.from(new Set([...a.keys(), ...b.keys()]))
              .filter((id) => a.get(id) !== b.get(id))
              .map((id) => (!b.has(id) ? 'Adicionado' : !a.has(id) ? 'Removido' : 'Alterado') + ' · ' + id)
          })
          return (
            <div key={v.id} className="fx-box">
              <b>
                v{v.version} · {v.status === 'draft' ? 'Rascunho' : 'Publicação'} · {stamp(v.created_at)}
              </b>
              <details>
                <summary>{diff.length} diferenças em relação à versão aberta</summary>
                {diff.map((t) => (
                  <p key={t}>{t}</p>
                ))}
              </details>
              {!read && <button onClick={() => restore(v.id)}>Restaurar como rascunho</button>}
            </div>
          )
        })}
        <button disabled={page === 1} onClick={() => change(page - 1)}>
          Anterior
        </button>{' '}
        <button disabled={page === (data?.last_page ?? 1)} onClick={() => change(page + 1)}>
          Próxima
        </button>
      </section>
    </div>
  )
}

function Simulation({ g, data, close }: { g: Graph; data: Catalog; close: () => void }) {
  const [inputs, set] = useState<(string | null)[]>([]),
    [res, show] = useState<Config>(),
    [error, warn] = useState(''),
    [reply, type] = useState('')
  const [tab, change] = useState('Conversa')
  const [settings, configure] = useState<Config>({
    channel: 'webchat',
    name: 'Visitante',
    code: 1,
    project: '',
    phone: '',
    time: new Date().toLocaleString('sv-SE', { timeZone: 'America/Belem' }).slice(0, 16).replace(' ', 'T'),
    useMocks: true,
  })
  const [options, apply] = useState(settings)
  const [mocks, replace] = useState<Config>({})
  const [edits, edit] = useState<Config>({})
  const statuses: Record<string, string> = {
    menu: 'Aguardando escolha',
    waiting: 'Em espera',
    collecting: 'Aguardando dados',
    ended: 'Fluxo encerrado · fila humana',
    finished: 'Atendimento encerrado',
    handoff: 'Transferência',
  }
  function download() {
    const a = document.createElement('a')
    a.href = URL.createObjectURL(
      new Blob([JSON.stringify(res?.trace, null, 2)], { type: 'application/json' }),
    )
    a.download = 'nexo-trace.json'
    a.click()
    setTimeout(() => URL.revokeObjectURL(a.href), 1000)
  }
  function replay() {
    try {
      const next: Config = { ...mocks }
      for (const [key, v] of Object.entries(edits) as [string, Config][]) {
        const body = JSON.parse(v.json)
        if (
          !Number.isInteger(+v.status) ||
          +v.status < 100 ||
          +v.status > 599 ||
          !Number.isInteger(+v.ms) ||
          +v.ms < 0 ||
          +v.ms > 60000
        ) {
          warn('Use status de 100 a 599 e duração de 0 a 60000 ms.')
          return
        }
        if (!body || typeof body !== 'object') throw Error()
        next[key] = { status: Number(v.status), ms: Number(v.ms), body }
      }
      replace(next)
      edit({})
    } catch {
      warn('Revise o JSON de resposta. Use um objeto ou uma lista.')
    }
  }
  useEffect(() => {
    let alive = true
    warn('')
    show(undefined)
    api('/simulate', { definition: clean(g), inputs, unit: data.unit, ...options, mocks })
      .then((v) => {
        if (alive) show(v)
      })
      .catch((e) => {
        if (alive) warn(e.message)
      })
    return () => {
      alive = false
    }
  }, [inputs, g, options, mocks, data.unit])
  const n = g.nodes.find((a) => a.id === res?.state.current_node_id)
  return (
    <section className="fx-inspect fx-fields fx-emulator">
      <div className="fx-row">
        <b>Emulador</b>
        <button
          onClick={download}
          disabled={!res?.trace}
          title="Exportar trace JSON"
          aria-label="Exportar trace JSON"
        >
          <Download />
        </button>
        <button aria-label="Fechar emulador" onClick={close}>
          <X />
        </button>
      </div>
      <small>Ambiente de teste · sem envios</small>
      {error && <p role="alert">{error}</p>}
      <div className="emu-tabs">
        {['Conversa', 'Requisições', 'Variáveis', 'Configurações'].map((t) => (
          <button key={t} aria-pressed={tab === t} onClick={() => change(t)}>
            {t}
          </button>
        ))}
      </div>
      {tab === 'Configurações' && (
        <form
          className="emu-config"
          onSubmit={(e) => {
            e.preventDefault()
            apply(settings)
            set([])
            type('')
            change('Conversa')
          }}
        >
          <label>
            Conta · unidade atual
            <input readOnly value={data.unit || 'Atual'} />
          </label>
          <small>Para outra conta, altere a unidade no NEXO.</small>
          <label>
            Canal
            <select
              value={settings.channel}
              onChange={(e) => configure({ ...settings, channel: e.target.value })}
            >
              <option value="webchat">Webchat</option>
              <option value="whatsapp">WhatsApp</option>
              <option value="instagram">Instagram</option>
            </select>
          </label>
          {Object.entries({
            name: 'Nome fictício',
            code: 'Código do contato',
            phone: 'Telefone de teste',
            project: 'Empreendimento',
            time: 'Horário em Belém',
          }).map(([key, title]) => (
            <label key={key}>
              {title}
              <input
                required={['name', 'code', 'time'].includes(key)}
                type={key === 'time' ? 'datetime-local' : key === 'code' ? 'number' : 'text'}
                value={settings[key]}
                onChange={(e) => configure({ ...settings, [key]: e.target.value })}
              />
            </label>
          ))}
          <label className="fx-check">
            <input
              type="checkbox"
              checked={settings.useMocks}
              onChange={(e) => configure({ ...settings, useMocks: e.target.checked })}
            />
            Usar mocks de integração
          </label>
          <small>Sem mocks, integrações seguem a saída de erro. Use apenas dados fictícios.</small>
          <button className="fx-primary">Iniciar conversa</button>
        </form>
      )}
      {tab === 'Variáveis' && (
        <>
          {res?.details?.map((v: Config) => (
            <div key={v.name} className="emu-item">
              <small>{v.origin}</small>
              <br />
              <b>{v.name}</b> · {v.missing ? <mark>Ausente</mark> : String(v.value)}
            </div>
          ))}
        </>
      )}
      {tab === 'Requisições' && (
        <>
          {!res?.requests?.length && <p>Nenhuma integração percorrida nesta conversa.</p>}
          {res?.requests?.map((r: Config, i: number) => {
            const item = edits[r.key] || { status: r.status, ms: r.ms, json: JSON.stringify(r.body, null, 2) }
            const update = (key: string, val: string) => edit({ ...edits, [r.key]: { ...item, [key]: val } })
            return (
              <div key={i} className="emu-item">
                <strong>
                  {r.method} · {r.result}
                </strong>
                <p>{r.url}</p>
                <small>
                  {r.key} · {r.status} · {r.ms} ms
                </small>
                <div className="fx-pair">
                  <label>
                    Status
                    <input
                      type="number"
                      value={item.status}
                      onChange={(e) => update('status', e.target.value)}
                    />
                  </label>
                  <label>
                    Tempo (ms)
                    <input type="number" value={item.ms} onChange={(e) => update('ms', e.target.value)} />
                  </label>
                </div>
                <label>
                  Resposta simulada
                  <textarea
                    rows={7}
                    spellCheck={false}
                    value={item.json}
                    onChange={(e) => update('json', e.target.value)}
                  />
                </label>
              </div>
            )
          })}
          <button
            onClick={() => {
              replace({})
              edit({})
            }}
          >
            Restaurar mocks
          </button>
          {!!res?.requests?.length && <button onClick={replay}>Aplicar e repetir conversa</button>}
        </>
      )}
      {tab === 'Conversa' && (
        <>
          {res && (
            <div className="emu-item" aria-live="polite">
              <strong>{statuses[res.state.status]}</strong>
              <p>Nó atual · {res.state.current_node_id}</p>
              {res.state.wait_until && <small>Até {res.state.wait_until} · Belém</small>}
              <details>
                <summary>Caminho percorrido</summary>
                {res.trace?.path.map((v: Config, i: number) => (
                  <p key={i}>
                    {v.at} · {v.id} → {v.label || v.port || v.status}
                  </p>
                ))}
              </details>
            </div>
          )}
          {res?.events.map((event: Config, i: number) =>
            event.kind === 'message' ? (
              <div key={i}>
                <p className="fx-bubble">{event.text || event.config.hsm}</p>
              </div>
            ) : event.kind === 'answer' ? (
              <p key={i} className="fx-answer">
                {event.text}
              </p>
            ) : event.kind === 'handoff' ? (
              <div className="emu-item" key={i}>
                <b>Transferência · {data.services.find((s) => s.id === event.service)?.nome}</b>
                {res.handoff && (
                  <>
                    <p>
                      {res.handoff.cause} · {res.handoff.reason}
                    </p>
                    <p>{res.handoff.open ? 'Dentro do horário' : 'Fora do horário · fila humana'}</p>
                    {res.handoff.agent && <p>Agente solicitado · {res.handoff.agent}</p>}
                    {res.handoff.overflow && <p>Transbordo possível · {res.handoff.overflow}</p>}
                    <p>{res.handoff.message}</p>
                  </>
                )}
              </div>
            ) : null,
          )}
          {res && ['menu', 'collecting'].includes(res.state.status) && (
            <>
              {(res.events.filter((e: Config) => e.kind === 'message').at(-1)?.config.options ?? []).map(
                (o: string, i: number) => (
                  <button key={o} onClick={() => set([...inputs, o])}>
                    {n?.type === 'ura' ? ports(n)['option_' + (i + 1)] : o}
                  </button>
                ),
              )}
              <form
                onSubmit={(e) => {
                  e.preventDefault()
                  set([...inputs, reply])
                  type('')
                }}
              >
                <input
                  required
                  autoComplete="off"
                  type={res.state.status === 'collecting' ? 'password' : 'text'}
                  placeholder={
                    res.state.status === 'collecting' ? 'Use apenas dados fictícios' : 'Sua resposta'
                  }
                  value={reply}
                  onChange={(e) => type(e.target.value)}
                />
                <button type="submit">Enviar</button>
              </form>
            </>
          )}
          {['menu', 'waiting', 'collecting'].includes(res?.state.status) && (
            <button onClick={() => set([...inputs, null])}>Avançar tempo</button>
          )}
          <button
            onClick={() => {
              set([])
              type('')
            }}
          >
            Reiniciar
          </button>
        </>
      )}
    </section>
  )
}
