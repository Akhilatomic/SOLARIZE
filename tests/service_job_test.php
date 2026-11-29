<?php
// Service desk (Task 2): jobs on a ticket — create / assign / start / update / finish, report numbers, meter reading, charge (finance),
// photos (slots, signature keeps the latest), spares used, delete to the Recycle bin, BA refused, and the old AMC visit log still working.
// Usage: php tests/service_job_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$dbPath = $argv[2] ?? '';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/sdjjar_' . $name . '_' . getmypid() . '.txt']; }
function call($who, $m, $a, $body = null, $qs = '', $raw = false) {
  global $base;
  $ch = curl_init("$base/api.php?m=$m&a=$a$qs"); $h = ['X-Solarize: 1'];
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $who['jar'], CURLOPT_COOKIEFILE => $who['jar']]);
  if ($body !== null) { curl_setopt($ch, CURLOPT_POST, true); if ($raw) curl_setopt($ch, CURLOPT_POSTFIELDS, $body); else { $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); } }
  curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
  $txt = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $type = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE); curl_close($ch);
  $j = json_decode((string)$txt, true); if (!is_array($j)) $j = ['_text' => $txt];
  $j['_code'] = $code; $j['_type'] = $type; return $j;
}
echo "Service desk jobs\n";
call(actor('warm'), 'auth', 'status');
if ($dbPath === '' || !is_file($dbPath)) { echo "  FAIL needs the sqlite path\n"; exit(1); }
date_default_timezone_set('Asia/Kolkata');
$admin = actor('admin'); $eng = actor('eng'); $sal = actor('sal'); $ba = actor('ba'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$mk = function ($n, $u, $role) use ($admin, $pw) { $r = call($admin, 'admin', 'user_save', ['name' => $n, 'username' => $u, 'role' => $role, 'active' => 1, 'password' => $pw]); return (int)($r['id'] ?? 0); };
$db = new PDO('sqlite:' . $dbPath); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC); $db->exec('PRAGMA busy_timeout=5000');
$one = fn($sql) => $db->query($sql)->fetchColumn();
$uidOf = fn($u) => (int)$one("SELECT id FROM users WHERE username='$u'");
$eid = $mk('Jo Engineer', 'sdjeng', 'engineer') ?: $uidOf('sdjeng'); $sid = $mk('Jai Seller', 'sdjsal', 'sales') ?: $uidOf('sdjsal'); $bid = $mk('Jin Partner', 'sdjba', 'ba') ?: $uidOf('sdjba');
$ok = true; foreach ([[$eng, 'sdjeng'], [$sal, 'sdjsal'], [$ba, 'sdjba']] as [$who, $u]) $ok = $ok && call($who, 'auth', 'login', ['username' => $u, 'password' => $pw])['_code'] === 200;
chk($ok && $eid && $sid && $bid, 'engineer, sales and BA signed in');

$db->exec("INSERT INTO customers(name,phone,district,address,lat,lng) VALUES('Job Test Customer','9000000072','Testnagar','1 Test Road','10.1','76.2')"); $cid = (int)$db->lastInsertId();
$db->exec("INSERT INTO projects(customer_id,title,kw,stage) VALUES($cid,'4 kW job test',4,'Commissioned')"); $pid = (int)$db->lastInsertId();
$db->exec("DELETE FROM settings WHERE k IN ('svc_job_seq','svc_settings')"); $db->exec("UPDATE services SET report_no='' WHERE report_no LIKE 'JOB-%'");
$db->exec("INSERT INTO spares(name,unit) VALUES('Test MC4 pair','Nos')"); $spare = (int)$db->lastInsertId();
$db->exec("INSERT INTO spare_moves(spare_id,qty,kind,note,user) VALUES($spare,5,'In','opening','test')");
$db->exec("INSERT INTO spares(name,unit) VALUES('Test fuse','Nos')"); $spare2 = (int)$db->lastInsertId();
$stock = fn($s) => (float)$one("SELECT COALESCE(SUM(qty),0) FROM spare_moves WHERE spare_id=$s");

$t1 = (int)(call($sal, 'service', 'save', ['customer_id' => $cid, 'project_id' => $pid, 'category' => 'No generation', 'title' => 'Job test one'])['id'] ?? 0);
chk($t1 && $one("SELECT status FROM tickets WHERE id=$t1") === 'Open', 'a ticket to work on (Open)');

