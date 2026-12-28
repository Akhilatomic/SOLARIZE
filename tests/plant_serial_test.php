<?php
// A panel / inverter / meter serial belongs to one customer: plant/save, the import and the KSEB fill refuse one already saved for
// another customer (made-up customers). Usage: php tests/plant_serial_test.php http://localhost:8094 /path/to/crm.sqlite
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$dbPath = $argv[2] ?? '';
require_once __DIR__ . '/_onboard.php'; /* onb(): staff add customers with the approved quotation and plant cost */
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/psjar_' . $name . '_' . getmypid() . '.txt']; }
function call($who, $m, $a, $body = null, $qs = '') {
  global $base;
  $ch = curl_init("$base/api.php?m=$m&a=$a$qs");
  $h = ['X-Solarize: 1'];
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $who['jar'], CURLOPT_COOKIEFILE => $who['jar']]);
  if ($body !== null) { curl_setopt($ch, CURLOPT_POST, true); $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
  curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
  $txt = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  $j = json_decode((string)$txt, true); if (!is_array($j)) $j = ['_text' => $txt];
  $j['_code'] = $code; return $j;
}

$admin = actor('admin'); $ba = actor('ba');
$pw = 'Sunny2026pass';
call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
call($admin, 'admin', 'user_save', ['name' => 'Pia Partner', 'username' => 'piapartner', 'role' => 'ba', 'active' => 1, 'can_claim' => 0, 'password' => $pw]);
call($ba, 'auth', 'login', ['username' => 'piapartner', 'password' => $pw]);
$db = $dbPath && is_file($dbPath) ? new PDO('sqlite:' . $dbPath) : null; /* made by the first call */

$cust = fn($who, $name, $ph) => (int)(call($who, 'customers', 'save', ['name' => $name, 'phone' => $ph])['id'] ?? 0);
$a = $cust($admin, 'SERIAL OWNER A', '9000000301'); $b = $cust($admin, 'SERIAL OWNER B', '9000000302');
$inv = fn($s, $kw = '3') => [['make' => 'Solar Edge', 'type' => '', 'capacity' => $kw, 'serial' => $s]];
$save = fn($who, $cid, $data) => call($who, 'plant', 'save', ['customer_id' => $cid, 'data' => $data]);
$get = fn($cid) => call($admin, 'plant', 'get', [], "&customer_id=$cid")['data'] ?? [];

echo "plant details: a serial of another customer is refused\n";
$r = $save($admin, $a, ['inverters' => $inv('ST4323-TEST0001-DB'), 'panels' => [['make' => 'P', 'wattage' => '550', 'serial' => 'PNL-A-1']], 'meter_serial' => 'MTR-A-1']);
chk(!empty($r['ok']), 'customer A saves its inverter, panel and meter serials');
$r = $save($admin, $b, ['inverters' => $inv('ST4323-TEST0001-DB', '5')]);
chk($r['_code'] === 400 && str_contains($r['error'] ?? '', 'ST4323-TEST0001-DB') && str_contains($r['error'] ?? '', 'SERIAL OWNER A (Inverter 1)'), 'B cannot save the same inverter serial: ' . ($r['error'] ?? ''));
chk(($get($b)['inverters'] ?? []) === [], 'nothing was saved for B');
$r = $save($admin, $b, ['inverters' => $inv(' st4323 test0001db ')]);
chk($r['_code'] === 400, 'case, spaces and dashes do not hide the same serial');
$r = $save($admin, $b, ['panels' => [['make' => 'P', 'wattage' => '550', 'serial' => 'pnl-a-1']]]);
chk($r['_code'] === 400 && str_contains($r['error'] ?? '', '(Panel 1)'), 'a panel serial of A is refused for B');
$r = $save($admin, $b, ['inverters' => $inv('MTR-A-1')]);
chk($r['_code'] === 400 && str_contains($r['error'] ?? '', '(Meter)'), "A's meter serial is refused as B's inverter");
$r = $save($admin, $b, ['meter_serial' => 'MTR-A-1']);
chk($r['_code'] === 400, "A's meter serial is refused as B's meter");
$r = $save($admin, $b, ['inverters' => $inv('ST4323-TEST0002-DB', '5'), 'meter_serial' => 'MTR-B-1']);
chk(!empty($r['ok']) && ($get($b)['inverters'][0]['serial'] ?? '') === 'ST4323-TEST0002-DB', 'B saves its own serials');
$r = $save($admin, $a, ['inverters' => $inv('ST4323-TEST0001-DB'), 'panel_count' => '6']);
chk(!empty($r['ok']), 'A saves again with its own serial unchanged');

