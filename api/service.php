<?php
/* Service desk — after-sales work (docs/superpowers/specs/2026-11-29-service-desk-design.md). Module 'service'.
   This file: settings, the ticket list, one ticket (customer, plant, project, jobs, timeline), create / edit / status / note / delete,
   and the bell alert when a ticket is given to someone. Jobs are below (svc_job_handle); AMC plans / contracts, automatic AMC visits,
   alerts (svc_alerts), bills and payments are in api/service_amc.php; claims, spares, readings and feedback in api/service_more.php; automatic WhatsApp messages in api/service_wa.php.
   Access: need('service') to read, need('service', true) to write; a Business Associate never has 'service' (ROLE_NEVER).
   Times: created / updated / resolved_at / closed_at / ticket_log.at are UTC (CURRENT_TIMESTAMP); due_by is the local deadline
   'YYYY-MM-DD HH:MM' (Asia/Kolkata, set in api.php), so "overdue" is a plain text compare with date('Y-m-d H:i'). */

const SVC_STATUSES = ['Open', 'Assigned', 'Visit scheduled', 'In progress', 'Waiting for parts', 'Resolved', 'Closed', 'Cancelled'];
const SVC_DONE = ['Resolved', 'Closed', 'Cancelled']; /* not active: never overdue, left out of "Open (all active)" */
const SVC_PRIORITIES = ['Urgent', 'High', 'Normal', 'Low'];
const SVC_SOURCES = ['Call', 'WhatsApp', 'Walk-in', 'Visit', 'AMC', 'QR sticker']; /* QR sticker: the customer's own complaint page (api/service_qr.php) */
/* Status moves. KEEP IDENTICAL to SVC.MOVES in assets/app55.js (tests/svc.test.js checks the JS side, tests/service_api_test.php this one).
   Cancelled from any state that is not Closed; Reopen = back to Open from Resolved, Closed or Cancelled. */
const SVC_MOVES = [
  'Open' => ['Assigned', 'Visit scheduled', 'In progress', 'Waiting for parts', 'Resolved', 'Cancelled'],
  'Assigned' => ['Open', 'Visit scheduled', 'In progress', 'Waiting for parts', 'Resolved', 'Cancelled'],
  'Visit scheduled' => ['Assigned', 'In progress', 'Waiting for parts', 'Resolved', 'Cancelled'],
  'In progress' => ['Visit scheduled', 'Waiting for parts', 'Resolved', 'Cancelled'],
  'Waiting for parts' => ['Visit scheduled', 'In progress', 'Resolved', 'Cancelled'],
  'Resolved' => ['Closed', 'Open', 'Cancelled'],
  'Closed' => ['Open'],
  'Cancelled' => ['Open'],
];
/* plants with no "warranty till" date: covered this many years from commissioning / installation (same as SVC.WARRANTY_YEARS) */
const SVC_WARRANTY_YEARS = 5;
const SVC_DEFAULTS = [
  'categories' => ['No generation', 'Low generation', 'Inverter error/display', 'Tripping/MCB', 'Net meter/KSEB', 'Physical damage', 'Structure/leak', 'Cleaning request', 'AMC visit', 'Other'],
  'due_hours' => ['Urgent' => 24, 'High' => 48, 'Normal' => 72, 'Low' => 168],
  'checklist' => ['Panels cleaned and free of dust / bird droppings', 'No cracked, burnt or shaded panels', 'Structure bolts tight, no rust', 'DC cables, MC4 connectors and conduits intact',
    'DCDB: fuses, SPD and isolator OK', 'ACDB: MCB / RCCB and SPD OK', 'Inverter display normal, no error codes', 'Earthing connections tight, earth pits watered',
    'Lightning arrester connected', 'Net meter / generation meter reading noted'],
  'units_per_kwp_day' => 4.0, 'low_pct' => 70, 'amc_remind_days' => 7,
  'eve_hour' => 18, /* the technicians' visit reminder for the next day (api/service_digest.php); 0 = off */
  'wa' => [], /* event => {on, template, lang}: the automatic WhatsApp messages (SVC_WA_EVENTS, api/service_wa.php) */
];

function svc_settings() { $s = kv_get('svc_settings', SVC_DEFAULTS);
  $s['due_hours'] = array_merge(SVC_DEFAULTS['due_hours'], is_array($s['due_hours'] ?? null) ? $s['due_hours'] : []);
  foreach (['categories', 'checklist'] as $k) if (!is_array($s[$k] ?? null) || !$s[$k]) $s[$k] = SVC_DEFAULTS[$k];
  if (!is_array($s['wa'] ?? null)) $s['wa'] = [];
  return $s; }
function svc_manager() { return is_admin() || ($_SESSION['role'] ?? '') === 'assistant_manager'; }
function svc_users() { return rows("SELECT id, name, role FROM users WHERE active=1 AND COALESCE(deleted,0)=0 AND role<>'ba' ORDER BY name"); }
function svc_user_ok($id) { return (int)$id > 0 && (bool)row("SELECT 1 FROM users WHERE id=? AND active=1 AND COALESCE(deleted,0)=0 AND role<>'ba'", [(int)$id]); }
function svc_uname($id) { return (int)$id ? (row('SELECT name FROM users WHERE id=?', [(int)$id])['name'] ?? '') : ''; }
function svc_can_move($from, $to) { return $from !== $to && in_array($to, SVC_MOVES[$from] ?? [], true); }
function svc_now() { return date('Y-m-d H:i'); }
/* the deadline: from a local 'Y-m-d H:i' start, the priority's hours later */
function svc_due($startLocal, $prio) { $h = (int)(svc_settings()['due_hours'][$prio] ?? 72); return date('Y-m-d H:i', strtotime($startLocal) + max(1, $h) * 3600); }
function svc_local($utc) { return date('Y-m-d H:i', strtotime($utc . ' UTC')); }
/* a plant date as Y-m-d: 2026-01-31, 31-01-2026 or 31/01/2026; '' when it is none of these */
function svc_ymd($v) { $v = trim((string)$v);
  if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})/', $v, $m)) [$y, $mo, $d] = [(int)$m[1], (int)$m[2], (int)$m[3]];
  elseif (preg_match('#^(\d{1,2})[-/.](\d{1,2})[-/.](\d{4})$#', $v, $m)) [$y, $mo, $d] = [(int)$m[3], (int)$m[2], (int)$m[1]];
  else return '';
  return checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : ''; }
/* In / out of warranty (same rule as SVC.warranty): the plant's "warranty till" date when there is one; otherwise SVC_WARRANTY_YEARS
   from the commissioning (or installation) date; 'unknown' when the plant has neither. */
function svc_warranty(array $plant, $today = null) { $today = $today ?: date('Y-m-d');
  $till = svc_ymd($plant['warranty_till'] ?? '');
  if ($till === '') { $from = svc_ymd($plant['commissioned_on'] ?? '') ?: svc_ymd($plant['installed_on'] ?? '');
    if ($from === '') return 'unknown';
    $till = date('Y-m-d', strtotime($from . ' +' . SVC_WARRANTY_YEARS . ' years')); }
  return $today <= $till ? 'in' : 'out'; }
function svc_plant($cid) { [$d] = plant_get((int)$cid); $pn = (array)($d['panels'] ?? []); $iv = (array)($d['inverters'] ?? []);
  return ['capacity' => (string)($d['capacity'] ?? ''), 'system_type' => (string)($d['system_type'] ?? ''), 'panel_make' => (string)($d['panel_make'] ?? ''), 'panel_wattage' => (string)($d['panel_wattage'] ?? ''),
    'panel_count' => (string)($d['panel_count'] ?? '') ?: (string)(count($pn) ?: ''), 'inverter_make' => (string)($d['inverter_make'] ?? ''), 'inverter_capacity' => (string)($d['inverter_capacity'] ?? ''),
    'panel_serials' => array_values(array_filter(array_map(fn($x) => (string)($x['serial'] ?? ''), $pn))), 'inverters' => array_values(array_map(fn($x) => ['make' => (string)($x['make'] ?? ''), 'serial' => (string)($x['serial'] ?? '')], $iv)),
    'commissioned_on' => (string)($d['commissioned_on'] ?? ''), 'installed_on' => (string)($d['installed_on'] ?? ''), 'warranty_till' => (string)($d['warranty_till'] ?? ''),
    'warranty' => svc_warranty($d)]; }
/* the plant's DCR certificate date, and the day of the customer's last finished visit (not counting job $not) */
function svc_dcr_of($cid) { return svc_ymd(row("SELECT CASE WHEN json_valid(data) THEN json_extract(data,'$.dcr_date') END d FROM plant WHERE customer_id=?", [(int)$cid])['d'] ?? ''); }
function svc_last_done($cid, $not = 0) { return svc_ymd((string)(row("SELECT MAX(COALESCE(NULLIF(date,''), substr(done_at,1,10))) d FROM services WHERE status='Done' AND id<>? AND (customer_id=? OR project_id IN (SELECT id FROM projects WHERE customer_id=?))", [(int)$not, (int)$cid, (int)$cid])['d'] ?? '')); }
/* the plan a visit belongs to (else the customer's latest active one): name, Free / Chargeable (never the amount), period, what it includes */
function svc_sheet_plan($cid, $contractId = 0) {
  $k = (int)$contractId ?: (int)(row("SELECT id FROM amc_contracts WHERE customer_id=? AND status='Active' ORDER BY id DESC LIMIT 1", [(int)$cid])['id'] ?? 0);
  $p = $k ? row('SELECT a.price, a.start, a.end, pl.name, pl.includes FROM amc_contracts a LEFT JOIN amc_plans pl ON pl.id=a.plan_id WHERE a.id=?', [$k]) : null;
  return $p ? ['name' => (string)($p['name'] ?: 'AMC'), 'charge' => (float)$p['price'] > 0 ? 'Chargeable' : 'Free', 'start' => (string)$p['start'], 'end' => (string)$p['end'], 'includes' => (string)($p['includes'] ?? '')] : null; }
/* the customer's service history (owner 2026-12-12 "also show service history" on the job sheet): the latest $n finished visits,
   newest first: day, visit type, the work ticked and written, technician, report no., the ticket; plus how many there are in all */
function svc_history($cid, $n = 6) { $cid = (int)$cid; $w = "s.status='Done' AND (s.customer_id=$cid OR s.project_id IN (SELECT id FROM projects WHERE customer_id=$cid))";
  $day = "COALESCE(NULLIF(s.date,''), substr(s.done_at,1,10))";
  $rs = rows("SELECT $day day, s.type, s.works, s.work_done, s.report_no, s.technician, u.name assigned_name, t.no ticket_no, t.title ticket_title
    FROM services s LEFT JOIN users u ON u.id=s.assigned_to LEFT JOIN tickets t ON t.id=s.ticket_id WHERE $w ORDER BY $day DESC, s.id DESC LIMIT " . max(1, (int)$n));
  return ['rows' => array_map(fn($r) => ['date' => svc_ymd((string)$r['day']), 'type' => (string)$r['type'], 'works' => function_exists('svc_works') ? svc_works($r['works'] ?? '') : [],
      'work_done' => mb_substr(trim((string)$r['work_done']), 0, 300), 'report_no' => (string)$r['report_no'], 'technician' => (string)($r['assigned_name'] ?: $r['technician']),
      'ticket_no' => (string)$r['ticket_no'], 'ticket_title' => (string)$r['ticket_title']], $rs),
    'total' => (int)row("SELECT COUNT(*) n FROM services s WHERE $w")['n']]; }
/* ---------- technician by place (owner 2026-12-12, "build 1 and 2": automatic visits go to the place's technician) ----------
   Settings area_tech = [{area, user_id}] in the order kept, area_default = a technician for every other place (0 = nobody).
   A 6-digit area is a PIN code (the customer's PIN code); any other area is a place: the customer's district, or a word or words in the
   address (case ignored). PIN codes are tried first, then places in their order, then the default. A technician who left is skipped. */
function svc_area_norm($s) { return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower((string)$s))); }
function svc_area_tech(array $c, $s = null) { $s = $s ?: svc_settings(); $rules = is_array($s['area_tech'] ?? null) ? $s['area_tech'] : [];
  $pin = preg_replace('/\D/', '', (string)($c['pincode'] ?? '')); $dist = svc_area_norm($c['district'] ?? ''); $addr = ' ' . svc_area_norm($c['address'] ?? '') . ' ';
  $ok = fn($u) => (int)$u > 0 && svc_user_ok((int)$u);
  foreach ($rules as $r) { $a = trim((string)($r['area'] ?? '')); if (preg_match('/^\d{6}$/', $a) && $pin === $a && $ok($r['user_id'] ?? 0)) return [(int)$r['user_id'], $a]; }
  foreach ($rules as $r) { $a = trim((string)($r['area'] ?? '')); $n = svc_area_norm($a); if ($n === '' || preg_match('/^\d{6}$/', $a)) continue;
    if (($dist === $n || str_contains($addr, " $n ")) && $ok($r['user_id'] ?? 0)) return [(int)$r['user_id'], $a]; }
  $d = (int)($s['area_default'] ?? 0); return $ok($d) ? [$d, 'every other place'] : [0, '']; }
/* the customer fields the place match needs */
function svc_area_cust($cid) { return row('SELECT id, name, district, address, pincode FROM customers WHERE id=?', [(int)$cid]) ?: []; }

/* Tickets list › tick › Give to technician (owner 2026-12-12): the ticket to $to, and its next visit not yet started too. $date ('' =
   keep the dates) moves that visit, or adds one when the ticket has none. Returns given | closed | started (a visit is on site now). */
