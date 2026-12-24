/* Accounts › Tax bill › Match old bills (assets/app77.js; owner 2026-12-24): bills made in the earlier billing program, as PDF. The number, date,
   name, PIN code and total are read here in the browser (the PDFs are not uploaded), acc/tax_match finds the customer by name, the admin checks
   the list, and acc/tax_match_save puts the bill number on the customer's tax bill, or in Plant details when the CRM has no tax bill yet. */
const TXM = {
  num: s => +String(s || '').replace(/[^\d.]/g, '') || 0,
  /* the text pieces of one page [{ x, y, s }] → lines from the top down, each from left to right */
  lines(items) {
    const L = [];
    items.filter(i => i.s.trim()).sort((a, b) => b.y - a.y || a.x - b.x).forEach(i => { const l = L[L.length - 1]; if (l && Math.abs(l.y - i.y) <= 3) l.items.push(i); else L.push({ y: i.y, items: [i] }); });
    L.forEach(l => { l.items.sort((a, b) => a.x - b.x); l.t = l.items.map(i => i.s.trim()).join(' ').replace(/\s+/g, ' '); });
    return L;
  },
  /* one page → { number, date, name, pin, total } or null when it is not a tax invoice */
  bill(items) {
    const L = TXM.lines(items), all = L.map(l => l.t).join('\n'), no = all.match(/(?:^|\s)(?:Invoice\s*)?#\s*:\s*([A-Z0-9][\w\/-]*\d)/im);
    if (!no || !/TAX\s+INVOICE/i.test(all)) return null;
    const d = all.match(/Invoice Date\s*:\s*(\d{2})\/(\d{2})\/(\d{4})/i), at = L.findIndex(l => /\bBill To\b/i.test(l.t)); let name = '', pin = '';
    if (at >= 0) { const ship = L[at].items.find(i => /^\s*Ship To/i.test(i.s)), edge = ship ? ship.x - 4 : Infinity;
      const left = []; for (const l of L.slice(at + 1)) { if (/Item\s*&\s*Description/i.test(l.t)) break; const t = l.items.filter(i => i.x < edge).map(i => i.s.trim()).join(' ').replace(/\s+/g, ' ').trim(); if (t) left.push(t); }
      name = left[0] || ''; pin = (left.slice(1).map(t => t.match(/(?:^|\D)([1-9]\d{5})(?!\d)/)).find(Boolean) || [])[1] || ''; }
    const paid = all.match(/Payment Made\s*\(-\)\s*₹?\s*([\d,]+\.\d\d)/i), due = all.match(/Balance Due\s*₹?\s*([\d,]+\.\d\d)/i), tot = all.match(/(?:^|\s)Total\s*₹\s*([\d,]+\.\d\d)/im);
    return { number: no[1], date: d ? `${d[3]}-${d[2]}-${d[1]}` : '', name, pin, total: tot ? TXM.num(tot[1]) : due ? Math.round((TXM.num(paid && paid[1]) + TXM.num(due[1])) * 100) / 100 : 0 };
  },
  /* the same bill in two files (one by one and all in one) is listed once */
  uniq: B => B.filter((b, i) => B.findIndex(x => x.number === b.number && x.name === b.name && x.date === b.date && x.total === b.total) === i),
  /* may this bill be ticked by itself? only when one customer clearly fits, has no other bill in the list, and nothing disagrees */
  auto(b, B) { const c = b.c; if (!c || !c.sure || c.now === b.number || b.used) return false;
    if (B.some(x => x !== b && (x.number === b.number || (x.c && x.c.id === c.id)))) return false;
    return !(c.bill && b.total && Math.abs(c.bill.total - b.total) > 1); },
};
if (typeof module !== 'undefined') module.exports = TXM;

async function txmRead(file) {
  const lib = await kreadLib(), task = lib.getDocument({ data: await file.arrayBuffer(), isEvalSupported: false }), out = []; let pages = 0;
  try { const pdf = await task.promise; pages = Math.min(pdf.numPages, 200);
    for (let i = 1; i <= pages; i++) { const tc = await (await pdf.getPage(i)).getTextContent(), b = TXM.bill(tc.items.map(t => ({ x: t.transform[4], y: t.transform[5], s: t.str || '' }))); if (b) out.push(b); }
  } finally { task.destroy(); }
  return { out, pages };
}
function txmOpen(done) {
  let B = [];
  const m = modal(`<h3 class="u-mt0">Match old bills with customers</h3><p class="mut u-mtn6">Choose the bill PDFs. The CRM reads the bill number and name and finds the customer. Nothing is changed until you press Save.</p>
    <div class="bar"><label class="btn sec sm" for="tmf"><i class="i i-upload"></i> Choose PDFs</label><input type="file" id="tmf" accept="application/pdf,.pdf" multiple class="acx-sr"><button type="button" class="btn sec sm" id="tma"><i class="i i-plus"></i> Add a bill by hand</button></div>
    <p id="tms" class="mut" role="status"></p><div id="tml"></div><div class="bar u-mt12"><button class="btn" id="tmg" disabled>Save</button><button class="btn sec" id="tmx">Close</button></div>`, 1);
  const st = t => { $('#tms', m).textContent = t; };
  const find = async L => { if (!L.length) return; const r = await api('acc', 'tax_match', { bills: L.map(b => ({ number: b.number, name: b.name, pin: b.pin })) });
    L.forEach((b, i) => { b.cand = r.rows[i].cand; b.used = r.rows[i].used; const s = b.cand.filter(c => c.sure); b.c = s.length === 1 ? s[0] : null; }); };
  /* what the admin should know about a row */
  const note = b => { const c = b.c, N = [], bad = t => N.push(`<span class="acx-late">${t}</span>`);
    if (!b.number) return 'Type the bill number'; if (b.used && !(c && c.name === b.used)) bad(`This number is already used for ${esc(b.used)}`);
    if (!c) return N.concat(b.name ? (b.cand.length ? 'Choose the customer' : 'No customer with this name. Correct the name to search again.') : 'Type the customer’s name').join(' · ');
    if (c.now === b.number) return '<span class="pill g">Already has this number</span>';
    const two = B.filter(x => x !== b && x.c && x.c.id === c.id).map(x => x.number); if (two.length) bad(`Also on bill ${esc(two.join(', '))}: tick the correct one`);
    if (B.some(x => x !== b && x.number === b.number)) bad('This number is in the list twice');
    N.push(c.now ? `Now ${esc(c.now)}` : 'No number yet'); if (!c.sure) bad('Name is not the same: please check'); if (!c.bill) N.push('No tax bill in the CRM: saved in Plant details');
    else { if (b.total && Math.abs(c.bill.total - b.total) > 1) bad(`CRM bill total is ${inr2(c.bill.total)}`); if (b.date && c.bill.date !== b.date) bad(`CRM bill date is ${acDt(c.bill.date)}`); if (c.bill.filed) bad('Marked as filed'); }
    return N.join(' · '); };
  const okRow = b => !!(b.number && b.c && b.c.now !== b.number);
  const foot = () => { const T = B.filter(b => b.on), twice = T.some((b, i) => T.some((x, j) => j !== i && (x.c.id === b.c.id || x.number === b.number))), g = $('#tmg', m);
    g.disabled = !T.length || twice; g.textContent = twice ? 'Tick only one bill per customer' : T.length ? `Save ${acPl(T.length, 'bill number')}` : 'Save'; };
  const draw = () => { $('#tml', m).innerHTML = B.map((b, i) => `<div class="acx-tm" data-i="${i}"><input type="checkbox" data-k="on" ${b.on ? 'checked' : ''} ${okRow(b) ? '' : 'disabled'} aria-label="Save bill ${esc(b.number)}">
      <div>${b.hand ? `<input data-k="number" maxlength="40" value="${esc(b.number)}" placeholder="Bill number" aria-label="Bill number">` : `<b>${esc(b.number)}</b><small>${b.date ? acDt(b.date) : ''}${b.total ? ' · ' + inr2(b.total) : ''}</small>`}</div>
      <input data-k="name" value="${esc(b.name)}" placeholder="Name on the bill" aria-label="Name on the bill">
      <select data-k="c" aria-label="CRM customer"><option value="">${b.cand.length ? 'Choose customer…' : 'Not found'}</option>${b.cand.map(c => `<option value="${c.id}" ${b.c && b.c.id === c.id ? 'selected' : ''}>${esc([c.name, c.pincode, c.phone].filter(Boolean).join(' · '))}</option>`).join('')}</select>
      <p>${note(b)}</p></div>`).join(''); foot(); };
  $('#tml', m).onchange = async e => { const el = e.target.closest('[data-k]'), b = el && B[+el.closest('[data-i]').dataset.i]; if (!b) return; const k = el.dataset.k;
    if (k === 'on') { b.on = el.checked; return foot(); }
    if (k === 'c') { b.c = b.cand.find(c => c.id === +el.value) || null; b.on = okRow(b) && !!b.c && TXM.auto({ ...b, c: { ...b.c, sure: true } }, B.filter(x => x !== b)); return draw(); }
    b[k] = el.value.trim(); b.on = false; try { await find([b]); } catch (x) { return; } b.on = TXM.auto(b, B); draw(); };
  $('#tma', m).onclick = () => { B.push({ number: '', date: '', name: '', pin: '', total: 0, hand: 1, cand: [], c: null, on: false }); draw(); $$('[data-k=number]', m).pop().focus(); };
  $('#tmf', m).onchange = async e => { const F = [...e.target.files]; e.target.value = ''; if (!F.length) return; const N = [], bad = []; let skip = 0;
    for (let i = 0; i < F.length; i++) { st(`Reading ${i + 1} of ${F.length}: ${F[i].name}`); try { const r = await txmRead(F[i]); N.push(...r.out); skip += r.pages - r.out.length; if (!r.out.length) bad.push(F[i].name); } catch (x) { bad.push(F[i].name); } if (!m.isConnected) return; }
    const old = B.length; B = TXM.uniq([...B, ...N]); const add = B.slice(old);
    try { st('Finding the customers…'); await find(add); } catch (x) { B = B.slice(0, old); draw(); return st('The customers could not be searched. Please try again.'); }
    B.sort((a, b) => acNat(a.number, b.number)); B.forEach(b => { b.on = okRow(b) && TXM.auto(b, B); });
    st(`${acPl(B.length, 'bill')} in the list, ${B.filter(b => b.on).length} ticked.${bad.length ? ` No bill could be read in: ${bad.join(', ')}.` : skip ? ` ${acPl(skip, 'page')} had no bill.` : ''}`); draw(); };
  $('#tmx', m).onclick = () => m.remove();
  $('#tmg', m).onclick = async () => { const T = B.filter(b => b.on), g = $('#tmg', m); g.disabled = true; let r;
    try { r = await api('acc', 'tax_match_save', { rows: T.map(b => ({ customer_id: b.c.id, number: b.number })) }); } catch (x) { return foot(); }
    r.rows.forEach((x, i) => { const b = T[i]; b.on = false; if (x.ok) { b.c.now = b.number; b.used = ''; } else b.used = x.used || b.used; });
    const ok = r.rows.filter(x => x.ok).length, no = r.rows.filter(x => !x.ok); draw();
    st(`${acPl(ok, 'bill number')} saved.${no.length ? ' Not saved: ' + no.map(x => x.error).join('; ') + '.' : ''} The next new tax bill will get ${r.next}.`); done();
    for (const x of r.rows) if (x.bill && canR('files') && canR('customers')) await acTaxPdf({ customer_id: x.customer_id, file_id: 0 }); /* the copy in Documents, with the new number */ };
}
const acNat = (a, b) => String(a).localeCompare(String(b), 'en', { numeric: true, sensitivity: 'base' });
