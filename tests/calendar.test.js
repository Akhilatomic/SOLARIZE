// Calendar page (assets/app5.js): lanes, hours shown, the "now" line, two jobs at the same time. Usage: node --test tests/calendar.test.js
const test = require('node:test'), assert = require('node:assert/strict'), fs = require('fs'), path = require('path'), vm = require('vm');
const src = fs.readFileSync(path.join(__dirname, '../assets/app5.js'), 'utf8');
const ctx = vm.createContext({ addEventListener() { }, pad2: n => String(n).padStart(2, '0') }); vm.runInContext(src, ctx);
const run = (x, v) => { ctx.V = v; return JSON.parse(JSON.stringify(vm.runInContext(x, ctx))); };
const D = '2026-12-21', ev = (time, endTime = '', o = {}) => ({ kind: 'event', title: time, date: D, endDate: D, time, endTime, ...o });

test('only entries that overlap share the width', () => {
  const r = run(`calLanes(V, '${D}').map(x => [x.time, x.lane, x.n])`, [ev('09:00', '10:00'), ev('10:00', '11:00'), ev('10:30', '11:30'), ev('15:00', '16:00')]);
  assert.deepEqual(r, [['09:00', 0, 1], ['10:00', 0, 2], ['10:30', 1, 2], ['15:00', 0, 1]]);
});
test('a chain of overlaps keeps one width for the group', () => {
  const r = run(`calLanes(V, '${D}').map(x => [x.lane, x.n])`, [ev('09:00', '12:00'), ev('09:30', '10:00'), ev('10:00', '11:00'), ev('11:30', '13:00')]);
  assert.deepEqual(r, [[0, 2], [1, 2], [1, 2], [1, 2]]);
});
test('6 am to 10 pm, more when something starts earlier or ends later', () => {
  assert.deepEqual(run(`calHours(V, ['${D}'])`, [ev('09:00', '10:00')]), [6, 22]);
  assert.deepEqual(run(`calHours(V, ['${D}'])`, [ev('05:15', '06:00'), ev('22:30', '23:30')]), [5, 24]);
  assert.deepEqual(run(`calHours(V, ['${D}'])`, [ev('23:30')]), [6, 24]);
});
test('the now line is left out when the hour is not shown', () => {
  assert.equal(run('calNowTop(V, 6, 22)', 60 * 5 + 59), null); assert.equal(run('calNowTop(V, 6, 22)', 60 * 22 + 1), null);
  assert.equal(run('calNowTop(V, 6, 22)', 60 * 7), 48); assert.equal(run('calNowTop(V, 5, 22)', 60 * 5 + 30), 24);
});
test('two jobs at the same time: real overlaps of open jobs only', () => {
  const n = v => run(`[...calClash(V, '${D}')].length`, v);
  assert.equal(n([ev('10:00', '11:00'), ev('10:30', '11:30')]), 2);
  assert.equal(n([ev('10:00', '11:00'), ev('11:00', '12:00')]), 0);
  assert.equal(n([ev('10:00', '11:00'), ev('10:30', '11:30', { status: 'Done' })]), 0);
  assert.equal(n([ev('10:00', '11:00'), ev('10:30', '', { kind: 'cb' })]), 0);
  assert.equal(n([ev('10:00', '11:00'), ev('10:15', '', { kind: 'busy' })]), 2);
});
test('a cell shows the customer first, a typed title as it is', () => {
  assert.equal(run('calShort(V)', { kind: 'event', type: 'Site visit', title: 'Site visit — Demo Person', name: 'Demo Person' }), 'Demo Person · Site visit');
  assert.equal(run('calShort(V)', { kind: 'event', type: 'Meeting', title: 'Team meeting', name: '' }), 'Team meeting');
  assert.equal(run('calShort(V)', { kind: 'event', type: 'Site visit', title: 'Roof check', name: 'Demo Person' }), 'Roof check');
});
