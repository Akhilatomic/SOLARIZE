<?php
// Owner's report (2026-12-09): "when I add a new user and configure an email id for that user, the admin's email id changed to
// the other user's email id". The admin could only set up email in their own Email page, so the new address went into the
// admin's own list (or replaced the admin's address through Email settings). Now:
// - the admin connects an address FOR a user (Users › Edit user › Connect email): it is saved under that user, the admin's
//   own list and current address do not change;
// - the address of a connected mailbox cannot be changed in Email settings (a different address is a different mailbox).
// Usage: php tests/mail_for_user_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$dbPath = $argv[2] ?? '';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/mfjar_' . $name . '_' . getmypid() . '.txt']; }
function call($who, $m, $a, $body = null, $qs = '') {
  global $base;
  $ch = curl_init("$base/api.php?m=$m&a=$a$qs");
  $h = ['X-Solarize: 1'];
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $who['jar'], CURLOPT_COOKIEFILE => $who['jar'], CURLOPT_TIMEOUT => 60]);
  if ($body !== null) { curl_setopt($ch, CURLOPT_POST, true); $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
  curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
  $txt = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  $j = json_decode((string)$txt, true); if (!is_array($j)) $j = ['_text' => $txt];
  $j['_code'] = $code; return $j;
}

echo "Email: the admin connects an address for another user without touching their own\n";
// the stand-in mail server
$port = 14000 + getmypid() % 1000;
$imap = proc_open([PHP_BINARY, __DIR__ . '/fake_imap.php', (string)$port], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $ip);
$ready = trim((string)fgets($ip[1]));
register_shutdown_function(function () use ($imap) { proc_terminate($imap); });
chk($ready === 'ready', 'stand-in mail server listening');
$srv = ['provider' => 'other', 'imap_host' => '127.0.0.1', 'imap_port' => $port, 'smtp_host' => '127.0.0.1', 'smtp_port' => $port + 1];

$admin = actor('admin'); $s = actor('s'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$sid = (int)(call($admin, 'admin', 'user_save', ['name' => 'Mira Sales', 'username' => 'mfmira', 'role' => 'sales', 'active' => 1, 'password' => $pw])['id'] ?? 0);
$tid = (int)(call($admin, 'admin', 'user_save', ['name' => 'Tom Sales', 'username' => 'mftom', 'role' => 'sales', 'active' => 1, 'password' => $pw])['id'] ?? 0);
call($s, 'auth', 'login', ['username' => 'mfmira', 'password' => $pw]);
chk($sid > 0 && $tid > 0, 'two new sales users');

// the admin's own mailbox
$r = call($admin, 'mail', 'setup', $srv + ['email' => 'boss@jasper.test', 'password' => 'x', 'name' => 'Boss']);
$bossAcct = (int)($r['id'] ?? 0);
chk($r['_code'] === 200 && $bossAcct > 0, 'the admin connects their own address');

// 1. the admin connects an address for Mira
$r = call($admin, 'mail', 'setup', $srv + ['user_id' => $sid, 'email' => 'mira@jasper.test', 'password' => 'x']);
chk($r['_code'] === 200, 'the admin connects mira@ for Mira');
$cfg = call($admin, 'mail', 'config');
chk(array_column($cfg['accounts'] ?? [], 'email') === ['boss@jasper.test'] && (int)($cfg['current'] ?? 0) === $bossAcct, 'the admin\'s own list and current address are unchanged');
$mc = call($s, 'mail', 'config');
chk(array_column($mc['accounts'] ?? [], 'email') === ['mira@jasper.test'] && (int)($mc['current'] ?? 0) === (int)$r['id'], 'Mira finds mira@ in her Email');
$al = call($admin, 'mail', 'admin_list', null, "&user_id=$sid");
chk(count($al) - 1 === 1 && ($al[0]['email'] ?? '') === 'mira@jasper.test', 'Users › Edit Mira lists mira@');
chk(($mc['accounts'][0]['name'] ?? '') === 'Mira Sales', 'the sender name defaults to Mira\'s name, not the admin\'s');
// rules around it
chk(call($s, 'mail', 'setup', $srv + ['user_id' => $tid, 'email' => 'tom@jasper.test', 'password' => 'x'])['_code'] === 403, 'only the admin connects an address for someone else');
chk(call($admin, 'mail', 'setup', $srv + ['user_id' => 99999, 'email' => 'nobody@jasper.test', 'password' => 'x'])['_code'] === 404, 'an unknown user is refused');
chk(call($admin, 'mail', 'setup', $srv + ['user_id' => $tid, 'email' => 'tom@jasper.test', 'password' => 'wrong'])['_code'] === 400, 'a wrong password saves nothing');
chk(count(call($admin, 'mail', 'admin_list', null, "&user_id=$tid")) === 1, 'Tom has no address after the failed try');
$r2 = call($admin, 'mail', 'setup', $srv + ['user_id' => $sid, 'id' => $bossAcct, 'email' => 'boss@jasper.test', 'password' => 'x']);
chk($r2['_code'] === 404, 'the admin\'s own mailbox cannot be edited as if it were Mira\'s');

// 2. Email settings: changing the address of a connected mailbox is refused (it used to overwrite it)
$r = call($admin, 'mail', 'setup', $srv + ['id' => $bossAcct, 'email' => 'tom@jasper.test', 'password' => 'x']);
chk($r['_code'] === 400 && stripos($r['error'] ?? '', 'Add another email') !== false, 'Email settings cannot turn boss@ into another address');
$cfg = call($admin, 'mail', 'config');
chk(array_column($cfg['accounts'] ?? [], 'email') === ['boss@jasper.test'], 'the admin still has boss@');
$r = call($admin, 'mail', 'setup', $srv + ['id' => $bossAcct, 'email' => 'BOSS@jasper.test', 'password' => '', 'name' => 'Boss Renamed']);
chk($r['_code'] === 200 && (call($admin, 'mail', 'config')['accounts'][0]['name'] ?? '') === 'Boss Renamed', 'Email settings still saves the name / signature of the same address');

if ($dbPath !== '' && is_file($dbPath)) {
  $db = new PDO('sqlite:' . $dbPath);
  $au = $db->query("SELECT detail FROM audit_log WHERE action='mail_setup' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
  chk((bool)array_filter($au, fn($d) => $d === 'mira@jasper.test for Mira Sales'), 'the audit log says the admin connected it for Mira');
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
