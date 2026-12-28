import { usePageTitle } from '../lib/usePageTitle'
import React, { useState } from 'react'
import { Eye, EyeOff } from 'lucide-react'
import { LoginIllustration } from './LoginIllustration'
import { NexoMark } from './NexoMark'
import { NexoLogo } from './MarcaCorporativa'
import './glass-login.css'
export interface AuthUser {
  id: string
  name: string
  email: string
  role: string
}
export function AuthGate({
  onAuthenticated,
}: {
  onAuthenticated: (user: AuthUser) => void
}) {
  const [email, setEmail] = useState('')
  usePageTitle('Login')
  const [password, setPassword] = useState('')
  const [showPwd, setShowPwd] = useState(false)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [help, setHelp] = useState(false)

  const handleLogin = async (e: React.FormEvent) => {
    e.preventDefault()
    setError('')
    setBusy(true)
    try {
      const res = await fetch('/api/auth/login', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ email, password }),
      })
      const json = await res.json().catch(() => ({}))
      if (!res.ok) throw new Error(json.error || `Erro HTTP ${res.status}`)
      onAuthenticated(json.user)
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao entrar.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <main className="it-login">
      <div className="login-layout">
        <section className="login-intro">
          <h1>
            <NexoMark wordmark />
            <span>Sistema de atendimento omnichannel</span>
          </h1>
          <LoginIllustration />
        </section>
        <div className="login-column">
          <form className="glass-card" onSubmit={handleLogin} aria-labelledby="login-heading">
            <h2 id="login-heading">Login</h2>
            {error && (
              <div className="glass-error" role="alert">
                {error}
              </div>
            )}
            <label htmlFor="login-email">E-mail</label>
            <input
              id="login-email"
              type="email"
              autoComplete="username"
              placeholder="seu.nome@empresa.com.br"
              value={email}
              onChange={(e) => setEmail(e.target.value)}
              required
            />
            <label htmlFor="login-password">Senha</label>
            <div className="glass-password">
              <input
                id="login-password"
                type={showPwd ? 'text' : 'password'}
                autoComplete="current-password"
                placeholder="Digite sua senha"
                value={password}
                onChange={(e) => setPassword(e.target.value)}
                required
              />
              <button
                type="button"
                aria-controls="login-password"
                aria-label={showPwd ? 'Ocultar senha' : 'Mostrar senha'}
                onClick={() => setShowPwd(!showPwd)}
              >
                {showPwd ? <EyeOff size={17} /> : <Eye size={17} />}
              </button>
            </div>
            <button type="button" aria-expanded={help} className="glass-help" onClick={() => setHelp(!help)}>
              Esqueci minha senha
            </button>
            {help && (
              <p role="status">
                Para redefinir sua senha, solicite ajuda à TI da empresa.
              </p>
            )}
            <button type="submit" className="glass-submit" disabled={busy}>
              {busy ? 'Verificando…' : 'Entrar'}
            </button>
          </form>
          <footer className="login-credit">
            Desenvolvido por <NexoLogo size={11} />
          </footer>
        </div>
      </div>
    </main>
  )
}
