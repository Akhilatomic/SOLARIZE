// Service desk — warranty claims, spares, generation and feedback: the Warranty claims tab (list, New claim with the plant serial picker,
// claim view with the status stepper, log and the Fitted dialog that swaps the serial in the plant), the Spares tab (stock, low pill,
// In / Adjust, history, New / edit spare), the Generation tab (latest reading per plant, average units/day, low flag, Add reading,
// history, Raise ticket), the Feedback tab (average stars, ratings list, low ones marked) and the Warranty claims part of a ticket page.
// api/service_more.php; pure rules in SVC (app55.js: claimMoves, claimPrev, claimIsBack, claimStep, spareLow, lowGen, feedbackStats).
const SDK_CLM_ST = { Raised: 'b', 'Sent to maker': 'p', Approved: 'c', Rejected: 'r', 'Replacement received': 'y', Fitted: 'g', Closed: '' };
const SDK_CLM_PATH = ['Raised', 'Sent to maker', 'Approved', 'Replacement received', 'Fitted', 'Closed'];
const sdkNum = n => n === null || n === undefined || n === '' ? '—' : String(+(+n).toFixed(3));
const sdkStars = (n, cls = '') => `<span class="sdk-rstars ${cls}" role="img" aria-label="${n ? esc(String(n)) + ' of 5 stars' : 'Not rated'}">${[1, 2, 3, 4, 5].map(i => `<span class="${i <= Math.round(+n || 0) ? 'on' : ''}">${SDK_STAR}</span>`).join('')}</span>`;
SDK_LOGI.claim = 'shield';
/* a table in a card with lazy rows; rowHtml(r) → '<tr …>'. This one replaces app59.js's sdkLazyTable(host, cols, rows, empty) (same name,
   loaded later), so a call without rowHtml (the Bills & payments tab) gets the plain clickable row it expects. */
function sdkLazyTable(host, cols, rows, rowHtml, empty) {
  if (typeof rowHtml !== 'function') { empty = rowHtml; rowHtml = r => `<tr class="row" data-id="${+r.id}">${sdkCells(cols, r)}</tr>`; }
  const n0 = Math.min(rows.length, LAZY_FIRST);
  host.innerHTML = `<div class="card tw"><table class="sdk-tbl"><thead><tr>${cols.map(c => `<th${c[2] ? ` class="${c[2]}"` : ''}>${c[0]}</th>`).join('')}</tr></thead><tbody>${rows.slice(0, n0).map(rowHtml).join('') || `<tr><td colspan="${cols.length}" class="mut">${esc(empty)}</td></tr>`}</tbody></table></div>`;
  const tb = $('table', host); let n = n0;
  lazyMore(tb, step => { const next = rows.slice(n, n + step); tb.tBodies[0].insertAdjacentHTML('beforeend', next.map(rowHtml).join('')); n += next.length; return n < rows.length; }, n < rows.length);
}
const sdkCells = (cols, r) => cols.map(c => `<td${c[2] ? ` class="${c[2]}"` : ''}>${c[1](r)}</td>`).join('');

// ======================= Warranty claims =======================
const SDK_CF = { status: 'open', item: '', q: '' };
const SDK_CLM_COLS = [
  ['Claim', r => `<b>${esc(r.no)}</b><br><small class="mut">${esc([r.item, r.make, r.model].filter(Boolean).join(' · '))}</small>`],
  ['Customer', r => `${esc(r.customer_name || '—')}<br><small class="mut">${esc([r.phone, r.district].filter(Boolean).join(' · '))}</small>`],
  ['Serial', r => `${r.serial ? esc(r.serial) : '<span class="mut">—</span>'}${r.serial_unknown ? '<br>' + pill('Not in plant', 'y') : ''}${r.new_serial ? `<br><small class="mut">New: ${esc(r.new_serial)}</small>` : ''}`],
  ['Fault', r => `<span class="sdk-clip">${esc(r.fault || '')}</span>`],
  ['Status', r => sdkPill(r.status, SDK_CLM_ST), 'sdk-c-st'],
  ['Ticket', r => r.ticket_id ? `<a href="#/service/${+r.ticket_id}">${esc(r.ticket_no || 'Ticket')}</a>` : '<span class="mut">—</span>'],
  ['Updated', r => esc(dshort(dt(r.updated)))]];
sdkTab('claims', {
  label: 'Warranty claims', order: 40,
  render: async (box, ctx) => {
    const w = !!ctx.boot.can_write;
    box.innerHTML = `<div class="sdk-filters"><input type="search" id="sdkcq" placeholder="Search claim no., serial, customer, make, maker ref…" value="${esc(SDK_CF.q)}" aria-label="Search claims">
      <select id="sdkcs" aria-label="Status">${sdkOpt([['open', 'Open (not closed)'], ['', 'All claims'], ...SVC.CLAIM_STATUSES.map(s => [s, s])], SDK_CF.status)}</select>
      <select id="sdkci" aria-label="Item">${sdkOpt([['', 'Any item'], ...SVC.CLAIM_ITEMS.map(s => [s, s])], SDK_CF.item)}</select><span class="sp"></span>
      ${w ? '<button type="button" class="btn sm" id="sdkcnew"><i class="i i-plus"></i> New claim</button>' : ''}</div><div id="sdkct"><p class="mut">Loading…</p></div>`;
    const load = async () => {
      const qs = '&' + new URLSearchParams(Object.entries({ status: SDK_CF.status, item: SDK_CF.item, q: SDK_CF.q.trim() }).filter(([, v]) => v !== '')).toString();
      let d; try { d = await api('service', 'claim_list', undefined, qs); } catch (e) { return; }
      if (ctx.stale() || !document.body.contains(box)) return;
      ctx.count(`${d.total} claim${d.total === 1 ? '' : 's'} shown · ${d.counts.open || 0} open`);
      sdkLazyTable($('#sdkct', box), SDK_CLM_COLS, d.rows, r => `<tr class="row" data-id="${+r.id}">${sdkCells(SDK_CLM_COLS, r)}</tr>`,
        SDK_CF.status === 'open' && !SDK_CF.q && !SDK_CF.item ? 'No open warranty claims. Press New claim when a panel, inverter or meter goes back to its maker.' : 'No claims match.');
    };
    box.addEventListener('click', e => { const tr = e.target.closest('tr.row[data-id]'); if (tr && !e.target.closest('a,button,select,input')) sdkClaimView(+tr.dataset.id, load); });
    $('#sdkcq', box).oninput = debounce(e => { SDK_CF.q = e.target.value; load(); }, 300);
    $('#sdkcs', box).onchange = e => { SDK_CF.status = e.target.value; load(); };
    $('#sdkci', box).onchange = e => { SDK_CF.item = e.target.value; load(); };
    if ($('#sdkcnew', box)) $('#sdkcnew', box).onclick = () => sdkClaimNew({}, load);
    await load();
  },
});

