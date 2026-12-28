const test = require('node:test');
const assert = require('node:assert/strict');
const KD = require('../assets/app24.js');

const RAJ = {
  customer: { name: 'RAJKUMAR M', phone: '9495833804', email: '', address: 'MIZPAH, PARANKIMAMVILA, KUZHICHANI, VATTAVILA P O', district: 'Thiruvananthapuram', pincode: '695541', consumer_no: '1145389020951', kseb_section: 'Udiyankulangara', sanctioned_load: 1.24, phase: 'Single phase', tariff: 'LT-1A Domestic' },
  plant: { capacity: '5', panel_make: 'Renew Photovoltaics Private Limited', panel_type: 'Bifacial Mono perc', panel_wattage: '550', inverter_make: 'Solar Edge', inverter_capacity: '5', inverter_count: '1', inverters: [{ serial: 'ST3923-075063C35-EC' }, { serial: '' }] },
  project: null,
  defaults: { vendor_name: 'M/S JASPER SOLAR SOLUTIONS', vendor_address: 'Jasper Building Anad Bank Junction Nedumangad Thiruvananthapuram', vendor_email: 'info@jasper.solar', vendor_phone: '0960 552 5552', sign_name: 'Er Akhil ST', sign_designation: 'PROPRIETOR', sign_phone: '0960 552 5552' },
  today: '2026-11-10',
};

test('wcr defaults from the profile', () => {
  const v = KD.defaults('wcr', RAJ);
  assert.equal(v.capacity, '5 KW');
  assert.equal(v.phase, 'Single');
  assert.equal(v.pv_watt, '550 Wp');
  assert.equal(v.inv_capacity, '5 KW');
  assert.equal(v.inv_serial, 'ST3923-075063C35-EC');
  assert.equal(v.cust_address, 'MIZPAH, PARANKIMAMVILA, KUZHICHANI, VATTAVILA P O, Thiruvananthapuram, 695541');
  assert.equal(v.consumer_no, '1145389020951');
  assert.equal(v.section, 'Udiyankulangara');
  assert.equal(v.sign_name, 'Er Akhil ST');
  assert.equal(v.date, '2026-11-10');
  assert.equal(v.ref, '');
});

test('an1 defaults', () => {
  const v = KD.defaults('an1', RAJ);
  assert.equal(v.load, '1.24 kW');
  assert.equal(v.capacity, '5 kWp');
  assert.equal(v.category, 'LT-1A Domestic');
  assert.equal(v.other, 'NO');
  assert.equal(v.mount, 'ROOF-TOP');
  assert.equal(v.days, '30 DAYS');
  assert.equal(v.place, 'Thiruvananthapuram');
});

test('an1 panel and inverter capacity rows', () => {
  const an = plant => KD.defaults('an1', Object.assign({}, RAJ, { plant: Object.assign({}, RAJ.plant, plant) }));
  assert.equal(KD.defaults('an1', RAJ).panels, '550 Wp', 'no panel count yet');
  assert.equal(KD.defaults('an1', RAJ).inverter, '5 kW, ON-GRID');
  assert.equal(an({ panel_count: '10' }).panels, '10 × 550 Wp (5.5 kWp)');
  assert.equal(an({ panel_count: 0, panels: [{ serial: 'A' }, { serial: 'B' }, { serial: '' }] }).panels, '2 × 550 Wp (1.1 kWp)', 'serials count');
  assert.equal(an({ panel_wattage: '' }).panels, '');
  assert.equal(an({ system_type: 'Hybrid' }).inverter, '5 kW, HYBRID');
  assert.equal(an({ inverter_type: 'Hybrid' }).inverter, '5 kW, HYBRID');
  assert.equal(an({ inverter_count: '2' }).inverter, '2 × 5 kW (10 kW), ON-GRID');
  assert.equal(an({ inverter_capacity: '', inverters: [{ capacity: '3' }] }).inverter, '3 kW, ON-GRID');
  assert.equal(an({ inverter_capacity: '', inverters: [{ capacity: '3' }, { capacity: '2' }] }).inverter, '3 kW, 2 kW, ON-GRID');
  assert.equal(an({ inverter_capacity: '0', inverters: [] }).inverter, '', 'no size, no row');
  assert.equal(KD.panelCapacity('545', '1'), '1 × 545 Wp (0.545 kWp)');
  assert.equal(KD.panelCapacity('0', '4'), '');
  assert.equal(KD.panelCapacity('550 Wp', '4'), '550 Wp');
});

test('every field has a default key and the shared keys are the seven', () => {
  for (const key of ['wcr', 'an1']) {
    const v = KD.defaults(key, RAJ);
    for (const g of KD.DOCS[key].groups) for (const f of g.fields) assert.ok(f.k in v, key + '.' + f.k);
  }
  const shared = KD.DOCS.wcr.groups.flatMap(g => g.fields).filter(f => f.share).map(f => f.k);
  assert.deepEqual(shared, ['vendor_name', 'vendor_address', 'vendor_email', 'vendor_phone', 'sign_name', 'sign_designation', 'sign_phone']);
});

test('invCapacity', () => {
  assert.equal(KD.invCapacity('5', '1'), '5 KW');
  assert.equal(KD.invCapacity('5', ''), '5 KW');
  assert.equal(KD.invCapacity('5', '2'), '2 × 5 KW (10 KW)');
  assert.equal(KD.invCapacity('0.6', '4'), '4 × 0.6 KW (2.4 KW)');
  assert.equal(KD.invCapacity('', '2'), '');
  assert.equal(KD.invCapacity('5 kW', '1'), '5 kW');
});

test('capacity falls back to the project', () => {
  const v = KD.defaults('wcr', { customer: {}, plant: {}, project: { kw: 3 }, defaults: {}, today: '' });
  assert.equal(v.capacity, '3 KW');
});

test('joinAddr skips repeated parts', () => {
  assert.equal(KD.joinAddr({ address: 'X House, Nedumangad, Thiruvananthapuram', district: 'Thiruvananthapuram', pincode: '' }), 'X House, Nedumangad, Thiruvananthapuram');
});

test('defaults for a bare customer', () => {
  for (const key of ['wcr', 'an1']) {
    const v = KD.defaults(key, { customer: { name: 'A' }, plant: null, project: null });
    for (const x of Object.values(v)) assert.ok(!String(x).includes('undefined'));
    assert.equal(v.capacity, '');
  }
  const v = KD.defaults('wcr', { customer: { name: 'A' }, plant: null, project: null });
  assert.equal(v.inv_capacity, '');
  assert.equal(v.pv_watt, '');
  const e = KD.empty('wcr', v);
  assert.ok(e.includes('EB consumer number'));
  assert.ok(!e.includes('Ref No.'));
});

test('saving rule', () => {
  const d = KD.defaults('wcr', RAJ);
  const v = Object.assign({}, d, { cust_phone: '9999999999' });
  assert.deepEqual(KD.overrides('wcr', v, d), { cust_phone: '9999999999', date: '2026-11-10' });
  const s = KD.values('wcr', RAJ, { cust_phone: 'x', bogus: 'y' });
  assert.equal(s.cust_phone, 'x');
  assert.ok(!('bogus' in s));
});

test('ansi', () => {
  assert.equal(KD.ansi('Rs ₹5'), 'Rs Rs.5');
  assert.equal(KD.ansi('a b c'), 'a b c');
  assert.equal(KD.ansi('“q” ‘s’ – —'), '"q" \'s\' - -');
  assert.equal(KD.ansi('2 × 5'), '2 × 5');
  assert.equal(KD.ansi('മലയാളം X'), '? X');
  assert.equal(KD.ansi('😀'), '?');
  assert.equal(KD.ansi('a\nb'), 'a\nb');
});

test('dmy', () => {
  assert.equal(KD.dmy('2026-11-06'), '06-11-2026');
  assert.equal(KD.dmy(''), '');
});

/* ---- Task 3: layout and PDF writing ---- */
const fs = require('node:fs');
const path = require('node:path');
const PDFLib = require('../assets/vendor/pdf-lib-1.17.1.min.js');
const ROOT = path.join(__dirname, '..');
const RAJ_ADDR = KD.defaults('wcr', RAJ).cust_address;
/* signature ops are Helvetica below the body start; Ref/Date are Helvetica at y 185 */
const sigOps = ops => ops.filter(o => o.f === 'H' && o.y > 200);
const bodyOps = ops => ops.filter(o => o.f !== 'H');

test('wrap', () => {
  const fake = (t, f, s) => t.length * s * 0.5;
  assert.deepEqual(KD.wrap('aaa bbb ccc', 40, 'T', 10, fake), ['aaa bbb', 'ccc']);
  assert.deepEqual(KD.wrap('x'.repeat(20), 40, 'T', 10, fake), ['xxxxxxxx', 'xxxxxxxx', 'xxxx']);
  assert.deepEqual(KD.wrap('a\nb', 40, 'T', 10, fake), ['a', 'b']);
});

test('wcr layout fits the RAJ sample', async () => {
  const measure = await KD.measurer(PDFLib);
  const r = KD.layout('wcr', KD.values('wcr', RAJ, {}), measure);
  assert.equal(r.overflow, false);
  assert.ok(r.size >= 11, 'size ' + r.size);
  for (const o of r.ops) {
    assert.ok(o.x >= 60, o.t + ' x ' + o.x);
    assert.ok(o.x + measure(o.t, o.f, o.s) <= 536.5, o.t + ' right ' + (o.x + measure(o.t, o.f, o.s)));
    assert.ok(o.y > 180 && o.y <= 740, o.t + ' y ' + o.y);
  }
  assert.ok(r.ops.some(o => o.t === 'WORK COMPLETION REPORT'));
  assert.ok(r.ops.some(o => o.t === 'Name: Er Akhil ST'));
  const d = r.ops.find(o => o.t === '10-11-2026');
  assert.ok(d, 'date op');
  assert.equal(d.x, 432);
});

test('wcr shrinks long text', async () => {
  const measure = await KD.measurer(PDFLib);
  const serials = Array.from({ length: 10 }, (_, i) => 'ST3923-075063C' + (30 + i) + '-EC').join(', ');
  assert.equal(serials.split(', ')[0].length, 19);
  const v = Object.assign(KD.values('wcr', RAJ, {}), { cust_address: Array(4).fill(RAJ_ADDR).join(', '), inv_serial: serials });
  const r = KD.layout('wcr', v, measure);
  assert.equal(r.overflow, false);
  assert.ok(r.size < 12, 'size ' + r.size);
  const lastBody = Math.max(...bodyOps(r.ops).map(o => o.y));
  const sigFirst = Math.min(...sigOps(r.ops).map(o => o.y));
  assert.ok(lastBody <= sigFirst - 60 - r.size, lastBody + ' vs ' + sigFirst);
});

test('wcr overflow', async () => {
  const measure = await KD.measurer(PDFLib);
  const v = Object.assign(KD.values('wcr', RAJ, {}), { cust_address: 'word '.repeat(600) });
  assert.equal(KD.layout('wcr', v, measure).overflow, true);
});

test('an1 values stay inside their cells', async () => {
  const measure = await KD.measurer(PDFLib);
  /* v3 form: row 1 18 pt taller; row 3 with its (a) panel / (b) inverter sub-rows; rows below moved 62.8 pt */
  const rows = [[155.7, 251.7], [251.7, 274.1], [274.1, 303.5], [303.5, 325.9], [325.9, 348.3], [348.3, 406.6], [406.6, 443.1], [443.1, 464.8]];
  const r = KD.layout('an1', KD.values('an1', RAJ, { panels: '10 × 550 Wp (5.5 kWp)' }), measure);
  assert.equal(r.overflow, false);
  const cellOps = r.ops.filter(o => o.x > 300);
  assert.ok(cellOps.length >= 11);
  for (const o of cellOps) {
    assert.ok(o.x >= 374.5, o.t + ' x ' + o.x);
    assert.ok(o.x + measure(o.t, o.f, o.s) <= 548.8, o.t + ' right');
    assert.ok(rows.some(([a, b]) => o.y > a && o.y <= b), o.t + ' y ' + o.y);
  }
  const inRow = (o, i) => o.y > rows[i][0] && o.y <= rows[i][1];
  const roof = r.ops.find(o => o.t === 'ROOF-TOP');
  const days = r.ops.find(o => o.t === '30 DAYS');
  assert.ok(roof && inRow(roof, 6), 'ROOF-TOP');
  assert.ok(days && inRow(days, 7), '30 DAYS');
  const pan = r.ops.find(o => o.t === '10 × 550 Wp (5.5 kWp)');
  const inv = r.ops.find(o => o.t === '5 kW, ON-GRID');
  assert.ok(pan && inRow(pan, 3), 'panel capacity in row 3 (a)');
  assert.ok(inv && inRow(inv, 4), 'inverter capacity in row 3 (b)');
  assert.ok(cellOps.filter(o => inRow(o, 0)).length >= 6);
  /* Place / Date sit on the template's labels, moved down 62.8 pt */
  const place = r.ops.find(o => o.t === 'Thiruvananthapuram' && o.x < 369.5);
  const date = r.ops.find(o => o.t === '10-11-2026' && o.x < 369.5);
  assert.ok(place && Math.abs(place.y - 476.13) < 0.01, 'place');
  assert.ok(date && Math.abs(date.y - 490.65) < 0.01, 'date');
});

