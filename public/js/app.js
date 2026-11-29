/* app.js - Power Outage Update Board, Assignment 2.
   All data now comes from the PHP JSON API using fetch() and async/await.
   User-controlled text is only ever inserted with textContent (see h()),
   never innerHTML. localStorage holds a single non-sensitive preference
   (the chosen sort order). */
'use strict';

/* ---------- State ---------- */
const state = {
  csrf: document.querySelector('meta[name="csrf-token"]')?.content || '',
  role: 'visitor',
  deskEnabled: true,
  zones: [],
  services: [],
  threshold: 3,
  offsetMs: 0,            // server time minus device time, corrects a wrong device clock
  items: [],
  loaded: false,          // has the list loaded at least once?
  editingId: null,
  allowDuplicate: false,
  duplicateId: null,
  openDetailId: null
};
let listAbort = null;
let debounceTimer = null;

const STATUS_LABEL = { reported: 'Reported', verified: 'Verified', crew: 'Crew on site', restored: 'Restored' };
const STATUS_ORDER = ['reported', 'verified', 'crew', 'restored'];
const SORT_PREF_KEY = 'outageBoard.sortPreference';

/* ---------- Helpers ---------- */
const $ = (sel, root = document) => root.querySelector(sel);

function h(tag, attrs = {}, ...children) {
  const el = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs)) {
    if (v === false || v == null) continue;
    if (k === 'class') el.className = v;
    else if (k.startsWith('on')) el.addEventListener(k.slice(2), v);
    else el.setAttribute(k, v === true ? '' : v);
  }
  for (const c of children.flat()) {
    if (c == null || c === false) continue;
    el.append(c.nodeType ? c : document.createTextNode(String(c)));
  }
  return el;
}

const MIN = 60 * 1000;
const nowMs = () => Date.now() + state.offsetMs;
const dateFmt = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' });
const fmtDate = iso => dateFmt.format(new Date(iso));

function fmtDuration(ms) {
  const total = Math.max(0, Math.round(ms / MIN));
  const d = Math.floor(total / 1440), hrs = Math.floor((total % 1440) / 60), m = total % 60;
  if (d) return `${d} d ${hrs} h`;
  if (hrs) return `${hrs} h ${m} min`;
  return `${m} min`;
}

function toLocalInput(date) {
  const p = n => String(n).padStart(2, '0');
  return `${date.getFullYear()}-${p(date.getMonth() + 1)}-${p(date.getDate())}T${p(date.getHours())}:${p(date.getMinutes())}`;
}

const serviceLabel = key => (state.services.find(s => s.key === key) || { label: key }).label;
const elapsedMs = r => (r.restoredAt ? new Date(r.restoredAt).getTime() : nowMs()) - new Date(r.startedAt).getTime();

function readPref() { try { return localStorage.getItem(SORT_PREF_KEY); } catch { return null; } }
function writePref(v) { try { localStorage.setItem(SORT_PREF_KEY, v); } catch { /* storage may be blocked */ } }

/* ---------- API layer (fetch + async/await) ---------- */
class ApiError extends Error {
  constructor(status, code, message, fields = {}, extra = {}) {
    super(message);
    this.status = status; this.code = code; this.fields = fields; this.extra = extra;
  }
}

async function api(path, { method = 'GET', body, signal } = {}, retried = false) {
  const headers = { Accept: 'application/json' };
  if (method !== 'GET') headers['X-CSRF-Token'] = state.csrf;
  if (body !== undefined) headers['Content-Type'] = 'application/json';

  let res;
  try {
    res = await fetch(`api.php/${path}`, {
      method, headers, credentials: 'same-origin', signal,
      body: body === undefined ? undefined : JSON.stringify(body)
    });
  } catch (err) {
    if (err.name === 'AbortError') throw err;
    throw new ApiError(0, 'network', 'Cannot reach the server. Check that it is running and your connection is working.');
  }
  if (res.status === 204) return null;

  let data = null;
  try { data = await res.json(); } catch { /* non-JSON body */ }
  if (!res.ok) {
    const e = data?.error || {};
    const { code, message, fields, ...extra } = e;
    // The CSRF token can go stale (e.g. session restarted): fetch a fresh one and retry once.
    if (code === 'csrf_failed' && !retried) {
      await loadSession();
      return api(path, { method, body, signal }, true);
    }
    throw new ApiError(res.status, code || 'http_error', message || `Request failed (${res.status}).`, fields || {}, extra);
  }
  return data;
}