/* New claim (c = null) or edit one. pre = { customer_id, ticket_id } when raised from a ticket. */
async function sdkClaimNew(pre = {}, done, c = null) {
  const m = modal(`<div class="lvm">
   <div class="lvh"><span class="lvi"><i class="i i-shield"></i></span><div><h2>${c ? 'Edit ' + esc(c.no) : 'New warranty claim'}</h2><small>${c ? esc(c.customer_name || '') : 'A part going back to its maker'}</small></div><button class="lvx" data-x type="button" title="Close"><i class="i i-x"></i></button></div>
   <div class="lvb">
    ${c ? '' : '<div><label>Customer <em>*</em></label><div id="sdwcu"></div></div>'}
    <div id="sdwrest" ${c ? '' : 'hidden'}>
     <div class="two"><div><label>Item <em>*</em></label><select id="sdwit" ${c && ['Fitted', 'Closed'].includes(c.status) ? 'disabled' : ''}>${sdkOpt(SVC.CLAIM_ITEMS.map(s => [s, s]), c ? c.item : 'Panel')}</select></div>
      <div><label>Ticket <span class="mut u-fw400">· optional</span></label><select id="sdwtk"></select></div></div>
     <div><label>Serial number</label><div class="sdk-serp"><select id="sdwsp" aria-label="Pick a serial from the plant"></select><input id="sdwsn" maxlength="80" placeholder="Serial number" autocomplete="off" value="${esc(c ? c.serial : '')}" ${c && ['Fitted', 'Closed'].includes(c.status) ? 'disabled' : ''}></div><small class="mut" id="sdwsh"></small></div>
     <div class="two"><div><label>Make</label><input id="sdwmk" maxlength="80" value="${esc(c ? c.make : '')}"></div><div><label>Model</label><input id="sdwmd" maxlength="80" value="${esc(c ? c.model : '')}"></div></div>
     <div><label>Fault <em>*</em></label><textarea id="sdwft" rows="2" ${SPELL} placeholder="e.g. Hot spot and crack on cell row 3; inverter shows error 31">${esc(c ? c.fault : '')}</textarea></div>
     <div class="two"><div><label>Maker’s reference <span class="mut u-fw400">· RMA / complaint no.</span></label><input id="sdwmr" maxlength="80" value="${esc(c ? c.maker_ref : '')}"></div>
      <div><label>Note <span class="mut u-fw400">· optional</span></label><input id="sdwno" maxlength="1000" ${SPELL} value="${esc(c ? c.note : '')}"></div></div>
    </div>
   </div>
   <div class="lvf"><span class="sp"></span><button class="btn sec" data-x2 type="button">Cancel</button><button class="btn" id="sdwsv" type="button">${c ? 'Save' : 'Raise claim'}</button></div></div>`);
  m.classList.add('lvmod');
  $('[data-x]', m).onclick = $('[data-x2]', m).onclick = () => m.remove();
  let cust = c ? { id: c.customer_id } : null, ps = null;
  const fill = () => { /* the serial picker for the chosen item */
    const it = $('#sdwit', m).value, cur = $('#sdwsn', m).value.trim();
    const list = !ps ? [] : it === 'Panel' ? ps.panels.map((x, i) => [x.serial, `Panel ${i + 1} · ${x.serial}${x.make ? ' · ' + x.make : ''}${x.wattage ? ' ' + x.wattage + ' W' : ''}`, x.make])
      : it === 'Inverter' ? ps.inverters.map((x, i) => [x.serial, `Inverter ${i + 1} · ${x.serial}${x.make ? ' · ' + x.make : ''}${x.capacity ? ' ' + x.capacity + ' kW' : ''}`, x.make])
        : it === 'Meter' ? [[ps.meter_serial, ps.meter2_serial ? 'Meter 1' : 'Meter', ps.meter_make], [ps.meter2_serial, 'Meter 2', ps.meter2_make]].filter(x => x[0]).map(([n, l, mk]) => [n, `${l} · ${n}`, mk]) : [];
    const sp = $('#sdwsp', m); sp.hidden = !list.length;
    sp.innerHTML = sdkOpt([['', list.length ? `Pick from the plant (${list.length})` : ''], ...list.map(x => [x[0], x[1]]), ['__type', 'Type another serial']], list.some(x => x[0] === cur) ? cur : '');
    sp.onchange = () => { const v = sp.value, x = list.find(y => y[0] === v); if (v && v !== '__type') { $('#sdwsn', m).value = v; if (x && x[2] && !$('#sdwmk', m).value.trim()) $('#sdwmk', m).value = x[2]; } else if (v === '__type') { $('#sdwsn', m).value = ''; $('#sdwsn', m).focus(); } hint(); };
    if (!$('#sdwmk', m).value.trim() && ps) $('#sdwmk', m).value = it === 'Panel' ? ps.panel_make : it === 'Inverter' ? ps.inverter_make : it === 'Meter' && !ps.meter2_serial ? ps.meter_make : ''; /* two meters: the make comes with the one picked */
    if (!$('#sdwmd', m).value.trim() && ps) $('#sdwmd', m).value = it === 'Panel' ? ps.panel_model : it === 'Inverter' ? ps.inverter_model : '';
    hint();
  };
  const hint = () => { const it = $('#sdwit', m).value, v = $('#sdwsn', m).value.trim().toLowerCase(), h = $('#sdwsh', m); if (!ps) { h.textContent = ''; return; }
    const known = (it === 'Panel' ? ps.panels : it === 'Inverter' ? ps.inverters : []).some(x => String(x.serial).toLowerCase() === v);
    h.textContent = (it === 'Panel' || it === 'Inverter') && !known ? (v ? 'This serial is not in the customer’s plant list. You can still raise the claim.' : 'No serial: the claim is marked “Not in plant”.') : ''; };
  const loadPlant = async cid => { try { ps = await api('service', 'plant_serials', undefined, '&customer_id=' + (+cid)); } catch (e) { ps = null; return; }
    $('#sdwtk', m).innerHTML = sdkOpt([['', 'No ticket'], ...(ps.tickets || []).map(t => [t.id, `${t.no} · ${t.title}`]), ...(c && c.ticket_id && !(ps.tickets || []).some(t => t.id == c.ticket_id) ? [[c.ticket_id, c.ticket_no || 'Ticket']] : [])], c ? c.ticket_id || '' : pre.ticket_id || '');
    $('#sdwrest', m).hidden = false; fill(); };
  $('#sdwit', m).onchange = () => { if (!c) { $('#sdwmk', m).value = ''; $('#sdwmd', m).value = ''; } fill(); };
  $('#sdwsn', m).oninput = hint;
  if (c) await loadPlant(c.customer_id);
  else await sdkCustField($('#sdwcu', m), { id: pre.customer_id, onPick: x => { cust = x; loadPlant(x.id); }, onClear: () => { cust = null; ps = null; $('#sdwrest', m).hidden = true; } });
  $('#sdwsv', m).onclick = async () => {
    if (!cust) return sayBad('Choose the customer');
    const body = { ticket_id: +$('#sdwtk', m).value || 0, item: $('#sdwit', m).value, serial: $('#sdwsn', m).value.trim(), make: $('#sdwmk', m).value, model: $('#sdwmd', m).value, fault: $('#sdwft', m).value.trim(), maker_ref: $('#sdwmr', m).value, note: $('#sdwno', m).value };
    if (!body.fault) return sayBad('Say what is wrong with it');
    if (c) { body.id = c.id; if (['Fitted', 'Closed'].includes(c.status)) { delete body.item; delete body.serial; } } else body.customer_id = cust.id;
    const btn = $('#sdwsv', m); btn.disabled = true;
    try { const r = await api('service', 'claim_save', body); m.remove(); toast(c ? 'Saved' : `Claim ${r.no} raised${r.serial_unknown ? ' · serial not in the plant list' : ''}`); if (done) done(); if (!c) sdkClaimView(r.id, done); }
    catch (e) { btn.disabled = false; }
  };
}

