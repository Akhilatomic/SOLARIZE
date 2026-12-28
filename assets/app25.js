// Two pages on this code ("books", KD_BOOKS): KSEB documentation (#/kseb, #/kseb/<customerId>; its Agreement tab is the KSEB
// net metering agreement, which can also fill empty profile fields) and Bank documentation
// (#/bank/<customerId>: the loan papers, feasibility report and vendor–customer agreement).
// A document tab: customer picker, the document's fields (KD.DOCS in app24.js) on the left, a live A4 preview on the right,
// Save and Download PDF. pdf-lib (loaded on first use) writes the text onto the template PDF in the browser.
// Saving rule: only the fields that differ from the profile are stored (KD.overrides), plus the date, so a corrected
// profile prints corrected. UI classes start with .kd (assets/kseb.css). Every value shown in HTML goes through esc().
const KDS = { book: 'kseb', tok: 0, nav: -1, id: null, g: null, err: '', cs: null, csP: null, mP: null, measure: null, vals: {}, defs: {}, base: {}, lay: {}, qpick: {}, busy: false, pv: false, t: 0, ro: null, hash: '' };
const KD_TABS = [['cov', 'Cover page'], ['req', 'Request letter'], ['wcr', 'Work completion report'], ['an1', 'Annexure 1'], ['an2', 'Annexure 2'], ['an3', 'Annexure 3'], ['doi', 'Details of installation'], ['almm', 'ALMM declaration'], ['dcr', 'DCR declaration'], ['agr', 'Agreement'], ['chk', 'Checklist sheet'], ['mnre', 'MNRE warranty card']];
const BK_TABS = [['bfr', 'Feasibility report'], ['bag', 'Vendor–customer agreement']];
const MN_TABS = [['mas', 'Stamp paper (₹50)'], ['mag', 'Plain paper']];
const KD_BOOKS = {
  kseb: { tabs: KD_TABS, def: 'wcr', api: 'kseb', perm: 'checklist', hash: '#/kseb/', what: 'profile and plant details' },
  bank: { tabs: BK_TABS, def: 'bfr', api: 'bank', perm: 'loans', hash: '#/bank/', what: 'profile, plant details and tax bill' },
  /* MNRE Agreement (Compliance menu): one paper, saved through the bank API; its PDF copy is kept as 'bank:mag' on the project's KSEB documents tab */
  mnre: { tabs: MN_TABS, def: 'mas', api: 'bank', perm: 'loans', hash: '#/mnre/', what: 'profile, plant details and tax bill', gen: 'bank', label: 'MNRE', badge: 'MNRE' }
};
const kdGen = book => (KD_BOOKS[book] || {}).gen || book;
const kdLabel = book => (KD_BOOKS[book] || {}).label || (book === 'bank' ? 'Bank' : 'KSEB');
const KB = () => KD_BOOKS[KDS.book] || KD_BOOKS.kseb;
const KD_FONT = { T: "'Times New Roman',Times,serif", TB: "'Times New Roman',Times,serif", H: 'Arial,Helvetica,sans-serif', HB: 'Arial,Helvetica,sans-serif' };
const kdT = v => String(v ?? '').trim();
const kdOn = () => !!$('#kd');
const kdTab = () => { const B = KB(); return B.tabs.some(t => t[0] === TAB[KDS.book]) ? TAB[KDS.book] : B.def; };
const kdDoc = () => { const t = kdTab(); return KD.DOCS[t] ? t : null; }; /* null on the MNRE warranty card tab */
const kdFields = doc => KD.DOCS[doc].groups.flatMap(gr => gr.fields.map(f => Object.assign({ g: gr.g }, f)));
/* the agreements made before installation (bank bag, MNRE mas / mag) fill what the profile leaves empty from the customer's quotation:
   g.quotes (bank get, newest first; [] without Quotations access), KDS.qpick[doc] = the quotation picked for that paper (0 = Accepted, else newest) */
const KD_QDOCS = ['bag', 'mas', 'mag'];
const kdQuote = (g, doc) => KD_QDOCS.includes(doc) && g && Array.isArray(g.quotes) ? KD.pickQuote(g.quotes, (KDS.qpick || {})[doc] || 0) : null;
const kdSavedPick = (g, doc) => +((((g && g.saved) || {})[doc] || {}).data || {}).quote_id || 0;
const kdCtx = (g, doc) => ({ customer: g.customer || {}, plant: g.plant || {}, project: g.project || null, defaults: g.defaults || {}, items: S.kseb_items || [], bill: g.bill || null, company: g.company || null, today: today(), quote: (kdQuote(g, doc) || {}).doc || null });
/* the company seal / signature (Quotations › gear › Quotation settings): the server sends the pictures to admins only;
   kdSoRefs = their picture refs, kdSo = which of the two can print ({sign, seal}) for KD.layout, null = none */
const kdIsAdmin = () => !!(ME && ME.role === 'admin');
const kdSoRefs = (g = KDS.g) => { const so = ((g && g.company) || {}).signoff || {}; return kdIsAdmin() && typeof qmImgUrl === 'function' && (qmImgUrl(so.sign) || qmImgUrl(so.seal)) ? so : null; };
const kdSo = (g = KDS.g) => { const so = kdSoRefs(g); return so ? { sign: !!qmImgUrl(so.sign), seal: !!qmImgUrl(so.seal) } : null; };
/* api() already showed its own errors; anything else becomes a red toast */
const kdErr = e => { if (!e || !e.error) { console.error(e); toast((e && e.message) || String(e), true); } };

/* ---- pdf-lib, font metrics and template PDFs: each loaded once ---- */
let KD_LIBS = null;
const kdLibs = () => KD_LIBS = KD_LIBS || (window.PDFLib ? Promise.resolve() : qpScript('assets/vendor/pdf-lib-1.17.1.min.js'))
  .then(() => { if (!window.PDFLib) throw new Error('Could not load the PDF library'); return window.PDFLib; })
  .catch(e => { KD_LIBS = null; throw e; });
const kdMeasure = () => KDS.mP = KDS.mP || kdLibs().then(L => KD.measurer(L)).then(m => (KDS.measure = m)).catch(e => { KDS.mP = null; throw e; });
/* a seal / signature picture as pdf-lib takes it: PNG or JPEG as uploaded, anything else (WebP) redrawn as PNG; loaded once */
const KD_PIC = {};
const kdPic = url => KD_PIC[url] = KD_PIC[url] || fetch(url, { credentials: 'same-origin' })
  .then(r => { if (!r.ok) throw new Error('Could not load the seal or signature picture'); return r.arrayBuffer(); })
  .then(async ab => {
    const b = new Uint8Array(ab, 0, Math.min(4, ab.byteLength));
    if (b[0] === 0x89 && b[1] === 0x50 && b[2] === 0x4E && b[3] === 0x47) return { bytes: ab, kind: 'png' };
    if (b[0] === 0xFF && b[1] === 0xD8) return { bytes: ab, kind: 'jpg' };
    const bmp = await createImageBitmap(new Blob([ab])), c = document.createElement('canvas');
    c.width = bmp.width; c.height = bmp.height; c.getContext('2d').drawImage(bmp, 0, 0);
    const png = await new Promise((ok, no) => c.toBlob(x => x ? ok(x) : no(new Error('Could not read the seal or signature picture')), 'image/png'));
    return { bytes: await png.arrayBuffer(), kind: 'png' };
  })
  .catch(e => { delete KD_PIC[url]; throw e; });
