// Service desk › Completed work (owner, 2026-12-12: "show customer based on dcr certificate date, so we can pick customer easily
// based on work completion"). Every finished plant by its MNRE DCR certificate date (plant keys dcr_date / dcr_no), newest first and
// grouped by month, with how long ago, the last finished service visit and the open tickets — so the office can pick whom to call for
// a cleaning or check-up. Customers whose work is done but have no DCR date come last with an Add DCR date button.
// Server: service/dcr_list (GET) and service/dcr_save (api/service.php, svc_dcr_rows). Rules: SVC.dcrGroups / dcrCounts / dcrPeriod /
// agoText / dcrLatest (app55.js, tests/svc.test.js). The New ticket customer box (sdkCustField, app56.js) shows the latest ones too.
// Give service (owner 2026-12-12: "periodic maintenance call at every 3 months … we gave services to some people", "services are
// chargeable or free"): tick customers, then one AMC-plan contract each (service/amc_give) — by default the "Periodic maintenance" plan,
// a visit every 3 months for a year, counted from the DCR date with the visits already past skipped. The automatic visit tickets come
// from the AMC alerts as before. The Service plan column shows each customer's running plans and the next visit.

const SDK_DF = { q: '', period: '', never: 0, noplan: 0, noqr: 0, sort: 'new', year: '', month: '' }; /* year '2026', month '9' (a month alone = that month in every year) */
const SDK_DCR = { d: null, at: 0 };
/* one list for the tab and the New ticket picker; kept a minute so opening New ticket right after the tab costs nothing */
async function sdkDcrData(fresh) {
  if (!fresh && SDK_DCR.d && Date.now() - SDK_DCR.at < 60000) return SDK_DCR.d;
  const d = await api('service', 'dcr_list'); SDK_DCR.d = d; SDK_DCR.at = Date.now(); return d;
}
const sdkDcrAgo = (d, td) => { const a = SVC.agoText(d, td); return a ? `<small class="mut">${esc(a)}</small>` : ''; };

/* the running plans of a customer: name, next visit (or when it ends), Free / price for someone who may see money */
const sdkDcrPlans = (r, td) => (r.plans || []).length ? r.plans.map(p => `<b>${esc(p.plan)}</b><small class="mut">${p.next ? `Next visit ${esc(dmy(p.next))}${p.next < td ? ' · overdue' : ''}` : `No more visits · ends ${esc(dmy(p.end))}`}${'price' in p ? ' · ' + (p.price > 0 ? esc(inr(p.price)) : 'Free') : ''}</small>`).join('')
  : '<span class="mut">—</span>';
const SDK_DCR_COLS = (td, w, dw, sel) => [
  ...(w ? [['<input type="checkbox" id="sdcall" aria-label="Tick every customer shown">', r => `<label class="sdc-sel"><input type="checkbox" data-sel="${+r.id}" ${sel.has(r.id) ? 'checked' : ''} aria-label="Tick ${esc(r.name || 'customer')}"></label>`, 'sdc-c-sel']] : []),
  /* two lines a row like the other columns: the certificate number is the hover hint (search finds it too) */
  ['DCR date', r => r.dcr_date ? `<b${r.dcr_no ? ` title="DCR certificate no. ${esc(r.dcr_no)}"` : ''}>${esc(dmy(r.dcr_date))}</b>${sdkDcrAgo(r.dcr_date, td)}`
    : `<span class="mut">Not entered</span>${r.done_on ? `<small class="mut">Installed ${esc(dmy(r.done_on))}</small>` : r.stage ? `<small class="mut">${esc(r.stage)}</small>` : ''}`, 'sdc-c-dt'],
  ['Customer', r => `<b>${esc(r.name || '—')}</b>${r.qr_at ? `<i class="i i-qr sdc-qr" title="QR sticker made ${esc(dmy(r.qr_at))}" aria-label="QR sticker made ${esc(dmy(r.qr_at))}"></i>` : ''}<small class="mut">${esc([r.phone, r.district].filter(Boolean).join(' · '))}</small>`, 'sdc-c-cu'],
  ['Plant', r => r.kw ? esc(+r.kw + ' kW') : '<span class="mut">—</span>', 'sdc-c-kw num'],
  ['Last service', r => r.last_service ? `${esc(dmy(r.last_service))}${sdkDcrAgo(r.last_service, td)}` : '<span class="mut">None yet</span>', 'sdc-c-ls'],
  ['Service plan', r => sdkDcrPlans(r, td), 'sdc-c-pl'],
  ['Tickets', r => r.open_tickets ? pill(r.open_tickets + ' open', 'y') : '<span class="mut">—</span>', 'sdc-c-tk'],
  ['', r => `<span class="sdc-act">${!r.dcr_date && dw ? `<button type="button" class="btn sec sm" data-dcradd="${+r.id}"><i class="i i-calendar"></i> Add DCR date</button>` : ''}${w ? `<button type="button" class="btn sec sm" data-dcrtk="${+r.id}" title="New service ticket for ${esc(r.name || '')}"><i class="i i-plus"></i> Ticket</button>` : ''}</span>`, 'sdc-c-act']];

