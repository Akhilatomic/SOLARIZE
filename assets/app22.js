// Quotation maker screen (#/quotes/new, and quotations saved with the maker): template bar, tabs (customer, one per item
// category, price & loan), live A4 preview, save and PDF. Needs QM (app20.js) and qmLines / qmPagesHtml / qmMount /
// qmDownloadPdf (app21.js). UI classes start with .qm (assets/quote.css). Every value shown in HTML goes through esc().
const QMK = { boot: null, doc: null, tab: 'customer', dirty: false, id: null, status: 'Draft', cust: {}, tpl: '', hash: '', cs: [], ls: [], over: [], stale: true, busy: false, pdf: false, touched: false, snapOld: false, picking: false, t: 0, sign: null, signing: false, signP: null };
const QMK_TPL = ['items', 'price', 'kseb_sep', 'addstr_inc', 'addstr_cost', 'subsidy', 'loan', 'title', 'project', 'pill', 'kseb', 'pay', 'terms', 'delivery'];
const QMK_ST = ['Draft', 'Sent', 'Accepted', 'Rejected'];
const qmkCopy = o => o == null ? o : JSON.parse(JSON.stringify(o));
const qmkObj = v => v && typeof v === 'object' && !Array.isArray(v) ? v : {};
const qmkProd = id => QMK.boot.products.find(p => p.id == id);
const qmkLabel = p => p ? p.label || p.name || '' : '';
const qmkCats = () => QMK.boot.cats;
const qmkIsCat = k => qmkCats().some(c => c[0] === k);
const qmkTplById = id => QMK.boot.templates.find(t => t.id == id);
const qmkNum = v => { const n = parseFloat(String(v == null ? '' : v).replace(/[^\d.]/g, '')); return isFinite(n) ? n : 0; };
const qmkOn = () => !!$('#qmk');
const qmkWide = () => matchMedia('(min-width:1100px)').matches;
const qmkBlank = () => ({ items: {}, price: 0, kseb_sep: false, addstr_inc: false, addstr_cost: 0, subsidy: null, loan: false, seal: false, cover: false, title: '', project: '', pill: '', kseb: null, pay: null, terms: null, delivery: null });
const qmkGet = (o, path) => path.split('.').reduce((v, k) => v == null ? '' : v[k], o);
const qmkSet = (o, path, v) => { const ks = path.split('.'), last = ks.pop(); ks.reduce((x, k) => (x[k] = qmkObj(x[k])), o)[last] = v; };
/* run an async handler; API errors were already shown by api(), anything else becomes a red toast */
const qmkTry = fn => async (...a) => { try { return await fn(...a); } catch (e) { if (!e || !e.error) { console.error(e); toast((e && e.message) || String(e), true); } } };

/* the doc's shape, whatever JSON round trips did to it (PHP turns {} into []) */
function qmkNorm(d) {
  d.items = qmkObj(d.items);
  Object.keys(d.items).forEach(c => {
    const ls = Array.isArray(d.items[c]) ? d.items[c].filter(x => x && typeof x === 'object') : [];
    ls.forEach(x => { x.over = qmkObj(x.over); if (x.custom) x.custom = Object.assign({ name: '', line: '', details: '', unit: 'no', picture: '', brands: [] }, qmkObj(x.custom)); });
    if (ls.length) d.items[c] = ls; else delete d.items[c];
  });
  qmkFixItems(d);
  d.customer = Object.assign({ name: '', address: '', consumer_no: '', email: '', mobile: '' }, qmkObj(d.customer));
  d.sales = Object.assign({ name: '', phone: '', email: '' }, qmkObj(d.sales));
  return d;
}
/* the elevated GI structure is our supply (owner, 2026-11-25: "remove this from customer scope"): a quotation or template saved while it was
   an Additional structure line gets it under Mounting structure, in place of the concrete-roof structure; its snapshot follows (QM.fixLines) */
function qmkFixItems(d) {
  const by = {}; (((typeof QMK !== 'undefined' && QMK.boot) || {}).products || []).forEach(p => { by[p.id] = p; });
  const el = it => !it.custom && by[it.pid] && by[it.pid].cat === 'structure' && QM.isSheetStr(by[it.pid]), moved = [];
  QM.SCOPE.forEach(c => { const ls = d.items[c]; if (!ls) return; moved.push(...ls.filter(el)); const keep = ls.filter(x => !el(x)); if (keep.length) d.items[c] = keep; else delete d.items[c]; });
  if (moved.length) {
    const st = (d.items.structure || []).filter(x => x.custom || el(x));
    moved.forEach(m => { if (!st.some(s => !s.custom && s.pid == m.pid)) st.push(m); });
    d.items.structure = st;
  }
  if (d.snap && typeof d.snap === 'object') d.snap = QM.fixLines(d.snap);
}
/* new quotation: the default product of each category (optimisers only when the default inverter needs them) */
function qmkDefaults() {
  const P = QMK.boot.products, def = c => P.find(p => p.cat === c && p.is_default && !p.hidden), inv = def('inverter'), items = {};
  qmkCats().forEach(([c]) => { const p = def(c); if (p && (c !== 'optimiser' || (inv && inv.needs_opt))) items[c] = [{ pid: p.id, qty: p.qty, qty_note: '', over: {} }]; });
  return items;
}
/* the settings this quotation prints with (subsidy rates inside): frozen with a saved quotation's snapshot, else the live ones */
const qmkSt = () => QM.effectiveSettings(QMK.doc, QMK.boot.settings, S.subsidy_rates);
const qmkSettings = () => { const st = qmkSt(); return QMK.doc.pill ? Object.assign({}, st, { pill: QMK.doc.pill }) : st; };
/* the printed lines (saved snapshot until items are edited) and the figures; the same lines go to QM.calc and qmPagesHtml */
function qmkCalc() { const lines = qmLines(QMK.doc, QMK.boot.products), st = qmkSt(); return { lines, calc: QM.calc(QMK.doc, lines, st, st.subsidy_rates) }; }
/* a saved snapshot whose products or settings differ from today's (the item tabs say so) */
function qmkSnapOld() {
  const d = QMK.doc, snap = d.snap, boot = QMK.boot;
  if (!(snap && typeof snap === 'object' && Object.keys(snap).length)) return false;
  if (JSON.stringify(snap) !== JSON.stringify(QM.resolve(d, boot.products))) return true;
  const ss = d.snap_settings;
  return QM.frozen(d) && JSON.stringify(QM.snapSettings(ss, ss.subsidy_rates)) !== JSON.stringify(QM.snapSettings(boot.settings, S.subsidy_rates));
}
const qmkPrintDoc = () => Object.assign({}, QMK.doc, { number: QMK.doc.number || QMK.boot.next_number });
/* the content as last loaded or saved (QMK.base, with QMK.baseStatus): a signed quotation whose content is the same is not sent again on Save */
const qmkBase = () => JSON.stringify([Object.assign({}, QMK.doc, { number: undefined }), QMK.cust.customer_id || null, QMK.cust.lead_id || null]);
const qmkMainProd = c => (QMK.doc.items[c] || []).map(x => !x.custom && qmkProd(x.pid)).find(Boolean);
const qmkPanels = () => (QMK.doc.items.panels || []).reduce((s, x) => s + (+(x.qty != null ? x.qty : (qmkProd(x.pid) || {}).qty) || 0), 0);

async function pgQuoteMaker(id, q) {
  const nav = ROUTE_N;
  const [boot, cs, ls, row] = await Promise.all([api('qm', 'boot'), canR('customers') ? list('customers') : [], canR('leads') ? list('leads') : [],
    id && !q ? api('quotes', 'get', undefined, '&id=' + id) : (q || null)]);
  if (nav !== ROUTE_N) return;
  Object.assign(QMK, { boot, cs, ls, id: id || null, dirty: false, touched: false, over: [], stale: true, busy: false, pdf: false, hash: location.hash, tab: 'customer', status: 'Draft', cust: {}, tpl: '', snapOld: false, picking: false,
    sign: (row && row.sign) || null, signing: false, signP: null }); /* sign: the signed-quotation state (app52.js) */
  const st = boot.settings, co = st.company || {};
  if (row) {
    let d = {}; try { d = JSON.parse(row.doc || '{}') || {}; } catch (e) { }
    QMK.doc = qmkNorm(Object.assign(qmkBlank(), qmkObj(d), { number: row.number || d.number || '', date: d.date || row.date || today() }));
    QMK.status = row.status || 'Draft';
    QMK.cust = { customer_id: row.customer_id || null, lead_id: row.lead_id || null };
    QMK.tpl = qmkTplById(d.template_id) ? d.template_id : '';
    QMK.snapOld = qmkSnapOld();
  } else {
    QMK.doc = qmkNorm(Object.assign(qmkBlank(), { items: qmkDefaults(), template_id: null, number: '', date: today(), valid_days: st.valid_days,
      sales: { name: ME.name || '', phone: co.phone || '', email: co.email || '' } }));
    let pre = null; try { pre = JSON.parse(sessionStorage.lead2quote || 'null'); } catch (e) { } sessionStorage.removeItem('lead2quote');
    if (pre) {
      const c = pre.customer_id && cs.find(x => x.id == pre.customer_id), l = pre.lead_id && ls.find(x => x.id == pre.lead_id);
      if (c) qmkWhoFill(c, 'customer'); else if (l) qmkWhoFill(l, 'lead'); else QMK.doc.customer.name = pre.name || '';
      QMK.cust = { customer_id: +pre.customer_id || null, lead_id: +pre.lead_id || null };
    }
  }
  QMK.base = qmkBase(); QMK.baseStatus = QMK.status;
  const main = $('#main'); main.classList.add('qm-wide');
  main.innerHTML = qmkShell();
  const root = $('#qmk');
  root.addEventListener('input', qmkOnInput); root.addEventListener('change', qmkOnChange); root.addEventListener('click', qmkOnClick);
  root.addEventListener('focusout', qmkOnBlur); root.addEventListener('keydown', qmkOnKey);
  root.addEventListener('focusin', e => { const s = e.target.closest('[data-pv]'); if (s && s !== QMK.pvSec) { QMK.pvSec = s; qmkPvShow($('#qmpages ' + s.dataset.pv)); } });
  $('#qmpvsc').addEventListener('scroll', qmkPno, { passive: true });
  qmkTplSel(); qmkHead(); qmkTab(QMK.tab); /* qmkTab draws the preview when it is on screen */
}

