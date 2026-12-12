<?php
// Service desk › technician by place + Tickets list › tick (owner 2026-12-12, "build 1 and 2"):
// settings area_tech / area_default; automatic AMC visits go to the place's technician; New ticket suggests them (cust_find);
// bulk_give gives ticked tickets to one technician or each by place, with an optional visit date; job_sheet ids= gives several sheets.
// Made-up data only. Usage: php tests/service_place_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$dbPath = $argv[2] ?? '';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/pljar_' . $name . '_' . getmypid() . '.txt']; }
function call($who, $m, $a, $body = null, $qs = '') {
  global $base;
  $ch = curl_init("$base/api.php?m=$m&a=$a$qs"); $h = ['X-Solarize: 1'];
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $who['jar'], CURLOPT_COOKIEFILE => $who['jar']]);
  if ($body !== null) { curl_setopt($ch, CURLOPT_POST, true); $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
  curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
  $txt = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  $j = json_decode((string)$txt, true); if (!is_array($j)) $j = ['_text' => $txt];
  $j['_code'] = $code; $j['_raw'] = (string)$txt; return $j;
}

echo "Service desk: technician by place, tick and give, several job sheets\n";
call(actor('warm'), 'auth', 'status');
if ($dbPath === '' || !is_file($dbPath)) { echo "  FAIL needs the sqlite path\n"; exit(1); }
date_default_timezone_set('Asia/Kolkata'); $T = date('Y-m-d'); $D = fn($m) => date('Y-m-d', strtotime("$T 12:00 $m"));
$admin = actor('admin'); $eng = actor('eng'); $ba = actor('ba'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$mk = fn($n, $u, $role) => (int)(call($admin, 'admin', 'user_save', ['name' => $n, 'username' => $u, 'role' => $role, 'active' => 1, 'password' => $pw])['id'] ?? 0);
$UA = $mk('Pl Arun', 'plarun', 'engineer'); $UB = $mk('Pl Bindu', 'plbindu', 'engineer'); $UC = $mk('Pl Chacko', 'plchacko', 'engineer'); $UL = $mk('Pl Left', 'plleft', 'engineer'); $mk('Pl Partner', 'plba', 'ba');
chk(call($eng, 'auth', 'login', ['username' => 'plarun', 'password' => $pw])['_code'] === 200 && call($ba, 'auth', 'login', ['username' => 'plba', 'password' => $pw])['_code'] === 200, 'technician and BA signed in');
call($admin, 'service', 'boot');
$db = new PDO('sqlite:' . $dbPath); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC); $db->exec('PRAGMA busy_timeout=5000');
$one = fn($sql) => $db->query($sql)->fetchColumn();
$cust = function ($name, $district, $address, $pin) use ($db) { $db->prepare("INSERT INTO customers(name,phone,address,district,pincode) VALUES(?,?,?,?,?)")
  ->execute([$name, '9400000081', $address, $district, $pin]); return (int)$db->lastInsertId(); };

/* ---------- settings ---------- */
$rules = [['area' => 'Plkottam', 'user_id' => $UA], ['area' => '686999', 'user_id' => $UB], ['area' => 'Plmala', 'user_id' => $UL]];
chk(call($eng, 'service', 'settings_save', ['area_tech' => $rules])['_code'] === 403, 'an engineer cannot change the places');
chk(call($admin, 'service', 'settings_save', ['area_tech' => [['area' => 'Plkottam', 'user_id' => 0]]])['_code'] === 400, 'a place needs its technician');
chk(call($admin, 'service', 'settings_save', ['area_tech' => [['area' => '', 'user_id' => $UA]]])['_code'] === 400, 'a technician needs the place');
chk(call($admin, 'service', 'settings_save', ['area_tech' => [['area' => 'Plkottam', 'user_id' => $UA], ['area' => ' plkottam ', 'user_id' => $UB]]])['_code'] === 400, 'the same place twice is refused');
$baId = (int)$one("SELECT id FROM users WHERE username='plba'");
chk(call($admin, 'service', 'settings_save', ['area_tech' => [['area' => 'Plkottam', 'user_id' => $baId]]])['_code'] === 400, 'a BA cannot be a place technician');
$r = call($admin, 'service', 'settings_save', ['area_tech' => $rules, 'area_default' => $UC]);
chk($r['_code'] === 200, 'the places saved');
$bt = call($admin, 'service', 'boot');
chk(($bt['settings']['area_tech'] ?? null) === $rules && (int)($bt['settings']['area_default'] ?? 0) === $UC, 'boot gives the places and the default back');
$db->exec("UPDATE users SET active=0 WHERE id=$UL"); /* Plmala's technician left */

