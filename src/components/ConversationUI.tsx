import {
  Check,
  CheckCheck,
  Clock3,
  AlertCircle,
  FileDown,
  Globe2,
  MessagesSquare,
  Megaphone,
  LockKeyhole,
} from 'lucide-react'
import type { ReactNode } from 'react'

export const channels = ['WhatsApp', 'Instagram', 'Webchat']
export function ChannelBadge({ name, compact = false }: { name: string; compact?: boolean }) {
  const key = channels.includes(name) ? name.toLowerCase() : 'unknown'
  return (
    <span
      className={'oc-badge ' + key + (compact ? ' oc-icon' : '')}
      title={name}
      aria-label={compact ? name : undefined}
      role={compact ? 'img' : undefined}
    >
      {['whatsapp', 'instagram'].includes(key) ? (
        <i aria-hidden="true" />
      ) : key === 'webchat' ? (
        <Globe2 aria-hidden="true" />
      ) : (
        <MessagesSquare aria-hidden="true" />
      )}
      {!compact && name}
    </span>
  )
}

export type FilePart = { status: string; name?: string; url?: string; kind?: string }
export type BubbleMessage = {
  id: string
  sender: string
  agent_name?: string
  body: string
  created_at: string
  entrega?: string
  falha?: string
  campaignOrigin?: { campaign: string; batch?: string; template?: string; send?: string }
  attribution?: string
  meta?: {
    visitor?: {label:string;value:string}[]
    files?: FilePart[]
    imageUrl?: string
    fileUrl?: string
    audioUrl?: string
    sent?: boolean
    state?: string
    reason?: string
  }
}
export function Delivery({ label }: { label?: string }) {
  if (!label) return null
  const Icon =
    label === 'Lida' || label === 'Entregue'
      ? CheckCheck
      : label === 'Enviada'
        ? Check
        : label.includes('fila')
          ? Clock3
          : AlertCircle
  return (
    <span className="oc-delivery" data-status={label}>
      <Icon size={15} aria-hidden="true" />
      {label}
    </span>
  )
}

function FileView({ file: a }: { file: FilePart }) {
  if (!a.url?.startsWith('/api/media/'))
    return (
      <span className="oc-file">
        {a.status === 'pending'
          ? 'Recebendo anexo…'
          : a.status === 'blocked'
            ? 'Anexo bloqueado por segurança'
            : 'Anexo indisponível ou expirado'}
      </span>
    )
  return (
    <div className="oc-file">
      {a.kind === 'audio' && <audio controls preload="none" aria-label={a.name} src={a.url} />}
      {a.kind === 'video' && <video controls preload="metadata" aria-label={a.name} src={a.url} />}
      {a.kind === 'image' && <img loading="lazy" src={a.url} alt={a.name || 'Anexo'} />}
      <a href={a.url} download={a.name}>
        <FileDown size={16} />
        Baixar {a.name}
      </a>
    </div>
  )
}

export function Bubble({ m, client, children }: { m: BubbleMessage; client: string; children?: ReactNode }) {
  const o = m.campaignOrigin
  const outgoing = m.sender !== 'client'
  const internal = m.sender === 'note'
  const author = internal
    ? 'Nota interna · ' + m.agent_name
    : !outgoing
      ? client
      : m.agent_name || (['ai', 'bot'].includes(m.sender) ? 'Assistente virtual' : 'Atendente')
  const delivery =
    m.entrega ||
    (!internal && outgoing && m.meta?.sent === false
      ? m.meta.state === 'queued'
        ? 'Na fila de envio'
        : 'Envio não confirmado'
      : undefined)
  return (
    <article className={'oc-message ' + (internal ? 'note' : outgoing ? 'human' : 'client')}>
      <div className="oc-author">
        {internal && <LockKeyhole size={13} />}
        {author}
      </div>
      {o && (
        <div className="oc-source" title={o.send}>
          <Megaphone size={14} />
          {[o.campaign, o.batch, o.template].filter(Boolean).join(' · ')}
        </div>
      )}
      {m.attribution === 'ambiguous' && <div className="oc-source">Origem ambígua · sem atribuição</div>}
      {m.meta?.visitor?.length ? <details className="wc-contact"><summary>Dados do visitante</summary><dl>{m.meta.visitor.map(({label,value},i)=><div key={i}><dt>{label}</dt><dd>{value}</dd></div>)}</dl></details>:null}
      {m.body === '[Anexo]' && m.meta?.files?.length ? null : m.body}
      {m.meta?.files?.map((a, i) => (
        <FileView key={i} file={a} />
      ))}
      {m.meta?.imageUrl?.startsWith('data:image/') && <img loading="lazy" src={m.meta.imageUrl} alt="Anexo" />}
      {children}
      {m.falha && <div className="oc-failure">{m.falha}</div>}
      <div className="oc-stamp">
        <time dateTime={m.created_at}>
          {new Date(m.created_at).toLocaleString('pt-BR', {
            day: '2-digit',
            month: '2-digit',
            hour: '2-digit',
            minute: '2-digit',
          })}
        </time>
        <Delivery label={delivery} />
      </div>
    </article>
  )
}

export function inPeriod(value: string, from?: string, to?: string) {
  if (!from && !to) return true
  if (!value || !Number.isFinite(Date.parse(value))) return false
  const day = new Date(Date.parse(value) - 10800000).toISOString().slice(0, 10)
  return (!from || day >= from) && (!to || day <= to)
}
