<?php
// Service desk › job card › Finish from paper sheet (owner 2026-12-12, "build 3 and 4"): a photo of the filled, signed paper job sheet
// (slot 'sheet') stands for the checklist and the signature; job_finish paper=1 with done_on (the day the visit was done, not in the future,
// at most 90 days back) records that day as the visit date, the finish time and the meter reading date. And visit_list gives the PIN code
// (the day's route sorts by place, then PIN code). Made-up data only.
// Usage: php tests/service_paper_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$dbPath = $argv[2] ?? '';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/ppjar_' . $name . '_' . getmypid() . '.txt']; }
function call($who, $m, $a, $body = null, $qs = '', $raw = false) {
  global $base;
  $ch = curl_init("$base/api.php?m=$m&a=$a$qs"); $h = ['X-Solarize: 1'];
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $who['jar'], CURLOPT_COOKIEFILE => $who['jar']]);
  if ($body !== null) { curl_setopt($ch, CURLOPT_POST, true); if ($raw) curl_setopt($ch, CURLOPT_POSTFIELDS, $body); else { $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); } }
  curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
  $txt = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  $j = json_decode((string)$txt, true); if (!is_array($j)) $j = ['_text' => $txt];
  $j['_code'] = $code; $j['_raw'] = (string)$txt; return $j;
}

echo "Service desk: finish from the paper sheet, visit list PIN code\n";
call(actor('warm'), 'auth', 'status');
if ($dbPath === '' || !is_file($dbPath)) { echo "  FAIL needs the sqlite path\n"; exit(1); }
date_default_timezone_set('Asia/Kolkata'); $T = date('Y-m-d'); $D = fn($m) => date('Y-m-d', strtotime("$T 12:00 $m"));
$admin = actor('admin'); $eng = actor('eng'); $ba = actor('ba'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$mk = fn($n, $u, $role) => (int)(call($admin, 'admin', 'user_save', ['name' => $n, 'username' => $u, 'role' => $role, 'active' => 1, 'password' => $pw])['id'] ?? 0);
$UE = $mk('Pp Tech', 'pptech', 'engineer'); $mk('Pp Partner', 'ppba', 'ba');
chk(call($eng, 'auth', 'login', ['username' => 'pptech', 'password' => $pw])['_code'] === 200 && call($ba, 'auth', 'login', ['username' => 'ppba', 'password' => $pw])['_code'] === 200, 'technician and BA signed in');
call($admin, 'service', 'boot');
$db = new PDO('sqlite:' . $dbPath); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC); $db->exec('PRAGMA busy_timeout=5000');
$one = fn($sql) => $db->query($sql)->fetchColumn();
$cust = function ($name, $pin) use ($db) { $db->prepare("INSERT INTO customers(name,phone,address,district,pincode) VALUES(?,?,?,?,?)")->execute([$name, '9400000091', 'House 3, Hill road', 'Ppkottam', $pin]); return (int)$db->lastInsertId(); };
$png = sys_get_temp_dir() . '/pp_' . getmypid() . '.png';
file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
$up = fn($who, $j, $slot) => call($who, 'service', 'upload', ['job_id' => $j, 'slot' => $slot, 'file' => new CURLFile($png, 'image/png', 'sheet.png')], '', true);
$visit = function ($cid, $title, $date) use ($admin, $UE) {
  $t = (int)(call($admin, 'service', 'save', ['customer_id' => $cid, 'title' => $title, 'category' => 'Other', 'assigned_to' => $UE])['id'] ?? 0);
  $j = (int)(call($admin, 'service', 'job_save', ['ticket_id' => $t, 'type' => 'Periodic maintenance', 'date' => $date, 'assigned_to' => $UE])['id'] ?? 0);
  return [$t, $j]; };

/* ---------- the sheet photo ---------- */
$cA = $cust('Pptest Asha', '686111'); [$tA, $jA] = $visit($cA, 'Pp maintenance', $D('-3 days'));
chk($tA > 0 && $jA > 0, 'a visit given to the technician');
$r = call($eng, 'service', 'job_finish', ['id' => $jA, 'paper' => 1, 'works' => ['Periodic maintenance']]);
chk($r['_code'] === 400 && str_contains($r['error'] ?? '', 'photo of the filled job sheet'), 'paper finish without the photo: refused');
chk($up($ba, $jA, 'sheet')['_code'] === 403, 'a BA cannot add the sheet');
$r = $up($eng, $jA, 'sheet'); $f1 = (int)($r['id'] ?? 0);
chk($r['_code'] === 200 && ($r['slot'] ?? '') === 'sheet', 'the technician adds the sheet photo');
$g = call($eng, 'service', 'job_get', null, "&id=$jA");
chk(($g['slots']['sheet'] ?? '') === 'Paper job sheet' && in_array('sheet', array_column($g['files'] ?? [], 'slot'), true), 'the job card lists it as Paper job sheet');

