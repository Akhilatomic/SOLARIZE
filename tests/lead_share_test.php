<?php
// The admin's "Team" switch on the dashboard card "New leads to contact" (api/claims.php lead_share, POST meta/share):
// off = leads nobody has claimed are the admin's alone; on = everyone who can claim sees and claims them again.
// Usage: php tests/lead_share_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$dbPath = $argv[2] ?? '';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/lsjar_' . $name . '_' . getmypid() . '.txt']; }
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

echo "Leads: the admin's switch keeps new leads from the team\n";
if ($dbPath === '') { echo "  FAIL needs the sqlite path\n"; exit(1); }
$admin = actor('admin'); $s1 = actor('s1');
$pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
if (!is_file($dbPath)) { echo "  FAIL no database at $dbPath\n"; exit(1); }
$u1 = (int)(call($admin, 'admin', 'user_save', ['name' => 'Share One', 'username' => 'shareone', 'role' => 'sales', 'active' => 1, 'can_claim' => 1, 'password' => $pw])['id'] ?? 0);
chk($u1 && call($s1, 'auth', 'login', ['username' => 'shareone', 'password' => $pw])['_code'] === 200, 'a sales user who can claim');
$am = actor('am'); /* the assistant manager reads the audit log by default */
$u2 = (int)(call($admin, 'admin', 'user_save', ['name' => 'Share Manager', 'username' => 'sharemgr', 'role' => 'assistant_manager', 'active' => 1, 'can_claim' => 1, 'password' => $pw])['id'] ?? 0);
chk($u2 && call($am, 'auth', 'login', ['username' => 'sharemgr', 'password' => $pw])['_code'] === 200, 'an assistant manager');

$db = new PDO('sqlite:' . $dbPath); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->exec('PRAGMA busy_timeout=5000');
$db->exec("INSERT OR REPLACE INTO settings(k,v) VALUES('hk_last','" . time() . "')"); /* no hourly check in the middle of the test */
$now = gmdate('Y-m-d H:i:s');
$mk = function ($name, $phone, $uid) use ($db, $now) {
  $db->prepare("INSERT INTO leads(name,phone,source,status,notify,assigned_to,claimed_at,added_by,meta_id,meta_campaign,created,updated,lead_type) VALUES(?,?,'Meta Ads','New',1,?,?,'Meta Ads',?,'Share test',?,?,'meta')")
     ->execute([$name, $phone, $uid, $uid ? $now : '', 'ls' . random_int(100000, 999999), $now, $now]);
  return (int)$db->lastInsertId();
};
$free = $mk('Share Free Lead', '9847555001', null);
$mine = $mk('Share Mine Lead', '9847555002', $u1);
$ids = fn($rows) => array_map('intval', array_column(array_filter((array)$rows, 'is_array'), 'id'));
$listIds = fn($who) => $ids(array_filter(call($who, 'leads', 'list'), fn($x) => is_array($x) && isset($x['id'])));

/* on (the default) */
$f = call($s1, 'meta', 'feed');
chk((call($admin, 'meta', 'feed')['share'] ?? null) === 1, 'on unless the admin switches it off');
chk(!array_key_exists('share', $f) && !array_key_exists('share_by', $f) && !array_key_exists('share_at', $f), 'the team\'s feed says nothing about the switch');
chk(in_array($free, $ids($f['pool'] ?? [])) && in_array($free, $ids($f['leads'] ?? [])), 'on: the team sees the unclaimed lead on the card and in the bell');
chk(call($s1, 'meta', 'share', ['on' => 0])['_code'] === 403, 'only the admin can use the switch');
chk(($db->query("SELECT v FROM settings WHERE k='lead_share'")->fetchColumn()) === false, 'nothing stored after the refused try');

