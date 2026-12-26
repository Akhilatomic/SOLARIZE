/* Accounts › Tax bill (assets/app76.js; owner 2026-12-24): every final tax bill of the chosen month or financial year with its number,
   downloads for the GST return (lists for Excel, the bills as PDF in one ZIP) and a mark for the bills already filed: one by one, or all
   up to a date. Data: acc/ac_tax, acc/tax_filed, acc/tax_zip (api/accounts.php). Uses the Accounts helpers of app33.js. */
const ACTX = { q: '', st: '', desc: false }; /* desc: bill numbers from the highest down (owner 2026-12-24) */
const acTaxB2b = r => r.gstin ? 'B2B' : 'B2C', acTaxPos = r => r.inter ? 'Other state' : '32-Kerala';
/* [CGST, SGST, IGST] of an amount of tax; the two halves always add up */
const acTaxSplit = (r, t) => { t = ACC.r2(t); if (r.inter) return [0, 0, t]; const c = ACC.r2(t / 2); return [c, ACC.r2(t - c), 0]; };
const acTaxCsv = (name, rows) => { if (rows.length) csvDownload(name, Object.keys(rows[0]), rows); };
function acTaxLists(rows) {
  const n = v => (+v || 0).toFixed(2), head = r => ({ 'Invoice no': r.number, 'Invoice date': r.date, Customer: r.bill_name, 'Customer GSTIN': r.gstin, Type: acTaxB2b(r), 'Place of supply': acTaxPos(r) });
  const gst = (r, t) => { const [c, s, i] = acTaxSplit(r, t); return { CGST: n(c), SGST: n(s), IGST: n(i) }; }, H = {};
  rows.forEach(r => r.lines.forEach(l => { const k = l.hsn + '|' + l.gst, h = H[k] = H[k] || { hsn: l.hsn, gst: l.gst, qty: 0, tv: 0, c: 0, s: 0, i: 0 }, [c, s, i] = acTaxSplit(r, l.t);
    h.qty += +l.qty || 0; h.tv += l.tv; h.c += c; h.s += s; h.i += i; }));
  return {
    bills: rows.map(r => ({ ...head(r), 'Taxable value': n(r.taxable), ...gst(r, r.tax), 'Total GST': n(r.tax), 'Invoice total': n(r.grand), 'Filed on': r.filed_at ? acDay(r.filed_at) : '' })),
    rates: rows.flatMap(r => r.lines.map(l => ({ ...head(r), 'HSN/SAC': l.hsn, Qty: ACC.r2(l.qty), 'GST rate %': l.gst, 'Taxable value': n(l.tv), ...gst(r, l.t), 'Invoice total': n(r.grand) }))),
    hsn: Object.values(H).sort((a, b) => a.hsn < b.hsn ? -1 : a.hsn > b.hsn ? 1 : a.gst - b.gst).map(h => ({ 'HSN/SAC': h.hsn, 'GST rate %': h.gst, Qty: ACC.r2(h.qty), 'Taxable value': n(h.tv), CGST: n(h.c), SGST: n(h.s), IGST: n(h.i), 'Total GST': n(h.c + h.s + h.i) })) };
}
/* the PDF copy of a bill in the customer's Documents: made here when there is none yet, from the customer's own Tax bill page. Gives the file id or 0. */
async function acTaxPdf(r) {
  if (r.file_id) return r.file_id;
  try { const c = await api('customers', 'get', undefined, '&id=' + r.customer_id), t = await renderTax(document.createElement('div'), c, r.customer_id), k = t && await t.keep(); r.file_id = k ? +k.id : 0; } catch (e) { }
  return r.file_id;
}
const acTaxGo = url => { const a = document.createElement('a'); a.href = url; a.download = ''; document.body.appendChild(a); a.click(); a.remove(); };
ACCT_TABS.tax = async (box, P) => {
  const load = () => api('acc', 'ac_tax', undefined, acPer(P)), w = canW('accounts'), adm = w && !!(ME && ME.role === 'admin'), pdf = canR('files') && canR('customers');
  let d = await load(); if (!box.isConnected) return;
  box.innerHTML = `<div class="acx-view"><div class="acx-tiles" data-tx-tiles></div>
    <div class="bar acx-fbar"><div class="tabs" data-tx-st></div><input type="search" data-tx-q placeholder="Search bill no., customer, GSTIN…" value="${esc(ACTX.q)}" autocomplete="off" aria-label="Search tax bills"><button type="button" class="btn sec sm acx-txs" data-tx-ord></button><span class="sp"></span>
      ${w ? '<button type="button" class="btn sec sm" data-tx-till><i class="i i-check"></i> Mark filed till…</button>' : ''}${adm ? '<button type="button" class="btn sec sm" data-tx-match><i class="i i-users"></i> Match old bills</button>' : ''}<button type="button" class="btn sm" data-tx-dl aria-haspopup="menu"><i class="i i-download"></i> Download</button></div>
    <div class="card tw"><table class="acx-tx" data-min="1040"><thead><tr><th data-tx-th><button type="button" class="acx-txo" data-tx-ord>Bill no.</button></th><th>Date</th><th>Customer</th><th class="num">Taxable value</th><th class="num">GST</th><th class="num">Bill total</th><th>GST filing</th><th><span class="acx-sr">Actions</span></th></tr></thead><tbody></tbody></table></div>
    <p class="acx-note">Final tax bills dated in ${esc(P.label)}; drafts are not listed. Download gives the bills shown here. Confirm the figures with your accountant before filing.</p><div data-tx-wait></div></div>`;
  const tb = $('table', box), sum = (L, k) => ACC.r2(L.reduce((s, r) => s + (+r[k] || 0), 0));
  const list = () => { const q = acQ(ACTX.q); return (ACTX.desc ? [...d.rows].reverse() : d.rows).filter(r => (!ACTX.st || (ACTX.st === 'filed') === !!r.filed_at) && q.every(t => [r.number, r.customer, r.bill_name, r.gstin, acDt(r.date)].join(' ').toLowerCase().includes(t))); };
  const rowHtml = r => { const [c, s, i] = acTaxSplit(r, r.tax);
    return `<tr data-id="${r.id}"><td><b>${esc(r.number)}</b>${adm ? ` <button type="button" class="ib acx-txn" data-tx="no" title="Change the bill number" aria-label="Change bill number ${esc(r.number)}"><i class="i i-pencil"></i></button>` : ''}</td><td>${acDt(r.date)}</td><td class="acx-cn"><a href="#/customers/${r.customer_id}">${esc(r.bill_name)}</a>${r.gstin ? `<small class="acx-cp">GSTIN ${esc(r.gstin)}</small>` : ''}</td>
      <td class="num">${inr2(r.taxable)}</td><td class="num" title="${r.inter ? 'IGST ' + inr2(i) : `CGST ${inr2(c)} + SGST ${inr2(s)}`}">${inr2(r.tax)}</td><td class="num">${inr2(r.grand)}</td>
      <td>${r.filed_at ? `<span class="pill g">Filed</span> <span class="mut">${acDt(acDay(r.filed_at))}${r.filed_by ? ' · ' + esc(r.filed_by) : ''}</span>${r.changed ? '<small class="acx-late acx-cp">Bill changed after filing</small>' : ''}` : '<span class="pill y">Not filed</span>'}</td>
      <td class="acx-act">${w ? `<button type="button" class="btn sec sm" data-tx="file">${r.filed_at ? 'Undo' : '<i class="i i-check"></i> Mark filed'}</button>` : ''}${pdf ? '<button type="button" class="btn sec sm" data-tx="pdf" title="Download the bill"><i class="i i-download"></i> PDF</button>' : ''}<button type="button" class="btn sec sm" data-tx="open" title="Open the customer’s Tax bill page">Open</button></td></tr>`; };
  /* payment complete but no final bill in the CRM (any month): under the bills, so a customer who has paid is never missing here */
  const waitHtml = r => `<tr data-cid="${r.customer_id}"><td class="acx-cn"><a href="#/customers/${r.customer_id}">${esc(r.customer)}</a></td><td class="num">${acKw(r.kw) ? esc(acKw(r.kw)) + ' kW' : '<span class="mut">—</span>'}</td>
      <td class="num">${inrW(r.paid)}${+r.due > 1 ? `<small class="acx-late acx-cp">${inrW(r.due)} still due</small>` : ''}</td><td>${r.last_pay ? acDt(r.last_pay) : '<span class="mut">—</span>'}</td>
      <td>${r.number ? `<span class="pill b">Made outside the CRM</span> <span class="mut">No. ${esc(r.number)}</span>` : r.draft ? '<span class="pill y">Draft, not final</span>' : '<span class="pill y">Not made yet</span>'}</td>
      <td class="acx-act"><button type="button" class="btn sec sm" data-txw>${r.number ? 'Open' : r.draft ? 'Finish bill' : 'Make bill'}</button></td></tr>`;
  const drawWait = () => { const el = $('[data-tx-wait]', box), W = d.waiting || [], q = acQ(ACTX.q), L = W.filter(r => q.every(t => [r.number, r.customer].join(' ').toLowerCase().includes(t)));
    if (!W.length) { el.innerHTML = ''; return; }
    el.innerHTML = `<h3>Payment completed, no final tax bill here (${W.length})</h3><div class="card tw"><table class="acx-tx" data-min="860"><thead><tr><th>Customer</th><th class="num">Plant</th><th class="num">Received</th><th>Last payment</th><th>Tax bill</th><th><span class="acx-sr">Actions</span></th></tr></thead><tbody></tbody></table></div>
      <p class="acx-note">All months. These are not in the totals or downloads above. A bill joins the list above, in the month of its date, once it is final.</p>`;
    acFill($('table', el), L, waitHtml, 'Nothing matches.');
    $('table', el).onclick = e => { const b = e.target.closest('[data-txw]'); if (!b) return; const id = +b.closest('tr').dataset.cid; PFT = 'tax'; PFT_ID = id; location.hash = '#/customers/' + id; }; };
  const draw = () => { if (!box.isConnected) return; drawWait();
    const R = d.rows, nf = R.filter(r => !r.filed_at), older = d.open.filter(x => x < P.from).length;
    $('[data-tx-tiles]', box).innerHTML = acTile('Tax bills', R.length, `in ${esc(P.label)}`) + acTile('Taxable value', inrW(sum(R, 'taxable')), 'before GST') + acTile('GST', inrW(sum(R, 'tax')), `bill total ${inrW(sum(R, 'grand'))}`)
      + acTile('Not filed', nf.length, older ? `+ ${acPl(older, 'older bill')} not filed` : nf.length ? `GST ${inrW(sum(nf, 'tax'))}` : R.length ? 'all filed' : 'no bills', nf.length || older ? 'acx-warn' : '');
    $('[data-tx-st]', box).innerHTML = [['', 'All', R.length], ['open', 'Not filed', nf.length], ['filed', 'Filed', R.length - nf.length]].map(([k, l, n]) => `<button type="button" data-st="${k}" class="${ACTX.st === k ? 'on' : ''}">${l} (${n})</button>`).join('');
    $$('[data-st]', box).forEach(b => b.onclick = () => { ACTX.st = b.dataset.st; draw(); });
    acFill(tb, list(), rowHtml, R.length ? 'Nothing matches.' : `No tax bill is dated in ${esc(P.label)}.`); };
  /* the order of the bill numbers: the heading, or a button in the bar where the table is shown as cards and has no heading */
  const ord = () => { $('[data-tx-th]', box).setAttribute('aria-sort', ACTX.desc ? 'descending' : 'ascending'); $('.acx-txs', box).textContent = `Bill no. ${ACTX.desc ? '↓' : '↑'}`;
    $$('[data-tx-ord]', box).forEach(b => b.title = ACTX.desc ? 'Highest number first. Click for lowest first' : 'Lowest number first. Click for highest first'); };
  $$('[data-tx-ord]', box).forEach(b => b.onclick = () => { ACTX.desc = !ACTX.desc; ord(); draw(); }); ord();
  const reload = async () => { try { d = await load(); } catch (e) { return; } draw(); };
  /* another number for a bill (admin): the copy in Documents is made again, so its PDF carries the new number */
  const renum = r => { const m = modal(`<h3 class="u-mt0">Change bill number</h3><p class="mut u-mtn6">${esc(r.bill_name)} · ${acDt(r.date)} · now ${esc(r.number)}</p>
      <label for="txno">New bill number</label><input id="txno" maxlength="40" autocomplete="off" value="${esc(r.number)}"><p class="${r.filed_at ? 'acx-late' : 'mut'}">${r.filed_at ? 'This bill is marked as filed. Ask your accountant before you change its number.' : 'If the customer already has this bill, send them the new copy.'}</p>
      <div class="bar u-mt12"><button class="btn" id="txns">Save number</button><button class="btn sec" id="txnx">Cancel</button></div>`), i = $('#txno', m), s = $('#txns', m);
    const same = () => { const v = i.value.trim(); s.disabled = !v || v === r.number; }; i.oninput = same; same(); i.focus(); i.select(); $('#txnx', m).onclick = () => m.remove();
    i.onkeydown = e => { if (e.key === 'Enter' && !s.disabled) { e.preventDefault(); s.click(); } };
    s.onclick = async () => { s.disabled = true; let n; try { n = (await api('acc', 'tax_number', { id: r.id, number: i.value })).number; } catch (x) { return same(); }
      m.remove(); toast(`Bill number changed: ${r.number} → ${n}`); await reload(); const x = pdf && d.rows.find(y => y.id === r.id); if (x) acTaxPdf(x); }; };
  $('[data-tx-q]', box).oninput = debounce(e => { ACTX.q = $('[data-tx-q]', box).value; draw(); }, 120);
  tb.onclick = async e => { const b = e.target.closest('[data-tx]'), tr = b && b.closest('tr[data-id]'), r = tr && d.rows.find(x => x.id === +tr.dataset.id); if (!r || b.disabled) return;
    if (b.dataset.tx === 'open') { PFT = 'tax'; PFT_ID = r.customer_id; location.hash = '#/customers/' + r.customer_id; return; }
    if (b.dataset.tx === 'no') return renum(r);
    if (b.dataset.tx === 'file' && r.filed_at && !await ask(`Take back the filed mark of tax bill ${r.number}?`)) return;
    b.disabled = true;
    try {
      if (b.dataset.tx === 'file') { const on = !r.filed_at; await api('acc', 'tax_filed', { id: r.id, filed: on ? 1 : 0 }); toast(on ? `Tax bill ${r.number} marked as filed` : `Tax bill ${r.number} is not filed`); await reload(); }
      else if (await acTaxPdf(r)) acTaxGo(fileUrl({ id: r.file_id }, 1)); else toast('The PDF could not be made. Open the bill and use Print.', true);
    } catch (x) { } finally { b.disabled = false; } };
  if (w) $('[data-tx-till]', box).onclick = () => { const now = today(), m = modal(`<h3 class="u-mt0">Mark filed till a date</h3><p class="mut u-mtn6">Every tax bill dated up to this day is marked as filed, also from earlier months.</p>
      <label for="txd">Filed till</label><input type="date" id="txd" max="${now}" value="${P.to < now ? P.to : now}"><p id="txn"></p><div class="bar u-mt12"><button class="btn" id="txs">Mark as filed</button><button class="btn sec" id="txx">Cancel</button></div>`);
    const cnt = () => { const n = d.open.filter(x => x <= $('#txd', m).value).length; $('#txn', m).textContent = n ? `${acPl(n, 'bill')} will be marked as filed.` : 'No bill up to this day is waiting.'; $('#txs', m).disabled = !n; };
    $('#txd', m).oninput = cnt; cnt(); $('#txx', m).onclick = () => m.remove();
    $('#txs', m).onclick = async e => { const b = e.currentTarget; b.disabled = true; try { const r = await api('acc', 'tax_filed', { till: $('#txd', m).value }); m.remove(); toast(`${acPl(r.n, 'tax bill')} marked as filed`); reload(); } catch (x) { b.disabled = false; } }; };
  if (adm) $('[data-tx-match]', box).onclick = () => txmOpen(reload); /* app77.js */
  const dl = $('[data-tx-dl]', box);
  dl.onclick = () => { const L = list(); if (!L.length) return toast('There is no bill to download here', true);
    popMenu(dl, [['bills', 'receipt', 'Bill list (Excel)'], ['rates', 'file', 'Bills by HSN and GST rate (Excel)'], ['hsn', 'file', 'HSN summary (Excel)'], pdf ? ['zip', 'download', 'All bills as PDF (ZIP)'] : null], async k => {
      const nm = `${P.label}${ACTX.st === 'open' ? ' - not filed' : ACTX.st === 'filed' ? ' - filed' : ''}`;
      if (k !== 'zip') return acTaxCsv(`Tax bills ${({ bills: 'list', rates: 'by GST rate', hsn: 'HSN summary' })[k]} - ${nm}.csv`, acTaxLists(L)[k]);
      const miss = L.filter(r => !r.file_id), h = dl.innerHTML; dl.disabled = true;
      try { for (let i = 0; i < miss.length; i++) { dl.textContent = `Making PDF ${i + 1} of ${miss.length}…`; await acTaxPdf(miss[i]); if (!box.isConnected) return; } } finally { dl.disabled = false; dl.innerHTML = h; }
      const ok = L.filter(r => r.file_id); if (ok.length < L.length) toast(`${acPl(L.length - ok.length, 'bill')} could not be made as PDF: ${L.filter(r => !r.file_id).map(r => r.number).join(', ')}`, true);
      if (ok.length) acTaxGo(`api.php?m=acc&a=tax_zip${acPer(P)}&ids=${ok.map(r => r.id).join(',')}`); }); };
  draw();
};