function svc_give_ticket(array $t, int $to, string $date, string $why = '') {
  if (in_array($t['status'], SVC_DONE, true)) return 'closed';
  if (row("SELECT 1 FROM services WHERE ticket_id=? AND status='In progress'", [(int)$t['id']])) return 'started';
  $name = svc_uname($to); $f = [];
  if ((int)$t['assigned_to'] !== $to) { $f['assigned_to'] = $to; if ($t['status'] === 'Open') $f['status'] = 'Assigned'; }
  if ($date !== '' && (string)$t['visit_date'] !== $date) $f['visit_date'] = $date;
  if ($f) { $f['updated'] = gmdate('Y-m-d H:i:s'); q('UPDATE tickets SET ' . implode(', ', array_map(fn($k) => "$k=?", array_keys($f))) . ' WHERE id=?', [...array_values($f), (int)$t['id']]); }
  if (isset($f['assigned_to'])) svc_log($t['id'], 'assign', 'Given to ' . $name . $why);
  if (isset($f['status'])) svc_log($t['id'], 'status', $t['status'] . ' → ' . $f['status']);
  $t = svc_ticket($t['id']); $j2 = null;
  $j = row("SELECT * FROM services WHERE ticket_id=? AND status='Scheduled' ORDER BY CASE WHEN date='' THEN 1 ELSE 0 END, date, id LIMIT 1", [(int)$t['id']]);
  if ($j) { $ch = svc_changed(['assigned_to' => $to, 'technician' => $name] + ($date !== '' ? ['date' => $date] : []), $j);
    if ($ch) { svc_job_set($j['id'], $ch); [$j2] = svc_job($j['id']);
      svc_log($t['id'], 'job', 'Visit changed · ' . $j2['type'] . ($j2['date'] ? ' · ' . svc_dm($j2['date']) : '') . ' · ' . $name);
      svc_wa_visit($j2, $t); } else $j2 = $j; }
  elseif ($date !== '') { $ty = svc_job_types(); $hay = mb_strtolower($t['category'] . ' ' . $t['title']);
    $type = str_contains($hay, 'clean') && in_array('Panel cleaning', $ty, true) ? 'Panel cleaning' : (in_array('Repair / complaint', $ty, true) ? 'Repair / complaint' : $ty[0]);
    q("INSERT INTO services(ticket_id, customer_id, project_id, type, date, status, assigned_to, technician, notes, user) VALUES(?,?,?,?,?,'Scheduled',?,?,'',?)",
      [(int)$t['id'], (int)$t['customer_id'], $t['project_id'] ? (int)$t['project_id'] : null, $type, $date, $to, $name, $_SESSION['name'] ?? '']);
    [$j2] = svc_job((int)db()->lastInsertId());
    svc_log($t['id'], 'job', 'Visit added · ' . $type . ' · ' . svc_dm($date) . ' · ' . $name); svc_wa_visit($j2, $t); }
  if ($j2 && (string)$j2['date'] !== '') svc_ticket_follow(svc_ticket($t['id']), 'Visit scheduled', 'visit on ' . svc_dm($j2['date']));
  audit('svc_update', 'tickets', (int)$t['id'], $t['no'] . ' · given to ' . $name . ($date !== '' ? ' · visit ' . $date : '') . $why);
  return 'given'; }

/* one ticket's job sheet (see the job_sheet action), or null when it is not there or not this user's to see */
function svc_sheet_data($tid) {
  $t = row('SELECT * FROM tickets WHERE id=?', [(int)$tid]); if (!$t) return null; $cid = (int)$t['customer_id'];
  $c = row('SELECT id, name, phone, alt_phone, address, district, pincode, landmark, consumer_no FROM customers c WHERE id=? AND ' . cust_scope('c'), [$cid]);
  if (!$c) return null;
  $j = row("SELECT s.id, s.type, s.date, s.status, s.notes, s.contract_id, s.assigned_to, s.technician, u.name assigned_name FROM services s LEFT JOIN users u ON u.id=s.assigned_to
    WHERE s.ticket_id=? AND s.status IN ('Scheduled','In progress') ORDER BY CASE WHEN s.date='' THEN 1 ELSE 0 END, s.date, s.id LIMIT 1", [(int)$t['id']]);
  return ['ticket' => ['id' => (int)$t['id'], 'no' => (string)$t['no'], 'title' => (string)$t['title'], 'details' => (string)$t['details'], 'category' => (string)$t['category'],
      'priority' => (string)$t['priority'], 'status' => (string)$t['status'], 'visit_date' => (string)$t['visit_date'], 'source' => (string)$t['source']],
    'job' => $j ? ['id' => (int)$j['id'], 'type' => (string)$j['type'], 'date' => (string)$j['date'], 'status' => (string)$j['status'], 'notes' => trim(svc_set_no_sign((string)$j['notes'], ''))] : null,
    'tech' => (string)(($j ? ($j['assigned_name'] ?: $j['technician']) : '') ?: svc_uname($t['assigned_to'])),
    'customer' => $c, 'plant' => svc_plant($cid) + ['dcr_date' => svc_dcr_of($cid)], 'plan' => svc_sheet_plan($cid, $j['contract_id'] ?? 0), 'last_service' => svc_last_done($cid), 'history' => svc_history($cid)]; }
function svc_company_out() { $co = function_exists('acc_company') ? acc_company() : [];
  return ['name' => (string)($co['name'] ?? ''), 'address' => (string)($co['address'] ?? ''), 'phone' => (string)($co['phone'] ?? ''), 'email' => (string)($co['email'] ?? ''), 'gstin' => (string)($co['gstin'] ?? '')]; }
function svc_log($tid, $kind, $text) { q('INSERT INTO ticket_log(ticket_id,kind,text,user_id,user) VALUES(?,?,?,?,?)', [(int)$tid, $kind, mb_substr((string)$text, 0, 1000), uid() ?: null, $_SESSION['name'] ?? 'System']); }
function svc_ticket($id) { $t = row('SELECT * FROM tickets WHERE id=?', [(int)$id]); if (!$t) fail('Service ticket not found', 404); return $t; }
function svc_cust($cid) { return row('SELECT id, name, phone, alt_phone, district, address FROM customers c WHERE id=? AND ' . cust_scope('c'), [(int)$cid]); }
function svc_assign_notif($t, $to) {
  $c = row('SELECT name FROM customers WHERE id=?', [(int)$t['customer_id']]);
  notif_from_me($to, 'svc_assign', 'Service ticket for you: ' . $t['no'] . ' · ' . ($c['name'] ?? '') . ($t['category'] !== '' ? ' · ' . $t['category'] : '') . ($t['visit_date'] ? ' · visit ' . date('j M', strtotime($t['visit_date'])) : ''),
    ['service_id' => (int)$t['id'], 'customer_id' => (int)$t['customer_id']]); }
/* SRV-0001, SRV-0002 …: kv counter, never below the highest number in use (a ticket restored from the Recycle bin keeps its own).
   Call inside BEGIN IMMEDIATE so two people saving at once never get the same number. */
function svc_next_no() { $k = kv_get('svc_ticket_seq', ['n' => 0]);
  $hi = (int)(row("SELECT MAX(CAST(SUBSTR(no, 5) AS INTEGER)) m FROM tickets WHERE no LIKE 'SRV-%'")['m'] ?? 0);
  $n = max((int)$k['n'], $hi) + 1; kv_set('svc_ticket_seq', ['n' => $n]); return sprintf('SRV-%04d', $n); }
function svc_date($v) { return preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$v) ? (string)$v : ''; }
function svc_txt($v, $n) { return mb_substr(trim((string)$v), 0, $n); }

/* ---------- Completed work: customers by their DCR certificate date (plant keys dcr_date / dcr_no) ----------
   Owner (2026-12-12): "show customer based on dcr certificate date, so we can pick customer easily based on work completion".
   Listed: every customer whose plant has a DCR date, and those whose work is done without one (a project at KSEB documents
   submission or a later step, or an installation / commissioning date) — the page shows these last as "DCR date not entered". */
const SVC_DCR_FROM = 'KSEB documents submission';
function svc_dcr_stages() { $L = function_exists('pipe_labels') ? pipe_labels() : []; $i = array_search(SVC_DCR_FROM, $L, true);
  return array_values(array_unique(array_merge($i === false ? [] : array_slice($L, $i), defined('SVC_GEN_DONE_STAGES') ? SVC_GEN_DONE_STAGES : []))); }
/* "DCR certificate 3485-3865-5410-4962 dated 03-09-2026" (customer notes) or "DCR 3485-3865-5410-4962 (03-09-2026)" (project notes),
   as the folder import of 2026-11-11 wrote them → [certificate no., Y-m-d] */
function svc_dcr_note($t) { $t = (string)$t;
  if (!preg_match('/DCR certificate\s+(\d[\d-]{6,}\d)\s+dated\s+(\d{1,2}-\d{1,2}-\d{4})/i', $t, $m) && !preg_match('/\bDCR\s+(\d[\d-]{6,}\d)\s*\((\d{1,2}-\d{1,2}-\d{4})\)/i', $t, $m)) return null;
  $d = svc_ymd($m[2]); return $d === '' ? null : [$m[1], $d]; }
/* once per database: the imported customers carry their DCR certificate only in the notes — copy it into the plant details
   (only where the plant has no DCR date yet; the flag is claimed first so two requests never both do it) */
function svc_dcr_ready() { static $ok = false; if ($ok) return; $ok = true;
  if (row("SELECT 1 FROM settings WHERE k='svc_dcr_v1'")) return;
  if (!q("INSERT OR IGNORE INTO settings(k,v) VALUES('svc_dcr_v1','1')")->rowCount()) return;
  $found = [];
  foreach (rows("SELECT id, notes FROM customers WHERE notes LIKE '%DCR%' ORDER BY id") as $r) if ($x = svc_dcr_note($r['notes'])) $found[(int)$r['id']] = $x;
  foreach (rows("SELECT customer_id, notes FROM projects WHERE notes LIKE '%DCR%' AND customer_id IS NOT NULL ORDER BY id") as $r)
    if (!isset($found[(int)$r['customer_id']]) && ($x = svc_dcr_note($r['notes']))) $found[(int)$r['customer_id']] = $x;
  foreach ($found as $cid => [$no, $date]) {
    if (!row('SELECT 1 FROM customers WHERE id=?', [$cid])) continue;
    [$d] = plant_get($cid); if (svc_ymd($d['dcr_date'] ?? '') !== '') continue;
    $kv = ['dcr_date' => $date]; if (trim((string)($d['dcr_no'] ?? '')) === '') $kv['dcr_no'] = $no;
    plant_patch($cid, $kv); }
}
/* the Completed work rows (one customer with $cid): DCR date / no., the date the work was done when there is no DCR date,
   capacity, the last finished service visit and how many tickets are open */
function svc_dcr_rows($cid = 0) {
  $j = fn($k) => "(CASE WHEN json_valid(x.data) THEN json_extract(x.data,'$." . $k . "') END)";
  $st = implode(',', array_map(fn($s) => db()->quote($s), svc_dcr_stages() ?: ['Project completed']));
  $rs = rows("SELECT c.id, c.name, c.phone, c.district, c.consumer_no, c.qr_at, {$j('dcr_date')} dcr_date, {$j('dcr_no')} dcr_no, {$j('installed_on')} installed_on,
      {$j('commissioned_on')} commissioned_on, {$j('capacity')} capacity,
      (SELECT p.kw FROM projects p WHERE p.customer_id=c.id ORDER BY p.id DESC LIMIT 1) kw,
      (SELECT p.stage FROM projects p WHERE p.customer_id=c.id ORDER BY p.id DESC LIMIT 1) stage,
      (SELECT MAX(COALESCE(NULLIF(s.date,''), substr(s.done_at,1,10))) FROM services s WHERE s.status='Done' AND (s.customer_id=c.id OR s.project_id IN (SELECT p.id FROM projects p WHERE p.customer_id=c.id))) last_service,
      (SELECT COUNT(*) FROM tickets t WHERE t.customer_id=c.id AND t.status NOT IN ('" . implode("','", SVC_DONE) . "')) open_tickets
    FROM customers c LEFT JOIN plant x ON x.customer_id=c.id
    WHERE " . cust_scope('c') . ($cid ? ' AND c.id=' . (int)$cid : '') . " AND (COALESCE({$j('dcr_date')},'')<>'' OR COALESCE({$j('installed_on')},'')<>'' OR COALESCE({$j('commissioned_on')},'')<>''
      OR EXISTS(SELECT 1 FROM projects p WHERE p.customer_id=c.id AND p.stage IN ($st))) LIMIT 5000");
  $rs = array_map(function ($r) {
    $kw = (float)$r['capacity'] > 0 ? (float)$r['capacity'] : (float)$r['kw'];
    return ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'phone' => (string)$r['phone'], 'district' => (string)$r['district'], 'consumer_no' => (string)$r['consumer_no'],
      'kw' => $kw > 0 ? round($kw, 3) : null, 'dcr_date' => svc_ymd($r['dcr_date'] ?? ''), 'dcr_no' => svc_txt($r['dcr_no'] ?? '', 60),
      'done_on' => svc_ymd($r['installed_on'] ?? '') ?: svc_ymd($r['commissioned_on'] ?? ''), 'stage' => (string)$r['stage'],
      'last_service' => svc_ymd($r['last_service'] ?? ''), 'open_tickets' => (int)$r['open_tickets'], 'qr_at' => (string)($r['qr_at'] ?? ''), 'plans' => []];
  }, $rs);
  /* each customer's running plans (AMC / periodic maintenance) with the next visit: one query for all; price only with finance */
  svc_amc_ready(); $fin = can('finance'); $by = [];
  foreach (svc_amc_rows("a.status='Active'" . ($cid ? ' AND a.customer_id=' . (int)$cid : ''), [], 'ORDER BY a.start, a.id') as $c) { $o = svc_amc_out($c, $fin);
    $by[(int)$c['customer_id']][] = ['id' => (int)$c['id'], 'plan' => (string)($c['plan_name'] ?: 'AMC'), 'type' => svc_plan_vtype($c['visit_type'] ?? ''), 'plan_id' => (int)$c['plan_id'],
      'next' => $o['open_date'] ?: $o['next_visit'], 'end' => (string)$o['end'], 'every' => (int)$o['interval_months']] + ($fin ? ['price' => (float)$o['price']] : []); }
  foreach ($rs as &$r) $r['plans'] = $by[$r['id']] ?? []; unset($r);
  return $rs;
}