/* ---------- UI helpers ---------- */
let toastTimer = null;
function toast(message, kind = 'ok') {
  const t = $('#toast');
  t.textContent = message;
  t.className = `toast toast-${kind}`;
  t.hidden = false;
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => { t.hidden = true; }, 4500);
}

function setView(view, errorText = '') {
  $('#state-loading').hidden = view !== 'loading';
  $('#state-error').hidden = view !== 'error';
  $('#empty-state').hidden = view !== 'empty';
  $('#outage-list').hidden = view !== 'list';
  if (view === 'error') $('#state-error-text').textContent = errorText;
}

function statusBadge(status) {
  return h('span', { class: `badge badge-${status}` }, STATUS_LABEL[status] || status);
}

function etrText(r) {
  if (r.status === 'restored') return `Restored ${fmtDate(r.restoredAt)}`;
  if (!r.etrAt) return 'Recovery estimate not yet available';
  const diff = new Date(r.etrAt).getTime() - nowMs();
  const rel = diff >= 0 ? `in ${fmtDuration(diff)}` : `overdue by ${fmtDuration(-diff)}`;
  return `Estimated recovery ${fmtDate(r.etrAt)} (${rel})`;
}

/* ---------- Session / lookups ---------- */
async function loadSession() {
  const data = await api('session');
  state.csrf = data.csrfToken;
  state.role = data.role;
  state.deskEnabled = data.deskEnabled;
  state.zones = data.zones;
  state.services = data.services;
  state.threshold = data.settings.verifyThreshold;
  state.offsetMs = new Date(data.serverTime).getTime() - Date.now();
  renderRole();
}

function renderRole() {
  const desk = state.role === 'desk';
  $('#role-badge').hidden = !desk;
  const btn = $('#desk-btn');
  btn.textContent = desk ? 'Sign out' : 'Utility desk sign-in';
  btn.hidden = !desk && !state.deskEnabled;
  $('#threshold').textContent = state.threshold;
}

function fillLookups() {
  const fill = (sel, items, v, l) => {
    const keep = sel.firstElementChild;           // keep the placeholder option
    sel.replaceChildren(keep, ...items.map(i => h('option', { value: i[v] }, i[l])));
  };
  fill($('#f-zone'), state.zones, 'code', 'name');
  fill($('#r-zone'), state.zones, 'code', 'name');
  fill($('#f-service'), state.services, 'key', 'label');
  $('#service-checks').replaceChildren(...state.services.map(s =>
    h('label', { class: 'choice' }, h('input', { type: 'checkbox', name: 'service', value: s.key }), ' ', s.label)));
}

/* ---------- Summary ---------- */
async function loadSummary() {
  try {
    const { data } = await api('summary');
    $('#stat-active').textContent = data.active;
    $('#stat-unverified').textContent = data.awaitingVerification;
    $('#stat-avg').textContent = data.avgRestorationSeconds == null ? 'No data' : fmtDuration(data.avgRestorationSeconds * 1000);
    $('#stat-zone').textContent = data.topZone ? `${data.topZone.name.split(' - ')[0]} (${data.topZone.count})` : 'None';
    $('#stats').setAttribute('aria-busy', 'false');
  } catch (err) {
    if (err.name !== 'AbortError') $('#stats').setAttribute('aria-busy', 'false');
  }
}

