<?php
// Service desk (Task 4): warranty claims (numbering, moves, manager back-steps, Fitted swaps the serial in the plant, duplicate serial
// refused, serial_unknown), spares (CRUD, rate needs finance, In / Adjust, stock with Used moves from a job, low alert once + re-arm),
// generation (manual readings, meter going back needs confirm, low flag = SVC.lowGen, alert once per reading), feedback (list, low
// rating alert once), BA refused everywhere, deletes to the Recycle bin. Made-up data only.
// Usage: php tests/service_more_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$dbPath = $argv[2] ?? '';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/sdkmore_' . $name . '_' . getmypid() . '.txt']; }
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
echo "Service desk — claims, spares, generation, feedback\n";
call(actor('warm'), 'auth', 'status');
if ($dbPath === '' || !is_file($dbPath)) { echo "  FAIL needs the sqlite path\n"; exit(1); }
date_default_timezone_set('Asia/Kolkata');
/* only functions and constants: the pure low-generation rule is checked directly too */
function svc_ymd($v) { $v = trim((string)$v);
  if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})/', $v, $m)) [$y, $mo, $d] = [(int)$m[1], (int)$m[2], (int)$m[3]];
  elseif (preg_match('#^(\d{1,2})[-/.](\d{1,2})[-/.](\d{4})$#', $v, $m)) [$y, $mo, $d] = [(int)$m[3], (int)$m[2], (int)$m[1]]; else return '';
  return checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : ''; }
require __DIR__ . '/../api/service_amc.php'; /* svc_days_between */
require __DIR__ . '/../api/service_more.php';

/* ---------- the pure rule: the same cases as tests/svc.test.js (SVC.lowGen) ---------- */
$rs = [['date' => '2026-10-01', 'kwh' => 1000], ['date' => '2026-11-01', 'kwh' => 1300], ['date' => '2026-11-11', 'kwh' => 1400]];
chk(svc_low_gen($rs, 5, 4, 70) == ['avg' => 10, 'expected' => 20, 'low' => true], 'svc_low_gen: last two readings, low');
chk(svc_low_gen([$rs[2], $rs[0], $rs[1]], 3, 4, 70) == ['avg' => 10, 'expected' => 12, 'low' => false], 'svc_low_gen: sorted by date first');
chk(svc_low_gen([['date' => '2026-11-01', 'kwh' => 100], ['date' => '2026-11-04', 'kwh' => 133]], 3, 4, 70) == ['avg' => 11, 'expected' => 12, 'low' => false], 'svc_low_gen: 11 vs 12 is not below 70 %');
chk(svc_low_gen([$rs[0]], 5, 4, 70) == ['avg' => null, 'expected' => 20, 'low' => false], 'svc_low_gen: one reading is not enough');
chk(svc_low_gen([['date' => '2026-11-01', 'kwh' => 100], ['date' => '2026-11-01', 'kwh' => 120]], 5, 4, 70)['avg'] === null, 'svc_low_gen: same day');
chk(svc_low_gen([['date' => '2026-11-01', 'kwh' => 500], ['date' => '2026-11-05', 'kwh' => 100]], 5, 4, 70)['avg'] === null, 'svc_low_gen: meter went back');
chk(svc_low_gen($rs, 0, 4, 70)['low'] === false && svc_low_gen([], 5, 0, 70)['expected'] == 20, 'svc_low_gen: no kWp never low; 4 units by default');
chk(svc_spare_low(2, 2) && !svc_spare_low(2.5, 2) && !svc_spare_low(0, 0) && svc_spare_low(-1, 0), 'svc_spare_low = SVC.spareLow');
chk(svc_claim_moves('Closed', true, 'Rejected') === ['Rejected'] && svc_claim_moves('Sent to maker', true) === ['Approved', 'Rejected', 'Raised'] && svc_claim_moves('Sent to maker', false) === ['Approved', 'Rejected'], 'svc_claim_moves = SVC.claimMoves');

