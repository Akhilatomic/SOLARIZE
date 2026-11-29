# Staff tasks and referral tracking — design (2026-11-29)

**Why:** the CRM has lead call-backs but no general to-do list, and "Referral" is only a lead source: nobody records who referred the lead or what they are owed.

**Owner's choices (2026-11-29):**
- Tasks: anyone can give a task to anyone (incl. themself); managers (admin, assistant manager) see everyone's tasks.
- Task extras, all wanted: link to a lead/customer/project, repeating tasks, dashboard + calendar, a checklist inside a task.
- Referrer = an existing customer OR any person typed by name + phone (friend, electrician, contractor).
- Reward = fixed ₹ per kW of the referred plant (rate in settings), earned once the referred lead becomes a customer and the admin approves; the admin can change the amount.

## Part 1 — Staff tasks
- Permission module `tasks` (all roles read+write by default incl. BA; a BA can only link tasks to their own leads/customers — ba_gate already checks customer_id/lead_id/project_id params; a BA can only assign to themself or to their customer's owner? → simpler: BA tasks are personal (assign to self only)).
- Menu entry "Tasks" in the top block (after Calendar), icon line-style checkbox; route `#/tasks`, `#/tasks/<id>`.
- Table `tasks`: id, title, notes, assigned_to (user), created_by, due_date (Y-m-d), due_time (HH:MM optional), priority (Low/Normal/High), status (Open/Done/Cancelled), done_at, done_by, lead_id, customer_id, project_id, repeat ('' / daily / weekly / monthly / yearly), repeat_until, parent_id (the task it repeated from), checklist JSON [{t, done}], remind_sent, created, updated. Indexes on (assigned_to, status, due_date), customer_id, lead_id, project_id.
- Repeating: marking a repeating task Done creates the next one (same fields, next due date by the rule, checklist unticked, parent_id) unless past repeat_until.
- Alerts (bell, fire once): given a task by someone else (`task_assign`); due now (at due_time, or 09:00 local on the due date when no time) → `task_due` to the assignee (remind_sent flag), from the bell poll + hourly housekeeping (like callback_alerts); done by someone else → `task_done` to the creator.
- Page: tabs My tasks · Given by me · All (managers) · Done; groups Overdue / Today / Tomorrow / Later / No date; quick add bar (title + date + person); task window: title, notes, person, due date/time, priority, link (lead/customer/project search), repeat, checklist (add/tick/remove), Done/Reopen/Cancel/Delete (Recycle bin).
- Linked records: a "Tasks" box on the lead modal, customer profile (Overview) and project page listing open tasks + "Add task" prefilled with the link.
- Dashboard: tile "My tasks today / overdue"; calendar shows tasks with a due date as read-only items (title, person), click opens the task.

## Part 2 — Referral tracking
- Table `referrers`: id, name, phone, customer_id (when the referrer is a customer), upi / bank note, note, created_by, created. Unique by phone (digits) when given; a customer referrer is unique by customer_id.
- Leads and customers get `referrer_id` (copied lead → customer on convert, like lead_type). Lead/customer forms: when source is Referral (or any source) a "Referred by" picker: search customers + referrers, or add a new person (name + phone).
- Table `referral_rewards`: one row per referred customer: customer_id (unique), referrer_id, kw, rate, amount, auto (amount follows kW × rate until approved/edited), status (Pending / Approved / Paid / Rejected), approved_by/at, paid_on, mode, ref_no, note.
  - Created when a referred lead becomes a customer, or when a customer gets a referrer. kW = SUM(projects.kw) else lead/customer kw (same as the incentive rule in api/comm.php). Rate from settings `ref_rate_per_kw` (default ₹1,000/kW, editable by admin).
  - Admin approves (may change the amount), then records the payment (date, mode, ref no. required unless Cash). Finance access needed to see amounts.
- Screens: "Referrals" page (menu under Finance group next to Commission/Incentive, or under Leads — builder decides with the owner's existing menu rules): Referrers list (name, phone, customer link, referred count, converted count, total earned, paid, due) + Rewards list with Approve / Pay; referrer page with their referred leads/customers.
- Lead list / profile: "Referred by" shown; a referrer who is a customer shows "Referred N" on their profile.
- Bell: `ref_new` to admins when a reward becomes Pending.

## Tests
- tests/tasks_api_test.php, tests/referral_api_test.php (registered before the final reset test), pure rules Node-tested (next repeat date, task groups, reward amount).
