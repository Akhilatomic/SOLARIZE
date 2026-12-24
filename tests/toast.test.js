// The notes at the bottom right (toast in assets/app3.js). Usage: node --test tests/toast.test.js
const test = require('node:test'), assert = require('node:assert/strict'), fs = require('fs'), path = require('path');
const src = fs.readFileSync(path.join(__dirname, '../assets/app3.js'), 'utf8');
const kind = Function('return ' + /function toastKind[\s\S]*?\n}/.exec(src)[0])();

test('which sign a note gets', () => {
  for (const m of ['Location saved', 'Moved to Recycle bin', 'Plant cost saved', 'Back online', 'Converted to customer']) assert.equal(kind(m), 'ok', m);
  for (const m of ['No new leads right now.', 'Dhanya tagged you · Ravi', 'Reminder: Site visit', 'Lead unclaimed: back in the pool', 'This could not be saved', null]) assert.equal(kind(m), 'info', String(m));
  assert.equal(kind('Saved', true), 'bad');
});
test('no other file makes its own beep together with a note', () => {
  for (const f of ['app5.js', 'app8.js', 'app9.js']) assert.ok(!/AudioContext/.test(fs.readFileSync(path.join(__dirname, '../assets', f), 'utf8')), f);
});