echo "\na duplicate saved before the check does not block other edits\n";
if ($db) {
  $row = $db->query("SELECT data FROM plant WHERE customer_id=$b")->fetchColumn(); $d = json_decode($row, true);
  $d['inverters'][0]['serial'] = 'ST4323-TEST0001-DB'; $st = $db->prepare('UPDATE plant SET data=? WHERE customer_id=?'); $st->execute([json_encode($d), $b]);
  $r = $save($admin, $b, ['inverters' => $get($b)['inverters'], 'panel_count' => '9']);
  chk(!empty($r['ok']), 'B, already holding the duplicate, can still save its plant');
  $r = $save($admin, $a, ['inverters' => $inv('ST4323-TEST0001-DB'), 'panel_count' => '7']);
  chk(!empty($r['ok']), 'and so can A');
  $r = $save($admin, $b, ['inverters' => $inv('ST4323-TEST0002-DB', '5')]);
  chk(!empty($r['ok']) && ($get($b)['inverters'][0]['serial'] ?? '') === 'ST4323-TEST0002-DB', 'B corrects the wrong serial');
} else chk(true, 'skipped (no database path)');

echo "\na business associate is not told whose plant holds the serial\n";
$c = (int)(onb($ba, 'customers', 'save', ['name' => 'BA OWN CUSTOMER', 'phone' => '9000000303'])['id'] ?? 0);
$r = $save($ba, $c, ['inverters' => $inv('ST4323-TEST0001-DB')]);
chk($r['_code'] === 400 && str_contains($r['error'] ?? '', 'another customer') && !str_contains($r['error'] ?? '', 'SERIAL OWNER A'), 'refused without naming the customer: ' . ($r['error'] ?? ''));

echo "\nKSEB papers: another customer's meter no. is not copied to the profile\n";
$k = call($admin, 'kseb', 'save', ['customer_id' => $b, 'doc' => 'agr', 'data' => ['meter_no' => 'MTR-A-1'], 'fill' => [['k' => 'meter_no', 't' => 'p', 'col' => 'meter_serial', 'v' => 'MTR-A-1']]]);
chk($k['_code'] === 200 && ($get($b)['meter_serial'] ?? '') === 'MTR-B-1', "the document is saved and B's meter no. is kept");
$k = call($admin, 'kseb', 'save', ['customer_id' => $b, 'doc' => 'agr', 'data' => ['meter_no' => 'MTR-B-2'], 'fill' => [['k' => 'meter_no', 't' => 'p', 'col' => 'meter_serial', 'v' => 'MTR-B-2']]]);
chk(($get($b)['meter_serial'] ?? '') === 'MTR-B-2', 'a new meter no. of its own is copied');

echo "\na hybrid system has two energy meters\n";
$m2 = $get($b)['meter2_serial'] ?? '';
$r = $save($admin, $a, ['system_type' => 'Hybrid', 'meter2_make' => 'L&T', 'meter2_serial' => 'MTR-A-2', 'meter2_reading' => '0']);
chk(!empty($r['ok']) && ($get($a)['meter2_serial'] ?? '') === 'MTR-A-2' && ($get($a)['meter2_make'] ?? '') === 'L&T' && ($get($a)['meter2_reading'] ?? '') === '0' && ($get($a)['meter_serial'] ?? '') === 'MTR-A-1', 'the second meter is saved beside the first');
$r = $save($admin, $a, ['meter2_serial' => 'mtr a 1']);
chk($r['_code'] === 400 && str_contains($r['error'] ?? '', 'Both energy meters') && ($get($a)['meter2_serial'] ?? '') === 'MTR-A-2', 'the same serial for both meters is refused');
$r = $save($admin, $b, ['meter_serial' => 'mtr-a-2']);
chk($r['_code'] === 400 && str_contains($r['error'] ?? '', 'SERIAL OWNER A (Meter 2)'), "another customer's second meter is refused: " . ($r['error'] ?? ''));
$f2 = fn($v) => call($admin, 'kseb', 'save', ['customer_id' => $b, 'doc' => 'agr', 'data' => ['meter2_no' => $v], 'fill' => [['k' => 'meter2_no', 't' => 'p', 'col' => 'meter2_serial', 'v' => $v]]]);
$f2('MTR-A-2'); $x1 = $get($b)['meter2_serial'] ?? ''; $f2('MTR-B-2'); $x2 = $get($b)['meter2_serial'] ?? ''; $f2('MTR-B-3'); $x3 = $get($b)['meter2_serial'] ?? '';
chk([$x1, $x2, $x3] === [$m2, $m2, 'MTR-B-3'], 'the agreement fills the second meter, but not with a serial already used');
$save($admin, $b, ['meter2_serial' => '']); $save($admin, $a, ['meter2_serial' => '', 'meter2_make' => '', 'meter2_reading' => '']);
chk(($get($a)['meter2_serial'] ?? '') === '', 'and it can be removed');

