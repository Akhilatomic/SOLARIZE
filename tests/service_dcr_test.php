<?php
// Service desk › Completed work: customers by DCR certificate date — service/dcr_list, service/dcr_save, the one-time copy of the DCR
// certificate from the folder-import notes, the New ticket search order, and who may see / add what. Made-up data only.
// Usage: php tests/service_dcr_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$dbPath = $argv[2] ?? '';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/dcrjar_' . $name . '_' . getmypid() . '.txt']; }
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
echo "Service desk: Completed work (DCR certificate date)\n";
call(actor('warm'), 'auth', 'status');
if ($dbPath === '' || !is_file($dbPath)) { echo "  FAIL needs the sqlite path\n"; exit(1); }
date_default_timezone_set('Asia/Kolkata');
$admin = actor('admin'); $sal = actor('sal'); $acc = actor('acc'); $ba = actor('ba'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$mk = fn($n, $u, $role) => (int)(call($admin, 'admin', 'user_save', ['name' => $n, 'username' => $u, 'role' => $role, 'active' => 1, 'password' => $pw])['id'] ?? 0);
$mk('Dee Sales', 'dcrsal', 'sales'); $mk('Dee Accounts', 'dcracc', 'accounts'); $mk('Dee Partner', 'dcrba', 'ba');
$ok = true; foreach ([[$sal, 'dcrsal'], [$acc, 'dcracc'], [$ba, 'dcrba']] as [$who, $u]) $ok = $ok && call($who, 'auth', 'login', ['username' => $u, 'password' => $pw])['_code'] === 200;
chk($ok, 'sales, accounts and BA signed in');
call($admin, 'service', 'boot'); /* the Service desk tables */
$db = new PDO('sqlite:' . $dbPath); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC); $db->exec('PRAGMA busy_timeout=5000');
$one = fn($sql, $a = []) => ($s = $db->prepare($sql)) && $s->execute($a) ? $s->fetchColumn() : null;
$db->exec("DELETE FROM settings WHERE k='svc_dcr_v1'");
$cust = function ($name, $notes = '') use ($db) { $s = $db->prepare('INSERT INTO customers(name,phone,district,notes) VALUES(?,?,?,?)'); $s->execute([$name, '90000' . rand(10000, 99999), 'Testpuram', $notes]); return (int)$db->lastInsertId(); };
$proj = function ($cid, $stage, $notes = '', $kw = 3) use ($db) { $s = $db->prepare('INSERT INTO projects(customer_id,title,kw,stage,notes) VALUES(?,?,?,?,?)'); $s->execute([$cid, 'Rooftop test', $kw, $stage, $notes]); return (int)$db->lastInsertId(); };
$plant = function ($cid, array $d) use ($db) { $s = $db->prepare("INSERT INTO plant(customer_id,data,updated,updated_by) VALUES(?,?,CURRENT_TIMESTAMP,'test')"); $s->execute([$cid, json_encode($d + ['panels' => [], 'inverters' => []])]); };

/* A: imported — the DCR only in the customer notes; B: only in the project notes, no plant row yet; C: has a DCR date, older notes
   must not overwrite it; D: work done (DISCOM inspection), no DCR; E: not installed yet (not listed); F: installation date only */
$A = $cust('Dcrtest Alpha', "Added on 11-11-2026 from the customer folder \"alpha\" · DCR certificate 1111-2222-3333-4444 dated 03-09-2026.\nInvoice 39 dated 02-09-2026.");
$plant($A, ['capacity' => '3.3', 'installed_on' => '2026-09-03']); $pA = $proj($A, 'Project completed', 'DCR 1111-2222-3333-4444 (03-09-2026)');
$B = $cust('Dcrtest Beta'); $proj($B, 'Project completed', 'DCR 5555-6666-7777-8888 (20-09-2026)', 4);
$C = $cust('Dcrtest Gamma', 'DCR certificate 9999-0000-1111-2222 dated 01-01-2026.'); $plant($C, ['dcr_date' => '2026-10-01', 'dcr_no' => '1212-3434-5656-7878']); $proj($C, 'Project completed');
$D = $cust('Dcrtest Delta'); $proj($D, 'DISCOM inspection');
$E = $cust('Dcrtest Eps', 'Talked about a DCR panel'); $proj($E, 'Material delivery');
$F = $cust('Dcrtest Phi'); $plant($F, ['installed_on' => '2026-11-10', 'panel_make' => 'Test Panel']);
$db->prepare("INSERT INTO tickets(no,customer_id,title,status,priority,source,category) VALUES('SRV-T1',?,'Test fault','Open','Normal','Call','Other')")->execute([$A]);
$db->prepare("INSERT INTO tickets(no,customer_id,title,status,priority,source,category) VALUES('SRV-T2',?,'Old fault','Closed','Normal','Call','Other')")->execute([$A]);
$db->prepare("INSERT INTO services(project_id,customer_id,date,type,status) VALUES(?,?,'2026-11-30','Panel cleaning','Done')")->execute([$pA, $A]);
$db->prepare("INSERT INTO services(project_id,customer_id,date,type,status) VALUES(?,?,'2026-12-20','Panel cleaning','Scheduled')")->execute([$pA, $A]);

