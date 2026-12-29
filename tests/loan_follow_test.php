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
$db->exec("UPDATE projects SET loan_start=''"); /* other tests' loans stay out of the way */
$list = fn($who = null) => call($who ?? $admin, 'loans', 'list'); $one = function ($p, $who = null) use ($list) { foreach ($list($who)['rows'] ?? [] as $r) if ($r['id'] === $p) return $r; return null; };
$add = fn($c, $who = null) => call($who ?? $admin, 'loans', 'add', ['customer_ids' => (array)$c]);
$mk = function ($name, $stages, $loan = '2,00,000', $ok = '', $put = true) use ($admin, $db, $add, &$ph, &$C, &$P) {
  $c = (int)call($admin, 'customers', 'save', ['name' => $name, 'phone' => (string)$ph++])['id']; $p = (int)call($admin, 'pipeline', 'start', ['customer_id' => $c, 'kw' => 3, 'loan' => 'Yes', 'cost' => 230000])['id'];
  $db->prepare('UPDATE customers SET loan_amount=?, loan_sanctioned_on=?, loan_bank=?, loan_mgr_phone=?, owner_id=NULL, exec_id=NULL WHERE id=?')->execute([$loan, $ok, 'SBI', '9000000001', $c]);
  foreach ($stages as $s) call($admin, 'pipeline', 'move', ['id' => $p, 'stage' => $s]); if ($put) $add($c); $C[$name] = $c; return $P[$name] = $p; };
$bank = fn($p, $amt, $part, $d) => call($admin, 'payments', 'save', ['project_id' => $p, 'date' => $d, 'amount' => $amt, 'mode' => 'Loan', 'src' => 'bank', 'bank_part' => $part]);
$old = fn($p, $d) => $db->exec("UPDATE projects SET loan_start='{$ago($d)}' WHERE id=$p");

$a = $mk('LF Apply', ['Loan registration'], '2,00,000', '', false); $cand = fn() => array_map('intval', array_column(call($admin, 'loans', 'candidates'), 'id')); chk($one($a) === null && in_array($C['LF Apply'], $cand(), true), 'a loan project is not listed by itself, only offered');
$r = $add($C['LF Apply']); $x = $one($a); chk($r['added'] === 1 && $x['k'] === 'ok' && $x['days'] === 0 && $x['call'] === 0 && (float)$x['amount'] === 200000.0 && $x['ok_on'] === '' && !in_array($C['LF Apply'], $cand(), true) && $add([$C['LF Apply'], 999999])['added'] === 0, 'added by hand: waits for the approval; not twice');
$c0 = (int)call($admin, 'customers', 'save', ['name' => 'LF No Project', 'phone' => (string)$ph++])['id']; $C['LF No Project'] = $c0; $add($c0); $q0 = $db->query("SELECT id, loan FROM projects WHERE customer_id=$c0")->fetch(); $P['LF No Project'] = (int)$q0['id']; chk($q0 && $q0['loan'] === 'Yes' && $one((int)$q0['id'])['k'] === 'ok', 'a customer without a project can be added too');
$mb = call($admin, 'loans', 'member', null, "&customer_id=$c0"); chk(($mb[$c0] ?? null) === 0, 'the customer menu knows they are on the list'); $z = call($admin, 'loans', 'remove', ['id' => (int)$q0['id']]); chk($z['_code'] === 200 && $one((int)$q0['id']) === null && in_array($c0, $cand(), true) && $db->query("SELECT loan FROM projects WHERE customer_id=$c0")->fetchColumn() === 'Yes', 'removed: off the list, the loan details stay, can be added again');
$old($a, 10); $r = $one($a); chk($r['days'] === 10 && $r['call'] === 1, 'nobody called for 7 days: call now');
$z = call($admin, 'loans', 'follow', ['id' => $a, 'note' => 'With the regional office', 'next' => date('Y-m-d', time() + 3 * 86400)]); $r = $one($a);
chk($z['_code'] === 200 && $r['call'] === 0 && $r['days'] === 10 && $r['fu']['note'] === 'With the regional office' && $r['next'] !== '' && (bool)$db->query("SELECT 1 FROM notes WHERE entity='customers' AND entity_id={$C['LF Apply']} AND text LIKE 'Bank called about the loan approval: With the regional office%'")->fetchColumn(), 'a call is saved with the next date, also in the customer\'s notes');
chk(call($admin, 'loans', 'follow', ['id' => $a, 'next' => $ago(1)])['_code'] === 400 && call($admin, 'loans', 'follow', ['id' => $a, 'next' => '2026-02-31'])['_code'] === 400 && call($admin, 'loans', 'follow', ['id' => 999999])['_code'] === 404, 'a past or wrong date and an unknown project are refused');
chk(call($admin, 'loans', 'approved', ['id' => $a, 'on' => ''])['_code'] === 400 && call($admin, 'loans', 'approved', ['id' => $a, 'on' => date('Y-m-d', time() + 86400)])['_code'] === 400, 'approval needs a date that is not in the future');
call($admin, 'loans', 'approved', ['id' => $a, 'on' => $ago(2)]); $r = $one($a); chk($r['k'] === 'p1' && $r['ok_on'] === $ago(2) && $r['days'] === 2 && $r['next'] === '' && $db->query("SELECT loan_sanctioned_on FROM customers WHERE id={$C['LF Apply']}")->fetchColumn() === $ago(2), 'Approved ticked: waits for the first payment; Bank & loan has the date');
call($admin, 'loans', 'approved', ['id' => $a, 'clear' => 1]); chk($one($a)['k'] === 'ok', 'unticked: waits for the approval again'); call($admin, 'loans', 'approved', ['id' => $a, 'on' => $ago(2)]);
$bank($a, 150000, '1', $ago(1)); $r = $one($a); chk($r['k'] === 'p2' && $r['p1_on'] === $ago(1) && $r['inst'] === 0 && $r['call'] === 0, 'first payment in: the final one is next, no calls before the installation is done');
foreach (['Electrical installation', 'KSEB documents submission'] as $s) call($admin, 'pipeline', 'move', ['id' => $a, 'stage' => $s]); $r = $one($a); chk($r['k'] === 'p2' && $r['inst'] === 1 && $r['tax'] === 0, 'installation done: waits for the final payment, tax bill missing is known');
$bank($a, 50000, '2', $ago(0)); $r = $one($a); chk($r['k'] === 'done' && $r['p2_on'] === $ago(0) && end($list()['rows'])['id'] === $a && call($admin, 'loans', 'member', null, "&customer_id={$C['LF Apply']}")[$C['LF Apply']] === 1 && call($admin, 'loans', 'follow', ['id' => $a])['_code'] === 409, 'final payment in: completed, last on the list, nothing to call about');
$b = $mk('LF Paid', ['Loan registration']); call($admin, 'payments', 'save', ['project_id' => $b, 'date' => $ago(0), 'amount' => 230000, 'mode' => 'UPI', 'src' => 'customer']); chk($one($b)['k'] === 'done', 'the customer paid everything: completed');
$c = $mk('LF No Amount', ['Loan registration'], ''); chk((float)$one($c)['amount'] === 0.0, 'loan amount not entered: still followed');

