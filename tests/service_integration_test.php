<?php
// Service desk elsewhere (Task 6): the customer profile's Service tab (service/customer_summary), the customer timeline, the dashboard
// figures, calendar visits, the global search, accounts staff writing bills, and a customer delete taking the Service desk rows to the
// Recycle bin (and restore bringing them back). Made-up data only.
// Usage: php tests/service_integration_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$dbPath = $argv[2] ?? '';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/sdkint_' . $name . '_' . getmypid() . '.txt']; }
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
echo "Service desk — integration (profile, timeline, dashboard, calendar, search, delete)\n";
call(actor('warm'), 'auth', 'status');
if ($dbPath === '' || !is_file($dbPath)) { echo "  FAIL needs the sqlite path\n"; exit(1); }
date_default_timezone_set('Asia/Kolkata');

$admin = actor('admin'); $eng = actor('eng'); $acc = actor('acc'); $ba = actor('ba'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$mk = fn($n, $u, $role) => (int)(call($admin, 'admin', 'user_save', ['name' => $n, 'username' => $u, 'role' => $role, 'active' => 1, 'password' => $pw])['id'] ?? 0);
$mk('Ishan Int Engineer', 'inteng', 'engineer'); $mk('Asha Int Accounts', 'intacc', 'accounts'); $mk('Binu Int Partner', 'intba', 'ba');
$ok = true; foreach ([[$eng, 'inteng'], [$acc, 'intacc'], [$ba, 'intba']] as [$who, $u]) $ok = $ok && call($who, 'auth', 'login', ['username' => $u, 'password' => $pw])['_code'] === 200;
chk($ok, 'engineer, accounts and BA signed in');
$db = new PDO('sqlite:' . $dbPath); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC); $db->exec('PRAGMA busy_timeout=5000');
$one = fn($sql) => $db->query($sql)->fetchColumn();
$eid = (int)$one("SELECT id FROM users WHERE username='inteng'");
$today = date('Y-m-d');

$db->exec("INSERT INTO customers(name,phone,district) VALUES('Intg Test Customer','9000000191','Intpuram')"); $cid = (int)$db->lastInsertId();
$db->exec("INSERT INTO projects(customer_id,title,kw,stage) VALUES($cid,'3 kW integration test',3,'Commissioned')"); $pid = (int)$db->lastInsertId();

/* ---------- some Service desk records for this customer ---------- */
$t = call($admin, 'service', 'save', ['customer_id' => $cid, 'project_id' => $pid, 'title' => 'Inverter shows grid fault', 'category' => 'Inverter error/display', 'priority' => 'High', 'assigned_to' => $eid]);
$tid = (int)($t['id'] ?? 0); $tno = (string)($t['no'] ?? '');
chk($t['_code'] === 200 && $tid && preg_match('/^SRV-\d{4}$/', $tno), 'a ticket is logged');
$j = call($admin, 'service', 'job_save', ['ticket_id' => $tid, 'type' => 'Repair / complaint', 'date' => $today, 'assigned_to' => $eid]); $jid = (int)($j['id'] ?? 0);
chk($j['_code'] === 200 && $jid, 'a visit for today is given to the engineer');
$serial = 'INTG-SER-' . getmypid();
$cl = call($admin, 'service', 'claim_save', ['customer_id' => $cid, 'ticket_id' => $tid, 'item' => 'Other', 'make' => 'Testmake', 'serial' => $serial, 'fault' => 'Display dead']); $clid = (int)($cl['id'] ?? 0);
chk($cl['_code'] === 200 && $clid, 'a warranty claim is raised');
$am = call($admin, 'service', 'amc_save', ['customer_id' => $cid, 'project_id' => $pid, 'start' => date('Y-m-d', strtotime('-6 months +3 days')), 'end' => date('Y-m-d', strtotime('+6 months')), 'interval_months' => 6, 'price' => 1234]);
$amid = (int)($am['id'] ?? 0);
chk($am['_code'] === 200 && $amid, 'an AMC contract is added (next visit within the week)');
chk(call($eng, 'service', 'gen_save', ['customer_id' => $cid, 'date' => date('Y-m-d', strtotime('-10 days')), 'kwh' => 1000])['_code'] === 200
  && call($eng, 'service', 'gen_save', ['customer_id' => $cid, 'date' => $today, 'kwh' => 1050])['_code'] === 200, 'two meter readings are added');

