<?php
// Site survey reminders, change of date with a reason, and the lead's own link to its survey (owner, 2026-12-25). Made-up data.
// Usage: php tests/survey_remind_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/'); $pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/srjar_' . $name . '_' . getmypid() . '.txt']; }
function call($who, $m, $a, $body = null, $qs = '') {
  global $base;
  $ch = curl_init("$base/api.php?m=$m&a=$a$qs"); $h = ['X-Solarize: 1'];
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $who['jar'], CURLOPT_COOKIEFILE => $who['jar']]);
  if ($body !== null) { curl_setopt($ch, CURLOPT_POST, true); $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
  curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
  $txt = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  $j = json_decode((string)$txt, true); if (!is_array($j)) $j = ['_text' => $txt]; $j['_code'] = $code; return $j;
}
echo "Site survey: reminders and change of date\n"; date_default_timezone_set('Asia/Kolkata');
require __DIR__ . '/../api/survey.php'; /* sv_stage: the pure rule */
$st = fn($d, $t) => sv_stage($d, "2026-12-25 $t");
chk($st('2026-12-26', '08:59') === '' && $st('2026-12-26', '09:00') === 'eve' && $st('2026-12-26', '21:00') === 'eve', 'the day before, from 9 am');
chk($st('2026-12-25', '06:59') === '' && $st('2026-12-25', '07:00') === 'day' && $st('2026-12-25', '17:59') === 'day', 'the morning of the day, from 7 am');
chk($st('2026-12-25', '18:00') === 'late', 'that evening from 6 pm: update it');
chk($st('2026-12-24', '08:00') === '' && $st('2026-12-24', '09:00') === 'miss' && $st('2026-12-18', '00:10') === 'miss' && $st('2026-12-17', '12:00') === '', 'late from the next morning, for 7 days');
chk($st('2026-12-27', '12:00') === '' && $st('', '12:00') === '' && sv_stage('2027-01-01', '2026-12-31 10:00') === 'eve', 'not earlier; no date, no reminder; over the new year');

