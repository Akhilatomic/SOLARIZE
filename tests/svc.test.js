// Service desk: the pure rules in assets/app55.js (status moves, due-by, overdue, warranty, AMC visits, low generation, bills, WhatsApp text)
const test = require('node:test'), assert = require('node:assert');
const fs = require('node:fs'), path = require('node:path');
const SVC = require('../assets/app55.js');

test('statuses and priorities', () => {
  assert.deepStrictEqual(SVC.STATUSES, ['Open', 'Assigned', 'Visit scheduled', 'In progress', 'Waiting for parts', 'Resolved', 'Closed', 'Cancelled']);
  assert.deepStrictEqual(SVC.PRIORITIES, ['Urgent', 'High', 'Normal', 'Low']);
  assert.deepStrictEqual(SVC.ACTIVE, ['Open', 'Assigned', 'Visit scheduled', 'In progress', 'Waiting for parts']);
  assert.ok(SVC.STATUSES.every(s => Array.isArray(SVC.MOVES[s])), 'every status has its moves');
});
test('canMove: the normal flow forward', () => {
  const flow = SVC.STATUSES.slice(0, 7);
  for (let i = 0; i < flow.length - 1; i++) assert.ok(SVC.canMove(flow[i], flow[i + 1]), flow[i] + ' → ' + flow[i + 1]);
});
test('canMove: cancel from any state except Closed; never to itself; unknown refused', () => {
  SVC.STATUSES.filter(s => s !== 'Closed' && s !== 'Cancelled').forEach(s => assert.ok(SVC.canMove(s, 'Cancelled'), s));
  assert.ok(!SVC.canMove('Closed', 'Cancelled'));
  SVC.STATUSES.forEach(s => assert.ok(!SVC.canMove(s, s), s));
  assert.ok(!SVC.canMove('Nope', 'Open')); assert.ok(!SVC.canMove('Open', 'Nope'));
  assert.ok(!SVC.canMove('Open', 'Closed'), 'a ticket is resolved before it is closed');
  assert.ok(!SVC.canMove('Closed', 'In progress'), 'a closed ticket only reopens');
});
test('reopen: Resolved, Closed and Cancelled go back to Open', () => {
  ['Resolved', 'Closed', 'Cancelled'].forEach(s => { assert.ok(SVC.canMove(s, 'Open'), s); assert.ok(SVC.isReopen(s, 'Open'), s); });
  assert.ok(!SVC.isReopen('Assigned', 'Open'));
  assert.ok(!SVC.canMove('Visit scheduled', 'Open'));
});
test('the PHP status moves are the same as the JS ones', () => {
  const php = fs.readFileSync(path.join(__dirname, '../api/service.php'), 'utf8');
  const block = php.slice(php.indexOf('const SVC_MOVES = ['), php.indexOf('];', php.indexOf('const SVC_MOVES = [')));
  const got = {}; for (const m of block.matchAll(/'([^']+)' => \[([^\]]*)\]/g)) got[m[1]] = [...m[2].matchAll(/'([^']+)'/g)].map(x => x[1]);
  assert.deepStrictEqual(got, SVC.MOVES);
  const st = /const SVC_STATUSES = \[([^\]]*)\]/.exec(php)[1];
  assert.deepStrictEqual([...st.matchAll(/'([^']+)'/g)].map(x => x[1]), SVC.STATUSES);
  assert.ok(php.includes('const SVC_WARRANTY_YEARS = ' + SVC.WARRANTY_YEARS + ';'));
});
test('dueBy: hours by priority, settings can change them', () => {
  assert.strictEqual(SVC.dueBy('2026-11-29 10:15', 'Urgent'), '2026-11-30 10:15');
  assert.strictEqual(SVC.dueBy('2026-11-29 10:15', 'High'), '2026-12-01 10:15');
  assert.strictEqual(SVC.dueBy('2026-11-29 10:15', 'Normal'), '2026-12-02 10:15');
  assert.strictEqual(SVC.dueBy('2026-12-29 23:30', 'Low'), '2027-01-05 23:30', 'across the year end');
  assert.strictEqual(SVC.dueBy('2026-11-29 10:15', 'Urgent', { Urgent: 4 }), '2026-11-29 14:15');
  assert.strictEqual(SVC.dueBy('2026-11-29T08:00:00', 'Whatever'), '2026-12-02 08:00', 'unknown priority = Normal; ISO with T accepted');
  assert.strictEqual(SVC.dueBy('2026-11-29', 'Urgent'), '2026-11-30 00:00');
  assert.strictEqual(SVC.dueBy('', 'Urgent'), ''); assert.strictEqual(SVC.dueBy('rubbish', 'Urgent'), '');
});
test('isOverdue: active and past due only', () => {
  const now = '2026-11-29 12:00';
  assert.strictEqual(SVC.isOverdue({ status: 'Open', due_by: '2026-11-29 11:59' }, now), true);
  assert.strictEqual(SVC.isOverdue({ status: 'In progress', due_by: '2026-11-29 12:00' }, now), false, 'due this minute is not late yet');
  assert.strictEqual(SVC.isOverdue({ status: 'Assigned', due_by: '2026-11-30 09:00' }, now), false);
  ['Resolved', 'Closed', 'Cancelled'].forEach(s => assert.strictEqual(SVC.isOverdue({ status: s, due_by: '2026-01-01 00:00' }, now), false, s));
  assert.strictEqual(SVC.isOverdue({ status: 'Open', due_by: '' }, now), false);
  assert.strictEqual(SVC.isOverdue(null, now), false);
});
test('warranty: warranty_till first, else 5 years from commissioning / installation, else unknown', () => {
  assert.strictEqual(SVC.warranty({ warranty_till: '2030-03-31' }, '2026-11-29'), 'in');
  assert.strictEqual(SVC.warranty({ warranty_till: '31-03-2026' }, '2026-11-29'), 'out', 'DD-MM-YYYY');
  assert.strictEqual(SVC.warranty({ warranty_till: '29/11/2026' }, '2026-11-29'), 'in', 'the last day still counts');
  assert.strictEqual(SVC.warranty({ commissioned_on: '2022-01-10' }, '2026-11-29'), 'in');
  assert.strictEqual(SVC.warranty({ commissioned_on: '2021-11-28' }, '2026-11-29'), 'out');
  assert.strictEqual(SVC.warranty({ installed_on: '2021-11-29' }, '2026-11-29'), 'in', 'installation date when not commissioned');
  assert.strictEqual(SVC.warranty({ warranty_till: 'soon', commissioned_on: '2025-01-01' }, '2026-11-29'), 'in', 'a bad till date falls back');
  assert.strictEqual(SVC.warranty({}, '2026-11-29'), 'unknown'); assert.strictEqual(SVC.warranty(null, '2026-11-29'), 'unknown');
  assert.strictEqual(SVC.warranty({ commissioned_on: '31-02-2024' }, '2026-11-29'), 'unknown', 'an impossible date is no date');
});
test('nextAmcVisit: interval after the start or the last visit, within the contract', () => {
  const c = { start: '2026-01-31', end: '2027-01-30', interval_months: 6, status: 'Active' };
  assert.strictEqual(SVC.nextAmcVisit(c), '2026-07-31');
  assert.strictEqual(SVC.nextAmcVisit(c, '2026-08-05'), null, 'the next one would be after the end');
  assert.strictEqual(SVC.nextAmcVisit({ ...c, end: '2027-12-31' }, '2026-08-05'), '2027-02-05');
  assert.strictEqual(SVC.nextAmcVisit({ start: '2026-01-31', end: '', interval_months: 1 }), '2026-02-28', 'month end clamped');
  assert.strictEqual(SVC.nextAmcVisit({ start: '2026-03-01', interval_months: 0 }), '2026-09-01', 'no interval = 6 months');
  assert.strictEqual(SVC.nextAmcVisit({ ...c, status: 'Expired' }), null);
  assert.strictEqual(SVC.nextAmcVisit({ ...c, start: '' }), null);
  assert.strictEqual(SVC.nextAmcVisit(c, '2025-01-01'), '2026-07-31', 'a visit before the start is ignored');
});
test('lowGen: last two readings against kWp × units × low %', () => {
  const rs = [{ date: '2026-10-01', kwh: 1000 }, { date: '2026-11-01', kwh: 1300 }, { date: '2026-11-11', kwh: 1400 }];
  assert.deepStrictEqual(SVC.lowGen(rs, 5, 4, 70), { avg: 10, expected: 20, low: true });
  assert.deepStrictEqual(SVC.lowGen([rs[2], rs[0], rs[1]], 3, 4, 70), { avg: 10, expected: 12, low: false }, 'sorted by date first');
  assert.deepStrictEqual(SVC.lowGen([{ date: '2026-11-01', kwh: 100 }, { date: '2026-11-04', kwh: 133 }], 3, 4, 70), { avg: 11, expected: 12, low: false });
  assert.deepStrictEqual(SVC.lowGen([rs[0]], 5, 4, 70), { avg: null, expected: 20, low: false }, 'one reading is not enough');
  assert.deepStrictEqual(SVC.lowGen([{ date: '2026-11-01', kwh: 100 }, { date: '2026-11-01', kwh: 120 }], 5, 4, 70), { avg: null, expected: 20, low: false }, 'same day');
  assert.deepStrictEqual(SVC.lowGen([{ date: '2026-11-01', kwh: 500 }, { date: '2026-11-05', kwh: 100 }], 5, 4, 70), { avg: null, expected: 20, low: false }, 'meter went back (replaced)');
  assert.strictEqual(SVC.lowGen(rs, 0, 4, 70).low, false, 'no kWp known: never low');
  assert.strictEqual(SVC.lowGen([], 5).expected, 20, 'defaults: 4 units per kWp');
});
test('billTotals: paise per line, total to the rupee', () => {
  assert.deepStrictEqual(SVC.billTotals([{ qty: 1, rate: 2500, gst: 18 }]), { taxable: 2500, gst: 450, total: 2950, round_off: 0 });
  assert.deepStrictEqual(SVC.billTotals([{ qty: 3, rate: 33.33, gst: 18 }, { qty: 1, rate: 100, gst: 0 }]), { taxable: 199.99, gst: 18, total: 218, round_off: 0.01 });
  assert.deepStrictEqual(SVC.billTotals([{ qty: 1, rate: 10.05, gst: 5 }]), { taxable: 10.05, gst: 0.5, total: 11, round_off: 0.45 });
  assert.deepStrictEqual(SVC.billTotals([{ qty: 2, rate: 0.1, gst: 12 }, { qty: 1, rate: 0.2, gst: 12 }]), { taxable: 0.4, gst: 0.04, total: 0, round_off: -0.44 });
  assert.deepStrictEqual(SVC.billTotals([]), { taxable: 0, gst: 0, total: 0, round_off: 0 });
  assert.deepStrictEqual(SVC.billTotals([{ qty: '2', rate: '1499.5', gst: '18' }, null]), { taxable: 2999, gst: 539.82, total: 3539, round_off: 0.18 });
});
test('waText: numbered and named placeholders', () => {
  assert.strictEqual(SVC.waText('Ticket {{1}} for {{2}} logged', ['SRV-0007', 'No generation']), 'Ticket SRV-0007 for No generation logged');
  assert.strictEqual(SVC.waText('Hi {{name}}, visit on {{ date }}', { name: 'Ravi', date: '2 Dec' }), 'Hi Ravi, visit on 2 Dec');
  assert.strictEqual(SVC.waText('{{1}} {{3}}', ['a']), 'a ');
  assert.strictEqual(SVC.waText('Amount {{amount}}', { amount: 0 }), 'Amount 0');
  assert.strictEqual(SVC.waText(null, []), '');
});
test('ymd and addMonths', () => {
  assert.strictEqual(SVC.ymd('2026-1-5'), '2026-01-05'); assert.strictEqual(SVC.ymd('05.01.2026'), '2026-01-05'); assert.strictEqual(SVC.ymd('2026-02-30'), '');
  assert.strictEqual(SVC.addMonths('2024-01-31', 1), '2024-02-29'); assert.strictEqual(SVC.addMonths('2026-11-15', 14), '2028-01-15'); assert.strictEqual(SVC.addMonths('x', 1), '');
});