/* ---------- checks ---------- */
$r = call($eng, 'service', 'job_finish', ['id' => $jA, 'paper' => 1, 'done_on' => $D('-1 day'), 'works' => []]);
chk($r['_code'] === 400 && str_contains($r['error'] ?? '', 'Work done') && !str_contains($r['error'] ?? '', 'Checklist') && !str_contains($r['error'] ?? '', 'signature'), 'nothing ticked: only Work done is asked for (checklist and signature are on paper)');
$r = call($eng, 'service', 'job_finish', ['id' => $jA, 'paper' => 1, 'done_on' => $D('-1 day'), 'works' => ['Other issue'], 'work_done' => '']);
chk($r['_code'] === 400 && str_contains($r['error'] ?? '', 'Work done'), 'Other issue needs a line');
chk(call($eng, 'service', 'job_finish', ['id' => $jA, 'paper' => 1, 'done_on' => $D('+1 day'), 'works' => ['Cleaning']])['_code'] === 400, 'a day in the future: refused');
chk(call($eng, 'service', 'job_finish', ['id' => $jA, 'paper' => 1, 'done_on' => $D('-120 days'), 'works' => ['Cleaning']])['_code'] === 400, 'more than 90 days back: refused');
chk(call($eng, 'service', 'job_finish', ['id' => $jA, 'paper' => 1, 'done_on' => 'yesterday', 'works' => ['Cleaning']])['_code'] === 400, 'a bad date: refused');
chk(call($ba, 'service', 'job_finish', ['id' => $jA, 'paper' => 1, 'works' => ['Cleaning']])['_code'] === 403, 'a BA cannot finish');
chk($one("SELECT status FROM services WHERE id=$jA") === 'Scheduled', 'still open after the refusals');

/* ---------- finish, done yesterday ---------- */
$yd = $D('-1 day');
$r = call($eng, 'service', 'job_finish', ['id' => $jA, 'paper' => 1, 'done_on' => $yd, 'works' => ['Periodic maintenance', 'Cleaning'], 'work_done' => 'Cleaned the panels', 'readings' => ['gen_kwh' => '12345.6'], 'sign_name' => 'Asha']);
chk($r['_code'] === 200 && preg_match('/\S/', $r['report_no'] ?? '') && ($r['ticket_status'] ?? '') === 'Resolved', 'finished from the paper sheet: report number, ticket resolved');
$s = $db->query("SELECT * FROM services WHERE id=$jA")->fetch();
chk($s['status'] === 'Done' && $s['date'] === $yd, 'the visit date is the day it was done');
chk(date('Y-m-d', strtotime($s['done_at'] . ' UTC')) === $yd && date('Y-m-d', strtotime($s['started_at'] . ' UTC')) === $yd, 'finished at noon that day (not now)');
chk($s['sign_name'] === 'Asha' && json_decode($s['works'], true) === ['Periodic maintenance', 'Cleaning'], 'the work and the name kept');
chk($one("SELECT date FROM gen_readings WHERE job_id=$jA") === $yd && (float)$one("SELECT kwh FROM gen_readings WHERE job_id=$jA") == 12345.6, 'the meter reading is dated that day');
chk((int)$one("SELECT COUNT(*) FROM ticket_log WHERE ticket_id=$tA AND kind='job_done' AND text LIKE '%from the paper job sheet, done on " . date('j M', strtotime($yd)) . "%'") === 1, 'the history says paper sheet and the day');
chk($up($eng, $jA, 'sheet')['_code'] === 400, 'no more photos on a finished job');

/* ---------- today, and the normal finish also takes the sheet ---------- */
$cB = $cust('Pptest Bala', '686222'); [$tB, $jB] = $visit($cB, 'Pp cleaning', $T);
$up($eng, $jB, 'sheet');
$r = call($eng, 'service', 'job_finish', ['id' => $jB, 'paper' => 1, 'done_on' => $T, 'works' => ['Cleaning']]);
$s = $db->query("SELECT * FROM services WHERE id=$jB")->fetch();
chk($r['_code'] === 200 && $s['date'] === $T && (strtotime('now') - strtotime($s['done_at'] . ' UTC')) < 300, 'done today: finished now');
$cC = $cust('Pptest Chitra', '686333'); [$tC, $jC] = $visit($cC, 'Pp other', $T);
$r = call($eng, 'service', 'job_finish', ['id' => $jC, 'works' => ['Cleaning']]);
chk($r['_code'] === 400 && str_contains($r['error'] ?? '', 'Checklist') && str_contains($r['error'] ?? '', 'signature'), 'no sheet: the job card still needs the checklist and signature');
$up($eng, $jC, 'sheet');
chk(call($eng, 'service', 'job_finish', ['id' => $jC, 'works' => ['Cleaning']])['_code'] === 200, 'with a sheet photo the normal finish needs no checklist either');

/* ---------- visit list: the PIN code for the route ---------- */
$cD = $cust('Pptest Devi', '686444'); [$tD, $jD] = $visit($cD, 'Pp route', $D('+1 day'));
$v = call($eng, 'service', 'visit_list', null, '&from=' . $D('+1 day') . '&overdue=0');
$row = array_values(array_filter($v['rows'] ?? [], fn($x) => ($x['id'] ?? 0) === $jD))[0] ?? [];
chk(($row['customer']['pincode'] ?? '') === '686444' && ($row['customer']['district'] ?? '') === 'Ppkottam', 'visit list gives the place and the PIN code');

@unlink($png);
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