/* ---------- List ---------- */
function currentFilters() {
  const f = $('#filter-form');
  const params = new URLSearchParams();
  for (const name of ['q', 'zone', 'status', 'service', 'sort']) {
    const v = f.elements[name].value.trim();
    if (v) params.set(name, v);
  }
  return params.toString();
}

async function loadList({ silent = false } = {}) {
  if (listAbort) listAbort.abort();          // cancel a stale request (fast typing)
  listAbort = new AbortController();
  const { signal } = listAbort;
  const board = $('#board');

  if (!state.loaded && !silent) setView('loading');
  board.setAttribute('aria-busy', 'true');
  if (state.loaded && !silent) board.classList.add('is-refreshing');

  try {
    const qs = currentFilters();
    const res = await api(`outages${qs ? '?' + qs : ''}`, { signal });
    state.offsetMs = new Date(res.serverTime).getTime() - Date.now();
    state.items = res.data;
    state.loaded = true;
    renderList(res.meta);
  } catch (err) {
    if (err.name === 'AbortError') return;
    if (!state.loaded || !silent) setView('error', err.message);
    $('#result-count').textContent = '';
  } finally {
    if (!signal.aborted) {
      board.setAttribute('aria-busy', 'false');
      board.classList.remove('is-refreshing');
    }
  }
}

function renderList(meta) {
  const ul = $('#outage-list');
  ul.replaceChildren(...state.items.map(renderCard));
  setView(state.items.length ? 'list' : 'empty');
  $('#result-count').textContent = `Showing ${meta.count} of ${meta.total} report${meta.total === 1 ? '' : 's'}.`;
}

function renderCard(r) {
  const progress = Math.min(r.confirmations, state.threshold);
  const confirmBtn = h('button', {
    type: 'button', class: 'btn', disabled: !r.can.confirm,
    'aria-label': `${r.confirmedByMe ? 'Confirmed' : 'I see this too'} (${r.confirmations}) - ${r.zone.name}`,
    onclick: ev => confirmOutage(r, ev.currentTarget)
  }, r.confirmedByMe ? 'Confirmed' : 'I see this too', ` (${r.confirmations})`);

  return h('li', { class: `card card-${r.status}`, 'data-id': r.id },
    h('div', { class: 'card-head' },
      h('h3', {}, r.zone.name),
      statusBadge(r.status)),
    h('p', { class: 'meta' },
      r.severity === 'full' ? 'Full zone outage' : 'Partial outage', ' · started ',
      h('time', { datetime: r.startedAt }, fmtDate(r.startedAt)), ' · ',
      r.status === 'restored' ? 'lasted ' : 'ongoing for ', h('strong', {}, fmtDuration(elapsedMs(r))),
      r.mine ? h('span', { class: 'mine-tag' }, 'Your report') : null),
    h('p', { class: 'desc' }, r.description),
    h('ul', { class: 'chips', 'aria-label': 'Affected services' },
      r.services.length ? r.services.map(s => h('li', {}, serviceLabel(s))) : h('li', { class: 'chip-none' }, 'No special services listed')),
    h('p', { class: 'etr' }, etrText(r)),
    h('div', { class: 'verify' },
      h('progress', { max: state.threshold, value: progress, 'aria-label': 'Confirmations toward verification' }),
      h('span', {}, r.status === 'reported'
        ? `${r.confirmations}/${state.threshold} confirmations to verify`
        : `${r.confirmations} confirmations`)),
    h('div', { class: 'card-actions' },
      confirmBtn,
      h('button', { type: 'button', class: 'btn btn-ghost', onclick: () => openDetail(r.id) }, 'View timeline'),
      r.can.edit ? h('button', { type: 'button', class: 'btn btn-ghost', onclick: () => startEdit(r) }, 'Edit') : null,
      r.can.delete ? h('button', { type: 'button', class: 'btn btn-danger', onclick: () => deleteOutage(r) }, 'Delete') : null));
}

