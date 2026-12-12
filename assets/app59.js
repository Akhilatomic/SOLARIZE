// Service desk — AMC and money: the AMC tab (contracts with next visit and expiry, New contract / Renew / Bill, the Plans editor behind
// the gear), the Bills & payments tab (finance only), the New / edit bill window with live totals, the bill view (payments, print in the
// tax-bill style, PDF, WhatsApp), payment receipts, and the Bills part of a ticket page. api/service_amc.php; pure rules in SVC (app55.js:
// billTotals, amcEnd, amcInterval, dueTone, billStatus, payNeedsRef, nextAmcVisit). Print / PDF reuse DOC_CSS, printDoc, rupeeWords, inr2,
// fdt (app18.js), acCss, acPdfFromHtml, acRcStamp, acShareClick, acWaFile, acDownload, acFileName (app35.js).
//
// Routes: #/service/amc and #/service/bills open the Service desk on that tab (the bell's "AMC ending soon" links here); pgTicket is
// wrapped once more for that, as app58.js does for the job card.
const SDK_AMC_ST = { Active: 'g', Expired: 'r', Cancelled: '' };
const SDK_BILL_ST = { Unpaid: 'r', 'Part paid': 'y', Paid: 'g', Cancelled: '' };
const SDK_KIND = { amc: 'AMC', service: 'Service', spares: 'Spares' };
const SDK_MODES = ['Cash', 'UPI', 'Bank transfer', 'Cheque', 'Card'];
const SDK_GSTS = [0, 5, 12, 18, 28];
const sdkOpt = (arr, cur) => arr.map(([v, l]) => `<option value="${esc(v)}" ${String(cur ?? '') === String(v) ? 'selected' : ''}>${esc(l)}</option>`).join('');
const sdkFinW = () => canW('finance') && canW('service'); /* prices (plans, contracts) */
/* bills and payments: the same rule as svc_bill_writer() (api/service_amc.php) — reads the desk and the money, and writes both, or does the books (Accounts edit) */
const sdkBillW = () => canR('service') && canR('finance') && ((canW('finance') && canW('service')) || canW('accounts'));
const sdkD = s => s ? dshort(s) : '';
const sdkMonths = n => `${+n} month${+n === 1 ? '' : 's'}`;

const sdkTicketPage2 = pgTicket;
pgTicket = async function (id) { if (!/^\d+$/.test(String(id || '')) && SDK_TABS[id]) { SDK.tab = id; history.replaceState(null, '', '#/service'); return pgService(); } return sdkTicketPage2(id); };

// ======================= AMC tab =======================
const SDK_AF = { view: 'Active', q: '' };
const SDK_AVIEWS = [['Active', 'Active'], ['due', 'Visit due ≤ 30 days'], ['ending', 'Ending ≤ 30 days'], ['Expired', 'Expired'], ['Cancelled', 'Cancelled'], ['', 'All contracts']];
/* the next visit cell: a planned visit (open job) wins; else the rule's date, coloured red / yellow / green */
const sdkNextCell = (r, td) => r.open_job ? `${r.open_ticket ? `<a href="#/service/${+r.open_ticket}">` : '<span>'}${pill('Planned ' + sdkD(r.open_date || ''), SVC.dueTone(r.open_date, td) === 'r' ? 'r' : 'b')}${r.open_ticket ? '</a>' : '</span>'}`
  : r.next_visit ? pill(sdkD(r.next_visit), SVC.dueTone(r.next_visit, td)) : '<span class="mut">—</span>';
function sdkAmcCols(fin, td) {
  return [
    ['Customer', r => `<b>${esc(r.customer_name || '—')}</b><br><small class="mut">${esc([r.phone, r.district].filter(Boolean).join(' · '))}</small>`],
    ['Plant', r => r.kw ? esc(r.kw) + ' kW' : '<span class="mut">—</span>', 'num'],
    ['Plan', r => r.plan_name ? esc(r.plan_name) : '<span class="mut">No plan</span>'],
    ['Period', r => `${esc(sdkD(r.start))} – ${r.end ? esc(sdkD(r.end)) : 'open'}${r.status === 'Active' && r.days_left !== null && r.days_left <= 30 ? `<br><small class="${r.days_left < 0 ? 'over' : 'sdk-warn'}">${r.days_left < 0 ? 'ended' : r.days_left === 0 ? 'ends today' : 'ends in ' + r.days_left + ' d'}</small>` : ''}${r.status !== 'Active' ? '<br>' + pill(r.status, SDK_AMC_ST[r.status]) : ''}`],
    ['Every', r => esc(sdkMonths(r.interval_months))],
    ['Last visit', r => r.last_done ? esc(sdkD(r.last_done)) : '<span class="mut">None</span>'],
    ['Next visit', r => sdkNextCell(r, td)],
    ...(fin ? [['Bill', r => r.bill_no ? `${pill(r.bill_status, SDK_BILL_ST[r.bill_status])}<br><small class="mut">${esc(r.bill_no)}</small>` : '<span class="mut">Not billed</span>']] : []),
    ['', r => `<span class="sdk-ra">${ctxW() && r.status !== 'Cancelled' ? `<button type="button" class="btn sec sm" data-arenew="${+r.id}">Renew</button>` : ''}${fin && sdkBillW() && !r.bill_no && r.status !== 'Cancelled' ? `<button type="button" class="btn sec sm" data-abill="${+r.id}">Bill</button>` : ''}<button type="button" class="btn sec sm" data-aopen="${+r.id}">Open</button></span>`, 'sdk-c-ra']];
}
const ctxW = () => !!(SDK.boot && SDK.boot.can_write);
sdkTab('amc', {
  label: 'AMC', order: 30,
  render: async (box, ctx) => {
    const fin = FIN(), w = !!ctx.boot.can_write, mg = !!ctx.boot.can_manage;
    box.innerHTML = `<div class="sdk-stats" id="sdkast"></div>
     <div class="sdk-filters"><input type="search" id="sdkaq" placeholder="Search customer, phone, place or plan…" value="${esc(SDK_AF.q)}" aria-label="Search contracts">
      <select id="sdkav" aria-label="Which contracts">${sdkOpt(SDK_AVIEWS, SDK_AF.view)}</select><span class="sp"></span>
      ${w ? '<button type="button" class="btn sm" id="sdkanew"><i class="i i-plus"></i> New contract</button>' : ''}
      ${mg ? '<button type="button" class="ib sdk-gear" id="sdkapl" title="AMC plans" aria-label="AMC plans"><i class="i i-gear"></i></button>' : ''}</div>
     <div id="sdkat"><p class="mut">Loading…</p></div>`;
    const load = async () => {
      const v = SDK_AF.view, qs = '&' + new URLSearchParams(Object.entries({ status: v === 'due' || v === 'ending' ? 'Active' : v, due: v === 'due' ? 30 : '', ending: v === 'ending' ? 30 : '', q: SDK_AF.q.trim() }).filter(([, x]) => x !== '')).toString();
      let d; try { d = await api('service', 'amc_list', undefined, qs); } catch (e) { return; }
      if (ctx.stale() || !document.body.contains(box)) return;
      const s = d.stats || {};
      ctx.count(`${d.rows.length} contract${d.rows.length === 1 ? '' : 's'} shown`);
      $('#sdkast', box).innerHTML = [['Active', 'Active', s.active, ''], ['due', 'Visit due ≤ 30 days', s.due, 'y'], ['ending', 'Ending ≤ 30 days', s.ending, 'y'], ['Expired', 'Expired', s.expired, 'r']]
        .map(([k, l, n, t]) => `<button type="button" class="card sdk-stat${SDK_AF.view === k ? ' on' : ''}${t && n ? ' sdk-st-' + t : ''}" data-ast="${k}" aria-pressed="${SDK_AF.view === k}"><small>${esc(l)}</small><b>${+n || 0}</b></button>`).join('');
      $$('[data-ast]', box).forEach(x => x.onclick = () => { SDK_AF.view = x.dataset.ast; $('#sdkav', box).value = SDK_AF.view; load(); });
      const cols = sdkAmcCols(fin, d.today), rows = d.rows, n0 = Math.min(rows.length, LAZY_FIRST), t = $('#sdkat', box);
      const rowHtml = r => `<tr class="row" data-id="${+r.id}">${cols.map(c => `<td${c[2] ? ` class="${c[2]}"` : ''}>${c[1](r)}</td>`).join('')}</tr>`;
      const empty = !d.has_plans && mg ? 'No contracts here. Tip: set up your AMC plans first with the gear button, then press New contract.' : SDK_AF.view === 'Active' && !SDK_AF.q ? 'No active AMC contracts yet. Press New contract to add one.' : 'No contracts match.';
      t.innerHTML = `<div class="card tw"><table class="sdk-tbl"><thead><tr>${cols.map(c => `<th${c[2] ? ` class="${c[2]}"` : ''}>${c[0]}</th>`).join('')}</tr></thead><tbody>${rows.slice(0, n0).map(rowHtml).join('') || `<tr><td colspan="${cols.length}" class="mut">${esc(empty)}</td></tr>`}</tbody></table></div>`
        + (!d.has_plans && mg && rows.length ? '<p class="mut u-fs13">No AMC plans yet: add one with the gear button so new contracts get a price and visits.</p>' : '');
      const tb = $('table', t); let n = n0;
      lazyMore(tb, step => { const next = rows.slice(n, n + step); tb.tBodies[0].insertAdjacentHTML('beforeend', next.map(rowHtml).join('')); n += next.length; return n < rows.length; }, n < rows.length);
    };
    box.addEventListener('click', e => {
      const b = e.target.closest('[data-aopen],[data-arenew],[data-abill]');
      if (b) { if (b.dataset.aopen) sdkAmcView(+b.dataset.aopen, load); else if (b.dataset.arenew) sdkAmcRenewById(+b.dataset.arenew, load); else sdkBillFrom('contract', +b.dataset.abill, load); return; }
      const tr = e.target.closest('tr.row[data-id]'); if (tr && !e.target.closest('a,button,select,input')) sdkAmcView(+tr.dataset.id, load);
    });
    $('#sdkaq', box).oninput = debounce(e => { SDK_AF.q = e.target.value; load(); }, 300);
    $('#sdkav', box).onchange = e => { SDK_AF.view = e.target.value; load(); };
    if ($('#sdkanew', box)) $('#sdkanew', box).onclick = () => sdkAmcModal(null, load);
    if ($('#sdkapl', box)) $('#sdkapl', box).onclick = () => sdkPlans(load);
    await load();
  },
});

