/* The admin's dashboard (assets/app78.js): the words and numbers it makes from the figures */
const test = require('node:test'), assert = require('node:assert/strict'), D = require('../assets/app78.js');

test('money in lakh and crore', () => {
  assert.equal(D.bdMoney(3620000), '₹36.2 lakh'); assert.equal(D.bdMoney(100000), '₹1 lakh'); assert.equal(D.bdMoney(99999), '₹1 lakh'); assert.equal(D.bdMoney(84500), '₹84,500');
  assert.equal(D.bdMoney(12500000), '₹1.25 crore'); assert.equal(D.bdMoney(0), '₹0'); assert.equal(D.bdMoney(null), '₹0');
});
test('the line under the greeting', () => {
  assert.equal(D.bdSay(7, { follow: 3, late: 2, money: 1, proj: 0, tax: 4 }), '7 new leads to contact. 3 follow-ups (2 late), 1 payment to collect and 4 tax bills not filed.');
  assert.equal(D.bdSay(1, { follow: 0, late: 0, money: 0, proj: 1, tax: 0 }), '1 new lead to contact. 1 project job.');
  assert.equal(D.bdSay(0, { follow: 0, late: 0, money: 0, proj: 0, tax: 0 }), 'Nothing is waiting for you right now.');
});
test('"All" shows some of every kind, seven at most', () => {
  const f = [1, 2, 3, 4, 5], m = ['a', 'b', 'c'], p = ['x', 'y'], t = ['T'];
  assert.deepEqual(D.bdMix([f, m, p, t], [2, 2, 1, 1]), [1, 2, 'a', 'b', 'x', 'T', 3]);
  assert.deepEqual(D.bdMix([f, [], [], []], [2, 2, 1, 1]), [1, 2, 3, 4, 5]); assert.deepEqual(D.bdMix([[], [], [], []], [2, 2, 1, 1]), []); assert.equal(f.length, 5);
});
test('where the slow projects stand', () => {
  assert.equal(D.bdSlowBy([['DISCOM inspection', 4], ['Loan registration', 2], ['Customer', 1], ['Tax bill generation', 1]]), '4 at DISCOM inspection, 2 at Loan registration and 2 more');
  assert.equal(D.bdSlowBy([['Customer', 1]]), '1 at Customer');
});
test('the picture of the day (dashboard and sign-in page): another one every day, all six in turn', () => {
  const days = ['2026-12-28', '2026-12-29', '2026-12-30', '2026-12-31', '2027-01-01', '2027-01-02', '2027-01-03'].map(require('../assets/app79.js').dayPic);
  assert.deepEqual([...days.slice(0, 6)].sort(), [1, 2, 3, 4, 5, 6]); assert.equal(days[6], days[0]);
  for (let i = 1; i < 7; i++) assert.equal(days[i], days[i - 1] % 6 + 1);
  for (const n of [1, 2, 3, 4, 5, 6]) assert.ok(require('fs').existsSync(__dirname + `/../assets/dash-bg${n}.svg`));
});
