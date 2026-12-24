# Customer phone numbers: three numbers and an OTP tick (approved 2026-12-24)

**Why.** The KSEB, PM Surya Ghar and bank portals send their codes to one of the customer's numbers. Staff need to see at once which one,
and to change it without opening the edit form. Owner's words on the first drawing: "avoid duplication and repetition, tick without editing".

**What.** Customer page > Personal & contact, one "Phone numbers" block instead of separate Phone / Alternate phone rows.

- Three numbers at most: Main (`phone`), Alternate (`alt_phone`, moved up from More details, saved values kept), Alternate (`alt_phone2`, new).
- Normal view: each filled number is a line: tick box, number (click still copies it), grey "Main" / "Alternate". The ticked line is green
  with an "OTP" pill. One instruction for the whole block: "Tick the one that gets the OTP".
- A tap on the box saves straight away. A tap on the ticked box removes the tick. Only one number is ticked.
- Empty numbers take no line. "+ Add number" (until all three are filled) opens the edit form.
- Edit form: three inputs, no ticks. The same number twice on one customer is refused, with the reason.
- The tick belongs to the number: it goes when the number is deleted and follows it when it moves to another line.
- Search, the customer list box and the "already in the CRM" check also find the third number.

**Not in it.** The CRM sends no codes; the tick is a note for staff. KSEB / bank papers still print Phone and the first Alternate.
Existing customers start with no tick. People who may only read customers see the tick but cannot change it.

**Approaches.** (1) One list with a tick per line: chosen. (2) A separate "OTP number" field or select: repeats the number.
(3) A table of numbers per customer: more than three numbers was not asked for, and every reader of `phone` / `alt_phone` would change.

**How.** `customers.alt_phone2` (text) and `customers.code_phone` ('' or 'phone' / 'alt_phone' / 'alt_phone2'), added in migrate() v109 and
kept out of the `$E['customers']` list, so a customer saved by the general form cannot blank them (as leads.appt_time). "otp" is not in the
column name because the audit log hides such columns as secrets. `profile/page_save` saves the numbers, `profile/code_phone` the tick.
