// Service desk — the #/service page: a tab bar (Tickets, My jobs, AMC, Warranty claims, Bills & payments, Spares, Generation),
// the New ticket window and the settings editor (gear, service managers). api/service.php; the pure rules are SVC (app55.js).
//
// Tabs are registered, so a later step adds or replaces one without touching this page:
//   sdkTab(key, { label, order, show: () => bool, render: async (box, ctx) => {} })
// ctx = { boot, nav, count(text), redraw(), stale() } — boot = service/boot (settings, users, statuses …); count() writes the
// figure on the left of the page's first row; stale() is true once the person has left the page (check it after every await).
const SDK = { tab: 'tickets', boot: null, bootAt: 0, f: { status: 'active', priority: '', assigned_to: '', category: '', q: '', overdue: 0, repeat: 0 } };
const SDK_TABS = {};
function sdkTab(key, def) { SDK_TABS[key] = Object.assign({ order: 50, show: () => true }, SDK_TABS[key] && SDK_TABS[key].placeholder ? { order: SDK_TABS[key].order } : {}, def); }
async function sdkBoot(fresh) {
  if (!fresh && SDK.boot && Date.now() - SDK.bootAt < 120000) return SDK.boot;
  SDK.boot = await api('service', 'boot'); SDK.bootAt = Date.now(); return SDK.boot;
}
const SDK_ST = { Open: 'b', Assigned: 'p', 'Visit scheduled': 'c', 'In progress': 'y', 'Waiting for parts': 'y', Resolved: 'g', Closed: '', Cancelled: '' };
const SDK_PR = { Urgent: 'r', High: 'y', Normal: 'b', Low: '' };
const SDK_WR = { in: ['In warranty', 'g'], out: ['Out of warranty', 'y'], unknown: ['Warranty unknown', ''] };
const sdkPill = (t, map) => pill(t, map[t] || '');
const sdkWarr = w => { const x = SDK_WR[w] || SDK_WR.unknown; return pill(x[0], x[1]); };
/* 'YYYY-MM-DD HH:MM' (local) → "30 Nov, 10:15 AM" */
const sdkWhen = s => { if (!s) return ''; const d = String(s).slice(0, 10), t = String(s).slice(11, 16); return dshort(d) + (t ? ', ' + (typeof cbT12 === 'function' ? cbT12(t) : t) : ''); };
const sdkTel = p => String(p || '').replace(/[^\d+]/g, '');

async function pgService() {
  const nav = ROUTE_N, stale = () => nav !== ROUTE_N || !/^#\/service\/?$/.test(location.hash.replace(/\?.*$/, '') || '');
  let b; try { b = await sdkBoot(); } catch (e) { return; }
  if (stale()) return;
  const tabs = Object.entries(SDK_TABS).filter(([k, t]) => modOn('svc_' + k) && t.show(b)).sort((x, y) => x[1].order - y[1].order);
  if (!tabs.some(([k]) => k === SDK.tab)) SDK.tab = tabs.length ? tabs[0][0] : 'tickets';
  $('#main').innerHTML = `<div class="bar pghd"><div class="mut pghd-s" id="sdkcnt"></div><span class="sp"></span>
     ${b.can_write ? '<button class="btn" id="sdknew" type="button"><i class="i i-plus"></i> New ticket</button>' : ''}
     ${b.can_manage ? '<button class="ib sdk-gear" id="sdkset" type="button" title="Service desk settings" aria-label="Service desk settings"><i class="i i-gear"></i></button>' : ''}</div>
   <div class="tabs sdk-tabs" role="tablist">${tabs.map(([k, t]) => `<button type="button" role="tab" data-sdkt="${k}" class="${SDK.tab === k ? 'on' : ''}" aria-selected="${SDK.tab === k}">${esc(t.label)}</button>`).join('')}</div>
   <div id="sdkbox"></div>`;
  if ($('#sdknew')) $('#sdknew').onclick = () => sdkNewTicket();
  if ($('#sdkset')) $('#sdkset').onclick = () => sdkSettings();
  $$('[data-sdkt]').forEach(x => x.onclick = () => { SDK.tab = x.dataset.sdkt; pgService(); });
  const ctx = { boot: b, nav, stale, redraw: () => { if (!stale()) pgService(); }, count: t => { const c = $('#sdkcnt'); if (c && !stale()) c.textContent = t || ''; } };
  try { await SDK_TABS[SDK.tab].render($('#sdkbox'), ctx); } catch (e) { if (!e.error && !stale()) { $('#sdkbox').innerHTML = `<p class="over">Error: ${esc(e.message || e)}</p>`; console.error(e); } }
}

