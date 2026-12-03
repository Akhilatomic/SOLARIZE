// Sign-in fish tank (assets/app68.js, LGT): how the goldfish swims after the pointer, where it may go, the canvas size limit.
// Usage: node --test tests/tank.test.js
const test = require('node:test');
const assert = require('node:assert/strict');
const LGT = require('../assets/app68.js');

const W = 1280, H = 800, L = LGT.len(W, H), BOX = LGT.box(W, H, L);
const mouth = f => ({ x: f.x + f.dir * 0.48 * L, y: f.y }); /* where the fish steers its mouth */
const swim = (f, aim, secs, dt = 1 / 60) => { for (let t = 0; t < secs; t += dt) LGT.step(f, aim, dt, L, BOX); return f; };

test('the fish swims to the pointer and stops there with its mouth on it', () => {
  const f = LGT.fish(300, 400), aim = { x: 900, y: 300 };
  swim(f, aim, 6);
  const m = mouth(f);
  assert.ok(Math.abs(m.x - aim.x) < L * 0.1 && Math.abs(m.y - aim.y) < L * 0.1, `mouth at ${m.x.toFixed(0)},${m.y.toFixed(0)}`);
  assert.equal(f.dir, 1, 'it faces the pointer');
  assert.ok(Math.hypot(f.vx, f.vy) < L * 0.1, 'it has stopped, not circling');
});

test('it never swims faster than about 2.4 body lengths a second and never overshoots far', () => {
  const f = LGT.fish(BOX.x0, 400), aim = { x: 1000, y: 400 };
  let top = 0, past = 0;
  for (let i = 0; i < 600; i++) { LGT.step(f, aim, 1 / 60, L, BOX); top = Math.max(top, Math.hypot(f.vx, f.vy)); past = Math.max(past, mouth(f).x - aim.x); }
  assert.ok(top <= L * 2.4 + 1e-6, `top speed ${(top / L).toFixed(2)} L/s`);
  assert.ok(past < L * 0.15, `overshoot ${(past / L).toFixed(2)} L`);
});

test('it turns round only when the pointer stays behind it, not when it flicks past', () => {
  const f = LGT.fish(700, 400); f.dir = f.face = 1;
  LGT.step(f, { x: 500, y: 400 }, 0.05, L, BOX); LGT.step(f, { x: 500, y: 400 }, 0.05, L, BOX);
  LGT.step(f, { x: 900, y: 400 }, 0.05, L, BOX);
  assert.equal(f.dir, 1, 'a quick flick behind it: no turn');
  swim(f, { x: 400, y: 400 }, 0.3);
  assert.equal(f.dir, -1, 'the pointer stayed behind it: it turned');
  assert.ok(f.face > -1, 'the turn itself takes a moment');
  swim(f, { x: 400, y: 400 }, 1);
  assert.equal(f.face, -1, 'and then it has turned all the way');
});

test('a pointer just in front of its nose or under its belly does not make it spin round', () => {
  const f = LGT.fish(600, 400); f.dir = f.face = 1;
  swim(f, { x: 600 + L * 0.1, y: 400 + L * 0.3 }, 2);
  assert.equal(f.dir, 1);
});

test('it stays in the water: inside the glass, under the surface, above the sand', () => {
  const f = LGT.fish(600, 400);
  for (const aim of [{ x: -500, y: -500 }, { x: 5000, y: 5000 }, { x: 640, y: 0 }, { x: 640, y: H }]) {
    swim(f, aim, 5);
    assert.ok(f.x >= BOX.x0 - L * 0.2 && f.x <= BOX.x1 + L * 0.2, `x ${f.x}`);
    assert.ok(f.y >= BOX.y0 - L * 0.2 && f.y <= BOX.y1 + L * 0.2, `y ${f.y}`);
  }
  const g = LGT.geo(W, H);
  assert.ok(BOX.y0 > g.surf && BOX.y1 < g.floor, 'the box sits between the surface and the sand');
});