/* ---------- one contract ---------- */
async function sdkAmcView(id, done) {
  let d; try { d = await api('service', 'amc_get', undefined, '&id=' + (+id)); } catch (e) { return; }
  const c = d.contract, fin = !!d.fin, w = ctxW() || canW('service'), td = today();
  const kv = (k, v) => v ? `<div><dt>${esc(k)}</dt><dd>${v}</dd></div>` : '';
  const m = modal(`<div class="lvm">
   <div class="lvh"><span class="lvi"><i class="i i-calendar"></i></span><div><h2>AMC · ${esc(c.customer_name || '')}</h2><small>${esc([c.plan_name || 'No plan', c.kw ? c.kw + ' kW' : '', c.district].filter(Boolean).join(' · '))}</small></div><button class="lvx" data-x type="button" title="Close"><i class="i i-x"></i></button></div>
   <div class="lvb">
    <div class="sdk-pills">${pill(c.status, SDK_AMC_ST[c.status])}${c.renewed_from ? ' ' + pill('Renewal') : ''}${fin && c.bill_no ? ' ' + pill('Bill ' + c.bill_no + ' · ' + c.bill_status, SDK_BILL_ST[c.bill_status]) : ''}</div>
    <dl class="sdk-dl">
     ${kv('Period', esc(sdkD(c.start)) + ' – ' + (c.end ? esc(sdkD(c.end)) : 'open') + (c.days_left !== null && c.status === 'Active' ? ` <small class="mut">· ${c.days_left < 0 ? 'ended' : c.days_left + ' days left'}</small>` : ''))}
     ${kv('Visit every', esc(sdkMonths(c.interval_months)))}
     ${kv('Last visit', c.last_done ? esc(sdkD(c.last_done)) : 'None yet')}
     ${kv('Next visit', sdkNextCell(c, td))}
     ${fin ? kv('Price', c.price ? esc(inr2(c.price)) + (d.plan ? ` <small class="mut">+ GST ${+d.plan.gst}%</small>` : '') : 'Not set') : ''}
     ${kv('Phone', c.phone ? `<a href="tel:${esc(sdkTel(c.phone))}">${esc(c.phone)}</a>` : '')}
     ${kv('Project', c.project_id && canR('projects') ? `<a href="#/projects/${+c.project_id}">${esc(c.project_title || 'Project')}</a>` : '')}
    </dl>
    ${d.plan && d.plan.includes ? `<div class="sdk-det">${esc(d.plan.includes)}</div>` : ''}
    ${c.note ? `<div class="lvd">${esc(c.note)}</div>` : ''}
    <h3 class="sdk-h3">Visits</h3>
    ${d.jobs.length ? `<ul class="sdk-jl">${d.jobs.map(j => `<li><a class="sdk-jrow" href="${j.ticket_id ? sdkJobHref(j.ticket_id, j.id) : '#/service'}"><span class="sdk-jd"><b>${esc(j.type || 'Visit')}</b><small class="mut">${esc([j.date ? sdkD(j.date) : 'No date', j.assigned_name || 'Nobody yet', j.ticket_no].filter(Boolean).join(' · '))}</small></span><span class="sdk-jp">${sdkPill(j.status, SDK_JST)}${j.report_no ? `<small class="mut">${esc(j.report_no)}</small>` : ''}</span><i class="i i-chev sdk-jgo"></i></a></li>`).join('')}</ul>`
      : '<p class="mut">No Service desk visits yet. One is made automatically a few days before each visit is due.</p>'}
    ${fin && d.bills.length ? `<h3 class="sdk-h3">Bills</h3><ul class="sdk-bl">${d.bills.map(b => `<li><button type="button" class="sdk-blr" data-bv="${+b.id}"><b>${esc(b.no)}</b><span class="mut">${esc(sdkD(b.date))}</span><span>${esc(inr2(b.total))}</span>${pill(b.status, SDK_BILL_ST[b.status])}</button></li>`).join('')}</ul>` : ''}
    ${d.chain.length > 1 ? `<p class="mut u-fs13">Contract history: ${d.chain.map(x => `${esc(sdkD(x.start))} – ${esc(x.end ? sdkD(x.end) : 'open')} (${esc(x.status)})`).join(' → ')}</p>` : ''}
   </div>
   <div class="lvf">${w && c.status !== 'Cancelled' ? '<button class="btn bad" data-can type="button">Cancel contract</button>' : ''}<span class="sp"></span>
    ${fin && sdkBillW() && !c.bill_no && c.status !== 'Cancelled' ? '<button class="btn sec" data-bill type="button"><i class="i i-receipt"></i> Bill</button>' : ''}
    ${w && c.status !== 'Cancelled' ? '<button class="btn sec" data-ren type="button">Renew</button><button class="btn" data-ed type="button"><i class="i i-pencil"></i> Edit</button>' : ''}</div></div>`);
  m.classList.add('lvmod');
  const close = () => m.remove(), again = () => { close(); if (done) done(); };
  $('[data-x]', m).onclick = close;
  $$('[data-bv]', m).forEach(x => x.onclick = () => { close(); sdkBillView(+x.dataset.bv, done); });
  if ($('[data-bill]', m)) $('[data-bill]', m).onclick = () => { close(); sdkBillFrom('contract', c.id, done); };
  if ($('[data-ren]', m)) $('[data-ren]', m).onclick = () => { close(); sdkAmcRenew(c, done); };
  if ($('[data-ed]', m)) $('[data-ed]', m).onclick = () => { close(); sdkAmcModal(c, done); };
  if ($('[data-can]', m)) $('[data-can]', m).onclick = async () => { const n = await askText(`Cancel this AMC contract of ${c.customer_name}?\n\nNo more automatic visits are made for it. Why? (optional)`); if (n === null) return;
    try { await api('service', 'amc_cancel', { id: c.id, note: n }); toast('Contract cancelled'); again(); } catch (e) { } };
  $$('a', m).forEach(a => a.addEventListener('click', () => close()));
}
async function sdkPlanList(all) { try { return (await api('service', 'plan_list', undefined, all ? '&all=1' : '')).rows; } catch (e) { return null; } }
/* New contract (c = null) or edit one. pre = { customer_id, project_id } when opened from somewhere else. */
async function sdkAmcModal(c, done, pre = {}) {
  const plans = await sdkPlanList(true); if (!plans) return;
  const fin = FIN(), finW = sdkFinW(), live = plans.filter(p => !p.hidden || (c && p.id === c.plan_id));
  const m = modal(`<div class="lvm">
   <div class="lvh"><span class="lvi"><i class="i i-calendar"></i></span><div><h2>${c ? 'Edit AMC contract' : 'New AMC contract'}</h2><small>${c ? esc(c.customer_name || '') : 'Annual maintenance for a customer’s plant'}</small></div><button class="lvx" data-x type="button" title="Close"><i class="i i-x"></i></button></div>
   <div class="lvb">
    ${c ? '' : '<div><label>Customer <em>*</em></label><div id="sdacu"></div></div>'}
    <div id="sdapjw" ${c ? '' : 'hidden'}><label>Project</label><select id="sdapj">${c ? sdkOpt([['', 'No project'], ...(c.project_id ? [[c.project_id, (c.project_title || 'Project') + (c.kw ? ' · ' + c.kw + ' kW' : '')]] : [])], c.project_id) : ''}</select></div>
    <div><label>Plan</label><select id="sdapl">${sdkOpt([['', live.length ? 'No plan' : 'No plans yet (add them with the gear button)'], ...live.map(p => [p.id, p.name + ` · ${sdkMonths(p.months)} · ${p.visits_per_year} visit${p.visits_per_year === 1 ? '' : 's'} a year` + (fin && p.price ? ' · ' + inr(p.price) : '')])], c ? c.plan_id : (live[0] || {}).id)}</select></div>
    <div class="two"><div><label>Start <em>*</em></label><input type="date" id="sdast" value="${esc(c ? c.start : today())}"></div>
     <div><label>End</label><input type="date" id="sdaen" value="${esc(c ? c.end : '')}"></div>
     <div><label>Visit every</label><select id="sdaiv">${sdkOpt([1, 2, 3, 4, 6, 12, 24].map(n => [n, sdkMonths(n)]), c ? c.interval_months : 6)}</select></div>
     ${fin ? `<div><label>Price (₹, before GST)</label><input type="number" min="0" step="0.01" id="sdapr" value="${c ? +c.price || '' : ''}" ${finW ? '' : 'disabled'}></div>` : ''}</div>
    <div><label>Note <span class="mut u-fw400">· optional</span></label><textarea id="sdano" rows="2" ${SPELL}>${esc(c ? c.note || '' : '')}</textarea></div>
    <div class="lvd" id="sdanx"></div>
   </div>
   <div class="lvf"><span class="sp"></span><button class="btn sec" data-x2 type="button">Cancel</button><button class="btn" id="sdasv" type="button">${c ? 'Save' : 'Add contract'}</button></div></div>`);
  m.classList.add('lvmod');
  $('[data-x]', m).onclick = $('[data-x2]', m).onclick = () => m.remove();
  let cust = c ? { id: c.customer_id } : null, endTouched = !!c, ivTouched = !!c, prTouched = !!c;
  const plan = () => plans.find(p => p.id == $('#sdapl', m).value) || null;
  const hint = () => { const st = $('#sdast', m).value, en = $('#sdaen', m).value, nx = SVC.nextAmcVisit({ start: st, end: en, interval_months: +$('#sdaiv', m).value, status: 'Active' });
    $('#sdanx', m).innerHTML = `<i class="i i-clock"></i> ${nx ? `First visit due ${esc(sdkD(nx))}. A Service desk ticket is made automatically a few days before each visit.` : 'No visit falls inside these dates.'}`; };
  const fromPlan = () => { const p = plan(), st = $('#sdast', m).value;
    if (!endTouched && st) $('#sdaen', m).value = SVC.amcEnd(st, p ? p.months : 12);
    if (!ivTouched) $('#sdaiv', m).value = String(p ? SVC.amcInterval(p.visits_per_year) : 6);
    if (fin && !prTouched && $('#sdapr', m)) $('#sdapr', m).value = p && p.price != null ? p.price : '';
    hint(); };
  $('#sdapl', m).onchange = fromPlan; $('#sdast', m).onchange = fromPlan;
  $('#sdaen', m).onchange = () => { endTouched = true; hint(); }; $('#sdaiv', m).onchange = () => { ivTouched = true; hint(); };
  if ($('#sdapr', m)) $('#sdapr', m).oninput = () => { prTouched = true; };
  if (!c) await sdkCustField($('#sdacu', m), { id: pre.customer_id,
    onPick: x => { cust = x; const ps = x.projects || []; $('#sdapjw', m).hidden = !ps.length;
      $('#sdapj', m).innerHTML = sdkOpt([['', 'No project'], ...ps.map(p => [p.id, (p.title || 'Project') + (p.kw ? ` · ${p.kw} kW` : '') + (p.stage ? ` · ${p.stage}` : '')])], ps.length ? (pre.project_id || ps[0].id) : ''); },
    onClear: () => { cust = null; $('#sdapjw', m).hidden = true; } });
  if (!c) fromPlan(); else hint();
  $('#sdasv', m).onclick = async e => {
    if (!cust) return sayBad('Choose the customer');
    if (!$('#sdast', m).value) return sayBad('Choose the start date');
    const body = { plan_id: +$('#sdapl', m).value || 0, start: $('#sdast', m).value, end: $('#sdaen', m).value, interval_months: +$('#sdaiv', m).value, note: $('#sdano', m).value, project_id: +$('#sdapj', m).value || 0 };
    if (c) body.id = c.id; else body.customer_id = cust.id;
    if (finW && $('#sdapr', m) && $('#sdapr', m).value !== '') body.price = +$('#sdapr', m).value;
    const btn = e.currentTarget; btn.disabled = true;
    try { const r = await api('service', 'amc_save', body); m.remove(); toast(c ? 'Contract saved' : 'AMC contract added' + (r.next_visit ? ' · first visit ' + sdkD(r.next_visit) : '')); if (done) done(); }
    catch (x) { btn.disabled = false; }
  };
}
async function sdkAmcRenewById(id, done) { try { const d = await api('service', 'amc_get', undefined, '&id=' + (+id)); sdkAmcRenew(d.contract, done); } catch (e) { } }
/* Renew: a new contract from the day after this one ends (same plan, interval and price unless changed) */
async function sdkAmcRenew(c, done) {
  const plans = await sdkPlanList(false); if (!plans) return;
  const fin = FIN(), finW = sdkFinW(), st0 = c.end ? (() => { const d = new Date(c.end + 'T12:00:00Z'); d.setUTCDate(d.getUTCDate() + 1); return d.toISOString().slice(0, 10); })() : today();
  const live = plans.filter(p => !p.hidden || p.id === c.plan_id), samePlan = () => +$('#sdrpl', m).value === +(c.plan_id || 0);
  const m = modal(`<div class="lvm">
   <div class="lvh"><span class="lvi"><i class="i i-refresh"></i></span><div><h2>Renew AMC</h2><small>${esc(c.customer_name || '')} · now ${esc(sdkD(c.start))} – ${esc(c.end ? sdkD(c.end) : 'open')}</small></div><button class="lvx" data-x type="button" title="Close"><i class="i i-x"></i></button></div>
   <div class="lvb">
    <div><label>Plan</label><select id="sdrpl">${sdkOpt([['', 'No plan'], ...live.map(p => [p.id, p.name + (fin && p.price ? ' · ' + inr(p.price) : '')])], c.plan_id || '')}</select></div>
    <div class="two"><div><label>Start</label><input type="date" id="sdrst" value="${esc(st0)}"></div><div><label>End</label><input type="date" id="sdren"></div>
     ${fin ? `<div><label>Price (₹, before GST)</label><input type="number" min="0" step="0.01" id="sdrpr" ${finW ? '' : 'disabled'}></div>` : ''}</div>
    <div class="lvd"><i class="i i-calendar"></i> The new contract starts the day after this one ends. This one is marked Expired once its end date has passed.</div>
   </div>
   <div class="lvf"><span class="sp"></span><button class="btn sec" data-x2 type="button">Cancel</button><button class="btn" id="sdrsv" type="button">Renew</button></div></div>`);
  m.classList.add('lvmod');
  $('[data-x]', m).onclick = $('[data-x2]', m).onclick = () => m.remove();
  let endTouched = false;
  const fill = () => { const p = plans.find(x => x.id == $('#sdrpl', m).value); if (!endTouched) $('#sdren', m).value = SVC.amcEnd($('#sdrst', m).value, p ? p.months : (c.plan_months || 12));
    if ($('#sdrpr', m)) $('#sdrpr', m).value = samePlan() ? (+c.price || '') : (p && p.price != null ? p.price : ''); };
  $('#sdrpl', m).onchange = fill; $('#sdrst', m).onchange = fill; $('#sdren', m).onchange = () => { endTouched = true; }; fill();
  $('#sdrsv', m).onclick = async e => { const btn = e.currentTarget; btn.disabled = true;
    const body = { id: c.id, plan_id: +$('#sdrpl', m).value || 0, start: $('#sdrst', m).value, end: $('#sdren', m).value };
    if (finW && $('#sdrpr', m) && $('#sdrpr', m).value !== '') body.price = +$('#sdrpr', m).value;
    try { const r = await api('service', 'amc_renew', body); m.remove(); toast(`Renewed · ${sdkD(r.start)} – ${sdkD(r.end)}`); if (done) done(); } catch (x) { btn.disabled = false; } };
}
/* AMC plans (managers): list, add, edit, hide / delete */
async function sdkPlans(done) {
  const rows = await sdkPlanList(true); if (!rows) return;
  const fin = FIN(), finW = sdkFinW(), vts = (SDK.boot && SDK.boot.service_types) || ['AMC visit', 'Periodic maintenance', 'Panel cleaning'];
  const m = modal(`<div class="lvm">
   <div class="lvh"><span class="lvi"><i class="i i-gear"></i></span><div><h2>AMC plans</h2><small>What a contract includes, how long it runs, visits a year, price and GST</small></div><button class="lvx" data-x type="button" title="Close"><i class="i i-x"></i></button></div>
   <div class="lvb">
    ${rows.length ? `<ul class="sdk-bl">${rows.map(p => `<li><div class="sdk-blr sdk-plr"><b>${esc(p.name)}</b><span class="mut">${p.visit_type && p.visit_type !== 'AMC visit' && p.visit_type !== p.name ? esc(p.visit_type) + ' · ' : ''}${esc(sdkMonths(p.months))} · ${p.visits_per_year} visit${p.visits_per_year === 1 ? '' : 's'} a year${fin ? ' · ' + esc(p.price ? inr2(p.price) : 'no price') + ' + GST ' + (+p.gst) + '%' : ''}${p.used ? ` · ${p.used} contract${p.used === 1 ? '' : 's'}` : ''}</span>${p.hidden ? pill('Hidden') : ''}
      <span class="sdk-ra"><button type="button" class="btn sec sm" data-pe="${+p.id}">Edit</button>${p.hidden ? `<button type="button" class="btn sec sm" data-pu="${+p.id}">Show</button>` : `<button type="button" class="ib" data-pd="${+p.id}" title="${p.used ? 'Hide' : 'Delete'}" aria-label="${p.used ? 'Hide' : 'Delete'} plan"><i class="i i-trash"></i></button>`}</span></div></li>`).join('')}</ul>`
      : '<div class="sdk-soon card"><i class="i i-calendar"></i><div><b>No AMC plans yet</b><p class="mut">Add your first plan, for example “Basic AMC · 12 months · 2 visits a year”. New contracts take its length, visits and price.</p></div></div>'}
    <h3 class="sdk-h3" id="sdpft">Add a plan</h3>
    <div class="two"><div><label>Name <em>*</em></label><input id="sdpnm" maxlength="80" placeholder="e.g. Basic AMC"></div>
     <div><label>Months</label><input type="number" min="1" max="60" id="sdpmo" value="12"></div>
     <div><label>Visits a year</label><input type="number" min="1" max="12" id="sdpvi" value="2"></div>
     <div><label>GST %</label><select id="sdpgs">${sdkOpt(SDK_GSTS.map(g => [g, g + '%']), 18)}</select></div>
     <div><label>Type of visit</label><select id="sdpvt" title="The job each automatic visit gets">${sdkOpt(vts.map(t => [t, t]), 'AMC visit')}</select></div>
     ${fin ? `<div><label>Price (₹, before GST)</label><input type="number" min="0" step="0.01" id="sdppr" ${finW ? '' : 'disabled title="Needs finance access"'}></div>` : ''}</div>
    <div><label>What it includes <span class="mut u-fw400">· optional</span></label><textarea id="sdpin" rows="2" ${SPELL} placeholder="Panel cleaning, inverter check, earthing test…"></textarea></div>
   </div>
   <div class="lvf"><button class="btn sec" id="sdpnew" type="button" hidden>New plan instead</button><span class="sp"></span><button class="btn sec" data-x2 type="button">Close</button><button class="btn" id="sdpsv" type="button">Add plan</button></div></div>`);
  m.classList.add('lvmod');
  let edit = null;
  const reopen = () => { m.remove(); sdkPlans(done); if (done) done(); };
  $('[data-x]', m).onclick = $('[data-x2]', m).onclick = () => m.remove();
  const setForm = p => { edit = p; $('#sdpft', m).textContent = p ? 'Edit ' + p.name : 'Add a plan'; $('#sdpsv', m).textContent = p ? 'Save plan' : 'Add plan'; $('#sdpnew', m).hidden = !p;
    $('#sdpnm', m).value = p ? p.name : ''; $('#sdpmo', m).value = p ? p.months : 12; $('#sdpvi', m).value = p ? p.visits_per_year : 2; $('#sdpgs', m).value = String(p ? +p.gst : 18); $('#sdpin', m).value = p ? p.includes || '' : '';
    $('#sdpvt', m).value = p && vts.includes(p.visit_type) ? p.visit_type : 'AMC visit';
    if ($('#sdppr', m)) $('#sdppr', m).value = p && p.price ? p.price : ''; $('#sdpnm', m).focus(); };
  $('#sdpnew', m).onclick = () => setForm(null);
  $$('[data-pe]', m).forEach(x => x.onclick = () => setForm(rows.find(p => p.id == x.dataset.pe)));
  $$('[data-pu]', m).forEach(x => x.onclick = async () => { try { await api('service', 'plan_save', { id: +x.dataset.pu, hidden: 0 }); reopen(); } catch (e) { } });
  $$('[data-pd]', m).forEach(x => x.onclick = async () => { const p = rows.find(y => y.id == x.dataset.pd);
    if (!await ask(p.used ? `Hide “${p.name}”?\n\nIts ${p.used} contract(s) keep it; new contracts cannot choose it.` : `Delete “${p.name}”?\n\nIt goes to the Recycle bin.`)) return;
    try { await api('service', 'plan_delete', { id: p.id }); reopen(); } catch (e) { } });
  $('#sdpsv', m).onclick = async e => { const name = $('#sdpnm', m).value.trim(); if (!name) return sayBad('Give the plan a name');
    const body = { name, months: +$('#sdpmo', m).value || 12, visits_per_year: +$('#sdpvi', m).value || 2, gst: +$('#sdpgs', m).value, includes: $('#sdpin', m).value, visit_type: $('#sdpvt', m).value };
    if (edit) body.id = edit.id; if (finW && $('#sdppr', m) && $('#sdppr', m).value !== '') body.price = +$('#sdppr', m).value;
    const btn = e.currentTarget; btn.disabled = true;
    try { await api('service', 'plan_save', body); toast(edit ? 'Plan saved' : 'Plan added'); reopen(); } catch (x) { btn.disabled = false; } };
}