// ---------- Tickets tab ----------
/* ticked tickets (owner 2026-12-12, "build 1 and 2": tick tickets → Give to technician / Print job sheets); only ones in the list shown */
const SDK_TSEL = new Set();
const SDK_COLS = [
  ['<input type="checkbox" id="sdtall" aria-label="Tick every ticket shown">', r => `<label class="sdc-sel"><input type="checkbox" data-tsel="${+r.id}" ${SDK_TSEL.has(+r.id) ? 'checked' : ''} aria-label="Tick ${esc(r.no)}"></label>`, 'sdc-c-sel'],
  ['Ticket', r => `<b>${esc(r.no)}</b>${r.rpt ? ' <span class="sdk-rpt" title="Repeat complaint: a visit was finished for this customer in the 30 days before">Repeat</span>' : ''}<br><span class="sdk-ttl">${esc(r.title || r.category || '')}</span>${r.category && r.title !== r.category ? `<br><small class="mut">${esc(r.category)}</small>` : ''}`, 'sdk-c-tk'],
  ['Customer', r => `${esc(r.customer_name || '—')}<br><small class="mut">${esc([r.phone, r.district].filter(Boolean).join(' · '))}</small>`, 'sdk-c-cu'],
  ['Priority', r => sdkPill(r.priority, SDK_PR), 'sdk-c-pr'],
  ['Status', r => sdkPill(r.status, SDK_ST), 'sdk-c-st'],
  ['Technician', r => r.assigned_name ? esc(r.assigned_name) : '<span class="mut">Not given</span>', 'sdk-c-to'],
  ['Due by', r => r.due_by ? `<span class="${r.overdue ? 'over' : ''}">${esc(sdkWhen(r.due_by))}</span>${r.overdue ? '<br><small class="over">Overdue</small>' : ''}` : '<span class="mut">—</span>', 'sdk-c-due'],
  /* owner 2026-12-12: "Visit — replace it with Actions: View / Print job sheet" (the visit date stays on the ticket and its jobs) */
  ['Actions', r => `<div class="sdk-tacts"><button type="button" class="btn sec sm" data-tview="${+r.id}">View</button><button type="button" class="btn sec sm" data-tsheet="${+r.id}" title="View or print the job sheet to fill in at the site"><i class="i i-file"></i> Job sheet</button></div>`, 'sdk-c-act']];
const sdkRow = r => `<tr class="row${r.overdue ? ' sdk-od' : ''}${SDK_TSEL.has(+r.id) ? ' sdc-on' : ''}" data-id="${+r.id}">${SDK_COLS.map(c => `<td class="${c[2]}">${c[1](r)}</td>`).join('')}</tr>`;

