# Additional structure cost Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A typed Additional structure cost, added on top of the package price when the structure is included, and shown on the price page.

**Architecture:** One number on the quotation (`doc.addstr_cost`). `QM.calc` works out `addstr` (the cost that counts) and `gross` (price + addstr); every reader of the customer's amount uses `calc.gross` (client) or `qm_gross($doc)` (server).

**Tech Stack:** PHP 8.3 + SQLite, plain JS (no build), Node `node --test`, PHP curl API tests.

**Spec:** docs/superpowers/specs/2026-12-09-addstr-cost-design.md

## Global Constraints
- The cost counts only when `doc.addstr_inc` is on AND `doc.items.addstr` has at least one line (same rule as `calc.addstrInc`).
- Whole rupees, 0 to 10,00,000 (`QM.ADDSTR_MAX = 1000000`); anything else counts as 0 / is clamped.
- Old quotations (no `addstr_cost`) print and total exactly as before.
- Subsidy is never affected.

## Review Focus
- Customer scope chosen with a cost still saved → nothing added anywhere (print, total, bank papers). Test in Task 1 and Task 2.
- Included switch on but every item taken out → nothing added. Test in Task 1 and Task 2.
- KSEB separate + structure cost → "Total payable" = gross + KSEB, and the split note still shows plant + structure. Test in Task 1 (calc numbers); checked on screen in Task 3.
- Loan page on a quotation with a structure cost → loan and margin from the gross. Test in Task 1.
- A negative or huge typed cost → clamped to 0…10,00,000. Test in Task 1 and Task 2.

---

### Task 1: The gross amount in QM.calc

**Files:** Modify `assets/app20.js` (calc, vars); Test `tests/qm_calc.test.js`

**Interfaces:** Produces `QM.ADDSTR_MAX`, `QM.addstrCost(doc, lines) -> number`, `calc.addstr`, `calc.gross`; `calc.net = gross − subsidy`; the loan uses gross; `QM.vars().gross = rs(calc.gross)`.

- [ ] Test `addstr cost: added on top only when included with an item`: price 170000, cost 25000, included + walkway → `addstr 25000, gross 195000, net 195000 − subsidy`, loan.loan from 195000; customer scope → `addstr 0, gross 170000`; included with no item → 0; cost −5 → 0; cost 5e6 → 1000000; no `addstr_cost` → gross === price.
- [ ] Run `node --test tests/qm_calc.test.js` → FAIL. Implement. Run → PASS.

### Task 2: Server total and bank papers

**Files:** Modify `api/quotemaker.php` (save: `total`), `api/bank.php` (`bank_quote_doc` price), add `qm_gross(array $doc): float` in `api/quotemaker.php`; Test `tests/qm_api_test.php`

- [ ] Test: save an included quotation with an addstr line, price 170000, cost 25000 → list `total == 195000`; same doc with `addstr_inc` false → 170000; bank quote price follows the gross.
- [ ] Run the qm API test → FAIL. Implement. Run → PASS.

### Task 3: Screens and print

**Files:** Modify `assets/app22.js` (Additional structure tab box, Price tab line, WhatsApp text/amount, Make project cost, `QMK_TPL` + `qmkBlank` gain `addstr_cost`), `assets/app21.js` (gross, cost after subsidy, total payable, split note), `assets/app24.js` (`quoteFacts.price` = gross), `assets/quote.css` / `assets/app2.css` as needed, `index.html` stamps.

- [ ] Box "Additional structure cost ₹" on the Additional structure tab, only while Included is chosen; typing re-draws the preview.
- [ ] Price tab: "Additional structure cost + ₹X (items) → Gross amount ₹Y" with a button to the tab; package price label says plant price when a cost counts.
- [ ] Print: gross = `calc.gross`; note "Gross amount = plant cost ₹… + additional structure (…) ₹… [+ KSEB charges ₹…]".
- [ ] Node tests, full `bash tests/run_api.sh`, screenshots of every state on a local copy, commit locally; wait for the owner's go before pushing.