test('the tail beats faster when it hurries, its nose tilts with the climb, and a long pause in frames is safe', () => {
  const a = LGT.fish(600, 400), b = LGT.fish(600, 400);
  swim(a, mouth(a), 1); const slow = a.phase;
  swim(b, { x: 1100, y: 400 }, 1); const fast = b.phase;
  assert.ok(fast > slow * 1.3, `beats ${fast.toFixed(1)} vs ${slow.toFixed(1)}`);
  const c = LGT.fish(600, 600); swim(c, { x: 900, y: 200 }, 0.5);
  assert.ok(c.pitch < -0.1 && c.pitch >= -0.55, `climbing: nose up (${c.pitch.toFixed(2)})`);
  const d = LGT.fish(600, 400), x = d.x;
  LGT.step(d, { x: 1200, y: 400 }, 30, L, BOX); /* the tab was hidden for 30 s */
  assert.ok(Math.abs(d.x - x) < L * 0.2, 'no jump across the tank');
  LGT.step(d, { x: 1200, y: 400 }, NaN, L, BOX);
  assert.ok(Number.isFinite(d.x) && Number.isFinite(d.phase), 'no NaN');
});

test('the fish is sized to the screen and the canvas stays small enough to run smoothly', () => {
  assert.equal(LGT.len(1280, 800), 136, 'a laptop');
  assert.equal(LGT.len(390, 844), 80, 'a phone: never tiny');
  assert.equal(LGT.len(3840, 2160), 170, 'a 4K screen: never huge');
  assert.equal(LGT.scale(1280, 800, 1), 1, 'a laptop screen: its own pixels');
  assert.equal(LGT.scale(390, 844, 3), 1.25, 'a phone at 3x: at most 1.25x');
  const big = LGT.scale(3840, 2160, 2);
  assert.ok(3840 * 2160 * big * big <= 2.1e6 + 1, 'a 4K screen: about 2.1 million canvas pixels at most');
  assert.ok(LGT.scale(10000, 10000, 1) >= 0.5, 'never below half size');
  const tiny = LGT.box(200, 200, LGT.len(200, 200));
  assert.ok(tiny.x1 >= tiny.x0 && tiny.y1 >= tiny.y0, 'a tiny window still has room for the fish');
});

test('when wandering it picks spots where it is not hidden behind the sign-in card', () => {
  const card = { x0: 760, y0: 140, x1: 1160, y1: 660 }, rnd = LGT.rng(5);
  for (let i = 0; i < 200; i++) {
    const p = LGT.spot(BOX, L, card, rnd);
    assert.ok(p.x >= BOX.x0 && p.x <= BOX.x1 && p.y >= BOX.y0 && p.y <= BOX.y1, 'inside the water');
    assert.ok(p.x + L * 1.2 < card.x0 || p.x - L * 1.2 > card.x1 || p.y + L * 0.5 < card.y0 || p.y - L * 0.5 > card.y1, `clear of the card: ${p.x | 0},${p.y | 0}`);
  }
  /* a phone: the card fills the middle, so the fish keeps to the strip above it */
  const pw = 375, ph = 812, pl = LGT.len(pw, ph), pb = LGT.box(pw, ph, pl), pc = { x0: 16, y0: 177, x1: 359, y1: 686 };
  let clear = 0; for (let i = 0; i < 100; i++) { const p = LGT.spot(pb, pl, pc, rnd); if (p.y + pl * 0.5 < pc.y0) clear++; }
  assert.ok(clear > 90, `above the card ${clear}/100 times`);
  const all = { x0: -1e4, y0: -1e4, x1: 1e4, y1: 1e4 }, p = LGT.spot(BOX, L, all, rnd);
  assert.ok(p.x >= BOX.x0 && p.x <= BOX.x1, 'no free spot at all: still somewhere in the water');
  assert.ok(LGT.spot(BOX, L, null, rnd), 'no card: anywhere');
});

test('the same tank every time (seeded)', () => {
  const a = LGT.rng(20261203), b = LGT.rng(20261203);
  for (let i = 0; i < 5; i++) assert.equal(a(), b());
  const r = LGT.rng(7)(); assert.ok(r >= 0 && r < 1);
});
