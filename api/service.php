<?php
/* Service desk — after-sales work (docs/superpowers/specs/2026-11-29-service-desk-design.md). Module 'service'.
   This file: settings, the ticket list, one ticket (customer, plant, project, jobs, timeline), create / edit / status / note / delete,
   and the bell alert when a ticket is given to someone. Jobs, AMC, bills, claims, spares, readings and WhatsApp are added by the
   later steps (api/service_amc.php, api/service_more.php, api/service_wa.php).
   Access: need('service') to read, need('service', true) to write; a Business Associate never has 'service' (ROLE_NEVER).
   Times: created / updated / resolved_at / closed_at / ticket_log.at are UTC (CURRENT_TIMESTAMP); due_by is the local deadline
   'YYYY-MM-DD HH:MM' (Asia/Kolkata, set in api.php), so "overdue" is a plain text compare with date('Y-m-d H:i'). */

const SVC_STATUSES = ['Open', 'Assigned', 'Visit scheduled', 'In progress', 'Waiting for parts', 'Resolved', 'Closed', 'Cancelled'];
const SVC_DONE = ['Resolved', 'Closed', 'Cancelled']; /* not active: never overdue, left out of "Open (all active)" */
const SVC_PRIORITIES = ['Urgent', 'High', 'Normal', 'Low'];
const SVC_SOURCES = ['Call', 'WhatsApp', 'Walk-in', 'Visit', 'AMC'];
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
  'categories' => ['No generation', 'Low generation', 'Inverter error/display', 'Tripping/MCB', 'Net meter/KSEB', 'Physical damage', 'Structure/leak', 'Cleaning request', 'Other'],
  'due_hours' => ['Urgent' => 24, 'High' => 48, 'Normal' => 72, 'Low' => 168],
  'checklist' => ['Panels cleaned and free of dust / bird droppings', 'No cracked, burnt or shaded panels', 'Structure bolts tight, no rust', 'DC cables, MC4 connectors and conduits intact',
    'DCDB: fuses, SPD and isolator OK', 'ACDB: MCB / RCCB and SPD OK', 'Inverter display normal, no error codes', 'Earthing connections tight, earth pits watered',
    'Lightning arrester connected', 'Net meter / generation meter reading noted'],
  'units_per_kwp_day' => 4.0, 'low_pct' => 70, 'amc_remind_days' => 7,
  'wa' => [], /* event => {on, template, lang} — filled by the WhatsApp step */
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