test('jobMissing: checklist answer, work done and a signature (or a reason) are needed', () => {
  assert.deepStrictEqual(SVC.jobMissing({}), ['Checklist', 'Work done', 'Customer signature']);
  assert.deepStrictEqual(SVC.jobMissing({ checklist: [{ item: 'a', state: '' }], work_done: '  ' }), ['Checklist', 'Work done', 'Customer signature']);
  assert.deepStrictEqual(SVC.jobMissing({ checklist: [{ item: 'a', state: 'Issue' }], work_done: 'Cleaned', has_sign: true }), []);
  assert.deepStrictEqual(SVC.jobMissing({ checklist: [{ item: 'a', state: 'NA' }], work_done: 'x', no_sign_reason: 'ab' }), ['Customer signature'], 'a reason of 2 letters is not enough');
  assert.deepStrictEqual(SVC.jobMissing({ checklist: [{ item: 'a', state: 'OK' }], work_done: 'x', no_sign_reason: 'Customer away' }), []);
  assert.deepStrictEqual(SVC.jobMissing({ checklist: [{ item: 'a', state: 'Bogus' }], work_done: 'x', has_sign: 1 }), ['Checklist']);
});
test('jobChecklist: settings items with saved answers; old answers kept at the end', () => {
  const r = SVC.jobChecklist(['A', 'B'], [{ item: 'B', state: 'OK', note: 'fine' }, { item: 'Z', state: 'Issue', note: 'old' }, { item: 'A', state: 'Nope' }]);
  assert.deepStrictEqual(r, [{ item: 'A', state: '', note: '' }, { item: 'B', state: 'OK', note: 'fine' }, { item: 'Z', state: 'Issue', note: 'old' }]);
  assert.deepStrictEqual(SVC.jobChecklist(['A'], null), [{ item: 'A', state: '', note: '' }]);
});
test('jobGroup: today / overdue / upcoming / done', () => {
  const t = '2026-11-29';
  assert.strictEqual(SVC.jobGroup({ status: 'Scheduled', date: t }, t), 'today');
  assert.strictEqual(SVC.jobGroup({ status: 'Scheduled', date: '2026-11-20' }, t), 'overdue');
  assert.strictEqual(SVC.jobGroup({ status: 'Scheduled', date: '2026-12-02' }, t), 'upcoming');
  assert.strictEqual(SVC.jobGroup({ status: 'Scheduled', date: '' }, t), 'upcoming');
  assert.strictEqual(SVC.jobGroup({ status: 'In progress', date: '2026-11-01' }, t), 'today', 'a started job is today’s work');
  assert.strictEqual(SVC.jobGroup({ status: 'Done', date: t }, t), 'done');
  assert.strictEqual(SVC.jobGroup({ status: 'Cancelled', date: t }, t), 'done');
});
test('amcEnd / amcInterval: contract defaults (same as api/service_amc.php)', () => {
  assert.strictEqual(SVC.amcEnd('2026-01-15', 12), '2027-01-14');
  assert.strictEqual(SVC.amcEnd('2026-03-01', 12), '2027-02-28', 'the day before the 1st');
  assert.strictEqual(SVC.amcEnd('2026-01-31', 1), '2026-02-27', 'Feb clamped, then one day back');
  assert.strictEqual(SVC.amcEnd('2026-05-10'), '2027-05-09', 'no months = 12');
  assert.strictEqual(SVC.amcEnd('', 12), '');
  assert.deepStrictEqual([1, 2, 3, 4, 5, 12, 0].map(SVC.amcInterval), [12, 6, 4, 3, 2, 1, 12]);
});
test('dueTone / daysBetween: red past, yellow within 30 days, green later', () => {
  assert.strictEqual(SVC.daysBetween('2026-11-29', '2026-12-01'), 2);
  assert.strictEqual(SVC.daysBetween('2026-11-29', ''), null);
  assert.strictEqual(SVC.dueTone('2026-11-28', '2026-11-29'), 'r');
  assert.strictEqual(SVC.dueTone('2026-11-29', '2026-11-29'), 'y');
  assert.strictEqual(SVC.dueTone('2026-12-29', '2026-11-29'), 'y');
  assert.strictEqual(SVC.dueTone('2026-12-30', '2026-11-29'), 'g');
  assert.strictEqual(SVC.dueTone('2026-12-05', '2026-11-29', 3), 'g');
  assert.strictEqual(SVC.dueTone(null, '2026-11-29'), '');
});
test('billStatus / payNeedsRef', () => {
  assert.strictEqual(SVC.billStatus(218, 0), 'Unpaid');
  assert.strictEqual(SVC.billStatus(218, 100), 'Part paid');
  assert.strictEqual(SVC.billStatus(218, 218), 'Paid');
  assert.strictEqual(SVC.billStatus(218, 217.996), 'Paid', 'a part of a paisa short counts as paid');
  assert.strictEqual(SVC.billStatus(218, 300, true), 'Cancelled');
  assert.strictEqual(SVC.billStatus(0, 0), 'Unpaid');
  assert.strictEqual(SVC.payNeedsRef('Cash'), false); assert.strictEqual(SVC.payNeedsRef(' cash '), false);
  assert.strictEqual(SVC.payNeedsRef('UPI'), true); assert.strictEqual(SVC.payNeedsRef('Cheque'), true);
});