$admin = actor('admin'); $eng = actor('eng'); $acc = actor('acc'); $am = actor('am'); $ba = actor('ba'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$db = new PDO('sqlite:' . $dbPath); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC); $db->exec('PRAGMA busy_timeout=5000');
$one = fn($sql) => $db->query($sql)->fetchColumn();
$uidOf = fn($u) => (int)$one("SELECT id FROM users WHERE username='$u'");
$mk = function ($n, $u, $role) use ($admin, $pw, $uidOf) { $id = (int)(call($admin, 'admin', 'user_save', ['name' => $n, 'username' => $u, 'role' => $role, 'active' => 1, 'password' => $pw])['id'] ?? 0); return $id ?: $uidOf($u); };
$eid = $mk('Elan More Engineer', 'moreeng', 'engineer'); $aid = $mk('Asha More Accounts', 'moreacc', 'accounts'); $mid = $mk('Mani More Manager', 'moream', 'assistant_manager'); $bid = $mk('Bala More Partner', 'moreba', 'ba');
$ok = true; foreach ([[$eng, 'moreeng'], [$acc, 'moreacc'], [$am, 'moream'], [$ba, 'moreba']] as [$who, $u]) $ok = $ok && call($who, 'auth', 'login', ['username' => $u, 'password' => $pw])['_code'] === 200;
chk($ok && $eid && $aid && $mid && $bid, 'engineer, accounts, assistant manager and BA signed in');
$adminId = $uidOf('boss');
$cols = fn($t) => array_column($db->query("PRAGMA table_info($t)")->fetchAll(), 'name');
chk(in_array('serial_unknown', $cols('warranty_claims')) && in_array('low_alerted', $cols('gen_readings')) && in_array('rating_alerted', $cols('services')), 'the Task 4 columns exist');
$trash = fn() => (int)$one('SELECT COUNT(*) FROM trash');

/* ---------- BA: refused everywhere ---------- */
$bad = [];
foreach (['claim_list', 'claim_get', 'spare_list', 'spare_moves', 'gen_list', 'gen_history', 'feedback_list', 'plant_serials'] as $a) if (($c = call($ba, 'service', $a, null, '&id=1&spare_id=1')['_code']) !== 403) $bad[] = "$a $c";
foreach (['claim_save', 'claim_status', 'claim_delete', 'spare_save', 'spare_move', 'gen_save', 'gen_delete'] as $a) if (($c = call($ba, 'service', $a, ['id' => 1, 'spare_id' => 1, 'name' => 'x'])['_code']) !== 403) $bad[] = "$a $c";
if ($bad) echo '    ' . implode(', ', $bad) . "
";
chk(!$bad, 'BA gets 403 on every claims / spares / generation / feedback action');
chk(call($eng, 'service', 'claim_save', null)['_code'] === 405, 'a write by GET is refused');

/* ---------- customers with plants ---------- */
$db->exec("INSERT INTO customers(name,phone,district) VALUES('More Test Claim','9000000091','Morepuram')"); $c1 = (int)$db->lastInsertId();
$db->exec("INSERT INTO customers(name,phone,district) VALUES('More Test Other','9000000092','Morepuram')"); $c2 = (int)$db->lastInsertId();
$plant = fn($cid, $d) => $db->prepare('INSERT INTO plant(customer_id,data,updated,updated_by) VALUES(?,?,CURRENT_TIMESTAMP,?) ON CONFLICT(customer_id) DO UPDATE SET data=excluded.data')->execute([$cid, json_encode($d), 'test']);
$plant($c1, ['capacity' => '3', 'panel_make' => 'Testsol', 'inverter_make' => 'Testinv', 'meter_serial' => 'MTRX-OLD-1', 'commissioned_on' => '2026-01-10',
  'panels' => [['make' => 'Testsol', 'wattage' => '540', 'serial' => 'PNLX-0001'], ['make' => 'Testsol', 'wattage' => '540', 'serial' => 'PNLX-0002']], 'inverters' => [['make' => 'Testinv', 'type' => 'On-grid', 'capacity' => '3', 'serial' => 'INVX-0001']]]);