/* the pictures the img ops of a layout name, for KD.buildPdf */
async function kdPics(ops, g) {
  const so = kdSoRefs(g) || {}, keys = [...new Set(ops.filter(o => o.img).map(o => o.img))], out = {};
  for (const k of keys) { const url = qmImgUrl(so[k]); if (url) { const p = await kdPic(url); out[k] = { bytes: p.bytes.slice(0), kind: p.kind }; } }
  return out;
}
const KD_TPL = {};
const kdTpl = page => KD_TPL[page] = KD_TPL[page] || fetch(KD.PAGES[page].pdf, { credentials: 'same-origin' })
  .then(r => { if (!r.ok) throw new Error('Could not load the document template'); return r.arrayBuffer(); })
  .catch(e => { delete KD_TPL[page]; throw e; });

const pgKseb = id => kdOpen('kseb', id);
const pgBank = id => kdOpen('bank', id);
const pgMnre = id => kdOpen('mnre', id);
async function kdOpen(book, id) {
  /* each load gets a token: the answer for a customer you already switched away from (or a page you left) is dropped */
  const nav = ROUTE_N, tok = ++KDS.tok, within = KDS.nav === nav - 1 && KDS.book === book; /* within: the last navigation was this page too (a customer switch) */
  KDS.nav = nav; KDS.hash = location.hash; KDS.book = book;
  id = Number.isInteger(id) && id > 0 ? id : null;
  const cust = canR('customers');
  if (cust && (!within || !KDS.csP)) { KDS.cs = null; KDS.csP = list('customers').then(r => (KDS.cs = Array.isArray(r) ? r : []), () => (KDS.cs = [])); }
  if (cust) kdMeasure().then(() => { if (kdOn()) kdLayout(); }, e => { const p = $('#kdpage'); if (p) p.innerHTML = `<p class="kd-load">${esc(e.message || 'Could not load the PDF library')}. Check the connection and reload the page.</p>`; });
  let g = null, err = '';
  if (id && cust) {
    try { g = await api(KB().api, 'get', undefined, '&customer_id=' + id); }
    catch (e) { err = (e && (e.error || e.message)) || 'Could not load this customer'; if (!e || !e.error) console.error(e); }
    if (tok !== KDS.tok || nav !== ROUTE_N) return;
  }
  Object.assign(KDS, { id: g ? id : null, g, err, vals: {}, defs: {}, base: {}, lay: {}, qpick: {}, busy: false });
  if (g) kdPrep();
  kdDraw();
}
/* per document: the profile defaults, the values the saved copy prints (base), and the values on screen (kept when present) */
function kdPrep() {
  const g = KDS.g;
  KB().tabs.map(t => t[0]).filter(d => KD.DOCS[d]).forEach(d => {
    const sv = (g.saved || {})[d];
    if (KDS.qpick[d] == null) KDS.qpick[d] = kdSavedPick(g, d);
    const ctx = kdCtx(g, d);
    KDS.defs[d] = KD.defaults(d, ctx);
    KDS.base[d] = KD.values(d, ctx, sv && sv.data);
    if (!KDS.vals[d]) KDS.vals[d] = Object.assign({}, KDS.base[d]);
  });
}

function kdDraw() {
  if (KDS.ro) { KDS.ro.disconnect(); KDS.ro = null; }
  clearTimeout(KDS.t);
  const main = $('#main'), tab = kdTab();
  main.innerHTML = `<div class="kd${KDS.pv ? ' kd-onpv' : ''}" id="kd">${tabsBar(KDS.book, KB().tabs, KB().def)}<div id="kdbody"></div></div>`;
  bindTabs(KDS.book, kdDraw);
  const body = $('#kdbody');
  /* MNRE warranty card: the same certificate as the customer profile's tab (renderMnre, app18.js) for the customer picked here */
  body.innerHTML = tab === 'mnre' ? kdMnreHtml() : kdDocHtml(tab);
  const root = $('#kd'), find = $('#kdfind'), res = $('#kdres'), q = $('#kdq');
  root.addEventListener('input', kdOnInput); root.addEventListener('change', kdOnInput);
  root.addEventListener('click', kdOnClick); root.addEventListener('keydown', kdOnKey);
  if (find) {
    res.addEventListener('mousedown', e => e.preventDefault()); /* a click on a result keeps the focus in the search box */
    find.addEventListener('focusout', e => { if (!find.contains(e.relatedTarget)) kdFindClose(); });
    q.addEventListener('focus', kdFind);
    if (!KDS.g && matchMedia('(min-width:821px)').matches) q.focus();
  }
  if (!KDS.g) return;
  if (tab === 'mnre') { renderMnre($('#kdmnre'), Object.assign({}, KDS.g.customer || {}, { id: KDS.id }), KDS.id).catch(kdErr); return; }
  kdMarks(); kdLayout(); kdScale();
  const wr = $('#kdpvs');
  if ('ResizeObserver' in window) { KDS.ro = new ResizeObserver(kdScale); KDS.ro.observe(wr); }
}