echo "\nimport: a record with another customer's serial is skipped\n";
$rec = fn($n, $name, $cons, $inverter) => ['ref' => "Folder $n", 'customer' => ['name' => $name, 'phone' => "90000004$n$n", 'consumer_no' => $cons],
  'project' => ['kw' => '3', 'application_no' => "NP-SERIAL-$n"], 'plant' => ['capacity' => '3', 'inverters' => [['make' => 'Solar Edge', 'type' => '', 'capacity' => '3', 'serial' => $inverter]]]];
$file = ['kind' => 'solarize-customer-import', 'version' => 1, 'customers' => [$rec(1, 'IMPORT CLASH', '1146910003001', 'st4323-test0001-db'), $rec(2, 'IMPORT FINE', '1146910003002', 'ST4323-TEST0003-DB')]];
$p = call($admin, 'import', 'preview', $file);
chk(($p['rows'][0]['action'] ?? '') === 'skip' && str_contains(implode(' ', $p['rows'][0]['problems'] ?? []), 'SERIAL OWNER A'), 'preview skips the clashing record');
chk(($p['rows'][1]['action'] ?? '') === 'new', 'and keeps the other');
$x = call($admin, 'import', 'run', $file);
chk(($x['rows'][0]['action'] ?? '') === 'skip' && ($x['rows'][1]['action'] ?? '') === 'new', 'the run does the same');
if ($db) chk(!$db->query("SELECT 1 FROM customers WHERE name='IMPORT CLASH'")->fetchColumn(), 'no customer was made for the skipped record');

