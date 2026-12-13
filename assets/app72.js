// Service desk › Monthly report (owner 2026-12-13, "build 4 and 5": idea 5 of the service list). For the admin and assistant managers:
// one month at a time against the month before — complaints received and where they came from (phone call, WhatsApp, QR sticker …),
// what they were about, how many were fixed, how fast (average and half-fixed-within) and how many on time, late tickets, tickets still
// open at the month's end, repeat complaints (within 30 days of a visit, api/service_quality.php), the visits done and the customers'
// ratings per technician. Server: service/month_report (api/service_digest.php, svc_rep_stats). Pure rules: SVC.repMonth / repHours /
// repPct / repDelta (app55.js, tests/svc.test.js). One-page A4 PDF the same way as the service report (acPdfFromHtml, DOC_CSS).
// Charts (the dataviz method): stat tiles with a signed change against the month before, coloured by whether up is good; the
// breakdowns are ranked bar lists in one hue (--blue), thin bars with a rounded end, the count and share printed beside each bar.

const SDK_RF = { m: '' }; /* the month shown, 'YYYY-MM' ('' = this month) */
const sdkRepShort = m => (SVC.repMonth(m).split(' ')[0] || '').slice(0, 3);
const sdkRepDays = (d, s) => { const end = d.month === d.today.slice(0, 7) ? d.today : s.to; return `${+s.from.slice(8)}–${+end.slice(8)} ${sdkRepShort(d.month)}`; };

/* the eight tiles: [label, value, delta {text, tone}, context] */
function sdkRepTiles(d) {
  const s = d.stats, p = d.prev, pl = sdkRepShort(p.month), cur = d.month === d.today.slice(0, 7);
  const pct = SVC.repPct(s.ontime, s.fixed), ppct = SVC.repPct(p.ontime, p.fixed);
  return [
    ['Complaints received', s.complaints, SVC.repDelta(s.complaints, p.complaints, 'bad', pl), s.amc ? `and ${s.amc} AMC visit ticket${s.amc === 1 ? '' : 's'}` : ''],
    ['Fixed', s.fixed, SVC.repDelta(s.fixed, p.fixed, 'good', pl), `${s.open_end} still open ${cur ? 'now' : 'at the month’s end'}`],
    ['Average time to fix', SVC.repHours(s.avg_h), SVC.repDelta(s.avg_h, p.avg_h, 'bad', pl, 'h'), s.median_h !== null ? `Half fixed within ${SVC.repHours(s.median_h)}` : ''],
    ['Fixed on time', pct === null ? '—' : pct + '%', SVC.repDelta(pct, ppct, 'good', pl, '%'), s.fixed ? `${s.ontime} of ${s.fixed} before the due time` : ''],
    ['Late', s.late, SVC.repDelta(s.late, p.late, 'bad', pl), 'Due this month: fixed late or still open'],
    ['Repeat complaints', s.repeats, SVC.repDelta(s.repeats, p.repeats, 'bad', pl), `Within ${+d.repeat_days || 30} days of a visit`],
    ['Visits done', s.visits, SVC.repDelta(s.visits, p.visits, '', pl), s.rated ? `${s.rated} rated by the customer` : 'None rated yet'],
    ['Customer rating', s.avg_rating === null ? '—' : (+s.avg_rating).toFixed(1) + ' ★', SVC.repDelta(s.avg_rating, p.avg_rating, 'good', pl, '★'), s.rated ? `${s.low ? s.low + ' low (1–2 ★) · ' : ''}from ${s.rated} rating${s.rated === 1 ? '' : 's'}` : ''],
  ];
}
/* a ranked bar list: name, a thin bar (longest = full track), the count and its share */
function sdkRepBars(rows, unit) {
  const tot = rows.reduce((a, r) => a + r.n, 0), max = Math.max(1, ...rows.map(r => r.n));
  if (!tot) return '<p class="mut u-fs13">None this month.</p>';
  return `<div class="sdr-bars">${rows.map(r => { const sh = Math.round(r.n * 100 / tot), tip = `${r.k}: ${r.n} ${unit}${r.n === 1 ? '' : 's'} (${sh}%)`;
    return `<div class="sdr-br" title="${esc(tip)}"><span class="sdr-bk">${esc(r.k)}</span><span class="sdr-bt" aria-hidden="true"><i style="width:${(r.n * 100 / max).toFixed(1)}%"></i></span><b>${r.n}</b><small>${sh}%</small></div>`; }).join('')}</div>`;
}
const sdkRepStar = a => a === null || a === undefined ? '<span class="mut">—</span>' : esc((+a).toFixed(1) + ' ★');