/* one claim: stepper, details, log, the next steps (Fitted asks for the new serial) */
async function sdkClaimView(id, done) {
  let d; try { d = await api('service', 'claim_get', undefined, '&id=' + (+id)); } catch (e) { return; }
  const c = d.claim, cu = d.customer || {}, kv = (k, v) => v ? `<div><dt>${esc(k)}</dt><dd>${v}</dd></div>` : '';
  const step = SVC.claimStep(c.status), rej = c.status === 'Rejected' || (c.status === 'Closed' && SVC.claimPrev(c.log) === 'Rejected');
  const steps = SDK_CLM_PATH.map((s, i) => { const lbl = i === 2 && rej ? 'Rejected' : s, st = i < step || (c.status === 'Closed' && i === step) ? 'done' : i === step ? 'now' : '';
    return `<li class="${st}${i === 2 && rej ? ' sdk-rej' : ''}"><span>${st === 'done' ? '<i class="i i-check"></i>' : i + 1}</span><small>${esc(lbl)}</small></li>`; }).join('');
  const m = modal(`<div class="lvm">
   <div class="lvh"><span class="lvi"><i class="i i-shield"></i></span><div><h2>${esc(c.no)} · ${esc(c.item)}${c.make ? ' · ' + esc(c.make) : ''}</h2><small>${esc(cu.name || '')}${cu.district ? ' · ' + esc(cu.district) : ''}</small></div><button class="lvx" data-x type="button" title="Close"><i class="i i-x"></i></button></div>
   <div class="lvb">
    <ol class="sdk-step" aria-label="Claim progress">${steps}</ol>
    <div class="sdk-pills">${sdkPill(c.status, SDK_CLM_ST)}${c.serial_unknown ? ' ' + pill('Serial not in plant list', 'y') : ''}${d.in_plant === 1 && ['Fitted', 'Closed'].includes(c.status) && c.new_serial ? ' ' + pill('New serial in plant', 'g') : ''}</div>
    <dl class="sdk-dl">
     ${kv('Serial', c.serial ? esc(c.serial) : '<span class="mut">None given</span>')}${kv('New serial', c.new_serial ? esc(c.new_serial) : '')}
     ${kv('Model', esc(c.model || ''))}${kv('Maker’s reference', esc(c.maker_ref || ''))}
     ${kv('Ticket', d.ticket ? `<a href="#/service/${+d.ticket.id}">${esc(d.ticket.no)}</a> · ${esc(d.ticket.title || '')}` : '')}
     ${kv('Phone', cu.phone ? `<a href="tel:${esc(sdkTel(cu.phone))}">${esc(cu.phone)}</a>` : '')}
     ${kv('Raised', esc(dshort(dt(c.created))))}
    </dl>
    <div class="sdk-det">${esc(c.fault || '')}</div>${c.note ? `<div class="lvd">${esc(c.note)}</div>` : ''}
    <h3 class="sdk-h3">History</h3>
    <ol class="sdk-tl">${c.log.slice().reverse().map(l => `<li><i class="i i-tag"></i><div><span><b>${esc(l.status)}</b>${l.note ? ' · ' + esc(l.note) : ''}</span><small class="mut">${esc(l.user || '')} · ${esc(sdkWhen(l.date))}</small></div></li>`).join('')}</ol>
   </div>
   <div class="lvf">${d.can_manage ? '<button class="ib" data-del type="button" title="Delete claim" aria-label="Delete claim"><i class="i i-trash"></i></button>' : ''}<span class="sp"></span>
    ${d.can_write ? '<button class="btn sec" data-ed type="button"><i class="i i-pencil"></i> Edit</button>' : ''}
    ${d.moves.map(to => `<button class="btn ${SVC.claimIsBack(c.status, to) ? 'sec' : to === 'Rejected' ? 'bad' : ''}" data-cmv="${esc(to)}" type="button">${SVC.claimIsBack(c.status, to) ? 'Back to ' + esc(to) : esc(to)}</button>`).join('')}</div></div>`);
  m.classList.add('lvmod');
  const close = () => m.remove(), again = () => { close(); if (done) done(); sdkClaimView(id, done); };
  $('[data-x]', m).onclick = close;
  $$('a', m).forEach(a => a.addEventListener('click', close));
  if ($('[data-ed]', m)) $('[data-ed]', m).onclick = () => { close(); sdkClaimNew({}, () => { if (done) done(); sdkClaimView(id, done); }, Object.assign({}, c, { customer_name: cu.name, ticket_no: d.ticket && d.ticket.no })); };
  if ($('[data-del]', m)) $('[data-del]', m).onclick = async () => { if (!await ask(`Delete claim ${c.no}?\n\nIt goes to the Recycle bin. The plant serials stay as they are.`)) return;
    try { await api('service', 'claim_delete', { id: c.id }); toast('Deleted · ' + c.no); close(); if (done) done(); } catch (e) { } };
  $$('[data-cmv]', m).forEach(b => b.onclick = async () => {
    const to = b.dataset.cmv, body = { id: c.id, status: to };
    if (to === 'Fitted') { const ns = await askText(`New ${c.item.toLowerCase()} fitted — its serial number?\n\n${c.serial ? `It replaces ${c.serial} in the customer’s plant list.` : 'The old serial was not given, so the plant list is not changed.'}`); if (ns === null) return; if (!ns.trim()) return sayBad('Type the new serial number'); body.new_serial = ns.trim(); }
    else if (SVC.claimIsBack(c.status, to)) { if (!await ask(`Move ${c.no} back to ${to}?${c.status === 'Fitted' && c.new_serial ? `\n\nThe plant list gets the old serial ${c.serial} back in place of ${c.new_serial}.` : ''}`)) return; }
    else if (to === 'Sent to maker' && !c.maker_ref) { const r = await askText('Sent to the maker — their reference (RMA / complaint no.)? Optional'); if (r === null) return; body.maker_ref = r; }
    else { const n = await askText(`${to} — a note? (optional)`); if (n === null) return; body.note = n; }
    b.disabled = true; try { await api('service', 'claim_status', body); toast(`${c.no} · ${to}`); again(); } catch (e) { b.disabled = false; } });
}