// ======================= Bills & payments tab (finance) =======================
const SDK_BF = { view: 'bills', kind: '', status: '', q: '' };
sdkTab('bills', {
  label: 'Bills & payments', order: 50, show: () => FIN(),
  render: async (box, ctx) => {
    const F = SDK_BF;
    box.innerHTML = `<div class="sdk-filters"><span class="sdk-seg" role="group" aria-label="Bills or payments"><button type="button" data-bvw="bills" class="${F.view === 'bills' ? 'on' : ''}">Bills</button><button type="button" data-bvw="pays" class="${F.view === 'pays' ? 'on' : ''}">Payments</button></span>
      <input type="search" id="sdkbq" placeholder="${F.view === 'bills' ? 'Search bill no., customer, phone…' : 'Search receipt no., bill no., customer, reference…'}" value="${esc(F.q)}" aria-label="Search">
      ${F.view === 'bills' ? `<select id="sdkbk" aria-label="Kind">${sdkOpt([['', 'Any kind'], ...Object.entries(SDK_KIND)], F.kind)}</select><select id="sdkbs" aria-label="Status">${sdkOpt([['', 'Any status'], ['open', 'Not fully paid'], ...Object.keys(SDK_BILL_ST).map(s => [s, s])], F.status)}</select>` : ''}
      <span class="sp"></span>${sdkBillW() ? '<button type="button" class="btn sm" id="sdkbnew"><i class="i i-plus"></i> New bill</button>' : ''}</div>
     <div id="sdkbt"><p class="mut">Loading…</p></div>`;
    $$('[data-bvw]', box).forEach(x => x.onclick = () => { F.view = x.dataset.bvw; ctx.redraw(); });
    const load = async () => {
      const t = $('#sdkbt', box);
      if (F.view === 'pays') {
        let d; try { d = await api('service', 'pay_list', undefined, F.q.trim() ? '&q=' + encodeURIComponent(F.q.trim()) : ''); } catch (e) { return; }
        if (ctx.stale() || !document.body.contains(box)) return;
        ctx.count(`${d.rows.length} payment${d.rows.length === 1 ? '' : 's'} · ${inr2(d.sum)}`);
        const cols = [['Receipt', r => `<b>${esc(r.receipt_no)}</b>`], ['Date', r => esc(sdkD(r.date))], ['Customer', r => esc(r.customer_name || '—')], ['Bill', r => esc(r.bill_no || '')],
          ['Mode', r => esc(r.mode) + (r.ref_no ? `<br><small class="mut">Ref ${esc(r.ref_no)}</small>` : '')], ['Amount', r => esc(inr2(r.amount)), 'num']];
        sdkLazyTable(t, cols, d.rows.map(r => ({ ...r, id: r.bill_id, pid: r.id })), 'No payments yet.');
        return; }
      const qs = '&' + new URLSearchParams(Object.entries({ kind: F.kind, status: F.status, q: F.q.trim() }).filter(([, v]) => v !== '')).toString();
      let d; try { d = await api('service', 'bill_list', undefined, qs); } catch (e) { return; }
      if (ctx.stale() || !document.body.contains(box)) return;
      ctx.count(`${d.total} bill${d.total === 1 ? '' : 's'} · ${inr2(d.sum.total)} billed · ${inr2(d.sum.balance)} to collect`);
      const cols = [['Bill no.', r => `<b>${esc(r.no)}</b>`], ['Date', r => esc(sdkD(r.date))], ['Customer', r => `${esc(r.customer_name || '—')}${r.phone ? `<br><small class="mut">${esc(r.phone)}</small>` : ''}`], ['Kind', r => esc(SDK_KIND[r.kind] || r.kind)],
        ['Total', r => esc(inr2(r.total)), 'num'], ['Paid', r => esc(inr2(r.paid)), 'num'], ['Balance', r => r.balance ? `<b>${esc(inr2(r.balance))}</b>` : '<span class="mut">—</span>', 'num'], ['Status', r => pill(r.status, SDK_BILL_ST[r.status])]];
      sdkLazyTable(t, cols, d.rows, F.kind || F.status || F.q ? 'No bills match.' : 'No bills yet. Bill an AMC contract from the AMC tab, a finished visit from its ticket, or press New bill.');
    };
    box.addEventListener('click', e => { const tr = e.target.closest('tr.row[data-id]'); if (tr && !e.target.closest('a,button,select,input')) sdkBillView(+tr.dataset.id, load); });
    $('#sdkbq', box).oninput = debounce(e => { F.q = e.target.value; load(); }, 300);
    if ($('#sdkbk', box)) $('#sdkbk', box).onchange = e => { F.kind = e.target.value; load(); };
    if ($('#sdkbs', box)) $('#sdkbs', box).onchange = e => { F.status = e.target.value; load(); };
    if ($('#sdkbnew', box)) $('#sdkbnew', box).onclick = () => sdkBillModal({}, load);
    await load();
  },
});
/* a full-width table with lazyMore; rows need .id (the row click) */
function sdkLazyTable(host, cols, rows, empty) {
  const rowHtml = r => `<tr class="row" data-id="${+r.id}">${cols.map(c => `<td${c[2] ? ` class="${c[2]}"` : ''}>${c[1](r)}</td>`).join('')}</tr>`, n0 = Math.min(rows.length, LAZY_FIRST);
  host.innerHTML = `<div class="card tw"><table class="sdk-tbl"><thead><tr>${cols.map(c => `<th${c[2] ? ` class="${c[2]}"` : ''}>${c[0]}</th>`).join('')}</tr></thead><tbody>${rows.slice(0, n0).map(rowHtml).join('') || `<tr><td colspan="${cols.length}" class="mut">${esc(empty)}</td></tr>`}</tbody></table></div>`;
  const tb = $('table', host); let n = n0;
  lazyMore(tb, step => { const next = rows.slice(n, n + step); tb.tBodies[0].insertAdjacentHTML('beforeend', next.map(rowHtml).join('')); n += next.length; return n < rows.length; }, n < rows.length);
}

