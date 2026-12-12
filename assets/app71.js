// Service desk › Completed work (owner, 2026-12-12: "show customer based on dcr certificate date, so we can pick customer easily
// based on work completion"). Every finished plant by its MNRE DCR certificate date (plant keys dcr_date / dcr_no), newest first and
// grouped by month, with how long ago, the last finished service visit and the open tickets — so the office can pick whom to call for
// a cleaning or check-up. Customers whose work is done but have no DCR date come last with an Add DCR date button.
// Server: service/dcr_list (GET) and service/dcr_save (api/service.php, svc_dcr_rows). Rules: SVC.dcrGroups / dcrCounts / dcrPeriod /
// agoText / dcrLatest (app55.js, tests/svc.test.js). The New ticket customer box (sdkCustField, app56.js) shows the latest ones too.

const SDK_DF = { q: '', period: '', never: 0, sort: 'new', year: '', month: '' }; /* year '2026', month '9' (a month alone = that month in every year) */
const SDK_DCR = { d: null, at: 0 };
/* one list for the tab and the New ticket picker; kept a minute so opening New ticket right after the tab costs nothing */
async function sdkDcrData(fresh) {
  if (!fresh && SDK_DCR.d && Date.now() - SDK_DCR.at < 60000) return SDK_DCR.d;
  const d = await api('service', 'dcr_list'); SDK_DCR.d = d; SDK_DCR.at = Date.now(); return d;
}
const sdkDcrAgo = (d, td) => { const a = SVC.agoText(d, td); return a ? `<small class="mut">${esc(a)}</small>` : ''; };

const SDK_DCR_COLS = (td, w, dw) => [
  /* two lines a row like the other columns: the certificate number is the hover hint (search finds it too) */
  ['DCR date', r => r.dcr_date ? `<b${r.dcr_no ? ` title="DCR certificate no. ${esc(r.dcr_no)}"` : ''}>${esc(dmy(r.dcr_date))}</b>${sdkDcrAgo(r.dcr_date, td)}`
    : `<span class="mut">Not entered</span>${r.done_on ? `<small class="mut">Installed ${esc(dmy(r.done_on))}</small>` : r.stage ? `<small class="mut">${esc(r.stage)}</small>` : ''}`, 'sdc-c-dt'],
  ['Customer', r => `<b>${esc(r.name || '—')}</b><small class="mut">${esc([r.phone, r.district].filter(Boolean).join(' · '))}</small>`, 'sdc-c-cu'],
  ['Plant', r => r.kw ? esc(+r.kw + ' kW') : '<span class="mut">—</span>', 'sdc-c-kw num'],
  ['Last service', r => r.last_service ? `${esc(dmy(r.last_service))}${sdkDcrAgo(r.last_service, td)}` : '<span class="mut">None yet</span>', 'sdc-c-ls'],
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
      <button type="button" class="btn sec sm sdk-chip sdc-chip${F.never ? ' on' : ''}" id="sdcnv" aria-pressed="${!!F.never}"><i class="i i-tool"></i> Not serviced yet</button></div>
     <div id="sdct"><p class="mut">Loading…</p></div>`;
    let d = null;
    const draw = () => {
      if (ctx.stale() || !document.body.contains(box) || !d) return;
      const td = d.today || today(), c = SVC.dcrCounts(d.rows, td), cols = SDK_DCR_COLS(td, w, !!d.can_dcr);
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
      const gs = SVC.dcrGroups(d.rows, F, td), n = gs.reduce((a, g) => a + g.rows.length, 0);
      ctx.count(`${c.all - c.none} customer${c.all - c.none === 1 ? '' : 's'} with a DCR date${c.none ? ` · ${c.none} without` : ''}${n !== c.all ? ` · ${n} shown` : ''}`);
      const empty = !d.rows.length ? 'No finished plants yet. A customer shows here once Plant details › DCR has the certificate date (Documents › Read & fill takes it from the DCR certificate), or once the project reaches KSEB documents submission.'
        : 'No customers match. Clear the search, or pick All completed (it also clears the year and month).';
      const row = r => `<tr class="row" data-id="${+r.id}">${cols.map(x => `<td class="${x[2]}">${x[1](r)}</td>`).join('')}</tr>`;
      $('#sdct', box).innerHTML = `<div class="card tw"><table class="sdk-tbl sdc-tbl"><thead><tr>${cols.map(x => `<th class="${x[2]}">${x[0]}</th>`).join('')}</tr></thead><tbody>${
        n ? gs.map(g => `<tr class="sdc-grp${g.key === 'none' ? ' sdc-none' : ''}"><th colspan="${cols.length}">${esc(g.label)} <small>· ${g.rows.length} customer${g.rows.length === 1 ? '' : 's'}</small>${g.key === 'none' ? `<small class="sdc-gh">Work done, but the DCR certificate date is not in Plant details yet</small>` : ''}</th></tr>${g.rows.map(row).join('')}`).join('')
          : `<tr><td colspan="${cols.length}" class="mut">${esc(empty)}</td></tr>`}</tbody></table></div>`;
    };
    const load = async fresh => { try { d = await sdkDcrData(fresh); } catch (e) { return; } draw(); };
    box.addEventListener('click', e => {
      /* the period cards and the Year / Month selects are two ways to pick dates: using one clears the other */
      const p = e.target.closest('[data-dcrp]'); if (p) { F.period = F.period === p.dataset.dcrp ? '' : p.dataset.dcrp; F.year = ''; F.month = ''; return draw(); }
      const tk = e.target.closest('[data-dcrtk]'); if (tk) return sdkNewTicket({ customer_id: +tk.dataset.dcrtk, source: 'Call' });
      const ad = e.target.closest('[data-dcradd]'); if (ad) { const r = d && d.rows.find(x => x.id === +ad.dataset.dcradd); if (r) sdkDcrAdd(r, () => load(true)); return; }
      const tr = e.target.closest('tr.row[data-id]');
      if (tr && !e.target.closest('a,button,select,input') && canR('customers')) { PFT = 'service'; PFT_ID = +tr.dataset.id; location.hash = '#/customers/' + tr.dataset.id; }
    });
    $('#sdcq', box).oninput = debounce(e => { F.q = e.target.value; draw(); }, 150);
    $('#sdcso', box).onchange = e => { F.sort = e.target.value; draw(); };
    $('#sdcy', box).onchange = e => { F.year = e.target.value; F.period = ''; draw(); };
    $('#sdcm', box).onchange = e => { F.month = e.target.value; F.period = ''; draw(); };
    $('#sdcnv', box).onclick = e => { const b = e.currentTarget; F.never = F.never ? 0 : 1; b.classList.toggle('on', !!F.never); b.setAttribute('aria-pressed', !!F.never); draw(); };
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