function qmkShell() {
  const w = canW('quotes'), gear = QMK.boot.admin && typeof qmOpenSettings === 'function';
  return `<div id="qmk" class="qmk"><div class="qm-head"><h2 id="qmh"></h2><span id="qmstate" class="qm-state"></span><span id="qmsign" class="qsg-h"></span></div>
   <div class="qm-bar card"><div class="qm-tplw"><i class="i i-file"></i><select id="qmtpl" aria-label="Template"></select></div>
    ${w ? `<button type="button" class="btn sec sm" id="qmtnew" title="Keep these components, price and texts as a template for later quotations"><i class="i i-plus"></i><span class="qm-wl">Save as new template</span><span class="qm-nl">New template</span></button>
    <button type="button" class="btn sec sm" id="qmtupd"><i class="i i-refresh"></i> Update template</button>
    <button type="button" class="btn sec sm qm-ibtn" id="qmtdel" aria-label="Delete template"><i class="i i-trash"></i></button>` : ''}
    <span class="sp"></span><select id="qmst" class="qm-st" aria-label="Status" ${w ? '' : 'disabled'}>${QMK_ST.map(s => `<option ${s === QMK.status ? 'selected' : ''}>${s}</option>`).join('')}</select>
    ${w ? '<button type="button" class="btn" id="qmsave" title="Save (Ctrl+S)">Save</button>' : ''}<button type="button" class="btn sec" id="qmpdf"><i class="i i-download"></i><span class="qm-wl">Download </span>PDF</button><button type="button" class="btn sec" id="qmwa" title="Share on WhatsApp with the quotation details"><i class="i i-whatsapp"></i><span class="qm-wl"> WhatsApp</span></button>
    <button type="button" class="btn sec qm-ibtn" id="qmmore" aria-label="More" title="More" hidden><i class="i i-dots"></i></button>
    ${gear ? '<button type="button" class="btn sec qm-ibtn" id="qmgear" aria-label="Products and rates" title="Products & rates, quotation settings"><i class="i i-gear"></i></button>' : ''}</div>
   <div class="qm-split"><div class="qm-left"><div class="qm-tabs" id="qmtabs" role="tablist"></div><div class="qm-ed" id="qmed"></div></div>
    <div class="qm-pv" id="qmpv"><div class="qm-pvh"><b>Preview</b><span id="qmpno" class="mut"></span><span class="sp"></span>
     <button type="button" class="qm-ib" id="qmpp" aria-label="Previous page" title="Previous page"><i class="i i-chev qm-flip"></i></button><button type="button" class="qm-ib" id="qmpn" aria-label="Next page" title="Next page"><i class="i i-chev"></i></button></div>
     <div class="qm-warn" id="qmwarn" hidden></div><div class="qm-pvsc" id="qmpvsc"><div class="qm-pvs" id="qmpvs"><div class="qm-pages" id="qmpages"></div></div></div></div></div></div>`;
}

/* ---- header, template bar ---- */
function qmkHead() {
  const h = $('#qmh'), s = $('#qmstate'); if (!h) return;
  h.textContent = QMK.id ? 'Quotation ' + (QMK.doc.number || '') : 'New quotation';
  s.textContent = QMK.dirty ? 'Unsaved changes' : QMK.id ? 'Saved' : 'Not saved yet';
  s.classList.toggle('qm-dirty', QMK.dirty);
  $('#qmmore').hidden = !QMK.id;
  qsMakerHead(); /* the signature badge and buttons (app52.js) */
}
function qmkTplSel() {
  const sel = $('#qmtpl'), groups = {};
  QMK.boot.templates.forEach(t => { const m = /^\s*(\d+(?:\.\d+)?)\s*kW\b/i.exec(t.name), g = m ? m[1] + ' kW' : 'Other'; (groups[g] = groups[g] || []).push(t); });
  const keys = Object.keys(groups).sort((a, b) => (parseFloat(a) || 1e9) - (parseFloat(b) || 1e9));
  sel.innerHTML = `<option value="">${QMK.boot.templates.length ? 'Choose a template…' : 'No templates yet'}</option>` + keys.map(k => `<optgroup label="${esc(k === 'Other' ? 'Other templates' : k + ' plants')}">`
    + groups[k].map(t => `<option value="${t.id}">${esc(t.name)}${t.created_name ? ' · ' + esc(t.created_name) : ''}</option>`).join('') + '</optgroup>').join('');
  sel.value = QMK.tpl ? String(QMK.tpl) : '';
  qmkTplBtns();
}
function qmkTplBtns() {
  const t = qmkTplById(QMK.tpl), own = !!t && (!!QMK.boot.admin || (t.created_by != null && t.created_by == ME.id));
  const tip = !t ? 'Choose a template first' : own ? '' : 'Only the person who made this template or an admin can change it';
  const u = $('#qmtupd'), d = $('#qmtdel');
  if (u) { u.disabled = !own; u.title = tip || `Save the current components, price and texts into “${t.name}”`; }
  if (d) { d.disabled = !own; d.title = tip || `Delete the template “${t.name}”`; }
}
const qmkTplData = () => { const d = QMK.doc, b = qmkBlank(), o = {}; QMK_TPL.forEach(k => { o[k] = qmkCopy(d[k] === undefined ? b[k] : d[k]); }); return o; };
async function qmkUseTpl(id) {
  const t = qmkTplById(id), sel = $('#qmtpl');
  if (!t) { QMK.tpl = ''; qmkTplBtns(); return; }
  if ((QMK.touched || QMK.id) && !await ask(`Use the template “${t.name}”?\n\nIts components, price and texts replace the ones on this quotation. The customer and quote details stay.`)) { sel.value = QMK.tpl ? String(QMK.tpl) : ''; return; }
  const d = QMK.doc, data = qmkObj(qmkCopy(t.data)), next = qmkBlank();
  QMK_TPL.forEach(k => { if (data[k] !== undefined) next[k] = data[k]; });
  QMK.doc = qmkNorm(Object.assign(next, { template_id: t.id, customer: d.customer, number: d.number, date: d.date, valid_days: d.valid_days, sales: d.sales, seal: !!d.seal, cover: d.cover || false }));
  QMK.tpl = t.id; QMK.snapOld = false;
  qmkChanged(false, true); QMK.touched = false;
  qmkTplBtns(); qmkTab(QMK.tab);
}
const qmkTplNew = qmkTry(async () => {
  const t = qmkTplById(QMK.tpl), { calc } = qmkCalc();
  const name = (await askText('Name for the new template. Everyone who makes quotations will see it.', t ? t.name + ' (copy)' : calc.title.replace(/\s*Quotation$/, '')) || '').trim();
  if (!name) return;
  const data = qmkTplData(), r = await api('qm', 'tpl_save', { name, data });
  QMK.boot.templates.push({ id: r.id, name, data, created_by: ME.id, created_name: ME.name, updated: '' });
  QMK.tpl = r.id; QMK.doc.template_id = r.id; qmkTplSel(); toast(`Template “${name}” saved`);
});
const qmkTplUpd = qmkTry(async () => {
  const t = qmkTplById(QMK.tpl); if (!t) return;
  if (!await ask(`Update the template “${t.name}”?\n\nIt will hold this quotation's components, price and texts (not the customer).`)) return;
  const data = qmkTplData(); await api('qm', 'tpl_save', { id: t.id, name: t.name, data });
  t.data = data; toast(`Template “${t.name}” updated`);
});
const qmkTplDel = qmkTry(async () => {
  const t = qmkTplById(QMK.tpl); if (!t) return;
  if (!await ask(`Delete the template “${t.name}”?\n\nIt goes to the Recycle bin. Quotations already made from it do not change.`)) return;
  await api('qm', 'tpl_delete', { id: t.id });
  QMK.boot.templates = QMK.boot.templates.filter(x => x.id !== t.id); QMK.tpl = ''; QMK.doc.template_id = null; qmkTplSel(); toast(`Template “${t.name}” deleted`);
});

/* ---- tabs ---- */
function qmkTabList() {
  const inv = qmkMainProd('inverter'), opt = (inv && inv.needs_opt) || (QMK.doc.items.optimiser || []).length;
  return [['preview', 'Preview'], ['customer', 'Customer']].concat(qmkCats().filter(c => c[0] !== 'optimiser' || opt), [['price', 'Price & loan']]);
}
const qmkWarn = k => k === 'customer' ? !(QMK.cust.customer_id || QMK.cust.lead_id) : k === 'price' ? !(+QMK.doc.price > 0) : false;
function qmkTabs() {
  const box = $('#qmtabs'), x = box.scrollLeft;
  box.innerHTML = qmkTabList().map(([k, l]) => { const n = (QMK.doc.items[k] || []).length, cls = [k === QMK.tab && 'on', k === 'preview' && 'qm-tpv', qmkIsCat(k) && !n && 'qm-te', qmkWarn(k) && 'qm-tw'].filter(Boolean).join(' ');
    return `<button type="button" role="tab" data-qt="${k}" class="${cls}" aria-selected="${k === QMK.tab}">${k === 'preview' ? '<i class="i i-eye"></i>' : ''}${esc(l)}${n > 1 ? `<small>${n}</small>` : ''}</button>`; }).join('');
  box.scrollLeft = x;
}
function qmkTab(t) {
  const tl = qmkTabList();
  if (!tl.some(x => x[0] === t)) t = t === 'optimiser' ? 'inverter' : 'customer';
  if (t === 'preview' && qmkWide()) t = 'customer';
  if (t !== 'customer') QMK.picking = false;
  const moved = QMK.tab !== t;
  QMK.tab = t; qmkTabs();
  $('#qmk').classList.toggle('qm-onpv', t === 'preview');
  if (t !== 'preview') {
    $('#qmed').innerHTML = (t === 'customer' ? qmkEdCustomer() : t === 'price' ? qmkEdPrice() : qmkEdItems(t)) + qmkEdNav();
    if (qmkIsCat(t)) qmkLineInfo(t);
  }
  const strip = $('#qmtabs'), b = $(`#qmtabs [data-qt="${t}"]`), r = strip.getBoundingClientRect();
  if (b && t !== 'preview' && strip.scrollWidth > strip.clientWidth) strip.scrollLeft = b.offsetLeft - strip.clientWidth / 2 + b.offsetWidth / 2;
  if (moved && r.top < 60) window.scrollTo({ top: scrollY + r.top - 72 }); /* only on a real tab change: a same-tab redraw keeps the scroll */
  if (QMK.stale && qmkPvVisible()) qmkRender(); else if (moved) qmkPvTo(t);
}
/* wide screens: the preview follows the tab (customer -> cover, price -> price box, an item tab -> its row) */
function qmkPvTo(t) {
  let el = null;
  if (qmkIsCat(t)) {
    const { lines, calc } = qmkCalc(), cats = qpCats(lines), rows = $$('#qmpages .qp-items tbody tr'); let n = 0;
    for (const c of cats) { if (c === t) break; n += (lines[c] || []).length; }
    el = (lines[t] || []).length && cats.indexOf(t) >= 0 ? rows[n] : $('#qmpages .qp-items');
    if (QM.SCOPE.indexOf(t) >= 0) el = $('#qmpages .qp-scope') /* its own box, customer scope or included */ || $('#qmpages .qp-items');
  } else el = t === 'price' ? $('#qmpages .qp-price') : $('#qmpages .qp');
  qmkPvShow(el);
}
function qmkPvShow(el) {
  const sc = $('#qmpvsc'); if (!el || !sc || !qmkWide() || sc.scrollHeight <= sc.clientHeight + 2) return;
  const r = el.getBoundingClientRect(), sr = sc.getBoundingClientRect();
  sc.scrollTo({ top: Math.max(0, sc.scrollTop + r.top - sr.top - (el.classList.contains('qp') ? 12 : sr.height / 3)) });
}
function qmkEdNav() {
  const tl = qmkTabList().filter(x => x[0] !== 'preview'), i = tl.findIndex(x => x[0] === QMK.tab), p = tl[i - 1], n = tl[i + 1];
  return `<div class="qm-nav">${p ? `<button type="button" class="btn sec" data-a="go" data-k="${p[0]}">← ${esc(p[1])}</button>` : '<span></span>'}${n ? `<button type="button" class="btn sec" data-a="go" data-k="${n[0]}">${esc(n[1])} →</button>` : ''}</div>`;
}

