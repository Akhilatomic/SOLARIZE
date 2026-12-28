// Parts loaded only when needed (need() / LAZY_* in assets/app.js, <link data-lazy> in index.html). Usage: node --test tests/lazy.test.js
// Guards two mistakes: a script listed nowhere (or twice), and an always-loaded file using a name from a part that may not be there yet.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs'), path = require('path');
const R = path.join(__dirname, '..'), rd = f => fs.readFileSync(path.join(R, f), 'utf8'), html = rd('index.html');
const core = [...html.matchAll(/<script src="assets\/(app\d*\.js)\?v=\d+"><\/script>/g)].map(m => m[1]);
const lazy = [...html.matchAll(/<link data-lazy="(\w+)" href="assets\/(app\d*\.js)\?v=\d+">/g)].map(m => [m[1], m[2]]);
const app = rd('assets/app.js'), obj = n => Function('return ' + new RegExp(`^const ${n} = (\\{[\\s\\S]*?\\});`, 'm').exec(app)[1])();

test('every app script is in index.html exactly once, start-up last', () => {
  const have = [...core, ...lazy.map(x => x[1])].sort(), disk = fs.readdirSync(path.join(R, 'assets')).filter(f => /^app\d*\.js$/.test(f)).sort();
  assert.deepEqual(have, disk); assert.equal(core[0], 'app.js'); assert.equal(core.at(-1), 'app13.js');
});
test('the groups named in app.js exist', () => {
  const g = new Set(lazy.map(x => x[0])), U = obj('LAZY_USES');
  for (const k of [...Object.keys(U), ...Object.values(U).flat(), ...Object.values(obj('LAZY_PAGE')).flat(), ...Object.values(obj('LAZY_ONE')).flat(), ...Object.keys(obj('LAZY_FN'))]) assert.ok(g.has(k), k);
});
test('always-loaded files only use a lazy name where its part is loaded first', () => {
  /* (chip, drawCal, mins and KB are only local names or text there) file -> names used only on a page route() loads the part for (LAZY_PAGE / LAZY_ONE), or behind need() / typeof */
  const OK = { 'app.js': 'pgBoss pgNotfe pgAssociates pgLoans pgSalesRep pgTicket pgService pgFolder pgAuditLog pgKseb pgBank pgMnre pgAccounts pgCustomer pgQuote pgQuotes pgTasks pgEmail pgCalendar pgSurvey pgSurveys pgWa pgAds pgSettings pgAdmin SDK TSKP ACC ksebDocsTab ksebDocsBind KB prPayBox prPayBind chip drawCal evModal bindItems CAL calItems CT dayPic picMove', 'app8.js': 'mins',
    'app6.js': 'KB', 'app9.js': 'qsNotified', 'app12.js': 'SVC docOcr docRead loanLetterNew OCR_GEO PFP pfCtx pfNeed', 'app38.js': 'FMU', 'app43.js': 'FMU', 'app47.js': 'KB' };
  const stand = new Set(Object.values(obj('LAZY_FN')).flat()), names = new Map();
  const tops = s => [...s.matchAll(/^(?:async )?function (\w+)|^(?:const|let|var) (\w+)/gm)].map(m => m[1] || m[2]);
  const inCore = new Set(core.flatMap(f => tops(rd('assets/' + f))));
  for (const [, f] of lazy) for (const n of tops(rd('assets/' + f))) if (n.length > 1 && !inCore.has(n)) names.set(n, f);
  for (const n of stand) assert.ok(names.has(n), 'stand-in without a real function: ' + n);
  const bad = [];
  for (const f of core) { const ok = new Set((OK[f] || '').split(' '));
    const s = rd('assets/' + f).replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|\s)\/\/.*$/gm, '');
    for (const w of new Set([...s.matchAll(/(?<![\w.$'"\-])[A-Za-z_]\w*(?!\w|['"]?\s*:[^:])/g)].map(m => m[0]))) if (names.has(w) && !stand.has(w) && !ok.has(w)) bad.push(`${f}: ${w} (${names.get(w)})`); }
  assert.deepEqual(bad, []);
});
