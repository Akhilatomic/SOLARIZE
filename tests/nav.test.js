// The side menu's pure part (assets/app83.js): my pages, groups, the icons at the bottom, the numbers. Run: node tests/nav.test.js
const assert = require('assert'), fs = require('fs'), path = require('path');
const N = require('../assets/app83.js');
const src = fs.readFileSync(path.join(__dirname, '../assets/app.js'), 'utf8');
const mods = [...src.slice(src.indexOf('const MODS = ['), src.indexOf('/* Settings › Modules')).matchAll(/\['([a-z]+)', '[^']+', '<i/g)].map(m => m[1]);
assert.ok(mods.length > 25, 'menu pages read from app.js');
const all = mods.filter(k => k !== 'fees' && k !== 'loans').concat(['s:feasibility', 's:loans', 's:referrals']);
const flat = P => [...P.mine, ...P.groups.flatMap(g => g.keys), ...P.foot];
for (const saved of [null, [], ['email'], ['quotes', 's:loans', 'quotes', 'settings', 'nosuch'], all]) for (const keys of [all, ['leads'], ['dashboard', 'leads', 'customers'], []]) {
  const P = N.plan(keys, saved), f = flat(P);
  assert.deepStrictEqual([...f].sort(), [...keys].sort(), 'every allowed page is there exactly once, and no other');
  assert.ok(P.mine.length <= N.MAX && P.groups.every(g => g.keys.length)); }
let P = N.plan(all, null);
assert.deepStrictEqual(P.mine, N.DEF); assert.deepStrictEqual(P.foot, N.FOOT);
assert.deepStrictEqual(P.groups.map(g => g.name), ['Sales', 'Projects', 'Documents', 'Finance', 'Messages', 'Team'], 'six groups, nothing left over');
assert.deepStrictEqual(P.groups[3].keys, ['accounts', 's:feasibility', 's:loans', 's:referrals']);
P = N.plan(all, ['email', 'dashboard', 's:loans']);
assert.deepStrictEqual(P.mine, ['dashboard', 'email', 's:loans'], 'the dashboard stays first');
assert.ok(P.groups[0].keys.includes('leads') && P.groups[5].keys.includes('tasks') && !P.groups[4].keys.includes('email'));
assert.strictEqual(N.plan([...all, 'brandnew'], null).groups.pop().keys[0], 'brandnew', 'a new page is not lost');
assert.deepStrictEqual(N.sum([]), { n: 0, c: '' }); assert.deepStrictEqual(N.sum([{ n: 3, c: 'nbr' }, { n: 0, c: '' }]), { n: 3, c: 'nbr' }); assert.deepStrictEqual(N.sum([{ n: 3, c: 'nbr' }, { n: 2, c: '' }]), { n: 5, c: 'nbd' });
console.log('nav: all ok');