$cK = $cust('Pltest Kottam', 'Plkottam', 'House 1, Main road', '686001');
$cP = $cust('Pltest Pin', 'Plkottam', 'House 2', '686999');         /* the PIN code wins over the district */
$cA = $cust('Pltest Addr', 'Otherdist', 'Near church, Plkottam town', '');  /* the place is in the address */
$cM = $cust('Pltest Mala', 'Plmala', 'House 4', '');               /* its technician left: the default */
$cX = $cust('Pltest Nowhere', 'Plfar', 'House 5', '');             /* no place: the default */
$cf = fn($id) => call($admin, 'service', 'cust_find', null, "&id=$id")['rows'][0] ?? [];
chk((int)($cf($cK)['area_tech'] ?? 0) === $UA && ($cf($cK)['area'] ?? '') === 'Plkottam', 'district match → its technician');
chk((int)($cf($cP)['area_tech'] ?? 0) === $UB && ($cf($cP)['area'] ?? '') === '686999', 'a PIN code wins over the district');
chk((int)($cf($cA)['area_tech'] ?? 0) === $UA, 'a place named in the address');
chk((int)($cf($cM)['area_tech'] ?? 0) === $UC && ($cf($cM)['area'] ?? '') === 'every other place', 'a technician who left is skipped: the default');
chk((int)($cf($cX)['area_tech'] ?? 0) === $UC, 'no place matched: the default');
$r = call($admin, 'service', 'area_places');
chk($r['_code'] === 200 && in_array('Plkottam', array_column($r['places'] ?? [], 'name'), true) && in_array('686999', array_column($r['pins'] ?? [], 'pin'), true), 'the places and PIN codes customers have');
chk(call($eng, 'service', 'area_places')['_code'] === 403, 'an engineer cannot list them');

/* ---------- automatic AMC visit → the place's technician ---------- */
$target = $D('+2 days');
$r = call($admin, 'service', 'amc_save', ['customer_id' => $cK, 'start' => date('Y-m-d', strtotime("$target 12:00 -3 months")), 'interval_months' => 3]);
$kK = (int)($r['id'] ?? 0); chk($kK > 0, 'a contract whose visit is due');
call($admin, 'service', 'settings_save', ['area_default' => 0]); /* the next one: nobody for other places */
$r = call($admin, 'service', 'amc_save', ['customer_id' => $cX, 'start' => date('Y-m-d', strtotime("$target 12:00 -3 months")), 'interval_months' => 3]); $kX = (int)($r['id'] ?? 0);
$before = (int)$one("SELECT COALESCE(MAX(id),0) FROM notifs");
call($admin, 'service', 'alerts_run', []);
$tk = $db->query("SELECT * FROM tickets WHERE customer_id=$cK AND source='AMC'")->fetchAll();
chk(count($tk) === 1 && (int)$tk[0]['assigned_to'] === $UA && $tk[0]['status'] === 'Visit scheduled' && $tk[0]['visit_date'] === $target, 'the automatic visit ticket is given to Kottam’s technician, Visit scheduled');
$tK = (int)($tk[0]['id'] ?? 0);
$jb = $db->query("SELECT * FROM services WHERE ticket_id=$tK")->fetchAll();
chk(count($jb) === 1 && (int)$jb[0]['assigned_to'] === $UA && $jb[0]['technician'] === 'Pl Arun' && $jb[0]['date'] === $target, 'its visit is theirs too');
chk((int)$one("SELECT COUNT(*) FROM ticket_log WHERE ticket_id=$tK AND text LIKE 'Given to Pl Arun · by place (Plkottam)%'") === 1, 'the history says by place');
chk((int)$one("SELECT COUNT(*) FROM notifs WHERE id>$before AND user_id=$UA AND kind='svc_assign' AND service_id=$tK") === 1, 'the technician gets a bell');
chk((int)$one("SELECT COUNT(*) FROM notifs WHERE id>$before AND kind='amc_due' AND service_id=$tK AND text LIKE '%given to Pl Arun%'") >= 1, 'the managers’ bell says who has it');
$tx = $db->query("SELECT * FROM tickets WHERE customer_id=$cX AND source='AMC'")->fetchAll();
chk(count($tx) === 1 && $tx[0]['assigned_to'] === null && $tx[0]['status'] === 'Open' && (int)$one("SELECT COUNT(*) FROM notifs WHERE id>$before AND kind='amc_due' AND service_id=" . (int)$tx[0]['id'] . " AND text LIKE '%give it to a technician%'") >= 1, 'no technician for the place: Open, the managers give it');