function kdMnreHtml() {
  if (!canR('customers')) return '<div class="card kd-hint"><i class="i i-lock"></i><div><b>No access to customers</b><p>The warranty card is filled from the customer profile. Ask an admin for access to Customers.</p></div></div>';
  const g = KDS.g, c = g ? g.customer || {} : null;
  const bar = `<div class="kd-bar card">
    <div class="kd-find" id="kdfind"><i class="i i-search"></i><input id="kdq" type="search" placeholder="Search customer: name, phone or consumer no." autocomplete="off" aria-label="Search customers"><div class="kd-res" id="kdres" hidden></div></div>
    ${g ? `<div class="kd-who"><b>${esc(c.name || 'Customer')}</b><small>${esc([c.phone, c.consumer_no && 'Consumer no. ' + c.consumer_no].filter(Boolean).join(' · '))}</small></div>
    <a class="kd-prof" href="#/customers/${KDS.id}"><i class="i i-user"></i>Open customer profile</a>` : ''}<span class="sp"></span></div>`;
  if (!g) return bar + `<div class="card kd-hint"><i class="i i-search"></i><div><b>Pick a customer</b><p>${KDS.err ? esc(KDS.err) + '. ' : ''}Search by name, phone or consumer number above. Their profile and plant details fill in the MNRE warranty card.</p></div></div>`;
  return bar + '<div id="kdmnre"><p class="mut">Loading…</p></div>';
}
function kdDocHtml(doc) {
  const D = KD.DOCS[doc], g = KDS.g, w = canW(KB().perm);
  if (!canR('customers')) return '<div class="card kd-hint"><i class="i i-lock"></i><div><b>No access to customers</b><p>These documents are filled from the customer profile. Ask an admin for access to Customers.</p></div></div>';
  const c = g ? g.customer || {} : null;
  const bar = `<div class="kd-bar card">
    <div class="kd-find" id="kdfind"><i class="i i-search"></i><input id="kdq" type="search" placeholder="Search customer: name, phone or consumer no." autocomplete="off" aria-label="Search customers"><div class="kd-res" id="kdres" hidden></div></div>
    ${g ? `<div class="kd-who"><b>${esc(c.name || 'Customer')}</b><small>${esc([c.phone, c.consumer_no && 'Consumer no. ' + c.consumer_no].filter(Boolean).join(' · '))}</small></div>
    <a class="kd-prof" href="#/customers/${KDS.id}"><i class="i i-user"></i>Open customer profile</a>` : ''}
    <span class="sp"></span>
    ${g ? `<span class="kd-state" id="kdstate"></span>
    <button type="button" class="btn sec kd-pvt" id="kdpvt"><i class="i i-eye"></i><span>${KDS.pv ? 'Hide' : 'Show'} preview</span></button>
    ${w ? '<button type="button" class="btn sec" id="kdsave">Save</button>' : ''}
    <button type="button" class="btn sec" id="kdall" title="Make every paper on this page and keep the PDF copies on the project’s KSEB documents tab (nothing is downloaded)"><i class="i i-folder"></i>Save all to project</button>
    <button type="button" class="btn" id="kdpdf"><i class="i i-download"></i>Download PDF</button>` : ''}</div>`;
  if (!g) return bar + `<div class="card kd-hint"><i class="i i-search"></i><div><b>Pick a customer</b><p>${KDS.err ? esc(KDS.err) + '. ' : ''}Search by name, phone or consumer number above. Their ${KB().what} fill in the ${esc(D.tab.toLowerCase())}.</p></div></div>`;
  const np = kdPageCount(doc);
  return bar + `<div class="kd-split"><div class="kd-left"><p class="kd-empty" id="kdempty" hidden></p>${kdQuoteLine(doc)}${D.groups.map(gr => kdGroup(doc, gr, w)).join('')}</div>
    <div class="kd-pv" id="kdpv"><div class="kd-pvh"><b>Preview</b><span class="mut" id="kdpvn">${kdPvLabel(doc, np)}</span></div>
     <div class="kd-warn" id="kdwarn" hidden><i class="i i-alert"></i><span>Too much text to fit — shorten the longest field</span></div>
     <div class="kd-pvsc" id="kdpvsc">${kdPagesHtml(doc, np)}</div></div></div>`;
}
/* the agreements: which quotation fills the empty details (a picker with more than one); nothing without Quotations access */
function kdQuoteLine(doc) {
  if (!KD_QDOCS.includes(doc) || !KDS.g || !canR('quotes')) return '';
  const qs = Array.isArray(KDS.g.quotes) ? KDS.g.quotes : [], q = kdQuote(KDS.g, doc);
  if (!q) return '<div class="kd-q"><i class="i i-receipt"></i><span>No quotation for this customer — fill the details by hand or in Plant details</span></div>';
  const lbl = x => [x.number, x.status, x.date ? dmy(x.date) : ''].filter(Boolean).join(' · ');
  return `<div class="kd-q"><i class="i i-receipt"></i><span>Details from quotation ${qs.length > 1
    ? `<select id="kdqpick" aria-label="Quotation that fills the details">${qs.map(x => `<option value="${+x.id}"${+x.id === +q.id ? ' selected' : ''}>${esc(lbl(x))}</option>`).join('')}</select>`
    : `<b>${esc(q.number)} · ${esc(q.status)}</b>`}</span><small>It fills only what the profile leaves empty. Every field stays editable.</small></div>`;
}
/* another quotation picked: fields not typed over follow it */
function kdQuotePick(doc, id) {
  if (!KDS.g || !KDS.vals[doc] || (KDS.qpick[doc] || 0) === id) return;
  const old = KDS.defs[doc], cur = KDS.vals[doc];
  KDS.qpick[doc] = id;
  const defs = KDS.defs[doc] = KD.defaults(doc, kdCtx(KDS.g, doc));
  kdFields(doc).forEach(f => { if (f.k !== 'date' && kdT(cur[f.k]) === kdT(old[f.k])) { cur[f.k] = defs[f.k] ?? ''; const el = $('#kdf_' + f.k); if (el) el.value = cur[f.k]; } });
  kdMarks(); kdLayout();
}
const kdPageCount = doc => (KDS.lay[doc] && KDS.lay[doc].pages) || KD.DOCS[doc].pages || 1;
/* the paper's name: the bank agreement also says which paper it is set for (the KD.DOCS.bag paper switch) */
const kdPaperName = (doc, v) => KD.DOCS[doc].file + (doc === 'bag' ? ((v || {}).paper === 'plain' ? ' (plain paper)' : ' (stamp paper)') : '');
const kdPvLabel = (doc, n) => `A4${n > 1 ? ' · ' + n + ' pages' : ''} · ${esc(kdPaperName(doc, KDS.vals[doc]))}`;
function kdPagesHtml(doc, n) {
  const P = KD.PAGES[KD.DOCS[doc].page];
  return Array.from({ length: n }, (_, i) => `<div class="kd-pvs"${i ? '' : ' id="kdpvs"'} style="aspect-ratio:${P.w}/${P.h}"><div class="kd-page"${i ? '' : ' id="kdpage"'} style="width:${P.w}px;height:${P.h}px;background-image:url('${P.png}')">${i ? '' : '<p class="kd-load">Loading preview…</p>'}</div></div>`).join('');
}
function kdGroup(doc, gr, w) {
  if (gr.admin && !kdIsAdmin()) return '';
  const share = gr.fields.some(f => f.share);
  return `<section class="kd-sec"><h3>${esc(gr.g)}</h3><div class="kd-grid">${gr.fields.map(f => kdField(doc, f)).join('')}</div>
    ${share ? `<div class="kd-gf"><small>Company details, the same for every customer.</small>${w ? '<button type="button" class="btn sec sm" data-a="def" title="Use the vendor and signatory details shown here for every customer">Save as default</button>' : ''}</div>` : ''}</section>`;
}
function kdField(doc, f) {
  const v = esc(KDS.vals[doc][f.k] ?? ''), id = 'kdf_' + f.k, a = `id="${id}" data-k="${f.k}"`;
  if (f.t === 'paper') { /* the bank agreement's paper (KD.DOCS.bag): two buttons, '' = e-Stamp paper, 'plain' = plain A4; no "edited" or "missing" marks */
    const plain = KDS.vals[doc][f.k] === 'plain', b = (pv, l, on) => `<button type="button" data-a="paper" data-v="${pv}"${on ? ' class="on"' : ''} aria-pressed="${on}">${l}</button>`;
    return `<div class="kd-f kd-full kd-paper" id="kdpaper"><div class="kd-lh"><span class="kd-pl" id="kdpl">${esc(f.l)}</span></div>
      <div class="kd-seg" role="group" aria-labelledby="kdpl">${b('', 'Stamp paper (₹50)', !plain)}${b('plain', 'Plain paper', plain)}</div>
      <small>${plain ? 'Plain A4 paper: the agreement starts at the top of page 1.' : 'For the ₹50 e-Stamp paper: the top of page 1 is left empty for the stamp.'}</small></div>`;
  }
  if (f.t === 'check') { /* a tick box ('1' / ''); no "edited" or "missing" marks (no data-f) */
    const on = !!kdT(KDS.vals[doc][f.k]), so = kdSoRefs();
    return `<div class="kd-f kd-full kd-chk"><label for="${id}"><input type="checkbox" ${a}${on ? ' checked' : ''}${!so && !on ? ' disabled' : ''}><span>${esc(f.l)}</span></label>
      <small>${so ? 'Off unless ticked: for a report sent by email, so it need not be printed, signed and scanned. Only admins see this.'
        : 'Upload the seal and signature first: Quotations › gear › Quotation settings › Seal and signature.'}</small></div>`;
  }
  const inp = f.t === 'area' ? `<textarea ${a} rows="${f.rows || 2}">${v}</textarea>`
    : f.t === 'opts' ? `<select ${a}>${f.opts.map(o => { const [ov, ol] = Array.isArray(o) ? o : [o, o]; return `<option value="${esc(ov)}"${ov === KDS.vals[doc][f.k] ? ' selected' : ''}>${esc(ol)}</option>`; }).join('')}</select>`
    : f.t === 'date' ? `<div class="kd-date"><input ${a} type="date" value="${v}"><button type="button" class="btn sec sm" data-a="today">Today</button></div><small class="kd-dh" id="kddh"></small>`
    : `<input ${a} value="${v}">`;
  const mark = f.t === 'date' ? '' : `<span class="kd-mark">edited</span><button type="button" class="kd-rs" data-a="reset" data-k="${f.k}" aria-label="Reset ${esc(f.l)}"><i class="i i-undo"></i></button>`;
  return `<div class="kd-f${f.t === 'area' ? ' kd-full' : ''}" data-f="${f.k}"><div class="kd-lh"><label for="${id}">${esc(f.l)}</label>${mark}</div>${inp}</div>`;
}

