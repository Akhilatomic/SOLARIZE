# Service desk Implementation Plan

> For agents: build task by task, tests first, commit after each task on branch `service-desk` (worktree `D:\SOLARIZE\.claude\worktrees\service-desk`).

**Goal:** a Service desk module (menu under Quotations) that covers complaints/tickets, technician jobs with a phone job card (checklist, readings, photos, signature, rating) and PDF service report, AMC plans/contracts/reminders, service bills/payments/receipts, warranty claims, spares stock, generation readings with a low-generation flag, and automatic WhatsApp messages with click-to-chat fallback.

**Architecture:** PHP 8.3 + SQLite API modules `api/service*.php` dispatched from `api.php` as module `service`; vanilla JS (no build) in `assets/app55.js` (pure `SVC`, Node-tested) … `app58.js`; CSS prefix `.sdk-` appended to `assets/app2.css`.

**Spec:** `docs/superpowers/specs/2026-11-29-service-desk-design.md` (read it first — it holds the data model, statuses, events and screens).

## Global constraints
- SCHEMA_VERSION 84 → 85 once (all new tables/columns in one migrate block; later tasks may add to the same v85 block since nothing is deployed until merge).
- New GET actions must be added to the GET whitelist in `api.php:60`. POSTs need header `X-Solarize: 1` (tests too).
- Uploads only via `sec_upload($fl, ['image'], 12)`; files saved in data/uploads like `api/survey.php` does; new file tables go in `TRASH_FILE_COLS`; every delete goes through `trash_put` first.
- `kv_get/kv_set` store JSON — decode with json_decode.
- `session_write_close()` runs early in api.php: never write $_SESSION in these modules.
- PDO binds TEXT: inline (int) values when comparing with COALESCE/CASE expressions.
- No `//` comment inside a one-line statement; use `/* */`.
- Front-end: escape every value with `esc()`; strict CSP (no inline scripts/handlers, no eval); `:root` palette vars only; monochrome line icons, no emoji; Apple-like light look; full-width tables with `lazyMore` for long lists; questions with `ask()/askText()`; page first row `.pghd`.
- Grep app.css + app2.css before using a class name; prefix `.sdk-`.
- New script tags go after app54.js and before app45.js in index.html; bump every `?v=` stamp (pattern `(app[0-9]*|quote|kseb)\.(js|css)\?v=`).
- BA never has `service` (ROLE_NEVER). Money fields need `finance`.
- Tests: made-up data only. Register PHP tests in `tests/run_api.sh` before the final `quote_sign_reset_test.php` line.
- Commit with `git -c user.name="Jasper Solar" -c user.email=gotjobinmilkwater@gmail.com commit`, message ending with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`. Never push.

## Tasks
1. **Foundation** — schema v85 (all tables in the spec), module `service` (MODULES, fallback list, ROLE_DEFAULTS, ROLE_NEVER, MOD_LABELS, UAC_GROUPS), menu entry after `quotes`, `i-tool` icon, `.t-service`, route + navName, `api/service.php` with boot/settings, pure `SVC` rules in app55.js + `tests/svc.test.js`, tickets API (list/get/save/status/note/delete) + numbering `SRV-NNNN`, Tickets tab + New ticket + ticket page, `notifs.service_id` + `svc_assign` bell alerts. Test `tests/service_api_test.php`.
2. **Job card** — services columns, job API (save/start/finish/upload/img/file_del), job card UI (8 sections), signature pad, readings → gen_readings, spares used → spare_moves, report PDF via `acPdfFromHtml` + `docKeep(cid,'service:<id>')` with `GEN_KEEP['service']`, My jobs tab.
3. **AMC + billing** — plans, contracts (+ migration from projects.amc_* and mirroring back), auto AMC jobs/tickets, `amc_due`/`amc_end`/`svc_due` alerts via `svc_alerts()` in housekeeping + bell poll; svc_bills/svc_payments with `PREFIX/SRV/FY/NNN` and `PREFIX/SRR/FY/NNN`, bill + receipt print, finance gating.
4. **Claims, spares, generation, feedback** — warranty claims with serial swap on Fitted, spares stock with low alert, generation tab with low-generation flag + one-click ticket, feedback list.
5. **WhatsApp** — wa_queue, `svc_wa_queue/svc_wa_run`, events, settings UI (template per event, status of WhatsApp config, test-number caution), fallback `wa_fail` bell with click-to-chat. Test `tests/service_wa_test.php`.
6. **Integration** — customer profile Service tab, timeline events, dashboard tiles, calendar read-only jobs, pipeline step 4 / project AMC tab links, app9.js/app40.js bell kinds; full test run + browser check on a scratch copy.