/* owner, 2026-11-21: "the text size is not uniform; make the customer details slightly bigger, give importance to
   consumer number" -> one size for every value on Annexure 1, the consumer number bold and 1.5 pt larger */
test('an1 prints every value in one size, consumer number bold', async () => {
  const measure = await KD.measurer(PDFLib);
  const ctx = Object.assign({}, RAJ, { customer: Object.assign({}, RAJ.customer, { email: 'someone.test@example.com' }) });
  const r = KD.layout('an1', KD.values('an1', ctx, { panels: '10 × 550 Wp (5.5 kWp)' }), measure);
  assert.equal(r.overflow, false);
  const cno = r.ops.filter(o => o.f === 'HB');
  assert.equal(cno.length, 1, 'one bold run');
  assert.equal(cno[0].t, '1145389020951');
  const plain = r.ops.filter(o => o.f === 'H');
  const sizes = [...new Set(plain.map(o => o.s))];
  assert.equal(sizes.length, 1, 'one size: ' + sizes.join(', '));
  assert.ok(sizes[0] >= 9, 'customer details at least 9 pt, got ' + sizes[0]);
  assert.equal(cno[0].s, sizes[0] + 1.5);
  const label = r.ops.find(o => o.t === 'Consumer No: ');
  assert.ok(label && label.f === 'H' && Math.abs(label.y - cno[0].y) < 0.01, 'label then number on one line');
  assert.ok(Math.abs(cno[0].x - (label.x + measure(label.t, 'H', label.s))) < 0.01, 'number right after the label');
  /* a long address makes the whole form smaller together, never only row 1 */
  const long = Object.assign({}, KD.values('an1', ctx, {}), { address: 'HOUSE NAME, '.repeat(9) + 'THIRUVANANTHAPURAM' });
  const rl = KD.layout('an1', long, measure);
  const ls = [...new Set(rl.ops.filter(o => o.f === 'H').map(o => o.s))];
  assert.equal(ls.length, 1, 'still one size: ' + ls.join(', '));
  assert.ok(ls[0] < sizes[0]);
});

/* Annexure 2 and 3 keep their own layout: each cell its largest size, no bold */
test('an2 keeps per-cell sizes', async () => {
  const measure = await KD.measurer(PDFLib);
  const r = KD.layout('an2', KD.values('an2', RAJ, {}), measure);
  assert.ok(!r.ops.some(o => o.f === 'HB'));
  assert.ok(r.ops.some(o => o.t === 'YES' && o.s === 10.5));
});

test('buildPdf writes on the template', async () => {
  const measure = await KD.measurer(PDFLib);
  const tpl = fs.readFileSync(path.join(ROOT, 'assets/kseb/annexure-1-v3.pdf'));
  const { ops } = KD.layout('an1', KD.values('an1', RAJ, {}), measure);
  const out = await KD.buildPdf(PDFLib, tpl, ops);
  const doc = await PDFLib.PDFDocument.load(out);
  assert.equal(doc.getPageCount(), 1);
  assert.ok(Math.abs(doc.getPage(0).getWidth() - 595.32) < 0.01);
  assert.ok(out.length > tpl.length);
  const bare = await KD.buildPdf(PDFLib, tpl, []);
  assert.ok(out.length > bare.length, 'the ops add content');
});

test('buildPdf survives non-WinAnsi text', async () => {
  const measure = await KD.measurer(PDFLib);
  const tpl = fs.readFileSync(path.join(ROOT, 'assets/kseb/letterhead.pdf'));
  const v = Object.assign(KD.values('wcr', RAJ, {}), { cust_address: 'വീട് ₹ “x”   😀' });
  const { ops } = KD.layout('wcr', v, measure);
  const out = await KD.buildPdf(PDFLib, tpl, ops);
  assert.ok(out.length > tpl.length);
});

test('zero numbers count as empty', () => {
  const ctx = Object.assign({}, RAJ, { customer: Object.assign({}, RAJ.customer, { sanctioned_load: 0 }), plant: {}, project: { kw: 0 } });
  const an = KD.defaults('an1', ctx), w = KD.defaults('wcr', ctx);
  assert.equal(an.load, '');
  assert.equal(an.capacity, '');
  assert.equal(w.capacity, '');
  const miss = KD.empty('an1', an);
  assert.ok(miss.includes('Sanctioned load') || miss.some(l => /load/i.test(l)), miss.join('|'));
  assert.ok(miss.some(l => /capacity/i.test(l)), miss.join('|'));
  assert.equal(KD.invCapacity('0', '1'), '');
  assert.equal(KD.invCapacity('5', '0'), '5 KW');
  const kw = KD.defaults('an1', Object.assign({}, ctx, { project: { kw: 3 } }));
  assert.equal(kw.capacity, '3 kWp');
});

test('an1 mount follows the plant form', () => {
  const m = p => KD.defaults('an1', Object.assign({}, RAJ, { plant: Object.assign({}, RAJ.plant, p) })).mount;
  assert.equal(m({ rooftop_type: 'Ground' }), 'GROUND MOUNTED');
  assert.equal(m({ structure_type: 'Ground mount' }), 'GROUND MOUNTED');
  assert.equal(m({ rooftop_type: 'RCC' }), 'ROOF-TOP');
  assert.equal(m({}), 'ROOF-TOP');
});

const RAJ_REG = Object.assign({}, RAJ, { plant: Object.assign({}, RAJ.plant, { kseb_reg_no: 'KSEB/REG/2026/123', application_no: 'PMSG/APP/999' }) });

test('an2 and an3 defaults', () => {
  const a2 = KD.defaults('an2', RAJ);
  assert.equal(a2.name, 'RAJKUMAR M');
  assert.equal(a2.category, 'LT-1A Domestic');
  assert.equal(a2.load, '1.24 kW');
  assert.equal(a2.capacity, '5 kWp');
  assert.equal(a2.specs, 'YES');
  assert.equal(a2.meters, 'NETMETER FROM KSEB');
  assert.equal(a2.drawings, 'YES');
  assert.equal(a2.days, '30 DAYS');
  assert.equal(a2.place, 'Thiruvananthapuram');
  assert.equal(a2.date, '2026-11-10');
  const a3 = KD.defaults('an3', RAJ_REG);
  assert.equal(a3.reg_no, 'KSEB/REG/2026/123');
  /* the KSEB registration no. has its own field; the application no. is a different number and never stands in for it */
  assert.equal(KD.defaults('an3', Object.assign({}, RAJ, { plant: Object.assign({}, RAJ.plant, { application_no: 'PMSG/APP/999' }) })).reg_no, '');
  assert.equal(a3.capacity, '5 kWp');
  assert.equal(a3.type_test, 'YES');
  assert.equal(a3.specs, 'YES');
  assert.equal(a3.inspector, 'NOT APPLICABLE');
  assert.ok(KD.empty('an3', KD.defaults('an3', RAJ)).includes('Solar registration number'));
  for (const d of ['an2', 'an3']) {
    const keys = KD.DOCS[d].groups.flatMap(g => g.fields.map(f => f.k));
    assert.deepEqual(Object.keys(KD.defaults(d, RAJ)).sort(), keys.slice().sort(), d + ' default keys');
  }
});

/* A CRM tab opened before an update keeps its old script, which still fetches the old template file name and
   draws with the old positions. So a template file is never changed in place: a changed form gets a new file name,
   and the old file stays byte for byte for those tabs (2026-11-21: old positions on the new Annexure 1 misprinted). */
test('old template files stay unchanged; a changed form has its own file', () => {
  const sha = f => require('node:crypto').createHash('sha256').update(fs.readFileSync(path.join(ROOT, f))).digest('hex');
  assert.equal(sha('assets/kseb/annexure-1.pdf'), 'd979a01eff6bb188f05ca12c6ab916d0689396df4b1d535a8173d9f850fe10d3', 'original 6-row Annexure 1');
  assert.equal(sha('assets/kseb/annexure-1.png'), '53f023f06506c5bfcfc4ac3a248a03884816170652be15bbd834ed40ca67d307');
  /* v2 (row 3 (a)/(b), Meera labels) is what the scripts of 21-11-2026 afternoon fetch: kept as it was too */
  assert.equal(sha('assets/kseb/annexure-1-v2.pdf'), '2f36f79879030f03011eafae85fad435342d0e3d4442df6edca8579bad18e068', 'v2 Annexure 1');
  assert.equal(sha('assets/kseb/annexure-1-v2.png'), 'c5a9510c2faaa89b65c472b031faad01d732fcb2175594f5b859b85de39e2b30');
  assert.equal(KD.PAGES.an1.pdf.replace(/\?.*$/, ''), 'assets/kseb/annexure-1-v3.pdf');
  assert.equal(KD.PAGES.an1.png.replace(/\?.*$/, ''), 'assets/kseb/annexure-1-v3.png');
  assert.ok(fs.readFileSync(path.join(ROOT, 'assets/kseb/annexure-1-v3.pdf')).includes('FML-TTIndulekha'), 'v3 labels in the form font');
  /* the script live for a while on 2026-11-21 asked for annexure-1.pdf?v=2 / .png?v=2 with the v2 positions */
  const ht = fs.readFileSync(path.join(ROOT, '.htaccess'), 'utf8');
  assert.match(ht, /RewriteCond %\{QUERY_STRING\} \(\^\|&\)v=2\(&\|\$\)\s+RewriteRule \^assets\/kseb\/annexure-1\\\.\(pdf\|png\)\$ assets\/kseb\/annexure-1-v2\.\$1 \[L\]/);
});

test('every document has a template on disk', () => {
  for (const d of Object.keys(KD.DOCS)) {
    const P = KD.PAGES[KD.DOCS[d].page];
    assert.ok(P, d + ' page');
    const file = u => path.join(ROOT, u.replace(/\?.*$/, ''));   /* a ?v= cache tag is not part of the file name */
    assert.ok(fs.existsSync(file(P.pdf)) && fs.existsSync(file(P.png)), d + ' files');
  }
});

for (const [doc, ctx, rows, placeY, expect] of [
  ['an2', RAJ, [[155.7, 233.7], [233.7, 256.1], [256.1, 285.5], [285.5, 343.8], [343.8, 402.2], [402.2, 438.6], [438.6, 460.1]], 471.67,
    [['1.24 kW', 1], ['5 kWp', 2], ['30 DAYS', 6]]],
  ['an3', RAJ_REG, [[125.3, 203.3], [203.3, 225.6], [225.6, 246.3], [246.3, 348.0], [348.0, 406.4], [406.4, 464.8]], 476.35,
    [['KSEB/REG/2026/123', 1], ['5 kWp', 2], ['NOT APPLICABLE', 5]]],
]) {
  test(doc + ' values stay inside their cells', async () => {
    const measure = await KD.measurer(PDFLib);
    const r = KD.layout(doc, KD.values(doc, ctx, {}), measure);
    assert.equal(r.overflow, false);
    const cellOps = r.ops.filter(o => o.x > 300);
    for (const o of cellOps) {
      assert.ok(o.x >= 374.5 && o.x + measure(o.t, o.f, o.s) <= 548.8, o.t + ' x');
      assert.ok(rows.some(([a, b]) => o.y > a && o.y <= b), o.t + ' y ' + o.y);
    }
    const inRow = (o, i) => o.y > rows[i][0] && o.y <= rows[i][1];
    assert.ok(cellOps.filter(o => inRow(o, 0)).length >= 6, 'row 1 consumer lines');
    for (const [t, i] of expect) assert.ok(r.ops.some(o => o.t === t && inRow(o, i)), t + ' in row ' + (i + 1));
    rows.forEach((row, i) => assert.ok(cellOps.some(o => inRow(o, i)), doc + ' row ' + (i + 1) + ' has a value'));
    assert.ok(r.ops.some(o => o.t === 'Thiruvananthapuram' && o.x < 369.5 && o.y === placeY), 'place');
    assert.ok(r.ops.some(o => o.t === '10-11-2026' && o.x < 369.5 && o.y > placeY), 'date');
  });
}

const ITEMS = ['Annexure II', 'Details of installation and checklist', 'Test cum completion certificate', 'Single line drawing',
  'Panel datasheet', 'Inverter datasheet', 'BIS certificate of panel', 'BIS certificate of inverter', 'Work completion report',
  'Panel serial number certificate', 'DCR certificate', 'Energy meter calibration report', 'Annexure III', 'Warranty certificate',
  'Vendor declaration associated with the implementation of ALMM order', 'Inspection report', 'Solar agreement'];
const RAJ_CHK = Object.assign({}, RAJ, { items: ITEMS });

test('checklist sheet defaults', () => {
  const v = KD.defaults('chk', RAJ_CHK);
  assert.equal(v.name, 'RAJKUMAR M');
  assert.equal(v.consumer_no, '1145389020951');
  assert.equal(v.section, 'Udiyankulangara');
  assert.equal(v.items.split('\n').length, 17);
  assert.equal(KD.defaults('chk', RAJ).items, '');
  assert.ok(KD.empty('chk', KD.defaults('chk', RAJ)).includes('Documents (one per line)'));
});