/* access */
chk(call($ba, 'service', 'job_save', ['ticket_id' => $t1, 'type' => 'Inspection'])['_code'] === 403 && call($ba, 'service', 'jobs_list')['_code'] === 403, 'BA: no jobs (save, list)');
chk(call($sal, 'service', 'job_save', ['ticket_id' => 999999])['_code'] === 404, 'a job on an unknown ticket refused');
chk(call($sal, 'service', 'job_save', ['ticket_id' => $t1, 'assigned_to' => $bid])['_code'] === 400, 'a BA cannot be given a visit');

/* create: ticket follows, bell alert */
$r = call($sal, 'service', 'job_save', ['ticket_id' => $t1, 'type' => 'Repair / complaint', 'date' => date('Y-m-d'), 'assigned_to' => $eid, 'notes' => 'Bring a clamp meter']); $j1 = (int)($r['id'] ?? 0);
$tk = $db->query("SELECT * FROM tickets WHERE id=$t1")->fetch();
chk($r['_code'] === 200 && $r['status'] === 'Scheduled' && $r['ticket_status'] === 'Visit scheduled' && (int)$tk['assigned_to'] === $eid && $tk['visit_date'] === date('Y-m-d'), 'a visit with a date and technician: ticket given to them and Visit scheduled');
$sv = $db->query("SELECT * FROM services WHERE id=$j1")->fetch();
chk((int)$sv['customer_id'] === $cid && (int)$sv['project_id'] === $pid && (int)$sv['ticket_id'] === $t1 && $sv['technician'] === 'Jo Engineer', 'the job keeps customer, project, ticket and the technician name');
chk((int)$one("SELECT COUNT(*) FROM notifs WHERE kind='svc_assign' AND user_id=$eid AND service_id=$t1 AND text LIKE 'Service visit for you%'") === 1, 'the technician gets a svc_assign bell alert with the ticket id');
chk((int)$one("SELECT COUNT(*) FROM ticket_log WHERE ticket_id=$t1 AND kind='job'") >= 1, 'the visit is on the ticket timeline');
chk(call($sal, 'service', 'job_save', ['id' => $j1, 'status' => 'Done'])['_code'] === 400, 'job_save cannot mark a job done (Finish does)');

/* list */
$l = call($eng, 'service', 'jobs_list');
chk($l['_code'] === 200 && count($l['rows']) === 1 && (int)$l['rows'][0]['id'] === $j1 && $l['rows'][0]['ticket_no'] !== '' && $l['rows'][0]['customer_name'] === 'Job Test Customer' && !array_key_exists('charge', $l['rows'][0]), 'My jobs: my visit with ticket and customer, no charge without finance');
chk(call($eng, 'service', 'jobs_list', null, "&assigned_to=$sid")['_code'] === 403 && call($admin, 'service', 'jobs_list', null, "&assigned_to=$eid")['_code'] === 200 && count(call($admin, 'service', 'jobs_list', null, '&assigned_to=all')['rows']) >= 1, 'someone else’s jobs: managers only');
chk(count(call($sal, 'service', 'jobs_list')['rows']) === 0, 'sales has no jobs of their own');

/* get */
$g = call($eng, 'service', 'job_get', null, "&id=$j1");
chk($g['_code'] === 200 && $g['job']['status'] === 'Scheduled' && $g['ticket']['id'] === $t1 && $g['customer']['lat'] === '10.1' && count($g['checklist']) >= 8 && in_array('AMC visit', $g['types']), 'job card: job, ticket, customer with location, checklist template, types');
chk(!array_key_exists('charge', $g['job']) && (int)$g['fin'] === 0 && count(array_filter($g['spares'], fn($s) => $s['id'] === $spare && $s['stock'] == 5)) === 1, 'engineer: no charge; spares with stock for the picker');
chk(call($ba, 'service', 'job_get', null, "&id=$j1")['_code'] === 403, 'BA cannot open the job card');

/* start */
$r = call($eng, 'service', 'job_start', ['id' => $j1]);
chk($r['_code'] === 200 && $r['status'] === 'In progress' && $r['ticket_status'] === 'In progress' && $one("SELECT started_at FROM services WHERE id=$j1") !== null, 'Start job: started_at, job and ticket In progress');