async function refreshAll({ silent = false, detail = true } = {}) {
  await Promise.all([loadList({ silent }), loadSummary()]);
  // Re-render an open timeline, but never wipe a desk note that is half typed.
  const draft = $('.update-form textarea')?.value;
  if (detail && state.openDetailId && $('#detail').open && !draft) {
    await renderDetail(state.openDetailId, { quiet: true });
  }
}

/** Load lookups (zones, services) once, then the data. Also used by the Retry button. */
async function loadAll() {
  try {
    if (!state.zones.length) {
      await loadSession();
      fillLookups();
      stampStartInput();
    }
    await refreshAll();
  } catch (err) {
    setView('error', err.message);
    $('#stats').setAttribute('aria-busy', 'false');
  }
}

/* ---------- Actions: confirm, delete ---------- */
async function confirmOutage(r, button) {
  button.disabled = true;
  try {
    await api(`outages/${r.id}/confirm`, { method: 'POST', body: {} });
    toast(`Thanks - confirmation recorded for ${r.zone.name}.`);
  } catch (err) {
    toast(err.message, 'error');
  }
  await refreshAll({ silent: true });
}

async function deleteOutage(r) {
  if (!window.confirm(`Delete the ${r.zone.name} report? This cannot be undone.`)) return;
  try {
    await api(`outages/${r.id}`, { method: 'DELETE' });
    toast('Report deleted.');
    if (state.editingId === r.id) exitEditMode();
    if (state.openDetailId === r.id) $('#detail').close();
  } catch (err) {
    toast(err.message, 'error');
  }
  await refreshAll({ silent: true });
}

/* ---------- Detail dialog ---------- */
async function openDetail(id) {
  state.openDetailId = id;
  const dlg = $('#detail');
  $('#detail-body').replaceChildren(h('p', { class: 'loading' }, h('span', { class: 'spinner', 'aria-hidden': 'true' }), ' Loading timeline…'));
  if (!dlg.open) dlg.showModal();
  await renderDetail(id);
}

async function renderDetail(id, { quiet = false } = {}) {
  const body = $('#detail-body');
  let r;
  try {
    ({ data: r } = await api(`outages/${id}`));
  } catch (err) {
    if (err.status === 404) { $('#detail').close(); return; }
    if (!quiet) body.replaceChildren(h('div', { class: 'error-panel', role: 'alert' }, h('p', {}, err.message)));
    return;
  }
  $('#detail-title').textContent = `${r.zone.name} outage`;
  const parts = [
    h('p', {}, statusBadge(r.status), ' ', r.severity === 'full' ? 'Full zone outage' : 'Partial outage'),
    h('p', { class: 'desc' }, r.description),
    h('dl', { class: 'facts' },
      h('div', {}, h('dt', {}, 'Reported by'), h('dd', {}, r.reporter)),
      h('div', {}, h('dt', {}, 'Started'), h('dd', {}, fmtDate(r.startedAt))),
      h('div', {}, h('dt', {}, r.status === 'restored' ? 'Duration' : 'Elapsed'), h('dd', {}, fmtDuration(elapsedMs(r)))),
      h('div', {}, h('dt', {}, 'Recovery'), h('dd', {}, etrText(r))),
      h('div', {}, h('dt', {}, 'Services'), h('dd', {}, r.services.length ? r.services.map(serviceLabel).join(', ') : 'None listed'))),
    r.etrNote ? h('p', { class: 'note' }, h('strong', {}, 'Recovery note: '), r.etrNote) : null,
    h('h3', {}, 'Update timeline'),
    h('ol', { class: 'timeline' },
      r.timeline.map(e => h('li', { class: `tl-${e.type}` }, h('time', { datetime: e.at }, fmtDate(e.at)), h('span', {}, e.message))))
  ];
  if (r.can.update) parts.push(buildUpdateForm(r));
  else if (r.status !== 'restored' && state.role !== 'desk') {
    parts.push(h('p', { class: 'hint' }, 'Utility staff can sign in (top right) to post updates.'));
  }
  body.replaceChildren(...parts);
}

