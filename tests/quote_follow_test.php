<?php
// Quotation follow-up (api/quote_follow.php): a given quotation makes the lead Quoted with a call-back; quoted leads with no next call are reminded.
// Usage: php tests/quote_follow_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$dbPath = $argv[2] ?? '';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/qfjar_' . $name . '_' . getmypid() . '.txt']; }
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

echo "Quotation follow-up\n";
if ($dbPath === '' || !is_file($dbPath)) { echo "  FAIL needs the sqlite path\n"; exit(1); }
$admin = actor('admin'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$db = new PDO('sqlite:' . $dbPath); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec('PRAGMA busy_timeout=5000');



$U = []; $W = [];
foreach (['qfone', 'qftwo'] as $n) { $W[$n] = actor($n); $U[$n] = (int)(call($admin, 'admin', 'user_save', ['name' => "User $n", 'username' => $n, 'role' => 'sales', 'active' => 1, 'can_claim' => 1, 'password' => $pw])['id'] ?? 0); call($W[$n], 'auth', 'login', ['username' => $n, 'password' => $pw]); }
$s1 = $W['qfone']; $s2 = $W['qftwo']; $lead = fn($id) => $db->query('SELECT * FROM leads WHERE id=' . (int)$id)->fetch();
$db->exec("DELETE FROM settings WHERE k='qf_day'"); $db->exec("UPDATE leads SET qf_sent='" . date('Y-m-d') . "'"); $ph = 9000055500;
$mk = function ($name, $who = null) use ($s1, &$ph) { return (int)(call($who ?? $s1, 'leads', 'save', ['name' => $name, 'phone' => (string)$ph++, 'lead_type' => 'office'])['id'] ?? 0); };
$quote = fn($lid, $who = null, $x = []) => call($who ?? $s1, 'qm', 'save', $x + ['lead_id' => $lid, 'status' => 'Draft', 'doc' => ['price' => 200000, 'items' => [], 'customer' => ['name' => 'X']]]);
$given = fn($q, $who = null) => call($who ?? $s1, 'qm', 'given', ['id' => $q]);
$next = function ($days) use ($db) { $cfg = json_decode((string)$db->query("SELECT v FROM settings WHERE k='hr_cfg'")->fetchColumn(), true) ?: []; $off = $cfg['week_off'] ?? [0]; $hol = array_column($cfg['holidays'] ?? [], 'date'); $t = strtotime("+$days days 12:00"); while (in_array((int)date('w', $t), $off) || in_array(date('Y-m-d', $t), $hol, true)) $t += 86400; return date('Y-m-d', $t) . ' 10:00'; };

$a = $mk('Quote One'); $q1 = (int)($quote($a)['id'] ?? 0); $l = $lead($a);
chk($q1 && $l['status'] === 'New' && $l['callback_at'] === '', 'saving a draft changes nothing on the lead');
$r = $given($q1); $l = $lead($a);
chk(($r['follow']['quoted'] ?? 0) === 1 && $l['status'] === 'Quoted', 'given to the customer: the lead is Quoted');
chk($l['callback_at'] === $next(2) && str_contains($l['callback_note'], 'ask what they decided') && (int)$l['callback_by'] === $U['qfone'] && (int)$l['callback_sent'] === 0, 'and has a call-back in 2 days at 10, on a working day: ' . $l['callback_at']);
chk((bool)$db->query("SELECT 1 FROM notes WHERE entity='leads' AND entity_id=$a AND text LIKE 'Quotation%automatic)'")->fetchColumn(), 'a note says so');
chk($given($q1)['follow'] === null && $lead($a)['callback_at'] === $l['callback_at'], 'giving it again changes nothing');

$b = $mk('Quote Two'); $q2 = (int)$quote($b)['id']; $mine = date('Y-m-d', time() + 86400 * 5) . ' 15:30'; call($s1, 'leads', 'callback', ['id' => $b, 'at' => $mine, 'note' => 'my own']);
$r = call($s1, 'qm', 'status', ['id' => $q2, 'status' => 'Sent']); $l = $lead($b); chk($l['status'] === 'Quoted' && $l['callback_at'] === $mine && $l['callback_note'] === 'my own', 'status Sent counts as given; a call-back of their own is kept');
$c = $mk('Quote Three'); $quote($c, null, ['status' => 'Sent']); chk($lead($c)['status'] === 'Quoted' && $lead($c)['callback_at'] !== '', 'saved as Sent at once: the same');
$d = $mk('Quote Appt'); $q4 = (int)$quote($d)['id']; $db->exec("UPDATE leads SET appt='" . date('Y-m-d', time() + 86400 * 3) . "' WHERE id=$d"); $given($q4); chk($lead($d)['status'] === 'Quoted' && $lead($d)['callback_at'] === '', 'an appointment to come is enough: no call-back on top');
$db->exec("UPDATE leads SET callback_at='2026-01-01 10:00', status='Contacted' WHERE id=$a"); $given($q1); chk($lead($a)['callback_at'] === $next(2), 'a call-back that is over is moved on');

$e = $mk('Quote Others'); $q5 = (int)$quote($e)['id']; chk($given($q5, $s2)['follow'] === null && $lead($e)['status'] === 'New', "a colleague's lead is not touched");
$db->exec("UPDATE leads SET status='Lost' WHERE id=$e"); chk($given($q5)['follow'] === null && $lead($e)['status'] === 'Lost', 'a lost lead stays lost');
$rules = call($admin, 'settings', 'get')['rules']; call($admin, 'settings', 'save', ['key' => 'rules', 'value' => ['quote_days' => 0] + $rules]);
$f = $mk('Quote Off'); $given((int)$quote($f)['id']); chk($lead($f)['status'] === 'Quoted' && $lead($f)['callback_at'] === '', 'switched off in Settings › Rules: Quoted, no call-back');
call($admin, 'settings', 'save', ['key' => 'rules', 'value' => ['quote_days' => 5] + $rules]); $g = $mk('Quote Five'); $given((int)$quote($g)['id']); chk($lead($g)['callback_at'] === $next(5), 'the days follow the rule'); call($admin, 'settings', 'save', ['key' => 'rules', 'value' => ['quote_days' => 2] + $rules]);

/* quoted, and nothing next */
if ((int)date('G') >= 9) {
  $bell = fn($who) => array_values(array_filter(call($who, 'disc', 'notifs')['rows'] ?? [], fn($n) => $n['kind'] === 'quote_fu')); $day = fn() => $db->exec("DELETE FROM settings WHERE k='qf_day'"); $read = fn() => $db->exec("UPDATE notifs SET seen=1 WHERE kind='quote_fu'");
  $ids = "$a,$b,$c,$d,$f,$g"; $db->exec("UPDATE quotes SET date='" . date('Y-m-d', time() - 86400 * 3) . "' WHERE lead_id IN ($ids)"); $day(); chk(count($bell($s1)) === 1 && str_contains($bell($s1)[0]['text'], 'Quote Off') && (int)$bell($s1)[0]['lead_id'] === $f, 'the one with no next call is reminded, the others are not');
  $read(); $day(); chk($bell($s1) === [], 'not again the next day');
  $db->exec("UPDATE leads SET callback_at='', appt='', qf_sent='' WHERE id IN ($ids)"); $day(); $x = $bell($s1); chk(count($x) === 1 && str_contains($x[0]['text'], '6 customers') && str_contains($x[0]['text'], 'and 3 more') && !(int)$x[0]['lead_id'] && $bell($s2) === [], 'several: one line, only to the one who holds them');
  $ap = array_filter(call($s1, 'app', 'poll', null, '&lead=0&notif=0')['alerts'] ?? [], fn($n) => $n['kind'] === 'quote_fu' && $n['title'] === 'Quotation follow-up'); chk((bool)$ap, 'the phone app gets it');
} else chk(true, 'daily reminder: skipped before 9 in the morning');
foreach ($U as $id) $db->exec("UPDATE users SET active=0 WHERE id=$id"); $db->exec("UPDATE leads SET status='Lost' WHERE name LIKE 'Quote %' AND phone LIKE '90000555%'");
echo "\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
