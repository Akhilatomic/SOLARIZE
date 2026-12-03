/* Sign-in background: a deep forest drawn and animated on a canvas (assets/app54.js mounts it behind the glass card when no login photo is
   set). Layers back to front: sky (sun or moon glow, stars at night), a hazy ridge, three tree lines with drifting fog between them, light
   shafts with dust in them, tall trees that sway in the wind, big framing trunks, a hanging canopy and vines along the top, ferns and grass
   along the bottom, fireflies, falling leaves and now and then a flock of birds. The light follows the hour (LGF.phase): dawn, day, dusk,
   night. The pointer moves the layers a little (parallax). Built from a fixed seed, so the forest looks the same every time.
   Cost: the still layers are drawn once per size into their own canvases and only copied each frame; the canvas is capped at about two
   million pixels and 60 frames a second; the loop stops when the canvas leaves the page (signed in) and the browser pauses it in a
   hidden tab. When the computer asks for less motion: one still frame. No canvas: the caller keeps the old sunrise (LG.sceneSvg). */
var LGF = (function () {
  var K = {};
  /* dawn 05-08, day 08-16, dusk 16-19, night 19-05 */
  K.phase = function (h) { h = +h || 0; return h >= 5 && h < 8 ? 'dawn' : h >= 8 && h < 16 ? 'day' : h >= 16 && h < 19 ? 'dusk' : 'night'; };
  /* colours per phase: sky top / horizon, glow (rgba prefix), ridge, six tree depths far -> near, fog, light, firefly rgb, how many
     fireflies, stars, leaf colours, the light's place (x, y as parts of the screen) */
  K.PAL = {
    day: { sky: ['#cfe4d6', '#f6f2d2'], glow: 'rgba(255,248,214,', ridge: '#a8c6b4', tree: ['#8db3a0', '#679380', '#456e5b', '#2a4c3d', '#173226', '#0b1d15'],
      fog: 'rgba(234,246,232,', ray: 'rgba(255,248,215,', fly: [240, 255, 170], flies: 14, stars: 0, leaf: ['#6f9a3c', '#8fae46', '#b7b84d', '#c99a3b'], sun: [0.36, -0.1] },
    dawn: { sky: ['#e9c7b9', '#fbe9d6'], glow: 'rgba(255,212,170,', ridge: '#bcb2ad', tree: ['#a3a99b', '#7b8f7c', '#536d5a', '#324a3d', '#1b3026', '#0d1c16'],
      fog: 'rgba(250,234,222,', ray: 'rgba(255,222,186,', fly: [255, 228, 150], flies: 22, stars: 0, leaf: ['#7f8f3e', '#a9a24a', '#c98b3e', '#b5683a'], sun: [0.24, 0.02] },
    dusk: { sky: ['#e8a77c', '#f7d6aa'], glow: 'rgba(255,170,96,', ridge: '#b08f80', tree: ['#978a7a', '#6d7265', '#485848', '#2c3c32', '#192721', '#0c1712'],
      fog: 'rgba(250,212,178,', ray: 'rgba(255,184,110,', fly: [255, 214, 120], flies: 40, stars: 0, leaf: ['#9a7a34', '#c4873a', '#b0552f', '#7f8a3a'], sun: [0.7, 0.04] },
    night: { sky: ['#0b1826', '#1b3144'], glow: 'rgba(170,205,255,', ridge: '#1f3446', tree: ['#1d3240', '#182c34', '#13252a', '#0e1d20', '#091416', '#040b0c'],
      fog: 'rgba(110,150,175,', ray: 'rgba(175,205,255,', fly: [205, 255, 140], flies: 80, stars: 140, leaf: ['#2f4a3a', '#3d5a42', '#4a5a3a', '#2a3d33'], sun: [0.66, -0.06] }
  };
  /* a seeded random number generator (mulberry32): the same forest every time */
  K.rng = function (seed) { var a = seed >>> 0; return function () { a = (a + 0x6D2B79F5) >>> 0; var t = a; t = Math.imul(t ^ (t >>> 15), t | 1); t ^= t + Math.imul(t ^ (t >>> 7), t | 61); return ((t ^ (t >>> 14)) >>> 0) / 4294967296; }; };
  /* the canvas scale: up to 1.25 x the screen's pixels, and at most about 2.1 million canvas pixels */
  K.scale = function (w, h, dpr) { return Math.max(0.5, Math.min(dpr || 1, 1.25, Math.sqrt(2.1e6 / Math.max(1, w * h)))); };

  var TAU = Math.PI * 2;
  var mk = function (w, h) { var c = document.createElement('canvas'); c.width = Math.max(1, Math.ceil(w)); c.height = Math.max(1, Math.ceil(h)); return c; };
  /* '#rrggbb' or 'rgba(r,g,b,' -> [r,g,b]; mix(a, b, k) blends two colours */
  var rgb = function (c) { if (c.charAt(0) === '#') return [parseInt(c.substr(1, 2), 16), parseInt(c.substr(3, 2), 16), parseInt(c.substr(5, 2), 16)]; var m = c.match(/\d+/g); return [+m[0], +m[1], +m[2]]; };
  K.mix = function (a, b, k) { var x = rgb(a), y = rgb(b); return 'rgb(' + Math.round(x[0] + (y[0] - x[0]) * k) + ',' + Math.round(x[1] + (y[1] - x[1]) * k) + ',' + Math.round(x[2] + (y[2] - x[2]) * k) + ')'; };
  /* a leafy crown: puffs of many small leaves inside an ellipse (cx, cy, rx, ry), in three tones - dark, then a lighter half and a few
     highlights leaning towards the light (lx, ly = a direction) - so it reads as foliage, not as circles */
  function crown(c, cx, cy, rx, ry, leaf, dens, cols, lx, ly, R) {
    var puffs = Math.max(4, Math.round(rx * ry / (leaf * leaf * 9))), P = [], i, j;
    for (i = 0; i < puffs; i++) { var a = R() * TAU, r = Math.sqrt(R()); P.push([cx + Math.cos(a) * rx * r, cy + Math.sin(a) * ry * r, leaf * (2.2 + R() * 2.6)]); }
    var pass = function (col, share, bias) {
      c.fillStyle = col; c.beginPath();
      for (i = 0; i < P.length; i++) {
        var p = P[i], n = Math.round(dens * share * (0.7 + R() * 0.6));
        for (j = 0; j < n; j++) {
          var a2 = R() * TAU, r2 = Math.sqrt(R()) * p[2], x = p[0] + Math.cos(a2) * r2 + lx * bias * p[2], y = p[1] + Math.sin(a2) * r2 * 0.8 + ly * bias * p[2], l = leaf * (0.6 + R() * 0.8);
          c.moveTo(x + l, y); c.ellipse(x, y, l, l * 0.55, R() * Math.PI, 0, TAU);
        }
      }
      c.fill();
    };
    pass(cols[0], 1, 0); pass(cols[1], 0.45, 0.35); pass(cols[2], 0.14, 0.6);
  }

  /* a conifer: tiers of jagged branches down to a short trunk; x = centre, y = ground, h = height, w = widest */
  function pine(c, x, y, h, w, R) {
    var n = 5 + (R() * 4 | 0), top = y - h, tr = h * 0.07, i, p = [];
    for (i = 1; i <= n; i++) {
      var f = i / n, yy = top + (h - tr) * f, ww = w * (0.16 + 0.84 * Math.pow(f, 0.92)) * (0.86 + R() * 0.28) / 2;
      p.push([ww, yy, ww * (0.4 + R() * 0.14), yy - (h - tr) / n * (0.16 + R() * 0.12)]);
    }
    c.moveTo(x, top);
    for (i = 0; i < n; i++) { c.lineTo(x + p[i][0], p[i][1]); if (i < n - 1) c.lineTo(x + p[i][2], p[i][3]); }
    c.lineTo(x + w * 0.045, y - tr); c.lineTo(x + w * 0.05, y + 2); c.lineTo(x - w * 0.05, y + 2); c.lineTo(x - w * 0.045, y - tr);
    for (i = n - 1; i >= 0; i--) { c.lineTo(x - p[i][0] * (0.92 + R() * 0.16), p[i][1]); if (i > 0) c.lineTo(x - p[i - 1][2], p[i - 1][3]); }
    c.closePath();
  }
  /* a broadleaf tree: a tapering trunk and a crown of overlapping round clumps */
  function leafy(c, x, y, h, w, col, lite, R) {
    var cy = y - h * 0.6, tw = w * 0.06;
    c.fillStyle = col; c.beginPath();
    c.moveTo(x - tw, y + 2); c.quadraticCurveTo(x - tw * 0.55, cy + h * 0.25, x - tw * 0.35, cy); c.lineTo(x + tw * 0.35, cy); c.quadraticCurveTo(x + tw * 0.55, cy + h * 0.25, x + tw, y + 2); c.closePath(); c.fill();
    crown(c, x, cy - h * 0.08, w * 0.38, h * 0.24, Math.max(1.6, h * 0.018), 9, [col, K.mix(col, lite, 0.12), K.mix(col, lite, 0.24)], -0.3, -0.5, R);
  }
  /* a tall rainforest tree as its own small canvas (so it can sway): a long leaning trunk with two branches and a high crown */
  function tallSprite(h, w, col, lite, lx, R) {
    var cw = w * 1.5, cv = mk(cw * K._s, h * K._s), c = cv.getContext('2d'), x = cw / 2, y = h, tw = w * 0.07, lean = (R() - 0.5) * w * 0.12, cy = h * 0.2, i;
    c.setTransform(K._s, 0, 0, K._s, 0, 0);
    /* bark: lighter on the side facing the light */
    var bg = c.createLinearGradient(x - tw, 0, x + tw, 0); bg.addColorStop(lx < 0 ? 0 : 1, K.mix(col, lite, 0.2)); bg.addColorStop(0.5, col); bg.addColorStop(lx < 0 ? 1 : 0, K.mix(col, '#000000', 0.25));
    c.fillStyle = bg; c.beginPath();
    c.moveTo(x - tw, y); c.bezierCurveTo(x - tw, y - h * 0.4, x + lean - tw * 0.5, cy + h * 0.2, x + lean - tw * 0.35, cy); c.lineTo(x + lean + tw * 0.35, cy);
    c.bezierCurveTo(x + lean + tw * 0.5, cy + h * 0.2, x + tw, y - h * 0.4, x + tw, y); c.closePath();
    [[-1, 0.42], [1, 0.33]].forEach(function (b) { var by = h * b[1], bx = x + lean * (1 - b[1]); c.moveTo(bx, by + 4); c.quadraticCurveTo(bx + b[0] * w * 0.25, by - h * 0.02, bx + b[0] * w * 0.42, by - h * 0.09); c.lineTo(bx + b[0] * w * 0.4, by - h * 0.1 + 3); c.quadraticCurveTo(bx + b[0] * w * 0.22, by - h * 0.01, bx, by - 2); });
    c.fill();
    var cols = [K.mix(col, '#000000', 0.12), K.mix(col, lite, 0.14), K.mix(col, lite, 0.3)], leaf = Math.max(2.2, w * 0.03);
    crown(c, x + lean, cy - h * 0.02, w * 0.52, h * 0.11, leaf, 11, cols, lx, -0.6, R);
    [[-1, 0.42], [1, 0.33]].forEach(function (b) { crown(c, x + lean * (1 - b[1]) + b[0] * w * 0.42, h * b[1] - h * 0.1, w * 0.18, h * 0.035, leaf * 0.9, 10, cols, lx, -0.6, R); });
    return { cv: cv, w: cw, h: h };
  }
  /* a hanging clump of leaves for the canopy along the top (anchor at its top middle) */
  function clumpSprite(w, h, col, R) {
    var cv = mk(w * K._s, h * K._s), c = cv.getContext('2d'), i;
    c.setTransform(K._s, 0, 0, K._s, 0, 0); c.fillStyle = col; c.beginPath();
    for (i = 0; i < 150; i++) {
      var f = R(), px = w / 2 + (R() - 0.5) * w * (1 - f * 0.55), py = f * h * 0.9, a = (R() - 0.5) * 1.4 + Math.PI / 2, l = 6 + R() * 12, lw = l * 0.38;
      c.moveTo(px, py); c.quadraticCurveTo(px + Math.cos(a - 0.9) * lw, py + Math.sin(a - 0.9) * lw, px + Math.cos(a) * l, py + Math.sin(a) * l); c.quadraticCurveTo(px + Math.cos(a + 0.9) * lw, py + Math.sin(a + 0.9) * lw, px, py);
    }
    c.rect(w * 0.15, 0, w * 0.7, h * 0.12);
    c.fill();
    return { cv: cv, w: w, h: h };
  }
  /* soft fog: a strip of blurry blobs, twice as wide as the screen so it can drift and wrap */
  function fogStrip(w, h, rgba, dens, R) {
    var cv = mk(w * K._s, h * K._s), c = cv.getContext('2d'), i;
    c.setTransform(K._s, 0, 0, K._s, 0, 0);
    for (i = 0; i < 34; i++) {
      var x = R() * w, y = h * (0.35 + R() * 0.4), rx = w * (0.05 + R() * 0.09), ry = h * (0.25 + R() * 0.3), a = dens * (0.35 + R() * 0.65);
      for (var k = -1; k <= 1; k++) { /* drawn again a strip-width either side, so the seam does not show */
        var g = c.createRadialGradient(x + k * w, y, 0, x + k * w, y, rx);
        g.addColorStop(0, rgba + a + ')'); g.addColorStop(1, rgba + '0)');
        c.save(); c.translate(x + k * w, y); c.scale(1, ry / rx); c.translate(-(x + k * w), -y); c.fillStyle = g; c.fillRect(x + k * w - rx, y - rx, rx * 2, rx * 2); c.restore();
      }
    }
    c.globalCompositeOperation = 'destination-in'; var e = c.createLinearGradient(0, 0, 0, h); e.addColorStop(0, 'rgba(0,0,0,0)'); e.addColorStop(0.35, 'rgba(0,0,0,1)'); e.addColorStop(0.65, 'rgba(0,0,0,1)'); e.addColorStop(1, 'rgba(0,0,0,0)'); c.fillStyle = e; c.fillRect(0, 0, w, h);
    return { cv: cv, w: w, h: h };
  }

  /* build every still layer for a w x h screen */
  function build(S) {
    var W = S.w, H = S.h, P = S.pal, m = S.m, R = K.rng(20261203), L = {}, c, g, i;
    K._s = S.s;
    var layer = function (y0, y1) { var cv = mk((W + 2 * m) * S.s, (y1 - y0) * S.s), x = cv.getContext('2d'); x.setTransform(S.s, 0, 0, S.s, m * S.s, -y0 * S.s); return { cv: cv, c: x, y0: y0, y1: y1 }; };
    /* sky with the glow of the sun / moon, and stars at night */
    L.sky = layer(0, H); c = L.sky.c;
    g = c.createLinearGradient(0, 0, 0, H * 0.75); g.addColorStop(0, P.sky[0]); g.addColorStop(1, P.sky[1]); c.fillStyle = g; c.fillRect(-m, 0, W + 2 * m, H);
    var sx = W * P.sun[0], sy = H * P.sun[1];
    g = c.createRadialGradient(sx, sy, 0, sx, sy, H * 0.9); g.addColorStop(0, P.glow + '0.95)'); g.addColorStop(0.25, P.glow + '0.45)'); g.addColorStop(1, P.glow + '0)'); c.fillStyle = g; c.fillRect(-m, 0, W + 2 * m, H);
    if (P.stars) {
      for (i = 0; i < P.stars; i++) { c.fillStyle = 'rgba(235,242,255,' + (0.3 + R() * 0.6) + ')'; c.beginPath(); c.arc(R() * W, R() * H * 0.5, 0.4 + R() * 1.1, 0, TAU); c.fill(); }
      c.fillStyle = 'rgba(236,242,255,0.96)'; c.beginPath(); c.arc(sx, Math.max(sy, H * 0.1), 26, 0, TAU); c.fill();
    }
    /* the far ridge, lost in haze */
    L.ridge = layer(H * 0.3, H); c = L.ridge.c; c.fillStyle = P.ridge; c.beginPath(); c.moveTo(-m, H);
    var ph = [R() * TAU, R() * TAU, R() * TAU];
    for (i = -m; i <= W + m; i += 8) c.lineTo(i, H * 0.5 - Math.sin(i / W * 3.1 + ph[0]) * H * 0.05 - Math.sin(i / W * 7.3 + ph[1]) * H * 0.022 - Math.sin(i / W * 17 + ph[2]) * H * 0.008);
    c.lineTo(W + m, H); c.closePath(); c.fill();
    /* three tree lines, smaller and paler the further away, each fading into fog at its foot */
    var lines = [[0.6, 0.08, 0.16, 90, 0.035, 0], [0.71, 0.16, 0.3, 48, 0.06, 0.25], [0.84, 0.34, 0.58, 20, 0.1, 0.4]];
    lines.forEach(function (t, k) {
      var base = H * t[0], lay = layer(base - H * t[2] - 4, H), lite = P.ray + '1)'; c = lay.c;
      for (var j = 0; j < t[3]; j++) {
        var x = -m + (W + 2 * m) * (j + R() * 0.9) / t[3], hh = H * (t[1] + R() * (t[2] - t[1])), ww = hh * (0.32 + R() * 0.16), b = base + R() * H * 0.035;
        var col = K.mix(P.tree[k], R() < 0.5 ? P.fog + '1)' : '#000000', R() * 0.1);
        if (R() < t[5]) leafy(c, x, b, hh, hh * (0.55 + R() * 0.2), col, lite, R); else { c.fillStyle = col; c.beginPath(); pine(c, x, b, hh, ww, R); c.fill(); }
      }
      /* the forest floor of this line: fades in under the trees instead of a hard edge */
      g = c.createLinearGradient(0, base, 0, base + H * 0.06); g.addColorStop(0, K.mix(P.tree[k], '#000000', 0) .replace('rgb', 'rgba').replace(')', ',0)')); g.addColorStop(1, P.tree[k]); c.fillStyle = g; c.fillRect(-m, base, W + 2 * m, H - base);
      /* haze: the tops catch the light, the feet sink into fog */
      c.globalCompositeOperation = 'source-atop';
      g = c.createLinearGradient(0, base - H * t[2], 0, base); g.addColorStop(0, P.ray + (0.1 - k * 0.02) + ')'); g.addColorStop(1, P.ray + '0)'); c.fillStyle = g; c.fillRect(-m, base - H * t[2] - 4, W + 2 * m, H * t[2] + 4);
      c.globalCompositeOperation = 'source-over';
      g = c.createLinearGradient(0, base - H * 0.08, 0, base + H * 0.05); g.addColorStop(0, P.fog + '0)'); g.addColorStop(1, P.fog + (0.34 - k * 0.1) + ')'); c.fillStyle = g; c.fillRect(-m, base - H * 0.08, W + 2 * m, H * 0.13 + H - base);
      L['t' + k] = lay;
    });
    /* tall trees that sway: sprites, placed so the middle stays open where the light comes in */
    L.tall = [];
    var xs = [0.04, 0.17, 0.3, 0.55, 0.68, 0.82, 0.95];
    xs.forEach(function (fx) {
      var hh = H * (0.95 + R() * 0.25), ww = hh * (0.26 + R() * 0.1);
      var sp = tallSprite(hh, ww, P.tree[3], P.ray + '1)', W * fx < sx ? -1 : 1, R);
      sp.x = W * fx + (R() - 0.5) * W * 0.04; sp.y = H * (0.97 + R() * 0.04); sp.ph = R() * TAU; sp.amp = 0.006 + R() * 0.006; sp.f = 0.35 + R() * 0.25;
      L.tall.push(sp);
    });
    /* big trunks framing the scene, and the dark ground */
    L.front = layer(0, H); c = L.front.c; c.fillStyle = P.tree[4]; c.beginPath();
    [[-0.02, 0.09, 0.01], [0.91, 0.12, -0.015], [1.0, 0.06, 0]].forEach(function (t) {
      var x = W * t[0], w = W * t[1] * 0.5, lean = W * t[2];
      c.moveTo(x - w, H + 4); c.bezierCurveTo(x - w * 0.9, H * 0.6, x - w * 0.75 + lean, H * 0.25, x - w * 0.7 + lean, -4); c.lineTo(x + w * 0.7 + lean, -4);
      c.bezierCurveTo(x + w * 0.75 + lean, H * 0.25, x + w * 0.9, H * 0.6, x + w, H + 4); c.closePath();
      /* buttress roots */
      c.moveTo(x - w * 2.2, H + 4); c.quadraticCurveTo(x - w * 1.1, H * 0.93, x - w * 0.8, H * 0.78); c.lineTo(x + w * 0.8, H * 0.78); c.quadraticCurveTo(x + w * 1.1, H * 0.93, x + w * 2.2, H + 4); c.closePath();
    });
    c.moveTo(-m, H * 0.94); for (i = -m; i <= W + m; i += 20) c.lineTo(i, H * (0.93 + Math.sin(i * 0.013 + 2) * 0.012 + R() * 0.006)); c.lineTo(W + m, H + 4); c.lineTo(-m, H + 4); c.closePath();
    c.fill();
    /* moss light on the trunks' lit side */
    c.globalCompositeOperation = 'source-atop'; g = c.createLinearGradient(0, 0, W, 0); g.addColorStop(0, 'rgba(120,160,110,0.12)'); g.addColorStop(0.12, 'rgba(0,0,0,0)'); c.fillStyle = g; c.fillRect(-m, 0, W + 2 * m, H); c.globalCompositeOperation = 'source-over';
    /* the canopy hanging from the top */
    L.clumps = [];
    for (i = 0; i < 9; i++) {
      var fx = i / 8, big = fx < 0.12 || fx > 0.85, cw = W * (big ? 0.22 : 0.12) * (0.8 + R() * 0.4), chh = H * (big ? 0.3 : 0.14) * (0.7 + R() * 0.5);
      var cl = clumpSprite(cw, chh, P.tree[i % 2 ? 4 : 5], R); cl.x = W * fx + (R() - 0.5) * W * 0.05; cl.ph = R() * TAU; cl.amp = 0.02 + R() * 0.02; L.clumps.push(cl);
    }
    /* light shafts: two sets that breathe out of step, at half resolution */
    var rs = 0.5, mkRays = function (pick) {
      var cv = mk(W * rs, H * rs), x = cv.getContext('2d'); x.setTransform(rs, 0, 0, rs, 0, 0);
      var n = 9;
      for (var j = 0; j < n; j++) {
        if (j % 2 !== pick) continue;
        var a = -0.5 + j / (n - 1) * 0.95 + (R() - 0.5) * 0.06, len = H * 1.35, w0 = 6 + R() * 10, w1 = 60 + R() * 140, al = (P.stars ? 0.14 : 0.34) * (0.5 + R() * 0.7);
        var ex = sx + Math.sin(a) * len, ey = sy + Math.cos(a) * len, nx = Math.cos(a), ny = -Math.sin(a);
        var gg = x.createLinearGradient(sx, sy, ex, ey); gg.addColorStop(0, P.ray + '0)'); gg.addColorStop(0.18, P.ray + al + ')'); gg.addColorStop(0.7, P.ray + al * 0.45 + ')'); gg.addColorStop(1, P.ray + '0)');
        x.fillStyle = gg; x.beginPath(); x.moveTo(sx - nx * w0, sy - ny * w0); x.lineTo(sx + nx * w0, sy + ny * w0); x.lineTo(ex + nx * w1, ey + ny * w1); x.lineTo(ex - nx * w1, ey - ny * w1); x.closePath(); x.fill();
      }
      return cv;
    };
    L.raysA = mkRays(0); L.raysB = mkRays(1);
    /* fog bands: far, middle, ground */
    L.fog = [[H * 0.52, H * 0.2, 0.42, 4], [H * 0.66, H * 0.22, 0.32, 7], [H * 0.82, H * 0.26, 0.24, 12]].map(function (f) { var s = fogStrip(W * 1.6, f[1], P.fog, f[2], R); s.y = f[0] - f[1] / 2; s.v = f[3]; return s; });
    /* edges darkened, so the card and the clearing stand out */
    L.vig = mk(W * S.s, H * S.s); c = L.vig.getContext('2d'); c.setTransform(S.s, 0, 0, S.s, 0, 0);
    g = c.createRadialGradient(W * 0.42, H * 0.5, H * 0.25, W * 0.5, H * 0.5, Math.max(W, H) * 0.85); g.addColorStop(0, 'rgba(0,0,0,0)'); g.addColorStop(1, 'rgba(0,8,4,' + (P.stars ? 0.6 : 0.42) + ')'); c.fillStyle = g; c.fillRect(0, 0, W, H);
    /* moving things */
    var lowCount = W * H < 700000;
    L.flies = []; for (i = 0; i < Math.round(P.flies * (lowCount ? 0.5 : 1)); i++) L.flies.push({ x: R() * W, y: H * (0.35 + R() * 0.6), ax: 20 + R() * 60, ay: 10 + R() * 40, fx: 0.05 + R() * 0.15, fy: 0.07 + R() * 0.18, p: R() * TAU, b: 0.6 + R() * 1.6, s: 0.5 + R() * 0.8 });
    L.motes = []; for (i = 0; i < (lowCount ? 30 : 60); i++) { var ma = -0.45 + R() * 0.85, md = H * (0.15 + R() * 0.8); L.motes.push({ x: sx + Math.sin(ma) * md, y: sy + Math.cos(ma) * md, r: 0.5 + R() * 1.2, p: R() * TAU, v: 2 + R() * 5 }); }
    L.leaves = []; for (i = 0; i < (lowCount ? 10 : 22); i++) L.leaves.push(newLeaf(W, H, R, true, P));
    L.ferns = []; for (i = 0; i < Math.round(W / 60); i++) L.ferns.push({ x: R() * W, n: 4 + (R() * 4 | 0), len: H * (0.08 + R() * 0.1), p: R() * TAU, back: R() < 0.45 });
    L.bokeh = []; for (i = 0; i < 7; i++) L.bokeh.push({ x: R() * W, y: R() * H, r: H * (0.03 + R() * 0.05), vx: 3 + R() * 6, vy: (R() - 0.5) * 4, p: R() * TAU });
    L.grass = []; for (i = 0; i < Math.round(W / 9); i++) L.grass.push({ x: R() * W, len: H * (0.02 + R() * 0.05), bend: (R() - 0.5) * 12, w: 1.5 + R() * 2, p: R() * TAU });
    L.vines = []; for (i = 0; i < 6; i++) L.vines.push({ x: W * (0.08 + R() * 0.84), len: H * (0.12 + R() * 0.3), p: R() * TAU });
    L.glow = mk(32, 32); c = L.glow.getContext('2d'); g = c.createRadialGradient(16, 16, 0, 16, 16, 16);
    g.addColorStop(0, 'rgba(' + P.fly + ',1)'); g.addColorStop(0.25, 'rgba(' + P.fly + ',0.55)'); g.addColorStop(1, 'rgba(' + P.fly + ',0)'); c.fillStyle = g; c.fillRect(0, 0, 32, 32);
    L.R = R; L.sx = sx; L.sy = sy;
    return L;
  }
  function newLeaf(W, H, R, anywhere, P) {
    return { x: R() * W * 1.1 - W * 0.05, y: anywhere ? R() * H : -20 - R() * H * 0.3, s: 4 + R() * 5, rot: R() * TAU, spin: (R() - 0.5) * 2.4, flip: R() * TAU, fs: 1 + R() * 2.5, vy: 14 + R() * 22, sw: R() * TAU, col: P.leaf[(R() * P.leaf.length) | 0] };
  }

  /* draw one frame at time t (seconds) */
  function frame(S, t, dt) {
    var c = S.ctx, L = S.L, W = S.w, H = S.h, P = S.pal, m = S.m, s = S.s, i;
    var wind = 0.55 + 0.3 * Math.sin(t * 0.13) + 0.25 * Math.sin(t * 0.051 + 1.3) * Math.sin(t * 0.31);
    S.px += (S.tx - S.px) * Math.min(1, dt * 2.5); S.py += (S.ty - S.py) * Math.min(1, dt * 2.5);
    var off = function (d) { return [-m + S.px * 18 * d, S.py * 8 * d]; };
    var blit = function (l, d) { var o = off(d); c.drawImage(l.cv, 0, 0, l.cv.width, l.cv.height, o[0], l.y0 + o[1], W + 2 * m, l.y1 - l.y0); };
    c.setTransform(s, 0, 0, s, 0, 0); c.globalCompositeOperation = 'source-over'; c.globalAlpha = 1;
    blit(L.sky, 0);
    if (P.stars) { for (i = 0; i < 14; i++) { var sr = (i * 9301 + 49297) % 233280 / 233280, tw = 0.5 + 0.5 * Math.sin(t * (1 + sr * 2) + i); c.fillStyle = 'rgba(240,246,255,' + tw * 0.8 + ')'; c.fillRect(W * ((i * 0.618) % 1), H * 0.42 * sr, 1.6, 1.6); } }
    blit(L.ridge, 0.08);
    var fog = function (f, d) { var o = off(d), x = -((t * f.v * (0.6 + wind * 0.5)) % f.w); c.globalAlpha = 0.85 + 0.15 * Math.sin(t * 0.2 + f.v); c.drawImage(f.cv, x + o[0] + m, f.y + o[1], f.w, f.h); c.drawImage(f.cv, x + f.w + o[0] + m, f.y + o[1], f.w, f.h); c.globalAlpha = 1; };
    fog(L.fog[0], 0.12);
    blit(L.t0, 0.18);
    /* birds over the far trees */
    birds(S, t, dt);
    fog(L.fog[1], 0.28);
    blit(L.t1, 0.32);
    blit(L.t2, 0.5);
    /* tall trees sway from their roots */
    var o = off(0.7);
    for (i = 0; i < L.tall.length; i++) {
      var tt = L.tall[i], ang = tt.amp * Math.sin(t * tt.f + tt.ph) * (0.6 + wind * 0.8);
      c.save(); c.translate(tt.x + o[0] + m, tt.y + o[1]); c.rotate(ang); c.drawImage(tt.cv, -tt.w / 2, -tt.h, tt.w, tt.h); c.restore();
    }
    /* light shafts and the dust floating in them: in front of the tall trees, so the light hangs in the air */
    c.globalCompositeOperation = 'screen';
    o = off(0.4);
    c.globalAlpha = 0.55 + 0.45 * Math.sin(t * 0.21); c.drawImage(L.raysA, o[0] + m, o[1], W, H);
    c.globalAlpha = 0.55 + 0.45 * Math.sin(t * 0.16 + 2.1); c.drawImage(L.raysB, o[0] + m, o[1], W, H);
    c.globalAlpha = 1; c.fillStyle = P.ray + '0.9)';
    for (i = 0; i < L.motes.length; i++) {
      var d = L.motes[i]; d.y += d.v * dt * 0.3; d.x += Math.sin(t * 0.3 + d.p) * dt * 3 + wind * dt * 2;
      if (d.y > H) { d.y = L.sy + H * 0.15; d.x = L.sx + (L.R() - 0.5) * H * 0.4; }
      c.globalAlpha = 0.25 + 0.55 * (0.5 + 0.5 * Math.sin(t * 1.3 + d.p)); c.beginPath(); c.arc(d.x + o[0] + m, d.y + o[1], d.r, 0, TAU); c.fill();
    }
    c.globalAlpha = 1; c.globalCompositeOperation = 'source-over';
    fog(L.fog[2], 0.8);
    blit(L.front, 1);
    /* vines and the canopy along the top */
    o = off(0.95);
    c.strokeStyle = P.tree[5]; c.lineWidth = 1.6; c.lineCap = 'round'; c.beginPath();
    for (i = 0; i < L.vines.length; i++) { var v = L.vines[i], sw = Math.sin(t * 0.6 + v.p) * 10 * (0.5 + wind); c.moveTo(v.x + o[0] + m, -2); c.quadraticCurveTo(v.x + o[0] + m + sw * 0.4, v.len * 0.5, v.x + o[0] + m + sw, v.len); }
    c.stroke();
    for (i = 0; i < L.clumps.length; i++) {
      var cl = L.clumps[i]; c.save(); c.translate(cl.x + o[0] + m, -6 + o[1]); c.rotate(cl.amp * Math.sin(t * 0.5 + cl.ph) * (0.6 + wind)); c.drawImage(cl.cv, -cl.w / 2, 0, cl.w, cl.h); c.restore();
    }
    /* ferns and grass along the bottom */
    o = off(1.1);
    [true, false].forEach(function (back) {
      c.fillStyle = back ? K.mix(P.tree[4], P.ray + '1)', 0.08) : P.tree[5]; c.strokeStyle = c.fillStyle; c.lineWidth = 1.2; c.lineCap = 'round';
      var stems = new Path2D(), lvs = new Path2D();
      for (var i2 = 0; i2 < L.ferns.length; i2++) {
        var fe = L.ferns[i2]; if (fe.back !== back) continue;
        var fsw = Math.sin(t * 0.8 + fe.p) * 0.08 * (0.5 + wind), sc = back ? 0.8 : 1;
        for (var k = 0; k < fe.n; k++) {
          var a0 = -1.25 + 2.5 * (k + 0.5) / fe.n + fsw, px = fe.x + o[0] * sc + m, py = H + 4 + o[1], ln = fe.len * sc * (0.75 + 0.25 * Math.cos(a0)), seg = 11;
          stems.moveTo(px, py);
          for (var q = 1; q <= seg; q++) {
            var f = q / seg, an = a0 + Math.sign(a0 || 1) * f * f * 0.95, nx = px + Math.sin(an) * ln / seg, ny = py - Math.cos(an) * ln / seg;
            stems.lineTo(nx, ny);
            /* a pair of leaflets, shorter towards the tip, pointing forward */
            var lf = (1 - f * 0.85) * ln * 0.13 + 1.2, wd = lf * 0.32;
            for (var sd = -1; sd <= 1; sd += 2) {
              var la = an + sd * 1.15, tx = nx + Math.sin(la) * lf, ty = ny - Math.cos(la) * lf, mx = (nx + tx) / 2, my = (ny + ty) / 2, ox = Math.cos(la) * wd, oy = Math.sin(la) * wd;
              lvs.moveTo(nx, ny); lvs.quadraticCurveTo(mx + ox, my + oy, tx, ty); lvs.quadraticCurveTo(mx - ox, my - oy, nx, ny);
            }
            px = nx; py = ny;
          }
        }
      }
      c.stroke(stems); c.fill(lvs);
    });
    c.fillStyle = P.tree[5]; c.beginPath();
    for (i = 0; i < L.grass.length; i++) {
      var gr = L.grass[i], gx = gr.x + o[0] + m, gy = H + 4 + o[1], tip = gr.bend + Math.sin(t * 1.1 + gr.p) * 4 * (0.4 + wind);
      c.moveTo(gx - gr.w, gy); c.quadraticCurveTo(gx + tip * 0.3, gy - gr.len * 0.6, gx + tip, gy - gr.len); c.quadraticCurveTo(gx + tip * 0.3 + gr.w * 0.6, gy - gr.len * 0.6, gx + gr.w, gy); c.closePath();
    }
    c.fill();
    /* falling leaves, tumbling */
    for (i = 0; i < L.leaves.length; i++) {
      var lf2 = L.leaves[i]; lf2.y += lf2.vy * dt; lf2.x += (Math.sin(t * 0.9 + lf2.sw) * 18 + wind * 22) * dt; lf2.rot += lf2.spin * dt; lf2.flip += lf2.fs * dt;
      if (lf2.y > H + 20 || lf2.x > W + 40) L.leaves[i] = newLeaf(W, H, L.R, false, P);
      c.save(); c.translate(lf2.x, lf2.y); c.rotate(lf2.rot); c.scale(Math.cos(lf2.flip), 1); c.fillStyle = lf2.col; c.beginPath();
      c.moveTo(0, -lf2.s); c.quadraticCurveTo(lf2.s * 0.75, 0, 0, lf2.s); c.quadraticCurveTo(-lf2.s * 0.75, 0, 0, -lf2.s); c.fill(); c.restore();
    }
    /* fireflies */
    c.globalCompositeOperation = 'lighter'; o = off(0.9);
    for (i = 0; i < L.flies.length; i++) {
      var fl = L.flies[i], bl = Math.pow(Math.max(0, Math.sin(t * fl.b + fl.p)), 3);
      if (bl < 0.02) continue;
      var fx2 = fl.x + Math.sin(t * fl.fx + fl.p) * fl.ax + Math.sin(t * fl.fx * 2.3) * fl.ax * 0.3 + o[0] + m, fy2 = fl.y + Math.cos(t * fl.fy + fl.p) * fl.ay + o[1], sz = 22 * fl.s;
      c.globalAlpha = bl; c.drawImage(L.glow, fx2 - sz / 2, fy2 - sz / 2, sz, sz);
    }
    /* out-of-focus specks of light drifting close to the eye */
    for (i = 0; i < L.bokeh.length; i++) {
      var bk = L.bokeh[i]; bk.x += (bk.vx + wind * 4) * dt; bk.y += bk.vy * dt + Math.sin(t * 0.4 + bk.p) * dt * 3;
      if (bk.x - bk.r > W) { bk.x = -bk.r; bk.y = L.R() * H; }
      c.globalAlpha = (P.stars ? 0.1 : 0.13) * (0.6 + 0.4 * Math.sin(t * 0.5 + bk.p)); c.drawImage(L.glow, bk.x - bk.r + S.px * 30, bk.y - bk.r + S.py * 14, bk.r * 2, bk.r * 2);
    }
    c.globalAlpha = 1; c.globalCompositeOperation = 'source-over';
    c.setTransform(1, 0, 0, 1, 0, 0); c.drawImage(L.vig, 0, 0);
  }
  /* a flock now and then: a few birds beating their wings, crossing the far sky */
  function birds(S, t, dt) {
    var L = S.L, c = S.ctx, W = S.w, H = S.h, R = L.R;
    if (S.pal.stars) return;
    if (!L.flock) { L.next = L.next == null ? t + 3 : L.next; if (t < L.next) return; var n = 3 + (R() * 4 | 0), b = []; for (var i = 0; i < n; i++) b.push({ dx: -i * (18 + R() * 14), dy: (i % 2 ? 1 : -1) * i * (5 + R() * 5), p: R() * TAU, s: 5 + R() * 3 }); L.flock = { x: -40, y: H * (0.16 + R() * 0.16), v: 55 + R() * 35, b: b }; }
    var f = L.flock; f.x += f.v * dt; f.y += Math.sin(t * 0.7) * dt * 6;
    c.strokeStyle = S.pal.tree[2]; c.lineWidth = 1.4; c.lineCap = 'round'; c.globalAlpha = 0.75; c.beginPath();
    f.b.forEach(function (b) { var x = f.x + b.dx, y = f.y + b.dy, k = Math.sin(t * 9 + b.p) * b.s * 0.7; c.moveTo(x - b.s, y - k); c.quadraticCurveTo(x - b.s * 0.45, y - b.s * 0.3, x, y); c.quadraticCurveTo(x + b.s * 0.45, y - b.s * 0.3, x + b.s, y - k); });
    c.stroke(); c.globalAlpha = 1;
    if (f.x - 200 > W) { L.flock = null; L.next = t + 18 + R() * 25; }
  }

  /* put the forest in el (fills it); hour = the light. Returns false when there is no canvas (the caller keeps its fallback). */
  K.mount = function (el, hour) {
    var cv = document.createElement('canvas'), ctx = cv.getContext && cv.getContext('2d');
    if (!ctx) return false;
    cv.className = 'lgx-forest'; cv.setAttribute('aria-hidden', 'true');
    el.appendChild(cv);
    var calm = false; try { calm = matchMedia('(prefers-reduced-motion: reduce)').matches; } catch (e) { }
    var S = { ctx: ctx, pal: K.PAL[K.phase(hour)], m: 40, px: 0, py: 0, tx: 0, ty: 0 }, last = 0, t0 = 0, raf = 0, rsz = 0;
    var size = function () {
      var w = el.clientWidth || innerWidth, h = el.clientHeight || innerHeight;
      S.w = w; S.h = h; S.s = K.scale(w, h, window.devicePixelRatio);
      cv.width = Math.round(w * S.s); cv.height = Math.round(h * S.s);
      S.L = build(S);
    };
    size();
    var tick = function (now) {
      if (!cv.isConnected) { removeEventListener('resize', onResize); removeEventListener('pointermove', onMove); return; } /* signed in: the page moved on */
      raf = requestAnimationFrame(tick);
      if (!t0) t0 = now;
      if (last && now - last < 15) return; /* at most about 60 frames a second, also on fast screens */
      var dt = last ? Math.min(0.05, (now - last) / 1000) : 0.016; last = now;
      frame(S, (now - t0) / 1000 + 20, dt);
    };
    var onResize = function () { clearTimeout(rsz); rsz = setTimeout(function () {
      if (!cv.isConnected) { removeEventListener('resize', onResize); return; } /* signed in (the still picture has no tick to notice it) */
      size(); if (calm) frame(S, 26, 0.016); }, 150); };
    var onMove = function (e) { S.tx = (e.clientX / (S.w || 1)) * 2 - 1; S.ty = (e.clientY / (S.h || 1)) * 2 - 1; };
    addEventListener('resize', onResize);
    if (calm) { frame(S, 26, 0.016); return true; }
    addEventListener('pointermove', onMove, { passive: true });
    raf = requestAnimationFrame(tick);
    return true;
  };
  return K;
})();
if (typeof module !== 'undefined' && module.exports) module.exports = LGF;
