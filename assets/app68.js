/* Sign-in background: a fish tank with one goldfish that swims after the mouse pointer (a finger on phones).
   Owner's request (2026-12-03): "fish tank, animated, only one gold fish which follows the mouse pointer" (it replaced the forest).
   Owner's next request: "ultra realistic 3D fish": the goldfish is drawn in 3D by FISH3D (app69.js, WebGL); the flat goldfish
   below is kept for browsers without WebGL. The tank is canvas 2D, nothing to download. Water, back plants, sand, pebbles,
   driftwood and rocks are drawn once into a layer; light shafts, moving caustics, swaying plants, bubbles, specks, the water
   surface and the fish are drawn every frame. The fish keeps its mouth
   on the pointer, slows down as it arrives, turns round only when the pointer stays behind it, nibbles at it, and wanders the tank
   when the pointer is still or gone, keeping out from behind the sign-in card.
   Then (owner said yes to "movement improvements and click-to-feed"): it swims in bursts and glides, folds its fins when fast and
   fans them when it brakes, breathes (mouth and gill covers) and looks about; a click or tap on the water drops food flakes that
   sink and settle on the sand, and the fish hurries over and eats them; a fast flick of the pointer close by startles it.
   Pure parts (K.step, K.box, K.spot, K.len, K.scale, K.rng, K.near, K.flee, K.pinch, K.sink, K.nearest) are tested in
   tests/tank.test.js.
   It stops once the canvas leaves the page (signed in) and shows one still picture when the device asks for less motion. */
