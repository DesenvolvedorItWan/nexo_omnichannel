import { useEffect, useMemo, useRef } from 'react'
import {
  ReactFlow,
  Handle,
  Position,
  Background,
  Controls,
  MiniMap,
  useReactFlow,
  useNodesInitialized,
  useNodesState,
  useEdgesState,
  useUpdateNodeInternals,
  MarkerType,
  type NodeProps,
  type Node,
  type Edge,
  type Connection,
} from '@xyflow/react'
import '@xyflow/react/dist/style.css'
import { Library, Tile, branch, tone, tint } from './BlockKit'
import { ArrowUpRight, Lock, Folder, CircleCheck, CircleDashed } from 'lucide-react'
import {
  components,
  ports,
  types,
  type Catalog,
  uid,
  type Graph,
  type Step,
  type Group,
  type Kind,
  type Point,
} from './model'

function Card({ id, data, selected }: NodeProps) {
  const n = data.step as Step
  const [title] = components[n.type]
  const shortcuts = data.shortcuts as Map<string, Step>
  const locate = data.inspect as (n: Step) => void
  const jump = (dest: Step) => (
    <button
      className="fx-direct nodrag nopan"
      title={'Ir para ' + components[dest.type][0] + ' · ' + dest.id}
      onClick={(ev) => {
        ev.stopPropagation()
        locate(dest)
      }}
    >
      <ArrowUpRight />
      {dest.id}
    </button>
  )
  const p = ports(n),
    update = useUpdateNodeInternals()
  useEffect(() => {
    update(id)
  }, [id, JSON.stringify(p)])
  const c = n.config
  const brief =
    (data.destination as string) ||
    c.mapping ||
    c.category ||
    c.title ||
    c.name ||
    c.action ||
    c.result ||
    c.value ||
    c.text ||
    c.hsm ||
    c.message ||
    (n.type === 'wait'
      ? (c.seconds || 0) + ' segundos'
      : n.type === 'set'
        ? c.variable
        : n.type === 'redirect'
          ? c.variable
          : '')
  return (
    <div style={tint(tone(n.type))} className={'fx-node fx-' + n.type + (selected ? ' fx-picked' : '')}>
      {n.type !== 'start' && <Handle type="target" position={Position.Left} id="in" />}
      <div className="fx-title">
        <Tile kind={n.type} />
        <b>{title}</b>
        {n.locked && <Lock />}
        <small>{id}</small>
      </div>
      {brief && <p title={brief}>{brief}</p>}
      {data.local ? (
        <div className="fx-jump">
          {components[(data.local as Step).type][0]}
          {jump(data.local as Step)}
        </div>
      ) : null}
      {Object.entries(p).map(([key, label]) => (
        <div
          key={key}
          className="fx-port"
          style={tint(branch(n.type, key))}
          title={label + ((data.connected as Set<string>).has(key) ? ' · Conectado' : ' · Sem destino')}
        >
          {(data.connected as Set<string>).has(key) ? <CircleCheck size={13} /> : <CircleDashed size={13} />}
          <span>{label}</span>
          {shortcuts.has(key) && jump(shortcuts.get(key)!)}
          <Handle type="source" position={Position.Right} id={key} />
        </div>
      ))}
    </div>
  )
}
function Frame({ data, selected }: NodeProps) {
  const g = data.group as Group
  return (
    <div
      className={
        'fx-frame' +
        (data.auto ? ' fx-auto' : '') +
        (g.note ? ' fx-note' : '') +
        (selected ? ' fx-picked' : '')
      }
      style={{ transform: 'rotate(' + (g.rotation || 0) + 'deg)' }}
    >
      <Folder size={16} />
      <div>
        {g.title}
        {g.note ? !g.collapsed && <p>{g.note}</p> : ' · ' + g.node_ids.length}
      </div>
      {g.locked && <Lock size={14} />}
    </div>
  )
}
const nodeTypes = { block: Card, frame: Frame }
export function box(group: Group, g: Graph) {
  const items = g.nodes.filter((n) => group.node_ids.includes(n.id))
  const x = group.x ?? Math.min(...items.map((n) => n.position.x)) - 25,
    y = group.y ?? Math.min(...items.map((n) => n.position.y)) - 52
  const width = group.width ?? Math.max(...items.map((n) => n.position.x + 245)) - x,
    height =
      group.height ??
      Math.max(...items.map((n) => n.position.y + 145 + Object.keys(ports(n)).length * 25)) - y
  return { x, y, width, height }
}
// Display-only frames. Never enter graph history, autosave or the runtime.
function autoFrames(g: Graph): Node[] {
  const columns: Step[][] = []
  for (const n of g.nodes.filter((n) => !n.group_id).sort((a, b) => a.position.x - b.position.x)) {
    const last = columns.at(-1)
    if (last && n.position.x - last[0].position.x < 70) last.push(n)
    else columns.push([n])
  }
  const blocks: Step[][] = []
  for (const col of columns) {
    let bucket: Step[] = []
    for (const n of col.sort((a, b) => a.position.y - b.position.y)) {
      if (!bucket.length || n.position.y - bucket[bucket.length - 1].position.y > 420) {
        bucket = []
        blocks.push(bucket)
      }
      bucket.push(n)
    }
  }
  return blocks.flatMap((items) => {
    const first = items[0]
    if (items.length === 1 && first.type === 'start') return []
    const title = items.some((n) => n.type === 'handoff')
      ? 'Encaminhamento'
      : items.some((n) => ['ura', 'dynamic', 'decision', 'advanced'].includes(n.type))
        ? 'Triagem'
        : items.some((n) => ['end', 'finish', 'processEnd'].includes(n.type))
          ? 'Encerramento'
          : items.some((n) => n.type === 'start')
            ? 'Recepção'
            : components[first.type][2]
    const id = 'auto:' + first.id
    const group = { id, title, node_ids: items.map((n) => n.id) }
    const { x, y, width, height } = box(group, g)
    const overlaps = g.groups.some((f) => {
      const r = box(f, g)
      return x < r.x + r.width && x + width > r.x && y < r.y + r.height && y + height > r.y
    })
    if (overlaps || g.groups.some((f) => f.id === id)) return []
    return [
      {
        id,
        type: 'frame',
        position: { x, y },
        data: { group, auto: true },
        style: { width, height, ...tint(tone(first.type)), pointerEvents: 'none' as const },
        zIndex: -1,
        draggable: false,
        selectable: false,
        focusable: false,
      },
    ]
  })
}
export function Canvas({
  compact,
  inspect,
  catalogEnabled,
  services,
  g,
  edit,
  locked,
  selected,
  pick,
  edge,
  selectEdge,
  add,
}: {
  g: Graph
  edit: (g: Graph) => void
  services: Catalog['services']
  compact: boolean
  inspect: (n: Step) => void
  catalogEnabled: boolean
  locked: boolean
  selected: string[]
  pick: (ids: string[]) => void
  edge: string
  selectEdge: (id: string) => void
  add: (kind: Kind, pos: Point) => void
}) {
  const inspectRef = useRef(inspect)
  inspectRef.current = inspect
  const api = useReactFlow(),
    area = useRef<HTMLDivElement>(null)
  const ready = useNodesInitialized(),
    fitted = useRef(false)
  useEffect(() => {
    if (ready && !fitted.current) {
      fitted.current = true
      void api.fitView({ padding: 0.22, maxZoom: 1 })
    }
  }, [ready, api])
  const [nodes, setNodes, onNodesChange] = useNodesState<Node>([])
  const [edges, setEdges, onEdgesChange] = useEdgesState<Edge>([])
  const frames = useMemo(
    () => new Map(g.groups.map((group) => [group.id, { ...group, ...box(group, g) }])),
    [g],
  )
  useEffect(() => {
    const framesList: Node[] = Array.from(frames.values()).map((f) => ({
      id: f.id,
      type: 'frame',
      data: { group: f },
      position: { x: f.x, y: f.y },
      style: { width: f.collapsed ? 230 : f.width, height: f.collapsed ? 55 : f.height },
      draggable: !locked && !f.locked,
      selected: selected.includes(f.id),
    }))
    const byId = new Map(g.nodes.map((n) => [n.id, n]))
    const shortcuts = new Map<string, Map<string, Step>>()
    const hidden = new Set<string>()
    if (compact) {
      for (const e of g.edges) {
        const a = byId.get(e.source)!,
          b = byId.get(e.target)!
        const dx = b.position.x - a.position.x,
          dy = Math.abs(b.position.y - a.position.y)
        if ((dx < 220 || dx > 680 || dy > 360) && edge !== e.id) {
          if (!shortcuts.has(a.id)) shortcuts.set(a.id, new Map())
          shortcuts.get(a.id)!.set(e.source_port, b)
          hidden.add(e.id)
        }
      }
    }
    const connected = new Map<string, Set<string>>()
    for (const edge of g.edges) {
      if (!connected.has(edge.source)) connected.set(edge.source, new Set())
      connected.get(edge.source)!.add(edge.source_port)
    }
    setNodes([
      ...(compact ? autoFrames(g) : []),
      ...framesList,
      ...g.nodes.map((n) => {
        const f = frames.get(n.group_id || '')
        return {
          id: n.id,
          type: 'block',
          data: {
            step: n,
            shortcuts: shortcuts.get(n.id) ?? new Map(),
            local: n.type === 'redirect' ? byId.get(n.config.node_id) : undefined,
            inspect: (target: Step) => inspectRef.current(target),
            connected: connected.get(n.id) ?? new Set(),
            destination:
              n.type === 'handoff' ? services.find((s) => s.id === n.config.service)?.nome : undefined,
          },
          parentId: f?.id,
          position: { x: n.position.x - (f?.x || 0), y: n.position.y - (f?.y || 0) },
          draggable: !locked && !n.locked && !f?.locked,
          hidden: !!f?.collapsed,
          selected: selected.includes(n.id),
        }
      }),
    ])
    setEdges(
      g.edges
        .filter((e) => !hidden.has(e.id))
        .map((e) => {
          const source = g.nodes.find((n) => n.id === e.source)!
          const label = ports(source)[e.source_port]
          const picked = edge === e.id
          const color = picked ? '#052f30' : branch(source.type, e.source_port)
          return {
            id: e.id,
            source: e.source,
            target: e.target,
            sourceHandle: e.source_port,
            targetHandle: 'in',
            type: 'smoothstep',
            selected: picked,
            interactionWidth: 24,
            label: label === 'Próximo' ? '' : label,
            labelStyle: { fill: color, fontSize: 11, fontWeight: 700 },
            labelBgPadding: [4, 1] as [number, number],
            labelBgBorderRadius: 5,
            labelBgStyle: { fill: '#ffffff', stroke: color, strokeOpacity: 0.25 },
            style: { stroke: color, strokeOpacity: picked ? 1 : 0.78, strokeWidth: picked ? 3 : 2 },
            markerEnd: { type: MarkerType.ArrowClosed, color },
          }
        }),
    )
  }, [g, compact, frames, locked, services, selected.join('|'), edge])
  const move = (list: Node[]) => {
    if (locked) return
    const changes = new Map(list.map((n) => [n.id, n.position]))
    edit({
      ...g,
      groups: g.groups.map((f) => (changes.has(f.id) ? { ...f, ...changes.get(f.id) } : f)),
      nodes: g.nodes.map((n) => {
        const f = frames.get(n.group_id || ''),
          offset = f && changes.get(f.id),
          pos = changes.get(n.id)
        if (offset && f)
          return { ...n, position: { x: n.position.x + offset.x - f.x, y: n.position.y + offset.y - f.y } }
        return pos ? { ...n, position: { x: pos.x + (f?.x || 0), y: pos.y + (f?.y || 0) } } : n
      }),
    })
  }
  const connect = (c: Connection, id?: string) => {
    if (locked || !c.sourceHandle || c.targetHandle !== 'in') return
    const e = { id: id || uid(), source: c.source, source_port: c.sourceHandle, target: c.target }
    edit({
      ...g,
      edges: [
        ...g.edges.filter((a) => a.id !== id && !(a.source === e.source && a.source_port === e.source_port)),
        e,
      ],
    })
    selectEdge(e.id)
  }
  function insert(kind: Kind) {
    const r = area.current!.getBoundingClientRect()
    const center = api.screenToFlowPosition({ x: r.left + r.width / 2, y: r.top + r.height / 2 })
    const origin = { x: center.x - 108, y: center.y - 55 }
    const height = 190
    // Prefer the current viewport, then reveal the first free slot to the right.
    const slots = [origin]
    for (let ring = 1; ring <= g.nodes.length + 1; ring++) {
      slots.push(
        { x: origin.x + ring * 282, y: origin.y },
        { x: origin.x, y: origin.y + ring * 210 },
        { x: origin.x - ring * 282, y: origin.y },
        { x: origin.x, y: origin.y - ring * 210 },
      )
    }
    const free = slots.filter(
      (p) =>
        !api
          .getIntersectingNodes({ x: p.x - 20, y: p.y - 20, width: 256, height: height + 40 })
          .some((n) => n.type === 'block'),
    )
    const topLeft = api.screenToFlowPosition({ x: r.left, y: r.top })
    const bottomRight = api.screenToFlowPosition({ x: r.right, y: r.bottom })
    const visible = free.find(
      (p) =>
        p.x > topLeft.x + 12 &&
        p.y > topLeft.y + 12 &&
        p.x + 230 < bottomRight.x &&
        p.y + height < bottomRight.y,
    )
    const pos = visible ?? free[0] ?? origin
    add(kind, pos)
    if (!visible) void api.setCenter(pos.x + 108, pos.y + height / 2, { zoom: api.getZoom(), duration: 180 })
  }
  return (
    <>
      {!locked && <Library catalogEnabled={catalogEnabled} add={insert} />}
      <div
        className="fx-canvas"
        ref={area}
        onDragOver={(e) => {
          e.preventDefault()
          e.dataTransfer.dropEffect = 'copy'
        }}
        onDrop={(e) => {
          e.preventDefault()
          const k = e.dataTransfer.getData('text/nexo') as Kind
          if (types.includes(k) && k !== 'start' && !locked && (k !== 'catalog' || catalogEnabled))
            add(k, api.screenToFlowPosition({ x: e.clientX - 90, y: e.clientY - 30 }))
        }}
      >
        <ReactFlow
          nodes={nodes}
          edges={edges}
          nodeTypes={nodeTypes}
          onNodesChange={(changes) => {
            onNodesChange(changes)
            const picked = changes.getByType('select')
            if (picked.length)
              pick(
                changes
                  .applyTo(nodes)
                  .filter((n) => n.selected)
                  .map((n) => n.id),
              )
          }}
          onEdgesChange={onEdgesChange}
          onNodeDragStop={(_, node, list) => move(list?.length ? list : [node])}
          onSelectionDragStop={(_, list) => move(list)}
          onConnect={(c) => connect(c)}
          onReconnect={(old, c) => connect(c, old.id)}
          onEdgeClick={(_, e) => selectEdge(e.id)}
          onPaneClick={() => pick([])}
          nodesConnectable={!locked}
          edgesReconnectable={!locked}
          nodesDraggable={!locked}
          deleteKeyCode={null}
          multiSelectionKeyCode={['Control', 'Meta', 'Shift']}
          minZoom={0.15}
          maxZoom={1.7}
        >
          <Background color="#b9cdca" gap={20} size={1.1} />
          <MiniMap
            pannable
            zoomable
            nodeColor={(node) => (node.data.step ? tone((node.data.step as Step).type) : '#bccdcf')}
            style={{ width: 135, height: 86 }}
          />
          <Controls showInteractive={false} />
        </ReactFlow>
      </div>
    </>
  )
}