/* ---- edits: marks, "Still empty", saved state ---- */
function kdOnInput(e) {
  const el = e.target;
  if (el.id === 'kdq') { if (e.type === 'input') kdFind(); return; }
  if (el.id === 'kdqpick') { if (kdDoc()) kdQuotePick(kdDoc(), +el.value || 0); return; }
  const doc = kdDoc(), k = el.dataset.k, val = el.type === 'checkbox' ? (el.checked ? '1' : '') : el.value;
  if (!doc || !k || !KDS.vals[doc] || KDS.vals[doc][k] === val) return;
  KDS.vals[doc][k] = val; kdMarks(); kdLayoutSoon();
}
function kdSet(doc, k, v) {
  KDS.vals[doc][k] = v;
  const el = $('#kdf_' + k); if (el) { el.value = v; el.focus(); }
  kdMarks(); kdLayout();
}
/* KD.empty's labels (field order) grouped as on the form, so "Make" says whose: "SPV module: Make, Type · Inverter: Serial No" */
function kdMissing(doc, v) {
  const miss = KD.empty(doc, v), out = []; let j = 0;
  kdFields(doc).forEach(f => {
    if (j >= miss.length || f.l !== miss[j] || kdT(v[f.k])) return;
    j++;
    const last = out[out.length - 1];
    if (last && last.g === f.g) last.ls.push(f.l); else out.push({ g: f.g, ls: [f.l] });
  });
  return out.map(x => x.g + ': ' + x.ls.join(', ')).concat(miss.slice(j));
}
function kdMarks() {
  const doc = kdDoc(), e = $('#kdempty'); if (!doc || !e || !KDS.vals[doc]) return;
  const v = KDS.vals[doc], d = KDS.defs[doc];
  $$('#kd [data-f]').forEach(el => {
    const k = el.dataset.f, ed = k !== 'date' && kdT(v[k]) !== kdT(d[k]), rs = $('.kd-rs', el);
    el.classList.toggle('kd-ed', ed); el.classList.toggle('kd-miss', k !== 'ref' && !kdT(v[k]));
    if (rs) rs.title = ed ? 'Reset to: ' + (kdT(d[k]) || '(empty)') : '';
  });
  const miss = kdMissing(doc, v);
  e.hidden = !miss.length;
  const toProfile = kdFields(doc).some(f => f.src) && canW('customers');
  e.innerHTML = miss.length ? `<i class="i i-alert"></i><span><b>Still empty:</b> ${esc(miss.join(' · '))}. ${toProfile ? 'Type them here (saving also fills them in the customer profile), fill them in the profile' : 'Fill them in the customer profile'}, or write them by hand on the printout.</span>` : '';
  const sv = (KDS.g.saved || {})[doc], dh = $('#kddh');
  if (dh) dh.textContent = sv && kdT(v.date) && v.date === (sv.data || {}).date && v.date !== today() ? 'The date of the saved copy: reprints keep it.' : '';
  kdState();
}
const kdWhen = sv => { const d = new Date(String(sv.updated || '').replace(' ', 'T') + 'Z');
  return (isNaN(d) ? '' : d.toLocaleString('en-GB', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })) + (sv.updated_by ? ' by ' + sv.updated_by : ''); };
function kdState() {
  const s = $('#kdstate'), doc = kdDoc(); if (!s || !doc || !KDS.g) return;
  const w = canW(KB().perm), sv = (KDS.g.saved || {})[doc], v = KDS.vals[doc], base = KDS.base[doc];
  const dirty = w && (kdFields(doc).some(f => kdT(v[f.k]) !== kdT(base[f.k])) || (KD_QDOCS.includes(doc) && (KDS.qpick[doc] || 0) !== kdSavedPick(KDS.g, doc)));
  s.textContent = dirty ? 'Unsaved changes' : sv ? 'Saved ' + kdWhen(sv) : w ? 'Not saved yet' : '';
  s.classList.toggle('kd-dirty', dirty);
}