function buildUpdateForm(r) {
  const next = STATUS_ORDER.filter(s => STATUS_ORDER.indexOf(s) > STATUS_ORDER.indexOf(r.status));
  const errBox = h('div', { class: 'form-errors', role: 'alert', hidden: true });
  const submit = h('button', { type: 'submit', class: 'btn btn-primary' }, 'Post update');

  const form = h('form', { class: 'update-form', novalidate: true },
    h('h3', {}, 'Post an update (utility desk)'),
    h('div', { class: 'field' },
      h('label', { for: 'u-status' }, 'New status'),
      h('select', { id: 'u-status', name: 'status' },
        h('option', { value: r.status }, `${STATUS_LABEL[r.status]} (no change)`),
        next.map(s => h('option', { value: s }, STATUS_LABEL[s])))),
    h('div', { class: 'field' },
      h('label', { for: 'u-note' }, 'Update note (required)'),
      h('textarea', { id: 'u-note', name: 'note', rows: 2, maxlength: 200, required: true })),
    h('div', { class: 'field' },
      h('label', { for: 'u-etr' }, 'Recovery estimate (optional)'),
      h('input', { type: 'datetime-local', id: 'u-etr', name: 'etr' })),
    h('div', { class: 'field' },
      h('label', { for: 'u-etr-note' }, 'Estimate note (optional)'),
      h('input', { type: 'text', id: 'u-etr-note', name: 'etrNote', maxlength: 120 })),
    errBox, submit);

  form.addEventListener('submit', async ev => {
    ev.preventDefault();
    errBox.hidden = true;
    let etrIso = '';
    if (form.etr.value) {
      const d = new Date(form.etr.value);
      if (Number.isNaN(d.getTime())) { showErrors(errBox, ['Recovery estimate is not a valid date.']); return; }
      etrIso = d.toISOString();
    }
    submit.disabled = true; submit.textContent = 'Posting…';
    try {
      await api(`outages/${r.id}/updates`, {
        method: 'POST',
        body: { status: form.status.value, note: form.note.value, etr_at: etrIso, etr_note: form.etrNote.value }
      });
      toast('Update posted.');
      await refreshAll({ silent: true, detail: false });
      await renderDetail(r.id);
    } catch (err) {
      showErrors(errBox, err.status === 422 ? Object.values(err.fields) : [err.message]);
      submit.disabled = false; submit.textContent = 'Post update';
    }
  });
  return form;
}

function showErrors(box, messages) {
  box.replaceChildren(h('ul', {}, messages.map(m => h('li', {}, m))));
  box.hidden = false;
}

/* ---------- Report form (create + edit) ---------- */
function clearFormFeedback() {
  $('#form-errors').hidden = true;
  $('#form-errors').replaceChildren();
  document.querySelectorAll('#report-form .field-error').forEach(p => { p.hidden = true; p.textContent = ''; });
  document.querySelectorAll('#report-form [aria-invalid]').forEach(i => i.removeAttribute('aria-invalid'));
  hideDuplicate();
}

function hideDuplicate() {
  $('#duplicate-notice').hidden = true;
  state.allowDuplicate = false;
  state.duplicateId = null;
}

function stampStartInput() {
  const input = $('#r-started');
  const now = new Date(nowMs());
  input.max = toLocalInput(now);
  input.min = toLocalInput(new Date(now.getTime() - 7 * 24 * 60 * MIN));
}

function showFieldErrors(fields) {
  const general = [];
  for (const [field, msg] of Object.entries(fields)) {
    const p = $(`#err-${field}`);
    if (p) {
      p.textContent = msg; p.hidden = false;
      const input = $(`#report-form [name="${field}"]`);
      if (input) input.setAttribute('aria-invalid', 'true');
    } else general.push(msg);
  }
  const first = $('#report-form [aria-invalid="true"]');
  if (first) first.focus();
  if (general.length) showErrors($('#form-errors'), general);
}