function handle_service($a) {
  $in = body(); $uid = uid();
  /* writes only by POST (some action names, e.g. 'status', are on the router's GET list for other modules) */
  if (!in_array($a, ['boot', 'list', 'get', 'job_sheet', 'area_places', 'area_who', 'cust_find', 'dcr_list', 'visit_list', 'customer_summary', 'job_get', 'jobs_list', 'img', ...SVC_AMC_GET, ...SVC_MORE_GET, ...SVC_WA_GET, ...SVC_DIGEST_GET], true) && $_SERVER['REQUEST_METHOD'] !== 'POST') fail('POST required', 405);
  svc_amc_ready(); svc_more_ready(); svc_qr_ready(); svc_quality_ready();
  if (in_array($a, SVC_JOB_ACTIONS, true)) svc_job_handle($a, $in);
  if (in_array($a, SVC_QR_ACTIONS, true)) svc_qr_handle($a, $in);
  if (in_array($a, SVC_QUALITY_ACTIONS, true)) svc_quality_handle($a, $in);
  if (in_array($a, SVC_DIGEST_ACTIONS, true)) svc_digest_handle($a, $in);
  if (in_array($a, SVC_AMC_ACTIONS, true)) svc_amc_handle($a, $in);
  if (in_array($a, SVC_MORE_ACTIONS, true)) svc_more_handle($a, $in);
  if (in_array($a, SVC_WA_ACTIONS, true)) svc_wa_handle($a, $in);
  switch ($a) {
    case 'boot': /* what every Service desk screen needs once */
      need('service'); $s = svc_settings();
      out(['settings' => ['categories' => $s['categories'], 'due_hours' => $s['due_hours'], 'checklist' => $s['checklist'],
          'area_tech' => array_values(is_array($s['area_tech'] ?? null) ? $s['area_tech'] : []), 'area_default' => (int)($s['area_default'] ?? 0), 'units_per_kwp_day' => (float)$s['units_per_kwp_day'], 'low_pct' => (int)$s['low_pct'], 'amc_remind_days' => (int)$s['amc_remind_days'], 'eve_hour' => svc_eve_hour(), 'wa' => (object)$s['wa']],
        'users' => svc_users(), 'categories' => $s['categories'], 'statuses' => SVC_STATUSES, 'done' => SVC_DONE, 'priorities' => SVC_PRIORITIES, 'sources' => SVC_SOURCES, 'moves' => SVC_MOVES, 'service_types' => svc_job_types(),
        'can_write' => can('service', true) ? 1 : 0, 'can_manage' => svc_manager() ? 1 : 0, 'fin' => can('finance') ? 1 : 0, 'now' => svc_now()]);

    case 'customer_summary': /* GET customer_id: the customer profile's Service tab in one request (assets/app62.js) — summary, tickets
                                 (active first), jobs with their kept report, AMC contracts, warranty claims, bills (finance only), readings */
      need('service'); $cid = (int)($_GET['customer_id'] ?? 0); $cu = svc_cust($cid); if (!$cu) fail('Customer not found', 404);
      $fin = can('finance'); $now = svc_now(); $done = "('" . implode("','", SVC_DONE) . "')";
      $tk = rows("SELECT t.id, t.no, t.title, t.category, t.priority, t.status, t.source, t.visit_date, t.due_by, t.created, t.resolved_at, t.closed_at, u.name assigned_name,
          CASE WHEN t.status NOT IN $done AND t.due_by<>'' AND t.due_by<" . db()->quote($now) . " THEN 1 ELSE 0 END overdue
        FROM tickets t LEFT JOIN users u ON u.id=t.assigned_to WHERE t.customer_id=? ORDER BY CASE WHEN t.status IN $done THEN 1 ELSE 0 END, t.id DESC LIMIT 300", [$cid]);
      foreach ($tk as &$x) { $x['id'] = (int)$x['id']; $x['overdue'] = (int)$x['overdue']; } unset($x);
      $rep = []; if (can('files')) foreach (rows("SELECT id, gen FROM files WHERE customer_id=? AND gen LIKE 'service:%' ORDER BY id", [$cid]) as $f) $rep[(int)substr($f['gen'], 8)] = (int)$f['id'];
      $jobs = rows("SELECT s.id, s.ticket_id, s.type, s.date, s.status, s.report_no, s.done_at, s.rating, s.technician, u.name assigned_name, t.no ticket_no FROM services s LEFT JOIN tickets t ON t.id=s.ticket_id LEFT JOIN users u ON u.id=s.assigned_to
        WHERE s.ticket_id IS NOT NULL AND (s.customer_id=? OR t.customer_id=?) ORDER BY CASE WHEN s.status IN ('Scheduled','In progress') THEN 0 ELSE 1 END, s.date DESC, s.id DESC LIMIT 300", [$cid, $cid]);
      foreach ($jobs as &$x) { foreach (['id', 'ticket_id', 'rating'] as $k) $x[$k] = $x[$k] === null ? null : (int)$x[$k]; $x['report_file'] = $rep[$x['id']] ?? null; } unset($x);
      $amc = array_map(fn($r) => svc_amc_out($r, $fin), svc_amc_rows('a.customer_id=?', [$cid], 'ORDER BY a.id DESC LIMIT 50'));
      $cur = null; foreach ($amc as $r) if ($r['status'] === 'Active' && (!$cur || $r['start'] > $cur['start'])) $cur = $r;
      if (!$cur) foreach ($amc as $r) if ($r['status'] === 'Expired' && (!$cur || $r['end'] > $cur['end'])) $cur = $r;
      $claims = rows('SELECT id, no, ticket_id, item, make, model, serial, fault, status, new_serial, created, updated FROM warranty_claims WHERE customer_id=? ORDER BY id DESC LIMIT 100', [$cid]);
      foreach ($claims as &$x) { $x['id'] = (int)$x['id']; $x['ticket_id'] = $x['ticket_id'] === null ? null : (int)$x['ticket_id']; } unset($x);
      $bills = null;
      if ($fin) { $bills = rows('SELECT id, no, date, kind, total, paid, status FROM svc_bills WHERE customer_id=? ORDER BY date DESC, id DESC LIMIT 100', [$cid]);
        foreach ($bills as &$x) { $x['id'] = (int)$x['id']; foreach (['total', 'paid'] as $k) $x[$k] = (float)$x[$k]; $x['balance'] = $x['status'] === 'Cancelled' ? 0 : max(0, round($x['total'] - $x['paid'], 2)); } unset($x); }
      $rd = rows('SELECT id, date, kwh, source, job_id FROM gen_readings WHERE customer_id=? ORDER BY date DESC, id DESC LIMIT 12', [$cid]);
      foreach ($rd as &$x) { $x['id'] = (int)$x['id']; $x['kwh'] = (float)$x['kwh']; $x['job_id'] = $x['job_id'] === null ? null : (int)$x['job_id']; } unset($x);
      $g = svc_gen_rows(true, $cid)[0] ?? null; $pl = svc_plant($cid);
      out(['customer' => ['id' => (int)$cu['id'], 'name' => $cu['name'], 'phone' => $cu['phone']],
        'summary' => ['warranty' => $pl['warranty'], 'warranty_till' => $pl['warranty_till'], 'open_tickets' => count(array_filter($tk, fn($t) => !in_array($t['status'], SVC_DONE, true))),
          'overdue_tickets' => count(array_filter($tk, fn($t) => $t['overdue'])),
          'amc' => $cur ? ['id' => $cur['id'], 'status' => $cur['status'], 'plan_name' => $cur['plan_name'], 'start' => $cur['start'], 'end' => $cur['end'], 'next_visit' => $cur['open_date'] ?: $cur['next_visit'], 'planned' => $cur['open_job'] ? 1 : 0, 'days_left' => $cur['days_left']] : null,
          'gen' => $g ? ['kwp' => $g['kwp'], 'avg' => $g['avg'], 'expected' => $g['expected'], 'low' => $g['low'], 'readings' => $g['readings'], 'last_date' => $g['last_date'], 'low_ticket' => $g['low_ticket']] : ['kwp' => svc_kwp($cid), 'avg' => null, 'expected' => 0, 'low' => 0, 'readings' => 0, 'last_date' => '', 'low_ticket' => null]],
        'tickets' => $tk, 'jobs' => $jobs, 'contracts' => $amc, 'claims' => $claims, 'bills' => $bills, 'readings' => $rd,
        'can_write' => can('service', true) ? 1 : 0, 'fin' => $fin ? 1 : 0, 'bill_write' => svc_bill_writer() ? 1 : 0, 'today' => date('Y-m-d')]);

    case 'settings_save': /* service managers: only the parts sent change */
      need('service', true); if (!svc_manager()) fail('Only the admin or an assistant manager can change the Service desk settings', 403);
      $s = svc_settings(); $lst = fn($v, $max, $len) => array_values(array_unique(array_filter(array_map(fn($x) => svc_txt($x, $len), is_array($v) ? array_slice($v, 0, $max) : []), 'strlen')));
      if (isset($in['categories'])) { $c = $lst($in['categories'], 40, 60); if (!$c) fail('Keep at least one category'); $s['categories'] = $c; }
      if (isset($in['checklist'])) { $c = $lst($in['checklist'], 40, 120); if (!$c) fail('Keep at least one checklist item'); $s['checklist'] = $c; }
      if (isset($in['due_hours']) && is_array($in['due_hours'])) foreach (SVC_PRIORITIES as $p) if (isset($in['due_hours'][$p])) $s['due_hours'][$p] = max(1, min(2000, (int)$in['due_hours'][$p]));
      if (isset($in['units_per_kwp_day'])) $s['units_per_kwp_day'] = round(max(1, min(8, (float)$in['units_per_kwp_day'])), 2);
      if (isset($in['low_pct'])) $s['low_pct'] = max(10, min(100, (int)$in['low_pct']));
      if (isset($in['amc_remind_days'])) $s['amc_remind_days'] = max(1, min(60, (int)$in['amc_remind_days']));
      if (isset($in['eve_hour'])) { $h = (int)$in['eve_hour']; if (!in_array($h, SVC_EVE_HOURS, true)) fail('Pick the time for the visit reminder'); $s['eve_hour'] = $h; }
      if (isset($in['area_tech']) && is_array($in['area_tech'])) { $r = []; $seen = [];
        foreach (array_slice($in['area_tech'], 0, 100) as $x) { $a = svc_txt(is_array($x) ? ($x['area'] ?? '') : '', 60); $u = (int)(is_array($x) ? ($x['user_id'] ?? 0) : 0);
          if ($a === '' && !$u) continue; if ($a === '') fail('Type the place or PIN code for each technician'); if (!svc_user_ok($u)) fail("Choose the technician for $a");
          $k = svc_area_norm($a); if (isset($seen[$k])) fail("$a is in the list twice"); $seen[$k] = 1; $r[] = ['area' => $a, 'user_id' => $u]; }
        $s['area_tech'] = $r; }
      if (array_key_exists('area_default', $in)) { $u = (int)$in['area_default']; if ($u && !svc_user_ok($u)) fail('Choose the technician for every other place'); $s['area_default'] = $u; }
      if (isset($in['wa']) && is_array($in['wa'])) { $w = [];
        foreach (array_slice($in['wa'], 0, 30, true) as $ev => $x) { $ev = preg_replace('/[^a-z0-9_]/', '', strtolower((string)$ev)); if ($ev === '' || !is_array($x)) continue;
          $w[$ev] = ['on' => !empty($x['on']) ? 1 : 0, 'template' => preg_replace('/[^a-z0-9_]/', '', strtolower((string)($x['template'] ?? ''))), 'lang' => preg_replace('/[^A-Za-z_]/', '', (string)($x['lang'] ?? 'en')) ?: 'en']; }
        $s['wa'] = $w; }
      kv_set('svc_settings', $s); audit('svc_settings', 'settings', null, 'Service desk settings'); out(['ok' => true]);

    case 'cust_find': /* the New ticket window: customers by name / phone / consumer no. (q), or one customer (id) with its projects */
      need('service');
      if ((int)($_GET['id'] ?? 0)) { $c = svc_cust((int)$_GET['id']); if (!$c) fail('Customer not found', 404); $cs = [$c]; }
      else { $q = svc_txt($_GET['q'] ?? '', 60); if (mb_strlen($q) < 2) out(['rows' => []]);
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%'; $dg = preg_replace('/\D/', '', $q);
        /* newest DCR certificate first (the work done most recently), then the rest by name */
        $cs = rows("SELECT c.id, c.name, c.phone, c.district FROM customers c LEFT JOIN plant x ON x.customer_id=c.id WHERE " . cust_scope('c') . " AND (c.name LIKE :q ESCAPE '\\' OR c.consumer_no LIKE :q ESCAPE '\\' OR c.district LIKE :q ESCAPE '\\'" .
          (strlen($dg) >= 4 ? " OR REPLACE(REPLACE(c.phone,' ',''),'+','') LIKE :d" : '') . ") ORDER BY COALESCE(CASE WHEN json_valid(x.data) THEN json_extract(x.data,'$.dcr_date') END,'') DESC, c.name LIMIT 20", [':q' => $like] + (strlen($dg) >= 4 ? [':d' => '%' . $dg . '%'] : [])); }
      $ids = array_map(fn($c) => (int)$c['id'], $cs); $pj = []; $dcr = [];
      if ($ids) foreach (rows('SELECT id, customer_id, title, kw, stage FROM projects WHERE customer_id IN (' . implode(',', $ids) . ') ORDER BY id DESC') as $p) $pj[(int)$p['customer_id']][] = $p;
      if ($ids) foreach (rows('SELECT customer_id, data FROM plant WHERE customer_id IN (' . implode(',', $ids) . ')') as $p) $dcr[(int)$p['customer_id']] = svc_ymd((json_decode((string)$p['data'], true) ?: [])['dcr_date'] ?? '');
      $st = svc_settings(); $ac = [];
      if ($ids && (($st['area_tech'] ?? []) || ($st['area_default'] ?? 0))) foreach (rows('SELECT id, district, address, pincode FROM customers WHERE id IN (' . implode(',', $ids) . ')') as $x) $ac[(int)$x['id']] = svc_area_tech($x, $st);
      out(['rows' => array_map(fn($c) => $c + ['dcr_date' => $dcr[(int)$c['id']] ?? '', 'projects' => $pj[(int)$c['id']] ?? [], 'area_tech' => $ac[(int)$c['id']][0] ?? 0, 'area' => $ac[(int)$c['id']][1] ?? ''], $cs)]);

    case 'area_who': /* GET ids=1,2,…: each ticket's place technician (the Give to technician window shows who gets what before giving by place) */
      need('service'); $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($_GET['ids'] ?? '')))))), 0, 200); $st = svc_settings(); $o = [];
      if ($ids) foreach (rows('SELECT t.id, c.district, c.address, c.pincode FROM tickets t JOIN customers c ON c.id=t.customer_id WHERE t.id IN (' . implode(',', $ids) . ') AND ' . cust_scope('c')) as $x) {
        [$u, $pl] = svc_area_tech($x, $st); $o[] = ['id' => (int)$x['id'], 'user_id' => $u, 'name' => $u ? svc_uname($u) : '', 'place' => $pl]; }
      out(['rows' => $o]);

    case 'area_places': /* GET, service managers: the places and PIN codes customers have, most customers first (the settings list's suggestions) */
      need('service'); if (!svc_manager()) fail('Only the admin or an assistant manager can change the Service desk settings', 403);
      $pl = rows("SELECT TRIM(district) name, COUNT(*) n FROM customers WHERE TRIM(COALESCE(district,''))<>'' GROUP BY LOWER(TRIM(district)) ORDER BY n DESC, name LIMIT 80");
      $pn = rows("SELECT TRIM(pincode) pin, COUNT(*) n FROM customers WHERE LENGTH(TRIM(COALESCE(pincode,'')))=6 GROUP BY TRIM(pincode) ORDER BY n DESC, pin LIMIT 80");
      out(['places' => array_map(fn($x) => ['name' => (string)$x['name'], 'n' => (int)$x['n']], $pl), 'pins' => array_map(fn($x) => ['pin' => (string)$x['pin'], 'n' => (int)$x['n']], $pn)]);

    case 'dcr_list': /* GET: Service desk › Completed work and the New ticket picker (assets/app71.js) — see svc_dcr_rows */
      need('service'); svc_dcr_ready();
      out(['rows' => svc_dcr_rows(), 'today' => date('Y-m-d'), 'can_dcr' => can('customers', true) ? 1 : 0]);

    case 'dcr_save': /* POST {customer_id, dcr_date, dcr_no?}: the Add DCR date button — the same plant keys as Plant details › DCR */
      need('service'); need('customers', true);
      $cid = (int)($in['customer_id'] ?? 0); if (!svc_cust($cid)) fail('Customer not found', 404);
      $d = svc_ymd($in['dcr_date'] ?? ''); if ($d === '') fail('Enter the DCR certificate date');
      if ($d > date('Y-m-d')) fail('The DCR certificate date cannot be in the future');
      $kv = ['dcr_date' => $d]; if (array_key_exists('dcr_no', $in)) $kv['dcr_no'] = svc_txt($in['dcr_no'], 60);
      plant_patch($cid, $kv); audit('plant', 'customers', $cid, 'DCR certificate date ' . date('d-m-Y', strtotime($d)) . (($kv['dcr_no'] ?? '') !== '' ? ' · no. ' . $kv['dcr_no'] : ''));
      out(['ok' => true, 'row' => svc_dcr_rows($cid)[0] ?? null]);

    case 'list': /* GET filters: status ('' all | 'active' | a status), priority, assigned_to (an id | 'me' | 'none'), category, customer_id, q, overdue=1; limit / offset */
      need('service'); $now = svc_now(); $w = ['1=1']; $p = [];
      $st = (string)($_GET['status'] ?? '');
      if ($st === 'active') $w[] = "t.status NOT IN ('" . implode("','", SVC_DONE) . "')"; elseif (in_array($st, SVC_STATUSES, true)) { $w[] = 't.status=?'; $p[] = $st; }
      if (in_array($_GET['priority'] ?? '', SVC_PRIORITIES, true)) { $w[] = 't.priority=?'; $p[] = $_GET['priority']; }
      $to = (string)($_GET['assigned_to'] ?? '');
      if ($to === 'me') $w[] = 't.assigned_to=' . $uid; elseif ($to === 'none') $w[] = 't.assigned_to IS NULL'; elseif ((int)$to) $w[] = 't.assigned_to=' . (int)$to;
      if (($_GET['category'] ?? '') !== '') { $w[] = 't.category=?'; $p[] = svc_txt($_GET['category'], 60); }
      if ((int)($_GET['customer_id'] ?? 0)) $w[] = 't.customer_id=' . (int)$_GET['customer_id'];
      $odSql = "(t.status NOT IN ('" . implode("','", SVC_DONE) . "') AND t.due_by<>'' AND t.due_by<" . db()->quote($now) . ')';
      if (!empty($_GET['overdue'])) $w[] = $odSql;
      if (!empty($_GET['repeat'])) $w[] = 'COALESCE(t.repeat_job,0)>0'; /* a repeat complaint (api/service_quality.php) */
      $q = svc_txt($_GET['q'] ?? '', 60);
      if ($q !== '') { $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        $w[] = "(t.no LIKE ? ESCAPE '\\' OR t.title LIKE ? ESCAPE '\\' OR t.details LIKE ? ESCAPE '\\' OR c.name LIKE ? ESCAPE '\\' OR c.phone LIKE ? ESCAPE '\\' OR c.district LIKE ? ESCAPE '\\')"; array_push($p, $like, $like, $like, $like, $like, $like); }
      $w[] = cust_scope('c');
      $from = 'FROM tickets t LEFT JOIN customers c ON c.id=t.customer_id LEFT JOIN users u ON u.id=t.assigned_to WHERE ' . implode(' AND ', $w);
      $lim = max(1, min(1000, (int)($_GET['limit'] ?? 500))); $off = max(0, (int)($_GET['offset'] ?? 0));
      $rs = rows("SELECT t.id, t.no, t.customer_id, t.project_id, t.source, t.category, t.priority, t.status, t.title, t.assigned_to, t.visit_date, t.due_by, t.warranty, t.created, t.updated, t.resolved_at, t.closed_at, CASE WHEN COALESCE(t.repeat_job,0)>0 THEN 1 ELSE 0 END rpt,
        c.name customer_name, c.phone, c.district, u.name assigned_name, CASE WHEN $odSql THEN 1 ELSE 0 END overdue
        $from ORDER BY CASE WHEN t.status IN ('" . implode("','", SVC_DONE) . "') THEN 1 ELSE 0 END, CASE WHEN t.due_by='' THEN 1 ELSE 0 END, t.due_by, t.id DESC LIMIT $lim OFFSET $off", $p);
      foreach ($rs as &$r) { $r['overdue'] = (int)$r['overdue']; $r['rpt'] = (int)$r['rpt']; foreach (['id', 'customer_id', 'project_id', 'assigned_to'] as $k) $r[$k] = $r[$k] === null ? null : (int)$r[$k]; } unset($r);
      $cnt = []; foreach (rows('SELECT status, COUNT(*) n FROM tickets GROUP BY status') as $r) $cnt[$r['status']] = (int)$r['n'];
      out(['rows' => $rs, 'total' => (int)row("SELECT COUNT(*) n $from", $p)['n'], 'limit' => $lim, 'offset' => $off, 'now' => $now,
        'counts' => ['by_status' => (object)$cnt, 'active' => (int)row("SELECT COUNT(*) n FROM tickets WHERE status NOT IN ('" . implode("','", SVC_DONE) . "')")['n'],
          'overdue' => (int)row("SELECT COUNT(*) n FROM tickets t WHERE $odSql")['n'], 'mine' => (int)row("SELECT COUNT(*) n FROM tickets WHERE assigned_to=$uid AND status NOT IN ('" . implode("','", SVC_DONE) . "')")['n']]]);

    case 'get': /* one ticket: the ticket, its customer, plant summary, project, jobs and timeline */
      need('service'); $t = svc_ticket($_GET['id'] ?? 0);
      $c = svc_cust($t['customer_id']); if (!$c) fail('Service ticket not found', 404);
      $pj = $t['project_id'] ? row('SELECT id, title, kw, stage, panel, inverter, amc_start, amc_end, amc_interval FROM projects WHERE id=?', [(int)$t['project_id']]) : null;
      $pj = $pj ?: row('SELECT id, title, kw, stage, panel, inverter, amc_start, amc_end, amc_interval FROM projects WHERE customer_id=? ORDER BY id DESC LIMIT 1', [(int)$t['customer_id']]);
      $now = svc_now(); $t['overdue'] = !in_array($t['status'], SVC_DONE, true) && $t['due_by'] !== '' && $t['due_by'] < $now ? 1 : 0;
      $t['assigned_name'] = svc_uname($t['assigned_to']); $t['created_name'] = svc_uname($t['created_by']);
      $rep = svc_repeat_info($t); /* a repeat complaint: the earlier visit (api/service_quality.php) */
      foreach (['id', 'customer_id', 'project_id', 'assigned_to', 'created_by', 'repeat_job'] as $k) $t[$k] = ($t[$k] ?? null) === null ? null : (int)$t[$k];
      $jobs = rows('SELECT s.id, s.date, s.type, s.status, s.technician, s.assigned_to, s.started_at, s.done_at, s.report_no, s.work_done, s.rating, s.notes, u.name assigned_name' . (can('finance') ? ', s.charge' : '') . ' FROM services s LEFT JOIN users u ON u.id=s.assigned_to WHERE s.ticket_id=? ORDER BY s.date, s.id', [(int)$t['id']]);
      out(['ticket' => $t, 'customer' => $c, 'plant' => svc_plant($t['customer_id']), 'project' => $pj, 'jobs' => $jobs, 'repeat' => $rep,
        'log' => rows('SELECT id, kind, text, user_id, user, at FROM ticket_log WHERE ticket_id=? ORDER BY id DESC', [(int)$t['id']]),
        'moves' => SVC_MOVES[$t['status']] ?? [], 'users' => svc_users(), 'can_write' => can('service', true) ? 1 : 0, 'can_manage' => svc_manager() ? 1 : 0, 'now' => $now]);

    case 'job_sheet': /* GET id (a ticket): the job sheet to print and fill in by hand at the site (owner 2026-12-12: Tickets list › Actions ›
                         "View / Print job sheet"). The ticket's next open visit (else the ticket's own technician and visit date), the customer,
                         plant, plan (Free / Chargeable, never the amount), last finished service and the checklist from the settings. */
      need('service');
      if (isset($_GET['ids'])) { /* several at once (Tickets list › tick › Print job sheets), in the order asked; ones not there are left out */
        $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', explode(',', (string)$_GET['ids']))))), 0, 60);
        if (!$ids) fail('Tick the tickets first');
        out(['sheets' => array_values(array_filter(array_map('svc_sheet_data', $ids))), 'checklist' => array_values(svc_settings()['checklist']), 'works' => SVC_WORKS,
          'today' => date('Y-m-d'), 'company' => svc_company_out()]); }
      $t = svc_ticket($_GET['id'] ?? 0); $cid = (int)$t['customer_id'];
      $c = row('SELECT id, name, phone, alt_phone, address, district, pincode, landmark, consumer_no FROM customers c WHERE id=? AND ' . cust_scope('c'), [$cid]);
      if (!$c) fail('Service ticket not found', 404);
      out(svc_sheet_data($t['id']) + ['checklist' => array_values(svc_settings()['checklist']), 'works' => SVC_WORKS, 'today' => date('Y-m-d'), 'company' => svc_company_out()]);

    case 'bulk_give': /* POST {ticket_ids[], assigned_to: a user id | 'area' (each customer's place technician, from the settings), date?}:
                         Tickets list › tick › Give to technician (owner 2026-12-12). One bell per technician for the lot. */
      need('service', true); $ids = array_values(array_unique(array_filter(array_map('intval', is_array($in['ticket_ids'] ?? null) ? $in['ticket_ids'] : []))));
      if (!$ids) fail('Tick the tickets first'); if (count($ids) > 200) fail('Up to 200 tickets at a time');
      $area = ($in['assigned_to'] ?? '') === 'area'; $to = $area ? 0 : (int)($in['assigned_to'] ?? 0);
      if (!$area && !svc_user_ok($to)) fail('Choose the technician');
      $date = svc_date($in['date'] ?? ''); if (trim((string)($in['date'] ?? '')) !== '' && $date === '') fail('Pick a proper date');
      $n = ['given' => 0, 'closed' => 0, 'started' => 0, 'no_area' => 0, 'skipped' => 0]; $per = []; $st = svc_settings();
      db()->exec('BEGIN IMMEDIATE');
      try { foreach ($ids as $tid) {
          $t = row('SELECT * FROM tickets WHERE id=?', [$tid]); $c = $t ? row('SELECT id, name, district, address, pincode FROM customers c WHERE id=? AND ' . cust_scope('c'), [(int)$t['customer_id']]) : null;
          if (!$t || !$c) { $n['skipped']++; continue; }
          $u = $to; $why = '';
          if ($area) { [$u, $pl] = svc_area_tech($c, $st); if (!$u) { $n['no_area']++; continue; } $why = " · by place ($pl)"; }
          $r = svc_give_ticket($t, $u, $date, $why); $n[$r]++;
          if ($r === 'given') $per[$u][] = [(int)$t['id'], $t['no'] . ' ' . $c['name']]; }
        db()->exec('COMMIT'); } catch (Throwable $e) { db()->exec('ROLLBACK'); throw $e; }
      foreach ($per as $u => $l) notif_from_me($u, 'svc_assign', (count($l) === 1 ? 'Service ticket for you: ' : count($l) . ' service tickets for you: ') . implode(', ', array_column($l, 1)) . ($date !== '' ? ' · visit ' . date('j M', strtotime($date)) : ''),
        count($l) === 1 ? ['service_id' => $l[0][0]] : []);
      out($n + ['by' => array_map(fn($u) => ['id' => (int)$u, 'name' => svc_uname($u), 'n' => count($per[$u])], array_keys($per))]);

    case 'save': /* create (no id) or edit. Fields: customer_id*, project_id, source, category, priority, title*, details, assigned_to, visit_date, due_by */
      need('service', true); $id = (int)($in['id'] ?? 0); $old = $id ? svc_ticket($id) : null; $set = svc_settings();
      $cid = $old ? (int)$old['customer_id'] : (int)($in['customer_id'] ?? 0);
      if (!$old && (!$cid || !svc_cust($cid))) fail('Choose the customer');
      $f = [];
      if (!$old || array_key_exists('project_id', $in)) { $pid = (int)($in['project_id'] ?? 0); if ($pid && !row('SELECT 1 FROM projects WHERE id=? AND customer_id=?', [$pid, $cid])) fail('That project is not this customer’s'); $f['project_id'] = $pid ?: null; }
      if (!$old || isset($in['source'])) $f['source'] = in_array($in['source'] ?? '', SVC_SOURCES, true) ? $in['source'] : ($old['source'] ?? 'Call');
      if (!$old || isset($in['category'])) $f['category'] = svc_txt($in['category'] ?? '', 60);
      if (!$old || isset($in['priority'])) $f['priority'] = in_array($in['priority'] ?? '', SVC_PRIORITIES, true) ? $in['priority'] : ($old['priority'] ?? 'Normal');
      if (!$old || isset($in['title'])) { $f['title'] = svc_txt($in['title'] ?? '', 160); if ($f['title'] === '') $f['title'] = $f['category'] ?? ($old['category'] ?? ''); if ($f['title'] === '') fail('Say what the problem is'); }
      if (!$old || isset($in['details'])) $f['details'] = svc_txt($in['details'] ?? '', 4000);
      if (!$old || isset($in['visit_date'])) $f['visit_date'] = svc_date($in['visit_date'] ?? '');
      if (!$old || array_key_exists('assigned_to', $in)) { $to = (int)($in['assigned_to'] ?? 0); if ($to && !svc_user_ok($to)) fail('Choose who handles this ticket'); $f['assigned_to'] = $to ?: null; }
      /* due by: given (a local 'Y-m-d H:i' or a date = end of that day), else from the priority's hours — counted from the ticket's creation */
      $due = trim((string)($in['due_by'] ?? ''));
      if (preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}/', $due)) $f['due_by'] = substr(str_replace('T', ' ', $due), 0, 16);
      elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $due)) $f['due_by'] = "$due 23:59";
      elseif (!$old) $f['due_by'] = svc_due(svc_now(), $f['priority']);
      elseif (isset($f['priority']) && $f['priority'] !== $old['priority']) $f['due_by'] = svc_due(svc_local($old['created']), $f['priority']);
      if (isset($f['due_by']) && $old && $f['due_by'] !== $old['due_by']) $f['due_alerted'] = 0;
      if (!$old) {
        $f['warranty'] = svc_plant($cid)['warranty'];
        /* a new ticket starts where it really is: someone named → Assigned, and a visit date too → Visit scheduled */
        $f['status'] = $f['assigned_to'] ? ($f['visit_date'] ? 'Visit scheduled' : 'Assigned') : 'Open';
        db()->exec('BEGIN IMMEDIATE');
        try { $f['no'] = svc_next_no(); $f['customer_id'] = $cid; $f['created_by'] = $uid;
          q('INSERT INTO tickets(' . implode(',', array_keys($f)) . ') VALUES(' . implode(',', array_fill(0, count($f), '?')) . ')', array_values($f));
          $id = (int)db()->lastInsertId(); db()->exec('COMMIT'); } catch (Throwable $e) { db()->exec('ROLLBACK'); throw $e; }
        $t = svc_ticket($id);
        svc_log($id, 'create', 'Ticket logged · ' . $t['priority'] . ($t['category'] !== '' ? ' · ' . $t['category'] : '') . ' · from ' . $t['source']);
        if ($t['assigned_to']) { svc_log($id, 'assign', 'Given to ' . svc_uname($t['assigned_to'])); svc_assign_notif($t, (int)$t['assigned_to']); }
        svc_repeat_mark($id); /* a finished visit in the last 30 days: Repeat, and the managers hear (api/service_quality.php) */
        audit('svc_create', 'tickets', $id, $t['no'] . ' · ' . (row('SELECT name FROM customers WHERE id=?', [$cid])['name'] ?? ''));
        /* automatic WhatsApp (api/service_wa.php); the automatic AMC tickets send 'amc_due' from svc_alerts() instead */
        if ($t['source'] !== 'AMC') svc_wa_queue('ticket_logged', $cid, ['ticket_no' => $t['no'], 'category' => $t['category'] !== '' ? $t['category'] : $t['title']], 'ticket:' . $id, $id);
        out(['id' => $id, 'no' => $t['no'], 'status' => $t['status'], 'due_by' => $t['due_by'], 'warranty' => $t['warranty']]);
      }
      $ch = array_filter($f, fn($v, $k) => (string)$v !== (string)($old[$k] ?? ''), ARRAY_FILTER_USE_BOTH);
      if (isset($ch['assigned_to']) && $ch['assigned_to'] && $old['status'] === 'Open') $ch['status'] = 'Assigned'; /* handing an open ticket to someone */
      if ($ch) { $ch['updated'] = gmdate('Y-m-d H:i:s');
        q('UPDATE tickets SET ' . implode(', ', array_map(fn($k) => "$k=?", array_keys($ch))) . ' WHERE id=?', [...array_values($ch), $id]); }
      $t = svc_ticket($id);
      if (array_key_exists('assigned_to', $ch)) { svc_log($id, 'assign', $t['assigned_to'] ? 'Given to ' . svc_uname($t['assigned_to']) : 'No longer given to anyone'); if ($t['assigned_to']) svc_assign_notif($t, (int)$t['assigned_to']); }
      if (isset($ch['status'])) svc_log($id, 'status', $old['status'] . ' → ' . $t['status']);
      $ed = array_diff(array_keys($ch), ['assigned_to', 'status', 'updated', 'due_alerted']);
      if ($ed) { svc_log($id, 'edit', 'Changed: ' . implode(', ', array_map(fn($k) => str_replace('_', ' ', $k), $ed))); audit('svc_update', 'tickets', $id, $t['no'] . ' · ' . implode(', ', $ed)); }
      out(['id' => $id, 'no' => $t['no'], 'status' => $t['status'], 'due_by' => $t['due_by'], 'changed' => array_values(array_diff(array_keys($ch), ['updated']))]);

    case 'status': /* POST {id, status, note?, visit_date?}: a move allowed by SVC_MOVES */
      need('service', true); $t = svc_ticket($in['id'] ?? 0); $to = (string)($in['status'] ?? '');
      if (!in_array($to, SVC_STATUSES, true)) fail('Unknown status');
      if (!svc_can_move($t['status'], $to)) fail('A ticket that is ' . $t['status'] . ' cannot be moved to ' . $to);
      if (in_array($to, ['Assigned', 'Visit scheduled', 'In progress'], true) && !$t['assigned_to']) fail('Give the ticket to someone first');
      $set = ['status=?', 'updated=CURRENT_TIMESTAMP']; $arg = [$to];
      if ($to === 'Visit scheduled' && svc_date($in['visit_date'] ?? '') !== '') { $set[] = 'visit_date=?'; $arg[] = svc_date($in['visit_date']); }
      if ($to === 'Resolved') $set[] = 'resolved_at=CURRENT_TIMESTAMP';
      if ($to === 'Closed' || $to === 'Cancelled') $set[] = 'closed_at=CURRENT_TIMESTAMP';
      if ($to === 'Open') { $set[] = 'resolved_at=NULL'; $set[] = 'closed_at=NULL'; $set[] = 'due_by=?'; $arg[] = svc_due(svc_now(), $t['priority']); $set[] = 'due_alerted=0'; } /* reopened: a fresh deadline */
      $arg[] = $t['id']; q('UPDATE tickets SET ' . implode(', ', $set) . ' WHERE id=?', $arg);
      $note = svc_txt($in['note'] ?? '', 1000);
      svc_log($t['id'], 'status', ($to === 'Open' && in_array($t['status'], SVC_DONE, true) ? 'Reopened · ' : '') . $t['status'] . ' → ' . $to . ($note !== '' ? ' · ' . $note : ''));
      audit('svc_status', 'tickets', $t['id'], $t['no'] . ' · ' . $to);
      $n = svc_ticket($t['id']); out(['ok' => true, 'status' => $to, 'due_by' => $n['due_by'], 'moves' => SVC_MOVES[$to]]);

    case 'note': /* POST {id, text} */
      need('service', true); $t = svc_ticket($in['id'] ?? 0); $tx = svc_txt($in['text'] ?? '', 1000); if ($tx === '') fail('Write the note first');
      svc_log($t['id'], 'note', $tx); q('UPDATE tickets SET updated=CURRENT_TIMESTAMP WHERE id=?', [$t['id']]); out(['ok' => true]);

    case 'delete': /* managers: to the Recycle bin with its timeline and jobs */
      need('service', true); if (!svc_manager()) fail('Only the admin or an assistant manager can delete a service ticket', 403);
      $t = svc_ticket($in['id'] ?? 0); $c = row('SELECT name FROM customers WHERE id=?', [(int)$t['customer_id']]);
      db()->exec('BEGIN IMMEDIATE');
      try { trash_put('Service ticket', $t['no'] . ' · ' . ($c['name'] ?? '') . ' · ' . $t['title'], [['tickets', 'id=?', [$t['id']]], ['ticket_log', 'ticket_id=?', [$t['id']]], ['services', 'ticket_id=?', [$t['id']]],
          ['service_files', 'job_id IN (SELECT id FROM services WHERE ticket_id=?)', [$t['id']]], ['spare_moves', 'job_id IN (SELECT id FROM services WHERE ticket_id=?)', [$t['id']]],
          ['gen_readings', 'job_id IN (SELECT id FROM services WHERE ticket_id=?)', [$t['id']]]], [['customers', (int)$t['customer_id'], 'the customer']]);
        foreach (['service_files', 'spare_moves', 'gen_readings'] as $tb) q("DELETE FROM $tb WHERE job_id IN (SELECT id FROM services WHERE ticket_id=?)", [$t['id']]);
        q('DELETE FROM services WHERE ticket_id=?', [$t['id']]);
        q('DELETE FROM ticket_log WHERE ticket_id=?', [$t['id']]); q('DELETE FROM notifs WHERE service_id=?', [$t['id']]); q('DELETE FROM tickets WHERE id=?', [$t['id']]);
        db()->exec('COMMIT'); } catch (Throwable $e) { db()->exec('ROLLBACK'); throw $e; }
      audit('svc_delete', 'tickets', $t['id'], $t['no']); out(['ok' => true]);
  }
  fail('Unknown action', 404);
}

