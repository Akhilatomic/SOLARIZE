// Service desk — the parts that live elsewhere in the CRM (Task 6, docs/superpowers/specs/2026-11-29-service-desk-design.md "Elsewhere"):
//   * the customer profile's Service tab (sdkProfileTab, called from app11.js showTab): one request, service/customer_summary;
//   * the #/service/<tab> routes (#/service/jobs, /amc, /bills, /claims …) and #/service/overdue (Tickets, overdue only), which the
//     dashboard tiles, the bell and the global search open.
// Access: canR('service') — a Business Associate never has it (ROLE_NEVER), so the tab and the routes are not drawn for them.
// The pure rule SDKX.summaryTiles is Node-tested (tests/svc_integration.test.js).

const SDKX = {
  /* the profile's summary row: [key, label, value, sub, tone] for the AMC, warranty, open tickets and generation */
  summaryTiles(s, today) {
    const amc = s.amc, g = s.gen || {}, w = { in: ['In warranty', 'g'], out: ['Out of warranty', 'y'], unknown: ['Not known', ''] }[s.warranty] || ['Not known', ''];
    const nv = amc && amc.next_visit, late = nv && today && nv < today;
    return [
      ['tickets', 'Open tickets', String(+s.open_tickets || 0), s.overdue_tickets ? `${+s.overdue_tickets} overdue` : (+s.open_tickets ? 'Being handled' : 'Nothing open'), s.overdue_tickets ? 'r' : ''],
      ['amc', 'AMC', amc ? amc.status : 'None', amc ? (nv ? (amc.planned ? 'Visit planned ' : 'Next visit ') + nv + (late ? ' (overdue)' : '') : (amc.end ? 'Ends ' + amc.end : 'No visit due')) : 'No contract', amc ? (amc.status !== 'Active' || late ? 'r' : '') : 'y'],
      ['warranty', 'Warranty', w[0], s.warranty_till ? 'Till ' + s.warranty_till : '', w[1] === 'y' ? 'y' : ''],
      ['gen', 'Generation', g.avg === null || g.avg === undefined ? '—' : `${g.avg} units/day`, g.avg === null || g.avg === undefined ? (+g.readings ? 'Needs 2 readings' : 'No readings') : `Expected ${g.expected}${g.low ? ' · low' : ''}`, g.low ? 'r' : '']];
  },
};
if (typeof module !== 'undefined') module.exports = { SDKX };

if (typeof window !== 'undefined') {
  /* #/service/<tab>: route() turns the id into a number (NaN for a word), so read the tab from the address instead */
  const sdkTicketPage3 = pgTicket;
  pgTicket = async function (id) {
    const m = /^#\/service\/([a-z]+)\/?$/.exec(location.hash.replace(/\?.*$/, ''));
    if (m) { const k = m[1];
      if (k === 'overdue') { SDK.tab = 'tickets'; Object.assign(SDK.f, { status: 'active', overdue: 1 }); }
      else if (k === 'amcdue' && typeof SDK_AF !== 'undefined') { SDK.tab = 'amc'; SDK_AF.view = 'due'; }
      else if (SDK_TABS[k]) SDK.tab = k;
      history.replaceState(null, '', '#/service'); return pgService(); }
    return sdkTicketPage3(id);
  };
}