function readReportForm() {
  const f = $('#report-form');
  const started = f.started_at.value ? new Date(f.started_at.value) : null;
  return {
    zone: f.zone.value,
    reporter_name: f.reporter_name.value,
    email: f.email.value,
    started_at: started && !Number.isNaN(started.getTime()) ? started.toISOString() : '',
    severity: f.severity.value,
    services: [...f.querySelectorAll('input[name="service"]:checked')].map(i => i.value),
    description: f.description.value
  };
}

async function onSubmitReport(ev) {
  ev.preventDefault();
  clearFormFeedback();
  const f = $('#report-form');
  const btn = $('#submit-btn');
  const label = btn.textContent;
  const payload = readReportForm();
  const editing = state.editingId;

  btn.disabled = true; btn.textContent = 'Saving…';
  f.setAttribute('aria-busy', 'true');
  try {
    if (editing) {
      await api(`outages/${editing}`, { method: 'PUT', body: payload });
      toast('Report updated.');
      exitEditMode();
    } else {
      await api('outages', { method: 'POST', body: { ...payload, allow_duplicate: state.allowDuplicate } });
      toast(`Report submitted for ${state.zones.find(z => z.code === payload.zone)?.name || 'your zone'}. It needs ${state.threshold - 1} more confirmations to be verified.`);
      f.reset();
      resetFormUi();
    }
    await refreshAll({ silent: true });
  } catch (err) {
    if (err.code === 'duplicate') showDuplicate(err.extra.existing);
    else if (err.status === 422) showFieldErrors(err.fields);
    else showErrors($('#form-errors'), [err.message]);
  } finally {
    btn.disabled = false;
    if (btn.textContent === 'Saving…') btn.textContent = label;
    f.setAttribute('aria-busy', 'false');
  }
}

function showDuplicate(existing) {
  state.duplicateId = existing.id;
  $('#duplicate-text').textContent =
    `There is already an active report for ${existing.zoneName} started ${fmtDate(existing.startedAt)} (${STATUS_LABEL[existing.status]}). ` +
    'Confirming it helps verification faster than a duplicate.';
  $('#duplicate-notice').hidden = false;
}

function resetFormUi() {
  clearFormFeedback();
  $('#r-desc-count').textContent = '0 / 280 characters';
  $('#report-form').querySelectorAll('.touched').forEach(el => el.classList.remove('touched'));
  stampStartInput();
}

function startEdit(r) {
  const f = $('#report-form');
  clearFormFeedback();
  state.editingId = r.id;
  f.zone.value = r.zone.code; f.zone.disabled = true;
  f.reporter_name.value = r.reporter;
  f.email.value = r.email || '';
  f.started_at.value = toLocalInput(new Date(r.startedAt)); f.started_at.disabled = true;
  f.severity.value = r.severity;
  f.querySelectorAll('input[name="service"]').forEach(i => { i.checked = r.services.includes(i.value); });
  f.description.value = r.description;
  $('#r-desc-count').textContent = `${r.description.length} / 280 characters`;
  $('#report-title').textContent = 'Edit your report';
  $('#submit-btn').textContent = 'Save changes';
  $('#r-reset').hidden = true;
  $('#cancel-edit').hidden = false;
  $('#report').scrollIntoView({ behavior: 'smooth', block: 'start' });
  f.reporter_name.focus();
}

function exitEditMode() {
  const f = $('#report-form');
  state.editingId = null;
  f.reset();
  f.zone.disabled = false; f.started_at.disabled = false;
  $('#report-title').textContent = 'Report an outage';
  $('#submit-btn').textContent = 'Submit report';
  $('#r-reset').hidden = false;
  $('#cancel-edit').hidden = true;
  resetFormUi();
}

/* ---------- Login ---------- */
async function onLogin(ev) {
  ev.preventDefault();
  const form = ev.currentTarget;
  const box = $('#login-errors');
  const btn = $('#login-submit');
  box.hidden = true;
  btn.disabled = true; btn.textContent = 'Signing in…';
  try {
    const res = await api('login', { method: 'POST', body: { passcode: form.passcode.value } });
    state.csrf = res.csrfToken; state.role = res.role;
    form.reset();
    $('#login-dialog').close();
    renderRole();
    toast('Signed in as utility desk.');
    await refreshAll({ silent: true });
  } catch (err) {
    showErrors(box, [err.message]);
  } finally {
    btn.disabled = false; btn.textContent = 'Sign in';
  }
}