$plant($c2, ['panels' => [['make' => 'Othersol', 'wattage' => '540', 'serial' => 'PNLX-9999']], 'inverters' => []]);
$pd = fn($cid) => json_decode((string)$one("SELECT data FROM plant WHERE customer_id=$cid"), true);
$t1 = (int)(call($eng, 'service', 'save', ['customer_id' => $c1, 'category' => 'Physical damage', 'title' => 'Cracked panel'])['id'] ?? 0);
chk($t1 > 0, 'a ticket to link the claim to');
$ps = call($eng, 'service', 'plant_serials', null, "&customer_id=$c1");
chk($ps['_code'] === 200 && count($ps['panels']) === 2 && $ps['inverters'][0]['serial'] === 'INVX-0001' && $ps['meter_serial'] === 'MTRX-OLD-1' && count($ps['tickets']) >= 1, 'plant_serials: panels, inverters, meter, open tickets for the picker');

/* ---------- claims: numbering, serial check ---------- */
$db->exec("DELETE FROM settings WHERE k='svc_claim_seq'");
$hiN = (int)$one("SELECT COALESCE(MAX(CAST(SUBSTR(no,5) AS INTEGER)),0) FROM warranty_claims WHERE no LIKE 'WCL-%'");
chk(call($eng, 'service', 'claim_save', ['customer_id' => $c1, 'item' => 'Panel', 'serial' => 'PNLX-0001'])['_code'] === 400, 'a claim needs the fault');
chk(call($eng, 'service', 'claim_save', ['customer_id' => $c1, 'item' => 'Toaster', 'fault' => 'x'])['_code'] === 400, 'a claim needs a known item');
chk(call($eng, 'service', 'claim_save', ['customer_id' => $c2, 'ticket_id' => $t1, 'item' => 'Panel', 'fault' => 'x'])['_code'] === 400, 'a ticket of another customer is refused');
$r = call($eng, 'service', 'claim_save', ['customer_id' => $c1, 'ticket_id' => $t1, 'item' => 'Panel', 'serial' => 'pnlx-0001', 'fault' => 'Hot spot and crack', 'maker_ref' => '']); $k1 = (int)($r['id'] ?? 0);
chk($r['_code'] === 200 && $r['no'] === sprintf('WCL-%04d', $hiN + 1) && $r['status'] === 'Raised' && $r['serial_unknown'] === 0, 'claim WCL-NNNN raised; a known serial (any case) is not flagged');
chk($one("SELECT serial FROM warranty_claims WHERE id=$k1") === 'PNLX-0001', 'the serial is kept as the plant spells it');
chk($one("SELECT make FROM warranty_claims WHERE id=$k1") === 'Testsol', 'the make comes from the plant list when left empty');
$lg = json_decode((string)$one("SELECT log FROM warranty_claims WHERE id=$k1"), true);
chk(count($lg) === 1 && $lg[0]['status'] === 'Raised' && $lg[0]['user'] === 'Elan More Engineer', 'the log starts with Raised and who');
chk((int)$one("SELECT COUNT(*) FROM ticket_log WHERE ticket_id=$t1 AND kind='claim' AND text LIKE 'Warranty claim raised%'") === 1, 'the linked ticket gets a timeline line');
$r = call($eng, 'service', 'claim_save', ['customer_id' => $c1, 'item' => 'Inverter', 'serial' => 'NOT-IN-PLANT', 'fault' => 'Dead display']); $k2 = (int)($r['id'] ?? 0);
chk($r['_code'] === 200 && $r['no'] === sprintf('WCL-%04d', $hiN + 2) && $r['serial_unknown'] === 1, 'an unknown serial is allowed but flagged serial_unknown, the next number');
$r = call($eng, 'service', 'claim_save', ['customer_id' => $c1, 'item' => 'Meter', 'serial' => 'MTRX-OLD-1', 'fault' => 'Blank']); $k3 = (int)($r['id'] ?? 0);
chk($r['_code'] === 200 && $r['serial_unknown'] === 0, 'a Meter claim is not checked against the panel / inverter lists');
chk(call($eng, 'service', 'claim_save', ['id' => $k2, 'serial' => 'INVX-0001'])['serial_unknown'] === 0, 'editing the serial to a known one clears the flag');
$l = call($eng, 'service', 'claim_list', null, '&q=invx-0001');
chk($l['_code'] === 200 && count($l['rows']) === 1 && $l['rows'][0]['id'] === $k2 && $l['rows'][0]['customer_name'] === 'More Test Claim', 'claim_list searches the serial');
chk(count(call($eng, 'service', 'claim_list', null, "&ticket_id=$t1")['rows']) === 1 && count(call($eng, 'service', 'claim_list', null, "&customer_id=$c1&item=Meter")['rows']) === 1, 'claim_list filters ticket, customer and item');