/* ---------- New / edit bill ---------- */
/* from = 'contract' | 'job': the server's suggested lines (plan + period; charge + spares used); a thing billed already opens its bill */
async function sdkBillFrom(from, id, done) {
  let p; try { p = await api('service', 'bill_prefill', undefined, `&${from === 'contract' ? 'contract_id' : 'job_id'}=${+id}`); } catch (e) { return; }
  if (p.billed) { toast(`Billed already: ${p.billed.no}`); return sdkBillView(p.billed.id, done); }
  sdkBillModal(Object.assign(p, { from, src_id: +id }), done);
}
/* pre = {} (a free bill), a bill_prefill answer + {from, src_id}, or {bill} to edit one */
async function sdkBillModal(pre, done) {
  const ed = pre.bill || null;
  let lines = (ed ? ed.lines : pre.lines && pre.lines.length ? pre.lines : [{ item: '', qty: 1, rate: '', gst: 18 }]).map(l => ({ item: l.item, qty: l.qty, rate: l.rate, gst: +l.gst }));
  const m = modal(`<div class="lvm sdk-bm">
   <div class="lvh"><span class="lvi"><i class="i i-receipt"></i></span><div><h2>${ed ? 'Edit bill ' + esc(ed.no) : 'New bill'}</h2><small>${ed ? esc(ed.customer_name || '') : pre.from === 'contract' ? 'AMC contract' : pre.from === 'job' ? 'Service visit' : 'Service, AMC or spares'}</small></div><button class="lvx" data-x type="button" title="Close"><i class="i i-x"></i></button></div>
   <div class="lvb">
    ${ed ? '' : `<div><label>Customer <em>*</em></label><div id="sdbcu"></div></div>`}
    <div class="two">${ed || pre.from ? '' : `<div><label>Kind</label><select id="sdbkd">${sdkOpt(Object.entries(SDK_KIND).filter(([k]) => k !== 'amc'), 'service')}</select></div>`}
     <div><label>Bill date</label><input type="date" id="sdbdt" value="${esc(ed ? ed.date : today())}"></div></div>
    <div class="tw sdk-lnw"><table class="sdk-ln"><thead><tr><th>Item</th><th class="num">Qty</th><th class="num">Rate (₹)</th><th>GST</th><th class="num">Amount</th><th></th></tr></thead><tbody id="sdblb"></tbody></table></div>
    <button type="button" class="btn sec sm" id="sdbadd"><i class="i i-plus"></i> Add line</button>
    <div class="sdk-btot" id="sdbtot"></div>
    <div><label>Note <span class="mut u-fw400">· optional, printed on the bill</span></label><textarea id="sdbno" rows="2" ${SPELL}>${esc(ed ? ed.note || '' : pre.note || '')}</textarea></div>
    ${ed ? '' : '<div class="lvd"><i class="i i-receipt"></i> The bill number (…/SRV/year/no.) is given when you save. Amounts are before GST; GST is added per line.</div>'}
   </div>
   <div class="lvf"><span class="sp"></span><button class="btn sec" data-x2 type="button">Cancel</button><button class="btn" id="sdbsv" type="button">${ed ? 'Save' : 'Save bill'}</button></div></div>`, true);
  m.classList.add('lvmod');
  $('[data-x]', m).onclick = $('[data-x2]', m).onclick = () => m.remove();
  let cust = ed ? { id: ed.customer_id } : null;
  const tot = () => { const t = SVC.billTotals(lines.filter(l => String(l.item || '').trim()));
    $('#sdbtot', m).innerHTML = `<div><span>Taxable</span><b>${esc(inr2(t.taxable))}</b></div><div><span>GST</span><b>${esc(inr2(t.gst))}</b></div><div><span>Rounding</span><b>${esc(inr2(t.round_off))}</b></div><div class="sdk-gt"><span>Total</span><b>${esc(inr2(t.total))}</b></div>`;
    $$('[data-lamt]', m).forEach(x => { const l = lines[+x.dataset.lamt]; x.textContent = inr2(SVC.billTotals([l]).taxable); }); };
  const draw = () => { $('#sdblb', m).innerHTML = lines.map((l, i) => `<tr>
      <td><input data-li="${i}" data-lk="item" maxlength="200" value="${esc(l.item || '')}" placeholder="What is billed" aria-label="Item"></td>
      <td class="num"><input type="number" min="0" step="any" data-li="${i}" data-lk="qty" value="${esc(String(l.qty ?? ''))}" aria-label="Quantity"></td>
      <td class="num"><input type="number" min="0" step="0.01" data-li="${i}" data-lk="rate" value="${esc(String(l.rate ?? ''))}" aria-label="Rate"></td>
      <td><select data-li="${i}" data-lk="gst" aria-label="GST">${sdkOpt(SDK_GSTS.map(g => [g, g + '%']), +l.gst)}</select></td>
      <td class="num" data-lamt="${i}"></td>
      <td><button type="button" class="ib" data-ldel="${i}" title="Remove line" aria-label="Remove line" ${lines.length < 2 ? 'disabled' : ''}><i class="i i-x"></i></button></td></tr>`).join('');
    $$('[data-li]', m).forEach(x => x.oninput = x.onchange = () => { const l = lines[+x.dataset.li], k = x.dataset.lk; l[k] = k === 'item' ? x.value : x.value === '' ? '' : +x.value; tot(); });
    $$('[data-ldel]', m).forEach(x => x.onclick = () => { lines.splice(+x.dataset.ldel, 1); draw(); });
    tot(); };
  draw();
  $('#sdbadd', m).onclick = () => { lines.push({ item: '', qty: 1, rate: '', gst: 18 }); draw(); const ins = $$('[data-lk="item"]', m); if (ins.length) ins[ins.length - 1].focus(); };
  if (!ed) { if (pre.from) { cust = pre.customer || { id: pre.customer_id }; $('#sdbcu', m).innerHTML = `<div class="sdk-cpick"><span><b>${esc((pre.customer || {}).name || '')}</b><small class="mut">${esc([(pre.customer || {}).phone, (pre.customer || {}).district].filter(Boolean).join(' · '))}</small></span></div>`; }
    else await sdkCustField($('#sdbcu', m), { id: pre.customer_id, onPick: c => { cust = c; }, onClear: () => { cust = null; } }); }
  $('#sdbsv', m).onclick = async e => {
    if (!cust) return sayBad('Choose the customer');
    const ls = lines.filter(l => String(l.item || '').trim()).map(l => ({ item: String(l.item).trim(), qty: +l.qty || 0, rate: +l.rate || 0, gst: +l.gst || 0 }));
    if (!ls.length) return sayBad('Add at least one line');
    if (ls.some(l => l.qty <= 0)) return sayBad('Every line needs a quantity');
    if (SVC.billTotals(ls).total <= 0) return sayBad('The bill total must be more than ₹0');
    const body = { lines: ls, date: $('#sdbdt', m).value, note: $('#sdbno', m).value };
    if (ed) body.id = ed.id; else if (pre.from) { body.from = pre.from; body[pre.from === 'contract' ? 'contract_id' : 'job_id'] = pre.src_id; }
    else Object.assign(body, { customer_id: cust.id, kind: $('#sdbkd', m) ? $('#sdbkd', m).value : 'service', ref_id: pre.ref_id || 0 });
    const btn = e.currentTarget; btn.disabled = true;
    try { const r = await api('service', 'bill_save', body); m.remove(); toast(ed ? 'Bill saved' : `Bill ${r.no} made`); if (done) done(); sdkBillView(r.id, done); }
    catch (x) { btn.disabled = false; }
  };
}