/* the loan letter: the one in the customer's Documents */
$up = function ($name, $item) use ($admin, &$C) { $p = sys_get_temp_dir() . '/lf_' . bin2hex(random_bytes(4)) . '.pdf'; file_put_contents($p, "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Count 0/Kids[]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");
  global $base; $ch = curl_init("$base/api.php?m=files&a=upload"); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => $admin['jar'], CURLOPT_COOKIEJAR => $admin['jar'], CURLOPT_HTTPHEADER => ['X-Solarize: 1'], CURLOPT_POST => true, CURLOPT_POSTFIELDS => ['customer_id' => $C['LF No Amount'], 'kind' => 'doc', 'item' => $item, 'file' => new CURLFile($p, 'application/pdf', $name)]]); $r = json_decode((string)curl_exec($ch), true); curl_close($ch); @unlink($p); return (int)($r['id'] ?? 0); };
chk($one($c)['papers'] === [], 'no letter in Documents: none shown'); $f0 = $up('bill.pdf', 'Electricity bill'); $f1 = $up('letter.pdf', 'Loan Papers'); $f2 = $up('DigitalApproval_Letter (7).pdf', 'Other document');
chk($f0 && array_map('intval', array_column($one($c)['papers'], 'id')) === [$f2, $f1], 'the loan papers in Documents are found, newest first; the electricity bill is not one');

