// Referral tracking: the pure rules in assets/app65.js (phone key, reward amount, status moves, totals, form checks, filters)
const test = require('node:test'), assert = require('node:assert');
const fs = require('node:fs'), path = require('node:path');
const REF = require('../assets/app65.js');
const CASES = JSON.parse(fs.readFileSync(path.join(__dirname, 'referral_cases.json'), 'utf8'));

test('phoneKey: every shared case (the PHP side checks the same file)', () => {
  for (const [p, want] of CASES.phone_key) assert.strictEqual(REF.phoneKey(p), want, JSON.stringify(p));
  assert.strictEqual(REF.phoneKey(null), ''); assert.strictEqual(REF.phoneKey(undefined), ''); assert.strictEqual(REF.phoneKey(9847012345), '9847012345');
});
test('amount: kW × rate in whole rupees, every shared case', () => {
  for (const [kw, rate, want] of CASES.amount) assert.strictEqual(REF.amount(kw, rate), want, JSON.stringify([kw, rate]));
  assert.strictEqual(REF.amount(null, 1000), 0); assert.strictEqual(REF.amount('x', 1000), 0); assert.strictEqual(REF.amount(5, REF.RATE_DEFAULT), 5000);
});
test('canMove: every shared case', () => {
  for (const [a, s, want] of CASES.moves) assert.strictEqual(REF.canMove(a, s), want, JSON.stringify([a, s]));
});
test('totals: every shared case', () => {
  for (const [rows, want] of CASES.totals) assert.deepStrictEqual(REF.totals(rows), want, JSON.stringify(rows));
  assert.deepStrictEqual(REF.totals(null), { n: 0, pending: 0, earned: 0, paid: 0, due: 0 });
});
test('actions: only the admin, in button order, with undo where there is a step back', () => {
  assert.deepStrictEqual(REF.actions('Pending', true), ['approve', 'reject']);
  assert.deepStrictEqual(REF.actions('Approved', true), ['pay', 'reject', 'undo']);
  assert.deepStrictEqual(REF.actions('Paid', true), ['undo']);
  assert.deepStrictEqual(REF.actions('Rejected', true), ['reopen']);
  for (const s of REF.STATUSES) assert.deepStrictEqual(REF.actions(s, false), []);
  assert.deepStrictEqual(REF.actions('Nonsense', true), []);
});
test('every status has a pill colour and the undo map only steps back', () => {
  for (const s of REF.STATUSES) assert.ok(REF.PILL[s], s);
  assert.deepStrictEqual(REF.UNDO, { Paid: 'Approved', Approved: 'Pending' });
});
test('payCheck: date, not in the future, a known mode, the reference unless Cash', () => {
  const t = '2026-11-29';
  assert.strictEqual(REF.payCheck({ paid_on: t, mode: 'Cash', ref_no: '' }, t), '');
  assert.strictEqual(REF.payCheck({ paid_on: t, mode: 'UPI', ref_no: 'T123' }, t), '');
  assert.match(REF.payCheck({ paid_on: '', mode: 'Cash' }, t), /date/);
  assert.match(REF.payCheck({ paid_on: '29-11-2026', mode: 'Cash' }, t), /date/);
  assert.match(REF.payCheck({ paid_on: '2026-11-30', mode: 'Cash' }, t), /future/);
  assert.match(REF.payCheck({ paid_on: t, mode: 'Barter', ref_no: 'x' }, t), /how it was paid/);
  for (const m of ['UPI', 'Bank transfer', 'Cheque']) assert.match(REF.payCheck({ paid_on: t, mode: m, ref_no: '  ' }, t), /number/, m);
  assert.strictEqual(REF.payNeedsRef('Cash'), false); assert.strictEqual(REF.payNeedsRef('UPI'), true);
});
test('personCheck: a name; the phone empty or whole', () => {
  assert.strictEqual(REF.personCheck({ name: 'Ravi', phone: '' }), '');
  assert.strictEqual(REF.personCheck({ name: 'Ravi', phone: '98470 12345' }), '');
  assert.match(REF.personCheck({ name: '  ', phone: '9847012345' }), /name/);
  assert.match(REF.personCheck({ name: 'Ravi', phone: '98470' }), /10 digits/);
});
test('approveAmount: empty keeps the calculation, another figure is a typed amount', () => {
  assert.deepStrictEqual(REF.approveAmount('', 8000), { ok: true, amount: 8000, typed: false });
  assert.deepStrictEqual(REF.approveAmount('8000', 8000), { ok: true, amount: 8000, typed: false });
  assert.deepStrictEqual(REF.approveAmount('₹ 7,500', 8000), { ok: true, amount: 7500, typed: true });
  assert.strictEqual(REF.approveAmount('', 0).ok, false);
  assert.strictEqual(REF.approveAmount('0', 8000).ok, false);
  assert.strictEqual(REF.approveAmount('lots', 8000).ok, false);
  assert.strictEqual(REF.approveAmount('-5', 8000).ok, false);
  assert.deepStrictEqual(REF.approveAmount('2500', 0), { ok: true, amount: 2500, typed: true });
});
test('num reads rupee text', () => {
  assert.strictEqual(REF.num('1,00,000'), 100000); assert.strictEqual(REF.num('₹ 2500.50'), 2500.5); assert.ok(Number.isNaN(REF.num(''))); assert.ok(Number.isNaN(REF.num('abc')));
});
test('calcTxt and kwTxt', () => {
  assert.strictEqual(REF.calcTxt(5, 1000), '5 kW × ₹1,000');
  assert.strictEqual(REF.calcTxt(3.3, 1500), '3.3 kW × ₹1,500');
  assert.strictEqual(REF.calcTxt(0, 1000), 'kW not set yet');
  assert.strictEqual(REF.kwTxt(3.256), '3.26'); assert.strictEqual(REF.kwTxt('8'), '8'); assert.strictEqual(REF.kwTxt(null), '0');
});
test('filter (rewards) by text and status; filterPeople by name, phone, note', () => {
  const rows = [{ id: 1, status: 'Pending', customer_name: 'Asha Nair', referrer_name: 'Ravi', referrer_phone: '98470 11122' }, { id: 2, status: 'Paid', customer_name: 'Biju', referrer_name: 'Meera', ref_no: 'UPI-77' }, { id: 3, status: 'Paid', customer_name: 'Chandran', referrer_name: 'Ravi' }];
  assert.deepStrictEqual(REF.filter(rows, '', 'all').map(r => r.id), [1, 2, 3]);
  assert.deepStrictEqual(REF.filter(rows, '', 'Paid').map(r => r.id), [2, 3]);
  assert.deepStrictEqual(REF.filter(rows, 'RAVI', 'all').map(r => r.id), [1, 3]);
  assert.deepStrictEqual(REF.filter(rows, 'ravi', 'Paid').map(r => r.id), [3]);
  assert.deepStrictEqual(REF.filter(rows, 'upi-77', '').map(r => r.id), [2]);
  assert.deepStrictEqual(REF.filter(rows, '11122', 'all').map(r => r.id), [1]);
  assert.deepStrictEqual(REF.filter(null, 'x', 'all'), []);
  const people = [{ id: 1, name: 'Ravi Electrician', phone: '98470 11122', note: '' }, { id: 2, name: 'Meera', phone: '', note: 'Civil contractor' }];
  assert.deepStrictEqual(REF.filterPeople(people, 'civil').map(r => r.id), [2]);
  assert.deepStrictEqual(REF.filterPeople(people, '98470').map(r => r.id), [1]);
  assert.deepStrictEqual(REF.filterPeople(people, ' ').map(r => r.id), [1, 2]);
});
test('nudge: only when the source is Referral and nobody is chosen', () => {
  assert.strictEqual(REF.nudge('Referral', 0), true);
  assert.strictEqual(REF.nudge(' referral ', null), true);
  assert.strictEqual(REF.nudge('Referral', 7), false);
  assert.strictEqual(REF.nudge('Walk-in', 0), false);
  assert.strictEqual(REF.nudge('', 0), false);
});
test('asTxt: how many a referring customer referred', () => {
  assert.strictEqual(REF.asTxt({ customers: 1, leads: 0 }), 'Referred 1 customer');
  assert.strictEqual(REF.asTxt({ customers: 3, leads: 1 }), 'Referred 3 customers · 1 lead');
  assert.strictEqual(REF.asTxt({ customers: 0, leads: 2 }), 'Referred 0 customers · 2 leads');
  assert.strictEqual(REF.asTxt(null), 'Referred 0 customers');
});