/* ---------- accounts staff bill and take payments (finance read + Accounts edit), engineer cannot ---------- */
chk(call($eng, 'service', 'bill_save', ['customer_id' => $cid, 'lines' => [['item' => 'Visit', 'qty' => 1, 'rate' => 500, 'gst' => 18]]])['_code'] === 403, 'engineer (no finance) cannot bill');
$b = call($acc, 'service', 'bill_save', ['customer_id' => $cid, 'kind' => 'service', 'lines' => [['item' => 'Inverter repair visit', 'qty' => 1, 'rate' => 1000, 'gst' => 18]]]); $bid = (int)($b['id'] ?? 0);
chk($b['_code'] === 200 && $bid && (float)$b['total'] === 1180.0 && preg_match('#/SRV/#', (string)$b['no']), 'accounts writes a service bill');
$p = call($acc, 'service', 'pay_save', ['bill_id' => $bid, 'amount' => 500, 'mode' => 'Cash']);
chk($p['_code'] === 200 && $p['bill_status'] === 'Part paid' && preg_match('#/SRR/#', (string)$p['receipt_no']), 'accounts takes a payment (receipt number)');
chk(!empty(call($acc, 'service', 'bill_list')['can_write']) && empty(call($acc, 'service', 'bill_list')['can_manage']), 'the bills list says accounts may write (not cancel / delete)');
chk(call($acc, 'service', 'pay_delete', ['id' => $p['id'] ?? 0])['_code'] === 403, 'accounts cannot delete a payment (managers only)');

/* a photo on the job and a WhatsApp row, to see them go to the Recycle bin and come back */
$up = dirname($dbPath) . '/uploads'; if (!is_dir($up)) mkdir($up, 0750, true);
$fn = 'svcint_' . getmypid() . '.jpg'; file_put_contents("$up/$fn", 'made-up photo');
$db->exec("INSERT INTO service_files(job_id,slot,name,path,size,user) VALUES($jid,'before','before.jpg','$fn',13,'Test')"); $sfid = (int)$db->lastInsertId();
$db->exec("INSERT INTO wa_queue(customer_id,phone,event,status,ticket_id) VALUES($cid,'919000000191','ticket_logged','skipped',$tid)");

/* ---------- customer profile › Service tab: one request ---------- */
$s = call($admin, 'service', 'customer_summary', null, "&customer_id=$cid");
$keys = ['customer', 'summary', 'tickets', 'jobs', 'contracts', 'claims', 'bills', 'readings', 'can_write', 'fin', 'bill_write'];
chk($s['_code'] === 200 && !array_diff($keys, array_keys($s)), 'customer_summary has every part');
chk(($s['summary']['open_tickets'] ?? -1) === 1 && count($s['tickets']) === 1 && $s['tickets'][0]['no'] === $tno && count($s['jobs']) === 1 && $s['jobs'][0]['id'] === $jid, 'summary: one open ticket with its visit');
chk(($s['summary']['amc']['status'] ?? '') === 'Active' && ($s['summary']['amc']['next_visit'] ?? '') !== '' && count($s['contracts']) === 1 && isset($s['contracts'][0]['price']), 'summary: the AMC contract with its next visit (price for finance)');
chk(count($s['claims']) === 1 && $s['claims'][0]['serial'] === $serial && count($s['bills']) === 1 && (float)$s['bills'][0]['balance'] === 680.0, 'claims and bills (with the balance)');
chk(count($s['readings']) === 2 && (float)($s['summary']['gen']['avg'] ?? 0) === 5.0 && in_array($s['summary']['warranty'], ['in', 'out', 'unknown'], true), 'readings: 50 units over 10 days = 5 a day; a warranty state');
$se = call($eng, 'service', 'customer_summary', null, "&customer_id=$cid");
chk($se['_code'] === 200 && $se['bills'] === null && empty($se['fin']) && !isset($se['contracts'][0]['price']) && !empty($se['can_write']), 'engineer: no bills, no prices; may write');
$sa = call($acc, 'service', 'customer_summary', null, "&customer_id=$cid");
chk($sa['_code'] === 200 && is_array($sa['bills']) && empty($sa['can_write']) && !empty($sa['bill_write']), 'accounts: bills, read-only desk, may bill');
chk(in_array(call($ba, 'service', 'customer_summary', null, "&customer_id=$cid")['_code'], [403, 404], true), 'a BA cannot open it (not their customer: 404)');
chk(call($admin, 'service', 'customer_summary', null, '&customer_id=999999')['_code'] === 404, 'an unknown customer is 404');