// ---------- Task 4: claims, spares, feedback, generation ----------
test('claimMoves: forward for everyone, one step back for managers', () => {
  assert.deepStrictEqual(SVC.claimMoves('Raised', false), ['Sent to maker']);
  assert.deepStrictEqual(SVC.claimMoves('Sent to maker', false), ['Approved', 'Rejected']);
  assert.deepStrictEqual(SVC.claimMoves('Sent to maker', true), ['Approved', 'Rejected', 'Raised']);
  assert.deepStrictEqual(SVC.claimMoves('Rejected', false), ['Closed']);
  assert.deepStrictEqual(SVC.claimMoves('Closed', false), []);
  assert.deepStrictEqual(SVC.claimMoves('Closed', true, 'Rejected'), ['Rejected'], 'back from Closed: where it came from');
  assert.deepStrictEqual(SVC.claimMoves('Closed', true, 'Fitted'), ['Fitted']);
  assert.deepStrictEqual(SVC.claimMoves('Closed', true, ''), ['Fitted', 'Rejected'], 'no log: either');
  assert.deepStrictEqual(SVC.claimMoves('Nope', true), []);
  assert.ok(SVC.claimIsBack('Fitted', 'Replacement received') && !SVC.claimIsBack('Replacement received', 'Fitted'));
  assert.strictEqual(SVC.claimPrev([{ status: 'Raised' }, { status: 'Sent to maker' }, { status: 'Rejected' }]), 'Sent to maker');
  assert.strictEqual(SVC.claimPrev([{ status: 'Raised' }]), '');
  assert.ok(SVC.CLAIM_STATUSES.every(s => Array.isArray(SVC.CLAIM_FWD[s]) && Array.isArray(SVC.CLAIM_BACK[s])), 'every status has both lists');
  assert.strictEqual(SVC.claimStep('Rejected'), 2); assert.strictEqual(SVC.claimStep('Closed'), 5);
});
test('the PHP claim moves are the same as the JS ones', () => {
  const php = fs.readFileSync(path.join(__dirname, '../api/service_more.php'), 'utf8');
  const read = name => { const i = php.indexOf(`const ${name} = [`), block = php.slice(i, php.indexOf('];', i)); const got = {};
    for (const m of block.matchAll(/'([^']+)' => \[([^\]]*)\]/g)) got[m[1]] = [...m[2].matchAll(/'([^']+)'/g)].map(x => x[1]); return got; };
  assert.deepStrictEqual(read('SVC_CLAIM_FWD'), SVC.CLAIM_FWD);
  assert.deepStrictEqual(read('SVC_CLAIM_BACK'), SVC.CLAIM_BACK);
  const st = /const SVC_CLAIM_ST = \[([^\]]*)\]/.exec(php)[1];
  assert.deepStrictEqual([...st.matchAll(/'([^']+)'/g)].map(x => x[1]), SVC.CLAIM_STATUSES);
  const it = /const SVC_CLAIM_ITEMS = \[([^\]]*)\]/.exec(php)[1];
  assert.deepStrictEqual([...it.matchAll(/'([^']+)'/g)].map(x => x[1]), SVC.CLAIM_ITEMS);
});
test('spareLow and spareStock', () => {
  assert.strictEqual(SVC.spareLow(2, 2), true, 'at the minimum');
  assert.strictEqual(SVC.spareLow(2.5, 2), false);
  assert.strictEqual(SVC.spareLow(0, 0), false, 'no minimum set: not low');
  assert.strictEqual(SVC.spareLow(-1, 0), true, 'below zero is always low');
  assert.strictEqual(SVC.spareStock([{ qty: 10 }, { qty: -3 }, { qty: -0.5 }, { qty: 2 }]), 8.5);
  assert.strictEqual(SVC.spareStock([]), 0);
});
test('feedbackStats: average, low, stars', () => {
  const s = SVC.feedbackStats([{ rating: 5 }, { rating: 2 }, { rating: 4 }, { rating: null }, { rating: 1 }]);
  assert.deepStrictEqual(s, { count: 5, rated: 4, avg: 3, low: 2, by_stars: { 1: 1, 2: 1, 3: 0, 4: 1, 5: 1 } });
  assert.strictEqual(SVC.feedbackStats([{ rating: 5 }, { rating: 4 }, { rating: 4 }]).avg, 4.33);
  assert.strictEqual(SVC.feedbackStats([]).avg, null);
});
test('genBackwards: a meter going back', () => {
  const rs = [{ date: '2026-10-01', kwh: 1000 }, { date: '2026-11-01', kwh: 1300 }];
  assert.strictEqual(SVC.genBackwards(rs, '2026-11-10', 1200), 'less than 2026-11-01');
  assert.strictEqual(SVC.genBackwards(rs, '2026-11-10', 1350), '');
  assert.strictEqual(SVC.genBackwards(rs, '2026-10-15', 1400), 'more than 2026-11-01');
  assert.strictEqual(SVC.genBackwards([], '2026-10-15', 5), '');
});

test('WhatsApp settings: template name, language, switched on with no template', () => {
  assert.strictEqual(SVC.waTpl(' SVC Ticket-Logged_2 '), 'svcticketlogged_2');
  assert.strictEqual(SVC.waTpl(null), '');
  assert.strictEqual(SVC.waLang('en_US'), 'en_US');
  assert.strictEqual(SVC.waLang('ml-IN'), 'mlIN');
  assert.strictEqual(SVC.waLang(''), 'en');
  assert.deepStrictEqual(SVC.waOnNoTemplate({ a: { on: 1, template: '' }, b: { on: 0, template: '' }, c: { on: 1, template: 'svc_c' }, d: { on: 1, template: '--' } }), ['a', 'd']);
  assert.deepStrictEqual(SVC.waOnNoTemplate(undefined), []);
});