sdkTab('completed', {
  label: 'Completed work', order: 25,
  render: async (box, ctx) => {
    const w = !!ctx.boot.can_write, F = SDK_DF;
    box.innerHTML = `<div class="sdk-stats sdc-stats" id="sdcst"></div>
     <div class="sdk-filters"><input type="search" id="sdcq" placeholder="Search customer, phone, place, consumer no. or DCR no.…" value="${esc(F.q)}" aria-label="Search completed work">
      <select id="sdcy" aria-label="DCR year"><option value="">All years</option></select><select id="sdcm" aria-label="DCR month"><option value="">All months</option></select>
      <select id="sdcso" aria-label="Order">${[['new', 'Newest DCR first'], ['old', 'Oldest DCR first']].map(([v, l]) => `<option value="${v}" ${F.sort === v ? 'selected' : ''}>${l}</option>`).join('')}</select>
      <button type="button" class="btn sec sm sdk-chip sdc-chip${F.never ? ' on' : ''}" id="sdcnv" aria-pressed="${!!F.never}"><i class="i i-tool"></i> Not serviced yet</button>
      <button type="button" class="btn sec sm sdk-chip sdc-chip${F.noplan ? ' on' : ''}" id="sdcnp" aria-pressed="${!!F.noplan}"><i class="i i-calendar"></i> No service plan</button>
      <button type="button" class="btn sec sm sdk-chip sdc-chip${F.noqr ? ' on' : ''}" id="sdcnq" aria-pressed="${!!F.noqr}"><i class="i i-qr"></i> No QR sticker</button></div>
     <div id="sdct"><p class="mut">Loading…</p></div><div id="sdcb" class="sdc-bar" hidden></div>`;
    let d = null, shown = [];
    const sel = new Set(); /* ticked customers (only ones shown: a filter change drops the rest) */
    const bar = () => { const b = $('#sdcb', box), n = sel.size; if (!b) return; b.hidden = !n || !w;
      if (n) b.innerHTML = `<b>${n} customer${n === 1 ? '' : 's'} ticked</b><span class="sp"></span>${n < shown.length ? `<button type="button" class="btn sec sm" id="sdcba">Tick all ${shown.length}</button>` : ''}<button type="button" class="btn sec sm" id="sdcbx">Clear</button><button type="button" class="btn sec sm" id="sdcbq"><i class="i i-qr"></i> QR stickers</button>${modOn('svc_amc') ? '<button type="button" class="btn sm" id="sdcbg"><i class="i i-calendar"></i> Give service</button>' : ''}`;
      const all = $('#sdcall', box); if (all) { const k = shown.filter(r => sel.has(r.id)).length; all.checked = !!k && k === shown.length; all.indeterminate = !!k && k < shown.length; } };
    const draw = () => {
      if (ctx.stale() || !document.body.contains(box) || !d) return;
      const td = d.today || today(), c = SVC.dcrCounts(d.rows, td), cols = SDK_DCR_COLS(td, w, !!d.can_dcr, sel);
      /* Year / Month selects: only years that have DCR dates; each month with its count in the chosen year (months with none are greyed) */
      const ys = SVC.dcrYears(d.rows); if (F.year && !ys.some(([y]) => y === F.year)) F.year = '';
      const ms = SVC.dcrMonths(d.rows, F.year), ym = !!(F.year || +F.month);
      $('#sdcy', box).innerHTML = '<option value="">All years</option>' + ys.map(([y, k]) => `<option value="${y}" ${F.year === y ? 'selected' : ''}>${y} · ${k}</option>`).join('');
      $('#sdcm', box).innerHTML = '<option value="">All months</option>' + SVC.MONTH_NAMES.map((l, i) => { const m = i + 1, k = ms[m], on = +F.month === m;
        return `<option value="${m}" ${on ? 'selected' : ''} ${!k && !on ? 'disabled' : ''}>${l}${k ? ' · ' + k : ''}</option>`; }).join('');
      $('#sdcy', box).classList.toggle('sdc-on', !!F.year); $('#sdcm', box).classList.toggle('sdc-on', !!+F.month);
      $('#sdcst', box).innerHTML = [['', 'All completed', c.all, ''], ...SVC.DCR_PERIODS.map(([k, l]) => [k, l, c[k], k === 'none' && c.none ? 'y' : ''])]
        .map(([k, l, n, t]) => { const on = F.period === k && !(k === '' && ym);
          return `<button type="button" class="card sdk-stat${on ? ' on' : ''}${t ? ' sdk-st-' + t : ''}" data-dcrp="${k}" aria-pressed="${on}"><small>${esc(l)}</small><b>${+n || 0}</b></button>`; }).join('');
      const gs = SVC.dcrGroups(d.rows.filter(r => (!F.noplan || !(r.plans || []).length) && (!F.noqr || !r.qr_at)), F, td), n = gs.reduce((a, g) => a + g.rows.length, 0);
      shown = gs.reduce((a, g) => a.concat(g.rows), []); const ids = new Set(shown.map(r => r.id)); [...sel].forEach(id => { if (!ids.has(id)) sel.delete(id); });
      ctx.count(`${c.all - c.none} customer${c.all - c.none === 1 ? '' : 's'} with a DCR date${c.none ? ` · ${c.none} without` : ''}${n !== c.all ? ` · ${n} shown` : ''}`);
      const empty = !d.rows.length ? 'No finished plants yet. A customer shows here once Plant details › DCR has the certificate date (Documents › Read & fill takes it from the DCR certificate), or once the project reaches KSEB documents submission.'
        : 'No customers match. Clear the search, or pick All completed (it also clears the year and month).';
      const row = r => `<tr class="row${sel.has(r.id) ? ' sdc-on' : ''}" data-id="${+r.id}">${cols.map(x => `<td class="${x[2]}">${x[1](r)}</td>`).join('')}</tr>`;
      $('#sdct', box).innerHTML = `<div class="card tw"><table class="sdk-tbl sdc-tbl"><thead><tr>${cols.map(x => `<th class="${x[2]}">${x[0]}</th>`).join('')}</tr></thead><tbody>${
        n ? gs.map(g => `<tr class="sdc-grp${g.key === 'none' ? ' sdc-none' : ''}"><th colspan="${cols.length}">${esc(g.label)} <small>· ${g.rows.length} customer${g.rows.length === 1 ? '' : 's'}</small>${g.key === 'none' ? `<small class="sdc-gh">Work done, but the DCR certificate date is not in Plant details yet</small>` : ''}</th></tr>${g.rows.map(row).join('')}`).join('')
          : `<tr><td colspan="${cols.length}" class="mut">${esc(empty)}</td></tr>`}</tbody></table></div>`;
      bar();
    };
    const load = async fresh => { try { d = await sdkDcrData(fresh); } catch (e) { return; } draw(); };
    box.addEventListener('change', e => {
      const s = e.target.closest('[data-sel]'); if (s) { const id = +s.dataset.sel; if (s.checked) sel.add(id); else sel.delete(id); s.closest('tr').classList.toggle('sdc-on', s.checked); return bar(); }
      if (e.target.id === 'sdcall') { const on = e.target.checked; shown.forEach(r => on ? sel.add(r.id) : sel.delete(r.id));
        $$('[data-sel]', box).forEach(x => { x.checked = on; x.closest('tr').classList.toggle('sdc-on', on); }); bar(); }
    });
    box.addEventListener('click', e => {
      if (e.target.closest('#sdcba')) { shown.forEach(r => sel.add(r.id)); $$('[data-sel]', box).forEach(x => { x.checked = true; x.closest('tr').classList.add('sdc-on'); }); return bar(); }
      if (e.target.closest('#sdcbx')) { sel.clear(); $$('[data-sel]', box).forEach(x => { x.checked = false; x.closest('tr').classList.remove('sdc-on'); }); return bar(); }
      if (e.target.closest('#sdcbq')) return sdkQrStickers(d.rows.filter(r => sel.has(r.id)), !!ctx.boot.can_manage, () => { SDK_DCR.d = null; load(true); });
      if (e.target.closest('#sdcbg')) return sdkGive(d.rows.filter(r => sel.has(r.id)), d.today || today(), () => { sel.clear(); load(true); });
      /* the period cards and the Year / Month selects are two ways to pick dates: using one clears the other */
      const p = e.target.closest('[data-dcrp]'); if (p) { F.period = F.period === p.dataset.dcrp ? '' : p.dataset.dcrp; F.year = ''; F.month = ''; return draw(); }
      const tk = e.target.closest('[data-dcrtk]'); if (tk) return sdkNewTicket({ customer_id: +tk.dataset.dcrtk, source: 'Call' });
      const ad = e.target.closest('[data-dcradd]'); if (ad) { const r = d && d.rows.find(x => x.id === +ad.dataset.dcradd); if (r) sdkDcrAdd(r, () => load(true)); return; }
      const tr = e.target.closest('tr.row[data-id]');
      if (tr && !e.target.closest('a,button,select,input,label') && canR('customers')) { PFT = 'service'; PFT_ID = +tr.dataset.id; location.hash = '#/customers/' + tr.dataset.id; }
    });
    $('#sdcq', box).oninput = debounce(e => { F.q = e.target.value; draw(); }, 150);
    $('#sdcso', box).onchange = e => { F.sort = e.target.value; draw(); };
    $('#sdcy', box).onchange = e => { F.year = e.target.value; F.period = ''; draw(); };
    $('#sdcm', box).onchange = e => { F.month = e.target.value; F.period = ''; draw(); };
    $('#sdcnv', box).onclick = e => { const b = e.currentTarget; F.never = F.never ? 0 : 1; b.classList.toggle('on', !!F.never); b.setAttribute('aria-pressed', !!F.never); draw(); };
    $('#sdcnp', box).onclick = e => { const b = e.currentTarget; F.noplan = F.noplan ? 0 : 1; b.classList.toggle('on', !!F.noplan); b.setAttribute('aria-pressed', !!F.noplan); draw(); };
    $('#sdcnq', box).onclick = e => { const b = e.currentTarget; F.noqr = F.noqr ? 0 : 1; b.classList.toggle('on', !!F.noqr); b.setAttribute('aria-pressed', !!F.noqr); draw(); };
    await load(true);
  },
});