/* ---------- the printed bill (tax-bill style) and receipt ---------- */
const sdkCo = co => { const CN = co.name || 'Jasper Solar Solutions', ph = [co.phone, co.email, co.site].filter(Boolean);
  return [CN, `<div class="dhco"><img src="${location.origin}/assets/logo.png" alt=""><div><b>${esc(CN)}</b><div class="dco">${esc(co.address || '')}${co.gstin ? '<br>GSTIN ' + esc(co.gstin) : ''}${ph.length ? '<br>' + ph.map(esc).join(' · ') : ''}</div></div></div>`]; };
function sdkBillHtml(d, seal) {
  const b = d.bill, cu = d.customer || {}, co = d.company || {}, [CN, head] = sdkCo(co), nb = n => (+n || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const inter = !!(cu.gst_no && co.gstin && String(cu.gst_no).slice(0, 2) !== String(co.gstin).slice(0, 2));
  const rows = b.lines.map(l => { const t = SVC.billTotals([l]); return { ...l, tv: t.taxable, g: t.gst }; });
  const byRate = {}; rows.forEach(x => { if (+x.gst) byRate[+x.gst] = (byRate[+x.gst] || 0) + x.g; });
  const taxLines = Object.keys(byRate).map(Number).sort((a, c) => a - c).flatMap(r => inter ? [[`IGST ${r}%`, byRate[r]]] : [[`CGST ${r / 2}%`, byRate[r] / 2], [`SGST ${r / 2}%`, byRate[r] / 2]]);
  const bank = co.bank ? [['Bank', co.bank.bank], ['Account name', co.bank.name], ['Account no.', co.bank.account], ['IFSC', co.bank.ifsc]].filter(x => x[1]) : [];
  const ref = d.ref || {}, about = b.kind === 'amc' ? (ref.start ? `AMC ${fdt(ref.start)} – ${ref.end ? fdt(ref.end) : 'open'}` : 'AMC') : [d.ticket && d.ticket.no, ref.report_no, ref.type].filter(Boolean).map(esc).join(' · ');
  const meta = [['Invoice no.', `<b>${esc(b.no)}</b>`], ['Date', esc(fdt(b.date))], ['For', esc(SDK_KIND[b.kind] || '') + (about ? ' · ' + (b.kind === 'amc' ? esc(about) : about) : '')]];
  const addr = [cu.address, cu.district, cu.pincode].filter(Boolean).join(', ');
  return `${b.status === 'Cancelled' ? '<div class="dwm" aria-hidden="true">CANCELLED</div>' : ''}<div class="dhead">${head}<h1>TAX INVOICE</h1></div>
    <div class="dmeta">${meta.map(([l, x]) => `<div><span>${l}</span>${x}</div>`).join('')}</div>
    <div class="dbs"><div class="dbox"><h4>Bill to</h4><b>${esc(cu.name || '')}</b>${addr ? '<br>' + esc(addr) : ''}${cu.gst_no ? '<br>GSTIN: ' + esc(cu.gst_no) : ''}${cu.phone ? '<br>Ph: ' + esc(cu.phone) : ''}${cu.consumer_no ? '<br>Consumer no. ' + esc(cu.consumer_no) : ''}</div>
     <div class="dbox"><h4>Service at</h4>${esc(addr || '—')}</div></div>
    <table class="dt dit"><thead><tr><th>#</th><th class="l">Item &amp; description</th><th>Qty</th><th>Rate (₹)</th><th>Taxable (₹)</th><th>GST</th><th>GST (₹)</th><th>Amount (₹)</th></tr></thead><tbody>
     ${rows.map((x, i) => `<tr><td>${i + 1}</td><td>${esc(x.item)}</td><td class="r">${+x.qty}</td><td class="r">${nb(x.rate)}</td><td class="r">${nb(x.tv)}</td><td class="r">${+x.gst}%</td><td class="r">${nb(x.g)}</td><td class="r">${nb(x.tv + x.g)}</td></tr>`).join('')}</tbody></table>
    <div class="dfoot"><div><div class="dbox"><span class="dlbl">Total in words:</span> <b>${esc(rupeeWords(b.total))}</b></div>
      ${b.note ? `<div class="dbox"><h4>Notes</h4><div class="dsmall">${esc(b.note)}</div></div>` : ''}
      ${bank.length ? `<div class="dbox"><h4>Bank account details</h4><div class="dsmall">${bank.map(([l, x], i) => `${i === 2 ? '<br>' : i ? ' · ' : ''}${l}: <b>${esc(x)}</b>`).join('')}</div></div>` : ''}</div>
     <table class="dt dtot"><tbody><tr><td>Sub total</td><td class="r">${inr2(b.taxable)}</td></tr>${taxLines.map(([l, a]) => `<tr><td>${l}</td><td class="r">${inr2(a)}</td></tr>`).join('')}
      <tr><td>Rounding</td><td class="r">${inr2(b.round_off)}</td></tr><tr class="dgt"><td>Total</td><td class="r">${inr2(b.total)}</td></tr>
      ${b.paid ? `<tr class="dpay"><td>Payment made (−)</td><td class="r">${inr2(b.paid)}</td></tr><tr class="dbal"><td>Balance due</td><td class="r">${inr2(b.balance)}</td></tr>` : ''}</tbody></table></div>
    <div class="dsign">${acRcStamp(CN, co.signoff || {}, seal)}</div>`;
}
function sdkRcptHtml(d, p, seal) {
  const b = d.bill, cu = d.customer || {}, co = d.company || {}, [CN, head] = sdkCo(co), list = d.payments || [], i = list.findIndex(x => x.id === p.id);
  const before = (i < 0 ? [] : list.slice(0, i)).reduce((t, x) => t + (+x.amount || 0), 0), amt = +p.amount || 0, bal = Math.round((b.total - before - amt) * 100) / 100;
  return `<div class="dhead">${head}</div><h1 class="drt">PAYMENT RECEIPT</h1>
    <div class="drc"><div class="rf"><span>Receipt no.</span><b>${esc(p.receipt_no)}</b><span>Payment date</span><b>${fdt(p.date)}</b><span>Reference number</span><b>${esc(p.ref_no || (SVC.payNeedsRef(p.mode) ? '' : 'Cash'))}</b><span>Payment mode</span><b>${esc(p.mode || '')}</b><span>Amount received in words</span><b>${esc(rupeeWords(amt))}</b></div>
     <div class="drbox"><small>Amount Received</small><b>${inr2(amt)}</b></div></div>
    <div class="drfrom"><div><h4>Received from</h4><b>${esc(cu.name || '')}</b><br>${esc([cu.address, cu.district, cu.pincode].filter(Boolean).join(', '))}${cu.phone ? '<br>Ph: ' + esc(cu.phone) : ''}</div>${acRcStamp(CN, co.signoff || {}, seal)}</div>
    <table class="dt"><thead><tr><th>Payment for</th><th>Date</th><th class="r">Amount</th><th class="r">Received earlier</th><th class="r">This payment</th><th class="r">Balance due</th></tr></thead>
     <tbody><tr><td>${esc((SDK_KIND[b.kind] || 'Service') + ' bill ' + b.no)}</td><td>${fdt(b.date)}</td><td class="r">${inr2(b.total)}</td><td class="r">${inr2(before)}</td><td class="r">${inr2(amt)}</td><td class="r"><b>${inr2(Math.max(0, bal))}</b></td></tr></tbody></table>`;
}
/* a document window: preview at A4 width shrunk to fit, Print / PDF / WhatsApp, and the seal box for an admin.
   make.noSeal: no seal box; make.fit: print on one A4 page; phone === false: WhatsApp without a number (pick the chat in WhatsApp) */
function sdkDocWin(title, cls, make, name, phone, waText) {
  acCss();
  const co = (make.co || {}), so = co.signoff || {}, adm = !!(ME && ME.role === 'admin'), hasSo = !!(so.sign || so.seal);
  let seal = false, doc = make(seal), pdfP = null;
  const m = modal(`<div class="mh"><h3>${esc(title)}</h3><button class="ib" data-x title="Close" type="button"><i class="i i-x"></i></button></div>
    <div class="bar acx-rcb"><button class="btn" data-pdf type="button"><i class="i i-download"></i> PDF</button><button class="btn sec" data-wa type="button"><i class="i i-whatsapp"></i> WhatsApp</button><span class="sp"></span>
     ${adm && !make.noSeal ? `<label class="acx-seal" title="${hasSo ? 'Print the company seal and signature' : 'Upload the seal and signature first: Quotations › gear button › Quotation settings › Seal and signature'}"><input type="checkbox" data-seal ${hasSo ? '' : 'disabled'}> Seal &amp; signature</label>` : ''}<button class="btn sec" data-print type="button">Print</button></div>
    <div class="gdp acx-pv"><div class="acx-doc"><div class="doc ${cls}">${doc}</div></div></div>`, true);
  const pv = $('.acx-pv', m), pd = $('.doc', pv), ro = window.ResizeObserver ? new ResizeObserver(() => fit()) : null;
  const fit = () => { if (!m.isConnected) { if (ro) ro.disconnect(); return; } const cs = getComputedStyle(pv), k = Math.min(1, (pv.clientWidth - parseFloat(cs.paddingLeft) - parseFloat(cs.paddingRight)) / 794); pd.style.zoom = k > 0 && k < 1 ? k : ''; };
  fit(); if (ro) ro.observe(pv);
  const css = DOC_CSS + (cls === 'dtax' ? ACX_A4_FILL : '');
  const pdf = () => pdfP = pdfP || acPdfFromHtml(`<div class="doc ${cls}">${doc}</div>`, css, name).catch(e => { pdfP = null; throw e; });
  const sb = $('[data-seal]', m); if (sb) sb.onchange = () => { seal = sb.checked; doc = make(seal); pd.innerHTML = doc; pdfP = null; };
  $('[data-x]', m).onclick = () => m.remove();
  $('[data-print]', m).onclick = () => printDoc(title, `<div class="doc ${cls}">${doc}</div>`, cls === 'dtax' || !!make.fit);
  $('[data-pdf]', m).onclick = e => acShareClick(e.currentTarget, false, async () => { acDownload(await pdf()); return true; });
  $('[data-wa]', m).onclick = e => { if (phone !== false && !String(phone || '').replace(/\D/g, '')) return toast('This customer has no phone number', true);
    acShareClick(e.currentTarget, true, async win => { await acWaFile(await pdf(), phone || '', waText, win); return true; }); };
  return m;
}
function sdkPrintBill(d) {
  const b = d.bill, cu = d.customer || {}, co = d.company || {}, make = seal => sdkBillHtml(d, seal); make.co = co;
  sdkDocWin(`Bill ${b.no} — ${cu.name || ''}`, 'dtax', make, acFileName('Bill', b.no, cu.name), cu.phone,
    `Dear ${cu.name || 'customer'},\n\nPlease find attached our bill ${b.no} for ${inr2(b.total)}${b.balance && b.balance < b.total ? ` (balance due ${inr2(b.balance)})` : ''}.\n\nRegards,\n${(ME || {}).name || ''}\n${co.name || ''}`);
}
function sdkPrintRcpt(d, p) {
  const cu = d.customer || {}, co = d.company || {}, make = seal => sdkRcptHtml(d, p, seal); make.co = co;
  sdkDocWin(`Payment receipt ${p.receipt_no} — ${cu.name || ''}`, 'drcpt', make, acFileName('Receipt', p.receipt_no, cu.name), cu.phone,
    `Dear ${cu.name || 'customer'},\n\nThank you. We have received ${inr2(p.amount)} against bill ${d.bill.no}. Please find the receipt ${p.receipt_no} attached.\n\nRegards,\n${(ME || {}).name || ''}\n${co.name || ''}`);
}

/* ---------- one bill: summary, payments, actions ---------- */
async function sdkBillView(id, done) {
  let d; try { d = await api('service', 'bill_get', undefined, '&id=' + (+id)); } catch (e) { return; }
  const b = d.bill, cu = d.customer || {}, w = !!d.can_write, mg = !!d.can_manage, open = b.status !== 'Cancelled';
  const m = modal(`<div class="lvm">
   <div class="lvh"><span class="lvi"><i class="i i-receipt"></i></span><div><h2>Bill ${esc(b.no)}</h2><small>${esc(cu.name || '')} · ${esc(SDK_KIND[b.kind] || b.kind)} · ${esc(sdkD(b.date))}</small></div><button class="lvx" data-x type="button" title="Close"><i class="i i-x"></i></button></div>
   <div class="lvb">
    <div class="sdk-pills">${pill(b.status, SDK_BILL_ST[b.status])}${d.ticket ? ` <a href="#/service/${+d.ticket.id}" data-go>${pill(d.ticket.no, 'b')}</a>` : ''}</div>
    <div class="sdk-btot"><div><span>Total</span><b>${esc(inr2(b.total))}</b></div><div><span>Paid</span><b>${esc(inr2(b.paid))}</b></div><div class="sdk-gt"><span>Balance</span><b>${esc(inr2(b.balance))}</b></div></div>
    <ul class="sdk-spl">${b.lines.map(l => `<li><span>${esc(l.item)} <small class="mut">× ${+l.qty} @ ${esc(inr2(l.rate))} + ${+l.gst}%</small></span><b>${esc(inr2(SVC.billTotals([l]).taxable))}</b></li>`).join('')}</ul>
    ${b.note ? `<div class="lvd">${esc(b.note)}</div>` : ''}
    <h3 class="sdk-h3">Payments</h3>
    ${d.payments.length ? `<ul class="sdk-bl">${d.payments.map(p => `<li><div class="sdk-blr"><b>${esc(p.receipt_no)}</b><span class="mut">${esc(sdkD(p.date))} · ${esc(p.mode)}${p.ref_no ? ' · Ref ' + esc(p.ref_no) : ''}</span><span>${esc(inr2(p.amount))}</span>
      <span class="sdk-ra"><button type="button" class="btn sec sm" data-rc="${+p.id}"><i class="i i-receipt"></i> Receipt</button>${mg ? `<button type="button" class="ib" data-pdl="${+p.id}" title="Delete payment" aria-label="Delete payment"><i class="i i-trash"></i></button>` : ''}</span></div></li>`).join('')}</ul>` : '<p class="mut">No payment yet.</p>'}
    ${w && open && b.balance > 0 ? `<div class="sdk-pay" id="sdpyf">
      <div class="two"><div><label>Date</label><input type="date" id="sdpyd" value="${today()}"></div><div><label>Amount (₹)</label><input type="number" min="0" step="0.01" id="sdpya" value="${b.balance}"></div>
       <div><label>Mode</label><select id="sdpym">${sdkOpt((d.modes || SDK_MODES).map(x => [x, x]), 'UPI')}</select></div><div><label>Reference no. <span id="sdpyr" class="mut u-fw400"></span></label><input id="sdpyn" maxlength="60" autocomplete="off" placeholder="UTR / cheque / transaction no."></div></div>
      <div><label>Note <span class="mut u-fw400">· optional</span></label><input id="sdpyo" maxlength="300"></div>
      <button type="button" class="btn" id="sdpys"><i class="i i-plus"></i> Add payment</button></div>` : ''}
   </div>
   <div class="lvf">${mg && open && !d.payments.length ? '<button class="btn bad" data-bc type="button">Cancel bill</button>' : ''}<span class="sp"></span>
    ${w && open ? '<button class="btn sec" data-be type="button"><i class="i i-pencil"></i> Edit</button>' : ''}<button class="btn" data-bp type="button"><i class="i i-file"></i> Print bill</button></div></div>`);
  m.classList.add('lvmod');
  const close = () => m.remove(), again = () => { close(); if (done) done(); sdkBillView(b.id, done); };
  $('[data-x]', m).onclick = close;
  if ($('[data-go]', m)) $('[data-go]', m).onclick = close;
  $('[data-bp]', m).onclick = () => sdkPrintBill(d);
  $$('[data-rc]', m).forEach(x => x.onclick = () => sdkPrintRcpt(d, d.payments.find(p => p.id == x.dataset.rc)));
  $$('[data-pdl]', m).forEach(x => x.onclick = async () => { const p = d.payments.find(y => y.id == x.dataset.pdl);
    if (!await ask(`Delete payment ${p.receipt_no} of ${inr2(p.amount)}?\n\nIt goes to the Recycle bin; its receipt number is not given again.`)) return;
    try { await api('service', 'pay_delete', { id: p.id }); toast('Payment deleted'); again(); } catch (e) { } });
  if ($('[data-be]', m)) $('[data-be]', m).onclick = () => { close(); sdkBillModal({ bill: Object.assign({}, b, { customer_name: cu.name }) }, () => { if (done) done(); }); };
  if ($('[data-bc]', m)) $('[data-bc]', m).onclick = async () => { const n = await askText(`Cancel bill ${b.no}?\n\nIt keeps its number and shows as Cancelled. Why? (optional)`); if (n === null) return;
    try { await api('service', 'bill_cancel', { id: b.id, note: n }); toast('Bill cancelled'); again(); } catch (e) { } };
  if ($('#sdpys', m)) {
    const refHint = () => { const need = SVC.payNeedsRef($('#sdpym', m).value); $('#sdpyr', m).textContent = need ? '· needed' : '· not needed for cash'; $('#sdpyn', m).disabled = !need; };
    $('#sdpym', m).onchange = refHint; refHint();
    $('#sdpys', m).onclick = async e => { const mode = $('#sdpym', m).value, ref = $('#sdpyn', m).value.trim(), amt = +$('#sdpya', m).value;
      if (!(amt > 0)) return sayBad('Enter the amount received');
      if (SVC.payNeedsRef(mode) && !ref) return sayBad('Add the reference number (UTR / cheque / transaction no.), or set the mode to Cash');
      const btn = e.currentTarget; btn.disabled = true;
      try { const r = await api('service', 'pay_save', { bill_id: b.id, date: $('#sdpyd', m).value, amount: amt, mode, ref_no: SVC.payNeedsRef(mode) ? ref : '', note: $('#sdpyo', m).value });
        toast(`Payment saved · receipt ${r.receipt_no}`); close(); if (done) done();
        const nd = await api('service', 'bill_get', undefined, '&id=' + b.id); const p = nd.payments.find(x => x.id === r.id); sdkBillView(b.id, done); if (p) sdkPrintRcpt(nd, p); }
      catch (x) { btn.disabled = false; } };
  }
}

// ======================= Bills part of a ticket page (finance) =======================
sdkTicketPart('bills', {
  order: 30,
  html: () => FIN() ? '<div class="card"><div class="sv-ch"><h3>Bills</h3></div><div data-sdktb><p class="mut">Loading…</p></div></div>' : '',
  bind: async (root, d, reload) => {
    if (!FIN() || !root) return; const box = $('[data-sdktb]', root); if (!box) return;
    let r; try { r = await api('service', 'ticket_bills', undefined, '&ticket_id=' + (+d.ticket.id)); } catch (e) { box.innerHTML = ''; return; }
    if (!document.body.contains(box)) return;
    const todo = r.jobs.filter(j => j.billable);
    box.innerHTML = (r.bills.length ? `<ul class="sdk-bl">${r.bills.map(b => `<li><button type="button" class="sdk-blr" data-bv="${+b.id}"><b>${esc(b.no)}</b><span class="mut">${esc(sdkD(b.date))} · ${esc(SDK_KIND[b.kind] || b.kind)}</span><span>${esc(inr2(b.total))}</span>${pill(b.status, SDK_BILL_ST[b.status])}</button></li>`).join('')}</ul>` : '')
      + (todo.length ? `<ul class="sdk-bl">${todo.map(j => `<li><div class="sdk-blr"><b>${esc(j.type || 'Visit')}</b><span class="mut">${esc([j.date ? sdkD(j.date) : '', j.report_no, j.charge ? 'charge ' + inr2(j.charge) : '', j.spares ? j.spares + ' spare' + (j.spares === 1 ? '' : 's') + ' used' : ''].filter(Boolean).join(' · '))}</span>
          ${r.can_write ? `<span class="sdk-ra"><button type="button" class="btn sm" data-bj="${+j.id}"><i class="i i-receipt"></i> Bill this visit</button></span>` : ''}</div></li>`).join('')}</ul>` : '')
      + (!r.bills.length && !todo.length ? '<p class="mut">No bills. A finished visit with a charge or spares used can be billed here.</p>' : '');
    $$('[data-bv]', box).forEach(x => x.onclick = () => sdkBillView(+x.dataset.bv, reload));
    $$('[data-bj]', box).forEach(x => x.onclick = () => sdkBillFrom('job', +x.dataset.bj, reload));
  },
});
