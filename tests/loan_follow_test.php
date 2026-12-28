<?php
// Loan follow-up: what each loan waits for, calls to the bank and the daily alert (api/loan_follow.php).
// Usage: php tests/loan_follow_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$dbPath = $argv[2] ?? '';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/lfjar_' . $name . '_' . getmypid() . '.txt']; }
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

echo "Loan follow-up\n";
if ($dbPath === '' || !is_file($dbPath)) { echo "  FAIL needs the sqlite path\n"; exit(1); }
$admin = actor('admin'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$db = new PDO('sqlite:' . $dbPath); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec('PRAGMA busy_timeout=5000');
$U = []; $W = [];
foreach (['lfeng' => 'engineer', 'lfacc' => 'accounts', 'lfba' => 'ba'] as $n => $role) { $W[$n] = actor($n); $U[$n] = (int)(call($admin, 'admin', 'user_save', ['name' => "User $n", 'username' => $n, 'role' => $role, 'active' => 1, 'password' => $pw])['id'] ?? 0); call($W[$n], 'auth', 'login', ['username' => $n, 'password' => $pw]); }
if (!$U['lfeng']) $U['lfeng'] = (int)$db->query("SELECT id FROM users WHERE username='lfeng'")->fetchColumn(); foreach (['lfacc', 'lfba'] as $n) if (!$U[$n]) $U[$n] = (int)$db->query("SELECT id FROM users WHERE username='$n'")->fetchColumn();
$off = $db->query("SELECT GROUP_CONCAT(id) FROM users WHERE role='accounts' AND active=1 AND id<>{$U['lfacc']}")->fetchColumn(); if ($off) $db->exec("UPDATE users SET active=0 WHERE id IN ($off)");
$ph = 9000077700; $C = []; $P = []; $ago = fn($d) => date('Y-m-d', time() - $d * 86400);
$db->exec("UPDATE projects SET loan='No' WHERE loan='Yes'"); /* other tests' loan projects stay out of the way */
$mk = function ($name, $stages, $loan = '2,00,000', $ok = '') use ($admin, $db, &$ph, &$C, &$P) {
  $c = (int)call($admin, 'customers', 'save', ['name' => $name, 'phone' => (string)$ph++])['id']; $p = (int)call($admin, 'pipeline', 'start', ['customer_id' => $c, 'kw' => 3, 'loan' => 'Yes', 'cost' => 230000])['id'];
  $db->prepare('UPDATE customers SET loan_amount=?, loan_sanctioned_on=?, loan_bank=?, loan_mgr_phone=?, owner_id=NULL, exec_id=NULL WHERE id=?')->execute([$loan, $ok, 'SBI', '9000000001', $c]);
  foreach ($stages as $s) call($admin, 'pipeline', 'move', ['id' => $p, 'stage' => $s]); $C[$name] = $c; return $P[$name] = $p; };
$bank = fn($p, $amt, $part, $d) => call($admin, 'payments', 'save', ['project_id' => $p, 'date' => $d, 'amount' => $amt, 'mode' => 'Loan', 'src' => 'bank', 'bank_part' => $part]);
$list = fn($who = null) => call($who ?? $admin, 'loans', 'list'); $one = function ($p, $who = null) use ($list) { foreach ($list($who)['rows'] ?? [] as $r) if ($r['id'] === $p) return $r; return null; };
$old = fn($p, $d) => $db->exec("UPDATE project_steps SET created=datetime('now','-$d days') WHERE project_id=$p");

$a = $mk('LF Apply', []); chk($one($a) === null && $list()['later'] === 1, 'loan not registered yet: not listed, only counted');
call($admin, 'pipeline', 'move', ['id' => $a, 'stage' => 'Loan registration']); $r = $one($a); chk($r['k'] === 'ok' && $r['days'] === 0 && $r['call'] === 0 && (float)$r['come'] === 200000.0, 'at Loan registration: waits for the approval');
$old($a, 10); $r = $one($a); chk($r['days'] === 10 && $r['call'] === 1, 'nobody called for 7 days: call now');
$z = call($admin, 'loans', 'follow', ['id' => $a, 'note' => 'With the regional office', 'next' => date('Y-m-d', time() + 3 * 86400)]); $r = $one($a);
chk($z['_code'] === 200 && $r['call'] === 0 && $r['days'] === 10 && $r['fu']['note'] === 'With the regional office' && $r['next'] !== '' && (bool)$db->query("SELECT 1 FROM notes WHERE entity='customers' AND entity_id={$C['LF Apply']} AND text LIKE 'Bank called about the loan approval: With the regional office%'")->fetchColumn(), 'a call is saved with the next date, also in the customer\'s notes');
chk(call($admin, 'loans', 'follow', ['id' => $a, 'next' => $ago(1)])['_code'] === 400 && call($admin, 'loans', 'follow', ['id' => $a, 'next' => '2026-02-31'])['_code'] === 400 && call($admin, 'loans', 'follow', ['id' => 999999])['_code'] === 404, 'a past or wrong date and an unknown project are refused');
chk(call($admin, 'loans', 'approved', ['id' => $a, 'on' => ''])['_code'] === 400 && call($admin, 'loans', 'approved', ['id' => $a, 'on' => date('Y-m-d', time() + 86400)])['_code'] === 400, 'approval needs a date that is not in the future');
call($admin, 'loans', 'approved', ['id' => $a, 'on' => $ago(2)]); $r = $one($a); chk($r['k'] === 'p1' && $r['days'] === 2 && $r['next'] === '' && $db->query("SELECT loan_sanctioned_on FROM customers WHERE id={$C['LF Apply']}")->fetchColumn() === $ago(2), 'approved: waits for the first payment; Bank & loan has the date');
$bank($a, 150000, '1', $ago(1)); chk($one($a) === null && $list()['later'] === 1, 'first payment in, installation not done: not waiting for the bank');
foreach (['Electrical installation', 'KSEB documents submission'] as $s) call($admin, 'pipeline', 'move', ['id' => $a, 'stage' => $s]); $r = $one($a); chk($r['k'] === 'p2' && $r['tax'] === 0 && (float)$r['come'] === 50000.0, 'installation done: waits for the final payment, tax bill missing is shown');
$bank($a, 50000, '2', $ago(0)); chk($one($a) === null && $list()['later'] === 0, 'final payment in: off the list');
$b = $mk('LF Paid', ['Loan registration']); call($admin, 'payments', 'save', ['project_id' => $b, 'date' => $ago(0), 'amount' => 230000, 'mode' => 'UPI', 'src' => 'customer']); chk($one($b) === null, 'the customer paid everything: not listed');
$c = $mk('LF No Amount', ['Loan registration'], ''); chk($one($c)['come'] === null, 'loan amount not entered: said so, still followed');

/* who may see and do what */
$r = $list($W['lfeng']); $e = $one($c, $W['lfeng']); chk($r['_code'] === 200 && $r['money'] === 0 && $e && !array_key_exists('come', $e) && !array_key_exists('due', $e) && !array_key_exists('cost', $e), 'an engineer sees the list without amounts');
chk(call($W['lfeng'], 'loans', 'follow', ['id' => $c])['_code'] === 403 && call($W['lfeng'], 'loans', 'approved', ['id' => $c, 'on' => $ago(0)])['_code'] === 403, 'and cannot change it'); chk($list($W['lfba'])['_code'] === 403, 'a Business Associate does not see it');

/* the daily alert */
$bell = fn($who) => array_values(array_filter(call($who, 'disc', 'notifs')['rows'] ?? [], fn($x) => $x['kind'] === 'loan_fu'));
$run = function () use ($db, $W) { $db->exec("DELETE FROM settings WHERE k='loan_day'"); call($W['lfba'], 'disc', 'notifs'); };
if ((int)(new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('G') < 9) echo "  (before 9 in the morning no alert goes out: that part is skipped)\n";
else {
  $d = $mk('LF Slow', [], '2,00,000', $ago(9)); $old($c, 12); $db->exec("DELETE FROM notifs WHERE kind='loan_fu'"); $db->exec("UPDATE projects SET loan_sent=''"); $run(); $x = $bell($admin);
  chk(count($x) === 1 && $x[0]['text'] === 'Call the bank about 2 loans: LF No Amount (loan approval), LF Slow (first payment)' && $bell($W['lfeng']) === [] && $bell($W['lfba']) === [], 'one line for the admin when nobody else may: ' . ($x[0]['text'] ?? 'none'));
  $run(); chk((int)$db->query("SELECT COUNT(*) FROM notifs WHERE kind='loan_fu'")->fetchColumn() === 1, 'not again the next day');
  $db->exec("UPDATE projects SET loan_sent='{$ago(7)}' WHERE id=$d"); $db->exec("UPDATE customers SET owner_id={$U['lfacc']} WHERE id={$C['LF Slow']}"); $db->exec("DELETE FROM notifs WHERE kind='loan_fu'"); $run(); $x = $bell($W['lfacc']); $y = $bell($admin);
  $can = $db->query("SELECT 1 FROM users WHERE id={$U['lfacc']} AND active=1")->fetchColumn(); chk($can && count($x) + count($y) === 1 && ($x[0]['text'] ?? $y[0]['text']) === 'Call the bank about LF Slow: waiting for the first payment for 9 days.', 'again after 7 days, only that loan');
  call($admin, 'loans', 'follow', ['id' => $d, 'note' => '', 'next' => '']); chk($bell($W['lfacc']) === [] && $bell($admin) === [], 'after the call the bell line is gone'); $db->exec("UPDATE projects SET loan_sent='' WHERE id=$d"); $run(); chk($bell($admin) === [] && $bell($W['lfacc']) === [], 'and no new one before 7 days');
  $db->exec("UPDATE projects SET loan_sent='{$ago(2)}', loan_fu='" . json_encode(['on' => $ago(3), 'by' => 'Boss', 'note' => '', 'next' => $ago(0), 'k' => 'p1']) . "' WHERE id=$d"); $run(); chk(count($bell($admin)) + count($bell($W['lfacc'])) === 1, 'the date given for the next call came: told that day');
  $rules = call($admin, 'settings', 'get')['rules']; chk((int)$rules['loan_days'] === 7, 'usual value: 7 days'); call($admin, 'settings', 'save', ['key' => 'rules', 'value' => ['loan_days' => 0] + $rules]);
  $db->exec("DELETE FROM notifs WHERE kind='loan_fu'"); $db->exec("UPDATE projects SET loan_sent=''"); $run(); chk($bell($admin) === [] && $bell($W['lfacc']) === [], '0 days: switched off'); call($admin, 'settings', 'save', ['key' => 'rules', 'value' => $rules]);
}
$db->exec("DELETE FROM notifs WHERE kind='loan_fu'"); $L = implode(',', $C); $Q = implode(',', $P); $db->exec("DELETE FROM payments WHERE project_id IN ($Q)"); foreach (['subsidy_track', 'subsidy_log', 'projects'] as $t) $db->exec("DELETE FROM $t WHERE customer_id IN ($L)"); $db->exec("DELETE FROM customers WHERE id IN ($L)");
foreach ($U as $id) $db->exec("UPDATE users SET active=0 WHERE id=$id"); if ($off) $db->exec("UPDATE users SET active=1 WHERE id IN ($off)");
echo "\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