/* ---- preview: the template picture with one span per text op, in PDF points, scaled to the box width ---- */
function kdLayout() {
  clearTimeout(KDS.t);
  const doc = kdDoc(), pg = $('#kdpage'); if (!doc || !pg || !KDS.g || !KDS.measure) return;
  const L = KDS.lay[doc] = KD.layout(doc, KDS.vals[doc], KDS.measure, kdSo());
  const rgb = c => c ? `rgb(${c.map(x => Math.round(x * 255)).join(',')})` : '#000', so = kdSoRefs() || {};
  const opHtml = o => o.img ? `<img class="kd-im" src="${esc(qmImgUrl(so[o.img]))}" alt="" style="left:${o.x}px;top:${o.y}px;width:${o.w}px;height:${o.h}px;object-position:${o.al === 'r' ? 'right' : o.al === 'c' ? 'center' : 'left'} bottom${o.o ? ';opacity:' + o.o : ''}">`
    : o.rc ? `<i class="kd-ln" style="left:${o.rc[0]}px;top:${o.rc[1]}px;width:${o.rc[2]}px;height:${o.rc[3]}px;background:${rgb(o.fill)}"></i>`
    : o.ln && o.ln[0] !== o.ln[2] && o.ln[1] !== o.ln[3] /* a slanted line (the tick in a box): a thin bar turned to its angle */
      ? `<i class="kd-ln" style="left:${o.ln[0]}px;top:${o.ln[1] - (o.w || .5) / 2}px;width:${Math.hypot(o.ln[2] - o.ln[0], o.ln[3] - o.ln[1])}px;height:${o.w || .5}px;transform-origin:0 50%;transform:rotate(${Math.atan2(o.ln[3] - o.ln[1], o.ln[2] - o.ln[0])}rad);background:${rgb(o.c)}"></i>`
    : o.ln ? `<i class="kd-ln" style="left:${Math.min(o.ln[0], o.ln[2]) - (o.w || .5) / 2}px;top:${Math.min(o.ln[1], o.ln[3]) - (o.w || .5) / 2}px;width:${Math.abs(o.ln[2] - o.ln[0]) + (o.w || .5)}px;height:${Math.abs(o.ln[3] - o.ln[1]) + (o.w || .5)}px;background:${rgb(o.c)}"></i>`
    : `<span style="left:${o.x}px;top:${+(o.y - 0.8 * o.s).toFixed(2)}px;font:${/B$/.test(o.f) ? '700 ' : ''}${o.s}px ${KD_FONT[o.f]}${o.u ? ';text-decoration:underline' : ''}${o.ws ? kdJust(o) : ''}${o.c ? ';color:' + rgb(o.c) : ''}">${esc(o.t)}</span>`;
  const n = Math.max(1, ...L.ops.map(o => (o.p || 0) + 1));
  if ($$('#kdpv .kd-page').length !== n) { /* the agreement grew or shrank by a page */
    $('#kdpvsc').innerHTML = kdPagesHtml(doc, n); kdScale();
    if (KDS.ro) { KDS.ro.disconnect(); KDS.ro.observe($('#kdpvs')); }
  }
  $('#kdpvn').innerHTML = kdPvLabel(doc, n); /* the page count, and the bank agreement's paper */
  $$('#kdpv .kd-page').forEach((el, i) => { el.innerHTML = L.ops.filter(o => (o.p || 0) === i).map(opHtml).join(''); });
  $('#kdwarn').hidden = !L.overflow;
  const b = $('#kdpdf'); if (b && !KDS.busy) { b.disabled = L.overflow; b.title = L.overflow ? 'Too much text to fit on the page: shorten the longest field first' : ''; }
}
/* a justified line (ws): stretched by the browser to the PDF's width, so it ends at the margin whatever the screen font's widths */
const kdJust = o => `;width:${(KDS.measure(o.t, o.f, o.s) + (o.t.split(' ').length - 1) * o.ws).toFixed(2)}px;white-space:nowrap;text-align:justify;text-align-last:justify`;
const kdLayoutSoon = () => { clearTimeout(KDS.t); KDS.t = setTimeout(kdLayout, 120); };
/* the box keeps the page's aspect ratio in CSS, so scaling never changes the layout (no resize loop) */
function kdScale() {
  const wr = $('#kdpvs'), pg = $('#kdpage'), doc = kdDoc(); if (!wr || !pg || !doc || !wr.clientWidth) return;
  const k = `scale(${wr.clientWidth / KD.PAGES[KD.DOCS[doc].page].w})`;
  $$('#kdpv .kd-page').forEach(el => { el.style.transform = k; });
}
function kdPvToggle() {
  KDS.pv = !KDS.pv;
  $('#kd').classList.toggle('kd-onpv', KDS.pv);
  $('#kdpvt span').textContent = (KDS.pv ? 'Hide' : 'Show') + ' preview';
  if (KDS.pv) { kdScale(); $('#kdpv').scrollIntoView({ behavior: 'smooth', block: 'start' }); }
}

/* ---- customer picker ---- */
function kdFind() {
  const box = $('#kdres'), q = $('#kdq'); if (!box || !q) return;
  const t = q.value.trim().toLowerCase(), dg = t.replace(/\D/g, '');
  if (!t) { kdFindClose(); return; }
  box.hidden = false;
  if (!KDS.cs) { box.innerHTML = '<p class="kd-none">Loading customers…</p>'; if (KDS.csP) KDS.csP.then(() => { if ($('#kdq') === q && q.value.trim()) kdFind(); }); return; }
  const num = s => String(s || '').replace(/\D/g, '');
  const hit = KDS.cs.filter(c => (String(c.name || '') + ' ' + String(c.phone || '') + ' ' + String(c.consumer_no || '')).toLowerCase().includes(t)
    || (dg.length >= 3 && (num(c.phone).includes(dg) || num(c.consumer_no).includes(dg)))).slice(0, 20);
  box.innerHTML = hit.map(c => `<button type="button" data-a="pick" data-id="${+c.id}"><b>${esc(c.name)}</b><small>${esc([c.phone, c.consumer_no && 'Consumer no. ' + c.consumer_no, c.district].filter(Boolean).join(' · '))}</small></button>`).join('')
    || '<p class="kd-none">No customer matches.</p>';
}
function kdFindClose() { const r = $('#kdres'); if (r) { r.hidden = true; r.innerHTML = ''; } }
function kdPick(id) {
  const q = $('#kdq'); kdFindClose(); if (q) { q.value = ''; q.blur(); }
  if (id > 0 && id !== KDS.id) location.hash = KB().hash + id;
}
function kdOnKey(e) {
  const res = $('#kdres'), q = $('#kdq'); if (!res || !q) return;
  const items = $$('button', res), i = items.indexOf(document.activeElement);
  if (e.target === q) {
    if (e.key === 'Enter') { e.preventDefault(); if (items[0]) kdPick(+items[0].dataset.id); }
    else if (e.key === 'ArrowDown' && items[0]) { e.preventDefault(); items[0].focus(); }
    else if (e.key === 'Escape') { q.value = ''; kdFindClose(); }
  } else if (i >= 0) {
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); const n = i + (e.key === 'ArrowDown' ? 1 : -1); (n < 0 ? q : items[Math.min(n, items.length - 1)]).focus(); }
    else if (e.key === 'Escape') { q.focus(); kdFindClose(); }
  }
}