sdkTab('report', {
  label: 'Monthly report', order: 85, show: b => !!b.can_manage,
  render: async (box, ctx) => {
    box.innerHTML = `<div class="sdk-filters"><select id="sdrm" aria-label="Month"></select><span class="mut u-fs13" id="sdrsub"></span><span class="sdk-sp"></span>
      <button type="button" class="btn sec sm" id="sdrpdf" disabled><i class="i i-file"></i> PDF of this month</button></div><div id="sdrbox"><p class="mut">Loading…</p></div>`;
    let d = null;
    const load = async () => {
      try { d = await api('service', 'month_report', undefined, SDK_RF.m ? '&month=' + encodeURIComponent(SDK_RF.m) : ''); } catch (e) { return; }
      if (ctx.stale() || !document.body.contains(box)) return;
      draw();
    };
    const draw = () => {
      const s = d.stats, cur = d.month === d.today.slice(0, 7);
      const ms = d.months.includes(d.month) ? d.months : [...d.months, d.month].sort().reverse(); /* a month before the first ticket stays shown */
      $('#sdrm', box).innerHTML = ms.map(m => `<option value="${m}" ${m === d.month ? 'selected' : ''}>${esc(SVC.repMonth(m))}${m === d.today.slice(0, 7) ? ' · this month' : ''}</option>`).join('');
      $('#sdrsub', box).textContent = `${sdkRepDays(d, s)}${cur ? ' · the month is not over yet' : ''} · compared with ${SVC.repMonth(d.prev.month)}`;
      $('#sdrpdf', box).disabled = false;
      ctx.count(`${s.complaints} complaint${s.complaints === 1 ? '' : 's'} · ${s.fixed} fixed`);
      const tiles = sdkRepTiles(d).map(([l, v, dl, sub]) => `<div class="card sdk-stat sdr-tile"><small>${esc(l)}</small><b>${esc(v)}</b>${dl.text ? `<small class="sdr-d${dl.tone ? ' sdr-' + dl.tone : ''}">${esc(dl.text)}</small>` : ''}${sub ? `<small>${esc(sub)}</small>` : ''}</div>`).join('');
      const tech = s.techs.length ? `<div class="card tw"><table class="sdk-tbl sdr-tt"><thead><tr><th>Technician</th><th class="num">Visits done</th><th class="num">Rated</th><th class="num">Average rating</th><th class="num">Low (1–2 ★)</th><th class="num" title="Repeat complaints within ${+d.repeat_days || 30} days of their visit">Came back</th></tr></thead><tbody>
        ${s.techs.map(t => `<tr><td><b>${esc(t.name)}</b>${t.phone ? `<small class="mut"> · ${t.phone} from the customer’s phone</small>` : ''}</td><td class="num">${t.visits || '<span class="mut">—</span>'}</td><td class="num">${t.rated || '<span class="mut">—</span>'}</td><td class="num">${sdkRepStar(t.avg)}</td>
          <td class="num">${t.low ? pill(t.low, 'r') : '<span class="mut">—</span>'}</td><td class="num">${t.back ? pill(t.back, 'y') : '<span class="mut">—</span>'}</td></tr>`).join('')}</tbody></table></div>`
        : '<div class="card sdr-none"><p class="mut">No visits were finished this month.</p></div>';
      const rep = s.repeat_rows.length ? `<div class="card tw"><table class="sdk-tbl"><thead><tr><th>Ticket</th><th>Customer</th><th>Came back</th><th>Earlier visit</th></tr></thead><tbody>
        ${s.repeat_rows.map(r => `<tr class="row" data-go="#/service/${+r.id}"><td><b>${esc(r.no)}</b><small class="mut sdk-ttl">${esc(r.title || '')}</small></td><td>${esc(r.customer || '—')}</td><td>${esc(dshort(r.day))}<small class="mut"> · ${r.days} day${r.days === 1 ? '' : 's'} after</small></td><td>${esc([r.visit_day && dshort(r.visit_day), r.type, r.tech && 'by ' + r.tech].filter(Boolean).join(' · '))}</td></tr>`).join('')}</tbody></table></div>`
        : '<div class="card sdr-none"><p class="mut">No repeat complaints this month.</p></div>';
      const late = s.late_rows.length ? `<div class="card tw"><table class="sdk-tbl"><thead><tr><th>Ticket</th><th>Customer</th><th>Due</th><th>Fixed</th><th>With</th></tr></thead><tbody>
        ${s.late_rows.map(r => `<tr class="row" data-go="#/service/${+r.id}"><td><b>${esc(r.no)}</b><small class="mut sdk-ttl">${esc(r.title || '')}</small></td><td>${esc(r.customer || '—')}</td><td>${esc(sdkRepWhen(r.due_by))}</td><td>${r.fixed ? esc(sdkRepWhen(r.fixed)) : pill('Still open', 'r')}</td><td>${esc(r.tech || '—')}</td></tr>`).join('')}</tbody></table></div>`
        : `<div class="card sdr-none"><p class="mut">None. Every ticket due ${cur ? 'so far' : 'this month'} was fixed on time.</p></div>`;
      $('#sdrbox', box).innerHTML = `<div class="sdk-stats sdr-stats">${tiles}</div>
        <div class="sdr-charts">
         <div class="card sdr-ch"><h3>Where the complaints came from</h3>${sdkRepBars(s.sources.filter(r => r.k !== 'AMC'), 'complaint')}</div>
         <div class="card sdr-ch"><h3>What they were about</h3>${sdkRepBars(s.categories, 'complaint')}</div>
         <div class="card sdr-ch"><h3>Visits done by type</h3>${sdkRepBars(s.types, 'visit')}</div></div>
        <h3 class="sdk-jgh">Technicians <span class="sv-n">${s.techs.filter(t => t.visits).length}</span></h3>${tech}
        <h3 class="sdk-jgh">Repeat complaints <span class="sv-n">${s.repeats}</span></h3>${rep}
        <h3 class="sdk-jgh${s.late ? ' over' : ''}">Late tickets <span class="sv-n">${s.late}</span></h3>${late}`;
    };
    $('#sdrm', box).onchange = e => { SDK_RF.m = e.target.value; $('#sdrbox', box).innerHTML = '<p class="mut">Loading…</p>'; load(); };
    $('#sdrpdf', box).onclick = e => d && sdkRepPdf(d, e.currentTarget);
    box.addEventListener('click', e => { const r = e.target.closest('[data-go]'); if (r && !e.target.closest('a,button')) location.hash = r.dataset.go; });
    await load();
  },
});
/* 'YYYY-MM-DD HH:MM' (India time, as the due time is kept) → '12 Dec, 4:30 pm' */
function sdkRepWhen(s) { const x = /^(\d{4}-\d{2}-\d{2})[ T](\d{2}):(\d{2})/.exec(String(s || '')); if (!x) return dshort(s || '');
  const h = +x[2]; return `${dshort(x[1])}, ${(h % 12) || 12}:${x[3]} ${h < 12 ? 'am' : 'pm'}`; }