/* the Add DCR date window (customers write): the date printed next to the certificate number at the top of the MNRE DCR certificate */
function sdkDcrAdd(r, done) {
  const m = modal(`<div class="lvm">
   <div class="lvh"><span class="lvi"><i class="i i-shield"></i></span><div><h2>DCR certificate</h2><small>${esc(r.name || '')}</small></div><button class="lvx" data-x type="button" title="Close"><i class="i i-x"></i></button></div>
   <div class="lvb">
    <div class="two"><div><label>Certificate date <em>*</em></label><input type="date" id="sdcdd" max="${esc(today())}" value="${esc(r.dcr_date || '')}"></div>
     <div><label>Certificate no. <span class="mut u-fw400">· optional</span></label><input id="sdcdn" maxlength="60" inputmode="numeric" placeholder="1234-5678-9012-3456" value="${esc(r.dcr_no || '')}"></div></div>
    <p class="mut u-fs13">The date printed next to "DCR Certificate Number" at the top of the certificate. It is saved in Plant details › DCR.</p>
   </div>
   <div class="lvf"><button class="btn sec" data-x type="button">Cancel</button><button class="btn" id="sdcds" type="button">Save</button></div></div>`);
  m.classList.add('lvmod');
  $$('[data-x]', m).forEach(x => x.onclick = () => m.remove());
  setTimeout(() => { const i = $('#sdcdd', m); if (i) i.focus(); });
  $('#sdcds', m).onclick = async e => {
    const btn = e.currentTarget, dt = $('#sdcdd', m).value;
    if (!dt) return sayBad('Enter the DCR certificate date');
    btn.disabled = true;
    try { await api('service', 'dcr_save', { customer_id: r.id, dcr_date: dt, dcr_no: $('#sdcdn', m).value.trim() }); }
    catch (x) { btn.disabled = false; return; }
    m.remove(); SDK_DCR.d = null; toast('DCR date saved'); if (done) done();
  };
}