/* ---------- the customer timeline ---------- */
$kinds = fn($tl) => array_column($tl['events'] ?? [], 'kind');
$tl = call($admin, 'profile', 'timeline', null, "&customer_id=$cid"); $k = $kinds($tl);
chk($tl['_code'] === 200 && in_array('ticket', $k) && in_array('claim', $k) && in_array('amc', $k) && in_array('svc_bill', $k), 'admin timeline: ticket, claim, AMC and bill events');
$tev = array_values(array_filter($tl['events'], fn($e) => $e['kind'] === 'ticket'));
chk($tev && str_contains($tev[0]['title'], $tno) && ($tev[0]['link'] ?? '') === "#/service/$tid", 'the ticket event names its number and opens the ticket');
$amcE = array_values(array_filter($tl['events'], fn($e) => $e['kind'] === 'amc'));
chk($amcE && str_contains($amcE[0]['detail'], '₹1,234'), 'admin sees the AMC price');
$jobE = array_values(array_filter($tl['events'], fn($e) => ($e['link'] ?? '') === "#/service/$tid/job/$jid"));
chk(count($jobE) === 1, 'the visit (on the project) links to its job card');
$te = call($eng, 'profile', 'timeline', null, "&customer_id=$cid"); $k = $kinds($te);
$svcEv = array_filter($te['events'] ?? [], fn($e) => in_array($e['kind'], ['ticket', 'ticket_done', 'claim', 'amc', 'svc_bill'], true));
chk($te['_code'] === 200 && in_array('ticket', $k) && in_array('claim', $k) && !in_array('svc_bill', $k), 'engineer timeline: ticket and claim, no bill');
chk($svcEv && !array_filter($svcEv, fn($e) => str_contains($e['title'] . $e['detail'], '₹')), 'engineer timeline: no amounts in the Service desk events');
$db->exec("UPDATE customers SET owner_id=(SELECT id FROM users WHERE username='intba') WHERE id=$cid"); /* the BA's own customer, so the timeline opens for them */
$tb = call($ba, 'profile', 'timeline', null, "&customer_id=$cid");
chk(call($ba, 'service', 'customer_summary', null, "&customer_id=$cid")['_code'] === 403, 'a BA cannot open the Service tab even for their own customer');
chk($tb['_code'] === 200 && !array_intersect($kinds($tb), ['ticket', 'ticket_done', 'claim', 'amc', 'svc_bill']) && !array_filter($tb['events'], fn($e) => str_contains((string)($e['link'] ?? ''), '#/service')), 'a BA timeline has no Service desk events or links');
$db->exec("UPDATE customers SET owner_id=NULL WHERE id=$cid");

/* ---------- dashboard ---------- */
$d = call($eng, 'dashboard', '');
chk($d['_code'] === 200 && !array_diff(['svc_open', 'svc_overdue', 'amc_due', 'my_jobs_today'], array_keys($d)), 'engineer dashboard has the Service desk figures');
chk($d['svc_open'] >= 1 && $d['my_jobs_today'] >= 1 && $d['amc_due'] >= 1, 'open tickets, my visit today and the AMC visit due are counted');
$da = call($admin, 'dashboard', '');
$adm = (int)$one("SELECT id FROM users WHERE username='boss'");
chk($da['my_jobs_today'] === (int)$one("SELECT COUNT(*) FROM services WHERE ticket_id IS NOT NULL AND assigned_to=$adm AND date='$today' AND status IN ('Scheduled','In progress')"), 'my visits today are mine only');
$db->exec("UPDATE tickets SET due_by='2000-01-01 10:00' WHERE id=$tid");
chk(call($eng, 'dashboard', '')['svc_overdue'] >= 1, 'an overdue ticket is counted');
$dd = call($ba, 'dashboard', '');
chk($dd['_code'] === 200 && !array_intersect(['svc_open', 'svc_overdue', 'amc_due', 'my_jobs_today'], array_keys($dd)), 'a BA dashboard has none of them');
chk(in_array('tickets', array_column($da['recent'] ?? [], 'entity')), 'recent activity lists ticket work (audit entity tickets)');
chk(!in_array('tickets', array_column($dd['recent'] ?? [], 'entity')), 'not for a BA');

/* ---------- calendar: today's visit, read-only ---------- */
$cal = call($eng, 'calendar', 'list', null, "&from=$today&to=$today");
$cj = array_values(array_filter($cal['svc_jobs'] ?? [], fn($x) => $x['id'] === $jid));
chk($cal['_code'] === 200 && count($cj) === 1 && $cj[0]['link'] === "#/service/$tid/job/$jid" && str_starts_with($cj[0]['title'], 'Service: Intg Test Customer — '), 'engineer calendar: the visit with its job card link');
$cb = call($ba, 'calendar', 'list', null, "&from=$today&to=$today");
chk($cb['_code'] === 403 || empty($cb['svc_jobs']), 'a BA calendar has no visits');
$db->exec("UPDATE services SET status='Done' WHERE id=$jid");
chk(!array_filter(call($eng, 'calendar', 'list', null, "&from=$today&to=$today")['svc_jobs'] ?? [], fn($x) => $x['id'] === $jid), 'a finished visit leaves the calendar');
$db->exec("UPDATE services SET status='Scheduled' WHERE id=$jid");

