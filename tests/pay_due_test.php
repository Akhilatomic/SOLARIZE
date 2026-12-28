<?php
// Money still to collect: asked before a project is completed, and the right person is told when nobody pays (api/pay_due.php).
// Usage: php tests/pay_due_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$dbPath = $argv[2] ?? '';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/pdjar_' . $name . '_' . getmypid() . '.txt']; }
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

echo "Payments still to collect\n";
if ($dbPath === '' || !is_file($dbPath)) { echo "  FAIL needs the sqlite path\n"; exit(1); }
$admin = actor('admin'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$db = new PDO('sqlite:' . $dbPath); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec('PRAGMA busy_timeout=5000');
$U = []; $W = [];
foreach (['pdeng' => 'engineer', 'pdacc' => 'accounts', 'pdba' => 'ba'] as $n => $role) { $W[$n] = actor($n); $U[$n] = (int)(call($admin, 'admin', 'user_save', ['name' => "User $n", 'username' => $n, 'role' => $role, 'active' => 1, 'password' => $pw])['id'] ?? 0); call($W[$n], 'auth', 'login', ['username' => $n, 'password' => $pw]); }
if (!$U['pdeng']) $U['pdeng'] = (int)$db->query("SELECT id FROM users WHERE username='pdeng'")->fetchColumn(); foreach (['pdacc', 'pdba'] as $n) if (!$U[$n]) $U[$n] = (int)$db->query("SELECT id FROM users WHERE username='$n'")->fetchColumn();
$off = $db->query("SELECT GROUP_CONCAT(id) FROM users WHERE role='accounts' AND active=1 AND id<>{$U['pdacc']}")->fetchColumn(); if ($off) $db->exec("UPDATE users SET active=0 WHERE id IN ($off)");
$old = $db->query("SELECT GROUP_CONCAT(id) FROM projects")->fetchColumn(); $db->exec("UPDATE projects SET pay_sent='2099-01-01'"); /* other tests' projects stay out of the way */
$ph = 9000055500; $C = []; $P = [];
$mk = function ($name, $cost, $stage, $loan = '') use ($admin, $db, &$ph, &$C, &$P) {
  $c = (int)call($admin, 'customers', 'save', ['name' => $name, 'phone' => (string)$ph++])['id']; $p = (int)call($admin, 'pipeline', 'start', ['customer_id' => $c, 'kw' => 3])['id'];
  $db->exec("UPDATE projects SET cost=$cost, loan='" . ($loan !== '' ? 'Yes' : 'No') . "' WHERE id=$p"); if ($loan !== '') $db->exec("UPDATE customers SET loan_amount='$loan' WHERE id=$c");
  foreach ((array)$stage as $s) call($admin, 'pipeline', 'move', ['id' => $p, 'stage' => $s]); $C[$name] = $c; return $P[$name] = $p; };
$pay = fn($p, $amt, $src = 'customer', $date = null) => call($admin, 'payments', 'save', ['project_id' => $p, 'date' => $date ?? date('Y-m-d'), 'amount' => $amt, 'mode' => 'UPI', 'src' => $src]);
$stage = fn($p) => $db->query("SELECT stage FROM projects WHERE id=$p")->fetchColumn();
$move = fn($p, $x = [], $who = null) => call($who ?? $admin, 'pipeline', 'move', ['id' => $p, 'stage' => 'Project completed'] + $x);

/* before completing */
$a = $mk('PD Owes', 200000, ['Material delivery', 'Structure installation']); $pay($a, 140000);
$r = $move($a, ['ask_due' => 1]); chk($r['ok'] === false && (float)$r['owes']['due'] === 60000.0 && (float)$r['owes']['cust'] === 60000.0 && (float)$r['owes']['bank'] === 0.0 && $stage($a) === 'Structure installation', 'a balance left: asked first, nothing moved');
$r = $move($a, ['ask_due' => 1], $W['pdeng']); chk($r['owes'] === ['hidden' => 1] && !str_contains(json_encode($r), '60000') && $stage($a) === 'Structure installation', 'someone who may not see money: told, without any amount');
$r = $move($a); chk($r['ok'] === true && $stage($a) === 'Project completed' && (bool)$db->query("SELECT 1 FROM audit_log WHERE entity='projects' AND entity_id=$a AND detail LIKE '%with a balance still to collect%'")->fetchColumn(), 'said yes: completed, and the audit log says so');
$b = $mk('PD Paid', 100000, 'Material delivery'); $pay($b, 100000); $r = $move($b, ['ask_due' => 1]); chk($r['ok'] === true && !isset($r['owes']) && $stage($b) === 'Project completed', 'fully paid: completed without a question');
$b0 = $mk('PD No Price', 0, 'Material delivery'); $r = $move($b0, ['ask_due' => 1]); chk($r['ok'] === true, 'no price entered: no question');
$l = $mk('PD Bank', 300000, ['Material delivery', 'Structure installation'], '2,00,000'); $pay($l, 100000);
$r = $move($l, ['ask_due' => 1]); chk((float)$r['owes']['cust'] === 0.0 && (float)$r['owes']['bank'] === 200000.0 && $stage($l) === 'Structure installation', "a loan: the bank's part is told apart from the customer's");
$r = call($admin, 'pipeline', 'move', ['id' => $l, 'stage' => 'Electrical installation', 'ask_due' => 1]); chk($r['ok'] === true && $stage($l) === 'Electrical installation', 'any other step: never asked');

/* the daily alert */
$e = $mk('PD Early', 100000, 'Loan registration'); $f = $mk('PD Arriving', 100000, 'Material delivery'); $g = $mk('PD Skipped', 100000, 'Customer'); call($admin, 'pipeline', 'move', ['id' => $g, 'stage' => 'Material delivery']); call($admin, 'pipeline', 'move', ['id' => $g, 'stage' => 'Structure installation', 'skip' => 1]);
$h = $mk('PD Never', 80000, ['Material delivery', 'Structure installation']); $k = $mk('PD Recent', 90000, ['Material delivery', 'Structure installation']); $m = $mk('PD Reminded', 70000, ['Material delivery', 'Structure installation']); $n = $mk('PD New', 50000, ['Material delivery', 'Structure installation']);
$db->exec('UPDATE customers SET owner_id=NULL, exec_id=NULL WHERE id IN (' . implode(',', $C) . ')'); /* nobody holds them: Accounts collects */
$ago = fn($d) => date('Y-m-d', time() - $d * 86400); $all = implode(',', array_diff($P, [$n]));
$db->exec("UPDATE project_steps SET created=datetime('now','-20 days') WHERE project_id IN ($all)"); $db->exec("UPDATE payments SET date='{$ago(15)}' WHERE project_id=$a");
$pay($k, 1000, 'customer', $ago(3)); $db->exec("INSERT INTO acc_log(kind,customer_id,project_id,via,to_whom,user_id,created) VALUES('remind',{$C['PD Reminded']},$m,'whatsapp','customer',1,datetime('now','-2 days'))");
$bell = fn($who) => array_values(array_filter(call($who, 'disc', 'notifs')['rows'] ?? [], fn($x) => $x['kind'] === 'pay_due'));
$run = function () use ($db, $W) { $db->exec("DELETE FROM settings WHERE k='pay_day'"); call($W['pdba'], 'disc', 'notifs'); };
if ((int)(new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('G') < 9) echo "  (before 9 in the morning no alert goes out: that part is skipped)\n";
else {
  $db->exec("DELETE FROM notifs WHERE kind='pay_due'"); $db->exec("UPDATE projects SET pay_sent='' WHERE id IN (" . implode(',', $P) . ')'); $run(); $x = $bell($W['pdacc']);
  chk(count($x) === 1 && str_starts_with($x[0]['text'], '2 customers still owe ₹1,40,000: PD Never (₹80,000), PD Owes (₹60,000)'), 'delivered and unpaid for days: one line for Accounts, biggest first: ' . ($x[0]['text'] ?? 'none'));
  $t = $x[0]['text'] ?? ''; chk(!preg_match('/PD (Early|Arriving|Skipped|Recent|Reminded|New|Bank|Paid|No Price)/', $t), 'not those not delivered yet, paid or reminded lately, just delivered, or waiting for the bank only');
  chk($bell($W['pdeng']) === [] && $bell($admin) === [] && $bell($W['pdba']) === [], 'nobody else gets it, also when a Business Associate had the CRM open');
  call($W['pdba'], 'disc', 'notifs'); $run(); chk((int)$db->query("SELECT COUNT(*) FROM notifs WHERE kind='pay_due'")->fetchColumn() === 1, 'the same customers are not told again the next day');
  $db->exec("UPDATE projects SET pay_sent='{$ago(7)}' WHERE id=$h"); $db->exec("UPDATE customers SET exec_id={$U['pdeng']} WHERE id={$C['PD Never']}"); $run(); $x = $bell($W['pdacc']);
  chk(count($x) === 1 && $x[0]['text'] === 'PD Never still owes ₹80,000. No payment yet.' && $bell($W['pdeng']) === [], 'again after 7 days, in place of the unread line; an engineer without Accounts is passed over');
  $db->exec("UPDATE projects SET pay_sent='{$ago(7)}' WHERE id=$h"); $db->exec("UPDATE customers SET exec_id=(SELECT id FROM users WHERE username='boss') WHERE id={$C['PD Never']}"); $run(); chk(count($bell($admin)) === 1, 'the person carrying out the project gets it when they may see Accounts');
  $db->exec("UPDATE customers SET exec_id=NULL, owner_id=NULL WHERE id={$C['PD Never']}"); $db->exec("UPDATE users SET active=0 WHERE id={$U['pdacc']}"); $db->exec("DELETE FROM notifs WHERE kind='pay_due'"); $db->exec("UPDATE projects SET pay_sent='{$ago(9)}' WHERE id=$h"); $run(); chk(count($bell($admin)) === 1, 'nobody in Accounts: the admin');
  $rules = call($admin, 'settings', 'get')['rules']; chk((int)$rules['pay_days'] === 7, 'usual value: 7 days'); call($admin, 'settings', 'save', ['key' => 'rules', 'value' => ['pay_days' => 0] + $rules]);
  $db->exec("DELETE FROM notifs WHERE kind='pay_due'"); $db->exec("UPDATE projects SET pay_sent='{$ago(9)}' WHERE id=$h"); $run(); chk($bell($admin) === [], '0 days: switched off'); call($admin, 'settings', 'save', ['key' => 'rules', 'value' => $rules]);
}
$db->exec("DELETE FROM notifs WHERE kind='pay_due'"); $L = implode(',', $C); $Q = implode(',', $P); $db->exec("DELETE FROM payments WHERE project_id IN ($Q)"); $db->exec("DELETE FROM acc_log WHERE customer_id IN ($L)"); foreach (['subsidy_track', 'subsidy_log', 'projects'] as $t) $db->exec("DELETE FROM $t WHERE customer_id IN ($L)"); $db->exec("DELETE FROM customers WHERE id IN ($L)");
$db->exec("UPDATE projects SET pay_sent=''"); foreach ($U as $id) $db->exec("UPDATE users SET active=0 WHERE id=$id"); if ($off) $db->exec("UPDATE users SET active=1 WHERE id IN ($off)");
echo "\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