/* ===================== Jobs (Task 2): the visit / job card on a ticket =====================
   A job is a row of the old `services` table with ticket_id set (old AMC visit rows have only project_id and a free-text technician and
   stay with api/pipeline.php). Job statuses: Scheduled → In progress → Done; Cancelled. A job's photos are service_files (slot before /
   after / sign / other, in data/uploads like the site survey); spares used are spare_moves rows (kind 'Used', qty negative, job_id).
   Finish needs: at least one checklist answer, the work done, and the customer's signature (a 'sign' photo) — or, when the customer
   could not sign, a reason (no_sign_reason), kept on the job's notes as "Signature not taken: …" (same rule as SVC.jobMissing, app55.js).
   Charge is money: read with finance (stripped otherwise), written with finance write only. */
const SVC_JOB_ACTIONS = ['job_save', 'job_get', 'job_start', 'job_update', 'job_finish', 'job_reopen', 'job_delete', 'jobs_list', 'visit_list', 'upload', 'img', 'file_del', 'spare_use', 'spare_unuse'];
const SVC_JOB_ST = ['Scheduled', 'In progress', 'Done', 'Cancelled'];
/* sheet: a photo of the paper job sheet filled in and signed at the site (owner 2026-12-12, "build 3": finish a job from the paper sheet) */
const SVC_SLOTS = ['before' => 'Before', 'after' => 'After', 'sign' => 'Customer signature', 'other' => 'Other', 'sheet' => 'Paper job sheet'];
const SVC_CHK_ST = ['OK', 'Issue', 'NA'];
/* the work ticked on the job card (owner 2026-12-12: one visit, tick what was done). Same list as SVC.WORKS in app55.js.
   'Other issue' needs a line in What was done. */
