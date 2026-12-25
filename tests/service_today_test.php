<?php
// Service visit today (owner, 2026-12-25): a pop-up on the scheduled date, every 15 minutes until dismissed (service/today, today_seen,
// today_dismiss in api/service_digest.php). Made-up data. Usage: php tests/service_today_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/'); $pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/stjar_' . $name . '_' . getmypid() . '.txt']; }
function call($who, $m, $a, $body = null, $qs = '') {
  global $base;
  $ch = curl_init("$base/api.php?m=$m&a=$a$qs"); $h = ['X-Solarize: 1'];
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $who['jar'], CURLOPT_COOKIEFILE => $who['jar']]);
  if ($body !== null) { curl_setopt($ch, CURLOPT_POST, true); $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
  curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
  $txt = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  $j = json_decode((string)$txt, true); if (!is_array($j)) $j = ['_text' => $txt]; $j['_code'] = $code; return $j;
}
echo "Service desk: the pop-up on the visit's day\n"; date_default_timezone_set('Asia/Kolkata');
$admin = actor('admin'); $tech = actor('tech'); $other = actor('other'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$id = []; foreach (['sttech' => $tech, 'stother' => $other] as $u => $w) { $id[$u] = (int)(call($admin, 'admin', 'user_save', ['name' => 'St ' . $u, 'username' => $u, 'role' => 'engineer', 'active' => 1, 'password' => $pw])['id'] ?? 0); call($w, 'auth', 'login', ['username' => $u, 'password' => $pw]); }
$db = new PDO('sqlite:' . $argv[2]); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->exec('PRAGMA busy_timeout=5000');
foreach ($id as $u => $x) $id[$u] = (int)$db->query("SELECT id FROM users WHERE username='$u'")->fetchColumn(); /* also when an earlier run made them */
$db->exec("UPDATE settings SET v='{}' WHERE k IN ('svcpop_{$id['sttech']}','svcpop_{$id['stother']}')");
$D = fn($n) => date('Y-m-d', strtotime("today 12:00 $n days"));
$ph = '90000' . rand(60000, 99999); $cu = (int)call($admin, 'customers', 'save', ['name' => 'Today Customer', 'phone' => $ph, 'address' => 'Demo Lane 5'])['id'];
$new = fn($date, $to) => (int)(call($admin, 'service', 'save', ['customer_id' => $cu, 'title' => 'Inverter off', 'category' => 'No generation', 'priority' => 'Normal', 'source' => 'Call', 'assigned_to' => $to, 'visit_date' => $date])['id'] ?? 0);
$see = fn($w) => array_column(call($w, 'service', 'today')['rows'] ?? [], null, 'id');
$t = $new($D('+0'), $id['sttech']); $later = $new($D('+1'), $id['sttech']); $free = $new($D('+0'), 0);
$r = call($tech, 'service', 'today'); $row = $see($tech)[$t] ?? [];
chk($t > 0 && ($row['customer'] ?? '') === 'Today Customer' && $row['phone'] === $ph && $row['days'] === 0 && $row['mine'] === 1, 'the technician is reminded on the day');
chk(!isset($see($tech)[$later]), 'not before the day'); chk(!isset($see($tech)[$free]), 'not of one given to nobody');
chk($r['every'] === 900 && $r['now'] - $r['seen'] >= 900, 'due now, then every 15 minutes');
chk(!$see($other), 'a colleague is not reminded');
chk(!isset($see($admin)[$t]) && !isset($see($admin)[$free]), 'whoever just made the ticket is left alone at first');
$db->exec("UPDATE tickets SET created=datetime('now','-20 minutes') WHERE id IN ($t,$free,$later)");
$a = $see($admin); chk(isset($a[$t], $a[$free]) && $a[$t]['mine'] === 0 && $a[$t]['who'] === 'St sttech' && $a[$free]['who'] === '', 'then the maker is reminded too, with the technician’s name');
call($tech, 'service', 'today_seen', []); $r = call($tech, 'service', 'today'); chk($r['now'] - $r['seen'] < 60 && isset($see($tech)[$t]), 'shown: waits 15 minutes, but is not gone');
chk(call($tech, 'service', 'today_seen')['_code'] === 405, 'marking needs a POST');
call($tech, 'service', 'today_dismiss', ['ids' => [$t]]); chk(!isset($see($tech)[$t]) && isset($see($admin)[$t]), 'dismissed for this person only');
$db->exec("UPDATE tickets SET visit_date='{$D('-1')}' WHERE id=$t"); chk(($see($tech)[$t]['days'] ?? 0) === 1, 'a new date brings it back; not dismissed, it goes on the next day');
$db->exec("UPDATE tickets SET visit_date='{$D('-8')}' WHERE id=$t"); chk(!isset($see($tech)[$t]), 'not for old dates');
/* a planned visit (job) counts with its own date and person */
$db->exec("UPDATE tickets SET visit_date='{$D('+0')}' WHERE id=$t");
$j = (int)(call($admin, 'service', 'job_save', ['ticket_id' => $t, 'type' => 'Repair / complaint', 'date' => $D('+0'), 'assigned_to' => $id['stother']])['id'] ?? 0);
chk($j > 0 && isset($see($other)[$t]) && count(array_filter(call($other, 'service', 'today')['rows'], fn($x) => $x['id'] === $t)) === 1, 'the visit’s own technician is reminded, one line');
$db->exec("UPDATE services SET status='Done' WHERE id=$j"); chk(!isset($see($other)[$t]) && !isset($see($admin)[$t]), 'ends by itself when the visit is done');
$db->exec("UPDATE services SET status='Scheduled' WHERE id=$j"); $db->exec("UPDATE tickets SET status='Cancelled' WHERE id=$t"); chk(!isset($see($other)[$t]), 'and when the ticket is cancelled');
$db->exec("UPDATE tickets SET status='Cancelled' WHERE id IN ($t,$later,$free)"); /* left cancelled, so the next tests are not reminded of them */
echo "\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
