<?php
// Service desk › My jobs › Visit list PDF (owner 2026-12-12: "PDF for technician", picked "Day's visit list"): service/visit_list,
// the open visits of a technician (or everyone, for managers) for a day or a few days, with the overdue ones; the plan says Free or
// Chargeable, never the amount. The PDF itself is laid out by SVC.visitLayout (tests/svc.test.js). Made-up data only.
// Usage: php tests/service_visits_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$dbPath = $argv[2] ?? '';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/vljar_' . $name . '_' . getmypid() . '.txt']; }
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

echo "Service desk: technician visit list\n";
call(actor('warm'), 'auth', 'status');
if ($dbPath === '' || !is_file($dbPath)) { echo "  FAIL needs the sqlite path\n"; exit(1); }
date_default_timezone_set('Asia/Kolkata'); $T = date('Y-m-d');
$admin = actor('admin'); $e1 = actor('e1'); $e2 = actor('e2'); $ba = actor('ba'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$mk = fn($n, $u, $role) => (int)(call($admin, 'admin', 'user_save', ['name' => $n, 'username' => $u, 'role' => $role, 'active' => 1, 'password' => $pw])['id'] ?? 0);
$U1 = $mk('Vl Tech One', 'vltech1', 'engineer'); $U2 = $mk('Vl Tech Two', 'vltech2', 'engineer'); $mk('Vl Partner', 'vlba', 'ba');
$ok = true; foreach ([[$e1, 'vltech1'], [$e2, 'vltech2'], [$ba, 'vlba']] as [$who, $u]) $ok = $ok && call($who, 'auth', 'login', ['username' => $u, 'password' => $pw])['_code'] === 200;
chk($U1 && $U2 && $ok, 'two technicians and a BA signed in');
call($admin, 'service', 'boot');
$db = new PDO('sqlite:' . $dbPath); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC); $db->exec('PRAGMA busy_timeout=5000');
$x = fn($sql, $a = []) => $db->prepare($sql)->execute($a);
$cust = function ($name, $phone, $alt = '', $lat = null, $lng = null) use ($db) { $s = $db->prepare('INSERT INTO customers(name,phone,alt_phone,address,district,lat,lng) VALUES(?,?,?,?,?,?,?)');
  $s->execute([$name, $phone, $alt, 'House 7, Temple road', 'Vlpuram', $lat, $lng]); return (int)$db->lastInsertId(); };
$plant = function ($cid, array $d) use ($db) { $s = $db->prepare("INSERT INTO plant(customer_id,data,updated,updated_by) VALUES(?,?,CURRENT_TIMESTAMP,'test')"); $s->execute([$cid, json_encode($d + ['panels' => [], 'inverters' => []])]); };
$ticket = fn($cid, $title, $details = '') => (int)(call($admin, 'service', 'save', ['customer_id' => $cid, 'title' => $title, 'details' => $details, 'category' => 'Inverter'])['id'] ?? 0);
$job = fn($tid, $type, $date, $uid) => (int)(call($admin, 'service', 'job_save', ['ticket_id' => $tid, 'type' => $type, 'date' => $date, 'assigned_to' => $uid])['id'] ?? 0);

/* X: a complaint today for tech 1 (with a finished visit 2 months ago); Y: a chargeable plan visit today for tech 1;
   Z: overdue (yesterday, still open) for tech 1; W: tomorrow for tech 2; V: today for tech 1 but cancelled */
$X = $cust('Vltest Xavier', '9400000011', '9400000012', 8.51, 76.95); $plant($X, ['capacity' => '3', 'panel_make' => 'Testpanel', 'panel_wattage' => '540', 'panel_count' => '6', 'inverter_make' => 'Testinv', 'dcr_date' => ad($T, -100)]);
$tX = $ticket($X, 'Inverter shows grid fault', 'Since Monday'); $jX = $job($tX, 'Repair / complaint', $T, $U1);
$x("INSERT INTO services(customer_id,date,type,status,done_at) VALUES(?,?,?,?,?)", [$X, ad($T, -60), 'General service', 'Done', ad($T, -60) . ' 10:00:00']);
$Y = $cust('Vltest Yamuna', '9400000021'); $plant($Y, ['capacity' => '5', 'dcr_date' => ad($T, -95)]);
$pl = array_values(array_filter(call($admin, 'service', 'plan_list')['rows'] ?? [], fn($p) => $p['name'] === 'Periodic maintenance'))[0] ?? null;
$r = call($admin, 'service', 'amc_give', ['customer_ids' => [$Y], 'plan_id' => (int)($pl['id'] ?? 0), 'from' => 'dcr', 'price' => 3456]);
$kY = (int)$db->query("SELECT id FROM amc_contracts WHERE customer_id=$Y")->fetchColumn();
$tY = $ticket($Y, 'Periodic maintenance'); $jY = $job($tY, 'Periodic maintenance', $T, $U1); $x('UPDATE services SET contract_id=? WHERE id=?', [$kY, $jY]);
$Z = $cust('Vltest Zeenat', '9400000031'); $tZ = $ticket($Z, 'Low generation'); $jZ = $job($tZ, 'Repair / complaint', ad($T, -1), $U1);
$W = $cust('Vltest Wilson', '9400000041'); $tW = $ticket($W, 'Panel cleaning'); $jW = $job($tW, 'Panel cleaning', ad($T, 1), $U2);
$V = $cust('Vltest Vimala', '9400000051'); $tV = $ticket($V, 'Earthing check'); $jV = $job($tV, 'Repair / complaint', $T, $U1);
call($admin, 'service', 'job_save', ['id' => $jV, 'status' => 'Cancelled']);
chk($jX && $jY && $jZ && $jW && $jV && $kY, 'made-up visits ready');

