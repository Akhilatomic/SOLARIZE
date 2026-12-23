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

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