/* ---- customer tab ---- */
function qmkWhoFill(r, type) {
  const c = QMK.doc.customer;
  Object.assign(c, { name: r.name || '', address: r.address || (type === 'customer' ? r.district : r.city) || '', consumer_no: type === 'customer' ? r.consumer_no || '' : '', email: r.email || '', mobile: r.phone || '' });
  QMK.cust = type === 'customer' ? { customer_id: r.id, lead_id: null } : { customer_id: r.customer_id || null, lead_id: r.id };
}
function qmkWhoHtml() {
  const c = QMK.cust, r = c.customer_id ? QMK.cs.find(x => x.id == c.customer_id) : c.lead_id ? QMK.ls.find(x => x.id == c.lead_id) : null;
  const name = (r && r.name) || QMK.doc.customer.name || 'Chosen contact';
  return `<div class="qm-who"><span class="qm-av">${esc(name.trim().charAt(0).toUpperCase() || '?')}</span><div><b>${esc(name)}</b><small>${c.customer_id ? 'Customer' : 'Lead'}${r && r.phone ? ' · ' + esc(r.phone) : ''}</small></div>
    ${QMK.picking ? '' : '<button type="button" class="btn sec sm" data-a="whoc">Change</button>'}</div>`;
}
/* Quotation heading: the title bar, its tag and the project line, filled with the default text so it can be edited from there.
   Text equal to the default (or emptied) stays automatic, so it follows the plant size when the components change. */
const QMK_HEAD = [['title', 'Title'], ['pill', 'Tag on the title bar'], ['project', 'Project (in the customer details)']];
function qmkHeadDefaults() {
  const d = QMK.doc, st = qmkSt(), { lines } = qmkCalc(), auto = QM.calc(Object.assign({}, d, { title: '', project: '' }), lines, st, st.subsidy_rates);
  return { title: auto.title, pill: st.pill || '', project: auto.project };
}
const qmkHeadCustom = (k, def) => { const v = QMK.doc[k]; return v != null && v !== '' && v !== def; };
const qmkHeadHint = (k, def) => qmkHeadCustom(k, def) ? `Changed for this quotation · default: “${esc(def)}” <button type="button" class="btn sec sm" data-a="hreset" data-k="${k}">Reset to default</button>` : 'Default text — edit it to change it for this quotation only.';
function qmkEdHead() {
  const D = qmkHeadDefaults();
  return `<section class="qm-sec" data-pv=".qp-title"><h3>Quotation heading</h3><div class="two">${QMK_HEAD.map(([k, l]) => `<div class="full"><label for="qmh_${k}">${esc(l)}</label>
    <input id="qmh_${k}" data-h="${k}" maxlength="${k === 'pill' ? 60 : 120}" value="${esc(qmkHeadCustom(k, D[k]) ? QMK.doc[k] : D[k])}"><small class="qm-hint" id="qmhh_${k}">${qmkHeadHint(k, D[k])}</small></div>`).join('')}</div></section>`;
}
/* Cover page menu (owner, 2026-11-25: "create a menu to select cover page"): a card with a thumbnail per cover in QM.COVERS, plus
   "No cover page" (the default). A tap chooses it (doc.cover) and the preview goes to page 1. */
function qmkEdCovers() {
  const cur = (QM.coverOf(QMK.doc) || {}).k || '', { lines } = qmkCalc();
  const off = c => !!c && !QM.coverOk(c, lines), need = c => ((QM.NEED || {})[c.need] || {}).text || 'Not for this quotation';
  const card = (k, img, name, sub, no) => `<button type="button" class="qm-cv${cur === k ? ' on' : ''}${no ? ' qm-cv-off' : ''}" data-a="cov" data-k="${esc(k)}" aria-pressed="${cur === k}"${no && cur !== k ? ' disabled' : ''}>`
    + `<span class="qm-cvp${img ? '' : ' qm-cvn'}">${img ? `<img src="${esc(img)}" alt="" loading="lazy">` : '<i class="i i-x"></i>'}</span>`
    + `<b>${esc(name)}</b><small>${esc(sub)}</small><span class="qm-ck"><i class="i i-check"></i></span></button>`;
  return `<section class="qm-sec" data-pv=".qp"><h3>Cover page</h3><div class="qm-cvs" role="group" aria-label="Cover page">`
    + card('', '', 'No cover page', 'Start with the details page') + QM.COVERS.map(c => card(c.k, QM.coverPic(c, lines, 'thumb'), c.name, off(c) ? need(c) : c.sub, off(c))).join('')
    + '</div>' + (off(QM.coverOf(QMK.doc)) ? `<p class="qm-snap"><i class="i i-alert"></i><span>The ${esc(QM.coverOf(QMK.doc).name)} cover is not printed on this quotation: ${esc(need(QM.coverOf(QMK.doc)).replace(/^./, x => x.toLowerCase()))}. Change the quotation to match, or choose another cover.</span></p>` : '')
    + '<p class="qm-hint">A picture page before page 1, with the customer and quote details filled in.</p></section>';
}
function qmkEdCustomer() {
  const d = QMK.doc, co = qmkSt().company || {}, so = qmkSt().signoff || {}, has = QMK.cust.customer_id || QMK.cust.lead_id, pick = !has || QMK.picking;
  const f = (k, l, o = {}) => `<div class="${o.full ? 'full' : ''}"><label>${esc(l)}</label>${o.ta ? `<textarea rows="2" data-f="${k}">${esc(qmkGet(d, k))}</textarea>`
    : `<input data-f="${k}" type="${o.t || 'text'}" value="${esc(qmkGet(d, k))}"${o.ph ? ` placeholder="${esc(o.ph)}"` : ''}${o.t === 'number' ? ' min="1" step="1"' : ''}>`}</div>`;
  return `${qmkEdCovers()}${qmkEdHead()}<section class="qm-sec"><h3>Customer</h3>${has ? qmkWhoHtml() : ''}
    ${pick ? `<div class="qm-find"><i class="i i-search"></i><input id="qmcq" placeholder="Search customers and leads by name or phone" autocomplete="off" aria-label="Search customers and leads">${has ? '<button type="button" class="btn sec sm" data-a="whox">Cancel</button>' : ''}<div class="qm-res" id="qmres"></div></div>` : ''}
    <div class="two">${f('customer.name', 'Name')}${f('customer.mobile', 'Mobile')}${f('customer.email', 'Email')}${f('customer.consumer_no', 'Consumer number')}${f('customer.address', 'Address', { full: 1, ta: 1 })}</div>
    <p class="qm-hint">Changes here only change this quotation, not the customer record.</p></section>
   <section class="qm-sec"><h3>Quote details</h3><div class="two">
    <div><label>Quote number</label><input value="${esc(d.number || QMK.boot.next_number)}" readonly>${d.number ? '' : '<small class="qm-hint">The next free number, given when you save</small>'}</div>
    ${f('date', 'Date', { t: 'date' })}${f('valid_days', 'Valid for (days)', { t: 'number' })}${f('sales.name', 'Sales / engineer')}${f('sales.phone', 'Phone', { ph: co.phone })}${f('sales.email', 'Email', { ph: co.email })}</div>
    ${QMK.boot.admin ? `<label class="qm-sw"><input type="checkbox" id="qmseal" ${d.seal ? 'checked' : ''}${so.sign || so.seal || d.seal ? '' : ' disabled'}><span>Add the company seal and signature (on the first page, over “authorised signatory”)</span></label>
    ${so.sign || so.seal ? '' : '<p class="qm-hint">Upload the seal and signature first: gear button › Quotation settings › Seal and signature.</p>'}` : ''}</section>`; /* seal and signature: admin only (the server sends nobody else the pictures) */
}
function qmkFind(qs) {
  const box = $('#qmres'); if (!box) return;
  const t = qs.trim().toLowerCase(), dg = t.replace(/\D/g, '');
  if (!t) { box.innerHTML = ''; return; }
  const all = QMK.cs.map(c => ['customer', c]).concat(QMK.ls.filter(l => !l.customer_id).map(l => ['lead', l]));
  const hit = all.filter(([, r]) => String(r.name || '').toLowerCase().includes(t) || (dg.length >= 3 && String(r.phone || '').replace(/\D/g, '').includes(dg))).slice(0, 8);
  box.innerHTML = hit.map(([ty, r]) => `<button type="button" data-a="who" data-k="${ty}|${r.id}"><b>${esc(r.name)}</b>${pill(ty === 'lead' ? 'Lead' : 'Customer', ty === 'lead' ? 'b' : 'g')}<small>${esc([r.phone, r.district || r.city].filter(Boolean).join(' · '))}</small></button>`).join('')
    || '<p class="qm-none">No customer or lead matches. Add them under Customers or Leads first.</p>';
}

