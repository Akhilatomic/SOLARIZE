<?php
// A deleted lead or customer takes its site survey along, and brings it back on restore (owner, 2026-12-25). Made-up data.
// Usage: php tests/survey_gone_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/'); $pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/sgjar_' . $name . '_' . getmypid() . '.txt']; }
function call($who, $m, $a, $body = null, $qs = '') {
  global $base;
  $ch = curl_init("$base/api.php?m=$m&a=$a$qs"); $h = ['X-Solarize: 1'];
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $who['jar'], CURLOPT_COOKIEFILE => $who['jar']]);
  if ($body !== null) { curl_setopt($ch, CURLOPT_POST, true); $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
  curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
  $txt = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  $j = json_decode((string)$txt, true); if (!is_array($j)) $j = ['_text' => $txt]; $j['_code'] = $code; return $j;
}
echo "Site survey: goes with a deleted lead or customer\n"; date_default_timezone_set('Asia/Kolkata');
$admin = actor('admin'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$db = new PDO('sqlite:' . $argv[2]); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->exec('PRAGMA busy_timeout=5000');
$one = fn($s) => $db->query($s)->fetchColumn(); $up = dirname($argv[2]) . '/uploads'; $bin = dirname($argv[2]) . '/trash'; if (!is_dir($up)) mkdir($up, 0750, true);
$listed = fn($sv) => in_array($sv, array_map('intval', array_column(call($admin, 'survey', 'list')['rows'], 'id')), true);
$popup = fn($sv) => in_array($sv, array_column(call($admin, 'survey', 'today')['rows'], 'id'), true);
$n = 0; $boss = (int)$one("SELECT id FROM users WHERE username='boss'");
$lead = function () use ($admin, &$n) { $n++; return (int)call($admin, 'leads', 'save', ['name' => "Gone Lead $n", 'phone' => '98470777' . sprintf('%02d', $n), 'status' => 'New', 'source' => 'Referral'])['id']; };
/* a survey two days late (so it is reminded of), with one photo */
$survey = function ($who) use ($admin, $db, $up, $boss) { $sv = (int)call($admin, 'survey', 'add', $who + ['assigned_to' => $boss])['id'];
  $db->exec("UPDATE surveys SET visit_date='" . date('Y-m-d', strtotime('-2 days')) . "' WHERE id=$sv"); file_put_contents("$up/gone_$sv.jpg", 'photo'); $db->exec("INSERT INTO survey_files(survey_id,slot,name,path,size,user) VALUES($sv,'roof','Roof.jpg','gone_$sv.jpg',5,'Boss')"); return $sv; };
$restore = fn($kind) => call($admin, 'trash', 'restore', ['id' => (int)$one("SELECT id FROM trash WHERE kind='$kind' ORDER BY id DESC LIMIT 1")]);

$l = $lead(); $sv = $survey(['lead_id' => $l]);
chk($listed($sv) && $popup($sv), 'the survey is listed and reminded of');
chk((int)(call($admin, 'leads', 'get', null, "&id=$l")['own_survey'] ?? 0) === 1, 'the delete question knows about it');
chk(call($admin, 'leads', 'delete', ['id' => $l])['_code'] === 200 && !$listed($sv) && !$popup($sv), 'lead deleted: the survey is off the list and no longer reminded of');
chk(!(int)$one("SELECT COUNT(*) FROM surveys WHERE id=$sv") && !(int)$one("SELECT COUNT(*) FROM survey_files WHERE survey_id=$sv") && !is_file("$up/gone_$sv.jpg") && is_file("$bin/gone_$sv.jpg"), 'it is in the Recycle bin with its photo');
chk($restore('Lead')['_code'] === 200 && $listed($sv) && is_file("$up/gone_$sv.jpg") && (int)$one("SELECT COUNT(*) FROM survey_files WHERE survey_id=$sv") === 1, 'lead restored: the survey and its photo are back');

$db->exec("UPDATE surveys SET lead_id=99999901 WHERE id=$sv"); chk(!$listed($sv) && !$popup($sv), 'a survey left over from an earlier delete is not shown');
$db->exec("UPDATE surveys SET status='Skipped', lead_id=$l WHERE id=$sv");

/* the lead has become a customer: the survey is the customer's */
$l2 = $lead(); $s2 = $survey(['lead_id' => $l2]); $c = (int)call($admin, 'customers', 'save', ['name' => 'Gone Customer', 'phone' => '9847077790'])['id'];
$db->exec("UPDATE leads SET customer_id=$c, status='Won', site='{\"roof\":\"Flat\"}' WHERE id=$l2");
chk($c > 0 && call($admin, 'leads', 'delete', ['id' => $l2])['_code'] === 200 && $listed($s2) && (int)$one("SELECT customer_id FROM surveys WHERE id=$s2") === $c && is_file("$up/gone_$s2.jpg"), 'converted lead deleted: the survey stays with the customer');
chk((json_decode((string)$one("SELECT data FROM surveys WHERE id=$s2"), true)['site']['roof'] ?? '') === 'Flat', 'with the site details of the lead');
chk(call($admin, 'customers', 'delete', ['id' => $c])['_code'] === 200 && !$listed($s2) && is_file("$bin/gone_$s2.jpg"), 'customer deleted: the survey goes along');
chk($restore('Customer')['_code'] === 200 && $listed($s2) && is_file("$up/gone_$s2.jpg"), 'and comes back with the customer');
$r = call($admin, 'customers', 'revert', ['id' => $c, 'reason' => 'Test', 'confirm' => 1]);
chk($r['_code'] === 200 && $listed($s2) && (int)$one("SELECT lead_id FROM surveys WHERE id=$s2") === (int)$r['lead_id'], 'customer reverted to a lead: the survey follows to the lead');
$db->exec("UPDATE surveys SET status='Skipped' WHERE id=$s2"); $db->exec("UPDATE leads SET status='Lost' WHERE id IN ($l," . (int)$r['lead_id'] . ')'); /* leaves the lists of the next tests */
echo "\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
