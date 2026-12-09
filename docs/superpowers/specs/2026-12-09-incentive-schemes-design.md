# Settings › Incentives: admin-made incentive schemes + sign-in notice (2026-12-09)

## Why
Owner: "SETTINGS - ADD NEW MENU CALLED INCENTIVES - WHERE ADMIN CAN ADD NEW INCENTIVE SCHEME. WHEN USERS LOGIN THEY
GET NOTIFICATION - ON/OFF FUNCTION." Today the milestone scheme is fixed in code (api/comm.php INC_TIERS / INC_OWN_RATE /
INC_START) and Settings › Accounts only shows it ("tell me the new figures to change them"). The owner wants to run new
schemes without a code change, and staff told about them when they sign in.

## Owner's decisions
- **A:** a scheme sets the rates that Finance › Incentive calculates with (not a notice only).
- **On/off = the sign-in notice only.** A scheme pays whether its notice is on or off.
- Approved the design below ("Yes, go ahead").

## Goals
- Settings › Incentives (admin only): list of schemes; New / Edit / Delete; notice switch on each row.
- A scheme: name, start month, optional end month, own-lead rate per kW, company-lead steps (n-th approved Meta / Office
  project in the person's calendar month → rate per kW; any number of steps, the last = "and onwards"), optional message
  to staff, notice on/off.
- The calculation uses, for each customer, the scheme in force in the month the customer was won.
- Staff with Incentive access (not BA, not admin) see one notice at each sign-in listing every scheme whose notice is on
  and that is current or starts later. "Got it" closes it; a page reload does not bring it back.

## Non-goals / anti-goals
- Amounts already paid on (part 1 recorded) never change. Existing amounts must stay the same after the upgrade.
- No per-role or per-person schemes; BA commission stays typed by hand.
- The notice never decides money.

## Rules (Claude's calls, stated to the owner and approved)
- **Which scheme a month uses:** among schemes with start ≤ month and (no end or end ≥ month), the one with the latest
  start (tie → newest id). A month no scheme covers works like the months before Nov 2026: amounts typed by hand,
  no approval step.
- **Editing / deleting** re-works only auto amounts not yet paid on (the existing inc_recalc rule). Start month in the
  past → a warning in the form. Delete → Recycle bin (trash_put), restorable.
- **Upgrade:** schema v97 creates `inc_schemes` and seeds "Milestone scheme" from 2026-11, own ₹3,000/kW, steps
  1–2 ₹1,000, 3–5 ₹2,000, 6+ ₹3,000, notice off — so every amount stays as it is.
- **Steps validation:** at least one step; "up to" numbers rising; the last step open-ended; rates 0–1,00,000 per kW.
- Settings › Accounts' "Incentive scheme" card becomes a link to Settings › Incentives.
- Staff's own milestone view shows the scheme of the month being viewed (name + rates).

## Approaches
1. **Own table `inc_schemes` + per-month lookup in the calculation (picked).** Each change is its own audit line;
   two admins cannot overwrite each other's list.
2. One JSON setting holding all schemes — simpler, but saved whole (last save wins) and no per-scheme history.
3. Notice-only schemes (owner's option B) — rejected by the owner.
