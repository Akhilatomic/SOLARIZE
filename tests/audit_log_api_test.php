<?php
// Audit log: every change by every user, field changes, 20 days, seen by admin / assistant manager / people the admin ticks.
// Usage: php tests/audit_log_api_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$dbPath = $argv[2] ?? '';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/aljar_' . $name . '_' . getmypid() . '.txt']; }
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

echo "Audit log\n";
call(actor('boot'), 'auth', 'status'); /* the first request makes the database */
if ($dbPath === '' || !is_file($dbPath)) { echo "  FAIL needs the sqlite path\n"; exit(1); }
date_default_timezone_set('Asia/Kolkata');
$pw = 'Sunny2026pass';
$admin = actor('admin'); $am = actor('am'); $sales = actor('sales'); $ba = actor('ba');
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$mk = function ($who, $name, $user, $role) use ($admin, $pw) {
  $id = (int)(call($admin, 'admin', 'user_save', ['name' => $name, 'username' => $user, 'role' => $role, 'active' => 1, 'password' => $pw])['id'] ?? 0);
  return $id && call($who, 'auth', 'login', ['username' => $user, 'password' => $pw])['_code'] === 200 ? $id : 0;
};
$amId = $mk($am, 'Asha Manager', 'ashaam', 'assistant_manager'); $sId = $mk($sales, 'Sanu Sales', 'sanusales', 'sales'); $bId = $mk($ba, 'Bala Partner', 'balaba', 'ba');
chk($amId && $sId && $bId, 'assistant manager, sales and BA signed in');
$db = new PDO('sqlite:' . $dbPath); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC); $db->exec('PRAGMA busy_timeout=5000');
$one = function ($sql, $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); return $s->fetch(); };
$cnt = fn() => (int)$db->query('SELECT COUNT(*) FROM audit_log')->fetchColumn();
$day = date('Y-m-d');
$list = fn($who, $d = null) => call($who, 'alog', 'list', null, '&day=' . ($d ?? $day));
$find = fn($L, $f) => array_values(array_filter($L['rows'] ?? [], $f));

/* sign-in lines carry who, role and the call */
$li = $one("SELECT * FROM audit_log WHERE action='login' AND uid=? ORDER BY id DESC", [$sId]);
chk($li && $li['role'] === 'sales' && $li['m'] === 'auth' && $li['a'] === 'login', 'a sign-in line has the user id, role and call');

/* a new lead (its own audit line, no second line) */
$n0 = $cnt();
$lid = (int)(call($sales, 'leads', 'save', ['name' => 'Ravi Test', 'phone' => '9000011111', 'status' => 'New', 'budget' => 100000, 'lead_type' => 'own'])['id'] ?? 0);
chk($lid > 0, 'sales added a lead');
chk($cnt() === $n0 + 1, 'adding a lead writes exactly one line (' . ($cnt() - $n0) . ')');
$c1 = $one("SELECT * FROM audit_log WHERE action='create' AND entity='leads' AND entity_id=?", [$lid]);
chk($c1 && (int)$c1['uid'] === $sId && $c1['m'] === 'leads' && $c1['a'] === 'save' && (int)$c1['auto'] === 0, 'the lead line is the module\'s own, with the user and call');

/* editing it: the field changes, old → new */
$L = call($sales, 'leads', 'get', null, "&id=$lid");
$L['phone'] = '9000022222'; $L['budget'] = 150000; unset($L['_code']);
$n0 = $cnt();
chk(call($sales, 'leads', 'save', $L)['_code'] === 200, 'sales edited the lead');
$u1 = $one("SELECT * FROM audit_log WHERE action='update' AND entity='leads' AND entity_id=? ORDER BY id DESC", [$lid]);
$chg = json_decode((string)($u1['chg'] ?? ''), true) ?: [];
$byF = []; foreach ($chg as $x) $byF[$x[0]] = $x;
chk($cnt() === $n0 + 1, 'the edit writes one line');
chk(isset($byF['phone']) && $byF['phone'][1] === '9000011111' && $byF['phone'][2] === '9000022222', 'the line shows the phone change old → new');
chk(!isset($byF['updated']) && !isset($byF['name']), 'unchanged fields and timestamps are not listed');

