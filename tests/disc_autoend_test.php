<?php
// Team discussions end by themselves after 48 hours without a new message (Settings > Rules: disc_end_hours).
// Usage: php tests/disc_autoend_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$dbPath = $argv[2] ?? '';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/dejar_' . $name . '_' . getmypid() . '.txt']; }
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


echo "Discussions: end by themselves\n";
if ($dbPath === '' || !is_file($dbPath)) { echo "  FAIL needs the sqlite path\n"; exit(1); }
$admin = actor('admin'); $sales = actor('sales'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
$sid = (int)(call($admin, 'admin', 'user_save', ['name' => 'Auto Seller', 'username' => 'autoseller', 'role' => 'sales', 'active' => 1, 'password' => $pw])['id'] ?? 0);
chk($sid && call($sales, 'auth', 'login', ['username' => 'autoseller', 'password' => $pw])['_code'] === 200, 'two users signed in');
$db = new PDO('sqlite:' . $dbPath); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC); $db->exec('PRAGMA busy_timeout=5000');
$one = fn($sql) => $db->query($sql)->fetchColumn();
$ago = fn($h) => gmdate('Y-m-d H:i:s', time() - (int)($h * 3600));
$mk = function ($name, $h) use ($admin, $sid, $db, $one, $ago) { $c = (int)(call($admin, 'customers', 'save', ['name' => $name, 'phone' => '9' . random_int(100000000, 999999999)])['id'] ?? 0);
  call($admin, 'disc', 'post', ['customer_id' => $c, 'body' => 'First', 'mentions' => [$sid], 'type' => 'docs']); $d = (int)$one("SELECT id FROM discussions WHERE customer_id=$c");
  $db->exec("UPDATE discussions SET created='" . $ago($h) . "' WHERE id=$d"); $db->exec("UPDATE disc_msgs SET created='" . $ago($h) . "' WHERE discussion_id=$d"); return [$c, $d]; };
$st = fn($d) => $one("SELECT status FROM discussions WHERE id=$d");
$poll = fn($w = null) => call($w ?? $admin, 'disc', 'notifs');

[$c1, $d1] = $mk('Quiet 47', 47.9); $poll(); chk($st($d1) === 'Open', 'just under 48 hours: still open');
[$c2, $d2] = $mk('Quiet 48', 48.1);
[$c3, $d3] = $mk('Old but busy', 200); call($admin, 'disc', 'post', ['customer_id' => $c3, 'body' => 'Still talking']);
call($sales, 'disc', 'thread', null, "&customer_id=$c3");
$poll(); chk($st($d2) === 'Closed', '48 hours without a message: ended');
chk($st($d3) === 'Open' && $st($d1) === 'Open', 'an old discussion with a new message stays open: the clock starts again');
$row = $db->query("SELECT * FROM discussions WHERE id=$d2")->fetch();
chk($row['closed_by'] === null && $row['closed_at'] && $row['outcome'] === 'No new message for 48 hours', 'marked as automatic, with the reason');
$t = call($admin, 'disc', 'thread', null, "&customer_id=$c2")['discussions'][0];
chk(count($t['msgs']) === 2 && $t['msgs'][0]['body'] === 'First' && $t['msgs'][1]['kind'] === 'end' && (int)$t['msgs'][1]['user_id'] === 0, 'its messages stay in the History');
chk((int)$one("SELECT COUNT(*) FROM notifs WHERE discussion_id=$d2 AND kind='end' AND user_id=$sid AND from_id IS NULL") === 1 && (int)$one("SELECT COUNT(*) FROM notifs WHERE discussion_id=$d2 AND kind='end'") === 1, 'only the person with unread messages is told');
$poll(); $poll($sales); chk((int)$one("SELECT COUNT(*) FROM disc_msgs WHERE discussion_id=$d2 AND kind='end'") === 1, 'it ends once');
chk($one("SELECT user FROM audit_log WHERE action='disc_end' AND entity_id=$c2") === 'System', 'the Audit log says System');
$ids = array_column(call($admin, 'disc', 'summary')['customers'], 'id'); chk(!in_array($d2, $ids) && in_array($d3, $ids), 'the lists no longer mark it as live');
call($admin, 'disc', 'post', ['customer_id' => $c2, 'body' => 'Back again']);
chk((int)$one("SELECT COUNT(*) FROM discussions WHERE customer_id=$c2 AND status='Open'") === 1 && $st($d2) === 'Closed', 'the next message starts a new discussion');
/* a lead's discussion too */
$l = (int)(call($admin, 'leads', 'save', ['name' => 'Quiet Lead', 'phone' => '9' . random_int(100000000, 999999999), 'status' => 'New'])['id'] ?? 0);
call($admin, 'disc', 'post', ['lead_id' => $l, 'body' => 'Hello']); $d4 = (int)$one("SELECT id FROM discussions WHERE lead_id=$l"); $db->exec("UPDATE disc_msgs SET created='" . $ago(50) . "' WHERE discussion_id=$d4");
call($admin, 'disc', 'summary'); chk($d4 && $st($d4) === 'Closed', 'a discussion on a lead ends the same way');
/* the rule */
$rules = call($admin, 'settings', 'get')['rules']; chk((int)($rules['disc_end_hours'] ?? 0) === 48, 'the usual value is 48 hours');
$db->exec("UPDATE disc_msgs SET created='" . $ago(60) . "' WHERE discussion_id=$d1");
$sv = call($admin, 'settings', 'save', ['key' => 'rules', 'value' => array_merge($rules, ['disc_end_hours' => 72])]); $poll();
chk($sv['_code'] === 200 && $st($d1) === 'Open', 'set to 72 hours: 60 hours of silence is not enough');
echo "\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
