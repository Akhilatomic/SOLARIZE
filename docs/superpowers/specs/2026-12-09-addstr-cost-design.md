# Additional structure cost — design (short)

Owner, 2026-12-09: "add option to add additional structure cost. show additional structure cost details in the price
page — that additional structure cost added." Chosen: the cost is **added on top** of the package price.

## Why
A sheet-roof quotation with walkway / ladder / sliding door "Included in the quotation amount" has no way to charge for
them: the items print as rows with no amount, and the salesperson has to fold the cost into the package price by hand,
so the customer never sees what the structure costs.

## What gets built
- **Additional structure tab** (only while "Included in the quotation amount" is chosen): a box "Additional structure
  cost ₹" — one amount for all the chosen items (their size is "as per site"). Saved on the quotation as
  `doc.addstr_cost` (whole rupees, 0 to 10,00,000) and kept in templates like `addstr_inc`.
- **It counts only when it applies:** Included is chosen and at least one Additional structure item is picked (the
  rule `calc.addstrInc` already uses). In Customer scope mode the box is hidden and nothing is added; a typed amount
  stays saved in case they switch back.
- **Gross amount = package price + structure cost** (`calc.addstr`, `calc.gross`). Everything that used the package
  price as the customer's amount uses the gross instead: printed gross amount, cost after subsidy, total payable incl.
  KSEB, the loan page (loan, margin, EMIs, `{gross}`), the WhatsApp summary and amount, "Make project" cost, the
  quotation total saved on the server (`quotes.total`), and the bank papers' agreement cost (`bank.php`, `KD.quoteFacts`).
- **Price tab:** under the package price box, "Additional structure cost + ₹25,000 (walkway, ladder, sliding door) →
  Gross amount ₹1,95,000", with a button to the Additional structure tab. The summary row's "Cost after subsidy" follows.
  The package price label says it is the plant price.
- **Printed price section:** Gross amount shows the total. Its note splits it: "Gross amount = plant cost ₹… +
  additional structure (walkway, ladder, sliding door) ₹25,000 + KSEB charges ₹…" (the KSEB part only when KSEB is
  included in the price).
- Items-table rows stay as they are (no amount per row). Subsidy is not affected.

## Approaches considered
- **Added on top (chosen):** no adding up by hand; every total follows. Needs every reader of the price to use the gross.
- Part of the typed package price: only a split on the price page, nothing else changes; but the salesperson does the
  sum and the cost is easy to get wrong.

## Left to the builder
Exact wording of hints; where the gross helper lives (QM in app20.js, `qm_gross()` in PHP); tests in
tests/qm_calc.test.js and the quote-maker API test for the saved total.