/* Give service: the ticked customers get a plan (one contract each, service/amc_give). The plan list is the AMC plans; the
   "Periodic maintenance" plan (every 3 months, 1 year) comes first. Free or chargeable: someone with finance write sets the price
   for the whole period (before GST; billed from the AMC tab); others give it at the plan's own price. */
async function sdkGive(rows, td, done) {
  if (!rows.length) return;
  let pl; try { pl = (await api('service', 'plan_list')).rows || []; } catch (e) { return; }
  pl.sort((a, b) => (b.visit_type === 'Periodic maintenance') - (a.visit_type === 'Periodic maintenance') || String(a.name).localeCompare(String(b.name)));
  const fin = FIN(), finW = typeof sdkFinW === 'function' && sdkFinW(), every = p => SVC.amcInterval(p.visits_per_year);
  const plLabel = p => `${p.name} · every ${every(p)} month${every(p) === 1 ? '' : 's'} · ${sdkMonths(p.months)}${fin ? ' · ' + (+p.price ? inr(p.price) : 'free') : ''}`;
  const m = modal(`<div class="lvm">
   <div class="lvh"><span class="lvi"><i class="i i-calendar"></i></span><div><h2>Give service</h2><small>${rows.length} customer${rows.length === 1 ? '' : 's'} ticked</small></div><button class="lvx" data-x type="button" title="Close"><i class="i i-x"></i></button></div>
   <div class="lvb">
    ${pl.length ? `<label for="sdgpl">Plan</label><select id="sdgpl">${pl.map(p => `<option value="${+p.id}">${esc(plLabel(p))}</option>`).join('')}</select>
    <small class="mut" id="sdgin"></small>
    <label>Count the visits from</label>
    <div class="sdg-opt" role="radiogroup"><label><input type="radio" name="sdgfr" value="dcr" checked> <span><b>DCR date</b><small class="mut">Visits already past are skipped</small></span></label>
     <label><input type="radio" name="sdgfr" value="today"> <span><b>Today</b><small class="mut">The first visit comes one interval from today</small></span></label></div>
    ${finW ? `<label>Charge</label>
    <div class="sdg-opt" role="radiogroup"><label><input type="radio" name="sdgch" value="free"> <span><b>Free</b><small class="mut">Given with the plant</small></span></label>
     <label><input type="radio" name="sdgch" value="paid"> <span><b>Chargeable</b><small class="mut">For the whole period, before GST</small></span></label></div>
    <div id="sdgpw" hidden><label for="sdgpr">Amount per customer (₹)</label><input type="number" min="1" step="0.01" inputmode="decimal" id="sdgpr" placeholder="e.g. 2000"></div>`
      : `<p class="mut u-fs13">Charge: as set on the plan${fin ? '' : ' (someone with finance access sets free or chargeable)'}.</p>`}
    <label for="sdgnt">Note <span class="mut u-fw400">· optional</span></label><input id="sdgnt" maxlength="300" placeholder="e.g. Promised at the time of sale">
    <div class="sdg-sum" id="sdgsm"></div>`
      : '<div class="sdk-soon card"><i class="i i-calendar"></i><div><b>No plans yet</b><p class="mut">Add one on the AMC tab with the gear button, for example “Periodic maintenance · 12 months · 4 visits a year”.</p></div></div>'}
   </div>
   <div class="lvf"><button class="btn sec" data-x type="button">Cancel</button><button class="btn" id="sdgsv" type="button" ${pl.length ? '' : 'disabled'}>Give service</button></div></div>`);
  m.classList.add('lvmod');
  $$('[data-x]', m).forEach(x => x.onclick = () => m.remove());
  if (!pl.length) return;
  const plan = () => pl.find(p => p.id === +$('#sdgpl', m).value) || pl[0], fromDcr = () => ($('[name=sdgfr]:checked', m) || {}).value !== 'today';
  /* who starts when, who is on this plan already (left out), and the visits of the first few */
  const sum = () => {
    const p = plan(), iv = every(p), dcr = fromDcr(), give = rows.filter(r => !(r.plans || []).some(x => x.plan_id === p.id)), already = rows.length - give.length;
    const st = give.map(r => ({ r, ...SVC.giveStart(r.dcr_date, p.months, dcr, td) })), nd = st.filter(x => x.from === 'dcr').length, nt = st.length - nd;
    $('#sdgin', m).textContent = p.includes || '';
    const vd = v => new Date(v + 'T12:00').toLocaleDateString('en-IN', { day: 'numeric', month: 'short', year: 'numeric' });
    $('#sdgsm', m).innerHTML = `<ul class="sdg-cnt">${dcr && nd ? `<li><b>${nd}</b> from their DCR date</li>` : ''}${nt ? `<li><b>${nt}</b> from today${dcr ? ' (no DCR date, or the plan period from it is over)' : ''}</li>` : ''}${already ? `<li class="mut"><b>${already}</b> already on this plan · left out</li>` : ''}</ul>
      ${st.length ? `<table class="sdg-tb"><thead><tr><th>Customer</th><th>Starts</th><th>Visits</th></tr></thead><tbody>${st.slice(0, 6).map(x => { const vs = SVC.giveVisits(x.start, p.months, iv, td);
        return `<tr><td>${esc(x.r.name || '')}</td><td>${esc(dmy(x.start))}<small class="mut">${x.from === 'dcr' ? 'DCR date' : 'Today'}</small></td><td>${vs.length ? esc(vs.map(vd).join(', ')) : '<span class="mut">None left</span>'}</td></tr>`; }).join('')}</tbody></table>
      ${st.length > 6 ? `<small class="mut">and ${st.length - 6} more</small>` : ''}` : ''}`;
    const b = $('#sdgsv', m); b.disabled = !give.length; b.textContent = give.length ? `Give service to ${give.length} customer${give.length === 1 ? '' : 's'}` : 'Nobody to add';
  };
  const charge = () => { if (!finW) return; const paid = ($('[name=sdgch]:checked', m) || {}).value === 'paid'; $('#sdgpw', m).hidden = !paid; };
  const fromPlan = () => { if (!finW) return; const p = plan(), paid = +p.price > 0; $(`[name=sdgch][value=${paid ? 'paid' : 'free'}]`, m).checked = true; $('#sdgpr', m).value = paid ? p.price : ''; charge(); };
  $('#sdgpl', m).onchange = () => { fromPlan(); sum(); };
  $$('[name=sdgfr]', m).forEach(x => x.onchange = sum);
  $$('[name=sdgch]', m).forEach(x => x.onchange = charge);
  fromPlan(); sum();
  $('#sdgsv', m).onclick = async e => {
    const btn = e.currentTarget, p = plan(), body = { customer_ids: rows.map(r => r.id), plan_id: p.id, from: fromDcr() ? 'dcr' : 'today', note: $('#sdgnt', m).value.trim() };
    if (finW) { const paid = ($('[name=sdgch]:checked', m) || {}).value === 'paid', amt = +$('#sdgpr', m).value;
      if (paid && !(amt > 0)) return sayBad('Enter the amount, or choose Free'); body.price = paid ? amt : 0; }
    btn.disabled = true;
    let r; try { r = await api('service', 'amc_give', body); } catch (x) { btn.disabled = false; return; }
    m.remove(); SDK_DCR.d = null;
    toast(`${p.name}: given to ${r.added} customer${r.added === 1 ? '' : 's'}${r.already ? ` · ${r.already} had it already` : ''}`);
    if (done) done();
  };
}