/* ---------- Tickets list › tick › Give to technician ---------- */
$mkT = fn($cid, $title, $extra = []) => (int)(call($admin, 'service', 'save', ['customer_id' => $cid, 'title' => $title, 'category' => 'Other'] + $extra)['id'] ?? 0);
$t1 = $mkT($cK, 'Pl inverter beeping'); $t2 = $mkT($cP, 'Pl panel cleaning'); $t3 = $mkT($cA, 'Pl closed one'); $t4 = $mkT($cM, 'Pl on site now', ['assigned_to' => $UB]);
$t5 = $mkT($cX, 'Pl nowhere');
call($admin, 'service', 'move', ['id' => $t3, 'to' => 'Cancelled', 'note' => 'test']);
$db->exec("UPDATE tickets SET status='Cancelled' WHERE id=$t3");
$j4 = (int)(call($admin, 'service', 'job_save', ['ticket_id' => $t4, 'type' => 'Inspection', 'date' => $T, 'assigned_to' => $UB])['id'] ?? 0);
$db->exec("UPDATE services SET status='In progress' WHERE id=$j4");
chk(call($ba, 'service', 'bulk_give', ['ticket_ids' => [$t1], 'assigned_to' => $UA])['_code'] === 403, 'a BA cannot give tickets');
chk(call($admin, 'service', 'bulk_give', ['ticket_ids' => [], 'assigned_to' => $UA])['_code'] === 400, 'nothing ticked is refused');
chk(call($admin, 'service', 'bulk_give', ['ticket_ids' => [$t1], 'assigned_to' => $baId])['_code'] === 400, 'not to a BA');
chk(call($admin, 'service', 'bulk_give', ['ticket_ids' => [$t1], 'assigned_to' => $UA, 'date' => 'soon'])['_code'] === 400, 'a bad date is refused');
$nb = (int)$one("SELECT COALESCE(MAX(id),0) FROM notifs");
$r = call($admin, 'service', 'bulk_give', ['ticket_ids' => [$t1, $t2, $t3, $t4], 'assigned_to' => $UC, 'date' => $D('+1 day')]);
chk($r['_code'] === 200 && $r['given'] === 2 && $r['closed'] === 1 && $r['started'] === 1, 'two given, the closed one and the one on site left: ' . json_encode(array_intersect_key($r, array_flip(['given', 'closed', 'started', 'no_area', 'skipped']))));
$g1 = $db->query("SELECT * FROM tickets WHERE id=$t1")->fetch();
chk((int)$g1['assigned_to'] === $UC && $g1['status'] === 'Visit scheduled' && $g1['visit_date'] === $D('+1 day'), 'ticket: given, Visit scheduled, the visit date');
$v1 = $db->query("SELECT * FROM services WHERE ticket_id=$t1")->fetchAll();
chk(count($v1) === 1 && (int)$v1[0]['assigned_to'] === $UC && $v1[0]['date'] === $D('+1 day') && $v1[0]['status'] === 'Scheduled' && $v1[0]['type'] === 'Repair / complaint', 'a visit is added that day');
$v2 = $db->query("SELECT * FROM services WHERE ticket_id=$t2")->fetchAll();
chk(count($v2) === 1 && $v2[0]['type'] === 'Panel cleaning', 'a cleaning complaint gets a Panel cleaning visit');
chk((int)$db->query("SELECT assigned_to FROM tickets WHERE id=$t4")->fetchColumn() === $UB, 'the ticket on site keeps its technician');
$nn = $db->query("SELECT * FROM notifs WHERE id>$nb AND user_id=$UC AND kind='svc_assign'")->fetchAll();
chk(count($nn) === 1 && str_contains($nn[0]['text'], '2 service tickets for you') && str_contains($nn[0]['text'], 'visit '), 'one bell for the lot: ' . ($nn[0]['text'] ?? ''));
chk((int)$one("SELECT COUNT(*) FROM ticket_log WHERE ticket_id=$t1 AND kind='assign' AND text='Given to Pl Chacko'") === 1, 'the history says who has it');
/* again to someone else, no date: the visit moves with the ticket, the date stays */
$r = call($admin, 'service', 'bulk_give', ['ticket_ids' => [$t1], 'assigned_to' => $UB]);
$v1 = $db->query("SELECT * FROM services WHERE ticket_id=$t1")->fetchAll();
chk($r['given'] === 1 && count($v1) === 1 && (int)$v1[0]['assigned_to'] === $UB && $v1[0]['technician'] === 'Pl Bindu' && $v1[0]['date'] === $D('+1 day'), 'given again, no date: the visit goes along, its date stays');
/* by place */
$r = call($admin, 'service', 'bulk_give', ['ticket_ids' => [$t1, $t2, $t5], 'assigned_to' => 'area']);
chk($r['given'] === 2 && $r['no_area'] === 1, 'by place: two given, the one with no place technician left');
chk((int)$one("SELECT assigned_to FROM tickets WHERE id=$t1") === $UA && (int)$one("SELECT assigned_to FROM tickets WHERE id=$t2") === $UB && $one("SELECT assigned_to FROM tickets WHERE id=$t5") === null, 'each to their place’s technician');
chk((int)$one("SELECT COUNT(*) FROM ticket_log WHERE ticket_id=$t2 AND text='Given to Pl Bindu · by place (686999)'") === 1, 'the history says by place');
/* who each ticket would go to, by place (the Give window's Goes to column) */
$w = call($admin, 'service', 'area_who', null, "&ids=$t1,$t2,$t5");
$wm = array_column($w['rows'] ?? [], null, 'id');
chk(($wm[$t1]['name'] ?? '') === 'Pl Arun' && ($wm[$t1]['place'] ?? '') === 'Plkottam' && ($wm[$t2]['name'] ?? '') === 'Pl Bindu' && (int)($wm[$t5]['user_id'] ?? -1) === 0, 'Goes to: each ticket’s place technician, none for the far one');
chk(count(call($ba, 'service', 'area_who', null, "&ids=$t1,$t2")['rows'] ?? []) === 0, 'a BA sees none');
/* the technician can give too (they have service write), a BA sees nothing */
chk(call($eng, 'service', 'bulk_give', ['ticket_ids' => [$t5], 'assigned_to' => $UA])['given'] === 1, 'a technician can give tickets');