async function sdkTickets(box, ctx) {
  const b = ctx.boot, F = SDK.f, sel = (id, cur, opts) => `<select id="${id}">${opts.map(([v, l]) => `<option value="${esc(v)}" ${String(cur) === String(v) ? 'selected' : ''}>${esc(l)}</option>`).join('')}</select>`;
  box.innerHTML = `<div class="sdk-filters">
     <input type="search" id="sdkq" placeholder="Search ticket no., customer, phone, place…" value="${esc(F.q)}" aria-label="Search tickets">
     ${sel('sdkfs', F.status, [['active', 'Open (all active)'], ['', 'All statuses'], ...b.statuses.map(s => [s, s])])}
     ${sel('sdkfp', F.priority, [['', 'Any priority'], ...b.priorities.map(p => [p, p])])}
     ${sel('sdkft', F.assigned_to, [['', 'Any technician'], ['me', 'Given to me'], ['none', 'Not given to anyone'], ...b.users.map(u => [u.id, u.name])])}
     ${sel('sdkfc', F.category, [['', 'Any category'], ...b.categories.map(c => [c, c])])}
     <button type="button" class="btn sec sm sdk-chip${F.overdue ? ' on' : ''}" id="sdkfo" aria-pressed="${!!F.overdue}"><i class="i i-clock"></i> Overdue only</button>
     <button type="button" class="btn sec sm sdk-chip${F.repeat ? ' on' : ''}" id="sdkfrp" aria-pressed="${!!F.repeat}" title="Complaints that came within 30 days of a finished visit"><i class="i i-refresh"></i> Repeat only</button></div>
   <div id="sdkt"><p class="mut">Loading…</p></div><div id="sdtb" class="sdc-bar" hidden></div>`;
  let rows = [];
  const bar = () => { const el = $('#sdtb', box), n = SDK_TSEL.size; if (!el) return; el.hidden = !n;
    if (n) el.innerHTML = `<b>${n} ticket${n === 1 ? '' : 's'} ticked</b><span class="sp"></span>${n < rows.length ? `<button type="button" class="btn sec sm" id="sdtba">Tick all ${rows.length}</button>` : ''}<button type="button" class="btn sec sm" id="sdtbx">Clear</button>
      <button type="button" class="btn sec sm" id="sdtbp"><i class="i i-file"></i> Job sheets</button>${b.can_write ? '<button type="button" class="btn sm" id="sdtbg"><i class="i i-user"></i> Give to technician</button>' : ''}`;
    const all = $('#sdtall', box); if (all) { const k = rows.filter(r => SDK_TSEL.has(+r.id)).length; all.checked = !!k && k === rows.length; all.indeterminate = !!k && k < rows.length; } };
  const tick = (on, ids) => { ids.forEach(id => on ? SDK_TSEL.add(id) : SDK_TSEL.delete(id));
    $$('[data-tsel]', box).forEach(x => { if (ids.includes(+x.dataset.tsel)) { x.checked = on; x.closest('tr').classList.toggle('sdc-on', on); } }); bar(); };
  const load = async () => {
    const qs = '&' + new URLSearchParams(Object.entries({ status: F.status, priority: F.priority, assigned_to: F.assigned_to, category: F.category, q: F.q.trim(), overdue: F.overdue ? 1 : '', repeat: F.repeat ? 1 : '' }).filter(([, v]) => v !== '')).toString();
    let d; try { d = await api('service', 'list', undefined, qs); } catch (e) { return; }
    if (ctx.stale() || !document.body.contains(box)) return;
    const c = d.counts || {};
    ctx.count(`${d.total} ticket${d.total === 1 ? '' : 's'} shown · ${c.active || 0} active${c.overdue ? ` · ${c.overdue} overdue` : ''}${c.mine ? ` · ${c.mine} with you` : ''}`);
    rows = d.rows; const n0 = Math.min(rows.length, LAZY_FIRST);
    const here = new Set(rows.map(r => +r.id)); [...SDK_TSEL].forEach(id => { if (!here.has(id)) SDK_TSEL.delete(id); }); /* ticks follow the filters */
    const t = $('#sdkt'); t.innerHTML = table(SDK_COLS, rows.slice(0, n0), () => { });
    const tb = $('table', t); if (!tb) return;
    tb.classList.add('sdk-tbl', 'sdc-tbl');
    $$('tbody tr.row', tb).forEach((tr, i) => { if (rows[i] && rows[i].overdue) tr.classList.add('sdk-od'); if (rows[i] && SDK_TSEL.has(+rows[i].id)) tr.classList.add('sdc-on'); });
    if (!rows.length) tb.tBodies[0].innerHTML = `<tr><td colspan="${SDK_COLS.length}" class="mut">${F.status === 'active' && !F.q && !F.priority && !F.assigned_to && !F.category && !F.overdue && !F.repeat ? 'No open tickets. Press New ticket to log a complaint.' : 'No tickets match these filters.'}</td></tr>`;
    let n = n0;
    lazyMore(tb, step => { const next = rows.slice(n, n + step); tb.tBodies[0].insertAdjacentHTML('beforeend', next.map(sdkRow).join('')); n += next.length; if (typeof fitSoon === 'function') fitSoon(); return n < rows.length; }, n < rows.length);
    if (d.total > rows.length) t.insertAdjacentHTML('beforeend', `<p class="mut u-fs13">Showing the first ${rows.length} of ${d.total}. Narrow the filters or search to find older tickets.</p>`);
    bar();
  };
  box.addEventListener('change', e => {
    const s = e.target.closest('[data-tsel]'); if (s) return tick(s.checked, [+s.dataset.tsel]);
    if (e.target.id === 'sdtall') tick(e.target.checked, rows.map(r => +r.id));
  });
  /* one click handler for every row, also the rows lazyMore adds later */
  box.addEventListener('click', e => {
    if (e.target.closest('#sdtba')) return tick(true, rows.map(r => +r.id));
    if (e.target.closest('#sdtbx')) return tick(false, [...SDK_TSEL]);
    if (e.target.closest('#sdtbp')) return typeof sdkJobSheets === 'function' && sdkJobSheets(rows.filter(r => SDK_TSEL.has(+r.id)).map(r => +r.id));
    if (e.target.closest('#sdtbg')) return sdkBulkGive(rows.filter(r => SDK_TSEL.has(+r.id)), b, () => { SDK_TSEL.clear(); load(); });
    const v = e.target.closest('[data-tview]'), s = e.target.closest('[data-tsheet]');
    if (v) { location.hash = '#/service/' + v.dataset.tview; return; }
    if (s) { if (typeof sdkJobSheet === 'function') sdkJobSheet(+s.dataset.tsheet); return; }
    const tr = e.target.closest('tr.row[data-id]'); if (tr && !e.target.closest('a,button,select,input,label')) location.hash = '#/service/' + tr.dataset.id; });
  const on = (id, k) => { $('#' + id, box).onchange = e => { F[k] = e.target.value; load(); }; };
  on('sdkfs', 'status'); on('sdkfp', 'priority'); on('sdkft', 'assigned_to'); on('sdkfc', 'category');
  $('#sdkq', box).oninput = debounce(e => { F.q = e.target.value; load(); }, 300);
  $('#sdkfo', box).onclick = e => { F.overdue = F.overdue ? 0 : 1; e.currentTarget.classList.toggle('on', !!F.overdue); e.currentTarget.setAttribute('aria-pressed', !!F.overdue); load(); };
  $('#sdkfrp', box).onclick = e => { F.repeat = F.repeat ? 0 : 1; e.currentTarget.classList.toggle('on', !!F.repeat); e.currentTarget.setAttribute('aria-pressed', !!F.repeat); load(); };
  await load();
}