/* ---------- QR stickers (owner 2026-12-13, "build 5") ----------
   Tick customers › QR stickers: each gets their own code (service/qr_keys; the same code again on a reprint, so an old sticker keeps
   working, unless a manager asks for new codes) and a sticker on the A4 sheet of 8 (SVC.qrSheet). The customer scans it, picks what is
   wrong and a ticket opens here (api/service_qr.php). */
function sdkQrStickers(rows, mg, done) {
  if (!rows.length) return;
  const n = rows.length, had = rows.filter(r => r.qr_at), L = SVC.QR_LABEL, per = L.cols * L.rows, s = k => k === 1 ? '' : 's';
  const m = modal(`<div class="lvm">
   <div class="lvh"><span class="lvi"><i class="i i-qr"></i></span><div><h2>QR stickers</h2><small>${n} customer${s(n)} ticked</small></div><button class="lvx" data-x type="button" title="Close"><i class="i i-x"></i></button></div>
   <div class="lvb" id="sdqb">
    <p class="sdq-how">Stick one on each customer’s inverter. The customer scans it with the phone camera and picks what is wrong. A service ticket opens here (Came by: QR sticker) and the managers get a bell.</p>
    ${had.length ? `<p class="mut u-fs13">${had.length === n ? (n === 1 ? 'This customer already has' : 'All of them already have') : `${had.length} of them already have`} a sticker. Printing again gives the same code, so the old sticker keeps working.</p>` : ''}
    <div class="sdq-sheet-row"><div><label for="sdqst">Start at label</label><select id="sdqst">${Array.from({ length: per }, (_, i) => `<option value="${i + 1}">${i + 1}${i === 0 ? ' · top left' : ''}</option>`).join('')}</select>
     <small class="mut">A4 sticker sheet of 8 labels, 99.1 × 67.7 mm (2 across, 4 down). Start further down to use up a sheet. On plain paper, cut along the grey lines.</small></div>
     <div class="sdq-sheet" id="sdqmap" aria-hidden="true"></div></div>
    ${mg && had.length ? `<label class="sdq-new"><input type="checkbox" id="sdqnew"> New code${s(had.length)} for ${had.length === 1 ? 'the customer who has one' : `the ${had.length} who have one`}: the old sticker${s(had.length)} stop${had.length === 1 ? 's' : ''} working</label><small class="mut">Only for a lost or damaged sticker.</small>` : ''}
   </div>
   <div class="lvf" id="sdqf"><button class="btn sec" data-x type="button">Cancel</button><button class="btn" id="sdqgo" type="button"><i class="i i-qr"></i> Make PDF · ${n} sticker${s(n)}</button></div></div>`);
  m.classList.add('lvmod');
  $$('[data-x]', m).forEach(x => x.onclick = () => m.remove());
  /* the little sheet: the labels this print fills on the first sheet */
  const map = () => { const st = +$('#sdqst', m).value, used = SVC.qrSheet(n, st).filter(p => !p.page).length;
    $('#sdqmap', m).innerHTML = Array.from({ length: per }, (_, i) => `<span class="${i + 1 < st ? 'old' : i + 1 < st + used ? 'on' : ''}"></span>`).join(''); };
  $('#sdqst', m).onchange = map; map();
  $('#sdqgo', m).onclick = async e => {
    const btn = e.currentTarget, st = +$('#sdqst', m).value, label = btn.innerHTML; btn.disabled = true; btn.innerHTML = '<i class="i i-qr"></i> Making…';
    const back = () => { btn.disabled = false; btn.innerHTML = label; };
    let d; try { d = await api('service', 'qr_keys', { ids: rows.map(r => r.id), fresh: $('#sdqnew', m) && $('#sdqnew', m).checked ? 1 : 0 }); } catch (x) { return back(); }
    let file; try { file = await sdkQrPdf(d.rows, st, d.company || {}); } catch (x) { back(); return sayBad('Could not make the PDF. Try again.'); }
    if (done) done();
    const k = d.rows.length, sheets = SVC.qrSheet(k, st).reduce((a, p) => Math.max(a, p.page + 1), 0), one = k === 1 ? d.rows[0] : null;
    $('.lvh small', m).textContent = `${k} sticker${s(k)} · ${sheets} sheet${s(sheets)}`;
    $('#sdqb', m).innerHTML = `<div class="sdk-repb">
      <button type="button" class="btn sdk-tap" id="sdqdl"><i class="i i-download"></i> Download PDF</button>
      <button type="button" class="btn sec sdk-tap" id="sdqwa"><i class="i i-whatsapp"></i> Share on WhatsApp</button>
      <button type="button" class="btn sec sdk-tap" id="sdqop"><i class="i i-file"></i> Open</button></div>
      <p class="mut u-fs13 sdq-tip">Print at <b>100 %</b> (actual size), not “fit to page”, so each sticker lands on its label.${one ? ` <a href="${esc(location.origin + '/s/' + one.key)}" target="_blank" rel="noopener">See ${esc(one.name || 'the customer')}’s page</a>` : ''}</p>`;
    $('#sdqf', m).innerHTML = '<button class="btn sec" data-x type="button">Close</button>'; $('#sdqf [data-x]', m).onclick = () => m.remove();
    $('#sdqdl', m).onclick = () => acDownload(file);
    $('#sdqwa', m).onclick = () => acWaFile(file, '', `QR stickers · ${k} customer${s(k)}`, null);
    $('#sdqop', m).onclick = () => { const u = URL.createObjectURL(file); window.open(u, '_blank', 'noopener'); setTimeout(() => URL.revokeObjectURL(u), 60000); };
  };
}

