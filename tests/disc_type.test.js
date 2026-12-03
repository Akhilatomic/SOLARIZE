// Discussion types: the browser's list (assets/app9.js DISC_TYPES) is the server's (api/disc.php DISC_TYPES), and each type has
// its colour (assets/app.css .dt-<key>) and its icon. Usage: node --test tests/disc_type.test.js
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs'), path = require('path');
const read = f => fs.readFileSync(path.join(__dirname, '..', f), 'utf8');

const php = read('api/disc.php'), js = read('assets/app9.js'), css = read('assets/app.css');
const phpTypes = [...(php.match(/const DISC_TYPES = \[(.*?)\];/) || [])[1].matchAll(/'(\w+)' => '([^']+)'/g)].map(m => [m[1], m[2]]);
const jsTypes = [...(js.match(/const DISC_TYPES = \[(.*?)\];\n/) || [])[1].matchAll(/\['(\w+)', '([^']+)', '([\w-]+)'\]/g)].map(m => [m[1], m[2], m[3]]);

test('the owner\'s types are there, General last', () => {
  const keys = phpTypes.map(t => t[0]), labels = phpTypes.map(t => t[1]);
  for (const l of ['Follow up', 'Subsidy process', 'Material status', 'Documentation']) assert.ok(labels.includes(l), l);
  assert.equal(keys[keys.length - 1], 'general', 'General is the fallback, kept last');
});

test('browser and server list the same types, same names, same order', () => {
  assert.ok(phpTypes.length >= 5);
  assert.deepEqual(jsTypes.map(t => [t[0], t[1]]), phpTypes);
});

test('every type has its own colour', () => {
  const seen = new Set();
  for (const [k] of jsTypes) {
    const m = css.match(new RegExp(`\\.dt-${k}\\{--dtc:([^;]+);--dtt:([^;]+);--dtx:([^}]+)\\}`));
    assert.ok(m, `.dt-${k} sets --dtc, --dtt and --dtx`);
    assert.ok(!seen.has(m[1]), `${k}: its colour ${m[1]} is not another type's`); seen.add(m[1]);
  }
});

test('every type icon exists', () => {
  for (const [k, , ic] of jsTypes) assert.ok(css.includes(`.i-${ic}{--m:`), `${k}: icon i-${ic}`);
});
