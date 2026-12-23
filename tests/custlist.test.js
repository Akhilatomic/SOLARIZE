const test = require('node:test'), assert = require('node:assert'), fs = require('fs');
const CUL = require('../assets/app74.js');
const now = Date.parse('2026-12-23T12:00:00Z');

test('names in one style, only for the list', () => {
  for (const [a, b] of [['SHAFEELA A', 'Shafeela A'], ['velamma k', 'Velamma K'], ['Velamma k', 'Velamma K'], ['P.K.RAJAN', 'P.K.Rajan'], ['K S SREEKUMAR', 'K S Sreekumar'],
    ['ABC Traders', 'ABC Traders'], ['KSRTC DEPOT', 'KSRTC Depot'], ['Deepa McKay', 'Deepa McKay'], ['ST. MARY\'S CHURCH', 'ST. Mary\'s Church'], ['', ''], [null, ''], ['സുമ', 'സുമ']]) assert.equal(CUL.nice(a), b);
});
test('days in the stage', () => {
  assert.equal(CUL.inStage({ status: 'Loan registration', project_id: 1, stage_since: '2026-12-13 12:00:00', created: '2026-01-01' }, now), 10);
  assert.equal(CUL.inStage({ status: 'New', created: '2026-12-20 00:00:00' }, now), 3, 'no project: since the customer was added');
  assert.equal(CUL.inStage({ status: 'Project completed', project_id: 1, stage_since: '2026-01-01 00:00:00' }, now), null);
  assert.equal(CUL.inStage({ status: 'New' }, now), null);
});
test('slow = more than the rule, not equal to it', () => {
  const c = { status: 'Loan registration', project_id: 1, stage_since: '2026-12-13 11:00:00' };
  assert.equal(CUL.slow(c, 10, now), false); assert.equal(CUL.slow(c, 9, now), true);
});
test('quick filters', () => {
  const x = { feas: { 1: { days_left: 3 }, 2: { days_left: 4 }, 3: { days_left: -2 }, 4: { rf: 1 } }, warn: 3, slow: 10, now };
  assert.deepEqual([1, 2, 3, 4, 5].filter(id => CUL.F.exp({ id }, x)), [1, 3], 'expired ones too');
  const fp = 'KSEB feasibility payment', rp = 'KSEB registration fee payment';
  assert.equal(CUL.F.fee({ id: 9, status: fp }, x), true); assert.equal(CUL.F.fee({ id: 9, status: fp, feas: 1 }, x), false); assert.equal(CUL.F.fee({ id: 1, status: fp }, x), false);
  assert.equal(CUL.F.fee({ id: 1, status: rp }, x), true); assert.equal(CUL.F.fee({ id: 4, status: rp }, x), false); assert.equal(CUL.F.fee({ id: 9, status: 'Loan registration' }, x), false);
  assert.equal(CUL.F.fee({ id: 9, status: 'New', feas: 0 }, x), true, 'entered in Finance, not paid'); assert.equal(CUL.F.fee({ id: 9, status: 'New', feas: null }, x), false); assert.equal(CUL.F.fee({ id: 9, status: 'Project completed', feas: 0 }, x), false);
  assert.equal(CUL.F.nocno({ consumer_no: ' ' }), true); assert.equal(CUL.F.nocno({ consumer_no: '1' }), false);
});
test('every stage of the server has a colour', () => {
  const src = fs.readFileSync(__dirname + '/../api/pipeline.php', 'utf8'), pipe = src.slice(src.indexOf('const PIPE = ['), src.indexOf('];', src.indexOf('const PIPE = [')));
  const keys = [...pipe.matchAll(/\['([a-z_]+)', '/g)].map(m => m[1]); assert.equal(keys.length, 16); keys.forEach(k => assert.ok(CUL.phase(k), k));
});
test('short dates', () => { const y = new Date('2026-12-23T12:00:00'); assert.equal(CUL.day('2026-11-11 05:00:00', y), '11 Nov'); assert.equal(CUL.day('2025-11-11', y), '11 Nov 2025'); assert.equal(CUL.day('', y), ''); });
