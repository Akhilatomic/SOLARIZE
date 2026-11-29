<?php
// Service desk (Task 3): AMC plans, contracts (defaults, mirror to projects.amc_*, pipeline sync, migration), automatic AMC visits and
// alerts firing once, expiry, service bills (finance), totals = SVC.billTotals, SRV / SRR numbering, payments, Recycle bin, bills from a
// contract and from a job. Made-up data only.
// Usage: php tests/service_amc_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$dbPath = $argv[2] ?? '';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/sdkamc_' . $name . '_' . getmypid() . '.txt']; }
function call($who, $m, $a, $body = null, $qs = '') {
  global $base;
  $ch = curl_init("$base/api.php?m=$m&a=$a$qs"); $h = ['X-Solarize: 1'];
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $who['jar'], CURLOPT_COOKIEFILE => $who['jar']]);
  if ($body !== null) { curl_setopt($ch, CURLOPT_POST, true); $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
  curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
  $txt = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  $j = json_decode((string)$txt, true); if (!is_array($j)) $j = ['_text' => $txt];
  $j['_code'] = $code; return $j;
}
echo "Service desk — AMC and bills\n";
call(actor('warm'), 'auth', 'status');
if ($dbPath === '' || !is_file($dbPath)) { echo "  FAIL needs the sqlite path\n"; exit(1); }
date_default_timezone_set('Asia/Kolkata');
require __DIR__ . '/../api/service_amc.php'; /* only functions and constants: the pure bill totals are checked directly too */

$admin = actor('admin'); $eng = actor('eng'); $acc = actor('acc'); $am = actor('am'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$mk = function ($n, $u, $role) use ($admin, $pw) { $id = (int)(call($admin, 'admin', 'user_save', ['name' => $n, 'username' => $u, 'role' => $role, 'active' => 1, 'password' => $pw])['id'] ?? 0); return $id; };
$eid = $mk('Esha Amc Engineer', 'amceng', 'engineer'); $aid = $mk('Anu Amc Accounts', 'amcacc', 'accounts'); $mid = $mk('Manu Amc Manager', 'amcam', 'assistant_manager');
$db = new PDO('sqlite:' . $dbPath); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC); $db->exec('PRAGMA busy_timeout=5000');
$one = fn($sql) => $db->query($sql)->fetchColumn();
if (!$eid) $eid = (int)$one("SELECT id FROM users WHERE username='amceng'"); if (!$aid) $aid = (int)$one("SELECT id FROM users WHERE username='amcacc'"); if (!$mid) $mid = (int)$one("SELECT id FROM users WHERE username='amcam'");
$ok = true; foreach ([[$eng, 'amceng'], [$acc, 'amcacc'], [$am, 'amcam']] as [$who, $u]) $ok = $ok && call($who, 'auth', 'login', ['username' => $u, 'password' => $pw])['_code'] === 200;
chk($ok && $eid && $aid && $mid, 'engineer, accounts and assistant manager signed in');
$adminId = (int)$one("SELECT id FROM users WHERE username='boss'");
$mgrN = (int)$one("SELECT COUNT(*) FROM users WHERE active=1 AND COALESCE(deleted,0)=0 AND role IN ('admin','assistant_manager')"); /* who gets the manager alerts */
$cols = fn($t) => array_column($db->query("PRAGMA table_info($t)")->fetchAll(), 'name');
chk(in_array('contract_id', $cols('services')) && !array_diff(['visit_alerted', 'end_alerted'], $cols('amc_contracts')), 'services.contract_id and the contract alert flags exist');

$today = date('Y-m-d'); $D = fn($s) => date('Y-m-d', strtotime("$today 12:00 $s"));
$cust = function ($name, $phone, $kw) use ($db) { $db->exec("INSERT INTO customers(name,phone,district) VALUES('$name','$phone','Amcpuram')"); $c = (int)$db->lastInsertId();
  $db->exec("INSERT INTO projects(customer_id,title,kw,stage) VALUES($c,'$kw kW AMC test',$kw,'Commissioned')"); return [$c, (int)$db->lastInsertId()]; };
[$c1, $p1] = $cust('Amc Test One', '9000000081', 3); [$c2, $p2] = $cust('Amc Test Two', '9000000082', 5); [$c3, $p3] = $cust('Amc Test Three', '9000000083', 2);
[$c4, $p4] = $cust('Amc Test Four', '9000000084', 4); [$c5, $p5] = $cust('Amc Test Five', '9000000085', 6); [$c6, $p6] = $cust('Amc Test Six', '9000000086', 3);
$cids = "$c1,$c2,$c3,$c4,$c5,$c6";

