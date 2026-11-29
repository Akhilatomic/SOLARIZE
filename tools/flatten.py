# Straighten ReNew's front-and-back panel photo into two flat panel pictures (front, back) like premier-neoblack(-back).png,
# and rebuild the left part of the back that the front panel hides, from the back's own visible cell columns.
import sys, numpy as np, fitz

src, outdir = sys.argv[1], sys.argv[2]
q = fitz.Pixmap(src)
A = np.frombuffer(q.samples, dtype=np.uint8).reshape(q.height, q.width, 4).astype(np.float32)

W, H = 560, 1125          # 1134 x 2278 mm panel
FRONT = [(357, 240), (1102, 160), (1029, 2142), (295, 2003)]   # TL TR BR BL in the photo
BACK = [(828, 190), (1572, 110), (1510, 2290), (777, 2151)]    # TL / BL hidden behind the front: same perspective, shifted

def homography(dst, srcq):
    M, b = [], []
    for (x, y), (u, v) in zip(dst, srcq):
        M.append([x, y, 1, 0, 0, 0, -u * x, -u * y]); b.append(u)
        M.append([0, 0, 0, x, y, 1, -v * x, -v * y]); b.append(v)
    h = np.linalg.solve(np.array(M, float), np.array(b, float))
    return np.append(h, 1).reshape(3, 3)

def warp(quad):
    Hm = homography([(0, 0), (W - 1, 0), (W - 1, H - 1), (0, H - 1)], quad)
    ys, xs = np.mgrid[0:H, 0:W].astype(np.float64)
    pts = np.stack([xs.ravel(), ys.ravel(), np.ones(xs.size)])
    u, v, w = Hm @ pts
    u, v = (u / w).reshape(H, W), (v / w).reshape(H, W)
    x0, y0 = np.floor(u).astype(int), np.floor(v).astype(int)
    fx, fy = (u - x0)[..., None], (v - y0)[..., None]
    x0c, y0c = np.clip(x0, 0, q.width - 2), np.clip(y0, 0, q.height - 2)
    p = lambda yy, xx: A[yy, xx]
    out = (p(y0c, x0c) * (1 - fx) * (1 - fy) + p(y0c, x0c + 1) * fx * (1 - fy) + p(y0c + 1, x0c) * (1 - fx) * fy + p(y0c + 1, x0c + 1) * fx * fy)
    return out, u, v

def inside(u, v, quad):
    # point-in-convex-quad test (quad listed clockwise in image coordinates)
    ok = np.ones(u.shape, bool)
    for i in range(4):
        (x1, y1), (x2, y2) = quad[i], quad[(i + 1) % 4]
        ok &= ((x2 - x1) * (v - y1) - (y2 - y1) * (u - x1)) >= 0
    return ok

def save(arr, name):
    a = np.clip(arr, 0, 255).astype(np.uint8)
    a[..., 3] = 255                                   # the panel is opaque edge to edge
    fitz.Pixmap(fitz.csRGB, W, H, np.ascontiguousarray(a).tobytes(), 1).save(outdir + '/' + name)

front, _, _ = warp(FRONT)
save(front, 'renew-front.png')

back, u, v = warp(BACK)
# the front panel, its frame and its shadow cover the back up to x ~ 252 on the straightened back (measured on renew-back-raw.png).
# The back's vertical cell gaps sit at x = 238, 343, 448 (105 px apart) and its rows 46 px apart: copy whole cells along that grid,
# so the rebuilt part ends on the cell gap at x = 343 and nothing is cut half-way through a cell.
frame = int(W * 0.022)
rebuilt = back.copy()
rebuilt[:, frame:343] = back[:, frame + 210:553]               # two cell columns to the right
# the middle row: the junction box and cable coil sit at x > 400, so take that row's cells three rows (138 px) higher, one column
# (105 px) to the right, up to the green tag at x = 400, then lay a smooth white bus line (rows 554-562) across to meet the real one
b0, b1, up = 534, 668, 138
rebuilt[b0:b1, frame:400] = back[b0 - up:b1 - up, frame + 105:505]
line = back[554:563, 250:276].mean(axis=1, keepdims=True)       # the bus line's own colour, row by row
rebuilt[554:563, frame:400] = np.repeat(line, 400 - frame, axis=1)
rebuilt[:, :frame] = back[:, W - frame:][:, ::-1]               # left frame = mirror of the right frame
save(rebuilt, 'renew-back.png')
save(back, 'renew-back-raw.png')