var LGT = (function () {
  'use strict';
  var K = {}, TAU = Math.PI * 2;
  var clamp = function (v, a, b) { return v < a ? a : v > b ? b : v; };
  var lerp = function (p, q, k) { return [p[0] + (q[0] - p[0]) * k, p[1] + (q[1] - p[1]) * k]; };

  /* a seeded random number generator (mulberry32): the same tank every time */
  K.rng = function (seed) { var a = seed >>> 0; return function () { a = (a + 0x6D2B79F5) >>> 0; var t = a; t = Math.imul(t ^ (t >>> 15), t | 1); t ^= t + Math.imul(t ^ (t >>> 7), t | 61); return ((t ^ (t >>> 14)) >>> 0) / 4294967296; }; };
  /* the canvas scale: up to 1.25 x the screen's pixels, and at most about 2.1 million canvas pixels */
  K.scale = function (w, h, dpr) { return Math.max(0.5, Math.min(dpr || 1, 1.25, Math.sqrt(2.1e6 / Math.max(1, w * h)))); };
  /* the fish's body length, nose to the root of the tail (the tail adds about four fifths more) */
  K.len = function (w, h) { return Math.round(clamp(Math.min(w, h) * 0.17, 80, 170)); };
  /* the water: surface at 4.5 % of the height, sand from about 82 % */
  K.geo = function (w, h) { return { surf: h * 0.045, floor: h * 0.82 }; };
  /* where the fish's centre may go: inside the glass, under the surface, above the sand */
  K.box = function (w, h, L) { var g = K.geo(w, h), x0 = L * 1.05, y0 = g.surf + L * 0.58; return { x0: x0, x1: Math.max(x0, w - L * 1.05), y0: y0, y1: Math.max(y0, g.floor - L * 0.5) }; };
  /* a spot to wander to (where its mouth should go): anywhere in the box, but not where the fish would hide behind `avoid`
     (the sign-in card, {x0, y0, x1, y1} in canvas units); after 40 tries any spot will do. rnd = a random function. */
  K.spot = function (box, L, avoid, rnd) {
    var p, i;
    for (i = 0; i < 40; i++) {
      p = { x: box.x0 + rnd() * (box.x1 - box.x0), y: box.y0 + rnd() * (box.y1 - box.y0) };
      if (!avoid || p.x + L * 1.2 < avoid.x0 || p.x - L * 1.2 > avoid.x1 || p.y + L * 0.5 < avoid.y0 || p.y - L * 0.5 > avoid.y1) return p;
    }
    return p;
  };
  K.fish = function (x, y) { return { x: x, y: y, vx: 0, vy: 0, dir: 1, face: 1, flip: 0, pitch: 0, phase: 0, amp: 0.35, glide: 0, bt: 0, fold: 0, depth: 0, gulp: 0 }; };

  /* one step of swimming. f = the fish (moved in place); aim = where its mouth wants to be; dt in seconds; L = body length;
     boost = how much faster than usual (1 = normal, 1.25 after food, 2.4 startled, at most 2.5; down to 0.4 when it potters about),
     with a quicker (or gentler) start. face0 = turn its nose towards you (at the glass): it then steers its centre, not its mouth.
     Steers with limited acceleration to a top speed of 2.4 body lengths a second (times boost), slowing inside about two lengths
     (arrives without overshooting); backs up only slowly; turns round when the aim has stayed more than 0.3 L behind it for
     0.16 s (no flicker), the turn itself (face -1..1) taking about half a second; tilts its nose up or down with the climb.
     On a long run it swims like a real fish, in bursts and glides: about 0.75 s of strong tail beats, then about half a second
     coasting with its tail still and its fins folded. Its fins fold back when it is fast and fan out when it brakes (fold
     -0.45..1, for the 3D fish). When the aim is below or above where it may go (food on the sand, a flake on the surface), it
     tips its nose down or up to reach it. */
  K.step = function (f, aim, dt, L, box, boost, face0) {
    dt = clamp(+dt || 0, 0, 0.05); boost = boost > 0 ? clamp(boost, 0.4, 2.5) : 1;
    var tx = clamp(face0 ? aim.x : aim.x - f.dir * 0.48 * L, box.x0, box.x1), ty = clamp(aim.y, box.y0, box.y1);
    var dx = tx - f.x, dy = ty - f.y, d = Math.sqrt(dx * dx + dy * dy), top = L * 2.4 * boost, sp0 = Math.sqrt(f.vx * f.vx + f.vy * f.vy);
    f.bt += dt;
    if (!(d > L * 2 && sp0 > L * 0.9 && boost === 1)) { f.glide = 0; f.bt = 0; } /* bursts and glides only on a long, steady run */
    else if (f.glide ? f.bt > 0.5 : f.bt > 0.75) { f.glide = 1 - f.glide; f.bt = 0; }
    var want = d > 0.5 ? (f.glide ? sp0 * 0.55 : top * Math.min(1, d / (L * 1.8))) : 0;
    var wx = d > 0.5 ? dx / d * want : 0, wy = d > 0.5 ? dy / d * want * 0.85 : 0;
    if (wx * f.dir < -0.6 * L) wx = -0.6 * L * f.dir; /* tail first only slowly */
    var ax = wx - f.vx, ay = wy - f.vy, a = Math.sqrt(ax * ax + ay * ay), lim = (f.glide ? L * 1.2 : L * 3.6 * boost * boost) * dt;
    if (a > lim) { ax *= lim / a; ay *= lim / a; }
    f.vx += ax; f.vy += ay;
    /* keep to the box; one already outside it (it fed by the glass or on the sand) is not snapped back, it swims back in */
    f.x = clamp(f.x + f.vx * dt, Math.min(f.x, box.x0 - L * 0.2), Math.max(f.x, box.x1 + L * 0.2));
    f.y = clamp(f.y + f.vy * dt, Math.min(f.y, box.y0 - L * 0.2), Math.max(f.y, box.y1 + L * 0.2));
    if ((aim.x - f.x) * f.dir < -0.3 * L) { f.flip += dt; if (f.flip > (boost > 1.5 ? 0.03 : 0.16)) { f.dir = -f.dir; f.flip = 0; } } else f.flip = 0;
    f.face += clamp((face0 ? 0 : f.dir) - f.face, -dt * 4.4 * Math.max(1, boost), dt * 4.4 * Math.max(1, boost));
    var sp = Math.sqrt(f.vx * f.vx + f.vy * f.vy), brake = dt > 0 ? (sp0 - sp) / dt / L : 0;
    var dip = Math.abs(aim.x - f.x) < L * 1.2 ? clamp((aim.y - box.y1) / L * 1.6, 0, 0.6) - clamp((box.y0 - aim.y) / L * 1.6, 0, 0.65) : 0; /* nose down to the sand, up to the surface */
    f.pitch += (clamp(clamp(Math.atan2(f.vy, Math.abs(f.vx) + L * 0.6), -0.55, 0.55) + dip, -0.7, 0.7) - f.pitch) * Math.min(1, dt * 5);
    var amp = f.glide ? 0.1 : Math.min(0.95, 0.35 + sp / L * 0.26 + (boost - 1) * 0.3); /* how far the tail swings */
    f.amp += (amp - f.amp) * Math.min(1, dt * (f.glide ? 5 : 3));
    f.phase += dt * (f.glide ? 1.5 : 5 + sp / L * 4); /* tail beats: slow while hovering, faster when it hurries, still in a glide */
    var bk = f.glide ? 0 : clamp(brake / 2, 0, 1), fold = clamp((sp / L - 0.5) / 1.6, 0, 1) * (f.glide ? 1 : 0.85) * (1 - bk) - 0.45 * bk; /* braking: spread */
    f.fold += (fold - f.fold) * Math.min(1, dt * 4);
    return f;
  };

  /* is the fish's centre within R of the pointer's path from a to b? (a fast flick past it startles it) */
  K.near = function (F, a, b, R) {
    var vx = b.x - a.x, vy = b.y - a.y, l = vx * vx + vy * vy, k = l ? clamp(((F.x - a.x) * vx + (F.y - a.y) * vy) / l, 0, 1) : 0;
    var x = a.x + vx * k - F.x, y = a.y + vy * k - F.y;
    return x * x + y * y < R * R;
  };
  /* where to dash when startled by the pointer at p: about three body lengths away from it, inside the box; when a wall is in
     the way, the direction (straight away, or up to 100 degrees off it) that leaves the most room */
  K.flee = function (F, p, box, L) {
    var dx = F.x - p.x, dy = F.y - p.y, d = Math.sqrt(dx * dx + dy * dy), best = null, bd = -1;
    if (d < 1) { dx = 1; dy = 0; d = 1; }
    var a0 = Math.atan2(dy, dx);
    [0, 0.6, -0.6, 1.2, -1.2, 1.75, -1.75].forEach(function (o) {
      var x = clamp(F.x + Math.cos(a0 + o) * L * 3, box.x0, box.x1), y = clamp(F.y + Math.sin(a0 + o) * L * 3 * 0.7, box.y0, box.y1);
      var r = Math.sqrt((x - F.x) * (x - F.x) + (y - F.y) * (y - F.y)) * (1 - Math.abs(o) * 0.08); /* rather straight away */
      if (r > bd) { bd = r; best = { x: x, y: y }; }
    });
    return best;
  };

  /* food: a pinch of four flakes dropped onto the water surface (surf) above where the water was clicked or tapped. They land
     within a moment of each other, float a while and then sink one by one. */
  K.pinch = function (x, surf, L, rnd) {
    var out = [], i, j;
    for (i = 0; i < 4; i++) {
      var pts = [], n = 5 + Math.floor(rnd() * 2);
      for (j = 0; j < n; j++) { var a = j / n * TAU + rnd() * 0.5, r = 0.6 + rnd() * 0.45; pts.push([Math.cos(a) * r, Math.sin(a) * r]); }
      out.push({ x: x + (rnd() - 0.5) * L * 0.7, y: surf, vy: 0, r: L * (0.045 + rnd() * 0.025), rot: rnd() * TAU, spin: (rnd() - 0.5) * 4, tilt: 0.75, ph: rnd() * TAU,
        col: i % 3, pts: pts, rest: 0, life: 1, age: 0, land: rnd() * 0.18, float: 0.5 + i * 0.55 + rnd() * 0.7, wet: 0, plop: 0, eat: -1 });
    }
    return out;
  };
  /* a flake lying on something (the surface, the ground) settles flat: seen edge-on, lengthways */
  var flat = function (p, dt) { var k = Math.min(1, dt * 4); p.tilt += (0.75 - p.tilt) * k; p.rot += (Math.round(p.rot / Math.PI) * Math.PI - p.rot) * k; };
  /* a flake: lands on the surface (plop = 1 for one step: a ripple), floats there bobbing, then sinks slowly (v px a second),
     rocking and turning over; on the ground (ground(x): the sand or the top of a rock) it lies 6 s, then fades. false = gone. */
  K.sink = function (p, dt, t, ground, v, surf) {
    dt = clamp(+dt || 0, 0, 0.1); p.age += dt; p.plop = 0;
    if (p.age < p.land) return true;
    if (!p.wet) { p.wet = 1; p.plop = 1; }
    if (p.float > 0) { /* on the surface, flat, bobbing with the water */
      p.float -= dt; p.y = surf + K.wave(p.x, t) + p.r * 0.25 + Math.sin(t * 2.2 + p.ph) * p.r * 0.1;
      p.x += Math.sin(t * 0.6 + p.ph) * p.r * 0.6 * dt; flat(p, dt); return true;
    }
    var floor = ground(p.x) - p.r * 0.4;
    if (p.y < floor) {
      p.vy += (v - p.vy) * Math.min(1, dt * 1.5); p.y = Math.min(floor, p.y + p.vy * dt);
      p.x += Math.sin(t * 1.7 + p.ph) * p.r * 2.2 * dt; p.rot += p.spin * dt; p.tilt = Math.sin(t * 1.3 + p.ph) * 0.5;
    } else { p.rest += dt; flat(p, dt); if (p.rest > 6) p.life -= dt / 1.5; }
    return p.life > 0;
  };
  /* how far the water surface is lifted or lowered at x, time t (px) */
  K.wave = function (x, t) { return Math.sin(x * 0.018 + t * 1.6) * 1.6 + Math.sin(x * 0.0055 - t * 0.9) * 2.4; };
  /* the top of a rock (o.poly: its outline's top, left to right) or of the moss ball (o.ball: centre x, y and radius r) at x;
     null where x is not over it */
  K.top = function (o, x) {
    if (o.ball) { var dx = x - o.x; return Math.abs(dx) < o.r ? o.y - Math.sqrt(o.r * o.r - dx * dx) : null; }
    var P = o.poly, i;
    if (x <= P[0][0] || x >= P[P.length - 1][0]) return null;
    for (i = 1; i < P.length; i++) if (x <= P[i][0]) { var a = P[i - 1], b = P[i], k = b[0] > a[0] ? (x - a[0]) / (b[0] - a[0]) : 0; return a[1] + (b[1] - a[1]) * k; }
    return null;
  };
  /* the ground at x: the sand, or the top of a rock or the moss ball where one stands */
  K.ground = function (sandY, objs) {
    return function (x) { var y = sandY(x), i, q; for (i = 0; i < objs.length; i++) { q = K.top(objs[i], x); if (q !== null && q < y) y = q; } return y; };
  };
  /* the flake nearest the fish's mouth (mx, my), or null */
  K.nearest = function (food, mx, my) {
    var best = null, bd = Infinity;
    food.forEach(function (p) { var d = (p.x - mx) * (p.x - mx) + (p.y - my) * (p.y - my); if (p.life > 0.3 && p.wet !== 0 && !(p.eat >= 0) && d < bd) { bd = d; best = p; } });
    return best;
  };

  /* a plant the fish swims through gives way: b = a plant ({x, y: its foot, h: its height}, given push, pv, sf as it goes),
     F = the fish (null: none near), L = body length. It is pushed aside where the fish touches it (sf = that height, 0..1 up
     the plant), dragged a little along with it, and springs back with a wobble. push is the shift at that height over h. */
  K.bend = function (b, F, L, dt) {
    dt = clamp(+dt || 0, 0, 0.05); var tgt = 0;
    if (b.pv === undefined) { b.push = 0; b.pv = 0; b.sf = 0.5; }
    if (F && F.y < b.y && F.y > b.y - b.h - L * 0.25) {
      var s = clamp((b.y - F.y) / b.h, 0, 1), dx = b.x - F.x, reach = L * (0.2 + 0.4 * Math.abs(F.face));
      if (Math.abs(dx) < reach) { tgt = ((dx < 0 ? -1 : 1) * (reach - Math.abs(dx)) * 0.9 + F.vx * 0.12) / b.h; b.sf += (s - b.sf) * Math.min(1, dt * 6); }
    }
    b.pv += ((clamp(tgt, -0.35, 0.35) - b.push) * 40 - b.pv * 6) * dt; b.push = clamp(b.push + b.pv * dt, -0.4, 0.4);
    return b;
  };

  /* what the fish does next when nobody is at the computer (never the same thing twice in a row): drift to a spot, poke about
     in the sand, slip between the plants, come up to the glass and look at you (only the 3D fish), rise for a gulp of air, rest */
  K.ACTS = { wander: 3, forage: 2, plants: 1.6, glass: 1.2, air: 1, rest: 1.2 };
  K.pick = function (rnd, last, has3d) {
    var all = 0, k, r;
    for (k in K.ACTS) if (k !== last && (has3d || k !== 'glass')) all += K.ACTS[k];
    r = rnd() * all;
    for (k in K.ACTS) if (k !== last && (has3d || k !== 'glass')) { r -= K.ACTS[k]; if (r < 0) return k; }
    return 'wander';
  };

  /* keeps an eye on the frame rate: g = {n, slow, level, cool}, gap = ms since the last frame, want = the gap aimed for.
     When most of 90 frames come late, the level goes up one (1: a coarser 3D fish, 2: a coarser tank, 3: the flat fish), then
     waits 3 s before judging again. A long pause (a hidden tab, a busy moment) is not counted. Returns the level (0..3). */
  K.gov = function (g, gap, want) {
    if (!(gap > 0) || gap > 250) return g.level;
    if (g.cool > 0) { g.cool -= gap; return g.level; }
    g.n++; if (gap > want * 1.5 + 4) g.slow++;
    if (g.n >= 90) { if (g.slow > g.n * 0.6 && g.level < 3) { g.level++; g.cool = 3000; } g.n = 0; g.slow = 0; }
    return g.level;
  };

  var mk = function (w, h) { var c = document.createElement('canvas'); c.width = Math.max(1, Math.ceil(w)); c.height = Math.max(1, Math.ceil(h)); return c; };

  /* ---------- sprites ---------- */
  /* a seamless caustic tile: bright lines where two cells of a wrapped Voronoi pattern meet */
  function causticTile(n, R) {
    var c = mk(n, n), g = c.getContext('2d'), img = g.createImageData(n, n), d = img.data, P = [], i, x, y, k;
    for (i = 0; i < 28; i++) P.push([R() * n, R() * n]);
    for (y = 0; y < n; y++) for (x = 0; x < n; x++) {
      var f1 = 1e9, f2 = 1e9;
      for (k = 0; k < P.length; k++) {
        var dx = Math.abs(x - P[k][0]), dy = Math.abs(y - P[k][1]);
        if (dx > n / 2) dx = n - dx; if (dy > n / 2) dy = n - dy;
        var q = dx * dx + dy * dy;
        if (q < f1) { f2 = f1; f1 = q; } else if (q < f2) f2 = q;
      }
      var v = Math.exp(-(Math.sqrt(f2) - Math.sqrt(f1)) / 1.1);
      i = (y * n + x) * 4; d[i] = 236; d[i + 1] = 255; d[i + 2] = 250; d[i + 3] = Math.round(255 * v * v);
    }
    g.putImageData(img, 0, 0); return c;
  }
  function beamSprite() {
    var c = mk(64, 256), g = c.getContext('2d'), h = g.createLinearGradient(0, 0, 64, 0), v = g.createLinearGradient(0, 0, 0, 256);
    h.addColorStop(0, 'rgba(255,255,255,0)'); h.addColorStop(0.5, 'rgba(255,255,255,1)'); h.addColorStop(1, 'rgba(255,255,255,0)');
    g.fillStyle = h; g.fillRect(0, 0, 64, 256);
    v.addColorStop(0, 'rgba(0,0,0,1)'); v.addColorStop(0.5, 'rgba(0,0,0,.45)'); v.addColorStop(1, 'rgba(0,0,0,0)');
    g.globalCompositeOperation = 'destination-in'; g.fillStyle = v; g.fillRect(0, 0, 64, 256); return c;
  }
  function bubbleSprite() {
    var n = 64, c = mk(n, n), g = c.getContext('2d'), r = n / 2 - 1, rg = g.createRadialGradient(n / 2, n / 2, r * 0.2, n / 2, n / 2, r);
    rg.addColorStop(0, 'rgba(255,255,255,.04)'); rg.addColorStop(0.72, 'rgba(220,250,255,.1)'); rg.addColorStop(0.92, 'rgba(245,255,255,.6)'); rg.addColorStop(1, 'rgba(255,255,255,0)');
    g.fillStyle = rg; g.beginPath(); g.arc(n / 2, n / 2, r, 0, TAU); g.fill();
    g.fillStyle = 'rgba(255,255,255,.9)'; g.beginPath(); g.ellipse(n * 0.37, n * 0.33, r * 0.22, r * 0.12, -0.7, 0, TAU); g.fill();
    g.fillStyle = 'rgba(255,255,255,.4)'; g.beginPath(); g.arc(n * 0.64, n * 0.68, r * 0.08, 0, TAU); g.fill();
    return c;
  }
  function softSprite(rgb, a) {
    var n = 64, c = mk(n, n), g = c.getContext('2d'), rg = g.createRadialGradient(n / 2, n / 2, 0, n / 2, n / 2, n / 2);
    rg.addColorStop(0, 'rgba(' + rgb + ',' + a + ')'); rg.addColorStop(1, 'rgba(' + rgb + ',0)');
    g.fillStyle = rg; g.fillRect(0, 0, n, n); return c;
  }

  /* ---------- the tank, built once per size ---------- */
  function sandFn(W, H, R) {
    var a = R() * TAU, b = R() * TAU, c = R() * TAU, base = K.geo(W, H).floor;
    return function (x) { var u = x / W; return base + Math.sin(u * TAU * 1.1 + a) * H * 0.012 + Math.sin(u * TAU * 2.7 + b) * H * 0.006 + Math.sin(u * TAU * 6.3 + c) * H * 0.0025; };
  }
  function build(S) {
    var W = S.w, H = S.h, R = K.rng(20261203), L = {}, i, x, m = Math.min(W, H);
    L.len = K.len(W, H); L.box = K.box(W, H, L.len); L.surf = K.geo(W, H).surf; L.sandY = sandFn(W, H, R);
    L.base = mk(W * S.s, H * S.s);
    /* plants that sway: ribbons (Vallisneria) behind and in front of the fish, a sword plant, hair grass */
    var rib = function (x, h, w, col) { return { x: x, y: L.sandY(x) + H * 0.006, h: h, w: w, col: col, ph: R() * TAU, sp: 0.6 + R() * 0.6, sw: 0.05 + R() * 0.08, lean: (R() - 0.5) * 0.2, tw: R() * TAU }; };
    var back = ['#24684a', '#2f7a50', '#1f5c44', '#38855a', '#2a7049'];
    L.back = []; L.front = []; L.grass = [];
    for (i = 0; i < 16; i++) L.back.push(rib(W * (0.005 + R() * 0.17), H * (0.3 + R() * 0.42), Math.max(4, m * (0.011 + R() * 0.009)), back[i % 5]));
    for (i = 0; i < 12; i++) L.back.push(rib(W * (0.84 + R() * 0.16), H * (0.28 + R() * 0.4), Math.max(4, m * (0.011 + R() * 0.009)), back[(i + 2) % 5]));
    for (i = 0; i < 6; i++) L.back.push(rib(W * (0.48 + R() * 0.3), H * (0.1 + R() * 0.12), Math.max(3, m * (0.009 + R() * 0.006)), '#3d8f58'));
    L.back.sort(function (a, b) { return b.h - a.h; });
    var touchy = function (b) { b.touch = (b.ph * 7) % 1 < 0.65; }; /* about two plants in three are where the fish swims */
    for (i = 0; i < 5; i++) L.front.push(rib(W * R() * 0.07, H * (0.38 + R() * 0.34), Math.max(5, m * (0.017 + R() * 0.008)), i % 2 ? '#3f9a54' : '#4caf5f'));
    for (i = 0; i < 4; i++) L.front.push(rib(W * (0.94 + R() * 0.06), H * (0.32 + R() * 0.3), Math.max(5, m * (0.016 + R() * 0.008)), i % 2 ? '#43a058' : '#52b263'));
    L.back.forEach(touchy); L.front.forEach(touchy);
    for (i = 0; i < 80; i++) { x = W * (0.16 + R() * 0.7); L.grass.push({ x: x, y: L.sandY(x) + 2, h: H * (0.02 + R() * 0.045), ph: R() * TAU, lean: (R() - 0.5) * 6, c: i % 2 }); }
    x = W * 0.33; L.sword = { x: x, y: L.sandY(x) + 3, leaves: [] };
    for (i = 0; i < 9; i++) { var ln = H * (0.09 + R() * 0.1) * (1 - Math.abs(i - 4) * 0.08); L.sword.leaves.push({ ang: -1.05 + i * 0.26 + (R() - 0.5) * 0.12, len: ln, wid: ln * (0.15 + R() * 0.05), ph: R() * TAU, col: ['#3f9254', '#4aa05c', '#357f4b'][i % 3] }); }
    /* specks in the water: far ones behind the fish, a few near, soft ones in front */
    L.specks = []; for (i = 0; i < 55; i++) L.specks.push({ x: R() * W, y: R() * H * 0.8, r: 0.5 + R() * 1.3, ph: R() * TAU });
    L.bokeh = []; for (i = 0; i < 7; i++) L.bokeh.push({ x: R() * W, y: H * (0.1 + R() * 0.7), r: m * (0.008 + R() * 0.014), a: 0.1 + R() * 0.12, ph: R() * TAU });
    /* light shafts from the lamp */
    L.beams = []; for (i = 0; i < 6; i++) L.beams.push({ x: W * (0.08 + i * 0.16 + R() * 0.05), w: W * (0.05 + R() * 0.07), len: H * (0.85 + R() * 0.2), a: -0.2 - R() * 0.08, al: 0.05 + R() * 0.07, sp: 0.2 + R() * 0.3, ph: R() * TAU });
    /* bubbles: the air stone on the right, and now and then a few from the fish */
    L.stone = { x: W * 0.965, y: L.sandY(W * 0.965) - m * 0.008 }; L.bub = []; L.spawn = 0;
    L.beam = beamSprite(); L.bubS = bubbleSprite(); L.shadowS = softSprite('5,40,45', 0.9); L.bokehS = softSprite('235,255,250', 0.9);
    /* caustics: a half-size canvas, two drifting copies of one tile, kept to the sand and (faintly) the back glass */
    L.tile = causticTile(128, R); L.cc = mk(W * S.s / 2, H * S.s / 2); L.cg = L.cc.getContext('2d'); L.pat = L.cg.createPattern(L.tile, 'repeat');
    var ff = clamp(K.geo(W, H).floor / H, 0.5, 0.95), cm = L.cg.createLinearGradient(0, 0, 0, L.cc.height);
    cm.addColorStop(0, 'rgba(0,0,0,.14)'); cm.addColorStop(0.45, 'rgba(0,0,0,.04)'); cm.addColorStop(ff - 0.05, 'rgba(0,0,0,.12)'); cm.addColorStop(ff, 'rgba(0,0,0,.85)'); cm.addColorStop(1, 'rgba(0,0,0,.5)');
    L.cmask = cm;
    /* gradients used every frame (made once on the screen's context, which always draws in the same units) */
    var c = S.ctx; c.setTransform(S.s, 0, 0, S.s, 0, 0);
    L.airG = c.createLinearGradient(0, 0, 0, L.surf); L.airG.addColorStop(0, 'rgba(236,250,250,.9)'); L.airG.addColorStop(1, 'rgba(205,242,245,.55)');
    L.sheen = c.createLinearGradient(0, L.surf, 0, L.surf + H * 0.06); L.sheen.addColorStop(0, 'rgba(255,255,255,.22)'); L.sheen.addColorStop(1, 'rgba(255,255,255,0)');
    L.vig = c.createRadialGradient(W * 0.45, H * 0.45, m * 0.3, W * 0.45, H * 0.45, Math.sqrt(W * W + H * H) * 0.62); L.vig.addColorStop(0, 'rgba(0,25,35,0)'); L.vig.addColorStop(1, 'rgba(0,22,32,.42)');
    L.edgeL = c.createLinearGradient(0, 0, W * 0.025, 0); L.edgeL.addColorStop(0, 'rgba(160,235,215,.28)'); L.edgeL.addColorStop(1, 'rgba(160,235,215,0)');
    L.edgeR = c.createLinearGradient(W, 0, W * 0.975, 0); L.edgeR.addColorStop(0, 'rgba(160,235,215,.28)'); L.edgeR.addColorStop(1, 'rgba(160,235,215,0)');
    L.glare = new Path2D(); L.glare.moveTo(W * 0.04, 0); L.glare.lineTo(W * 0.2, 0); L.glare.lineTo(-W * 0.02, H * 0.62); L.glare.lineTo(-W * 0.18, H * 0.62); L.glare.closePath();
    L.glareG = c.createLinearGradient(0, 0, 0, H * 0.62); L.glareG.addColorStop(0, 'rgba(255,255,255,.09)'); L.glareG.addColorStop(1, 'rgba(255,255,255,0)');
    L.objs = []; drawBase(S, L, R); L.ground = K.ground(L.sandY, L.objs);
    return L;
  }

  /* water, far plants on the back glass, sand, grains, driftwood, rocks, a moss ball, the air stone and pebbles */
  function drawBase(S, L, R) {
    var W = S.w, H = S.h, c = L.base.getContext('2d'), sy = L.sandY, m = Math.min(W, H), i, x, y, g;
    c.setTransform(S.s, 0, 0, S.s, 0, 0);
    g = c.createLinearGradient(0, 0, 0, H);
    g.addColorStop(0, '#93e0e4'); g.addColorStop(0.16, '#5ec4cf'); g.addColorStop(0.5, '#2b97ad'); g.addColorStop(0.8, '#176e86'); g.addColorStop(1, '#105469');
    c.fillStyle = g; c.fillRect(0, 0, W, H);
    g = c.createRadialGradient(W * 0.4, -H * 0.15, 0, W * 0.4, -H * 0.15, H * 1.05);
    g.addColorStop(0, 'rgba(235,255,250,.55)'); g.addColorStop(0.5, 'rgba(200,250,245,.12)'); g.addColorStop(1, 'rgba(200,250,245,0)');
    c.fillStyle = g; c.fillRect(0, 0, W, H);
    /* far plants, soft and blue with depth */
    var soft = typeof c.filter === 'string'; if (soft) c.filter = 'blur(' + Math.max(2, H * 0.006).toFixed(1) + 'px)';
    for (i = 0; i < 50; i++) {
      x = R() * W; var hh = H * (0.1 + R() * 0.3), ww = Math.max(3, m * 0.012), lean = (R() - 0.5) * hh * 0.5, by = sy(x) + 2;
      c.fillStyle = 'rgba(14,' + (88 + Math.round(R() * 20)) + ',96,' + (0.22 + R() * 0.25).toFixed(2) + ')';
      c.beginPath(); c.moveTo(x - ww / 2, by); c.quadraticCurveTo(x + lean * 0.3 - ww / 2, by - hh * 0.6, x + lean, by - hh); c.quadraticCurveTo(x + lean * 0.3 + ww / 2, by - hh * 0.6, x + ww / 2, by); c.fill();
    }
    if (soft) c.filter = 'none';
    g = c.createLinearGradient(0, H * 0.55, 0, H * 0.84); g.addColorStop(0, 'rgba(40,140,150,0)'); g.addColorStop(1, 'rgba(70,160,158,.3)');
    c.fillStyle = g; c.fillRect(0, H * 0.55, W, H * 0.3);
    /* sand */
    c.beginPath(); c.moveTo(0, H); for (x = 0; x <= W + 8; x += 8) c.lineTo(x, sy(x)); c.lineTo(W + 8, H); c.closePath();
    g = c.createLinearGradient(0, H * 0.79, 0, H); g.addColorStop(0, '#e9d7ad'); g.addColorStop(0.35, '#d5bb89'); g.addColorStop(1, '#a88a5b');
    c.fillStyle = g; c.fill();
    c.beginPath(); for (x = 0; x <= W + 8; x += 8) { y = sy(x); if (x) c.lineTo(x, y); else c.moveTo(x, y); }
    c.strokeStyle = 'rgba(255,250,230,.6)'; c.lineWidth = 1.5; c.stroke();
    for (i = 0; i < W * 1.4; i++) { x = R() * W; y = sy(x) + R() * (H - sy(x)); c.fillStyle = R() < 0.5 ? 'rgba(120,92,55,.28)' : 'rgba(255,250,235,.38)'; c.fillRect(x, y, 1.2, 1.2); }
    driftwood(c, W, H, sy);
    L.objs.push({ poly: rock(c, W * 0.2, sy(W * 0.2), m * 0.07, m * 0.045, R) });
    L.objs.push({ poly: rock(c, W * 0.75, sy(W * 0.75), m * 0.085, m * 0.05, R) });
    L.objs.push({ poly: rock(c, W * 0.47, sy(W * 0.47), m * 0.035, m * 0.022, R) });
    mossBall(c, W * 0.55, sy(W * 0.55), m * 0.028, R); L.objs.push({ ball: 1, x: W * 0.55, y: sy(W * 0.55) - m * 0.028 * 0.7, r: m * 0.028 });
    /* the air stone and its tube */
    var st = L.stone, sr = m * 0.016;
    c.strokeStyle = 'rgba(235,255,255,.28)'; c.lineWidth = Math.max(2, m * 0.004);
    c.beginPath(); c.moveTo(st.x, st.y - sr * 0.6); c.bezierCurveTo(st.x + sr * 2, st.y - sr * 3, W * 0.985, st.y - H * 0.1, W * 0.985, 0); c.stroke();
    g = c.createLinearGradient(0, st.y - sr, 0, st.y + sr); g.addColorStop(0, '#9fb0b5'); g.addColorStop(1, '#55666d');
    c.fillStyle = g; c.beginPath(); c.ellipse(st.x, st.y, sr * 1.4, sr * 0.75, 0, 0, TAU); c.fill();
    /* pebbles, the near ones bigger, drawn back to front */
    var cols = ['#8d8173', '#a39482', '#6f675e', '#c2b39a', '#7c6a58', '#e8dcc2', '#b8a58a', '#c0614a', '#5a7d8c', '#e2c98f'], P = [];
    for (i = 0; i < W / 3.2; i++) { x = R() * W; var t0 = sy(x) + H * 0.008, k = R(); P.push({ x: x, y: t0 + k * (H - t0), r: (1.4 + k * 6) * (0.6 + R() * 0.8) * Math.max(0.7, H / 800), e: 0.55 + R() * 0.3, c: cols[Math.floor(R() * (R() < 0.85 ? 7 : cols.length))], a: (R() - 0.5) * 0.8 }); }
    P.sort(function (a, b) { return a.y - b.y; }).forEach(function (p) { pebble(c, p); });
  }
  function pebble(c, p) {
    c.fillStyle = 'rgba(70,48,25,.22)'; c.beginPath(); c.ellipse(p.x + p.r * 0.15, p.y + p.r * p.e * 0.45, p.r * 1.05, p.r * p.e * 0.8, p.a, 0, TAU); c.fill();
    var g = c.createRadialGradient(p.x - p.r * 0.35, p.y - p.r * p.e * 0.45, p.r * 0.1, p.x, p.y, p.r * 1.1);
    g.addColorStop(0, 'rgba(255,255,255,.55)'); g.addColorStop(0.35, p.c); g.addColorStop(1, 'rgba(40,30,20,.85)');
    c.fillStyle = p.c; c.beginPath(); c.ellipse(p.x, p.y, p.r, p.r * p.e, p.a, 0, TAU); c.fill();
    c.fillStyle = g; c.globalAlpha = 0.75; c.fill(); c.globalAlpha = 1;
  }
  function rock(c, x, y, rx, ry, R) {
    var n = 11, pts = [], i;
    for (i = 0; i < n; i++) { var a = Math.PI + (i / (n - 1)) * Math.PI, k = 0.85 + R() * 0.25; pts.push([x + Math.cos(a) * rx * k, y + ry * 0.35 + Math.sin(a) * ry * k * (1.6 - Math.abs(Math.cos(a)) * 0.5)]); }
    c.fillStyle = 'rgba(40,30,15,.25)'; c.beginPath(); c.ellipse(x, y + ry * 0.38, rx * 1.1, ry * 0.25, 0, 0, TAU); c.fill();
    c.beginPath(); c.moveTo(pts[0][0], pts[0][1]);
    for (i = 1; i < n - 1; i++) c.quadraticCurveTo(pts[i][0], pts[i][1], (pts[i][0] + pts[i + 1][0]) / 2, (pts[i][1] + pts[i + 1][1]) / 2);
    c.lineTo(pts[n - 1][0], pts[n - 1][1]); c.closePath();
    var g = c.createLinearGradient(x - rx * 0.4, y - ry * 1.4, x + rx * 0.3, y + ry * 0.4);
    g.addColorStop(0, '#a9b8b9'); g.addColorStop(0.45, '#6f8088'); g.addColorStop(1, '#3a4850');
    c.fillStyle = g; c.fill();
    c.strokeStyle = 'rgba(255,255,255,.18)'; c.lineWidth = 1.2; c.stroke();
    /* its top, for food that settles on it: the same curves, sampled */
    var top = [pts[0]], from = pts[0], k;
    for (i = 1; i < n - 1; i++) { var to = [(pts[i][0] + pts[i + 1][0]) / 2, (pts[i][1] + pts[i + 1][1]) / 2];
      for (k = 1; k <= 4; k++) { var u = k / 4, v = 1 - u; top.push([v * v * from[0] + 2 * v * u * pts[i][0] + u * u * to[0], v * v * from[1] + 2 * v * u * pts[i][1] + u * u * to[1]]); }
      from = to; }
    top.push(pts[n - 1]);
    return top;
  }
  function driftwood(c, W, H, sy) {
    var m = Math.min(W, H), x0 = W * 0.17, y0 = sy(W * 0.17) + m * 0.006, x1 = W * 0.44, y1 = sy(W * 0.44) - H * 0.17;
    var limb = function (ax, ay, cx, cy, bx, by, w0, w1) {
      var n = 16, Lp = [], Rp = [], i;
      for (i = 0; i <= n; i++) {
        var s = i / n, px = (1 - s) * (1 - s) * ax + 2 * (1 - s) * s * cx + s * s * bx, py = (1 - s) * (1 - s) * ay + 2 * (1 - s) * s * cy + s * s * by;
        var tx = 2 * (1 - s) * (cx - ax) + 2 * s * (bx - cx), ty = 2 * (1 - s) * (cy - ay) + 2 * s * (by - cy), tl = Math.sqrt(tx * tx + ty * ty) || 1, w = (w0 + (w1 - w0) * s) / 2;
        Lp.push([px - ty / tl * w, py + tx / tl * w]); Rp.push([px + ty / tl * w, py - tx / tl * w]);
      }
      c.beginPath(); c.moveTo(Lp[0][0], Lp[0][1]); for (i = 1; i <= n; i++) c.lineTo(Lp[i][0], Lp[i][1]); for (i = n; i >= 0; i--) c.lineTo(Rp[i][0], Rp[i][1]); c.closePath();
      var g = c.createLinearGradient(0, Math.min(ay, by) - w0, 0, Math.max(ay, by) + w0); g.addColorStop(0, '#9a6b43'); g.addColorStop(0.5, '#6e4627'); g.addColorStop(1, '#40271a');
      c.fillStyle = g; c.fill(); c.strokeStyle = 'rgba(30,18,10,.35)'; c.lineWidth = 1; c.stroke();
      c.strokeStyle = 'rgba(255,220,180,.16)'; c.beginPath(); for (i = 0; i <= n; i++) { var q = lerp(Lp[i], Rp[i], 0.3); if (i) c.lineTo(q[0], q[1]); else c.moveTo(q[0], q[1]); } c.stroke();
    };
    c.fillStyle = 'rgba(40,28,12,.25)'; c.beginPath(); c.ellipse((x0 + x1) / 2, y0 + m * 0.004, (x1 - x0) * 0.55, m * 0.012, 0, 0, TAU); c.fill();
    limb(x0, y0, W * 0.32, y0 + m * 0.004, x1, y1, m * 0.034, m * 0.01);
    limb(W * 0.33, y0 - H * 0.03, W * 0.35, y0 - H * 0.1, W * 0.31, y0 - H * 0.2, m * 0.016, m * 0.005);
    /* moss on the wood */
    for (var i = 0; i < 60; i++) { var s = i / 60, px = (1 - s) * (1 - s) * x0 + 2 * (1 - s) * s * W * 0.32 + s * s * x1, py = (1 - s) * (1 - s) * y0 + 2 * (1 - s) * s * (y0 + m * 0.004) + s * s * y1;
      c.fillStyle = i % 3 ? 'rgba(70,140,70,.55)' : 'rgba(110,175,90,.5)'; c.beginPath(); c.arc(px + Math.sin(i * 7.1) * m * 0.006, py - m * 0.012 - Math.abs(Math.sin(i * 3.3)) * m * 0.006, m * (0.004 + Math.abs(Math.sin(i * 5.7)) * 0.004), 0, TAU); c.fill(); }
  }
  function mossBall(c, x, y, r, R) {
    var cy = y - r * 0.7, g = c.createRadialGradient(x - r * 0.35, cy - r * 0.4, r * 0.1, x, cy, r);
    c.fillStyle = 'rgba(30,25,10,.3)'; c.beginPath(); c.ellipse(x, y + r * 0.2, r * 1.1, r * 0.25, 0, 0, TAU); c.fill();
    g.addColorStop(0, '#7fbf5a'); g.addColorStop(0.6, '#3f7f3a'); g.addColorStop(1, '#1f4a24');
    c.fillStyle = g; c.beginPath(); c.arc(x, cy, r, 0, TAU); c.fill();
    c.lineWidth = 1;
    for (var i = 0; i < 160; i++) { var a = R() * TAU, k = 0.75 + R() * 0.3, px = x + Math.cos(a) * r * k, py = cy + Math.sin(a) * r * k, l = r * (0.08 + R() * 0.12);
      c.strokeStyle = R() < 0.5 ? 'rgba(120,190,90,.55)' : 'rgba(40,90,40,.55)'; c.beginPath(); c.moveTo(px, py); c.lineTo(px + Math.cos(a + (R() - 0.5)) * l, py + Math.sin(a + (R() - 0.5)) * l); c.stroke(); }
  }

  /* ---------- moving things ---------- */
  function ribbon(c, b, t) {
    var n = 12, P = [], Lp = [], Rp = [], i, s;
    for (i = 0; i <= n; i++) { s = i / n;
      var sw = b.lean * s + b.sw * s * s * Math.sin(t * b.sp + b.ph - s * 2.2) + b.sw * 0.35 * s * Math.sin(t * b.sp * 1.7 + b.ph * 2) + (b.push || 0) * Math.min(1, s / Math.max(0.15, b.sf || 1));
      P.push([b.x + sw * b.h, b.y - s * b.h * (1 - 0.05 * Math.abs(sw))]); }
    for (i = 0; i <= n; i++) { s = i / n;
      var a = P[Math.max(0, i - 1)], z = P[Math.min(n, i + 1)], tx = z[0] - a[0], ty = z[1] - a[1], tl = Math.sqrt(tx * tx + ty * ty) || 1;
      var w = b.w * 0.5 * (1 - s * 0.5) * (0.3 + 0.7 * Math.abs(Math.cos(s * 3 + b.tw + t * 0.25))) * (s > 0.9 ? 0.2 + (1 - s) * 8 : 1); /* the ribbon twists as it waves */
      Lp.push([P[i][0] - ty / tl * w, P[i][1] + tx / tl * w]); Rp.push([P[i][0] + ty / tl * w, P[i][1] - tx / tl * w]); }
    c.beginPath(); c.moveTo(Lp[0][0], Lp[0][1]); for (i = 1; i <= n; i++) c.lineTo(Lp[i][0], Lp[i][1]); for (i = n; i >= 0; i--) c.lineTo(Rp[i][0], Rp[i][1]); c.closePath();
    c.fillStyle = b.col; c.fill();
    c.beginPath(); c.moveTo(P[0][0], P[0][1]); for (i = 1; i < n; i++) c.lineTo(P[i][0], P[i][1]);
    c.strokeStyle = 'rgba(200,245,175,.2)'; c.lineWidth = Math.max(0.6, b.w * 0.09); c.stroke();
  }
  function sword(c, p, t) {
    p.leaves.forEach(function (l) {
      var a = l.ang + Math.sin(t * 0.55 + l.ph) * 0.035, ca = Math.cos(a), sa = Math.sin(a);
      var tip = [p.x + sa * l.len, p.y - ca * l.len + l.len * 0.12 * Math.abs(sa)], mid = [p.x + sa * l.len * 0.5, p.y - ca * l.len * 0.5];
      c.beginPath(); c.moveTo(p.x, p.y); c.quadraticCurveTo(mid[0] + ca * l.wid, mid[1] + sa * l.wid, tip[0], tip[1]); c.quadraticCurveTo(mid[0] - ca * l.wid, mid[1] - sa * l.wid, p.x, p.y);
      c.fillStyle = l.col; c.fill();
      c.beginPath(); c.moveTo(p.x, p.y); c.quadraticCurveTo(mid[0], mid[1], tip[0], tip[1]); c.strokeStyle = 'rgba(215,255,195,.28)'; c.lineWidth = 1; c.stroke();
    });
  }
  function grass(c, G, t) {
    for (var k = 0; k < 2; k++) {
      c.beginPath();
      G.forEach(function (g) { if (g.c !== k) return; var pu = (g.push || 0) * g.h; c.moveTo(g.x, g.y); c.quadraticCurveTo(g.x + g.lean * 0.3 + pu * 0.4, g.y - g.h * 0.6, g.x + g.lean + pu + Math.sin(t * 1.1 + g.ph) * g.h * 0.12, g.y - g.h); });
      c.strokeStyle = k ? 'rgba(104,172,86,.9)' : 'rgba(72,146,78,.9)'; c.lineWidth = 1.3; c.stroke();
    }
  }
  function caustics(S, t) {
    var L = S.L, g = L.cg, cw = L.cc.width, ch = L.cc.height, n = 128, k, ox, oy, sp = S.s;
    g.setTransform(1, 0, 0, 1, 0, 0); g.globalCompositeOperation = 'source-over'; g.clearRect(0, 0, cw, ch);
    g.fillStyle = L.pat;
    k = 1.25 * sp; ox = (t * 9 * sp) % (n * k); oy = (t * 4 * sp) % (n * k);
    g.setTransform(k, 0, 0, k, -ox, -oy); g.fillRect(0, 0, cw / k + n, ch / k + n);
    g.globalCompositeOperation = 'lighter';
    k = 0.9 * sp; ox = (((-t * 7 * sp) % (n * k)) + n * k) % (n * k); oy = (t * 6 * sp) % (n * k);
    g.setTransform(k, 0, 0, k, -ox, -oy); g.fillRect(0, 0, cw / k + n, ch / k + n);
    g.setTransform(1, 0, 0, 1, 0, 0); g.globalCompositeOperation = 'destination-in'; g.fillStyle = L.cmask; g.fillRect(0, 0, cw, ch);
    g.globalCompositeOperation = 'source-over';
  }

  /* ---------- the flat goldfish (a fantail) for browsers without WebGL, drawn round its centre with the nose towards +x ---------- */
  var finCol = function (c, x0, y0, x1, y1, a0, a1) { var g = c.createLinearGradient(x0, y0, x1, y1); g.addColorStop(0, 'rgba(255,122,30,' + a0 + ')'); g.addColorStop(0.5, 'rgba(255,155,60,' + ((a0 + a1) / 2).toFixed(2) + ')'); g.addColorStop(1, 'rgba(255,210,150,' + a1 + ')'); return g; };
  function leafFin(c, len, wid, a0, a1, L) {
    var p = new Path2D(); p.moveTo(0, 0); p.quadraticCurveTo(len * 0.45, -wid, len, -wid * 0.15); p.quadraticCurveTo(len * 1.02, wid * 0.3, len * 0.8, wid * 0.55); p.quadraticCurveTo(len * 0.4, wid * 0.75, 0, 0);
    c.fillStyle = finCol(c, 0, 0, len, 0, a0, a1); c.fill(p);
    c.beginPath(); for (var k = 1; k < 6; k++) { var q = k / 6; c.moveTo(0, 0); c.quadraticCurveTo(len * 0.5, (-wid + wid * 1.4 * q) * 0.7, len * (0.86 + 0.12 * Math.sin(q * Math.PI)), -wid * 0.15 + wid * 0.7 * q); }
    c.strokeStyle = 'rgba(205,75,12,.25)'; c.lineWidth = Math.max(0.5, L * 0.004); c.stroke();
  }
  function lobe(c, sgn, Lt, L, ph, off, spread) {
    var n = 14, O = [], I = [], i, k, s;
    for (i = 0; i <= n; i++) { s = i / n;
      var w = Lt * 0.075 * Math.pow(s, 1.5) * Math.sin(ph * 0.9 - s * 4.2 + off);
      O.push([-s * Lt, sgn * (L * 0.07 + Lt * 0.56 * spread * Math.pow(s, 1.05)) + w]);
      I.push([-s * Lt * 0.86, sgn * (L * 0.002 + Lt * 0.035 * Math.pow(s, 1.7)) + w * 0.8]); }
    var p = new Path2D(); p.moveTo(I[0][0], I[0][1]); p.lineTo(O[0][0], O[0][1]);
    for (i = 1; i < n; i++) p.quadraticCurveTo(O[i][0], O[i][1], (O[i][0] + O[i + 1][0]) / 2, (O[i][1] + O[i + 1][1]) / 2);
    p.lineTo(O[n][0], O[n][1]);
    for (k = 1; k <= 3; k++) { var a = lerp(O[n], I[n], (k - 1) / 3), b = lerp(O[n], I[n], k / 3), mm = lerp(a, b, 0.5); p.quadraticCurveTo(mm[0] - Lt * (0.07 + 0.03 * Math.sin(ph + k)), mm[1], b[0], b[1]); } /* the frilly end */
    for (i = n - 1; i > 0; i--) p.quadraticCurveTo(I[i][0], I[i][1], (I[i][0] + I[i - 1][0]) / 2, (I[i][1] + I[i - 1][1]) / 2);
    p.lineTo(I[0][0], I[0][1]); p.closePath();
    c.fillStyle = finCol(c, 0, 0, -Lt, 0, 0.92, 0.26); c.fill(p);
    c.beginPath();
    for (k = 1; k < 8; k++) { var q = k / 8, st = lerp(I[0], O[0], q); c.moveTo(st[0], st[1]); for (i = 1; i <= n; i++) { var P = lerp(I[i], O[i], q); c.lineTo(P[0], P[1]); } }
    c.strokeStyle = 'rgba(205,75,12,.22)'; c.lineWidth = Math.max(0.5, L * 0.0045); c.stroke();
    c.strokeStyle = 'rgba(255,240,215,.28)'; c.lineWidth = Math.max(0.6, L * 0.006); c.stroke(p);
  }
  /* look = where the eye looks (-1..1 each way); nib = 0..1 how open the mouth is */
  function drawFish(c, f, L, t, look, nib) {
    var A = f.amp, ph = f.phase, i, u, x;
    var dy = function (u) { return 0.03 * L * A * u * u * Math.sin(ph - u * 3.1); };
    var top = function (u) { return L * (0.06 * u * u * u + 0.29 * Math.pow(Math.sin(Math.PI * Math.pow(u, 0.78)), 0.85)); };
    var bot = function (u) { return L * (0.05 * u * u * u + 0.25 * Math.pow(Math.sin(Math.PI * Math.pow(u, 0.72)), 0.8)); };
    var N = 24, T = [], B = [];
    for (i = 0; i <= N; i++) { u = i / N; x = (0.5 - u) * L; T.push([x, dy(u) - top(u)]); B.push([x, dy(u) + bot(u)]); }
    var body = new Path2D(); body.moveTo(T[0][0], T[0][1]);
    for (i = 1; i < N; i++) body.quadraticCurveTo(T[i][0], T[i][1], (T[i][0] + T[i + 1][0]) / 2, (T[i][1] + T[i + 1][1]) / 2);
    body.lineTo(T[N][0], T[N][1]); body.lineTo(B[N][0], B[N][1]);
    for (i = N - 1; i > 0; i--) body.quadraticCurveTo(B[i][0], B[i][1], (B[i][0] + B[i - 1][0]) / 2, (B[i][1] + B[i - 1][1]) / 2);
    body.lineTo(B[0][0], B[0][1]); body.closePath();
    var flap = Math.sin(t * 7 + 1), pfl = Math.sin(t * 7);

    /* far pectoral fin (behind the body) */
    c.save(); c.translate(L * 0.17, L * 0.12); c.rotate(2.3 - pfl * 0.3); leafFin(c, L * 0.24, L * 0.1, 0.45, 0.1, L); c.restore();
    /* the double tail: swings across (so it looks shorter at the ends of each beat) and ripples */
    var beta = A * Math.sin(ph), fs = Math.max(0.38, Math.cos(beta)), Lt = L * 0.82;
    c.save(); c.translate(-0.5 * L, dy(1)); c.rotate(0.06 * Math.sin(ph - 1.2)); c.scale(fs, 1);
    lobe(c, -1, Lt, L, ph, 0, 0.92 + 0.08 * Math.cos(beta * 2)); lobe(c, 1, Lt, L, ph, 0.9, 0.86 + 0.08 * Math.cos(beta * 2));
    c.restore();
    /* dorsal fin, tall and swept back */
    var b0 = [0.2 * L, dy(0.3) - top(0.3) + L * 0.02], b1 = [-0.18 * L, dy(0.68) - top(0.68) + L * 0.02], wv = Math.sin(ph * 0.8 + 1);
    var tip = [-0.16 * L + wv * 0.03 * L, -0.55 * L + wv * 0.02 * L], cf = [0.12 * L, -0.61 * L], cb = [-0.26 * L + Math.sin(ph * 0.8) * 0.03 * L, -0.37 * L];
    var dor = new Path2D(); dor.moveTo(b0[0], b0[1]); dor.quadraticCurveTo(cf[0], cf[1], tip[0], tip[1]);
    dor.quadraticCurveTo(tip[0] - L * 0.04, tip[1] + L * 0.06, (tip[0] + cb[0]) / 2 - L * 0.02, (tip[1] + cb[1]) / 2); dor.quadraticCurveTo(cb[0], cb[1], b1[0], b1[1]); dor.closePath();
    c.fillStyle = finCol(c, 0, -0.25 * L, 0, -0.57 * L, 0.9, 0.3); c.fill(dor);
    c.beginPath(); for (i = 1; i < 7; i++) { var q = i / 7, s0 = lerp(b0, b1, q), e0 = lerp(lerp([0.18 * L, -0.34 * L], cf, q), lerp(cf, tip, q), q); c.moveTo(s0[0], s0[1]); c.lineTo(e0[0], e0[1] + L * 0.02); }
    c.strokeStyle = 'rgba(205,75,12,.25)'; c.lineWidth = Math.max(0.5, L * 0.0045); c.stroke();
    c.strokeStyle = 'rgba(255,240,215,.3)'; c.lineWidth = Math.max(0.6, L * 0.006); c.stroke(dor);
    /* paired anal fins under the tail end */
    var a0 = [-0.22 * L, dy(0.72) + bot(0.72) - L * 0.02], a1 = [-0.38 * L, dy(0.88) + bot(0.88) - L * 0.015], at = [-0.42 * L + Math.sin(ph * 0.9 + 2) * 0.02 * L, 0.36 * L];
    var an = new Path2D(); an.moveTo(a0[0], a0[1]); an.quadraticCurveTo(-0.2 * L, 0.36 * L, at[0], at[1]); an.quadraticCurveTo(-0.44 * L, 0.24 * L, a1[0], a1[1]); an.closePath();
    c.fillStyle = finCol(c, 0, 0.15 * L, 0, 0.35 * L, 0.85, 0.3); c.fill(an); c.strokeStyle = 'rgba(255,240,215,.25)'; c.lineWidth = Math.max(0.6, L * 0.005); c.stroke(an);

    /* the body: gold, darker on the back, cream belly, round shading, scales and a shine */
    var g = c.createLinearGradient(0, -0.31 * L, 0, 0.28 * L);
    g.addColorStop(0, '#a3300b'); g.addColorStop(0.22, '#e2520e'); g.addColorStop(0.45, '#ff8a1e'); g.addColorStop(0.68, '#ffb244'); g.addColorStop(0.86, '#ffd581'); g.addColorStop(1, '#ffebbd');
    c.fillStyle = g; c.fill(body);
    c.save(); c.clip(body);
    var rg = c.createRadialGradient(L * 0.06, -L * 0.03, L * 0.04, L * 0.02, 0, L * 0.62);
    rg.addColorStop(0, 'rgba(255,232,165,.35)'); rg.addColorStop(0.55, 'rgba(255,160,60,0)'); rg.addColorStop(1, 'rgba(105,22,0,.5)');
    c.fillStyle = rg; c.fillRect(-0.6 * L, -0.4 * L, 1.2 * L, 0.8 * L);
    var sz = L * 0.062; c.beginPath();
    for (var row = 0, yy = -0.31 * L; yy < 0.28 * L; yy += sz * 0.7, row++) for (var xx = -0.54 * L + (row % 2) * sz * 0.5; xx < 0.24 * L; xx += sz) {
      var cy = yy + dy(0.5 - xx / L); c.moveTo(xx, cy - sz * 0.5); c.arc(xx, cy, sz * 0.5, -Math.PI / 2, Math.PI / 2, true); }
    c.strokeStyle = 'rgba(150,42,0,.2)'; c.lineWidth = Math.max(0.6, L * 0.0055); c.stroke();
    c.save(); c.translate(L * 0.02, -L * 0.18 + dy(0.5)); c.scale(1, 0.13);
    var sh = c.createRadialGradient(0, 0, 0, 0, 0, L * 0.34); sh.addColorStop(0, 'rgba(255,255,240,.6)'); sh.addColorStop(1, 'rgba(255,255,240,0)');
    c.fillStyle = sh; c.beginPath(); c.arc(0, 0, L * 0.34, 0, TAU); c.fill(); c.restore();
    c.restore();
    c.strokeStyle = 'rgba(140,45,5,.42)'; c.lineWidth = Math.max(0.7, L * 0.008); c.stroke(body);
    /* gill cover */
    c.beginPath(); c.moveTo(0.27 * L, -0.22 * L + dy(0.23)); c.quadraticCurveTo(0.17 * L, 0, 0.27 * L, 0.2 * L + dy(0.23));
    c.strokeStyle = 'rgba(165,48,0,.4)'; c.lineWidth = Math.max(0.7, L * 0.011); c.stroke();
    c.beginPath(); c.moveTo(0.285 * L, -0.2 * L + dy(0.22)); c.quadraticCurveTo(0.19 * L, 0, 0.285 * L, 0.18 * L + dy(0.22));
    c.strokeStyle = 'rgba(255,225,165,.3)'; c.lineWidth = Math.max(0.6, L * 0.007); c.stroke();
    /* pelvic and near pectoral fins (in front of the body) */
    c.save(); c.translate(L * 0.0, L * 0.22 + dy(0.5)); c.rotate(2.15 + flap * 0.16); leafFin(c, L * 0.25, L * 0.11, 0.75, 0.18, L); c.restore();
    c.save(); c.translate(L * 0.21, L * 0.1 + dy(0.29)); c.rotate(2.45 + pfl * 0.35); leafFin(c, L * 0.27, L * 0.12, 0.62, 0.12, L); c.restore();
    /* eye, following what the fish looks at */
    var ex = 0.355 * L, ey = -0.055 * L + dy(0.145), er = 0.058 * L;
    var eg = c.createRadialGradient(ex - er * 0.2, ey - er * 0.2, er * 0.1, ex, ey, er);
    eg.addColorStop(0, '#fff3c8'); eg.addColorStop(0.6, '#f2b245'); eg.addColorStop(1, '#b85a10');
    c.fillStyle = eg; c.beginPath(); c.arc(ex, ey, er, 0, TAU); c.fill(); c.strokeStyle = 'rgba(110,35,0,.55)'; c.lineWidth = Math.max(0.6, L * 0.006); c.stroke();
    var px = ex + clamp(look.x, -1, 1) * er * 0.28, py = ey + clamp(look.y, -1, 1) * er * 0.28;
    c.fillStyle = '#160a04'; c.beginPath(); c.arc(px, py, er * 0.58, 0, TAU); c.fill();
    c.fillStyle = 'rgba(255,255,255,.95)'; c.beginPath(); c.arc(px - er * 0.22, py - er * 0.24, er * 0.2, 0, TAU); c.fill();
    c.fillStyle = 'rgba(255,255,255,.5)'; c.beginPath(); c.arc(px + er * 0.2, py + er * 0.18, er * 0.08, 0, TAU); c.fill();
    /* nostril and mouth (it opens and closes when nibbling) */
    c.fillStyle = 'rgba(120,35,0,.5)'; c.beginPath(); c.arc(0.445 * L, -0.06 * L + dy(0.06), L * 0.008, 0, TAU); c.fill();
    var mo = L * (0.01 + 0.018 * nib);
    c.fillStyle = '#c24c12'; c.beginPath(); c.ellipse(0.49 * L, 0.03 * L + dy(0.02), L * 0.024, mo + L * 0.008, 0, 0, TAU); c.fill();
    if (nib > 0.05) { c.fillStyle = '#4a1405'; c.beginPath(); c.ellipse(0.497 * L, 0.03 * L + dy(0.02), L * 0.012, mo * 0.75, 0, 0, TAU); c.fill(); }
  }

  /* a food flake: a thin, ragged chip (red, tan or green), rocking as it sinks; seen edge-on when it lies on the sand */
  var FLK = [['#e0603a', '#a8401f'], ['#dcb46c', '#9c7840'], ['#86a64e', '#57742f']];
  function flake(c, p) {
    var k = FLK[p.col], a = Math.min(1, (p.age - (p.land || 0)) * 8) * clamp(p.life, 0, 1), z = p.eat >= 0 ? Math.max(0, 1 - p.eat / 0.12) : 1, i;
    if (a <= 0 || z <= 0) return;
    c.save(); c.globalAlpha = a; c.translate(p.x, p.y); c.rotate(p.rot); c.scale(p.r * z, p.r * z * (0.3 + 0.7 * Math.abs(Math.cos(p.tilt * 2))));
    c.beginPath(); for (i = 0; i < p.pts.length; i++) { if (i) c.lineTo(p.pts[i][0], p.pts[i][1]); else c.moveTo(p.pts[i][0], p.pts[i][1]); } c.closePath();
    c.fillStyle = k[0]; c.fill(); c.lineWidth = 0.2; c.strokeStyle = k[1]; c.stroke();
    c.fillStyle = 'rgba(255,245,225,.35)'; c.beginPath(); c.ellipse(-0.18, -0.2, 0.36, 0.16, 0.4, 0, TAU); c.fill();
    c.restore();
  }

  /* ---------- one frame ---------- */
  /* eye = the eye's own roving (added to where it looks); food = the flakes in the water */
  function frame(S, t, dt, aim, nib, moving, eye) {
    var c = S.ctx, L = S.L, W = S.w, H = S.h, F = S.F, len = L.len, i;
    c.setTransform(1, 0, 0, 1, 0, 0); c.globalAlpha = 1; c.globalCompositeOperation = 'source-over';
    c.drawImage(L.base, 0, 0);
    c.setTransform(S.s, 0, 0, S.s, 0, 0);
    /* light shafts and caustics */
    c.globalCompositeOperation = 'lighter';
    L.beams.forEach(function (b) { c.save(); c.translate(b.x + Math.sin(t * 0.15 + b.ph) * W * 0.01, L.surf); c.rotate(b.a + Math.sin(t * 0.21 + b.ph) * 0.025);
      c.globalAlpha = b.al * (0.6 + 0.4 * Math.sin(t * b.sp + b.ph)); c.drawImage(L.beam, -b.w / 2, 0, b.w, b.len); c.restore(); });
    caustics(S, t);
    c.setTransform(1, 0, 0, 1, 0, 0); c.globalAlpha = 0.6; c.drawImage(L.cc, 0, 0, S.ctx.canvas.width, S.ctx.canvas.height);
    c.globalAlpha = 1; c.globalCompositeOperation = 'source-over'; c.setTransform(S.s, 0, 0, S.s, 0, 0);
    /* plants behind the fish */
    L.back.forEach(function (b) { ribbon(c, b, t); });
    sword(c, L.sword, t); grass(c, L.grass, t);
    /* specks drift */
    c.fillStyle = 'rgba(235,255,250,.3)'; c.beginPath();
    L.specks.forEach(function (p) { if (moving) { p.x += (Math.sin(t * 0.17 + p.ph) * 6 + 3) * dt; p.y += (Math.sin(t * 0.23 + p.ph * 1.3) * 4 + 1.5) * dt; if (p.x > W + 4) p.x = -4; if (p.y > H * 0.82) p.y = H * 0.06; }
      c.moveTo(p.x + p.r, p.y); c.arc(p.x, p.y, p.r, 0, TAU); });
    c.fill();
    /* bubbles */
    if (moving) {
      L.spawn -= dt;
      if (L.spawn <= 0 && L.bub.length < 140) { L.spawn = 0.05 + Math.random() * 0.12; if (Math.random() < 0.85) L.bub.push({ x: L.stone.x + (Math.random() - 0.5) * 6, y: L.stone.y, r: H * (0.003 + Math.random() * 0.006), vy: H * 0.08, ph: Math.random() * TAU, wob: 1.5 + Math.random() * 3 }); }
      for (i = L.bub.length - 1; i >= 0; i--) { var b = L.bub[i]; b.vy = Math.min(H * 0.42, b.vy + H * 0.35 * dt); b.y -= b.vy * dt; b.r *= 1 + dt * 0.08; b.x += Math.sin(t * 5 + b.ph) * b.wob * dt * 8; if (b.vx) { b.x += b.vx * dt; b.vx *= Math.max(0, 1 - dt * 2.5); } if (b.y < L.surf + b.r) L.bub.splice(i, 1); }
    }
    L.bub.forEach(function (b) { c.drawImage(L.bubS, b.x - b.r, b.y - b.r, b.r * 2, b.r * 2); });
    if (S.food) for (i = 0; i < S.food.length; i++) flake(c, S.food[i]);
    /* the fish's shadow on the sand, then the fish */
    var th = F.pitch * F.dir, mx = F.x + Math.cos(th) * 0.5 * len * F.face, my = F.y + Math.sin(th) * 0.5 * len * F.face;
    var dn = clamp(F.pitch / 0.7, 0, 1), sx = F.x + (mx - F.x) * dn * 0.7, near = F.depth || 0, dl = len * (1 + 0.3 * near);
    var sand = L.ground(sx), hgt = clamp(1 - (sand - Math.max(F.y, my)) / (H * 0.75), 0.15, 1), rx = dl * (0.55 + 0.25 * Math.abs(F.face)) * (1.2 - hgt * 0.3) * (1 - 0.3 * dn);
    c.globalAlpha = 0.28 * hgt; c.drawImage(L.shadowS, sx - rx, sand + H * (0.004 + 0.025 * near) - dl * 0.07, rx * 2, dl * 0.14); c.globalAlpha = 1;
    var lx = (aim.x - mx) * F.dir, ly = aim.y - my, ll = Math.sqrt(lx * lx + ly * ly), look;
    if (ll < len * 0.1) { lx = 1; ly = 0; ll = 1; } /* nothing in particular: straight ahead */
    look = { x: lx / ll + (eye ? eye.x : 0), y: ly / ll + (eye ? eye.y : 0) };
    if (!(S.G && S.G.draw(c, F, dl, t, look, nib, S.s))) { /* the 3D goldfish (FISH3D, app69.js); this flat one without WebGL */
      c.save(); c.translate(F.x, F.y); c.rotate(th); c.scale(Math.abs(F.face) < 0.02 ? 0.02 * (F.face < 0 ? -1 : 1) : F.face, 1);
      drawFish(c, F, len, t, look, nib); c.restore();
    }
    if (S.puff && S.puff.length) { /* grains kicked up, each in a faint cloud of fine sand */
      S.puff.forEach(function (q) { var a = clamp(q.life, 0, 1);
        c.globalAlpha = 0.22 * a; c.fillStyle = 'rgb(214,196,150)'; c.beginPath(); c.arc(q.x, q.y, q.r * 3.2, 0, TAU); c.fill();
        c.globalAlpha = 0.85 * a; c.fillStyle = 'rgb(176,150,104)'; c.beginPath(); c.arc(q.x, q.y, q.r, 0, TAU); c.fill(); }); c.globalAlpha = 1; }
    /* plants in front of the fish, soft specks close to the glass */
    L.front.forEach(function (b) { ribbon(c, b, t); });
    L.bokeh.forEach(function (p) { if (moving) { p.x += Math.sin(t * 0.1 + p.ph) * 4 * dt; p.y += Math.cos(t * 0.13 + p.ph) * 3 * dt; }
      c.globalAlpha = p.a * (0.7 + 0.3 * Math.sin(t * 0.5 + p.ph)); c.drawImage(L.bokehS, p.x - p.r, p.y - p.r, p.r * 2, p.r * 2); });
    c.globalAlpha = 1;
    /* the water surface: air above, a moving line, a sheen below */
    var line = new Path2D(), air = new Path2D(), x, y;
    air.moveTo(0, 0);
    for (x = 0; x <= W + 12; x += 12) { y = L.surf + K.wave(x, t); if (x) line.lineTo(x, y); else line.moveTo(x, y); air.lineTo(x, y); }
    air.lineTo(W + 12, 0); air.closePath();
    c.fillStyle = L.airG; c.fill(air); c.fillStyle = L.sheen; c.fillRect(0, L.surf, W, H * 0.06);
    c.strokeStyle = 'rgba(255,255,255,.8)'; c.lineWidth = 1.3; c.stroke(line);
    if (S.rip && S.rip.length) { c.lineWidth = 1.6;
      S.rip.forEach(function (q) { var k = q.t / 1.1, r = q.r0 + q.t * len * 0.45, y = L.surf + K.wave(q.x, t) + 1.5, j;
        for (j = 0; j < 2; j++) { var rr = r * (1 - j * 0.45); if (rr <= 0) continue; /* a ring and a smaller one inside it */
          c.strokeStyle = 'rgba(255,255,255,' + ((0.9 - j * 0.35) * (1 - k)).toFixed(3) + ')'; c.beginPath(); c.ellipse(q.x, y, rr, rr * 0.16, 0, 0, TAU); c.stroke(); } }); }
    /* the front glass: edges, glare, vignette */
    c.fillStyle = L.edgeL; c.fillRect(0, 0, W * 0.025, H); c.fillStyle = L.edgeR; c.fillRect(W * 0.975, 0, W * 0.025, H);
    c.fillStyle = L.glareG; c.fill(L.glare);
    c.fillStyle = L.vig; c.fillRect(0, 0, W, H);
  }

  /* put the tank in el (fills it); when wandering, the fish keeps out from behind `avoid` (the sign-in card) if given.
     Moving the pointer: the fish follows it. Holding it still: the fish comes over slowly and nudges it now and then. Nobody about:
     it finds things to do (K.pick). Click or tap the water: food lands on the surface, and the fish hurries over and eats it.
     A fast flick of the pointer close by startles it: it darts off, waits a moment and comes back.
     It draws at most 60 frames a second, 30 when little is moving, and turns its detail down on a device that cannot keep up
     (K.gov). Returns false when there is no canvas. */
  var UI = '.lgx-card, .lgx-time, a, button, input, label, select, textarea';
  K.mount = function (el, avoid) {
    var cv = document.createElement('canvas'), ctx = cv.getContext && cv.getContext('2d');
    if (!ctx || typeof Path2D === 'undefined') return false;
    cv.className = 'lgx-tank'; cv.setAttribute('aria-hidden', 'true');
    el.appendChild(cv);
    var calm = false; try { calm = matchMedia('(prefers-reduced-motion: reduce)').matches; } catch (e) { }
    var S = { ctx: ctx, food: [], rip: [], puff: [] }, last = 0, t0 = 0, rsz = 0, ptr = null, ptrAt = -1e9, prev = null, breath = 3, nib = 0, aim = { x: 0, y: 0 };
    var dash = null, calmAt = -1e9, gulp = 0, eye = { x: 0, y: 0 }, eyeTo = { x: 0, y: 0 }, eyeAt = 0;
    var act = null, lastAct = 'wander', cur = null, gov = { n: 0, slow: 0, level: 0, cool: 0 }, want = 15;
    var hide = function () { /* where the card is, in canvas units */
      if (!avoid || !avoid.isConnected) return null;
      var a = avoid.getBoundingClientRect(), r = cv.getBoundingClientRect();
      return a.width ? { x0: a.left - r.left, y0: a.top - r.top, x1: a.right - r.left, y1: a.bottom - r.top } : null;
    };
    var size = function () {
      var w = el.clientWidth || innerWidth, h = el.clientHeight || innerHeight, kx = S.w ? w / S.w : 1, ky = S.h ? h / S.h : 1;
      S.food.forEach(function (p) { p.x *= kx; p.y *= ky; }); /* food keeps its place in the water (a phone's keyboard, a turned screen) */
      S.w = w; S.h = h; S.s = Math.max(0.4, K.scale(w, h, window.devicePixelRatio) * (S.qs || 1));
      cv.width = Math.round(w * S.s); cv.height = Math.round(h * S.s);
      S.L = build(S);
      if (S.G === undefined) S.G = typeof FISH3D !== 'undefined' ? FISH3D.create(S.L.tile) : null;
      var B = S.L.box;
      if (!S.F) { var p = K.spot(B, S.L.len, hide(), Math.random); S.F = K.fish(clamp(p.x - S.L.len * 0.48, B.x0, B.x1), p.y); aim = { x: S.F.x + S.L.len, y: S.F.y }; }
      else { S.F.x = clamp(S.F.x, B.x0, B.x1); S.F.y = clamp(S.F.y, B.y0, B.y1); }
    };
    size();
    var still = function () { frame(S, 26, 0.016, aim, 0, false, null); };
    var mouthOf = function (F, len) { var th = F.pitch * F.dir; return { x: F.x + Math.cos(th) * 0.5 * len * F.face, y: F.y + Math.sin(th) * 0.5 * len * F.face }; };
    var ripple = function (x) { if (S.rip.length < 24) S.rip.push({ x: x, t: 0, r0: S.L.len * 0.04 }); };
    var bubble = function (x, y, r, vy, vx) { S.L.bub.push({ x: x, y: y, r: r, vy: vy, ph: Math.random() * TAU, wob: 2, vx: vx || 0 }); };
    var inCard = function (q) { var H = hide(); return !!(H && q.x > H.x0 && q.x < H.x1 && q.y > H.y0 && q.y < H.y1); };
    /* where the fish may go: its usual box, or wider and down to the ground at x, or up to the surface */
    var wide = function (B, len, down, up) {
      return { x0: len * 0.75, x1: Math.max(len * 0.75, S.w - len * 0.75), y0: up ? Math.min(B.y0, S.L.surf + len * 0.3) : B.y0, y1: down === undefined ? B.y1 : Math.max(B.y1, S.L.ground(down) - len * 0.3) };
    };
    /* something to do while nobody is about: a few points to visit and what to do at each (K.pick chooses which) */
    var start = function (t, B, len, kind) {
      kind = kind || K.pick(Math.random, lastAct, !!S.G); lastAct = kind;
      var a = { kind: kind, i: 0, wait: 0, boost: 1, hold: 1, pts: [], till: t + 14 }, L = S.L, H = hide(), sp = K.spot(B, len, H, Math.random), j, x;
      if (kind === 'forage') { /* three pecks along the sand */
        var dx = (Math.random() < 0.5 ? -1 : 1) * len * 0.35;
        for (j = 0; j < 3; j++) { x = clamp(sp.x + dx * j, len * 0.9, S.w - len * 0.9); a.pts.push({ x: x, y: L.ground(x) - 2 }); }
        a.hold = 1.4; a.boost = 0.8; a.till = t + 18;
      } else if (kind === 'plants') { /* in and out of the tall plants at the side (the right side only if the card is not there) */
        var right = !H || H.x1 < S.w * 0.84, z0 = len * 0.3, z1 = S.w * 0.13;
        if (right && Math.random() < 0.5) { z0 = S.w * 0.87; z1 = S.w - len * 0.3; }
        for (j = 0; j < 3; j++) a.pts.push({ x: z0 + Math.random() * Math.max(0, z1 - z0), y: B.y0 + (B.y1 - B.y0) * (0.25 + Math.random() * 0.75) });
        a.hold = 0.4; a.boost = 0.7;
      } else if (kind === 'glass') { a.pts.push(sp); a.hold = 3 + Math.random() * 2; a.boost = 0.9; a.till = t + 16; }
      else if (kind === 'air') { a.pts.push({ x: sp.x, y: L.surf + 2 }, { x: sp.x, y: L.surf + len * 1.6 }); a.hold = 1.8; a.boost = 0.9; }
      else if (kind === 'rest') { a.pts.push({ x: sp.x, y: B.y1 - Math.random() * (B.y1 - B.y0) * 0.15 }); a.hold = 4 + Math.random() * 3; a.boost = 0.6; }
      else { a.pts.push(sp); a.hold = 1.5 + Math.random() * 2.5; a.till = t + 12; } /* wander */
      return a;
    };
    /* one step of the activity: where to go and how (o), and what happens once there */
    var doAct = function (t, dt, F, len, B, m) {
      if (!act || t > act.till || act.i >= act.pts.length) act = start(t, B, len);
      var a = act, p = a.pts[a.i], o = { aim: p, boost: a.boost, box: B, face0: false, depth: 0, mouth: null }, k = a.kind;
      if (k === 'forage') o.box = wide(B, len, p.x);
      else if (k === 'plants') o.box = wide(B, len);
      else if (k === 'air' && a.i === 0) o.box = wide(B, len, undefined, true);
      var at = Math.abs(p.x - m.x) + Math.abs(p.y - m.y) < len * (k === 'forage' || k === 'air' ? 0.45 : 0.3);
      if (at || a.wait > 0) {
        a.wait += dt;
        if (k === 'forage') { /* pecks at the sand, kicking up a little puff each time */
          o.mouth = 0.25 + 0.6 * Math.max(0, Math.sin(t * 9));
          var pk = Math.floor(t * 9 / TAU); if (pk !== a.pk) { a.pk = pk; var gy = S.L.ground(m.x); for (var j = 0; j < 5 && S.puff.length < 60; j++) S.puff.push({ x: m.x + (Math.random() - 0.5) * len * 0.12, y: gy - 1, vx: (Math.random() - 0.5) * len * 0.6, vy: -len * (0.3 + Math.random() * 0.45), r: len * (0.007 + Math.random() * 0.01), life: 1 }); }
        } else if (k === 'glass') { o.face0 = true; o.depth = 1; o.mouth = 0.3 + 0.3 * Math.sin(t * 5); } /* nose to the glass, mouthing at you */
        else if (k === 'air' && a.i === 0) { /* gulps at the surface, a ripple each time */
          o.mouth = 0.5 + 0.5 * Math.sin(t * 14); var pg = Math.floor(t * 14 / TAU); if (pg !== a.pk) { a.pk = pg; ripple(m.x); }
        }
        if (a.wait > (k === 'air' && a.i === 1 ? 0.2 : a.hold)) {
          if (k === 'air' && a.i === 0) for (var b = 0; b < 3; b++) bubble(m.x, m.y + b * len * 0.04, len * (0.012 + Math.random() * 0.01), S.h * 0.03);
          a.i++; a.wait = 0;
        }
      }
      return o;
    };
    /* one step of the tank at time now (ms): choose where the fish goes, swim, eat, breathe, look about, draw */
    var advance = function (now) {
      if (!t0) t0 = now;
      var dt = last ? Math.min(0.05, (now - last) / 1000) : 0.016, t = (now - t0) / 1000, F = S.F, len = S.L.len, B = S.L.box, box = B, boost = 1, food = null, face0 = false, depth = 0, say = null, i, p;
      last = now;
      var m0 = mouthOf(F, len), moving = ptr && now - ptrAt < 1200, held = ptr && !moving && now - ptrAt < 12000 && !inCard(ptr);
      for (i = S.food.length - 1; i >= 0; i--) {
        p = S.food[i];
        if (p.eat >= 0) { p.eat += dt; p.x += (m0.x - p.x) * Math.min(1, dt * 25); p.y += (m0.y - p.y) * Math.min(1, dt * 25); if (p.eat > 0.12) S.food.splice(i, 1); continue; } /* sucked in */
        if (!K.sink(p, dt, t, S.L.ground, S.h * 0.035, S.L.surf)) S.food.splice(i, 1); else if (p.plop) ripple(p.x);
      }
      if (dash && now > dash.till) dash = null;
      if (dash) { aim = dash.to; boost = now < dash.run ? 2.4 : 1; act = null; cur = null; } /* startled: dart off, then wait a moment */
      else if ((food = K.nearest(S.food, m0.x, m0.y))) { /* food: hurry to the nearest flake, up to the surface or down to the ground if need be */
        aim = { x: food.x, y: food.y }; boost = 1.25; act = null; cur = null; box = wide(B, len, food.x, food.y < B.y0);
      }
      else if (moving) { aim = { x: ptr.x, y: ptr.y + Math.sin(t * 1.5) * len * 0.04 }; act = null; cur = null; }
      else if (held) { /* the pointer is held still: come over slowly, wait beside it, now and then dart in and nudge it */
        var side = ptr.x >= F.x ? 1 : -1, by = { x: ptr.x - side * len * 0.35, y: ptr.y };
        if (!cur) cur = { stage: 0, next: 0, till: 0 }; act = null;
        if (cur.stage === 2) { aim = { x: ptr.x + side * len * 0.12, y: ptr.y }; boost = 1.4; say = 0.75; /* aims just past it, so it really bumps it */ if (t > cur.till) { cur.stage = 1; cur.next = t + 1.4 + Math.random() * 1.4; } }
        else {
          aim = by; boost = 0.55;
          if (!cur.stage && Math.abs(by.x - m0.x) + Math.abs(by.y - m0.y) < len * 0.2) { cur.stage = 1; cur.next = t + 0.8 + Math.random() * 0.8; }
          if (cur.stage === 1 && t > cur.next) { cur.stage = 2; cur.till = t + 0.45; }
        }
        eyeTo = { x: 0, y: 0 };
      }
      else { cur = null; var o = doAct(t, dt, F, len, B, m0); aim = o.aim; boost = o.boost; box = o.box; face0 = o.face0; depth = o.depth; say = o.mouth; }
      K.step(F, aim, dt, len, box, boost, face0);
      F.depth += (depth - F.depth) * Math.min(1, dt * 1.5);
      var m = mouthOf(F, len), sp = Math.sqrt(F.vx * F.vx + F.vy * F.vy), near = Math.abs(aim.x - m.x) + Math.abs(aim.y - m.y) < len * 0.45;
      /* eat: a flake at the mouth is sucked in and swallowed (gill covers flaring), with a bubble; a ripple at the surface */
      var close = false;
      for (i = S.food.length - 1; i >= 0; i--) {
        p = S.food[i]; if (p.eat >= 0 || !p.wet) continue;
        var d = Math.sqrt((p.x - m.x) * (p.x - m.x) + (p.y - m.y) * (p.y - m.y));
        if (d < len * 0.2 && p.life > 0.3 && Math.abs(F.face) > 0.6) {
          p.eat = 0; gulp = 0.6; if (p.float > 0 || m.y < S.L.surf + len * 0.3) ripple(p.x);
          bubble(m.x, m.y - len * 0.03, len * (0.012 + Math.random() * 0.008), S.h * 0.05);
        } else if (d < len * 0.7) close = true;
      }
      /* a dart leaves a swirl of little bubbles behind it */
      if (dash && now < dash.run && Math.random() < 0.8) { var tc = Math.cos(F.pitch * F.dir) * 0.5 * len * F.face;
        bubble(F.x - tc, F.y - Math.sin(F.pitch * F.dir) * 0.5 * len * F.face + (Math.random() - 0.5) * len * 0.2, len * (0.014 + Math.random() * 0.022), S.h * 0.02, -F.vx * 0.3 + (Math.random() - 0.5) * len * 1.2); }
      /* the mouth: chews after a gulp; pecks, gulps air or mouths at the glass when busy; opens wide near food; nibbles at the
         moving pointer; otherwise breathes slowly (open as the gill covers close, in step with the 3D fish's gills) */
      var mo;
      if (gulp > 0) { gulp -= dt; mo = 0.55 + 0.45 * Math.cos((0.6 - gulp) * 16); }
      else if (say !== null) mo = say;
      else if (close) mo = 0.85;
      else if (moving && near && !dash) mo = 0.5 + 0.5 * Math.sin(t * 10);
      else mo = 0.15 + 0.15 * Math.sin(t * 2.4);
      nib += (mo - nib) * Math.min(1, dt * 12); F.gulp = Math.max(0, gulp);
      /* the eyes rove on their own, in quick little jumps; less when it is watching something, straight at you at the glass */
      if (face0) eyeTo = { x: 0.2, y: 0 };
      else if (t > eyeAt && !held) { var free = !(food || dash || moving); eyeAt = t + 0.8 + Math.random() * 1.8;
        eyeTo = { x: (Math.random() * 2 - 1) * (free ? 0.7 : 0.25), y: (Math.random() * 2 - 1) * (free ? 0.5 : 0.2) }; }
      eye.x += (eyeTo.x - eye.x) * Math.min(1, dt * 14); eye.y += (eyeTo.y - eye.y) * Math.min(1, dt * 14);
      if (t > breath && sp < len * 0.5 && !gulp && !say) { breath = t + 3 + Math.random() * 4; for (var k = 0; k < 2; k++) bubble(m.x, m.y - k * len * 0.05, len * (0.018 + Math.random() * 0.012), S.h * 0.04); }
      /* the plants it swims through give way; ripples spread; sand settles */
      var L = S.L;
      for (i = 0; i < L.back.length; i++) K.bend(L.back[i], L.back[i].touch ? F : null, len, dt);
      for (i = 0; i < L.front.length; i++) K.bend(L.front[i], L.front[i].touch ? F : null, len, dt);
      var low = F.y > L.box.y1 - len * 0.6;
      for (i = 0; i < L.grass.length; i++) { var g = L.grass[i]; if (low || g.push) K.bend(g, low ? F : null, len, dt); }
      for (i = S.rip.length - 1; i >= 0; i--) { S.rip[i].t += dt; if (S.rip[i].t > 1.1) S.rip.splice(i, 1); }
      for (i = S.puff.length - 1; i >= 0; i--) { var q = S.puff[i]; q.vy += len * 0.6 * dt; q.x += q.vx * dt; q.y += q.vy * dt; q.vx *= Math.max(0, 1 - dt * 2); q.life -= dt * 0.8;
        if (q.y > L.ground(q.x)) { q.y = L.ground(q.x); q.vy = 0; } if (q.life <= 0) S.puff.splice(i, 1); }
      /* little is moving: 30 frames a second are enough */
      want = !dash && !S.food.length && !moving && !held && sp < len * 0.6 && !S.rip.length && !S.puff.length && !(act && (act.kind === 'air' || act.kind === 'forage') && act.wait > 0) && Math.abs(F.depth - depth) < 0.05 ? 31 : 15;
      frame(S, t, dt, aim, nib, true, eye);
    };
    /* the device cannot keep up: a coarser 3D fish, then a coarser tank, then the flat fish */
    var detail = function (lv) {
      if (lv >= 1 && S.G) S.G.ss = 1;
      if (lv === 2) { S.qs = 0.7; size(); }
      if (lv >= 3 && S.G) { S.G.dispose(); S.G = null; if (act && act.kind === 'glass') act = null; }
    };
    var tick = function (now) {
      if (!cv.isConnected) { off(); return; } /* signed in: the page moved on */
      requestAnimationFrame(tick);
      if (last && now - last < want) return; /* at most about 60 frames a second (30 when calm), also on fast screens */
      if (last) { var lv = gov.level; if (K.gov(gov, now - last, want) !== lv) detail(gov.level); }
      advance(now);
    };
    var onResize = function () { clearTimeout(rsz); rsz = setTimeout(function () {
      if (!cv.isConnected) { off(); return; } /* signed in (the still picture has no tick to notice it) */
      size(); if (calm) still(); }, 150); };
    var at = function (e) { var r = cv.getBoundingClientRect(); return { x: e.clientX - r.left, y: e.clientY - r.top }; };
    var onMove = function (e) {
      var q = at(e), now = performance.now();
      /* a fast flick close to the fish startles it (not more than once every 4 s) */
      if (prev && S.F && now - calmAt > 4000) {
        var v = Math.sqrt((q.x - prev.x) * (q.x - prev.x) + (q.y - prev.y) * (q.y - prev.y)) / Math.max(8, now - prev.at);
        if (v > 2.2 && K.near(S.F, prev, q, S.L.len * 1.6)) { calmAt = now; dash = { to: K.flee(S.F, q, S.L.box, S.L.len), run: now + 600, till: now + 1500 }; }
      }
      prev = { x: q.x, y: q.y, at: now }; ptr = q; ptrAt = now;
    };
    var onDown = function (e) {
      var q = at(e), L = S.L; prev = null; ptr = q; ptrAt = performance.now(); /* a tap is not a flick */
      if (e.button || (e.target && e.target.closest && e.target.closest(UI))) return; /* the card, the clock, a button: just follow */
      if (q.x < 0 || q.x > S.w || q.y > L.ground(q.x) - L.len * 0.1 || S.food.length > 16) return; /* only into the water */
      S.food = S.food.concat(K.pinch(clamp(q.x, L.len * 0.3, S.w - L.len * 0.3), L.surf, L.len, Math.random)); /* onto the surface above it */
    };
    var onOut = function (e) { if (!e.relatedTarget && e.pointerType === 'mouse') { ptr = null; prev = null; } }; /* the mouse left the window (a finger's last spot is kept) */
    var off = function () { if (S.G) { S.G.dispose(); S.G = null; } removeEventListener('resize', onResize); removeEventListener('pointermove', onMove); removeEventListener('pointerdown', onDown); document.removeEventListener('pointerout', onOut); };
    addEventListener('resize', onResize);
    if (calm) { still(); return true; }
    addEventListener('pointermove', onMove, { passive: true }); addEventListener('pointerdown', onDown, { passive: true }); document.addEventListener('pointerout', onOut);
    requestAnimationFrame(tick);
    return true;
  };
  return K;
})();
if (typeof module !== 'undefined' && module.exports) module.exports = LGT;
