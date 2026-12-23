<?php
/* Service desk — AMC plans, AMC contracts, automatic AMC visits and alerts, service bills and payments (Task 3 of
   docs/superpowers/plans/2026-11-29-service-desk.md). Dispatched from handle_service() (api/service.php) for SVC_AMC_ACTIONS.

   How it links up:
   - A contract (amc_contracts) belongs to a customer and usually a project. Its jobs are rows of `services` with contract_id set
     (column added by svc_amc_upgrade in api/lib.php). The automatic AMC visit is a ticket (source 'AMC', category 'AMC visit') with
     one Scheduled job of type 'AMC visit' whose contract_id is the contract; the ticket is found through that job.
   - The latest Active contract of a project is copied back to projects.amc_start / amc_end / amc_interval (svc_amc_mirror), so the
     pipeline step 4 board and the project AMC tab keep working; the pipeline 'amc' action calls svc_amc_from_project() so a date set
     there also lands on a contract.
   - Next visit: interval months after the last Done visit of the contract (its own jobs, and the old project visit log rows that have
     no ticket), or after the start when none — svc_next_visit(), the same rule as SVC.nextAmcVisit (assets/app55.js).
   - Bills (svc_bills): kind amc (ref_id = contract), service / spares (ref_id = job). Money: reading needs 'finance', writing needs
     'finance' write as well as 'service' write. Numbers PREFIX/SRV/FY/NNN (bills) and PREFIX/SRR/FY/NNN (payment receipts),
     counters seq_srv_FY / seq_srr_FY in settings, given inside BEGIN IMMEDIATE and never below the highest number in use.
   Alerts (svc_alerts, from housekeeping() and the bell poll), each fired once by an atomic UPDATE … WHERE flag … + rowCount():
   svc_due (tickets.due_alerted), amc_due (amc_contracts.visit_alerted = the visit date), amc_end (amc_contracts.end_alerted),
   and Active contracts past their end become Expired; spare_low and gen_low come from api/service_more.php. */

const SVC_AMC_GET = ['plan_list', 'amc_list', 'amc_get', 'bill_list', 'bill_get', 'bill_prefill', 'pay_list', 'ticket_bills'];
const SVC_AMC_ACTIONS = ['plan_list', 'plan_save', 'plan_delete', 'amc_list', 'amc_get', 'amc_save', 'amc_give', 'amc_renew', 'amc_cancel', 'alerts_run',
  'bill_list', 'bill_get', 'bill_prefill', 'bill_save', 'bill_cancel', 'pay_list', 'pay_save', 'pay_delete', 'ticket_bills'];
const SVC_AMC_ST = ['Active', 'Expired', 'Cancelled'];
const SVC_BILL_KINDS = ['amc' => 'AMC', 'service' => 'Service', 'spares' => 'Spares'];
const SVC_BILL_ST = ['Unpaid', 'Part paid', 'Paid', 'Cancelled'];
const SVC_PAY_MODES = ['Cash', 'UPI', 'Bank transfer', 'Cheque', 'Card'];
const SVC_AMC_END_DAYS = 30; /* "AMC ends soon" alert, and the Ending ≤ 30 days count */
const SVC_AMC_MAX_RUN = 25;  /* automatic AMC tickets made per run at most (a first run over old data spreads over a few runs) */

/* the columns and the one-time copy for a database that reached v85 before this step (cheap: one settings lookup per request) */
function svc_amc_ready() { static $ok = false; if ($ok) return; $ok = true;
  if ((int)row("SELECT COUNT(*) n FROM settings WHERE k IN ('svc_amc_v1','svc_amc_v2')")['n'] < 2) svc_amc_upgrade(db()); } /* v2: periodic maintenance columns + plan */
function svc_managers() { return array_map(fn($r) => (int)$r['id'], rows("SELECT id FROM users WHERE active=1 AND COALESCE(deleted,0)=0 AND role IN ('admin','assistant_manager') ORDER BY id")); }
/* who may write bills and payments: someone who reads the Service desk and the money, and either writes both (the admin) or does the
   books (Edit on Accounts — the Accounts role, owner 2026-11-29: "the accounts staff handle billing") */
function svc_bill_writer() { return can('service') && can('finance') && ((can('service', true) && can('finance', true)) || can('accounts', true)); }
function svc_fin_need() { if (!svc_bill_writer()) fail('Not allowed for your role', 403); }
function svc_fin_read() { need('service'); need('finance'); }
function svc_money($v) { return round((float)$v, 2); }

/* ---------- dates: KEEP IN STEP with SVC.addMonths / SVC.nextAmcVisit (assets/app55.js) ---------- */
function svc_add_months($d, $n) { $s = svc_ymd($d); if ($s === '') return '';
  [$y, $m, $dd] = array_map('intval', explode('-', $s)); $tot = $y * 12 + ($m - 1) + (int)$n; $ny = (int)floor($tot / 12); $nm = $tot - $ny * 12;
  $last = (int)date('t', mktime(12, 0, 0, $nm + 1, 1, $ny)); return sprintf('%04d-%02d-%02d', $ny, $nm + 1, min($dd, $last)); }
function svc_add_days($d, $n) { $s = svc_ymd($d); return $s === '' ? '' : date('Y-m-d', strtotime("$s 12:00 " . ((int)$n >= 0 ? '+' : '') . (int)$n . ' days')); }
function svc_next_visit(array $c, $last) {
  if (($c['status'] ?? '') !== '' && $c['status'] !== 'Active') return null;
  $start = svc_ymd($c['start'] ?? ''); if ($start === '') return null;
  $iv = max(1, (int)round((float)($c['interval_months'] ?? 0) ?: 6)); $l = svc_ymd((string)$last);
  $base = $l !== '' && $l >= $start ? $l : $start; $k = 1; $next = svc_add_months($base, $iv); $end = svc_ymd($c['end'] ?? '');
  /* first_visit (Give service, counted from the DCR date): the marks before it are skipped, so no overdue visits on day one */
  $first = svc_ymd($c['first_visit'] ?? ''); while ($first !== '' && $next < $first && $k < 600) $next = svc_add_months($base, $iv * ++$k);
  return $end !== '' && $next > $end ? null : $next; }
function svc_days_between($a, $b) { return (int)round((strtotime(svc_ymd($b) . ' 12:00') - strtotime(svc_ymd($a) . ' 12:00')) / 86400); }

/* ---------- bill totals: KEEP IDENTICAL to SVC.billTotals in assets/app55.js (tests/svc.test.js and tests/service_amc_test.php
   check the same cases). Each line's amount (qty × rate) rounded to the paisa; its GST rounded to the paisa on that line; taxable and
   GST are the sums; total = taxable + GST rounded to the rupee, half up; round_off = total − (taxable + GST). Sums in whole paise.
   floor(x + 0.5) is JavaScript's Math.round (PHP's round() goes away from zero on a negative half). ---------- */
function svc_bill_totals(array $lines) { $tx = 0; $g = 0;
  foreach ($lines as $l) { if (!is_array($l)) continue; $x = (float)($l['qty'] ?? 0) * (float)($l['rate'] ?? 0);
    $amt = (int)floor($x * 100 + ($x >= 0 ? 1e-7 : -1e-7) + 0.5); $tx += $amt; $g += (int)floor($amt * (float)($l['gst'] ?? 0) / 100 + 1e-7 + 0.5); }
  $exact = $tx + $g; $total = (int)floor($exact / 100 + 0.5) * 100;
  return ['taxable' => $tx / 100, 'gst' => $g / 100, 'total' => $total / 100, 'round_off' => ($total - $exact) / 100]; }

/* ---------- numbering: PREFIX/SRV/FY/NNN and PREFIX/SRR/FY/NNN (same pattern as rcpt_next_no in api/gen.php). Inside BEGIN IMMEDIATE. */
function svc_fy_no($tb, $col, $mid, $date) {
  $fy = gen_fy($date ?: date('Y-m-d')); $k = 'seq_' . strtolower($mid) . "_$fy";
  $raw = (string)(row('SELECT v FROM settings WHERE k=?', [$k])['v'] ?? '0'); $n = (int)(json_decode($raw, true) ?? $raw);
  foreach (rows("SELECT $col n FROM $tb WHERE $col LIKE ?", ["%/$mid/$fy/%"]) as $r) $n = max($n, (int)substr(strrchr((string)$r['n'], '/'), 1));
  $n++; kv_set($k, $n);
  $pre = trim((string)(settings()['company']['quote_prefix'] ?? 'JS')) ?: 'JS';
  return sprintf('%s/%s/%s/%03d', $pre, $mid, $fy, $n); }

/* ---------- plans ---------- */
function svc_plan($id) { return $id ? row('SELECT * FROM amc_plans WHERE id=?', [(int)$id]) : null; }
function svc_plan_out(array $p, $fin) { foreach (['id', 'months', 'visits_per_year', 'hidden'] as $k) $p[$k] = (int)$p[$k]; $p['gst'] = (float)$p['gst'];
  if ($fin) $p['price'] = (float)$p['price']; else unset($p['price']); if (isset($p['used'])) $p['used'] = (int)$p['used']; return $p; }