/* ---------- claims: moves ---------- */
$mv = fn($who, $id, $to, $x = []) => call($who, 'service', 'claim_status', ['id' => $id, 'status' => $to] + $x);
chk($mv($eng, $k1, 'Approved')['_code'] === 400, 'Raised → Approved is not a move');
chk($mv($eng, $k1, 'Sent to maker', ['note' => 'Couriered', 'maker_ref' => 'RMA-77'])['_code'] === 200 && $one("SELECT maker_ref FROM warranty_claims WHERE id=$k1") === 'RMA-77', 'Raised → Sent to maker (with the maker reference)');
chk($mv($eng, $k1, 'Raised')['_code'] === 403, 'the engineer cannot step back');
chk($mv($am, $k1, 'Raised')['_code'] === 200 && $mv($am, $k1, 'Sent to maker')['_code'] === 200, 'a manager steps back and forward again');
chk($mv($eng, $k1, 'Approved')['_code'] === 200 && $mv($eng, $k1, 'Replacement received')['_code'] === 200, 'Approved, Replacement received');
chk($mv($eng, $k1, 'Fitted')['_code'] === 400, 'Fitted needs the new serial');
chk($mv($eng, $k1, 'Fitted', ['new_serial' => 'PNLX-9999'])['_code'] === 400 && $pd($c1)['panels'][0]['serial'] === 'PNLX-0001', 'a new serial already in another plant is refused, nothing swapped');
chk($mv($eng, $k1, 'Fitted', ['new_serial' => 'PNLX-0002'])['_code'] === 400, 'a new serial already in this plant is refused');
$r = $mv($eng, $k1, 'Fitted', ['new_serial' => 'PNLX-NEW-1']);
$d1 = $pd($c1);
chk($r['_code'] === 200 && $r['new_serial'] === 'PNLX-NEW-1' && $d1['panels'][0]['serial'] === 'PNLX-NEW-1' && $d1['panels'][1]['serial'] === 'PNLX-0002' && $d1['panels'][0]['wattage'] === '540' && count($d1['inverters']) === 1, 'Fitted swaps the serial in the plant panels (the rest kept)');
chk((int)$one("SELECT COUNT(*) FROM audit_log WHERE action='serial_swap' AND entity_id=$c1 AND detail LIKE 'serial swap PNLX-0001→PNLX-NEW-1%'") === 1, 'the audit notes the serial swap old→new');
chk((int)$one("SELECT COUNT(*) FROM ticket_log WHERE ticket_id=$t1 AND kind='claim' AND text LIKE '%Replacement received → Fitted%PNLX-NEW-1%'") === 1, 'the ticket timeline shows the Fitted step');
chk(call($eng, 'service', 'claim_get', null, "&id=$k1")['in_plant'] === 1, 'claim_get: the new serial is in the plant');
$r = $mv($am, $k1, 'Replacement received'); chk($r['_code'] === 200 && $pd($c1)['panels'][0]['serial'] === 'PNLX-0001' && $one("SELECT new_serial FROM warranty_claims WHERE id=$k1") === '', 'a manager stepping back from Fitted puts the old serial back');
chk($mv($eng, $k1, 'Fitted', ['new_serial' => 'PNLX-NEW-1'])['_code'] === 200 && $mv($eng, $k1, 'Closed')['_code'] === 200, 'Fitted again and Closed');
chk(in_array($mv($eng, $k1, 'Fitted')['_code'], [400, 403], true), 'nothing after Closed for the engineer');
$g = call($am, 'service', 'claim_get', null, "&id=$k1");
chk($g['moves'] === ['Fitted'] && count($g['claim']['log']) === 10 && $g['claim']['log'][9]['status'] === 'Closed', 'a manager may only go back from Closed to Fitted (where it came from); every change is in the log');
/* inverter claim: rejected path; meter swap */
chk($mv($eng, $k2, 'Sent to maker')['_code'] === 200 && $mv($eng, $k2, 'Rejected', ['note' => 'Out of warranty'])['_code'] === 200 && $mv($eng, $k2, 'Replacement received')['_code'] === 400, 'Rejected cannot go to Replacement received');
chk($mv($eng, $k2, 'Closed')['_code'] === 200 && call($am, 'service', 'claim_get', null, "&id=$k2")['moves'] === ['Rejected'], 'Rejected → Closed; back only to Rejected');
foreach (['Sent to maker', 'Approved', 'Replacement received'] as $s) $mv($eng, $k3, $s);
$r = $mv($eng, $k3, 'Fitted', ['new_serial' => 'MTRX-NEW-2']);
chk($r['_code'] === 200 && $pd($c1)['meter_serial'] === 'MTRX-NEW-2', 'a Meter claim swaps the plant meter serial');
/* a hybrid system's second energy meter: picked, claimed and swapped without touching the first */
$put2 = call($am, 'plant', 'save', ['customer_id' => $c1, 'data' => ['meter2_serial' => 'MTRX-SEC-1', 'meter2_make' => 'L&T']]);
$ps = call($eng, 'service', 'plant_serials', null, "&customer_id=$c1");
chk($put2['_code'] === 200 && $ps['meter2_serial'] === 'MTRX-SEC-1' && $ps['meter2_make'] === 'L&T', 'plant_serials gives the second meter too');
$k4 = (int)(call($eng, 'service', 'claim_save', ['customer_id' => $c1, 'item' => 'Meter', 'serial' => 'MTRX-SEC-1', 'fault' => 'No display'])['id'] ?? 0);
foreach (['Sent to maker', 'Approved', 'Replacement received'] as $s) $mv($eng, $k4, $s);
$r = $mv($eng, $k4, 'Fitted', ['new_serial' => 'MTRX-SEC-2']);
chk($r['_code'] === 200 && $pd($c1)['meter2_serial'] === 'MTRX-SEC-2' && $pd($c1)['meter_serial'] === 'MTRX-NEW-2', 'a claim on the second meter swaps only that serial');
call($am, 'service', 'claim_delete', ['id' => $k4]); call($am, 'plant', 'save', ['customer_id' => $c1, 'data' => ['meter2_serial' => '', 'meter2_make' => '']]);
chk(call($eng, 'service', 'claim_delete', ['id' => $k3])['_code'] === 403, 'the engineer cannot delete a claim');
$n = $trash();
chk(call($am, 'service', 'claim_delete', ['id' => $k3])['_code'] === 200 && !$one("SELECT 1 FROM warranty_claims WHERE id=$k3") && $trash() === $n + 1, 'a manager deletes a claim to the Recycle bin');