/* a call with no audit line of its own (a note) still gets one, folded when repeated */
$n0 = $cnt();
call($sales, 'notes', 'add', ['entity' => 'leads', 'entity_id' => $lid, 'text' => 'Called, will visit']);
$nt = $one("SELECT * FROM audit_log WHERE m='notes' AND a='add' ORDER BY id DESC");
chk($cnt() === $n0 + 1 && $nt && (int)$nt['auto'] === 1 && $nt['entity'] === 'leads' && (int)$nt['entity_id'] === $lid && $nt['detail'] === 'Ravi Test', 'a note (no audit line of its own) is recorded, on the lead, with its name');
call($sales, 'notes', 'add', ['entity' => 'leads', 'entity_id' => $lid, 'text' => 'Second note']);
$nt2 = $one('SELECT * FROM audit_log WHERE id=?', [$nt['id']]);
chk($cnt() === $n0 + 1 && (int)$nt2['n'] === 2, 'the same call on the same record within 5 minutes folds into one line (n=2)');

/* reads and refused calls write nothing */
$n0 = $cnt();
call($sales, 'customers', 'list', []); call($sales, 'leads', 'get', null, "&id=$lid"); call($sales, 'admin', 'user_save', ['name' => 'X', 'username' => 'xx', 'role' => 'sales', 'password' => $pw]);
chk($cnt() === $n0, 'lists, look-ups and refused calls add no line (' . ($cnt() - $n0) . ')');

/* opening a lead (…&open=1, sent by the page when the person goes to it) is recorded; refreshes are not */
$n0 = $cnt();
call($sales, 'leads', 'get', null, "&id=$lid&open=1");
$vw = $one("SELECT * FROM audit_log WHERE action='view' AND entity='leads' AND entity_id=? ORDER BY id DESC", [$lid]);
chk($cnt() === $n0 + 1 && $vw && (int)$vw['uid'] === $sId && $vw['detail'] === 'Ravi Test' && (int)$vw['auto'] === 1 && $vw['m'] === 'leads' && $vw['a'] === 'open', 'opening a lead is recorded with who and the lead name');
call($sales, 'leads', 'get', null, "&id=$lid&open=1");
chk($cnt() === $n0 + 1 && (int)$one('SELECT n FROM audit_log WHERE id=?', [$vw['id']])['n'] === 2, 'opening it again within 5 minutes folds (n=2)');
call($sales, 'leads', 'get', null, "&id=$lid");
chk($cnt() === $n0 + 1, 'a refresh (no open flag) adds nothing');

/* a customer: ID numbers are never stored, only "changed" */
$cid = (int)(call($admin, 'customers', 'save', ['name' => 'Meera Test', 'phone' => '9000033333', 'lead_type' => 'office'])['id'] ?? 0);
chk($cid > 0, 'admin added a customer');
$r = call($admin, 'profile', 'page_save', ['customer_id' => $cid, 'page' => 'contact', 'data' => ['aadhaar_no' => '123412341234', 'pan_no' => 'ABCDE1234F', 'email' => 'meera@example.com']]);
chk($r['_code'] === 200, 'admin saved the personal page');
$pg = $one("SELECT * FROM audit_log WHERE entity='customers' AND entity_id=? AND m='profile' ORDER BY id DESC", [$cid]);
$pc = []; foreach (json_decode((string)($pg['chg'] ?? ''), true) ?: [] as $x) $pc[$x[0]] = $x;
chk(isset($pc['aadhaar_no']) && $pc['aadhaar_no'][1] === null && $pc['aadhaar_no'][2] === null && isset($pc['pan_no']) && $pc['pan_no'][2] === null, 'Aadhaar / PAN changes are recorded as "changed", without the numbers');
chk(isset($pc['email']) && $pc['email'][2] === 'meera@example.com', 'other profile fields show old → new');
call($admin, 'customers', 'get', null, "&id=$cid&open=1");
chk((bool)$one("SELECT 1 FROM audit_log WHERE action='view' AND entity='customers' AND entity_id=? AND detail='Meera Test'", [$cid]), 'opening a customer page is recorded');
$n0 = $cnt(); $r = call($ba, 'customers', 'get', null, "&id=$cid&open=1");
chk($r['_code'] === 404 && $cnt() === $n0, 'a refused open (a BA, not their customer) is not recorded');
chk(strpos((string)$db->query('SELECT GROUP_CONCAT(chg) FROM audit_log')->fetchColumn(), '123412341234') === false, 'the Aadhaar number is nowhere in the log');