function handle_service($a) {
  $in = body(); $uid = uid();
  /* writes only by POST (some action names, e.g. 'status', are on the router's GET list for other modules) */
  if (!in_array($a, ['boot', 'list', 'get', 'cust_find'], true) && $_SERVER['REQUEST_METHOD'] !== 'POST') fail('POST required', 405);
  switch ($a) {
    case 'boot': /* what every Service desk screen needs once */
      need('service'); $s = svc_settings();
      out(['settings' => ['categories' => $s['categories'], 'due_hours' => $s['due_hours'], 'checklist' => $s['checklist'], 'units_per_kwp_day' => (float)$s['units_per_kwp_day'], 'low_pct' => (int)$s['low_pct'], 'amc_remind_days' => (int)$s['amc_remind_days'], 'wa' => (object)$s['wa']],
        'users' => svc_users(), 'categories' => $s['categories'], 'statuses' => SVC_STATUSES, 'done' => SVC_DONE, 'priorities' => SVC_PRIORITIES, 'sources' => SVC_SOURCES, 'moves' => SVC_MOVES,
        'can_write' => can('service', true) ? 1 : 0, 'can_manage' => svc_manager() ? 1 : 0, 'fin' => can('finance') ? 1 : 0, 'now' => svc_now()]);

    case 'settings_save': /* service managers: only the parts sent change */
      need('service', true); if (!svc_manager()) fail('Only the admin or an assistant manager can change the Service desk settings', 403);
      $s = svc_settings(); $lst = fn($v, $max, $len) => array_values(array_unique(array_filter(array_map(fn($x) => svc_txt($x, $len), is_array($v) ? array_slice($v, 0, $max) : []), 'strlen')));
      if (isset($in['categories'])) { $c = $lst($in['categories'], 40, 60); if (!$c) fail('Keep at least one category'); $s['categories'] = $c; }
      if (isset($in['checklist'])) { $c = $lst($in['checklist'], 40, 120); if (!$c) fail('Keep at least one checklist item'); $s['checklist'] = $c; }
      if (isset($in['due_hours']) && is_array($in['due_hours'])) foreach (SVC_PRIORITIES as $p) if (isset($in['due_hours'][$p])) $s['due_hours'][$p] = max(1, min(2000, (int)$in['due_hours'][$p]));
      if (isset($in['units_per_kwp_day'])) $s['units_per_kwp_day'] = round(max(1, min(8, (float)$in['units_per_kwp_day'])), 2);
      if (isset($in['low_pct'])) $s['low_pct'] = max(10, min(100, (int)$in['low_pct']));
      if (isset($in['amc_remind_days'])) $s['amc_remind_days'] = max(1, min(60, (int)$in['amc_remind_days']));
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
        $cs = rows("SELECT c.id, c.name, c.phone, c.district FROM customers c WHERE " . cust_scope('c') . " AND (c.name LIKE :q ESCAPE '\\' OR c.consumer_no LIKE :q ESCAPE '\\' OR c.district LIKE :q ESCAPE '\\'" .
          (strlen($dg) >= 4 ? " OR REPLACE(REPLACE(c.phone,' ',''),'+','') LIKE :d" : '') . ") ORDER BY c.name LIMIT 20", [':q' => $like] + (strlen($dg) >= 4 ? [':d' => '%' . $dg . '%'] : [])); }
      $ids = array_map(fn($c) => (int)$c['id'], $cs); $pj = [];
      if ($ids) foreach (rows('SELECT id, customer_id, title, kw, stage FROM projects WHERE customer_id IN (' . implode(',', $ids) . ') ORDER BY id DESC') as $p) $pj[(int)$p['customer_id']][] = $p;
      out(['rows' => array_map(fn($c) => $c + ['projects' => $pj[(int)$c['id']] ?? []], $cs)]);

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
      $q = svc_txt($_GET['q'] ?? '', 60);
      if ($q !== '') { $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        $w[] = "(t.no LIKE ? ESCAPE '\\' OR t.title LIKE ? ESCAPE '\\' OR t.details LIKE ? ESCAPE '\\' OR c.name LIKE ? ESCAPE '\\' OR c.phone LIKE ? ESCAPE '\\' OR c.district LIKE ? ESCAPE '\\')"; array_push($p, $like, $like, $like, $like, $like, $like); }
      $w[] = cust_scope('c');
      $from = 'FROM tickets t LEFT JOIN customers c ON c.id=t.customer_id LEFT JOIN users u ON u.id=t.assigned_to WHERE ' . implode(' AND ', $w);
      $lim = max(1, min(1000, (int)($_GET['limit'] ?? 500))); $off = max(0, (int)($_GET['offset'] ?? 0));
      $rs = rows("SELECT t.id, t.no, t.customer_id, t.project_id, t.source, t.category, t.priority, t.status, t.title, t.assigned_to, t.visit_date, t.due_by, t.warranty, t.created, t.updated, t.resolved_at, t.closed_at,
        c.name customer_name, c.phone, c.district, u.name assigned_name, CASE WHEN $odSql THEN 1 ELSE 0 END overdue
        $from ORDER BY CASE WHEN t.status IN ('" . implode("','", SVC_DONE) . "') THEN 1 ELSE 0 END, CASE WHEN t.due_by='' THEN 1 ELSE 0 END, t.due_by, t.id DESC LIMIT $lim OFFSET $off", $p);
      foreach ($rs as &$r) { $r['overdue'] = (int)$r['overdue']; foreach (['id', 'customer_id', 'project_id', 'assigned_to'] as $k) $r[$k] = $r[$k] === null ? null : (int)$r[$k]; } unset($r);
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
      foreach (['id', 'customer_id', 'project_id', 'assigned_to', 'created_by'] as $k) $t[$k] = $t[$k] === null ? null : (int)$t[$k];
      $jobs = rows('SELECT s.id, s.date, s.type, s.status, s.technician, s.assigned_to, s.started_at, s.done_at, s.report_no, s.work_done, s.rating, u.name assigned_name' . (can('finance') ? ', s.charge' : '') . ' FROM services s LEFT JOIN users u ON u.id=s.assigned_to WHERE s.ticket_id=? ORDER BY s.date, s.id', [(int)$t['id']]);
      out(['ticket' => $t, 'customer' => $c, 'plant' => svc_plant($t['customer_id']), 'project' => $pj, 'jobs' => $jobs,
        'log' => rows('SELECT id, kind, text, user_id, user, at FROM ticket_log WHERE ticket_id=? ORDER BY id DESC', [(int)$t['id']]),
        'moves' => SVC_MOVES[$t['status']] ?? [], 'users' => svc_users(), 'can_write' => can('service', true) ? 1 : 0, 'can_manage' => svc_manager() ? 1 : 0, 'now' => $now]);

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
        audit('svc_create', 'tickets', $id, $t['no'] . ' · ' . (row('SELECT name FROM customers WHERE id=?', [$cid])['name'] ?? ''));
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
          ['service_files', 'job_id IN (SELECT id FROM services WHERE ticket_id=?)', [$t['id']]]], [['customers', (int)$t['customer_id'], 'the customer']]);
        q('DELETE FROM service_files WHERE job_id IN (SELECT id FROM services WHERE ticket_id=?)', [$t['id']]); q('DELETE FROM services WHERE ticket_id=?', [$t['id']]);
        q('DELETE FROM ticket_log WHERE ticket_id=?', [$t['id']]); q('DELETE FROM notifs WHERE service_id=?', [$t['id']]); q('DELETE FROM tickets WHERE id=?', [$t['id']]);
        db()->exec('COMMIT'); } catch (Throwable $e) { db()->exec('ROLLBACK'); throw $e; }
      audit('svc_delete', 'tickets', $t['id'], $t['no']); out(['ok' => true]);
  }
  fail('Unknown action', 404);
}