/* off */
$r = call($admin, 'meta', 'share', ['on' => 0]);
chk(($r['_code'] ?? 0) === 200 && ($r['share'] ?? null) === 0, 'the admin switches it off');
chk(call($admin, 'meta', 'share', null)['_code'] === 405, 'the switch is a POST');
$f = call($s1, 'meta', 'feed');
chk(!array_key_exists('share', $f) && !array_key_exists('share_by', $f), 'off: still nothing about the switch in the team\'s feed');
chk(!in_array($free, $ids($f['pool'] ?? [])) && ($f['pool_n'] ?? -1) === 0, 'off: not on the team\'s dashboard card');
chk(!in_array($free, $ids($f['leads'] ?? [])) && in_array($mine, $ids($f['leads'] ?? [])), 'off: not in the team\'s bell; their own lead still is');
$l = $listIds($s1);
chk(!in_array($free, $l) && in_array($mine, $l), 'off: not on the team\'s Leads page; their own lead still is');
chk(call($s1, 'leads', 'get', null, "&id=$free")['_code'] === 404, 'off: the team cannot open it');
$c = call($s1, 'leads', 'claim', ['id' => $free]);
chk(($c['_code'] ?? 0) === 404 && ($c['error'] ?? '') === 'This lead is no longer available', 'off: the team cannot claim it, and is not told why');
chk(empty($db->query("SELECT assigned_to FROM leads WHERE id=$free")->fetchColumn()), 'off: the lead is still unclaimed');
$p = call($s1, 'app', 'poll', null, '&lead=0&notif=0');
chk(!in_array($free, $ids($p['leads'] ?? [])), 'off: the Android app does not announce it to the team');
$fa = call($admin, 'meta', 'feed');
chk(in_array($free, $ids($fa['pool'] ?? [])) && ($fa['share'] ?? null) === 0, 'off: the admin still sees it on the card');
chk(($fa['share_by'] ?? '') === 'Boss' && abs(($fa['share_at'] ?? 0) - time()) < 120, 'off: the admin sees who switched it and when');
chk((int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action='lead_share' AND detail LIKE '%kept for the admin%'")->fetchColumn() === 1, 'the audit log records the switch');
$day = date('Y-m-d'); $sw = fn($rows) => array_filter((array)$rows, fn($x) => is_array($x) && (($x['action'] ?? '') === 'lead_share' || (($x['m'] ?? '') === 'meta' && ($x['a'] ?? '') === 'share')));
$la = call($admin, 'alog', 'list', null, "&day=$day"); $lm = call($am, 'alog', 'list', null, "&day=$day");
chk(($la['_code'] ?? 0) === 200 && count($sw($la['rows'] ?? [])) >= 1, 'the admin sees the switch in the audit log');
chk(($lm['_code'] ?? 0) === 200 && count($sw($lm['rows'] ?? [])) === 0, 'the assistant manager\'s audit log has no trace of it');
$cntOf = fn($r) => (int)(array_values(array_filter($r['days'] ?? [], fn($d) => $d['d'] === $day))[0]['n'] ?? -1);
chk($cntOf($lm) >= 0 && $cntOf($la) - $cntOf($lm) === count($sw($la['rows'] ?? [])), 'nor in the day\'s line count');

/* the admin hands one lead to the salesperson while it is off */
$held = $mk('Share Handed Lead', '9847555003', null);
chk(call($admin, 'leads', 'assign', ['id' => $held, 'user_id' => $u1])['_code'] === 200 && in_array($held, $listIds($s1)), 'off: a lead the admin assigns still reaches its new owner');

/* on again */
chk((call($admin, 'meta', 'share', ['on' => 1])['share'] ?? null) === 1, 'the admin switches it back on');
$f = call($s1, 'meta', 'feed');
chk(in_array($free, $ids($f['pool'] ?? [])) && !array_key_exists('share', $f), 'on again: the unclaimed lead is back for the team');
$rec = call($s1, 'dashboard', 'recent'); $recTxt = json_encode($rec);
chk(($rec['_code'] ?? 0) === 200 && strpos($recTxt, 'lead_share') === false && strpos($recTxt, 'kept for the admin') === false, 'the team\'s Recent activity has no trace of the switch');
$c = call($s1, 'leads', 'claim', ['id' => $free]);
chk(($c['_code'] ?? 0) === 200 && (int)$db->query("SELECT assigned_to FROM leads WHERE id=$free")->fetchColumn() === $u1, 'on again: the team can claim it');

@unlink($admin['jar']); @unlink($s1['jar']); @unlink($am['jar']);
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
