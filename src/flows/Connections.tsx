import { useState } from 'react'
import { Plus, ShieldCheck, X } from 'lucide-react'
import { api, components, type Catalog, type Config, type Kind } from './model'
const base = { url: '', health: '', token: '' }
const models: Record<string, Config> = {
  rest: { ...base, method: 'GET', auth: 'none', user: '', keyName: '', headers: {}, body: {}, filter: '' },
  bot: { provider: 'gateway', ...base, bot: '' },
  mysql: {
    host: '',
    database: '',
    user: '',
    password: '',
    table: '',
    columns: ['id'],
    where: {},
    sort: '',
    insert: {},
    writeUser: '',
    writePassword: '',
  },
  sheets: { sheet: '', tab: '', token: '' },
  morpheus: {
    ...base,
    model: '',
    instructions: '',
    prompt: '',
    pricePerMillion: '',
    maxCost: '',
    noTraining: false,
  },
  genesys: { ...base, userData: {}, fields: {} },
}
const labels: Record<string, string> = {
  url: 'Endpoint HTTPS',
  health: 'Teste GET no mesmo domínio · retorna {"ok":true}',
  token: 'Token, senha ou chave',
  method: 'Método autorizado',
  auth: 'Autorização',
  user: 'Usuário',
  keyName: 'Cabeçalho da chave',
  headers: 'Cabeçalhos · JSON',
  body: 'Corpo · JSON com {#variavel}',
  filter: 'Caminho base da resposta',
  provider: 'Provedor',
  bot: 'Identificador do bot ou projeto Dialogflow ES',
  host: 'Servidor',
  database: 'Banco',
  password: 'Senha',
  table: 'Tabela autorizada',
  columns: 'Colunas permitidas · lista JSON',
  where: 'Condições · JSON coluna → variável',
  sort: 'Coluna de ordenação',
  insert: 'Inserção opcional · JSON coluna → variável',
  writeUser: 'Usuário de escrita',
  writePassword: 'Senha de escrita',
  sheet: 'ID ou URL da planilha',
  tab: 'Aba',
  model: 'Modelo',
  instructions: 'Instruções',
  prompt: 'Prompt',
  pricePerMillion: 'Preço máximo por milhão de tokens',
  maxCost: 'Orçamento por execução',
  noTraining: 'Contrato sem treinamento verificado',
  userData: 'userData · JSON',
  fields: 'Campos adicionais · JSON',
}
const results: Record<string, string> = {
  disabled: 'Habilite a flag no servidor.',
  ok: 'Teste aprovado',
  health: 'Configure o endpoint de teste no mesmo domínio.',
  invalid: 'Confira o formato da resposta.',
  timeout: 'Tempo esgotado. Verifique a rede.',
  error: 'Confira acesso, domínio, credenciais e formato.',
}
export function Connections({ data, refresh }: { data: Catalog; refresh: () => Promise<unknown> }) {
  const [draft, set] = useState<Config>(),
    [busy, wait] = useState(false),
    [error, warn] = useState('')
  function start(type: string, name = '', id?: string) {
    warn('')
    set({
      id,
      type,
      name,
      values: Object.fromEntries(
        Object.entries(models[type]).map(([k, v]) => [k, typeof v === 'object' ? JSON.stringify(v) : v]),
      ),
    })
  }
  async function act(action: string, id?: string) {
    wait(true)
    warn('')
    try {
      const payload: Config = { action, id }
      if (action === 'save' && draft) {
        const config: Config = {}
        for (const [key, value] of Object.entries(draft.values)) {
          if (draft.values.provider === 'dialogflow' && ['url', 'health'].includes(key)) continue
          if (
            value === '' ||
            value === '{}' ||
            (draft.type === 'rest' &&
              ((key === 'user' && draft.values.auth !== 'basic') ||
                (key === 'keyName' && draft.values.auth !== 'key') ||
                (key === 'token' && draft.values.auth === 'none')))
          )
            continue
          if (typeof models[draft.type][key] === 'object') {
            try {
              config[key] = JSON.parse(String(value))
            } catch {
              throw Error('Revise o JSON de ' + labels[key])
            }
          } else config[key] = value
        }
        Object.assign(payload, { name: draft.name, type: draft.type, config })
      }
      await api('/connections', payload)
      set(undefined)
      await refresh()
    } catch (e) {
      warn((e as Error).message)
    } finally {
      wait(false)
    }
  }
  const rows = data.connections ?? []
  return (
    <section className="fx-connections">
      <div className="fx-row">
        <h2>Conexões da unidade</h2>
        <button className="fx-primary" onClick={() => start('rest')}>
          <Plus />
          Nova conexão
        </button>
      </div>
      <p>As credenciais ficam no servidor. Após substituir a configuração, teste e ative novamente.</p>
      {!draft && error && <p role="alert">{error}</p>}
      <table>
        <thead>
          <tr>
            <th>Conexão</th>
            <th>Integração</th>
            <th>Estado</th>
            <th>Último teste</th>
            <th>Ações</th>
          </tr>
        </thead>
        <tbody>
          {rows.map((row) => (
            <tr key={row.id}>
              <td>
                <strong>{row.name}</strong>
                <details>
                  <summary>Auditoria</summary>
                  {row.audit
                    .slice()
                    .reverse()
                    .map((a: Config, i: number) => (
                      <p key={i}>
                        {new Date(a.at).toLocaleString('pt-BR')} · {a.action} · {a.actor}
                      </p>
                    ))}
                </details>
              </td>
              <td>{components[row.type][0]}</td>
              <td>{!row.enabled ? 'Bloqueada no servidor' : row.active ? 'Ativa' : 'Inativa'}</td>
              <td>
                {row.tested ? (
                  <>
                    {new Date(row.tested).toLocaleString('pt-BR')}
                    <br />
                    {results[row.result]}
                  </>
                ) : (
                  'Sem teste'
                )}
              </td>
              <td>
                <div className="fx-row">
                  <button disabled={busy} onClick={() => act('test', row.id)}>
                    Testar
                  </button>
                  <button
                    disabled={busy || (!row.active && (!row.enabled || row.result !== 'ok'))}
                    onClick={() => act(row.active ? 'disable' : 'activate', row.id)}
                  >
                    {row.active ? 'Inativar' : 'Ativar'}
                  </button>
                  <button disabled={busy} onClick={() => start(row.type, row.name, row.id)}>
                    Reconfigurar
                  </button>
                </div>
              </td>
            </tr>
          ))}
          {!rows.length && (
            <tr>
              <td colSpan={5}>Nenhuma conexão cadastrada nesta unidade.</td>
            </tr>
          )}
        </tbody>
      </table>
      {draft && (
        <div className="fx-connect-back">
          <form
            role="dialog"
            aria-label="Configurar conexão"
            autoComplete="off"
            className="fx-fields"
            onSubmit={(e) => {
              e.preventDefault()
              void act('save', draft.id)
            }}
          >
            <div className="fx-row">
              <ShieldCheck />
              <h2>{draft.id ? 'Substituir configuração' : 'Nova conexão'}</h2>
              <button
                type="button"
                aria-label="Fechar"
                onClick={() => {
                  set(undefined)
                  warn('')
                }}
              >
                <X />
              </button>
            </div>
            <label>
              Integração
              <select disabled={!!draft.id} value={draft.type} onChange={(e) => start(e.target.value, draft.name)}>
                {Object.keys(models).map((k) => (
                  <option key={k} value={k}>
                    {components[k as Kind][0]}
                  </option>
                ))}
              </select>
            </label>
            <label>
              Nome da conexão
              <input
                required
                maxLength={80}
                value={draft.name}
                onChange={(e) => set({ ...draft, name: e.target.value })}
              />
            </label>
            {Object.keys(models[draft.type]).map((k) => {
              if (draft.values.provider === 'dialogflow' && ['url', 'health'].includes(k)) return null
              const v = draft.values[k],
                update = (x: unknown) => set({ ...draft, values: { ...draft.values, [k]: x } })
              if (
                draft.type === 'rest' &&
                ((k === 'token' && draft.values.auth === 'none') ||
                  (k === 'keyName' && draft.values.auth !== 'key') ||
                  (k === 'user' && draft.values.auth !== 'basic') ||
                  (k === 'body' && draft.values.method === 'GET'))
              )
                return null
              return (
                <label key={k}>
                  {labels[k]}
                  {k === 'provider' || k === 'auth' || k === 'method' ? (
                    <select value={v} onChange={(e) => update(e.target.value)}>
                      {(k === 'provider'
                        ? ['gateway', 'dialogflow']
                        : k === 'auth'
                          ? ['none', 'basic', 'bearer', 'key']
                          : ['GET', 'POST']
                      ).map((t) => (
                        <option key={t}>{t}</option>
                      ))}
                    </select>
                  ) : typeof v === 'boolean' ? (
                    <input type="checkbox" checked={v} onChange={(e) => update(e.target.checked)} />
                  ) : typeof models[draft.type][k] === 'object' || ['prompt', 'instructions'].includes(k) ? (
                    <textarea spellCheck={false} rows={2} value={v} onChange={(e) => update(e.target.value)} />
                  ) : (
                    <input
                      autoComplete="off"
                      type={/password|token/i.test(k) ? 'password' : 'text'}
                      value={v}
                      onChange={(e) => update(e.target.value)}
                    />
                  )}
                </label>
              )
            })}
            {error && <p role="alert">{error}</p>}
            <button className="fx-primary" disabled={busy}>
              Salvar como inativa
            </button>
          </form>
        </div>
      )}
    </section>
  )
}
