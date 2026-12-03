// Sign-in forest (assets/app68.js, LGF): the light by the hour, the canvas size limit, the same forest every time.
// Usage: node --test tests/forest.test.js
const test = require('node:test');
const assert = require('node:assert/strict');
const LGF = require('../assets/app68.js');

test('the light follows the hour: dawn 5-8, day 8-16, dusk 16-19, night 19-5', () => {
  const at = h => LGF.phase(h);
  assert.equal(at(4), 'night'); assert.equal(at(5), 'dawn'); assert.equal(at(7), 'dawn');
  assert.equal(at(8), 'day'); assert.equal(at(15), 'day');
  assert.equal(at(16), 'dusk'); assert.equal(at(18), 'dusk');
  assert.equal(at(19), 'night'); assert.equal(at(23), 'night'); assert.equal(at(0), 'night');
  assert.equal(at(undefined), 'night', 'no hour: night, never a crash');
});

test('every light has its colours: sky, ridge, six tree depths, leaves', () => {
  for (const p of ['dawn', 'day', 'dusk', 'night']) {
    const c = LGF.PAL[p];
    assert.ok(c, p);
    assert.equal(c.sky.length, 2, p + ' sky');
    assert.equal(c.tree.length, 6, p + ' trees');
    assert.ok(c.leaf.length >= 3, p + ' leaves');
    assert.ok(c.flies > 0, p + ' fireflies');
  }
  assert.ok(LGF.PAL.night.stars > 0 && LGF.PAL.day.stars === 0, 'stars only at night');
});

test('the canvas stays small enough to run smoothly', () => {
  assert.equal(LGF.scale(1280, 800, 1), 1, 'a laptop screen: its own pixels');
  assert.equal(LGF.scale(390, 844, 3), 1.25, 'a phone at 3x: at most 1.25x');
  const big = LGF.scale(3840, 2160, 2);
  assert.ok(3840 * 2160 * big * big <= 2.1e6 + 1, 'a 4K screen: about 2.1 million canvas pixels at most');
  assert.ok(LGF.scale(10000, 10000, 1) >= 0.5, 'never below half size');
});

test('the same forest every time (seeded), colours blend', () => {
  const a = LGF.rng(20261203), b = LGF.rng(20261203);
  for (let i = 0; i < 5; i++) assert.equal(a(), b());
  const r = LGF.rng(7)(); assert.ok(r >= 0 && r < 1);
  assert.equal(LGF.mix('#000000', '#ffffff', 0.5), 'rgb(128,128,128)');
  assert.equal(LGF.mix('rgba(10,20,30,', '#0a141e', 1), 'rgb(10,20,30)');
});