$ids = fn($r) => array_map(fn($v) => $v['customer']['name'], $r['rows'] ?? []);
/* a technician: their own open visits, today plus the overdue ones */
$r = call($e1, 'service', 'visit_list');
chk($r['_code'] === 200 && $ids($r) === ['Vltest Zeenat', 'Vltest Xavier', 'Vltest Yamuna'], 'tech 1, today: the overdue one first, then today’s; not the cancelled one, not tech 2’s');
chk(($r['rows'][0]['overdue'] ?? null) === true && ($r['rows'][1]['overdue'] ?? null) === false && $r['tech'] === 'Vl Tech One' && $r['from'] === $T && $r['to'] === $T, 'overdue flags, technician name, the day');
$r0 = call($e1, 'service', 'visit_list', null, '&overdue=0');
chk($ids($r0) === ['Vltest Xavier', 'Vltest Yamuna'], 'overdue=0: today only');
$vx = array_values(array_filter($r['rows'], fn($v) => $v['customer']['name'] === 'Vltest Xavier'))[0] ?? [];
chk(($vx['customer']['phone'] ?? '') === '9400000011' && ($vx['customer']['alt_phone'] ?? '') === '9400000012' && abs(($vx['customer']['lat'] ?? 0) - 8.51) < 1e-6 && ($vx['customer']['address'] ?? '') === 'House 7, Temple road', 'customer: phones, address, location');
chk(($vx['plant']['capacity'] ?? '') === '3' && ($vx['plant']['panel_make'] ?? '') === 'Testpanel' && ($vx['plant']['dcr_date'] ?? '') === ad($T, -100), 'plant: size, panels, DCR date');
chk(($vx['title'] ?? '') === 'Inverter shows grid fault' && ($vx['details'] ?? '') === 'Since Monday' && ($vx['last_service'] ?? '') === ad($T, -60) && $vx['plan'] === null, 'complaint, last finished service, no plan');
$vy = array_values(array_filter($r['rows'], fn($v) => $v['customer']['name'] === 'Vltest Yamuna'))[0] ?? [];
chk(($vy['plan']['name'] ?? '') === 'Periodic maintenance' && ($vy['plan']['charge'] ?? '') === 'Chargeable' && (int)($vy['plan']['visit'] ?? 0) === 1, 'plan visit: name, Chargeable, visit 1');
chk(!str_contains($r['_raw'], '3456') && !str_contains($r['_raw'], '"price"'), 'never the amount on the list (even for the admin-set price)');
$ra = call($admin, 'service', 'visit_list', null, '&assigned_to=all');
chk(!str_contains($ra['_raw'], '3456'), 'not for a manager either: the list is for the technician');

/* whose visits */
chk(call($e1, 'service', 'visit_list', null, "&assigned_to=$U2")['_code'] === 403, 'a technician may not see another’s list');
chk(call($e1, 'service', 'visit_list', null, '&assigned_to=all')['_code'] === 403, 'nor everyone’s');
$r = call($admin, 'service', 'visit_list', null, "&assigned_to=$U2&from=" . ad($T, 1));
chk($r['_code'] === 200 && $ids($r) === ['Vltest Wilson'] && $r['tech'] === 'Vl Tech Two', 'manager: tech 2 tomorrow');
$r = call($admin, 'service', 'visit_list', null, '&assigned_to=all&from=' . $T . '&to=' . ad($T, 6));
$mine = array_values(array_filter($r['rows'] ?? [], fn($v) => str_starts_with($v['customer']['name'], 'Vltest '))); /* other tests' visits may be there too */
chk($r['tech'] === 'Everyone' && count($mine) === 4 && ($mine[3]['customer']['name'] ?? '') === 'Vltest Wilson' && ($mine[3]['assigned_name'] ?? '') === 'Vl Tech Two', 'manager: everyone’s, 7 days, with who goes');
chk(($r['company'] ?? null) !== null && array_key_exists('name', $r['company']), 'the company for the header');

/* refused */
chk(call($e1, 'service', 'visit_list', null, '&from=' . $T . '&to=' . ad($T, 40))['_code'] === 400, 'more than 31 days: refused');
chk(call($e1, 'service', 'visit_list', null, '&from=' . $T . '&to=' . ad($T, -2))['_code'] === 400, 'end before start: refused');
chk(call($e1, 'service', 'visit_list', null, '&assigned_to=nobody')['_code'] === 400, 'unknown technician: refused');
chk(in_array(call($ba, 'service', 'visit_list')['_code'], [403, 404], true), 'BA: refused');

echo "\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