test('checklist sheet layout', async () => {
  const measure = await KD.measurer(PDFLib);
  const r = KD.layout('chk', KD.values('chk', RAJ_CHK, {}), measure);
  assert.equal(r.overflow, false);
  assert.equal(r.size, 12);
  const title = r.ops.find(o => o.t === 'CHECKLIST FOR SUBMITTING SOLAR APPLICATION');
  assert.ok(title && title.u === 1 && title.f === 'TB', 'underlined bold title');
  assert.ok(r.ops.some(o => o.t === 'Consumer Name' && o.f === 'HB') && r.ops.some(o => o.t === 'Udiyankulangara'));
  assert.ok(r.ops.some(o => o.t === '17.') && r.ops.some(o => o.t === 'ANNEXURE II') && r.ops.some(o => o.t === 'SOLAR AGREEMENT'));
  for (const o of r.ops) {
    assert.ok(o.x >= 50 && o.x + measure(o.t, o.f, o.s) <= 545.5, o.t + ' x');
    assert.ok(o.y > 40 && o.y <= 790, o.t + ' y');
  }
  const n1 = r.ops.find(o => o.t === '1.'), n10 = r.ops.find(o => o.t === '10.');
  assert.ok(Math.abs(n1.x + measure('1.', 'T', 12) - (n10.x + measure('10.', 'T', 12))) < 0.02, 'numbers right-aligned');
  const lines = n => Array.from({ length: n }, (_, i) => 'Document ' + i).join('\n');
  const many = KD.layout('chk', { items: lines(45) }, measure);
  assert.equal(many.overflow, false);
  assert.ok(many.size < 12);
  const tooMany = KD.layout('chk', { items: lines(200) }, measure);
  assert.equal(tooMany.overflow, true);
});

test('buildPdf draws the underline', async () => {
  const measure = await KD.measurer(PDFLib);
  const tpl = fs.readFileSync(path.join(ROOT, KD.PAGES.blank.pdf));
  const r = KD.layout('chk', KD.values('chk', RAJ_CHK, {}), measure);
  const withU = await KD.buildPdf(PDFLib, tpl, r.ops);
  const noU = await KD.buildPdf(PDFLib, tpl, r.ops.map(o => Object.assign({}, o, { u: 0 })));
  assert.ok(withU.length > noU.length, 'the underline adds a line to the page');
  const doc = await PDFLib.PDFDocument.load(withU);
  assert.equal(doc.getPageCount(), 1);
});


/* ---- Details of installation & checklist (KSEB, with the request for testing the inverter): two pages ---- */
const ANIL = {
  customer: { name: 'ANIL KUMAR S', phone: '9800000002', email: '', address: 'ROSE VILLA, TEMPLE ROAD, NETTAYAM', district: 'Thiruvananthapuram', pincode: '695013',
    consumer_no: '1145000000002', kseb_section: 'Vattiyoorkavu', kseb_division: 'Thiruvananthapuram', kseb_subdivision: 'Vattiyoorkavu', tariff: 'LT-1A Domestic', phase: 'Single phase',
    sanctioned_load: 4.751, bank_name: 'SBI', bank_branch: 'Nettayam', bank_account: '••••4321', bank_holder: 'ANIL KUMAR S', bank_ifsc: 'SBIN0001234' },
  plant: { capacity: '3', panel_count: '6', panel_wattage: '550', inverter_make: 'SOLAR EDGE', inverter_capacity: '3', inverter_count: '1', system_type: 'On-grid', inverter_dc_voltage: '480',
    inverters: [{ serial: 'ST3623-00000AD00-1A' }] },
  project: null,
  defaults: RAJ.defaults,
  today: '2026-05-25',
};

test('details of installation: defaults from the profile and plant', () => {
  const v = KD.defaults('doi', ANIL);
  assert.equal(v.division, 'Thiruvananthapuram / Vattiyoorkavu');
  assert.equal(v.tariff, 'LT-1A Domestic/Single');
  assert.equal(v.load, '4.751 kW');
  assert.equal(v.address, 'ROSE VILLA, TEMPLE ROAD, NETTAYAM, Thiruvananthapuram, 695013');
  assert.equal(v.bank_name, 'SBI, Nettayam');
  assert.equal(v.bank_account, 'ANIL KUMAR S', 'a masked account number is left out');
  assert.equal(KD.defaults('doi', Object.assign({}, ANIL, { customer: Object.assign({}, ANIL.customer, { bank_account: '30112233445' }) })).bank_account, '30112233445 - ANIL KUMAR S');
  assert.equal(v.installer, 'M/S JASPER SOLAR SOLUTIONS, Jasper Building Anad Bank Junction Nedumangad Thiruvananthapuram');
  assert.equal(v.inst_email, 'info@jasper.solar');
  assert.equal(v.plant_type, 'On grid');
  assert.equal(v.capacity, '3 KW');
  assert.equal(v.panel_count, '6');
  assert.equal(v.panel_watt, '550 Wp');
  assert.equal(v.inv_serial, 'SOLAR EDGE S/N: ST3623-00000AD00-1A');
  assert.equal(v.inv_phase, 'Single Phase');
  assert.equal(v.inv_capacity, '3 KW');
  assert.equal(v.dc_voltage, '480 Vdc');
  assert.equal(v.ac_voltage, '230V, 1 Phase');
  assert.equal(v.energ, 'Not Applicable');
  assert.deepEqual([v.ov_set, v.uv_set, v.v_time, v.of_set, v.uf_set, v.f_time, v.grid_trip, v.re_delay], ['264', '192', '200ms', '50.5', '47.5', '200ms', '2 seconds', '60 seconds']);
  assert.equal(v.date, '2026-05-25');
  for (const g of KD.DOCS.doi.groups) for (const f of g.fields) assert.ok(f.k in v, 'doi.' + f.k);
  const three = KD.defaults('doi', Object.assign({}, ANIL, { customer: Object.assign({}, ANIL.customer, { phase: 'Three phase' }), plant: Object.assign({}, ANIL.plant, { system_type: 'Hybrid' }) }));
  assert.equal(three.ac_voltage, '415V, 3 Phase');
  assert.equal(three.plant_type, 'Hybrid');
});

test('details of installation: two pages inside the margins', async () => {
  const measure = await KD.measurer(PDFLib);
  const r = KD.layout('doi', KD.values('doi', ANIL, {}), measure);
  assert.equal(r.overflow, false);
  assert.ok(r.size >= 8.5, 'readable size ' + r.size);
  const text = r.ops.filter(o => !o.ln), lines = r.ops.filter(o => o.ln);
  assert.deepEqual([...new Set(r.ops.map(o => o.p))].sort(), [0, 1]);
  for (const o of text) {
    assert.ok(o.x >= 28 && o.x + measure(o.t, o.f, o.s) <= 567, o.t + ' x');
    assert.ok(o.y > 40 && o.y <= 806, o.t + ' y');
  }
  for (const o of lines) for (const n of o.ln) assert.ok(n >= 28 && n <= 806, 'line inside the page');
  const at = t => text.find(o => o.t === t);
  assert.equal(at('DETAILS OF INSTALLATION & CHECKLIST TO BE FURNISHED ALONG WITH THE REQUEST FOR TESTING SOLAR INVERTERS').p, 0);
  assert.equal(at('1145000000002').p, 0);
  assert.ok(at('1145000000002').x > 318, 'value column');
  assert.equal(at('SOLAR EDGE S/N: ST3623-00000AD00-1A').p, 0);
  assert.equal(at('264').p, 1); assert.equal(at('264').u, 1, 'settings underlined');
  assert.equal(at('Date:   25-05-2026').p, 1);
  assert.ok(at('Signature of Executive Engineer') && at('Signature of Assistant Engineer'));
  assert.ok(lines.filter(o => o.p === 0).length > 100 && lines.filter(o => o.p === 1).length > 20, 'table lines on both pages');
  const v = Object.assign(KD.values('doi', ANIL, {}), { ov_set: '' });
  assert.ok(KD.layout('doi', v, measure).ops.some(o => o.t === '________' && o.p === 1), 'an empty setting leaves a blank to fill by hand');
  const huge = Object.assign(KD.values('doi', ANIL, {}), { address: 'x '.repeat(3000) });
  assert.equal(KD.layout('doi', huge, measure).overflow, true);
});

test('details of installation: a 2-page PDF with the table', async () => {
  const measure = await KD.measurer(PDFLib);
  const tpl = fs.readFileSync(path.join(ROOT, 'assets/kseb/blank.pdf'));
  const { ops } = KD.layout('doi', KD.values('doi', ANIL, {}), measure);
  const out = await KD.buildPdf(PDFLib, tpl, ops);
  const doc = await PDFLib.PDFDocument.load(out);
  assert.equal(doc.getPageCount(), 2);
  assert.ok(Math.abs(doc.getPage(1).getWidth() - doc.getPage(0).getWidth()) < 0.01 && Math.abs(doc.getPage(1).getHeight() - doc.getPage(0).getHeight()) < 0.01, 'page 2 is A4 like page 1');
  const noLines = await KD.buildPdf(PDFLib, tpl, ops.filter(o => !o.ln));
  assert.ok(out.length > noLines.length, 'the table lines are drawn');
});


/* ---- Cover page: every project detail on one page of the letterhead ---- */
const SREE = {
  customer: { name: 'Sreelatha K', phone: '9800000001', email: 'sreelatha@example.com', address: 'Lakshmi Bhavan, TC 12/345, Anad P.O', district: 'Thiruvananthapuram', pincode: '695541',
    consumer_no: '1146500000001', kseb_section: 'Chullimanoor', kseb_division: 'Nedumangad', kseb_subdivision: 'Nedumangad', tariff: 'LT-1', phase: 'Single phase', sanctioned_load: 0.18,
    bank_name: 'STATE BANK OF INDIA', bank_account: '00000012345678', bank_holder: 'SREELATHA K', bank_ifsc: 'SBIN0000001' },
  plant: { capacity: '3', panel_make: 'Saatvik Solar Industries Private Limited', panel_type: 'Bifacial Topcon', panel_wattage: '580', panel_count: '6', inverter_make: 'Feston',
    inverters: [{ capacity: '2', serial: '2503000001' }, { capacity: '1', serial: '2503000002' }],
    panels: ['SGE0325THC0000001', 'SGE0325THC0000002', 'SGE0325THC0000003', 'SGE0325THC0000004', 'SGE0325THC0000005', 'SGE0325THC0000006'].map(serial => ({ serial })),
    cell_invoice_no: 'INV-001/25-26 Dated 17.09.2025', application_no: 'NP-KLSEB25-0000001', application_date: '2025-06-06' },
  project: null, defaults: {}, today: '2025-09-18',
};

test('cover page: defaults match the KSEB project sheet', () => {
  const v = KD.defaults('cov', SREE);
  assert.deepEqual([v.state, v.district, v.discom, v.division, v.section], ['Kerala', 'Thiruvananthapuram', 'Kerala State Electricity Board Ltd', 'Nedumangad, Nedumangad', 'Chullimanoor']);
  assert.deepEqual([v.tariff, v.load, v.bank_account], ['LT-1/Single', '0.18 KW', '00000012345678, SREELATHA K']);
  assert.deepEqual([v.capacity, v.panel_watt, v.panel_count, v.panel_total], ['3 KW', '580 Wp', '6', '3.48 KW']);
  assert.equal(v.panel_serials.split('\n').length, 6);
  assert.deepEqual([v.inv_make, v.inv_serials, v.inv_phase, v.inv_capacity], ['Feston', '2503000001, 2503000002', 'Single', '2 KW, 1 KW']);
  assert.deepEqual([v.cell_invoice, v.app_no, v.app_date], ['INV-001/25-26 Dated 17.09.2025', 'NP-KLSEB25-0000001', '06.06.2025']);
  for (const g of KD.DOCS.cov.groups) for (const f of g.fields) assert.ok(f.k in v, 'cov.' + f.k);
  const masked = KD.defaults('cov', Object.assign({}, SREE, { customer: Object.assign({}, SREE.customer, { bank_account: '••••5328' }) }));
  assert.equal(masked.bank_account, 'SREELATHA K');
});