/* ---------- global search ---------- */
$f = call($eng, 'find', 'go', null, '&q=' . urlencode($tno));
chk($f['_code'] === 200 && in_array($tid, array_map('intval', array_column($f['tickets'] ?? [], 'id'))), 'search finds the ticket by its SRV number');
$f = call($admin, 'find', 'go', null, '&q=' . urlencode($serial));
chk(in_array($clid, array_map('intval', array_column($f['claims'] ?? [], 'id'))), 'search finds the warranty claim by its serial');
$f = call($ba, 'find', 'go', null, '&q=' . urlencode($tno));
chk(empty($f['tickets']) && empty($f['claims']), 'a BA search finds no tickets');

/* ---------- customer delete → one Recycle bin entry with the Service desk rows → restore ---------- */
$cnt = function () use ($one, $cid, $tid, $jid, $bid) { return [
  'tickets' => (int)$one("SELECT COUNT(*) FROM tickets WHERE customer_id=$cid"), 'ticket_log' => (int)$one("SELECT COUNT(*) FROM ticket_log WHERE ticket_id=$tid"),
  'services' => (int)$one("SELECT COUNT(*) FROM services WHERE id=$jid"), 'service_files' => (int)$one("SELECT COUNT(*) FROM service_files WHERE job_id=$jid"),
  'amc_contracts' => (int)$one("SELECT COUNT(*) FROM amc_contracts WHERE customer_id=$cid"), 'warranty_claims' => (int)$one("SELECT COUNT(*) FROM warranty_claims WHERE customer_id=$cid"),
  'svc_bills' => (int)$one("SELECT COUNT(*) FROM svc_bills WHERE customer_id=$cid"), 'svc_payments' => (int)$one("SELECT COUNT(*) FROM svc_payments WHERE bill_id=$bid"),
  'gen_readings' => (int)$one("SELECT COUNT(*) FROM gen_readings WHERE customer_id=$cid"), 'wa_queue' => (int)$one("SELECT COUNT(*) FROM wa_queue WHERE customer_id=$cid")]; };
$before = $cnt();
chk(!in_array(0, $before, true), 'every Service desk table has a row for the customer before the delete');
$nT = (int)$one('SELECT COUNT(*) FROM trash');
$r = call($admin, 'customers', 'delete', ['id' => $cid]);
$after = $cnt();
chk($r['_code'] === 200 && !array_filter($after) && (int)$one('SELECT COUNT(*) FROM trash') === $nT + 1, 'deleting the customer removes them all, in one Recycle bin entry');
$tr = $db->query("SELECT * FROM trash ORDER BY id DESC LIMIT 1")->fetch(); $data = json_decode($tr['data'], true);
$inBin = array_column($data['rows'], 0);
chk($tr['kind'] === 'Customer' && !array_diff(array_keys($before), $inBin), 'the bin entry holds the tickets, timeline, jobs, photos, AMC, claims, bills, payments, readings and WhatsApp rows');
chk(!is_file("$up/$fn") && in_array($fn, $data['files']), 'the job photo moved to the bin');
chk(!(int)$one("SELECT COUNT(*) FROM notifs WHERE service_id=$tid"), 'the ticket’s bell lines are gone');
$r = call($admin, 'trash', 'restore', ['id' => (int)$tr['id']]);
chk($r['_code'] === 200 && $cnt() == $before && (int)$one("SELECT COUNT(*) FROM customers WHERE id=$cid") === 1, 'restore brings the customer back with every Service desk row');
chk(is_file("$up/$fn") && $one("SELECT no FROM tickets WHERE id=$tid") === $tno, 'the photo and the ticket number come back');
chk(call($admin, 'service', 'customer_summary', null, "&customer_id=$cid")['tickets'][0]['id'] === $tid, 'the Service tab shows the ticket again');

/* a project delete leaves the customer's Service desk jobs on their ticket */
$db->exec("INSERT INTO projects(customer_id,title,kw,stage) VALUES($cid,'Second test project',2,'Customer')"); $p2 = (int)$db->lastInsertId();
$db->exec("UPDATE services SET project_id=$p2 WHERE id=$jid");
chk(call($admin, 'projects', 'delete', ['id' => $p2])['_code'] === 200 && (int)$one("SELECT COUNT(*) FROM services WHERE id=$jid") === 1, 'deleting a project keeps the ticket’s visit');

/* tidy up */
foreach (['service_files' => "job_id=$jid", 'services' => "id=$jid", 'ticket_log' => "ticket_id=$tid", 'svc_payments' => "bill_id=$bid"] as $tb => $w) $db->exec("DELETE FROM $tb WHERE $w");
foreach (['tickets', 'amc_contracts', 'warranty_claims', 'svc_bills', 'gen_readings', 'wa_queue', 'projects'] as $tb) $db->exec("DELETE FROM $tb WHERE customer_id=$cid");
$db->exec("DELETE FROM customers WHERE id=$cid"); @unlink("$up/$fn");

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