// ---------- Completed work: customers by DCR certificate date (app71.js) ----------
test('dcrPeriod: whole calendar months back from today; no date = none; a future date counts as recent', () => {
  const t = '2026-12-12';
  assert.strictEqual(SVC.dcrPeriod('2026-12-01', t), 'm3');
  assert.strictEqual(SVC.dcrPeriod('2026-09-13', t), 'm3', 'just under 3 months');
  assert.strictEqual(SVC.dcrPeriod('2026-09-12', t), 'm6', 'exactly 3 months ago is in 3 to 6');
  assert.strictEqual(SVC.dcrPeriod('2026-06-13', t), 'm6');
  assert.strictEqual(SVC.dcrPeriod('2026-06-12', t), 'm12', 'exactly 6 months ago is in 6 to 12');
  assert.strictEqual(SVC.dcrPeriod('2025-12-13', t), 'm12');
  assert.strictEqual(SVC.dcrPeriod('2025-12-12', t), 'old', 'a year or more');
  assert.strictEqual(SVC.dcrPeriod('', t), 'none'); assert.strictEqual(SVC.dcrPeriod('rubbish', t), 'none');
  assert.strictEqual(SVC.dcrPeriod('2027-01-05', t), 'm3');
  assert.strictEqual(SVC.dcrPeriod('03-09-2026', t), 'm6', 'dd-mm-yyyy is read too');
});
test('monthsBetween and agoText', () => {
  assert.strictEqual(SVC.monthsBetween('2026-09-03', '2026-12-02'), 2);
  assert.strictEqual(SVC.monthsBetween('2026-09-03', '2026-12-03'), 3);
  assert.strictEqual(SVC.monthsBetween('2026-01-31', '2026-02-28'), 1, '31 Jan + 1 month = 28 Feb');
  assert.strictEqual(SVC.agoText('2026-12-12', '2026-12-12'), 'Today');
  assert.strictEqual(SVC.agoText('2026-12-11', '2026-12-12'), 'Yesterday');
  assert.strictEqual(SVC.agoText('2026-11-20', '2026-12-12'), '22 days ago');
  assert.strictEqual(SVC.agoText('2026-11-12', '2026-12-12'), '1 month ago');
  assert.strictEqual(SVC.agoText('2026-09-03', '2026-12-12'), '3 months ago');
  assert.strictEqual(SVC.agoText('2025-12-12', '2026-12-12'), '1 year ago');
  assert.strictEqual(SVC.agoText('2024-10-01', '2026-12-12'), '2 years 2 months ago');
  assert.strictEqual(SVC.agoText('2027-01-01', '2026-12-12'), '', 'nothing for a future date');
  assert.strictEqual(SVC.agoText('', '2026-12-12'), '');
});
const DCR_ROWS = [
  { id: 1, name: 'Anil', phone: '98470 11111', district: 'Nedumangad', consumer_no: '1146793000001', dcr_no: '1111-2222-3333-4444', dcr_date: '2026-09-03', last_service: '' },
  { id: 2, name: 'beena', phone: '9847022222', district: 'Kattakada', consumer_no: '', dcr_no: '', dcr_date: '2026-09-20', last_service: '2026-11-30' },
  { id: 3, name: 'Chandran', phone: '', district: 'Vellanad', consumer_no: '', dcr_no: '', dcr_date: '2025-06-01', last_service: '' },
  { id: 4, name: 'Deepa', phone: '9847044444', district: 'Nedumangad', consumer_no: '', dcr_no: '', dcr_date: '', last_service: '' },
  { id: 5, name: 'Ajay', phone: '', district: '', consumer_no: '', dcr_no: '', dcr_date: '2026-09-03', last_service: '' },
  { id: 6, name: 'Aadhi', phone: '', district: '', consumer_no: '', dcr_no: '', dcr_date: '', last_service: '' }];
