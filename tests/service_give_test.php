<?php
// Service desk › Completed work › Give service (owner 2026-12-12: "periodic maintenance call at every 3 months … we gave services to
// some people", "services are chargeable or free", 1 year counted from the DCR date, one visit with the work ticked on the job card).
// service/amc_give, the default "Periodic maintenance" plan, visit marks before first_visit skipped, the plan's type of visit on the
// automatic visit, the plans on dcr_list rows, and the job card's works ticks. Made-up data only.
// Usage: php tests/service_give_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$dbPath = $argv[2] ?? '';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/givejar_' . $name . '_' . getmypid() . '.txt']; }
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
/* the same month arithmetic as svc_add_months / SVC.addMonths (day kept, clamped to the month's last day) */
function am($d, $n) { [$y, $m, $dd] = array_map('intval', explode('-', $d)); $t = $y * 12 + ($m - 1) + $n; $ny = intdiv($t, 12); $nm = $t - $ny * 12;
  return sprintf('%04d-%02d-%02d', $ny, $nm + 1, min($dd, (int)date('t', mktime(12, 0, 0, $nm + 1, 1, $ny)))); }
function ad($d, $n) { return date('Y-m-d', strtotime("$d 12:00 " . ($n >= 0 ? '+' : '') . $n . ' days')); }

echo "Service desk: Give service (periodic maintenance)\n";
call(actor('warm'), 'auth', 'status');
if ($dbPath === '' || !is_file($dbPath)) { echo "  FAIL needs the sqlite path\n"; exit(1); }
date_default_timezone_set('Asia/Kolkata'); $T = date('Y-m-d');
$admin = actor('admin'); $sal = actor('sal'); $acc = actor('acc'); $ba = actor('ba'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$mk = fn($n, $u, $role) => (int)(call($admin, 'admin', 'user_save', ['name' => $n, 'username' => $u, 'role' => $role, 'active' => 1, 'password' => $pw])['id'] ?? 0);
$mk('Gee Sales', 'givesal', 'sales'); $mk('Gee Accounts', 'giveacc', 'accounts'); $mk('Gee Partner', 'giveba', 'ba');
$ok = true; foreach ([[$sal, 'givesal'], [$acc, 'giveacc'], [$ba, 'giveba']] as [$who, $u]) $ok = $ok && call($who, 'auth', 'login', ['username' => $u, 'password' => $pw])['_code'] === 200;
chk($ok, 'sales, accounts and BA signed in');
call($admin, 'service', 'boot');
$db = new PDO('sqlite:' . $dbPath); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC); $db->exec('PRAGMA busy_timeout=5000');
$one = fn($sql, $a = []) => ($s = $db->prepare($sql)) && $s->execute($a) ? $s->fetchColumn() : null;
$row = fn($sql, $a = []) => ($s = $db->prepare($sql)) && $s->execute($a) ? $s->fetch() : null;
$cust = function ($name) use ($db) { $s = $db->prepare('INSERT INTO customers(name,phone,district) VALUES(?,?,?)'); $s->execute([$name, '90001' . rand(10000, 99999), 'Givepuram']); return (int)$db->lastInsertId(); };
$proj = function ($cid) use ($db) { $s = $db->prepare("INSERT INTO projects(customer_id,title,kw,stage) VALUES(?,'Rooftop test',3,'Project completed')"); $s->execute([$cid]); return (int)$db->lastInsertId(); };
$plant = function ($cid, array $d) use ($db) { $s = $db->prepare("INSERT INTO plant(customer_id,data,updated,updated_by) VALUES(?,?,CURRENT_TIMESTAMP,'test')"); $s->execute([$cid, json_encode($d + ['panels' => [], 'inverters' => []])]); };

/* the plan the owner asked for is there */
$pl = array_values(array_filter(call($admin, 'service', 'plan_list')['rows'] ?? [], fn($p) => $p['name'] === 'Periodic maintenance'))[0] ?? null;
chk($pl && (int)$pl['months'] === 12 && (int)$pl['visits_per_year'] === 4 && $pl['visit_type'] === 'Periodic maintenance' && (float)$pl['price'] === 0.0, 'default plan: Periodic maintenance · 12 months · 4 visits a year · free');
$P = (int)($pl['id'] ?? 0);

/* customers: A DCR 3 months + 2 days ago (that mark is past → skipped); B DCR 400 days ago (year over → today); C no DCR date;
   D DCR 3 months − 3 days ago (mark in 3 days → an automatic visit now); E given from today */
