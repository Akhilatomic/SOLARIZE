# Sign-in Wallpapers Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Admins keep a gallery of sign-in wallpapers (plus the built-in goldfish tank); each device shows the next switched-on one each time the sign-in page opens.

**Architecture:** New table `login_walls` (one row per wallpaper, file in public `uploads/`), three admin actions in `handle_settings` (api/ops.php), `branding()` sends the switched-on list to the sign-in page, a pure picker `LG.wallPick` chooses the next one per browser. Recycle bin learns files kept in the public uploads folder.

**Tech Stack:** PHP 8 + SQLite (no build step), vanilla JS, Node test runner, PHP curl API tests.

**Spec:** docs/superpowers/specs/2026-12-06-signin-wallpapers-design.md

## Global Constraints
- Admin only for every wallpaper write (403 "Admin only" otherwise); max 20 wallpapers ("Up to 20 wallpapers — delete one first").
- Uploads through `sec_upload($fl, ['image'], 8)`; stored as `uploads/login-bg-<10 hex>.<ext>`.
- Darkness 0–80 (default 35); `shown` 0/1.
- Deletes go through the Recycle bin, kind `Sign-in wallpaper`.
- SCHEMA_VERSION 93 → 94. Bump `?v=` on every changed asset in index.html.
- Rotation order: tank first (if on), then wallpapers by id ascending. Nothing on → tank.
- UI: Apple-like light theme, monochrome line icons, new CSS prefix `.swp-` (checked free in app.css/app2.css/login.css).

## Review Focus
1. A wallpaper deleted on one device while another device remembers it as "last shown" → the picker starts again from the first item (test in Task 2).
2. Old single photo set before the change → shows up as wallpaper #1, not lost (test in Task 1).
3. Restoring a deleted wallpaper from the Recycle bin brings the file back to `uploads/` and it shows again (test in Task 1).
4. A huge phone photo (e.g. 12 MB, 4000×3000) → shrunk in the browser to ≤2560 px JPEG before upload (browser check in Task 5).
5. A wallpaper file missing on disk (deleted by hand) → left out of the sign-in list, no broken background (test in Task 1).

---

### Task 1: Server — table, migration, actions, branding, Recycle bin

**Files:**
- Modify: `api/lib.php` (SCHEMA_VERSION, migrate(), defaults()['login'], branding())
- Modify: `api/ops.php` (handle_settings: replace upload_bg/remove_bg)
- Modify: `api/trash.php` (TRASH_PUB_COLS, trash_put, trash_restore, trash_purge_row)
- Modify: `api.php` GET whitelist (`settings/walls`)
- Test: `tests/signin_walls_test.php` (add to `tests/run_api.sh`)

**Interfaces:**
- Produces: `branding()` → `['tagline' => string, 'tank' => bool, 'walls' => [['id' => int, 'url' => 'uploads/<file>?v=<mtime>', 'dim' => int], ...]]` (shown + file present, id ascending).
- Produces: `GET settings/walls` → `{tank: bool, walls: [{id, url, dim, shown, added_by, created}]}` (all rows, admin + settings readers).
- Produces: `POST settings/wall_add` (multipart `file`) → `{ok, wall: {...}, brand}`; `POST settings/wall_set {id, shown?, dim?}` (`id: 'tank'` takes only `shown`) → `{ok, brand}`; `POST settings/wall_del {id}` → `{ok, trash_id, brand}`.
- Produces: `pub_dir()` in trash.php = `dirname(__DIR__) . '/uploads'`.

