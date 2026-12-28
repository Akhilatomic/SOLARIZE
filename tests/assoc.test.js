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
