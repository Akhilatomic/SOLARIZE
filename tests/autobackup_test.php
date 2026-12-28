<?php
// The automatic daily backup (api/autobackup.php): made once a day, checked, restorable, old ones removed, the admins told when it fails.
// Usage: php tests/autobackup_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$dbPath = $argv[2] ?? '';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/abjar_' . $name . '_' . getmypid() . '.txt']; }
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

echo "Automatic daily backup\n";
if ($dbPath === '' || !is_file($dbPath)) { echo "  FAIL needs the sqlite path\n"; exit(1); }
$admin = actor('admin'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$db = new PDO('sqlite:' . $dbPath); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec('PRAGMA busy_timeout=5000');



$dir = dirname($dbPath) . '/backups'; $autos = fn() => array_map('basename', glob("$dir/auto-*.zip") ?: []);
$st = fn() => json_decode((string)$db->query("SELECT v FROM settings WHERE k='bk_auto'")->fetchColumn(), true) ?: [];
$fresh = fn() => $db->exec("DELETE FROM settings WHERE k IN ('bk_auto','bk_auto_slot','bk_dl_ask','bk_dl')");
$hour = function () use ($admin, $db) { $db->exec("INSERT OR REPLACE INTO settings(k,v) VALUES('hk_last','0')"); $r = call($admin, 'auth', 'status'); call($admin, 'leads', 'list'); usleep(300000); };
$bell = fn($who, $k) => array_values(array_filter(call($who, 'disc', 'notifs')['rows'] ?? [], fn($n) => $n['kind'] === $k));
$mine = []; foreach ($autos() as $f) $mine[$f] = 1; /* made by other tests of this run */

$fresh(); $n0 = count($autos()); $hour(); $s = $st();
chk(count($autos()) === $n0 + 1 && ($s['day'] ?? '') === date('Y-m-d') && is_file("$dir/{$s['name']}") && $s['size'] === filesize("$dir/{$s['name']}"), 'the hourly job makes one');
usleep(1100000); $hour(); chk(count($autos()) === $n0 + 1, 'only one a day');
chk(!glob("$dir/snap-*"), 'no working copies are left behind');
$i = call($admin, 'reset', 'backup_info'); chk($i['auto']['name'] === $s['name'] && $i['auto']['err'] === '', 'the Data & backup page shows it');

/* it is a real backup */
$db->exec("INSERT INTO customers(name,phone) VALUES('After The Backup','9000066601')");
$c = call($admin, 'reset', 'restore_check', ['name' => $s['name']]);
$cu = array_values(array_filter($c['counts'] ?? [], fn($x) => $x[0] === 'Customers'))[0] ?? [0, 0, 0];
chk($c['_code'] === 200 && !$c['with_files'] && $cu[2] === $cu[1] + 1, 'it opens under Restore, as the database was then');
$f = call($admin, 'reset', 'restore_run', ['token' => $c['token'], 'mode' => 'full', 'password' => $pw, 'confirm' => 'RESTORE']);
chk($f['_code'] === 200 && !$db->query("SELECT 1 FROM customers WHERE name='After The Backup'")->fetchColumn() && $db->query('PRAGMA quick_check')->fetchColumn() === 'ok', 'everything is put back from it');
if (call($admin, 'leads', 'list')['_code'] === 401) call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk(is_file("$dir/{$s['name']}"), 'the backup is still there after the restore');

/* who may */
$sal = actor('sal'); call($admin, 'admin', 'user_save', ['name' => 'Backup Sales', 'username' => 'bksales', 'role' => 'sales', 'active' => 1, 'password' => $pw]); call($sal, 'auth', 'login', ['username' => 'bksales', 'password' => $pw]);
chk(call($sal, 'reset', 'backup_now', [])['_code'] === 403 && call($sal, 'reset', 'backup_info')['_code'] === 403, 'admin only');
usleep(1100000); $n1 = count($autos()); $r = call($admin, 'reset', 'backup_now', []); chk($r['_code'] === 200 && count($autos()) === $n1 + 1 && $r['name'] !== $s['name'], 'Back up now makes another one');

/* old ones: 14 days, then one a month for 6 months; nothing else is touched */
$made = []; for ($d = 1; $d <= 260; $d += 1) { $n = 'auto-' . date('Y-m-d', strtotime("-$d days 12:00")) . '-010000.zip'; file_put_contents("$dir/$n", 'x'); $made[] = $n; }
file_put_contents("$dir/pre-reset-2020-01-01-000000-abc123.sqlite", 'x'); file_put_contents("$dir/auto-notes.zip", 'x'); usleep(1100000); call($admin, 'reset', 'backup_now', []); $L = $autos();
$days = array_unique(array_map(fn($n) => substr($n, 5, 10), array_filter($L, fn($n) => $n !== 'auto-notes.zip'))); rsort($days); $old = array_slice($days, 14); $mon = array_unique(array_map(fn($d) => substr($d, 0, 7), $days));
chk(count(array_filter($days, fn($d) => $d > date('Y-m-d', strtotime('-14 days 12:00')))) === 14 && count($mon) === 6 && count($days) <= 20 && count($old) === count(array_unique(array_map(fn($d) => substr($d, 0, 7), $old))), '14 days and one of each of 6 months are kept (' . count($days) . ' days)');
chk(is_file("$dir/pre-reset-2020-01-01-000000-abc123.sqlite") && is_file("$dir/auto-notes.zip"), 'other files in the folder are never removed'); @unlink("$dir/pre-reset-2020-01-01-000000-abc123.sqlite"); @unlink("$dir/auto-notes.zip");

/* it fails: the admins are told once, it is tried again the next hour, and a good one clears it */
$fresh(); $db->exec("UPDATE notifs SET seen=1"); 
rename($dir, "$dir-away"); file_put_contents($dir, 'not a folder'); $b0 = call($admin, 'reset', 'backup_now', []); unlink($dir); rename("$dir-away", $dir);
chk($b0['_code'] === 500 && str_contains($b0['error'] ?? '', 'did not work') && ($st()['err'] ?? '') !== '' && ($st()['day'] ?? '') === '', 'a backup that cannot be written is reported, not counted');
$b = $bell($admin, 'backup'); chk(count($b) === 1 && str_contains($b[0]['text'], 'did not work') && $bell($sal, 'backup') === [], 'the admins get a bell line, staff do not');
$db->exec("DELETE FROM settings WHERE k='bk_auto_slot'"); usleep(1100000); $hour(); chk(($st()['err'] ?? 'x') === '' && ($st()['day'] ?? '') === date('Y-m-d') && $bell($admin, 'backup') === [], 'the next hour it works and the line goes');

/* a copy on a computer */
if ((int)date('G') >= 9) {
  $fresh(); $db->exec("UPDATE notifs SET seen=1"); usleep(1100000); $hour(); $b = $bell($admin, 'backup_dl'); chk(count($b) === 1 && $bell($sal, 'backup_dl') === [], 'never downloaded: the admin is reminded'); $hour(); chk(count($bell($admin, 'backup_dl')) === 1, 'once');
  call($admin, 'reset', 'unlock', ['password' => $pw]); call($admin, 'reset', 'backup_zip'); chk((call($admin, 'reset', 'backup_info')['dl']['at'] ?? 0) > time() - 60 && $bell($admin, 'backup_dl') === [], 'a download is remembered and clears the reminder');
} else chk(true, 'download reminder: skipped before 9 in the morning');
foreach ($autos() as $f) if (!isset($mine[$f])) @unlink("$dir/$f"); $db->exec("UPDATE users SET active=0 WHERE username='bksales'");
echo "\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