test('cover page: one page, hairlines only (no fills, nothing thicker than 0.5 pt)', async () => {
  const measure = await KD.measurer(PDFLib);
  const v = KD.values('cov', SREE, {});
  const r = KD.layout('cov', v, measure);
  assert.equal(r.overflow, false);
  assert.ok(r.size >= 8, 'readable size ' + r.size);
  assert.equal(KD.DOCS.cov.page, 'cover');
  const text = r.ops.filter(o => o.t), lines = r.ops.filter(o => o.ln);
  for (const o of r.ops) assert.ok(!o.p, 'one page');
  assert.equal(r.ops.filter(o => o.rc).length, 0, 'no filled shapes');
  for (const o of lines) assert.ok(o.w <= 0.5, 'hairline ' + o.w);
  for (const o of text) {
    assert.ok(o.x >= 34 && o.x + measure(o.t, o.f, o.s) <= 561.6, o.t + ' x');
    assert.ok(o.y > 120 && o.y <= 728, o.t + ' y ' + o.y);
  }
  const red = o => o.c && o.c[0] > 0.8 && o.c[1] < 0.3;
  const heads = text.filter(o => o.f === 'HB' && red(o)).map(o => o.t);
  assert.deepEqual(heads, ['CONSUMER DETAILS', 'PLANT DETAILS', 'PANEL SERIAL NUMBERS', 'INVERTER DETAILS', 'APPLICATION & DOCUMENTS']);
  assert.equal(lines.filter(o => red(o) && o.w === 0.5).length, 5, 'a red hairline under each section heading');
  assert.ok(text.some(o => o.t === '6 NOS'));
  assert.ok(text.some(o => o.t === '18-09-2025' && o.x === 496 && o.y === 127), 'date on the template line');
  assert.ok(!text.some(o => o.t === 'PROJECT DETAILS'), 'the title is part of the template');
  assert.ok(text.some(o => o.t === 'SGE0325THC0000006') && text.some(o => o.t === '1146500000001' && o.f === 'HB'));
  assert.ok(!text.some(o => o.t === 'KSEB REGISTRATION NO.'), 'extra rows only when filled');
  const more = KD.layout('cov', Object.assign({}, v, { kseb_reg: 'KSEB/REG/1', ref: 'JSS/KSEB/2025/118' }), measure);
  assert.ok(more.ops.some(o => o.t === 'KSEB REGISTRATION NO.') && more.ops.some(o => o.t === '28'));
  assert.ok(more.ops.some(o => o.t === 'JSS/KSEB/2025/118' && o.x === 338 && o.y === 127), 'Ref No. on the template line');
  const many = Object.assign({}, v, { panel_count: '40', panel_serials: Array.from({ length: 40 }, (_, i) => 'SN' + (1000 + i)).join('\n') });
  const m = KD.layout('cov', many, measure);
  assert.equal(m.overflow, false, '40 panels still fit');
  assert.ok(m.ops.some(o => o.t === 'SN1039'));
  const blank = KD.layout('cov', Object.assign({}, v, { panel_serials: '' }), measure);
  assert.ok(blank.ops.some(o => o.t === '6') && !blank.ops.some(o => o.t === 'SGE0325THC0000001'), 'six numbered slots to fill by hand');
  assert.equal(blank.ops.filter(o => o.ln && o.ln[2] - o.ln[0] < 200).length, 6, 'a short write-on line in each empty slot');
});

test('cover page: PDF on the cover template (letterhead footer, hairline header)', async () => {
  const measure = await KD.measurer(PDFLib);
  const tpl = fs.readFileSync(path.join(ROOT, 'assets/kseb/cover.pdf'));
  const { ops } = KD.layout('cov', KD.values('cov', SREE, {}), measure);
  const out = await KD.buildPdf(PDFLib, tpl, ops);
  const doc = await PDFLib.PDFDocument.load(out);
  assert.equal(doc.getPageCount(), 1);
  assert.ok(Math.abs(doc.getPage(0).getWidth() - 595.92) < 0.01);
  const noLines = await KD.buildPdf(PDFLib, tpl, ops.filter(o => !o.ln));
  assert.ok(out.length > noLines.length, 'the hairlines are drawn');
});

test('inverter phase comes from the inverter, not the KSEB connection', () => {
  const ctx = (plant, phase) => Object.assign({}, SREE, { customer: Object.assign({}, SREE.customer, { phase }), plant: Object.assign({}, SREE.plant, plant) });
  /* three-phase connection, single-phase inverter */
  const mixed = ctx({ inverter_type: 'Single phase' }, 'Three phase');
  assert.equal(KD.defaults('cov', mixed).inv_phase, 'Single');
  assert.equal(KD.defaults('cov', mixed).tariff, 'LT-1/Three', 'the tariff keeps the connection');
  assert.equal(KD.defaults('doi', mixed).inv_phase, 'Single Phase');
  assert.equal(KD.defaults('doi', mixed).ac_voltage, '230V, 1 Phase');
  /* no plant-level type: an inverter's own type, then the connection */
  assert.equal(KD.defaults('cov', ctx({ inverter_type: '', inverters: [{ type: '1 Ph on-grid', serial: 'A1' }] }, 'Three phase')).inv_phase, 'Single');
  assert.equal(KD.defaults('cov', ctx({ inverter_type: 'Three phase' }, 'Single phase')).inv_phase, 'Three');
  assert.equal(KD.defaults('cov', ctx({ inverter_type: '', inverters: [] }, 'Three phase')).inv_phase, 'Three');
  assert.equal(KD.invPhase({ inverter_type: 'Hybrid' }, {}), '');
});


/* ---- Bank documentation: the official Vendor Feasibility Report and the vendor–customer agreement ---- */
const LOAN = {
  customer: { name: 'Sreelatha K', consumer_no: '1146530000001', address: 'Lakshmi Bhavan, TC 12/345, Panavoor PO', district: 'Thiruvananthapuram', pincode: '695568',
    jansamarth_id: 'ANS-SOLAR-10000001-0000001', bank_account: '••••5678' },
  plant: { capacity: '3', panel_make: 'ReNew', panel_model: 'RPS2MH72BD550', panel_wattage: '550', panel_efficiency: '21.29', inverter_make: 'Solar Edge',
    inverter_capacity: '3', inverter_count: '1', application_no: 'NP-KLSEB26-10000001' },
  project: { kw: 3, cost: 220000 }, bill: { grand: 222223 },
  company: { name: 'JASPER SOLAR SOLUTIONS', address: 'Jasper Building, Anad Bank Junction, Nedumangad 695541',
    bank: { bank: 'State Bank of India', name: 'JASPER SOLAR SOLUTIONS', account: '00000012345678', ifsc: 'SBIN0000001' } },
  defaults: {}, today: '2026-11-10',
};

test('feasibility report: defaults from the profile, plant, tax bill and company bank', () => {
  const v = KD.defaults('bfr', LOAN);
  assert.deepEqual([v.discom_id, v.portal_id, v.jansamarth_id, v.state, v.oem, v.channel, v.mnre, v.status],
    ['KSEBL', 'NP-KLSEB26-10000001', 'ANS-SOLAR-10000001-0000001', 'KERALA', 'NA', 'NA', 'Yes', 'Feasible']);
  assert.deepEqual([v.epc_bank, v.epc_acname, v.epc_acno, v.epc_ifsc], ['State Bank of India', 'JASPER SOLAR SOLUTIONS', '00000012345678', 'SBIN0000001']);
  assert.deepEqual([v.cap_applied, v.cap_actual, v.cost], ['3', '3', '2,22,223/-'], 'the tax bill total, in Indian digit groups');
  assert.equal(KD.defaults('bfr', Object.assign({}, LOAN, { bill: null })).cost, '2,20,000/-', 'no tax bill: the project cost');
  for (const g of KD.DOCS.bfr.groups) for (const f of g.fields) assert.ok(f.k in v, 'bfr.' + f.k);
  assert.ok(!KD.DOCS.bfr.groups.some(g => g.fields.some(f => f.k === 'photos')), 'no photo field');
});

test('feasibility report: the official form on one plain page', async () => {
  const measure = await KD.measurer(PDFLib);
  const v = KD.values('bfr', LOAN, {});
  const r = KD.layout('bfr', v, measure);
  assert.equal(r.overflow, false);
  assert.equal(KD.DOCS.bfr.page, 'blank', 'no branding: a plain page');
  const text = r.ops.filter(o => o.t), at = t => text.find(o => o.t === t);
  for (const o of r.ops) assert.ok(!o.p && !o.img, 'one page, no pictures');
  for (const o of text) assert.ok(o.x >= 72 && o.x + measure(o.t, o.f, o.s) <= 523.5 && o.y > 60 && o.y < 800, o.t);
  assert.ok(at('Residential Roof Top Solar Installation') && at('Vendor Feasibility Report Format'));
  for (const l of ['1. Name of the Consumer:', '13. EPC Contractor Bank Details:', '14.RTS Capacity in KW Applied:', '17. Feasibility Report Status:', '19. Site Layout - Images (2-4 images to be uploaded):'])
    assert.ok(text.some(o => o.t === l || o.t === l + ' '), l);
  /* the bank account as a neat block: four labels, one colon column, the details in bold */
  const colons = text.filter(o => o.t === ':');
  assert.equal(colons.length, 4); assert.ok(colons.every(o => o.x === colons[0].x), 'colons line up');
  for (const t of ['JASPER SOLAR SOLUTIONS', '00000012345678', 'SBIN0000001']) assert.equal(at(t).f, 'HB', t + ' bold');
  assert.equal(at('Feasible').f, 'H'); assert.equal(at('Not Feasible').f, 'H');
  const blank = KD.layout('bfr', Object.assign({}, v, { jansamarth_id: '' }), measure);
  assert.ok(blank.ops.some(o => o.t === '____________________'), 'an empty value leaves a line to write on');
  const out = await KD.buildPdf(PDFLib, fs.readFileSync(path.join(ROOT, 'assets/kseb/blank.pdf')), r.ops);
  assert.equal((await PDFLib.PDFDocument.load(out)).getPageCount(), 1);
});

test('feasibility report: company seal & signature only when ticked and the pictures are there', async () => {
  const measure = await KD.measurer(PDFLib);
  const v = KD.values('bfr', LOAN, {}), on = Object.assign({}, v, { seal: '1' }), both = { sign: true, seal: true };
  assert.equal(v.seal, '', 'off by default');
  assert.ok(KD.DOCS.bfr.groups.find(g => g.fields.some(f => f.k === 'seal')).admin, 'the tick box is in an admin-only group');
  assert.ok(!KD.empty('bfr', v).includes('Print the company seal & signature'), 'an unticked box is not "still empty"');
  const sig = 'Authorised Signatory of the vendor with Stamp', lineY = r => r.ops.find(o => o.t === sig).y;
  const plain = KD.layout('bfr', v, measure, both), noPics = KD.layout('bfr', on, measure, null), r = KD.layout('bfr', on, measure, both);
  assert.ok(!plain.ops.some(o => o.img) && !noPics.ops.some(o => o.img), 'not ticked, or no pictures (not an admin): nothing drawn');
  assert.equal(lineY(noPics), lineY(plain), 'and the form keeps its place');
  const imgs = r.ops.filter(o => o.img), sg = imgs.find(o => o.img === 'sign'), se = imgs.find(o => o.img === 'seal'), y = lineY(r);
  assert.equal(imgs.length, 2); assert.equal(r.overflow, false);
  assert.ok(y > lineY(plain) && y <= 800, 'the signatory line moves down to make room');
  const lastText = Math.max(...r.ops.filter(o => o.t && o.t !== sig).map(o => o.y));
  for (const o of imgs) assert.ok(o.y > lastText + 4 && o.y + o.h < y - 8 && o.x >= 72 && o.x + o.w <= 523.5, o.img + ' sits between the form and the signatory line');
  assert.ok(sg.x + sg.w < se.x, 'signature at the left, seal at the right end, apart');
  assert.deepEqual(KD.layout('bfr', on, measure, { sign: false, seal: true }).ops.filter(o => o.img).map(o => o.img), ['seal'], 'only the picture that is uploaded');
  const tpl = fs.readFileSync(path.join(ROOT, 'assets/kseb/blank.pdf'));
  const pics = { sign: { bytes: fs.readFileSync(path.join(ROOT, 'assets/logo.png')), kind: 'png' }, seal: { bytes: fs.readFileSync(path.join(ROOT, 'assets/quote/thumb-front-hybrid.jpg')), kind: 'jpg' } };
  const out = await KD.buildPdf(PDFLib, tpl, r.ops, pics), doc = await PDFLib.PDFDocument.load(out);
  const nPics = d => { const xo = d.getPage(0).node.Resources().lookup(PDFLib.PDFName.of('XObject')); return xo ? xo.keys().length : 0; };
  assert.equal(nPics(doc), 2, 'both pictures in the PDF');
  const bare = await PDFLib.PDFDocument.load(await KD.buildPdf(PDFLib, tpl, r.ops, {}));
  assert.equal(nPics(bare), 0, 'a picture that is not given is left out, not an error');
});