/* ---------- plans: managers only; price needs finance write ---------- */
chk(call($eng, 'service', 'plan_save', ['name' => 'Nope'])['_code'] === 403, 'engineer cannot add an AMC plan');
$r = call($am, 'service', 'plan_save', ['name' => 'Test Basic AMC', 'months' => 12, 'visits_per_year' => 2, 'gst' => 18, 'includes' => 'Cleaning, check-up']); $plB = (int)($r['id'] ?? 0);
chk($r['_code'] === 200 && $plB, 'assistant manager adds a plan (no price)');
chk(call($am, 'service', 'plan_save', ['id' => $plB, 'price' => 1500])['_code'] === 403, 'assistant manager (no finance) cannot set the price');
$r = call($admin, 'service', 'plan_save', ['id' => $plB, 'price' => 2000]);
chk($r['_code'] === 200 && (float)$one("SELECT price FROM amc_plans WHERE id=$plB") == 2000.0, 'admin sets the price');
chk(call($admin, 'service', 'plan_save', ['name' => 'test basic amc'])['_code'] === 400, 'two plans cannot share a name');
$r = call($admin, 'service', 'plan_save', ['name' => 'Test Spare Plan', 'months' => 24, 'visits_per_year' => 4, 'price' => 5000, 'gst' => 18]); $plS = (int)($r['id'] ?? 0);
$l = call($eng, 'service', 'plan_list');
$mine = array_values(array_filter($l['rows'] ?? [], fn($p) => $p['id'] === $plB));
chk($l['_code'] === 200 && $mine && !array_key_exists('price', $mine[0]) && $mine[0]['visits_per_year'] === 2, 'engineer reads the plans without prices');
$mine = array_values(array_filter(call($admin, 'service', 'plan_list')['rows'] ?? [], fn($p) => $p['id'] === $plB));
chk($mine && $mine[0]['price'] == 2000, 'admin sees the price');

/* ---------- contract: defaults and mirror ---------- */
$s1 = date('Y-m-d', strtotime(date('Y-m-15') . ' -1 month'));
chk(call($acc, 'service', 'amc_save', ['customer_id' => $c1, 'plan_id' => $plB, 'start' => $s1])['_code'] === 403, 'accounts (read only) cannot add a contract');
$r = call($eng, 'service', 'amc_save', ['customer_id' => $c1, 'plan_id' => $plB, 'start' => $s1]); $k1 = (int)($r['id'] ?? 0);
chk($r['_code'] === 200 && $r['end'] === date('Y-m-d', strtotime("$s1 +12 months -1 day")) && $r['interval_months'] === 6 && $r['status'] === 'Active' && !array_key_exists('price', $r), 'engineer adds a contract: end = start + 12 months − 1 day, every 6 months (2 visits a year)');
chk((float)$one("SELECT price FROM amc_contracts WHERE id=$k1") == 2000.0 && (int)$one("SELECT project_id FROM amc_contracts WHERE id=$k1") === $p1, 'price from the plan; the customer’s latest project');
chk($r['next_visit'] === date('Y-m-d', strtotime("$s1 +6 months")), 'next visit = start + 6 months');
$pr = $db->query("SELECT amc_start, amc_end, amc_interval FROM projects WHERE id=$p1")->fetch();
chk($pr['amc_start'] === $s1 && $pr['amc_end'] === $r['end'] && (int)$pr['amc_interval'] === 6, 'mirrored to projects.amc_start / amc_end / amc_interval');
chk(call($eng, 'service', 'amc_save', ['customer_id' => $c1, 'start' => $s1, 'price' => 99])['_code'] === 403, 'engineer cannot set a contract price');
chk(call($eng, 'service', 'amc_save', ['customer_id' => $c1, 'start' => $s1, 'end' => $D('-2 years')])['_code'] === 400, 'end before the start refused');
$l = call($eng, 'service', 'amc_list', null, "&customer_id=$c1");
chk($l['_code'] === 200 && count($l['rows']) === 1 && $l['rows'][0]['plan_name'] === 'Test Basic AMC' && !array_key_exists('price', $l['rows'][0]) && isset($l['stats']['active']) && $l['rows'][0]['days_left'] > 300, 'amc_list: plan, days left, no price for the engineer');
$r = call($admin, 'service', 'amc_save', ['id' => $k1, 'interval_months' => 4]);
chk($r['_code'] === 200 && (int)$one("SELECT amc_interval FROM projects WHERE id=$p1") === 4, 'an edit is mirrored too');
call($admin, 'service', 'amc_save', ['id' => $k1, 'interval_months' => 6]);
chk(call($eng, 'service', 'plan_delete', ['id' => $plB])['_code'] === 403, 'engineer cannot delete a plan');
$r = call($admin, 'service', 'plan_delete', ['id' => $plB]);
chk($r['_code'] === 200 && !empty($r['hidden']) && (int)$one("SELECT hidden FROM amc_plans WHERE id=$plB") === 1, 'a plan in use is hidden, not deleted');
call($admin, 'service', 'plan_save', ['id' => $plB, 'hidden' => 0]);
$r = call($admin, 'service', 'plan_save', ['name' => 'Test Throwaway Plan']); $plT = (int)$r['id']; $nT = (int)$one('SELECT COUNT(*) FROM trash');
$r = call($admin, 'service', 'plan_delete', ['id' => $plT]);
chk($r['_code'] === 200 && !empty($r['deleted']) && !$one("SELECT 1 FROM amc_plans WHERE id=$plT") && (int)$one('SELECT COUNT(*) FROM trash') === $nT + 1, 'an unused plan goes to the Recycle bin');