/* who may see it */
chk(call($ba, 'service', 'dcr_list')['_code'] === 403, 'BA: no Completed work');
$l = call($acc, 'service', 'dcr_list');
chk($l['_code'] === 200 && (int)$l['can_dcr'] === 0, 'accounts: can read the list, cannot add DCR dates');
$l = call($sal, 'service', 'dcr_list');
chk($l['_code'] === 200 && (int)$l['can_dcr'] === 1 && $l['today'] === date('Y-m-d'), 'sales: the list, may add DCR dates');
$by = []; foreach ($l['rows'] ?? [] as $x) $by[$x['id']] = $x;

/* the one-time copy from the notes */
chk(($by[$A]['dcr_date'] ?? '') === '2026-09-03' && ($by[$A]['dcr_no'] ?? '') === '1111-2222-3333-4444', 'imported customer: DCR date and no. copied from the customer notes');
chk(($by[$B]['dcr_date'] ?? '') === '2026-09-20' && ($by[$B]['dcr_no'] ?? '') === '5555-6666-7777-8888', 'DCR copied from the project notes when the customer notes have none');
$bd = json_decode((string)$one('SELECT data FROM plant WHERE customer_id=?', [$B]), true) ?: [];
chk(($bd['dcr_date'] ?? '') === '2026-09-20' && (float)($bd['capacity'] ?? 0) === 4.0 && (float)($by[$B]['kw'] ?? 0) === 4.0, 'a new plant row starts from the project (capacity 4 kW) like Plant details does');
chk(($by[$C]['dcr_date'] ?? '') === '2026-10-01' && ($by[$C]['dcr_no'] ?? '') === '1212-3434-5656-7878', 'a DCR date already in Plant details is never overwritten by the notes');
$ad = json_decode((string)$one('SELECT data FROM plant WHERE customer_id=?', [$A]), true) ?: [];
chk(($ad['installed_on'] ?? '') === '2026-09-03' && ($ad['capacity'] ?? '') === '3.3', 'the other plant details stay as they were');
chk((bool)$one("SELECT 1 FROM settings WHERE k='svc_dcr_v1'"), 'the copy is flagged as done');
$db->prepare('UPDATE customers SET notes=? WHERE id=?')->execute(['DCR certificate 4444-3333-2222-1111 dated 05-11-2026.', $D]);
$l2 = call($sal, 'service', 'dcr_list'); $by2 = []; foreach ($l2['rows'] ?? [] as $x) $by2[$x['id']] = $x;
chk(isset($by2[$D]) && ($by2[$D]['dcr_date'] ?? 'x') === '', 'the copy runs once only (notes written later are not read)');

/* who is listed */
chk(isset($by[$D]) && $by[$D]['dcr_date'] === '' && $by[$D]['stage'] === 'DISCOM inspection', 'work done without a DCR date: listed, no date (DCR date not entered)');
chk(!isset($by[$E]), 'a project still at Material delivery is not listed');
chk(isset($by[$F]) && $by[$F]['dcr_date'] === '' && $by[$F]['done_on'] === '2026-11-10', 'an installation date alone lists the customer, with the date to show');
chk(($by[$A]['open_tickets'] ?? -1) === 1 && ($by[$A]['last_service'] ?? '') === '2026-11-30', 'open tickets (closed ones left out) and the last finished service visit');
chk(($by[$B]['open_tickets'] ?? -1) === 0 && ($by[$B]['last_service'] ?? 'x') === '', 'no tickets, no service yet');
chk(abs((float)($by[$A]['kw'] ?? 0) - 3.3) < 0.001, 'capacity from Plant details');