test('dcrGroups: newest first by DCR month, same date by name, no DCR date last by name', () => {
  const g = SVC.dcrGroups(DCR_ROWS, {}, '2026-12-12');
  assert.deepStrictEqual(g.map(x => [x.key, x.label]), [['2026-09', 'September 2026'], ['2025-06', 'June 2025'], ['none', 'DCR date not entered']]);
  assert.deepStrictEqual(g[0].rows.map(r => r.id), [2, 5, 1], 'newest date first, then Ajay before Anil on the same date');
  assert.deepStrictEqual(g[2].rows.map(r => r.id), [6, 4]);
  const o = SVC.dcrGroups(DCR_ROWS, { sort: 'old' }, '2026-12-12');
  assert.deepStrictEqual(o.map(x => x.key), ['2025-06', '2026-09', 'none'], 'oldest first; no DCR date still last');
  assert.deepStrictEqual(o[1].rows.map(r => r.id), [5, 1, 2]);
});
test('dcrGroups: search, period and "never serviced" filters', () => {
  const ids = f => SVC.dcrGroups(DCR_ROWS, f, '2026-12-12').reduce((a, g) => a.concat(g.rows.map(r => r.id)), []);
  assert.deepStrictEqual(ids({ q: 'nedumangad' }), [1, 4], 'place');
  assert.deepStrictEqual(ids({ q: 'BEENA' }), [2], 'name, any case');
  assert.deepStrictEqual(ids({ q: '9847011111' }), [1], 'phone digits match a spaced phone');
  assert.deepStrictEqual(ids({ q: '3333-4444' }), [1], 'DCR certificate no.');
  assert.deepStrictEqual(ids({ q: '000001' }), [1], 'consumer no.');
  assert.deepStrictEqual(ids({ period: 'm6' }), [5, 1]);
  assert.deepStrictEqual(ids({ period: 'old' }), [3]);
  assert.deepStrictEqual(ids({ period: 'none' }), [6, 4]);
  assert.deepStrictEqual(ids({ period: 'm3' }), [2], '20 Sep is under 3 months before 12 Dec');
  assert.deepStrictEqual(ids({ never: 1 }), [5, 1, 3, 6, 4], 'customers with a finished service visit drop out');
  assert.deepStrictEqual(SVC.dcrGroups([], {}, '2026-12-12'), []);
});
test('dcrCounts and dcrLatest', () => {
  assert.deepStrictEqual(SVC.dcrCounts(DCR_ROWS, '2026-12-12'), { all: 6, m3: 1, m6: 2, m12: 0, old: 1, none: 2 });
  assert.deepStrictEqual(SVC.dcrLatest(DCR_ROWS, 3).map(r => r.id), [2, 5, 1]);
  assert.deepStrictEqual(SVC.dcrLatest(DCR_ROWS).map(r => r.id), [2, 5, 1, 3], 'customers without a DCR date are not in the latest list');
  assert.deepStrictEqual(SVC.DCR_PERIODS.map(p => p[0]), ['m3', 'm6', 'm12', 'old', 'none']);
});
test('dcrGroups: filter by DCR year and month; a month alone = that month in every year; no DCR date left out', () => {
  const rows = DCR_ROWS.concat([{ id: 7, name: 'Gokul', dcr_date: '2025-09-15', last_service: '' }]);
  const ids = f => SVC.dcrGroups(rows, f, '2026-12-12').reduce((a, g) => a.concat(g.rows.map(r => r.id)), []);
  assert.deepStrictEqual(ids({ year: '2026' }), [2, 5, 1]);
  assert.deepStrictEqual(ids({ year: '2025' }), [7, 3]);
  assert.deepStrictEqual(ids({ year: '2026', month: 9 }), [2, 5, 1]);
  assert.deepStrictEqual(ids({ year: '2026', month: '6' }), [], 'June 2026: nobody');
  assert.deepStrictEqual(ids({ month: 9 }), [2, 5, 1, 7], 'every September, newest first');
  assert.deepStrictEqual(ids({ month: 6 }), [3]);
  assert.deepStrictEqual(ids({ year: '2024' }), []);
  assert.deepStrictEqual(ids({ year: '2026', q: 'beena' }), [2], 'with the search');
  assert.deepStrictEqual(ids({ year: '', month: '' }), [2, 5, 1, 7, 3, 6, 4], 'no year / month = everyone, no DCR date last');
});
test('dcrYears and dcrMonths: what the Year and Month selects offer', () => {
  const rows = DCR_ROWS.concat([{ id: 7, name: 'Gokul', dcr_date: '2025-09-15' }]);
  assert.deepStrictEqual(SVC.dcrYears(rows), [['2026', 3], ['2025', 2]]);
  const all = SVC.dcrMonths(rows, ''), y26 = SVC.dcrMonths(rows, '2026');
  assert.strictEqual(all.length, 13); assert.strictEqual(all[9], 4); assert.strictEqual(all[6], 1); assert.strictEqual(all[1], 0);
  assert.strictEqual(y26[9], 3); assert.strictEqual(y26[6], 0);
  assert.deepStrictEqual(SVC.dcrYears([]), []);
  assert.strictEqual(SVC.MONTH_NAMES[8], 'September');
});
test('nextAmcVisit: first_visit skips the visit marks already past (Give service from the DCR date)', () => {
  const c = { start: '2026-09-10', end: '2027-09-10', interval_months: 3, first_visit: '2026-12-12' };
  assert.strictEqual(SVC.nextAmcVisit(c), '2027-03-10', '10 Dec is before 12 Dec: skipped');
  assert.strictEqual(SVC.nextAmcVisit({ ...c, first_visit: '2026-12-10' }), '2026-12-10', 'a mark on the first day counts');
  assert.strictEqual(SVC.nextAmcVisit({ ...c, first_visit: '' }), '2026-12-10');
  assert.strictEqual(SVC.nextAmcVisit(c, '2027-03-12'), '2027-06-12', 'after a visit: interval from that visit');
  assert.strictEqual(SVC.nextAmcVisit({ ...c, start: '2026-01-31', end: '', interval_months: 1, first_visit: '2026-04-15' }), '2026-04-30', 'month ends kept from the start');
  assert.strictEqual(SVC.nextAmcVisit({ ...c, first_visit: '2027-09-11' }), null, 'nothing left before the end');
});
test('giveStart and giveVisits: 1 year of 3-monthly visits from the DCR date, past ones skipped', () => {
  const T = '2026-12-12';
  assert.deepStrictEqual(SVC.giveStart('2026-09-10', 12, true, T), { start: '2026-09-10', from: 'dcr' });
  assert.deepStrictEqual(SVC.giveStart('2025-11-01', 12, true, T), { start: T, from: 'today' }, 'the year from the DCR date is over');
  assert.deepStrictEqual(SVC.giveStart('2025-12-12', 12, true, T), { start: '2025-12-12', from: 'dcr' }, 'ends today: still counts');
  assert.deepStrictEqual(SVC.giveStart('', 12, true, T), { start: T, from: 'today' }, 'no DCR date');
  assert.deepStrictEqual(SVC.giveStart('2027-01-05', 12, true, T), { start: T, from: 'today' }, 'a DCR date in the future');
  assert.deepStrictEqual(SVC.giveStart('2026-09-10', 12, false, T), { start: T, from: 'today' }, 'counted from today');
  assert.deepStrictEqual(SVC.giveVisits('2026-09-10', 12, 3, T), ['2027-03-10', '2027-06-10', '2027-09-10']);
  assert.deepStrictEqual(SVC.giveVisits(T, 12, 3, T), ['2027-03-12', '2027-06-12', '2027-09-12', '2027-12-12'], 'from today: all 4');
  assert.deepStrictEqual(SVC.giveVisits('2026-12-01', 12, 3, T), ['2027-03-01', '2027-06-01', '2027-09-01', '2027-12-01']);
});
test('jobMissing: ticks count as work done, except Other issue without a line', () => {
  const ok = { checklist: [{ item: 'a', state: 'OK' }], has_sign: true };
  assert.deepStrictEqual(SVC.jobMissing({ ...ok, works: ['Cleaning'] }), []);
  assert.deepStrictEqual(SVC.jobMissing({ ...ok, works: ['Periodic maintenance', 'Other issue'] }), ['Work done']);
  assert.deepStrictEqual(SVC.jobMissing({ ...ok, works: ['Other issue'], work_done: 'Inverter fan replaced' }), []);
  assert.deepStrictEqual(SVC.jobMissing({ ...ok, works: ['Bogus'] }), ['Work done']);
  assert.deepStrictEqual(SVC.WORKS, ['Periodic maintenance', 'Cleaning', 'Other issue']);
});
test('visitLayout: the technician visit list PDF pages', () => {
  const cu = (n, o) => Object.assign({ name: n, phone: '9446000001', alt_phone: '', address: 'House 1, Main road', district: 'Vellanad', lat: null, lng: null }, o || {});
  const row = (id, o) => Object.assign({ id, ticket_no: 'SRV-' + id, date: '2027-03-15', type: 'Periodic maintenance', status: 'Scheduled', overdue: false, priority: 'Normal', title: 'Periodic maintenance', details: '', notes: '',
    customer: cu('Cust ' + id), plant: { capacity: '3', panel_make: 'Test', panel_wattage: '540', panel_count: '6', inverter_make: 'Inv', inverter_capacity: '3', warranty: 'in', dcr_date: '2026-09-03' },
    plan: { name: 'Periodic maintenance', visit: 2, charge: 'Free', includes: 'Check-up and cleaning' }, last_service: '2026-12-03' }, o || {});
  const txt = L => L.pages.map(p => p.ops.filter(o => o.t === 'text').map(o => o.txt).join('\n')).join('\n---\n');
  const one = SVC.visitLayout({ company: { name: 'Test Solar' }, tech: 'Anil', from: '2027-03-15', to: '2027-03-15', rows: [row(1, { customer: cu('Indira', { lat: 8.5, lng: 76.9, alt_phone: '9446000002' }) })], made: '12 Dec 2026, 10:00' });
  const t1 = txt(one);
  assert.strictEqual(one.pages.length, 1);
  assert.ok(t1.includes('VISIT LIST') && t1.includes('Anil · Mon 15 Mar 2027') && t1.includes('1 visit'), 'header: technician, day, count');
  assert.ok(!t1.includes('Mon 15 Mar 2027 · 1 visit'), 'a single day: no day heading');
  assert.ok(t1.includes('Periodic maintenance · visit 2 · Free') && !/₹|\d{3,},\d|price/i.test(t1), 'plan: Free / Chargeable, never an amount');
  assert.ok(!t1.includes('Complaint'), 'the automatic title is not repeated as a complaint');
  assert.ok(t1.includes('DCR 3 Sept 2026 · In warranty') && t1.includes('9446000001 / 9446000002'));
  assert.ok(t1.includes('Page 1 of 1') && t1.includes('Made 12 Dec 2026, 10:00'));
  const links = one.pages[0].ops.filter(o => o.t === 'link').map(o => o.url);
  assert.deepStrictEqual(links, ['tel:+919446000001', 'tel:+919446000002', 'https://maps.google.com/?q=8.5,76.9'], 'phones and the map are tappable');
  assert.strictEqual(SVC.vlMap({ address: 'House 1', district: 'Vellanad' }), 'https://www.google.com/maps/search/?api=1&query=House%201%2C%20Vellanad', 'no location: search the address');
  assert.strictEqual(SVC.vlMap({}), '');
  /* overdue first, a heading per day, Everyone shows the technician, a complaint shows */
  const rows = [row(2, { date: '2027-03-16' }), row(3, { overdue: true, date: '2027-03-10', priority: 'Urgent', plan: null, title: 'Inverter shows grid fault', details: 'Since Monday', type: 'Repair / complaint', assigned_name: 'Anil' }), row(4, { assigned_name: '' })];
  const many = SVC.visitLayout({ company: {}, tech: 'Everyone', from: '2027-03-15', to: '2027-03-21', rows: [rows[1], rows[2], rows[0]] });
  const t2 = txt(many), at = s => t2.indexOf(s);
  assert.ok(at('Overdue · still open · 1') < at('Mon 15 Mar 2027 · 1 visit') && at('Mon 15 Mar 2027 · 1 visit') < at('Tue 16 Mar 2027 · 1 visit'), 'overdue, then each day in order');
  assert.ok(t2.includes('Was due 10 Mar 2027 · Urgent') && t2.includes('Inverter shows grid fault — Since Monday'));
  assert.ok(t2.includes('Technician') && t2.includes('Nobody yet'), 'Everyone: who goes');
  assert.ok(t2.includes('Mon 15 Mar 2027 to Sun 21 Mar 2027') && t2.includes('3 visits · 1 overdue'));
  /* many visits: more pages, a visit never split, page numbers */
  const big = SVC.visitLayout({ company: {}, tech: 'Anil', from: '2027-03-15', to: '2027-03-15', rows: Array.from({ length: 14 }, (_, i) => row(10 + i)) });
  assert.ok(big.pages.length >= 3, 'several pages');
  big.pages.forEach((p, i) => { const ys = p.ops.filter(o => o.t === 'text' && o.s >= 9 && o.s < 13).map(o => o.y); assert.ok(Math.max(...ys) <= 297 - 16, 'page ' + (i + 1) + ' stays above the footer');
    assert.ok(p.ops.some(o => o.txt === `Page ${i + 1} of ${big.pages.length}`)); });
  const many2 = SVC.visitLayout({ company: {}, tech: 'Anil', from: '2027-03-15', to: '2027-03-16', rows: Array.from({ length: 8 }, (_, i) => row(40 + i)) });
  assert.ok(many2.pages.length >= 2 && many2.pages[1].ops.some(o => o.txt === 'Mon 15 Mar 2027 · 8 visits · continued'), 'a day running onto the next page: its heading again, continued');
  const starts = big.pages.map(p => p.ops.filter(o => o.t === 'text' && /^\d+\.$/.test(o.txt)).length);
  assert.strictEqual(starts.reduce((a, b) => a + b, 0), 14, 'every visit once');
  big.pages.forEach(p => { const nums = p.ops.filter(o => o.t === 'text' && /^\d+\.$/.test(o.txt)).length, custs = p.ops.filter(o => o.t === 'text' && o.txt === 'Customer').length; assert.strictEqual(nums, custs, 'a visit is not split'); });
  assert.ok(txt(SVC.visitLayout({ company: {}, tech: 'Anil', from: '2027-03-15', to: '2027-03-15', rows: [] })).includes('No open visits for these days.'));
});
test('visitPlan: by place, the day route to Google Maps (owner 2026-12-12, "build 4")', () => {
  const cu = (n, d, o) => Object.assign({ name: n, phone: '9446000001', address: 'House ' + n, district: d, pincode: '', lat: null, lng: null }, o || {});
  const row = (id, c, o) => Object.assign({ id, ticket_no: 'SRV-' + id, date: '2027-03-15', type: 'Periodic maintenance', status: 'Scheduled', overdue: false, customer: c, plant: {}, title: '', details: '', notes: '' }, o || {});
  const rows = [row(1, cu('Zed', 'Vithura')), row(2, cu('Amy', 'Nedumangad', { pincode: '695541' })), row(3, cu('Bob', 'Nedumangad', { pincode: '695100', lat: 8.6, lng: 77.0 })), row(4, cu('Cal', '')),
    row(5, cu('Dee', 'Palode'), { overdue: true, date: '2027-03-10' })];
  const P = SVC.visitPlan({ tech: 'Anil', from: '2027-03-15', to: '2027-03-15', rows });
  assert.deepStrictEqual(P.groups.map(g => g.rows.map(r => r.id)), [[5], [3, 2, 1, 4]], 'overdue first; then by place, PIN code within a place, no place last');
  assert.deepStrictEqual([...P.num.entries()], [[5, 1], [3, 2], [2, 3], [1, 4], [4, 5]], 'numbered in that order');
  assert.strictEqual(P.routes.length, 1, 'one route for the day, the overdue riding with it');
  const rt = P.routes[0];
  assert.deepStrictEqual(rt.nums, [2, 3, 1, 4, 5], 'Nedumangad (2 then 3), Palode (overdue 1), Vithura (4), then Cal with no place (a house name is still a stop)');
  assert.strictEqual(rt.late, 1);
  const u = new URL(rt.links[0].url);
  assert.strictEqual(u.origin + u.pathname, 'https://www.google.com/maps/dir/');
  assert.strictEqual(u.searchParams.get('api'), '1');
  assert.strictEqual(u.searchParams.get('origin'), null, 'starts from where the phone is');
  assert.strictEqual(u.searchParams.get('waypoints'), '8.6,77|House Amy, Nedumangad, 695541|House Dee, Palode|House Zed, Vithura', 'a map pin when there is one, else the address');
  assert.strictEqual(u.searchParams.get('destination'), 'House Cal');
  /* no address and no pin: left off, said */
  const P2 = SVC.visitPlan({ tech: 'Anil', from: '2027-03-15', to: '2027-03-15', rows: [row(1, cu('A', 'X')), row(2, cu('B', 'Y')), row(3, { name: 'Nowhere' })] });
  assert.deepStrictEqual(P2.routes[0].missing, [3]);
  /* one stop: no route (its own map link is enough); Everyone: none (several technicians) */
  assert.strictEqual(SVC.visitPlan({ tech: 'Anil', from: '2027-03-15', to: '2027-03-15', rows: [row(1, cu('A', 'X'))] }).routes.length, 0);
  assert.strictEqual(SVC.visitPlan({ tech: 'Everyone', from: '2027-03-15', to: '2027-03-15', rows }).routes.length, 0);
  /* a week: a route per day */
  const wk = SVC.visitPlan({ tech: 'Anil', from: '2027-03-15', to: '2027-03-21', rows: [row(1, cu('A', 'X')), row(2, cu('B', 'Y')), row(3, cu('C', 'X'), { date: '2027-03-16' }), row(4, cu('D', 'Y'), { date: '2027-03-16' })] });
  assert.deepStrictEqual(wk.routes.map(r => [r.date, r.nums]), [['2027-03-15', [1, 2]], ['2027-03-16', [3, 4]]]);
});
test('vlRoute: at most 10 stops a link, the next part from the last stop before', () => {
  const st = Array.from({ length: 23 }, (_, i) => 'S' + (i + 1)), L = SVC.vlRoute(st);
  assert.deepStrictEqual(L.map(l => [l.from, l.to]), [[1, 10], [11, 20], [21, 23]]);
  const p2 = new URL(L[1].url).searchParams;
  assert.strictEqual(p2.get('origin'), 'S10'); assert.strictEqual(p2.get('destination'), 'S20'); assert.strictEqual(p2.get('waypoints').split('|').length, 9);
  assert.strictEqual(new URL(L[0].url).searchParams.get('waypoints').split('|').length, 9);
  assert.strictEqual(new URL(SVC.vlRoute(['A', 'B'])[0].url).searchParams.get('waypoints'), 'A');
});
test('visitLayout: route box and place names in the PDF', () => {
  const cu = (n, d) => ({ name: n, phone: '', address: 'House ' + n, district: d });
  const row = (id, c) => ({ id, ticket_no: 'SRV-' + id, date: '2027-03-15', type: 'Periodic maintenance', status: 'Scheduled', overdue: false, customer: c, plant: {}, title: '', details: '', notes: '' });
  const L = SVC.visitLayout({ company: {}, tech: 'Anil', from: '2027-03-15', to: '2027-03-15', rows: [row(1, cu('Zed', 'Vithura')), row(2, cu('Amy', 'Nedumangad')), row(3, cu('Ann', 'Nedumangad'))] });
  const t = L.pages[0].ops.filter(o => o.t === 'text').map(o => o.txt).join('\n'), at = s => t.indexOf(s);
  assert.ok(t.includes('3 stops in this order: 1, 2, 3') && t.includes('Open the route in Google Maps'), 'route box');
  assert.ok(at('Nedumangad · 2 visits') < at('Vithura · 1 visit') && at('Open the route') < at('Nedumangad · 2 visits'), 'place names in order, after the route');
  assert.ok(L.pages[0].ops.some(o => o.t === 'link' && o.url.startsWith('https://www.google.com/maps/dir/?api=1')), 'the route link is tappable');
  const one = SVC.visitLayout({ company: {}, tech: 'Anil', from: '2027-03-15', to: '2027-03-15', rows: [row(1, cu('Zed', 'Vithura')), row(2, cu('Amy', 'Vithura'))] });
  assert.ok(!one.pages[0].ops.some(o => o.t === 'text' && /· \d+ visits?$/.test(o.txt) && o.txt.startsWith('Vithura')), 'one place only: no place name');
});
test('jobMissing: a photo of the signed paper sheet stands for the checklist and signature', () => {
  assert.deepStrictEqual(SVC.jobMissing({ has_sheet: 1 }), ['Work done']);
  assert.deepStrictEqual(SVC.jobMissing({ has_sheet: 1, works: ['Cleaning'] }), []);
  assert.deepStrictEqual(SVC.jobMissing({ has_sheet: 1, works: ['Other issue'] }), ['Work done']);
  assert.deepStrictEqual(SVC.jobMissing({ works: ['Cleaning'] }), ['Checklist', 'Customer signature']);
});