/* update */
$r = call($eng, 'service', 'job_update', ['id' => $j1, 'checklist' => [['item' => 'Panels cleaned', 'state' => 'OK', 'note' => ''], ['item' => 'Inverter', 'state' => 'Bogus', 'note' => 'E-21']], 'readings' => ['gen_kwh' => '12,345.5', 'inverter_error' => 'E-21', 'junk' => 'x'], 'work_done' => 'Reset the inverter', 'rating' => 4, 'sign_name' => 'Mr Test']);
$sv = $db->query("SELECT * FROM services WHERE id=$j1")->fetch(); $ck = json_decode($sv['checklist'], true); $rd = json_decode($sv['readings'], true);
chk($r['_code'] === 200 && $ck[0]['state'] === 'OK' && $ck[1]['state'] === '' && $rd['gen_kwh'] === '12345.5' && !isset($rd['junk']) && (int)$sv['rating'] === 4 && $sv['sign_name'] === 'Mr Test', 'partial save: checklist (unknown state blank), readings cleaned, rating, signer');
chk(call($eng, 'service', 'job_update', ['id' => $j1, 'readings' => ['gen_kwh' => 'lots']])['_code'] === 400 && call($eng, 'service', 'job_update', ['id' => $j1, 'rating' => 9])['_code'] === 400, 'bad meter reading and bad rating refused');
chk(call($eng, 'service', 'job_update', ['id' => $j1, 'charge' => 500])['_code'] === 403 && (float)$one("SELECT charge FROM services WHERE id=$j1") === 0.0, 'engineer cannot set the charge');
chk(call($admin, 'service', 'job_update', ['id' => $j1, 'charge' => 750])['_code'] === 200 && (float)call($admin, 'service', 'job_get', null, "&id=$j1")['job']['charge'] === 750.0, 'admin (finance) sets the charge and sees it');
chk(!array_key_exists('charge', call($eng, 'service', 'job_get', null, "&id=$j1")['job']) && !array_key_exists('charge', call($eng, 'service', 'get', null, "&id=$t1")['jobs'][0]), 'the charge stays hidden from the engineer (job card and ticket)');
chk(call($eng, 'service', 'job_update', ['id' => $j1, 'charge' => 750, 'work_done' => 'Reset the inverter'])['_code'] === 200, 'sending the same charge back unchanged is fine');

/* photos */
$png = sys_get_temp_dir() . '/sdj_' . getmypid() . '.png'; $txt = sys_get_temp_dir() . '/sdj_' . getmypid() . '.txt';
file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
file_put_contents($txt, "just some words, not a picture\n");
$up = fn($who, $j, $slot, $f = null) => call($who, 'service', 'upload', ['job_id' => $j, 'slot' => $slot, 'file' => new CURLFile($f ?: $png, 'image/png', $slot . '.png')], '', true);
$r = $up($eng, $j1, 'before'); $f1 = (int)($r['id'] ?? 0);
chk($r['_code'] === 200 && $f1 && $up($eng, $j1, 'after')['_code'] === 200, 'before and after photos uploaded');
chk($up($eng, $j1, 'roof')['_code'] === 400, 'an unknown slot is refused');
chk($up($eng, $j1, 'other', $txt)['_code'] === 400, 'a file that is not an image is refused');
chk($up($ba, $j1, 'other')['_code'] === 403, 'BA cannot upload');
$n = (int)$one('SELECT COUNT(*) FROM trash');
$s1 = (int)($up($eng, $j1, 'sign')['id'] ?? 0); $s2 = (int)($up($eng, $j1, 'sign')['id'] ?? 0);
chk($s1 && $s2 && (int)$one("SELECT COUNT(*) FROM service_files WHERE job_id=$j1 AND slot='sign'") === 1 && (int)$one("SELECT id FROM service_files WHERE job_id=$j1 AND slot='sign'") === $s2 && (int)$one('SELECT COUNT(*) FROM trash') === $n + 1, 'a new signature replaces the old one (old one to the Recycle bin)');
$img = call($eng, 'service', 'img', null, "&id=$f1");
chk($img['_code'] === 200 && str_starts_with($img['_type'], 'image/png'), 'photo served as an image');
chk(call($ba, 'service', 'img', null, "&id=$f1")['_code'] === 403 && call($eng, 'service', 'img', null, '&id=999999')['_code'] === 404, 'img: BA refused, unknown 404');
$fx = (int)($up($eng, $j1, 'other')['id'] ?? 0); $n = (int)$one('SELECT COUNT(*) FROM trash');
chk(call($eng, 'service', 'file_del', ['id' => $fx])['_code'] === 200 && !$one("SELECT 1 FROM service_files WHERE id=$fx") && (int)$one('SELECT COUNT(*) FROM trash') === $n + 1, 'deleting a photo sends it to the Recycle bin');
chk(count(call($eng, 'service', 'job_get', null, "&id=$j1")['files']) === 3, 'three photos on the job card');