/* the Warranty claims part of a ticket page */
sdkTicketPart('claims', {
  order: 40,
  html: d => `<div class="card"><div class="bar sdk-ph"><h3>Warranty claims</h3><span class="sp"></span>${d.can_write ? '<button type="button" class="btn sec sm" data-wnew><i class="i i-shield"></i> Raise warranty claim</button>' : ''}</div><div data-wl><p class="mut">Loading…</p></div></div>`,
  bind: async (root, d, reload) => {
    const t = d.ticket, box = $('[data-wl]', root);
    if ($('[data-wnew]', root)) $('[data-wnew]', root).onclick = () => sdkClaimNew({ customer_id: t.customer_id, ticket_id: t.id }, reload);
    let r; try { r = await api('service', 'claim_list', undefined, '&ticket_id=' + (+t.id)); } catch (e) { box.innerHTML = ''; return; }
    if (!document.body.contains(box)) return;
    box.innerHTML = r.rows.length ? `<ul class="sdk-bl">${r.rows.map(c => `<li><button type="button" class="sdk-blr" data-wv="${+c.id}"><b>${esc(c.no)}</b><span class="mut">${esc([c.item, c.make, c.serial].filter(Boolean).join(' · '))}</span>${sdkPill(c.status, SDK_CLM_ST)}</button></li>`).join('')}</ul>`
      : '<p class="mut">No warranty claims on this ticket.</p>';
    $$('[data-wv]', box).forEach(b => b.onclick = () => sdkClaimView(+b.dataset.wv, reload));
  },
});

