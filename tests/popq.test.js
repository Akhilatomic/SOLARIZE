// What the CRM shows by itself comes one at a time, 1 minute apart (owner, 2026-12-25): POPQ in assets/app3.js. Usage: node --test tests/popq.test.js
const test = require('node:test'), assert = require('node:assert/strict'), fs = require('fs'), path = require('path');
const src = fs.readFileSync(path.join(__dirname, '../assets/app3.js'), 'utf8'), cut = /let NLP = \[\];\n[\s\S]*?\nfunction popTick\(\) \{[\s\S]*?\n\}\n/.exec(src)[0];
/* a small stand-in for the page: toasts are objects that can be closed, the clock is moved by hand */
const world = () => { const w = { now: 1e6, shown: [], leads: [], hidden: false };
  const el = t => { const e = { isConnected: true, text: t }; w.shown.push(e); return e; };
  const D = { now: () => w.now }, doc = { get hidden() { return w.hidden; } }, FEED = { get leads() { return w.leads; } };
  const api = Function('Date', 'document', 'FEED', '$', 'toast', 'toastBox', 'leadBeep', 'drawn', 'sessionStorage', 'setInterval', cut + '\nfunction leadPopDraw() { popTake(drawn("LEADS " + NLP.map(l => l.id))); }\nreturn { POPQ, popFree, popTake, popNote, popTick, lead: l => { NLP = l; }, nlp: () => NLP };')(
    D, doc, FEED, () => null, t => el(t), () => ({ lastElementChild: w.shown.at(-1) }), () => { }, el, {}, () => 1);
  return Object.assign(w, api, { note: (t, still) => api.popNote(t, () => el(t), still), close: () => { w.shown.at(-1).isConnected = false; api.popTick(); }, go: s => { w.now += s * 1000; api.popTick(); }, texts: () => w.shown.map(x => x.text) }); };

test('the first shows at once; the next 1 minute after it is gone', () => {
  const w = world(); w.note('a'); w.note('b'); assert.deepEqual(w.texts(), ['a']);
  w.go(300); assert.deepEqual(w.texts(), ['a'], 'still open: nothing on top of it');
  w.close(); w.go(59); assert.deepEqual(w.texts(), ['a']); w.go(1); assert.deepEqual(w.texts(), ['a', 'b']);
});
test('messages that waited come as one card', () => {
  const w = world(); w.note('a'); ['b', 'c', 'd', 'e'].forEach(x => w.note(x)); w.close(); w.go(60);
  assert.equal(w.shown.length, 2); assert.equal(w.shown[1].text, '4 new notifications\n• b\n• c\n• d\n+ 1 more in the bell');
});
test('a message read in the meantime is left out', () => { const w = world(); w.note('a'); w.note('b', () => false); w.close(); w.go(60); assert.deepEqual(w.texts(), ['a']); assert.ok(w.popFree()); });
test('a pop-up window waits too, and new leads go first', () => {
  const w = world(); w.popTake({ isConnected: true }); assert.ok(!w.popFree());
  const x = world(); x.note('a'); x.note('b'); x.lead([{ id: 1 }, { id: 2 }]); x.leads = [{ id: 2 }]; x.close(); x.go(60);
  assert.deepEqual(x.texts(), ['a', 'LEADS 2'], 'lead 1 was claimed while it waited'); assert.ok(!x.popFree());
});
test('a repeated reminder waits only once', () => { const w = world(); w.hidden = true; [1, 2, 3].forEach(i => w.popNote('r' + i, () => w.shown.push({ text: 'r' + i, isConnected: true }), null, 'k')); w.hidden = false; w.go(1); assert.deepEqual(w.texts(), ['r3']); });
test('nothing is used up while the page is in the background', () => { const w = world(); w.hidden = true; w.note('a'); assert.equal(w.shown.length, 0); w.hidden = false; w.go(1); assert.deepEqual(w.texts(), ['a']); });