const SVC_WORKS = ['Periodic maintenance', 'Cleaning', 'Other issue'];
function svc_works($v) { $a = is_array($v) ? $v : svc_json_arr($v); return array_values(array_filter(SVC_WORKS, fn($w) => in_array($w, $a, true))); }
const SVC_READ_KEYS = ['gen_kwh' => 20, 'inverter_error' => 80, 'ir' => 40, 'earth' => 40, 'voltage' => 40, 'other' => 300];
const SVC_JOB_FILES_MAX = 40;
const SVC_NO_SIGN = 'Signature not taken: ';

/* the job and its ticket; 404 when it is not a Service desk job or its customer is out of reach */
function svc_job($id) { $j = row('SELECT * FROM services WHERE id=? AND ticket_id IS NOT NULL', [(int)$id]); if (!$j) fail('Job not found', 404);
  $t = row('SELECT * FROM tickets WHERE id=?', [(int)$j['ticket_id']]); if (!$t || !svc_cust($t['customer_id'])) fail('Job not found', 404); return [$j, $t]; }
function svc_json_arr($v) { $x = json_decode((string)$v, true); return is_array($x) ? $x : []; }
function svc_job_out(array $j) {
  $j['checklist'] = array_values(svc_json_arr($j['checklist'] ?? '')); $j['readings'] = (object)svc_json_arr($j['readings'] ?? '');
  foreach (['id', 'project_id', 'ticket_id', 'customer_id', 'assigned_to', 'rating'] as $k) if (array_key_exists($k, $j)) $j[$k] = $j[$k] === null ? null : (int)$j[$k];
  if (can('finance')) $j['charge'] = (float)($j['charge'] ?? 0); else unset($j['charge'], $j['cost']);
  $j['no_sign_reason'] = svc_no_sign((string)($j['notes'] ?? '')); $j['works'] = svc_works($j['works'] ?? '');
  return $j; }