// ======================= Spares =======================
const SDK_SF = { q: '', all: 0, low: 0 };
function sdkSpareCols(fin) {
  return [
    ['Part', r => `<b>${esc(r.name)}</b>${r.hidden ? ' ' + pill('Hidden') : ''}`],
    ['Stock', r => `<b class="${r.low ? 'over' : ''}">${esc(sdkNum(r.stock))}</b> <small class="mut">${esc(r.unit || '')}</small>${r.low ? ' ' + pill('Low', 'r') : ''}`, 'num'],
    ['Minimum', r => r.min_qty ? esc(sdkNum(r.min_qty)) : '<span class="mut">—</span>', 'num'],
    ['Used, 90 days', r => r.used_90 ? esc(sdkNum(r.used_90)) : '<span class="mut">0</span>', 'num'],
    ...(fin ? [['Rate', r => r.rate ? esc(inr2(r.rate)) : '<span class="mut">—</span>', 'num']] : []),
    ['', r => `<span class="sdk-ra">${ctxW() ? `<button type="button" class="btn sec sm" data-sin="${+r.id}">In</button><button type="button" class="btn sec sm" data-sadj="${+r.id}">Adjust</button>` : ''}<button type="button" class="btn sec sm" data-shis="${+r.id}">History</button></span>`, 'sdk-c-ra']];
}
sdkTab('spares', {
  label: 'Spares', order: 60,
  render: async (box, ctx) => {
    const w = !!ctx.boot.can_write;
    box.innerHTML = `<div class="sdk-filters"><input type="search" id="sdksq" placeholder="Search spare parts…" value="${esc(SDK_SF.q)}" aria-label="Search spare parts">
      <button type="button" class="btn sec sm sdk-chip${SDK_SF.low ? ' on' : ''}" id="sdksl" aria-pressed="${!!SDK_SF.low}"><i class="i i-alert"></i> Low only</button>
      <label class="sdk-tick"><input type="checkbox" id="sdksa" ${SDK_SF.all ? 'checked' : ''}> Show hidden</label><span class="sp"></span>
      ${w ? '<button type="button" class="btn sm" id="sdksnew"><i class="i i-plus"></i> New spare</button>' : ''}</div><div id="sdkst"><p class="mut">Loading…</p></div>`;
    let rows = [];
    const load = async () => {
      const qs = '&' + new URLSearchParams(Object.entries({ q: SDK_SF.q.trim(), all: SDK_SF.all ? 1 : '', low: SDK_SF.low ? 1 : '' }).filter(([, v]) => v !== '')).toString();
      let d; try { d = await api('service', 'spare_list', undefined, qs); } catch (e) { return; }
      if (ctx.stale() || !document.body.contains(box)) return;
      rows = d.rows; ctx.count(`${rows.length} spare part${rows.length === 1 ? '' : 's'}${d.low ? ` · ${d.low} low` : ''}`);
      const cols = sdkSpareCols(!!d.fin);
      sdkLazyTable($('#sdkst', box), cols, rows, r => `<tr class="row${r.low ? ' sdk-od' : ''}" data-id="${+r.id}">${sdkCells(cols, r)}</tr>`, SDK_SF.low ? 'No spare parts are low.' : 'No spare parts yet. Press New spare to add fuses, MC4 connectors, SPDs…');
    };
    const byId = id => rows.find(r => r.id === id);
    box.addEventListener('click', e => {
      const b = e.target.closest('[data-sin],[data-sadj],[data-shis]');
      if (b) { const s = byId(+(b.dataset.sin || b.dataset.sadj || b.dataset.shis)); if (!s) return; if (b.dataset.shis) sdkSpareHistory(s); else sdkSpareMove(s, b.dataset.sin ? 'In' : 'Adjust', load); return; }
      const tr = e.target.closest('tr.row[data-id]'); if (tr && w && !e.target.closest('a,button,select,input')) sdkSpareModal(byId(+tr.dataset.id), load);
    });
    $('#sdksq', box).oninput = debounce(e => { SDK_SF.q = e.target.value; load(); }, 300);
    $('#sdksl', box).onclick = e => { SDK_SF.low = SDK_SF.low ? 0 : 1; e.currentTarget.classList.toggle('on', !!SDK_SF.low); e.currentTarget.setAttribute('aria-pressed', !!SDK_SF.low); load(); };
    $('#sdksa', box).onchange = e => { SDK_SF.all = e.target.checked ? 1 : 0; load(); };
    if ($('#sdksnew', box)) $('#sdksnew', box).onclick = () => sdkSpareModal(null, load);
    await load();
  },
});
async function sdkSpareModal(s, done) {
  const finW = canW('finance');
  const m = modal(`<div class="lvm">
   <div class="lvh"><span class="lvi"><i class="i i-tool"></i></span><div><h2>${s ? 'Edit spare part' : 'New spare part'}</h2><small>${s ? esc(s.name) : 'Stock is counted from the moves: In, Adjust and Used on jobs'}</small></div><button class="lvx" data-x type="button" title="Close"><i class="i i-x"></i></button></div>
   <div class="lvb">
    <div><label>Name <em>*</em></label><input id="sdpnm" maxlength="80" value="${esc(s ? s.name : '')}" placeholder="e.g. DC fuse 15 A"></div>
    <div class="two"><div><label>Unit</label><input id="sdpun" maxlength="20" value="${esc(s ? s.unit : 'Nos')}" list="sdpunl"><datalist id="sdpunl">${['Nos', 'Pair', 'Metre', 'Set', 'Box', 'Kg'].map(u => `<option value="${u}">`).join('')}</datalist></div>
     <div><label>Minimum stock <span class="mut u-fw400">· alert at or below</span></label><input type="number" min="0" step="any" id="sdpmn" value="${s ? +s.min_qty || '' : ''}"></div>
     ${finW ? `<div><label>Rate (₹, before GST)</label><input type="number" min="0" step="0.01" id="sdprt" value="${s && s.rate ? +s.rate : ''}"></div>` : ''}
     ${s ? '' : '<div><label>Opening stock</label><input type="number" min="0" step="any" id="sdpop" placeholder="0"></div>'}</div>
    ${s ? `<label class="sdk-tick"><input type="checkbox" id="sdphd" ${s.hidden ? 'checked' : ''}> Hidden (no longer used: left out of job cards and the list)</label>` : ''}
   </div>
   <div class="lvf"><span class="sp"></span><button class="btn sec" data-x2 type="button">Cancel</button><button class="btn" id="sdpsv" type="button">${s ? 'Save' : 'Add spare'}</button></div></div>`);
  m.classList.add('lvmod');
  $('[data-x]', m).onclick = $('[data-x2]', m).onclick = () => m.remove();
  $('#sdpsv', m).onclick = async () => {
    const body = { name: $('#sdpnm', m).value.trim(), unit: $('#sdpun', m).value.trim() || 'Nos', min_qty: +$('#sdpmn', m).value || 0 };
    if (!body.name) return sayBad('Give the spare part a name');
    if (finW && $('#sdprt', m).value !== '') body.rate = +$('#sdprt', m).value;
    if (s) { body.id = s.id; body.hidden = $('#sdphd', m).checked ? 1 : 0; } else body.opening = +$('#sdpop', m).value || 0;
    const btn = $('#sdpsv', m); btn.disabled = true;
    try { await api('service', 'spare_save', body); m.remove(); toast(s ? 'Saved' : 'Spare part added'); if (done) done(); } catch (e) { btn.disabled = false; }
  };
}
/* In (stock came in) or Adjust (a count: + or −, with the reason) */
function sdkSpareMove(s, kind, done) {
  const m = modal(`<div class="lvm">
   <div class="lvh"><span class="lvi"><i class="i i-${kind === 'In' ? 'plus' : 'pencil'}"></i></span><div><h2>${kind === 'In' ? 'Stock in' : 'Adjust stock'} · ${esc(s.name)}</h2><small>Now ${esc(sdkNum(s.stock))} ${esc(s.unit || '')}</small></div><button class="lvx" data-x type="button" title="Close"><i class="i i-x"></i></button></div>
   <div class="lvb">
    <div><label>${kind === 'In' ? 'Quantity received' : 'Add (+) or take off (−)'} <em>*</em></label><input type="number" step="any" id="sdmq" ${kind === 'In' ? 'min="0"' : ''} placeholder="${kind === 'In' ? 'e.g. 20' : 'e.g. -2'}"></div>
    <div><label>${kind === 'In' ? 'Note <span class="mut u-fw400">· supplier, bill no.</span>' : 'Why <em>*</em>'}</label><input id="sdmn" maxlength="200" ${SPELL} placeholder="${kind === 'In' ? 'e.g. Bill 1234 from the supplier' : 'e.g. Counted in the store; 2 damaged'}"></div>
    <div class="lvd" id="sdmr"></div>
   </div>
   <div class="lvf"><span class="sp"></span><button class="btn sec" data-x2 type="button">Cancel</button><button class="btn" id="sdmsv" type="button">Save</button></div></div>`);
  m.classList.add('lvmod');
  $('[data-x]', m).onclick = $('[data-x2]', m).onclick = () => m.remove();
  const show = () => { const q = +$('#sdmq', m).value || 0, after = Math.round(((+s.stock || 0) + q) * 1000) / 1000;
    $('#sdmr', m).innerHTML = q ? `After this: <b>${esc(sdkNum(after))}</b> ${esc(s.unit || '')}${SVC.spareLow(after, s.min_qty) ? ' ' + pill('Low', 'r') : ''}` : ''; };
  $('#sdmq', m).oninput = show;
  setTimeout(() => $('#sdmq', m).focus());
  $('#sdmsv', m).onclick = async () => {
    const qty = +$('#sdmq', m).value, note = $('#sdmn', m).value.trim();
    if (kind === 'In' && !(qty > 0)) return sayBad('Say how many came in');
    if (kind === 'Adjust' && !qty) return sayBad('Say how much to add (+) or take off (−)');
    if (kind === 'Adjust' && !note) return sayBad('Say why the stock is adjusted');
    const btn = $('#sdmsv', m); btn.disabled = true;
    try { const r = await api('service', 'spare_move', { spare_id: s.id, kind, qty, note }); m.remove(); toast(`${s.name}: ${sdkNum(r.stock)} ${s.unit || ''}${r.low ? ' · low' : ''}`); if (done) done(); } catch (e) { btn.disabled = false; }
  };
}
async function sdkSpareHistory(s) {
  let d; try { d = await api('service', 'spare_moves', undefined, '&spare_id=' + (+s.id)); } catch (e) { return; }
  const kc = { In: 'g', Used: 'b', Adjust: 'y' };
  const m = modal(`<div class="lvm">
   <div class="lvh"><span class="lvi"><i class="i i-clock"></i></span><div><h2>${esc(s.name)}</h2><small>Stock ${esc(sdkNum(d.spare.stock))} ${esc(s.unit || '')}${d.spare.min_qty ? ' · minimum ' + esc(sdkNum(d.spare.min_qty)) : ''}</small></div><button class="lvx" data-x type="button" title="Close"><i class="i i-x"></i></button></div>
   <div class="lvb">${d.rows.length ? `<div class="sdk-lnw"><table class="sdk-ln sdk-hist"><thead><tr><th>Date</th><th>Move</th><th class="num">Qty</th><th class="num">Balance</th><th>For</th></tr></thead><tbody>
    ${d.rows.map(r => `<tr><td>${esc(dshort(dt(r.created)))}<br><small class="mut">${esc(r.user || '')}</small></td><td>${pill(r.kind, kc[r.kind] || '')}</td><td class="num">${r.qty > 0 ? '+' : ''}${esc(sdkNum(r.qty))}</td><td class="num">${esc(sdkNum(r.balance))}</td>
      <td>${r.ticket_id ? `<a href="${sdkJobHref(r.ticket_id, r.job_id)}">${esc(r.ticket_no || 'Job')}</a>${r.customer_name ? ' · ' + esc(r.customer_name) : ''}${r.report_no ? `<br><small class="mut">${esc(r.report_no)}</small>` : ''}` : ''}${r.note ? `<br><small class="mut">${esc(r.note)}</small>` : ''}</td></tr>`).join('')}</tbody></table></div>` : '<p class="mut">No moves yet.</p>'}</div></div>`);
  m.classList.add('lvmod');
  $('[data-x]', m).onclick = () => m.remove(); $$('a', m).forEach(a => a.addEventListener('click', () => m.remove()));
}