- [ ] Step 1: Write `tests/signin_walls_test.php` (harness like tests/disc_type_test.php; argv[2] = sqlite path) asserting: non-admin wall_add → 403; admin adds 2 PNGs (made with GD-free bytes: a tiny valid PNG constant) → walls list has 2, shown=1, dim=35; branding via `auth/status` lists both with `uploads/login-bg-` urls; wall_set dim 90 → stored 80; wall_set shown 0 → left out of `auth/status` brand.walls but in settings/walls; `wall_set {id:'tank', shown:0}` → brand.tank false; 21st add refused 400; wall_del → row gone, file gone from uploads/, `trash/list` has kind `Sign-in wallpaper`; `trash/restore` → row and file back, url served 200; a row whose file was removed by hand is left out of brand.walls; legacy: write settings login `{"bg":"login-bg-old.png"}` + file, set `PRAGMA user_version=93`, next request migrates it into a wallpaper row and clears bg.
- [ ] Step 2: Run `bash tests/run_api.sh` subset (PORT=8097, only this test) → FAIL (unknown action).
- [ ] Step 3: Implement. Table `login_walls(id INTEGER PRIMARY KEY AUTOINCREMENT, file TEXT, shown INTEGER DEFAULT 1, dim INTEGER DEFAULT 35, added_by TEXT DEFAULT '', created TEXT DEFAULT CURRENT_TIMESTAMP)`; v94 migration moves a legacy `login.bg` (file present, not already a row) in with its dim, then saves login without bg/dim. `defaults()['login'] = ['tagline' => 'Max speed CRM', 'tank' => 1]`. settings save `login` keeps `tank`, cleans tagline (80 chars). trash: `TRASH_PUB_COLS = ['login_walls' => 'file']`, moved files listed in `data.pub`, restored to pub_dir(), purged with the rest.
- [ ] Step 4: Run the test → all ok; run the full `bash tests/run_api.sh` → no new failures (feas_pop "soonest first" is a known pre-existing failure).
- [ ] Step 5: Commit "Sign-in wallpapers: gallery table, admin actions, Recycle bin for public files".

### Task 2: Pure picker `LG.wallPick`

**Files:** Modify `assets/app53.js`; Test `tests/login.test.js`.

**Interfaces:**
- Produces: `LG.wallList(brand) -> [{k:'tank'} | {k:'w<id>', url, dim}]` and `LG.wallPick(list, lastKey) -> item` (next after lastKey, wrapping; first when lastKey unknown/absent; `{k:'tank'}` when list empty).

- [ ] Step 1: Tests: list order tank-first then walls; tank off → walls only; empty → pick gives tank; pick after last wraps to first; unknown lastKey → first; single item → same each time; dim clamped 0–80 in wallList.
- [ ] Step 2: `node --test tests/login.test.js` → FAIL.
- [ ] Step 3: Implement in app53.js (pure, no DOM).
- [ ] Step 4: `node --test tests/*.test.js` → PASS.
- [ ] Step 5: Commit.

### Task 3: Sign-in page rotation

**Files:** Modify `assets/app54.js` (lgView), `assets/login.css`.

**Interfaces:** Consumes `LG.wallList`, `LG.wallPick`; localStorage `lgWall` = key last shown (not on the first-run setup screen).

- [ ] Step 1: lgView: `pick = LG.wallPick(LG.wallList(brand), stored)`; store `pick.k`; photo = pick.url; dim = pick.dim/100; tank when `pick.k === 'tank'`.
- [ ] Step 2: Photo fades in after it loads (`.lgx-bg.photo` starts transparent over the tank water colour `#2b97ad`, class `in` added on `Image.onload`; no fade with reduced motion).
- [ ] Step 3: Browser check: three page loads show tank → wall 1 → wall 2 → tank. Commit.

### Task 4: Settings gallery

**Files:** Modify `assets/app2.js` (company pane card + handlers), `assets/app2.css` (`.swp-*`), `assets/app67.js` (audit labels).

**Interfaces:** Consumes Task 1 actions. Produces `swpShrink(file) -> Promise<Blob>` (longest side ≤ 2560, JPEG 0.86; passes through a file already ≤ 2560 px and ≤ 900 KB).

- [ ] Step 1: Card "Sign-in wallpapers": hint line, Add wallpapers (multi-file picker, sequential uploads with a "Uploading 2 of 5…" line), tile grid (16:10 thumbs, lazy `<img>`), tank tile (still picture `assets/login/tank-still.jpg`, "Built in" note, switch only), photo tiles (switch, darkness range with live overlay, saved on change, Delete → ask → wall_del, toast "Moved to the Recycle bin"), tagline field + Save. Non-admin: view only (no buttons).
- [ ] Step 2: Audit labels: `settings/wall_add` "added a sign-in wallpaper", `settings/wall_set` "changed a sign-in wallpaper", `settings/wall_del` "deleted a sign-in wallpaper".
- [ ] Step 3: Browser check of every state; commit.

### Task 5: Ship-ready check

- [ ] Bump `?v=` for changed assets in index.html (pattern `assets/(app[0-9]*|login|quote|kseb)\.(js|css)`).
- [ ] Full tests: `node --test tests/*.test.js`, `bash tests/run_api.sh`.
- [ ] Screenshots (desktop + phone): settings empty, with wallpapers, upload in progress, sign-in on tank / each photo / dark photo; send to the owner; push only on their go.
