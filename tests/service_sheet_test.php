<?php
// Service desk › Tickets › Actions › Job sheet (owner 2026-12-12: "Visit — replace it with Actions: View / Print job sheet"):
// service/job_sheet gives one ticket's job sheet: the next open visit (else the ticket's own technician and visit date), customer,
// plant with the DCR date, plan (Free / Chargeable, never the amount), the last finished service and the checklist. Made-up data only.
// Usage: php tests/service_sheet_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$dbPath = $argv[2] ?? '';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/jsjar_' . $name . '_' . getmypid() . '.txt']; }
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
function ad($d, $n) { return date('Y-m-d', strtotime("$d 12:00 " . ($n >= 0 ? '+' : '') . $n . ' days')); }

echo "Service desk: job sheet\n";
call(actor('warm'), 'auth', 'status');
if ($dbPath === '' || !is_file($dbPath)) { echo "  FAIL needs the sqlite path\n"; exit(1); }
date_default_timezone_set('Asia/Kolkata'); $T = date('Y-m-d');
$admin = actor('admin'); $eng = actor('eng'); $ba = actor('ba'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$mk = fn($n, $u, $role) => (int)(call($admin, 'admin', 'user_save', ['name' => $n, 'username' => $u, 'role' => $role, 'active' => 1, 'password' => $pw])['id'] ?? 0);
$UE = $mk('Js Tech', 'jstech', 'engineer'); $UO = $mk('Js Other', 'jsother', 'engineer'); $mk('Js Partner', 'jsba', 'ba');
chk(call($eng, 'auth', 'login', ['username' => 'jstech', 'password' => $pw])['_code'] === 200 && call($ba, 'auth', 'login', ['username' => 'jsba', 'password' => $pw])['_code'] === 200, 'technician and BA signed in');
call($admin, 'service', 'boot');
$db = new PDO('sqlite:' . $dbPath); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC); $db->exec('PRAGMA busy_timeout=5000');
$x = fn($sql, $a = []) => $db->prepare($sql)->execute($a);
$cust = function ($name) use ($db) { $db->prepare("INSERT INTO customers(name,phone,alt_phone,address,district,landmark,consumer_no) VALUES(?,?,?,?,?,?,?)")
  ->execute([$name, '9400000071', '9400000072', 'House 9, Lake road', 'Jspuram', 'Near the temple', '1146000000999']); return (int)$db->lastInsertId(); };
$plant = fn($cid, array $d) => $x("INSERT INTO plant(customer_id,data,updated,updated_by) VALUES(?,?,CURRENT_TIMESTAMP,'test')", [$cid, json_encode($d + ['panels' => [], 'inverters' => []])]);

/* A: a cleaning complaint given to the technician, no visit yet (like the owner's SRV-0003); a chargeable plan; a visit done 50 days ago */
$A = $cust('Jstest Anitha'); $plant($A, ['capacity' => '3', 'panel_make' => 'Testpanel', 'panel_wattage' => '540', 'panel_count' => '6', 'inverter_make' => 'Testinv', 'dcr_date' => ad($T, -120)]);
$pl = array_values(array_filter(call($admin, 'service', 'plan_list')['rows'] ?? [], fn($p) => $p['name'] === 'Periodic maintenance'))[0] ?? null;
call($admin, 'service', 'amc_give', ['customer_ids' => [$A], 'plan_id' => (int)($pl['id'] ?? 0), 'from' => 'dcr', 'price' => 4321]);
$tA = (int)(call($admin, 'service', 'save', ['customer_id' => $A, 'title' => 'Cleaning request', 'details' => 'Bird droppings on the panels', 'category' => 'Cleaning', 'assigned_to' => $UE, 'visit_date' => ad($T, 3)])['id'] ?? 0);
$x("INSERT INTO services(customer_id,date,type,status,done_at) VALUES(?,?,?,?,?)", [$A, ad($T, -50), 'General service', 'Done', ad($T, -50) . ' 10:00:00']);
chk($tA > 0, 'ticket made');
$jobs = (int)$db->query("SELECT COUNT(*) FROM services WHERE ticket_id=$tA")->fetchColumn();

$r = call($eng, 'service', 'job_sheet', null, "&id=$tA");
chk($r['_code'] === 200, 'the technician opens the job sheet');
chk(($r['ticket']['title'] ?? '') === 'Cleaning request' && ($r['ticket']['details'] ?? '') === 'Bird droppings on the panels' && ($r['ticket']['category'] ?? '') === 'Cleaning', 'the complaint');
chk(($r['customer']['name'] ?? '') === 'Jstest Anitha' && ($r['customer']['alt_phone'] ?? '') === '9400000072' && ($r['customer']['landmark'] ?? '') === 'Near the temple' && ($r['customer']['consumer_no'] ?? '') === '1146000000999', 'the customer: phones, landmark, consumer no.');
chk(($r['plant']['capacity'] ?? '') === '3' && ($r['plant']['dcr_date'] ?? '') === ad($T, -120) && ($r['plant']['warranty'] ?? '') !== '', 'the plant with the DCR date');
chk(($r['plan']['name'] ?? '') === 'Periodic maintenance' && ($r['plan']['charge'] ?? '') === 'Chargeable' && !str_contains($r['_raw'], '4321') && !str_contains($r['_raw'], '"price"'), 'the plan: Chargeable, never the amount');
chk(($r['last_service'] ?? '') === ad($T, -50), 'the last finished service');
chk(count($r['checklist'] ?? []) >= 5 && is_string($r['checklist'][0] ?? null) && ($r['works'] ?? null) === ['Periodic maintenance', 'Cleaning', 'Other issue'], 'the checklist and the work to tick');
if ($jobs === 0) chk(array_key_exists('job', $r) && $r['job'] === null && ($r['tech'] ?? '') === 'Js Tech' && ($r['ticket']['visit_date'] ?? '') === ad($T, 3), 'no visit yet: the ticket’s own technician and visit date');
else chk(($r['tech'] ?? '') === 'Js Tech', 'the ticket’s technician');
chk(array_key_exists('name', $r['company'] ?? []), 'the company for the header');

/* with visits: the next open one wins (not the cancelled or the later one) */
$job = fn($date, $uid, $type) => (int)(call($admin, 'service', 'job_save', ['ticket_id' => $tA, 'type' => $type, 'date' => $date, 'assigned_to' => $uid, 'notes' => 'Bring the long ladder'])['id'] ?? 0);
$j1 = $job(ad($T, 1), $UO, 'Panel cleaning'); $j2 = $job(ad($T, 8), $UE, 'Repair / complaint'); $j3 = $job($T, $UE, 'Inspection');
call($admin, 'service', 'job_save', ['id' => $j3, 'status' => 'Cancelled']);
$r = call($eng, 'service', 'job_sheet', null, "&id=$tA");
chk(($r['job']['id'] ?? 0) === $j1 && ($r['job']['type'] ?? '') === 'Panel cleaning' && ($r['job']['date'] ?? '') === ad($T, 1) && ($r['tech'] ?? '') === 'Js Other', 'the next open visit: its type, date and technician');
chk(($r['job']['notes'] ?? '') === 'Bring the long ladder', 'the visit notes');

/* refused */
chk(call($admin, 'service', 'job_sheet', null, '&id=999999')['_code'] === 404, 'unknown ticket: 404');
chk(in_array(call($ba, 'service', 'job_sheet', null, "&id=$tA")['_code'], [403, 404], true), 'BA: refused');

echo "\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