/* ---- item tabs ---- */
const qmkWar = p => (p.warranty || []).map(w => `${w.years} ${String(w.years) === '1' ? 'yr' : 'yrs'} ${w.label || ''}`.trim()).join(' · ');
function qmkEdItems(c) {
  const d = QMK.doc, its = d.items[c] || [], fin = !!QMK.boot.finance, main = its.find(x => !x.custom), scope = QM.SCOPE.indexOf(c) >= 0;
  const chosen = its.filter(x => !x.custom).map(x => +x.pid), name = (qmkCats().find(x => x[0] === c) || [c, c])[1];
  const prods = QMK.boot.products.filter(p => p.cat === c && (!p.hidden || chosen.includes(p.id)));
  const card = p => { const u = qmImgUrl(p.picture), w = qmkWar(p);
    const on = scope ? chosen.includes(p.id) : !!(main && main.pid == p.id);
    return `<button type="button" class="qm-card${on ? ' on' : chosen.includes(p.id) ? ' also' : ''}" data-a="pick" data-k="${c}|${p.id}" aria-pressed="${on}">
      <span class="qm-cp">${u ? `<img src="${esc(u)}" alt="" loading="lazy">` : ''}</span><span class="qm-cb"><b>${esc(qmkLabel(p))}</b><span class="qm-cd">${esc(p.details || p.line || '')}</span>
      ${w ? `<span class="qm-cw"><i class="i i-shield"></i>${esc(w)}</span>` : ''}${fin ? (+p.rate ? `<span class="qm-cr">₹${QM.inr(p.rate)} per ${esc(p.unit === 'no' ? 'unit' : p.unit)}</span>` : '<span class="qm-cr qm-nr">No rate yet</span>') : ''}${p.hidden ? pill('Hidden', 'y') : ''}</span>
      <span class="qm-ck"><i class="i i-check"></i></span></button>`; };
  const sl = c === 'structure' ? qmkCalc().lines : null; /* a sheet-roof quotation should carry the sheet-roof (elevated GI) structure: it is our supply */
  const drop = sl && QM.isSheetRoof(sl) && !(sl.structure || []).some(QM.isSheetStr) ? `<p class="qm-snap"><i class="i i-alert"></i><span>This is a sheet-roof quotation (it has Additional structure items). Choose the Elevated GI structure here: the structure is included in our supply. Only the walkway, ladder and sliding door are customer scope.</span></p>` : '';
  const snap = drop + (QMK.snapOld ? `<p class="qm-snap"><i class="i i-alert"></i><span>The preview shows this quotation exactly as it was saved. Products or quotation settings have changed since; changing any item switches the whole quotation to today’s products and settings.</span></p>` : '');
  const add = `<button type="button" class="btn sec sm qm-add" data-a="add" data-k="${c}"><i class="i i-plus"></i> Add another component</button>`;
  const inc = scope && !!d.addstr_inc;
  /* customer scope or included in the quotation amount (owner, 2026-12-01) — per quotation, like the KSEB charges switch */
  const seg = scope ? `<div class="qm-kseg" role="group" aria-label="Who pays for the ${esc(name)}"><span>Price</span><button type="button" data-a="asinc" data-k="0" aria-pressed="${!inc}">Customer scope (charged extra)</button><button type="button" data-a="asinc" data-k="1" aria-pressed="${inc}">Included in the quotation amount</button></div>` : '';
  const tip = inc ? 'Included in the quotation amount: these items print in their own Additional structure box after the plant items, with the cost below. Tap each item the customer needs; tap again to take it out.'
    : scope ? 'Customer scope: prints in its own “charged extra” box under the items, with no amount, and is not part of the package price. Tap each item the customer needs; tap again to take it out.'
    : its.length ? 'Tap a product to use it instead.' : 'Tap a product to add it to this quote.';
  return `<section class="qm-sec">${snap}<div class="qm-sh"><h3>${esc(name)}</h3>${its.length ? '' : pill('Not in this quote')}</div>
     ${seg}${inc ? qmkAsBox() : ''}${prods.length ? `<p class="qm-hint qm-top0">${tip}</p><div class="qm-cards">${prods.map(card).join('')}</div>` : '<p class="qm-hint qm-top0">There are no products in this category yet.</p>'}${its.length ? '' : add}</section>
   ${its.length ? `<section class="qm-sec"><h3>In this quote</h3>${its.map((it, i) => qmkLineHtml(c, it, i)).join('')}${add}</section>` : ''}`;
}
function qmkLineHtml(c, it, i) {
  const p = it.custom ? null : qmkProd(it.pid), k = `${c}|${i}`, o = it.over || {}, cu = it.custom, pic = qmImgUrl(cu ? cu.picture : p && p.picture);
  const unit = (cu ? cu.unit : p && p.unit) || 'no', qty = it.qty != null ? it.qty : p ? p.qty : 1;
  const inp = (f, l, ph, ta) => `<label>${esc(l)}</label>${ta ? `<textarea rows="3" data-l="${k}|${f}" placeholder="${esc(ph || '')}">${esc(qmkGet(it, f))}</textarea>` : `<input data-l="${k}|${f}" value="${esc(qmkGet(it, f))}" placeholder="${esc(ph || '')}">`}`;
  const words = cu ? `<div class="qm-wf">${inp('custom.name', 'Item name (printed)', 'e.g. Monitoring kit')}${inp('custom.line', 'Plain sentence', 'What it does, in one sentence')}${inp('custom.details', 'Details', 'Make, size, warranty…', 1)}${inp('custom.unit', 'Unit', 'no')}</div>`
    : p ? `<details class="qm-wd"${o.name || o.line || o.details ? ' open' : ''}><summary><i class="i i-pencil"></i>Change wording for this quote</summary><div class="qm-wf">${inp('over.name', 'Item name', p.name)}${inp('over.line', 'Plain sentence', p.line)}${inp('over.details', 'Details', p.details, 1)}<p class="qm-hint">An empty box prints the product’s own words (shown in grey).</p></div></details>` : '';
  return `<div class="qm-line"><div class="qm-lh"><span class="qm-th">${pic ? `<img src="${esc(pic)}" alt="">` : '<i class="i i-pencil"></i>'}</span>
     <div class="qm-lt"><b>${esc(cu ? cu.name || 'Your own line' : p ? qmkLabel(p) : 'Product no longer in the list')}</b><small>${cu ? 'Your own line' : p ? 'Prints as “' + esc(o.name || p.name) + '”' : ''}</small></div>
     <button type="button" class="qm-x" data-a="rm" data-k="${k}" title="Remove from this quote" aria-label="Remove from this quote"><i class="i i-trash"></i></button></div>
    <div class="qm-lq"><div class="qm-step"><button type="button" data-a="dq" data-k="${k}|-1" aria-label="Fewer">−</button><input type="number" min="0" step="any" inputmode="decimal" data-l="${k}|qty" value="${esc(qty)}" aria-label="Quantity"><button type="button" data-a="dq" data-k="${k}|1" aria-label="More">+</button></div>
     <span class="qm-unit">${esc(unit)}</span><input class="qm-note" data-l="${k}|qty_note" value="${esc(it.qty_note || '')}" aria-label="Note under the quantity"><span class="qm-prn" data-pr="${k}"></span></div>${words}</div>`;
}
/* "Prints 4 nos · 2.4+ kWp" under each line, and the automatic note as the note box's placeholder */
function qmkLineInfo(c) {
  const { calc } = qmkCalc();
  (QMK.doc.items[c] || []).forEach((it, i) => {
    const el = $(`[data-pr="${c}|${i}"]`); if (!el) return;
    const one = it2 => (QM.resolve({ items: { [c]: [it2] } }, QMK.boot.products)[c] || [])[0], ln = one(it), auto = one(Object.assign({}, it, { qty_note: '' }));
    if (!ln) { el.textContent = ''; return; }
    const q = QM.qtyText(ln, { dcKwp: calc.dcKwp }), n = $(`[data-l="${c}|${i}|qty_note"]`);
    el.innerHTML = `Prints <b>${esc(q.main)}</b>${q.note ? ' · ' + esc(q.note) : ''}`;
    if (n) { n.placeholder = QM.qtyText(auto, { dcKwp: calc.dcKwp }).note || 'Note under the quantity'; if (document.activeElement !== n) n.value = it.qty_note || ''; }
  });
}
/* choose a product: it replaces the first catalogue line of the category (or is added) */
function qmkPick(c, pid) {
  const d = QMK.doc, its = d.items[c] = d.items[c] || [], p = qmkProd(pid), i = its.findIndex(x => !x.custom);
  if (p && QM.SCOPE.indexOf(c) >= 0) { /* customer scope: a tap adds the item, a second tap takes it out (several can be chosen) */
    const at = its.findIndex(x => !x.custom && x.pid == pid);
    if (at >= 0) its.splice(at, 1); else its.push({ pid: p.id, qty: p.qty, qty_note: '', over: {} });
    if (!its.length) delete d.items[c];
    qmkChanged(true, true); qmkTab(c); return;
  }
  if (!p || its.some(x => !x.custom && x.pid == pid)) return;
  if (i < 0) its.unshift({ pid: p.id, qty: p.qty, qty_note: '', over: {} });
  else { const op = qmkProd(its[i].pid), keep = op && op.unit === p.unit && c !== 'inverter'; its[i] = { pid: p.id, qty: keep ? its[i].qty : p.qty, qty_note: '', over: {} }; }
  if (c === 'inverter') qmkOptSync(p);
  qmkChanged(true, true); qmkTab(c);
}
/* optimisers follow the inverter: added (one per panel) for an inverter that needs them, removed for one that does not */
function qmkOptSync(inv) {
  const d = QMK.doc, has = (d.items.optimiser || []).length, P = QMK.boot.products;
  if (inv.needs_opt && !has) {
    const o = P.find(p => p.cat === 'optimiser' && p.is_default && !p.hidden) || P.find(p => p.cat === 'optimiser' && !p.hidden);
    if (o) { d.items.optimiser = [{ pid: o.id, qty: qmkPanels() || o.qty, qty_note: '', over: {} }]; toast(`Optimisers added: one for each panel (${qmkPanels() || o.qty})`); }
  } else if (!inv.needs_opt && has) { delete d.items.optimiser; toast(`Optimisers removed: ${qmkLabel(inv)} does not use them`); }
}
function qmkQty(c, i, v, input) {
  const d = QMK.doc, it = d.items[c][i], before = qmkPanels();
  it.qty = Math.max(0, Math.round(qmkNum(v) * 100) / 100);
  if (c === 'panels') {
    if (/^\s*\d+(\.\d+)?\+?\s*kWp\s*$/i.test(it.qty_note || '')) it.qty_note = ''; /* a typed kWp note would now be wrong: let it work itself out */
    const o = (d.items.optimiser || []).filter(x => !x.custom);
    if (o.length === 1 && +o[0].qty === before) o[0].qty = qmkPanels();
  }
  if (input && document.activeElement !== input) input.value = it.qty;
  qmkChanged(true, true); qmkLineInfo(c);
}
function qmkAdd(c, btn) {
  const ps = QMK.boot.products.filter(p => p.cat === c && !p.hidden);
  popMenu(btn, ps.map(p => ['p' + p.id, 'plus', esc(qmkLabel(p))]).concat([['own', 'pencil', 'Your own line (type the words)']]), a => {
    const its = QMK.doc.items[c] = QMK.doc.items[c] || [], p = a !== 'own' && qmkProd(a.slice(1));
    its.push(p ? { pid: p.id, qty: p.qty, qty_note: '', over: {} } : { pid: null, qty: 1, qty_note: '', over: {}, custom: { name: '', line: '', details: '', unit: 'no', picture: '', brands: [] } });
    qmkChanged(true, true); qmkTab(c);
    const ls = $$('#qmed .qm-line'), last = ls[ls.length - 1]; if (last) { last.scrollIntoView({ block: 'nearest' }); if (!p) $('[data-l$="|custom.name"]', last).focus(); }
  });
}

