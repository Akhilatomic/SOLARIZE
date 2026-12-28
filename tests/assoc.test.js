// Business Associates page rules (assets/app80.js). Usage: node --test tests/assoc.test.js
const test = require('node:test'), assert = require('node:assert/strict');
const { ASSOC } = require('../assets/app80.js');
test('a website sign-up fills the convert form', () => {
  const r = ASSOC.fromLead({ id: 7, name: 'Demo Person', phone: '9000000001', email: '', city: '695541', assigned_to: 3, notes: 'Website form: Jasper Solar Associates\nDistrict: Kollam\nProfession: Electrician\nPage: https://x/y' });
  assert.deepEqual([r.lead_id, r.district, r.profession, r.place, r.owner_id, r.status], [7, 'Kollam', 'Electrician', '695541', 3, 'New']);
  assert.equal(ASSOC.answer('Sub District: X\nNothing', 'District'), ''); assert.equal(ASSOC.answer(null, 'District'), '');
});
test('the list filters by status and search', () => {
  const L = [{ name: 'Anu', status: 'New', district: 'Kollam' }, { name: 'Biju', status: 'Active', profession: 'Plumber' }];
  assert.equal(ASSOC.filter(L, '', '').length, 2); assert.equal(ASSOC.filter(L, 'Active', '')[0].name, 'Biju'); assert.equal(ASSOC.filter(L, '', 'koll')[0].name, 'Anu'); assert.equal(ASSOC.filter(L, 'New', 'plumb').length, 0);
});
test('follow-ups that are due come first', () => {
  const L = [{ name: 'A', status: 'New' }, { name: 'B', status: 'Onboarding pending', followup: '2026-12-28' }, { name: 'C', status: 'Active', followup: '2026-12-20' }, { name: 'D', status: 'Not active', followup: '2026-12-20' }, { name: 'E', status: 'New', followup: '2027-01-05', district: 'Kollam' }];
  assert.equal(ASSOC.filter(L, '', '', '', '2026-12-28').map(r => r.name).join(''), 'CBADE'); assert.equal(ASSOC.filter(L, 'due', '', '', '2026-12-28').length, 2);
  assert.equal(ASSOC.filter(L, '', '', 'Kollam', '2026-12-28').length, 1); assert.ok('Onboarding pending' in ASSOC.CLS);
});
test('papers received and missing, by the present list', () => { const p = ASSOC.papers({ papers: { A: {}, Old: {} } }, ['A', 'B']); assert.deepEqual([p.n, p.of, p.missing], [1, 2, ['B']]); assert.equal(ASSOC.papers({}, []).missing.length, 0); });
