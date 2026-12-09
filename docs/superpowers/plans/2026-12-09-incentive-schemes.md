# Incentive schemes — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Admin-made incentive schemes (Settings › Incentives) that drive Finance › Incentive amounts per month, with an on/off sign-in notice for staff.

**Architecture:** New table `inc_schemes` (schema v97, seeded with today's fixed scheme). api/incscheme.php holds the scheme rules (lookup by month, validation, notice list) and the admin actions, reached through the existing `comm` module. api/comm.php swaps the fixed INC_* constants for a per-month lookup. Client: assets/app70.js = pure `INCS` (step text, form validation, Node-tested) + Settings pane + sign-in notice.

**Tech Stack:** PHP 8.3 + SQLite, vanilla JS, `node:test`, PHP curl API tests (tests/run_api.sh).

**Spec:** `docs/superpowers/specs/2026-12-09-incentive-schemes-design.md`

## Global Constraints
- Table `inc_schemes(id, name, start_ym 'YYYY-MM', end_ym '' or 'YYYY-MM', own_rate REAL, tiers TEXT JSON [[upto|null, rate],…], msg TEXT, notice INTEGER, created, updated, updated_by)`.
- Seed: `Milestone scheme`, `2026-11`, own 3000, `[[2,1000],[5,2000],[null,3000]]`, msg '', notice 0. Bump SCHEMA_VERSION 96 → 97.
- Month rule: start ≤ ym and (end '' or end ≥ ym); latest start wins, tie → highest id. No scheme → typed by hand, no approval.
- Paid-on amounts (p1_amount > 0 and amount > 0) never change (existing inc_recalc rule).
- Notice: staff only (not admin, not BA, needs `incentive` read); schemes with notice=1 that are the current month's scheme or start after the current month; shown once per sign-in (sessionStorage flag set by the sign-in form), outer window only (not inside a menu-tab frame).
- Admin-only writes; delete through `trash_put('inc_scheme', …)`. New GET actions added to the api.php whitelist.
- CSS prefix `.ics` (check free in app.css/app2.css). Bump every `?v=` stamp in index.html.

## Review Focus
1. Upgrade keeps every existing amount: tests/milestone_api_test.php passes unchanged.
2. A scheme starting in a later month leaves earlier months on the old scheme (both amounts checked).
3. End month with no later scheme: the following month is "no scheme" — approvals not required, amounts typed.
4. Paid-on amounts stay when rates are edited or the scheme is deleted.
5. Bad input: steps not rising, open-ended step not last, end before start, bad month, negative rate → 400 with a plain message.

---

### Task 1: Server — table, lookup, calculation, admin API (tests/inc_scheme_test.php)
- [ ] Write tests/inc_scheme_test.php (helpers as tests/milestone_api_test.php; argv[2] = db path to set `customers.created`): seed scheme listed; staff cannot list/save; validation 400s (5 cases above); new scheme from next month → customer won next month gets new rates, this month unchanged; edit rates → unpaid amount follows, paid amount stays; end month → following month not a scheme month (`scheme` 0 on the row); delete → trash row kind `inc_scheme`, month falls back; notice: staff sees schemes with notice on (current + future), not off ones, not superseded ones; BA 403/empty; audit lines entity `inc_schemes`.
- [ ] Run → FAIL. Implement migration + api/incscheme.php (`incs_all()`, `incs_for($ym)`, `incs_first()`, `incs_check($in)`, actions `schemes` GET, `scheme_save`, `scheme_delete`, `scheme_notice` POST {id, on}, `notice` GET) + comm.php/ops.php switched to the lookup (`inc_rate($n, $tiers)`; previews/milestone/list/save/approve/candidates use the customer's month scheme; candidates rows carry `scheme`).
- [ ] Run tests/inc_scheme_test.php and the whole `bash tests/run_api.sh` → PASS. Commit.

### Task 2: Client — Settings › Incentives, sign-in notice, milestone text (tests/incs.test.js)
- [ ] tests/incs.test.js for pure `INCS`: `steps(tiers)` → ['Projects 1–2: ₹1,000/kW', …, '6th onwards …']; `check(form)` messages matching the server; `months(s)` → 'Nov 2026 – ' / 'Nov 2026 – Dec 2026'.
- [ ] Implement assets/app70.js: `INCS` + `stgIncSchemes(box)` (list, switch, New/Edit modal with step rows, Delete) + `incNoteCheck()` / `incNoteShow(list)`; STG_TABS entry `incentives` (icon award, group 3, admin); Accounts card → link; app54.js sign-in sets `sessionStorage.incNote='1'`; boot calls `incNoteCheck()`; app27.js milestone + candidates use server `scheme` flags and show the month's scheme name.
- [ ] `node --test tests/*.test.js` → PASS. Browser check on a local copy. Commit.

### Task 3: Show the owner
- [ ] Screenshots: Incentives list, New scheme form (with past-month warning), notice switch off/on, staff sign-in notice, staff milestone view on the new scheme. Push only on the owner's go.
