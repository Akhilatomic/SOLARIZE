// Sign-in goldfish in 3D (assets/app69.js, FISH3D): the model's shape, its meshes, and how it turns.
// The drawing itself (WebGL shaders) is checked in the browser; this covers the parts that run without one.
// Usage: node --test tests/fish3d.test.js
const test = require('node:test');
const assert = require('node:assert/strict');
const F3 = require('../assets/app69.js');

const STRIDE = 16;
const verts = m => { const out = []; for (let i = 0; i < m.v.length; i += STRIDE) out.push(m.v.slice(i, i + STRIDE)); return out; };

test('the body is a goldfish shape: round, deeper than wide, thin at the root of the tail', () => {
  const mid = F3.prof(0.4), root = F3.prof(1), nose = F3.prof(0);
  assert.ok(mid[0] + mid[1] > 0.45 && mid[0] + mid[1] < 0.6, `depth ${(mid[0] + mid[1]).toFixed(2)} body lengths`);
  assert.ok(mid[2] * 2 < mid[0] + mid[1], 'deeper than it is wide');
  assert.ok(root[2] < 0.03 && root[0] + root[1] < 0.15, 'a slim tail root');
  assert.ok(nose[0] === 0 && nose[1] === 0 && nose[2] === 0, 'the nose comes to a point');
  for (let u = 0; u <= 1.0001; u += 0.05) F3.prof(u).forEach(x => assert.ok(Number.isFinite(x) && x >= 0, `u ${u}`));
});

test('every mesh is well formed: finite numbers, unit normals, indices in range, under 65536 vertices', () => {
  for (const [name, m] of [['body', F3.body()], ['eyes', F3.eyes()], ['fins', F3.fins()]]) {
    assert.equal(m.v.length % STRIDE, 0, name);
    const n = m.v.length / STRIDE;
    assert.ok(n < 65536, `${name}: ${n} vertices fit 16-bit indices`);
    assert.ok(m.v.every(Number.isFinite), `${name}: no NaN`);
    assert.equal(m.i.length % 3, 0, `${name}: whole triangles`);
    assert.ok(m.i.every(k => Number.isInteger(k) && k >= 0 && k < n), `${name}: indices in range`);
    for (const v of verts(m)) { const l = Math.hypot(v[3], v[4], v[5]); assert.ok(Math.abs(l - 1) < 1e-6, `${name}: unit normal (${l})`); }
  }
});

test('the body normals point outwards, so the lamp lights its back and not its inside', () => {
  let out = 0, all = 0;
  for (const v of verts(F3.body())) {
    const u = v[8]; if (u < 0.05 || u > 0.95) continue; /* the caps */
    const d = v[1] * v[4] + v[2] * v[5]; /* away from the spine (x along it) */
    all++; if (d > 0) out++;
  }
  assert.ok(out / all > 0.99, `${out}/${all} outwards`);
});

/* the vertex shader's movements, on the CPU, at their limits: fold (-0.45 spread .. 1 folded), sculling, the fin ripple,
   the gill covers, the sideways bend and the trailing (lag); returns the moved point */
const move = (v, fold, lagX, lagY, ph) => {
  let [x, y, z] = v; const ty = v[12], f = v[7], u = v[8], w = v[9], sc = ty === 3 ? 1 : ty === 4 ? 0.45 : 0;
  if (ty === 1) { x -= fold * 0.1 * f; y -= fold * 0.08 * f * f; }
  else if (ty === 2) { y *= 1 - fold * 0.2 * f; z *= 1 - fold * 0.4; }
  else if (ty === 3 || ty === 4) { x -= fold * 0.09 * f; z -= Math.sign(z) * fold * 0.07 * f; }
  else if (ty === 5) x -= fold * 0.05 * f;
  x += sc * 0.06 * f * Math.sin(ph);
  const r = w * 0.05 * (1 + 1.6 * sc) * Math.sin(ph * 1.7); x += v[13] * r; y += v[14] * r; z += v[15] * r;
  if (!ty) { x += v[3] * 0.009; y += v[4] * 0.009; z += v[5] * 0.009; }
  z += 0.085 * u * u * Math.sin(ph * 0.6);
  const d = Math.max(0, u - 0.5); z -= lagX * d * d; y += lagY * d * d;
  return [x, y, z];
};

