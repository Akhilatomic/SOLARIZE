<?php
// The admin's own dashboard (owner 2026-12-24; dashboard/boss, api/ops.php handle_dash_boss): who may read it, and every figure on it.
// Usage: php tests/dash_boss_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/'); $dbPath = $argv[2] ?? ''; date_default_timezone_set('Asia/Kolkata');
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/dbjar_' . $name . '_' . getmypid() . '.txt']; }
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

echo "Dashboard of the admin\n";
if ($dbPath === '') { echo "  FAIL needs the sqlite path\n"; exit(1); }
$admin = actor('admin'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
foreach (['assistant_manager', 'sales', 'accounts'] as $role) {
  $s = actor($role); $u = call($admin, 'admin', 'user_save', ['name' => 'Dash ' . $role, 'username' => 'dash' . substr($role, 0, 5), 'role' => $role, 'active' => 1, 'password' => $pw]);
  call($s, 'auth', 'login', ['username' => 'dash' . substr($role, 0, 5), 'password' => $pw]);
  $x = call($s, 'dashboard', 'boss');
  chk(!empty($u['id']) && $x['_code'] === 403 && !isset($x['money']) && !isset($x['follow']), "$role: refused, no figures in the answer");
  chk(call($s, 'dashboard', 'get')['_code'] === 200, "$role: their own dashboard still opens");
}
chk(call(actor('nobody'), 'dashboard', 'boss')['_code'] === 401, 'not signed in: refused');

$db = new PDO('sqlite:' . $dbPath); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->exec('PRAGMA busy_timeout=5000');
$db->exec("INSERT OR REPLACE INTO settings(k,v) VALUES('hk_last','" . time() . "')"); /* no hourly check in the middle of the test */
$ins = function ($t, $v) use ($db) { $db->prepare("INSERT INTO $t(" . implode(',', array_keys($v)) . ') VALUES(' . implode(',', array_fill(0, count($v), '?')) . ')')->execute(array_values($v)); return (int)$db->lastInsertId(); };
$day = fn($n) => date('Y-m-d', strtotime("$n days")); $utc = fn($n) => gmdate('Y-m-d H:i:s', time() + $n * 86400);
$z = call($admin, 'dashboard', 'boss'); chk($z['_code'] === 200, 'the admin opens it');
$rules = ['slow' => $z['run']['slow_days']];

/* follow-ups */
$lead = fn($n, $x) => $ins('leads', $x + ['name' => $n, 'phone' => '98470010' . random_int(10, 99), 'status' => 'New', 'created' => $utc(-3), 'updated' => $utc(-3)]);
$a = $lead('DB Late appt', ['appt' => $day(-2)]); $b = $lead('DB Today appt', ['appt' => $day(0), 'appt_time' => '09:00']);
$c = $lead('DB Call due', ['callback_at' => date('Y-m-d H:i', time() - 60), 'callback_note' => 'ask price', 'appt' => $day(5)]);
$e = $lead('DB Both', ['appt' => $day(-4), 'callback_at' => $day(-1) . ' 10:00']);
$lead('DB Tomorrow', ['appt' => $day(1)]); $lead('DB Call later', ['callback_at' => $day(1) . ' 10:00']);
$lead('DB Lost', ['appt' => $day(-2), 'status' => 'Lost']); $lead('DB Won', ['appt' => $day(-2), 'status' => 'Won']); $lead('DB Not feasible', ['appt' => $day(-2), 'nofeas' => 1]);
$x = call($admin, 'dashboard', 'boss')['follow']; $by = array_column($x['rows'], null, 'id');
chk($x['n'] - $z['follow']['n'] === 4, 'follow-ups: due appointments and call-backs, once per lead; not won, lost, NOT-Fe or still to come');
chk($x['late'] - $z['follow']['late'] >= 2 && $by[$a]['late'] === 2 && $by[$b]['late'] === 0, 'late counts whole days; today is not late');
chk($by[$c]['kind'] === 'call' && $by[$c]['note'] === 'ask price' && $by[$e]['kind'] === 'call' && $by[$e]['late'] === 1, 'the later of the two is shown for a lead with both');

/* money */
$fy = ((int)date('n') >= 4 ? date('Y') : date('Y') - 1) . '-04-01';
$proj = function ($n, $stage, $cost, $x = [], $cx = [], $since = 0) use ($ins, $utc) {
  $cid = $ins('customers', $cx + ['name' => $n, 'phone' => '9847002' . random_int(100, 999)]);
  $pid = $ins('projects', $x + ['customer_id' => $cid, 'title' => $n . ' plant', 'stage' => $stage, 'cost' => $cost, 'loan' => 'No', 'created' => $utc(-$since)]);
  $ins('project_steps', ['project_id' => $pid, 'stage' => $stage, 'created' => $utc(-$since)]); return [$cid, $pid];
};
$pay = fn($pid, $amt, $date, $src = '') => $ins('payments', ['project_id' => $pid, 'amount' => $amt, 'date' => $date, 'mode' => 'UPI', 'src' => $src]);
[$c1, $p1] = $proj('DB Owes', 'Structure installation', 50100000); $pay($p1, 60000, $day(0)); $pay($p1, 40000, date('Y-m-d', strtotime("$fy -1 day")));
[$c2, $p2] = $proj('DB Early', 'Customer', 150000);
[$c3, $p3] = $proj('DB Bank part', 'Electrical installation', 300000, ['loan' => 'Yes'], ['loan_amount' => '2,00,000']); $pay($p3, 100000, $day(0), 'customer');
[$c4, $p4] = $proj('DB Paid', 'Project completed', 90000); $pay($p4, 90000, $day(0));
$y = call($admin, 'dashboard', 'boss'); $m = $y['money']; $m0 = $z['money'];
chk($m['from'] === $fy && round($m['received'] - $m0['received'], 2) == 250000, 'received: only payments dated in this financial year');
chk(round($m['due'] - $m0['due'], 2) == 50200000 && $m['due_n'] - $m0['due_n'] === 2, 'due now: the balance of projects past the early stages, the bank\'s part too');
chk(round($m['early'] - $m0['early'], 2) == 150000 && $m['early_n'] - $m0['early_n'] === 1, 'not due yet: the balance of projects in the early stages');
$pend = call($admin, 'acc', 'ac_pending'); chk($pend['_code'] !== 200 || abs(array_sum(array_column($pend['rows'], 'due')) - $m['due']) < 0.01, 'due now is the total of Accounts › Pending payments');
chk($pend['_code'] === 200, 'Accounts › Pending payments was read');
$ids = array_column($y['dues']['rows'], 'id'); chk($y['dues']['n'] - $z['dues']['n'] === 1 && in_array($p1, $ids) && !in_array($p3, $ids), 'payments to collect: a customer who owes nothing (only the bank\'s part left) is not asked');
$ins('acc_log', ['kind' => 'remind', 'project_id' => $p1, 'customer_id' => $c1, 'user_id' => 1, 'created' => $utc(0)]);
[, $p5] = $proj('DB Owes less', 'Material delivery', 40000000); $ids = array_column(call($admin, 'dashboard', 'boss')['dues']['rows'], 'id');
chk(in_array($p5, $ids) && (!in_array($p1, $ids) || array_search($p5, $ids) < array_search($p1, $ids)), 'a customer reminded in the last 3 days comes after the others');

/* tax bills of earlier months not marked as filed */
$last = date('Y-m-d', strtotime('last day of last month')); $g = $ins('gen_docs', ['customer_id' => $c1, 'kind' => 'tax', 'number' => 'DB/1', 'issued_on' => $last, 'data' => '{}']); $ins('gen_docs', ['customer_id' => $c2, 'kind' => 'tax', 'number' => 'DB/2', 'issued_on' => $day(0), 'data' => '{}']);
$t = call($admin, 'dashboard', 'boss')['tax']; chk($t['n'] - $z['tax']['n'] === 1 && $t['last'] === $last, 'tax bills: only those of earlier months');
$db->exec("UPDATE gen_docs SET filed_at='2026-01-01 00:00:00' WHERE id=$g"); chk(call($admin, 'dashboard', 'boss')['tax']['n'] === $z['tax']['n'], 'a filed bill leaves the list');

/* projects */
$q = $z['run']; $w = call($admin, 'dashboard', 'boss');
chk($w['run']['n'] - $q['n'] === 4 && $w['run']['steps'][0] - $q['steps'][0] === 1 && $w['run']['steps'][1] - $q['steps'][1] === 3 && array_sum($w['run']['steps']) === $w['run']['n'], 'running projects by step group; a completed one is not counted');
chk($w['run']['n'] === (int)call($admin, 'dashboard', 'get')['proj_active'], 'the same number as the other dashboard');
[, $s1] = $proj('DB Slow', 'DISCOM inspection', 0, [], [], $rules['slow'] + 2); [, $s2] = $proj('DB Just in time', 'DISCOM inspection', 0, [], [], $rules['slow'] - 1);
$v = call($admin, 'dashboard', 'boss')['run']; $sl = array_column($v['slow'], null, 'id');
chk($v['slow_n'] - $q['slow_n'] === 1 && $sl[$s1]['days'] === $rules['slow'] + 2 && !isset($sl[$s2]), 'not moved: longer in one stage than the rule in Settings');
chk(array_sum(array_column($v['by'], 1)) === $v['slow_n'], 'the stages add up to that number');
$valid = 30; $fee = function ($n, $left, $rf = 0) use ($ins, $day, $valid) { $c = $ins('customers', ['name' => $n, 'phone' => '9847003' . random_int(100, 999)]); $ins('fees', ['customer_id' => $c, 'kind' => 'feasibility', 'paid' => 1, 'paid_on' => $day($left - $valid)]); if ($rf) $ins('fees', ['customer_id' => $c, 'kind' => 'registration', 'paid' => 1, 'paid_on' => $day(0)]); return $c; };
$f1 = $fee('DB Feas soon', 1); $f2 = $fee('DB Feas out', -3); $f3 = $fee('DB Feas long', 20); $f4 = $fee('DB Feas done', 1, 1); $f5 = $fee('DB Feas old', -30);
[, $k1] = $proj('DB Papers', 'KSEB documents submission', 0);
$w = call($admin, 'dashboard', 'boss')['proj']; $fr = array_column(array_filter($w['rows'], fn($r) => $r['k'] === 'feas'), 'left', 'id'); $kr = array_values(array_filter($w['rows'], fn($r) => $r['k'] === 'kseb' && $r['id'] === $k1));
chk(($fr[$f1] ?? null) === 1 && ($fr[$f2] ?? null) === -3 && !isset($fr[$f3]) && !isset($fr[$f4]) && !isset($fr[$f5]), 'feasibility: about to end or just ended; not with the registration fee paid, not an old one');
chk($kr && $kr[0]['miss'] === $kr[0]['total'] && $kr[0]['total'] > 0, 'KSEB papers: a project at the papers stage with papers missing');
echo "$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