/* QR stickers (owner 2026-12-13, "build 5"): these codes were read back with a real reader (MuPDF's zxing-cpp) before being fixed here */
const qrHash = q => require('node:crypto').createHash('sha1').update(q.rows.map(r => r.map(c => c ? 1 : 0).join('')).join('\n')).digest('hex');
test('QR code: the sticker link and two others stay exactly as checked', () => {
  const a = SVC.qr('https://solarize.jasper.solar/s/K7M2XQ9PLT', 'Q');
  assert.deepStrictEqual([a.version, a.size, a.level], [4, 33, 'Q']);
  assert.strictEqual(qrHash(a), 'de37e0a01a7448886aece715fcb45d1910201989');
  assert.strictEqual(qrHash(SVC.qr('HELLO WORLD', 'Q')), 'c133d2ccce6df8cac1a9604a259118e343381dd1');
  const v8 = SVC.qr('https://solarize.jasper.solar/s/ZZZZZZZZZZ?sent=1&x=' + 'y'.repeat(80), 'M'); /* version 7 and up carry version bits */
  assert.deepStrictEqual([v8.version, qrHash(v8)], [8, '58b39267f57d053e8db76c0a7bfd22f6451e8ff4']);
});
test('QR code: structure', () => {
  const q = SVC.qr('https://solarize.jasper.solar/s/23456789AB', 'Q'), n = q.size, R = q.rows;
  /* the three finder squares: a dark ring, a light ring, a dark 3×3 centre */
  for (const [cx, cy] of [[3, 3], [n - 4, 3], [3, n - 4]]) {
    assert.ok(R[cy][cx] && R[cy - 3][cx - 3] && R[cy + 3][cx + 3] && !R[cy - 2][cx] && !R[cy][cx + 2] && R[cy - 1][cx - 1], 'finder at ' + cx + ',' + cy);
  }
  for (let i = 8; i < n - 8; i++) assert.strictEqual(R[6][i], i % 2 === 0, 'timing row ' + i); /* the timing lines alternate */
  assert.ok(R[n - 8][8], 'the dark module');
  /* the format bits read back: level Q (11) and the mask, with a valid BCH check (XOR 0x5412) */
  let f = 0; for (let i = 0; i <= 5; i++) f |= (R[i][8] ? 1 : 0) << i; f |= (R[7][8] ? 1 : 0) << 6; f |= (R[8][8] ? 1 : 0) << 7; f |= (R[8][7] ? 1 : 0) << 8;
  for (let i = 9; i < 15; i++) f |= (R[8][14 - i] ? 1 : 0) << i;
  const d = (f ^ 0x5412) >>> 10; assert.strictEqual(d >>> 3, 3); assert.strictEqual(d & 7, q.mask);
  let r = d; for (let i = 0; i < 10; i++) r = (r << 1) ^ ((r >>> 9) * 0x537); assert.strictEqual((d << 10 | r) ^ 0x5412, f);
  /* the size grows with the text and the error correction */
  assert.strictEqual(SVC.qr('a', 'L').size, 21);
  assert.strictEqual(SVC.qr('https://solarize.jasper.solar/s/23456789AB', 'M').version, 3);
  assert.strictEqual(SVC.qr('k'.repeat(240), 'L').version, 10);
  assert.throws(() => SVC.qr('k'.repeat(300), 'L'), /Too long/);
  assert.strictEqual(SVC.qr('x', 'nonsense').level, 'M');
});
test('QR stickers on the A4 sheet of 8', () => {
  const L = SVC.QR_LABEL;
  assert.ok(Math.abs(2 * L.left + 2 * L.w + L.gap - 210) < 0.05 && Math.abs(2 * L.top + 4 * L.h - 297) < 0.05, 'the labels fill A4 exactly');
  const p = SVC.qrSheet(3, 1).map(x => [x.page, +x.x.toFixed(2), +x.y.toFixed(2)]);
  assert.deepStrictEqual(p, [[0, 4.65, 13.1], [0, 106.25, 13.1], [0, 4.65, 80.8]]);
  const q = SVC.qrSheet(4, 7).map(x => [x.page, +x.x.toFixed(2), +x.y.toFixed(2)]); /* label 7 = bottom left; then a new sheet */
  assert.deepStrictEqual(q, [[0, 4.65, 216.2], [0, 106.25, 216.2], [1, 4.65, 13.1], [1, 106.25, 13.1]]);
  assert.deepStrictEqual(SVC.qrSheet(1, 99)[0].y.toFixed(1), '216.2'); /* past the last label: the last one */
  assert.deepStrictEqual(SVC.qrSheet(1, 'x')[0].x, 4.65);
  assert.ok(SVC.SOURCES.includes('QR sticker'));
  const php = fs.readFileSync(path.join(__dirname, '../api/service.php'), 'utf8').match(/const SVC_SOURCES = \[([^\]]*)\]/)[1];
  assert.deepStrictEqual(SVC.SOURCES, php.split(',').map(s => s.trim().replace(/^'|'$/g, '')), 'SOURCES the same as SVC_SOURCES in api/service.php');
});
test('monthly report: month name, time to fix, percent', () => {
  assert.strictEqual(SVC.repMonth('2026-12'), 'December 2026');
  assert.strictEqual(SVC.repMonth('2025-03'), 'March 2025');
  assert.strictEqual(SVC.repMonth('nonsense'), '');
  assert.strictEqual(SVC.repHours(null), '—');
  assert.strictEqual(SVC.repHours(0.01), '1 minute');
  assert.strictEqual(SVC.repHours(0.5), '30 minutes');
  assert.strictEqual(SVC.repHours(1), '1 hour');
  assert.strictEqual(SVC.repHours(27), '27 hours');
  assert.strictEqual(SVC.repHours(47.94), '47.9 hours');
  assert.strictEqual(SVC.repHours(60), '2.5 days');
  assert.strictEqual(SVC.repPct(1, 2), 50);
  assert.strictEqual(SVC.repPct(2, 3), 67);
  assert.strictEqual(SVC.repPct(0, 0), null);
});
test('monthly report: the change against the month before', () => {
  assert.deepStrictEqual(SVC.repDelta(12, 9, 'bad', 'Nov'), { text: '+3 vs Nov', tone: 'r' }, 'more complaints is bad');
  assert.deepStrictEqual(SVC.repDelta(7, 9, 'bad', 'Nov'), { text: '−2 vs Nov', tone: 'g' }, 'fewer complaints is good');
  assert.deepStrictEqual(SVC.repDelta(9, 9, 'bad', 'Nov'), { text: 'Same as Nov', tone: '' });
  assert.deepStrictEqual(SVC.repDelta(30, 20, '', 'Nov'), { text: '+10 vs Nov', tone: '' }, 'neither good nor bad: no colour');
  assert.deepStrictEqual(SVC.repDelta(80, 85, 'good', 'Nov', '%'), { text: '−5 pts vs Nov', tone: 'r' });
  assert.deepStrictEqual(SVC.repDelta(20, 27, 'bad', 'Nov', 'h'), { text: '−7 hours vs Nov', tone: 'g' });
  assert.deepStrictEqual(SVC.repDelta(4.5, 4.2, 'good', 'Nov', '★'), { text: '+0.3★ vs Nov', tone: 'g' });
  assert.deepStrictEqual(SVC.repDelta(null, 3, 'good', 'Nov'), { text: '', tone: '' }, 'nothing to compare');
  assert.deepStrictEqual(SVC.repDelta(3, null, 'good', 'Nov'), { text: '', tone: '' });
});
test('visit reminder: the day kept on the bell line', () => {
  assert.strictEqual(SVC.eveDay(20261214), '2026-12-14');
  assert.strictEqual(SVC.eveDay('20270101'), '2027-01-01');
  assert.strictEqual(SVC.eveDay(0), '');
  assert.strictEqual(SVC.eveDay(null), '');
  assert.strictEqual(SVC.eveDay(123), '');
});