async function onDeskButton() {
  if (state.role !== 'desk') { $('#login-dialog').showModal(); $('#l-pass').focus(); return; }
  try {
    const res = await api('logout', { method: 'POST', body: {} });
    state.csrf = res.csrfToken; state.role = res.role;
    renderRole();
    toast('Signed out.');
    await refreshAll({ silent: true });
  } catch (err) { toast(err.message, 'error'); }
}

/* ---------- Setup ---------- */
function updateClock() {
  const now = new Date(nowMs());
  const t = $('#clock');
  t.dateTime = now.toISOString();
  t.textContent = dateFmt.format(now);
}

function scheduleList() {
  clearTimeout(debounceTimer);
  debounceTimer = setTimeout(() => loadList(), 220);
}

async function init() {
  $('#tz-name').textContent = Intl.DateTimeFormat().resolvedOptions().timeZone;
  stampStartInput();
  updateClock();
  setView('loading');

  // Restore the non-sensitive sort preference (the only thing kept in browser storage).
  const pref = readPref();
  if (pref && [...$('#f-sort').options].some(o => o.value === pref)) $('#f-sort').value = pref;

  // Events
  const ff = $('#filter-form');
  ff.addEventListener('input', scheduleList);
  ff.addEventListener('reset', () => setTimeout(() => { const p = readPref(); if (p) $('#f-sort').value = p; loadList(); }, 0));
  $('#f-sort').addEventListener('change', e => writePref(e.target.value));
  $('#retry-btn').addEventListener('click', () => { setView('loading'); loadAll(); });

  const rf = $('#report-form');
  rf.addEventListener('submit', onSubmitReport);
  rf.addEventListener('reset', () => setTimeout(resetFormUi, 0));
  rf.addEventListener('focusout', e => e.target.classList && e.target.classList.add('touched'));
  rf.addEventListener('invalid', e => e.target.classList.add('touched'), true);
  rf.addEventListener('input', e => { if (!e.target.matches('#r-desc')) hideDuplicate(); });
  $('#r-desc').addEventListener('input', e => { $('#r-desc-count').textContent = `${e.target.value.length} / 280 characters`; });
  $('#cancel-edit').addEventListener('click', exitEditMode);
  $('#dup-new').addEventListener('click', () => { state.allowDuplicate = true; rf.requestSubmit(); });
  $('#dup-confirm').addEventListener('click', async () => {
    const id = state.duplicateId;
    try {
      await api(`outages/${id}/confirm`, { method: 'POST', body: {} });
      toast('Thanks - you confirmed the existing report.');
      rf.reset(); resetFormUi();
    } catch (err) {
      $('#duplicate-text').textContent = err.code === 'already_confirmed' ? 'You have already confirmed that report.' : err.message;
    }
    await refreshAll({ silent: true });
  });

  $('#desk-btn').addEventListener('click', onDeskButton);
  $('#login-form').addEventListener('submit', onLogin);
  $('#login-close').addEventListener('click', () => $('#login-dialog').close());
  $('#detail-close').addEventListener('click', () => $('#detail').close());
  for (const id of ['detail', 'login-dialog']) {
    $('#' + id).addEventListener('click', e => { if (e.target.id === id) e.target.close(); });
  }
  $('#detail').addEventListener('close', () => { state.openDetailId = null; });

  // Load lookups first (zones/services), then the data.
  await loadAll();

  // Keep durations and estimates current.
  setInterval(() => { updateClock(); if (!document.hidden && state.loaded) refreshAll({ silent: true }); }, 60 * 1000);
  setInterval(updateClock, 15 * 1000);
}

document.addEventListener('DOMContentLoaded', init);