echo "\nService desk › Duplicate serials (plant/dups)\n";
$d0 = call($admin, 'plant', 'dups');
chk($d0['_code'] === 200 && ($d0['groups'] ?? null) === [], 'no duplicates yet: an empty list');
chk(($d0['checked']['inverters'] ?? 0) >= 3 && ($d0['checked']['plants'] ?? 0) >= 3, 'it says how many serials it checked');
if ($db) {
  /* duplicates saved before the check (written straight into the database, as plant/save now refuses them) */
  $put = function ($cid, $mut) use ($db) { $row = $db->query('SELECT data FROM plant WHERE customer_id=' . (int)$cid)->fetchColumn(); $d = $row ? json_decode($row, true) : ['panels' => [], 'inverters' => []];
    $mut($d); $db->prepare('INSERT INTO plant(customer_id,data,updated,updated_by) VALUES(?,?,CURRENT_TIMESTAMP,?) ON CONFLICT(customer_id) DO UPDATE SET data=excluded.data')->execute([$cid, json_encode($d), 'Test']); };
  $put($b, function (&$d) { $d['inverters'][0]['serial'] = 'st4323 test0001db'; });                                        // B holds A's inverter serial, typed differently
  $put($b, function (&$d) { $d['panels'] = [['make' => 'P', 'wattage' => '550', 'serial' => 'PNL-B-1'], ['make' => 'P', 'wattage' => '550', 'serial' => 'PNL-B-1']]; }); // twice in B's plant
  $put($c, function (&$d) { $d['panels'] = [['make' => 'P', 'wattage' => '550', 'serial' => 'PNL-A-1']]; });               // the BA's customer holds A's panel serial
  $g = call($admin, 'plant', 'dups')['groups'] ?? [];
  $by = []; foreach ($g as $x) $by[strtolower(str_replace([' ', '-'], '', $x['serial']))] = $x;
  $iv = $by['st4323test0001db'] ?? null;
  chk(count($g) === 3, 'three duplicates found: ' . implode(', ', array_column($g, 'serial')));
  chk($iv && $iv['kind'] === 'Inverter' && $iv['where'] === 'customers' && $iv['customers'] === 2, 'the inverter serial saved for two customers');
  chk($iv && array_column($iv['copies'], 'name') === ['SERIAL OWNER A', 'SERIAL OWNER B'] && array_column($iv['copies'], 'serial') === ['ST4323-TEST0001-DB', 'st4323 test0001db'], 'both copies, each as it was typed');
  chk($iv && $iv['copies'][1]['item'] === 'Inverter' && $iv['copies'][1]['no'] === 1 && $iv['copies'][1]['detail'] === 'Solar Edge · 5 kW', "with the inverter's number, make and size");
  chk(($by['pnlb1']['where'] ?? '') === 'plant' && count($by['pnlb1']['copies'] ?? []) === 2 && array_column($by['pnlb1']['copies'], 'no') === [1, 2], 'a panel serial typed twice in one plant');
  chk(($by['pnla1']['kind'] ?? '') === 'Panel' && ($by['pnla1']['where'] ?? '') === 'customers', "a panel serial in two customers' plants");
  chk(($g[0]['kind'] ?? '') === 'Inverter' && ($g[2]['where'] ?? '') === 'plant', 'across customers first, inverters before panels');
  $bg = call($ba, 'plant', 'dups')['groups'] ?? [];
  chk(count($bg) === 1 && ($bg[0]['serial'] ?? '') === 'PNL-A-1', "a business associate sees only the duplicates of their own customers");
  $names = array_column($bg[0]['copies'] ?? [], 'name'); $ids = array_column($bg[0]['copies'] ?? [], 'customer_id');
  chk(in_array('BA OWN CUSTOMER', $names, true) && in_array('Another customer', $names, true) && !in_array('SERIAL OWNER A', $names, true) && in_array(null, $ids, true), "and not whose the other copy is");
  /* corrected: the list shrinks */
  $put($b, function (&$d) { $d['inverters'][0]['serial'] = 'ST4323-TEST0002-DB'; $d['panels'][1]['serial'] = 'PNL-B-2'; });
  $put($c, function (&$d) { $d['panels'][0]['serial'] = 'PNL-C-1'; });
  chk((call($admin, 'plant', 'dups')['groups'] ?? null) === [], 'once corrected, the list is empty again');
} else chk(true, 'skipped (no database path)');
$ns = actor('nosession');
chk(call($ns, 'plant', 'dups')['_code'] === 401, 'not signed in: refused');

echo "\nPlant details editor: who else has a serial, as it is typed (plant/check_serials)\n";
$al0 = $db ? (int)$db->query('SELECT COUNT(*) FROM audit_log')->fetchColumn() : 0;
$o = call($admin, 'plant', 'check_serials', ['customer_id' => $b, 'serials' => ['st4323 test0001db', 'PNL-A-1', 'mtr-a-1', 'NEW-SERIAL-1', 'ST4323-TEST0002-DB', '']]);
$ow = $o['owners'] ?? []; $ks = array_keys($ow); sort($ks);
chk($o['_code'] === 200 && $ks === ['mtra1', 'pnla1', 'st4323test0001db'], 'only the serials in other customers\' plants come back: ' . implode(', ', array_keys($ow)));
chk(($ow['st4323test0001db'][0] ?? null) === ['customer_id' => $a, 'name' => 'SERIAL OWNER A', 'what' => 'Inverter 1'], 'with the customer and which inverter');
chk(($ow['pnla1'][0]['what'] ?? '') === 'Panel 1' && ($ow['mtra1'][0]['what'] ?? '') === 'Meter', 'panels and the meter too');
chk(!isset($ow['st4323test0002db']), "the customer's own serial is not a warning");
$e = call($admin, 'plant', 'check_serials', ['customer_id' => $b, 'serials' => []]);
chk($e['_code'] === 200 && ($e['owners'] ?? null) === [], 'nothing to check: an empty answer');
$bo = call($ba, 'plant', 'check_serials', ['customer_id' => $c, 'serials' => ['ST4323-TEST0001-DB']])['owners'] ?? [];
chk(($bo['st4323test0001db'][0] ?? null) === ['customer_id' => null, 'name' => 'another customer', 'what' => ''], 'a business associate is not told whose it is');
chk(call($ba, 'plant', 'check_serials', ['customer_id' => $a, 'serials' => ['X']])['_code'] === 404, "nor may they check another customer's plant");
if ($db) chk((int)$db->query('SELECT COUNT(*) FROM audit_log')->fetchColumn() === $al0, 'checking adds nothing to the audit log');

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
