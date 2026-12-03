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

test('on a long run it swims in bursts and glides, tail still and fins folded while it coasts; not when it is close', () => {
  const f = LGT.fish(BOX.x0, 300), aim = { x: BOX.x1 + L * 0.48, y: 300 };
  let glides = 0, bursts = 0, was = 0, ampG = 1, foldTop = -1;
  for (let i = 0; i < 240; i++) {
    LGT.step(f, aim, 1 / 60, L, BOX);
    if (f.glide && !was) glides++; if (!f.glide && was) bursts++; was = f.glide;
    if (f.glide && f.bt > 0.3) ampG = Math.min(ampG, f.amp);
    foldTop = Math.max(foldTop, f.fold);
  }
  assert.ok(glides >= 2 && bursts >= 1, `${glides} glides, ${bursts} bursts`);
  assert.ok(ampG < 0.3, `tail nearly still in a glide (swing ${ampG.toFixed(2)})`);
  assert.ok(foldTop > 0.6, `fins folded back at speed (${foldTop.toFixed(2)})`);
  const g = LGT.fish(600, 400); swim(g, { x: 600 + L * 1.2, y: 400 }, 2);
  assert.equal(g.glide, 0, 'a short hop: no glide');
});

test('it fans its fins out as it brakes', () => {
  const f = LGT.fish(300, 400); f.vx = L * 2.4;
  let low = 1; for (let i = 0; i < 60; i++) { LGT.step(f, { x: 300 + L * 1.2, y: 400 }, 1 / 60, L, BOX); low = Math.min(low, f.fold); }
  assert.ok(low < -0.2 && low >= -0.45, `spread ${low.toFixed(2)}`);
});

test('startled (boost) it turns at once and darts off faster than it ever swims after the pointer', () => {
  const f = LGT.fish(700, 400); f.dir = f.face = 1;
  let top = 0, turned = -1;
  for (let i = 0; i < 40; i++) { LGT.step(f, { x: 300, y: 300 }, 1 / 60, L, BOX, 2.4); top = Math.max(top, Math.hypot(f.vx, f.vy)); if (turned < 0 && f.dir === -1) turned = i; }
  assert.ok(turned >= 0 && turned <= 4, `turned after ${turned} frames`);
  assert.ok(top > L * 3.5 && top <= L * 2.4 * 2.5 + 1e-6, `dart ${(top / L).toFixed(2)} L/s`);
  const g = LGT.fish(700, 400); LGT.step(g, { x: 1000, y: 400 }, 1 / 60, L, BOX, 99);
  assert.ok(Number.isFinite(g.vx) && Math.hypot(g.vx, g.vy) <= L * 2.4 * 2.5, 'boost is capped');
});

test('a flick of the pointer counts as near the fish only if its path comes close', () => {
  const F = { x: 500, y: 400 };
  assert.ok(LGT.near(F, { x: 300, y: 300 }, { x: 700, y: 500 }, L), 'straight across it');
  assert.ok(!LGT.near(F, { x: 300, y: 100 }, { x: 700, y: 100 }, L), 'far above it');
  assert.ok(!LGT.near(F, { x: 100, y: 400 }, { x: 300, y: 400 }, L), 'stops short of it');
  assert.ok(LGT.near(F, { x: 520, y: 410 }, { x: 520, y: 410 }, L), 'no movement, close by');
});

test('startled, it flees away from the pointer and stays in the water, even in a corner', () => {
  const F = { x: 600, y: 400 }, p = LGT.flee(F, { x: 500, y: 400 }, BOX, L);
  assert.ok(p.x > 600 + L * 2, `away to the right (${p.x | 0})`);
  for (const [fx, fy, px, py] of [[BOX.x0, BOX.y0, BOX.x0 - 50, BOX.y0 - 50], [BOX.x1, BOX.y1, BOX.x1 + 40, BOX.y1 + 10], [640, 400, 640, 400]]) {
    const q = LGT.flee({ x: fx, y: fy }, { x: px, y: py }, BOX, L);
    assert.ok(q.x >= BOX.x0 && q.x <= BOX.x1 && q.y >= BOX.y0 && q.y <= BOX.y1, 'inside the box');
    assert.ok(Math.hypot(q.x - fx, q.y - fy) > L, `it really moves (${Math.hypot(q.x - fx, q.y - fy) | 0})`);
  }
});