/* ---- buttons ---- */
function kdOnClick(e) {
  const b = e.target.closest('button'); if (!b) return;
  if (b.id === 'kdpdf') return kdPdf();
  if (b.id === 'kdsave') return kdSave();
  if (b.id === 'kdall') return kdSaveAll();
  if (b.id === 'kdpvt') return kdPvToggle();
  const a = b.dataset.a, doc = kdDoc();
  if (a === 'pick') return kdPick(+b.dataset.id);
  if (!doc || !KDS.vals[doc]) return;
  if (a === 'reset') return kdSet(doc, b.dataset.k, KDS.defs[doc][b.dataset.k] ?? '');
  if (a === 'today') return kdSet(doc, 'date', today());
  if (a === 'paper') return kdPaper(doc, b.dataset.v || '');
  if (a === 'def') return kdDefaults();
}
/* the agreement's paper switched: the buttons, the preview and the PDF follow; Save keeps it with the agreement */
function kdPaper(doc, v) {
  const f = kdFields(doc).find(x => x.k === 'paper'), el = $('#kdpaper');
  if (!f || (KDS.vals[doc].paper || '') === v) return;
  KDS.vals[doc].paper = v;
  if (el) { el.outerHTML = kdField(doc, f); const on = $('#kdpaper button.on'); if (on) on.focus(); }
  kdMarks(); kdLayout();
}
/* what a save or a PDF uses, taken when the button is pressed: a customer switch meanwhile cannot mix two customers */
const kdSnap = doc => ({ doc, g: KDS.g, id: KDS.id, vals: Object.assign({}, KDS.vals[doc]), defs: KDS.defs[doc], qpick: (KDS.qpick || {})[doc] || 0 });
async function kdSaveDoc(s) {
  /* fields that are also profile fields (src): what was typed for an empty profile field goes into the profile too */
  const data = KD.overrides(s.doc, s.vals, s.defs), fill = canW('customers') ? KD.fill(s.doc, data, kdCtx(s.g, s.doc)) : [];
  if (KD_QDOCS.includes(s.doc) && s.qpick) data.quote_id = s.qpick; /* the quotation picked for this agreement: a reprint uses the same one */
  const r = await api(KB().api, 'save', Object.assign({ customer_id: s.id, doc: s.doc, data }, fill.length ? { fill } : {}));
  (s.g.saved = s.g.saved || {})[s.doc] = r.saved;
  if (r.customer && r.plant) kdProfileFilled(s.g, r);
  if (KDS.g === s.g) {
    const base = KDS.base[s.doc] = KD.values(s.doc, kdCtx(s.g, s.doc), r.saved && r.saved.data), cur = KDS.vals[s.doc];
    /* a value now kept in the profile shows as the profile writes it ("3kw" -> "3 KW"), unless it was typed over meanwhile */
    (r.filled || []).forEach(k => { if (cur && cur[k] === s.vals[k] && cur[k] !== base[k]) { cur[k] = base[k]; const el = $('#kdf_' + k); if (el && kdDoc() === s.doc) el.value = base[k]; } });
    kdMarks(); if (r.filled && r.filled.length && kdDoc() === s.doc) kdLayoutSoon();
  }
  return r;
}
/* the profile changed under the open customer: new defaults everywhere; a document without unsaved edits follows them */
function kdProfileFilled(g, r) {
  const docs = Object.keys(KDS.vals).filter(d => KD.DOCS[d]);
  const clean = KDS.g === g ? docs.filter(d => !kdFields(d).some(f => kdT(KDS.vals[d][f.k]) !== kdT((KDS.base[d] || {})[f.k]))) : [];
  g.customer = r.customer; g.plant = r.plant;
  if (KDS.g !== g) return;
  docs.forEach(d => {
    const ctx = kdCtx(g, d);
    KDS.defs[d] = KD.defaults(d, ctx); KDS.base[d] = KD.values(d, ctx, ((g.saved || {})[d] || {}).data);
    if (clean.includes(d)) KDS.vals[d] = Object.assign({}, KDS.base[d]);
  });
}
/* " · also saved in the customer profile: Transformer, GPS" for the toast */
const kdFilledNote = (doc, r) => r && r.filled && r.filled.length
  ? ' · also saved in the customer profile: ' + r.filled.map(k => (kdFields(doc).find(f => f.k === k) || { l: k }).l).join(', ') : '';
async function kdSave() {
  const doc = kdDoc(), b = $('#kdsave'); if (!doc || !KDS.g || !b || KDS.busy) return;
  KDS.busy = true; b.disabled = true; b.textContent = 'Saving…';
  try { const s = kdSnap(doc), r = await kdSaveDoc(s); let kept = false;
    /* KSEB papers: a PDF copy is kept on every save too (project › KSEB documents), not only on a download */
    if (KDS.book === 'kseb') { try { kept = !!(await docKeep(s.id, 'kseb:' + doc, 'KSEB · ' + KD.DOCS[doc].file, kdFileName(doc, s.g), await kdBuild(doc, s.vals, s.g))); } catch (e) { } }
    toast(KD.DOCS[doc].file + ' saved' + (kept ? ' · PDF copy kept' : '') + kdFilledNote(doc, r)); } catch (e) { kdErr(e); }
  finally { KDS.busy = false; b.disabled = false; b.textContent = 'Save'; }
}
/* Save all to project: every paper of this page (KSEB or bank) is made as it stands now and its PDF copy is kept for the
   customer — they show on the project's KSEB documents tab. Papers with unsaved changes are saved first (with edit rights).
   A paper that cannot be made (too much text) is skipped and named; nothing is downloaded. */
