# Single line diagram on the KSEB documentation page — design

Date: 2026-12-06 · Status: draft for the owner's approval

## Why

Every net-metering file sent to KSEB needs a single line diagram (SLD) signed and sealed by Amber Electrical Contractors (AEC).
Amber has approved three SLD sheets for Jasper's systems (`Jasper_SLD_Schemes_All.pdf`, kept on the owner's desktop). Today each
customer's copy is edited by hand. The CRM already holds the profile and plant details. So the SLD should be made like the other
KSEB papers: pick the customer, check the filled-in values, then download an A4 PDF for Amber to sign.

## Goals

- A **Single line diagram** tab on the KSEB documentation page (`#/kseb/<customerId>`), beside the other papers. There is no new menu item.
- **Admins only.** Other users never see the tab, the saved values, the kept PDF copy or its card, and cannot get them from the API.
- Picking a customer **fills everything in** from the profile and Plant details, as the other tabs do.
- The CRM **picks the approved sheet that matches the system**. When no approved sheet fits, the tab says
  *"No approved SLD for this system"* and offers nothing to print.
- **Download PDF** gives one A4 landscape page. **Save**, **Save all to project** and the kept copy on the project's KSEB documents
  tab work as they do for the other papers.

## Non-goals

- No sheets beyond the three approved ones. Hybrid, plain string inverters and 3-phase micro systems get no SLD.
- No drawing engine. The number of panel boxes, strings, cable sizes and so on stay as drawn. The micro sheet keeps its 6 panel boxes
  whatever the panel count. Only the panel count in the details box changes.
- Amber's seal and signature are not printed. Amber signs the paper.
- No manual sheet switch (owner: "auto select recommended sld"). A wrong pick is fixed in Plant details, which also fixes the other papers.

## Anti-goals

- **Leaking old customers' details.** The approved PDF still carries earlier customers' names, consumer numbers and addresses,
  hidden under white boxes. The shipped templates must contain none of that text. The source PDF never goes into the repo.
- **Changing what Amber approved.** Only the labels listed below are rewritten. Every line, symbol and fixed rating stays exactly as approved.
- **Non-admins reaching the SLD** through any path: the tab, Save all, the project tab card, the kept file, or the API.

## Approaches considered

1. **Draw the diagram in code from the system** (SVG / pdf-lib vector). Any panel or string count would work. But every sheet would be a
   new drawing Amber has not approved, and it is much more work.
2. **The approved PDF as the background, with the variable labels erased and the customer's values printed in their place.**
   This uses the existing KSEB documents framework: a template PDF + a PNG preview + text ops drawn with pdf-lib.
3. **Blank fill-in sheet** printed with gaps to complete by hand. Little to build, but nothing is filled in.

**Picked: 2** (owner: "Use option 2"). It keeps Amber's approved drawing and fits the page the other KSEB papers already use.

## Where it lives

- `KD_TABS` (assets/app25.js) gets `['sld', 'Single line diagram']`, placed after Details of installation (builder's call on the exact
  spot). The tab is left out of the tab bar for non-admins (`kdIsAdmin()`). A non-admin who saved the tab as their last one gets the
  default tab.
- `KD.DOCS.sld` in assets/app24.js: `file: 'Single Line Diagram'`. Its page depends on the sheet (see below), so the page lookup
  used by the preview and `kdBuild` must take the sheet into account. Today they read `KD.DOCS[doc].page`.
- `KD.PAGES` gets three A4-landscape entries (`w ≈ 842, h ≈ 595`): `sld_se3`, `sld_se1`, `sld_mi1`. The preview box already uses
  each page's own aspect ratio.

## Picking the sheet

The sheet follows the **inverter's** phase, not the KSEB connection's. Owner, 2026-12-06: a single-phase inverter on a three-phase
connection gets the 1Ø sheet.

| Plant details › Inverter type | The inverter's phase | Sheet | Source page |
|---|---|---|---|
| Optimizer (SolarEdge) | three phase | `sld_se3`, SolarEdge with optimisers, 3Ø | 1 |
| Optimizer (SolarEdge) | single phase | `sld_se1`, SolarEdge with optimisers, 1Ø | 2 (page 3 is the same sheet) |
| Micro inverter | any connection (TSUN micros are single-phase) | `sld_mi1`, TSUN micro-inverter, 1Ø | 4 |
| anything else, or empty | | none | |

**The SolarEdge inverter's phase.** The inverter type cannot say it: the type is just "Optimizer (SolarEdge)". So it is worked out in this
order (my call):
1. **Plant details › Inverter model.** SolarEdge single-phase models are named in watts with an H, like `SE3000H` and `SE5000H`, so they
   are 1Ø. Three-phase models are named in kW with a K, like `SE5K`, `SE8K` and `SE10K`, so they are 3Ø. A model text that says
   "single phase" or "three phase" also counts.