test('a pinch of food lands on the surface, floats, sinks one flake at a time, settles on the ground (a rock top too) and fades', () => {
  const rnd = LGT.rng(9), surf = 36, food = LGT.pinch(400, surf, L, rnd), ground = () => 650;
  assert.equal(food.length, 4);
  for (const p of food) assert.ok(Math.abs(p.x - 400) < L * 0.4 && p.y === surf && p.r >= L * 0.04 && p.r <= L * 0.075, 'on the surface above the click');
  const floats = food.map(p => p.float); assert.ok(floats.every((f, i) => !i || f > floats[i - 1] - 0.2), 'they sink one by one');
  const p = food[0], v = 28; let t = 0, alive = true, plops = 0, landed = -1;
  while (alive && t < 80) { alive = LGT.sink(p, 1 / 30, t, ground, v, surf); plops += p.plop; t += 1 / 30; if (landed < 0 && p.rest > 0) landed = t; }
  assert.equal(plops, 1, 'one ripple as it lands');
  assert.ok(landed > (650 - surf) / v * 0.9, `slowly: on the ground after ${landed.toFixed(1)} s`);
  assert.ok(!alive && t > landed + 6 && t < landed + 8, 'fades a few seconds after settling');
  const rock = { poly: [[100, 650], [150, 600], [200, 650]] }, g = LGT.ground(() => 650, [rock, { ball: 1, x: 300, y: 630, r: 20 }]);
  assert.equal(g(150), 600, 'the top of a rock'); assert.equal(g(300), 610, 'the top of the moss ball'); assert.equal(g(250), 650, 'plain sand');
  const q = LGT.pinch(400, surf, L, rnd)[0]; LGT.sink(q, NaN, 0, ground, v, surf); assert.ok(Number.isFinite(q.y), 'no NaN');
});

test('plants give way to the fish and spring back; idle activities vary; slow devices step down', () => {
  const b = { x: 500, y: 650, h: 400 }, F = { x: 470, y: 450, vx: 0, face: 1 };
  for (let i = 0; i < 30; i++) LGT.bend(b, F, L, 1 / 60);
  assert.ok(b.push > 0.03, `pushed aside (${b.push.toFixed(3)})`);
  for (let i = 0; i < 300; i++) LGT.bend(b, null, L, 1 / 60);
  assert.ok(Math.abs(b.push) < 0.01, 'springs back');
  const rnd = LGT.rng(3), seen = new Set(); let last = 'wander';
  for (let i = 0; i < 200; i++) { const k = LGT.pick(rnd, last, true); assert.notEqual(k, last); seen.add(k); last = k; }
  assert.equal(seen.size, 6, 'all six activities come up');
  for (let i = 0; i < 200; i++) assert.notEqual(LGT.pick(rnd, 'rest', false), 'glass', 'no glass without the 3D fish');
  const g = { n: 0, slow: 0, level: 0, cool: 0 };
  for (let i = 0; i < 300; i++) LGT.gov(g, 16.7, 15); assert.equal(g.level, 0, 'smooth: full detail');
  for (let i = 0; i < 100; i++) LGT.gov(g, 45, 15); assert.equal(g.level, 1, 'struggling: one step down');
  for (let i = 0; i < 2000; i++) LGT.gov(g, 45, 15); assert.equal(g.level, 3, 'never below the flat fish');
  LGT.gov(g, 5000, 15); assert.equal(g.level, 3, 'a long pause is not counted');
});

test('the fish goes for the nearest flake, and can reach one lying on the sand by tipping its nose down', () => {
  const food = [{ x: 900, y: 300, life: 1 }, { x: 420, y: 330, life: 1 }, { x: 410, y: 300, life: 0.2 }];
  assert.equal(LGT.nearest(food, 400, 300), food[1], 'the nearest one that is not fading away');
  assert.equal(LGT.nearest([], 0, 0), null);
  const sandY = LGT.geo(W, H).floor + 10, flake = { x: 500, y: sandY - 2 };
  const box = { x0: L * 0.75, x1: W - L * 0.75, y0: BOX.y0, y1: Math.max(BOX.y1, sandY - L * 0.3) };
  const f = LGT.fish(300, 300); let best = 1e9;
  for (let i = 0; i < 400; i++) {
    LGT.step(f, flake, 1 / 60, L, box, 1.25);
    const th = f.pitch * f.dir, mx = f.x + Math.cos(th) * 0.5 * L * f.face, my = f.y + Math.sin(th) * 0.5 * L * f.face;
    best = Math.min(best, Math.hypot(mx - flake.x, my - flake.y));
  }
  assert.ok(best < L * 0.2, `mouth within ${(best / L).toFixed(2)} L of the flake`);
  assert.ok(f.pitch > 0.3, `nose down (${f.pitch.toFixed(2)})`);
});

test('after feeding outside its usual box it swims back in, without a jump', () => {
  const f = LGT.fish(BOX.x0 - L * 0.5, BOX.y1 + L * 0.3), x = f.x, y = f.y;
  LGT.step(f, { x: 640, y: 400 }, 1 / 60, L, BOX);
  assert.ok(Math.abs(f.x - x) < L * 0.1 && Math.abs(f.y - y) < L * 0.1, 'no snap to the box edge');
  swim(f, { x: 640, y: 400 }, 4);
  assert.ok(f.x >= BOX.x0 && f.y <= BOX.y1, 'back inside');
});