/* spares */
$r = call($eng, 'service', 'spare_use', ['job_id' => $j1, 'spare_id' => $spare, 'qty' => 2]); $m1 = (int)($r['id'] ?? 0);
chk($r['_code'] === 200 && (float)$r['stock'] === 3.0 && $stock($spare) === 3.0 && $one("SELECT kind FROM spare_moves WHERE id=$m1") === 'Used' && (float)$one("SELECT qty FROM spare_moves WHERE id=$m1") === -2.0, 'spare used: a Used move, stock 5 → 3');
$r = call($eng, 'service', 'spare_use', ['job_id' => $j1, 'spare_id' => $spare2, 'qty' => 1]); $m2 = (int)($r['id'] ?? 0);
chk($r['_code'] === 200 && (int)$r['short'] === 1 && (float)$r['stock'] === -1.0, 'using a spare with no stock is allowed and reported short');
chk(call($eng, 'service', 'spare_use', ['job_id' => $j1, 'spare_id' => $spare, 'qty' => 0])['_code'] === 400 && call($eng, 'service', 'spare_use', ['job_id' => $j1, 'spare_id' => 999999, 'qty' => 1])['_code'] === 400, 'zero quantity or unknown spare refused');
chk(call($eng, 'service', 'spare_unuse', ['job_id' => $j1, 'id' => $m2])['_code'] === 200 && $stock($spare2) === 0.0, 'taking a spare off the job puts the stock back');
$u = call($eng, 'service', 'job_get', null, "&id=$j1")['spares_used'];
chk(count($u) === 1 && $u[0]['name'] === 'Test MC4 pair' && (float)$u[0]['qty'] === 2.0, 'job card lists the spares used');

/* finish */
$t2 = (int)(call($sal, 'service', 'save', ['customer_id' => $cid, 'title' => 'Job test two', 'assigned_to' => $eid])['id'] ?? 0);
$j2 = (int)(call($sal, 'service', 'job_save', ['ticket_id' => $t2, 'type' => 'Inspection', 'assigned_to' => $eid])['id'] ?? 0);
$r = call($eng, 'service', 'job_finish', ['id' => $j2]);
chk($r['_code'] === 400 && str_contains($r['error'] ?? '', 'Checklist') && str_contains($r['error'], 'Work done') && str_contains($r['error'], 'Customer signature'), 'finish refused: checklist, work done and signature missing');
$r = call($eng, 'service', 'job_finish', ['id' => $j2, 'checklist' => [['item' => 'Earthing', 'state' => 'NA']], 'work_done' => 'Looked at it', 'no_sign_reason' => 'x']);
chk($r['_code'] === 400 && str_contains($r['error'] ?? '', 'Customer signature') && !str_contains($r['error'], 'Work done'), 'a one-letter reason is not enough without a signature');
$r = call($eng, 'service', 'job_finish', ['id' => $j1]);
chk($r['_code'] === 200 && $r['report_no'] === 'JOB-0001' && $r['ticket_status'] === 'Resolved' && (int)$r['gen_reading'] === 1, 'finish: JOB-0001, the ticket is Resolved');
$sv = $db->query("SELECT * FROM services WHERE id=$j1")->fetch();
chk($sv['status'] === 'Done' && $sv['done_at'] !== null && (int)$one("SELECT COUNT(*) FROM ticket_log WHERE ticket_id=$t1 AND kind='job_done'") === 1, 'done_at set, job_done on the timeline');
$gr = $db->query("SELECT * FROM gen_readings WHERE job_id=$j1")->fetch();
chk($gr && (int)$gr['customer_id'] === $cid && (float)$gr['kwh'] === 12345.5 && $gr['source'] === 'Job' && $gr['date'] === date('Y-m-d') && $gr['user'] === 'Jo Engineer', 'the meter reading is written to gen_readings (source Job)');
$r = call($eng, 'service', 'job_finish', ['id' => $j2, 'checklist' => [['item' => 'Earthing', 'state' => 'NA']], 'work_done' => 'Looked at it', 'no_sign_reason' => 'Customer not at home']);
chk($r['_code'] === 200 && $r['report_no'] === 'JOB-0002' && (int)$r['gen_reading'] === 0 && !$one("SELECT 1 FROM gen_readings WHERE job_id=$j2"), 'JOB-0002 with a reason instead of a signature; no reading, no gen row');
chk(str_contains($one("SELECT notes FROM services WHERE id=$j2"), 'Signature not taken: Customer not at home'), 'the reason is kept on the job notes');