/* the sticker PDF: one sticker per customer on the A4 sheet of 8, from label `start`. Each: logo and company name, the customer's QR code
   (<site>/s/<code>, error correction Q so a dusty or faded sticker still scans), what to do, the phone, and in small print the link and
   whose sticker it is. The QR code is drawn as filled rectangles (sharp at any size). */
async function sdkQrPdf(rows, start, co) {
  await qpLibs();
  const pdf = new window.jspdf.jsPDF({ unit: 'mm', format: 'a4', orientation: 'portrait', compress: true });
  const L = SVC.QR_LABEL, pos = SVC.qrSheet(rows.length, start), font = (sz, b) => { pdf.setFont('helvetica', b ? 'bold' : 'normal'); pdf.setFontSize(sz); };
  let logo = null;
  try { const b = await (await fetch('assets/logo.png')).blob(); logo = await new Promise((ok, no) => { const fr = new FileReader(); fr.onload = () => ok(fr.result); fr.onerror = no; fr.readAsDataURL(b); }); } catch (e) { logo = null; }
  const co_ = acPdfTxt(String(co.name || 'Solar service').toUpperCase()), tel = String(co.phone || '').trim(), QS = 37, pad = 6;
  let page = 0;
  rows.forEach((r, i) => {
    const p = pos[i]; while (page < p.page) { pdf.addPage(); page++; }
    const x = p.x, y = p.y, url = location.origin + '/s/' + r.key, q = SVC.qr(url, 'Q'), md = QS / (q.size + 4), qx = x + pad + 2 * md, qy = y + 17 + 2 * md;
    pdf.setDrawColor('#c7c7cc'); pdf.setLineWidth(0.2); pdf.roundedRect(x + 1.2, y + 1.2, L.w - 2.4, L.h - 2.4, 3, 3, 'S');
    if (logo) pdf.addImage(logo, 'PNG', x + pad, y + 5.2, 8, 8);
    font(9.5, 1); pdf.setTextColor('#1d1d1f'); pdf.text(pdf.splitTextToSize(co_, 54)[0], x + pad + (logo ? 10.5 : 0), y + 10.6);
    font(7, 1); pdf.setTextColor('#0071e3'); pdf.text('SOLAR SERVICE', x + L.w - pad, y + 10.6, { align: 'right' });
    pdf.setDrawColor('#e5e5ea'); pdf.setLineWidth(0.25); pdf.line(x + pad, y + 15.4, x + L.w - pad, y + 15.4);
    pdf.setFillColor('#000000');
    q.rows.forEach((row, my) => { for (let mx = 0; mx < q.size;) { if (!row[mx]) { mx++; continue; } let e = mx; while (e < q.size && row[e]) e++;
      pdf.rect(qx + mx * md, qy + my * md, (e - mx) * md, md + 0.02, 'F'); mx = e; } });
    if (typeof pdf.link === 'function') pdf.link(x + pad, y + 17, QS, QS, { url });
    let fs = 6.2; const short = url.replace(/^https?:\/\//, ''); font(fs); while (fs > 4.5 && pdf.getTextWidth(short) > QS) font(fs -= 0.2);
    pdf.setTextColor('#6e6e73'); pdf.text(short, x + pad + QS / 2, y + 57.6, { align: 'center' });
    const tx = x + 46.5, tw = L.w - 46.5 - pad; let ty = y + 23;
    font(13.5, 1); pdf.setTextColor('#1d1d1f'); pdf.splitTextToSize('Problem with your solar plant?', tw).forEach(l => { pdf.text(l, tx, ty); ty += 5.6; });
    ty += 1; font(8.5); pdf.setTextColor('#3a3a3c');
    pdf.splitTextToSize('Scan this code with your phone camera and tell us what is wrong. A service request opens and our team calls you back.', tw).forEach(l => { pdf.text(l, tx, ty); ty += 3.9; });
    if (tel) { ty += 2.2; font(10.5, 1); pdf.setTextColor('#0071e3'); pdf.text(acPdfTxt('Or call ' + tel), tx, ty); }
    font(6.3); pdf.setTextColor('#8e8e93');
    pdf.text(pdf.splitTextToSize(acPdfTxt([r.name, r.consumer_no ? 'Consumer no. ' + r.consumer_no : '', r.district].filter(Boolean).join(' · ')), L.w - 2 * pad)[0] || '', x + pad, y + 63.4);
  });
  const name = acFileName('QR stickers', rows.length === 1 ? rows[0].name : rows.length + ' customers');
  pdf.setProperties({ title: name.replace(/\.pdf$/i, ''), subject: 'QR stickers for the inverters' });
  return new File([pdf.output('blob')], name, { type: 'application/pdf' });
}
