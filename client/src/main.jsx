import React, { useEffect, useMemo, useState } from 'react';
import { createRoot } from 'react-dom/client';
import './styles.css';
import { api } from './services/api';
import OutageCard from './components/OutageCard';
import { Loading, Empty, ErrorState } from './components/States';
import AuthDialog from './pages/AuthDialog';

const blankReport = { zone: '', reporterName: '', email: '', severity: 'partial', description: '', startedAt: '', services: [] };

function App() {
  const [outages, setOutages] = useState([]);
  const [summary, setSummary] = useState(null);
  const [lookups, setLookups] = useState({ zones: [], services: [] });
  const [filters, setFilters] = useState({ q: '', zone: '', status: '', service: '', sort: 'newest' });
  const [state, setState] = useState('loading');
  const [error, setError] = useState('');
  const [auth, setAuth] = useState(() => JSON.parse(localStorage.getItem('outageUser') || 'null'));
  const [authMode, setAuthMode] = useState(null);
  const [report, setReport] = useState(blankReport);
  const [editingId, setEditingId] = useState(null);
  const [deskId, setDeskId] = useState(null);
  const [deskUpdate, setDeskUpdate] = useState({ status: 'crew', note: '', etrAt: '', etrNote: '' });
  const [subscriptions, setSubscriptions] = useState([]);
  const [toast, setToast] = useState('');

  async function load() {
    setState('loading'); setError('');
    try {
      const params = new URLSearchParams();
      Object.entries(filters).forEach(([key, value]) => value && params.set(key, value));
      const [list, stats, lookup] = await Promise.all([
        api(`/outages?${params}`),
        api('/outages/summary'),
        lookups.zones.length ? Promise.resolve(lookups) : api('/outages/lookups')
      ]);
      setOutages(list.data); setSummary(stats); setLookups(lookup);
      setState(list.data.length ? 'success' : 'empty');
    } catch (err) {
      setError(err.error?.message || 'The API is unavailable.');
      setState('error');
    }
  }

  useEffect(() => { load(); }, []);
  useEffect(() => {
    const timeout = setTimeout(load, 250);
    return () => clearTimeout(timeout);
  }, [filters]);

  useEffect(() => {
    if (!auth) return;
    api('/subscriptions').then(result => setSubscriptions(result.data)).catch(() => setSubscriptions([]));
  }, [auth]);

  useEffect(() => {
    if (!toast) return;
    const timeout = setTimeout(() => setToast(''), 3500);
    return () => clearTimeout(timeout);
  }, [toast]);

  function signOut() {
    localStorage.removeItem('outageToken'); localStorage.removeItem('outageUser');
    setAuth(null);
  }

  async function submitReport(event) {
    event.preventDefault();
    try {
      const body = {
        ...report,
        startedAt: report.startedAt ? new Date(report.startedAt).toISOString() : null
      };
      if (editingId) await api(`/outages/${editingId}`, { method: 'PUT', body: JSON.stringify(body) });
      else await api('/outages', { method: 'POST', body: JSON.stringify(body) });
      setReport(blankReport); setEditingId(null); setToast(editingId ? 'Report updated.' : 'Report submitted.');
      load();
    } catch (err) { setToast(err.error?.message || 'Could not save the report.'); }
  }

  async function confirm(id) {
    try { await api(`/outages/${id}/confirm`, { method: 'POST', body: '{}' }); setToast('Confirmation added.'); load(); }
    catch (err) { setToast(err.error?.message || 'Could not confirm.'); }
  }

  async function remove(id) {
    if (!window.confirm('Delete this outage report?')) return;
    try { await api(`/outages/${id}`, { method: 'DELETE' }); setToast('Report deleted.'); load(); }
    catch (err) { setToast(err.error?.message || 'Could not delete.'); }
  }

  function edit(outage) {
    setEditingId(outage._id);
    setReport({
      zone: outage.zone, reporterName: outage.reporterName, email: outage.email || '',
      severity: outage.severity, description: outage.description,
      startedAt: outage.startedAt ? new Date(outage.startedAt).toISOString().slice(0, 16) : '', services: outage.services || []
    });
    document.querySelector('#report-form')?.scrollIntoView({ behavior: 'smooth' });
  }

  async function saveDeskUpdate(event) {
    event.preventDefault();
    try {
      await api(`/outages/${deskId}/updates`, { method: 'POST', body: JSON.stringify(deskUpdate) });
      setDeskId(null); setToast('Desk update published.'); load();
    } catch (err) { setToast(err.error?.message || 'Could not publish update.'); }
  }

  async function toggleSubscription(zone) {
    const next = subscriptions.includes(zone) ? subscriptions.filter(code => code !== zone) : [...subscriptions, zone];
    try { const result = await api('/subscriptions', { method: 'PUT', body: JSON.stringify({ zones: next }) }); setSubscriptions(result.data); setToast('Zone subscriptions updated.'); }
    catch (err) { setToast(err.error?.message || 'Sign in to manage subscriptions.'); }
  }

  const activeFilterCount = useMemo(() => Object.entries(filters).filter(([key, value]) => key !== 'sort' && value).length, [filters]);

  return (
    <>
      <header className="site-header">
        <div className="wrap header-inner">
          <div><p className="eyebrow">CS344 • Assignment 3</p><h1>Power Outage Update Board</h1></div>
          <nav aria-label="Account">
            {auth ? <><span className="role">{auth.role}</span><span>{auth.name}</span><button className="btn ghost" onClick={signOut}>Sign out</button></> :
              <><button className="btn ghost" onClick={() => setAuthMode('login')}>Sign in</button><button className="btn" onClick={() => setAuthMode('register')}>Create account</button></>}
          </nav>
        </div>
      </header>

      <main className="wrap">
        {summary && <section className="stats" aria-label="Situation summary">
          <div><span>Active outages</span><strong>{summary.active}</strong></div>
          <div><span>Awaiting verification</span><strong>{summary.awaitingVerification}</strong></div>
          <div><span>Average restoration</span><strong>{summary.averageRestorationHours == null ? '—' : `${summary.averageRestorationHours}h`}</strong></div>
          <div><span>Most affected zone</span><strong>{summary.topZone?.zone || 'None'}</strong></div>
        </section>}

        <div className="layout">
          <section className="board" aria-labelledby="board-title">
            <div className="section-heading"><div><p className="eyebrow">Live reports</p><h2 id="board-title">Outage reports</h2></div><span>{activeFilterCount} active filter(s)</span></div>
            <form className="filters" role="search" onSubmit={event => event.preventDefault()}>
              <label>Search<input type="search" value={filters.q} onChange={e => setFilters({ ...filters, q: e.target.value })} placeholder="Name or description" /></label>
              <label>Zone<select value={filters.zone} onChange={e => setFilters({ ...filters, zone: e.target.value })}><option value="">All zones</option>{lookups.zones.map(zone => <option key={zone.code} value={zone.code}>{zone.name}</option>)}</select></label>
              <label>Status<select value={filters.status} onChange={e => setFilters({ ...filters, status: e.target.value })}><option value="">All statuses</option>{['active','reported','verified','crew','restored'].map(status => <option key={status}>{status}</option>)}</select></label>
              <label>Affected service<select value={filters.service} onChange={e => setFilters({ ...filters, service: e.target.value })}><option value="">Any service</option>{lookups.services.map(service => <option key={service.key} value={service.key}>{service.label}</option>)}</select></label>
              <label>Sort<select value={filters.sort} onChange={e => setFilters({ ...filters, sort: e.target.value })}><option value="newest">Newest</option><option value="longest">Longest outage</option><option value="confirmed">Most confirmations</option></select></label>
              <button type="button" className="btn ghost" onClick={() => setFilters({ q: '', zone: '', status: '', service: '', sort: 'newest' })}>Clear</button>
            </form>

            {auth && <section className="subscriptions" aria-labelledby="subscription-title"><h3 id="subscription-title">New feature: zone subscriptions</h3><p>Choose zones you want to follow.</p><div>{lookups.zones.map(zone => <button key={zone.code} className={`tag-button ${subscriptions.includes(zone.code) ? 'selected' : ''}`} onClick={() => toggleSubscription(zone.code)} aria-pressed={subscriptions.includes(zone.code)}>{zone.name}</button>)}</div></section>}

            {state === 'loading' && <Loading />}
            {state === 'error' && <ErrorState message={error} onRetry={load} />}
            {state === 'empty' && <Empty onReset={() => setFilters({ q: '', zone: '', status: '', service: '', sort: 'newest' })} />}
            {state === 'success' && <div className="outage-list">{outages.map(outage => <OutageCard key={outage._id} outage={outage} user={auth} onConfirm={confirm} onEdit={edit} onDelete={remove} onDeskUpdate={value => { setDeskId(value._id); setDeskUpdate({ status: value.status === 'reported' ? 'verified' : 'crew', note: '', etrAt: '', etrNote: '' }); }} />)}</div>}
          </section>

          <aside className="sidebar">
            <section className="panel" id="report-form">
              <p className="eyebrow">{editingId ? 'Owner edit' : 'Create report'}</p><h2>{editingId ? 'Edit outage' : 'Report an outage'}</h2>
              {!auth && <p className="notice">Sign in or create an account before submitting.</p>}
              <form onSubmit={submitReport}>
                <label>Zone<select required value={report.zone} disabled={!auth || Boolean(editingId)} onChange={e => setReport({ ...report, zone: e.target.value })}><option value="">Choose zone</option>{lookups.zones.map(zone => <option key={zone.code} value={zone.code}>{zone.name}</option>)}</select></label>
                <label>Your name<input required minLength="2" maxLength="60" value={report.reporterName} disabled={!auth} onChange={e => setReport({ ...report, reporterName: e.target.value })} /></label>
                <label>Email<input type="email" maxLength="80" value={report.email} disabled={!auth} onChange={e => setReport({ ...report, email: e.target.value })} /></label>
                <label>Started at<input required type="datetime-local" value={report.startedAt} disabled={!auth || Boolean(editingId)} onChange={e => setReport({ ...report, startedAt: e.target.value })} /></label>
                <fieldset disabled={!auth}><legend>Severity</legend><label className="choice"><input type="radio" name="severity" checked={report.severity === 'partial'} onChange={() => setReport({ ...report, severity: 'partial' })} /> Partial</label><label className="choice"><input type="radio" name="severity" checked={report.severity === 'full'} onChange={() => setReport({ ...report, severity: 'full' })} /> Full</label></fieldset>
                <fieldset disabled={!auth}><legend>Affected services</legend>{lookups.services.map(service => <label className="choice" key={service.key}><input type="checkbox" checked={report.services.includes(service.key)} onChange={e => setReport({ ...report, services: e.target.checked ? [...report.services, service.key] : report.services.filter(key => key !== service.key) })} /> {service.label}</label>)}</fieldset>
                <label>What are you seeing?<textarea required minLength="10" maxLength="280" rows="4" value={report.description} disabled={!auth} onChange={e => setReport({ ...report, description: e.target.value })} /></label>
                <div className="form-actions"><button className="btn primary" disabled={!auth}>{editingId ? 'Save changes' : 'Submit report'}</button>{editingId && <button type="button" className="btn ghost" onClick={() => { setEditingId(null); setReport(blankReport); }}>Cancel</button>}</div>
              </form>
            </section>

            {deskId && <section className="panel"><p className="eyebrow">Utility desk</p><h2>Status update</h2><form onSubmit={saveDeskUpdate}><label>Status<select value={deskUpdate.status} onChange={e => setDeskUpdate({ ...deskUpdate, status: e.target.value })}><option value="reported">Reported</option><option value="verified">Verified</option><option value="crew">Crew on site</option><option value="restored">Restored</option></select></label><label>Update note<textarea required maxLength="280" value={deskUpdate.note} onChange={e => setDeskUpdate({ ...deskUpdate, note: e.target.value })} /></label><label>Estimated restoration<input type="datetime-local" value={deskUpdate.etrAt} onChange={e => setDeskUpdate({ ...deskUpdate, etrAt: e.target.value })} /></label><label>Estimate note<input value={deskUpdate.etrNote} onChange={e => setDeskUpdate({ ...deskUpdate, etrNote: e.target.value })} /></label><div className="form-actions"><button className="btn primary">Publish</button><button type="button" className="btn ghost" onClick={() => setDeskId(null)}>Cancel</button></div></form></section>}
          </aside>
        </div>
      </main>

      {authMode && <AuthDialog mode={authMode} onClose={() => setAuthMode(null)} onSuccess={user => { setAuth(user); setAuthMode(null); }} />}
      {toast && <div className="toast" role="status">{toast}</div>}
    </>
  );
}

createRoot(document.getElementById('root')).render(<React.StrictMode><App /></React.StrictMode>);