/* ---- price & loan tab ---- */
const QMK_LISTS = { kseb: 'KSEB charges (included in the price)', pay: 'Payment schedule', delivery: 'Delivery & installation', terms: 'Terms and conditions' };
function qmkRowsOf(key, calc) {
  const d = QMK.doc, st = qmkSt();
  if (key === 'kseb') return (d.kseb ? (Array.isArray(d.kseb) ? d.kseb : d.kseb.rows || []) : calc.kseb.rows).map(r => ({ label: r.label || '', amount: r.amount }));
  return qmkCopy(d[key] || st[key] || []);
}
function qmkList(key, calc) {
  const own = QMK.doc[key] != null, rows = qmkRowsOf(key, calc), k = (i, f) => `data-r="${key}|${i}|${f}"`;
  const x = i => `<button type="button" class="qm-x" data-a="rrm" data-k="${key}|${i}" title="Remove this line" aria-label="Remove this line"><i class="i i-x"></i></button>`;
  const row = (r, i) => key === 'kseb' ? `<div class="qm-row"><input ${k(i, 'label')} value="${esc(r.label)}" placeholder="Particulars"><div class="qm-rs qm-amt"><span>₹</span><input ${k(i, 'amount')} inputmode="numeric" value="${esc(QM.inr(r.amount))}"></div>${x(i)}</div>`
    : key === 'pay' ? `<div class="qm-row"><input class="qm-pa" ${k(i, 'amt')} value="${esc(r.amt || '')}" placeholder="₹ or %"><textarea rows="2" ${k(i, 'text')} placeholder="When it is paid">${esc(r.text || '')}</textarea>${x(i)}</div>`
    : `<div class="qm-row"><textarea rows="2" ${k(i, '')}>${esc(r)}</textarea>${x(i)}</div>`;
  const std = key === 'kseb' ? 'Automatic from the plant size and Quotation settings' : 'The standard text from Quotation settings';
  const ttl = key === 'kseb' && QMK.doc.kseb_sep ? 'KSEB charges (paid separately)' : QMK_LISTS[key];
  return `<section class="qm-sec" data-list="${key}" data-pv="${{ kseb: '.qp-kc', pay: '.qp-pay', delivery: '.qp-del', terms: '.qp-tc' }[key]}"><div class="qm-sh"><h3>${esc(ttl)}</h3>${own ? `<button type="button" class="btn sec sm" data-a="rstd" data-k="${key}"><i class="i i-undo"></i> Use the standard</button>` : ''}</div>
    <p class="qm-hint qm-top0">${own ? 'Changed for this quotation only.' : esc(std) + '. Editing a line changes it for this quotation only.'}</p>
    ${rows.map(row).join('')}${key === 'kseb' ? `<p class="qm-ktot">Total <b data-qml="kseb">₹${QM.inr(calc.kseb.total)}</b></p>` : ''}
    <button type="button" class="btn sec sm qm-add" data-a="radd" data-k="${key}"><i class="i i-plus"></i> Add a line</button>
    ${key === 'delivery' || key === 'terms' || key === 'pay' ? '<p class="qm-hint">Put **two stars** around words to print them in bold.' + (key === 'terms' ? ' {days} prints the valid-for days.' : '') + '</p>' : ''}</section>`;
}
function qmkSum(c) {
  const p = +QMK.doc.price > 0, auto = c.subsidy === c.subsidyAuto;
  return [[c.plantKw + ' kW', 'Plant size'], [c.dcKwp + ' kWp', `${c.panelCount} × ${c.panelWp} Wp panels`], ['₹' + QM.inr(c.subsidy), auto ? 'Subsidy (automatic)' : 'Subsidy (typed)'], [p ? '₹' + QM.inr(c.net) : '—', 'Cost after subsidy']]
    .map(([b, s]) => `<div><b>${esc(b)}</b><span>${esc(s)}</span></div>`).join('');
}
function qmkGuide(lines) {
  let sum = 0, miss = 0;
  const scope = QM.scopeOf(QMK.doc);
  Object.keys(lines).filter(c => scope.indexOf(c) < 0).forEach(c => (lines[c] || []).forEach(l => { /* customer scope is not in the package price (an included Additional structure is) */ const p = l.pid != null && qmkProd(l.pid), r = p ? +p.rate || 0 : 0; if (!r) miss++; else sum += r * (+l.qty > 0 ? +l.qty : 1); }));
  if (!sum) return `<i class="i i-coin"></i><span>No rates are filled in for these items yet (an admin adds them under Products &amp; rates). Rates are only a guide: the package price is what prints.</span>`;
  return `<i class="i i-coin"></i><span>Items add up to <b>₹${QM.inr(sum)}</b> at your rates${miss ? ` · ${miss} item${miss === 1 ? ' has' : 's have'} no rate yet` : ''}. Only a guide: the package price is what prints.</span>`;
}
/* under the package price: whether the Additional structure items are in it (switch on their tab) */
function qmkScopeHint(lines, calc) {
  const ls = qmkAsNames(lines);
  if (!ls.length) return '';
  if (calc.addstrInc) return `<div class="qm-asp" id="qmasp">${qmkAsPrice(calc, ls)}</div>`;
  return `<p class="qm-hint">Not in this price (customer scope, charged extra): ${esc(ls.join(', '))}. Change it on the Additional structure tab.</p>`;
}
/* Additional structure cost (owner, 2026-12-09): one amount for the included walkway / ladder / door, added ON TOP of the package price
   (QM.addstrCost; calc.addstr, calc.gross). Typed on the Additional structure tab; the Price tab and the printed price box show it. */
const qmkAsNames = lines => [].concat(...QM.SCOPE.map(c => (lines || {})[c] || [])).map(l => l.name).filter(Boolean);
function qmkAsBox() {
  const d = QMK.doc, { calc } = qmkCalc();
  return `<div class="qm-ascost"><label for="qmascost">Additional structure cost</label><div class="qm-rs"><span>₹</span><input id="qmascost" inputmode="numeric" autocomplete="off" value="${+d.addstr_cost > 0 ? esc(QM.inr(d.addstr_cost)) : ''}" placeholder="e.g. 25,000"></div>
    <p class="qm-hint" id="qmascosth">${qmkAsHint(calc)}</p></div>`;
}
function qmkAsHint(calc) {
  const d = QMK.doc;
  if (!calc.addstrInc) return 'One amount for the items you choose below. It counts once an item is in the quotation.';
  if (!calc.addstr) return 'One amount for the chosen items. It is added on top of the package price, and the price page shows it.';
  return +d.price > 0 ? `Added on top of the package price (₹${QM.inr(d.price)}): gross amount <b>₹${QM.inr(calc.gross)}</b>. The price page shows it.` : 'Added on top of the package price (type it on the Price &amp; loan tab). The price page shows it.';
}
function qmkAsPrice(calc, ls) {
  const go = '<button type="button" class="btn sec sm" data-a="go" data-k="addstr">Additional structure tab</button>';
  if (!calc.addstr) return `<p class="qm-hint">Included in this price: ${esc(ls.join(', '))}. No additional structure cost is added. ${go}</p>`;
  return `<div class="qm-asr"><span>Additional structure cost <small>(${esc(ls.join(', '))})</small></span><b>+ ₹${QM.inr(calc.addstr)}</b></div>
    <div class="qm-asr qm-asg"><span>Gross amount, ${QMK.doc.kseb_sep ? 'without' : 'including'} KSEB charges</span><b>₹${QM.inr(calc.gross)}</b></div>
    <p class="qm-hint">Package price + additional structure cost. The printed price box shows both. ${go}</p>`;
}
function qmkEdPrice() {
  const d = QMK.doc, { lines, calc } = qmkCalc();
  const has = v => v != null && v !== '';
  return `<section class="qm-sec" data-pv=".qp-price"><h3>Price</h3><div class="qm-sum" id="qmsum">${qmkSum(calc)}</div>
    <div class="qm-kseg" role="group" aria-label="KSEB charges"><span>KSEB charges</span><button type="button" data-a="ksep" data-k="0" aria-pressed="${!d.kseb_sep}">Included in the price</button><button type="button" data-a="ksep" data-k="1" aria-pressed="${!!d.kseb_sep}">Separate (extra)</button></div>
    <label for="qmprice">Package price, ${d.kseb_sep ? 'without' : 'including'} KSEB charges${calc.addstr ? ', before the additional structure cost' : ''}</label><div class="qm-rs qm-big"><span>₹</span><input id="qmprice" inputmode="numeric" autocomplete="off" value="${+d.price > 0 ? esc(QM.inr(d.price)) : ''}" placeholder="Type the price, e.g. 1,70,000"></div>
    ${qmkScopeHint(lines, calc)}${QMK.boot.finance ? `<p class="qm-guide" id="qmguide">${qmkGuide(lines)}</p>` : ''}
    <label for="qmsub">Subsidy</label><div class="qm-rs"><span>₹</span><input id="qmsub" inputmode="numeric" autocomplete="off" value="${has(d.subsidy) ? esc(QM.inr(d.subsidy)) : ''}" placeholder="Automatic: ${QM.inr(calc.subsidyAuto)}"></div>
    <p class="qm-hint" id="qmsubh">Leave it empty for the automatic PM Surya Ghar amount on ${esc(calc.dcKwp)} kWp.</p></section>
   <section class="qm-sec" data-pv=".qp-loan"><h3>Loan page</h3><label class="qm-sw"><input type="checkbox" id="qmloan" ${d.loan ? 'checked' : ''}><span>Add the bank loan page (margin, loan, EMI table)</span></label></section>
   ${['kseb', 'pay', 'delivery', 'terms'].map(k => qmkList(k, calc)).join('')}
   <p class="qm-hint">The quotation heading (title, tag, project) is edited on the <button type="button" class="btn sec sm" data-a="go" data-k="customer">Customer</button> tab.</p>`;
}
function qmkRowsRead(key) {
  const box = $(`[data-list="${key}"]`); if (!box) return;
  const was = QMK.doc[key] != null, g = (r, f) => { const e = r.querySelector(`[data-r$="|${f}"]`); return e ? e.value : ''; };
  QMK.doc[key] = $$('.qm-row', box).map(r => key === 'kseb' ? { label: g(r, 'label'), amount: qmkNum(g(r, 'amount')) } : key === 'pay' ? { amt: g(r, 'amt'), text: g(r, 'text') } : g(r, ''));
  qmkChanged(true);
  if (!was) { const h = $('.qm-sh', box), p = $('.qm-hint', box); if (p) p.textContent = 'Changed for this quotation only.'; if (h && !$('[data-a="rstd"]', h)) h.insertAdjacentHTML('beforeend', `<button type="button" class="btn sec sm" data-a="rstd" data-k="${key}"><i class="i i-undo"></i> Use the standard</button>`); }
}

