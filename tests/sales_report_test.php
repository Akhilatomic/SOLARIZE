<?php
// Lost reasons and sales by person (api/sales_report.php).
// Usage: php tests/sales_report_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$dbPath = $argv[2] ?? '';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/srjar_' . $name . '_' . getmypid() . '.txt']; }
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

echo "Lost reasons and sales by person\n";
if ($dbPath === '' || !is_file($dbPath)) { echo "  FAIL needs the sqlite path\n"; exit(1); }
$admin = actor('admin'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$db = new PDO('sqlite:' . $dbPath); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec('PRAGMA busy_timeout=5000');
$U = []; $W = [];
foreach (['sreng' => 'engineer', 'sracc' => 'accounts', 'srba' => 'ba'] as $n => $role) { $W[$n] = actor($n); $U[$n] = (int)(call($admin, 'admin', 'user_save', ['name' => "User $n", 'username' => $n, 'role' => $role, 'active' => 1, 'password' => $pw])['id'] ?? 0); call($W[$n], 'auth', 'login', ['username' => $n, 'password' => $pw]); }
if (!$U['sreng']) $U['sreng'] = (int)$db->query("SELECT id FROM users WHERE username='sreng'")->fetchColumn(); foreach (['sracc', 'srba'] as $n) if (!$U[$n]) $U[$n] = (int)$db->query("SELECT id FROM users WHERE username='$n'")->fetchColumn();
$W['srsal'] = actor('srsal'); $U['srsal'] = (int)(call($admin, 'admin', 'user_save', ['name' => 'User srsal', 'username' => 'srsal', 'role' => 'sales', 'active' => 1, 'can_claim' => 1, 'password' => $pw])['id'] ?? 0) ?: (int)$db->query("SELECT id FROM users WHERE username='srsal'")->fetchColumn(); call($W['srsal'], 'auth', 'login', ['username' => 'srsal', 'password' => $pw]);
$ph = 9000088800; $L = []; $u = $U['srsal']; $D = '2031-05-10'; /* a day nothing else uses */
$mk = function ($name, $own = null) use ($admin, $db, &$ph, &$L, $D) { $id = (int)call($admin, 'leads', 'save', ['name' => $name, 'phone' => (string)$ph++, 'lead_type' => 'office', 'status' => 'Contacted'])['id']; $L[$name] = $id; $db->exec("UPDATE leads SET created='$D 06:00:00', assigned_to=" . ($own ?: 'NULL') . " WHERE id=$id"); return $id; };
$ld = fn($id) => $db->query("SELECT status,lost_why,lost_note,lost_on,lost_by FROM leads WHERE id=$id")->fetch(); $td = date('Y-m-d');
$rep = fn($f, $t, $who = null) => call($who ?? $admin, 'salesrep', 'report', null, "&from=$f&to=$t"); $row = function ($r, $id) { foreach ($r['people'] ?? [] as $x) if ($x['id'] === $id) return $x; return null; };

$a = $mk('SR Price', $u); $r = call($admin, 'leads', 'lost', ['id' => $a, 'why' => 'Price too high', 'reason' => 'Wanted 10% less']); $x = $ld($a);
chk($r['_code'] === 200 && $x['status'] === 'Lost' && $x['lost_why'] === 'Price too high' && $x['lost_note'] === 'Wanted 10% less' && $x['lost_on'] === $td && $x['lost_by'] === 'Boss' && (bool)$db->query("SELECT 1 FROM notes WHERE entity='leads' AND entity_id=$a AND text='Marked lost: Price too high · Wanted 10% less'")->fetchColumn(), 'marked lost with a reason of the list and own words');
call($admin, 'leads', 'reopen', ['id' => $a]); $x = $ld($a); chk($x['status'] === 'Contacted' && $x['lost_why'] === '' && $x['lost_on'] === '', 'reopened: the reason is cleared'); call($admin, 'leads', 'lost', ['id' => $a, 'why' => 'Price too high']);
$b = $mk('SR Edit', $u); $lead = call($admin, 'leads', 'get', null, "&id=$b"); call($admin, 'leads', 'save', ['id' => $b, 'status' => 'Lost', 'lost_why' => 'Loan not approved', 'lost_note' => 'SBI refused', 'lost_new' => 1] + $lead); $x = $ld($b); chk($x['lost_why'] === 'Loan not approved' && $x['lost_note'] === 'SBI refused' && $x['lost_on'] === $td, 'set to Lost in the edit window: same');
$lead = call($admin, 'leads', 'get', null, "&id=$b"); call($admin, 'leads', 'save', ['remark' => 'x', 'lost_why' => 'Other'] + $lead); chk($ld($b)['lost_why'] === 'Loan not approved', 'saving a lost lead again keeps its reason'); call($admin, 'leads', 'save', ['status' => 'Contacted'] + $lead); chk($ld($b)['lost_why'] === '', 'set back to another status: cleared'); call($admin, 'leads', 'lost', ['id' => $b, 'why' => 'Loan not approved']);
$c = $mk('SR Old Page', $u); call($admin, 'leads', 'lost', ['id' => $c, 'why' => 'Something else', 'reason' => 'typed']); $x = $ld($c); chk($x['lost_why'] === '' && $x['lost_note'] === 'typed', 'a reason not on the list is not counted, the words stay');
$n = $mk('SR Late'); $db->exec("UPDATE leads SET notify=1, status='New', created=datetime('now','-90 hours') WHERE id=$n"); $db->exec("INSERT OR REPLACE INTO settings(k,v) VALUES('hk_last','0')"); call($admin, 'leads', 'list'); $x = $ld($n); chk($x['status'] === 'Lost' && $x['lost_why'] === 'Nobody attended in time', 'marked lost by the CRM: says nobody attended'); $db->exec("UPDATE leads SET created='$D 06:00:00' WHERE id=$n");

/* the report */
$w = $mk('SR Won', $u); $cid = (int)call($admin, 'leads', 'convert', ['id' => $w, 'plant_cost' => 200000, 'no_quote' => 1])['customer_id']; if (!$cid) { $cid = (int)call($admin, 'customers', 'save', ['name' => 'SR Won', 'phone' => (string)$ph++])['id']; $db->exec("UPDATE leads SET customer_id=$cid, status='Won' WHERE id=$w"); }
$db->exec("UPDATE customers SET created='$D 06:00:00', owner_id=$u, plant_kw=3 WHERE id=$cid"); $db->exec("DELETE FROM projects WHERE customer_id=$cid"); $db->exec("INSERT INTO projects(customer_id,title,kw,stage,cost) VALUES($cid,'x',3,'Customer',200000)");
$as = $mk('SR Associate', $u); $db->exec("UPDATE leads SET web_kind='associate' WHERE id=$as"); $db->exec("INSERT INTO quotes(lead_id,number,date,items,total,made_by) VALUES($w,'SR/1','$D','[]',1,$u)"); $qid = (int)$db->lastInsertId(); $db->exec("UPDATE leads SET lost_on='$D' WHERE id IN ($a,$b,$c,$n)");
$r = $rep($D, $D); $p = $row($r, $u); $z = $row($r, 0);
chk($p && (int)$p['leads'] === 4 && (int)$p['won'] === 1 && (int)$p['quotes'] === 1 && (int)$p['sales'] === 1 && (float)$p['kw'] === 3.0 && (float)$p['value'] === 200000.0 && (int)$p['lost'] === 3, 'per person: leads, quotations, sales, kW, value, lost; an associate sign-up is not a lead');
chk($z && (int)$z['leads'] === 1 && (int)$z['lost'] === 0 && end($r['people'])['id'] === 0 && (int)$r['total']['leads'] === 5 && (int)$r['total']['lost'] === 3 && $r['lost_n'] === 4, 'unclaimed leads stand last; one nobody attended is nobody\'s loss');
$y = array_column($r['why'], 'n', 'why'); chk($y == ['Price too high' => 1, 'Loan not approved' => 1, 'Nobody attended in time' => 1, '' => 1], 'reasons counted');
chk($rep('2031-05-11', '2031-05-12')['people'] === [] && $rep('2031-05-12', '2031-05-11')['_code'] === 400 && $rep('x', '')['_code'] === 400 && $rep('', '')['_code'] === 200, 'other days: nothing; wrong dates refused; all time works');
chk($rep($D, $D, $W['srsal'])['_code'] === 403 && $rep($D, $D, $W['srba'])['_code'] === 403 && $rep($D, $D, $W['sracc'])['_code'] === 403, 'only the admin sees it');
$now = call($admin, 'settings', 'get')['roles_now']; $old = $db->query("SELECT v FROM settings WHERE k='role_perms'")->fetchColumn(); $g = []; foreach ($now as $role => $v) if ($role !== 'admin') $g[$role] = $v; $g['engineer']['read'][] = 'salesrep'; $g['ba']['read'][] = 'salesrep'; call($admin, 'settings', 'save', ['key' => 'role_perms', 'value' => $g]);
$r = $rep($D, $D, $W['sreng']); chk($r['_code'] === 200 && $r['money'] === 0 && !array_key_exists('value', $row($r, $u)) && !array_key_exists('value', $r['total']) && $rep($D, $D, $W['srba'])['_code'] === 403, 'ticked in User access: seen, without amounts for who may not see money; never a Business Associate');
if ($old === false) $db->exec("DELETE FROM settings WHERE k='role_perms'"); else $db->prepare("INSERT OR REPLACE INTO settings(k,v) VALUES('role_perms',?)")->execute([$old]);
$ids = implode(',', $L); $db->exec("DELETE FROM quotes WHERE id=$qid"); $db->exec("DELETE FROM projects WHERE customer_id=$cid"); $db->exec("DELETE FROM customers WHERE id=$cid"); $db->exec("DELETE FROM leads WHERE id IN ($ids)"); foreach ($U as $id) $db->exec("UPDATE users SET active=0 WHERE id=$id");
echo "\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