// ======================= Generation =======================
const SDK_GF = { q: '', low: 0 };
const sdkGenState = r => r.avg === null ? (r.readings ? pill('Need 2 readings') : pill('No readings')) : r.low ? pill('Low', 'r') : pill('OK', 'g');
const SDK_GEN_COLS = [
  ['Customer', r => `<b>${esc(r.name)}</b><br><small class="mut">${esc([r.phone, r.district].filter(Boolean).join(' · '))}</small>`],
  ['Plant', r => r.kwp ? esc(sdkNum(r.kwp)) + ' kWp' : '<span class="mut">—</span>', 'num'],
  ['Last reading', r => r.last_date ? `${esc(sdkNum(r.last_kwh))} kWh<br><small class="mut">${esc(dshort(r.last_date))}${r.last_source === 'Job' ? ' · visit' : ''}</small>` : '<span class="mut">None</span>', 'num'],
  ['Units / day', r => r.avg === null ? '<span class="mut">—</span>' : `<b class="${r.low ? 'over' : ''}">${esc(sdkNum(r.avg))}</b>`, 'num'],
  ['Expected / day', r => r.expected ? esc(sdkNum(r.expected)) : '<span class="mut">—</span>', 'num'],
  ['', r => sdkGenState(r)],
  ['', r => `<span class="sdk-ra">${r.low && r.low_ticket ? `<a class="btn sec sm" href="#/service/${+r.low_ticket}">Ticket</a>` : r.low && ctxW() ? `<button type="button" class="btn sm" data-graise="${+r.customer_id}">Raise ticket</button>` : ''}${ctxW() ? `<button type="button" class="btn sec sm" data-gadd="${+r.customer_id}">Add reading</button>` : ''}<button type="button" class="btn sec sm" data-ghis="${+r.customer_id}">History</button></span>`, 'sdk-c-ra']];
