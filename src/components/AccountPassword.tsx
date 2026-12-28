import { useRef, useState, type FormEvent } from 'react'
import { createPortal } from 'react-dom'
import { KeyRound, LockKeyhole, ShieldCheck, X } from 'lucide-react'
import { guardarUnidadeDaAba } from '../lib/unidade-da-aba'
import './account-password.css'

function estimate(value: string) {
  const length = Array.from(value.trim()).length
  const bytes = new TextEncoder().encode(value).length
  if (bytes > 72) return { level: 1, text: 'Limite de 72 bytes excedido. Encurte a frase.' }
  if (length < 15) return { level: 1, text: 'Mínimo de 15 caracteres. Faltam ' + (15 - length) + '.' }
  if (new Set(value.toLowerCase()).size < 6 || /^(.{1,12})\1+$/u.test(value))
    return { level: 1, text: 'Pouca variedade. Experimente combinar palavras diferentes.' }
  if (length < 20) return { level: 2, text: 'Comprimento suficiente. Prefira uma frase exclusiva.' }
  return { level: 3, text: 'Boa extensão. A verificação de vazamentos ocorre ao salvar.' }
}

export function PasswordMeter({ value }: { value: string }) {
  const { level, text } = estimate(value)
  return (
    <div className="nx-phrase" data-level={value ? level : 0}>
      <div aria-hidden="true">
        <i />
        <i />
        <i />
      </div>
      <span aria-live="polite">
        {value ? text : 'Use 15 caracteres ou mais. Combine palavras sem relação entre si.'}
      </span>
    </div>
  )
}

export function AccountPassword() {
  const modal = useRef<HTMLDialogElement>(null)
  const [password, setPassword] = useState('')
  const [error, warn] = useState('')
  const [busy, lock] = useState(false)
  function close() {
    if (!busy) modal.current?.close()
  }
  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    if (busy) return
    const body = Object.fromEntries(new FormData(e.currentTarget))
    if (body.password_confirmation !== password) return warn('A confirmação não corresponde à nova senha.')
    if (body.current_password === password) return warn('Escolha uma senha diferente da atual.')
    if (Array.from(password.trim()).length < 15 || new TextEncoder().encode(password).length > 72)
      return warn(estimate(password).text)
    lock(true)
    warn('')
    try {
      const r = await fetch('/api/auth/password', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify(body),
      })
      const data = await r.json().catch(() => null)
      if (!r.ok || data?.ok !== true) {
        if (r.status === 429) return warn('Muitas tentativas. Aguarde um minuto antes de tentar novamente.')
        if (r.status === 503)
          return warn('A consulta de vazamentos está indisponível. Tente novamente mais tarde.')
        return warn(
          r.status === 422 || r.status === 409
            ? data?.error || 'Confira os dados informados.'
            : 'Não foi possível confirmar a troca de senha.',
        )
      }
      guardarUnidadeDaAba(null)
      location.replace('/')
    } catch {
      warn('Não foi possível confirmar a troca. Confira a conexão e tente entrar novamente.')
    } finally {
      lock(false)
    }
  }
  return (
    <>
      <button
        className="nx-change-key"
        type="button"
        aria-label="Alterar minha senha"
        title="Alterar minha senha"
        onClick={() => modal.current?.showModal()}
      >
        <KeyRound size={18} />
      </button>
      {createPortal(
        <dialog
          className="nx-password-dialog"
          ref={modal}
          aria-labelledby="nx-pass-title"
          onCancel={(e) => {
            if (busy) e.preventDefault()
          }}
          onClose={() => {
            modal.current?.querySelector('form')?.reset()
            setPassword('')
            warn('')
          }}
        >
          <form onSubmit={submit}>
            <div className="nx-pass-title">
              <LockKeyhole size={20} />
              <h2 id="nx-pass-title">Alterar minha senha</h2>
              <button type="button" aria-label="Fechar" disabled={busy} onClick={close}>
                <X size={18} />
              </button>
            </div>
            <label>
              Senha atual
              <input type="password" required name="current_password" autoComplete="current-password" />
            </label>
            <label>
              Nova senha
              <input
                type="password"
                required
                name="password"
                value={password}
                autoComplete="new-password"
                onChange={(e) => {
                  setPassword(e.target.value)
                  warn('')
                }}
              />
            </label>
            <PasswordMeter value={password} />
            <label>
              Confirmar nova senha
              <input type="password" required name="password_confirmation" autoComplete="new-password" />
            </label>
            <p>
              <ShieldCheck size={18} />
              Ao salvar, você sairá de todos os dispositivos. Entre novamente com a nova senha.
            </p>
            {error && <div role="alert">{error}</div>}
            <div className="nx-pass-buttons">
              <button type="button" disabled={busy} onClick={close}>
                Cancelar
              </button>
              <button disabled={busy}>{busy ? 'Verificando…' : 'Alterar senha'}</button>
            </div>
          </form>
        </dialog>,
        document.body,
      )}
    </>
  )
}