/* ---------- customer profile › Service ---------- */
async function sdkProfileTab(box, c, id) {
  box.innerHTML = '<p class="mut">Loading…</p>';
  let d; try { [d] = await Promise.all([api('service', 'customer_summary', undefined, '&customer_id=' + (+id)), sdkBoot().catch(() => null)]); }
  catch (e) { if (box.isConnected) box.innerHTML = '<p class="mut">The service records could not be loaded.</p>'; return; }
  if (!box.isConnected || PFT !== 'service') return;
  const w = !!d.can_write, s = d.summary, reload = () => { if (box.isConnected && PFT === 'service') sdkProfileTab(box, c, id); };
  const sec = (k, title, n, btn) => `<section class="sdk-pfs" id="sdkpf-${k}"><div class="sv-ch"><h3>${esc(title)}</h3>${n ? `<span class="sv-n">${n}</span>` : ''}${btn || ''}</div><div data-sdkpf="${k}"></div></section>`;
  const nb = (key, label, icon = 'plus') => `<button type="button" class="btn sm sec" data-sdkpn="${key}"><i class="i i-${icon}"></i> ${esc(label)}</button>`;
  const tiles = SDKX.summaryTiles(s, d.today).filter(([k]) => modOn('svc_' + k)).map(([k, l, v, sub, tone]) => `<button type="button" class="card sdk-stat${tone ? ' sdk-st-' + tone : ''}" data-sdkpgo="${k === 'warranty' ? 'claims' : k === 'gen' ? 'gen' : k}"><small>${esc(l)}</small><b>${esc(v)}</b>${sub ? `<small>${esc(sub)}</small>` : ''}</button>`).join('');
  box.innerHTML = `<div class="sdk-pf">
    <div class="bar sdk-pfh"><span class="mut">Service desk — complaints, visits, AMC, warranty claims${d.fin ? ', bills' : ''} and meter readings for ${esc(d.customer.name)}</span><span class="sp"></span>
     ${w ? `<button type="button" class="btn sm" data-sdkpn="ticket"><i class="i i-plus"></i> New ticket</button>` : ''}<a class="btn sm sec" href="#/service"><i class="i i-tool"></i> Service desk</a></div>
    <div class="sdk-stats">${tiles}</div>
    ${sec('tickets', 'Tickets', d.tickets.length, w ? nb('ticket', 'New ticket') : '')}
    ${sec('jobs', 'Visits and jobs', d.jobs.length)}
    ${sec('amc', 'AMC contracts', d.contracts.length, w ? nb('amc', 'New contract') : '')}
    ${sec('claims', 'Warranty claims', d.claims.length, w ? nb('claim', 'Raise claim', 'shield') : '')}
    ${d.fin && d.bills ? sec('bills', 'Bills', d.bills.length, d.bill_write ? nb('bill', 'New bill', 'receipt') : '') : ''}
    ${sec('gen', 'Generation readings', d.readings.length, (w ? nb('reading', 'Add reading', 'sun') : '') + (d.readings.length ? ' <button type="button" class="btn sm sec" data-sdkpn="genh">History</button>' : ''))}</div>`;
  ['amc', 'claims', 'bills', 'gen'].forEach(k => { const el = $('#sdkpf-' + k, box); if (el && !modOn('svc_' + k)) el.hidden = true; }); /* Settings › Modules */
  const host = k => $(`[data-sdkpf="${k}"]`, box);
  const dt = v => v ? esc(dshort(String(v).slice(0, 10))) : '<span class="mut">—</span>';
  /* tickets: active first (server order) */
  const TK = [['Ticket', t => `<b>${esc(t.no)}</b><br><span class="sdk-ttl">${esc(t.title || t.category || '')}</span>`],
    ['Priority', t => sdkPill(t.priority, SDK_PR)], ['Status', t => sdkPill(t.status, SDK_ST)],
    ['Technician', t => t.assigned_name ? esc(t.assigned_name) : '<span class="mut">Not given</span>'],
    ['Due by', t => t.due_by && !['Resolved', 'Closed', 'Cancelled'].includes(t.status) ? `<span class="${t.overdue ? 'over' : ''}">${esc(sdkWhen(t.due_by))}</span>` : '<span class="mut">—</span>'],
    ['Logged', t => esc(sdkUtc(t.created))]];
  sdkLazyTable(host('tickets'), TK, d.tickets, t => `<tr class="row${t.overdue ? ' sdk-od' : ''}" data-id="${+t.id}">${sdkCells(TK, t)}</tr>`, w ? 'No tickets yet. Press New ticket to log a complaint.' : 'No tickets yet.');
  const JB = [['Visit', j => `<b>${esc(j.type || 'Visit')}</b><br><small class="mut">${esc(j.ticket_no || '')}</small>`], ['Date', j => dt(j.date)], ['Status', j => sdkPill(j.status, SDK_JST)],
    ['Technician', j => esc(j.assigned_name || j.technician || '') || '<span class="mut">Nobody yet</span>'],
    ['Report', j => j.report_file ? `<a href="api.php?m=files&a=get&id=${+j.report_file}" target="_blank" rel="noopener"><i class="i i-file"></i> ${esc(j.report_no || 'Report')}</a>` : j.report_no ? esc(j.report_no) : '<span class="mut">—</span>'],
    ['Rating', j => j.rating ? sdkStars(j.rating) : '<span class="mut">—</span>']];
  sdkLazyTable(host('jobs'), JB, d.jobs, j => `<tr class="row" data-t="${+j.ticket_id}" data-id="${+j.id}">${sdkCells(JB, j)}</tr>`, 'No visits yet. A visit is planned on a ticket (Add visit).');
  const AM = [['Plan', a => `<b>${esc(a.plan_name || 'AMC')}</b>${a.project_title ? `<br><small class="mut">${esc(a.project_title)}</small>` : ''}`], ['Period', a => `${dt(a.start)} – ${a.end ? dt(a.end) : 'open'}`],
    ['Status', a => sdkPill(a.status, SDK_AMC_ST)], ['Next visit', a => a.open_date ? pill('Planned ' + dshort(a.open_date), SVC.dueTone(a.open_date, d.today)) : a.next_visit ? pill(dshort(a.next_visit), SVC.dueTone(a.next_visit, d.today)) : '<span class="mut">—</span>'],
    ...(d.fin ? [['Bill', a => a.bill_no ? `${esc(a.bill_no)} ${sdkPill(a.bill_status, SDK_BILL_ST)}` : '<span class="mut">Not billed</span>']] : [])];
  sdkLazyTable(host('amc'), AM, d.contracts, a => `<tr class="row" data-id="${+a.id}">${sdkCells(AM, a)}</tr>`, 'No AMC contract.');
  const CL = [['Claim', x => `<b>${esc(x.no)}</b><br><small class="mut">${esc([x.item, x.make, x.model].filter(Boolean).join(' · '))}</small>`], ['Serial', x => `${esc(x.serial || '—')}${x.new_serial ? `<br><small class="mut">New ${esc(x.new_serial)}</small>` : ''}`],
    ['Fault', x => esc(x.fault || '')], ['Status', x => sdkPill(x.status, SDK_CLM_ST)], ['Raised', x => esc(sdkUtc(x.created))]];
  sdkLazyTable(host('claims'), CL, d.claims, x => `<tr class="row" data-id="${+x.id}">${sdkCells(CL, x)}</tr>`, 'No warranty claims.');
  if (d.fin && d.bills) { const BL = [['Bill', b => `<b>${esc(b.no)}</b><br><small class="mut">${esc(SDK_KIND[b.kind] || b.kind)}</small>`], ['Date', b => dt(b.date)], ['Total', b => esc(inr(b.total)), 'right'], ['Balance', b => b.balance ? `<b class="over">${esc(inr(b.balance))}</b>` : '<span class="mut">—</span>', 'right'], ['Status', b => sdkPill(b.status, SDK_BILL_ST)]];
    sdkLazyTable(host('bills'), BL, d.bills, b => `<tr class="row" data-id="${+b.id}">${sdkCells(BL, b)}</tr>`, 'No service bills.'); }
  const g = s.gen || {}, RD = [['Date', r => dt(r.date)], ['Meter (kWh)', r => esc(sdkNum(r.kwh)), 'right'], ['From', r => esc(r.source === 'Job' ? 'Visit' : r.source || '')]];
  sdkLazyTable(host('gen'), RD, d.readings, r => `<tr class="row" data-id="${+r.id}">${sdkCells(RD, r)}</tr>`, 'No meter readings yet.');
  if (d.readings.length) host('gen').insertAdjacentHTML('beforeend', `<p class="mut u-fs13">${g.avg === null || g.avg === undefined ? 'Two readings on different days give the average.' : `Average ${esc(sdkNum(g.avg))} units/day since the reading before · expected about ${esc(sdkNum(g.expected))} for ${esc(sdkNum(g.kwp))} kWp.`}${g.low ? ' <b class="over">Low generation.</b>' : ''}</p>`);
  /* clicks */
  box.onclick = e => {
    const go = e.target.closest('[data-sdkpgo]'); if (go) { const t = $('#sdkpf-' + go.dataset.sdkpgo, box); if (t) t.scrollIntoView({ behavior: 'smooth', block: 'start' }); return; }
    const n = e.target.closest('[data-sdkpn]'); if (n) { const k = n.dataset.sdkpn, pj = (c.projects || [])[0];
      if (k === 'ticket') return sdkNewTicket({ customer_id: id, project_id: pj ? pj.id : 0 });
      if (k === 'amc') return sdkAmcModal(null, reload, { customer_id: id });
      if (k === 'claim') return sdkClaimNew({ customer_id: id }, reload);
      if (k === 'bill') return sdkBillModal({ customer_id: id }, reload);
      if (k === 'reading') return sdkGenAdd({ customer_id: id }, reload);
      if (k === 'genh') return sdkGenHistory(id, reload);
      return; }
    const tr = e.target.closest('tr.row[data-id]'); if (!tr || e.target.closest('a,button')) return;
    const k = tr.closest('[data-sdkpf]').dataset.sdkpf, rid = +tr.dataset.id;
    if (k === 'tickets') location.hash = '#/service/' + rid;
    else if (k === 'jobs') location.hash = sdkJobHref(+tr.dataset.t, rid);
    else if (k === 'amc') sdkAmcView(rid, reload);
    else if (k === 'claims') sdkClaimView(rid, reload);
    else if (k === 'bills') sdkBillView(rid, reload);
    else if (k === 'gen') sdkGenHistory(id, reload);
  };
}