/* Add DCR date */
chk(call($sal, 'service', 'dcr_save', null, "&customer_id=$D&dcr_date=2026-11-25")['_code'] === 405, 'saving by GET is refused');
chk(call($acc, 'service', 'dcr_save', ['customer_id' => $D, 'dcr_date' => '2026-11-25'])['_code'] === 403, 'accounts cannot add a DCR date');
$bs = call($ba, 'service', 'dcr_save', ['customer_id' => $D, 'dcr_date' => '2026-11-25'])['_code']; chk(in_array($bs, [403, 404], true), "BA cannot add a DCR date ($bs: the BA row guard answers first)");
chk(call($sal, 'service', 'dcr_save', ['customer_id' => $D, 'dcr_date' => 'soon'])['_code'] === 400, 'a date that is not a date is refused');
chk(call($sal, 'service', 'dcr_save', ['customer_id' => $D, 'dcr_date' => date('Y-m-d', strtotime('+3 days'))])['_code'] === 400, 'a date in the future is refused');
chk(call($sal, 'service', 'dcr_save', ['customer_id' => 999999, 'dcr_date' => '2026-11-25'])['_code'] === 404, 'unknown customer');
$s = call($sal, 'service', 'dcr_save', ['customer_id' => $D, 'dcr_date' => '25-11-2026', 'dcr_no' => ' 1234-5678-9012-3456 ']);
chk($s['_code'] === 200 && ($s['row']['dcr_date'] ?? '') === '2026-11-25' && ($s['row']['dcr_no'] ?? '') === '1234-5678-9012-3456', 'sales adds a DCR date (dd-mm-yyyy read too) and the row comes back');
$s = call($sal, 'service', 'dcr_save', ['customer_id' => $F, 'dcr_date' => '2026-11-12']);
$fd = json_decode((string)$one('SELECT data FROM plant WHERE customer_id=?', [$F]), true) ?: [];
chk($s['_code'] === 200 && ($fd['dcr_date'] ?? '') === '2026-11-12' && ($fd['installed_on'] ?? '') === '2026-11-10' && ($fd['panel_make'] ?? '') === 'Test Panel' && !isset($fd['dcr_no']), 'only the DCR date changes in Plant details (no number sent = none written)');
chk((bool)$one("SELECT 1 FROM audit_log WHERE entity='customers' AND entity_id=? AND action='plant' AND detail LIKE 'DCR certificate date 25-11-2026%'", [$D]), 'the change is in the customer timeline');
$g = call($sal, 'plant', 'get', null, "&customer_id=$D");
chk(($g['data']['dcr_date'] ?? '') === '2026-11-25' && ($g['data']['dcr_no'] ?? '') === '1234-5678-9012-3456', 'Plant details shows the DCR date and no.');
$p = call($sal, 'plant', 'save', ['customer_id' => $E, 'data' => ['dcr_date' => '2026-12-01', 'dcr_no' => '7777-8888-9999-0000']]);
$l3 = call($sal, 'service', 'dcr_list'); $by3 = []; foreach ($l3['rows'] ?? [] as $x) $by3[$x['id']] = $x;
chk($p['_code'] === 200 && ($by3[$E]['dcr_date'] ?? '') === '2026-12-01', 'a DCR date typed in Plant details lists the customer (even before the project moves on)');

/* the New ticket search: newest DCR first, with the date */
$f = call($sal, 'service', 'cust_find', null, '&q=Dcrtest');
$ids = array_map(fn($x) => (int)$x['id'], $f['rows'] ?? []);
chk($f['_code'] === 200 && array_slice($ids, 0, 6) === [$E, $D, $F, $C, $B, $A], 'customer search: newest DCR date first (' . implode(',', array_slice($ids, 0, 6)) . ')');
chk(($f['rows'][0]['dcr_date'] ?? '') === '2026-12-01' && isset($f['rows'][0]['projects']), 'each result carries its DCR date and projects');
$f = call($sal, 'service', 'cust_find', null, "&id=$A");
chk(($f['rows'][0]['dcr_date'] ?? '') === '2026-09-03', 'one customer by id carries the DCR date too');

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