/* ---------- spares ---------- */
chk(call($eng, 'service', 'spare_save', ['name' => ''])['_code'] === 400, 'a spare needs a name');
$r = call($eng, 'service', 'spare_save', ['name' => 'More Test Fuse 10A', 'unit' => 'Nos', 'min_qty' => 3, 'rate' => 99, 'opening' => 5]); $s1 = (int)($r['id'] ?? 0);
chk($r['_code'] === 200 && $r['stock'] == 5 && (float)$one("SELECT rate FROM spares WHERE id=$s1") == 0.0, 'the engineer adds a spare with opening stock; the rate is stripped without finance');
chk(call($eng, 'service', 'spare_save', ['name' => 'more test FUSE 10a'])['_code'] === 400, 'spare names are unique, any case');
chk(call($acc, 'service', 'spare_save', ['id' => $s1, 'rate' => 120])['_code'] === 403, 'accounts (service read only) cannot change a spare');
chk(call($admin, 'service', 'spare_save', ['id' => $s1, 'rate' => 120])['_code'] === 200 && (float)$one("SELECT rate FROM spares WHERE id=$s1") == 120.0, 'admin (finance) sets the rate');
call($eng, 'service', 'spare_save', ['id' => $s1, 'rate' => 1]);
chk((float)$one("SELECT rate FROM spares WHERE id=$s1") == 120.0, 'the engineer’s rate is ignored on edit');
$le = call($eng, 'service', 'spare_list'); $la = call($acc, 'service', 'spare_list');
$fe = array_values(array_filter($le['rows'], fn($x) => $x['id'] === $s1))[0] ?? []; $fa = array_values(array_filter($la['rows'], fn($x) => $x['id'] === $s1))[0] ?? [];
chk($fe && !array_key_exists('rate', $fe) && $fe['stock'] == 5 && $fe['low'] === 0 && ($fa['rate'] ?? null) == 120.0, 'spare_list: stock, low flag; the rate only with finance');
chk(call($eng, 'service', 'spare_move', ['spare_id' => $s1, 'kind' => 'In', 'qty' => -2])['_code'] === 400 && call($eng, 'service', 'spare_move', ['spare_id' => $s1, 'kind' => 'Adjust', 'qty' => -1])['_code'] === 400
  && call($eng, 'service', 'spare_move', ['spare_id' => $s1, 'kind' => 'Used', 'qty' => 1])['_code'] === 400, 'In must be positive; Adjust needs a note; Used is only from jobs');
