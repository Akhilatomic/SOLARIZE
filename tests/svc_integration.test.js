// Service desk elsewhere (assets/app62.js): the customer profile's summary row. Made-up data only.
const test = require('node:test');
const assert = require('node:assert');
const { SDKX } = require('../assets/app62.js');

const base = { warranty: 'in', warranty_till: '2030-03-31', open_tickets: 0, overdue_tickets: 0, amc: null, gen: { kwp: 3, avg: null, expected: 12, low: 0, readings: 0 } };
const tile = (s, key, today = '2026-11-29') => SDKX.summaryTiles(s, today).find(t => t[0] === key);

test('four tiles in a fixed order', () => {
  assert.deepStrictEqual(SDKX.summaryTiles(base, '2026-11-29').map(t => t[0]), ['tickets', 'amc', 'warranty', 'gen']);
});

test('open tickets: red when one is overdue', () => {
  assert.deepStrictEqual(tile(base, 'tickets').slice(2), ['0', 'Nothing open', '']);
  assert.deepStrictEqual(tile({ ...base, open_tickets: 3, overdue_tickets: 1 }, 'tickets').slice(2), ['3', '1 overdue', 'r']);
  assert.deepStrictEqual(tile({ ...base, open_tickets: 2 }, 'tickets').slice(2), ['2', 'Being handled', '']);
});

test('AMC: none, next visit, planned, overdue, expired', () => {
  assert.deepStrictEqual(tile(base, 'amc').slice(2), ['None', 'No contract', 'y']);
  const a = { status: 'Active', next_visit: '2026-12-10', planned: 0, end: '2027-06-30' };
  assert.deepStrictEqual(tile({ ...base, amc: a }, 'amc').slice(2), ['Active', 'Next visit 2026-12-10', '']);
  assert.deepStrictEqual(tile({ ...base, amc: { ...a, planned: 1 } }, 'amc').slice(2), ['Active', 'Visit planned 2026-12-10', '']);
  assert.deepStrictEqual(tile({ ...base, amc: { ...a, next_visit: '2026-11-01' } }, 'amc').slice(2), ['Active', 'Next visit 2026-11-01 (overdue)', 'r']);
  assert.deepStrictEqual(tile({ ...base, amc: { status: 'Expired', next_visit: null, end: '2026-10-31' } }, 'amc').slice(2), ['Expired', 'Ends 2026-10-31', 'r']);
});

test('warranty labels', () => {
  assert.deepStrictEqual(tile(base, 'warranty').slice(2), ['In warranty', 'Till 2030-03-31', '']);
  assert.deepStrictEqual(tile({ ...base, warranty: 'out', warranty_till: '' }, 'warranty').slice(2), ['Out of warranty', '', 'y']);
  assert.deepStrictEqual(tile({ ...base, warranty: 'unknown', warranty_till: '' }, 'warranty').slice(2), ['Not known', '', '']);
});

test('generation: needs two readings, ok, low', () => {
  assert.deepStrictEqual(tile(base, 'gen').slice(2), ['—', 'No readings', '']);
  assert.deepStrictEqual(tile({ ...base, gen: { ...base.gen, readings: 1 } }, 'gen').slice(2), ['—', 'Needs 2 readings', '']);
  assert.deepStrictEqual(tile({ ...base, gen: { ...base.gen, readings: 2, avg: 11.5 } }, 'gen').slice(2), ['11.5 units/day', 'Expected 12', '']);
  assert.deepStrictEqual(tile({ ...base, gen: { ...base.gen, readings: 2, avg: 6, low: 1 } }, 'gen').slice(2), ['6 units/day', 'Expected 12 · low', 'r']);
});
