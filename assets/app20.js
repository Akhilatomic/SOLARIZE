/* Quotation maker: pure calculations (no DOM, no network). Browser: global QM. Node: module.exports. */
var QM = (function () {
  var Q = {};
  Q.CATS = ['panels', 'inverter', 'optimiser', 'acdb', 'dcdb', 'dccable', 'accable', 'isolator', 'meter', 'parts', 'earthing', 'la', 'structure', 'addstr', 'install'];
  /* customer scope (owner, 2026-11-25): walkway / ladder / sliding door for a sheet roof, paid by the customer. Printed in their own
     "charged extra" box under the items table (no amount), never in the items table, the warranties, the rates guide or the price */
  Q.SCOPE = ['addstr'];
  /* the customer-scope categories of ONE quotation: the Additional structure switch on its tab (doc.addstr_inc, owner 2026-12-01: "add a
     button to add the additional structure is included in the quotation amount") makes those lines our supply, so they print as ordinary
     rows in the items table and count in the rates guide; there is then no "charged extra" box */
  Q.scopeOf = function (doc) { return doc && doc.addstr_inc ? [] : Q.SCOPE; };
  /* the Additional structure cost (owner, 2026-12-09: "add option to add additional structure cost"): one typed amount for the included
     walkway / ladder / door, ADDED ON TOP of the package price (owner's choice). It counts only while the structure is included and at
     least one of its items is in the quotation (the same rule as calc.addstrInc); whole rupees, 0 to ADDSTR_MAX. lines = resolved lines
     (QM.resolve) or, without them, the doc's own items. api/quotemaker.php qm_gross() works it out the same way. */
  Q.ADDSTR_MAX = 1000000;
  Q.addstrCost = function (doc, lines) {
    if (!doc || !doc.addstr_inc) return 0;
    var src = lines || doc.items || {}, any = Q.SCOPE.some(function (c) { return (src[c] || []).length > 0; });
    var v = Math.round(Number(doc.addstr_cost)); return any && isFinite(v) ? Math.min(Q.ADDSTR_MAX, Math.max(0, v)) : 0;
  };
  /* printed row order: optimisers come before the inverter, as in the SolarEdge quotations (warranty boxes keep CATS order) */
  Q.rowsOf = function (scope) { scope = scope || Q.SCOPE; return ['panels', 'optimiser', 'inverter'].concat(Q.CATS.slice(3).filter(function (c) { return scope.indexOf(c) < 0; })); };
  Q.ROWS = Q.rowsOf(Q.SCOPE);
  /* sheet roof (owner, 2026-11-25: "structure is included - only additional works are customer scope - ladder / walkway / sliding door"):
     the elevated GI structure is our supply, a Mounting structure line like any other (row, warranty, price); only the walkway, ladder and
     sliding door (Additional structure, QM.SCOPE) are the customer's. A quotation is a sheet-roof one when it has an Additional structure
     line or a sheet-roof structure: then no StormShield page, and the sheet-roof page prints last. */
  Q.SHEET_PAGE = 'assets/quote/page-sheetroof.jpg';
  /* the same page when the Additional structure is included in the quotation amount: walkway and roof door tagged Included, no customer scope */
  Q.SHEET_PAGE_INC = 'assets/quote/page-sheetroof-inc.jpg';
  Q.isSheetStr = function (l) { return !!l && (l.code === 'as-elev-gi' || /sheet[- ]?roof|elevated/i.test([l.name, l.line, l.details].join(' '))); };
  Q.isSheetRoof = function (lines) { lines = lines || {}; return Q.SCOPE.some(function (c) { return (lines[c] || []).length > 0; }) || (lines.structure || []).some(Q.isSheetStr); };
  /* a quotation or template saved while the elevated GI structure was an Additional structure line still lists it there (owner, 2026-11-25:
     "remove this from customer scope"): it prints under Mounting structure, in place of a concrete-roof structure (which a sheet-roof
     quotation did not print then). Typed own lines stay where they are. Returns the same object when there is nothing to move. */
  var elevLine = function (l) { return !!l && l.pid != null && (l.code === 'as-elev-gi' || /elevated/i.test(String(l.name || ''))); };
  Q.fixLines = function (lines) {
    if (!lines || !Q.SCOPE.some(function (c) { return (lines[c] || []).some(elevLine); })) return lines;
    var moved = [], out = {};
    Q.SCOPE.forEach(function (c) { (lines[c] || []).forEach(function (l) { if (elevLine(l)) moved.push(Object.assign({}, l, { cat: 'structure' })); }); });
    var st = (lines.structure || []).filter(function (l) { return l.pid == null || Q.isSheetStr(l); });
    moved.forEach(function (l) { if (!st.some(function (s) { return s.pid != null && s.pid === l.pid; })) st.push(l); });
    Q.CATS.concat(Object.keys(lines).filter(function (k) { return Q.CATS.indexOf(k) < 0; })).forEach(function (c) {
      var ls = c === 'structure' ? st : Q.SCOPE.indexOf(c) >= 0 ? (lines[c] || []).filter(function (l) { return !elevLine(l); }) : lines[c];
      if (ls && ls.length) out[c] = ls;
    });
    return out;
  };
  /* main equipment rows = the big brand logos (main1 / main2). Optimisers count too, so a SolarEdge optimiser row shows the same logo size
     as the SolarEdge inverter row next to it (owner, 2026-11-25: "why the SolarEdge logo is different in size") */
  Q.MAIN = ['panels', 'optimiser', 'inverter'];
  Q.HDG_PAGE = 'assets/quote/page-stormshield.jpg';
  /* cover pages to choose from on the Customer tab (doc.cover = key; owner, 2026-11-25: "add option to select cover page from the list").
     The pictures are built from tools/qm_front; `kind` is printed after the plant size. A quotation saved with the first tick box has
     cover: true, which means the on-grid one. */
  Q.COVERS = [
    { k: 'ongrid', name: 'On-grid', sub: 'With solar vs coal power', pic: 'assets/quote/page-front.jpg', thumb: 'assets/quote/thumb-front.jpg', kind: 'on-grid' },
    { k: 'hybrid', name: 'Hybrid', sub: 'Lights on in a power cut', pic: 'assets/quote/page-front-hybrid.jpg', thumb: 'assets/quote/thumb-front-hybrid.jpg', kind: 'hybrid' },
    { k: 'solaredge', name: 'SolarEdge', sub: 'SolarEdge vs string inverter', pic: 'assets/quote/page-front-solaredge-black.jpg', thumb: 'assets/quote/thumb-front-solaredge-black.jpg', kind: 'SolarEdge', need: 'solaredge1',
      silver: { pic: 'assets/quote/page-front-solaredge-silver.jpg', thumb: 'assets/quote/thumb-front-solaredge-silver.jpg' } }, /* shows the panel too (owner, 2026-12-29): all-black, or silver-frame when the quotation has those */
    { k: 'solaredge3', name: 'SolarEdge 3-phase', sub: '5, 8 and 10 kW three-phase', pic: 'assets/quote/page-front-solaredge-3ph-black.jpg', thumb: 'assets/quote/thumb-front-solaredge-3ph-black.jpg', kind: 'SolarEdge three-phase', need: 'solaredge3',
      silver: { pic: 'assets/quote/page-front-solaredge-3ph-silver.jpg', thumb: 'assets/quote/thumb-front-solaredge-3ph-silver.jpg' } },
    { k: 'premium', name: 'Super premium', sub: 'All-black panels + SolarEdge 3-phase', pic: 'assets/quote/page-front-premium-light.jpg', thumb: 'assets/quote/thumb-front-premium-light.jpg', kind: 'SolarEdge three-phase', need: 'premium' },
    { k: 'micro', name: 'NeoBlack + TSUN micro', sub: 'NeoBlack panel + TSUN microinverter', pic: 'assets/quote/page-front-micro-tsun.jpg', thumb: 'assets/quote/thumb-front-micro-tsun.jpg', kind: 'TSUN microinverter', need: 'micro' },
    /* the 3 kW one: the TSUN GEN3 6-in-1 (TSOL-MS3000) in place of the 4-in-1 (owner, 2026-12-19: "new cover page for 3kw tsun and all black premier panel") */
    { k: 'micro3', name: 'NeoBlack + TSUN 3 kW', sub: 'NeoBlack panel + TSUN 6-in-1 microinverter', pic: 'assets/quote/page-front-micro-tsun3.jpg', thumb: 'assets/quote/thumb-front-micro-tsun3.jpg', kind: 'TSUN microinverter', need: 'micro3' },
    { k: 'microdeye', name: 'NeoBlack + Deye micro', sub: 'NeoBlack panel + Deye microinverter', pic: 'assets/quote/page-front-deye-micro.jpg', thumb: 'assets/quote/thumb-front-deye-micro.jpg', kind: 'Deye microinverter', need: 'microdeye' },
    /* the same three with ordinary silver-frame bifacial panels, so the cover matches the panel's look (owner, 2026-11-28: "similarly create
       cover page for normal silver frame panels. for all the coverpage so the user can choose relevent coverpage based on panel design") */
    { k: 'se3silver', name: 'Silver + SolarEdge 3-phase', sub: 'Silver-frame panel + SolarEdge 3-phase', pic: 'assets/quote/page-front-se3-silver.jpg', thumb: 'assets/quote/thumb-front-se3-silver.jpg', kind: 'SolarEdge three-phase', need: 'se3silver' },
    { k: 'tsunsilver', name: 'Silver + TSUN micro', sub: 'Silver-frame panel + TSUN microinverter', pic: 'assets/quote/page-front-tsun-silver.jpg', thumb: 'assets/quote/thumb-front-tsun-silver.jpg', kind: 'TSUN microinverter', need: 'tsunsilver' },
    { k: 'deyesilver', name: 'Silver + Deye micro', sub: 'Silver-frame panel + Deye microinverter', pic: 'assets/quote/page-front-deye-silver.jpg', thumb: 'assets/quote/thumb-front-deye-silver.jpg', kind: 'Deye microinverter', need: 'deyesilver' },
  ];
  /* the SolarEdge cover needs a SolarEdge inverter on the quotation (owner, 2026-11-25: "SolarEdge starts with 3 kW": the SE3000H is the
     smallest, so a 2 kW quotation can never be a SolarEdge one). A cover whose need is not met is not offered and does not print. */
  var seLine = function (l) { return !!l.needs_opt || /solar\s*edge/i.test([l.name, l.title, l.details].join(' ')); };
  var threeLine = function (l) { return /three[- ]?phase|3[- ]phase/i.test([l.name, l.title, l.details].join(' ')); };
  Q.isSolarEdge = function (lines) { return ((lines && lines.inverter) || []).some(seLine); };
  Q.isSolarEdge3 = function (lines) { return ((lines && lines.inverter) || []).some(function (l) { return seLine(l) && threeLine(l); }); };
  /* the super premium cover: Premier NeoBlack full-black panels with a three-phase SolarEdge inverter (owner, 2026-11-25: "solar edge 3 phase
     and premier all black panel - it is a super premium combination"; what matters is the all-black panel and module-level monitoring) */
  Q.isAllBlack = function (lines) { return ((lines && lines.panels) || []).some(function (l) { return /neo\s*black|(full|all)[- ]?black/i.test([l.name, l.title, l.details].join(' ')); }); };
  /* the all-black micro cover: Premier NeoBlack panels with TSUN GEN3 microinverters (owner, 2026-11-28: "create a cover page for t sun micro
     inverter and premier all black panel"). A TSUN-or-Deye choice line does not count: the cover shows and names TSUN only. */
  var tsunLine = function (l) { var t = [l.name, l.title, l.details].join(' '); return /\btsun\b/i.test(t) && !/deye/i.test(t); };
  Q.isTsun = function (lines) { return ((lines && lines.inverter) || []).some(tsunLine); };
  /* the 3 kW TSUN cover shows the 6-in-1 unit: a TSUN line that names a 6-in-1 model (TSOL-MS2400 to MS3300) or is a 3 kW item */
  Q.isTsun6 = function (lines) { return ((lines && lines.inverter) || []).some(function (l) { return tsunLine(l) && (/\b6[- ]?in[- ]?1\b|TSOL-MS(24|25|27|30|33)00\b/i.test([l.name, l.title, l.details].join(' ')) || num(l.kw) === 3); }); };
  /* the NeoBlack + Deye micro cover: the same with Deye G4 microinverters (owner, 2026-11-28: "similarly create cover page for deye micro
     inverter (svg) and neo black panel"). The TSUN-or-Deye choice line does not count here either. */
  Q.isDeyeMicro = function (lines) { return ((lines && lines.inverter) || []).some(function (l) { var t = [l.name, l.title, l.details].join(' '); return /\bdeye\b/i.test(t) && /micro/i.test(t) && !/tsun/i.test(t); }); };
  /* silver-frame panels: the quotation has panels and none of them is all-black (every silver panel in the catalogue is bifacial, DCR and
     ALMM approved, with a 12-year product and 30-year power warranty, which is all the silver covers say about them) */
  Q.isSilver = function (lines) { var p = (lines && lines.panels) || []; return p.length > 0 && !Q.isAllBlack(lines); };
  /* the single-phase SolarEdge cover shows the single-phase Home Wave inverter; the 3-phase one the SE5K / SE8K / SE10K (owner, 2026-11-25) */
  Q.NEED = {
    solaredge: { ok: function (L) { return Q.isSolarEdge(L); }, text: 'Needs a SolarEdge inverter (3 kW and up)' },
    solaredge1: { ok: function (L) { return Q.isSolarEdge(L) && !Q.isSolarEdge3(L); }, text: 'Needs a single-phase SolarEdge inverter (3 kW and up)' },
    solaredge3: { ok: function (L) { return Q.isSolarEdge3(L); }, text: 'Needs a three-phase SolarEdge inverter (5, 8 or 10 kW)' },
    premium: { ok: function (L) { return Q.isSolarEdge3(L) && Q.isAllBlack(L); }, text: 'Needs Premier NeoBlack panels and a three-phase SolarEdge inverter' },
    micro: { ok: function (L) { return Q.isTsun(L) && Q.isAllBlack(L); }, text: 'Needs Premier NeoBlack panels and a TSUN microinverter' },
    micro3: { ok: function (L) { return Q.isTsun6(L) && Q.isAllBlack(L); }, text: 'Needs Premier NeoBlack panels and a 3 kW TSUN microinverter' },
    microdeye: { ok: function (L) { return Q.isDeyeMicro(L) && Q.isAllBlack(L); }, text: 'Needs Premier NeoBlack panels and a Deye microinverter' },
    se3silver: { ok: function (L) { return Q.isSolarEdge3(L) && Q.isSilver(L); }, text: 'Needs silver-frame panels and a three-phase SolarEdge inverter' },
    tsunsilver: { ok: function (L) { return Q.isTsun(L) && Q.isSilver(L); }, text: 'Needs silver-frame panels and a TSUN microinverter' },
    deyesilver: { ok: function (L) { return Q.isDeyeMicro(L) && Q.isSilver(L); }, text: 'Needs silver-frame panels and a Deye microinverter' },
  };
  Q.coverOk = function (cov, lines) { return !!cov && (!cov.need || (!!Q.NEED[cov.need] && Q.NEED[cov.need].ok(lines))); };
  /* the cover's picture (or its 'thumb') for these panels: a cover with a silver version shows it on a quotation with silver-frame panels */
  Q.coverPic = function (cov, lines, k) { return (cov.silver && Q.isSilver(lines) ? cov.silver : cov)[k || 'pic']; };
  Q.coverOf = function (doc) { var k = doc && doc.cover === true ? 'ongrid' : doc && doc.cover; return Q.COVERS.filter(function (c) { return c.k === k; })[0] || null; };

  var num = function (v, d) { v = Number(v); return isFinite(v) ? v : (d || 0); };
  var r1 = function (x) { return Math.round(x * 10) / 10; };
  var str = function (v) { return v == null ? '' : String(v); };

  /* Indian digit grouping, no symbol */
  Q.inr = function (n) {
    n = Math.round(num(n));
    var neg = n < 0, s = String(Math.abs(n));
    if (s.length > 3) {
      var tail = s.slice(-3), head = s.slice(0, -3);
      s = head.replace(/\B(?=(\d{2})+(?!\d))/g, ',') + ',' + tail;
    }
    return (neg ? '-' : '') + s;
  };

  /* PMSGY subsidy on DC kWp: first 2 kW at per_kw_first2, the next 1 kW at third_kw, capped */
  Q.subsidy = function (kwp, rates) {
    kwp = num(kwp);
    var first = Math.min(kwp, 2) * num(rates.per_kw_first2);
    var third = Math.min(Math.max(kwp - 2, 0), 1) * num(rates.third_kw);
    return Math.min(Math.round(first + third), num(rates.cap));
  };

  Q.subsidyText = function (panelCount, panelWp, kwp, rates) {
    var t = 'Worked out on the DC panel capacity (' + panelCount + ' × ' + panelWp + ' Wp = ' + kwp + ' kWp): ₹' + Q.inr(rates.per_kw_first2) + ' per kW for the first 2 kW';
    if (kwp > 2) t += ', plus ₹' + Q.inr(rates.third_kw) + ' per kW for the next ' + r1(Math.min(kwp - 2, 1)) + ' kW';
    return t + '. Credited directly to the customer’s bank account within 30 working days after commissioning.';
  };

  Q.emi = function (principal, annualRatePct, months) {
    principal = num(principal); months = num(months);
    var r = num(annualRatePct) / 1200;
    if (principal <= 0 || months <= 0) return 0;
    if (r === 0) return Math.round(principal / months);
    var f = Math.pow(1 + r, months);
    return Math.round(principal * r * f / (f - 1));
  };

  /* setup.items[cat] lines + catalogue -> printable lines per category */
  Q.resolve = function (setup, products) {
    var byId = {}, out = {};
    (products || []).forEach(function (p) { byId[p.id] = p; });
    var items = (setup && setup.items) || {};
    Q.CATS.concat(Object.keys(items).filter(function (k) { return Q.CATS.indexOf(k) < 0; })).forEach(function (cat) {
      var res = [];
      (items[cat] || []).forEach(function (it) {
        var base, o = it.over || {};
        if (it.custom) {
          var c = it.custom;
          base = { name: c.name, line: c.line, details: c.details, picture: c.picture || '', brands: c.brands || [], warranty: c.warranty || [], wp: c.wp || 0, kw: c.kw || 0, kw_line: c.kw_line ? 1 : 0, title: c.title || '', unit: c.unit || 'no', qty: 1, qty_note: '', page: c.page || '', needs_opt: 0, code: '' };
          o = {};
        } else {
          var p = byId[it.pid];
          if (!p) return;
          base = { name: p.name, line: p.line, details: p.details, picture: p.picture || '', brands: p.brands || [], warranty: p.warranty || [], wp: num(p.wp), kw: num(p.kw), kw_line: num(p.kw_line) ? 1 : 0, title: p.title || '', unit: p.unit || 'no', qty: p.qty == null ? 1 : num(p.qty), qty_note: p.qty_note || '', page: p.page || '', needs_opt: p.needs_opt || 0, code: p.code || '' };
        }
        var line = base;
        line.pid = it.pid == null ? null : it.pid;
        line.cat = cat;
        line.qty = it.qty == null ? base.qty : num(it.qty);
        if (it.qty_note != null && it.qty_note !== '') line.qty_note = it.qty_note;
        ['name', 'line', 'details'].forEach(function (k) { if (o[k] != null && o[k] !== '') line[k] = o[k]; });
        res.push(line);
      });
      if (res.length) out[cat] = res;
    });
    return out;
  };

  var firstOf = function (lines, cat) { return (lines[cat] || [])[0]; };
  var isThree = function (l) { return !!l && /three[- ]phase/i.test([l.name, l.line, l.details].join(' ')); };

  Q.calc = function (doc, lines, settings, rates) {
    doc = doc || {}; lines = lines || {}; settings = settings || {};
    var panels = lines.panels || [], inverters = lines.inverter || [];
    var panelCount = 0, wpTotal = 0;
    panels.forEach(function (l) { panelCount += num(l.qty); wpTotal += num(l.wp) * num(l.qty); });
    var panelWp = panelCount ? Math.round(wpTotal / panelCount) : 0;
    var dcKwp = r1(wpTotal / 1000);
    var plantKw = 0;
    /* product.kw is kW PER UNIT; kw_line = 1 means kw is the capacity of the whole line (a matched set, e.g. Deye 2+2+1 = 5 kW) */
    inverters.forEach(function (l) { plantKw += l.kw_line ? num(l.kw) : num(l.kw) * num(l.qty); });
    plantKw = r1(plantKw);

    var inv = inverters[0];
    var title = doc.title || (plantKw + ' kW ' + (inv && inv.title ? inv.title : 'Solar') + ' Quotation');
    var project = doc.project || (plantKw + ' kW On-grid PMSGY');

    var price = num(doc.price), addstr = Q.addstrCost(doc, lines), gross = price + addstr; /* gross = what the customer pays before subsidy */
    var subsidyAuto = Q.subsidy(dcKwp, rates || {});
    var subsidy = doc.subsidy != null && doc.subsidy !== '' ? num(doc.subsidy) : subsidyAuto;
    var net = gross - subsidy;

    var ks = settings.kseb || {}, kseb;
    if (doc.kseb && (Array.isArray(doc.kseb) || Array.isArray(doc.kseb.rows))) {
      var kr = (Array.isArray(doc.kseb) ? doc.kseb : doc.kseb.rows).map(function (r) { return { label: r.label, amount: num(r.amount) }; });
      kseb = { rows: kr, total: kr.reduce(function (s, r) { return s + r.amount; }, 0) };
    } else {
      var rows = [
        { label: ks.feas_label || 'KSEB Ltd. feasibility charge', amount: num(ks.feas) },
        { label: ks.reg_label || 'Registration fee', amount: Math.round(num(ks.reg_per_kw) * plantKw * (100 + num(ks.reg_gst)) / 100) }, /* + GST (18% by default; 0 for quotations frozen before it existed) */
        { label: ks.stamp_label || 'Stamp paper', amount: num(ks.stamp) },
      ];
      kseb = { rows: rows, total: rows.reduce(function (s, r) { return s + r.amount; }, 0) };
    }
    /* KSEB refunds reg_refund_pct (80%) of the registration fee itself, not the GST on it (owner, 2026-11-29); quotations frozen
       before the setting existed have none, so they reprint without the line */
    kseb.refundPct = num(ks.reg_refund_pct);
    kseb.refund = Math.round(num(ks.reg_per_kw) * plantKw * kseb.refundPct / 100);

    var ls = settings.loan || {}, loan = null;
    if (doc.loan) {
      var mp = num(ls.margin_pct, 10), cap = ls.cap != null ? num(ls.cap) : 200000;
      var max90 = Math.round(gross * 0.9);
      var ln = Math.min(Math.round(gross * (100 - mp) / 100), cap);
      var after = Math.max(0, ln - subsidy);
      var rate = num(ls.rate, 6);
      loan = {
        capped: ln < max90, margin: gross - ln, loan: ln, after: after,
        min_margin: Math.round(gross * mp / 100), max90: max90, margin90: gross - max90,
        emis: (ls.months || [60, 84, 120]).map(function (m) { return { months: m, before: Q.emi(ln, rate, m), after: Q.emi(after, rate, m) }; }),
        saving: Math.floor(Math.round(dcKwp * 10) * num(ls.units_per_kwp, 1300) * Math.round(num(ls.tariff, 7) * 100) / 12000 / 10 + 1e-9) * 10,
      };
    }

    var warranties = [], feature = [], scopePages = [], scope = Q.scopeOf(doc);
    var addstrInc = !!doc.addstr_inc && Q.SCOPE.some(function (c) { return (lines[c] || []).length > 0; });
    var sheetRoof = Q.isSheetRoof(lines); /* sheet roof: no StormShield page (owner, 2026-11-25: "remove stormshield page for sheet roof quotes") */
    /* StormShield (Q.HDG_PAGE) is the hot-dip galvanised structure's page: it prints only with a hot-dip line (the HDG product, or wording
       that says hot-dip / HDG), never with a welded or other GI structure (owner, 2026-11-25: "only for hot dip structure") */
    var hotDip = function (l) { return l.code === 'str-hdg' || /hot[- ]?dip|\bHDG\b/i.test([l.name, l.line, l.details].join(' ')); };
    Q.CATS.forEach(function (cat) {
      if (scope.indexOf(cat) >= 0) { /* customer scope: not our supply, no warranty box; its full-page picture prints LAST (owner,
        2026-11-25: the sheet-roof page "as the final page if the additional structure is selected") */
        (lines[cat] || []).forEach(function (l) { if (l.page && scopePages.indexOf(l.page) < 0) scopePages.push(l.page); });
        return;
      }
      (lines[cat] || []).forEach(function (l) {
        (l.warranty || []).forEach(function (w) { warranties.push({ years: str(w.years), label: w.label }); });
        if (l.page && !(l.page === Q.HDG_PAGE && (!hotDip(l) || sheetRoof)) && feature.indexOf(l.page) < 0) feature.push(l.page);
      });
    });
    if (feature.indexOf(Q.SHEET_PAGE) >= 0 && scopePages.indexOf(Q.SHEET_PAGE) < 0) scopePages.push(Q.SHEET_PAGE); /* the elevated structure's own page: last too */
    scopePages.forEach(function (p) { var i = feature.indexOf(p); if (i >= 0) feature.splice(i, 1); feature.push(p); });
    if (addstrInc) feature = feature.map(function (p) { return p === Q.SHEET_PAGE ? Q.SHEET_PAGE_INC : p; }); /* its note would say "customer scope" */

    var phase = isThree(firstOf(lines, 'meter')) || (!firstOf(lines, 'meter') && isThree(inv)) ? 'three-phase' : 'single-phase';

    return {
      panelCount: panelCount, panelWp: panelWp, dcKwp: dcKwp, plantKw: plantKw, title: title, project: project,
      subsidy: subsidy, subsidyAuto: subsidyAuto, net: net, addstr: addstr, gross: gross, kseb: kseb, ksebSep: !!doc.kseb_sep, /* kseb_sep: KSEB charges are paid on top of the price (owner, 2026-11-29), else included in it */
      pay: doc.pay || settings.pay || [], loan: loan, warranties: warranties,
      pages: { loan: !!doc.loan, feature: feature }, phase: phase, sheetRoof: sheetRoof,
      scope: scope, addstrInc: addstrInc, /* scope = this quotation's customer-scope categories (QM.scopeOf) */
    };
  };

  /* display strings for placeholders in the loan texts and terms */
  Q.vars = function (calc, doc, settings) {
    doc = doc || {}; settings = settings || {};
    var ls = settings.loan || {}, l = calc.loan;
    var rs = function (n) { return '₹' + Q.inr(n); };
    var v = {
      rate: num(ls.rate, 6).toFixed(2), margin_pct: String(num(ls.margin_pct, 10)), loan_pct: String(r1(100 - num(ls.margin_pct, 10))),
      subsidy: rs(calc.subsidy), gross: rs(calc.gross != null ? calc.gross : doc.price),
      kwp: String(calc.dcKwp), units: Q.inr(ls.units_per_kwp == null ? 1300 : ls.units_per_kwp), tariff: String(num(ls.tariff, 7)),
      phase: calc.phase || 'single-phase',
      days: String(doc.valid_days != null && doc.valid_days !== '' ? doc.valid_days : (settings.valid_days == null ? '' : settings.valid_days)),
    };
    if (l) { v.min_margin = rs(l.min_margin); v.after = rs(l.after); v.loan = rs(l.loan); v.max90 = rs(l.max90); v.margin90 = rs(l.margin90); }
    return v;
  };

  /* Saved quotations reprint exactly what was sent: saving stores doc.snap_settings (snapSettings: what calc and the
     pages read, plus the subsidy rates) next to the item snapshot doc.snap. They live and die together: while the
     snapshot is in force (frozen) the stored settings replace the live ones; an item edit drops both.
     effectiveSettings returns the settings to print with, subsidy rates inside as subsidy_rates. */
  Q.SNAP_KEYS = ['company', 'site', 'footer', 'bank', 'pill', 'valid_days', 'delivery', 'pay', 'kseb', 'loan', 'terms'];
  var isObj = function (v) { return !!v && typeof v === 'object' && !Array.isArray(v); };
  var copy = function (v) { return v == null ? v : JSON.parse(JSON.stringify(v)); };
  Q.snapSettings = function (settings, rates) {
    var o = {}; settings = settings || {};
    Q.SNAP_KEYS.forEach(function (k) { if (settings[k] !== undefined) o[k] = copy(settings[k]); });
    o.subsidy_rates = copy(rates || {});
    return o;
  };
  Q.frozen = function (doc) {
    var s = doc && doc.snap;
    return isObj(s) && Object.keys(s).length > 0 && isObj(doc.snap_settings);
  };
  Q.effectiveSettings = function (doc, live, liveRates) {
    var o = Object.assign({}, live || {}, { subsidy_rates: liveRates || {} });
    if (Q.frozen(doc)) {
      var ss = doc.snap_settings;
      Object.keys(ss).forEach(function (k) { if (ss[k] != null && (k !== 'subsidy_rates' || isObj(ss[k]))) o[k] = ss[k]; });
    }
    return o;
  };

  Q.fill = function (text, vars) {
    return str(text).replace(/\{(\w+)\}/g, function (m, k) { return Object.prototype.hasOwnProperty.call(vars || {}, k) ? vars[k] : m; });
  };

  Q.qtyText = function (line, opts) {
    var qty = num(line.qty), unit = str(line.unit) || 'no', main, note = str(line.qty_note);
    if (/^as required$/i.test(unit)) main = unit; /* "As required" is never "1 As required" (owner's screenshot, 2026-11-25) */
    else if (qty === 0) main = 'As required'; /* no quantity = measured on site, never a bare unit ("m"): an older quotation's walkway at 0 after the
      catalogue walkway became 3 m (owner, 2026-12-10) */
    else if (unit === 'no') main = qty + (qty > 1 ? ' nos' : ' no');
    else if (unit === 'm + m') main = qty + ' m + ' + qty + ' m';
    else main = qty + ' ' + unit;
    if (!note && opts && opts.dcKwp != null && num(line.wp) > 0) {
      note = opts.dcKwp + (/\+ Wp/.test(str(line.name) + ' ' + str(line.details)) ? '+ kWp' : ' kWp');
    }
    return { main: main, note: note };
  };

  /* Brand logos on the quotation: each logo gets about the same ink area, so a tall logo (Havells) and a long one (Premier) look the
     same size. [area px², max width, max height] per place: main1 / main2 = panel and inverter rows (one logo / two side by side),
     one / two = other items, lab / lab2 / labn = after a label (BOX, MCB …) with one / two / three or more logos: kept within one 22 px
     row height so the labelled rows line up neatly (owner, 2026-11-22: "neatly arrange the logo"), labn narrow enough for three on a line.
     three = three logos on an unlabelled line (cables: Microtek, Finolex, KEI — 2026-11-22), sized to stay on one line in the 177 px
     brand column. Unlabelled lines with four or more logos keep the CSS caps. */
  Q.LOGO = { main1: [3000, 130, 44], main2: [2000, 80, 38], one: [1800, 90, 24], two: [1100, 56, 24], three: [900, 52, 22], lab: [1000, 60, 22], lab2: [900, 54, 22], labn: [700, 42, 20] };
  /* main = panels / inverter row, lab = the item's brand lines have labels, n = logos on this line, only = the item has just this one logo */
  Q.logoPlace = function (main, lab, n, only) {
    if (n > 2) return lab ? 'labn' : n === 3 ? 'three' : '';
    if (lab) return n > 1 ? 'lab2' : 'lab';
    if (main) return only ? 'main1' : 'main2';
    return only ? 'one' : 'two';
  };
  /* natural picture size (w × h) -> shown size {w, h} in px, or null when the place or the size is unknown */
  Q.logoSize = function (w, h, place) {
    var s = Q.LOGO[place]; w = num(w); h = num(h);
    if (!s || !(w > 0) || !(h > 0)) return null;
    var r = w / h, hh = Math.sqrt(s[0] / r), ww = hh * r;
    if (hh > s[2]) { hh = s[2]; ww = hh * r; }
    if (ww > s[1]) { ww = s[1]; hh = ww / r; }
    return { w: Math.round(ww * 10) / 10, h: Math.round(hh * 10) / 10 };
  };

  return Q;
})();
if (typeof module !== 'undefined') module.exports = QM;
