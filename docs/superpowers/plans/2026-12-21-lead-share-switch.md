# "Show to team" switch for new leads — Plan

**Goal:** A small on/off switch on the dashboard card "New leads to contact", seen only by the admin. Off: leads nobody has claimed are the admin's alone, so the admin can call them personally instead of the team. On: everyone who can claim sees and claims them as before.

**Architecture:** One setting, `settings.k = 'lead_share'` → `{on, by, at}` (on unless switched off). Every place that lets a non-admin see or claim an unclaimed lead already goes through `lead_scope()` / `lead_can_read()` in `api/claims.php`. A new `lead_claimable()` (= admin, or can claim **and** the switch is on) replaces `can_claim()` in those two, so the switch covers everything at once. `can_claim()` itself is unchanged, because it also gives some roles the Leads module (`can()` in `api/lib.php`). Turning it off must not take away their own claimed leads.

**Tech Stack:** PHP 8.3 + SQLite, plain JS (no build), PHP curl API tests.

## Behaviour
| | Switch **on** (default) | Switch **off** |
|---|---|---|
| Admin | Sees every lead, as now | Sees every lead, plus an amber strip: "Hidden from the team since …" |
| Staff who can claim | See and claim unclaimed leads | See no unclaimed leads: card, bell, pop-up, Leads page, search, WhatsApp, Android app alerts. Their card shows the usual "All clear" |
| Staff's own claimed leads | Visible | Still visible: nothing taken away |
| Admin reassigns a lead to someone | Works | Works: this is how to hand one lead to a good closer |
| Switching back on | — | The leads that are still unclaimed go back to the team |

## Global Constraints
- The switch is shown only when `ME.role === 'admin'`; `POST meta/share` refuses anyone else (403).
- Already-claimed leads are never touched: no owner changes, no unclaiming.
- **No hint to other users** (owner, 2026-12-21). Staff never learn the switch exists or is off: the feed carries `share` / `share_by` / `share_at` for the admin only; the staff card is the normal "All clear"; a claim on a hidden lead (a stale screen) gets the neutral 404 "This lead is no longer available"; the switch's lines (`lead_share`, `meta/share`) are left out of the audit log, lines and day counts, for everyone but admins (the assistant manager reads it by default). It looks the same as a colleague having claimed the leads.
- Who switched it and when goes to the audit log (`lead_share`, admins only) and shows on the admin's card.
- Company-wide dashboard totals (Active Leads, Lead trend, Lead by source) still count every lead, as they always have.

## Tasks
- [x] **1. Server rule:** `api/claims.php`: `lead_share()`, `leads_shared()`, `lead_claimable()`; used in `lead_can_read()`, `lead_scope()`, the `claim` action (neutral 404, no hint) and `api/wa.php` `wa_take()` (a WhatsApp reply doesn't claim a hidden lead).
- [x] **2. Switch endpoint and feed:** `api/meta.php`: `POST meta/share {on}` (admin only, audited); `meta/feed` returns `share`, `share_by`, `share_at` to the admin only. `api/auditlog.php`: the switch's lines are hidden from non-admin readers.
- [x] **3. Card UI:** `assets/app3.js` `renderNewLeads()`: "Show to team" switch in the card header (admin only); amber "Hidden from the team" strip while off; staff keep the usual empty state. Styles in `assets/app2.css` (`.nlx-sw`, `.nlx-own`), for the light and the dark card. Cache-bust in `index.html`.
- [x] **4. Tests:** `tests/lead_share_test.php` (29 checks, added to `tests/run_api.sh`): default on; only the admin can switch it; off hides it from the card, bell, Leads page, lead window, claim and Android poll; the admin still sees it; their own and assigned leads stay; on again returns it and it can be claimed; no hint in the staff feed, the refused claim, the assistant manager's audit log (lines and count) or Recent activity.

## Review Focus
- A salesperson's own claimed leads with the switch off → still listed (test: "their own lead still is").
- Roles that only get Leads via claiming keep the Leads module when it's off (because `can_claim()` is unchanged).
- Claim expiry (`claim_release`) while off → the released lead goes back unclaimed, so only the admin sees it until the switch is turned on.
- Unattended leads still turn Lost after the "lead_lost_hours" rule (24 h), whether the switch is on or off.
