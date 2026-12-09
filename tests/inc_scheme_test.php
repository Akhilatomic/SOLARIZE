<?php
// Incentive schemes (Settings › Incentives, api/incscheme.php): rates per month, paid amounts fixed, the sign-in notice, delete/restore.
// Usage: php tests/inc_scheme_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
require_once __DIR__ . '/_onboard.php';
$dbPath = $argv[2] ?? '';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/iscjar_' . $name . '_' . getmypid() . '.txt']; }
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
function by_cid($rows, $cid) { foreach ((array)$rows as $r) if ((int)($r['customer_id'] ?? 0) === $cid) return $r; return null; }

echo "Incentive schemes\n";
$admin = actor('admin'); $sam = actor('sam'); $ba = actor('ba'); $am = actor('am');
$pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
if (!$dbPath || !is_file($dbPath)) { chk(false, 'database path given'); exit(1); }
$db = new PDO('sqlite:' . $dbPath); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$ids = [];
foreach ([['Sam Scheme', 'iscsam', 'sales', $sam], ['Bina Partner', 'iscba', 'ba', $ba], ['Anu Manager', 'iscam', 'assistant_manager', $am]] as [$n, $un, $role, $who]) {
  $ids[$un] = (int)(call($admin, 'admin', 'user_save', ['name' => $n, 'username' => $un, 'role' => $role, 'active' => 1, 'password' => $pw])['id'] ?? 0);
  call($who, 'auth', 'login', ['username' => $un, 'password' => $pw]);
}
chk($ids['iscsam'] && $ids['iscba'] && $ids['iscam'], 'staff, BA and manager signed in');

// the scheme that was fixed in code is the first row
$L = call($admin, 'comm', 'inc_list');
$seed = null; foreach ($L['rows'] ?? [] as $s) if ($s['name'] === 'Milestone scheme') $seed = $s;
chk($seed && $seed['start_ym'] === '2026-11' && $seed['end_ym'] === '' && (float)$seed['own_rate'] === 3000.0 && $seed['tiers'] === [[2, 1000], [5, 2000], [null, 3000]] && (int)$seed['notice'] === 0,
  'seeded: Milestone scheme from Nov 2026, own ₹3,000, steps 1–2 ₹1,000 · 3–5 ₹2,000 · 6+ ₹3,000, notice off');
chk(($L['now'] ?? '') === date('Y-m') && (int)($L['current'] ?? 0) === (int)($seed['id'] ?? -1), 'this month runs on it');
chk(call($sam, 'comm', 'inc_list')['_code'] === 403 && call($sam, 'comm', 'scheme_save', ['name' => 'X', 'start_ym' => '2027-01', 'own_rate' => 1, 'tiers' => [[null, 1]]])['_code'] === 403, 'staff cannot list or save schemes');
chk(call($am, 'comm', 'scheme_notice', ['id' => $seed['id'], 'on' => 1])['_code'] === 403, 'a manager cannot switch the notice');

// the form is checked
$ok = ['name' => 'Bad', 'start_ym' => '2027-01', 'end_ym' => '', 'own_rate' => 1000, 'tiers' => [[2, 100], [null, 200]]];
foreach ([['name' => ''], ['start_ym' => '2027-13'], ['end_ym' => '2026-12'], ['own_rate' => -5], ['own_rate' => 'abc'], ['tiers' => []], ['tiers' => [[3, 100], [2, 200], [null, 300]]], ['tiers' => [[0, 100], [null, 200]]], ['tiers' => [[2, 100], [null, -1]]]] as $bad) {
  $r = call($admin, 'comm', 'scheme_save', $bad + $ok);
  chk($r['_code'] === 400 && ($r['error'] ?? '') !== '', 'refused: ' . json_encode($bad) . ' → ' . ($r['error'] ?? $r['_code']));
}
chk(!array_filter(call($admin, 'comm', 'inc_list')['rows'] ?? [], fn($s) => $s['name'] === 'Bad'), 'nothing saved from a refused form');

