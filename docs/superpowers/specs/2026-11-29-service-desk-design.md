# Service desk — design (2026-11-29)

Approved by the owner on 2026-11-29 ("service desk menu under quotation menu — write a plan and execute. we need to solve all service related issues").

## Context
The CRM (D:\SOLARIZE) covers everything up to handover. After-sales is only a basic AMC tracker: project AMC dates (`projects.amc_*`) plus a free-text visit log (`services` table, `api/pipeline.php` amc/service_save, `assets/app6.js` amcBoard/amcTab/serviceModal). There are no complaints, assigned technicians, reminders, job cards, warranty claims, AMC billing, spares, generation readings or feedback. The owner asked for a **Service desk menu under Quotations** that solves all service work.

Owner's choices (2026-11-29):
- Complaints are logged by staff only; a customer app comes later.
- Customer messages go out as **automatic WhatsApp** (Cloud API templates).
- One build covers everything: core desk, warranty claims, AMC plans & billing, and spares, generation and feedback.
- Any staff user can be the technician.

Workflow (owner's usual): write the spec and plan in `docs/superpowers/`, build on a worktree branch `service-desk` subagent-driven, merge into local main, and push live only on the owner's go.

## Module and access
- New permission module `service` in `MODULES` (`api/lib.php:21`) and in the fallback list at `lib.php:64`.
  - `ROLE_DEFAULTS`: assistant_manager, sales and engineer get read+write; accounts gets read.
  - `ROLE_NEVER['ba']` gains `service`.
  - `MOD_LABELS` and `UAC_GROUPS` get it (`assets/app2.js:573-576`).
- Money parts (AMC bills, service bills, payments, charges) also need `finance` read/write. Without it, amounts are stripped, the same way `lib.php:649` strips service costs today.
- Everyone with `service` read sees every ticket (service is team work). A "My jobs" tab filters to the jobs assigned to you.
- Sidebar entry `['service','Service desk','<i class="i i-tool">','service']`, placed right after `quotes` in `MODS` (`assets/app.js:58`).
  - Add a `.t-service` colour in app2.css, an `i-tool` (wrench) line icon if one doesn't exist yet, the route `service: id ? pgTicket : pgService` in `route()` (`app.js:232`), and `navName` `service: 'service desk'`.
- `api/service*.php` is required and dispatched in `api.php`. Each new GET action name goes into the GET whitelist at `api.php:60`.

## Data (SCHEMA_VERSION 84 → 85, in migrate())
- **tickets**: id, no (`SRV-NNNN`), customer_id, project_id, source (Call/WhatsApp/Walk-in/Visit/AMC), category, priority (Low/Normal/High/Urgent), status, title, details, assigned_to (user id), due_by, warranty ('in'/'out'/'unknown', worked out from the plant dates), resolved_at, closed_at, created_by, created, updated. Indexes on (status), (customer_id) and (assigned_to).
  - Status flow: Open → Assigned → Visit scheduled → In progress → Waiting for parts → Resolved → Closed, with Cancelled from any state. Reopen goes back to Open.
  - Default categories (editable in settings): No generation, Low generation, Inverter error/display, Tripping/MCB, Net meter/KSEB, Physical damage, Structure/leak, Cleaning request, Other.
  - Due-by from priority: Urgent 24 h, High 48 h, Normal 3 days, Low 7 days (editable).
- **services** (the existing table becomes the job / visit). New columns: ticket_id, customer_id, assigned_to, checklist (JSON), readings (JSON: generation kWh, inverter error code, IR, earth, voltage), work_done, sign_name, started_at, done_at, report_no, charge, rating, feedback.
  - Status also allows In progress and Cancelled.
  - Old rows keep their free-text `technician`, so the existing AMC tab and timeline keep working.
- **service_files**: job_id, slot (before/after/sign/other), name, path, size, user. Added to `TRASH_FILE_COLS` (`api/trash.php:17`).
- **amc_plans**: name, months, visits_per_year, price, gst, includes, hidden.
- **amc_contracts**: customer_id, project_id, plan_id, start, end, interval_months, price, status (Active/Expired/Cancelled), renewed_from, bill_id, note.
  - The v85 migration copies every project that has `amc_start` into a contract.
  - Saving a contract mirrors start/end/interval back to `projects.amc_*`, so pipeline step 4 and the project AMC tab stay correct.
  - Built (Task 3): a contract's jobs are `services` rows with `services.contract_id`; the automatic AMC visit is a ticket (source AMC, category "AMC visit") with one Scheduled "AMC visit" job carrying the contract id. Fire-once flags `amc_contracts.visit_alerted` (visit date) and `end_alerted`. The pipeline `amc` action also creates / updates / cancels the project's contract (`svc_amc_from_project`).
- **svc_bills**: no (`PREFIX/SRV/FY/NNN`, counter `seq_srv_FY`, same pattern as `rcpt_next_no` in `api/gen.php:37`), date, customer_id, kind (amc/service/spares), ref_id, lines JSON (item, qty, rate, gst), taxable, gst, total, paid, status (Unpaid/Part paid/Paid/Cancelled).
- **svc_payments**: bill_id, date, amount, mode, ref_no (required unless Cash, same rule as today), receipt_no (`PREFIX/SRR/FY/NNN`).
- **warranty_claims**: no (`WCL-NNNN`), customer_id, ticket_id, item (Panel/Inverter/Meter/Other), make, model, serial, fault, maker_ref, status (Raised → Sent to maker → Approved/Rejected → Replacement received → Fitted → Closed), log JSON (status + date + user), new_serial, note.
  - The serial is picked from the plant lists (`plant/serial`, `api/plant.php:95`).
  - "Fitted" replaces the old serial with the new one in plant panels/inverters through `plant_patch`, and the change is noted in the audit.
- **spares**: name, unit, qty, min_qty, rate, hidden.
- **spare_moves**: spare_id, qty (+ in, − out), kind (In/Used/Adjust), job_id, note, user, created.
  - Stock = sum of moves. Below `min_qty` raises a bell alert to service managers.
  - Spares used on a job can be added to its service bill.
- **gen_readings**: customer_id, date, kwh (cumulative meter reading), source (Job/Manual), job_id, user.
  - Low-generation rule: average units per day between two readings < `low_pct` (70%) × kWp × `units_per_kwp_day` (4.0, editable). The customer is flagged, and the owner can raise a "Low generation" ticket in one click.
- **wa_queue**: customer_id, phone, event, template, lang, params JSON, ref, status (queued/sent/failed/skipped), error, tries, sent_at, created.
- Settings key `svc_settings` (kv): categories, due hours, checklist items, expected units, low %, AMC reminder days, and a WhatsApp map from event to {on, template, lang}.

## Automatic WhatsApp
- `api/service_wa.php`:
  - `svc_wa_queue(event, customer, params, ref)` adds a queue row only when the event is switched on and has a template name.
  - `svc_wa_run()` sends queued rows with Cloud API template messages through the existing `wa_http()` / `wa_cfg()` / `wa_on()` (`api/wa.php`). These work outside the 24-hour window. The row and the chat log (as the `send_template` action records) are updated.
  - Sending runs right after the event, and again from `housekeeping()` (`api/trash.php:126`) for retries (max 3).
- Events and their parameters:
  - ticket logged: ticket no., category
  - technician assigned / visit scheduled: name, date
  - job done: report no.
  - AMC visit due (N days before)
  - AMC ends in 30 days
  - bill issued: no., amount
  - payment received: receipt no.
  - feedback request (after a job is done)
- If WhatsApp isn't set up, the template is missing or a send fails, the row becomes `failed`. The ticket's owner then gets a bell alert with a click-to-WhatsApp button (`waOpen`) carrying the same text, so nothing is lost.
- Caution for the owner: the CRM is still on Meta's TEST number. Until the real business number and approved templates are live, automatic messages only reach test recipients. The settings screen shows this status.

## Reminders and alerts (bell, via `notif_add`)
- New `notifs.service_id` column, plus `notif_add` storing it. Kinds:
  - `svc_assign`: job or ticket given to you
  - `svc_due`: a ticket past its due-by
  - `amc_due`: AMC visit due in 7 days, or overdue
  - `amc_end`: AMC ending in 30 days
  - `wa_fail`
  - `spare_low`
- `svc_alerts()` runs from `housekeeping()` and from the bell poll (as `callback_alerts`, `api/claims.php:130`, does). Each alert fires once, guarded by flag columns or kv keys.
- AMC visits due within 7 days automatically create a Scheduled job, which makes the "AMC visit" ticket that the manager assigns.
- `assets/app9.js` gets branches for each kind in `refreshNotifs`, `discBellHtml` and the catch-all exclusion; each links to `#/service/<id>`. `app40.js` gets live-feed icons.

## Screens
- **#/service** (pgService) is a page with tabs, `.pghd` first row, and full-width lazy tables (`lazyMore`):
  - **Tickets**: filters by status, priority, technician and category; overdue rows in red. Button "New ticket": customer search, project, category, priority, details, assign, visit date.
  - **My jobs**: today and upcoming, phone-first cards.
  - **AMC**: contracts with next visit and expiry. Actions: New contract / Renew / Bill. A Plans list sits behind the gear.
  - **Warranty claims**
  - **Bills & payments**: shown only with finance access.
  - **Spares**: stock, In / Adjust, low-stock pill.
  - **Generation**: latest reading per plant, average units/day, low-generation flag.
  - **Gear (service managers)**: categories, due times, checklist, expected units, AMC reminder days, WhatsApp templates and status.
- **#/service/<ticketId>** (pgTicket):
  - Header with customer, a tel: link, plant summary (kW, panel and inverter makes and serials), a warranty status pill and the AMC status.
  - Status buttons and a timeline (status changes, notes, WhatsApp sent or failed).
  - Jobs, claims and bills for this ticket.
- **Job card** (full-screen, phone-first; copies the site survey layout from `assets/app42.js`):
  1. Arrival: Start job, which sets started_at.
  2. Checklist: settings items with OK / Issue / NA and a note.
  3. Readings: generation meter kWh (saved to gen_readings too), inverter error code, IR, earth, voltage.
  4. Photos: before and after, multiple upload with the shrink from `svShrink`.
  5. Spares used, which create `spare_moves` Used rows.
  6. Work done and charge (finance users).
  7. Customer signature: a new canvas signature pad, pointer events as in the avatar cropper at `app17.js:13`, saved as slot `sign` through `sec_upload(['image'])`.
  8. Rating 1-5 and a comment, filled by staff or the customer on the technician's phone.

  "Finish job" checks the required items, then builds the **service report PDF**: HTML in the `DOC_CSS` classes → `acPdfFromHtml` (`assets/app35.js:56`). The PDF is kept with `docKeep(cid, 'service:<jobId>', …)`, with a new `GEN_KEEP['service'] = ['service', 0]` (`api/trash.php:15`), and can be shared with `acShare`. Finishing also queues the "job done" and feedback WhatsApp messages.
- **Service bill and receipt** print with `printDoc` in the tax-bill style (`renderTax` CSS, `app18.js`). The AMC bill uses the plan as its line.
- **Elsewhere:**
  - Customer profile: a new **Service** tab group in `PFG` (`assets/app11.js:20`, tab list at `:143`, `showTab` at `:192`) listing tickets, jobs, AMC, claims, bills and readings, with a New ticket button.
  - Customer timeline (`api/profile.php:117`): ticket and claim events added.
  - Dashboard (`api/ops.php:39` `$extra`, `assets/app.js` sumTiles): tiles for open tickets, overdue tickets, AMC due and my jobs today.
  - Calendar (`api/calendar.php` list): scheduled jobs shown read-only, as project dates are today.
  - Pipeline step 4 and the project AMC tab: service buttons open the new job flow, with a link to the Service desk.

## Files
- **API:**
  - `api/service.php`: tickets, jobs, files, settings, alerts
  - `api/service_amc.php`: plans, contracts, bills, payments, numbering
  - `api/service_more.php`: claims, spares, readings, feedback
  - `api/service_wa.php`
  - Edits: `api.php`, `api/lib.php` (module, schema v85, notif_add), `api/trash.php` (housekeeping, GEN_KEEP, TRASH_FILE_COLS, recycle on delete via `trash_put`), `api/ops.php`, `api/profile.php`, `api/calendar.php`, `api/pipeline.php`
- **JS** (next numbers are app55+, loaded after app54 and before app45 in index.html):
  - `app55.js`: pure `SVC` rules (status moves, due-by, warranty in/out, next AMC visit, low generation, bill totals with GST, WhatsApp param fill). Node-tested.
  - `app56.js`: pgService tabs
  - `app57.js`: pgTicket, job card, signature pad, report PDF
  - `app58.js`: AMC, bills, claims, spares, generation and settings
  - Edits: `app.js` (MODS, route, navName, dashboard), `app2.js`, `app9.js`, `app11.js`, `app40.js`, `app6.js`
- **CSS:** prefix `.sdk-` (grep app.css and app2.css before use). Use the `:root` palette vars only, Poppins/app font, line icons, no emoji. Bump every `?v=` in index.html (pattern `app[0-9]*|quote|kseb`).
- **Docs:** `docs/superpowers/specs/2026-11-29-service-desk-design.md` and `docs/superpowers/plans/2026-11-29-service-desk.md`.

## Build order (each task: tests first, then code, then commit on branch `service-desk`)
1. Spec + plan docs. Schema v85, module/access, and the empty Service desk page in the menu.
2. Pure `SVC` rules + `tests/svc.test.js`.
3. Tickets API + list + ticket page + assignment bell alerts.
4. Job card (checklist, readings, photos, signature, spares used, rating) + report PDF + docKeep.
5. AMC plans/contracts (with migration from `projects.amc_*`), auto AMC jobs, reminders.
6. Service bills, payments and receipts (finance-gated).
7. Warranty claims with the serial swap on Fitted.
8. Spares stock, generation readings with the low-generation flag, feedback.
9. Automatic WhatsApp queue + settings + fallback alerts.
10. Profile tab, dashboard tiles, calendar, timeline and pipeline links. Update memory notes.

## Verification
- `node --test tests/svc.test.js tests/qm_calc.test.js` and `bash tests/run_api.sh`, with new `tests/service_api_test.php` (roles: admin, engineer, sales, accounts, BA → 403; finance stripping; status flow; numbering; claims serial swap; spares stock; AMC migration and reminders firing once) and `tests/service_wa_test.php` (queue rows per event, skipped when off, failed → fallback bell when WhatsApp is not configured). Registered before the final reset test. Made-up test data only.
- Browser check on a scratch copy (`php -S localhost:<port>`, host `*.localhost`, first-run setup):
  - Service desk sits under Quotations.
  - Log ticket → assign → technician's bell → job card on phone width (375 px) with photos and signature → Finish → PDF report on the customer's Documents → bill → payment → receipt.
  - AMC contract → due job appears.
  - Claim → Fitted swaps the serial.
  - Spares go low → alert.
  - Readings → low-generation flag.
- Real WhatsApp sending can't be tested locally. After going live, one test message to a registered test number.
- Merge into local main. Push live only on the owner's go.

## Service desk — what was built (branch `service-desk`, 2026-11-29)
Six commits: foundation (schema v85, access, menu, tickets) · job card, photos, signature, report · AMC contracts, reminders, bills and payments · warranty claims, spares, generation, feedback · automatic WhatsApp with fallback · integration (this section).

**Files.** API `api/service.php` (settings, tickets, jobs, `customer_summary`), `api/service_amc.php`, `api/service_more.php`, `api/service_wa.php`. JS `assets/app55.js` (pure `SVC`, Node-tested) … `app62.js` — more files than the spec's app55–58: app56 desk page / New ticket / settings, app57 ticket page, app58 job card + My jobs, app59 AMC + bills, app60 claims / spares / generation / feedback, app61 WhatsApp settings and log, app62 the parts elsewhere (profile tab, `#/service/<tab>` routes). Tests: `tests/svc.test.js`, `tests/svc_integration.test.js`, `tests/service_{api,job,amc,more,wa,integration}_test.php`.

**Integration (Task 6).**
- Customer profile: a **Service** group (tab "Service desk", only with `service` read, never a BA) drawn by `sdkProfileTab` from one request `service/customer_summary`: summary tiles (open / overdue tickets, AMC status + next visit, warranty, generation average vs expected), then Tickets (active first, New ticket), Visits and jobs (report link when the PDF is kept on Documents), AMC contracts (New contract), Warranty claims (Raise claim), Bills (finance only; New bill for bill writers), Generation readings (Add reading, History).
- Customer timeline (`api/profile.php`): ticket logged / resolved / closed / cancelled (link to the ticket), Service desk visits not on a project (link to the job card; visits on a project link from the existing service lines), warranty claim raised / replacement fitted, AMC contract added / renewed, and for finance only service bills and payments. Amounts go through the same ₹ stripping as the rest of the timeline. Generation readings are left out (too noisy). Not for a BA.
- Dashboard (`api/ops.php` `svc_dash_counts`): `svc_open`, `svc_overdue`, `amc_due` (Active contracts whose planned visit or `svc_next_visit` is within 7 days or overdue — the AMC tab's rule), `my_jobs_today`; only for `service` readers, not a BA. Tiles open `#/service/tickets`, `#/service/overdue` (Tickets, overdue only), `#/service/amcdue` (AMC tab, "Visit due" view), `#/service/jobs`. Recent activity also lists ticket work for service readers.
- Calendar (`api/calendar.php` `svc_jobs`): Scheduled / In progress visits on their date, read-only (type "Service", own colour, filterable); a click opens the job card. Not for a BA.
- Pipeline step 4: an "Open Service desk" bar; "+ Service" (with Service desk write) logs an "AMC visit" ticket (source AMC) and its visit job through the New ticket window (`sdkNewTicket({…, job_type: 'AMC visit'})`); without it the old visit form stays. Project AMC tab: a Service desk visit in the service history opens its job card instead of the old form.
- Global search (Ctrl+K, `api/find.php`): service tickets by SRV number, title or customer; warranty claims by WCL number, old or new serial, or customer (opens the Claims tab with the claim).
- Delete: deleting a customer (or reverting it to a lead) puts its tickets + timeline, jobs + photo / signature files, AMC contracts, warranty claims, service bills + payments, generation readings and WhatsApp queue rows into the same Recycle bin entry (`trash_spec_service` / `trash_purge_service`, `api/trash.php`); restore brings them back together. Deleting a **project** no longer removes Service desk jobs (they belong to the ticket, i.e. the customer); only the old pipeline visit rows go with the project.

**Deviations from the spec / decisions taken while building.**
- Numbers: tickets `SRV-NNNN`, job reports `JOB-NNNN` (services.report_no), claims `WCL-NNNN`, bills `PREFIX/SRV/FY/NNN`, receipts `PREFIX/SRR/FY/NNN` — all from kv counters that never go below the highest number in use.
- "AMC visit" is also a default ticket category; the automatic AMC visit is a ticket (source AMC) with one Scheduled job carrying `services.contract_id`.
- Warranty: no "warranty till" date on the plant → 5 years from commissioning (or installation); neither → unknown.
- Finishing a job needs a checklist answer, the work done, and the customer's signature or a reason it was not taken.
- **Billing by accounts staff** (owner: the accounts staff handle billing): bills and payments may be written by someone who reads the Service desk and Finance and either writes both (admin) or has Edit on Accounts (the Accounts role) — `svc_bill_writer()`. Cancelling a bill and deleting a payment stay with the admin / assistant manager.
- A customer delete leaves the spares used on its jobs (`spare_moves`) in place: the parts really left the stock.
- The old pipeline `service_save` can still edit a Service desk job's date / type / notes (its In progress / Cancelled status is kept); the UI now sends people to the job card instead.
- Bell kinds added: `svc_assign`, `svc_due`, `amc_due`, `amc_end`, `wa_fail`, `spare_low`, `gen_low` (low generation), plus low-rating feedback alerts to managers.
- Fixed during integration: `#/service/amc` / `#/service/bills` did not open their tabs (route() turns a word id into NaN; app62.js now reads the tab from the address), and the Bills & payments tab broke because app60.js re-declared `sdkLazyTable` with a different signature (it now accepts both).
- Still to do before going live: the browser check on a scratch copy (phone width job card, PDF on Documents, bill → receipt), and one real WhatsApp template message after the business number and templates are approved (the CRM is still on Meta's test number).