chk(call($eng, 'service', 'spare_move', ['spare_id' => $s1, 'kind' => 'In', 'qty' => 4, 'note' => 'Bill 12'])['stock'] == 9 && call($eng, 'service', 'spare_move', ['spare_id' => $s1, 'kind' => 'Adjust', 'qty' => -2, 'note' => 'Counted'])['stock'] == 7, 'In and Adjust change the stock');
/* Used from a job */
$jr = call($eng, 'service', 'job_save', ['ticket_id' => $t1, 'type' => 'Repair / complaint', 'date' => date('Y-m-d'), 'assigned_to' => $eid]); $j1 = (int)($jr['id'] ?? 0);
$u1 = call($eng, 'service', 'spare_use', ['job_id' => $j1, 'spare_id' => $s1, 'qty' => 4]);
chk($u1['_code'] === 200 && $u1['stock'] == 3, 'Used on a job takes stock off (7 − 4 = 3)');
$h = call($eng, 'service', 'spare_moves', null, "&spare_id=$s1");
chk($h['_code'] === 200 && count($h['rows']) === 4 && $h['rows'][0]['kind'] === 'Used' && $h['rows'][0]['ticket_id'] === $t1 && $h['rows'][0]['customer_name'] === 'More Test Claim' && $h['rows'][0]['balance'] == 3 && $h['rows'][3]['balance'] == 5, 'history: newest first with the job’s ticket and the running balance');
$mgN = (int)$one("SELECT COUNT(*) FROM users WHERE active=1 AND COALESCE(deleted,0)=0 AND role IN ('admin','assistant_manager')");
$lowN = fn() => (int)$one("SELECT COUNT(*) FROM notifs WHERE kind='spare_low' AND text LIKE '%More Test Fuse 10A%'");
call($admin, 'service', 'alerts_run', []); call($admin, 'service', 'alerts_run', []); call($eng, 'service', 'spare_list');
chk($lowN() === $mgN && (int)$one("SELECT low_alerted FROM spares WHERE id=$s1") === 1, 'stock at the minimum: one spare_low alert per manager, once');
call($eng, 'service', 'spare_move', ['spare_id' => $s1, 'kind' => 'Adjust', 'qty' => -1, 'note' => 'Broken']); call($admin, 'service', 'alerts_run', []);
chk($lowN() === $mgN, 'still low: no second alert');
call($eng, 'service', 'spare_unuse', ['job_id' => $j1, 'id' => (int)$u1['id']]);
chk((int)$one("SELECT low_alerted FROM spares WHERE id=$s1") === 0 && (float)$one("SELECT SUM(qty) FROM spare_moves WHERE spare_id=$s1") == 6.0, 'taking the Used line off brings the stock back above the minimum and re-arms the alert');
call($eng, 'service', 'spare_use', ['job_id' => $j1, 'spare_id' => $s1, 'qty' => 3]); call($admin, 'service', 'alerts_run', []);
chk($lowN() === 2 * $mgN, 'low again: alerted again');
$r = call($eng, 'service', 'spare_save', ['name' => 'More Test Hidden Part', 'hidden' => 1]); $s2 = (int)($r['id'] ?? 0);
chk(!array_filter(call($eng, 'service', 'spare_list')['rows'], fn($x) => $x['id'] === $s2) && array_filter(call($eng, 'service', 'spare_list', null, '&all=1')['rows'], fn($x) => $x['id'] === $s2), 'hidden spares only with all=1');