async function kdSaveAll() {
  const b = $('#kdall'); if (!b || !KDS.g || KDS.busy) return;
  const book = KDS.book, docs = KB().tabs.map(t => t[0]).filter(d => KD.DOCS[d] && KDS.vals[d]), old = b.innerHTML, w = canW(KB().perm);
  const done = [], skipped = [];
  KDS.busy = true; b.disabled = true;
  try {
    for (let i = 0; i < docs.length; i++) { const d = docs[i], s = kdSnap(d), name = kdFileName(d, s.g, s.vals);
      b.innerHTML = `<i class="i i-folder"></i>Saving ${i + 1} of ${docs.length}…`;
      try {
        const bytes = await kdBuild(d, s.vals, s.g);
        if (w && kdFields(d).some(f => kdT(s.vals[f.k]) !== kdT((KDS.base[d] || {})[f.k]))) await kdSaveDoc(s); /* typed changes are kept with the paper */
        if (await docKeep(s.id, kdGen(book) + ':' + d, kdLabel(book) + ' · ' + KD.DOCS[d].file, name, bytes)) done.push(d); else skipped.push(KD.DOCS[d].tab);
      } catch (e) { skipped.push(KD.DOCS[d].tab); if (!e || !e.error) console.error(e); }
    }
    toast(`${done.length} of ${docs.length} papers saved to the project’s KSEB documents` + (skipped.length ? ' · not saved: ' + skipped.join(', ') : ''), !done.length);
  } finally { KDS.busy = false; b.innerHTML = old; b.disabled = false; kdMarks(); }
}
/* PDF bytes for one document from the given values (no saving, no download) */
async function kdBuild(doc, vals = KDS.vals[doc], g = KDS.g) {
  const m = await kdMeasure(), L = KD.layout(doc, vals, m, kdSo(g));
  if (L.overflow) throw new Error('Too much text to fit — shorten the longest field');
  const [lib, tpl, pics] = await Promise.all([kdLibs(), kdTpl(KD.DOCS[doc].page), kdPics(L.ops, g)]);
  return KD.buildPdf(lib, tpl.slice(0), L.ops, pics);
}
const kdFileName = (doc, g, v) => (kdPaperName(doc, v) + ' - ' + (kdT(g.customer && g.customer.name) || 'Customer'))
  .replace(/[\\/:*?"<>|\u0000-\u001f]+/g, '-').replace(/\s+/g, ' ').trim().slice(0, 180) + '.pdf';
function kdSaveFile(bytes, name) {
  const url = URL.createObjectURL(new Blob([bytes], { type: 'application/pdf' })), a = document.createElement('a');
  a.href = url; a.download = name; document.body.appendChild(a); a.click(); a.remove();
  setTimeout(() => URL.revokeObjectURL(url), 30000);
}
/* Download PDF: with edit rights the changed fields and the date are saved first, so a reprint matches this copy */
async function kdPdf() {
  const doc = kdDoc(), b = $('#kdpdf'); if (!doc || !KDS.g || !b || KDS.busy) return;
  const s = kdSnap(doc), name = kdFileName(doc, s.g, s.vals), old = b.innerHTML;
  KDS.busy = true; b.disabled = true; b.innerHTML = '<i class="i i-download"></i>Making PDF…';
  try {
    const bytes = await kdBuild(doc, s.vals, s.g); /* build first (it refuses overflow): a failed template fetch or build stores nothing */
    const r = canW(KB().perm) ? await kdSaveDoc(s) : null;
    kdSaveFile(bytes, name);
    const kept = await docKeep(s.id, kdGen(KDS.book) + ':' + doc, kdLabel(KDS.book) + ' · ' + KD.DOCS[doc].file, name, bytes); /* a copy for the project's KSEB documents tab; the vendor-customer agreement also shows on the customer's Documents page */
    const inDocs = kdGen(KDS.book) + ':' + doc === 'bank:bag';
    toast(name + ' downloaded' + (kept ? (inDocs ? ' · saved in the customer’s Documents' : ' · copy kept on the project’s KSEB documents tab') : inDocs ? ' · it could NOT be saved in the customer’s Documents, try again' : '') + kdFilledNote(doc, r), inDocs && !kept);
  } catch (e) { kdErr(e); }
  finally { KDS.busy = false; b.innerHTML = old; b.disabled = !!(KDS.lay[doc] || {}).overflow; }
}
/* Save as default: the vendor and signatory fields become the company defaults (settings kseb_defaults) */
async function kdDefaults() {
  const g = KDS.g, v = KDS.vals.wcr, d = KDS.defs.wcr; if (!g || !v || KDS.busy) return;
  const fs = kdFields('wcr').filter(f => f.share), ch = fs.filter(f => kdT(v[f.k]) !== kdT(d[f.k]));
  if (!ch.length) { toast('These are already the company defaults'); return; }
  if (!await ask('Use these details for every customer from now on?\n\n' + ch.map(f => f.g + ' · ' + f.l + ': ' + (kdT(v[f.k]) || '(empty)')).join('\n'))) return;
  const data = {}; fs.forEach(f => { data[f.k] = kdT(v[f.k]); });
  KDS.busy = true;
  try {
    const r = await api('kseb', 'defaults_save', { data });
    g.defaults = r.defaults;
    if (KDS.g === g) { kdPrep(); kdMarks(); }
    toast('Saved as the company default');
  } catch (e) { kdErr(e); } finally { KDS.busy = false; }
}

/* ---- leaving with unsaved edits (same pattern as the quotation maker in app22.js): switching customer, or leaving the page ---- */
const kdDirty = () => canW(KB().perm) && !!KDS.g && Object.keys(KDS.vals).some(d => KD.DOCS[d] && kdFields(d).some(f => kdT(KDS.vals[d][f.k]) !== kdT((KDS.base[d] || {})[f.k])));
(() => {
  const prev = window.onhashchange;
  window.onhashchange = e => {
    if (kdOn() && KDS.hash && location.hash !== KDS.hash && kdDirty()) {
      if (!confirm('This document has changes that are not saved.\n\nLeave without saving?')) { history.replaceState(null, '', KDS.hash); return; }
    }
    return prev ? prev.call(window, e) : undefined;
  };
  addEventListener('beforeunload', e => { if (kdOn() && kdDirty()) { e.preventDefault(); e.returnValue = ''; } });
})();

/* ---- Project page › KSEB documents: the papers made in the CRM (kept copies) + the submission checklist ---- */
/* Ready = the paper is made in the CRM (set automatically when its PDF copy is saved), not handed in yet */
const KSD_ST = { Pending: ['', 'Pending'], Ready: ['y', 'Ready'], Submitted: ['b', 'Submitted'], Approved: ['g', 'Approved'], NA: ['n', 'Not needed'] };
function ksebDocsTab(p, wc) {
  const cid = p.customer_id, days = +p.kseb_days || 200, papers = {};
  (p.kseb_papers || []).forEach(f => { const g = String(f.gen || ''); if (g && !papers[g]) papers[g] = f; }); /* newest first */
  /* bank papers (loan projects): listed when the project has a loan or a bank paper is already saved */
  const bankOn = canR('loans') && (p.loan === 'Yes' || Object.keys(papers).some(g => g.indexOf('bank:') === 0));
  const list = KD_TABS.filter(t => KD.DOCS[t[0]]).map(t => ['kseb', t[0], t[1]]).concat(bankOn ? BK_TABS.filter(t => KD.DOCS[t[0]]).map(t => ['bank', t[0], t[1]]) : []).concat(canR('loans') ? MN_TABS.filter(t => KD.DOCS[t[0]]).map(t => ['mnre', t[0], t[1]]) : []);
  const nSaved = list.filter(t => papers[kdGen(t[0]) + ':' + t[1]]).length, files = p.files || [], nUp = files.filter(f => f.kind === 'kseb').length;
  const card = ([book, k, name]) => { const f = papers[kdGen(book) + ':' + k], left = f ? docLeft(f) : 0, keep = f ? docDays(f) : 0, canMake = canR(KD_BOOKS[book].perm);
    return `<div class="ksd-p ${f ? 'on' : ''}"><span class="ksd-ic"><i class="i i-${f ? 'file' : 'clock'}"></i></span><div class="ksd-t"><b>${esc(name)}${book === 'bank' ? ' <span class="ksd-bk">Bank</span>' : book === 'mnre' ? ' <span class="ksd-bk">MNRE</span>' : ''}</b>
      ${f ? `<small>Saved ${dmy(f.created)}${f.user ? ' · ' + esc(f.user) : ''}</small><small class="${left <= 30 ? 'dexp' : 'mut'}" title="${docRun(f) ? `Not deleted while the project is running. Kept ${keep} days after it is completed.` : keep ? `Kept ${keep} days from the day it was saved, then moved to the Recycle bin. Making the paper again starts a new ${keep} days.` : 'Kept until someone deletes it. It is on the customer’s Documents page too.'}">${docRun(f) ? 'Kept while the project runs' : !keep ? 'Kept until deleted' : left > 0 ? left + ' days left' : 'Due for deletion'}</small>` : '<small class="mut">Not made yet</small>'}</div>
      <div class="ksd-a">${f ? `<a class="ib" href="api.php?m=files&a=get&id=${f.id}&v=1" target="_blank" rel="noopener" title="View the saved PDF" aria-label="View ${esc(name)}"><i class="i i-eye"></i></a><a class="ib" href="api.php?m=files&a=get&id=${f.id}&dl=1" title="Download the saved PDF" aria-label="Download ${esc(name)}"><i class="i i-download"></i></a>` : ''}
        ${canMake ? (f ? `<button type="button" class="ib" data-kdgo="${k}" data-kdbook="${book}" title="Modify — open the paper, change it and save it again" aria-label="Modify ${esc(name)}"><i class="i i-pencil"></i></button>` : `<button type="button" class="btn sm sec" data-kdgo="${k}" data-kdbook="${book}">Make</button>`) : ''}
        ${f && canW('files') ? `<button type="button" class="ib ksd-del" data-kddel="${f.id}" data-kdname="${esc(name)}" title="Delete the saved copy (it goes to the Recycle bin; the paper can be made again)" aria-label="Delete the saved ${esc(name)}"><i class="i i-trash"></i></button>` : ''}</div></div>`; };
  const items = p.checklist_kseb || [], cnt = s => items.filter(i => i.status === s).length, done = cnt('Approved') + cnt('NA');
  const row = (i, n) => { const fs = files.filter(f => f.kind === 'kseb' && f.item === i.item), st = KSD_ST[i.status] ? i.status : 'Pending';
    return `<div class="chk ksd-r st-${KSD_ST[st][0] || 'p'}" data-kind="kseb" data-n="${n}"><span class="ksd-d">${st === 'Approved' ? '<i class="i i-check"></i>' : ''}</span>
      <div class="ksd-n"><b>${esc(i.item)}</b>${fs.map(f => `<small>${fileLink(f)}</small>`).join('')}</div>
      <select data-f="status" ${wc ? '' : 'disabled'} aria-label="Status of ${esc(i.item)}">${Object.keys(KSD_ST).map(s => `<option value="${s}" ${st === s ? 'selected' : ''}>${KSD_ST[s][1]}</option>`).join('')}</select>
      <input type="date" data-f="date" value="${esc(i.date)}" ${wc ? '' : 'disabled'} aria-label="Date"><input data-f="notes" placeholder="Notes" value="${esc(i.notes)}" ${wc ? '' : 'disabled'}>
      ${canW('files') ? `<button class="ib ksd-u" data-up="kseb|${n}" title="Upload a file for this item" aria-label="Upload a file for ${esc(i.item)}"><i class="i i-upload"></i></button>` : '<span></span>'}</div>`; };
  const nZip = nSaved + nUp, zip = canR('files') ? (nZip ? `<a class="btn sm sec" href="api.php?m=files&a=zip&customer_id=${cid}&set=kseb&project_id=${p.id}" title="One ZIP with the ${nSaved} saved paper${nSaved === 1 ? '' : 's'}${nUp ? ` and the ${nUp} file${nUp === 1 ? '' : 's'} uploaded on the checklist` : ''}"><i class="i i-download"></i> Download all (ZIP)</a>`
    : '<button class="btn sm sec" type="button" disabled title="Nothing is saved yet"><i class="i i-download"></i> Download all (ZIP)</button>') : '';
  return `<div class="card ksd"><div class="ch"><h3>KSEB papers made in the CRM</h3><span class="pill ${nSaved === list.length ? 'g' : ''}">${nSaved} of ${list.length} saved</span><span class="sp"></span>${zip}${canR('checklist') ? `<a class="btn sm" href="#/kseb/${cid}"><i class="i i-clipboard"></i> Open KSEB documentation</a>` : ''}</div>
    <p class="ksd-h">A PDF copy of each paper is saved here automatically whenever it is saved or downloaded on the KSEB documentation page — or all at once with <b>Save all to project</b> there. A KSEB paper is kept for ${days} days, then moved to the Recycle bin; making the paper again replaces the copy and starts the time again.</p>
    <div class="ksd-g">${list.map(card).join('')}</div></div>
   <div class="card ksd u-mt12"><div class="ch"><h3>Submission checklist</h3><span class="sp"></span>${[['Pending', ''], ['Ready', 'y'], ['Submitted', 'b'], ['Approved', 'g'], ['NA', '']].map(([s, c]) => cnt(s) ? `<span class="pill ${c}">${cnt(s)} ${KSD_ST[s][1].toLowerCase()}</span>` : '').join('')}<b class="ksd-c">${done}/${items.length}</b></div>
    <div class="prog" style="margin:2px 0 6px"><i style="width:${items.length ? done / items.length * 100 : 0}%"></i></div>
    <p class="ksd-h u-m0_0_4">A line turns <b>Ready</b> by itself when its paper is saved above. Set it to Submitted when the paper is handed in at the KSEB office.</p>
    ${items.map(row).join('')}${otherChkFiles('kseb', items, files)}</div>`;
}
function ksebDocsBind(p) {
  /* delete a saved copy: Recycle bin first, as every delete; what was typed into the paper stays, so it can be made again */
  $$('[data-kddel]').forEach(b => b.onclick = async () => {
    if (!await ask(`Delete the saved copy of “${b.dataset.kdname}”?\n\nIt goes to the Recycle bin. The paper itself is not lost: it can be made again from KSEB documentation.`)) return;
    b.disabled = true; try { await api('files', 'delete', { id: +b.dataset.kddel }); toast(b.dataset.kdname + ' — saved copy deleted'); route(); } catch (e) { b.disabled = false; } });
  $$('[data-kdgo]').forEach(b => b.onclick = () => { const book = KD_BOOKS[b.dataset.kdbook] ? b.dataset.kdbook : 'kseb'; TAB[book] = b.dataset.kdgo; location.hash = KD_BOOKS[book].hash + p.customer_id; }); }
