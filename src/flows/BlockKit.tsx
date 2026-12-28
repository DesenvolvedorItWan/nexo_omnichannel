import { type CSSProperties, useState, useEffect, useRef } from 'react'
import { ChevronDown, Search, X, CodeXml, GripVertical, Blocks } from 'lucide-react'
import { components, types, groupNames, type Kind } from './model'

const colors: Record<Kind, string> = {
  start: '#008864',
  message: '#1466d6',
  ura: '#6442cc',
  collect: '#087ca4',
  dynamic: '#8843c2',
  decision: '#b95306',
  advanced: '#bd4607',
  hours: '#ad6406',
  wait: '#a45a00',
  rest: '#4855cd',
  mysql: '#006791',
  sheets: '#10824c',
  genesys: '#c54f16',
  bot: '#6244ce',
  set: '#8750b8',
  redirect: '#5855be',
  handoff: '#007c73',
  file: '#2972c2',
  cards: '#a4328c',
  catalog: '#ad407e',
  internal: '#53539c',
  return: '#635098',
  group: '#596885',
  categorize: '#af3a73',
  finish: '#ba3e5b',
  processEnd: '#ad385c',
  end: '#c33742',
}
export function tone(kind: Kind) {
  return colors[kind]
}
export const tint = (color: string) => ({ '--accent': color }) as CSSProperties
export function branch(kind: Kind, port: string) {
  if (['error', 'invalid', 'unsupported'].includes(port)) return '#c72f53'
  if (['timeout', 'outside'].includes(port)) return '#b65b06'
  if (['inside', 'yes'].includes(port)) return '#008260'
  if (['else', 'default'].includes(port)) return '#586883'
  return tone(kind)
}
export function Tile({ kind }: { kind: Kind }) {
  const Icon = components[kind][1]
  return (
    <span aria-hidden="true" className="fx-tile" style={tint(tone(kind))}>
      <Icon strokeWidth={2.1} />
    </span>
  )
}
const normalize = (s: string) =>
  s
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .toLowerCase()
    .trim()
const aliases: Partial<Record<Kind, string>> = {
  ura: 'menu opções botões',
  message: 'texto enviar resposta',
  handoff: 'atendente fila humano transferir',
  decision: 'condição se senão',
  hours: 'expediente turno',
  wait: 'tempo pausa',
  redirect: 'fluxo',
  collect: 'pergunta formulário',
}
export function Library({ add, catalogEnabled }: { add: (kind: Kind) => void; catalogEnabled: boolean }) {
  const [query, search] = useState('')
  const [collapsed, toggle] = useState<string[]>([])
  const input = useRef<HTMLInputElement>(null)
  const key = normalize(query)
  useEffect(() => {
    const focus = (e: KeyboardEvent) => {
      if (
        e.key === '/' &&
        !e.altKey &&
        !e.ctrlKey &&
        !e.metaKey &&
        !(e.target as HTMLElement)?.closest('input,select,textarea,[contenteditable],.fx-overlay') &&
        !document.querySelector('.fx-overlay')
      ) {
        e.preventDefault()
        input.current?.focus()
      }
    }
    window.addEventListener('keydown', focus)
    return () => window.removeEventListener('keydown', focus)
  }, [])
  const common: Kind[] = [
    'start',
    'ura',
    'collect',
    'decision',
    'message',
    'file',
    'wait',
    'handoff',
    'redirect',
    'finish',
    'end',
  ]
  const matches = [...common, ...types.filter((k) => !common.includes(k))].filter((k) =>
    normalize([components[k][0], components[k][2], aliases[k]].join(' ')).includes(key),
  )
  const code = normalize('Code Integrações').includes(key)
  return (
    <section className="fx-library" aria-label="Biblioteca de componentes">
      <div className="fx-lib-top">
        <strong>
          <Blocks size={17} />
          Componentes
        </strong>
        <div className="fx-find">
          <Search size={15} />
          <input
            ref={input}
            aria-label="Buscar componente"
            placeholder="Buscar bloco"
            value={query}
            onChange={(e) => {
              search(e.target.value)
              toggle([])
            }}
            onKeyDown={(e) => {
              if (e.key === 'Escape') {
                search('')
                e.currentTarget.blur()
              }
            }}
          />
          {query ? (
            <button
              aria-label="Limpar busca"
              onClick={() => {
                search('')
                input.current?.focus()
              }}
            >
              <X />
            </button>
          ) : (
            <kbd>/</kbd>
          )}
        </div>
      </div>
      {!matches.length && !code && <p role="status">Nenhum bloco encontrado.</p>}
      {groupNames.map((group) => {
        const list = matches.filter((k) => components[k][2] === group)
        const showCode = group === 'Integrações' && code
        if (!list.length && !showCode) return null
        const open = !collapsed.includes(group)
        return (
          <div key={group} className="fx-family">
            <button
              className="fx-family-head"
              aria-label={'Categoria ' + group}
              aria-expanded={open}
              onClick={() => toggle(open ? [...collapsed, group] : collapsed.filter((x) => x !== group))}
            >
              {group}
              <ChevronDown />
            </button>
            {open && (
              <>
                {list.map((k) => {
                  const disabled = k === 'start' || (k === 'catalog' && !catalogEnabled)
                  const title =
                    k === 'start'
                      ? 'O fluxo já possui um início'
                      : disabled
                        ? 'Requer linha ativa com catálogo e estoque confirmados.'
                        : 'Clique para inserir ou arraste até o fluxo'
                  return (
                    <button
                      key={k}
                      className="fx-block"
                      style={tint(tone(k))}
                      title={title}
                      disabled={disabled}
                      draggable={!disabled}
                      onDragStart={(e) => {
                        e.dataTransfer.setData('text/nexo', k)
                        e.dataTransfer.effectAllowed = 'copy'
                      }}
                      onClick={() => add(k)}
                    >
                      <Tile kind={k} />
                      {components[k][0]}
                      <GripVertical aria-hidden="true" />
                    </button>
                  )
                })}
                {showCode && (
                  <button disabled className="fx-block" title="Sem sandbox isolada. Use Decisão avançada.">
                    <CodeXml />
                    Code
                  </button>
                )}
              </>
            )}
          </div>
        )
      })}
    </section>
  )
}