/* ---------- pipeline step 4 'amc' keeps a contract in step ---------- */
$ps = $D('-2 months'); $pe = $D('+10 months');
$r = call($admin, 'pipeline', 'amc', ['id' => $p2, 'amc_start' => $ps, 'amc_end' => $pe, 'amc_interval' => 3]);
$k2 = (int)$one("SELECT id FROM amc_contracts WHERE project_id=$p2");
chk($r['_code'] === 200 && $k2 && $one("SELECT start||'|'||end||'|'||interval_months||'|'||status FROM amc_contracts WHERE id=$k2") === "$ps|$pe|3|Active" && (int)$one("SELECT customer_id FROM amc_contracts WHERE id=$k2") === $c2, 'pipeline amc makes the contract');
call($admin, 'pipeline', 'amc', ['id' => $p2, 'amc_start' => $ps, 'amc_end' => $pe, 'amc_interval' => 6]);
chk((int)$one("SELECT COUNT(*) FROM amc_contracts WHERE project_id=$p2") === 1 && (int)$one("SELECT interval_months FROM amc_contracts WHERE id=$k2") === 6, 'saving again changes the same contract');
call($admin, 'pipeline', 'amc', ['id' => $p2, 'amc_start' => '', 'amc_end' => '', 'amc_interval' => 6]);
chk($one("SELECT status FROM amc_contracts WHERE id=$k2") === 'Cancelled', 'clearing the AMC on the project cancels the contract');
call($admin, 'pipeline', 'amc', ['id' => $p2, 'amc_start' => $ps, 'amc_end' => $pe, 'amc_interval' => 6]);
$k2 = (int)$one("SELECT id FROM amc_contracts WHERE project_id=$p2 AND status='Active'");
chk($k2 > 0 && (int)$one("SELECT COUNT(*) FROM amc_contracts WHERE project_id=$p2") === 2, 'setting it again makes a new Active contract');

/* ---------- migration of the old project AMC dates (svc_amc_upgrade: runs from migrate and again when its flag is missing) ---------- */
$db->exec("UPDATE projects SET amc_start='" . $D('-3 years') . "', amc_end='" . $D('-2 years') . "', amc_interval='6' WHERE id=$p3");
$db->exec("UPDATE projects SET amc_start='" . $D('-5 months') . "', amc_end='" . $D('+7 months') . "', amc_interval='12' WHERE id=$p4");
$db->exec("DELETE FROM settings WHERE k IN ('svc_amc_v1','svc_amc_mig_v1')");
call($eng, 'service', 'boot');
$m3 = $db->query("SELECT * FROM amc_contracts WHERE project_id=$p3")->fetchAll(); $m4 = $db->query("SELECT * FROM amc_contracts WHERE project_id=$p4")->fetchAll();
chk(count($m3) === 1 && $m3[0]['status'] === 'Expired' && $m3[0]['plan_id'] === null && (float)$m3[0]['price'] == 0 && (int)$m3[0]['customer_id'] === $c3, 'migration: a project with past AMC dates → Expired contract, no plan, price 0');
chk(count($m4) === 1 && $m4[0]['status'] === 'Active' && (int)$m4[0]['interval_months'] === 12 && $m4[0]['start'] === $D('-5 months'), 'migration: running AMC → Active contract with its interval');
chk((int)$one("SELECT COUNT(*) FROM amc_contracts WHERE project_id=$p1") === 1, 'projects that have a contract are skipped');
$db->exec("DELETE FROM settings WHERE k IN ('svc_amc_v1','svc_amc_mig_v1')"); call($eng, 'service', 'boot');
chk((int)$one("SELECT COUNT(*) FROM amc_contracts WHERE project_id IN ($p3,$p4)") === 2 && $one("SELECT v FROM settings WHERE k='svc_amc_mig_v1'"), 'running it again adds nothing twice');
$k4 = (int)$m4[0]['id'];