2. **Otherwise, the KSEB connection phase** from the profile. This is right whenever the inverter matches the connection.
3. **Neither is known:** no SLD. The hint says *"Set the inverter model in Plant details, or the phase in the profile"*.

On the SolarEdge sheets the form shows an **Inverter model** field (`src: p.inverter_model`, so typing it fills Plant details on Save;
`inverter_model` is added to `KSEB_FILL['p']` in api/kseb.php, where it is missing today).
Typing a model there picks the sheet again straight away. The field is not printed. It only decides 1Ø or 3Ø. When the sheet changes,
the defaults that depend on the phase (breakers, fuse, labels) follow, unless they were edited.

- The sheet is shown read-only at the top of the form: *"Approved sheet: SolarEdge with optimisers · 1Ø — picked from Plant details"*,
  with a link to the customer's Plant details.
- With no match, the tab shows a hint card in place of the form: *"No approved SLD for this system"*, saying which detail decided it
  (for example *"Inverter type: Hybrid"* or *"Phase is not set in the profile"*), plus the link. Save and Download are not shown.
- Inverter type comes from `plant.inverter_type`. If that is empty, the builder may fall back to the first `plant.inverters[].type`.
- A plant whose system type is Off-grid or Hybrid gets no SLD. All three sheets are drawn "ON-GRID" and show no battery. (My call.)
- The sheet line names what decided it, for example *"1Ø, from inverter model SE3000H"* or *"3Ø, from the KSEB connection"*, so a wrong
  pick is easy to spot.
- The other KSEB papers keep using `K.invPhase` as they do today. Teaching it the SolarEdge model rule would also correct the inverter
  phase they print. That is a possible follow-up, not part of this work.

## What is filled in (the form, left side)

Defaults come from the customer and plant. Every field is editable, and an edit marks the field "edited", as on the other tabs. Fields
that map to a profile field (`src`) follow the owner's rule of 2026-11-18: what is typed fills or updates the profile on Save (`kseb_fill`).

**System**
- Capacity (kWp): the CRM's existing rule (comment in `K.defaults`, app24.js): **total plant capacity is always the inverter capacity**
  (listed inverters added up, else per-inverter size × count, else the capacity typed on the plant / project). This is the number the cover
  page, work completion report and ALMM declaration print, so the whole KSEB file agrees. It prints in the heading
  *"SINGLE LINE DIAGRAM – {kWp} kWp ON-GRID ROOFTOP SOLAR PV SYSTEM ({1Ø|3Ø})"* and in the title / project defaults. The phase
  symbol comes from the sheet. It is editable but not written back to the profile: it is worked out, not typed.

**Panels**
- Make: `panel_make`. Panel capacity (Wp): `panel_wattage`. Number of panels: `panel_count`.
- Total capacity (Wp): Wp × count, as a field that follows those two until edited.
- Optimiser details (SolarEdge sheets only): default `1000S (1000W, 80Vdc)`, the approved sheet's value.

**Inverter**
- Make: `inverter_make`. When empty, the sheet's printed make (`SOLAR EDGE` / `TSUN`).
- Capacity (kW): the same inverter total as the heading.
- The inverter label on the drawing is built from these values: *"{1Ø|3Ø} {kW}KW ON-GRID SOLAR INVERTER"*, or for the micro sheet
  *"1Ø {kW}KW ON-GRID MICRO-SOLAR INVERTER"*. It is not a separate field.

**Protection.** Defaults are the approved sheet's values. They are editable per drawing and not stored in the profile.
- ACDB MCB: 3Ø `32A 4P`, 1Ø `20A 2P`.
- DCDB MCB: 3Ø `25A DP`, 1Ø `16A DP`.
- DC fuse: 3Ø `25A 1000V FUSE`, 1Ø `15A 1000V`.
- The builder confirms which of these labels each sheet actually carries. The micro sheet may have no DC side.