/* ---------- several job sheets ---------- */
$r = call($admin, 'service', 'job_sheet', null, "&ids=$t2,99999999,$t1");
chk($r['_code'] === 200 && count($r['sheets'] ?? []) === 2 && ($r['sheets'][0]['ticket']['id'] ?? 0) === $t2 && ($r['sheets'][1]['ticket']['id'] ?? 0) === $t1, 'job sheets in the order ticked, a missing one left out');
chk(($r['sheets'][0]['customer']['name'] ?? '') === 'Pltest Pin' && ($r['sheets'][0]['job']['type'] ?? '') === 'Panel cleaning' && ($r['sheets'][0]['tech'] ?? '') === 'Pl Bindu', 'each with its customer, visit and technician');
chk(count($r['checklist'] ?? []) >= 1 && array_key_exists('name', $r['company'] ?? []) && isset($r['sheets'][0]['history']), 'the checklist, company and history');
chk(call($admin, 'service', 'job_sheet', null, '&ids=')['_code'] === 400, 'no ids: refused');
$r = call($ba, 'service', 'job_sheet', null, "&ids=$t1,$t2");
chk($r['_code'] >= 400 || count($r['sheets'] ?? []) === 0, 'a BA gets no sheets');
chk(call($admin, 'service', 'job_sheet', null, "&id=$t1")['ticket']['id'] === $t1, 'one sheet still works');

/* leave the settings as they were for the other tests */
call($admin, 'service', 'settings_save', ['area_tech' => [], 'area_default' => 0]);
$db->exec("UPDATE users SET active=1 WHERE id=$UL");
$db->exec("UPDATE amc_contracts SET status='Cancelled' WHERE id IN ($kK,$kX)");

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
