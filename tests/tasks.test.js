// Staff tasks: the pure rules in assets/app63.js (next repeat date, list groups, due moment, checklist cleaning)
const test = require('node:test'), assert = require('node:assert');
const fs = require('node:fs'), path = require('node:path');
const TSK = require('../assets/app63.js');
const CASES = JSON.parse(fs.readFileSync(path.join(__dirname, 'tasks_cases.json'), 'utf8'));

test('nextDue: every shared case (the PHP side checks the same file)', () => {
  for (const [due, rule, today, until, anchor, want] of CASES.next_due) assert.strictEqual(TSK.nextDue(due, rule, today, until, anchor), want, JSON.stringify([due, rule, today, until, anchor]));
});
test('nextDue: a long-overdue daily task jumps straight to today', () => {
  assert.strictEqual(TSK.nextDue('2016-01-01', 'daily', '2026-11-29', '', 0), '2026-11-29');
  assert.strictEqual(TSK.nextDue('2016-01-01', 'weekly', '2026-11-29', '', 0) >= '2026-11-29', true);
  assert.strictEqual(TSK.nextDue('2016-01-01', 'weekly', '2026-11-29', '', 0) < '2026-12-06', true);
});
test('addMonths keeps the day or clamps to the month end', () => {
  assert.strictEqual(TSK.addMonths('2026-01-31', 1), '2026-02-28');
  assert.strictEqual(TSK.addMonths('2026-01-31', 2), '2026-03-31');
  assert.strictEqual(TSK.addMonths('2026-11-30', 3), '2027-02-28');
  assert.strictEqual(TSK.addMonths('2026-02-28', 1, 30), '2026-03-30');
});
test('ymd / hhmm accept only real dates and times', () => {
  assert.strictEqual(TSK.ymd('2026-02-29'), ''); assert.strictEqual(TSK.ymd('2028-02-29'), '2028-02-29'); assert.strictEqual(TSK.ymd('29-02-2028'), '');
  assert.strictEqual(TSK.hhmm('9:05'), '09:05'); assert.strictEqual(TSK.hhmm('24:00'), ''); assert.strictEqual(TSK.hhmm(''), '');
});
test('dueAt: a date without time is due at 09:00', () => {
  assert.strictEqual(TSK.dueAt({ due_date: '2026-11-29', due_time: '' }), '2026-11-29 09:00');
  assert.strictEqual(TSK.dueAt({ due_date: '2026-11-29', due_time: '17:30' }), '2026-11-29 17:30');
  assert.strictEqual(TSK.dueAt({ due_date: '' }), '');
  assert.ok(TSK.isLate({ status: 'Open', due_date: '2026-11-29' }, '2026-11-29 09:00'));
  assert.ok(!TSK.isLate({ status: 'Open', due_date: '2026-11-29' }, '2026-11-29 08:59'));
  assert.ok(!TSK.isLate({ status: 'Done', due_date: '2026-11-01' }, '2026-11-29 08:59'));
});
test('group: overdue / today / tomorrow / later / none / done', () => {
  const t = '2026-11-30';
  assert.strictEqual(TSK.group({ status: 'Open', due_date: '2026-11-29' }, t), 'overdue');
  assert.strictEqual(TSK.group({ status: 'Open', due_date: '2026-11-30' }, t), 'today');
  assert.strictEqual(TSK.group({ status: 'Open', due_date: '2026-12-01' }, t), 'tomorrow');
  assert.strictEqual(TSK.group({ status: 'Open', due_date: '2027-01-01' }, t), 'later');
  assert.strictEqual(TSK.group({ status: 'Open', due_date: '' }, t), 'none');
  assert.strictEqual(TSK.group({ status: 'Done', due_date: '2026-11-29' }, t), 'done');
  assert.strictEqual(TSK.group({ status: 'Cancelled' }, t), 'done');
  assert.strictEqual(TSK.group({ status: 'Open', due_date: '2026-12-31' }, '2026-12-30'), 'tomorrow');
});
test('grouped: sorted by due moment, then High first', () => {
  const g = TSK.grouped([{ id: 1, status: 'Open', due_date: '2026-11-30', due_time: '', priority: 'Low' }, { id: 2, status: 'Open', due_date: '2026-11-30', due_time: '08:00', priority: 'Normal' },
    { id: 3, status: 'Open', due_date: '2026-11-30', due_time: '', priority: 'High' }, { id: 4, status: 'Open', due_date: '', priority: 'High' }, { id: 5, status: 'Done', due_date: '2026-11-30' }], '2026-11-30');
  assert.deepStrictEqual(g.today.map(x => x.id), [2, 3, 1]);
  assert.deepStrictEqual(g.none.map(x => x.id), [4]); assert.deepStrictEqual(g.done.map(x => x.id), [5]);
  assert.deepStrictEqual(Object.keys(g), ['overdue', 'today', 'tomorrow', 'later', 'none', 'done']);
});
test('cleanList: text kept, ticks 0/1, empty lines dropped', () => {
  assert.deepStrictEqual(TSK.cleanList([{ t: ' Buy cable ', done: true }, { t: '' }, { t: 'Call', done: 0 }, null]), [{ t: 'Buy cable', done: 1 }, { t: 'Call', done: 0 }]);
  assert.deepStrictEqual(TSK.cleanList('x'), []);
});
test('the PHP side keeps the same lists', () => {
  const php = fs.readFileSync(path.join(__dirname, '..', 'api', 'tasks.php'), 'utf8');
  assert.match(php, /const TSK_REPEATS = \['', 'daily', 'weekly', 'monthly', 'yearly'\];/);
  assert.match(php, /const TSK_PRIORITIES = \['High', 'Normal', 'Low'\];/);
  assert.match(php, /const TSK_DEFAULT_TIME = '09:00';/);
});