$dA = ad(am($T, -3), -2); $dB = ad($T, -400); $dD = ad(am($T, -3), 3);
$A = $cust('Givetest Alpha'); $plant($A, ['dcr_date' => $dA]); $pA = $proj($A);
$B = $cust('Givetest Beta'); $plant($B, ['dcr_date' => $dB]); $proj($B);
$C = $cust('Givetest Gamma'); $proj($C);
$D = $cust('Givetest Delta'); $plant($D, ['dcr_date' => $dD]); $proj($D);
$E = $cust('Givetest Eps'); $plant($E, ['dcr_date' => $dA]); $proj($E);

/* who may give it */
chk(call($admin, 'service', 'amc_give', null, '&plan_id=' . $P)['_code'] === 405, 'GET is refused');
chk(in_array(call($ba, 'service', 'amc_give', ['customer_ids' => [$A], 'plan_id' => $P])['_code'], [403, 404], true), 'BA: refused');
chk(call($acc, 'service', 'amc_give', ['customer_ids' => [$A], 'plan_id' => $P])['_code'] === 403, 'accounts (Service desk view only): refused');
chk(call($sal, 'service', 'amc_give', ['customer_ids' => [$A], 'plan_id' => $P, 'price' => 2000])['_code'] === 403, 'sales: may not set a price (no finance)');
chk(call($admin, 'service', 'amc_give', ['customer_ids' => [], 'plan_id' => $P])['_code'] === 400, 'nobody ticked: 400');
chk(call($admin, 'service', 'amc_give', ['customer_ids' => [$A], 'plan_id' => 999999])['_code'] === 400, 'unknown plan: 400');

/* sales gives it at the plan's price (free), counted from the DCR date */
$r = call($sal, 'service', 'amc_give', ['customer_ids' => [$A, $B, $C, $D, 999999], 'plan_id' => $P, 'from' => 'dcr', 'note' => 'Promised at the sale']);
chk($r['_code'] === 200 && $r['added'] === 4 && $r['from_dcr'] === 2 && $r['from_today'] === 2 && $r['skipped'] === 1, 'sales: 4 added (2 from the DCR date, 2 from today), unknown customer skipped');
$cA = $row("SELECT * FROM amc_contracts WHERE customer_id=? AND plan_id=?", [$A, $P]);
chk($cA && $cA['start'] === $dA && $cA['end'] === am($dA, 12) && (int)$cA['interval_months'] === 3 && $cA['first_visit'] === $T && (float)$cA['price'] === 0.0 && (int)$cA['project_id'] === $pA && $cA['status'] === 'Active',
  'A: from the DCR date, ends 12 months on, every 3 months, free, on the latest project');
chk(str_contains((string)$cA['note'], 'Promised at the sale'), 'the note is kept');
$cB = $row("SELECT * FROM amc_contracts WHERE customer_id=? AND plan_id=?", [$B, $P]);
chk($cB && $cB['start'] === $T && $cB['end'] === am($T, 12), 'B: the year from the DCR date is over → from today');
chk($one("SELECT start FROM amc_contracts WHERE customer_id=? AND plan_id=?", [$C, $P]) === $T, 'C: no DCR date → from today');
chk($one("SELECT amc_start FROM projects WHERE id=?", [$pA]) === $dA, 'the project AMC dates follow (mirror)');
chk((int)$one("SELECT COUNT(*) FROM audit_log WHERE action='amc_create' AND detail LIKE 'Givetest Alpha%Periodic maintenance%free'") === 1, 'audit line per customer');

/* the visits: the past mark skipped, all 4 from today */
$l = call($sal, 'service', 'dcr_list'); $by = []; foreach ($l['rows'] ?? [] as $x) $by[$x['id']] = $x;
$pa = $by[$A]['plans'][0] ?? [];
chk(($pa['plan'] ?? '') === 'Periodic maintenance' && ($pa['next'] ?? '') === am($dA, 6) && (int)$pa['every'] === 3 && !array_key_exists('price', $pa), 'dcr_list: A on the plan, next visit = DCR + 6 months (the +3 one is past), no price for sales');
chk(($by[$B]['plans'][0]['next'] ?? '') === am($T, 3), 'B: next visit 3 months from today');
chk(($by[$E]['plans'] ?? null) === [], 'E: no plan yet');
$la = call($admin, 'service', 'dcr_list'); $pa2 = array_values(array_filter($la['rows'] ?? [], fn($x) => $x['id'] === $A))[0]['plans'][0] ?? [];
chk(array_key_exists('price', $pa2) && (float)$pa2['price'] === 0.0, 'admin (finance) sees the price: free');

