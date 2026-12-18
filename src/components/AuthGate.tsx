import React, { useState } from 'react';
import { Eye, EyeOff } from 'lucide-react';
import { NexoLogo } from './MarcaCorporativa';
import './glass-login.css'
export interface AuthUser {
  id: string;
  name: string;
  email: string;
  role: string;
}
export function AuthGate({onAuthenticated,microsoft}:{onAuthenticated:(user:AuthUser)=>void;microsoft:boolean}){
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [showPwd, setShowPwd] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(() => {
    const code = new URLSearchParams(location.search).get('acesso')
    if (code === 'indisponivel') return 'O acesso Microsoft ainda não foi configurado pela TI. Use seu e-mail e senha.'
    if (code === 'negado') return 'Não foi possível validar essa conta Microsoft. Tente novamente ou consulte a TI.'
    return ''
  });
  const [help, setHelp] = useState(false);

  const handleLogin = async (e: React.FormEvent) => {
    e.preventDefault();
    setError('');
    setBusy(true);
    try {
      const res = await fetch('/api/auth/login', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ email, password }),
      });
      const json = await res.json().catch(() => ({}));
      if (!res.ok) throw new Error(json.error || `Erro HTTP ${res.status}`);
      onAuthenticated(json.user);
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao entrar.');
    } finally {
      setBusy(false);
    }
  };

  return (
    <main className="it-login">
      <form className="glass-card" onSubmit={handleLogin}>
        <div className="glass-local"><h1>NEXO</h1>
        <span>Leal Moreira</span>
        {error && <div className="glass-error" role="alert">{error}</div>}
        <label htmlFor="login-email">E-mail</label>
        <input id="login-email" type="email" autoComplete="username" placeholder="seu.nome@empresa.com.br"
          value={email} onChange={e=>setEmail(e.target.value)} required/>
        <label htmlFor="login-password">Senha</label>
        <div className="glass-password">
          <input id="login-password" type={showPwd ? 'text' : 'password'} autoComplete="current-password"
            placeholder="Digite sua senha" value={password} onChange={e=>setPassword(e.target.value)} required/>
          <button type="button" aria-label={showPwd?'Ocultar senha':'Mostrar senha'} onClick={()=>setShowPwd(!showPwd)}>
            {showPwd?<EyeOff size={17}/>:<Eye size={17}/>}
          </button>
        </div>
        <button type="button" aria-expanded={help} className="glass-help" onClick={()=>setHelp(!help)}>Esqueci minha senha</button>
        {help&&<p role="status">Para redefinir sua senha local, solicite ajuda à TI da empresa. Para a conta Microsoft, use a recuperação no portal corporativo.</p>}
        <button type="submit" className="glass-submit" disabled={busy}>{busy?'Verificando…':'Entrar'}</button>
        </div><div className="glass-company"><NexoLogo size={31} /><strong>Acesso corporativo</strong><span>Use sua conta de trabalho.</span>
        {!microsoft?<span>Acesso ao NEXO</span>:<a className="glass-entra" href="/api/auth/microsoft">
          <svg width="18" height="18" viewBox="0 0 21 21" aria-hidden="true"><path fill="#f25022" d="M0 0h10v10H0z"/><path fill="#7fba00" d="M11 0h10v10H11z"/><path fill="#00a4ef" d="M0 11h10v10H0z"/><path fill="#ffb900" d="M11 11h10v10H11z"/></svg>
          Entrar com a Microsoft
        </a>}</div>
      </form>
    </main>
  );
};
