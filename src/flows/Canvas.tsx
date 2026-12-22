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
import { Lock, Folder } from 'lucide-react'
import {
  components,
  ports,
  types,
  groupNames,
  uid,
  type Graph,
  type Step,
  type Group,
  type Kind,
  type Point,
} from './model'

function Card({ id, data, selected }: NodeProps) {
  const n = data.step as Step
  const [title, Icon] = components[n.type]
  const p = ports(n),
    update = useUpdateNodeInternals()
  useEffect(() => {
    update(id)
  }, [id, JSON.stringify(p)])
  const c = n.config
  const brief =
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
    <div className={'fx-node fx-' + n.type + (selected ? ' fx-picked' : '')}>
      {n.type !== 'start' && <Handle type="target" position={Position.Left} id="in" />}
      <div className="fx-title">
        <Icon />
        <b>{title}</b>
        {n.locked && <Lock />}
        <small>{id}</small>
      </div>
      {brief && <p>{brief}</p>}
      {Object.entries(p).map(([key, label]) => (
        <div key={key} className="fx-port" title={label}>
          <span>{label}</span>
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
      className={'fx-frame' + (g.note ? ' fx-note' : '') + (selected ? ' fx-picked' : '')}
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
      group.height ?? Math.max(...items.map((n) => n.position.y + 145 + Object.keys(ports(n)).length * 25)) - y
  return { x, y, width, height }
}
export function Canvas({
  catalogEnabled,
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
  catalogEnabled: boolean
  locked: boolean
  selected: string[]
  pick: (ids: string[]) => void
  edge: string
  selectEdge: (id: string) => void
  add: (kind: Kind, pos: Point) => void
}) {
  const api = useReactFlow(),
    area = useRef<HTMLDivElement>(null)
  const ready = useNodesInitialized(),
    fitted = useRef(false)
  useEffect(() => {
    if (ready && !fitted.current) {
      fitted.current = true
      void api.fitView({ padding: 0.15, maxZoom: 1 })
    }
  }, [ready, api])
  const [nodes, setNodes, onNodesChange] = useNodesState<Node>([])
  const [edges, setEdges, onEdgesChange] = useEdgesState<Edge>([])
  const frames = useMemo(() => new Map(g.groups.map((group) => [group.id, { ...group, ...box(group, g) }])), [g])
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
    setNodes([
      ...framesList,
      ...g.nodes.map((n) => {
        const f = frames.get(n.group_id || '')
        return {
          id: n.id,
          type: 'block',
          data: { step: n },
          parentId: f?.id,
          position: { x: n.position.x - (f?.x || 0), y: n.position.y - (f?.y || 0) },
          draggable: !locked && !n.locked && !f?.locked,
          hidden: !!f?.collapsed,
          selected: selected.includes(n.id),
        }
      }),
    ])
    setEdges(
      g.edges.map((e) => {
        const source = g.nodes.find((n) => n.id === e.source)!
        const label = ports(source)[e.source_port]
        const picked = edge === e.id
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
          labelStyle: { fill: '#18574f', fontSize: 11, fontWeight: 600 },
          labelBgBorderRadius: 5,
          style: { stroke: picked ? '#00765e' : '#8baaa6', strokeWidth: picked ? 3 : 1.7 },
          markerEnd: { type: MarkerType.ArrowClosed, color: '#548f86' },
        }
      }),
    )
  }, [g, frames, locked, selected.join('|'), edge])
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
  const center = () => {
    const r = area.current!.getBoundingClientRect()
    return api.screenToFlowPosition({ x: r.x + r.width / 2 - 90, y: r.y + r.height / 2 - 45 })
  }
  return (
    <>
      {!locked && (
        <section className="fx-library">
          <b>Componentes</b>
          {groupNames.map((group) => (
            <div key={group}>
              <small>{group}</small>
              {group === 'Integrações' && (
                <>
                  <button disabled title="Sem sandbox isolada. Use Decisão avançada.">
                    Code
                  </button>
                  <small>Sem sandbox. Use Decisão avançada.</small>
                </>
              )}
              {types
                .filter((k) => components[k][2] === group)
                .map((k) => {
                  const [name, Icon] = components[k]
                  return (
                    <button
                      key={k}
                      title={
                        k === 'catalog' && !catalogEnabled
                          ? 'Requer uma linha ativa com catálogo e estoque confirmados e a função habilitada.'
                          : undefined
                      }
                      draggable={k !== 'catalog' || catalogEnabled}
                      disabled={k === 'start' || (k === 'catalog' && !catalogEnabled)}
                      onDragStart={(e) => {
                        e.dataTransfer.setData('text/nexo', k)
                        e.dataTransfer.effectAllowed = 'copy'
                      }}
                      onClick={() => add(k, center())}
                    >
                      <Icon />
                      {name}
                    </button>
                  )
                })}
            </div>
          ))}
        </section>
      )}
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
          <Background color="#bdd1ce" gap={20} size={1.1} />
          <MiniMap pannable zoomable nodeColor="#5ca494" style={{ width: 135, height: 86 }} />
          <Controls showInteractive={false} />
        </ReactFlow>
      </div>
    </>
  )
}