/* again: already on it; admin gives E from today and chargeable */
$r = call($admin, 'service', 'amc_give', ['customer_ids' => [$A, $E], 'plan_id' => $P, 'from' => 'today', 'price' => 2500]);
chk($r['_code'] === 200 && $r['added'] === 1 && $r['already'] === 1, 'A already on the plan: left out; E added');
$cE = $row("SELECT * FROM amc_contracts WHERE customer_id=? AND plan_id=?", [$E, $P]);
chk($cE && $cE['start'] === $T && (float)$cE['price'] === 2500.0, 'E: from today (asked), chargeable ₹2,500');

/* the automatic visit for D (the mark is 3 days away): a Periodic maintenance ticket and job */
$run = call($admin, 'service', 'alerts_run', []);
chk($run['_code'] === 200 && $run['amc_due'] >= 1, 'alerts run: automatic visits made');
$tk = $row("SELECT t.* FROM tickets t JOIN services s ON s.ticket_id=t.id JOIN amc_contracts a ON a.id=s.contract_id WHERE a.customer_id=?", [$D]);
$jb = $tk ? $row("SELECT * FROM services WHERE ticket_id=?", [(int)$tk['id']]) : null;
chk($tk && $tk['title'] === 'Periodic maintenance' && $tk['source'] === 'AMC' && $tk['visit_date'] === am($dD, 3), 'D: ticket "Periodic maintenance" on the 3-month mark');
chk($jb && $jb['type'] === 'Periodic maintenance' && $jb['status'] === 'Scheduled', 'D: its job is a Periodic maintenance visit');
chk(!$row("SELECT 1 FROM services s JOIN amc_contracts a ON a.id=s.contract_id WHERE a.customer_id=?", [$A]), 'A: no visit made (next one months away; the past mark skipped)');
chk(str_contains((string)$one("SELECT text FROM notifs WHERE kind='amc_due' ORDER BY id DESC LIMIT 1"), 'Periodic maintenance due'), 'bell: "Periodic maintenance due …"');

/* the plan editor keeps the type of visit */
$r = call($admin, 'service', 'plan_save', ['name' => 'Givetest cleaning', 'months' => 12, 'visits_per_year' => 6, 'visit_type' => 'Panel cleaning']);
$pc = $row("SELECT * FROM amc_plans WHERE id=?", [(int)($r['id'] ?? 0)]);
chk($pc && $pc['visit_type'] === 'Panel cleaning', 'plan_save keeps the type of visit');
$r = call($admin, 'service', 'plan_save', ['name' => 'Givetest odd', 'visit_type' => 'Bogus']);
chk($one("SELECT visit_type FROM amc_plans WHERE id=?", [(int)($r['id'] ?? 0)]) === 'AMC visit', 'an unknown type of visit → AMC visit');

/* the job card: ticks are the work done (Other issue needs a line) */
$jid = (int)($jb['id'] ?? 0);
$r = call($sal, 'service', 'job_update', ['id' => $jid, 'works' => ['Periodic maintenance', 'Cleaning', 'Bogus'], 'checklist' => [['item' => 'Panels cleaned and free of dust / bird droppings', 'state' => 'OK']], 'no_sign_reason' => 'Customer away']);
chk($r['_code'] === 200, 'job_update with the ticks');
$g = call($sal, 'service', 'job_get', null, '&id=' . $jid);
chk(($g['job']['works'] ?? null) === ['Periodic maintenance', 'Cleaning'], 'job_get: the ticks (unknown ones dropped)');
$r = call($sal, 'service', 'job_finish', ['id' => $jid, 'works' => ['Other issue'], 'work_done' => '']);
chk($r['_code'] === 400 && str_contains((string)($r['error'] ?? ''), 'Work done'), 'Other issue without a line: cannot finish');
$r = call($sal, 'service', 'job_finish', ['id' => $jid, 'works' => ['Periodic maintenance', 'Cleaning'], 'work_done' => '']);
chk($r['_code'] === 200, 'ticks alone: the job finishes');
chk(str_contains((string)$one("SELECT text FROM ticket_log WHERE ticket_id=? AND kind='job_done' ORDER BY id DESC LIMIT 1", [(int)$tk['id']]), 'Periodic maintenance, Cleaning'), 'ticket log: the ticked work');
$l = call($sal, 'service', 'dcr_list'); $by = []; foreach ($l['rows'] ?? [] as $x) $by[$x['id']] = $x;
chk(($by[$D]['last_service'] ?? '') !== '' && ($by[$D]['plans'][0]['next'] ?? '') > $T, 'D: last service set, the next visit moves on');

echo "\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
