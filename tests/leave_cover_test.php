<?php
// Leave cover: one person covers for everyone on leave (api/leave_cover.php).
// Usage: php tests/leave_cover_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$dbPath = $argv[2] ?? '';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/lvjar_' . $name . '_' . getmypid() . '.txt']; }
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

echo "Leave cover\n";
if ($dbPath === '' || !is_file($dbPath)) { echo "  FAIL needs the sqlite path\n"; exit(1); }
$admin = actor('admin'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$db = new PDO('sqlite:' . $dbPath); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec('PRAGMA busy_timeout=5000');
$U = []; $W = []; foreach (['lvanu' => 'sales', 'lvbiju' => 'sales', 'lvother' => 'sales', 'lvba' => 'ba'] as $n => $role) { $W[$n] = actor($n); $U[$n] = (int)(call($admin, 'admin', 'user_save', ['name' => "User $n", 'username' => $n, 'role' => $role, 'active' => 1, 'can_claim' => 1, 'password' => $pw])['id'] ?? 0) ?: (int)$db->query("SELECT id FROM users WHERE username='$n'")->fetchColumn(); call($W[$n], 'auth', 'login', ['username' => $n, 'password' => $pw]); }
$anu = $U['lvanu']; $biju = $U['lvbiju']; $boss = (int)$db->query("SELECT id FROM users WHERE username='boss'")->fetchColumn(); $td = date('Y-m-d'); $dd = fn($n) => date('Y-m-d', time() + $n * 86400);
$db->exec("UPDATE leaves SET cover_told=1"); $db->exec("DELETE FROM settings WHERE k='leave_cover'");
$set = fn($v, $who = null) => call($who ?? $admin, 'settings', 'save', ['key' => 'leave_cover', 'value' => $v]);
$bell = fn($who, $k = 'cover') => array_values(array_filter(call($who, 'disc', 'notifs')['rows'] ?? [], fn($x) => $x['kind'] === $k)); $clear = fn() => $db->exec('UPDATE notifs SET seen=1');
$leave = function ($u, $f, $t, $half = '', $st = 'Approved') use ($db) { $db->exec("INSERT INTO leaves(user_id,type,from_date,to_date,half,days,status) VALUES($u,'CL','$f','$t','$half',1,'$st')"); return (int)$db->lastInsertId(); };
$ph = 9000099900; $lead = function ($n, $u) use ($admin, $db, &$ph) { $id = (int)call($admin, 'leads', 'save', ['name' => $n, 'phone' => (string)$ph++, 'lead_type' => 'office', 'status' => 'Contacted'])['id']; $db->exec("UPDATE leads SET assigned_to=$u, claimed_at=CURRENT_TIMESTAMP, notify=0 WHERE id=$id"); return $id; };
$a = $lead('LV Lead Anu', $anu); $o = $lead('LV Lead Other', $U['lvother']); $get = fn($who, $id) => call($who, 'leads', 'get', null, "&id=$id"); $ids = fn($who) => array_map('intval', array_column(call($who, 'leads', 'list'), 'id'));
$cu = (int)call($admin, 'customers', 'save', ['name' => 'LV Customer', 'phone' => (string)$ph++])['id']; $pr = (int)call($admin, 'pipeline', 'start', ['customer_id' => $cu, 'kw' => 3])['id']; $db->exec("UPDATE customers SET owner_id=$anu, exec_id=$anu WHERE id=$cu");
$tsk = (int)(call($admin, 'tasks', 'save', ['title' => 'LV Task', 'assigned_to' => $anu, 'due_date' => $dd(2)])['id'] ?? 0);

chk($set($U['lvba'])['_code'] === 400 && $set(999999)['_code'] === 400 && $set($biju, $W['lvanu'])['_code'] === 403, 'the cover is an active staff member, chosen by the admin');
$l1 = $leave($anu, $dd(-1), $dd(2)); $clear(); call($admin, 'pipeline', 'move', ['id' => $pr, 'stage' => 'Loan registration']); chk($bell($W['lvbiju']) === [] && $get($W['lvbiju'], $a)['_code'] === 404, 'nobody chosen: nothing changes');
$set($biju); $clear(); $r = call($admin, 'pipeline', 'move', ['id' => $pr, 'stage' => 'Material delivery']); $x = array_values(array_filter($bell($W['lvbiju']), fn($n) => str_starts_with($n['text'], 'For ')));
chk(count($x) === 1 && $x[0]['text'] === 'For User lvanu (on leave): LV Customer is now at “Material delivery”' && $x[0]['go'] === "#/projects/$pr" && count($bell($W['lvanu'], 'stage')) === 1 && $r['told'] === 'User lvanu (on leave, User lvbiju covers)', 'an alert of someone on leave also goes to the cover; they keep their own');
$p = call($admin, 'projects', 'get', null, "&id=$pr"); chk($p['with'] === 'User lvanu' && $p['with_cover'] === 'User lvbiju', 'the project shows who covers');
$g = $get($W['lvbiju'], $a); chk($g['_code'] === 200 && (int)$g['can_edit'] === 1 && empty($g['masked']) && in_array($a, $ids($W['lvbiju']), true) && !in_array($o, $ids($W['lvbiju']), true) && $get($W['lvbiju'], $o)['_code'] === 404, 'the cover sees and may edit their leads, not anybody else\'s');
$r = call($W['lvbiju'], 'leads', 'callback', ['id' => $a, 'at' => $dd(1) . ' 10:00', 'note' => 'x']); chk($r['_code'] === 200 && (int)$db->query("SELECT assigned_to FROM leads WHERE id=$a")->fetchColumn() === $anu, 'works on it; the lead stays with its owner'); chk($get($W['lvother'], $a)['_code'] === 404, 'others still cannot');
$tl = call($W['lvbiju'], 'tasks', 'list'); chk($tsk && str_contains(json_encode($tl), 'LV Task') && !str_contains(json_encode(call($W['lvother'], 'tasks', 'list')), 'LV Task'), 'and their tasks');
if ((int)(new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('G') < 9) echo "  (before 9 in the morning the first-day line does not go out: that part is skipped)\n";
else { $clear(); $db->exec("DELETE FROM notifs WHERE kind='cover'"); $db->exec("UPDATE leaves SET cover_told=0 WHERE id=$l1"); $x = $bell($W['lvbiju']); chk(count($x) === 1 && $x[0]['text'] === 'User lvanu is on leave until ' . date('d M', time() + 2 * 86400) . '. You cover: 1 lead, 1 project, 1 task.' && $x[0]['go'] === "#/leads/of/$anu", 'first day: what is taken over: ' . ($x[0]['text'] ?? 'none')); $clear(); chk($bell($W['lvbiju']) === [], 'once per leave'); }

/* when the cover cannot */
$l2 = $leave($biju, $td, $td); $db->exec("UPDATE leaves SET cover_told=1"); $clear(); call($admin, 'pipeline', 'move', ['id' => $pr, 'stage' => 'Structure installation']); chk($bell($W['lvbiju']) === [] && $get($W['lvbiju'], $a)['_code'] === 200, 'the cover is away too: not told'); $db->exec("DELETE FROM notifs WHERE kind='cover'");
call($W['lvother'], 'tasks', 'save', ['title' => 'LV Task 2', 'assigned_to' => $anu, 'due_date' => $dd(2)]); $x = array_values(array_filter($bell($admin), fn($n) => str_contains($n['text'], 'LV Task 2'))); chk(count($x) === 1 && str_starts_with($x[0]['text'], 'For User lvanu (on leave): '), 'then the admins are told'); $db->exec("DELETE FROM leaves WHERE id=$l2");
$db->exec("UPDATE leaves SET half='AM' WHERE id=$l1"); $clear(); call($admin, 'pipeline', 'move', ['id' => $pr, 'stage' => 'Electrical installation']); chk($bell($W['lvbiju']) === [] && $get($W['lvbiju'], $a)['_code'] === 404, 'a half day is not covered');
$db->exec("UPDATE leaves SET half='', status='Pending' WHERE id=$l1"); chk($get($W['lvbiju'], $a)['_code'] === 404, 'leave that is not approved is not covered'); $db->exec("UPDATE leaves SET status='Approved', from_date='{$dd(-5)}', to_date='{$dd(-1)}' WHERE id=$l1"); $clear(); call($admin, 'pipeline', 'move', ['id' => $pr, 'stage' => 'KSEB documents submission']);
chk($get($W['lvbiju'], $a)['_code'] === 404 && $bell($W['lvbiju']) === [] && count($bell($W['lvanu'], 'stage')) === 1, 'back from leave: it ends by itself');
$set(0); $db->exec("DELETE FROM settings WHERE k='leave_cover'"); $db->exec("DELETE FROM leaves WHERE id=$l1"); $db->exec("DELETE FROM tasks WHERE title LIKE 'LV Task%'"); $db->exec("DELETE FROM notifs WHERE kind='cover'"); $db->exec("DELETE FROM leads WHERE id IN ($a,$o)"); foreach (['subsidy_track', 'subsidy_log', 'projects'] as $t) $db->exec("DELETE FROM $t WHERE customer_id=$cu"); $db->exec("DELETE FROM customers WHERE id=$cu"); foreach ($U as $id) $db->exec("UPDATE users SET active=0 WHERE id=$id");
echo "\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