/* who can see it */
$A = $list($admin);
chk($A['_code'] === 200 && count($A['days'] ?? []) === 20 && ($A['days'][0]['d'] ?? '') === $day && ($A['days'][0]['n'] ?? 0) > 0, 'admin: the 20 days with counts, today first');
chk(count($find($A, fn($x) => $x['action'] === 'update' && $x['entity'] === 'leads')) >= 1 && ($A['rows'][0]['name'] ?? '') !== '', 'admin: today\'s lines with names');
chk(count($find($A, fn($x) => $x['action'] === 'view')) === 2, 'opens are listed (one lead folded ×2, one customer)');
chk($list($am)['_code'] === 200, 'assistant manager can see the log (default)');
chk($list($sales)['_code'] === 403 && $list($ba)['_code'] === 403, 'sales and BA cannot');
chk(!in_array('auditlog', call($sales, 'auth', 'status')['user']['read'] ?? []), 'sales has no Audit log in the menu');
chk(call($am, 'alog', 'people')['_code'] === 403 && call($am, 'alog', 'people_save', ['ids' => [$sId]])['_code'] === 403, 'only the admin chooses who can see it');
$P = call($admin, 'alog', 'people');
$pu = []; foreach ($P['users'] ?? [] as $u) $pu[$u['id']] = $u;
chk(isset($pu[$sId], $pu[$amId]) && !isset($pu[$bId]) && (int)$pu[$amId]['by_role'] === 1 && (int)$pu[$sId]['by_role'] === 0, 'the people list: staff (no BA), assistant manager allowed by role');
$r = call($admin, 'alog', 'people_save', ['ids' => [$sId, $bId]]);
chk($r['_code'] === 200 && $r['ids'] === [$sId], 'admin ticks Sanu (a BA is refused)');
chk($list($sales)['_code'] === 200 && in_array('auditlog', call($sales, 'auth', 'status')['user']['read'] ?? []), 'a ticked person sees the log and has it in the menu');
chk($list($ba)['_code'] === 403, 'the BA still cannot');

/* money values hidden without Finance (sales cannot change a budget; the admin does) */
$L = call($admin, 'leads', 'get', null, "&id=$lid"); unset($L['_code']); $L['budget'] = 150000; $L['kw'] = 4;
chk(call($admin, 'leads', 'save', $L)['_code'] === 200, 'admin changed the budget');
$A = $list($admin); $S = $list($sales);
$bud = []; foreach ($find($S, fn($x) => $x['action'] === 'update' && $x['entity'] === 'leads') as $x) foreach ($x['chg'] as $c) if ($c[0] === 'budget') $bud = $c;
$abud = []; foreach ($find($A, fn($x) => $x['action'] === 'update' && $x['entity'] === 'leads') as $x) foreach ($x['chg'] as $c) if ($c[0] === 'budget') $abud = $c;
chk($bud && $bud[1] === null && $bud[2] === null && $abud && $abud[2] === '150000', 'the budget change shows its values only to people with Finance');
chk(($S['rows'][0]['ip'] ?? 'x') === '' && ($A['rows'][0]['ip'] ?? '') !== '', 'addresses only for the admin');
$lg = $find($S, fn($x) => $x['action'] === 'login'); $alg = $find($A, fn($x) => $x['action'] === 'login');
chk($lg && !array_filter($lg, fn($x) => str_contains((string)$x['detail'], 'from ')) && array_filter($alg, fn($x) => str_contains((string)$x['detail'], 'from ')), 'sign-in lines show the address to the admin only');
$pl = []; foreach ($find($A, fn($x) => $x['action'] === 'update' && $x['entity'] === 'leads' && (int)$x['entity_id'] === $lid) as $x) /* this test's lead only: other tests the same day change kW too */ foreach ($x['chg'] as $c) if ($c[0] === 'plant.capacity') $pl = $c;
chk($pl && $pl[2] === '4', 'a JSON field lists the key that changed (plant.capacity → 4), not the raw JSON');

