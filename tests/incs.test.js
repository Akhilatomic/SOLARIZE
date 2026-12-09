const test = require('node:test'), assert = require('node:assert');
const INCS = require('../assets/app70.js');

test('months in words', () => {
  assert.equal(INCS.ym('2026-11'), 'Nov 2026');
  assert.equal(INCS.months({ start_ym: '2026-11', end_ym: '' }), 'Nov 2026 onwards');
  assert.equal(INCS.months({ start_ym: '2026-11', end_ym: '2027-02' }), 'Nov 2026 – Feb 2027');
  assert.equal(INCS.months({ start_ym: '2027-02', end_ym: '2027-02' }), 'Feb 2027 only');
});
test('company-lead steps in words', () => {
  assert.deepEqual(INCS.steps([[2, 1000], [5, 2000], [null, 3000]]), [{ label: '1st–2nd project', rate: 1000 }, { label: '3rd–5th project', rate: 2000 }, { label: '6th onwards', rate: 3000 }]);
  assert.deepEqual(INCS.steps([[1, 1500], [null, 2500]]), [{ label: '1st project', rate: 1500 }, { label: '2nd onwards', rate: 2500 }]);
  assert.deepEqual(INCS.steps([[null, 900]]), [{ label: 'Every project', rate: 900 }]);
  assert.equal(INCS.ord(11) + INCS.ord(12) + INCS.ord(13) + INCS.ord(21) + INCS.ord(22), '11th12th13th21st22nd');
});
test('where a scheme stands this month', () => {
  const now = '2026-12';
  assert.deepEqual(INCS.state({ id: 1, start_ym: '2026-11', end_ym: '' }, now, 1), ['Running now', 'g']);
  assert.deepEqual(INCS.state({ id: 2, start_ym: '2027-02', end_ym: '' }, now, 1), ['Starts Feb 2027', 'b']);
  assert.deepEqual(INCS.state({ id: 3, start_ym: '2026-09', end_ym: '2026-10' }, now, 1), ['Ended', '']);
  assert.deepEqual(INCS.state({ id: 4, start_ym: '2026-10', end_ym: '' }, now, 1), ['Replaced by a later scheme', '']);
});
test('the form is checked like the server', () => {
  const ok = { name: 'Push', start_ym: '2027-01', end_ym: '', own_rate: '3,000', tiers: [[2, 1000], [null, '2000']] };
  assert.equal(INCS.check(ok), '');
  assert.equal(INCS.check({ ...ok, name: ' ' }), 'Give the scheme a name');
  assert.equal(INCS.check({ ...ok, start_ym: '' }), 'Choose the month the scheme starts');
  assert.equal(INCS.check({ ...ok, end_ym: '2026-12' }), 'The end month is before the start month');
  assert.equal(INCS.check({ ...ok, own_rate: '' }), 'Own lead: enter a rate in rupees per kW (0 to 1,00,000)');
  assert.equal(INCS.check({ ...ok, own_rate: '-1' }), 'Own lead: enter a rate in rupees per kW (0 to 1,00,000)');
  assert.equal(INCS.check({ ...ok, tiers: [] }), 'Add at least one step for company leads');
  assert.equal(INCS.check({ ...ok, tiers: [[3, 1], [2, 1], [null, 1]] }), 'Step 2: each step must go higher than the one before (4 or more)');
  assert.equal(INCS.check({ ...ok, tiers: [[0, 1], [null, 1]] }), 'Step 1: enter up to which project of the month it counts');
  assert.equal(INCS.check({ ...ok, tiers: [[2, 1], [null, '']] }), 'Step 2: enter a rate in rupees per kW (0 to 1,00,000)');
  assert.equal(INCS.check({ ...ok, tiers: [[null, 500]] }), '');
});
test('a start month in the past is flagged', () => {
  assert.equal(INCS.pastWarn('2026-11', '2026-12'), true);
  assert.equal(INCS.pastWarn('2026-12', '2026-12'), false);
  assert.equal(INCS.pastWarn('', '2026-12'), false);
});
test('list order: running now, then upcoming soonest first, then the rest latest first', () => {
  const rows = [{ id: 1, start_ym: '2026-11' }, { id: 2, start_ym: '2026-12' }, { id: 3, start_ym: '2027-04' }, { id: 4, start_ym: '2027-01' }, { id: 5, start_ym: '2026-10' }];
  assert.deepEqual(INCS.order(rows, '2026-12', 2).map(s => s.id), [2, 4, 3, 1, 5]);
});