/* Service desk › Duplicate serials (app73.js) */
test('duplicate serials: search and kind filter, chip counts', () => {
  const cp = (name, item, phone = '', district = '') => ({ customer_id: 1, name, phone, district, item, serial: 'x' });
  const gs = [
    { serial: 'ST4323-07506AAB6-DB', kind: 'Inverter', where: 'customers', copies: [cp('YOHANNAN A', 'Inverter', '9000000001', 'Kollam'), cp('SHERIFA BEEVI M', 'Inverter')] },
    { serial: 'PNL 0001', kind: 'Panel', where: 'plant', copies: [cp('ANU', 'Panel'), cp('ANU', 'Panel')] },
    { serial: 'MIX-1', kind: 'Inverter and panel', where: 'customers', copies: [cp('BINU', 'Inverter'), cp('CINU', 'Panel')] },
  ];
  assert.strictEqual(SVC.dupSn(' St4323 - 07506aab6-DB '), 'st432307506aab6db');
  assert.deepStrictEqual(SVC.dupCounts(gs), { all: 3, Inverter: 2, Panel: 2, customers: 2 });
  assert.deepStrictEqual(SVC.dupCounts([]), { all: 0, Inverter: 0, Panel: 0, customers: 0 });
  const sns = f => SVC.dupFilter(gs, f).map(g => g.serial);
  assert.deepStrictEqual(sns({}), ['ST4323-07506AAB6-DB', 'PNL 0001', 'MIX-1']);
  assert.deepStrictEqual(sns({ kind: 'Inverter' }), ['ST4323-07506AAB6-DB', 'MIX-1'], 'a mixed group shows under both kinds');
  assert.deepStrictEqual(sns({ kind: 'Panel' }), ['PNL 0001', 'MIX-1']);
  assert.deepStrictEqual(sns({ q: 'st4323 07506' }), ['ST4323-07506AAB6-DB'], 'a serial typed with spaces instead of dashes');
  assert.deepStrictEqual(sns({ q: 'pnl0001' }), ['PNL 0001'], 'a serial typed without its space');
  assert.deepStrictEqual(sns({ q: 'sherifa' }), ['ST4323-07506AAB6-DB'], 'by customer name');
  assert.deepStrictEqual(sns({ q: '9000000001' }), ['ST4323-07506AAB6-DB'], 'by phone');
  assert.deepStrictEqual(sns({ q: 'kollam' }), ['ST4323-07506AAB6-DB'], 'by place');
  assert.deepStrictEqual(sns({ q: 'binu', kind: 'Panel' }), ['MIX-1'], 'search and kind together');
  assert.deepStrictEqual(sns({ q: 'nobody' }), []);
  assert.deepStrictEqual(SVC.dupFilter(null, {}), []);
});