// ---------- the one-page PDF ----------
const SDK_RPT_CSS = '.sdr-k{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:6px;margin:4px 0 10px}.sdr-k div{border:1px solid #d1d1d6;border-radius:6px;padding:6px 8px}'
  + '.sdr-k span{display:block;font-size:10px;color:#6e6e73}.sdr-k b{display:block;font-size:17px;font-weight:600;margin:1px 0}.sdr-k small{display:block;font-size:9.5px;color:#6e6e73}.sdr-k .g{color:#1e7a37}.sdr-k .r{color:#c4271f}'
  + '.sdr-3{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px;margin-bottom:6px}.sdr-3 h4,.sdr-h{font-size:11px;font-weight:600;margin:6px 0 4px}'
  + '.sdr-pb{display:grid;grid-template-columns:minmax(0,1fr) 54px 22px;gap:2px 6px;align-items:center;font-size:10px}.sdr-pb i{display:block;height:6px;background:#0071e3;border-radius:0 3px 3px 0}.sdr-pb b{text-align:right}'
  + '.sdr-pt{width:100%;border-collapse:collapse;font-size:10px;margin-bottom:6px}.sdr-pt th{background:#f5f5f7;font-weight:600;text-align:left;padding:3px 5px}.sdr-pt td{border-top:1px solid #e5e5ea;padding:3px 5px}.sdr-pt .n{text-align:right}';