/* ---------- generation ---------- */
$db->exec("UPDATE customers SET plant_kw=5 WHERE id=$c1");
$day = fn($n) => date('Y-m-d', strtotime(date('Y-m-d') . " 12:00 $n days"));
chk(call($eng, 'service', 'gen_save', ['customer_id' => $c1, 'date' => $day(+2), 'kwh' => 10])['_code'] === 400, 'no reading in the future');
chk(call($eng, 'service', 'gen_save', ['customer_id' => $c1, 'date' => $day(-20), 'kwh' => 'abc'])['_code'] === 400, 'kWh must be a number');
chk(call($eng, 'service', 'gen_save', ['customer_id' => $c1, 'date' => $day(-20), 'kwh' => 1000])['ok'] === true, 'a manual reading');
chk(call($eng, 'service', 'gen_save', ['customer_id' => $c1, 'date' => $day(-20), 'kwh' => 1001])['_code'] === 400, 'one reading a day');
$r = call($eng, 'service', 'gen_save', ['customer_id' => $c1, 'date' => $day(-10), 'kwh' => 900]);
chk($r['_code'] === 200 && ($r['need_confirm'] ?? 0) === 1 && (int)$one("SELECT COUNT(*) FROM gen_readings WHERE customer_id=$c1") === 1, 'a meter going backwards is refused until confirmed');
$r = call($eng, 'service', 'gen_save', ['customer_id' => $c1, 'date' => $day(-10), 'kwh' => 1100]); /* 100 units in 10 days = 10/day vs 20 expected */
chk($r['ok'] === true && $r['row']['avg'] == 10 && $r['row']['expected'] == 20 && $r['row']['low'] === 1 && $r['row']['kwp'] == 5, 'avg 10 units/day vs 5 kWp × 4 = 20 expected: low (same as SVC.lowGen)');
$genN = fn() => (int)$one("SELECT COUNT(*) FROM notifs WHERE kind='gen_low' AND customer_id=$c1");
call($admin, 'service', 'alerts_run', []); call($admin, 'service', 'alerts_run', []);
chk($genN() === $mgN, 'low generation: one gen_low alert per manager, once for this reading');
$l = call($eng, 'service', 'gen_list', null, '&low=1');
$row = array_values(array_filter($l['rows'], fn($x) => $x['customer_id'] === $c1))[0] ?? null;
chk($l['_code'] === 200 && $row && $row['low'] === 1 && $row['last_kwh'] == 1100 && $row['prev_kwh'] == 1000 && $row['low_ticket'] === null, 'gen_list low=1: the customer with last / previous readings');
$r = call($eng, 'service', 'gen_save', ['customer_id' => $c1, 'date' => $day(-5), 'kwh' => 1105, 'confirm' => 0]);
call($admin, 'service', 'alerts_run', []);
chk($genN() === 2 * $mgN, 'a new low reading alerts again (once per reading)');
$r = call($eng, 'service', 'gen_save', ['customer_id' => $c1, 'date' => $day(-15), 'kwh' => 1200]);
chk(($r['need_confirm'] ?? 0) === 1, 'a reading more than a later one also needs confirm');
$r = call($eng, 'service', 'gen_save', ['customer_id' => $c1, 'date' => $day(-15), 'kwh' => 1200, 'confirm' => 1]);
chk($r['ok'] === true, 'confirmed (meter replaced): saved');
$h = call($eng, 'service', 'gen_history', null, "&customer_id=$c1");
chk($h['_code'] === 200 && count($h['rows']) === 4 && $h['rows'][0]['date'] === $day(-5) && $h['rows'][0]['per_day'] == 1 && $h['summary']['low'] === 1, 'gen_history: newest first with units/day since the one before');
/* a Low generation ticket marks it */
$tg = (int)(call($eng, 'service', 'save', ['customer_id' => $c1, 'category' => 'Low generation', 'title' => 'Low generation — avg 1 units/day vs 20 expected', 'source' => 'Visit'])['id'] ?? 0);
$row = array_values(array_filter(call($eng, 'service', 'gen_list')['rows'], fn($x) => $x['customer_id'] === $c1))[0] ?? null;
chk($tg && $row && $row['low_ticket'] === $tg, 'gen_list shows the open Low generation ticket');
chk(call($eng, 'service', 'gen_delete', ['id' => (int)$h['rows'][0]['id']])['_code'] === 403, 'the engineer cannot delete a reading');
$n = $trash();
chk(call($admin, 'service', 'gen_delete', ['id' => (int)$h['rows'][0]['id']])['_code'] === 200 && $trash() === $n + 1 && (int)$one("SELECT COUNT(*) FROM gen_readings WHERE customer_id=$c1") === 3, 'a manager deletes a reading to the Recycle bin');
/* a commissioned plant with no readings is listed */
$row2 = array_values(array_filter(call($eng, 'service', 'gen_list')['rows'], fn($x) => $x['customer_id'] === $c2))[0] ?? null;
$db->exec("INSERT INTO customers(name,phone) VALUES('More Test Commissioned','9000000093')"); $c3 = (int)$db->lastInsertId(); $db->exec("INSERT INTO projects(customer_id,title,kw,stage) VALUES($c3,'2 kW',2,'Commissioned')");
$row3 = array_values(array_filter(call($eng, 'service', 'gen_list')['rows'], fn($x) => $x['customer_id'] === $c3))[0] ?? null;
chk($row2 === null && $row3 && $row3['readings'] === 0 && $row3['kwp'] == 2 && $row3['avg'] === null && $row3['low'] === 0, 'a commissioned plant without readings is listed (kWp from the project); others are not');