/* Tickets list › tick › Give to technician: one technician (or each customer's place technician, from the settings) and, if given, the visit date */
function sdkBulkGive(list, b, done) {
  if (!list.length) return;
  const s = b.settings || {}, byPlace = !!((s.area_tech || []).length || +s.area_default), n = list.length;
  const m = modal(`<div class="lvm">
   <div class="lvh"><span class="lvi"><i class="i i-user"></i></span><div><h2>Give to technician</h2><small>${n} ticket${n === 1 ? '' : 's'} ticked</small></div><button class="lvx" data-x type="button" title="Close"><i class="i i-x"></i></button></div>
   <div class="lvb">
    <label for="sdbto">Technician</label><select id="sdbto"><option value="">Choose…</option>${byPlace ? '<option value="area">By place · each customer’s technician from the settings</option>' : ''}${b.users.map(u => `<option value="${+u.id}">${esc(u.name)}${u.id == ME.id ? ' (me)' : ''}</option>`).join('')}</select>
    ${byPlace ? '' : '<small class="mut">To give tickets by place, set Technician by place with the gear button.</small>'}
    <label for="sdbdt">Visit date <span class="mut u-fw400">· optional</span></label><input type="date" id="sdbdt" min="${today()}">
    <small class="mut">Empty: each ticket keeps its visit date. With a date, each ticket gets a visit that day (or its next visit moves to it).</small>
    <table class="sdg-tb sdb-tb"><thead><tr><th>Ticket</th><th>Customer</th><th>Now with</th><th>Goes to</th></tr></thead><tbody>${list.slice(0, 8).map(r => `<tr><td><b>${esc(r.no)}</b><small class="mut">${esc(r.title || r.category || '')}</small></td><td>${esc(r.customer_name || '')}<small class="mut">${esc(r.district || '')}</small></td><td>${r.assigned_name ? esc(r.assigned_name) : '<span class="mut">Nobody</span>'}</td><td data-go="${+r.id}"><span class="mut">—</span></td></tr>`).join('')}</tbody></table>
    ${n > 8 ? `<small class="mut">and ${n - 8} more</small>` : ''}<p class="sdb-sum" id="sdbsum" hidden></p>
   </div>
   <div class="lvf"><button class="btn sec" data-x type="button">Cancel</button><button class="btn" id="sdbgo" type="button">Give ${n} ticket${n === 1 ? '' : 's'}</button></div></div>`);
  m.classList.add('lvmod');
  $$('[data-x]', m).forEach(x => x.onclick = () => m.remove());
  /* Goes to: the chosen technician, or each customer's place technician (asked once) */
  let who = null;
  const goes = async () => { const v = $('#sdbto', m).value, sum = $('#sdbsum', m), go = $('#sdbgo', m); sum.hidden = true; go.disabled = false;
    if (v === 'area' && !who) { try { who = new Map((await api('service', 'area_who', undefined, '&ids=' + list.map(x => +x.id).join(','))).rows.map(x => [x.id, x])); } catch (e) { who = new Map(); } if (!m.isConnected || $('#sdbto', m).value !== v) return; }
    const u = v && v !== 'area' && b.users.find(x => String(x.id) === v);
    $$('[data-go]', m).forEach(td => { const w = v === 'area' && who.get(+td.dataset.go);
      td.innerHTML = u ? esc(u.name) : v !== 'area' ? '<span class="mut">—</span>' : w && w.user_id ? `${esc(w.name)}<small class="mut">${esc(w.place)}</small>` : '<span class="sdb-none">Nobody for this place</span>'; });
    if (v === 'area') { const k = list.filter(r => (who.get(+r.id) || {}).user_id).length;
      sum.hidden = false; sum.innerHTML = k === n ? `All ${n} have a technician for their place.` : `<b>${k} of ${n}</b> have a technician for their place; the other ${n - k} stay as they are.`;
      go.disabled = !k; go.textContent = `Give ${k} ticket${k === 1 ? '' : 's'}`; } else go.textContent = `Give ${n} ticket${n === 1 ? '' : 's'}`; };
  $('#sdbto', m).onchange = goes;
  $('#sdbgo', m).onclick = async () => {
    const to = $('#sdbto', m).value; if (!to) return sayBad('Choose the technician');
    const btn = $('#sdbgo', m); btn.disabled = true;
    let r; try { r = await api('service', 'bulk_give', { ticket_ids: list.map(x => +x.id), assigned_to: to === 'area' ? 'area' : +to, date: $('#sdbdt', m).value }); } catch (e) { btn.disabled = false; return; }
    m.remove();
    const by = (r.by || []).map(x => `${x.name} ${x.n}`).join(', '), left = [r.no_area && `${r.no_area} with no technician for their place`, r.started && `${r.started} with a visit going on now`, r.closed && `${r.closed} already closed`].filter(Boolean);
    toast(r.given ? `Given ${r.given} ticket${r.given === 1 ? '' : 's'}${by ? ': ' + by : ''}${left.length ? ' · left: ' + left.join(', ') : ''}` : 'Nothing given' + (left.length ? ': ' + left.join(', ') : ''), !r.given);
    if (done) done();
  };
}