test('work completion report: company seal & signature, admin only, when ticked and the pictures are there', async () => {
  const measure = await KD.measurer(PDFLib);
  const v = KD.values('wcr', RAJ, {}), on = Object.assign({}, v, { seal: '1' }), both = { sign: true, seal: true };
  assert.equal(v.seal, '', 'off by default');
  assert.ok(KD.DOCS.wcr.groups.find(g => g.fields.some(f => f.k === 'seal')).admin, 'the tick box is in an admin-only group');
  assert.ok(!KD.empty('wcr', v).includes('Print the company seal & signature'), 'an unticked box is not "still empty"');
  const plain = KD.layout('wcr', v, measure, both), noPics = KD.layout('wcr', on, measure, null), r = KD.layout('wcr', on, measure, both);
  assert.ok(!plain.ops.some(o => o.img) && !noPics.ops.some(o => o.img), 'not ticked, or no pictures (not an admin): nothing drawn');
  assert.deepEqual(noPics.ops, plain.ops, 'and the report stays exactly as it was');
  const imgs = r.ops.filter(o => o.img), sg = imgs.find(o => o.img === 'sign'), se = imgs.find(o => o.img === 'seal');
  assert.equal(imgs.length, 2); assert.equal(r.overflow, false, 'the report still fits');
  const forLine = r.ops.find(o => o.t && /^For /.test(o.t)), body = r.ops.filter(o => o.t && o.y < forLine.y - 30);
  const lastBody = Math.max(...body.map(o => o.y));
  assert.ok(sg.y + sg.h < forLine.y - 5 && sg.x + sg.w <= 536.5, 'signature above the "For ..." line, inside the right margin');
  assert.ok(se.x + se.w < forLine.x, 'seal to the left of the signatory block');
  for (const o of imgs) assert.ok(o.y > lastBody + 4, o.img + ' sits below the report text');
  assert.deepEqual(KD.layout('wcr', on, measure, { sign: false, seal: true }).ops.filter(o => o.img).map(o => o.img), ['seal'], 'only the picture that is uploaded');
  const tpl = fs.readFileSync(path.join(ROOT, 'assets/kseb/letterhead.pdf'));
  const pics = { sign: { bytes: fs.readFileSync(path.join(ROOT, 'assets/logo.png')), kind: 'png' }, seal: { bytes: fs.readFileSync(path.join(ROOT, 'assets/quote/thumb-front-hybrid.jpg')), kind: 'jpg' } };
  const doc = await PDFLib.PDFDocument.load(await KD.buildPdf(PDFLib, tpl, r.ops, pics));
  const xo = doc.getPage(0).node.Resources().lookup(PDFLib.PDFName.of('XObject'));
  assert.ok(xo && xo.keys().length >= 2, 'both pictures in the PDF');
});

/* a made-up maker quotation: 6 × 600 Wp Waaree panels, one 5 kW SolarEdge three-phase inverter, ₹3,30,000 */
const QDOC = { price: 330000, snap: {
  panels: [{ label: 'Waaree 600 TOPCon', details: 'Waaree Elite R Series DCR, 600+ Wp', name: 'Solar panels', wp: 600, qty: 6 }],
  inverter: [{ title: 'SolarEdge 3-Phase Inverter', details: 'SolarEdge SE5K three-phase', name: 'SolarEdge inverter', kw: 5, qty: 1 }] } };
const EMPTY = Object.assign({}, LOAN, { plant: {}, project: null, bill: null, quote: QDOC });

test('quoteFacts reads plant kW, panel make and Wp, inverter make', () => {
  assert.deepEqual(KD.quoteFacts(QDOC), { kw: '5', module_make: 'Waaree', module_wp: '600', inv_make: 'SolarEdge', inv_kw: '5', price: 330000 });
});

test('quoteFacts: kw_line and per-unit kW', () => {
  const f = KD.quoteFacts({ snap: { inverter: [{ title: 'Deye Micro Inverter', kw: 5, kw_line: 1, qty: 3 }] } });
  assert.equal(f.kw, '5'); assert.equal(f.inv_kw, '5'); assert.equal(f.inv_make, 'Deye');
  assert.equal(KD.quoteFacts({ snap: { inverter: [{ title: 'TSUN Microinverter', kw: 2, qty: 2 }] } }).kw, '4');
  assert.equal(KD.quoteFacts({ snap: { inverter: [{ title: 'Havells Inverter', kw: 2.5, qty: 1 }, { title: 'Havells Inverter', kw: 1, qty: 1 }] } }).kw, '3.5');
});

test('quoteFacts: generic title', () => {
  assert.equal(KD.quoteFacts({ snap: { inverter: [{ title: 'Microinverter', details: 'Option A · TSUN GEN3 TSOL-MS2000', kw: 2, qty: 1 }] } }).inv_make, '');
  assert.equal(KD.quoteFacts({ snap: { inverter: [{ title: 'Inverter', details: 'Growatt MIN 3000TL-X', kw: 3, qty: 1 }] } }).inv_make, 'Growatt');
  assert.equal(KD.quoteFacts({ snap: { panels: [{ details: 'Premier NeoBlack DCR, 600+ Wp', wp: 600, qty: 4 }] } }).module_make, 'Premier', 'no label: first word of the details');
});

test('quoteFacts without lines', () => {
  assert.deepEqual(KD.quoteFacts({ price: 1000 }), { kw: '', module_make: '', module_wp: '', inv_make: '', inv_kw: '', price: 1000 });
  assert.deepEqual(KD.quoteFacts(null), { kw: '', module_make: '', module_wp: '', inv_make: '', inv_kw: '', price: 0 });
});

test('pickQuote falls back when the saved pick is gone', () => {
  const qs = [{ id: 3, status: 'Draft' }, { id: 2, status: 'Accepted' }, { id: 1, status: 'Sent' }];
  assert.equal(KD.pickQuote(qs, 1).id, 1, 'the saved pick');
  assert.equal(KD.pickQuote(qs, 9).id, 2, 'pick gone: the accepted one');
  assert.equal(KD.pickQuote(qs, 0).id, 2, 'no pick: the accepted one');
  assert.equal(KD.pickQuote([{ id: 3, status: 'Draft' }, { id: 1, status: 'Sent' }], 0).id, 3, 'none accepted: the newest');
  assert.equal(KD.pickQuote([], 0), null);
  assert.equal(KD.pickQuote(null, 0), null);
});

test('pickQuote skips a rejected quotation unless it is picked', () => {
  const qs = [{ id: 3, status: 'Rejected' }, { id: 2, status: 'Sent' }, { id: 1, status: 'Sent' }];
  assert.equal(KD.pickQuote(qs, 0).id, 2, 'none accepted: the newest that is not rejected');
  assert.equal(KD.pickQuote(qs, 3).id, 3, 'a rejected quotation picked by hand is kept');
  assert.equal(KD.pickQuote([{ id: 3, status: 'Rejected' }], 0), null, 'only rejected ones: none');
});

test('agreement: profile wins, quotation fills empty', () => {
  const p = KD.defaults('bag', Object.assign({}, LOAN, { quote: QDOC }));
  assert.deepEqual([p.capacity, p.module_make, p.module_wp, p.inv_make, p.inv_kw, p.cost], ['3', 'ReNew', '550', 'Solar Edge', '3', 'Rs.2,22,223 + KSEB Charges.'], 'profile and tax bill kept');
  const q = KD.defaults('bag', EMPTY);
  assert.deepEqual([q.capacity, q.module_make, q.module_wp, q.inv_make, q.inv_kw, q.cost], ['5', 'Waaree', '600', 'SolarEdge', '5', 'Rs.3,30,000 + KSEB Charges.'], 'empty profile: from the quotation');
  assert.deepEqual([q.module_model, q.module_eff, q.pay1, q.pay2, q.pay3], ['', '', '60', '30', '10'], 'model, efficiency and payment split are not taken from the quotation');
  assert.deepEqual(KD.defaults('bag', Object.assign({}, EMPTY, { quote: null })), KD.defaults('bag', Object.assign({}, LOAN, { plant: {}, project: null, bill: null })), 'no quotation: as before');
});

test('agreement: cost order bill > project > quotation', () => {
  assert.equal(KD.defaults('bag', Object.assign({}, EMPTY, { bill: { grand: 250000 } })).cost, 'Rs.2,50,000 + KSEB Charges.');
  assert.equal(KD.defaults('bag', Object.assign({}, EMPTY, { project: { kw: 3, cost: 220000 } })).cost, 'Rs.2,20,000 + KSEB Charges.');
  assert.equal(KD.defaults('bag', EMPTY).cost, 'Rs.3,30,000 + KSEB Charges.');
});

test('zero profile values are filled from the quotation', () => {
  const z = KD.defaults('bag', Object.assign({}, EMPTY, { plant: { capacity: '0', panel_wattage: 0 } }));
  assert.equal(z.capacity, '5'); assert.equal(z.module_wp, '600');
});

test('mas and mag fill the same way', () => {
  const b = KD.defaults('bag', EMPTY);
  for (const d of ['mas', 'mag']) {
    const v = KD.defaults(d, EMPTY);
    assert.deepEqual([v.capacity, v.module_make, v.module_wp, v.inv_make, v.inv_kw, v.cost], ['5', 'Waaree', '600', 'SolarEdge', '5', 'Rs.3,30,000 + KSEB Charges.'], d);
    assert.deepEqual([v.capacity, v.cost], [b.capacity, b.cost], d + ' = bag');
  }
});

test('agreement: the MNRE wording filled in, below the stamp, signatures together', async () => {
  const measure = await KD.measurer(PDFLib);
  const v = KD.values('bag', LOAN, {});
  assert.deepEqual([v.capacity, v.module_make, v.module_model, v.module_wp, v.module_eff, v.inv_make, v.inv_kw, v.cost, v.pay1, v.pay2, v.pay3],
    ['3', 'ReNew', 'RPS2MH72BD550', '550', '21.29', 'Solar Edge', '3', 'Rs.2,22,223 + KSEB Charges.', '60', '30', '10']);
  const r = KD.layout('bag', v, measure), text = r.ops.filter(o => o.t && !o.pn); /* pn: the page numbers, below the text */
  assert.equal(r.overflow, false);
  assert.ok(r.pages >= 5 && r.pages <= 7, r.pages + ' pages');
  /* page 1 is the Kerala e-Stamp paper: text only in its writing band, below the stamp block and above the QR footer */
  assert.ok(text.filter(o => !o.p).every(o => o.y >= 540 && o.y <= 706), 'page 1 inside the stamp paper band');
  assert.equal(text.find(o => o.t === 'Whereas').p, 1, 'Whereas starts page 2');
  const long = KD.layout('bag', Object.assign({}, v, { address: 'PICHIMANGALATHU VEEDU PICHIMANGALAM VENJARAMOODU PULLAMPARA THIRUVANANTHAPURAM KERALA 695607 NEAR THE OLD TEMPLE ROAD JUNCTION' }), measure);
  assert.equal(long.overflow, false);
  assert.ok(long.ops.filter(o => o.t && !o.p && !o.pn).every(o => o.y >= 540 && o.y <= 706), 'a long address still fits the band (smaller text)');
  for (const o of text) assert.ok(o.x >= 66 && o.x + measure(o.t, o.f, o.s) <= 529.5 && o.y <= 780, o.t);
  const all = text.map(o => o.t).join(' ');
  for (const t of ['executed on 10-11-2026', 'Sreelatha K having residential electricity connection with consumer number 1146530000001', 'minimum 3kWp', 'ReNew make, RPS2MH72BD550 model, 550Wp capacity each and 21.29% efficiency', 'Solar Edge make, 3 kW', 'Rs.2,22,223 + KSEB Charges.', '60% as an advance'])
    assert.ok(all.includes(t), t);
  const last = Math.max(...r.ops.map(o => o.p || 0));
  for (const t of ['(Applicant)', '(Vendor)', 'Witness', 'For JASPER SOLAR SOLUTIONS']) assert.equal((text.find(o => o.t === t) || {}).p || 0, last, t + ' on the last page');
  const empty = KD.layout('bag', Object.assign({}, v, { module_model: '' }), measure).ops.map(o => o.t || '').join(' ');
  assert.ok(empty.includes('make, __________ model'), 'an empty field prints a blank to fill by hand');
  /* the opening paragraph (owner's wording, 2026-12-23); an empty date prints the day / month / year blanks */
  assert.ok(all.includes('This agreement is executed on 10-11-2026 for design, supply, installation, commissioning and 5-year comprehensive maintenance of RTS project/system along with warranty under PM Surya Ghar: Muft Bijli Yojana.'), 'opening paragraph');
  const noDate = KD.layout('bag', Object.assign({}, v, { date: '' }), measure), nd = noDate.ops.map(o => o.t || '').join(' ');
  assert.ok(nd.includes('executed on -------(Day)------(Month)-------(Year) for design'), 'no date: blanks to fill by hand');
  assert.equal(noDate.overflow, false);
  const out = await KD.buildPdf(PDFLib, fs.readFileSync(path.join(ROOT, 'assets/kseb/blank.pdf')), r.ops);
  assert.equal((await PDFLib.PDFDocument.load(out)).getPageCount(), r.pages);
});

