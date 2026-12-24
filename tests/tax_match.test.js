/* Accounts › Tax bill › Match old bills: reading a bill page and deciding what may be ticked by itself (made-up bills) */
const test = require('node:test'), assert = require('node:assert');
const T = require('../assets/app77.js');
const page = (rows) => rows.flatMap((r, i) => r.map(([x, s]) => ({ x, y: 800 - i * 12, s })));
const bill = (label, name, tail) => page([[[500, 'TAX INVOICE']], [[10, label], [120, ': INV-FY25-000016'], [300, 'Place Of Supply'], [420, ': Kerala (32)']], [[10, 'Invoice Date'], [120, ': 30/04/2026']],
  [[10, 'Bill To'], [300, 'Ship To']], [[10, name], [300, 'W/O: Someone, HOUSE']], [[10, 'W/O: Someone, HOUSE'], [300, 'Vattappara 695999']], [[10, '695028 Kerala'], [300, 'India']],
  [[10, '#'], [20, 'Item & Description'], [200, 'Qty']], [[10, '1'], [20, 'PART A 85414011']], ...tail]);

test('number, date, name, PIN code and total of a bill', () => {
  const b = T.bill(bill('#', 'Mrs. Test S', [[[300, 'Sub Total'], [500, '2,07,922.00']], [[300, 'Total'], [500, '₹2,25,000.00']], [[300, 'Payment Made'], [500, '(-) 2,00,000.00']], [[300, 'Balance Due'], [500, '₹25,000.00']]]));
  assert.deepEqual(b, { number: 'INV-FY25-000016', date: '2026-04-30', name: 'Mrs. Test S', pin: '695028', total: 225000 });
});
test('the older layout has no total line: paid + balance', () => {
  const b = T.bill(bill('Invoice#', 'TEST B', [[[300, 'Payment Made'], [500, '(-) 2,13,000.00']], [[300, 'Balance Due'], [500, '₹103.00']]]));
  assert.equal(b.number, 'INV-FY25-000016'); assert.equal(b.total, 213103);
});
test('a page that is not a tax invoice is left out', () => assert.equal(T.bill(page([[[10, 'Quotation # : Q-1']]])), null));
test('the same bill from two files is listed once', () => {
  const b = { number: '1', name: 'A', date: 'd', total: 5 }; assert.equal(T.uniq([b, { ...b }, { ...b, name: 'B' }]).length, 2);
});
test('ticked by itself only when nothing disagrees', () => {
  const c = { id: 1, sure: 1, now: '61', bill: { total: 100 } }, b = { number: 'N1', total: 100, c, used: '' };
  assert.equal(T.auto(b, [b]), true);
  assert.equal(T.auto({ ...b, c: { ...c, sure: 0 } }, [b]), false);
  assert.equal(T.auto({ ...b, total: 90 }, []), false);
  assert.equal(T.auto({ ...b, used: 'Someone' }, []), false);
  assert.equal(T.auto(b, [b, { number: 'N2', c }]), false, 'two bills for one customer');
  assert.equal(T.auto({ ...b, c: { ...c, now: 'N1' } }, []), false, 'already has it');
});