/* ---------- feedback ---------- */
$fin = fn($who, $jid, $x) => call($who, 'service', 'job_finish', ['id' => $jid, 'checklist' => [['item' => 'Panels cleaned', 'state' => 'OK']], 'work_done' => 'Replaced fuse', 'no_sign_reason' => 'Customer not at home'] + $x);
$r = $fin($eng, $j1, ['rating' => 2, 'feedback' => 'Came late']);
$ratN = fn() => (int)$one("SELECT COUNT(*) FROM notifs WHERE kind='svc_rating' AND service_id=$t1");
chk($r['_code'] === 200 && $ratN() === $mgN, 'a job finished with 2 stars: every manager hears (svc_rating, the ticket id)');
call($eng, 'service', 'job_update', ['id' => $j1, 'rating' => 1]);
chk($ratN() === $mgN, 'changing it to 1 star: no second alert');
call($eng, 'service', 'job_update', ['id' => $j1, 'rating' => 4]); call($eng, 'service', 'job_update', ['id' => $j1, 'rating' => 2]);
chk($ratN() === 2 * $mgN, 'up to 4 and down to 2 again: alerted again (re-armed)');
$j2 = (int)(call($eng, 'service', 'job_save', ['ticket_id' => $tg, 'type' => 'Repair / complaint', 'date' => date('Y-m-d'), 'assigned_to' => $eid])['id'] ?? 0);
$fin($eng, $j2, ['rating' => 5, 'feedback' => 'Very good']);
chk((int)$one("SELECT COUNT(*) FROM notifs WHERE kind='svc_rating' AND service_id=$tg") === 0, 'a 5 star job does not alert');
$f = call($eng, 'service', 'feedback_list', null, '&q=More+Test+Claim');
chk($f['_code'] === 200 && $f['count'] === 2 && $f['avg'] == 3.5 && $f['low'] === 1 && (int)$f['by_stars']['5'] === 1 && (int)$f['by_stars']['2'] === 1, 'feedback_list: count, average, low, by stars');
chk(($f['rows'][0]['low'] ?? null) !== null && count(array_filter($f['rows'], fn($x) => $x['low'] === 1 && $x['rating'] === 2 && $x['feedback'] === 'Came late')) === 1, 'the low rating row is flagged');
chk(count(call($eng, 'service', 'feedback_list', null, '&q=More+Test+Claim&rating=2')['rows']) === 1, 'rating ≤ N filter');
chk(count(call($eng, 'service', 'feedback_list', null, '&q=More+Test+Claim&from=' . $day(+1))['rows']) === 0 && count(call($eng, 'service', 'feedback_list', null, '&q=More+Test+Claim&from=' . date('Y-m-d') . '&to=' . date('Y-m-d'))['rows']) === 2, 'from / to filter on the done date');

echo "  $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