/* after finish */
chk(call($eng, 'service', 'job_update', ['id' => $j1, 'work_done' => 'changed'])['_code'] === 200 && $one("SELECT work_done FROM services WHERE id=$j1") === 'Reset the inverter', 'a finished job keeps its work done');
chk(call($eng, 'service', 'job_update', ['id' => $j1, 'rating' => 5, 'feedback' => 'Quick and clean'])['_code'] === 200 && (int)$one("SELECT rating FROM services WHERE id=$j1") === 5, 'but the customer can still rate it');
chk($up($eng, $j1, 'after')['_code'] === 400 && call($eng, 'service', 'spare_use', ['job_id' => $j1, 'spare_id' => $spare, 'qty' => 1])['_code'] === 400, 'no photos or spares on a finished job');
chk(call($eng, 'service', 'job_reopen', ['id' => $j1])['_code'] === 403, 'the engineer cannot reopen a job');
chk(call($admin, 'service', 'job_reopen', ['id' => $j1])['status'] === 'In progress' && call($eng, 'service', 'job_finish', ['id' => $j1])['report_no'] === 'JOB-0001' && (int)$one("SELECT COUNT(*) FROM gen_readings WHERE job_id=$j1") === 1, 'reopen and finish again: same report number, one reading');
$db->exec("DELETE FROM settings WHERE k='svc_job_seq'");
$t3 = (int)(call($sal, 'service', 'save', ['customer_id' => $cid, 'title' => 'Job test three', 'assigned_to' => $eid])['id'] ?? 0);
$j3 = (int)(call($sal, 'service', 'job_save', ['ticket_id' => $t3, 'type' => 'Inspection', 'assigned_to' => $eid])['id'] ?? 0);
$j4 = (int)(call($sal, 'service', 'job_save', ['ticket_id' => $t3, 'type' => 'Panel cleaning', 'assigned_to' => $eid, 'date' => '2030-01-05'])['id'] ?? 0);
$r = call($eng, 'service', 'job_finish', ['id' => $j3, 'checklist' => [['item' => 'x', 'state' => 'OK']], 'work_done' => 'Done', 'no_sign_reason' => 'Signed on paper']);
chk($r['report_no'] === 'JOB-0003' && $r['ticket_status'] !== 'Resolved', 'the counter never goes below the numbers in use; another open visit keeps the ticket open');
chk(call($sal, 'service', 'job_save', ['id' => $j4, 'status' => 'Cancelled'])['status'] === 'Cancelled', 'a visit can be cancelled');