/* the reason kept on the notes when the customer did not sign ('' when none) */
function svc_no_sign($notes) { foreach (preg_split('/\R/', (string)$notes) as $l) if (str_starts_with($l, SVC_NO_SIGN)) return trim(substr($l, strlen(SVC_NO_SIGN))); return ''; }
function svc_set_no_sign($notes, $reason) { $ls = array_values(array_filter(preg_split('/\R/', (string)$notes), fn($l) => !str_starts_with($l, SVC_NO_SIGN) && trim($l) !== ''));
  if ($reason !== '') $ls[] = SVC_NO_SIGN . $reason; return implode("\n", $ls); }
/* what still stops a job from being finished (same as SVC.jobMissing in app55.js) */
/* $paper: a photo of the filled, signed paper job sheet is on the job: the checklist and the signature are on that paper */
function svc_job_missing(array $chk, $work, $hasSign, $noSign, array $works = [], $paper = false) { $m = [];
  if (!$paper && !array_filter($chk, fn($c) => in_array($c['state'] ?? '', SVC_CHK_ST, true))) $m[] = 'Checklist';
  /* a tick is enough, except 'Other issue', which needs a line saying what it was */
  if (trim((string)$work) === '' && (!$works || in_array('Other issue', $works, true))) $m[] = 'Work done';
  if (!$paper && !$hasSign && mb_strlen(trim((string)$noSign)) < 3) $m[] = 'Customer signature';
  return $m; }
function svc_job_lock(array $j) { if ($j['status'] === 'Done') fail('This job is finished. Reopen it first'); if ($j['status'] === 'Cancelled') fail('This job is cancelled'); }
/* move the ticket along with its jobs, only when the move is allowed (and someone handles it, for the moves that need it) */
function svc_ticket_follow(array $t, $to, $why) {
  if (!svc_can_move($t['status'], $to)) return false;
  if (in_array($to, ['Assigned', 'Visit scheduled', 'In progress'], true) && !$t['assigned_to']) return false;
  $set = ['status=?', 'updated=CURRENT_TIMESTAMP']; if ($to === 'Resolved') $set[] = 'resolved_at=CURRENT_TIMESTAMP';
  q('UPDATE tickets SET ' . implode(', ', $set) . ' WHERE id=?', [$to, (int)$t['id']]);
  svc_log($t['id'], 'status', $t['status'] . ' → ' . $to . ' · ' . $why); return true; }
function svc_job_notif(array $j, array $t, $to) { $c = row('SELECT name FROM customers WHERE id=?', [(int)$t['customer_id']]);
  notif_from_me($to, 'svc_assign', 'Service visit for you: ' . $t['no'] . ' · ' . ($c['name'] ?? '') . ' · ' . $j['type'] . ($j['date'] ? ' · ' . date('j M', strtotime($j['date'])) : ''),
    ['service_id' => (int)$t['id'], 'customer_id' => (int)$t['customer_id']]); }
/* JOB-0001 …: kv counter, never below the highest in use. Inside BEGIN IMMEDIATE. */
function svc_job_no() { $k = kv_get('svc_job_seq', ['n' => 0]);
  $hi = (int)(row("SELECT MAX(CAST(SUBSTR(report_no, 5) AS INTEGER)) m FROM services WHERE report_no LIKE 'JOB-%'")['m'] ?? 0);
  $n = max((int)($k['n'] ?? 0), $hi) + 1; kv_set('svc_job_seq', ['n' => $n]); return sprintf('JOB-%04d', $n); }
function svc_stock($sid) { return round((float)(row('SELECT COALESCE(SUM(qty),0) s FROM spare_moves WHERE spare_id=?', [(int)$sid])['s'] ?? 0), 3); }
function svc_job_types() { return defined('SERVICE_TYPES') ? SERVICE_TYPES : ['AMC visit', 'Repair / complaint']; }
function svc_label(array $j, array $t) { return $t['no'] . ' · ' . $j['type'] . ($j['date'] ? ' · ' . $j['date'] : ''); }
function svc_dm($d) { return $d ? date('j M', strtotime($d)) : ''; }
/* the fields job_update (and job_finish) may change; charge only with finance write */
function svc_job_fields(array $in, array $j) { $f = [];
  if (isset($in['checklist']) && is_array($in['checklist'])) { $c = [];
    foreach (array_slice($in['checklist'], 0, 60) as $x) { if (!is_array($x)) continue; $it = svc_txt($x['item'] ?? '', 120); if ($it === '') continue;
      $c[] = ['item' => $it, 'state' => in_array($x['state'] ?? '', SVC_CHK_ST, true) ? $x['state'] : '', 'note' => svc_txt($x['note'] ?? '', 300)]; }
    $f['checklist'] = json_encode($c, JSON_UNESCAPED_UNICODE); }
  if (isset($in['readings']) && is_array($in['readings'])) { $r = [];
    foreach (SVC_READ_KEYS as $k => $n) { $v = svc_txt($in['readings'][$k] ?? '', $n); if ($v === '') continue;
      if ($k === 'gen_kwh') { $v = str_replace(',', '', $v); if (!is_numeric($v) || (float)$v < 0) fail('The generation meter reading must be a number of kWh'); $v = (string)(0 + $v); }
      $r[$k] = $v; }
    $f['readings'] = json_encode((object)$r, JSON_UNESCAPED_UNICODE); }
  if (array_key_exists('work_done', $in)) $f['work_done'] = svc_txt($in['work_done'], 4000);
  if (array_key_exists('works', $in)) $f['works'] = json_encode(svc_works($in['works']), JSON_UNESCAPED_UNICODE);
  if (array_key_exists('sign_name', $in)) $f['sign_name'] = svc_txt($in['sign_name'], 80);
  if (array_key_exists('feedback', $in)) $f['feedback'] = svc_txt($in['feedback'], 2000);
  if (array_key_exists('rating', $in)) { $r = (int)$in['rating']; if ($r < 0 || $r > 5) fail('Rating is 1 to 5 stars'); $f['rating'] = $r ?: null; }
  if (array_key_exists('notes', $in)) $f['notes'] = svc_set_no_sign(svc_txt($in['notes'], 2000), svc_no_sign((string)$j['notes']));
  if (array_key_exists('no_sign_reason', $in)) $f['notes'] = svc_set_no_sign($f['notes'] ?? (string)$j['notes'], svc_txt($in['no_sign_reason'], 200));
  if (array_key_exists('charge', $in) && (string)$in['charge'] !== '' && round((float)$in['charge'], 2) !== round((float)$j['charge'], 2)) {
    if (!can('finance', true)) fail('Only someone with finance access can set the charge', 403);
    $f['charge'] = max(0, round((float)$in['charge'], 2)); }
  return $f; }
function svc_job_set($id, array $f) { if ($f) q('UPDATE services SET ' . implode(', ', array_map(fn($k) => "$k=?", array_keys($f))) . ' WHERE id=?', [...array_values($f), (int)$id]); }
function svc_changed(array $f, array $old) { return array_filter($f, fn($v, $k) => (string)$v !== (string)($old[$k] ?? ''), ARRAY_FILTER_USE_BOTH); }