/* ---------- alerts: AMC visit due → ticket + job once; AMC ending → once; overdue ticket → once; expiry ---------- */
$db->exec("UPDATE amc_contracts SET status='Cancelled' WHERE project_id=$p4"); /* keep this run to the contracts below */
$target = $D('+2 days');
$r = call($admin, 'service', 'amc_save', ['customer_id' => $c5, 'project_id' => $p5, 'plan_id' => $plS, 'start' => date('Y-m-d', strtotime("$target 12:00 -3 months")), 'interval_months' => 3]); $k5 = (int)$r['id'];
chk($r['_code'] === 200 && $r['next_visit'] >= $today && $r['next_visit'] <= $D('+7 days'), 'a contract whose next visit is in the next 7 days');
$r = call($admin, 'service', 'amc_save', ['customer_id' => $c6, 'project_id' => $p6, 'start' => $D('-11 months'), 'end' => $D('+10 days'), 'interval_months' => 12]); $k6 = (int)$r['id'];
chk(call($eng, 'service', 'alerts_run', [])['_code'] === 403, 'engineer cannot run the alerts by hand');
$a1 = call($admin, 'service', 'alerts_run', []); $a2 = call($am, 'service', 'alerts_run', []);
$tk = $db->query("SELECT * FROM tickets WHERE customer_id=$c5")->fetchAll();
chk($a1['_code'] === 200 && count($tk) === 1 && $tk[0]['source'] === 'AMC' && $tk[0]['category'] === 'AMC visit' && $tk[0]['title'] === 'AMC visit — Test Spare Plan' && $tk[0]['priority'] === 'Normal' && $tk[0]['assigned_to'] === null, 'AMC visit due: one ticket (source AMC, AMC visit, Normal, unassigned) — run twice');
$t5 = (int)($tk[0]['id'] ?? 0);
$jb = $db->query("SELECT * FROM services WHERE ticket_id=$t5")->fetchAll();
chk(count($jb) === 1 && (int)$jb[0]['contract_id'] === $k5 && $jb[0]['type'] === 'AMC visit' && $jb[0]['status'] === 'Scheduled' && $jb[0]['date'] === $tk[0]['visit_date'] && $jb[0]['assigned_to'] === null, 'with one Scheduled AMC visit job on the due date, linked to the contract');
chk((int)$one("SELECT COUNT(*) FROM notifs WHERE kind='amc_due' AND service_id=$t5 AND user_id IN ($adminId,$mid)") === 2 && (int)$one("SELECT COUNT(*) FROM notifs WHERE kind='amc_due' AND service_id=$t5") === $mgrN, 'amc_due to the admin and the assistant manager, with the ticket id');
$db->exec("UPDATE services SET status='Cancelled' WHERE id=" . (int)$jb[0]['id']); call($admin, 'service', 'alerts_run', []);
chk((int)$one("SELECT COUNT(*) FROM tickets WHERE customer_id=$c5") === 1, 'a cancelled visit is not made again for the same date');
$r = call($admin, 'service', 'job_save', ['ticket_id' => $t5, 'type' => 'AMC visit', 'date' => $D('+3 days')]);
chk($r['_code'] === 200 && (int)$one('SELECT contract_id FROM services WHERE id=' . (int)$r['id']) === $k5, 'a visit added by hand on the AMC ticket belongs to the same contract');
$l = call($admin, 'service', 'amc_list', null, "&customer_id=$c5");
chk((int)($l['rows'][0]['open_job'] ?? 0) === (int)$r['id'] && (int)$l['rows'][0]['open_ticket'] === $t5, 'amc_list shows the planned visit and its ticket');
chk((int)$one("SELECT COUNT(*) FROM tickets WHERE customer_id=$c1") === 0, 'a contract whose visit is months away gets no ticket');
chk((int)$one("SELECT COUNT(*) FROM notifs WHERE kind='amc_end' AND customer_id=$c6") === $mgrN && (int)$one("SELECT end_alerted FROM amc_contracts WHERE id=$k6") === 1, 'amc_end once to each manager (two runs)');
$l = call($admin, 'service', 'amc_list', null, '&ending=30');
chk(in_array($k6, array_column($l['rows'], 'id')) && !in_array($k1, array_column($l['rows'], 'id')) && $l['stats']['ending'] >= 1, 'amc_list ending=30 finds it');
/* overdue ticket */
$r = call($admin, 'service', 'save', ['customer_id' => $c1, 'title' => 'Overdue test', 'assigned_to' => $eid, 'due_by' => $D('-1 day') . ' 10:00']); $tOd = (int)$r['id'];
$r = call($admin, 'service', 'save', ['customer_id' => $c1, 'title' => 'Overdue nobody', 'due_by' => $D('-1 day') . ' 11:00']); $tOd2 = (int)$r['id'];
call($admin, 'service', 'alerts_run', []); call($admin, 'service', 'alerts_run', []);
chk((int)$one("SELECT COUNT(*) FROM notifs WHERE kind='svc_due' AND service_id=$tOd") === 1 && (int)$one("SELECT user_id FROM notifs WHERE kind='svc_due' AND service_id=$tOd") === $eid && (int)$one("SELECT due_alerted FROM tickets WHERE id=$tOd") === 1, 'svc_due once, to the technician');
chk((int)$one("SELECT COUNT(*) FROM notifs WHERE kind='svc_due' AND service_id=$tOd2") === $mgrN, 'unassigned: svc_due to the managers');
/* expiry */
$db->exec("UPDATE amc_contracts SET end='" . $D('-1 day') . "', status='Active' WHERE id=$k6"); call($admin, 'service', 'alerts_run', []);
chk($one("SELECT status FROM amc_contracts WHERE id=$k6") === 'Expired' && $one("SELECT amc_end FROM projects WHERE id=$p6") === $D('-1 day'), 'past its end: Expired (the project keeps the dates)');
/* renew */
$r = call($admin, 'service', 'amc_renew', ['id' => $k6]); $k7 = (int)($r['id'] ?? 0);
chk($r['_code'] === 200 && $r['start'] === $today && (int)$one("SELECT renewed_from FROM amc_contracts WHERE id=$k7") === $k6 && $one("SELECT status FROM amc_contracts WHERE id=$k7") === 'Active', 'renew: a new contract from the day after the end, renewed_from set');
chk($one("SELECT amc_start FROM projects WHERE id=$p6") === $today && call($admin, 'service', 'amc_renew', ['id' => $k6])['_code'] === 409, 'the project follows the renewal; renewing twice refused');
chk(call($eng, 'service', 'amc_cancel', ['id' => $k7])['_code'] === 200 && $one("SELECT status FROM amc_contracts WHERE id=$k7") === 'Cancelled' && $one("SELECT amc_start FROM projects WHERE id=$p6") === $one("SELECT start FROM amc_contracts WHERE id=$k6"), 'cancel: the project goes back to the expired contract');

