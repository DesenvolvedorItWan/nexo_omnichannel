import { useState } from 'react'
import { ArrowUpRight, Plus, Trash2, FileImage } from 'lucide-react'
import {
  api,
  components,
  choice,
  vars,
  type Graph,
  type Step,
  type Config,
  type Catalog,
  type Detail,
} from './model'

export function Properties({
  n,
  g,
  data,
  apply,
  locate,
  go,
  fail,
}: {
  n: Step
  g: Graph
  data: Catalog
  apply: (c: Config, remove?: number) => void
  locate: (n: Step) => void
  go: (id: string) => void
  fail: (message: string) => void
}) {
  const c = n.config,
    k = n.type,
    all = vars(data, g),
    [busy, setBusy] = useState(false)
  const [filter, setFilter] = useState('')
  const target = g.nodes.find((t) => t.id === c.node_id)
  const patch = (v: Config) => apply({ ...c, ...v })
  const field = (key: string, label: string, type = 'text', defaultValue = '', max = 604800) => (
    <label>
      {label}
      <input
        type={type}
        max={type === 'number' ? max : undefined}
        min={type === 'number' ? (key === 'timeout' ? 1 : 0) : undefined}
        value={c[key] ?? defaultValue}
        onChange={(e) => patch({ [key]: type === 'number' ? Number(e.target.value) : e.target.value })}
      />
    </label>
  )
  const select = (key: string, label: string, options: string[][], init = '') => (
    <label>
      {label}
      <select value={c[key] ?? init} onChange={(e) => patch({ [key]: e.target.value })}>
        {options.map(([v, t]) => (
          <option key={v} value={v}>
            {t}
          </option>
        ))}
      </select>
    </label>
  )
  const check = (key: string, label: string) => (
    <label className="fx-check">
      <input type="checkbox" checked={!!c[key]} onChange={(e) => patch({ [key]: e.target.checked })} />
      {label}
    </label>
  )
  const area = (key: string, label: string) => (
    <>
      <label>
        {label}
        <textarea rows={4} value={c[key] || ''} onChange={(e) => patch({ [key]: e.target.value })} />
      </label>
      <select
        aria-label={'Inserir variável em ' + label}
        value=""
        onChange={(e) => patch({ [key]: (c[key] || '') + '{#' + e.target.value + '}' })}
      >
        <option value="">Inserir variável…</option>
        {all.map((x) => (
          <option key={x}>{x}</option>
        ))}
      </select>
    </>
  )
  const variable = (name: string, label: string) =>
    select(name, label, [['', 'Selecione'], ...all.map((x) => [x, x])])
  const pages: Config[] = c.cards || []
  const cardChange = (index: number, change: Config) =>
    patch({ cards: pages.map((p, i) => (i === index ? { ...p, ...change } : p)) })
  const pick = (key: string, label: string, values: Record<string, string>) =>
    select(key, label, Object.entries(values))
  const options: string[] = c.options || []
  const details: Detail[] = c.details || options.map((_, i) => ({ ...choice(), id: n.id + '_' + i }))
  const change = (i: number, d: Partial<Detail>) =>
    patch({ details: details.map((v, j) => (i === j ? { ...v, ...d } : v)) })
  const extra: Config[] = c.assignments ?? []
  const flows = data.flows.filter((f) => f.active && f.current_version_id)
  async function header(file?: File, target?: number | 'file') {
    if (!file) return
    setBusy(true)
    try {
      if (file.size > (target === undefined ? 1 : target === 'file' ? 6 : 5) * 1048576)
        throw Error('Arquivo acima do limite.')
      const raw = await new Promise<string>((resolve, reject) => {
        const r = new FileReader()
        r.onload = () => resolve(String(r.result).split(',')[1])
        r.onerror = () => reject(Error('Arquivo ilegível'))
        r.readAsDataURL(file)
      })
      if (target !== undefined) {
        const { asset } = await api('/asset', { file: raw, image: target !== 'file' })
        if (target === 'file') patch({ asset, name: file.name, fileVar: undefined })
        else cardChange(target, { image: asset })
        return
      }
      const res = await api('/header', { file: raw })
      patch({ header: res.header, filename: file.name })
    } catch (e) {
      fail((e as Error).message)
    } finally {
      setBusy(false)
    }
  }
  return (
    <fieldset className="fx-fields" disabled={busy}>
      {['rest', 'mysql', 'sheets', 'bot', 'genesys'].includes(k) && (
        <>
          {select('connection', 'Conexão', [
            ['', 'Selecione'],
            ...(data.connections || [])
              .filter((a) => a.type === k)
              .map((a) => [a.id, a.name + (a.active && a.enabled ? '' : ' · inativa')]),
          ])}
          <small>
            Configure o acesso em Fluxos → Conexões. O simulador segue a saída de erro sem chamar o provedor.
          </small>
          {field('timeout', 'Timeout em segundos', 'number', '4', 10)}
          {k === 'rest' && (
            <>
              {pick('method', 'Método', { GET: 'GET', POST: 'POST' })}
              {c.method === 'POST' && variable('idempotency', 'Chave de idempotência')}
              {check('async', 'Processar pelo agendador')}
              {check('strip', 'Remover quebras de linha')}
            </>
          )}
          {k === 'mysql' && (
            <>
              {pick('operation', 'Operação', { select: 'SELECT', insert: 'INSERT autorizado' })}
              {c.operation !== 'insert' && (
                <>
                  {field('limit', 'Limite', 'number', '10', 100)}
                  {pick('order', 'Ordenação', { asc: 'Crescente', desc: 'Decrescente' })}
                </>
              )}
              {c.operation === 'insert' && <small>Mapeie insertId para a variável de retorno.</small>}
            </>
          )}
          {k === 'sheets' && (
            <>
              {field('range', 'Intervalo A1')}
              {check('header', 'Primeira linha como cabeçalho')}
              {check('retention', 'Manter valores na sessão')}
            </>
          )}
          {k === 'bot' && (
            <>
              {variable('inputVar', 'Mensagem a interpretar')}
              {variable('contextVar', 'Contexto')}
              {field('fallback', 'Resposta local em caso de falha')}
            </>
          )}
          {k === 'bot' && (
            <>
              {field('confidence', 'Confiança mínima de 0 a 1')}
              {pick('mode', 'Modo', { text: 'Texto', voice: 'Voz pelo provedor' })}
            </>
          )}
          {k === 'genesys' && (
            <>
              {variable('contactVar', 'Contato')}
              {variable('subjectVar', 'Assunto')}
              {variable('summaryVar', 'Resumo')}
              {variable('historyVar', 'Histórico autorizado')}
              {field('inactivity', 'Inatividade em minutos', 'number', '15', 1440)}
              {field('escape', 'Palavra de escape')}
            </>
          )}
          {field('statusVar', 'Variável de status')}
          <label>
            Retorno · caminho=variável
            <textarea rows={4} value={c.mapping || ''} onChange={(e) => patch({ mapping: e.target.value })} />
          </label>
        </>
      )}
      {['collect', 'cards', 'dynamic', 'catalog'].includes(k) &&
        area('text', k === 'collect' ? 'Mensagem (opcional)' : 'Mensagem obrigatória')}
      {['collect', 'cards', 'dynamic', 'internal', 'return'].includes(k) &&
        field('variable', 'Variável de destino')}
      {['collect', 'cards', 'dynamic'].includes(k) && (
        <>
          {field('timeout', 'Espera em segundos', 'number', '120')}
          {variable('timeoutVar', 'Espera por variável (opcional)')}
        </>
      )}
      {k === 'collect' && (
        <>
          {pick('validation', 'Validar resposta', {
            email: 'E-mail',
            cpf: 'CPF',
            cnpj: 'CNPJ',
            date: 'Data',
            phone: 'Telefone',
            regex: 'Expressão regular',
            file: 'Upload no chat',
          })}
          {c.validation === 'regex' && field('pattern', 'Padrão restrito')}
          {pick('field', 'Registro protegido', {
            '': 'Somente coleta',
            email: 'E-mail',
            phone: 'Telefone',
            document: 'Documento',
            birthdate: 'Nascimento',
          })}
          {pick('mask', 'Máscara', { hidden: 'Ocultar tudo', last2: 'Mostrar últimos dois' })}
          {pick('mode', 'Bot', { text: 'Text', voice: 'Speech · usa texto nesta versão' })}
          <small>O fluxo recebe o valor mascarado. Use apenas dados fictícios no simulador.</small>
        </>
      )}
      {k === 'dynamic' && (
        <>
          {pick('source', 'Fonte', { list: 'Lista', variable: 'Variável', api: 'API sincronizada' })}
          {c.source === 'list'
            ? area('items', 'Uma opção por linha · valor|etiqueta|descrição')
            : c.source === 'api'
              ? field('sourceVar', 'Chave da fonte sincronizada')
              : variable('sourceVar', 'Variável da lista')}
          {field('label', 'Etiqueta')}
          {field('description', 'Descrição')}
          {area('extras', 'Opções extras')}
          {field('default', 'Valor padrão para resposta inválida')}
        </>
      )}
      {k === 'advanced' && (
        <>
          <small>
            A primeira regra verdadeira define a saída. Exemplo {'{#entrada} == "1" || {#total} >= 50'}
          </small>
          {(c.rules || []).map((r: string, i: number) => (
            <label key={i}>
              Regra {i + 1}
              <textarea
                value={r}
                onChange={(e) =>
                  patch({ rules: c.rules.map((x: string, j: number) => (i === j ? e.target.value : x)) })
                }
              />
            </label>
          ))}
          <button disabled={c.rules?.length >= 20} onClick={() => patch({ rules: [...(c.rules || []), ''] })}>
            Adicionar regra
          </button>
          {c.rules?.length > 1 && (
            <button onClick={() => patch({ rules: c.rules.slice(0, -1) })}>Remover última regra</button>
          )}
        </>
      )}
      {k === 'categorize' && (
        <>
          {field('category', 'Categoria')}
          {field('add', 'Adicionar tags · separadas por vírgula')}
          {field('remove', 'Remover tags')}
        </>
      )}
      {k === 'file' && (
        <>
          <label>
            Enviar arquivo (até 6 MB)
            <input type="file" onChange={(e) => header(e.target.files?.[0], 'file')} />
          </label>
          {c.asset ? (
            <button onClick={() => patch({ asset: undefined })}>Remover arquivo</button>
          ) : (
            variable('fileVar', 'Ou arquivo em variável')
          )}
          {field('name', 'Nome de exibição')}
          {field('fallback', 'Texto para canal sem suporte')}
        </>
      )}
      {k === 'cards' && (
        <>
          {field('footer', 'Rodapé')}
          {pages.map((p, i) => (
            <fieldset key={i} className="fx-fields">
              <legend>Cartão {i + 1}</legend>
              <label>
                Texto
                <textarea value={p.text} onChange={(e) => cardChange(i, { text: e.target.value })} />
              </label>
              <label>
                Link HTTPS
                <input
                  type="url"
                  value={p.url || ''}
                  onChange={(e) => cardChange(i, { url: e.target.value })}
                />
              </label>
              <label>
                Imagem
                <input
                  type="file"
                  accept="image/png,image/jpeg"
                  onChange={(e) => header(e.target.files?.[0], i)}
                />
              </label>
              {p.image && <button onClick={() => cardChange(i, { image: undefined })}>Remover imagem</button>}
              {p.buttons?.map((b: Config, j: number) => {
                const change = (key: string, value: string) =>
                  cardChange(i, {
                    buttons: p.buttons.map((x: Config, index: number) =>
                      index === j ? { ...b, [key]: value } : x,
                    ),
                  })
                return (
                  <div key={j}>
                    <label>
                      Botão {j + 1}
                      <input value={b.text} onChange={(e) => change('text', e.target.value)} />
                    </label>
                    <select
                      aria-label="Tipo do botão"
                      value={b.type}
                      onChange={(e) => change('type', e.target.value)}
                    >
                      <option value="reply">Resposta</option>
                      <option value="url">Link</option>
                    </select>
                    <label>
                      {b.type === 'url' ? 'URL HTTPS' : 'Valor'}
                      <input value={b.value} onChange={(e) => change('value', e.target.value)} />
                    </label>
                    <button
                      onClick={() =>
                        cardChange(i, { buttons: p.buttons.filter((_: Config, n: number) => n !== j) })
                      }
                    >
                      Excluir botão
                    </button>
                  </div>
                )
              })}
              <button
                disabled={p.buttons?.length >= 3}
                onClick={() =>
                  cardChange(i, { buttons: [...(p.buttons || []), { type: 'reply', text: '', value: '' }] })
                }
              >
                Adicionar botão
              </button>
              {pages.length > 1 && (
                <button onClick={() => patch({ cards: pages.filter((_, j) => j !== i) })}>
                  Remover cartão
                </button>
              )}
            </fieldset>
          ))}
          <button disabled={pages.length >= 12} onClick={() => patch({ cards: [...pages, { text: '' }] })}>
            Novo cartão
          </button>
        </>
      )}
      {k === 'catalog' && (
        <>
          {!data.catalogs?.length && <p>Requer catálogo confirmado para esta conta.</p>}
          {select(
            'catalog',
            'Catálogo',
            (data.catalogs || []).map((id) => [id, id]),
          )}
          {field('sku', 'Cabeçalho · SKU da miniatura')}
          {field('footer', 'Rodapé')}
          {field('fallback', 'Texto alternativo')}
        </>
      )}
      {k === 'internal' && (
        <>
          {pick('action', 'Função', {
            days: 'Dias entre datas',
            tags: 'Tags',
            service: 'Serviço',
            upper: 'Maiúsculas',
            lower: 'Minúsculas',
            number: 'Número',
            email: 'E-mail',
          })}
          {!['tags', 'service'].includes(c.action) && field('argument', 'Argumento')}
          {c.action === 'days' && field('second', 'Segunda data')}
        </>
      )}
      {k === 'return' && (
        <>
          {pick('resultType', 'Tipo', { text: 'Texto', number: 'Número', boolean: 'Booleano' })}
          {field('value', 'Resultado')}
        </>
      )}
      {k === 'group' && (
        <>
          {field('title', 'Título')}
          <small>Marcador visual sem desvio de execução.</small>
        </>
      )}
      {k === 'processEnd' && (
        <>
          {pick('closing', 'Encerrar', { queue: 'Enviar para fila', finish: 'Finalizar atendimento' })}
          {field('result', 'Resultado')}
          {field('resultVar', 'Salvar resultado na variável (opcional)')}
        </>
      )}
      {k === 'start' && <p>Recebe a primeira mensagem. Conecte a saída ao próximo componente.</p>}
      {k === 'end' && <p>Encerra a automação e mantém o protocolo aberto para a equipe.</p>}
      {(k === 'message' || k === 'ura') && (
        <>
          {area('text', k === 'message' ? 'Texto da mensagem' : 'Mensagem obrigatória')}
          {check('retention', 'Retenção no histórico')}
          <div className="fx-pair">
            {select(
              'mode',
              'Bot',
              [
                ['text', 'Texto'],
                ['voice', 'Voz'],
              ],
              'text',
            )}
            {select(
              'delivery',
              'Forma de envio',
              [['auto', 'Automático'], ['text', 'Texto'], ...(k === 'message' ? [['hsm', 'HSM']] : [])],
              'auto',
            )}
          </div>
          {c.mode === 'voice' && <small>Voz usa o texto alternativo nesta versão.</small>}
        </>
      )}
      {k === 'message' && (
        <>
          {select(
            'contentType',
            'Tipo',
            [
              ['text', 'Texto'],
              ['template', 'Template HSM'],
            ],
            'text',
          )}
          {field('hsm', 'HSM aprovado · nome do modelo')}
          {check('force', 'Forçar HSM')}
          {field('delay', 'Atraso em segundos', 'number', '0')}
        </>
      )}
      {k === 'ura' && (
        <>
          <div className="fx-pair">
            {field('timeout', 'Espera (s)', 'number', '120')}
            {field('retries', 'Repetições', 'number', '1', 3)}
          </div>
          {select(
            'display',
            'Exibir opções',
            [
              ['text', 'Texto'],
              ['buttons', 'Botões'],
            ],
            'text',
          )}
          {c.display === 'buttons' && (
            <small>Até 3 botões no WhatsApp. Os demais canais recebem texto.</small>
          )}
          {field('title', 'Título')}
          <label>
            <span>
              <FileImage size={15} /> Cabeçalho · PNG/JPG até 1 MB
            </span>
            <input
              type="file"
              accept="image/png,image/jpeg"
              onChange={(e) => void header(e.target.files?.[0])}
            />
          </label>
          {c.filename && (
            <button type="button" onClick={() => patch({ header: undefined, filename: undefined })}>
              Remover {c.filename}
            </button>
          )}
          {field('footer', 'Rodapé')}
          {field('alternate', 'Mensagem alternativa')}
          {field('variable', 'Guardar resposta em')}
          <strong>Opções da URA</strong>
          {options.map((o, i) => (
            <div className="fx-box" key={details[i].id}>
              <div className="fx-pair">
                <label>
                  Número
                  <input
                    value={o}
                    onChange={(e) =>
                      patch({ options: options.map((v, j) => (j === i ? e.target.value : v)) })
                    }
                  />
                </label>
                <label className="fx-check">
                  <input
                    type="checkbox"
                    checked={details[i].visible !== false}
                    onChange={(e) => change(i, { visible: e.target.checked })}
                  />
                  Exibir
                </label>
              </div>
              {(
                [
                  ['description', 'Descrição'],
                  ['extra', 'Descrição complementar'],
                  ['synonyms', 'Sinônimos separados por vírgula'],
                ] as const
              ).map(([a, t]) => (
                <label key={a}>
                  {t}
                  <input value={details[i][a] || ''} onChange={(e) => change(i, { [a]: e.target.value })} />
                </label>
              ))}
              <small>ID interno · {details[i].id}</small>
              <button
                disabled={options.length === 1}
                onClick={() =>
                  apply(
                    {
                      ...c,
                      options: options.filter((_, j) => j !== i),
                      details: details.filter((_, j) => j !== i),
                    },
                    i,
                  )
                }
              >
                <Trash2 />
                Remover opção
              </button>
            </div>
          ))}
          <button
            disabled={options.length >= 30}
            onClick={() =>
              patch({
                options: [...options, String(options.length + 1)],
                details: [...details, choice()],
              })
            }
          >
            <Plus />
            Adicionar opção
          </button>
        </>
      )}
      {k === 'decision' && (
        <>
          {variable('variable', 'Variável')}
          {select(
            'operator',
            'Operador',
            [
              ['eq', 'Igual a'],
              ['ne', 'Diferente de'],
              ['contains', 'Contém'],
              ['gt', 'Maior'],
              ['lt', 'Menor'],
              ['gte', 'Maior ou igual'],
              ['lte', 'Menor ou igual'],
            ],
            'eq',
          )}
          {field('value', 'Valor da opção')}
          <small>A saída Padrão é usada quando a condição é falsa.</small>
        </>
      )}
      {k === 'set' && (
        <>
          <table>
            <thead>
              <tr>
                <th>Variável</th>
                <th>Valor</th>
                <th />
              </tr>
            </thead>
            <tbody>
              {[c, ...extra].map((obj, i) => (
                <tr key={i}>
                  {['variable', 'value'].map((a) => (
                    <td key={a}>
                      <input
                        aria-label={a === 'variable' ? 'Variável' : 'Valor'}
                        value={obj[a] ?? ''}
                        onChange={(e) =>
                          i
                            ? patch({
                                assignments: extra.map((p, j) =>
                                  j === i - 1 ? { ...p, [a]: e.target.value } : p,
                                ),
                              })
                            : patch({ [a]: e.target.value })
                        }
                      />
                    </td>
                  ))}
                  <td>
                    {i > 0 && (
                      <button
                        title="Excluir linha"
                        onClick={() => patch({ assignments: extra.filter((_, j) => j !== i - 1) })}
                      >
                        <Trash2 />
                      </button>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
          <button onClick={() => patch({ assignments: [...extra, { variable: '', value: '' }] })}>
            <Plus />
            Adicionar variável
          </button>
        </>
      )}
      {k === 'redirect' && (
        <>
          <label>
            Destino
            <select
              value={c.variable !== undefined ? 'variable' : c.flow_id !== undefined ? 'flow' : 'block'}
              onChange={(e) =>
                apply(
                  e.target.value === 'block'
                    ? { node_id: '' }
                    : e.target.value === 'variable'
                      ? { variable: '' }
                      : { flow_id: '' },
                )
              }
            >
              <option value="block">Componente deste fluxo</option>
              <option value="flow">Outro fluxo</option>
              <option value="variable">Fluxo por variável</option>
            </select>
          </label>
          {c.variable !== undefined ? (
            variable('variable', 'Variável de fluxo')
          ) : c.flow_id !== undefined ? (
            select('flow_id', 'Fluxo', [['', 'Selecione'], ...flows.map((f) => [f.id, f.name])])
          ) : (
            <>
              <label>
                Filtrar destino
                <input
                  type="search"
                  value={filter}
                  onChange={(e) => setFilter(e.target.value)}
                  placeholder="Nome, texto ou ID"
                />
              </label>
              {select('node_id', 'Componente de destino', [
                ['', 'Escolha o bloco'],
                ...g.nodes
                  .filter((t) => t.id !== n.id && t.type !== 'start')
                  .map((t) => {
                    const hint =
                      t.type === 'handoff'
                        ? data.services.find((s) => s.id === t.config.service)?.nome
                        : t.config.title || t.config.text
                    return [
                      t.id,
                      [components[t.type][0], t.id, hint?.slice(0, 55)].filter(Boolean).join(' · '),
                    ]
                  })
                  .filter(
                    ([id, title]) =>
                      id === c.node_id || title.toLowerCase().includes(filter.toLowerCase().trim()),
                  ),
              ])}
              {target ? (
                <button type="button" onClick={() => locate(target)}>
                  Ir para {target.id}
                  <ArrowUpRight />
                </button>
              ) : (
                <small>O salto é direto, sem desenhar uma seta.</small>
              )}
            </>
          )}
          <table>
            <tbody>
              {flows
                .filter((f) => f.id === (c.flow_id || data.globals.find((v) => v.name === c.variable)?.value))
                .map((f) => (
                  <tr key={f.id}>
                    <td>{f.name}</td>
                    <td>
                      <button onClick={() => go(f.id)}>
                        Ir para <ArrowUpRight />
                      </button>
                    </td>
                  </tr>
                ))}
            </tbody>
          </table>
        </>
      )}
      {k === 'handoff' && (
        <>
          {select('service', 'Serviço', [['', 'Selecione'], ...data.services.map((s) => [s.id, s.nome])])}
          {select('agent', 'Agente', [
            ['', 'Fila de atendimento'],
            ...data.agents.map((a) => [a.id, a.name]),
          ])}
          {check('priority', 'Fila prioritária')}
          {variable('overflow', 'Transbordo por variável')}
          {check('survey', 'Pesquisa ao encerrar')}
          {field('message', 'Aviso de transferência')}
          {field('away', 'Fora do horário')}
        </>
      )}
      {k === 'wait' && field('seconds', 'Espera em segundos', 'number', '0')}
      {k === 'hours' &&
        select('shift', 'Grupo de horário', [
          ['', 'Padrão da empresa'],
          ...data.shifts.map((s) => [s.id, s.name]),
        ])}
      {k === 'finish' && (
        <>
          {field('result', 'Tipo de encerramento', 'text', 'encerrado')}
          {field('category', 'Categoria')}
          {check('survey', 'Pesquisa ao encerrar')}
          {field('tags', 'Tags separadas por vírgula')}
        </>
      )}
    </fieldset>
  )
}
