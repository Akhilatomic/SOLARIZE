// Solarize CRM - Sales report (#/salesrep): why leads were lost, and leads, quotations and sales by person (api/sales_report.php)
const SRP = { k: 'month', from: '', to: '' };
/* pure: the first and last day of a choice ('' = open); td = today, Y-m-d */
const srpRange = (k, td) => { const y = +td.slice(0, 4), m = +td.slice(5, 7), d = (yy, mm, dd) => new Date(Date.UTC(yy, mm - 1, dd)).toISOString().slice(0, 10), fy = m >= 4 ? y : y - 1;
  return { month: [d(y, m, 1), td], last: [d(y, m - 1, 1), d(y, m, 0)], m3: [d(y, m - 2, 1), td], fy: [d(fy, 4, 1), td], all: ['', ''] }[k] || null; };
if (typeof module !== 'undefined') module.exports = { srpRange };
const SRP_P = [['month', 'This month'], ['last', 'Last month'], ['m3', 'Last 3 months'], ['fy', 'This financial year'], ['all', 'All time'], ['own', 'Choose dates']];
const srpKw = n => (Math.round(n * 100) / 100).toLocaleString('en-IN') + ' kW', srpPct = (a, b) => b ? Math.round(a / b * 100) + '%' : '—';
async function pgSalesRep() {
  const main = $('#main'); let d = null;
  main.innerHTML = `<div class="bar srp-bar"><select id="srpk" aria-label="Period">${SRP_P.map(([k, l]) => `<option value="${k}" ${SRP.k === k ? 'selected' : ''}>${l}</option>`).join('')}</select>
    <span id="srpd" class="srp-d"><input type="date" id="srpf" value="${esc(SRP.from)}" max="${today()}" aria-label="From"> <span class="mut">to</span> <input type="date" id="srpt" value="${esc(SRP.to)}" aria-label="To"></span><span class="mut" id="srps"></span></div><div id="srpb"><p class="mut">Loading…</p></div>`;
  const lostList = (t, L) => { const m = modal(`<div class="mh"><h3>${esc(t)}</h3><button type="button" class="ib" data-x title="Close" aria-label="Close"><i class="i i-x"></i></button></div><p class="mut u-mtn6">${L.length} lost lead${L.length === 1 ? '' : 's'}</p>
      <div class="srp-l">${L.slice(0, 300).map(l => `<button type="button" class="srp-i" data-l="${l.id}"><b>${esc(l.name || 'No name')}</b><small class="mut">${esc([dshort(l.dt), l.city, l.owner || 'nobody', l.note].filter(Boolean).join(' · '))}</small></button>`).join('')}</div>`);
    $('[data-x]', m).onclick = () => m.remove(); $$('[data-l]', m).forEach(b => b.onclick = () => { m.remove(); leadModal(+b.dataset.l); }); };
  const draw = () => {
    const s = d.total, max = Math.max(1, ...d.why.map(x => x.n)), name = x => x.why || 'No reason given';
    const col = [['Leads', r => r.leads, 'Leads that came in this period'], ['Quotations', r => r.quotes, 'Quotations made in this period'], ['Sales', r => `<b>${r.sales}</b>`, 'New customers in this period'], ['kW sold', r => r.kw ? srpKw(r.kw) : '—', 'Plant size of these customers'],
      ...(d.money ? [['Sales value', r => r.value ? inr(r.value) : '—', 'Price of these customers’ projects']] : []), ['Won from leads', r => r.leads ? `${srpPct(r.won, r.leads)}<small class="mut">${r.won} of ${r.leads}</small>` : '—', 'How many of the leads of this period are customers by now'], ['Lost', r => r.lost ? `<button type="button" class="acx-link" data-u="${r.id}">${r.lost}</button>` : '0', 'Marked lost in this period']];
    $('#srpb', main).innerHTML = `<div class="card"><h3>Sales by person</h3>${d.people.length ? `<div class="srp-tw"><table class="srp-t" data-nofit="1"><thead><tr><th>Person</th>${col.map(c => `<th class="num" title="${esc(c[2])}">${c[0]}</th>`).join('')}</tr></thead>
        <tbody>${d.people.map(r => `<tr><td><b>${esc(r.name)}</b><small class="mut">${esc(r.role)}${r.off ? ' · switched off' : ''}</small></td>${col.map(c => `<td class="num" data-l="${c[0]}">${c[1](r)}</td>`).join('')}</tr>`).join('')}</tbody>
        <tfoot><tr><td><b>Total</b></td>${col.map(c => `<td class="num" data-l="${c[0]}">${c[0] === 'Lost' ? s.lost : c[1]({ ...s, id: -1 })}</td>`).join('')}</tr></tfoot></table></div>
        <p class="mut srp-n">Leads count for the person who holds them now, quotations for the person who made them, sales for the customer’s owner.</p>` : '<p class="mut">Nothing in this period.</p>'}</div>
      <div class="card u-mt12"><h3>Why leads were lost${d.lost_n ? ` <span class="pill">${d.lost_n}</span>` : ''}</h3>${d.why.length ? `<div class="srp-w">${d.why.map((x, i) => `<button type="button" data-w="${i}" title="See these leads"><span>${esc(name(x))}</span><i style="width:${Math.max(2, Math.round(x.n / max * 100))}%"${x.why ? '' : ' class="srp-no"'}></i><b>${x.n}</b><small class="mut">${srpPct(x.n, d.lost_n)}</small></button>`).join('')}</div>
        ${d.why.some(x => !x.why) ? '<p class="mut srp-n">“No reason given” are leads lost before reasons were asked.</p>' : ''}` : '<p class="mut">No lead was lost in this period.</p>'}</div>`;
    $$('[data-w]', main).forEach(b => b.onclick = () => { const x = d.why[+b.dataset.w]; lostList(name(x), d.lost.filter(l => l.why === x.why)); });
    $$('[data-u]', main).forEach(b => b.onclick = () => { const r = d.people.find(x => x.id === +b.dataset.u); lostList('Lost · ' + r.name, d.lost.filter(l => l.u === r.id && l.why !== d.auto)); });
  };
  let run = 0;
  const load = async () => { const own = SRP.k === 'own', n = ++run; $('#srpd', main).hidden = !own; const [f, t] = own ? [SRP.from, SRP.to] : srpRange(SRP.k, today());
    $('#srps', main).textContent = own || !f ? '' : `${dmy(f)} to ${dmy(t)}`; if (own && (!f || !t)) { $('#srpb', main).innerHTML = '<p class="mut">Choose both dates.</p>'; return; }
    let r; try { r = await api('salesrep', 'report', undefined, `&from=${f}&to=${t}`); } catch (e) { return; } if (n !== run || !$('#srpb', main)) return; d = r; draw(); };
  $('#srpk', main).onchange = e => { SRP.k = e.target.value; load(); };
  ['f', 't'].forEach(x => { $('#srp' + x, main).onchange = e => { SRP[x === 'f' ? 'from' : 'to'] = e.target.value; load(); }; });
  await load();
}