/* ---------- bills: finance only ---------- */
chk(call($eng, 'service', 'bill_list')['_code'] === 403 && call($eng, 'service', 'bill_save', ['customer_id' => $c1, 'lines' => [['item' => 'x', 'qty' => 1, 'rate' => 1]]])['_code'] === 403, 'engineer (no finance): no bills');
chk(call($acc, 'service', 'bill_list')['_code'] === 200, 'accounts (finance) reads the bills');
chk(call($acc, 'service', 'bill_save', ['customer_id' => $c1, 'lines' => []])['_code'] === 400, 'accounts may write bills (Accounts edit): an empty bill is refused on its lines, not on the role');
/* the same cases as tests/svc.test.js billTotals */
$cases = [[[['qty' => 1, 'rate' => 2500, 'gst' => 18]], [2500, 450, 2950, 0]], [[['qty' => 3, 'rate' => 33.33, 'gst' => 18], ['qty' => 1, 'rate' => 100, 'gst' => 0]], [199.99, 18, 218, 0.01]],
  [[['qty' => 1, 'rate' => 10.05, 'gst' => 5]], [10.05, 0.5, 11, 0.45]], [[['qty' => 2, 'rate' => 0.1, 'gst' => 12], ['qty' => 1, 'rate' => 0.2, 'gst' => 12]], [0.4, 0.04, 0, -0.44]],
  [[], [0, 0, 0, 0]], [[['qty' => '2', 'rate' => '1499.5', 'gst' => '18'], null], [2999, 539.82, 3539, 0.18]]];