/* Plant details editor: the warning under a serial as it is typed (app12.js) */
test('serial warnings while typing: other customers and repeats in the form', () => {
  const rows = [
    { key: 'P0', serial: 'WS550-0001', label: 'Panel 1' },
    { key: 'P1', serial: 'ws550 0001', label: 'Panel 2' },
    { key: 'P2', serial: '', label: 'Panel 3' },
    { key: 'V0', serial: 'ST4323-07506AAB6-DB', label: 'Inverter 1' },
    { key: 'M', serial: 'MTR-9', label: 'Meter' },
  ];
  const owners = { st432307506aab6db: [{ name: 'YOHANNAN A', what: 'Inverter 1' }], mtr9: [{ name: 'another customer', what: '' }] };
  assert.deepStrictEqual(SVC.serialMarks(rows, owners), {
    P0: 'Also typed for Panel 2', P1: 'Also typed for Panel 1',
    V0: 'Already saved for YOHANNAN A (Inverter 1)', M: 'Already saved for another customer',
  });
  const both = SVC.serialMarks([{ key: 'V0', serial: 'X1', label: 'Inverter 1' }, { key: 'P4', serial: 'x-1', label: 'Panel 5' }],
    { x1: [{ name: 'ANU', what: 'Panel 2' }, { name: 'BINU', what: 'Inverter 1' }] });
  assert.strictEqual(both.V0, 'Already saved for ANU (Panel 2) and BINU (Inverter 1) · Also typed for Panel 5');
  const many = SVC.serialMarks([1, 2, 3, 4, 5].map(i => ({ key: 'P' + i, serial: 'S', label: 'Panel ' + i })), {});
  assert.strictEqual(many.P1, 'Also typed for Panel 2, Panel 3, Panel 4 and 1 more');
  assert.deepStrictEqual(SVC.serialMarks([{ key: 'P0', serial: 'ok', label: 'Panel 1' }], {}), {}, 'a serial of its own: no warning');
  assert.deepStrictEqual(SVC.serialMarks(null, null), {});
});
