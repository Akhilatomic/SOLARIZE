/* The sign-in goldfish in 3D (WebGL), drawn into the fish tank of app68.js (LGT) in place of its flat drawing.
   Owner's request (2026-12-03): "ultra realistic 3D fish".
   A fantail goldfish modelled in body lengths: a body lofted from height and width profiles, eyes, and eleven fins (dorsal, a double
   tail splayed in a V, paired pectoral, pelvic and anal fins). The vertex shader bends the body from side to side as it swims and
   ripples the fins; the fragment shader gives it overlapping metallic scales (each its own tilt and glint), a darker back and cream
   belly, a gill cover, a wet sheen with the water reflected in it, the tank's moving caustics on its back, translucent fins with rays,
   and glossy eyes that look at the pointer. It really turns in 3D (nose towards you as it comes round) and rests in a three-quarter view.
   Its fins fold back when it is fast and fan out when it brakes, trail behind as it turns, the side fins scull while it hovers,
   and its gill covers open and close as it breathes.
   K.create(tile) returns null without WebGL (the tank then keeps its flat fish). Pure parts are tested in tests/fish3d.test.js. */
var FISH3D = (function () {
  'use strict';
  var K = {}, PI = Math.PI, STRIDE = 16; /* a vertex: position 3, normal 3, uv 2, spine 1, fin (weight, phase, speed, type) 4, flex 3 */
  /* fin types (how each folds and paddles in the vertex shader): 0 body and eyes, 1 dorsal, 2 tail, 3 pectoral, 4 pelvic, 5 anal */
  K.DORSAL = 1; K.TAIL = 2; K.PECTORAL = 3; K.PELVIC = 4; K.ANAL = 5;
  var sub = function (a, b) { return [a[0] - b[0], a[1] - b[1], a[2] - b[2]]; };
  var cross = function (a, b) { return [a[1] * b[2] - a[2] * b[1], a[2] * b[0] - a[0] * b[2], a[0] * b[1] - a[1] * b[0]]; };
  var norm = function (a) { var l = Math.sqrt(a[0] * a[0] + a[1] * a[1] + a[2] * a[2]) || 1; return [a[0] / l, a[1] / l, a[2] / l]; };
  var put = function (v, p, n, uv, s, fin, fx) { v.push(p[0], p[1], p[2], n[0], n[1], n[2], uv[0], uv[1], s, fin[0], fin[1], fin[2], fin[3] || 0, fx[0], fx[1], fx[2]); };
  var grid = function (idx, base, na, nb) { for (var i = 0; i < na; i++) for (var j = 0; j < nb; j++) { var a = base + i * (nb + 1) + j, b = a + nb + 1; idx.push(a, b, a + 1, a + 1, b, b + 1); } };

  /* the body at u (0 = nose, 1 = root of the tail), in body lengths: height above and below the spine, half its width */
  K.prof = function (u) {
    u = Math.max(0, Math.min(1, u));
    return [0.06 * u * u * u + 0.29 * Math.pow(Math.sin(PI * Math.pow(u, 0.78)), 0.85),
      0.05 * u * u * u + 0.25 * Math.pow(Math.sin(PI * Math.pow(u, 0.72)), 0.8),
      0.015 * Math.min(1, u * 6) + 0.155 * Math.pow(Math.sin(PI * Math.pow(u, 0.62)), 0.9) * (1 - 0.15 * u)];
  };
  /* a point on the body: nose towards +x, back up (+y), its left side towards you (+z); th from -pi/2 (belly) round to 3pi/2 */
  K.at = function (u, th) { var p = K.prof(u), s = Math.sin(th); return [0.5 - u, s > 0 ? p[0] * s : p[1] * s, p[2] * Math.cos(th)]; };

  K.body = function () {
    var NU = 60, NT = 44, v = [], idx = [], e = 1e-3, i, j, k;
    for (i = 0; i <= NU; i++) for (j = 0; j <= NT; j++) {
      var u = 0.0015 + 0.9985 * Math.pow(i / NU, 1.25), th = -PI / 2 + 2 * PI * j / NT;
      var pu = sub(K.at(Math.min(1, u + e), th), K.at(Math.max(0, u - e), th)), pt = sub(K.at(u, th + e), K.at(u, th - e));
      put(v, K.at(u, th), norm(cross(pt, pu)), [u, j / NT], u, [0, 0, 0], norm(pu));
    }
    grid(idx, 0, NU, NT);
    /* close the nose and the root of the tail */
    var nose = v.length / STRIDE; put(v, [0.5008, 0, 0], [1, 0, 0], [0, 0.5], 0, [0, 0, 0], [-1, 0, 0]);
    var tail = v.length / STRIDE; put(v, [-0.503, 0.004, 0], [-1, 0, 0], [1, 0.5], 1, [0, 0, 0], [-1, 0, 0]);
    for (k = 0; k < NT; k++) { idx.push(nose, k + 1, k); idx.push(tail, NU * (NT + 1) + k, NU * (NT + 1) + k + 1); }
    return { v: v, i: idx };
  };

  /* two eyes, a little flattened, set into the head; flex = the direction from the eye's centre (the iris is drawn from it) */
  K.eyes = function () {
    var v = [], idx = [], NA = 14, NB = 24, r = 0.066, u = 0.145, w = K.prof(u)[2];
    [1, -1].forEach(function (side) {
      var c = [0.5 - u, 0.05, side * w * 0.78], base = v.length / STRIDE;
      for (var i = 0; i <= NA; i++) for (var j = 0; j <= NB; j++) {
        var a = PI * i / NA, b = 2 * PI * j / NB, d = [Math.sin(a) * Math.cos(b), Math.cos(a), Math.sin(a) * Math.sin(b)];
        put(v, [c[0] + d[0] * r, c[1] + d[1] * r, c[2] + d[2] * r * 0.85], d, [0, 0], u, [0, 0, 0], d);
      }
      grid(idx, base, NA, NB);
    });
    return { v: v, i: idx };
  };

  /* a fin: fn(a, f) gives the point at a (0..1 along its base) and f (0 at the body, 1 at the edge) */
  function sheet(v, idx, na, nf, ty, fn) {
    var base = v.length / STRIDE, e = 1e-3;
    for (var i = 0; i <= na; i++) for (var j = 0; j <= nf; j++) {
      var a = i / na, f = j / nf, q = fn(a, f);
      var pa = sub(fn(Math.min(1, a + e), f).p, fn(Math.max(0, a - e), f).p), pf = sub(fn(a, Math.min(1, f + e)).p, fn(a, Math.max(0, f - e)).p);
      put(v, q.p, norm(cross(pa, pf)), [q.r, f], q.s, [q.w, q.ph, q.fq, ty], q.d);
    }
    grid(idx, base, na, nf);
  }
  K.fins = function () {
    var v = [], idx = [], P = K.prof;
    /* dorsal: tall at the front, raked back, rippling slowly */
    sheet(v, idx, 18, 10, K.DORSAL, function (a, f) {
      var u = 0.3 + 0.4 * a, h = 0.34 * (1 - 0.6 * a) * (0.72 + 0.28 * Math.min(1, a * 8)), dx = -0.55 + 0.1 * a, dl = Math.sqrt(dx * dx + 1);
      var x = 0.5 - u + f * h * dx / dl - 0.05 * f * f * h;
      return { p: [x, P(u)[0] - 0.025 + f * h / dl, 0], s: 0.5 - x, d: [0, 0, 1], w: Math.pow(f, 1.3) * 0.6, ph: a * 4, fq: 3.4, r: a * 9 };
    });
    [1, -1].forEach(function (side) {
      /* the double tail: two forked fans, opening in a V behind the fish */
      sheet(v, idx, 26, 12, K.TAIL, function (a, f) {
        var ang = 0.62 - 1.24 * a, m = Math.min(a, 1 - a), R = 0.98 * (0.52 + 0.5 * Math.exp(-Math.pow((m - 0.1) / 0.16, 2)));
        var x = -0.485 - f * R * Math.cos(ang);
        return { p: [x, 0.056 - 0.106 * a + f * R * Math.sin(ang) - 0.09 * f * f * R, side * (0.006 + 0.2 * f * R * Math.cos(ang))], s: 0.5 - x, d: [0, 0, 1], w: Math.pow(f, 1.4) * 0.55, ph: a * 2.5 + (side > 0 ? 0 : 0.6), fq: 4.2, r: a * 12 };
      });
      /* pectoral: low on the side behind the gill cover, held out sideways, sculling when it hovers */
      sheet(v, idx, 10, 8, K.PECTORAL, function (a, f) {
        var u = 0.27 + 0.05 * a, p = P(u), by = -0.12 + 0.04 * a, bz = side * p[2] * Math.sqrt(Math.max(0, 1 - Math.pow(by / p[1], 2))) * 0.96;
        var h = 0.29 * (1 - 0.35 * a), d = norm([-0.75, -0.4, side * 0.65]);
        return { p: [0.5 - u + f * h * d[0], by + f * h * d[1], bz + f * h * d[2]], s: u, d: norm([0, 0.6, side]), w: Math.pow(f, 1.2), ph: a * 1.5 + (side > 0 ? 0 : PI), fq: 6.5, r: a * 10 };
      });
      /* pelvic: under the belly, raked back and angled out */
      sheet(v, idx, 8, 8, K.PELVIC, function (a, f) {
        var u = 0.45 + 0.08 * a, p = P(u), h = 0.25 * (1 - 0.4 * a), d = norm([-0.8, -0.75, side * 0.5]);
        return { p: [0.5 - u + f * h * d[0], -p[1] * 0.93 + f * h * d[1], side * p[2] * 0.36 + f * h * d[2]], s: u, d: norm([0.2, 0, side]), w: Math.pow(f, 1.2) * 0.7, ph: a * 2 + (side > 0 ? 0.5 : 2), fq: 5.2, r: a * 7 };
      });
      /* anal: paired, under the end of the body */
      sheet(v, idx, 10, 8, K.ANAL, function (a, f) {
        var u = 0.74 + 0.16 * a, p = P(u), h = 0.21 * (1 - 0.45 * a), d = norm([-0.65, -1, side * 0.35]), x = 0.5 - u + f * h * d[0];
        return { p: [x, -p[1] * 0.92 + f * h * d[1], side * p[2] * 0.38 + f * h * d[2]], s: 0.5 - x, d: [0, 0, 1], w: Math.pow(f, 1.3) * 0.5, ph: a * 3, fq: 4.4, r: a * 6 };
      });
    });
    return { v: v, i: idx };
  };

  /* how far round it has turned: face 1 = facing right, -1 = left; it comes round nose towards you, and when slow it rests
     turned a little towards you (a three-quarter view). Returns the rotation about the vertical axis, in radians. */
  K.yaw = function (face, slow) { var f = Math.max(-1, Math.min(1, face)), q = 0.12 + 0.2 * Math.max(0, Math.min(1, slow)); return -(Math.acos(f) + q * f); };
  /* the turn, then the tilt of its nose (pitch > 0 = nose up), as a column-major 3x3 matrix */
  K.mat = function (yaw, pitch) {
    var cy = Math.cos(yaw), sy = Math.sin(yaw), cp = Math.cos(pitch), sp = Math.sin(pitch);
    return [cy * cp, sp, -sy * cp, -cy * sp, cp, sy * sp, sy, 0, cy];
  };

  /* how far the fins and tail trail when it turns (yaw rate) or tilts (pitch rate), in radians a second: [sideways, up] */
  K.lag = function (wy, wp) { var c = function (x) { return Math.max(-0.07, Math.min(0.07, (+x || 0) * 0.012)); }; return [c(wy), c(wp)]; };

  var VS = [
    'precision highp float;',
    'attribute vec3 aPos, aNrm, aFlex; attribute vec2 aUV; attribute float aSpine; attribute vec4 aFin;',
    'uniform mat3 uM; uniform float uL, uD, uF, uPh, uBend, uT, uFinAmp, uFold, uScull, uBreath, uGulp, uJaw; uniform vec2 uLag;',
    'varying vec3 vW, vN, vT, vE, vL; varying vec2 vUV;',
    'void main() {',
    '  float u = aSpine, s = sin(uPh - 3.1 * u), c = cos(uPh - 3.1 * u);',
    '  float slope = -uBend * (2.0 * u * s - 3.1 * u * u * c);', /* how far the body bends sideways here, and its slope */
    '  vec3 p = aPos; float ty = aFin.w, f = aUV.y, fin = step(0.5, ty);',
    /* fins fold back when it is fast and fan out when it brakes (uFold -0.45..1) */
    '  if (ty > 0.5 && ty < 1.5) { p.x -= uFold * 0.1 * f; p.y -= uFold * 0.08 * f * f; }',
    '  else if (ty < 2.5 && ty > 1.5) { p.y *= 1.0 - uFold * 0.2 * f; p.z *= 1.0 - uFold * 0.4; }',
    '  else if (ty > 2.5 && ty < 4.5) { p.x -= uFold * 0.09 * f; p.z -= sign(p.z) * uFold * 0.07 * f; }',
    '  else if (ty > 4.5) { p.x -= uFold * 0.05 * f; }',
    /* the side fins scull to and fro while it hovers */
    '  float sc = ty > 2.5 && ty < 4.5 ? uScull * (ty < 3.5 ? 1.0 : 0.45) : 0.0;',
    '  p.x += sc * 0.09 * f * sin(uT * aFin.z + aFin.y);',
    '  p += aFlex * (aFin.x * uFinAmp * (1.0 + 2.2 * sc) * sin(uT * aFin.z + aFin.y - 4.0 * aUV.y));', /* fins ripple from the body out */
    /* gill covers open and close as it breathes */
    '  float gil = (1.0 - fin) * smoothstep(0.16, 0.2, u) * (1.0 - smoothstep(0.235, 0.262, u)) * (1.0 - smoothstep(0.5, 0.85, abs(cos(aUV.y * 6.2831853))));',
    '  p += aNrm * gil * (uBreath * 0.012 * (0.5 - 0.5 * sin(uT * 2.4)) + uGulp * 0.02);', /* and flare as it swallows */
    /* the mouth pushes forward as it opens (a goldfish's jaw) */
    '  p.x += uJaw * 0.022 * (1.0 - fin) * (1.0 - smoothstep(0.0, 0.07, u));',
    '  p.z += uBend * u * u * s;',
    /* turning or climbing, everything behind the middle trails a little (the long tail most) */
    '  float d = max(0.0, u - 0.5); p.z -= uLag.x * d * d; p.y += uLag.y * d * d; slope += 2.0 * uLag.x * d;',
    '  vec3 n = normalize(vec3(aNrm.x - slope * aNrm.z + 2.0 * uLag.y * d * aNrm.y, aNrm.y, aNrm.z));',
    '  vec3 w = uM * (p * uL);',
    '  vW = w; vN = uM * n; vT = uM * aFlex; vE = aFlex; vL = aPos; vUV = aUV;',
    '  float zc = uD - w.z, nr = uD - 2.6 * uL;',
    '  gl_Position = vec4(w.x * uF, w.y * uF, ((zc - nr) / (5.2 * uL) * 2.0 - 1.0) * zc, zc);',
    '}'].join('\n');
  var FS = [
    '#ifdef GL_FRAGMENT_PRECISION_HIGH', 'precision highp float;', '#else', 'precision mediump float;', '#endif',
    'uniform float uMat, uT, uMouth, uD; uniform vec2 uFishPos, uLook, uSc; uniform sampler2D uCaus;',
    'varying vec3 vW, vN, vT, vE, vL; varying vec2 vUV;',
    'const vec3 LD = vec3(-0.22, 0.9, 0.38);',
    'float hash(vec2 p) { return fract(sin(dot(p, vec2(127.1, 311.7))) * 43758.5453); }',
    /* the water all round, as the fish's skin reflects it: bright above, deep teal below */
    'vec3 env(vec3 d) { return mix(vec3(0.16, 0.42, 0.46), vec3(0.9, 1.0, 0.98), smoothstep(-0.7, 0.9, d.y)); }',
    'float caus(vec3 w) {',
    '  vec2 q = vec2(uFishPos.x + w.x + w.y * 0.35, uFishPos.y * 0.15 + w.z * 0.7 + w.y * 0.6);',
    '  return texture2D(uCaus, q / 150.0 + vec2(uT * 0.06, uT * 0.026)).a + texture2D(uCaus, q / 210.0 + vec2(-uT * 0.045, uT * 0.037)).a;',
    '}',
    'vec4 body() {',
    '  vec3 N = normalize(vN), V = normalize(vec3(0.0, 0.0, uD) - vW), L = normalize(LD);',
    '  vec3 T = vT - N * dot(vT, N); T = dot(T, T) > 1e-6 ? normalize(T) : vec3(0.0, 1.0, 0.0); vec3 B = cross(N, T);',
    '  float u = vUV.x, yn = -cos(vUV.y * 6.2831853);', /* yn: -1 belly .. 1 back */
    /* overlapping scales: the most forward scale covering this point is on top, so each shows its rounded back edge */
    '  vec2 g = vec2(u * uSc.x, vUV.y * uSc.y);',
    '  float bx = 1e9, br = 2.0; vec2 bc = vec2(0.0), bd = vec2(0.0);',
    '  float j0 = floor(g.y);',
    '  for (int dj = -1; dj <= 1; dj++) { float row = j0 + float(dj), off = mod(row, 2.0) * 0.5;',
    '    for (int di = -1; di <= 1; di++) { vec2 c = vec2(floor(g.x - off) + float(di) + off + 0.5, row + 0.5), d = g - c;',
    '      float r = length(d * vec2(1.0, 1.05)) / 0.8;',
    '      if (r < 1.0 && c.x < bx) { bx = c.x; br = r; bc = c; bd = d; } } }',
    '  float sc = smoothstep(0.235, 0.31, u) * (1.0 - smoothstep(0.96, 1.0, u));',
    '  float rnd = hash(bc), edge = smoothstep(0.7, 0.97, br) * sc, glint = smoothstep(0.45, 0.75, br) * (1.0 - smoothstep(0.78, 0.94, br)) * sc;',
    '  vec3 n = normalize(N + (T * bd.x + B * bd.y) * 0.24 * sc + (B * (rnd - 0.5) + T * (hash(bc + 7.0) - 0.5)) * 0.16 * sc);',
    /* colour: deep red-orange back, gold flanks, cream belly, a little patchy */
    '  vec3 col = mix(vec3(1.0, 0.6, 0.14), vec3(1.0, 0.42, 0.06), smoothstep(0.0, 0.65, yn));',
    '  col = mix(col, vec3(0.86, 0.24, 0.03), smoothstep(0.62, 1.0, yn));',
    '  col = mix(col, vec3(1.0, 0.9, 0.7), smoothstep(0.05, 0.85, -yn));',
    '  col *= 1.0 + (0.14 * (hash(floor(g * 0.34)) - 0.5) + 0.1 * (rnd - 0.5)) * sc;',
    '  float head = 1.0 - smoothstep(0.23, 0.27, u);',
    '  col = mix(col, col * vec3(1.02, 0.93, 0.9), head * 0.25);',
    '  float gq = (u - 0.25 + 0.025 * yn * yn) / 0.005, gill = exp(-gq * gq) * (1.0 - smoothstep(0.55, 0.9, abs(yn)));',
    '  col *= 1.0 - 0.16 * edge - 0.22 * gill;',
    /* light: the lamp from above with the moving caustics on the fish, the water around, a wet sheen, metallic scales */
    '  float cs = caus(vW), ndl = dot(n, L), wrap = max(0.0, (ndl + 0.35) / 1.35);',
    '  float key = wrap * (0.62 + 0.75 * cs * smoothstep(-0.2, 0.8, n.y));',
    '  vec3 c = col * (mix(env(n), vec3(0.8, 0.78, 0.74), 0.35) * 0.55 + vec3(1.0, 0.97, 0.9) * key * 1.05 + vec3(0.32, 0.3, 0.28) * max(dot(n, V), 0.0));',
    '  float nv = max(dot(n, V), 0.0), fr = 0.04 + 0.96 * pow(1.0 - nv, 5.0);',
    '  c += col * vec3(1.0, 0.45, 0.15) * pow(1.0 - nv, 2.0) * 0.28;', /* light glowing through the thin edges */
    '  float met = mix(0.38, (0.3 + 0.7 * rnd) * (1.0 - edge), sc);',
    '  vec3 H = normalize(L + V);',
    '  float nh = max(dot(n, H), 0.0), sp = (pow(nh, 90.0) + 0.12 * pow(nh, 16.0)) * (0.55 + 0.9 * cs);',
    '  c += mix(vec3(1.0, 0.97, 0.9), col * 1.25 + 0.15, met * 0.7) * sp * (0.45 + 1.1 * met + 0.6 * glint);',
    '  c += env(reflect(-V, n)) * (fr * 0.55 + met * 0.22) * mix(vec3(1.0), col * 1.2, met);',
    '  c *= 0.8 + 0.2 * smoothstep(-1.0, 0.3, n.y);', /* shade under the belly */
    /* mouth (opens when it nibbles) and nostrils */
    '  float mr = 0.016 + 0.03 * uMouth, md = length(vec2(vL.y + 0.012, vL.z * 1.1));',
    '  float mouth = step(0.455, vL.x) * (1.0 - smoothstep(mr - 0.004, mr + 0.004, md));',
    '  c = mix(c, vec3(0.75, 0.25, 0.08), step(0.455, vL.x) * (1.0 - smoothstep(mr + 0.002, mr + 0.012, md)) * 0.5);',
    '  c = mix(c, vec3(0.16, 0.02, 0.01), mouth * smoothstep(0.0, 0.3, uMouth + 0.15));',
    '  float nos = 1.0 - smoothstep(0.006, 0.011, length(vec2(vL.x - 0.445, vL.y - 0.06)));',
    '  c = mix(c, vec3(0.3, 0.06, 0.02), nos * step(0.02, abs(vL.z)) * 0.8);',
    '  return vec4(c, 1.0);',
    '}',
    'vec4 fin() {',
    '  vec3 N = normalize(vN); if (!gl_FrontFacing) N = -N;',
    '  vec3 V = normalize(vec3(0.0, 0.0, uD) - vW), L = normalize(LD);',
    '  float f = vUV.y, r = vUV.x, r2 = r * 2.0;',
    '  float l1 = 1.0 - smoothstep(0.03, 0.13, min(fract(r), 1.0 - fract(r)));',
    '  float l2 = (1.0 - smoothstep(0.03, 0.13, min(fract(r2), 1.0 - fract(r2)))) * smoothstep(0.45, 0.75, f);', /* the rays fork */
    '  float ray = max(l1, l2 * 0.25) * (1.0 - 0.55 * f);',
    '  vec3 col = mix(vec3(1.0, 0.5, 0.1), vec3(1.0, 0.72, 0.48), smoothstep(0.1, 0.95, f));',
    '  col = mix(col, vec3(0.95, 0.4, 0.07), ray * 0.18);',
    '  float frill = 0.9 + 0.045 * sin(r * 2.3) + 0.03 * sin(r * 7.1 + 1.3);',
    '  float a = mix(0.84, 0.46, smoothstep(0.0, 0.95, f)) * (1.0 - smoothstep(frill - 0.14, frill + 0.08, f));',
    '  a = clamp(a + ray * 0.04 * (1.0 - f), 0.0, 1.0);',
    '  float cs = caus(vW), ndl = abs(dot(N, L));',
    '  vec3 c = col * (mix(env(N), vec3(0.8, 0.78, 0.74), 0.35) * 0.5 + (0.55 + 0.4 * ndl) * (0.85 + 0.28 * cs));',
    '  c += vec3(1.0, 0.96, 0.88) * pow(max(dot(N, normalize(L + V)), 0.0), 40.0) * 0.3 * (1.0 - f);',
    '  return vec4(c * a, a);',
    '}',
    'vec4 eye() {',
    '  vec3 N = normalize(vN), V = normalize(vec3(0.0, 0.0, uD) - vW), L = normalize(LD);',
    '  vec3 d = normalize(vE), fwd = normalize(vec3(0.32 + uLook.x * 0.25, 0.08 + uLook.y * 0.25, sign(vL.z)));',
    '  float k = dot(d, fwd);',
    '  vec3 e1 = normalize(cross(fwd, vec3(0.0, 1.0, 0.0))), e2 = cross(e1, fwd), q = d - fwd * k;',
    '  float ang = atan(dot(q, e2), dot(q, e1));',
    '  vec3 ic = mix(vec3(0.5, 0.24, 0.04), vec3(1.0, 0.84, 0.42), smoothstep(0.6, 0.8, k)) * (0.86 + 0.14 * sin(ang * 23.0));',
    '  vec3 col = mix(vec3(0.86, 0.56, 0.3), ic, smoothstep(0.54, 0.6, k));',
    '  col = mix(col, vec3(0.012, 0.008, 0.008), smoothstep(0.83, 0.86, k));',
    '  float nv = max(dot(N, V), 0.0), fr = 0.05 + 0.95 * pow(1.0 - nv, 5.0);',
    '  vec3 c = col * (env(N) * 0.45 + 0.75 * max(dot(N, L), 0.0)) + env(reflect(-V, N)) * (0.1 + fr * 0.6);',
    '  c += vec3(1.0) * pow(max(dot(N, normalize(L + V)), 0.0), 240.0) * 2.2;', /* the wet glint on the cornea */
    '  return vec4(c, 1.0);',
    '}',
    'void main() { gl_FragColor = uMat < 0.5 ? body() : uMat < 1.5 ? fin() : eye(); }'].join('\n');

  function shader(gl, type, src) {
    var s = gl.createShader(type); gl.shaderSource(s, src); gl.compileShader(s);
    if (!gl.getShaderParameter(s, gl.COMPILE_STATUS)) { if (typeof console !== 'undefined') console.warn('fish3d shader:', gl.getShaderInfoLog(s)); return null; }
    return s;
  }

  /* tile = the tank's caustic tile (a 128 x 128 canvas), so the same light plays on the fish. null without WebGL. */
  K.create = function (tile) {
    var cv = document.createElement('canvas'), gl = null;
    try { gl = cv.getContext('webgl', { alpha: true, antialias: true, premultipliedAlpha: true, preserveDrawingBuffer: true }); } catch (e) { }
    if (!gl) return null;
    var vs = shader(gl, gl.VERTEX_SHADER, VS), fs = shader(gl, gl.FRAGMENT_SHADER, FS);
    if (!vs || !fs) return null;
    var pg = gl.createProgram(); gl.attachShader(pg, vs); gl.attachShader(pg, fs); gl.linkProgram(pg);
    if (!gl.getProgramParameter(pg, gl.LINK_STATUS)) { if (typeof console !== 'undefined') console.warn('fish3d link:', gl.getProgramInfoLog(pg)); return null; }
    gl.useProgram(pg);
    var A = {}, U = {};
    ['aPos', 'aNrm', 'aUV', 'aSpine', 'aFin', 'aFlex'].forEach(function (n) { A[n] = gl.getAttribLocation(pg, n); });
    ['uM', 'uL', 'uD', 'uF', 'uPh', 'uBend', 'uT', 'uFinAmp', 'uFold', 'uScull', 'uBreath', 'uGulp', 'uJaw', 'uLag', 'uMat', 'uMouth', 'uFishPos', 'uLook', 'uSc', 'uCaus'].forEach(function (n) { U[n] = gl.getUniformLocation(pg, n); });
    var mesh = function (m) {
      var vb = gl.createBuffer(), ib = gl.createBuffer();
      gl.bindBuffer(gl.ARRAY_BUFFER, vb); gl.bufferData(gl.ARRAY_BUFFER, new Float32Array(m.v), gl.STATIC_DRAW);
      gl.bindBuffer(gl.ELEMENT_ARRAY_BUFFER, ib); gl.bufferData(gl.ELEMENT_ARRAY_BUFFER, new Uint16Array(m.i), gl.STATIC_DRAW);
      return { vb: vb, ib: ib, n: m.i.length };
    };
    var body = mesh(K.body()), eyes = mesh(K.eyes()), fins = mesh(K.fins());
    var tex = gl.createTexture(); gl.activeTexture(gl.TEXTURE0); gl.bindTexture(gl.TEXTURE_2D, tex);
    gl.texImage2D(gl.TEXTURE_2D, 0, gl.RGBA, gl.RGBA, gl.UNSIGNED_BYTE, tile);
    gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_S, gl.REPEAT); gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_T, gl.REPEAT);
    gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MIN_FILTER, gl.LINEAR); gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MAG_FILTER, gl.LINEAR);
    gl.uniform1i(U.uCaus, 0);
    var draw = function (m, mat) {
      gl.bindBuffer(gl.ARRAY_BUFFER, m.vb); gl.bindBuffer(gl.ELEMENT_ARRAY_BUFFER, m.ib);
      var at = function (n, size, off) { if (A[n] < 0) return; gl.enableVertexAttribArray(A[n]); gl.vertexAttribPointer(A[n], size, gl.FLOAT, false, STRIDE * 4, off * 4); };
      at('aPos', 3, 0); at('aNrm', 3, 3); at('aUV', 2, 6); at('aSpine', 1, 8); at('aFin', 4, 9); at('aFlex', 3, 13);
      gl.uniform1f(U.uMat, mat); gl.drawElements(gl.TRIANGLES, m.n, gl.UNSIGNED_SHORT, 0);
    };
    var R = { canvas: cv, lost: false, t: null, yw: 0, pa: 0, wy: 0, wp: 0, ss: 1.4 }; /* ss: pixels per screen pixel (1 on a slow device) */
    cv.addEventListener('webglcontextlost', function (e) { R.lost = true; e.preventDefault(); }, false);
    /* draw the fish into the tank's 2D context c (in CSS pixels) at F; len = body length; look = where it looks (x along its
       heading, y down), nib = 0..1 how open its mouth is, s = the tank canvas's scale. false = could not (draw the flat fish). */
    R.draw = function (c, F, len, t, look, nib, s) {
      if (R.lost || gl.isContextLost()) return false;
      var px = Math.min(1100, Math.round(3.6 * len * s * R.ss)), sp = Math.sqrt(F.vx * F.vx + F.vy * F.vy), sn = Math.max(16, Math.min(32, len / 4.5));
      if (cv.width !== px) { cv.width = px; cv.height = px; }
      gl.viewport(0, 0, px, px); gl.depthMask(true); gl.clearColor(0, 0, 0, 0); gl.clear(gl.COLOR_BUFFER_BIT | gl.DEPTH_BUFFER_BIT); /* depth writes on, or the clear skips the depth */
      var yw = K.yaw(F.face, 1 - sp / (len * 1.5)), pa = -F.pitch, dt = R.t === null ? 0 : t - R.t, lag = K.lag(0, 0);
      /* how fast it is turning and tilting (smoothed): the fins trail behind */
      if (dt > 0 && dt < 0.2) { var k = Math.min(1, dt * 10); R.wy += ((yw - R.yw) / dt - R.wy) * k; R.wp += ((pa - R.pa) / dt - R.wp) * k; }
      else if (dt) { R.wy = 0; R.wp = 0; }
      R.t = t; R.yw = yw; R.pa = pa; lag = K.lag(R.wy, R.wp);
      gl.uniformMatrix3fv(U.uM, false, new Float32Array(K.mat(yw, pa)));
      gl.uniform1f(U.uL, len); gl.uniform1f(U.uD, len * 6); gl.uniform1f(U.uF, 6 / 1.8); gl.uniform1f(U.uPh, F.phase); gl.uniform1f(U.uBend, 0.085 * F.amp);
      var fold = Math.max(-0.45, Math.min(1, F.fold || 0));
      gl.uniform1f(U.uT, t); gl.uniform1f(U.uFinAmp, 0.05 * (1 - 0.4 * Math.max(0, fold))); gl.uniform1f(U.uMouth, nib);
      gl.uniform1f(U.uFold, fold); gl.uniform1f(U.uScull, Math.max(0, Math.min(1, 1 - sp / (len * 0.8)))); gl.uniform1f(U.uBreath, 1);
      gl.uniform1f(U.uGulp, Math.sin(Math.PI * Math.max(0, Math.min(1, 1 - (F.gulp || 0) / 0.6)))); gl.uniform1f(U.uJaw, nib);
      gl.uniform2f(U.uLag, lag[0], lag[1]);
      gl.uniform2f(U.uFishPos, F.x, F.y); gl.uniform2f(U.uLook, look.x, -look.y); gl.uniform2f(U.uSc, sn, 2 * Math.round(sn * 0.7));
      gl.enable(gl.DEPTH_TEST); gl.depthFunc(gl.LEQUAL); gl.disable(gl.BLEND); gl.disable(gl.CULL_FACE);
      draw(body, 0); draw(eyes, 2);
      gl.enable(gl.BLEND); gl.blendFunc(gl.ONE, gl.ONE_MINUS_SRC_ALPHA); gl.depthMask(false);
      draw(fins, 1);
      c.drawImage(cv, F.x - 1.8 * len, F.y - 1.8 * len, 3.6 * len, 3.6 * len); /* a square 1.8 body lengths each way (the tail at full stretch fits) */
      return true;
    };
    /* give the graphics memory back once signed in */
    R.dispose = function () { var x = gl.getExtension('WEBGL_lose_context'); R.lost = true; if (x) x.loseContext(); };
    return R;
  };
  return K;
})();
if (typeof module !== 'undefined' && module.exports) module.exports = FISH3D;