function svc_plan_interval(?array $pl) { return $pl ? max(1, min(24, (int)round(12 / max(1, (int)$pl['visits_per_year'])))) : 6; }
/* the job an automatic visit of this plan gets: the plan's type of visit, else 'AMC visit' */
function svc_plan_vtype($t) { return in_array((string)$t, svc_job_types(), true) ? (string)$t : 'AMC visit'; }

/* ---------- contracts ---------- */
const SVC_AMC_LAST = "(SELECT MAX(COALESCE(date(s.done_at, '+330 minutes'), NULLIF(s.date,''))) FROM services s WHERE s.status='Done' AND (s.contract_id=a.id OR (a.project_id IS NOT NULL AND s.project_id=a.project_id AND s.ticket_id IS NULL AND s.contract_id IS NULL)))";
const SVC_AMC_OPEN = "FROM services s WHERE s.status IN ('Scheduled','In progress') AND (s.contract_id=a.id OR (a.project_id IS NOT NULL AND s.project_id=a.project_id AND s.ticket_id IS NULL AND s.contract_id IS NULL)) ORDER BY s.date, s.id LIMIT 1";
function svc_amc_rows($where, array $p = [], $tail = '', $scope = true) { /* $scope false: every customer (the alerts run in anyone's request) */
  return rows("SELECT a.*, c.name customer_name, c.phone, c.district, p.kw, p.title project_title, pl.name plan_name, pl.gst plan_gst, pl.months plan_months, pl.visits_per_year, pl.visit_type,
      " . SVC_AMC_LAST . " last_done, (SELECT s.id " . SVC_AMC_OPEN . ") open_job, (SELECT s.ticket_id " . SVC_AMC_OPEN . ") open_ticket, (SELECT s.date " . SVC_AMC_OPEN . ") open_date,
      b.no bill_no, b.status bill_status, b.total bill_total
    FROM amc_contracts a LEFT JOIN customers c ON c.id=a.customer_id LEFT JOIN projects p ON p.id=a.project_id LEFT JOIN amc_plans pl ON pl.id=a.plan_id LEFT JOIN svc_bills b ON b.id=a.bill_id
    WHERE $where AND " . ($scope ? cust_scope('c') : '1=1') . " $tail", $p); }
function svc_amc_out(array $r, $fin) { $today = date('Y-m-d');
  foreach (['id', 'customer_id', 'project_id', 'plan_id', 'interval_months', 'renewed_from', 'bill_id', 'open_job', 'open_ticket', 'created_by', 'end_alerted', 'plan_months', 'visits_per_year'] as $k)
    if (array_key_exists($k, $r)) $r[$k] = $r[$k] === null ? null : (int)$r[$k];
  $r['next_visit'] = svc_next_visit($r, $r['last_done'] ?? '');
  $r['days_left'] = svc_ymd($r['end'] ?? '') !== '' ? svc_days_between($today, $r['end']) : null;
  $r['plan_gst'] = $r['plan_gst'] === null ? null : (float)$r['plan_gst'];
  if ($fin) { $r['price'] = (float)$r['price']; $r['bill_total'] = $r['bill_total'] === null ? null : (float)$r['bill_total']; }
  else unset($r['price'], $r['bill_id'], $r['bill_no'], $r['bill_status'], $r['bill_total']);
  unset($r['visit_alerted']); return $r; }
function svc_contract($id) { $r = svc_amc_rows('a.id=?', [(int)$id]); if (!$r) fail('AMC contract not found', 404); return $r[0]; }
/* the project's AMC dates follow its contracts: the Active one running today (latest start), else the next Active one, else the latest
   Expired one, else none. Written directly (not through the generic CRUD, where amc_* are protected). */
function svc_amc_mirror($pid) { $pid = (int)$pid; if (!$pid) return; $today = date('Y-m-d');
  $c = row("SELECT start, end, interval_months FROM amc_contracts WHERE project_id=? AND status='Active' AND start<=? ORDER BY start DESC, id DESC LIMIT 1", [$pid, $today])
    ?: row("SELECT start, end, interval_months FROM amc_contracts WHERE project_id=? AND status='Active' ORDER BY start, id LIMIT 1", [$pid])
    ?: row("SELECT start, end, interval_months FROM amc_contracts WHERE project_id=? AND status='Expired' ORDER BY end DESC, id DESC LIMIT 1", [$pid]);
  if ($c) q('UPDATE projects SET amc_start=?, amc_end=?, amc_interval=?, updated=CURRENT_TIMESTAMP WHERE id=?', [$c['start'], $c['end'], (int)$c['interval_months'], $pid]);
  else q("UPDATE projects SET amc_start='', amc_end='', updated=CURRENT_TIMESTAMP WHERE id=?", [$pid]); }
/* pipeline step 4 / the project AMC tab saved the dates (api/pipeline.php 'amc'): the project's contract follows. No start = its Active
   contract is cancelled; new dates after an expired contract's end = a renewal (new contract, renewed_from); otherwise that contract changes. */
function svc_amc_from_project($pid) { svc_amc_ready();
  $p = row('SELECT id, customer_id, amc_start, amc_end, amc_interval FROM projects WHERE id=?', [(int)$pid]); if (!$p || !(int)$p['customer_id']) return;
  $c = row("SELECT * FROM amc_contracts WHERE project_id=? AND status IN ('Active','Expired') ORDER BY CASE status WHEN 'Active' THEN 0 ELSE 1 END, start DESC, id DESC LIMIT 1", [(int)$p['id']]);
  $start = svc_ymd($p['amc_start']); $end = svc_ymd($p['amc_end']); $iv = max(1, min(24, (int)$p['amc_interval'] ?: 6));
  if ($start === '') { if ($c && $c['status'] === 'Active') { q("UPDATE amc_contracts SET status='Cancelled', note=TRIM(note || ' · AMC removed on the project'), updated=CURRENT_TIMESTAMP WHERE id=?", [(int)$c['id']]);
      audit('amc_cancel', 'amc_contracts', (int)$c['id'], 'AMC removed on the project'); } return; }
  $st = $end !== '' && $end < date('Y-m-d') ? 'Expired' : 'Active';
  if ($c && !($c['status'] === 'Expired' && $c['end'] !== '' && $start > $c['end'])) {
    if ($c['start'] === $start && $c['end'] === $end && (int)$c['interval_months'] === $iv && $c['status'] === $st) return;
    q('UPDATE amc_contracts SET start=?, end=?, interval_months=?, status=?, end_alerted=CASE WHEN end=? THEN end_alerted ELSE 0 END, updated=CURRENT_TIMESTAMP WHERE id=?', [$start, $end, $iv, $st, $end, (int)$c['id']]);
    audit('amc_update', 'amc_contracts', (int)$c['id'], 'From the project AMC dates'); return; }
  q("INSERT INTO amc_contracts(customer_id, project_id, plan_id, start, end, interval_months, price, status, renewed_from, note, created_by) VALUES(?,?,?,?,?,?,?,?,?,?,?)",
    [(int)$p['customer_id'], (int)$p['id'], $c ? $c['plan_id'] : null, $start, $end, $iv, $c ? (float)$c['price'] : 0, $st, $c ? (int)$c['id'] : null, 'Set on the project AMC', uid() ?: null]);
  audit('amc_create', 'amc_contracts', (int)db()->lastInsertId(), 'From the project AMC dates'); }

/* the automatic AMC visit: a ticket (source AMC, unassigned) with one Scheduled job on the due date, of the plan's type of visit
   ('AMC visit' unless the plan says e.g. 'Periodic maintenance') */
function svc_amc_vtitle(array $c) { $vt = svc_plan_vtype($c['visit_type'] ?? ''); $plan = $c['plan_name'] ?: 'AMC';
  return $vt === 'AMC visit' ? "AMC visit — $plan" : (mb_strtolower($plan) === mb_strtolower($vt) ? $vt : "$vt — $plan"); }
/* the automatic visit goes straight to the technician of the customer's place (Service desk settings › Technician by place) when one is set:
   the ticket is Visit scheduled and the visit is theirs; otherwise both wait, Open, for a manager. Returns [ticket id, job id, no, technician id, place]. */
function svc_amc_make_visit(array $c, $date) {
  $plan = $c['plan_name'] ?: 'AMC'; $today = date('Y-m-d'); $vt = svc_plan_vtype($c['visit_type'] ?? '');
  [$to, $place] = function_exists('svc_area_tech') ? svc_area_tech(svc_area_cust($c['customer_id'])) : [0, '']; $tn = $to ? svc_uname($to) : '';
  $due = $date >= $today ? "$date 23:59" : svc_due(svc_now(), 'Normal');
  $w = svc_plant((int)$c['customer_id'])['warranty'];
  db()->exec('BEGIN IMMEDIATE');
  try { $no = svc_next_no();
    q("INSERT INTO tickets(no, customer_id, project_id, source, category, priority, status, title, details, visit_date, due_by, warranty, assigned_to) VALUES(?,?,?,'AMC','AMC visit','Normal',?,?,?,?,?,?,?)",
      [$no, (int)$c['customer_id'], $c['project_id'] ?: null, $to ? 'Visit scheduled' : 'Open', mb_substr(svc_amc_vtitle($c), 0, 160), ($vt === 'AMC visit' ? 'AMC contract ' : "$plan · ") . $c['start'] . ' to ' . ($c['end'] ?: 'open') . ' · a visit every ' . (int)$c['interval_months'] . ' months', $date, $due, $w, $to ?: null]);
    $tid = (int)db()->lastInsertId();
    q("INSERT INTO services(ticket_id, customer_id, project_id, contract_id, type, date, status, assigned_to, technician, notes, user) VALUES(?,?,?,?,?,?,'Scheduled',?,?,'','System')",
      [$tid, (int)$c['customer_id'], $c['project_id'] ?: null, (int)$c['id'], $vt, $date, $to ?: null, $tn]);
    $jid = (int)db()->lastInsertId();
    $lg = [['create', "$vt due on $date — logged automatically · Normal · AMC visit · from AMC"]];
    if ($to) $lg[] = ['assign', "Given to $tn · by place ($place)"];
    $lg[] = ['job', "Visit added · $vt · " . date('j M', strtotime($date)) . ($to ? " · $tn" : '')];
    foreach ($lg as [$k, $tx])
      q("INSERT INTO ticket_log(ticket_id, kind, text, user_id, user) VALUES(?,?,?,NULL,'System')", [$tid, $k, $tx]);
    db()->exec('COMMIT'); } catch (Throwable $e) { db()->exec('ROLLBACK'); throw $e; }
  audit('svc_amc_visit', 'tickets', $tid, "$no · contract " . (int)$c['id'] . " · $date" . ($to ? " · $tn" : ''));
  return [$tid, $jid, $no, $to, $tn]; }

/* Alerts and automatic AMC visits. The overdue-ticket check runs on every call (one indexed lookup); the AMC part runs at most every
   10 minutes unless $force (the 'alerts_run' action, tests). Returns what it did. */
function svc_alerts($force = false) {
  svc_amc_ready(); $now = svc_now(); $today = date('Y-m-d'); $n = ['svc_due' => 0, 'amc_due' => 0, 'amc_end' => 0, 'expired' => 0];
  $done = "('" . implode("','", SVC_DONE) . "')";
  foreach (rows("SELECT t.id, t.no, t.customer_id, t.assigned_to, t.title, t.due_by, c.name FROM tickets t LEFT JOIN customers c ON c.id=t.customer_id WHERE t.due_alerted=0 AND t.due_by<>'' AND t.due_by<? AND t.status NOT IN $done LIMIT 100", [$now]) as $t) {
    if (!q('UPDATE tickets SET due_alerted=1 WHERE id=? AND due_alerted=0', [(int)$t['id']])->rowCount()) continue; /* another request sent it */
    $to = $t['assigned_to'] && svc_user_ok($t['assigned_to']) ? [(int)$t['assigned_to']] : svc_managers();
    foreach ($to as $u) notif_add($u, 'svc_due', mb_substr($t['no'] . ' · ' . ($t['name'] ?? '') . ' · ' . $t['title'] . ' — was due ' . date('j M, g:i A', strtotime($t['due_by'])), 0, 200), ['service_id' => (int)$t['id'], 'customer_id' => (int)$t['customer_id']]);
    $n['svc_due']++; }
  $n += svc_more_alerts_fast(); /* spares low (api/service_more.php) */
  $n['eve'] = function_exists('svc_eve_alerts') ? svc_eve_alerts() : 0; /* the technicians' visit reminder at the set hour (api/service_digest.php) */
  if (!$force) { $last = (int)json_decode((string)(row("SELECT v FROM settings WHERE k='svc_alerts_at'")['v'] ?? '0'));
    if (time() - $last < 600) return $n; }
  kv_set('svc_alerts_at', time());
  foreach (rows("SELECT id, project_id FROM amc_contracts WHERE status='Active' AND end<>'' AND end<?", [$today]) as $c)
    if (q("UPDATE amc_contracts SET status='Expired', updated=CURRENT_TIMESTAMP WHERE id=? AND status='Active'", [(int)$c['id']])->rowCount()) { $n['expired']++; svc_amc_mirror($c['project_id']); }
  $mg = svc_managers();
  if (mod_on('svc_amc')) { /* switched off: no reminders and no automatic visits */
  foreach (rows("SELECT a.id, a.customer_id, a.end, c.name, pl.name plan FROM amc_contracts a LEFT JOIN customers c ON c.id=a.customer_id LEFT JOIN amc_plans pl ON pl.id=a.plan_id
      WHERE a.status='Active' AND a.end<>'' AND a.end>=? AND a.end<=? AND COALESCE(a.end_alerted,0)=0", [$today, date('Y-m-d', strtotime('+' . SVC_AMC_END_DAYS . ' days'))]) as $c) {
    if (!q('UPDATE amc_contracts SET end_alerted=1 WHERE id=? AND COALESCE(end_alerted,0)=0', [(int)$c['id']])->rowCount()) continue;
    svc_wa_queue('amc_ending', $c['customer_id'], ['end_date' => date('j M Y', strtotime($c['end'])), 'plan' => $c['plan'] ?: 'AMC'], 'amc_end:' . $c['id'] . ':' . $c['end']);
    foreach ($mg as $u) notif_add($u, 'amc_end', mb_substr('AMC ends on ' . date('j M Y', strtotime($c['end'])) . ': ' . ($c['name'] ?? '') . ($c['plan'] ? ' · ' . $c['plan'] : '') . ' — renew it from the AMC tab', 0, 200), ['customer_id' => (int)$c['customer_id']]);
    $n['amc_end']++; }
  $lim = date('Y-m-d', strtotime('+' . max(1, (int)svc_settings()['amc_remind_days']) . ' days'));
  foreach (svc_amc_rows("a.status='Active' AND a.start<=?", [$lim], 'ORDER BY a.id', false) as $c) {
    if ($n['amc_due'] >= SVC_AMC_MAX_RUN) break;
    if ($c['open_job']) continue;
    $nx = svc_next_visit($c, $c['last_done']); if ($nx === null || $nx > $lim) continue;
    if (!q("UPDATE amc_contracts SET visit_alerted=? WHERE id=? AND COALESCE(visit_alerted,'')<>?", [$nx, (int)$c['id'], $nx])->rowCount()) continue; /* this visit was made once already */
    [$tid, , $no, $to, $tn] = svc_amc_make_visit($c, $nx);
    /* the technician hears of the visit (notif_add, not notif_from_me: this runs inside whoever's request it happens to be) */
    if ($to) notif_add($to, 'svc_assign', mb_substr("Service visit for you: $no · " . ($c['customer_name'] ?? '') . ' · ' . svc_plan_vtype($c['visit_type'] ?? '') . ' · ' . date('j M', strtotime($nx)), 0, 200), ['service_id' => $tid, 'customer_id' => (int)$c['customer_id']]);
    svc_wa_queue('amc_due', $c['customer_id'], ['date' => date('j M Y', strtotime($nx)), 'plan' => $c['plan_name'] ?: 'AMC'], 'amc_due:' . $c['id'] . ':' . $nx, $tid);
    foreach ($mg as $u) notif_add($u, 'amc_due', mb_substr(svc_plan_vtype($c['visit_type'] ?? '') . " due " . date('j M', strtotime($nx)) . ($nx < $today ? ' (overdue)' : '') . ': ' . ($c['customer_name'] ?? '') . " · $no" . ($to ? " — given to $tn" : ' — give it to a technician'), 0, 200), ['service_id' => $tid, 'customer_id' => (int)$c['customer_id']]);
    $n['amc_due']++; }
  }
  $n += svc_more_alerts_slow(); /* low generation (api/service_more.php) */
  return $n; }

/* ---------- bills ---------- */
function svc_bill($id) { $b = row('SELECT b.* FROM svc_bills b LEFT JOIN customers c ON c.id=b.customer_id WHERE b.id=? AND ' . cust_scope('c'), [(int)$id]); if (!$b) fail('Bill not found', 404); return $b; }
/* paid and status from the payments (Cancelled stays Cancelled) */
function svc_bill_sync($bid) { $b = row('SELECT * FROM svc_bills WHERE id=?', [(int)$bid]); if (!$b) return null;
  $paid = svc_money(row('SELECT COALESCE(SUM(amount),0) s FROM svc_payments WHERE bill_id=?', [(int)$bid])['s'] ?? 0); $tot = (float)$b['total'];
  $st = $b['status'] === 'Cancelled' ? 'Cancelled' : ($tot > 0 && $paid + 0.005 >= $tot ? 'Paid' : ($paid > 0 ? 'Part paid' : 'Unpaid'));
  if ($st !== $b['status'] || abs($paid - (float)$b['paid']) > 0.001) q('UPDATE svc_bills SET paid=?, status=?, updated=CURRENT_TIMESTAMP WHERE id=?', [$paid, $st, (int)$bid]);
  return row('SELECT * FROM svc_bills WHERE id=?', [(int)$bid]); }
/* the ticket a bill is about (a job's ticket), or null */
function svc_bill_ticket(array $b) { if ($b['kind'] === 'amc' || !(int)$b['ref_id']) return null; $t = row('SELECT ticket_id FROM services WHERE id=?', [(int)$b['ref_id']]); return $t && $t['ticket_id'] ? (int)$t['ticket_id'] : null; }
function svc_tlog($tid, $kind, $text) { if ($tid) svc_log($tid, $kind, $text); }
function svc_bill_out(array $b) { $b['lines'] = array_values(svc_json_arr($b['lines']));
  foreach (['id', 'customer_id', 'ref_id', 'created_by'] as $k) $b[$k] = $b[$k] === null ? null : (int)$b[$k];
  foreach (['taxable', 'gst', 'total', 'paid'] as $k) $b[$k] = (float)$b[$k];
  $b['round_off'] = round($b['total'] - $b['taxable'] - $b['gst'], 2); $b['balance'] = $b['status'] === 'Cancelled' ? 0 : max(0, round($b['total'] - $b['paid'], 2)); return $b; }
function svc_bill_lines($in) { if (!is_array($in)) fail('Add the bill lines'); $out = [];
  foreach (array_slice($in, 0, 50) as $l) { if (!is_array($l)) continue; $it = svc_txt($l['item'] ?? '', 200); if ($it === '') continue;
    $qty = round((float)($l['qty'] ?? 0), 3); $rate = round((float)($l['rate'] ?? 0), 2); $g = (float)($l['gst'] ?? 0);
    if ($qty <= 0 || $qty > 100000) fail("Quantity for “{$it}” must be more than 0");
    if ($rate < 0 || $rate > 10000000) fail("Rate for “{$it}” must be 0 or more");
    if ($g < 0 || $g > 28) fail("GST for “{$it}” must be 0 to 28 %");
    $out[] = ['item' => $it, 'qty' => $qty, 'rate' => $rate, 'gst' => $g]; }
  if (!$out) fail('Add at least one line'); return $out; }
/* what a bill from a contract or a job starts with: [customer_id, kind, ref_id, lines, note, ticket_id] */
function svc_bill_prefill($from, $id) { $id = (int)$id;
  if ($from === 'contract') { $c = svc_contract($id); $pl = svc_plan($c['plan_id']);
    $per = date('j M Y', strtotime($c['start'])) . ($c['end'] ? ' to ' . date('j M Y', strtotime($c['end'])) : '');
    return [(int)$c['customer_id'], 'amc', $id, [['item' => ($pl['name'] ?? 'Annual maintenance contract') . ' — AMC ' . $per, 'qty' => 1, 'rate' => svc_money($c['price']), 'gst' => $pl ? (float)$pl['gst'] : 18.0]], '', null]; }
  if ($from === 'job') { [$j, $t] = svc_job($id); $lines = [];
    if ((float)$j['charge'] > 0) $lines[] = ['item' => 'Service charge — ' . $j['type'] . ($j['report_no'] ? ' (' . $j['report_no'] . ')' : '') . ($j['date'] ? ' · ' . date('j M Y', strtotime($j['date'])) : ''), 'qty' => 1, 'rate' => svc_money($j['charge']), 'gst' => 18.0];
    foreach (rows("SELECT s.name, s.unit, s.rate, -SUM(m.qty) q FROM spare_moves m JOIN spares s ON s.id=m.spare_id WHERE m.job_id=? AND m.kind='Used' GROUP BY m.spare_id ORDER BY MIN(m.id)", [(int)$j['id']]) as $s)
      if ((float)$s['q'] > 0) $lines[] = ['item' => $s['name'] . ($s['unit'] ? ' (' . $s['unit'] . ')' : ''), 'qty' => round((float)$s['q'], 3), 'rate' => svc_money($s['rate']), 'gst' => 18.0];
    return [(int)$t['customer_id'], (float)$j['charge'] > 0 || !$lines ? 'service' : 'spares', (int)$j['id'], $lines, $t['no'] . ' · ' . $t['title'], (int)$t['id']]; }
  fail('Choose what to bill'); }
/* a contract / job billed already (a bill that is not cancelled) */
function svc_bill_dupe($kind, $ref, $except = 0) { if (!$ref) return null;
  return row("SELECT id, no FROM svc_bills WHERE ref_id=? AND status<>'Cancelled' AND id<>? AND " . ($kind === 'amc' ? "kind='amc'" : "kind IN ('service','spares')"), [(int)$ref, (int)$except]); }

function svc_amc_handle($a, array $in) {
  $uid = uid(); $fin = can('finance'); $today = date('Y-m-d');
  switch ($a) {
    /* ===== plans ===== */
    case 'plan_list': /* GET (all=1: hidden ones too). Price only with finance. */
      need('service');
      $rs = rows('SELECT p.*, (SELECT COUNT(*) FROM amc_contracts a WHERE a.plan_id=p.id) used FROM amc_plans p' . (!empty($_GET['all']) ? '' : ' WHERE COALESCE(p.hidden,0)=0') . ' ORDER BY COALESCE(p.hidden,0), p.name');
      out(['rows' => array_map(fn($p) => svc_plan_out($p, $fin), $rs), 'can_manage' => svc_manager() ? 1 : 0]);

    case 'plan_save': /* POST managers {id?, name*, months, visits_per_year, price (finance write), gst, includes, hidden} */
      need('service', true); if (!svc_manager()) fail('Only the admin or an assistant manager can change AMC plans', 403);
      $id = (int)($in['id'] ?? 0); $old = $id ? svc_plan($id) : null; if ($id && !$old) fail('AMC plan not found', 404);
      $f = ['name' => svc_txt($in['name'] ?? ($old['name'] ?? ''), 80), 'months' => max(1, min(60, (int)($in['months'] ?? ($old['months'] ?? 12)))),
        'visits_per_year' => max(1, min(12, (int)($in['visits_per_year'] ?? ($old['visits_per_year'] ?? 2)))), 'gst' => max(0, min(28, (float)($in['gst'] ?? ($old['gst'] ?? 18)))),
        'includes' => svc_txt($in['includes'] ?? ($old['includes'] ?? ''), 1000), 'hidden' => !empty($in['hidden'] ?? ($old['hidden'] ?? 0)) ? 1 : 0,
        'visit_type' => svc_plan_vtype($in['visit_type'] ?? ($old['visit_type'] ?? ''))];
      if ($f['name'] === '') fail('Give the plan a name');
      if (row('SELECT 1 FROM amc_plans WHERE lower(name)=lower(?) AND id<>?', [$f['name'], $id])) fail('There is a plan with this name already');
      $f['price'] = $old ? (float)$old['price'] : 0;
      if (array_key_exists('price', $in) && (string)$in['price'] !== '' && round((float)$in['price'], 2) !== round((float)$f['price'], 2)) {
        if (!can('finance', true)) fail('Only someone with finance access can set the price', 403);
        $f['price'] = max(0, svc_money($in['price'])); }
      if ($old) q('UPDATE amc_plans SET ' . implode(', ', array_map(fn($k) => "$k=?", array_keys($f))) . ', updated=CURRENT_TIMESTAMP WHERE id=?', [...array_values($f), $id]);
      else { q('INSERT INTO amc_plans(' . implode(',', array_keys($f)) . ') VALUES(' . implode(',', array_fill(0, count($f), '?')) . ')', array_values($f)); $id = (int)db()->lastInsertId(); }
      audit($old ? 'amc_plan_edit' : 'amc_plan_add', 'amc_plans', $id, $f['name']); out(['id' => $id]);

    case 'plan_delete': /* POST managers {id}: a plan in use is hidden instead (its contracts keep it) */
      need('service', true); if (!svc_manager()) fail('Only the admin or an assistant manager can change AMC plans', 403);
      $pl = svc_plan($in['id'] ?? 0); if (!$pl) fail('AMC plan not found', 404);
      if ((int)row('SELECT COUNT(*) n FROM amc_contracts WHERE plan_id=?', [(int)$pl['id']])['n']) {
        q('UPDATE amc_plans SET hidden=1, updated=CURRENT_TIMESTAMP WHERE id=?', [(int)$pl['id']]); audit('amc_plan_hide', 'amc_plans', (int)$pl['id'], $pl['name']); out(['ok' => true, 'hidden' => 1]); }
      trash_put('AMC plan', $pl['name'], [['amc_plans', 'id=?', [(int)$pl['id']]]]); q('DELETE FROM amc_plans WHERE id=?', [(int)$pl['id']]);
      audit('amc_plan_delete', 'amc_plans', (int)$pl['id'], $pl['name']); out(['ok' => true, 'deleted' => 1]);

    /* ===== contracts ===== */
    case 'amc_list': /* GET status ('' all | Active | Expired | Cancelled), due = days (next visit within, overdue too), ending = days, customer_id, project_id, q */
      need('service'); $w = ['1=1']; $p = [];
      if (in_array($_GET['status'] ?? '', SVC_AMC_ST, true)) { $w[] = 'a.status=?'; $p[] = $_GET['status']; }
      if ((int)($_GET['customer_id'] ?? 0)) $w[] = 'a.customer_id=' . (int)$_GET['customer_id'];
      if ((int)($_GET['project_id'] ?? 0)) $w[] = 'a.project_id=' . (int)$_GET['project_id'];
      if ((int)($_GET['ending'] ?? 0)) { $w[] = "a.status='Active' AND a.end<>'' AND a.end<=?"; $p[] = date('Y-m-d', strtotime('+' . min(400, (int)$_GET['ending']) . ' days')); }
      $q = svc_txt($_GET['q'] ?? '', 60);
      if ($q !== '') { $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%'; $w[] = "(c.name LIKE ? ESCAPE '\\' OR c.phone LIKE ? ESCAPE '\\' OR c.district LIKE ? ESCAPE '\\' OR pl.name LIKE ? ESCAPE '\\')"; array_push($p, $like, $like, $like, $like); }
      $rs = array_map(fn($r) => svc_amc_out($r, $fin), svc_amc_rows(implode(' AND ', $w), $p, 'ORDER BY a.id DESC LIMIT 2000'));
      if ((int)($_GET['due'] ?? 0)) { $lim = date('Y-m-d', strtotime('+' . min(400, (int)$_GET['due']) . ' days')); $rs = array_values(array_filter($rs, fn($r) => ($r['open_date'] ?: $r['next_visit']) && ($r['open_date'] ?: $r['next_visit']) <= $lim)); }
      usort($rs, fn($x, $y) => [array_search($x['status'], SVC_AMC_ST), ($x['open_date'] ?: $x['next_visit']) ?: '9999', -$x['id']] <=> [array_search($y['status'], SVC_AMC_ST), ($y['open_date'] ?: $y['next_visit']) ?: '9999', -$y['id']]);
      /* the stats row counts every contract, whatever the filters */
      $all = array_map(fn($r) => svc_amc_out($r, false), svc_amc_rows("a.status IN ('Active','Expired')"));
      $d30 = date('Y-m-d', strtotime('+30 days'));
      $st = ['active' => 0, 'due' => 0, 'ending' => 0, 'expired' => 0];
      foreach ($all as $r) { if ($r['status'] === 'Expired') { $st['expired']++; continue; } $st['active']++; $nv = $r['open_date'] ?: $r['next_visit'];
        if ($nv && $nv <= $d30) $st['due']++; if ($r['end'] !== '' && $r['end'] <= $d30) $st['ending']++; }
      out(['rows' => $rs, 'stats' => $st, 'today' => $today, 'fin' => $fin ? 1 : 0, 'can_write' => can('service', true) ? 1 : 0, 'can_manage' => svc_manager() ? 1 : 0,
        'has_plans' => (int)row('SELECT COUNT(*) n FROM amc_plans WHERE COALESCE(hidden,0)=0')['n']]);

    case 'amc_get': /* GET id: the contract, its visits, renewals and (finance) bills */
      need('service'); $c = svc_amc_out(svc_contract($_GET['id'] ?? 0), $fin);
      $jobs = rows('SELECT s.id, s.ticket_id, s.date, s.type, s.status, s.report_no, s.done_at, s.assigned_to, u.name assigned_name, t.no ticket_no FROM services s LEFT JOIN tickets t ON t.id=s.ticket_id LEFT JOIN users u ON u.id=s.assigned_to WHERE s.contract_id=? ORDER BY s.date DESC, s.id DESC', [(int)$c['id']]);
      $chain = rows('SELECT id, start, end, status FROM amc_contracts WHERE id=? OR renewed_from=? OR id=? ORDER BY start', [(int)$c['id'], (int)$c['id'], (int)($c['renewed_from'] ?? 0)]);
      $bills = $fin ? array_map('svc_bill_out', rows("SELECT * FROM svc_bills WHERE kind='amc' AND ref_id=? ORDER BY id DESC", [(int)$c['id']])) : [];
      out(['contract' => $c, 'plan' => ($pl = svc_plan($c['plan_id'])) ? svc_plan_out($pl, $fin) : null, 'jobs' => $jobs, 'chain' => $chain, 'bills' => $bills, 'fin' => $fin ? 1 : 0]);

    case 'amc_save': /* POST create {customer_id*, project_id, plan_id, start*, end, interval_months, price, note} or edit {id, …, status Active | Expired} */
      need('service', true); $id = (int)($in['id'] ?? 0); $old = $id ? svc_contract($id) : null;
      if ($old && $old['status'] === 'Cancelled') fail('This contract is cancelled');
      $cid = $old ? (int)$old['customer_id'] : (int)($in['customer_id'] ?? 0); if (!$cid || !svc_cust($cid)) fail('Choose the customer');
      $pid = array_key_exists('project_id', $in) ? (int)$in['project_id'] : (int)($old['project_id'] ?? 0);
      if (!$old && !$pid) $pid = (int)(row('SELECT id FROM projects WHERE customer_id=? ORDER BY id DESC LIMIT 1', [$cid])['id'] ?? 0); /* the customer's latest project */
      if ($pid && !row('SELECT 1 FROM projects WHERE id=? AND customer_id=?', [$pid, $cid])) fail('That project is not this customer’s');
      $plid = array_key_exists('plan_id', $in) ? (int)$in['plan_id'] : (int)($old['plan_id'] ?? 0); $pl = svc_plan($plid);
      if ($plid && (!$pl || ((int)$pl['hidden'] && $plid !== (int)($old['plan_id'] ?? 0)))) fail('Choose an AMC plan from the list');
      $start = svc_ymd($in['start'] ?? ($old['start'] ?? '')); if ($start === '') fail('Choose the start date');
      $end = array_key_exists('end', $in) ? svc_ymd($in['end']) : ($old ? (string)$old['end'] : '');
      if ($end === '' && (!$old || array_key_exists('end', $in))) $end = svc_add_days(svc_add_months($start, $pl ? (int)$pl['months'] : 12), -1); /* default: start + the plan's months − 1 day */
      if ($end !== '' && $end < $start) fail('The end date is before the start');
      $iv = (int)($in['interval_months'] ?? 0) ?: ($old && !array_key_exists('plan_id', $in) ? (int)$old['interval_months'] : svc_plan_interval($pl)); $iv = max(1, min(24, $iv));
      $price = $old ? (float)$old['price'] : ($pl ? (float)$pl['price'] : 0);
      if (array_key_exists('price', $in) && (string)$in['price'] !== '' && round((float)$in['price'], 2) !== round($price, 2)) {
        if (!can('finance', true)) fail('Only someone with finance access can set the price', 403); $price = max(0, svc_money($in['price'])); }
      elseif (!$old && $pl && !can('finance')) $price = (float)$pl['price'];
      $st = isset($in['status']) && in_array($in['status'], ['Active', 'Expired'], true) ? $in['status'] : ($old['status'] ?? 'Active');
      if ($st === 'Active' && $end !== '' && $end < $today) $st = 'Expired';
      $f = ['project_id' => $pid ?: null, 'plan_id' => $plid ?: null, 'start' => $start, 'end' => $end, 'interval_months' => $iv, 'price' => $price, 'status' => $st, 'note' => svc_txt($in['note'] ?? ($old['note'] ?? ''), 1000)];
      if (!$old) { $f += ['customer_id' => $cid, 'created_by' => $uid];
        q('INSERT INTO amc_contracts(' . implode(',', array_keys($f)) . ') VALUES(' . implode(',', array_fill(0, count($f), '?')) . ')', array_values($f)); $id = (int)db()->lastInsertId();
        audit('amc_create', 'amc_contracts', $id, (svc_cust($cid)['name'] ?? '') . " · $start to $end"); }
      else { if ($end !== $old['end']) $f['end_alerted'] = 0;
        q('UPDATE amc_contracts SET ' . implode(', ', array_map(fn($k) => "$k=?", array_keys($f))) . ', updated=CURRENT_TIMESTAMP WHERE id=?', [...array_values($f), $id]);
        audit('amc_update', 'amc_contracts', $id, "$start to $end · $st");
        if ((int)$old['project_id'] && (int)$old['project_id'] !== $pid) svc_amc_mirror($old['project_id']); }
      svc_amc_mirror($pid); $c = svc_amc_out(svc_contract($id), $fin);
      out(['id' => $id, 'start' => $c['start'], 'end' => $c['end'], 'interval_months' => $c['interval_months'], 'status' => $c['status'], 'next_visit' => $c['next_visit']] + ($fin ? ['price' => $c['price']] : []));

    case 'amc_give': /* POST {customer_ids*[], plan_id*, from: dcr | today, price? (finance write; '' = the plan's), note?}: Completed work › Give service
                         (owner 2026-12-12: "periodic maintenance call at every 3 months … we gave services to some people", "services are chargeable
                         or free"; picked 1 year, counted from the DCR date). One contract per ticked customer. Start = the DCR date while that
                         plan period still runs, else today (no DCR date, or the period is over). Visit marks already past are skipped
                         (first_visit = today). end = start + the plan's months, so a 12-month plan of 3-monthly visits gets all 4. A customer
                         already on this plan (Active) is left out. */
      need('service', true); $pl = svc_plan($in['plan_id'] ?? 0); if (!$pl || (int)$pl['hidden']) fail('Choose a plan from the list');
      $ids = array_values(array_unique(array_filter(array_map('intval', is_array($in['customer_ids'] ?? null) ? $in['customer_ids'] : []))));
      if (!$ids) fail('Tick the customers first'); if (count($ids) > 500) fail('Up to 500 customers at a time');
      $fromDcr = ($in['from'] ?? 'dcr') !== 'today'; $price = (float)$pl['price'];
      if (array_key_exists('price', $in) && (string)$in['price'] !== '' && round((float)$in['price'], 2) !== round($price, 2)) {
        if (!can('finance', true)) fail('Only someone with finance access can set the price', 403); $price = max(0, svc_money($in['price'])); }
      $iv = svc_plan_interval($pl); $mo = max(1, (int)$pl['months']); $note = trim('Given from Completed work · ' . svc_txt($in['note'] ?? '', 500), ' ·');
      $res = ['added' => 0, 'from_dcr' => 0, 'from_today' => 0, 'already' => 0, 'skipped' => 0, 'ids' => []]; $pids = [];
      db()->exec('BEGIN IMMEDIATE');
      try {
        foreach ($ids as $cid) {
          $cu = svc_cust($cid); if (!$cu) { $res['skipped']++; continue; }
          if (row("SELECT 1 FROM amc_contracts WHERE customer_id=? AND plan_id=? AND status='Active'", [$cid, (int)$pl['id']])) { $res['already']++; continue; }
          $start = $today; $src = 'from_today';
          if ($fromDcr) { $d = svc_ymd(row("SELECT CASE WHEN json_valid(data) THEN json_extract(data,'$.dcr_date') END d FROM plant WHERE customer_id=?", [$cid])['d'] ?? '');
            if ($d !== '' && $d <= $today && svc_add_months($d, $mo) >= $today) { $start = $d; $src = 'from_dcr'; } }
          $res[$src]++;
          $pid = (int)(row('SELECT id FROM projects WHERE customer_id=? ORDER BY id DESC LIMIT 1', [$cid])['id'] ?? 0);
          q("INSERT INTO amc_contracts(customer_id, project_id, plan_id, start, end, interval_months, price, status, note, created_by, first_visit) VALUES(?,?,?,?,?,?,?,'Active',?,?,?)",
            [$cid, $pid ?: null, (int)$pl['id'], $start, svc_add_months($start, $mo), $iv, $price, $note, $uid, $today]);
          $id = (int)db()->lastInsertId(); $res['added']++; $res['ids'][] = $id; if ($pid) $pids[$pid] = 1;
          audit('amc_create', 'amc_contracts', $id, $cu['name'] . ' · ' . $pl['name'] . " · $start to " . svc_add_months($start, $mo) . ($price > 0 ? ' · ₹' . $price : ' · free')); }
        foreach (array_keys($pids) as $pid) svc_amc_mirror($pid);
        db()->exec('COMMIT'); } catch (Throwable $e) { db()->exec('ROLLBACK'); throw $e; }
      out($res + ['plan' => $pl['name']]);

    case 'amc_renew': /* POST {id, plan_id?, price?, start?, end?, interval_months?}: a new contract from the day after this one ends */
      need('service', true); $o = svc_contract($in['id'] ?? 0); if ($o['status'] === 'Cancelled') fail('This contract is cancelled');
      if ($r = row('SELECT id FROM amc_contracts WHERE renewed_from=? AND status<>\'Cancelled\'', [(int)$o['id']])) fail('This contract has been renewed already', 409);
      $plid = array_key_exists('plan_id', $in) ? (int)$in['plan_id'] : (int)$o['plan_id']; $pl = svc_plan($plid); if ($plid && (!$pl || (int)$pl['hidden'] && $plid !== (int)$o['plan_id'])) fail('Choose an AMC plan from the list');
      $start = svc_ymd($in['start'] ?? '') ?: ($o['end'] !== '' ? svc_add_days($o['end'], 1) : $today);
      $end = svc_ymd($in['end'] ?? '') ?: svc_add_days(svc_add_months($start, $pl ? (int)$pl['months'] : 12), -1); if ($end < $start) fail('The end date is before the start');
      $iv = max(1, min(24, (int)($in['interval_months'] ?? 0) ?: ($plid === (int)$o['plan_id'] ? (int)$o['interval_months'] : svc_plan_interval($pl))));
      $price = $plid === (int)$o['plan_id'] ? (float)$o['price'] : ($pl ? (float)$pl['price'] : 0);
      if (array_key_exists('price', $in) && (string)$in['price'] !== '' && round((float)$in['price'], 2) !== round($price, 2)) { if (!can('finance', true)) fail('Only someone with finance access can set the price', 403); $price = max(0, svc_money($in['price'])); }
      q("INSERT INTO amc_contracts(customer_id, project_id, plan_id, start, end, interval_months, price, status, renewed_from, note, created_by) VALUES(?,?,?,?,?,?,?,?,?,?,?)",
        [(int)$o['customer_id'], $o['project_id'] ?: null, $plid ?: null, $start, $end, $iv, $price, $end < $today ? 'Expired' : 'Active', (int)$o['id'], svc_txt($in['note'] ?? '', 1000), $uid]);
      $id = (int)db()->lastInsertId();
      if ($o['status'] === 'Active' && $o['end'] !== '' && $o['end'] < $today) q("UPDATE amc_contracts SET status='Expired', updated=CURRENT_TIMESTAMP WHERE id=?", [(int)$o['id']]);
      audit('amc_renew', 'amc_contracts', $id, 'Renewal of contract ' . (int)$o['id'] . " · $start to $end"); svc_amc_mirror($o['project_id']);
      out(['id' => $id, 'start' => $start, 'end' => $end, 'renewed_from' => (int)$o['id']]);

    case 'amc_cancel': /* POST {id, note?} */
      need('service', true); $c = svc_contract($in['id'] ?? 0); if ($c['status'] === 'Cancelled') out(['ok' => true]);
      $note = svc_txt($in['note'] ?? '', 300);
      q("UPDATE amc_contracts SET status='Cancelled', note=TRIM(note || ?), updated=CURRENT_TIMESTAMP WHERE id=?", [$note !== '' ? ' · Cancelled: ' . $note : '', (int)$c['id']]);
      audit('amc_cancel', 'amc_contracts', (int)$c['id'], ($c['customer_name'] ?? '') . ($note !== '' ? " · $note" : '')); svc_amc_mirror($c['project_id']); out(['ok' => true]);

    case 'alerts_run': /* POST managers: run the alerts and automatic AMC visits now (also what the tests use) */
      need('service', true); if (!svc_manager()) fail('Only the admin or an assistant manager can run this', 403);
      out(['ok' => true] + svc_alerts(true));

    /* ===== bills (finance) ===== */
    case 'bill_list': /* GET kind, status, customer_id, from, to, q, limit, offset */
      svc_fin_read(); $w = ['1=1']; $p = [];
      if (isset(SVC_BILL_KINDS[$_GET['kind'] ?? ''])) { $w[] = 'b.kind=?'; $p[] = $_GET['kind']; }
      if (in_array($_GET['status'] ?? '', SVC_BILL_ST, true)) { $w[] = 'b.status=?'; $p[] = $_GET['status']; } elseif (($_GET['status'] ?? '') === 'open') $w[] = "b.status IN ('Unpaid','Part paid')";
      if ((int)($_GET['customer_id'] ?? 0)) $w[] = 'b.customer_id=' . (int)$_GET['customer_id'];
      if (svc_date($_GET['from'] ?? '') !== '') { $w[] = 'b.date>=?'; $p[] = $_GET['from']; } if (svc_date($_GET['to'] ?? '') !== '') { $w[] = 'b.date<=?'; $p[] = $_GET['to']; }
      $q = svc_txt($_GET['q'] ?? '', 60);
      if ($q !== '') { $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%'; $w[] = "(b.no LIKE ? ESCAPE '\\' OR c.name LIKE ? ESCAPE '\\' OR c.phone LIKE ? ESCAPE '\\')"; array_push($p, $like, $like, $like); }
      $w[] = cust_scope('c'); $from = 'FROM svc_bills b LEFT JOIN customers c ON c.id=b.customer_id WHERE ' . implode(' AND ', $w);
      $lim = max(1, min(1000, (int)($_GET['limit'] ?? 500))); $off = max(0, (int)($_GET['offset'] ?? 0));
      $rs = array_map(fn($b) => svc_bill_out($b), rows("SELECT b.*, c.name customer_name, c.phone $from ORDER BY b.date DESC, b.id DESC LIMIT $lim OFFSET $off", $p));
      foreach ($rs as &$b) unset($b['lines']); unset($b);
      $sum = row("SELECT COUNT(*) n, COALESCE(SUM(CASE WHEN b.status<>'Cancelled' THEN b.total END),0) t, COALESCE(SUM(CASE WHEN b.status<>'Cancelled' THEN b.paid END),0) pd $from", $p);
      out(['rows' => $rs, 'total' => (int)$sum['n'], 'sum' => ['total' => svc_money($sum['t']), 'paid' => svc_money($sum['pd']), 'balance' => svc_money($sum['t'] - $sum['pd'])],
        'can_write' => svc_bill_writer() ? 1 : 0, 'can_manage' => svc_manager() && svc_bill_writer() ? 1 : 0, 'kinds' => SVC_BILL_KINDS, 'modes' => SVC_PAY_MODES]);

    case 'pay_list': /* GET from, to, q, customer_id: payments with their bill */
      svc_fin_read(); $w = ['1=1']; $p = [];
      if ((int)($_GET['customer_id'] ?? 0)) $w[] = 'b.customer_id=' . (int)$_GET['customer_id'];
      if (svc_date($_GET['from'] ?? '') !== '') { $w[] = 'y.date>=?'; $p[] = $_GET['from']; } if (svc_date($_GET['to'] ?? '') !== '') { $w[] = 'y.date<=?'; $p[] = $_GET['to']; }
      $q = svc_txt($_GET['q'] ?? '', 60);
      if ($q !== '') { $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%'; $w[] = "(y.receipt_no LIKE ? ESCAPE '\\' OR b.no LIKE ? ESCAPE '\\' OR c.name LIKE ? ESCAPE '\\' OR y.ref_no LIKE ? ESCAPE '\\')"; array_push($p, $like, $like, $like, $like); }
      $w[] = cust_scope('c');
      $rs = rows('SELECT y.*, b.no bill_no, b.customer_id, c.name customer_name FROM svc_payments y JOIN svc_bills b ON b.id=y.bill_id LEFT JOIN customers c ON c.id=b.customer_id WHERE ' . implode(' AND ', $w) . ' ORDER BY y.date DESC, y.id DESC LIMIT 1000', $p);
      foreach ($rs as &$r) { $r['id'] = (int)$r['id']; $r['bill_id'] = (int)$r['bill_id']; $r['customer_id'] = (int)$r['customer_id']; $r['amount'] = (float)$r['amount']; } unset($r);
      out(['rows' => $rs, 'sum' => svc_money(array_sum(array_column($rs, 'amount')))]);

    case 'bill_get': /* GET id: the bill, its customer, payments, company details for printing, the ticket / contract it is about */
      svc_fin_read(); $b = svc_bill_out(svc_bill_sync(svc_bill($_GET['id'] ?? 0)['id']));
      $cu = row('SELECT id, name, phone, email, address, district, pincode, gst_no, consumer_no FROM customers WHERE id=?', [(int)$b['customer_id']]);
      $pays = rows('SELECT id, date, amount, mode, ref_no, receipt_no, note, user, created FROM svc_payments WHERE bill_id=? ORDER BY date, id', [(int)$b['id']]);
      foreach ($pays as &$x) { $x['id'] = (int)$x['id']; $x['amount'] = (float)$x['amount']; } unset($x);
      $tid = svc_bill_ticket($b); $t = $tid ? row('SELECT id, no, title FROM tickets WHERE id=?', [$tid]) : null;
      $ref = $b['kind'] === 'amc' && $b['ref_id'] ? row('SELECT id, start, end, status FROM amc_contracts WHERE id=?', [(int)$b['ref_id']]) : ($b['ref_id'] ? row('SELECT id, type, date, report_no, status FROM services WHERE id=?', [(int)$b['ref_id']]) : null);
      out(['bill' => $b, 'customer' => $cu, 'payments' => $pays, 'company' => acc_company(), 'ticket' => $t, 'ref' => $ref, 'modes' => SVC_PAY_MODES, 'kinds' => SVC_BILL_KINDS,
        'can_write' => svc_bill_writer() ? 1 : 0, 'can_manage' => svc_manager() && svc_bill_writer() ? 1 : 0, 'created_name' => svc_uname($b['created_by'])]);

    case 'bill_prefill': /* GET contract_id | job_id: what a bill from it starts with (the New bill window opens with it) */
      svc_fin_read(); $from = (int)($_GET['contract_id'] ?? 0) ? 'contract' : 'job';
      [$cid, $kind, $ref, $lines, $note, $tid] = svc_bill_prefill($from, (int)($_GET['contract_id'] ?? 0) ?: (int)($_GET['job_id'] ?? 0));
      $c = svc_cust($cid); $dup = svc_bill_dupe($kind, $ref);
      out(['customer_id' => $cid, 'customer' => $c, 'kind' => $kind, 'ref_id' => $ref, 'lines' => $lines, 'note' => $note, 'ticket_id' => $tid, 'billed' => $dup ? ['id' => (int)$dup['id'], 'no' => $dup['no']] : null]);

    case 'bill_save': /* POST create {customer_id*, kind, ref_id, date, lines [{item, qty, rate, gst}], note} or {from: contract | job, contract_id | job_id, date?, lines?, note?};
                         edit {id, date?, lines?, note?}. The number is given at creation; totals are worked out here. */
      svc_fin_need(); $id = (int)($in['id'] ?? 0);
      if ($id) { $b = svc_bill($id); if ($b['status'] === 'Cancelled') fail('This bill is cancelled');
        $lines = isset($in['lines']) ? svc_bill_lines($in['lines']) : svc_json_arr($b['lines']); $tt = svc_bill_totals($lines);
        if ($tt['total'] <= 0) fail('The bill total must be more than ₹0');
        if ($tt['total'] + 0.005 < (float)$b['paid']) fail('The new total is less than what is paid already (' . acc_inr($b['paid']) . ')');
        $date = array_key_exists('date', $in) ? (svc_date($in['date']) ?: fail('Choose the bill date')) : $b['date'];
        q('UPDATE svc_bills SET date=?, lines=?, taxable=?, gst=?, total=?, note=?, updated=CURRENT_TIMESTAMP WHERE id=?', [$date, json_encode($lines, JSON_UNESCAPED_UNICODE), $tt['taxable'], $tt['gst'], $tt['total'], svc_txt($in['note'] ?? $b['note'], 1000), $id]);
        $b = svc_bill_out(svc_bill_sync($id)); audit('svc_bill_edit', 'svc_bills', $id, $b['no'] . ' · ' . $b['total']);
        svc_tlog(svc_bill_ticket($b), 'bill', 'Bill ' . $b['no'] . ' changed · ' . acc_inr($b['total']));
        out(['id' => $id, 'no' => $b['no'], 'total' => $b['total'], 'status' => $b['status']]); }
      $from = (string)($in['from'] ?? ''); $tid = null;
      if ($from === 'contract' || $from === 'job') { [$cid, $kind, $ref, $pre, $note, $tid] = svc_bill_prefill($from, $from === 'contract' ? ($in['contract_id'] ?? 0) : ($in['job_id'] ?? 0));
        $lines = isset($in['lines']) ? svc_bill_lines($in['lines']) : svc_bill_lines($pre); $note = svc_txt($in['note'] ?? $note, 1000); }
      else { $cid = (int)($in['customer_id'] ?? 0); if (!$cid || !svc_cust($cid)) fail('Choose the customer');
        $kind = isset(SVC_BILL_KINDS[$in['kind'] ?? '']) ? $in['kind'] : 'service'; $ref = (int)($in['ref_id'] ?? 0);
        if ($ref && $kind === 'amc' && !row('SELECT 1 FROM amc_contracts WHERE id=? AND customer_id=?', [$ref, $cid])) fail('That AMC contract is not this customer’s');
        if ($ref && $kind !== 'amc') { $j = row('SELECT ticket_id FROM services WHERE id=? AND customer_id=?', [$ref, $cid]); if (!$j) fail('That job is not this customer’s'); $tid = $j['ticket_id'] ? (int)$j['ticket_id'] : null; }
        $lines = svc_bill_lines($in['lines'] ?? null); $note = svc_txt($in['note'] ?? '', 1000); }
      if ($d = svc_bill_dupe($kind, $ref)) fail(($kind === 'amc' ? 'This contract' : 'This job') . ' is billed already: ' . $d['no'], 409);
      $tt = svc_bill_totals($lines); if ($tt['total'] <= 0) fail('The bill total must be more than ₹0');
      $date = svc_date($in['date'] ?? '') ?: $today;
      db()->exec('BEGIN IMMEDIATE');
      try { $no = svc_fy_no('svc_bills', 'no', 'SRV', $date);
        q("INSERT INTO svc_bills(no, date, customer_id, kind, ref_id, lines, taxable, gst, total, paid, status, note, created_by) VALUES(?,?,?,?,?,?,?,?,?,0,'Unpaid',?,?)",
          [$no, $date, $cid, $kind, $ref ?: null, json_encode($lines, JSON_UNESCAPED_UNICODE), $tt['taxable'], $tt['gst'], $tt['total'], $note, $uid]);
        $id = (int)db()->lastInsertId();
        if ($kind === 'amc' && $ref) q('UPDATE amc_contracts SET bill_id=?, updated=CURRENT_TIMESTAMP WHERE id=?', [$id, $ref]);
        db()->exec('COMMIT'); } catch (Throwable $e) { db()->exec('ROLLBACK'); throw $e; }
      audit('svc_bill_add', 'svc_bills', $id, "$no · " . (svc_cust($cid)['name'] ?? '') . ' · ' . $tt['total']);
      svc_tlog($tid, 'bill', "Bill $no issued · " . acc_inr($tt['total']));
      svc_wa_queue('bill_issued', $cid, ['bill_no' => $no, 'amount' => acc_inr($tt['total'])], 'bill:' . $id, $tid);
      out(['id' => $id, 'no' => $no, 'status' => 'Unpaid'] + $tt);

    case 'bill_cancel': /* POST managers {id, note?}: keeps its number; only a bill with no payments */
      svc_fin_need(); if (!svc_manager()) fail('Only the admin or an assistant manager can cancel a bill', 403);
      $b = svc_bill($in['id'] ?? 0); if ($b['status'] === 'Cancelled') out(['ok' => true]);
      if ((int)row('SELECT COUNT(*) n FROM svc_payments WHERE bill_id=?', [(int)$b['id']])['n']) fail('Delete the payments on this bill first');
      $note = svc_txt($in['note'] ?? '', 300);
      q("UPDATE svc_bills SET status='Cancelled', note=TRIM(note || ?), updated=CURRENT_TIMESTAMP WHERE id=?", [$note !== '' ? ' · Cancelled: ' . $note : '', (int)$b['id']]);
      if ($b['kind'] === 'amc' && $b['ref_id']) q('UPDATE amc_contracts SET bill_id=NULL WHERE id=? AND bill_id=?', [(int)$b['ref_id'], (int)$b['id']]);
      audit('svc_bill_cancel', 'svc_bills', (int)$b['id'], $b['no']); svc_tlog(svc_bill_ticket($b), 'bill', 'Bill ' . $b['no'] . ' cancelled'); out(['ok' => true]);

    case 'pay_save': /* POST {bill_id*, date, amount > 0, mode, ref_no (not needed for Cash), note} or edit {id, …}: the receipt number at once */
      svc_fin_need(); $id = (int)($in['id'] ?? 0);
      $old = $id ? row('SELECT * FROM svc_payments WHERE id=?', [$id]) : null; if ($id && !$old) fail('Payment not found', 404);
      $b = svc_bill($old ? $old['bill_id'] : ($in['bill_id'] ?? 0)); if ($b['status'] === 'Cancelled') fail('This bill is cancelled');
      $amt = svc_money($in['amount'] ?? ($old['amount'] ?? 0)); if ($amt <= 0) fail('Enter the amount received');
      $left = round((float)$b['total'] - (float)$b['paid'] + ($old ? (float)$old['amount'] : 0), 2);
      if ($amt > $left + 0.005) fail('More than the balance on this bill (' . acc_inr($left) . ')');
      $mode = in_array($in['mode'] ?? ($old['mode'] ?? ''), SVC_PAY_MODES, true) ? ($in['mode'] ?? $old['mode']) : fail('Choose how it was paid');
      $ref = svc_txt($in['ref_no'] ?? ($old['ref_no'] ?? ''), 60);
      if ($mode !== 'Cash' && $ref === '') fail('Add the reference number (UTR / cheque / transaction no.), or set the mode to Cash', 422);
      $date = svc_date($in['date'] ?? ($old['date'] ?? '')) ?: $today; $note = svc_txt($in['note'] ?? ($old['note'] ?? ''), 300);
      if ($old) { q('UPDATE svc_payments SET date=?, amount=?, mode=?, ref_no=?, note=? WHERE id=?', [$date, $amt, $mode, $ref, $note, $id]); $rno = $old['receipt_no']; }
      else { db()->exec('BEGIN IMMEDIATE');
        try { $rno = svc_fy_no('svc_payments', 'receipt_no', 'SRR', $date);
          q('INSERT INTO svc_payments(bill_id, date, amount, mode, ref_no, receipt_no, note, user) VALUES(?,?,?,?,?,?,?,?)', [(int)$b['id'], $date, $amt, $mode, $ref, $rno, $note, $_SESSION['name'] ?? '']);
          $id = (int)db()->lastInsertId(); db()->exec('COMMIT'); } catch (Throwable $e) { db()->exec('ROLLBACK'); throw $e; } }
      $nb = svc_bill_out(svc_bill_sync($b['id']));
      audit($old ? 'svc_pay_edit' : 'svc_pay_add', 'svc_bills', (int)$b['id'], $b['no'] . " · $rno · $amt · $mode");
      svc_tlog(svc_bill_ticket($b), 'bill', ($old ? 'Payment changed' : 'Payment received') . ' · ' . acc_inr($amt) . " · $mode · receipt $rno");
      if (!$old) svc_wa_queue('payment_received', $b['customer_id'], ['receipt_no' => $rno, 'amount' => acc_inr($amt)], 'pay:' . $id, svc_bill_ticket($b));
      out(['id' => $id, 'receipt_no' => $rno, 'bill_status' => $nb['status'], 'paid' => $nb['paid'], 'balance' => $nb['balance']]);

    case 'pay_delete': /* POST managers {id}: to the Recycle bin; the bill's paid / status follow */
      svc_fin_need(); if (!svc_manager()) fail('Only the admin or an assistant manager can delete a payment', 403);
      $y = row('SELECT * FROM svc_payments WHERE id=?', [(int)($in['id'] ?? 0)]); if (!$y) fail('Payment not found', 404); $b = svc_bill($y['bill_id']);
      trash_put('Service payment', $y['receipt_no'] . ' · ' . acc_inr($y['amount']) . ' · bill ' . $b['no'], [['svc_payments', 'id=?', [(int)$y['id']]]], [['svc_bills', (int)$b['id'], 'the service bill']]);
      q('DELETE FROM svc_payments WHERE id=?', [(int)$y['id']]); $nb = svc_bill_out(svc_bill_sync($b['id']));
      audit('svc_pay_delete', 'svc_bills', (int)$b['id'], $b['no'] . ' · ' . $y['receipt_no']); svc_tlog(svc_bill_ticket($b), 'bill', 'Payment deleted · ' . $y['receipt_no']);
      out(['ok' => true, 'bill_status' => $nb['status'], 'paid' => $nb['paid']]);

    case 'ticket_bills': /* GET ticket_id: the bills of this ticket's jobs, and which done jobs can still be billed */
      svc_fin_read(); $t = svc_ticket($_GET['ticket_id'] ?? 0); if (!svc_cust($t['customer_id'])) fail('Service ticket not found', 404);
      $bills = array_map(function ($b) { $b = svc_bill_out($b); unset($b['lines']); return $b; }, rows("SELECT b.* FROM svc_bills b JOIN services s ON s.id=b.ref_id WHERE b.kind IN ('service','spares') AND s.ticket_id=? ORDER BY b.id DESC", [(int)$t['id']]));
      $jobs = rows("SELECT s.id, s.type, s.date, s.status, s.report_no, s.charge, (SELECT COUNT(*) FROM spare_moves m WHERE m.job_id=s.id AND m.kind='Used') spares,
          (SELECT b.id FROM svc_bills b WHERE b.ref_id=s.id AND b.kind IN ('service','spares') AND b.status<>'Cancelled' LIMIT 1) bill_id FROM services s WHERE s.ticket_id=? ORDER BY s.date, s.id", [(int)$t['id']]);
      foreach ($jobs as &$j) { $j['id'] = (int)$j['id']; $j['charge'] = (float)$j['charge']; $j['spares'] = (int)$j['spares']; $j['bill_id'] = $j['bill_id'] === null ? null : (int)$j['bill_id'];
        $j['billable'] = $j['status'] === 'Done' && !$j['bill_id'] && ($j['charge'] > 0 || $j['spares'] > 0) ? 1 : 0; } unset($j);
      out(['bills' => $bills, 'jobs' => $jobs, 'can_write' => svc_bill_writer() ? 1 : 0]);
  }
  fail('Unknown action', 404);
}
