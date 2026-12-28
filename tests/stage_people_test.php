<?php
// Who is told when a project reaches a stage and when it is stuck there (api/stage_people.php).
// Usage: php tests/stage_people_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$dbPath = $argv[2] ?? '';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/spjar_' . $name . '_' . getmypid() . '.txt']; }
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

echo "Projects: the next person is told\n";
if ($dbPath === '' || !is_file($dbPath)) { echo "  FAIL needs the sqlite path\n"; exit(1); }
$admin = actor('admin'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$db = new PDO('sqlite:' . $dbPath); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec('PRAGMA busy_timeout=5000');


$U = []; $W = [];
foreach (['sprun' => 'sales', 'spel' => 'engineer', 'spba' => 'ba'] as $n => $role) { $W[$n] = actor($n); $U[$n] = (int)(call($admin, 'admin', 'user_save', ['name' => "User $n", 'username' => $n, 'role' => $role, 'active' => 1, 'password' => $pw])['id'] ?? 0); call($W[$n], 'auth', 'login', ['username' => $n, 'password' => $pw]); }
$db->exec("DELETE FROM settings WHERE k IN ('stage_people','stuck_day')");
$bell = fn($who, $k = 'stage') => array_values(array_filter(call($who, 'disc', 'notifs')['rows'] ?? [], fn($n) => $n['kind'] === $k));
$read = fn() => $db->exec("UPDATE notifs SET seen=1 WHERE kind IN ('stage','stuck')");
$cid = (int)call($admin, 'customers', 'save', ['name' => 'Stage Cust', 'phone' => '9000088801'])['id']; call($admin, 'customers', 'exec', ['id' => $cid, 'user_id' => $U['sprun']]);
$pid = (int)call($admin, 'pipeline', 'start', ['customer_id' => $cid, 'kw' => 3])['id'];
$move = fn($to, $who = null) => call($who ?? $admin, 'pipeline', 'move', ['id' => $pid, 'stage' => $to]);
chk($bell($W['sprun']) === [], 'starting a project tells nobody unless a person is picked for it');
$r = $move('KSEB feasibility check'); $b = $bell($W['sprun']);
chk(($r['told'] ?? '') === 'User sprun' && count($b) === 1 && str_contains($b[0]['text'], 'Stage Cust') && str_contains($b[0]['text'], 'KSEB feasibility check') && (int)$b[0]['ref_id'] === $pid, 'nobody picked: the person carrying out the project is told');

chk(call($W['sprun'], 'pipeline', 'people')['_code'] === 403 && call($W['sprun'], 'pipeline', 'people_save', ['map' => []])['_code'] === 403, 'only the admin picks the people');
$pp = call($admin, 'pipeline', 'people'); $ids = array_column($pp['users'] ?? [], 'id');
chk(count($pp['stages'] ?? []) === 16 && in_array($U['spel'], $ids, true) && !in_array($U['spba'], $ids, true), 'every stage is listed; a Business Associate cannot be picked');
chk(call($admin, 'pipeline', 'people_save', ['map' => ['electrical' => $U['spba']]])['_code'] === 400 && call($admin, 'pipeline', 'people_save', ['map' => ['electrical' => $U['spel'], 'nonsense' => 1]])['_code'] === 200 && (array)call($admin, 'pipeline', 'people')['map'] === ['electrical' => $U['spel']], 'saved; a wrong person is refused, an unknown stage ignored');
$r = $move('Electrical installation');
chk($r['told'] === 'User spel' && count($bell($W['spel'])) === 1 && $bell($W['sprun']) === [], 'the person picked for the stage is told, and the older line is gone');
chk((call($admin, 'projects', 'get', null, "&id=$pid")['with'] ?? '') === 'User spel', 'the project page says whose turn it is');
$r = $move('KSEB documents submission', $W['spel']); chk(($r['told'] ?? '') === 'User sprun' && count($bell($W['sprun'])) === 1 && $bell($W['spel']) === [], 'when that person moves it on, the next one is told');
$read(); $r = $move('Electrical installation', $W['spel']); chk(($r['told'] ?? 'x') === '' && $bell($W['spel']) === [], 'nobody is told about their own move');
$db->exec("UPDATE users SET active=0 WHERE id={$U['spel']}"); $move('DISCOM inspection'); $r = $move('Electrical installation'); chk($r['told'] === 'User sprun', 'someone switched off is passed over'); $db->exec("UPDATE users SET active=1 WHERE id={$U['spel']}");
$read(); $r = $move('Project completed'); chk($r['told'] === '' && $bell($W['sprun']) === [], 'a completed project tells nobody');

/* stuck */
if ((int)date('G') >= 9) {
  $db->exec("UPDATE projects SET stage='Project completed' WHERE id<>$pid"); $move('Electrical installation'); $read();
  $day = fn() => $db->exec("DELETE FROM settings WHERE k='stuck_day'"); $old = fn($id, $d) => $db->exec("UPDATE project_steps SET created=datetime('now','-$d days') WHERE project_id=$id");
  $day(); chk($bell($W['spel'], 'stuck') === [], 'not stuck yet: no alert');
  $old($pid, 12); chk($bell($W['spel'], 'stuck') === [], 'looked at once a day only');
  $day(); $b = $bell($W['spel'], 'stuck'); chk(count($b) === 1 && str_contains($b[0]['text'], 'Stage Cust') && str_contains($b[0]['text'], '12 days'), 'longer than the slow days: the person of the stage is told');
  $read(); $day(); chk($bell($W['spel'], 'stuck') === [], 'not again the next day');
  $old($pid, 21); $day(); chk(count($bell($W['spel'], 'stuck')) === 1, 'again after as many days more');
  $p2 = []; foreach ([1, 2, 3, 4] as $i) { $c2 = (int)call($admin, 'customers', 'save', ['name' => "Stuck $i", 'phone' => "900008881$i"])['id']; $p2[$i] = (int)call($admin, 'pipeline', 'start', ['customer_id' => $c2, 'kw' => 3])['id']; call($admin, 'pipeline', 'move', ['id' => $p2[$i], 'stage' => 'Electrical installation']); $old($p2[$i], 11 + $i); }
  $read(); $day(); $b = $bell($W['spel'], 'stuck'); chk(count($b) === 1 && str_contains($b[0]['text'], '4 projects need you') && str_contains($b[0]['text'], 'and 1 more') && !(int)$b[0]['ref_id'], 'several stuck: one line, not one each');
} else chk(true, 'stuck projects: skipped before 9 in the morning');
$ph = call($W['spel'], 'app', 'poll', null, '&lead=0&notif=0')['alerts'] ?? []; chk((bool)array_filter($ph, fn($x) => in_array($x['kind'], ['stage', 'stuck'], true) && str_starts_with($x['title'], 'Project')), 'the phone app gets them');
$db->exec("DELETE FROM settings WHERE k='stage_people'"); foreach (['sprun', 'spel', 'spba'] as $n) $db->exec("UPDATE users SET active=0 WHERE id={$U[$n]}");
echo "\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