/* the steps still to come: a plain card until a later step registers the real tab with sdkTab() */
const sdkSoon = what => async (box, ctx) => { ctx.count(''); box.innerHTML = `<div class="card sdk-soon"><i class="i i-tool"></i><div><b>${esc(what)}</b><p class="mut">Coming in the next step.</p></div></div>`; };
sdkTab('tickets', { label: 'Tickets', order: 10, render: sdkTickets });
[['jobs', 'My jobs', 20], ['amc', 'AMC', 30], ['claims', 'Warranty claims', 40], ['bills', 'Bills & payments', 50, () => FIN()], ['spares', 'Spares', 60], ['gen', 'Generation', 70]]
  .forEach(([k, l, o, show]) => sdkTab(k, { label: l, order: o, placeholder: true, render: sdkSoon(l), ...(show ? { show } : {}) }));

// ---------- customer picker (New ticket, New AMC contract, New bill) ----------
// host gets a search box (name, phone, consumer no., place → service/cust_find); a pick shows the customer with a Change button.
// opt = { id: a customer to start with, onPick(c) with c.projects = [{id, title, kw, stage}], onClear() }
async function sdkCustField(host, opt = {}) {
  const pick = c => { host.innerHTML = `<div class="sdk-cpick"><span><b>${esc(c.name)}</b><small class="mut">${esc([c.phone, c.district].filter(Boolean).join(' · '))}</small></span><button type="button" class="btn sec sm" data-sdkcch>Change</button></div>`;
    $('[data-sdkcch]', host).onclick = () => { if (opt.onClear) opt.onClear(); search(); };
    if (opt.onPick) opt.onPick(c); };
  /* one result: name, phone · place, and the DCR certificate date (when the work was done) on the right */
  const btn = (c, attr) => `<button type="button" ${attr}><span class="sdk-crn"><b>${esc(c.name)}</b><small class="mut">${esc([c.phone, c.district].filter(Boolean).join(' · '))}</small></span>${c.dcr_date ? `<small class="sdk-crd"><span>DCR ${esc(dmy(c.dcr_date))}</span><span class="mut">${esc(SVC.agoText(c.dcr_date, today()))}</span></small>` : ''}</button>`;
  const search = () => {
    host.innerHTML = `<input type="search" data-sdkcq placeholder="Name, phone, consumer no. or place" autocomplete="off" aria-label="Find the customer"><div class="sdk-cres" data-sdkcr></div>`;
    let seq = 0, shown = 8; const inp = $('[data-sdkcq]', host);
    /* nothing typed yet: the customers whose work was finished most recently (by DCR certificate date, Service desk › Completed work) */
    const latest = async () => { const my = ++seq, box = $('[data-sdkcr]', host); if (!box || typeof sdkDcrData !== 'function') return;
      let d; try { d = await sdkDcrData(); } catch (x) { return; }
      if (my !== seq || !document.body.contains(box)) return;
      const rs = SVC.dcrLatest(d.rows, shown), more = SVC.dcrLatest(d.rows, shown + 1).length > shown;
      box.innerHTML = rs.length ? `<p class="sdk-crh">Latest work completed · by DCR date</p>${rs.map(c => btn(c, `data-cid="${+c.id}"`)).join('')}${more ? '<button type="button" class="sdk-crm" data-crm>Show more</button>' : ''}` : '';
      $$('[data-cid]', box).forEach(x => x.onclick = async () => { let r; try { r = await api('service', 'cust_find', undefined, '&id=' + (+x.dataset.cid)); } catch (e) { return; } if (r.rows[0] && document.body.contains(host)) pick(r.rows[0]); });
      const m = $('[data-crm]', box); if (m) m.onclick = () => { shown += 8; latest(); }; };
    inp.oninput = debounce(async e => { const q = e.target.value.trim(), my = ++seq, box = $('[data-sdkcr]', host); if (!box) return;
      if (q.length < 2) { if (!q) latest(); else box.innerHTML = ''; return; }
      let r; try { r = await api('service', 'cust_find', undefined, '&q=' + encodeURIComponent(q)); } catch (x) { return; }
      if (my !== seq || !document.body.contains(box)) return;
      box.innerHTML = r.rows.length ? r.rows.map((c, i) => btn(c, `data-ci="${i}"`)).join('') : '<p class="mut u-fs13">No customer found.</p>';
      $$('[data-ci]', box).forEach(x => x.onclick = () => pick(r.rows[+x.dataset.ci])); }, 250);
    setTimeout(() => { if (document.body.contains(inp)) inp.focus(); });
    latest();
  };
  if (opt.id) { try { const r = await api('service', 'cust_find', undefined, '&id=' + (+opt.id)); if (r.rows[0]) return pick(r.rows[0]); } catch (e) { } }
  search();
}

