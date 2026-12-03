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

test('the fish fits its drawing square (1.7 body lengths each way) and the fins carry their ripple settings', () => {
  const all = [...verts(F3.body()), ...verts(F3.eyes()), ...verts(F3.fins())];
  /* the farthest point from the centre, with the body's sideways swing at full speed (0.085 x spine squared) added... */
  let r = 0;
  for (const v of all) r = Math.max(r, Math.hypot(v[0], v[1], Math.abs(v[2]) + 0.085 * v[8] * v[8]));
  /* ...seen in perspective from 6 body lengths away, turned any way, must land inside the square's 1.7 */
  let worst = 0; for (let a = 0; a <= Math.PI / 2; a += 0.005) worst = Math.max(worst, r * Math.sin(a) * 6 / (6 - r * Math.cos(a)));
  assert.ok(worst < 1.7, `farthest point ${r.toFixed(2)}, on screen at most ${worst.toFixed(2)} body lengths from the centre`);
  const fins = verts(F3.fins());
  assert.ok(fins.some(v => v[0] < -1.2), 'a long tail, more than 0.7 body lengths behind the root');
  assert.ok(fins.some(v => v[1] > 0.5), 'a tall dorsal fin');
  assert.ok(fins.some(v => v[2] > 0.15) && fins.some(v => v[2] < -0.15), 'the double tail opens to both sides');
  assert.ok(fins.every(v => v[9] >= 0 && v[9] <= 1.0001), 'ripple weight 0..1');
  assert.ok(fins.filter(v => v[7] === 0).every(v => v[9] === 0), 'no ripple where a fin joins the body');
  assert.ok(verts(F3.body()).every(v => v[9] === 0) && verts(F3.eyes()).every(v => v[9] === 0), 'body and eyes do not ripple');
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