/* ---- changes, live figures, preview ---- */
function qmkChanged(touched, items) {
  if (canW('quotes')) QMK.dirty = true;
  QMK.rev = (QMK.rev || 0) + 1;
  if (touched) QMK.touched = true;
  if (items && (QMK.doc.snap || QMK.doc.snap_settings)) { delete QMK.doc.snap; delete QMK.doc.snap_settings; QMK.snapOld = false; $$('.qm-snap').forEach(e => e.remove()); } /* the frozen settings go with the snapshot */
  qmkHead(); clearTimeout(QMK.t); QMK.t = setTimeout(qmkRender, 150);
}
function qmkLive(lines, calc) {
  $$('#qmtabs [data-qt]').forEach(b => b.classList.toggle('qm-tw', qmkWarn(b.dataset.qt)));
  const s = $('#qmsum'); if (s) s.innerHTML = qmkSum(calc);
  const g = $('#qmguide'); if (g) g.innerHTML = qmkGuide(lines);
  const sb = $('#qmsub'); if (sb) sb.placeholder = 'Automatic: ' + QM.inr(calc.subsidyAuto);
  const k = $('[data-qml="kseb"]'); if (k) k.textContent = '₹' + QM.inr(calc.kseb.total);
  const ah = $('#qmascosth'); if (ah) ah.innerHTML = qmkAsHint(calc);
  const ap = $('#qmasp'); if (ap) ap.innerHTML = qmkAsPrice(calc, qmkAsNames(lines));
}
const qmkPvVisible = () => { const e = $('#qmpv'); return !!(e && e.getClientRects().length); };
async function qmkRender() {
  clearTimeout(QMK.t);
  if (!qmkOn()) return;
  const { lines, calc } = qmkCalc();
  qmkLive(lines, calc);
  if (QMK.pdf || !qmkPvVisible()) { QMK.stale = true; return; } /* while the PDF is made its pages stay as they are; qmkPdf renders once afterwards */
  QMK.stale = false;
  const box = $('#qmpages'), sc = $('#qmpvsc'), top = sc.scrollTop;
  qmMount(box, qmPagesHtml(qmkPrintDoc(), lines, calc, qmkSettings()));
  const tok = box._qmTok;
  qmkScale(); sc.scrollTop = top; qmkPno();
  await box._qmReady;
  if (!qmkOn() || box._qmTok !== tok) return;
  qmkScale(); qmkPno(); qmkOver(box._qmOverflow || []);
}
function qmkScale() {
  const sc = $('#qmpvsc'), w = $('#qmpvs'), pg = $('#qmpages'); if (!sc || !pg || !sc.clientWidth) return;
  const s = Math.min(1, (sc.clientWidth - 24) / 794);
  pg.style.transform = `scale(${s})`; w.style.width = Math.floor(794 * s) + 'px'; w.style.height = Math.ceil(pg.offsetHeight * s) + 'px';
}
function qmkOver(over) {
  QMK.over = over;
  const w = $('#qmwarn'), b = $('#qmpdf');
  w.hidden = !over.length;
  w.innerHTML = over.length ? `<i class="i i-alert"></i><span><b>Too long for A4.</b> ${esc(over.join(' · '))}. Shorten the text on ${over.length === 1 ? 'that page' : 'those pages'}: the PDF cannot be made until everything fits.</span>` : '';
  if (b) { b.disabled = !!over.length; b.title = over.length ? 'Some pages are too long for A4 (see the preview)' : ''; }
}
function qmkCurPage() {
  const pg = $$('#qmpages > .qp'), sc = $('#qmpvsc'); if (!pg.length || !sc) return 0;
  const sr = sc.getBoundingClientRect(), top = Math.max(sr.top, 64), ref = top + Math.max(40, (Math.min(sr.bottom, innerHeight) - top) / 3); let n = 0;
  pg.forEach((p, i) => { if (p.getBoundingClientRect().top <= ref) n = i; }); /* the page in the upper third of the visible area */
  return n;
}
function qmkPno() { const e = $('#qmpno'), n = $$('#qmpages > .qp').length; if (e) e.textContent = n ? `Page ${qmkCurPage() + 1} of ${n}` : ''; }
function qmkPage(dir) {
  const pg = $$('#qmpages > .qp'), sc = $('#qmpvsc'); if (!pg.length) return;
  const p = pg[Math.max(0, Math.min(pg.length - 1, qmkCurPage() + dir))], r = p.getBoundingClientRect(), sr = sc.getBoundingClientRect();
  if (sc.scrollHeight > sc.clientHeight + 2) sc.scrollTo({ top: sc.scrollTop + r.top - sr.top - 12, behavior: 'smooth' });
  else window.scrollTo({ top: scrollY + r.top - 120, behavior: 'smooth' });
}