**Title block**
- Title: `{kWp}kWp ROOF TOP SOLAR PV PLANT`. Project: the same default.
- Client: `{NAME}, ({consumer no.})`, with the address on a second, smaller line (address, district, pincode).
- Date: as on the other tabs (today, or the saved copy's date).
- Drawing no.: the number in the gap of `AEC/JSS/__/01`. For a customer with no saved SLD, it defaults to the highest number saved on
  any SLD + 1. Once saved, it is kept. It is editable. Duplicates are allowed (builder may warn).

**Kept exactly as printed:** the subtitle, meter ratings (1Ø `240V 5-30A`, 3Ø `415V 10-60A`), the 63A fuse, cable sizes, earthing,
the lightning arrester, the panel and optimiser boxes, "Drawn: SYAM N J", "Checked / Approved: AEC", and the Amber and Jasper blocks.

Text must fit its space. A long value shrinks to a floor size. Past that, the existing "Too much text to fit" warning applies and
Download is refused, as on the other tabs.

## Saving, downloading, keeping

- Saved like every KSEB paper: `gen_docs` kind `kseb_sld`. Only the fields that differ from the profile are stored, plus the date and the
  drawing no., so a corrected profile prints corrected. The picked sheet is not stored: it is always worked out from the current details.
- Download PDF: A4 landscape, file name `Single Line Diagram - {Customer}.pdf`. A copy is kept with gen key `kseb:sld`, so it shows on
  the project's KSEB documents tab.
- Keeping the copy marks the checklist line **Single line drawing** as *Ready* (made, not yet handed in), like the other papers
  (`KSEB_PAPER_ITEMS['kseb:sld'] = 'Single line drawing'`). Deleting the copy puts it back to Pending, as for the others.
  The checklist line itself stays visible to everyone, as today.
- **Save all to project** includes the SLD for admins only, and only when a sheet is picked. Otherwise it is named in the
  "not saved" list: *"Single line diagram (no approved sheet)"*.

## Admin only: every path

- **Server, `kseb/get`:** `saved.sld` is null for non-admins (the drawing-no. counter is admin-only too).
- **Server, `kseb/save`:** `doc: 'sld'` from a non-admin → 403.
- **Server, `files/keep`:** gen `kseb:sld` from a non-admin → 403.
- **Server, `projects/get`:** `kseb_papers` leaves out gen `kseb:sld` for non-admins.
- **Server, file serving:** the download of a kept `kseb:sld` file by id, and the documents zip, refuse it or leave it out for
  non-admins. The builder checks every route that serves `files` rows with a `gen`.
- **Browser:** the tab, its card on the project's KSEB documents tab, and its place in Save all are hidden for non-admins.

## Templates (one-off build tool)

- **The source is checked.** All its labels, and the hidden old title-block values, are real, selectable text: PyMuPDF extracts them.
  The line art is vector paths (364 drawings on a sheet). So text-only redaction works, and so does a text-based leak check. The
  builder runs the tool on this machine from a copy of the PDF in the session's scratch folder, outside the repo.
- A script (`tools/sld_templates.py`, or a `--sld` option on tools/kseb_templates.py) reads the approved PDF from a path given on the
  command line. It never copies the PDF into the repo. It takes pages 1, 2 and 4 and does the following:
  - Removes all text in the rewritten areas and **all hidden text** (the old title-block values under the white boxes) with text-only
    redactions, so the line art stays.
  - Scales A3 (1191 × 842 pt) to A4 landscape (842 × 595 pt).
  - Writes `assets/kseb/sld-se3.pdf`, `sld-se1.pdf`, `sld-mi1.pdf` and their PNG previews. New file names are used for any later change,
    as with the other templates.
- **Leak check, as part of the script.** The text left in each output must be only the fixed labels, checked against an allow-list. The
  script fails if anything else remains. Tests never use real names or consumer numbers.
- Fonts: the sheets use italic labels. `K.FONTS` and `KD_FONT` gain Helvetica Oblique and Bold Oblique (pdf-lib standard fonts).

## Tests

- **PHP API tests:** a non-admin gets 403 for save `sld` and keep `kseb:sld`; `get` hides `saved.sld`; `projects/get` hides the kept
  copy; an admin saves, the drawing no. counts up, keeping marks the checklist Ready, and deleting it marks it Pending.
- **Node tests:** sheet picking: every row of the table; `SE3000H` on a three-phase connection → 1Ø; `SE10K` → 3Ø; no model → the
  connection; nothing known → none; a micro on a three-phase connection → the micro sheet; Hybrid / Off-grid → none. Also default values;
  the layout keeps every op inside the page; a long value shrinks and then overflows.
- **Template check:** the leak check above, plus a test that the shipped PDFs carry no text outside the allow-list.
- Screenshots of every state go to the owner before pushing: admin with each of the three sheets, no sheet, non-admin (no tab),
  the project KSEB documents tab as admin and non-admin, and a phone width.

## Left to the builder

- Exact label positions, sizes and alignment on each sheet, from the source PDF.
- Where in the tab order the SLD sits, and the exact hint wording.
- How the page lookup takes the sheet (a `pageFor(values/ctx)` on the doc, or similar).
- How the next drawing no. is worked out (a query over `gen_docs` kind `kseb_sld`).

## Calls made (not asked of the owner)

- The sheet cannot be switched by hand. With no match there is nothing to print.
- Off-grid and Hybrid systems get no SLD.
- A SolarEdge inverter's phase is read from its model (`SE3000H` = 1Ø, `SE10K` = 3Ø), else from the KSEB connection.
- The heading kWp follows the CRM's rule "total plant capacity is always the inverter capacity", so the SLD matches the rest of the KSEB file.
- Breakers and the fuse default to the approved sheet's ratings and can be edited per drawing.
- Title, client and project follow the pattern found in the old hidden text.
- The drawing no. counts up automatically and stays editable.
- Keeping the copy marks "Single line drawing" Ready, like the other papers. Earlier I said it would not.
- The kept copy shows on the project's KSEB documents tab, like the other papers. Earlier I said "Documents", which was wrong.
