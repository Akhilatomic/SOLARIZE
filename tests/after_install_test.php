<?php
// Material delivered or electrical work done: the customer goes on the Subsidy list; at completion a service plan is offered (api/after_install.php).
// Usage: php tests/after_install_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$dbPath = $argv[2] ?? '';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/aijar_' . $name . '_' . getmypid() . '.txt']; }
function call($who, $m, $a, $body = null, $qs = '', $multi = false) {
  global $base;
  $ch = curl_init("$base/api.php?m=$m&a=$a$qs");
  $h = ['X-Solarize: 1'];
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $who['jar'], CURLOPT_COOKIEFILE => $who['jar']]);
  if ($body !== null) { curl_setopt($ch, CURLOPT_POST, true);
    if ($multi) curl_setopt($ch, CURLOPT_POSTFIELDS, $body); else { $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); } }
  curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
  $txt = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  $j = json_decode((string)$txt, true); if (!is_array($j)) $j = ['_text' => $txt];
  $j['_code'] = $code; return $j;
}

echo "Subsidy list and service plan after the installation\n";
if ($dbPath === '' || !is_file($dbPath)) { echo "  FAIL needs the sqlite path\n"; exit(1); }
$admin = actor('admin'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$db = new PDO('sqlite:' . $dbPath); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec('PRAGMA busy_timeout=5000');



$U = []; $W = [];
foreach (['aieng' => 'engineer', 'aiacc' => 'accounts'] as $n => $role) { $W[$n] = actor($n); $U[$n] = (int)(call($admin, 'admin', 'user_save', ['name' => "User $n", 'username' => $n, 'role' => $role, 'active' => 1, 'password' => $pw])['id'] ?? 0); call($W[$n], 'auth', 'login', ['username' => $n, 'password' => $pw]); }
$ph = 9000044400; $C = [];
$mk = function ($name, $tariff = 'LT-1A Domestic') use ($admin, &$ph, &$C) { $c = (int)call($admin, 'customers', 'save', ['name' => $name, 'phone' => (string)$ph++, 'tariff' => $tariff])['id']; $C[$name] = $c; return (int)call($admin, 'pipeline', 'start', ['customer_id' => $c, 'kw' => 3])['id']; };
$move = fn($p, $to, $x = [], $who = null) => call($who ?? $admin, 'pipeline', 'move', ['id' => $p, 'stage' => $to] + $x);
$on = function ($name) use ($admin, &$C) { foreach (call($admin, 'subsidy', 'list')['rows'] ?? [] as $r) if ((int)$r['customer_id'] === $C[$name]) return $r; return null; };
$missed = fn() => array_column(call($admin, 'subsidy', 'list')['missed'] ?? [], 'name');

$a = $mk('AI One'); $r = $move($a, 'Material delivery'); chk(!$r['subsidy'] && $on('AI One') === null, 'at the delivery step: not yet');
$r = $move($a, 'Structure installation'); $x = $on('AI One'); chk($r['subsidy'] === 1 && $x && $x['status'] === 'Waiting for net meter' && $x['status_date'] === date('Y-m-d'), 'material delivered: on the Subsidy list, waiting for the net meter');
chk((bool)$db->query("SELECT 1 FROM subsidy_log WHERE customer_id={$C['AI One']} AND note='Added automatically: the material is delivered'")->fetchColumn() && $db->query("SELECT subsidy_status FROM projects WHERE id=$a")->fetchColumn() === 'Waiting for net meter', 'with its history, and the project follows');
$r = $move($a, 'KSEB documents submission'); chk($r['subsidy'] === 0 && $on('AI One')['status'] === 'Waiting for net meter', 'electrical work done too: nothing twice');
$move($a, 'DISCOM net-meter commissioning'); $r = $move($a, 'Subsidy process'); chk($r['subsidy'] === 2 && $on('AI One')['status'] === 'Netmeter installed', 'net meter done: the status follows by itself');
call($admin, 'subsidy', 'set', ['customer_id' => $C['AI One'], 'status' => 'Subsidy redeemed']); $move($a, 'DISCOM net-meter commissioning'); $r = $move($a, 'Tax bill generation'); chk(!$r['subsidy'] && $on('AI One')['status'] === 'Subsidy redeemed', 'a status set by hand is never changed');
call($admin, 'subsidy', 'remove', ['customer_id' => $C['AI One']]); $move($a, 'Material delivery'); $r = $move($a, 'Subsidy process'); chk(!$r['subsidy'] && $on('AI One') === null && !in_array('AI One', $missed(), true), 'taken off by hand: never back by itself');

$b = $mk('AI Electric'); $move($b, 'Material delivery'); $r = $move($b, 'Electrical installation', ['skip' => 1]); chk(!$r['subsidy'] && $on('AI Electric') === null && !in_array('AI Electric', $missed(), true), 'delivery left for later: not added');
$r = $move($b, 'KSEB documents submission'); chk($r['subsidy'] === 1 && $on('AI Electric')['status'] === 'Waiting for net meter' && (bool)$db->query("SELECT 1 FROM subsidy_log WHERE customer_id={$C['AI Electric']} AND note LIKE '%electrical work is done'")->fetchColumn(), 'electrical work done: added');
$g = $mk('AI Later'); $move($g, 'Material delivery'); $move($g, 'Structure installation', ['skip' => 1]); $r = call($admin, 'pipeline', 'step_done', ['id' => $g, 'key' => 'delivery']); chk(($r['subsidy'] ?? 0) === 1 && $on('AI Later') !== null, 'a step left for later counts when it is marked done');
$move($g, 'DISCOM net-meter commissioning'); $move($g, 'Subsidy process', ['skip' => 1]); $w = $on('AI Later')['status']; $r = call($admin, 'pipeline', 'step_done', ['id' => $g, 'key' => 'netmeter']); chk($w === 'Waiting for net meter' && $r['subsidy'] === 2 && $on('AI Later')['status'] === 'Netmeter installed', 'the net meter marked done later: the same');
$j = $mk('AI Jump'); $r = $move($j, 'Tax bill generation'); chk(!$r['subsidy'], 'every step jumped over: left for later, so not added');
$c = $mk('AI Shop', 'LT-7 Commercial'); $move($c, 'Material delivery'); $r = $move($c, 'Structure installation'); $c2 = $mk('AI Office', 'LT-6 Non-domestic'); $move($c2, 'Material delivery'); $r2 = $move($c2, 'Structure installation');
chk(!$r['subsidy'] && !$r2['subsidy'], 'shops and offices are not added');
$d = $mk('AI Blank', ''); $move($d, 'Material delivery'); $r = $move($d, 'Structure installation'); call($admin, 'plant', 'save', ['customer_id' => $C['AI Blank'], 'data' => ['netmeter_on' => '2026-12-01']]); $move($d, 'DISCOM net-meter commissioning'); $move($d, 'Subsidy process'); chk($r['subsidy'] === 1 && $on('AI Blank')['status_date'] === '2026-12-01', 'no tariff typed: added; dated with the net meter day of Plant details');

/* from before: offered, not added */
$ids = []; foreach (['AI Old1' => 'Project completed', 'AI Old2' => 'Project completed', 'AI Old3' => 'DISCOM inspection', 'AI Old4' => 'Project completed'] as $n => $stg) { $p = $mk($n); $db->exec("UPDATE projects SET stage='$stg' WHERE id=$p"); $ids[$n] = $C[$n]; }
$m = $missed(); chk(count(array_intersect(array_keys($ids), $m)) === 4 && !in_array('AI Shop', $m, true) && $on('AI Old1') === null, 'customers already past those steps are offered on the Subsidy page');
chk(call($admin, 'subsidy', 'missed', ['ids' => []])['_code'] === 400 && call($admin, 'subsidy', 'missed', ['ids' => [$C['AI Shop']]])['_code'] === 400 && call($W['aiacc'], 'subsidy', 'missed', ['ids' => [$ids['AI Old1']]])['_code'] === 403, 'only those offered, and only with edit access');
$r = call($admin, 'subsidy', 'missed', ['ids' => [$ids['AI Old1']], 'status' => 'Subsidy disbursed']); chk($r['n'] === 1 && $on('AI Old1')['status'] === 'Subsidy disbursed', 'added at the status chosen');
call($admin, 'subsidy', 'missed', ['ids' => [$ids['AI Old3'], $ids['AI Old4']], 'status' => '']); chk($on('AI Old3')['status'] === 'Waiting for net meter' && $on('AI Old4')['status'] === 'Netmeter installed', 'or each by where its project is');
call($admin, 'subsidy', 'missed', ['ids' => [$ids['AI Old2']], 'skip' => 1]); chk($on('AI Old2') === null && !in_array('AI Old2', $missed(), true), 'not needed: not offered again');
chk((call($admin, 'subsidy', 'add', ['customer_id' => $ids['AI Old2']])['row']['status'] ?? '') === 'Netmeter installed', 'but can still be added by hand, as before');
chk((call($W['aiacc'], 'subsidy', 'list')['missed'] ?? null) === [], 'someone who only looks is not offered anything');

/* the service plan is only asked */
$bell = fn($who) => array_values(array_filter(call($who, 'disc', 'notifs')['rows'] ?? [], fn($n) => $n['kind'] === 'plan_ask'));
$n0 = (int)$db->query('SELECT COUNT(*) FROM amc_contracts')->fetchColumn(); $db->exec("UPDATE notifs SET seen=1 WHERE kind='plan_ask'");
$r = $move($d, 'Project completed'); chk(($r['plan']['id'] ?? 0) === $C['AI Blank'] && (int)$db->query('SELECT COUNT(*) FROM amc_contracts')->fetchColumn() === $n0 && $bell($admin) === [], 'completed: the one who may give a plan is asked, nothing is given by itself');
$pl = (int)$db->query('SELECT id FROM amc_plans WHERE hidden=0 ORDER BY id LIMIT 1')->fetchColumn(); $g = call($admin, 'service', 'amc_give', ['customer_ids' => [$C['AI Blank']], 'plan_id' => $pl, 'from' => 'today']); $move($d, 'Tax bill generation'); $r = $move($d, 'Project completed'); chk($g['added'] === 1 && $r['plan'] === null, 'with a plan already: not asked');
$now = call($admin, 'settings', 'get')['roles_now']; $old = $db->query("SELECT v FROM settings WHERE k='role_perms'")->fetchColumn(); $p = []; foreach ($now as $role => $v) if ($role !== 'admin') $p[$role] = $v; $p['engineer']['write'] = array_values(array_diff($p['engineer']['write'], ['service'])); call($admin, 'settings', 'save', ['key' => 'role_perms', 'value' => $p]);
$r = $move($b, 'Project completed', [], $W['aieng']); $x = $bell($admin); chk($r['_code'] === 200 && $r['plan'] === null && count($x) === 1 && str_contains($x[0]['text'], 'AI Electric'), 'completed by someone without Service desk edit: the admin gets a bell line');
if ($old === false) $db->exec("DELETE FROM settings WHERE k='role_perms'"); else $db->prepare("INSERT OR REPLACE INTO settings(k,v) VALUES('role_perms',?)")->execute([$old]);
$L = implode(',', $C); foreach (['subsidy_track', 'subsidy_log', 'amc_contracts', 'plant', 'projects'] as $t) $db->exec("DELETE FROM $t WHERE customer_id IN ($L)"); $db->exec("DELETE FROM customers WHERE id IN ($L)"); foreach ($U as $id) $db->exec("UPDATE users SET active=0 WHERE id=$id");
echo "\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
