// Sales report periods (assets/app82.js). Usage: node --test tests/sales_report.test.js
const test = require('node:test'), assert = require('node:assert/strict'), { srpRange } = require('../assets/app82.js');
test('periods', () => {
  assert.deepEqual(srpRange('month', '2026-12-28'), ['2026-12-01', '2026-12-28']); assert.deepEqual(srpRange('last', '2027-01-05'), ['2026-12-01', '2026-12-31']);
  assert.deepEqual(srpRange('last', '2028-03-31'), ['2028-02-01', '2028-02-29']); assert.deepEqual(srpRange('m3', '2027-01-31'), ['2026-11-01', '2027-01-31']);
  assert.deepEqual(srpRange('fy', '2027-03-31'), ['2026-04-01', '2027-03-31']); assert.deepEqual(srpRange('fy', '2026-04-01'), ['2026-04-01', '2026-04-01']); assert.deepEqual(srpRange('all', '2026-12-28'), ['', '']); assert.equal(srpRange('own', '2026-12-28'), null);
});