test('MNRE Agreement: two versions - stamp paper (stamp part left empty) and plain A4 - same wording and fields as the bank agreement', async () => {
  const measure = await KD.measurer(PDFLib);
  const b = KD.values('bag', LOAN, {}), vs = KD.values('mas', LOAN, {}), vp = KD.values('mag', LOAN, {});
  /* the same fields, but the bank agreement also has its paper switch (each MNRE tab is one paper) */
  const noPaper = gs => gs.map(g => Object.assign({}, g, { fields: g.fields.filter(f => f.k !== 'paper') }));
  assert.deepEqual(vs, b); assert.deepEqual(vp, b); assert.deepEqual(KD.DOCS.mas.groups, noPaper(KD.DOCS.bag.groups)); assert.deepEqual(KD.DOCS.mag.groups, noPaper(KD.DOCS.bag.groups));
  assert.equal(KD.DOCS.mas.file, 'MNRE Agreement - Stamp paper'); assert.equal(KD.DOCS.mag.file, 'MNRE Agreement - Plain paper');
  /* stamp paper: the top of page 1 (the stamp) stays empty, the text starts in the writing band; the same layout as the bank page's agreement */
  const st = KD.layout('mas', vs, measure), bg = KD.layout('bag', b, measure);
  assert.deepEqual(st.ops, bg.ops); assert.equal(st.overflow, false);
  assert.ok(st.ops.filter(o => o.t && !o.p && !o.pn).every(o => o.y >= 540 && o.y <= 706), 'nothing on page 1 above the writing band - the stamp part is empty');
  assert.equal(st.ops.find(o => o.t === 'Whereas').p, 1, 'Whereas starts page 2');
  /* plain paper: from the top, as the owner's PDF */
  const r = KD.layout('mag', vp, measure), text = r.ops.filter(o => o.t && !o.pn), all = text.map(o => o.t).join(' ');
  assert.equal(r.overflow, false); assert.ok(r.pages >= 4 && r.pages <= 5, r.pages + ' pages (the owner\'s copy has 5)');
  assert.ok(text.filter(o => !o.p).some(o => o.y < 120), 'page 1 starts at the top of the sheet');
  assert.equal(text.find(o => o.t === 'Whereas').p || 0, 0, 'Whereas is on page 1, as in the owner\'s copy');
  for (const o of text) assert.ok(o.x >= 66 && o.x + measure(o.t, o.f, o.s) <= 529.5 && o.y <= 780, o.t);
  for (const lay of [st, r]) { const t = lay.ops.filter(o => o.t).map(o => o.t).join(' ');
    for (const x of ['executed on 10-11-2026', 'Sreelatha K having residential electricity connection with consumer number 1146530000001', 'minimum 3kWp', 'ReNew make, RPS2MH72BD550 model, 550Wp capacity each and 21.29% efficiency', 'Solar Edge make, 3 kW', 'Rs.2,22,223 + KSEB Charges.', '60% as an advance', '30% against Proforma Invoice', '10% after installation']) assert.ok(t.includes(x), x); }
  const last = Math.max(...r.ops.map(o => o.p || 0));
  for (const t of ['(Applicant)', '(Vendor)', 'Witness', 'For JASPER SOLAR SOLUTIONS']) assert.equal((text.find(o => o.t === t) || {}).p || 0, last, t + ' on the last page');
  const out = await KD.buildPdf(PDFLib, fs.readFileSync(path.join(ROOT, 'assets/kseb/blank.pdf')), r.ops);
  assert.equal((await PDFLib.PDFDocument.load(out)).getPageCount(), r.pages);
});

test('bank agreement: a paper switch - stamp paper unless set to plain, then plain A4 from the top; kept with the saved copy', async () => {
  const measure = await KD.measurer(PDFLib);
  const pf = KD.DOCS.bag.groups[0].fields[0];
  assert.deepEqual([KD.DOCS.bag.groups[0].g, pf.k, pf.t, pf.opt], ['Agreement', 'paper', 'paper', true], 'first on the form, in the Agreement group');
  assert.ok(![KD.DOCS.mas, KD.DOCS.mag].some(d => d.groups.some(g => g.fields.some(f => f.k === 'paper'))), 'the MNRE tabs are one paper each: no switch');
  const v = KD.values('bag', LOAN, {}), defs = KD.defaults('bag', LOAN);
  assert.equal(v.paper || '', '', 'a new agreement is for stamp paper, as before');
  assert.ok(!KD.empty('bag', v).includes('Print on'), 'never listed as still empty');
  /* stamp paper (unset or '') = the MNRE stamp-paper layout; plain = the MNRE plain-paper layout */
  const stamp = KD.layout('bag', v, measure), unset = KD.layout('bag', Object.assign({}, v, { paper: '' }), measure);
  const plainV = Object.assign({}, v, { paper: 'plain' }), plain = KD.layout('bag', plainV, measure);
  assert.deepEqual(stamp.ops, KD.layout('mas', v, measure).ops); assert.deepEqual(unset.ops, stamp.ops);
  assert.deepEqual(plain.ops, KD.layout('mag', v, measure).ops); assert.equal(plain.overflow, false);
  assert.ok(plain.ops.filter(o => o.t && !o.p).some(o => o.y < 120), 'plain paper: page 1 starts at the top of the sheet');
  assert.ok(stamp.ops.filter(o => o.t && !o.p).every(o => o.y >= 540), 'stamp paper: the top of page 1 stays empty');
  /* saving keeps 'plain' (it differs from the default) and drops stamp paper; a reprint reads it back */
  const o = KD.overrides('bag', plainV, defs);
  assert.equal(o.paper, 'plain'); assert.ok(!('paper' in KD.overrides('bag', v, defs)), 'stamp paper is the default: not stored');
  assert.equal(KD.values('bag', LOAN, o).paper, 'plain');
  const out = await KD.buildPdf(PDFLib, fs.readFileSync(path.join(ROOT, 'assets/kseb/blank.pdf')), plain.ops);
  assert.equal((await PDFLib.PDFDocument.load(out)).getPageCount(), plain.pages);
});

test('agreements: "Page n of N" at the bottom middle of every page, below the text, page 1 of the stamp paper too', async () => {
  const measure = await KD.measurer(PDFLib);
  const v = KD.values('bag', LOAN, {});
  for (const [doc, vals] of [['bag', v], ['bag', Object.assign({}, v, { paper: 'plain' })], ['mas', v], ['mag', v]]) {
    const r = KD.layout(doc, vals, measure), nums = r.ops.filter(o => o.pn), label = doc + (vals.paper ? ' plain' : '');
    assert.equal(nums.length, r.pages, label + ': one number per page');
    nums.forEach((o, i) => {
      assert.equal(o.t, `Page ${i + 1} of ${r.pages}`, label);
      assert.equal(o.p || 0, i, label + ': on its own page');
      assert.equal(o.y, 812, label + ': at the bottom');
      assert.ok(Math.abs(o.x + measure(o.t, o.f, o.s) / 2 - 297.5) < 0.01, label + ': centred');
    });
    const lowest = Math.max(...r.ops.filter(o => o.t && !o.pn).map(o => o.y));
    assert.ok(lowest <= 780 && lowest < 812 - 2 * nums[0].s, label + ': below the text');
  }
  /* the KSEB net metering agreement, Schedule pages included */
  const a = KD.layout('agr', KD.values('agr', NET, {}), measure), an = a.ops.filter(o => o.pn);
  assert.deepEqual(an.map(o => [o.t, o.p || 0]), Array.from({ length: a.pages }, (_, i) => [`Page ${i + 1} of ${a.pages}`, i]));
  /* other papers are not numbered */
  for (const d of ['wcr', 'bfr', 'cov']) assert.ok(!KD.layout(d, KD.values(d, d === 'bfr' ? LOAN : RAJ, {}), measure).ops.some(o => o.pn), d);
});

/* ---- KSEB Net Metering Agreement (Agreement tab): ₹200 e-Stamp paper, strike-outs, Schedule, profile fill ---- */
const NET = {
  customer: { name: 'SUMA DEVI R', consumer_no: '1146530000002', address: 'Sreekovil, Pandarakonam, Anad P O', district: 'Thiruvananthapuram', pincode: '695541',
    kseb_section: 'Chullimanoor', sanctioned_load: 3, phase: 'Single phase', tariff: 'LT-1A Domestic', local_body: 'Anad Grama Panchayath', lat: '8.63975', lng: '77.003603' },
  plant: { capacity: '3', meter_make: 'VISIONTEK', meter_serial: '17180001', meter_reading: '0.2794' },
  project: null, defaults: {}, today: '2026-11-11',
};

test('agreement: defaults from the profile and plant', () => {
  const v = KD.defaults('agr', NET);
  assert.deepEqual([v.date, v.place, v.category, v.voltage, v.load, v.capacity, v.premises, v.meter_by, v.net_meter_by, v.party2],
    ['2026-11-11', 'Anad', 'LT-1A', '240V', '3 KW', '3 KW', 'Owned', 'Consumer', 'KSEB', 'KSEB Limited'], 'solar meter the consumer\'s, net meter from KSEB');
  assert.deepEqual([v.meter_no, v.meter_make, v.meter_reading, v.gps, v.section, v.local_body], ['17180001', 'VISIONTEK', '0.2794 kWh', '8.63975,77.003603', 'Chullimanoor', 'Anad Grama Panchayath']);
  assert.equal(v.site_address, v.address);
  for (const g of KD.DOCS.agr.groups) for (const f of g.fields) assert.ok(f.k in v, 'agr.' + f.k);
  const t = KD.defaults('agr', { customer: { phase: 'Three phase', premises: 'Leased', tariff: 'Other', lat: '0', lng: '0' }, plant: { meter_by: 'kseb' }, today: '2026-11-11' });
  assert.deepEqual([t.voltage, t.premises, t.meter_by, t.net_meter_by, t.category, t.gps], ['415V', 'Leased', 'KSEB', 'KSEB', '', '']);
  assert.equal(KD.defaults('agr', { customer: {}, plant: { net_meter_by: 'consumer' } }).net_meter_by, 'Consumer');
  assert.deepEqual(KD.empty('agr', v), ['Distribution transformer & HT feeder (HT prosumer)', 'Village & survey number'], 'SPIN and wheeling are optional');
  assert.equal(KD.placeName('Thiruvananthapuram Corporation'), 'Thiruvananthapuram');
  assert.equal(KD.placeName('Nedumangad Municipality'), 'Nedumangad');
});

test('agreement: typed values for empty profile fields go to the profile', () => {
  const ctx = { customer: Object.assign({}, NET.customer, { lat: '', lng: '', sanctioned_load: 0 }), plant: { meter_make: 'VISIONTEK' } };
  const fill = KD.fill('agr', { date: '2026-11-11', transformer: 'Anad Jn TF', load: '3kw', gps: '8.6, 77.0', meter_make: 'GENUS', meter_reading: '12.5 kWh', premises: 'Leased', place: 'Anad', meter_by: '' }, ctx);
  assert.deepEqual(fill.map(f => [f.k, f.t, f.col, f.v]), [
    ['premises', 'c', 'premises', 'Leased'], ['load', 'c', 'sanctioned_load', '3'], ['meter_make', 'p', 'meter_make', 'GENUS'], ['meter_reading', 'p', 'meter_reading', '12.5'],
    ['transformer', 'c', 'transformer', 'Anad Jn TF'], ['gps', 'c', 'gps', '8.6,77.0']]);
  assert.deepEqual(KD.fill('agr', { gps: 'near the temple', load: 'three' }, ctx), [], 'text that is not a number / position is not stored');
  assert.deepEqual(KD.fill('agr', { gps: '8.7,77.1' }, NET).map(f => f.v), ['8.7,77.1'], 'a changed position goes to the profile');
  assert.deepEqual(KD.fill('agr', { gps: '8.7,77.1' }, { customer: { lat: '8.7', lng: '77.1' }, plant: {} }), [], 'an unchanged position is not saved again');
});