$admin = actor('admin'); $eng = actor('eng'); $own = actor('own'); $oth = actor('oth'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$db = new PDO('sqlite:' . $argv[2]); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->exec('PRAGMA busy_timeout=5000');
$one = fn($q) => $db->query($q)->fetchColumn(); $id = [];
foreach (['sreng' => [$eng, 'engineer'], 'srown' => [$own, 'sales'], 'sroth' => [$oth, 'sales']] as $u => [$w, $role]) {
  call($admin, 'admin', 'user_save', ['name' => "Sr $u", 'username' => $u, 'role' => $role, 'active' => 1, 'can_claim' => 1, 'password' => $pw]); $id[$u] = (int)$one("SELECT id FROM users WHERE username='$u'"); call($w, 'auth', 'login', ['username' => $u, 'password' => $pw]); }
$boss = (int)$one("SELECT id FROM users WHERE username='boss'"); $D = fn($n) => date('Y-m-d', strtotime("today 12:00 $n days"));
$db->exec("INSERT INTO leads(name,phone,address,city,status,assigned_to) VALUES('Remind Lead','90000" . rand(10000, 59999) . "','Demo Lane','Testville','New',{$id['srown']})"); $lid = (int)$db->lastInsertId();
$sv = (int)(call($admin, 'survey', 'add', ['lead_id' => $lid, 'assigned_to' => $id['sreng'], 'visit_date' => $D('+3'), 'note' => 'Blue gate'])['id'] ?? 0);
$bell = fn($u) => (int)$one("SELECT COUNT(*) FROM notifs WHERE kind='survey' AND ref_id=$sv AND from_id IS NULL AND user_id=" . $id[$u]);
$pop = fn($w) => array_column(call($w, 'survey', 'today')['rows'] ?? [], null, 'id');
$lead = function ($w) use ($lid) { foreach (call($w, 'leads', 'list') as $l) if (is_array($l) && (int)($l['id'] ?? 0) === $lid) return $l; return []; };

/* the lead's menu */
chk($sv > 0 && ($lead($own)['sv'] ?? '') === "$sv|To visit|" . $D('+3'), 'the lead carries its survey: number, status, date');
chk(call($own, 'survey', 'get', null, "&id=$sv")['_code'] === 200 && in_array($sv, array_map('intval', array_column(call($own, 'survey', 'list')['rows'], 'id'))), 'whoever has the lead can open it, and sees it in the list');
chk(call($oth, 'survey', 'get', null, "&id=$sv")['_code'] === 403, 'someone without the lead cannot');

/* reminders: tested on a date in the past, which does not depend on the hour of the test */
call($eng, 'disc', 'notifs'); chk($bell('sreng') === 0 && !isset($pop($eng)[$sv]), 'three days ahead: nothing yet');
$db->exec("UPDATE surveys SET visit_date='{$D('-2')}' WHERE id=$sv");
call($eng, 'disc', 'notifs'); call($eng, 'disc', 'notifs'); call($own, 'disc', 'notifs');
chk($bell('sreng') === 1, 'one bell line, however often the bell is asked');
chk((int)$one("SELECT COUNT(*) FROM notifs WHERE kind='survey' AND ref_id=$sv AND from_id IS NULL AND user_id=$boss") === 1, 'late: the person who added it is told too');
$p = $pop($eng)[$sv] ?? []; chk(($p['stage'] ?? '') === 'miss' && $p['name'] === 'Remind Lead' && $p['note'] === 'Blue gate', 'the pop-up for the surveyor'); chk(!isset($pop($admin)[$sv]) && !isset($pop($own)[$sv]), 'and for nobody else');
chk(call($eng, 'survey', 'today_ok')['_code'] === 405, 'OK needs a POST');
call($eng, 'survey', 'today_ok', ['ids' => [$sv]]); chk(!isset($pop($eng)[$sv]), 'OK ends it');

/* change of date */
$mv = fn($w, $d, $why) => call($w, 'survey', 'postpone', ['id' => $sv, 'date' => $d, 'reason' => $why]);
chk($mv($eng, $D('+1'), ' ')['_code'] !== 200, 'no new date without a reason'); chk($mv($eng, $D('-1'), 'Rain')['_code'] !== 200 && $mv($eng, '2026-02-31', 'Rain')['_code'] !== 200, 'nor a past or impossible date');
chk($mv($oth, $D('+1'), 'Rain')['_code'] === 403, 'nor by someone it is not for');
chk(call($eng, 'survey', 'save', ['id' => $sv, 'visit_date' => $D('+2')])['_code'] !== 200, 'a plain save cannot move a set date');
chk($mv($eng, $D('+1'), 'Customer not available')['_code'] === 200, 'moved with a reason');
$g = call($eng, 'survey', 'get', null, "&id=$sv"); $m = $g['survey']['moves'][0] ?? [];
chk($g['survey']['visit_date'] === $D('+1') && ($m['from'] ?? '') === $D('-2') && $m['to'] === $D('+1') && $m['why'] === 'Customer not available' && $m['by'] === 'Sr sreng', 'the old day, the reason and who are kept');
chk((int)$one("SELECT COUNT(*) FROM notifs WHERE kind='survey' AND ref_id=$sv AND user_id=$boss AND text LIKE 'Site survey moved to%Customer not available'") === 1, 'the person who added it is told');
$db->exec("UPDATE surveys SET visit_date='{$D('-3')}' WHERE id=$sv"); call($eng, 'disc', 'notifs'); chk($bell('sreng') === 2 && isset($pop($eng)[$sv]), 'a new date is reminded of again');
call($eng, 'survey', 'save', ['id' => $sv, 'plan' => ['plan_panels' => '9']]); chk(count(call($eng, 'survey', 'get', null, "&id=$sv")['survey']['moves']) === 1, 'filling in keeps the date history');

/* done */
chk(call($eng, 'survey', 'save', ['id' => $sv, 'status' => 'Done'])['_code'] === 200 && !isset($pop($eng)[$sv]), 'done: no more reminders');
chk(str_starts_with((string)($lead($own)['sv'] ?? ''), "$sv|Done|") && $mv($eng, $D('+1'), 'Rain')['_code'] !== 200, 'the lead shows it as done; its date stays');
$db->exec("UPDATE surveys SET status='Skipped' WHERE id=$sv"); $db->exec("UPDATE leads SET status='Lost' WHERE id=$lid"); /* leaves the lists of the next tests */
echo "\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