/* putting the letter in Documents starts the follow-up */
$letter = fn($cid, $fid, $x = [], $who = null) => call($who ?? $admin, 'loans', 'letter', ['customer_id' => $cid, 'file_id' => $fid, 'fields' => $x + ['jansamarth_id' => 'ANS-SOLAR-1-1', 'loan_bank' => 'Test Bank', 'loan_branch' => 'NORTH', 'loan_amount' => '200000', 'loan_sanctioned_on' => $ago(5)]]);
$cu = fn($id) => $db->query("SELECT * FROM customers WHERE id=$id")->fetch(); $mkc = function ($n) use ($admin, &$ph, &$C) { return $C[$n] = (int)call($admin, 'customers', 'save', ['name' => $n, 'phone' => (string)$ph++])['id']; };
$pdf = function ($cid, $name = 'letter.pdf') use ($db) { $db->prepare("INSERT INTO files(customer_id,kind,item,name,path,size) VALUES(?,'doc','Loan Papers',?,'none.pdf',10)")->execute([$cid, $name]); return (int)$db->lastInsertId(); };
$n1 = $mkc('LF Letter'); $g1 = $pdf($n1); $r = $letter($n1, $g1); $P['LF Letter'] = (int)($r['id'] ?? 0); $x = $one($P['LF Letter']); $q = $cu($n1); $pj = $db->query("SELECT stage, loan FROM projects WHERE id={$P['LF Letter']}")->fetch();
chk($r['_code'] === 200 && $r['k'] === 'p1' && $r['filled'] === 5 && $x && $x['k'] === 'p1' && $x['since'] === $ago(5) && $q['jansamarth_id'] === 'ANS-SOLAR-1-1' && $q['loan_branch'] === 'NORTH' && $pj['loan'] === 'Yes' && $pj['stage'] === 'Customer', 'letter added: project started, marked as a loan, details filled, waits for the first payment');
$r = $letter($n1, $g1); chk($r['_code'] === 200 && $r['filled'] === 0 && $r['kept'] === [], 'the same letter again changes nothing');
$r = $letter($n1, $g1, ['loan_amount' => '1,50,000', 'loan_bank' => 'Other Bank']); chk($r['kept'] === ['bank', 'loan amount'] && $cu($n1)['loan_bank'] === 'Test Bank', 'saved details are kept, and it says which differ');
$n2 = $mkc('LF Letter Wait'); $p2 = (int)call($admin, 'pipeline', 'start', ['customer_id' => $n2, 'kw' => 3, 'loan' => 'No'])['id']; $P['LF Letter Wait'] = $p2; $r = $letter($n2, $pdf($n2), ['loan_sanctioned_on' => '']); $x = $one($p2); chk($r['k'] === 'ok' && $x && $x['k'] === 'ok' && $x['days'] === 0, 'a letter without a sanction date: waits for the approval, whatever the project stage');
$n3 = $mkc('LF Letter Done'); $p3 = (int)call($admin, 'pipeline', 'start', ['customer_id' => $n3, 'kw' => 3, 'loan' => 'No'])['id']; $P['LF Letter Done'] = $p3; call($admin, 'pipeline', 'move', ['id' => $p3, 'stage' => 'Project completed']); chk($letter($n3, $pdf($n3))['_code'] === 409 && $cu($n3)['loan_bank'] === '' , 'a completed project without a loan is left alone');
chk($letter($n1, 999999)['_code'] === 404 && $letter($n1, $pdf($n2))['_code'] === 404 && $letter($n1, $g1, [], $W['lfeng'])['_code'] === 403 && $letter($n1, $g1, ['loan_sanctioned_on' => 'soon'])['_code'] === 400, 'refused: not this customer\'s document, no edit access, a wrong date');
$db->exec("UPDATE projects SET loan_start='' WHERE id IN ({$P['LF Letter']},$p2)");

/* who may see and do what */
$r = $list($W['lfeng']); $e = $one($c, $W['lfeng']); chk($r['_code'] === 200 && $r['money'] === 0 && $e && !array_key_exists('bank_paid', $e) && !array_key_exists('due', $e) && !array_key_exists('cost', $e), 'an engineer sees the list without amounts');
chk(call($W['lfeng'], 'loans', 'follow', ['id' => $c])['_code'] === 403 && call($W['lfeng'], 'loans', 'approved', ['id' => $c, 'on' => $ago(0)])['_code'] === 403 && $add($c0, $W['lfeng'])['_code'] === 403 && call($W['lfeng'], 'loans', 'remove', ['id' => $c])['_code'] === 403, 'and cannot change it'); chk($list($W['lfba'])['_code'] === 403, 'a Business Associate does not see it');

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
$db->exec("DELETE FROM notifs WHERE kind='loan_fu'"); $L = implode(',', $C); $Q = implode(',', $P); $db->exec("DELETE FROM payments WHERE project_id IN ($Q)"); $db->exec("DELETE FROM files WHERE customer_id IN ($L)"); foreach (['subsidy_track', 'subsidy_log', 'projects'] as $t) $db->exec("DELETE FROM $t WHERE customer_id IN ($L)"); $db->exec("DELETE FROM customers WHERE id IN ($L)");
foreach ($U as $id) $db->exec("UPDATE users SET active=0 WHERE id=$id"); if ($off) $db->exec("UPDATE users SET active=1 WHERE id IN ($off)");
echo "\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