// ---------- New ticket window ----------
// pre = { customer_id, project_id, category, title, source, priority, visit_date, assigned_to } — opened from a customer's profile, a reading,
// or pipeline step 4. pre.job_type (one of boot.service_types, e.g. 'AMC visit') also adds that visit (job) to the new ticket on the visit
// date, given to the same person (app62.js / app6.js amcBoard).
async function sdkNewTicket(pre = {}) {
  let b; try { b = await sdkBoot(); } catch (e) { return; }
  const opts = (arr, cur) => arr.map(([v, l]) => `<option value="${esc(v)}" ${String(cur ?? '') === String(v) ? 'selected' : ''}>${esc(l)}</option>`).join('');
  const m = modal(`<div class="lvm">
   <div class="lvh"><span class="lvi"><i class="i i-tool"></i></span><div><h2>New service ticket</h2><small>A complaint or a service request</small></div><button class="lvx" id="sdkx" type="button" title="Close"><i class="i i-x"></i></button></div>
   <div class="lvb">
    <div><label>Customer <em>*</em></label><div id="sdkcu"></div></div>
    <div id="sdkpjw" hidden><label>Project</label><select id="sdkpj"></select></div>
    <div class="two"><div><label>Category</label><select id="sdkcat">${opts([['', 'Choose…'], ...b.categories.map(c => [c, c])], pre.category)}</select></div>
     <div><label>Priority</label><select id="sdkpr">${opts(b.priorities.map(p => [p, p]), pre.priority || 'Normal')}</select></div>
     <div><label>Came by</label><select id="sdksrc">${opts(b.sources.map(s => [s, s]), pre.source || 'Call')}</select></div>
     <div><label>Visit date <span class="mut u-fw400">· optional</span></label><input type="date" id="sdkvd" value="${esc(pre.visit_date || '')}"><small class="mut">On this day a reminder pops up every 15 minutes until it is dismissed.</small></div></div>
    <div><label>Problem in short <em>*</em></label><input id="sdkti" maxlength="160" ${SPELL} placeholder="e.g. Inverter shows grid fault since morning" value="${esc(pre.title || '')}"></div>
    <div><label>Details <span class="mut u-fw400">· optional</span></label><textarea id="sdkde" rows="3" ${SPELL} placeholder="What the customer said, error codes, best time to visit…"></textarea></div>
    <div><label>Give to</label><select id="sdkto">${opts([['', 'Not yet'], ...b.users.map(u => [u.id, u.name + (u.id == ME.id ? ' (me)' : '')])], pre.assigned_to)}</select><small class="mut" id="sdktoh"></small></div>
    <div class="lvd" id="sdkdue"></div>
   </div>
   <div class="lvf"><button class="btn sec" id="sdkc" type="button">Cancel</button><button class="btn" id="sdks" type="button">Log ticket</button></div></div>`);
  m.classList.add('lvmod');
  $('#sdkx', m).onclick = $('#sdkc', m).onclick = () => m.remove();
  let cust = null;
  const due = () => { const h = (b.settings && b.settings.due_hours) || SVC.DUE_HOURS, p = $('#sdkpr', m).value;
    $('#sdkdue', m).innerHTML = `<i class="i i-clock"></i> Due by ${esc(sdkWhen(SVC.dueBy(b.now || '', p, h)) || '—')} (${esc(p)}: ${+h[p] || 72} hours)`; };
  $('#sdkpr', m).onchange = due; due();
  await sdkCustField($('#sdkcu', m), { id: pre.customer_id,
    onPick: c => { cust = c; const ps = c.projects || [], w = $('#sdkpjw', m); w.hidden = !ps.length;
      /* the technician of the customer's place (settings), when nobody is chosen yet */
      const to = $('#sdkto', m), u = +c.area_tech && b.users.find(x => +x.id === +c.area_tech); $('#sdktoh', m).textContent = '';
      if (u && (!to.value || to.dataset.auto)) { to.value = String(u.id); to.dataset.auto = '1'; $('#sdktoh', m).textContent = `${u.name} looks after ${c.area}`; }
      $('#sdkpj', m).innerHTML = opts([['', 'No project'], ...ps.map(p => [p.id, (p.title || 'Project') + (p.kw ? ` · ${p.kw} kW` : '') + (p.stage ? ` · ${p.stage}` : '')])], ps.length ? (pre.project_id || ps[0].id) : ''); },
    onClear: () => { cust = null; $('#sdkpjw', m).hidden = true; } });
  $('#sdkto', m).onchange = e => { delete e.target.dataset.auto; $('#sdktoh', m).textContent = ''; };
  $('#sdkcat', m).onchange = () => { const t = $('#sdkti', m); if (!t.value.trim()) t.placeholder = $('#sdkcat', m).value || 'e.g. Inverter shows grid fault since morning'; };
  $('#sdks', m).onclick = async () => {
    if (!cust) return sayBad('Choose the customer');
    const title = $('#sdkti', m).value.trim() || $('#sdkcat', m).value; if (!title) return sayBad('Say what the problem is');
    const btn = $('#sdks', m); btn.disabled = true;
    try { const r = await api('service', 'save', { customer_id: cust.id, project_id: +$('#sdkpj', m).value || 0, category: $('#sdkcat', m).value, priority: $('#sdkpr', m).value, source: $('#sdksrc', m).value,
        title, details: $('#sdkde', m).value, assigned_to: +$('#sdkto', m).value || 0, visit_date: $('#sdkvd', m).value });
      if (pre.job_type) { try { await api('service', 'job_save', { ticket_id: r.id, type: pre.job_type, date: $('#sdkvd', m).value, assigned_to: +$('#sdkto', m).value || 0 }); } catch (e) { } }
      m.remove(); toast(`Ticket ${r.no} logged${pre.job_type ? ' with its visit' : ''}`); location.hash = '#/service/' + r.id; }
    catch (e) { btn.disabled = false; }
  };
}