/* sign-out is recorded */
call($sales, 'auth', 'logout', []);
chk((bool)$one("SELECT 1 FROM audit_log WHERE action='logout' AND uid=?", [$sId]), 'signing out is recorded');

/* only the last 20 days */
chk($list($admin, date('Y-m-d', strtotime('-20 day')))['_code'] === 400, 'a day older than 20 days is refused');
chk($list($admin, date('Y-m-d', strtotime('-19 day')))['_code'] === 200, 'the 20th day opens');
$db->exec("INSERT INTO audit_log(user,action,entity,entity_id,detail,created) VALUES('boss','login_failed','security',NULL,'kept nineteen days',datetime('now','-19 days'))");
$db->exec("INSERT INTO audit_log(user,action,entity,entity_id,detail,created) VALUES('boss','login_failed','security',NULL,'three weeks ago',datetime('now','-21 days'))");
$db->exec("INSERT INTO audit_log(user,action,entity,entity_id,detail,created,auto) VALUES('boss','add','leads',$lid,'three weeks ago auto',datetime('now','-21 days'),1)");
$db->exec("INSERT INTO audit_log(user,action,entity,entity_id,detail,created) VALUES('boss','reassign','customers',$cid,'three weeks ago history',datetime('now','-21 days'))");
$db->exec("UPDATE settings SET v='0' WHERE k='hk_last'");
call($admin, 'alog', 'list', null, "&day=$day"); /* any request runs the hourly jobs */
$left = array_column($db->query("SELECT detail FROM audit_log WHERE detail LIKE 'three weeks ago%'")->fetchAll(), 'detail');
chk((int)$db->query("SELECT COUNT(*) FROM audit_log WHERE detail='kept nineteen days'")->fetchColumn() === 1, 'a line 19 days old is kept');
chk(!in_array('three weeks ago', $left) && !in_array('three weeks ago auto', $left), 'lines older than 20 days are deleted');
chk(in_array('three weeks ago history', $left), '…except the customer history the timeline reads');
$tl = call($admin, 'profile', 'timeline', null, "&customer_id=$cid");
chk(count(array_filter($tl['events'] ?? [], fn($e) => str_contains((string)($e['detail'] ?? ''), 'three weeks ago history'))) === 1, 'the customer timeline still shows it');
$sys = $one("SELECT * FROM audit_log WHERE user='System' AND uid IS NULL ORDER BY id DESC");
chk(!$one("SELECT 1 FROM audit_log WHERE action IN ('docs_expired','leads_autolost') AND user<>'System'"), 'hourly jobs write as System, not as the person whose request ran them');

/* the dashboard's Recent activity is unchanged: no recorder lines */
$tl2 = call($admin, 'profile', 'timeline', null, "&customer_id=$cid");
chk(!array_filter($tl2['events'] ?? [], fn($e) => str_contains(strtolower((string)($e['title'] ?? '')), 'open')), 'opens stay off the customer timeline');
$d = call($admin, 'dashboard', '', null);
chk(!array_filter($d['recent'] ?? [], fn($x) => ($x['detail'] ?? '') === 'Ravi Test' && ($x['action'] ?? '') === 'add'), 'the dashboard feed does not show recorder lines');

foreach ([$admin, $am, $sales, $ba] as $w) @unlink($w['jar']);
echo "  $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