/* the one-click Low generation ticket, prefilled */
const sdkGenTicket = r => sdkNewTicket({ customer_id: r.customer_id, category: 'Low generation', source: 'Visit', title: `Low generation — avg ${sdkNum(r.avg)} units/day vs ${sdkNum(r.expected)} expected` });
sdkTab('gen', {
  label: 'Generation', order: 70,
  render: async (box, ctx) => {
    const w = !!ctx.boot.can_write;
    box.innerHTML = `<div class="sdk-filters"><input type="search" id="sdkgq" placeholder="Search customer, phone, place…" value="${esc(SDK_GF.q)}" aria-label="Search plants">
      <button type="button" class="btn sec sm sdk-chip${SDK_GF.low ? ' on' : ''}" id="sdkgl" aria-pressed="${!!SDK_GF.low}"><i class="i i-alert"></i> Low only</button><span class="sp"></span>
      ${w ? '<button type="button" class="btn sm" id="sdkgnew"><i class="i i-plus"></i> Add reading</button>' : ''}</div>
     <p class="mut u-fs13" id="sdkgr"></p><div id="sdkgt"><p class="mut">Loading…</p></div>`;
    let rows = [];
    const load = async () => {
      const qs = '&' + new URLSearchParams(Object.entries({ q: SDK_GF.q.trim(), low: SDK_GF.low ? 1 : '' }).filter(([, v]) => v !== '')).toString();
      let d; try { d = await api('service', 'gen_list', undefined, qs); } catch (e) { return; }
      if (ctx.stale() || !document.body.contains(box)) return;
      rows = d.rows; ctx.count(`${rows.length} plant${rows.length === 1 ? '' : 's'}${d.low ? ` · ${d.low} low` : ''}`);
      $('#sdkgr', box).textContent = `Low = units a day between the last two meter readings below ${d.low_pct}% of kWp × ${d.units_per_kwp_day} units (settings gear).`;
      sdkLazyTable($('#sdkgt', box), SDK_GEN_COLS, rows, r => `<tr class="row${r.low ? ' sdk-od' : ''}" data-id="${+r.customer_id}">${sdkCells(SDK_GEN_COLS, r)}</tr>`,
        SDK_GF.low ? 'No plant shows low generation.' : 'No plants with readings yet. Readings come from finished service visits, or press Add reading.');
    };
    const byId = id => rows.find(r => r.customer_id === id);
    box.addEventListener('click', e => {
      const b = e.target.closest('[data-graise],[data-gadd],[data-ghis]');
      if (b) { const r = byId(+(b.dataset.graise || b.dataset.gadd || b.dataset.ghis)); if (!r) return;
        if (b.dataset.graise) sdkGenTicket(r); else if (b.dataset.gadd) sdkGenAdd({ customer_id: r.customer_id }, load); else sdkGenHistory(r.customer_id, load); return; }
      const tr = e.target.closest('tr.row[data-id]'); if (tr && !e.target.closest('a,button,select,input')) sdkGenHistory(+tr.dataset.id, load);
    });
    $('#sdkgq', box).oninput = debounce(e => { SDK_GF.q = e.target.value; load(); }, 300);
    $('#sdkgl', box).onclick = e => { SDK_GF.low = SDK_GF.low ? 0 : 1; e.currentTarget.classList.toggle('on', !!SDK_GF.low); e.currentTarget.setAttribute('aria-pressed', !!SDK_GF.low); load(); };
    if ($('#sdkgnew', box)) $('#sdkgnew', box).onclick = () => sdkGenAdd({}, load);
    await load();
  },
});
/* a manual meter reading; a meter going backwards asks first (the server says so with need_confirm) */
async function sdkGenAdd(pre = {}, done) {
  const m = modal(`<div class="lvm">
   <div class="lvh"><span class="lvi"><i class="i i-sun"></i></span><div><h2>Add meter reading</h2><small>The generation meter’s total kWh</small></div><button class="lvx" data-x type="button" title="Close"><i class="i i-x"></i></button></div>
   <div class="lvb">
    <div><label>Customer <em>*</em></label><div id="sdgcu"></div></div>
    <div class="two"><div><label>Date <em>*</em></label><input type="date" id="sdgdt" value="${esc(today())}" max="${esc(today())}"></div>
     <div><label>Meter reading (kWh) <em>*</em></label><input type="number" min="0" step="any" id="sdgkw" inputmode="decimal" placeholder="e.g. 12450"></div></div>
   </div>
   <div class="lvf"><span class="sp"></span><button class="btn sec" data-x2 type="button">Cancel</button><button class="btn" id="sdgsv" type="button">Save reading</button></div></div>`);
  m.classList.add('lvmod');
  $('[data-x]', m).onclick = $('[data-x2]', m).onclick = () => m.remove();
  let cust = null;
  await sdkCustField($('#sdgcu', m), { id: pre.customer_id, onPick: c => { cust = c; setTimeout(() => { const k = $('#sdgkw', m); if (k) k.focus(); }); }, onClear: () => { cust = null; } });
  $('#sdgsv', m).onclick = async () => {
    if (!cust) return sayBad('Choose the customer');
    const body = { customer_id: cust.id, date: $('#sdgdt', m).value, kwh: $('#sdgkw', m).value.trim() };
    if (!body.date) return sayBad('Choose the date of the reading'); if (body.kwh === '') return sayBad('Type the meter reading');
    const btn = $('#sdgsv', m); btn.disabled = true;
    try { let r = await api('service', 'gen_save', body);
      if (r.need_confirm) { if (!await ask(`Save this reading anyway?\n\n${r.message}`)) { btn.disabled = false; return; } r = await api('service', 'gen_save', Object.assign(body, { confirm: 1 })); }
      m.remove(); const g = r.row; toast(g && g.avg !== null ? `Saved · ${sdkNum(g.avg)} units/day${g.low ? ' — low' : ''}` : 'Reading saved'); if (done) done();
      if (g && g.low && !g.low_ticket && canW('service') && await ask(`Low generation for ${cust.name}\n\nAverage ${sdkNum(g.avg)} units a day against ${sdkNum(g.expected)} expected. Raise a Low generation ticket?`)) sdkGenTicket(g); }
    catch (e) { btn.disabled = false; }
  };
}
async function sdkGenHistory(cid, done) {
  let d; try { d = await api('service', 'gen_history', undefined, '&customer_id=' + (+cid)); } catch (e) { return; }
  const s = d.summary || {}, c = d.customer;
  const m = modal(`<div class="lvm">
   <div class="lvh"><span class="lvi"><i class="i i-sun"></i></span><div><h2>${esc(c.name)} · generation</h2><small>${esc([s.kwp ? sdkNum(s.kwp) + ' kWp' : 'Plant size unknown', c.district].filter(Boolean).join(' · '))}</small></div><button class="lvx" data-x type="button" title="Close"><i class="i i-x"></i></button></div>
   <div class="lvb">
    <div class="sdk-gsum"><div><small>Units / day (last two)</small><b class="${s.low ? 'over' : ''}">${esc(sdkNum(s.avg))}</b></div><div><small>Expected / day</small><b>${esc(sdkNum(s.expected))}</b></div><div>${sdkGenState(Object.assign({ readings: d.rows.length }, s))}</div></div>
    ${s.low ? `<div class="lvd">Below ${+d.low_pct}% of ${sdkNum(s.kwp)} kWp × ${+d.units_per_kwp_day} units a day.${s.low_ticket ? ` <a href="#/service/${+s.low_ticket}">Open ticket</a>` : ''}</div>` : ''}
    ${d.rows.length ? `<div class="sdk-lnw"><table class="sdk-ln sdk-hist"><thead><tr><th>Date</th><th class="num">Meter kWh</th><th class="num">Units / day</th><th>From</th>${d.can_manage ? '<th></th>' : ''}</tr></thead><tbody>
     ${d.rows.map(r => `<tr><td>${esc(dshort(r.date))}</td><td class="num">${esc(sdkNum(r.kwh))}</td><td class="num">${r.per_day === null ? '<span class="mut">—</span>' : esc(sdkNum(r.per_day)) + (r.days ? `<br><small class="mut">${r.days} d</small>` : '')}</td>
       <td>${r.source === 'Job' && r.ticket_id ? `<a href="${sdkJobHref(r.ticket_id, r.job_id)}">Visit${r.report_no ? ' ' + esc(r.report_no) : ''}</a>` : esc(r.source)}<br><small class="mut">${esc(r.user || '')}</small></td>${d.can_manage ? `<td><button type="button" class="ib" data-gdel="${+r.id}" title="Delete reading" aria-label="Delete reading"><i class="i i-trash"></i></button></td>` : ''}</tr>`).join('')}</tbody></table></div>` : '<p class="mut">No readings yet.</p>'}
   </div>
   <div class="lvf"><span class="sp"></span>${s.low && !s.low_ticket && d.can_write ? '<button class="btn sec" data-graise type="button">Raise ticket</button>' : ''}${d.can_write ? '<button class="btn" data-gadd type="button"><i class="i i-plus"></i> Add reading</button>' : ''}</div></div>`);
  m.classList.add('lvmod');
  const close = () => m.remove();
  $('[data-x]', m).onclick = close; $$('a', m).forEach(a => a.addEventListener('click', close));
  if ($('[data-gadd]', m)) $('[data-gadd]', m).onclick = () => { close(); sdkGenAdd({ customer_id: c.id }, done); };
  if ($('[data-graise]', m)) $('[data-graise]', m).onclick = () => { close(); sdkGenTicket(Object.assign({ customer_id: c.id }, s)); };
  $$('[data-gdel]', m).forEach(b => b.onclick = async () => { if (!await ask('Delete this meter reading?\n\nIt goes to the Recycle bin.')) return;
    try { await api('service', 'gen_delete', { id: +b.dataset.gdel }); toast('Reading deleted'); close(); if (done) done(); sdkGenHistory(cid, done); } catch (e) { } });
}