test('agreement: stamp paper page 1, strike-outs, Schedule table, signatures together', async () => {
  const measure = await KD.measurer(PDFLib);
  const v = KD.values('agr', NET, {});
  const r = KD.layout('agr', v, measure), text = r.ops.filter(o => o.t && !o.pn), all = text.map(o => o.t).join(' ');
  assert.equal(r.overflow, false);
  assert.ok(r.pages >= 4 && r.pages <= 6, r.pages + ' pages');
  assert.ok(text.filter(o => !o.p).every(o => o.y >= 540 && o.y <= 706), 'page 1 inside the e-Stamp writing band');
  assert.equal(text.find(o => /^Whereas, the consumer/.test(o.t)).p, 1, 'Whereas starts page 2');
  for (const t of ['made on this 11-11-2026 at Anad between SUMA DEVI R Consumer number 1146530000002', 'Electrical Section Chullimanoor hereinafter', 'having capacity 3 kW as per', '(SPIN) __________ as scheduled'])
    assert.ok(all.includes(t), t);
  /* the words under each strike line: the text op on that line, cut where the line starts and ends */
  const lineOf = (ops, x) => ops.find(t => t.t && (t.p || 0) === (x.p || 0) && Math.abs(x.ln[1] - (t.y - 0.27 * t.s)) < 0.02);
  const struck = ops => ops.filter(x => x.ln && x.ln[1] === x.ln[3] && x.w === 0.6 && lineOf(ops, x)).map(x => {
    const o = lineOf(ops, x);
    const at = px => { for (let i = 0; i <= o.t.length; i++) { const t = o.t.slice(0, i); if (Math.abs(o.x + measure(t, o.f, o.s) + (t.split(' ').length - 1) * (o.ws || 0) - px) < 0.02) return i; } return -1; };
    return o.t.slice(at(x.ln[0]), at(x.ln[2]));
  }).join(' | ');
  const lay = o => KD.layout('agr', Object.assign({}, v, o), measure).ops;
  /* default: owned, solar (energy) meter the consumer's, net meter from KSEB on rent */
  const dflt = struck(r.ops);
  assert.ok(/^or owned and possessed by consumer under a valid lease agreement( \| |$)/.test(dflt) || dflt.startsWith('or owned and possessed by consumer under') , dflt);
  assert.ok(dflt.includes('solar meter and') && dflt.includes('and the net meter'), 'rent "for net meter" only; consumer "provided the solar meter" only: ' + dflt);
  assert.ok(!dflt.includes('remit the rent') && !dflt.includes('And whereas the consumer has provided'), 'neither meter paragraph struck as a whole');
  assert.ok(all.includes('remit the rent for solar meter and net meter, as applicable'), 'the wording itself is unchanged');
  const leased = struck(lay({ premises: 'Leased' }));
  assert.ok(leased.replace(/ \| /g, ' ').startsWith('owned and possessed by him/her or'), leased);
  assert.ok(struck(lay({ meter_by: 'Consumer', net_meter_by: 'Consumer' })).includes('And whereas, the consumer shall remit the rent for'), 'both meters the consumer\'s: the rent paragraph');
  const both = struck(lay({ meter_by: 'KSEB', net_meter_by: 'KSEB' }));
  assert.ok(both.includes('And whereas the consumer has provided the solar meter') && !both.includes('remit'), 'both from KSEB: the consumer paragraph: ' + both);
  const rev = struck(lay({ meter_by: 'KSEB', net_meter_by: 'Consumer' }));
  assert.ok(rev.includes('and net meter') && rev.includes('the solar meter and'), rev);
  assert.equal(struck(lay({ premises: '', meter_by: '', net_meter_by: 'KSEB' })), '', 'not marked: nothing struck');
  /* the signatures: both parties and four witnesses on one page, after clause 16 */
  const last = text.find(o => o.t === '(2nd party)').p;
  for (const t of ['(1st party)', 'SUMA DEVI R', 'KSEB Limited']) assert.ok(text.some(o => o.t === t && o.p === last), t);
  assert.equal(text.filter(o => o.t === 'Witness 1' && o.p === last).length, 2);
  /* the Schedule: its own page, the table and values inside the frame */
  const sch = text.find(o => o.t === 'SCHEDULE to Solar Net Metering Agreement');
  assert.ok(sch.p > last && sch.u, 'Schedule after the signatures, underlined');
  const on = text.filter(o => o.p >= sch.p);
  for (const t of ['1146530000002/LT-1A', '240V', '17180001/VISIONTEK', '0.2794 kWh', '8.63975,77.003603', 'Anad Grama Panchayath', 'PREFERENCE 3', '1st Party', '2nd Party'])
    assert.ok(on.some(o => o.t === t), t);
  for (const o of on) assert.ok(o.x >= 56 && o.x + measure(o.t, o.f, o.s) <= 539.5 && o.y <= 780, o.t);
  for (const o of text) assert.ok(o.x >= 66 - 10 && o.x + measure(o.t, o.f, o.s) <= 539.5, o.t);
  const out = await KD.buildPdf(PDFLib, fs.readFileSync(path.join(ROOT, 'assets/kseb/blank.pdf')), r.ops);
  assert.equal((await PDFLib.PDFDocument.load(out)).getPageCount(), r.pages);
  /* a long address shrinks page 1 but stays in the band */
  const long = KD.layout('agr', Object.assign({}, v, { address: 'PICHIMANGALATHU VEEDU PICHIMANGALAM VENJARAMOODU PULLAMPARA THIRUVANANTHAPURAM KERALA 695607 NEAR THE OLD TEMPLE ROAD JUNCTION' }), measure);
  assert.equal(long.overflow, false);
  assert.ok(long.ops.filter(o => o.t && !o.p && !o.pn).every(o => o.y >= 540 && o.y <= 706));
});

/* the agreements are justified: every line of a paragraph but its last ends exactly at the right margin (word spacing ws) */
test('agreements: justified text', async () => {
  const measure = await KD.measurer(PDFLib);
  const width = o => o.x + measure(o.t, o.f, o.s) + (o.t.split(' ').length - 1) * (o.ws || 0);
  for (const [doc, ctx] of [['agr', NET], ['bag', LOAN]]) {
    const r = KD.layout(doc, KD.values(doc, ctx, {}), measure), text = r.ops.filter(o => o.t);
    const just = text.filter(o => o.ws);
    assert.ok(just.length > 50, doc + ': ' + just.length + ' justified lines');
    for (const o of just) assert.ok(Math.abs(width(o) - 529) < 0.05 && o.ws > 0 && o.ws <= 0.6 * o.s, doc + ' ends at the margin: ' + o.t);
    for (const o of text) assert.ok(width(o) <= 529.05, doc + ' inside the margin: ' + o.t);
    /* a paragraph's last line and the centred lines stay as they are */
    for (const t of ['as first party', 'applicable) and has requested KSEB Limited to provide connectivity to the said plant;', 'AND', 'Between'])
      for (const o of text.filter(x => x.t.endsWith(t))) assert.ok(!o.ws, doc + ' not justified: ' + o.t);
  }
  /* the PDF draws them with Tw word spacing */
  const r = KD.layout('agr', KD.values('agr', NET, {}), measure);
  const out = await KD.buildPdf(PDFLib, fs.readFileSync(path.join(ROOT, 'assets/kseb/blank.pdf')), r.ops);
  const doc = await PDFLib.PDFDocument.load(out), page = doc.getPage(1);
  const streams = [].concat(page.node.Contents() instanceof PDFLib.PDFArray ? page.node.Contents().asArray().map(x => doc.context.lookup(x)) : [page.node.Contents()]);
  const raw = streams.map(st => Buffer.from(PDFLib.decodePDFRawStream(st).decode()).toString('latin1')).join('\n');
  assert.ok(/[\d.]+ Tw/.test(raw) && /\b0 Tw/.test(raw), 'Tw set and reset');
});

/* ---- KSEB: Request letter (covering letter for registration) with the consumer no. and both phone numbers ---- */
test('request letter: defaults, one page, consumer no. and both phones', async () => {
  const ctx = { customer: { name: 'SUMA DEVI R', phone: '9800000002', consumer_no: '1146530000002', address: 'Sreekovil, Pandarakonam, Anad P O', district: 'Thiruvananthapuram', pincode: '695541', kseb_section: 'Chullimanoor' },
    plant: {}, project: null, defaults: { vendor_name: 'M/S JASPER SOLAR SOLUTIONS', vendor_phone: '0960 552 5552' }, today: '2026-11-11' };
  const v = KD.values('req', ctx, {});
  assert.deepEqual([v.section, v.name, v.consumer_no, v.phone, v.pincode, v.address, v.vendor_name, v.vendor_phone],
    ['Chullimanoor', 'SUMA DEVI R', '1146530000002', '9800000002', '695541', 'Sreekovil, Pandarakonam, Anad P O, Thiruvananthapuram', 'M/S JASPER SOLAR SOLUTIONS', '0960 552 5552']);
  assert.ok(v.body.includes('Consumer No. 1146530000002') && v.body.endsWith('Thank you for your attention and support.'));
  for (const g of KD.DOCS.req.groups) for (const f of g.fields) assert.ok(f.k in v, 'req.' + f.k);
  assert.deepEqual(KD.empty('req', v), []);
  const measure = await KD.measurer(PDFLib);
  const r = KD.layout('req', v, measure), text = r.ops.filter(o => o.t), at = t => text.find(o => o.t === t);
  assert.equal(r.overflow, false); assert.equal(r.size, 12);
  for (const o of text) assert.ok(!o.p && o.x >= 72 && o.x + measure(o.t, o.f, o.s) + (o.t.split(' ').length - 1) * (o.ws || 0) <= 523.05 && o.y <= 770, o.t);
  assert.ok(Math.abs(at('Date: 11.11.2026').x + measure('Date: 11.11.2026', 'T', 12) - 523) < 0.01, 'date at the right margin');
  for (const t of ['Chullimanoor', 'Consumer No: 1146530000002', 'Pin Code: 695541', 'SUMA DEVI R, Phone: 9800000002', 'M/S JASPER SOLAR SOLUTIONS, Phone: 0960 552 5552'])
    assert.ok(at(t), t);
  for (const t of ['From', 'Subject: Request for Registration of Solar Power Plant', 'Respected Sir,', 'Contact details:', 'Sincerely,']) assert.equal(at(t).f, 'TB', t);
  assert.ok(text.some(o => o.ws), 'the letter text is justified');
  assert.equal(at('Thank you for your attention and support.').ws, undefined, 'a last line is not');
  /* the order: To, From, Subject, text, contacts, signature */
  const ys = ['To,', 'From', 'Subject: Request for Registration of Solar Power Plant', 'Respected Sir,', 'Contact details:', 'Sincerely,'].map(t => at(t).y);
  assert.deepEqual(ys, ys.slice().sort((a, b) => a - b));
  /* an empty consumer number or phone leaves a line to write on */
  const bare = KD.layout('req', Object.assign({}, v, { consumer_no: '', phone: '' }), measure).ops.map(o => o.t || '');
  assert.ok(bare.includes('Consumer No: __________') && bare.includes('SUMA DEVI R, Phone: __________'));
  const out = await KD.buildPdf(PDFLib, fs.readFileSync(path.join(ROOT, 'assets/kseb/blank.pdf')), r.ops);
  assert.equal((await PDFLib.PDFDocument.load(out)).getPageCount(), 1);
});

/* every KSEB / bank document: fields that are straight copies of one profile field fill it when it is still empty */
test('documents fill empty profile fields, in the form the profile keeps them', () => {
  const ctx = { customer: { name: 'Test', phone: '', consumer_no: '', phase: '', address: '', email: 'x@example.com', sanctioned_load: 0 }, plant: { capacity: '', panel_wattage: '', inverter_capacity: '' } };
  const pick = (doc, o) => KD.fill(doc, o, ctx).map(f => [f.k, f.t + '.' + f.col, f.v]);
  assert.deepEqual(pick('wcr', { cust_phone: '+91 98111 11111', consumer_no: '1146 9100 00077', phase: 'Three', capacity: '3.3 KW', pv_watt: '550 Wp', inv_capacity: '2 × 1 KW (2 KW)', cust_name: 'Other' }),
    [['cust_phone', 'c.phone', '9811111111'], ['consumer_no', 'c.consumer_no', '1146910000077'], ['capacity', 'p.capacity', '3.3'], ['phase', 'c.phase', 'Three phase'], ['pv_watt', 'p.panel_wattage', '550']],
    'units go, phase spelled out; a combined inverter capacity and the name are not profile fills');
  assert.deepEqual(pick('cov', { app_date: '07.08.2026', installed: '31-02-2026', load: '4.3 kW', email: 'new@example.com', bank_ifsc: 'sbin0070422' }),
    [['load', 'c.sanctioned_load', '4.3'], ['email', 'c.email', 'new@example.com'], ['bank_ifsc', 'c.bank_ifsc', 'SBIN0070422'], ['app_date', 'p.application_date', '2026-08-07']]  ,
    'dates become YYYY-MM-DD (a date that does not exist is left out); a changed email replaces the one in the profile');
  assert.deepEqual(pick('bfr', { portal_id: 'NP - KLSEB26 - 1000001', jansamarth_id: 'ANS-SOLAR-1-2', pincode: '695 001', cap_actual: '3' }).map(x => x[1] + '=' + x[2]),
    ['p.application_no=NP-KLSEB26-1000001', 'c.jansamarth_id=ANS-SOLAR-1-2', 'c.pincode=695001', 'p.capacity=3']);
  assert.deepEqual(pick('bag', { module_wp: '550', module_eff: '21.29 %', capacity: '3.3' }).map(x => x[1]), ['p.capacity', 'p.panel_wattage', 'p.panel_efficiency'], 'the agreement for the bank fills the plant');
  assert.deepEqual(pick('doi', { phone: '12345', dc_voltage: 'abc' }), [], 'something that is not a phone / a number is not put in the profile');
  assert.deepEqual(KD.fill('wcr', { capacity: '3 KW' }, { customer: {}, plant: { capacity: '5' } }).map(f => f.v), ['3'], 'a changed value replaces the one in the profile');
  assert.deepEqual(KD.fill('wcr', { capacity: '5 KW' }, { customer: {}, plant: { capacity: '5' } }), [], 'the same value is not saved again');
  assert.deepEqual(pick('an1', { phone: '9800000001', load: '3', capacity: '3 kWp' }).map(x => x[1]), ['c.phone', 'c.sanctioned_load', 'p.capacity'], 'annexures too');
});