// customers of Sam: two in Jan 2027, one in Feb 2027, all office leads of 4 kW
$mk = function ($name, $phone, $ym) use ($sam, $admin, $db) {
  $cid = (int)(onb($sam, 'customers', 'save', ['name' => $name, 'phone' => $phone, 'lead_type' => 'office'])['id'] ?? 0);
  $db->prepare('UPDATE customers SET created=? WHERE id=?')->execute([$ym . '-10 06:00:00', $cid]);
  call($admin, 'projects', 'save', ['customer_id' => $cid, 'title' => 'Roof', 'kw' => 4, 'cost' => 240000]);
  call($admin, 'comm', 'approve', ['customer_id' => $cid, 'lead_type' => 'office', 'ok' => 1]);
  return $cid;
};
$amt = fn($cid) => (float)(by_cid(call($admin, 'comm', 'list', null, '&kind=incentive')['rows'] ?? [], $cid)['amount'] ?? -1);
$c1 = $mk('Isc Jan One', '9300000001', '2027-01'); $c2 = $mk('Isc Jan Two', '9300000002', '2027-01'); $c3 = $mk('Isc Feb One', '9300000003', '2027-02');
chk($c1 && $c2 && $c3, 'customers added and approved');
chk($amt($c1) === 4000.0 && $amt($c2) === 4000.0 && $amt($c3) === 4000.0, 'old scheme: 1st and 2nd company project ₹1,000 × 4 kW');

// a new scheme from Feb 2027
$feb = ['name' => 'Feb push', 'start_ym' => '2027-02', 'end_ym' => '', 'own_rate' => 5000, 'tiers' => [[1, 1500], [null, 2500]], 'msg' => 'Go team', 'notice' => 1];
$r = call($admin, 'comm', 'scheme_save', $feb); $febId = (int)($r['id'] ?? 0);
chk($r['_code'] === 200 && $febId > 0, 'admin adds a scheme from Feb 2027');
chk($amt($c3) === 6000.0, 'Feb customer now on the new scheme: ₹1,500 × 4 kW');
chk($amt($c1) === 4000.0 && $amt($c2) === 4000.0, 'Jan customers keep the old scheme');
$row3 = by_cid(call($admin, 'comm', 'list', null, '&kind=incentive')['rows'] ?? [], $c3);
chk(strpos((string)($row3['calc'] ?? ''), '1,500') !== false, 'the working shows the new rate: ' . ($row3['calc'] ?? ''));

// paid on = fixed; unpaid follows edits
chk(call($admin, 'comm', 'save', ['customer_id' => $c3, 'p1_amount' => 1000, 'p1_date' => date('Y-m-d'), 'p1_ref' => 'UTR1'])['_code'] === 200, 'part 1 paid on the Feb customer');
$c4 = $mk('Isc Feb Two', '9300000004', '2027-02');
chk($amt($c4) === 10000.0, '2nd Feb project: ₹2,500 × 4 kW');
$r = call($admin, 'comm', 'scheme_save', ['id' => $febId, 'tiers' => [[1, 2000], [null, 3000]]] + $feb);
chk($r['_code'] === 200 && $amt($c4) === 12000.0, 'rates edited: the unpaid amount follows (₹3,000 × 4 kW)');
chk($amt($c3) === 6000.0, 'the paid-on amount stays as it was');

// the month's milestone view shows the month's scheme
$m = call($sam, 'comm', 'milestone', null, '&month=2027-02');
chk(($m['scheme'] ?? false) === true && ($m['scheme_name'] ?? '') === 'Feb push' && ($m['tiers'] ?? null) === [[1, 2000], [null, 3000]] && (float)($m['own_rate'] ?? 0) === 5000.0, 'staff milestone for Feb 2027 shows Feb push and its rates');
$m = call($sam, 'comm', 'milestone', null, '&month=2027-01');
chk(($m['scheme_name'] ?? '') === 'Milestone scheme', '… and Jan 2027 the old scheme');

// an end month leaves later months without a scheme
call($admin, 'comm', 'scheme_save', ['id' => $febId, 'end_ym' => '2027-02', 'tiers' => [[1, 2000], [null, 3000]]] + $feb);
$c5 = (int)(onb($sam, 'customers', 'save', ['name' => 'Isc Mar One', 'phone' => '9300000005', 'lead_type' => 'office'])['id'] ?? 0);
$db->prepare('UPDATE customers SET created=? WHERE id=?')->execute(['2027-03-10 06:00:00', $c5]);
$r5 = by_cid(call($admin, 'comm', 'list', null, '&kind=incentive')['rows'] ?? [], $c5);
chk($r5 && (int)$r5['scheme'] === 1 && $r5['pending'] === 1, 'March still under the old scheme (it has no end): needs approval');
$seedFull = ['name' => 'Milestone scheme', 'start_ym' => '2026-11', 'end_ym' => '2027-02', 'own_rate' => 3000, 'tiers' => [[2, 1000], [5, 2000], [null, 3000]], 'msg' => '', 'notice' => 0];
call($admin, 'comm', 'scheme_save', ['id' => $seed['id']] + $seedFull);
$r5 = by_cid(call($admin, 'comm', 'list', null, '&kind=incentive')['rows'] ?? [], $c5);
chk($r5 && (int)$r5['scheme'] === 0 && $r5['pending'] === 0, 'both end in Feb 2027: March has no scheme — no approval step, amount typed by hand');
chk(call($admin, 'comm', 'save', ['customer_id' => $c5, 'amount' => 777])['_code'] === 200 && $amt($c5) === 777.0, 'typed amount kept in a month with no scheme');
chk($amt($c1) === 4000.0 && $amt($c4) === 12000.0, 'earlier months unchanged by the end months');
$seedFull['end_ym'] = ''; call($admin, 'comm', 'scheme_save', ['id' => $seed['id']] + $seedFull);