/* delete */
chk(call($eng, 'service', 'job_delete', ['id' => $j1])['_code'] === 403, 'the engineer cannot delete a job');
$n = (int)$one('SELECT COUNT(*) FROM trash');
$r = call($admin, 'service', 'job_delete', ['id' => $j1]);
$tr = json_decode($one('SELECT data FROM trash ORDER BY id DESC LIMIT 1'), true); $tabs = array_column($tr['rows'] ?? [], 0);
chk($r['_code'] === 200 && (int)$one('SELECT COUNT(*) FROM trash') === $n + 1 && !$one("SELECT 1 FROM services WHERE id=$j1") && !$one("SELECT 1 FROM service_files WHERE job_id=$j1") && !$one("SELECT 1 FROM spare_moves WHERE job_id=$j1") && !$one("SELECT 1 FROM gen_readings WHERE job_id=$j1"), 'admin deletes the job with its photos, spares and reading');
chk(in_array('services', $tabs) && in_array('service_files', $tabs) && in_array('spare_moves', $tabs) && in_array('gen_readings', $tabs) && count($tr['files'] ?? []) >= 1 && $stock($spare) === 5.0, 'the bin keeps them (files moved too); the stock is back');

/* the old AMC visit log */
$r = call($admin, 'pipeline', 'service_save', ['project_id' => $pid, 'date' => '2026-01-10', 'type' => 'AMC visit', 'status' => 'Done', 'technician' => 'Old Tech', 'cost' => 300, 'notes' => 'old style']);
$old = (int)($r['id'] ?? 0);
chk($r['_code'] === 200 && $old && $one("SELECT technician FROM services WHERE id=$old") === 'Old Tech' && $one("SELECT ticket_id FROM services WHERE id=$old") === null, 'pipeline service_save still writes an AMC visit');
$p = call($admin, 'projects', 'get', null, "&id=$pid");
chk($p['_code'] === 200 && in_array($old, array_map('intval', array_column($p['services'] ?? [], 'id'))), 'projects/get still returns the services');
$pe = call($eng, 'projects', 'get', null, "&id=$pid");
chk($pe['_code'] === 200 && !array_key_exists('cost', $pe['services'][0] ?? ['cost' => 1]) && !array_key_exists('charge', $pe['services'][0] ?? ['charge' => 1]), 'projects/get hides cost and charge without finance');
chk(call($eng, 'service', 'job_get', null, "&id=$old")['_code'] === 404, 'an old AMC visit row is not a Service desk job');
$db->exec("UPDATE services SET status='In progress' WHERE id=$old");
call($admin, 'pipeline', 'service_save', ['project_id' => $pid, 'id' => $old, 'date' => '2026-01-10', 'type' => 'AMC visit', 'status' => 'Scheduled', 'technician' => 'Old Tech']);
chk($one("SELECT status FROM services WHERE id=$old") === 'In progress' && call($admin, 'pipeline', 'board')['_code'] === 200, 'editing a started job from the AMC tab keeps In progress; the board still loads');

/* ticket delete takes jobs, photos, spares and readings */
$up($eng, $j4, 'before'); /* cancelled: refused */
call($admin, 'service', 'job_reopen', ['id' => $j4]); $up($eng, $j4, 'before'); call($eng, 'service', 'spare_use', ['job_id' => $j4, 'spare_id' => $spare, 'qty' => 1]);
chk(call($admin, 'service', 'delete', ['id' => $t3])['_code'] === 200 && !$one("SELECT 1 FROM services WHERE ticket_id=$t3") && !$one("SELECT 1 FROM spare_moves WHERE job_id=$j4") && !$one("SELECT 1 FROM service_files WHERE job_id=$j4"), 'deleting a ticket takes its jobs, photos and spares used');

/* clean up */
@unlink($png); @unlink($txt);
foreach (["DELETE FROM service_files WHERE job_id IN (SELECT id FROM services WHERE customer_id=$cid)", "DELETE FROM spare_moves WHERE spare_id IN ($spare,$spare2)", "DELETE FROM spares WHERE id IN ($spare,$spare2)",
  "DELETE FROM gen_readings WHERE customer_id=$cid", "DELETE FROM services WHERE customer_id=$cid OR project_id=$pid", "DELETE FROM ticket_log WHERE ticket_id IN (SELECT id FROM tickets WHERE customer_id=$cid)",
  "DELETE FROM tickets WHERE customer_id=$cid", "DELETE FROM notifs WHERE kind='svc_assign'", "DELETE FROM settings WHERE k IN ('svc_job_seq','svc_ticket_seq')", "DELETE FROM projects WHERE id=$pid", "DELETE FROM customers WHERE id=$cid"] as $sql) $db->exec($sql);
echo "  $pass passed, $fail failed\n"; exit($fail ? 1 : 0);