/* ---- MNRE: ALMM order declaration (vendor's declaration; module make, capacity, quantity and serial numbers) ---- */
test('ALMM declaration: defaults from the plant details, one page on the letterhead, table and wording', async () => {
  const ctx = { customer: { name: 'SUMA DEVI R', address: 'Sreekovil, Pandarakonam, Anad P O', district: 'Thiruvananthapuram', pincode: '695541' },
    plant: { capacity: '3', panel_make: 'TESTSUN', panel_wattage: '550', panels: [{ serial: 'TS550A0001' }, { serial: 'TS550A0002' }, { serial: 'TS550A0003' }, { serial: '' }] },
    project: null, defaults: { vendor_name: 'M/S JASPER SOLAR SOLUTIONS', sign_name: 'TEST SIGNATORY', sign_designation: 'CEO' }, today: '2026-11-14' };
  const v = KD.values('almm', ctx, {});
  assert.deepEqual([v.capacity, v.name, v.module_make, v.module_wp, v.module_count, v.panel_serials, v.sign_name, v.sign_designation, v.organization],
    ['3 kW', 'SUMA DEVI R', 'TESTSUN', '550 Wp', '3 Nos', 'TS550A0001\nTS550A0002\nTS550A0003', 'TEST SIGNATORY', 'CEO', 'JASPER SOLAR SOLUTIONS']);
  for (const g of KD.DOCS.almm.groups) for (const f of g.fields) assert.ok(f.k in v, 'almm.' + f.k);
  assert.deepEqual(KD.empty('almm', v), []);
  assert.equal(KD.DOCS.almm.page, 'letterhead');
  const measure = await KD.measurer(PDFLib);
  const r = KD.layout('almm', v, measure), text = r.ops.filter(o => o.t), lines = r.ops.filter(o => o.ln), all = text.map(o => o.t).join(' ');
  assert.equal(r.overflow, false); assert.equal(r.size, 12);
  const head = text.shift(); /* the date on the letterhead's own Date line */
  assert.deepEqual([head.t, head.x, head.y, head.f], ['14-11-2026', 432, 185, 'H']);
  for (const o of text) assert.ok(o.x >= 72 && o.x + measure(o.t, o.f, o.s) + (o.t.split(' ').length - 1) * (o.ws || 0) <= 523.05 && o.y >= 200 && o.y <= 742, o.t);
  assert.ok(text[0].u && text[0].f === 'TB' && text[0].t.startsWith('Vendor/ Bidders'), 'underlined bold title first');
  assert.ok(all.includes('of 3 kW capacity at the residence of SUMA DEVI R having project site at Sreekovil, Pandarakonam, Anad P O'));
  assert.ok(/List . I \(Solar PV Modules\) of ALMM Order/.test(all) && all.includes('liable for penal action'));
  for (const t of ['MAKE', 'CAPACITY', 'QUANTITY', 'SERIAL NUMBER', 'TESTSUN', '550 Wp', '3 Nos', 'TS550A0001, TS550A0002, TS550A0003', 'Name: TEST SIGNATORY', 'Designation: CEO', 'Organization: JASPER SOLAR SOLUTIONS', 'Date: 14.11.2026', '(Signature and Stamp)'])
    assert.ok(text.some(o => o.t === t), t);
  assert.equal(lines.length, 8, '5 rules across and 3 down');
  assert.ok(lines.every(o => o.ln[0] >= 72 && o.ln[2] <= 523 && o.w <= 0.5));
  assert.ok(text.find(o => o.t === 'TESTSUN').x > 72 + 102.75, 'values sit in the second column');
  /* a 10 kW plant with 19 long serial numbers still fits on the one page */
  const many = Object.assign({}, v, { panel_serials: Array.from({ length: 19 }, (_, i) => 'TS550A2026110' + String(1000 + i)).join('\n'), module_count: '19 Nos' });
  const m = KD.layout('almm', many, measure);
  assert.equal(m.overflow, false); assert.ok(m.size >= 9 && m.size <= 12);
  /* nothing known yet: blanks to fill by hand, still one page */
  const bare = KD.layout('almm', KD.values('almm', { customer: {}, plant: {}, defaults: {}, today: '2026-11-14' }, {}), measure);
  assert.equal(bare.overflow, false);
  assert.ok(bare.ops.some(o => o.t && o.t.includes('__________ kW capacity')) && bare.ops.some(o => o.t === 'Name: __________'));
});

/* ---- MNRE: undertaking / self-declaration for the domestic content requirement (DCR) ---- */
test('DCR declaration: defaults from the plant details, one page on the letterhead, numbered paragraphs and the module table', async () => {
  const ctx = { customer: { name: 'SUMA DEVI R', address: 'Sreekovil, Pandarakonam, Anad P O', district: 'Thiruvananthapuram', pincode: '695541' },
    plant: { capacity: '3', panel_make: 'TESTSUN', panel_wattage: '540', approved_on: '2026-10-05', dcr_po_no: '7', dcr_po_date: '2026-10-20', cell_maker: 'TESTCELL', cell_invoice_no: 'INV-T26-000123',
      panels: Array.from({ length: 6 }, (_, i) => ({ serial: 'TS540B000' + (i + 1) })) },
    project: null, defaults: { vendor_name: 'M/S JASPER SOLAR SOLUTIONS', vendor_email: 'office@example.test', sign_name: 'TEST SIGNATORY', sign_designation: 'CEO', sign_phone: '9000000000' }, today: '2026-11-14' };
  const v = KD.values('dcr', ctx, {});
  assert.deepEqual([v.date, v.vendor_name, v.capacity, v.name, v.sanction_no, v.sanction_date, v.module_wp, v.module_count, v.module_make, v.po_no, v.po_date, v.cell_maker, v.cell_invoice, v.sign_name, v.sign_designation, v.sign_phone, v.sign_email],
    ['2026-11-14', 'M/S JASPER SOLAR SOLUTIONS', '3.24 KW', 'SUMA DEVI R', '', '2026-10-05', '540 Wp', '6 Nos', 'TESTSUN', '7', '2026-10-20', 'TESTCELL', 'INV-T26-000123', 'TEST SIGNATORY', 'CEO', '9000000000', 'office@example.test']);
  assert.equal(v.panel_serials.split('\n').length, 6);
  for (const g of KD.DOCS.dcr.groups) for (const f of g.fields) assert.ok(f.k in v, 'dcr.' + f.k);
  assert.deepEqual(KD.empty('dcr', v), [], 'the sanction number is optional');
  assert.equal(KD.DOCS.dcr.page, 'letterhead');
  const measure = await KD.measurer(PDFLib);
  const r = KD.layout('dcr', v, measure), text = r.ops.filter(o => o.t), lines = r.ops.filter(o => o.ln), all = text.map(o => o.t).join(' ');
  assert.equal(r.overflow, false); assert.ok(r.size >= 10 && r.size <= 12, 'size ' + r.size);
  const head = text.shift(); /* the date on the letterhead's own Date line */
  assert.deepEqual([head.t, head.x, head.y, head.f], ['14-11-2026', 432, 185, 'H']);
  for (const o of text) assert.ok(!o.p && o.x >= 72 && o.x + measure(o.t, o.f, o.s) + (o.t.split(' ').length - 1) * (o.ws || 0) <= 523.05 && o.y >= 205 && o.y <= 742, o.t);
  const title = text[0], tw = measure(title.t, 'TB', title.s);
  assert.ok(title.f === 'TB' && title.s === r.size + 1 && title.t.startsWith('Undertaking/Self- Declaration'), 'bold title first, one point larger');
  assert.ok(Math.abs((title.x + tw / 2) - (72 + 523) / 2) < 0.01, 'title centred');
  assert.deepEqual(text.filter(o => /^[1-4]\.$/.test(o.t)).map(o => o.t), ['1.', '2.', '3.', '4.']);
  assert.ok(all.includes('M/S JASPER SOLAR SOLUTIONS has installed 3.24 KW DC Grid Connected Rooftop Solar PV Power Plant for SUMA DEVI R at'));
  assert.ok(all.includes('under sanction number dated 05-10-2026 issued by Kerala State Electricity Board.'));
  assert.ok(all.includes('I, TEST SIGNATORY on behalf of M/S JASPER SOLAR SOLUTIONS further declare'));
  /* the module table: bold label in the first column, the value on the same line in the second */
  const val = label => { const l = text.find(o => o.t === label && o.f === 'TB'); return l && text.find(o => o.y === l.y && o.x > l.x + 100); };
  assert.deepEqual(['PV Module Capacity', 'Number of PV Modules', 'PV Module Make', 'Purchase Order Number', 'Purchase Order Date', "Cell manufacturer's name", 'Cell GST invoice No'].map(l => (val(l) || {}).t),
    ['540 Wp', '6 Nos', 'TESTSUN', '7', '20-10-2026', 'TESTCELL', 'INV-T26-000123']);
  assert.ok(val('Sr No of PV Module').t.startsWith('TS540B0001, TS540B0002'));
  assert.equal(lines.length, 13, 'the rule under the title, 9 rules across the table and 3 down');
  assert.ok(lines.every(o => o.ln[0] >= 72 && o.ln[2] <= 523 && o.w <= 0.5), 'hairlines only, inside the margins');
  /* signature block at the right */
  const seal = text.find(o => o.t === '(Signature With official Seal)'), forv = text.find(o => o.t === 'For M/S JASPER SOLAR SOLUTIONS');
  assert.ok(seal && forv && seal.x === 318 && forv.x === 318 && forv.f === 'TB' && forv.y > seal.y);
  for (const t of ['Name: TEST SIGNATORY', 'Designation: CEO', 'Phone: 9000000000', 'Email: office@example.test']) assert.ok(text.some(o => o.t === t && o.x === 318 && o.y > forv.y), t);
  /* a sanction number, when typed, goes into the sentence */
  assert.ok(KD.layout('dcr', Object.assign({}, v, { sanction_no: 'KS/123' }), measure).ops.map(o => o.t || '').join(' ').includes('under sanction number KS/123 dated 05-10-2026'));
  /* 19 long serial numbers still fit on the one page */
  const many = KD.layout('dcr', Object.assign({}, v, { panel_serials: Array.from({ length: 19 }, (_, i) => 'TS540B2026110' + (1000 + i)).join('\n') }), measure);
  assert.equal(many.overflow, false); assert.ok(many.size >= 9);
  /* nothing known yet: blanks to fill by hand */
  const bare = KD.layout('dcr', KD.values('dcr', { customer: {}, plant: {}, defaults: {}, today: '2026-11-14' }, {}), measure);
  assert.equal(bare.overflow, false); assert.ok(bare.ops.some(o => o.t === 'Name: __________'));
});

/* ---- profile fields found missing when every paper was checked: sanction number, Electrical Inspectorate approval ---- */
test('papers read the sanction number and the Electrical Inspectorate approval from the profile', () => {
  const base = { customer: { name: 'SUMA DEVI R' }, project: null, defaults: {}, today: '2026-11-14' };
  const none = Object.assign({ plant: {} }, base), has = Object.assign({ plant: { sanction_no: 'KS/FEAS/123', ei_approval_no: 'EI/TVM/77', ei_approval_date: '2026-11-02' } }, base);
  assert.equal(KD.values('dcr', none, {}).sanction_no, '');
  assert.equal(KD.values('dcr', has, {}).sanction_no, 'KS/FEAS/123');
  assert.deepEqual([KD.values('doi', none, {}).energ, KD.values('doi', none, {}).energ_details, KD.values('an3', none, {}).inspector], ['Not Applicable', '', 'NOT APPLICABLE']);
  assert.deepEqual([KD.values('doi', has, {}).energ, KD.values('doi', has, {}).energ_details, KD.values('an3', has, {}).inspector], ['Yes', 'No. EI/TVM/77 dated 02-11-2026', 'YES']);
});

test('hybrid: both energy meters on the cover page and in the agreement schedule', async () => {
  const two = Object.assign({}, NET, { plant: Object.assign({}, NET.plant, { system_type: 'Hybrid', meter2_make: 'L&T', meter2_serial: '17180002', meter2_reading: '0' }) });
  assert.equal(KD.defaults('cov', NET).meter, 'VISIONTEK S/N: 17180001');
  assert.equal(KD.defaults('cov', two).meter, 'VISIONTEK S/N: 17180001\nL&T S/N: 17180002');
  const m = await KD.measurer(PDFLib), txt = (doc, v) => KD.layout(doc, v, m).ops.map(o => o.t).filter(Boolean);
  const cov = txt('cov', KD.defaults('cov', two)); assert.ok(cov.includes('VISIONTEK S/N: 17180001') && cov.includes('L&T S/N: 17180002'));
  const v = KD.defaults('agr', two), agr = txt('agr', v), blank = txt('agr', Object.assign({}, v, { meter2_reading: '' })), one = txt('agr', KD.defaults('agr', NET));
  ['1) 17180001/VISIONTEK', '2) 17180002/L&T', '1) 0.2794 kWh', '2) 0 kWh'].forEach(t => assert.ok(agr.includes(t), t));
  assert.ok(blank.includes('2) __________'));
  assert.ok(one.includes('17180001/VISIONTEK') && one.includes('0.2794 kWh') && !one.some(t => /^[12]\) (1718|0\.|_)/.test(t)));
  assert.deepEqual(KD.fill('agr', { meter2_no: '17180009', meter2_reading: '0 kWh' }, NET).map(f => [f.col, f.v]), [['meter2_serial', '17180009'], ['meter2_reading', '0']]);
});