// the sign-in notice
$names = fn($who) => array_column(call($who, 'comm', 'inc_notice')['rows'] ?? [], 'name');
call($admin, 'comm', 'scheme_save', ['id' => $febId, 'start_ym' => '2027-02', 'end_ym' => '', 'tiers' => [[1, 2000], [null, 3000]]] + $feb);
chk($names($sam) === ['Feb push'], 'staff: the scheme starting later with its notice on');
call($admin, 'comm', 'scheme_notice', ['id' => $seed['id'], 'on' => 1]);
$n = call($sam, 'comm', 'inc_notice')['rows'] ?? [];
chk(array_column($n, 'name') === ['Milestone scheme', 'Feb push'] && (int)$n[0]['current'] === 1 && (int)$n[1]['current'] === 0 && $n[1]['msg'] === 'Go team' && $n[1]['tiers'] === [[1, 2000], [null, 3000]], 'notice on for this month\'s scheme too: both, current first, with rates and message');
call($admin, 'comm', 'scheme_notice', ['id' => $febId, 'on' => 0]);
chk($names($sam) === ['Milestone scheme'], 'notice switched off: not shown');
$old = (int)(call($admin, 'comm', 'scheme_save', ['name' => 'Older one', 'start_ym' => '2026-10', 'end_ym' => '', 'own_rate' => 100, 'tiers' => [[null, 100]], 'msg' => '', 'notice' => 1])['id'] ?? 0);
chk($old && $names($sam) === ['Milestone scheme'], 'a scheme replaced by a later one is not announced');
chk($names($ba) === [] && $names($admin) === [] && $names($am) === ['Milestone scheme'], 'not for a BA or the admin; a manager (staff) gets it');

// delete → Recycle bin; restore = admin only
$feb3 = $amt($c3);
chk(call($admin, 'comm', 'scheme_delete', ['id' => $febId])['_code'] === 200, 'admin deletes Feb push');
chk($amt($c4) === 4000.0, 'unpaid Feb amount back on the old scheme: 2nd company project ₹1,000 × 4 kW');
chk($amt($c3) === $feb3, 'the paid-on amount stays');
$t = $db->query("SELECT id, kind FROM trash WHERE kind='Incentive scheme' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
chk($t && $t['kind'] === 'Incentive scheme', 'it is in the Recycle bin');
chk(call($am, 'trash', 'restore', ['id' => (int)$t['id']])['_code'] === 403, 'a manager cannot restore it');
chk(call($admin, 'trash', 'restore', ['id' => (int)$t['id']])['_code'] === 200 && $amt($c4) === 12000.0, 'the admin restores it: the amount follows again');
call($admin, 'comm', 'scheme_delete', ['id' => $old]);
call($admin, 'comm', 'scheme_notice', ['id' => $seed['id'], 'on' => 0]);

// an approved incentive removed (added by mistake): back to "To approve", in the Recycle bin; a paid-on one is refused
$r = call($admin, 'comm', 'remove', ['customer_id' => $c4]);
chk($r['_code'] === 200 && $r['row'] && (int)$r['row']['pending'] === 1 && $r['row']['appr'] === '' && $r['row']['amount'] == 0, 'removed: the customer waits for approval again');
chk($amt($c3) === $feb3, 'the paid-on incentive of the month stays');
chk(call($admin, 'comm', 'remove', ['customer_id' => $c3])['_code'] === 409, 'a paid-on incentive cannot be removed');
$t = $db->query("SELECT id FROM trash WHERE kind='Incentive' ORDER BY id DESC LIMIT 1")->fetchColumn();
chk($t && call($admin, 'trash', 'restore', ['id' => (int)$t])['_code'] === 200 && $amt($c4) === 12000.0, 'restored from the Recycle bin: approved again, the amount worked out');

// audit
$n = (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE entity='inc_schemes'")->fetchColumn();
chk($n >= 6, "changes are in the audit log ($n lines)");
$db = null;
echo "inc_scheme: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