test('the fish fits its drawing square (1.8 body lengths each way) however it moves, and the fins carry their ripple settings', () => {
  const all = [...verts(F3.body()), ...verts(F3.eyes()), ...verts(F3.fins())];
  /* the farthest any point gets from the centre: fins folded or spread, trailing either way, at any point of a beat... */
  let r = 0;
  for (const v of all) for (const fold of [-0.45, 0, 1]) for (const lx of [-0.07, 0.07]) for (const ly of [-0.07, 0.07]) for (let ph = 0; ph < 6.3; ph += 0.7) {
    const p = move(v, fold, lx, ly, ph); r = Math.max(r, Math.hypot(p[0], p[1], p[2]));
  }
  /* ...seen in perspective from 6 body lengths away, turned any way, must land inside the square's 1.8 */
  let worst = 0; for (let a = 0; a <= Math.PI / 2; a += 0.005) worst = Math.max(worst, r * Math.sin(a) * 6 / (6 - r * Math.cos(a)));
  assert.ok(worst < 1.8, `farthest point ${r.toFixed(2)}, on screen at most ${worst.toFixed(2)} body lengths from the centre`);
  const fins = verts(F3.fins());
  assert.ok(fins.some(v => v[0] < -1.2), 'a long tail, more than 0.7 body lengths behind the root');
  assert.ok(fins.some(v => v[1] > 0.5), 'a tall dorsal fin');
  assert.ok(fins.some(v => v[2] > 0.15) && fins.some(v => v[2] < -0.15), 'the double tail opens to both sides');
  assert.ok(fins.every(v => v[9] >= 0 && v[9] <= 1.0001), 'ripple weight 0..1');
  assert.ok(fins.filter(v => v[7] === 0).every(v => v[9] === 0), 'no ripple where a fin joins the body');
  assert.ok(verts(F3.body()).every(v => v[9] === 0) && verts(F3.eyes()).every(v => v[9] === 0), 'body and eyes do not ripple');
});

test('each fin knows its type (how it folds and paddles), and the side fins are held out, not hanging down like legs', () => {
  const fins = verts(F3.fins()), n = t => fins.filter(v => v[12] === t).length;
  assert.ok([F3.DORSAL, F3.TAIL, F3.PECTORAL, F3.PELVIC, F3.ANAL].every(t => n(t) > 0), 'all five kinds');
  assert.equal(n(F3.DORSAL) + n(F3.TAIL) + n(F3.PECTORAL) + n(F3.PELVIC) + n(F3.ANAL), fins.length, 'every fin vertex has a type');
  assert.ok(verts(F3.body()).every(v => v[12] === 0) && verts(F3.eyes()).every(v => v[12] === 0), 'body and eyes: type 0');
  /* from root (f = 0) to tip (f = 1) along the middle of each fin */
  const reach = t => { const tip = fins.filter(v => v[12] === t && v[7] === 1 && v[2] > 0), root = fins.filter(v => v[12] === t && v[7] === 0 && v[2] > 0);
    const avg = (a, k) => a.reduce((s, v) => s + v[k], 0) / a.length; return [0, 1, 2].map(k => avg(tip, k) - avg(root, k)); };
  const pec = reach(F3.PECTORAL), pel = reach(F3.PELVIC);
  assert.ok(pec[2] > -pec[1], `pectoral: out more than down (${pec.map(x => x.toFixed(2))})`);
  assert.ok(-pel[0] >= -pel[1], `pelvic: raked back at least as much as down (${pel.map(x => x.toFixed(2))})`);
});

test('the fins trail when it turns or tilts, never by more than a little', () => {
  assert.deepEqual(F3.lag(0, 0), [0, 0]);
  const fast = F3.lag(9, -9); assert.ok(fast[0] === 0.07 && fast[1] === -0.07, 'clamped');
  const slow = F3.lag(1, 0.5); assert.ok(slow[0] > 0 && slow[0] < 0.07 && slow[1] > 0, 'in proportion when slow');
  assert.deepEqual(F3.lag(NaN, undefined), [0, 0], 'no NaN');
});

test('it turns round in 3D, nose towards you, and rests in a three-quarter view', () => {
  const nose = (yaw, pitch) => { const M = F3.mat(yaw, pitch); return [M[0], M[1], M[2]]; }; /* where +x (the nose) ends up */
  const r = nose(F3.yaw(1, 0), 0);
  assert.ok(r[0] > 0.98, 'swimming right fast: side on');
  const rest = nose(F3.yaw(1, 1), 0);
  assert.ok(rest[0] > 0.9 && rest[2] > 0.25, 'resting: turned a little towards you');
  const mid = nose(F3.yaw(0, 0), 0);
  assert.ok(Math.abs(mid[0]) < 0.15 && mid[2] > 0.98, 'half way round: facing you');
  const left = nose(F3.yaw(-1, 1), 0);
  assert.ok(left[0] < -0.9 && left[2] > 0.25, 'facing left: still turned towards you');
  for (let f = -1; f <= 1; f += 0.1) assert.ok(nose(F3.yaw(f, 0.5), 0)[2] >= -1e-9, 'never shows its back while turning');
  assert.ok(Number.isFinite(F3.yaw(1.3, 2)) && Number.isFinite(F3.yaw(-7, -1)), 'out of range: clamped, no NaN');
  const up = nose(0, 0.4);
  assert.ok(up[1] > 0.38, 'pitch > 0: nose up');
  const M = F3.mat(-0.7, 0.3), col = k => [M[k * 3], M[k * 3 + 1], M[k * 3 + 2]], dot = (a, b) => a[0] * b[0] + a[1] * b[1] + a[2] * b[2];
  for (let k = 0; k < 3; k++) { assert.ok(Math.abs(dot(col(k), col(k)) - 1) < 1e-9); for (let j = k + 1; j < 3; j++) assert.ok(Math.abs(dot(col(k), col(j))) < 1e-9); }
});

test('without a browser there is no WebGL: create is only called by the tank, which falls back to the flat fish', () => {
  assert.equal(typeof F3.create, 'function');
  assert.equal(typeof document, 'undefined');
});