/* ---- save, PDF, more ---- */
async function qmkSave() {
  /* the signed copy of the last save is still being made (app52.js qsMakerSign): wait for it, so this save sees the quotation as it is now
     and never overtakes that upload; a second Save pressed meanwhile stops here */
  if (QMK.signP) { await QMK.signP; if (QMK.busy) return false; }
  const d = QMK.doc;
  if (!(QMK.cust.customer_id || QMK.cust.lead_id)) { QMK.picking = false; qmkTab('customer'); toast('Choose a customer or lead first', true); const q = $('#qmcq'); if (q) q.focus(); return false; }
  if (!(+d.price > 0)) { qmkTab('price'); toast('Type the package price first', true); const p = $('#qmprice'); if (p) p.focus(); return false; }
  let wasSigned = QSIGN.state(QMK.sign).k === 'signed';
  /* the maker may not know the quotation was signed since it was opened (signed in another window, or in a menu tab that does not hear the bell):
     a full save of the unchanged content would take the signature off (an admin's unticked box, a staff save's fresh snapshot), so ask first */
  if (QMK.id && !wasSigned && QMK.base === qmkBase()) {
    const id = QMK.id; let j = null;
    QMK.busy = true; try { j = await api('qm', 'sign_info', undefined, '&id=' + (+id)); } catch (e) { return false; } finally { QMK.busy = false; } /* api() said why */
    if (+QMK.id !== +id) return false; /* another quotation was opened meanwhile */
    if (j && j.sign && QSIGN.state(j.sign).k === 'signed') { qsMakerSet(id, j.sign); wasSigned = true; }
  }
  /* a signed quotation with its content untouched keeps the signature: the doc is not sent (nor its snapshot taken again), a changed status goes alone */
  if (QMK.id && wasSigned && QMK.base === qmkBase()) return qmkSaveStatus();
  const { lines, calc } = qmkCalc(), st = qmkSt(), b = $('#qmsave');
  d.snap = qmkCopy(lines); /* the saved quotation keeps printing exactly these lines, even if products change later */
  d.snap_settings = QM.snapSettings(st, st.subsidy_rates); /* ...with these settings and subsidy rates (dropped with snap on an item edit) */
  QMK.busy = true; if (b) { b.disabled = true; b.textContent = 'Saving…'; }
  const rev = QMK.rev, sent = qmkBase(), sentSt = QMK.status;
  try {
    const r = await api('qm', 'save', { id: QMK.id || undefined, customer_id: QMK.cust.customer_id || null, lead_id: QMK.cust.lead_id || null, status: QMK.status, subsidy: calc.subsidy, doc: d });
    qmFollowSay(r.follow); d.number = r.number; QMK.id = r.id; QMK.dirty = QMK.rev !== rev; /* typed while saving: still unsaved */ QMK.snapOld = false;
    QMK.sign = r.sign || null; /* a change of the content took the signature off on the server; a save without one kept it */
    QMK.base = sent; QMK.baseStatus = sentSt;
    const h = '#/quotes/' + r.id; if (location.hash !== h) history.replaceState(null, '', h); QMK.hash = h;
    qmkHead(); if (QMK.tab === 'customer') qmkTab('customer');
    toast('Saved · ' + r.number); qmkRender();
    const signed = QSIGN.state(r.sign).k === 'signed';
    /* an admin's save with the seal ticked: the signed copy is made from the saved quotation and kept with it (and in the customer's Documents) */
    if (QMK.boot.admin && d.seal) { if (!signed) qsMakerSign(r.id, r.ver, wasSigned); } /* wasSigned: the creator is told "updated the signed quotation" */
    else if (QMK.cust.customer_id && !signed) qmKeepNote(r.id, QMK.status === 'Accepted'); /* every save of a customer's quotation: the PDF in the customer's Documents is replaced by this version (a signed one keeps its signed copy) */
    return true;
  } catch (e) { if (!e || !e.error) { console.error(e); toast((e && e.message) || String(e), true); } return false; }
  finally { QMK.busy = false; if (b) { b.disabled = false; b.textContent = 'Save'; } }
}
/* Save on a signed quotation whose content is as saved: only a changed status is saved (qm status never touches the doc), else nothing */
async function qmkSaveStatus() {
  if (QMK.status === QMK.baseStatus) { QMK.dirty = false; qmkHead(); toast('No changes to save'); return true; }
  const b = $('#qmsave'), rev = QMK.rev, s = QMK.status;
  QMK.busy = true; if (b) { b.disabled = true; b.textContent = 'Saving…'; }
  try {
    qmFollowSay((await api('qm', 'status', { id: QMK.id, status: s })).follow);
    QMK.baseStatus = s; QMK.dirty = QMK.rev !== rev; qmkHead(); toast(`Saved · ${QMK.doc.number} · ${s}`);
    return true;
  } catch (e) { if (!e || !e.error) { console.error(e); toast((e && e.message) || String(e), true); } return false; }
  finally { QMK.busy = false; if (b) { b.disabled = false; b.textContent = 'Save'; } }
}
const qmkSaveBtn = () => { if (!QMK.busy) qmkSave(); };
const qmkFileName = () => { const { calc } = qmkCalc(), d = QMK.doc;
  return [calc.title, d.customer.name, String(d.number || '').replace(/\//g, '-')].map(s => String(s || '').trim()).filter(Boolean).join(' - ').replace(/[\\/:*?"<>|\u0000-\u001f]+/g, '-').replace(/\s+/g, ' ').slice(0, 180) + '.pdf'; };
/* a quotation was given to the customer: its lead becomes Quoted and gets a call-back (api/quote_follow.php). Never in the way of the download itself */
function qmFollowSay(f) { if (f) toast(`${f.name}: ${[f.quoted ? 'marked Quoted' : '', f.at ? 'call back ' + cbWhen(f.at) : ''].filter(Boolean).join(' · ')}`); }
async function qmGiven(id, lead) { if (!id || !lead) return; try { qmFollowSay((await api('qm', 'given', { id: +id })).follow); } catch (e) { } }
async function qmkPdf() {
  if (QMK.busy) return;
  if (canW('quotes') && (QMK.dirty || !QMK.id)) { if (!await qmkSave()) return; }
  else if (!QMK.id) { toast('Save the quotation first', true); return; }
  if (QMK.signP) await QMK.signP;
  if (QSIGN.state(QMK.sign).k === 'signed') { const id = QMK.id, ld = !QMK.cust.customer_id && QMK.cust.lead_id; if (await qsDownload({ id, number: QMK.doc.number, sign: QMK.sign })) qmGiven(id, ld); return; } /* signed: the signed file, never a copy made here */
  if (!qmkPvVisible()) qmkTab('preview'); /* phones: the pages have to be on screen to be measured and drawn */
  const b = $('#qmpdf'), box = $('#qmpages'), old = b.innerHTML;
  QMK.busy = true; b.disabled = true; b.innerHTML = '<i class="i i-download"></i> Making PDF…';
  try {
    await qmkRender();
    QMK.pdf = true; /* edits made from here on wait (qmkRender would replace the pages being drawn) */
    if ((box._qmOverflow || []).length) throw new Error('Some pages are too long for A4: ' + box._qmOverflow.join('; ') + '. Shorten their text first.');
    const name = qmkFileName(), cid = QMK.cust.customer_id, blob = await qmDownloadPdf(box, name);
    if (!cid) qmGiven(QMK.id, QMK.cust.lead_id);
    /* a customer's quotation is also kept on their Documents page (a lead has no Documents page yet) */
    if (cid && blob) docKeep(cid, 'quote:' + QMK.id, 'Quotation ' + (QMK.doc.number || ''), name, blob).then(k => { if (k) toast('A copy is kept in the customer’s Documents'); });
  } catch (e) { if (!e || !e.error) toast((e && e.message) || String(e), true); }
  finally { QMK.busy = false; QMK.pdf = false; b.innerHTML = old; b.disabled = !!QMK.over.length; if (QMK.stale) qmkRender(); }
}
/* WhatsApp message with the quotation's details ({name} and {company} are filled in by waOpen) */
function qmWaText(d, calc, st, lines) {
  const rs = n => '₹' + QM.inr(n), co = (st && st.company) || {}, L = calc.loan;
  const dt = d.date ? new Date(d.date + 'T00:00:00').toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) : '';
  const days = +d.valid_days || +(st && st.valid_days) || 0;
  const plant = String(calc.title || '').replace(/\s*Quotation\s*$/i, '');
  const panels = calc.panelCount ? `, ${calc.panelCount} × ${calc.panelWp} Wp panels (${calc.dcKwp} kWp)` : '';
  const out = ['Hello {name},', '', 'Thank you for choosing {company}. Here are the details of your rooftop solar quotation:', '',
    `• Quotation no: ${d.number || '—'}${dt ? ` (${dt}${days ? `, valid for ${days} days` : ''})` : ''}`,
    `• Plant: ${plant}${panels}`,
    d.kseb_sep ? `• Package price (KSEB charges extra): ${rs(d.price)}` : `• Package price (incl. KSEB charges): ${rs(d.price)}`];
  const asl = qmkAsNames(lines);
  if (calc.addstr > 0) out.push(`• Additional structure (${asl.join(', ')}): + ${rs(calc.addstr)}`, `• Gross amount: ${rs(calc.gross)}`);
  if (asl.length && !calc.addstr) out.push(calc.addstrInc ? `• Included in the package price: ${asl.join(', ')}` : `• Customer scope, charged extra: ${asl.join(', ')}`);
  if (d.kseb_sep && calc.kseb.total > 0) out.push(`• KSEB charges (paid separately): ${rs(calc.kseb.total)}`, `• Total payable incl. KSEB charges: ${rs(calc.gross + calc.kseb.total)}`);
  if (calc.kseb.refund > 0) out.push(`• Refundable by KSEB later: ${rs(calc.kseb.refund)} (${calc.kseb.refundPct}% of the registration fee)`);
  if (calc.subsidy > 0) out.push(`• PM Surya Ghar subsidy: ${rs(calc.subsidy)} (credited to your bank account after commissioning)`, `• Cost after subsidy: ${rs(calc.net)}`);
  if (L && L.emis && L.emis.length) { const e = L.emis[L.emis.length - 1];
    out.push(`• Surya Ghar bank loan: pay ${rs(L.margin)} first, EMI about ${rs(e.before)} a month for ${Math.round(e.months / 12)} years (about ${rs(e.after)} once the subsidy is credited)`); }
  out.push('', `We will share the detailed quotation (PDF) here.${co.phone ? ` For any questions, call ${co.phone}.` : ''}`, '', 'Regards,', '{company}');
  return out.join('\n');
}
async function qmkWa() {
  if (QMK.busy) return;
  if (canW('quotes') && (QMK.dirty || !QMK.id)) { if (!await qmkSave()) return; }
  else if (!QMK.id) { toast('Save the quotation first', true); return; }
  if (QMK.signP) await QMK.signP;
  if (QSIGN.state(QMK.sign).k === 'signed') return qsMakerAct('share'); /* signed: the share window sends the signed PDF, as on the Quotations list */
  const d = QMK.doc, c = QMK.cust, { lines, calc } = qmkCalc();
  waOpen({ name: d.customer.name, phone: d.customer.mobile, customer_id: c.customer_id || null, lead_id: c.lead_id || null, amount: QM.inr(calc.gross), quote_no: d.number, date: d.date, text: qmWaText(d, calc, qmkSt(), lines) });
  if (!c.customer_id) qmGiven(QMK.id, c.lead_id);
}
/* Quotations list → WhatsApp: maker quotations get their details; older ones the usual templates */
let QMB = null; /* catalogue for sharing from the list, loaded once */
async function qmShareQuote(id, person) {
  const q = await api('quotes', 'get', undefined, '&id=' + id); person = person || {};
  let d = null; try { d = q.doc ? JSON.parse(q.doc) : null; } catch (e) { d = null; }
  const base = { name: person.name || '', phone: person.phone || '', customer_id: q.customer_id || null, lead_id: q.lead_id || null, amount: QM.inr(q.total), quote_no: q.number, date: q.date };
  if (!q.customer_id) qmGiven(q.id, q.lead_id);
  if (!d || typeof d !== 'object') return waOpen(base);
  qmkNorm(d);
  if (!QMB) QMB = await api('qm', 'boot');
  const st = QM.effectiveSettings(d, QMB.settings, S.subsidy_rates), lines = qmLines(d, QMB.products), calc = QM.calc(d, lines, st, st.subsidy_rates);
  waOpen(Object.assign(base, { name: d.customer.name || base.name, phone: d.customer.mobile || base.phone, text: qmWaText(d, calc, st, lines) }));
}
/* An accepted quotation: make its PDF off-screen (no download) from the saved copy and keep it in the customer's Documents.
   Gives { kept } or { kept: false, why: 'lead' | 'old' } — a lead has no Documents page yet; quotations from before the
   quotation maker have no pages to print here. */
/* Leads › Show quotation (owner's rule 2026-11-20): the lead's saved quotation, read-only, exactly as it was shared. ids = the lead's
   quotations, newest first; with more than one a picker switches between them. Download PDF makes the same PDF the customer got.
   A signed quotation shows (and downloads) its stored signed PDF; the signature badge and buttons sit in the header (app52.js). */
async function qmShowQuote(ids, who) {
  ids = (ids || []).map(Number).filter(Boolean); if (!ids.length) return;
  const m = modal(`<div class="qmv"><div class="qmv-h"><div><h2>Quotation${who ? ' · ' + esc(who) : ''}</h2><small class="mut" id="qmvm"></small></div><span class="sp"></span>
    ${ids.length > 1 ? `<select id="qmvs" aria-label="Quotation">${ids.map((x, i) => `<option value="${x}">${i ? 'Older quotation ' + (i + 1) : 'Newest quotation'}</option>`).join('')}</select>` : ''}
    <span class="qsg-h" id="qmvsg"></span>${canW('quotes') ? '<button class="btn sec" id="qmva" type="button" hidden></button><button class="btn sec" id="qmve" type="button"><i class="i i-pencil"></i> Modify</button>' : ''}
    <button class="btn sec" id="qmvd" type="button"><i class="i i-download"></i> Download PDF</button><button class="btn sec" id="qmvx" type="button">Close</button></div>
    <div class="qmv-b" id="qmvb"><p class="mut">Loading…</p></div></div>`, true);
  m.classList.add('qmvm');
  let cur = null, q = null;
  /* Mark accepted / unmark (back to Sent), as on the Quotations list; a customer's accepted quotation is kept in their Documents */
  const meta = () => { $('#qmvm', m).textContent = [q.number, q.date ? dmy(q.date) : '', q.total ? inr(q.total) : '', q.status].filter(Boolean).join(' · ');
    const a = $('#qmva', m); if (!a) return; const on = q.status === 'Accepted'; a.hidden = false; a.classList.toggle('qmv-on', on);
    a.innerHTML = on ? '<i class="i i-check"></i> Accepted' : '<i class="i i-check"></i> Mark accepted'; a.title = on ? 'Accepted — click to unmark (back to Sent)' : 'Mark this quotation accepted by the customer'; };
  if ($('#qmva', m)) $('#qmva', m).onclick = async e => { if (!q) return; const b = e.currentTarget, s = q.status === 'Accepted' ? 'Sent' : 'Accepted';
    b.disabled = true; try { await api('qm', 'status', { id: q.id, status: s }); q.status = s; meta(); toast(`${q.number} · ${s === 'Accepted' ? 'Accepted' : 'no longer accepted (Sent)'}`);
      if (s === 'Accepted' && q.customer_id) qmKeepNote(q.id); } catch (x) { } b.disabled = false; };
  if ($('#qmve', m)) $('#qmve', m).onclick = () => { if (!q) return; m.remove(); location.hash = '#/quotes/' + q.id; }; /* opens it in the quotation maker */
  const fit = qsFit(m, $('#qmvb', m)); /* app52.js: the pages zoomed to the window's width while it is open */
  /* the signature badge and Share / Ask admin to sign / Review & sign; a change loads the quotation again */
  const sgHead = () => { const h = $('#qmvsg', m); if (!h || !q) return; const s = q.sign || {}, qq = q;
    h.innerHTML = qsBadge(s) + qsBtns(QSIGN.can(s, ME, q, canW('quotes')), q, { view: false });
    qsBind(h, () => qq, { name: who }, () => { if (document.body.contains(m) && q && q.id === qq.id) load(qq.id); }); };
  const load = async id => {
    const b = $('#qmvb', m); b.innerHTML = '<p class="mut">Loading…</p>'; cur = null;
    q = null; try { q = await api('quotes', 'get', undefined, '&id=' + id); } catch (e) { b.innerHTML = `<p class="over">${esc((e && e.error) || 'Could not open the quotation')}</p>`; return; }
    meta(); sgHead();
    if (QSIGN.state(q.sign).k === 'signed') { b.innerHTML = `<iframe class="qsg-pdf" src="${qsUrl(q.id)}#view=FitH&navpanes=0" title="${esc('Signed quotation ' + q.number)}"></iframe>`; cur = { signed: true }; return; }
    const sp = await qmSavedPages(q);
    if (!sp) { b.innerHTML = '<p class="mut">This quotation was made before the quotation maker, so it has no pages to show.</p>'; return; }
    b.innerHTML = '<div class="qm-pages"></div>'; const box = b.firstChild; qmMount(box, sp.pages); cur = { box, name: sp.name }; fit();
  };
  $('#qmvx', m).onclick = () => m.remove();
  if ($('#qmvs', m)) $('#qmvs', m).onchange = e => load(+e.target.value);
  $('#qmvd', m).onclick = async e => { if (!cur) return; const gave = () => { if (!q.customer_id) qmGiven(q.id, q.lead_id); }; if (cur.signed) { if (await qsDownload(q)) gave(); return; } const btn = e.currentTarget; btn.disabled = true;
    try { await qmDownloadPdf(cur.box, cur.name, true); gave(); } catch (x) { toast((x && x.message) || 'Could not make the PDF', true); } btn.disabled = false; };
  load(ids[0]);
}
/* Lead → customer: every quotation of the lead is kept as a PDF in the new customer's Documents (200 days, api/core.php files keep) */
async function qmKeepLeadQuotes(cid) {
  let qs = []; try { qs = (await api('quotes', 'list')).filter(q => +q.customer_id === +cid && +q.lead_id > 0); } catch (e) { return 0; }
  let n = 0; for (const q of qs) { try { if ((await qmKeepQuote(q.id)).kept) n++; } catch (e) { } }
  if (n) toast(`${n === 1 ? 'The lead’s quotation is' : n + ' quotations of the lead are'} kept in the customer’s Documents for 200 days`);
  return n;
}
/* a saved quotation's pages exactly as it was sent (its frozen doc), with the PDF file name; null when it has no pages (made before the maker) */
async function qmSavedPages(q) {
  let d = null; try { d = q.doc ? JSON.parse(q.doc) : null; } catch (e) { d = null; }
  if (!d || typeof d !== 'object') return null;
  qmkNorm(d); if (!d.number) d.number = q.number;
  if (!QMB) QMB = await api('qm', 'boot');
  const st = QM.effectiveSettings(d, QMB.settings, S.subsidy_rates), lines = qmLines(d, QMB.products), calc = QM.calc(d, lines, st, st.subsidy_rates);
  const name = [calc.title, d.customer.name, String(d.number || '').replace(/\//g, '-')].map(s => String(s || '').trim()).filter(Boolean).join(' - ').replace(/[\\/:*?"<>|\u0000-\u001f]+/g, '-').replace(/\s+/g, ' ').slice(0, 180) + '.pdf';
  return { d, name, pages: qmPagesHtml(d, lines, calc, d.pill ? Object.assign({}, st, { pill: d.pill }) : st) };
}
async function qmKeepQuote(id) {
  const q = await api('quotes', 'get', undefined, '&id=' + id);
  if (!q.customer_id) return { kept: false, why: 'lead' };
  const sp = await qmSavedPages(q); if (!sp) return { kept: false, why: 'old' };
  const { d, name } = sp;
  const box = document.createElement('div'); box.className = 'qm-off'; box.setAttribute('aria-hidden', 'true'); document.body.appendChild(box);
  try {
    qmMount(box, sp.pages);
    const blob = await qmDownloadPdf(box, name, false);
    return { kept: !!(await docKeep(q.customer_id, 'quote:' + id, 'Quotation ' + (d.number || ''), name, blob)), name };
  } finally { box.remove(); }
}
/* the same, with the messages (used by the Quotations list and by Save in the maker) */
async function qmKeepNote(id, accepted = true) {
  try {
    const r = await qmKeepQuote(id);
    if (!accepted) { if (r.kept) toast('Quotation PDF saved in the customer’s Documents'); else if (r.why !== 'lead' && r.why !== 'old') toast('Saved, but the PDF could not be put in Documents', true); return r; } /* a plain save */
    if (r.kept) toast('Accepted quotation saved in the customer’s Documents');
    else if (r.why === 'lead') toast('Accepted. The PDF is not saved yet: this quotation is for a lead, which has no Documents page until it becomes a customer.');
    else if (r.why === 'old') toast('Accepted. This older quotation has no PDF to save — open it and use Print / PDF.');
    else toast('Accepted, but the PDF could not be saved in Documents', true);
    return r;
  } catch (e) { if (!e || !e.error) toast('Accepted, but the PDF could not be saved: ' + ((e && e.message) || e), true); return { kept: false }; }
}
function qmkMore(btn) {
  const w = canW('quotes'), c = QMK.cust;
  popMenu(btn, [['wa', 'whatsapp', 'Send on WhatsApp'], w && QMK.status === 'Accepted' && c.customer_id && ['proj', 'project', 'Create project'], w && ['del', 'trash', 'Delete quotation']], qmkTry(async a => {
    if (a !== 'del' && QMK.dirty && w && !(await qmkSave())) return;
    const d = QMK.doc, { calc } = qmkCalc();
    if (a === 'wa') return qmkWa();
    if (a === 'proj') projectModal(0, { customer_id: c.customer_id, title: calc.plantKw + ' kW rooftop solar', cost: Math.round(calc.gross || 0), stage: 'Approval' });
    if (a === 'del' && await ask(`Delete quotation ${d.number}?\n\nIt goes to the Recycle bin.`)) { await api('quotes', 'delete', { id: QMK.id }); QMK.dirty = false; location.hash = '#/quotes'; }
  }));
}
/* Products & rates (Task 7) calls this after its dialog closes: fresh catalogue and settings, same quotation */
async function qmRefresh() {
  if (!qmkOn()) return;
  const b = await api('qm', 'boot'); QMB = null; /* the list's share cache reloads too */ if (!qmkOn()) return;
  QMK.boot = b; QMK.snapOld = qmkSnapOld(); if (QMK.tpl && !qmkTplById(QMK.tpl)) QMK.tpl = '';
  qmkTplSel(); qmkTab(QMK.tab); qmkRender();
}

/* ---- events (one set of listeners on #qmk; the editor is redrawn per tab) ---- */
function qmkOnInput(e) {
  const t = e.target, d = QMK.doc, f = t.dataset.f, l = t.dataset.l;
  if (f) { qmkSet(d, f, t.type === 'number' ? (t.value === '' ? '' : +t.value) : t.value); qmkChanged(!/^(customer|sales)\.|^(date|valid_days)$/.test(f)); return; }
  if (t.dataset.h) { /* heading: the default text (or nothing) means automatic */
    const k = t.dataset.h, def = qmkHeadDefaults()[k], v = t.value;
    d[k] = v.trim() === '' || v === def ? '' : v; qmkChanged(true);
    const h = $('#qmhh_' + k); if (h) h.innerHTML = qmkHeadHint(k, def); return; }
  if (l) {
    const [c, i, k] = l.split('|'), it = (d.items[c] || [])[i]; if (!it) return;
    if (k === 'qty') return qmkQty(c, +i, t.value, t);
    qmkSet(it, k, t.value); qmkChanged(true, true); qmkLineInfo(c);
    const ln = t.closest('.qm-line');
    if (k === 'custom.name') $('.qm-lt b', ln).textContent = t.value || 'Your own line';
    if (k === 'over.name') $('.qm-lt small', ln).textContent = 'Prints as “' + (t.value || t.placeholder) + '”';
    if (k === 'custom.unit') $('.qm-unit', ln).textContent = t.value || 'no';
    return;
  }
  if (t.dataset.r) return qmkRowsRead(t.dataset.r.split('|')[0]);
  if (t.id === 'qmprice') { d.price = qmkNum(t.value); qmkChanged(true); }
  else if (t.id === 'qmascost') { d.addstr_cost = Math.min(QM.ADDSTR_MAX, Math.round(qmkNum(t.value))); qmkChanged(true); }
  else if (t.id === 'qmsub') { d.subsidy = t.value.trim() === '' ? null : qmkNum(t.value); qmkChanged(true); }
  else if (t.id === 'qmcq') qmkFind(t.value);
}
function qmkOnChange(e) {
  const t = e.target;
  if (t.id === 'qmtpl') qmkUseTpl(t.value);
  else if (t.id === 'qmst') { QMK.status = t.value; qmkChanged(false); }
  else if (t.id === 'qmloan') { QMK.doc.loan = t.checked; qmkChanged(true); if (t.checked) setTimeout(() => qmkPvShow($('#qmpages .qp-loan')), 450); }
  else if (t.id === 'qmseal') { QMK.doc.seal = t.checked; qmkChanged(false); setTimeout(() => qmkPvShow($('#qmpages .qp-sign')), 450); }
}
function qmkOnBlur(e) {
  const t = e.target;
  if ((t.id === 'qmprice' || t.id === 'qmsub' || t.id === 'qmascost' || /\|amount$/.test(t.dataset.r || '')) && t.value.trim() !== '') t.value = QM.inr(qmkNum(t.value));
}
function qmkOnKey(e) {
  if (e.target.id === 'qmcq' && e.key === 'Enter') { e.preventDefault(); const b = $('#qmres [data-a="who"]'); if (b) b.click(); }
}
function qmkOnClick(e) {
  const tb = e.target.closest('[data-qt]'); if (tb) return qmkTab(tb.dataset.qt);
  const b = e.target.closest('button'); if (!b || b.disabled) return;
  const id = b.id, a = b.dataset.a, k = b.dataset.k || '', d = QMK.doc;
  if (b.dataset.qsg) return qsMakerAct(b.dataset.qsg); /* the signature buttons in the header (app52.js) */
  if (id === 'qmsave') return qmkSaveBtn();
  if (id === 'qmpdf') return qmkPdf();
  if (id === 'qmwa') return qmkWa();
  if (id === 'qmtnew') return qmkTplNew();
  if (id === 'qmtupd') return qmkTplUpd();
  if (id === 'qmtdel') return qmkTplDel();
  if (id === 'qmmore') return qmkMore(b);
  if (id === 'qmgear') return typeof qmOpenSettings === 'function' && qmOpenSettings();
  if (id === 'qmpp' || id === 'qmpn') return qmkPage(id === 'qmpp' ? -1 : 1);
  if (a === 'go') return qmkTab(k);
  if (a === 'hreset') { d[k] = ''; qmkChanged(true); const i = $('#qmh_' + k); if (i) i.value = qmkHeadDefaults()[k]; const h = $('#qmhh_' + k); if (h) h.innerHTML = qmkHeadHint(k, qmkHeadDefaults()[k]); return; }
  if (a === 'pick') { const [c, p] = k.split('|'); return qmkPick(c, +p); }
  if (a === 'who') {
    const [ty, rid] = k.split('|'), r = (ty === 'lead' ? QMK.ls : QMK.cs).find(x => x.id == rid); if (!r) return;
    qmkWhoFill(r, ty); QMK.picking = false; qmkChanged(false); qmkTab('customer'); return;
  }
  if (a === 'whoc' || a === 'whox') { QMK.picking = a === 'whoc'; qmkTab('customer'); const q = $('#qmcq'); if (q) q.focus(); return; }
  if (a === 'rm') {
    const [c, i] = k.split('|'), its = d.items[c] || []; its.splice(+i, 1); if (!its.length) delete d.items[c];
    qmkChanged(true, true); return qmkTab(c);
  }
  if (a === 'dq') { const [c, i, s] = k.split('|'), it = (d.items[c] || [])[i]; if (!it) return; const inp = $(`[data-l="${c}|${i}|qty"]`); qmkQty(c, +i, Math.max(0, (inp ? qmkNum(inp.value) : +it.qty || 0) + +s), null); if (inp) inp.value = it.qty; return; }
  if (a === 'add') return qmkAdd(k, b);
  if (a === 'cov') { QMK.doc.cover = k || false; qmkChanged(false); qmkTab('customer'); setTimeout(() => qmkPvShow($('#qmpages .qp')), 450); return; }
  if (a === 'rstd') { d[k] = null; qmkChanged(true); return qmkTab('price'); }
  if (a === 'asinc') { const on = k === '1', t = QMK.tab; if (!!d.addstr_inc === on) return; d.addstr_inc = on; qmkChanged(true); qmkTab(t); setTimeout(() => qmkPvTo(t), 450); return; }
  if (a === 'ksep') { const on = k === '1'; if (!!d.kseb_sep === on) return; d.kseb_sep = on; qmkChanged(true); qmkTab('price'); setTimeout(() => qmkPvShow($('#qmpages .qp-price')), 450); return; }
  if (a === 'radd' || a === 'rrm') {
    const [key, i] = k.split('|'), rows = qmkRowsOf(key, qmkCalc().calc);
    if (a === 'radd') rows.push(key === 'kseb' ? { label: '', amount: 0 } : key === 'pay' ? { amt: '', text: '' } : ''); else rows.splice(+i, 1);
    d[key] = rows; qmkChanged(true); qmkTab('price');
    if (a === 'radd') { const rs = $$(`[data-list="${key}"] .qm-row`), last = rs[rs.length - 1]; if (last) $('input,textarea', last).focus(); }
  }
}

/* ---- leaving with unsaved changes, resizing, Ctrl+S ---- */
(() => {
  const prev = window.onhashchange;
  window.onhashchange = e => {
    if (QMK.dirty && qmkOn() && location.hash !== QMK.hash) {
      if (!confirm('This quotation has changes that are not saved.\n\nLeave without saving?')) { history.replaceState(null, '', QMK.hash); return; }
      QMK.dirty = false;
    }
    return prev ? prev.call(window, e) : undefined;
  };
  addEventListener('beforeunload', e => { if (QMK.dirty && qmkOn()) { e.preventDefault(); e.returnValue = ''; } });
  addEventListener('resize', debounce(() => {
    if (!qmkOn()) return;
    if (QMK.tab === 'preview' && qmkWide()) qmkTab('customer');
    qmkScale(); qmkPno(); if (QMK.stale && qmkPvVisible()) qmkRender();
  }, 120));
  addEventListener('scroll', () => { if (qmkOn() && !qmkWide()) qmkPno(); }, { passive: true });
  addEventListener('keydown', e => { if ((e.ctrlKey || e.metaKey) && !e.altKey && String(e.key || '').toLowerCase() === 's' && qmkOn() && canW('quotes')) { e.preventDefault(); qmkSaveBtn(); } });
})();