// ---------- Settings (gear, service managers) ----------
async function sdkSettings() {
  let b; try { b = await sdkBoot(true); } catch (e) { return; }
  const s = b.settings, h = s.due_hours;
  const m = modal(`<div class="lvm">
   <div class="lvh"><span class="lvi"><i class="i i-gear"></i></span><div><h2>Service desk settings</h2><small>Categories, due times, job checklist, technician by place, generation check, WhatsApp messages</small></div><button class="lvx" id="sdsx" type="button" title="Close"><i class="i i-x"></i></button></div>
   <div class="lvb">
    <div><label>Categories <span class="mut u-fw400">· one per line</span></label><textarea id="sdscat" rows="6">${esc(s.categories.join('\n'))}</textarea></div>
    <div><label>Due within (hours) by priority</label><div class="sdk-hrs">${b.priorities.map(p => `<label>${esc(p)}<input type="number" min="1" max="2000" data-hp="${esc(p)}" value="${+h[p] || ''}"></label>`).join('')}</div></div>
    <div><label>Job checklist <span class="mut u-fw400">· one item per line</span></label><textarea id="sdschk" rows="8">${esc(s.checklist.join('\n'))}</textarea></div>
    <div class="two"><div><label>Expected units per kWp per day</label><input type="number" step="0.1" min="1" max="8" id="sdsupk" value="${+s.units_per_kwp_day}"></div>
     <div><label>Low generation below (% of expected)</label><input type="number" min="10" max="100" id="sdslow" value="${+s.low_pct}"></div>
     <div><label>AMC visit reminder (days before)</label><input type="number" min="1" max="60" id="sdsamc" value="${+s.amc_remind_days}"></div>
     <div><label for="sdseve">Technicians’ visit reminder</label><select id="sdseve">${[[0, 'Off'], [16, '4 pm'], [17, '5 pm'], [18, '6 pm'], [19, '7 pm'], [20, '8 pm']].map(([v, l]) => `<option value="${v}" ${+s.eve_hour === v ? 'selected' : ''}>${v ? 'Every evening at ' + l : l}</option>`).join('')}</select>
      <small class="mut">In each technician’s bell: “Tomorrow: 3 visits”; a tap gives the visit list with the route.</small>
      <button type="button" class="btn sec sm sdk-evn" id="sdsevn"><i class="i i-bell"></i> Send tomorrow’s now</button></div></div>
    <div class="sdk-area"><label>Technician by place <span class="mut u-fw400">· automatic visits go straight to them</span></label>
     <small class="mut">A place matches the customer’s place or a word in their address; 6 digits is a PIN code. The New ticket window and Give to technician use it too.</small>
     <div id="sdsar"></div>
     <button type="button" class="btn sec sm" id="sdsara"><i class="i i-plus"></i> Add a place</button>
     <div class="sdk-arow sdk-ardef"><span>Every other place</span><select id="sdsard"><option value="0">Nobody · managers give it</option>${b.users.map(u => `<option value="${+u.id}" ${+s.area_default === +u.id ? 'selected' : ''}>${esc(u.name)}</option>`).join('')}</select></div>
     <datalist id="sdsarpl"></datalist></div>
    <div id="sdswa" class="sdk-wa"></div>
   </div>
   <div class="lvf"><button class="btn sec" id="sdsc" type="button">Cancel</button><button class="btn" id="sdss" type="button">Save</button></div></div>`);
  m.classList.add('lvmod');
  $('#sdsx', m).onclick = $('#sdsc', m).onclick = () => m.remove();
  $('#sdsevn', m).onclick = async e => { const b = e.target; b.disabled = true; /* the visit reminders for tomorrow at once (api/service_digest.php) */
    try { const r = await api('service', 'eve_send', { day: 'tomorrow' }); toast(`Tomorrow’s reminder sent to ${r.people} ${r.people === 1 ? 'person' : 'people'} · ${r.visits} visit${r.visits === 1 ? '' : 's'}`); } catch (x) { } finally { b.disabled = false; } };
  const lines = id => $(id, m).value.split('\n').map(x => x.trim()).filter(Boolean);
  const arRow = (a = '', u = 0) => `<div class="sdk-arow"><input data-ara list="sdsarpl" maxlength="60" placeholder="Place or PIN code" value="${esc(a)}" aria-label="Place or PIN code">
    <select data-aru aria-label="Technician"><option value="">Choose…</option>${b.users.map(x => `<option value="${+x.id}" ${+u === +x.id ? 'selected' : ''}>${esc(x.name)}</option>`).join('')}</select>
    <button type="button" class="ib" data-arx title="Remove this place" aria-label="Remove this place"><i class="i i-x"></i></button></div>`;
  $('#sdsar', m).innerHTML = (s.area_tech || []).map(x => arRow(x.area, x.user_id)).join('');
  $('#sdsara', m).onclick = () => { $('#sdsar', m).insertAdjacentHTML('beforeend', arRow()); $$('[data-ara]', m).pop().focus(); };
  $('#sdsar', m).onclick = e => { const x = e.target.closest('[data-arx]'); if (x) x.closest('.sdk-arow').remove(); };
  /* suggestions: the places and PIN codes customers have, most customers first */
  api('service', 'area_places').then(p => { const dl = $('#sdsarpl', m); if (dl) dl.innerHTML = [...(p.places || []).map(x => [x.name, x.n]), ...(p.pins || []).map(x => [x.pin, x.n])]
    .map(([v, n]) => `<option value="${esc(v)}">${n} customer${n === 1 ? '' : 's'}</option>`).join(''); }).catch(() => { });
  /* the WhatsApp messages part (app61.js): a getter for {event: {on, template, lang}} (or an error text); none when it could not load, then left as it is */
  let waGet = null; if (typeof sdkWaSettings === 'function') sdkWaSettings($('#sdswa', m)).then(g => { waGet = g; });
  $('#sdss', m).onclick = async () => { const btn = $('#sdss', m);
    const wa = waGet ? waGet() : undefined; if (typeof wa === 'string') return sayBad(wa);
    btn.disabled = true;
    const due_hours = {}; $$('[data-hp]', m).forEach(i => { if (+i.value > 0) due_hours[i.dataset.hp] = +i.value; });
    const area_tech = $$('.sdk-arow', $('#sdsar', m)).map(r => ({ area: $('[data-ara]', r).value.trim(), user_id: +$('[data-aru]', r).value || 0 })).filter(x => x.area || x.user_id);
    const bad = area_tech.find(x => !x.area || !x.user_id); if (bad) { btn.disabled = false; return sayBad(bad.area ? `Choose the technician for ${bad.area}` : 'Type the place or PIN code for each technician'); }
    try { await api('service', 'settings_save', { area_tech, area_default: +$('#sdsard', m).value || 0, categories: lines('#sdscat'), checklist: lines('#sdschk'), due_hours, units_per_kwp_day: +$('#sdsupk', m).value, low_pct: +$('#sdslow', m).value, amc_remind_days: +$('#sdsamc', m).value, eve_hour: +$('#sdseve', m).value, ...(wa ? { wa } : {}) });
      SDK.boot = null; m.remove(); toast('Service desk settings saved'); if (/^#\/service\/?$/.test(location.hash)) pgService(); }
    catch (e) { btn.disabled = false; } };
}