$okT = true; foreach ($cases as [$ls, $want]) { $t = svc_bill_totals($ls); $okT = $okT && abs($t['taxable'] - $want[0]) < 1e-9 && abs($t['gst'] - $want[1]) < 1e-9 && abs($t['total'] - $want[2]) < 1e-9 && abs($t['round_off'] - $want[3]) < 1e-9; }
chk($okT, 'svc_bill_totals gives what SVC.billTotals gives (6 cases)');
$db->exec("DELETE FROM svc_payments"); $db->exec("DELETE FROM svc_bills"); $db->exec("DELETE FROM settings WHERE k LIKE 'seq_srv_%' OR k LIKE 'seq_srr_%'");
$r = call($admin, 'service', 'bill_save', ['customer_id' => $c1, 'kind' => 'service', 'lines' => [['item' => 'Cleaning', 'qty' => 3, 'rate' => 33.33, 'gst' => 18], ['item' => 'Visit', 'qty' => 1, 'rate' => 100, 'gst' => 0]]]); $b1 = (int)($r['id'] ?? 0);
$fy = (function ($d) { $t = strtotime($d); $y = (int)date('Y', $t); $s = (int)date('n', $t) >= 4 ? $y : $y - 1; return sprintf('%02d-%02d', $s % 100, ($s + 1) % 100); })($today); /* as gen_fy (api/gen.php) */
chk($r['_code'] === 200 && preg_match('#^[^/]+/SRV/' . preg_quote($fy, '#') . '/001$#', $r['no'] ?? '') && $r['taxable'] == 199.99 && $r['gst'] == 18 && $r['total'] == 218 && $r['status'] === 'Unpaid', 'a bill: PREFIX/SRV/FY/001, totals worked out on the server');
$r2 = call($admin, 'service', 'bill_save', ['customer_id' => $c1, 'lines' => [['item' => 'Repair', 'qty' => 1, 'rate' => 2500, 'gst' => 18]]]); $b2 = (int)$r2['id'];
chk(str_ends_with($r2['no'] ?? '', "/SRV/$fy/002") && $r2['total'] == 2950, 'the next bill is 002');
chk(call($admin, 'service', 'bill_save', ['customer_id' => $c1, 'lines' => [['item' => 'Zero', 'qty' => 1, 'rate' => 0, 'gst' => 18]]])['_code'] === 400 && call($admin, 'service', 'bill_save', ['customer_id' => $c1, 'lines' => [['item' => 'Bad', 'qty' => 0, 'rate' => 5]]])['_code'] === 400, 'a ₹0 bill or a line with qty 0 refused');
$g = call($acc, 'service', 'bill_get', null, "&id=$b1");
chk($g['_code'] === 200 && count($g['bill']['lines']) === 2 && $g['bill']['round_off'] == 0.01 && $g['bill']['balance'] == 218 && isset($g['company']) && !empty($g['can_write']) && empty($g['can_manage']), 'bill_get: lines, round off, balance, company; accounts may write, not cancel');
/* payments */
chk(call($admin, 'service', 'pay_save', ['bill_id' => $b1, 'amount' => 100, 'mode' => 'UPI'])['_code'] === 422, 'a UPI payment needs the reference number');
chk(call($admin, 'service', 'pay_save', ['bill_id' => $b1, 'amount' => 0, 'mode' => 'Cash'])['_code'] === 400 && call($admin, 'service', 'pay_save', ['bill_id' => $b1, 'amount' => 500, 'mode' => 'Cash'])['_code'] === 400, 'amount 0 or more than the balance refused');
$p1r = call($admin, 'service', 'pay_save', ['bill_id' => $b1, 'amount' => 100, 'mode' => 'Cash', 'date' => $today]);
chk($p1r['_code'] === 200 && preg_match('#^[^/]+/SRR/' . preg_quote($fy, '#') . '/001$#', $p1r['receipt_no'] ?? '') && $p1r['bill_status'] === 'Part paid' && $p1r['balance'] == 118, 'cash without a reference: receipt SRR/001, Part paid');
$p2r = call($admin, 'service', 'pay_save', ['bill_id' => $b1, 'amount' => 118, 'mode' => 'UPI', 'ref_no' => 'UTR123TEST']);
chk($p2r['_code'] === 200 && str_ends_with($p2r['receipt_no'], "/SRR/$fy/002") && $p2r['bill_status'] === 'Paid' && $p2r['balance'] == 0, 'the rest by UPI with a reference: SRR/002, Paid');
chk(call($admin, 'service', 'bill_cancel', ['id' => $b1])['_code'] === 400, 'a bill with payments cannot be cancelled');
chk(call($acc, 'service', 'pay_delete', ['id' => $p2r['id']])['_code'] === 403 && call($am, 'service', 'pay_delete', ['id' => $p2r['id']])['_code'] === 403, 'accounts / assistant manager (no finance write) cannot delete a payment');
$nT = (int)$one('SELECT COUNT(*) FROM trash'); $r = call($admin, 'service', 'pay_delete', ['id' => $p2r['id']]);
chk($r['_code'] === 200 && $r['bill_status'] === 'Part paid' && (int)$one('SELECT COUNT(*) FROM trash') === $nT + 1 && $one('SELECT kind FROM trash ORDER BY id DESC LIMIT 1') === 'Service payment' && !$one('SELECT 1 FROM svc_payments WHERE id=' . (int)$p2r['id']), 'admin deletes a payment: to the Recycle bin, back to Part paid');
$p3r = call($admin, 'service', 'pay_save', ['bill_id' => $b1, 'amount' => 118, 'mode' => 'Cheque', 'ref_no' => 'CHQ55']);
chk(str_ends_with($p3r['receipt_no'] ?? '', "/SRR/$fy/003"), 'a deleted receipt number is not given again');
$r = call($admin, 'service', 'bill_cancel', ['id' => $b2]);
chk($r['_code'] === 200 && $one("SELECT status FROM svc_bills WHERE id=$b2") === 'Cancelled' && str_ends_with($one("SELECT no FROM svc_bills WHERE id=$b2"), '/002') && call($admin, 'service', 'pay_save', ['bill_id' => $b2, 'amount' => 1, 'mode' => 'Cash'])['_code'] === 400, 'cancel keeps the number; no payments on a cancelled bill');
$l = call($acc, 'service', 'bill_list', null, '&status=Paid');
chk($l['_code'] === 200 && in_array($b1, array_column($l['rows'], 'id')) && !in_array($b2, array_column($l['rows'], 'id')), 'bill_list filters by status');
chk(count(call($acc, 'service', 'pay_list')['rows'] ?? []) === 2, 'pay_list lists the payments');
/* bill from a contract */
$r = call($admin, 'service', 'bill_save', ['from' => 'contract', 'contract_id' => $k1]); $b3 = (int)($r['id'] ?? 0);
$g = call($admin, 'service', 'bill_get', null, "&id=$b3");
chk($r['_code'] === 200 && $g['bill']['kind'] === 'amc' && (int)$g['bill']['ref_id'] === $k1 && str_starts_with($g['bill']['lines'][0]['item'], 'Test Basic AMC — AMC ') && $g['bill']['lines'][0]['rate'] == 2000 && $g['bill']['lines'][0]['gst'] == 18 && $r['total'] == 2360, 'bill from a contract: plan + period, plan price and GST');
chk((int)$one("SELECT bill_id FROM amc_contracts WHERE id=$k1") === $b3 && call($admin, 'service', 'bill_save', ['from' => 'contract', 'contract_id' => $k1])['_code'] === 409, 'the contract keeps its bill; billing it twice refused');
$l = call($admin, 'service', 'amc_list', null, "&customer_id=$c1");
chk(($l['rows'][0]['bill_status'] ?? '') === 'Unpaid' && $l['rows'][0]['price'] == 2000, 'amc_list shows the bill status and price to finance');
/* bill from a job: charge + spares used */
$t = call($admin, 'service', 'save', ['customer_id' => $c3, 'title' => 'Bill job test', 'category' => 'Tripping/MCB']); $tB = (int)$t['id'];
$j = call($admin, 'service', 'job_save', ['ticket_id' => $tB, 'type' => 'Repair / complaint', 'date' => $today, 'assigned_to' => $eid]); $jB = (int)$j['id'];
call($admin, 'service', 'job_update', ['id' => $jB, 'charge' => 500]);
$db->exec("INSERT INTO spares(name,unit,rate) VALUES('Test AMC fuse','Nos',45)"); $spB = (int)$db->lastInsertId();
$db->exec("INSERT INTO spare_moves(spare_id,qty,kind,note,user) VALUES($spB,10,'In','opening','test')");
call($eng, 'service', 'spare_use', ['job_id' => $jB, 'spare_id' => $spB, 'qty' => 2]);
$db->exec("UPDATE services SET status='Done', done_at=CURRENT_TIMESTAMP, report_no='JOB-T001' WHERE id=$jB");
$tb = call($admin, 'service', 'ticket_bills', null, "&ticket_id=$tB");
chk($tb['_code'] === 200 && !$tb['bills'] && ($tb['jobs'][0]['billable'] ?? 0) === 1, 'ticket_bills: the done job with a charge can be billed');
chk(call($eng, 'service', 'ticket_bills', null, "&ticket_id=$tB")['_code'] === 403, 'engineer: no bills on the ticket page');
$pf = call($admin, 'service', 'bill_prefill', null, "&job_id=$jB");
chk($pf['_code'] === 200 && count($pf['lines']) === 2 && $pf['lines'][0]['rate'] == 500 && $pf['lines'][1]['item'] === 'Test AMC fuse (Nos)' && $pf['lines'][1]['qty'] == 2 && $pf['lines'][1]['rate'] == 45, 'prefill from a job: the charge line and the spares used at their rate');
$r = call($admin, 'service', 'bill_save', ['from' => 'job', 'job_id' => $jB]); $b4 = (int)($r['id'] ?? 0);
chk($r['_code'] === 200 && $r['taxable'] == 590 && $r['total'] == 696 && $one("SELECT kind FROM svc_bills WHERE id=$b4") === 'service' && (int)$one("SELECT ref_id FROM svc_bills WHERE id=$b4") === $jB, 'bill from a job: 500 + 2 × 45, GST 18% → ₹696');
chk((int)$one("SELECT COUNT(*) FROM ticket_log WHERE ticket_id=$tB AND kind='bill'") === 1 && call($admin, 'service', 'ticket_bills', null, "&ticket_id=$tB")['jobs'][0]['billable'] === 0 && call($admin, 'service', 'bill_save', ['from' => 'job', 'job_id' => $jB])['_code'] === 409, 'the ticket timeline notes the bill; the job is billed once');
call($admin, 'service', 'pay_save', ['bill_id' => $b4, 'amount' => 696, 'mode' => 'Card', 'ref_no' => 'CARD1']);
chk((int)$one("SELECT COUNT(*) FROM ticket_log WHERE ticket_id=$tB AND kind='bill'") === 2 && $one("SELECT status FROM svc_bills WHERE id=$b4") === 'Paid', 'a payment is noted on the ticket too');
chk(str_ends_with((string)$one("SELECT no FROM svc_bills WHERE id=$b4"), "/SRV/$fy/004"), 'numbers carry on: 004');

/* clean up */
$tids = implode(',', array_map('intval', $db->query("SELECT id FROM tickets WHERE customer_id IN ($cids)")->fetchAll(PDO::FETCH_COLUMN)) ?: [0]);
foreach (["DELETE FROM spare_moves WHERE spare_id=$spB", "DELETE FROM spares WHERE id=$spB", "DELETE FROM svc_payments", "DELETE FROM svc_bills", "DELETE FROM services WHERE customer_id IN ($cids) OR project_id IN ($p1,$p2,$p3,$p4,$p5,$p6)",
  "DELETE FROM ticket_log WHERE ticket_id IN ($tids)", "DELETE FROM notifs WHERE service_id IN ($tids) OR customer_id IN ($cids)", "DELETE FROM tickets WHERE id IN ($tids)",
  "DELETE FROM amc_contracts WHERE customer_id IN ($cids)", "DELETE FROM amc_plans WHERE id IN ($plB,$plS)", "DELETE FROM projects WHERE customer_id IN ($cids)", "DELETE FROM customers WHERE id IN ($cids)"] as $sql) $db->exec($sql);
echo "  $pass passed, $fail failed\n"; exit($fail ? 1 : 0);
