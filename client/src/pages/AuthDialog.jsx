import { useState } from 'react';
import { api } from '../services/api';

export default function AuthDialog({ mode, onClose, onSuccess }) {
  const [form, setForm] = useState({ name: '', email: '', password: '' });
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);

  async function submit(event) {
    event.preventDefault();
    setBusy(true); setError('');
    try {
      const path = mode === 'register' ? '/auth/register' : '/auth/login';
      const result = await api(path, { method: 'POST', body: JSON.stringify(form) });
      localStorage.setItem('outageToken', result.token);
      localStorage.setItem('outageUser', JSON.stringify(result.user));
      onSuccess(result.user);
    } catch (err) { setError(err.error?.message || 'Unable to sign in.'); }
    finally { setBusy(false); }
  }

  return (
    <div className="dialog-backdrop" role="presentation" onMouseDown={event => event.target === event.currentTarget && onClose()}>
      <section className="dialog" role="dialog" aria-modal="true" aria-labelledby="auth-title">
        <div className="dialog-heading"><h2 id="auth-title">{mode === 'register' ? 'Create account' : 'Sign in'}</h2><button className="icon-btn" onClick={onClose} aria-label="Close">×</button></div>
        <form onSubmit={submit}>
          {mode === 'register' && <label>Name<input required minLength="2" maxLength="60" value={form.name} onChange={e => setForm({ ...form, name: e.target.value })} /></label>}
          <label>Email<input required type="email" value={form.email} onChange={e => setForm({ ...form, email: e.target.value })} /></label>
          <label>Password<input required type="password" minLength="8" value={form.password} onChange={e => setForm({ ...form, password: e.target.value })} /></label>
          {error && <p className="form-error" role="alert">{error}</p>}
          <button className="btn primary" disabled={busy}>{busy ? 'Please wait...' : mode === 'register' ? 'Create account' : 'Sign in'}</button>
        </form>
        {mode === 'login' && <p className="demo-credentials">Demo desk: <code>desk@example.com</code> / <code>desk1234</code></p>}
      </section>
    </div>
  );
}