// ======================= Feedback =======================
const SDK_FF = { rating: '', from: '', to: '', q: '' };
const SDK_FB_COLS = [
  ['Done', r => esc(dshort(dt(r.done_at) || r.date))],
  ['Customer', r => `${esc(r.customer_name || '—')}<br><small class="mut">${esc(r.ticket_no || '')}${r.report_no ? ' · ' + esc(r.report_no) : ''}</small>`],
  ['Technician', r => esc(r.technician || '—')],
  ['Rating', r => (r.rating ? sdkStars(r.rating, r.low ? 'sdk-rlow' : '') : '<span class="mut">Not rated</span>') + (r.rating_by === 'customer' ? '<br><small class="mut" title="The customer rated it from the phone (the rating link)"><i class="i i-phone sdk-fbph"></i> From the customer’s phone</small>' : '')],
  ['Comment', r => r.feedback ? `<span class="sdk-clip">${esc(r.feedback)}</span>` : '<span class="mut">—</span>']];
sdkTab('feedback', {
  label: 'Feedback', order: 80,
  render: async (box, ctx) => {
    box.innerHTML = `<div class="card sdk-fbs" id="sdkfs"></div>
     <div class="sdk-filters"><input type="search" id="sdkfq" placeholder="Search customer, ticket, technician, comment…" value="${esc(SDK_FF.q)}" aria-label="Search feedback">
      <select id="sdkfr" aria-label="Rating">${sdkOpt([['', 'Any rating'], ['2', '2 stars or less'], ['3', '3 stars or less'], ['4', '4 stars or less']], SDK_FF.rating)}</select>
      <label class="sdk-dtf">From <input type="date" id="sdkff" value="${esc(SDK_FF.from)}"></label><label class="sdk-dtf">To <input type="date" id="sdkft" value="${esc(SDK_FF.to)}"></label></div>
     <div id="sdkftb"><p class="mut">Loading…</p></div>`;
    const load = async () => {
      const qs = '&' + new URLSearchParams(Object.entries({ rating: SDK_FF.rating, from: SDK_FF.from, to: SDK_FF.to, q: SDK_FF.q.trim() }).filter(([, v]) => v !== '')).toString();
      let d; try { d = await api('service', 'feedback_list', undefined, qs); } catch (e) { return; }
      if (ctx.stale() || !document.body.contains(box)) return;
      ctx.count(`${d.count} visit${d.count === 1 ? '' : 's'} with feedback${d.low ? ` · ${d.low} low` : ''}`);
      const mx = Math.max(1, ...[1, 2, 3, 4, 5].map(i => +d.by_stars[i] || 0));
      $('#sdkfs', box).innerHTML = `<div class="sdk-fbavg"><b>${d.avg === null ? '—' : esc(d.avg.toFixed(1))}</b>${sdkStars(d.avg || 0)}<small class="mut">${d.rated} rating${d.rated === 1 ? '' : 's'}${d.low ? ` · <span class="over">${d.low} at 2 stars or less</span>` : ''}</small></div>
        <div class="sdk-fbd">${[5, 4, 3, 2, 1].map(i => `<div><span>${i} star${i > 1 ? "s" : ""}</span><span class="sdk-fbbar"><span class="${i <= 2 ? 'sdk-fblo' : ''}" style="width:${Math.round((+d.by_stars[i] || 0) / mx * 100)}%"></span></span><small class="mut">${+d.by_stars[i] || 0}</small></div>`).join('')}</div>`;
      sdkLazyTable($('#sdkftb', box), SDK_FB_COLS, d.rows, r => `<tr class="row${r.low ? ' sdk-od' : ''}" data-t="${+r.ticket_id}" data-id="${+r.id}">${sdkCells(SDK_FB_COLS, r)}</tr>`, 'No ratings yet. Ratings and comments are taken on the job card when a visit is finished.');
    };
    box.addEventListener('click', e => { const tr = e.target.closest('tr.row[data-id]'); if (tr && !e.target.closest('a,button,select,input')) location.hash = sdkJobHref(tr.dataset.t, tr.dataset.id); });
    $('#sdkfq', box).oninput = debounce(e => { SDK_FF.q = e.target.value; load(); }, 300);
    [['#sdkfr', 'rating'], ['#sdkff', 'from'], ['#sdkft', 'to']].forEach(([s, k]) => { $(s, box).onchange = e => { SDK_FF[k] = e.target.value; load(); }; });
    await load();
  },
});
