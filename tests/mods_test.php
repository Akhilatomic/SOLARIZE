<?php
// Settings › Modules (MOD_SWITCHES, api/lib.php): everything on by default, only the admin saves, unknown names dropped, a part that is
// off is refused / silent, WhatsApp Web logging and service tickets keep working, and nothing is lost when it is switched on again.
// Usage: php tests/mods_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/'); $dbPath = $argv[2] ?? ''; $pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($n) { return ['jar' => sys_get_temp_dir() . '/modjar_' . $n . '_' . getmypid() . '.txt']; }
function call($who, $m, $a, $body = null, $qs = '') { global $base;
  $ch = curl_init("$base/api.php?m=$m&a=$a$qs"); $h = ['X-Solarize: 1'];
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $who['jar'], CURLOPT_COOKIEFILE => $who['jar']]);
  if ($body !== null) { curl_setopt($ch, CURLOPT_POST, true); $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
  curl_setopt($ch, CURLOPT_HTTPHEADER, $h); $txt = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  $j = json_decode((string)$txt, true); if (!is_array($j)) $j = ['_text' => $txt]; $j['_code'] = $code; return $j; }
echo "Settings › Modules\n";
call(actor('warm'), 'auth', 'status'); if ($dbPath === '' || !is_file($dbPath)) { echo "  FAIL needs the sqlite path\n"; exit(1); }
$ad = actor('admin'); $sal = actor('sal'); $pw = 'Sunny2026pass';
$r = call($ad, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]); if ($r['_code'] !== 200) $r = call($ad, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$sid = (int)(call($ad, 'admin', 'user_save', ['name' => 'Mod Sales', 'username' => 'modsal', 'role' => 'sales', 'active' => 1, 'password' => $pw])['id'] ?? 0);
chk($sid && call($sal, 'auth', 'login', ['username' => 'modsal', 'password' => $pw])['_code'] === 200, 'sales signed in');
$set = fn($v, $who = null) => call($who ?? $ad, 'settings', 'save', ['key' => 'mods_off', 'value' => $v]);
$off = fn($who) => call($who, 'settings', 'get')['mods_off'] ?? null;
$db = new PDO('sqlite:' . $dbPath); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->exec('PRAGMA busy_timeout=5000'); $one = fn($s) => $db->query($s)->fetchColumn();
$had = $off($ad); chk($had === [], 'everything is on to start with');
$cid = (int)(call($ad, 'customers', 'save', ['name' => 'Modules Customer', 'phone' => '9845011223', 'lead_type' => 'office'])['id'] ?? 0);
$lid = (int)(call($sal, 'leads', 'save', ['name' => 'Modules Lead', 'phone' => '9845011224', 'lead_type' => 'own', 'status' => 'New'])['id'] ?? 0);
$tid = (int)(call($ad, 'tasks', 'save', ['title' => 'Modules task', 'assigned_to' => $sid, 'due_date' => date('Y-m-d', strtotime('-1 day'))])['id'] ?? 0);
chk($cid && $lid && $tid, 'customer, lead and task made');
$reads = ['tasks' => ['tasks', 'list', ''], 'survey' => ['survey', 'list', ''], 'referral' => ['referral', 'list', ''], 'kseblogin' => ['profile', 'kl_get', "&customer_id=$cid"]];
$codes = fn() => array_map(fn($x) => call($ad, $x[0], $x[1], null, $x[2])['_code'], $reads);
chk(count(array_unique($codes())) === 1 && $codes()['tasks'] === 200, 'all readable while on');
chk($set(['tasks'], $sal)['_code'] === 403 && $off($ad) === [], 'only the admin can switch');
$set(['tasks', 'nonsense', 'customers', ['x'], 'survey', 'referral', 'wainbox', 'kseblogin', 'svc_amc', 'svc_claims', 'svc_bills', 'svc_spares', 'svc_gen']);
$l = $off($sal); chk(count($l) === 10 && !in_array('nonsense', $l) && !in_array('customers', $l), 'saved; unknown names and core pages are dropped; staff get the list');
$c = $codes(); chk($c === array_map(fn($x) => 403, $reads), 'switched off: refused, the admin too ' . json_encode($c));
chk(str_contains((string)(call($ad, 'tasks', 'list')['error'] ?? ''), 'switched off'), 'the answer says it is switched off');
chk(str_contains((string)(call($ad, 'wa', 'chats')['error'] ?? ''), 'switched off') && call($ad, 'wa', 'status')['_code'] === 200 && call($ad, 'wa', 'config')['_code'] === 200, 'WhatsApp inbox refused; its connection settings still open');
chk(call($sal, 'whatsapp', 'log', ['lead_id' => $lid, 'phone' => '9845011224', 'text' => 'Hi'])['_code'] === 200 && $one("SELECT status FROM leads WHERE id=$lid") === 'Contacted', 'WhatsApp Web messages are still logged and the lead becomes Contacted');
$d = call($ad, 'dashboard', ''); chk($d['_code'] === 200 && !isset($d['tasks_today']), 'dashboard works without the task tiles');
chk(call($ad, 'calendar', 'list', null, '&from=' . date('Y-m-01') . '&to=' . date('Y-m-t'))['_code'] === 200, 'calendar works');
$tk = call($ad, 'service', 'save', ['customer_id' => $cid, 'title' => 'Modules ticket', 'category' => 'Other issue', 'priority' => 'Normal', 'source' => 'Phone']);
$tkid = (int)($tk['id'] ?? 0); chk($tkid && call($ad, 'service', 'get', null, "&id=$tkid")['_code'] === 200 && call($ad, 'service', 'customer_summary', null, "&customer_id=$cid")['_code'] === 200, 'service tickets keep working');
$pj = call($ad, 'pipeline', 'start', ['customer_id' => $cid, 'kw' => 3]); chk($pj['_code'] === 200, 'a project can still be started ' . ($pj['error'] ?? ''));
$one("SELECT 1"); call($sal, 'disc', 'feed'); chk((int)$one("SELECT remind_sent FROM tasks WHERE id=$tid") === 0 && !(int)$one("SELECT COUNT(*) FROM notifs WHERE kind='task_due' AND task_id=$tid"), 'no task reminder while off');
$set(['tasks']); chk($codes() === ['tasks' => 403, 'survey' => 200, 'referral' => 200, 'kseblogin' => 200], 'each switch works on its own');
$set([]); chk(count(array_unique($codes())) === 1 && (int)$one("SELECT COUNT(*) FROM tasks WHERE id=$tid") === 1, 'on again: everything is back');
chk((int)$one("SELECT COUNT(*) FROM surveys WHERE customer_id=$cid") === 1, 'the project started meanwhile is on the survey list');
chk((int)$one("SELECT COUNT(*) FROM audit_log WHERE detail LIKE 'Modules switched off:%'") >= 3, 'each change is in the audit log');
/* Settings › Company › Glass look: on by default, only the admin switches it, stored as 1 or 0, everyone is told */
$gl = fn($v, $who = null) => call($who ?? $ad, 'settings', 'save', ['key' => 'glass', 'value' => $v]); $is = fn() => call($sal, 'settings', 'get')['glass'] ?? null;
chk($is() === 1 && $gl(0, $sal)['_code'] === 403 && $is() === 1, 'glass look: on by default, staff cannot switch it');
$gl(0); $o = $is(); $gl(['x' => 'y']); chk($o === 0 && $is() === 1, 'glass look: the admin switches it for everyone; stored as 1 or 0');
echo "\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