function svc_job_handle($a, array $in) {
  $uid = uid(); $dir = up_dir();
  switch ($a) {
    case 'job_save': /* POST create {ticket_id*, type, date, assigned_to, notes} or edit {id, type?, date?, assigned_to?, notes?, status? (Scheduled | Cancelled)} */
      need('service', true); $id = (int)($in['id'] ?? 0);
      if ($id) { [$j, $t] = svc_job($id); } else { $j = null; $t = svc_ticket($in['ticket_id'] ?? 0); if (!svc_cust($t['customer_id'])) fail('Service ticket not found', 404);
        if (in_array($t['status'], ['Closed', 'Cancelled'], true)) fail('This ticket is ' . strtolower($t['status']) . '. Reopen it to add a visit'); }
      $f = [];
      if (!$j || isset($in['type'])) $f['type'] = in_array($in['type'] ?? '', svc_job_types(), true) ? $in['type'] : ($j['type'] ?? 'Repair / complaint');
      if (!$j || array_key_exists('date', $in)) $f['date'] = svc_date($in['date'] ?? '');
      if (!$j || array_key_exists('assigned_to', $in)) { $to = (int)($in['assigned_to'] ?? 0); if ($to && !svc_user_ok($to)) fail('Choose who does this visit'); $f['assigned_to'] = $to ?: null; $f['technician'] = svc_uname($to); }
      if (!$j || array_key_exists('notes', $in)) $f['notes'] = svc_set_no_sign(svc_txt($in['notes'] ?? '', 2000), $j ? svc_no_sign((string)$j['notes']) : '');
      if ($j && isset($in['status']) && $in['status'] !== $j['status']) { $s = (string)$in['status'];
        if (!in_array($s, ['Scheduled', 'Cancelled'], true)) fail('Use Start job and Finish job for the other steps');
        if ($j['status'] === 'Done') fail('This job is finished. Reopen it first');
        $f['status'] = $s; }
      if (!$j) {
        $f += ['ticket_id' => (int)$t['id'], 'customer_id' => (int)$t['customer_id'], 'project_id' => $t['project_id'] ? (int)$t['project_id'] : null, 'status' => 'Scheduled', 'user' => $_SESSION['name'] ?? ''];
        /* another visit on an automatic AMC ticket belongs to the same AMC contract (api/service_amc.php) */
        if ($k = row('SELECT contract_id FROM services WHERE ticket_id=? AND contract_id IS NOT NULL LIMIT 1', [(int)$t['id']])) $f['contract_id'] = (int)$k['contract_id'];
        q('INSERT INTO services(' . implode(',', array_keys($f)) . ') VALUES(' . implode(',', array_fill(0, count($f), '?')) . ')', array_values($f));
        $id = (int)db()->lastInsertId(); [$j2] = svc_job($id);
        svc_log($t['id'], 'job', 'Visit added · ' . $j2['type'] . ($j2['date'] ? ' · ' . svc_dm($j2['date']) : '') . ($j2['technician'] ? ' · ' . $j2['technician'] : ''));
        /* the ticket follows: nobody handles it yet → the visit's technician; a visit date → Visit scheduled (and the ticket's visit date when it had none) */
        if (!$t['assigned_to'] && $j2['assigned_to']) { q('UPDATE tickets SET assigned_to=?, updated=CURRENT_TIMESTAMP WHERE id=?', [(int)$j2['assigned_to'], (int)$t['id']]); svc_log($t['id'], 'assign', 'Given to ' . $j2['technician']); $t = svc_ticket($t['id']); }
        if ($j2['date'] !== '') { svc_ticket_follow($t, 'Visit scheduled', 'visit on ' . svc_dm($j2['date'])); if ((string)$t['visit_date'] === '') q('UPDATE tickets SET visit_date=? WHERE id=?', [$j2['date'], (int)$t['id']]); }
        if ($j2['assigned_to']) svc_job_notif($j2, $t, (int)$j2['assigned_to']);
        svc_wa_visit($j2, $t);
        audit('svc_job_add', 'services', $id, svc_label($j2, $t));
        out(['id' => $id, 'status' => 'Scheduled', 'ticket_status' => svc_ticket($t['id'])['status']]);
      }
      $ch = svc_changed($f, $j); svc_job_set($id, $ch); [$j2] = svc_job($id);
      if (isset($ch['assigned_to']) && $j2['assigned_to']) svc_job_notif($j2, $t, (int)$j2['assigned_to']);
      if (isset($ch['date']) || isset($ch['assigned_to']) || ($ch['status'] ?? '') === 'Scheduled') svc_wa_visit($j2, $t); /* a new date or technician: the customer hears again */
      $what = array_values(array_diff(array_keys($ch), ['technician']));
      if ($what) { svc_log($t['id'], 'job', 'Visit ' . (($ch['status'] ?? '') === 'Cancelled' ? 'cancelled' : 'changed') . ' · ' . $j2['type'] . ($j2['date'] ? ' · ' . svc_dm($j2['date']) : '') . ($j2['technician'] ? ' · ' . $j2['technician'] : ''));
        audit('svc_job_edit', 'services', $id, svc_label($j2, $t) . ' · ' . implode(', ', $what)); }
      out(['id' => $id, 'status' => $j2['status'], 'changed' => $what]);

    case 'job_get': /* GET id: everything the job card needs */
      need('service'); [$j, $t] = svc_job($_GET['id'] ?? 0);
      $c = row('SELECT id, name, phone, alt_phone, district, address, landmark, pincode, lat, lng, consumer_no FROM customers WHERE id=?', [(int)$t['customer_id']]);
      $pj = $t['project_id'] ? row('SELECT id, title, kw, stage FROM projects WHERE id=?', [(int)$t['project_id']]) : row('SELECT id, title, kw, stage FROM projects WHERE customer_id=? ORDER BY id DESC LIMIT 1', [(int)$t['customer_id']]);
      $files = rows('SELECT id, slot, name, size, user, created FROM service_files WHERE job_id=? ORDER BY id', [(int)$j['id']]);
      $used = rows("SELECT m.id, m.spare_id, -m.qty qty, m.note, m.user, m.created, s.name, s.unit FROM spare_moves m LEFT JOIN spares s ON s.id=m.spare_id WHERE m.job_id=? AND m.kind='Used' ORDER BY m.id", [(int)$j['id']]);
      $spares = rows('SELECT s.id, s.name, s.unit, ROUND(COALESCE((SELECT SUM(m.qty) FROM spare_moves m WHERE m.spare_id=s.id),0),3) stock FROM spares s WHERE COALESCE(s.hidden,0)=0 ORDER BY s.name');
      foreach ($files as &$x) { $x['id'] = (int)$x['id']; $x['size'] = (int)$x['size']; } unset($x);
      foreach ($used as &$x) { $x['id'] = (int)$x['id']; $x['spare_id'] = (int)$x['spare_id']; $x['qty'] = (float)$x['qty']; } unset($x);
      foreach ($spares as &$x) { $x['id'] = (int)$x['id']; $x['stock'] = (float)$x['stock']; } unset($x);
      $co = function_exists('acc_company') ? acc_company() : [];
      $rate = svc_rate_info($j); /* a finished visit: the customer's rating link (api/service_quality.php) */
      out(['job' => svc_job_out($j) + ['assigned_name' => svc_uname($j['assigned_to'])], 'rate' => $rate,
        'ticket' => ['id' => (int)$t['id'], 'no' => $t['no'], 'title' => $t['title'], 'category' => $t['category'], 'status' => $t['status'], 'priority' => $t['priority'], 'warranty' => $t['warranty'], 'details' => $t['details']],
        'customer' => $c, 'plant' => svc_plant($t['customer_id']), 'project' => $pj, 'files' => $files, 'spares_used' => $used, 'spares' => $spares,
        'checklist' => svc_settings()['checklist'], 'slots' => SVC_SLOTS, 'types' => svc_job_types(), 'users' => svc_users(), 'max_files' => SVC_JOB_FILES_MAX,
        'company' => ['name' => (string)($co['name'] ?? ''), 'address' => (string)($co['address'] ?? ''), 'phone' => (string)($co['phone'] ?? ''), 'email' => (string)($co['email'] ?? ''), 'gstin' => (string)($co['gstin'] ?? '')],
        'can_write' => can('service', true) ? 1 : 0, 'can_manage' => svc_manager() ? 1 : 0, 'fin' => can('finance') ? 1 : 0, 'fin_write' => can('finance', true) ? 1 : 0, 'today' => date('Y-m-d')]);

    case 'jobs_list': /* GET assigned_to = me (default) | an id | all (another person / all: managers); status = '' | open | Scheduled | In progress | Done | Cancelled;
                         from / to = visit dates. With no status: every open job (any date) and the done / cancelled ones from `from` (default 30 days back) to `to`. */
      need('service'); $w = ['s.ticket_id IS NOT NULL']; $p = [];
      $to = (string)($_GET['assigned_to'] ?? 'me');
      if ($to === 'me' || $to === '') $w[] = 's.assigned_to=' . (int)$uid; elseif ((int)$to) $w[] = 's.assigned_to=' . (int)$to; elseif ($to !== 'all') fail('Unknown technician');
      if ($to !== 'me' && $to !== '' && (int)$to !== (int)$uid && !svc_manager()) fail('Only a manager can see the jobs of someone else', 403);
      $from = svc_date($_GET['from'] ?? ''); $till = svc_date($_GET['to'] ?? ''); $st = (string)($_GET['status'] ?? '');
      $open = "s.status IN ('Scheduled','In progress')";
      if ($st === 'open') $w[] = $open; elseif (in_array($st, SVC_JOB_ST, true)) { $w[] = 's.status=?'; $p[] = $st; } elseif ($st !== '') fail('Unknown status');
      if ($st === '') { $from = $from ?: date('Y-m-d', strtotime('-30 days')); $dd = "COALESCE(NULLIF(s.date,''), date(s.done_at, '+330 minutes'), '')";
        $w[] = "($open OR ($dd >= " . db()->quote($from) . ($till ? " AND $dd <= " . db()->quote($till) : '') . '))'; }
      else { if ($from) { $w[] = 's.date >= ?'; $p[] = $from; } if ($till) { $w[] = 's.date <= ?'; $p[] = $till; } }
      $w[] = cust_scope('c');
      $lim = max(1, min(500, (int)($_GET['limit'] ?? 300)));
      $rs = rows('SELECT s.id, s.ticket_id, s.customer_id, s.date, s.type, s.status, s.assigned_to, s.technician, s.started_at, s.done_at, s.report_no, s.notes, s.rating' . (can('finance') ? ', s.charge' : '') . ',
          t.no ticket_no, t.title ticket_title, t.category, t.priority, t.status ticket_status, c.name customer_name, c.phone, c.district, c.address, c.lat, c.lng, u.name assigned_name
        FROM services s JOIN tickets t ON t.id=s.ticket_id LEFT JOIN customers c ON c.id=s.customer_id LEFT JOIN users u ON u.id=s.assigned_to
        WHERE ' . implode(' AND ', $w) . " ORDER BY CASE WHEN s.date='' THEN 1 ELSE 0 END, s.date, s.id LIMIT $lim", $p);
      foreach ($rs as &$r) foreach (['id', 'ticket_id', 'customer_id', 'assigned_to', 'rating'] as $k) $r[$k] = $r[$k] === null ? null : (int)$r[$k]; unset($r);
      out(['rows' => $rs, 'today' => date('Y-m-d'), 'users' => svc_manager() ? svc_users() : [], 'can_manage' => svc_manager() ? 1 : 0]);

    case 'visit_list': /* GET assigned_to = me (default) | an id | all (another person / all: managers), from (default today), to (default from,
                           at most 31 days), overdue = 1 (default) also the open visits dated before `from`. The technician's visit list PDF
                           (owner 2026-12-12: "PDF for technician", picked "Day's visit list"): every open visit (Scheduled / In progress) with
                           the customer, phones, address and map, the plant, the plan (Free / Chargeable, never the amount), the complaint, the
                           last finished service and the job notes. */
      need('service'); $to = (string)($_GET['assigned_to'] ?? 'me'); $w = ["s.status IN ('Scheduled','In progress')", 's.ticket_id IS NOT NULL', cust_scope('c')];
      if ($to === 'me' || $to === '') $w[] = 's.assigned_to=' . (int)$uid; elseif ((int)$to) $w[] = 's.assigned_to=' . (int)$to; elseif ($to !== 'all') fail('Unknown technician');
      if ($to !== 'me' && $to !== '' && (int)$to !== (int)$uid && !svc_manager()) fail('Only a manager can see the jobs of someone else', 403);
      $from = svc_date($_GET['from'] ?? '') ?: date('Y-m-d'); $till = svc_date($_GET['to'] ?? '') ?: $from;
      if ($till < $from) fail('The end date is before the start'); if (svc_days_between($from, $till) > 31) fail('Up to 31 days at a time');
      $od = ($_GET['overdue'] ?? '1') !== '0';
      $w[] = "((s.date >= " . db()->quote($from) . " AND s.date <= " . db()->quote($till) . ")" . ($od ? " OR (s.date <> '' AND s.date < " . db()->quote($from) . ")" : '') . ')';
      $rs = rows('SELECT s.id, s.ticket_id, s.customer_id, s.contract_id, s.date, s.type, s.status, s.notes, s.assigned_to, u.name assigned_name,
          t.no ticket_no, t.title, t.details, t.category, t.priority, c.name, c.phone, c.alt_phone, c.address, c.district, c.pincode, c.consumer_no, c.lat, c.lng,
          pl.name plan_name, a.price plan_price, a.start plan_start, a.end plan_end, pl.includes plan_includes
        FROM services s JOIN tickets t ON t.id=s.ticket_id LEFT JOIN customers c ON c.id=s.customer_id LEFT JOIN users u ON u.id=s.assigned_to
          LEFT JOIN amc_contracts a ON a.id=s.contract_id LEFT JOIN amc_plans pl ON pl.id=a.plan_id
        WHERE ' . implode(' AND ', $w) . ' ORDER BY s.date, u.name, s.id LIMIT 300');
      $out = [];
      foreach ($rs as $r) { $p = svc_plant((int)$r['customer_id']); $dcr = svc_dcr_of($r['customer_id']); $last = svc_last_done($r['customer_id'], $r['id']);
        $plan = null;
        if ((int)$r['contract_id']) $plan = ['name' => (string)($r['plan_name'] ?: 'AMC'), 'charge' => (float)$r['plan_price'] > 0 ? 'Chargeable' : 'Free', 'includes' => (string)($r['plan_includes'] ?? ''),
          'start' => (string)$r['plan_start'], 'end' => (string)$r['plan_end'],
          'visit' => (int)row("SELECT COUNT(*) n FROM services WHERE contract_id=? AND status<>'Cancelled' AND (date<? OR (date=? AND id<=?))", [(int)$r['contract_id'], $r['date'], $r['date'], (int)$r['id']])['n']];
        $out[] = ['id' => (int)$r['id'], 'ticket_id' => (int)$r['ticket_id'], 'ticket_no' => (string)$r['ticket_no'], 'date' => (string)$r['date'], 'type' => (string)$r['type'], 'status' => (string)$r['status'],
          'overdue' => $r['date'] !== '' && $r['date'] < $from, 'assigned_name' => (string)($r['assigned_name'] ?? ''), 'priority' => (string)$r['priority'], 'category' => (string)$r['category'],
          'title' => (string)$r['title'], 'details' => (string)$r['details'], 'notes' => trim(svc_set_no_sign((string)$r['notes'], '')),
          'customer' => ['id' => (int)$r['customer_id'], 'name' => (string)$r['name'], 'phone' => (string)$r['phone'], 'alt_phone' => (string)$r['alt_phone'], 'address' => (string)$r['address'],
            'district' => (string)$r['district'], 'pincode' => (string)$r['pincode'], 'consumer_no' => (string)$r['consumer_no'], 'lat' => (float)$r['lat'] ?: null, 'lng' => (float)$r['lng'] ?: null],
          'plant' => ['capacity' => $p['capacity'], 'panel_make' => $p['panel_make'], 'panel_wattage' => $p['panel_wattage'], 'panel_count' => $p['panel_count'], 'inverter_make' => $p['inverter_make'],
            'inverter_capacity' => $p['inverter_capacity'], 'system_type' => $p['system_type'], 'warranty' => $p['warranty'], 'dcr_date' => $dcr],
          'plan' => $plan, 'last_service' => $last]; }
      $co = function_exists('acc_company') ? acc_company() : [];
      out(['rows' => $out, 'from' => $from, 'to' => $till, 'today' => date('Y-m-d'), 'overdue' => $od ? 1 : 0,
        'tech' => $to === 'all' ? 'Everyone' : svc_uname(($to === 'me' || $to === '') ? $uid : (int)$to),
        'company' => ['name' => (string)($co['name'] ?? ''), 'phone' => (string)($co['phone'] ?? ''), 'address' => (string)($co['address'] ?? '')]]);

    case 'job_start': /* POST id: the technician is on site */
      need('service', true); [$j, $t] = svc_job($in['id'] ?? 0); svc_job_lock($j);
      q("UPDATE services SET status='In progress', started_at=COALESCE(started_at, CURRENT_TIMESTAMP) WHERE id=?", [(int)$j['id']]);
      if ($j['status'] !== 'In progress') svc_log($t['id'], 'job', 'Visit started · ' . $j['type'] . ' · ' . ($_SESSION['name'] ?? ''));
      if (!$t['assigned_to']) { q('UPDATE tickets SET assigned_to=? WHERE id=?', [(int)($j['assigned_to'] ?: $uid), (int)$t['id']]); $t = svc_ticket($t['id']); }
      svc_ticket_follow($t, 'In progress', 'visit started');
      audit('svc_job_start', 'services', (int)$j['id'], svc_label($j, $t));
      out(['ok' => true, 'status' => 'In progress', 'started_at' => row('SELECT started_at FROM services WHERE id=?', [(int)$j['id']])['started_at'], 'ticket_status' => svc_ticket($t['id'])['status']]);

    case 'job_update': /* POST {id, checklist?, readings?, work_done?, charge?, rating?, feedback?, sign_name?, notes?, no_sign_reason?}: a partial save.
                          A finished job only takes the rating and the feedback (the customer may rate later). */
      need('service', true); [$j, $t] = svc_job($in['id'] ?? 0);
      if ($j['status'] === 'Done') $in = array_intersect_key($in, array_flip(['id', 'rating', 'feedback'])); else svc_job_lock($j);
      if (($j['rating_by'] ?? '') === 'customer') unset($in['rating'], $in['feedback']); /* the customer rated it from the phone: theirs stays */
      $ch = svc_changed(svc_job_fields($in, $j), $j); svc_job_set($j['id'], $ch);
      if ($ch) audit('svc_job_update', 'services', (int)$j['id'], svc_label($j, $t) . ' · ' . implode(', ', array_keys($ch)));
      if (array_key_exists('rating', $ch)) svc_rating_check($j['id']); /* a low rating on a finished job: the managers hear once (api/service_more.php) */
      out(['ok' => true, 'changed' => array_keys($ch)]);

    case 'job_finish': /* POST {id, …the job_update fields}: saves them, checks what is required, numbers the report, writes the meter reading, resolves the ticket.
                          paper = 1 (Finish from the paper sheet, owner 2026-12-12): the photo of the signed paper job sheet stands for the checklist and the
                          signature; done_on = the day the visit was done (the sheet may be entered later, not in the future). */
      need('service', true); [$j, $t] = svc_job($in['id'] ?? 0); svc_job_lock($j);
      $paper = !empty($in['paper']); $hasSheet = (bool)row("SELECT 1 FROM service_files WHERE job_id=? AND slot='sheet'", [(int)$j['id']]);
      if ($paper && !$hasSheet) fail('Add the photo of the filled job sheet first');
      $on = $paper ? svc_date($in['done_on'] ?? '') : ''; if ($paper && trim((string)($in['done_on'] ?? '')) !== '' && $on === '') fail('Pick a proper date for the visit');
      if ($on !== '' && $on > date('Y-m-d')) fail('The visit date cannot be in the future');
      if ($on !== '' && $on < date('Y-m-d', strtotime('-90 days'))) fail('The visit date is more than 90 days ago');
      $day = $on; if ($on === date('Y-m-d')) $on = ''; /* $day: the visit's own date becomes the day it was done */
      svc_job_set($j['id'], svc_changed(svc_job_fields($in, $j), $j)); [$j] = svc_job($j['id']);
      $hasSign = (bool)row("SELECT 1 FROM service_files WHERE job_id=? AND slot='sign'", [(int)$j['id']]);
      $miss = svc_job_missing(svc_json_arr($j['checklist']), $j['work_done'], $hasSign, svc_no_sign($j['notes']), svc_works($j['works'] ?? ''), $paper || $hasSheet);
      if ($miss) fail('Still needed before finishing: ' . implode(', ', $miss));
      $at = $on !== '' ? gmdate('Y-m-d H:i:s', strtotime("$on 12:00")) : null; /* an earlier day: noon that day (UTC, like CURRENT_TIMESTAMP) */
      $rd = svc_json_arr($j['readings']); $kwh = isset($rd['gen_kwh']) && is_numeric($rd['gen_kwh']) ? (float)$rd['gen_kwh'] : null;
      db()->exec('BEGIN IMMEDIATE');
      try { $no = (string)$j['report_no'] !== '' ? $j['report_no'] : svc_job_no();
        if ($at) q("UPDATE services SET status='Done', report_no=?, done_at=?, started_at=CASE WHEN started_at IS NULL OR started_at > ? THEN ? ELSE started_at END WHERE id=?", [$no, $at, $at, $at, (int)$j['id']]);
        else q("UPDATE services SET status='Done', report_no=?, done_at=CURRENT_TIMESTAMP, started_at=COALESCE(started_at, CURRENT_TIMESTAMP) WHERE id=?", [$no, (int)$j['id']]);
        if ($day !== '') q('UPDATE services SET date=? WHERE id=?', [$day, (int)$j['id']]);
        q('DELETE FROM gen_readings WHERE job_id=?', [(int)$j['id']]); /* finished again after a reopen: one reading per job */
        if ($kwh !== null) q("INSERT INTO gen_readings(customer_id,date,kwh,source,job_id,user) VALUES(?,?,?,'Job',?,?)", [(int)$t['customer_id'], $on ?: date('Y-m-d'), $kwh, (int)$j['id'], $_SESSION['name'] ?? '']);
        db()->exec('COMMIT'); } catch (Throwable $e) { db()->exec('ROLLBACK'); throw $e; }
      $wk = svc_works($j['works'] ?? '');
      svc_log($t['id'], 'job_done', 'Visit done · ' . $no . ' · ' . $j['type'] . ($wk ? ' · ' . implode(', ', $wk) : '') . ($j['work_done'] !== '' ? ' · ' . mb_substr($j['work_done'], 0, 200) : '') . ($paper || $hasSheet ? ' · from the paper job sheet' . ($on !== '' ? ', done on ' . svc_dm($on) : '') : ($hasSign ? '' : ' · ' . SVC_NO_SIGN . svc_no_sign($j['notes']))));
      $others = (int)row("SELECT COUNT(*) n FROM services WHERE ticket_id=? AND id<>? AND status IN ('Scheduled','In progress')", [(int)$t['id'], (int)$j['id']])['n'];
      if (!$others) svc_ticket_follow(svc_ticket($t['id']), 'Resolved', 'visit ' . $no . ' done');
      audit('svc_job_done', 'services', (int)$j['id'], svc_label($j, $t) . ' · ' . $no);
      svc_rating_check($j['id']);
      svc_wa_queue('job_done', $t['customer_id'], ['report_no' => $no, 'ticket_no' => $t['no']], 'done:' . $j['id'] . ':' . $no, $t['id']);
      /* the rating link when that message is on, else the plain feedback request (api/service_quality.php) */
      $rk = svc_rate_key((int)$j['id']);
      if (!svc_wa_queue('rate_link', $t['customer_id'], ['visit' => svc_dm($day !== '' ? $day : date('Y-m-d')), 'link' => svc_rate_url($rk)], 'rate:' . $j['id'], $t['id']))
        svc_wa_queue('feedback_request', $t['customer_id'], ['ticket_no' => $t['no']], 'feedback:' . $j['id'], $t['id']);
      out(['ok' => true, 'report_no' => $no, 'status' => 'Done', 'ticket_status' => svc_ticket($t['id'])['status'], 'gen_reading' => $kwh !== null ? 1 : 0]);

    case 'job_reopen': /* POST id, managers: a finished or cancelled job back to work (keeps its report number; finishing again replaces the meter reading) */
      need('service', true); if (!svc_manager()) fail('Only the admin or an assistant manager can reopen a job', 403);
      [$j, $t] = svc_job($in['id'] ?? 0); if ($j['status'] !== 'Done' && $j['status'] !== 'Cancelled') fail('This job is not finished');
      $st = $j['started_at'] ? 'In progress' : 'Scheduled';
      q('UPDATE services SET status=?, done_at=NULL WHERE id=?', [$st, (int)$j['id']]);
      svc_log($t['id'], 'job', 'Visit reopened · ' . $j['type'] . ($j['report_no'] ? ' · ' . $j['report_no'] : '')); audit('svc_job_reopen', 'services', (int)$j['id'], svc_label($j, $t));
      out(['ok' => true, 'status' => $st]);

    case 'job_delete': /* POST id, managers: to the Recycle bin with its photos, spares used and meter reading */
      need('service', true); if (!svc_manager()) fail('Only the admin or an assistant manager can delete a job', 403);
      [$j, $t] = svc_job($in['id'] ?? 0); $c = row('SELECT name FROM customers WHERE id=?', [(int)$t['customer_id']]); $jid = (int)$j['id'];
      db()->exec('BEGIN IMMEDIATE');
      try { trash_put('Service job', svc_label($j, $t) . ' · ' . ($c['name'] ?? ''), [['services', 'id=?', [$jid]], ['service_files', 'job_id=?', [$jid]], ['spare_moves', 'job_id=?', [$jid]], ['gen_readings', 'job_id=?', [$jid]]],
          [['tickets', (int)$t['id'], 'the service ticket']]);
        foreach (['service_files', 'spare_moves', 'gen_readings'] as $tb) q("DELETE FROM $tb WHERE job_id=?", [$jid]);
        q('DELETE FROM services WHERE id=?', [$jid]); db()->exec('COMMIT'); } catch (Throwable $e) { db()->exec('ROLLBACK'); throw $e; }
      svc_log($t['id'], 'job', 'Visit deleted · ' . $j['type'] . ($j['date'] ? ' · ' . svc_dm($j['date']) : '')); audit('svc_job_delete', 'services', $jid, svc_label($j, $t));
      out(['ok' => true]);

    case 'upload': /* POST multipart {job_id, slot: before | after | sign | other, file}: a photo; a new signature replaces the old one (old one to the Recycle bin) */
      need('service', true); [$j, $t] = svc_job($_POST['job_id'] ?? 0); svc_job_lock($j);
      $slot = (string)($_POST['slot'] ?? ''); if (!isset(SVC_SLOTS[$slot])) fail('Choose where this photo belongs');
      $fl = $_FILES['file'] ?? null; $ext = sec_upload($fl, ['image'], 12);
      $olds = $slot === 'sign' ? rows("SELECT * FROM service_files WHERE job_id=? AND slot='sign'", [(int)$j['id']]) : [];
      if ((int)row('SELECT COUNT(*) c FROM service_files WHERE job_id=?', [(int)$j['id']])['c'] - count($olds) >= SVC_JOB_FILES_MAX) fail('This job already has ' . SVC_JOB_FILES_MAX . ' photos. Delete some first');
      $name = bin2hex(random_bytes(12)) . '.' . $ext;
      if (!move_uploaded_file($fl['tmp_name'], "$dir/$name")) fail('Could not save the file', 500);
      foreach ($olds as $o) { trash_put('Service job photo', 'Old customer signature · ' . svc_label($j, $t), [['service_files', 'id=?', [(int)$o['id']]]], [['services', (int)$j['id'], 'the service job']]); q('DELETE FROM service_files WHERE id=?', [(int)$o['id']]); }
      q('INSERT INTO service_files(job_id,slot,name,path,size,user) VALUES(?,?,?,?,?,?)', [(int)$j['id'], $slot, mb_substr(basename((string)$fl['name']), 0, 120), $name, (int)$fl['size'], $_SESSION['name'] ?? '']);
      $fid = (int)db()->lastInsertId();
      if ($slot === 'sign') svc_log($t['id'], 'job', 'Customer signed · ' . $j['type']);
      audit('svc_upload', 'services', (int)$j['id'], SVC_SLOTS[$slot] . ' · ' . $fl['name']); out(['id' => $fid, 'slot' => $slot]);

    case 'img': /* GET id (&dl=1): a job photo, for whoever can open the job */
      need('service'); $f = row('SELECT * FROM service_files WHERE id=?', [(int)($_GET['id'] ?? 0)]); if (!$f) fail('Not found', 404); svc_job($f['job_id']);
      serve_file("$dir/" . basename($f['path']), $f['name'], ['mime' => file_mime($f['path']), 'download' => !empty($_GET['dl']), 'cache' => 'private, max-age=86400']);

    case 'file_del': /* POST id: a photo to the Recycle bin */
      need('service', true); $f = row('SELECT * FROM service_files WHERE id=?', [(int)($in['id'] ?? 0)]); if (!$f) fail('Not found', 404);
      [$j, $t] = svc_job($f['job_id']); svc_job_lock($j);
      trash_put('Service job photo', (SVC_SLOTS[$f['slot']] ?? 'Photo') . ' · ' . $f['name'] . ' · ' . svc_label($j, $t), [['service_files', 'id=?', [(int)$f['id']]]], [['services', (int)$j['id'], 'the service job']]);
      q('DELETE FROM service_files WHERE id=?', [(int)$f['id']]); audit('svc_file_del', 'services', (int)$j['id'], $f['name']); out(['ok' => true]);

    case 'spare_use': /* POST {job_id, spare_id, qty > 0, note?}: a Used move (qty negative). Going below 0 is allowed (stock may not be entered yet) and reported back. */
      need('service', true); [$j, $t] = svc_job($in['job_id'] ?? 0); svc_job_lock($j);
      $sp = row('SELECT * FROM spares WHERE id=? AND COALESCE(hidden,0)=0', [(int)($in['spare_id'] ?? 0)]); if (!$sp) fail('Choose the spare part');
      $qty = round((float)($in['qty'] ?? 0), 3); if ($qty <= 0 || $qty > 100000) fail('Say how many were used');
      q("INSERT INTO spare_moves(spare_id,qty,kind,job_id,note,user) VALUES(?,?,'Used',?,?,?)", [(int)$sp['id'], -$qty, (int)$j['id'], svc_txt($in['note'] ?? '', 200), $_SESSION['name'] ?? '']);
      $mid = (int)db()->lastInsertId(); svc_spare_rearm($sp['id']); $stock = svc_stock($sp['id']); /* the low-stock alert itself comes from svc_alerts() */
      svc_log($t['id'], 'job', 'Spare used · ' . $sp['name'] . ' × ' . (0 + $qty) . ' ' . $sp['unit']); audit('svc_spare_use', 'spares', (int)$sp['id'], svc_label($j, $t) . ' · ' . (0 + $qty));
      out(['id' => $mid, 'stock' => $stock, 'short' => $stock < 0 ? 1 : 0]);

    case 'spare_unuse': /* POST {id (the move), job_id}: take a Used line off the job (to the Recycle bin) */
      need('service', true); [$j, $t] = svc_job($in['job_id'] ?? 0); svc_job_lock($j);
      $m = row("SELECT m.*, s.name FROM spare_moves m LEFT JOIN spares s ON s.id=m.spare_id WHERE m.id=? AND m.job_id=? AND m.kind='Used'", [(int)($in['id'] ?? 0), (int)$j['id']]); if (!$m) fail('Not found', 404);
      trash_put('Spare used', ($m['name'] ?? 'Spare') . ' × ' . (0 + -$m['qty']) . ' · ' . svc_label($j, $t), [['spare_moves', 'id=?', [(int)$m['id']]]], [['services', (int)$j['id'], 'the service job']]);
      q('DELETE FROM spare_moves WHERE id=?', [(int)$m['id']]); svc_spare_rearm($m['spare_id']); /* back above the minimum: the next drop alerts again */
      svc_log($t['id'], 'job', 'Spare taken off · ' . ($m['name'] ?? '') . ' × ' . (0 + -$m['qty'])); audit('svc_spare_unuse', 'spares', (int)$m['spare_id'], svc_label($j, $t));
      out(['ok' => true, 'stock' => svc_stock($m['spare_id'])]);
  }
  fail('Unknown action', 404);
}