function sdkRepHtml(d) {
  const s = d.stats, co = d.company || {}, more = (n, k) => n > k ? `<tr><td colspan="9">and ${n - k} more in the CRM</td></tr>` : '';
  const pbars = rows => { const tot = rows.reduce((a, r) => a + r.n, 0), max = Math.max(1, ...rows.map(r => r.n)); return tot ? `<div class="sdr-pb">${rows.slice(0, 8).map(r => `<span>${esc(r.k)}</span><i style="width:${(r.n * 100 / max).toFixed(1)}%"></i><b>${r.n}</b>`).join('')}</div>` : '<div class="sdr-pb"><span>None</span></div>'; };
  const meta = [['Month', SVC.repMonth(d.month) + (d.month === d.today.slice(0, 7) ? ` (${sdkRepDays(d, s)}, not over yet)` : '')], ['Compared with', SVC.repMonth(d.prev.month)], ['Made on', dshort(d.today)]];
  return `<div class="doc">
   <div class="dhead">${coBlock(co)}<h1>MONTHLY SERVICE REPORT</h1></div>
   <div class="dmeta">${meta.map(([k, v]) => `<div><span>${esc(k)}</span><b>${esc(v)}</b></div>`).join('')}</div>
   <div class="sdr-k">${sdkRepTiles(d).map(([l, v, dl, sub]) => `<div><span>${esc(l)}</span><b>${esc(v)}</b>${dl.text ? `<small class="${dl.tone}">${esc(dl.text)}</small>` : ''}${sub ? `<small>${esc(sub)}</small>` : ''}</div>`).join('')}</div>
   <div class="sdr-3"><div><h4>Where the complaints came from</h4>${pbars(s.sources.filter(r => r.k !== 'AMC'))}</div><div><h4>What they were about</h4>${pbars(s.categories)}</div><div><h4>Visits done by type</h4>${pbars(s.types)}</div></div>
   <div class="sdr-h">Technicians</div>
   <table class="sdr-pt"><tr><th>Technician</th><th class="n">Visits done</th><th class="n">Rated</th><th class="n">Average rating</th><th class="n">Low (1–2 ★)</th><th class="n">Came back</th></tr>
    ${s.techs.map(t => `<tr><td>${esc(t.name)}</td><td class="n">${t.visits}</td><td class="n">${t.rated}</td><td class="n">${t.avg === null ? '—' : esc((+t.avg).toFixed(1) + ' ★')}</td><td class="n">${t.low}</td><td class="n">${t.back}</td></tr>`).join('') || '<tr><td colspan="6">No visits were finished this month.</td></tr>'}</table>
   <div class="sdr-h">Repeat complaints (${s.repeats})</div>
   <table class="sdr-pt"><tr><th>Ticket</th><th>Customer</th><th>Came back</th><th>Earlier visit</th></tr>
    ${s.repeat_rows.slice(0, 8).map(r => `<tr><td>${esc(r.no)}</td><td>${esc(r.customer || '—')}</td><td>${esc(dshort(r.day))} · ${r.days} day${r.days === 1 ? '' : 's'} after</td><td>${esc([r.visit_day && dshort(r.visit_day), r.type, r.tech && 'by ' + r.tech].filter(Boolean).join(' · '))}</td></tr>`).join('') || '<tr><td colspan="4">None</td></tr>'}${more(s.repeat_rows.length, 8)}</table>
   <div class="sdr-h">Late tickets (${s.late})</div>
   <table class="sdr-pt"><tr><th>Ticket</th><th>Customer</th><th>Due</th><th>Fixed</th><th>With</th></tr>
    ${s.late_rows.slice(0, 8).map(r => `<tr><td>${esc(r.no)}</td><td>${esc(r.customer || '—')}</td><td>${esc(sdkRepWhen(r.due_by))}</td><td>${r.fixed ? esc(sdkRepWhen(r.fixed)) : 'Still open'}</td><td>${esc(r.tech || '—')}</td></tr>`).join('') || '<tr><td colspan="5">None</td></tr>'}${more(s.late, 8)}</table>
  </div>`;
}
async function sdkRepPdf(d, btn) {
  const name = acFileName('Service report', SVC.repMonth(d.month), ''), html = sdkRepHtml(d);
  if (btn) btn.disabled = true;
  let file = null; try { file = await acPdfFromHtml(html, DOC_CSS + SDK_RPT_CSS, name); } catch (e) { toast('The PDF could not be made: ' + (e.message || e), true); } finally { if (btn) btn.disabled = false; }
  const m = modal(`<div class="lvm">
   <div class="lvh"><span class="lvi"><i class="i i-file"></i></span><div><h2>Service report · ${esc(SVC.repMonth(d.month))}</h2><small>One page: the numbers, the technicians, repeat complaints and late tickets</small></div><button class="lvx" data-x type="button" title="Close"><i class="i i-x"></i></button></div>
   <div class="lvb sdk-repb">${file ? '' : '<p class="over">The PDF could not be made. You can still print the report.</p>'}
    <button type="button" class="btn sdk-tap" id="sdrdl2" ${file ? '' : 'disabled'}><i class="i i-download"></i> Download PDF</button>
    <button type="button" class="btn sec sdk-tap" id="sdrwa2" ${file ? '' : 'disabled'}><i class="i i-whatsapp"></i> Share on WhatsApp</button>
    <button type="button" class="btn sec sdk-tap" id="sdrpr2"><i class="i i-file"></i> Print</button></div></div>`);
  m.classList.add('lvmod');
  $$('[data-x]', m).forEach(x => x.onclick = () => m.remove());
  $('#sdrdl2', m).onclick = () => acDownload(file);
  $('#sdrwa2', m).onclick = () => acWaFile(file, '', `Service report · ${SVC.repMonth(d.month)}: ${d.stats.complaints} complaints, ${d.stats.fixed} fixed, ${d.stats.visits} visits`, null);
  $('#sdrpr2', m).onclick = () => printDoc('Service report ' + SVC.repMonth(d.month), `<style>${SDK_RPT_CSS}</style>${html}`, true);
}
