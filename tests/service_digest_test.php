<?php
// Service desk › digests (owner 2026-12-13, "build 4 and 5"):
// 4. the technicians' visit reminder: at the hour set (6 pm unless changed, 0 = off) each person with visits the next day gets one bell
//    line with the count, the first places and their overdue visits; the day is kept for the tap (ref_id 20261214); each day once; a
//    morning catch-up when nobody had the CRM open in the evening; a manager can send them at once (eve_send).
// 5. the monthly report (month_report): complaints by source and category, fixed / time to fix / on time, late, open at the month's
//    end, repeat complaints, visits and ratings per technician, the month before for comparison; India-time month edges. Made-up data.
// Usage: php tests/service_digest_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$dbPath = $argv[2] ?? '';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/dgjar_' . $name . '_' . getmypid() . '.txt']; }
function call($who, $m, $a, $body = null, $qs = '') {
  global $base;
  $ch = curl_init("$base/api.php?m=$m&a=$a$qs"); $h = ['X-Solarize: 1'];
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $who['jar'], CURLOPT_COOKIEFILE => $who['jar']]);
  if ($body !== null) { curl_setopt($ch, CURLOPT_POST, true); $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
  curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
  $txt = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  $j = json_decode((string)$txt, true); if (!is_array($j)) $j = ['_text' => $txt];
  $j['_code'] = $code; return $j;
}

echo "Service desk: the visit reminder and the monthly report\n";
call(actor('warm'), 'auth', 'status');
if ($dbPath === '' || !is_file($dbPath)) { echo "  FAIL needs the sqlite path\n"; exit(1); }
date_default_timezone_set('Asia/Kolkata'); $T = date('Y-m-d'); $D = fn($n) => date('Y-m-d', strtotime("$T 12:00 $n days"));
require __DIR__ . '/../api/service_digest.php'; /* svc_eve_plan: the pure rule for when to send */

/* ---------- when the reminder goes out (svc_eve_plan) ---------- */
chk(svc_eve_plan(18, 18, '', '2026-12-13') === ['2026-12-14', 'eve'], 'at 6 pm: tomorrow’s visits');
chk(svc_eve_plan(21, 18, '2026-12-13', '2026-12-13') === ['2026-12-14', 'eve'], 'later in the evening, if not sent yet');
chk(svc_eve_plan(17, 18, '', '2026-12-13') === null, 'not before the hour');
chk(svc_eve_plan(19, 18, '2026-12-14', '2026-12-13') === null, 'once a day: tomorrow already covered');
chk(svc_eve_plan(22, 18, '', '2026-12-13') === null, 'not late at night');
chk(svc_eve_plan(7, 18, '2026-12-12', '2026-12-13') === ['2026-12-13', 'morn'], 'the morning catch-up: today’s visits when the evening was missed');
chk(svc_eve_plan(7, 18, '2026-12-13', '2026-12-13') === null, 'no morning line when the evening covered today');
chk(svc_eve_plan(11, 18, '', '2026-12-13') === null && svc_eve_plan(5, 18, '', '2026-12-13') === null, 'the catch-up only from 6 to 11 am');
chk(svc_eve_plan(19, 0, '', '2026-12-13') === null && svc_eve_plan(8, 0, '', '2026-12-13') === null, 'off: nothing at all');
chk(svc_eve_plan(20, 16, '', '2026-12-31') === ['2027-01-01', 'eve'], 'over the year end');

/* ---------- people and data ---------- */
$admin = actor('admin'); $eng = actor('eng'); $am = actor('am'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$mk = fn($n, $u, $role) => (int)(call($admin, 'admin', 'user_save', ['name' => $n, 'username' => $u, 'role' => $role, 'active' => 1, 'password' => $pw])['id'] ?? 0);
$UE = $mk('Dg Tech', 'dgtech', 'engineer'); $UM = $mk('Dg Manager', 'dgmgr', 'assistant_manager');
chk(call($eng, 'auth', 'login', ['username' => 'dgtech', 'password' => $pw])['_code'] === 200 && call($am, 'auth', 'login', ['username' => 'dgmgr', 'password' => $pw])['_code'] === 200, 'technician and assistant manager signed in');
$b = call($admin, 'service', 'boot');
chk(($b['settings']['eve_hour'] ?? null) === 18, 'the reminder is at 6 pm unless changed');
$db = new PDO('sqlite:' . $dbPath); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC); $db->exec('PRAGMA busy_timeout=5000');
$one = fn($sql, $a = []) => (function () use ($db, $sql, $a) { $s = $db->prepare($sql); $s->execute($a); return $s->fetchColumn(); })();
$all = fn($sql, $a = []) => (function () use ($db, $sql, $a) { $s = $db->prepare($sql); $s->execute($a); return $s->fetchAll(); })();
$cust = function ($name, $phone, $place) use ($db) {
  $db->prepare("INSERT INTO customers(name,phone,address,district,consumer_no,plant_kw) VALUES(?,?,?,?,?,?)")->execute([$name, $phone, 'House 9, Temple road', $place, '1146700008' . substr($phone, -3), 3]);
  return (int)$db->lastInsertId(); };
$cA = $cust('Digest Anil', '9400000091', 'Alappuzha'); $cB = $cust('Digest Beena', '9400000092', 'Kottayam'); $cC = $cust('Digest Chacko', '9400000093', 'Ernakulam');
$ticket = fn($cid, $cat, $extra = []) => (int)(call($admin, 'service', 'save', ['customer_id' => $cid, 'category' => $cat] + $extra)['id'] ?? 0);
$visit = function ($tid, $cid, $day, $who, $status = 'Scheduled', $type = 'Repair / complaint') use ($db) {
  $db->prepare("INSERT INTO services(ticket_id,customer_id,date,type,status,technician,assigned_to,user) VALUES(?,?,?,?,?,'',?,'test')")->execute([$tid, $cid, $day, $type, $status, $who]);
  return (int)$db->lastInsertId(); };

/* ---------- 4. the visit reminder ---------- */
$tA = $ticket($cA, 'No generation'); $tB = $ticket($cB, 'Low generation'); $tC = $ticket($cC, 'Tripping/MCB');
chk($tA && $tB && $tC, 'three tickets');
$visit($tA, $cA, $D(1), $UE); $visit($tB, $cB, $D(1), $UE); $visit($tC, $cC, $D(1), $UE, 'In progress');
$visit($tA, $cA, $D(1), $UE, 'Done'); /* finished already: not in the reminder */
$visit($tB, $cB, $D(-2), $UE); /* overdue, still open */
$visit($tC, $cC, $D(1), $UM); $visit($tC, $cC, $T, $UM);
$lines = fn($uid, $kind) => $all('SELECT text, ref_id, seen FROM notifs WHERE user_id=? AND kind=? ORDER BY id', [$uid, $kind]);
$ymd = fn($d) => (int)str_replace('-', '', $d);

$r = call($eng, 'service', 'eve_send', ['day' => 'tomorrow']);
chk($r['_code'] === 403, 'a technician cannot send the reminders');
$r = call($am, 'service', 'eve_send', ['day' => 'tomorrow']);
chk($r['_code'] === 200 && ($r['people'] ?? 0) >= 2 && ($r['visits'] ?? 0) >= 4 && ($r['day'] ?? '') === $D(1), 'a manager sends tomorrow’s reminders at once');
$e = $lines($UE, 'svc_eve');
chk(count($e) === 1, 'the technician gets one line for the day');
$when = 'Tomorrow, ' . date('D j M', strtotime($D(1) . ' 12:00'));
chk(str_starts_with($e[0]['text'] ?? '', "$when: 3 visits — "), 'it says tomorrow, the day and 3 visits (Done ones left out): ' . ($e[0]['text'] ?? ''));
chk(str_contains($e[0]['text'] ?? '', 'Digest Anil, Alappuzha') && str_contains($e[0]['text'] ?? '', 'and 1 more'), 'the first places by name, then how many more');
chk(str_contains($e[0]['text'] ?? '', '1 overdue still open') && str_ends_with($e[0]['text'] ?? '', 'Tap for the list and the route.'), 'with the overdue visits still open');
chk((int)($e[0]['ref_id'] ?? 0) === $ymd($D(1)), 'the day is kept for the tap');
$m = $lines($UM, 'svc_eve');
chk(count($m) === 1 && str_starts_with($m[0]['text'], "$when: 1 visit — Digest Chacko, Ernakulam.") , 'one visit: "1 visit", no "more": ' . ($m[0]['text'] ?? ''));
chk($one("SELECT v FROM settings WHERE k='svc_eve_for'") === $D(1), 'sent by hand: the hour does not send them again');
chk((int)$one("SELECT COUNT(*) FROM audit_log WHERE action='svc_eve_send'") >= 1, 'kept in the audit log');
$r = call($admin, 'service', 'eve_send', ['day' => 'today']);
$mt = $lines($UM, 'svc_morn');
chk($r['_code'] === 200 && count($mt) === 1 && str_starts_with($mt[0]['text'], 'Today, ' . date('D j M') . ': 1 visit — ') && (int)$mt[0]['ref_id'] === $ymd($T), 'today’s reminder: "Today, …"');
chk(count($lines($UE, 'svc_morn')) === 0, 'nobody without visits that day gets a line');
$bell = array_values(array_filter(call($eng, 'disc', 'notifs')['rows'] ?? [], fn($x) => $x['kind'] === 'svc_eve'));
chk(count($bell) === 1 && (int)$bell[0]['ref_id'] === $ymd($D(1)), 'the bell list gives the day to the screen');

/* the hour: from the bell poll, whatever the hour of this run (svc_eve_plan says what should happen now) */
chk(call($admin, 'service', 'settings_save', ['eve_hour' => 15])['_code'] === 400, 'only the hours offered');
chk(call($am, 'service', 'settings_save', ['eve_hour' => 16])['_code'] === 200 && call($admin, 'service', 'boot')['settings']['eve_hour'] === 16, 'a manager moves it to 4 pm');
$db->exec("DELETE FROM notifs WHERE kind IN ('svc_eve','svc_morn')"); $db->exec("UPDATE settings SET v='' WHERE k='svc_eve_for'"); $db->exec("DELETE FROM settings WHERE k='svc_alerts_at'");
$plan = svc_eve_plan((int)date('G'), 16, '', $T);
call($eng, 'disc', 'notifs');
$ev = count($lines($UE, 'svc_eve')); $mo = count($lines($UM, 'svc_morn'));
if (!$plan) chk($ev === 0 && $mo === 0 && $one("SELECT v FROM settings WHERE k='svc_eve_for'") === '', 'the poll at ' . date('G') . ' h: nothing to send yet');
elseif ($plan[1] === 'eve') chk($ev === 1 && $one("SELECT v FROM settings WHERE k='svc_eve_for'") === $D(1), 'the poll at ' . date('G') . ' h: tomorrow’s lines go out');
else chk($mo === 1 && $ev === 0 && $one("SELECT v FROM settings WHERE k='svc_eve_for'") === $T, 'the poll at ' . date('G') . ' h: the morning catch-up goes out');
$db->exec("DELETE FROM settings WHERE k='svc_alerts_at'"); call($am, 'disc', 'notifs');
chk(count($lines($UE, 'svc_eve')) === $ev && count($lines($UM, 'svc_morn')) === $mo, 'the next poll sends nothing again');
chk(call($admin, 'service', 'settings_save', ['eve_hour' => 0])['_code'] === 200, 'the reminder can be turned off');
$db->exec("UPDATE settings SET v='' WHERE k='svc_eve_for'"); $db->exec("DELETE FROM notifs WHERE kind IN ('svc_eve','svc_morn')"); call($eng, 'disc', 'notifs');
chk(count($lines($UE, 'svc_eve')) + count($lines($UM, 'svc_morn')) === 0, 'off: the poll sends nothing');
call($admin, 'service', 'settings_save', ['eve_hour' => 18]);

/* ---------- 5. the monthly report: March 2025 against February 2025 ---------- */
$r = call($eng, 'service', 'month_report', null, '&month=2025-03'); chk($r['_code'] === 403, 'a technician cannot see the monthly report' . ($r['_code'] === 403 ? '' : ': ' . $r['_code'] . ' ' . substr(json_encode($r), 0, 300)));
$tk = function ($cid, $src, $cat, $createdUtc, $due, $status, $fixedUtc = null) use ($ticket, $db) {
  $id = $ticket($cid, $cat, ['source' => $src]);
  $db->prepare('UPDATE tickets SET source=?, created=?, due_by=?, status=?, resolved_at=?, closed_at=? WHERE id=?')->execute([$src, $createdUtc, $due, $status, $status === 'Resolved' || $status === 'Closed' ? $fixedUtc : null, $status === 'Closed' ? $fixedUtc : null, $id]);
  return $id; };
$t1 = $tk($cA, 'Call', 'No generation', '2025-03-02 04:30:00', '2025-03-03 10:00', 'Resolved', '2025-03-02 10:30:00'); /* 6 h, on time */
$t2 = $tk($cB, 'WhatsApp', 'No generation', '2025-03-05 04:30:00', '2025-03-06 10:00', 'Closed', '2025-03-07 04:30:00'); /* 48 h, late */
$t3 = $tk($cC, 'QR sticker', 'Low generation', '2025-03-10 04:30:00', '2025-03-11 10:00', 'Open'); /* still open: late, open at the end */
$t4 = $tk($cA, 'AMC', 'AMC visit', '2025-03-12 04:30:00', '2025-03-19 10:00', 'Resolved', '2025-03-12 10:30:00'); /* an AMC visit ticket: not a complaint */
$t5 = $tk($cB, 'Call', 'Other', '2025-03-31 20:00:00', '2025-04-03 01:30', 'Open'); /* 1:30 am on 1 April in India: April */
$t6 = $tk($cC, 'Call', 'Tripping/MCB', '2025-02-28 19:00:00', '2025-03-02 00:30', 'Resolved', '2025-04-02 04:30:00'); /* 12:30 am on 1 March in India; fixed in April */
$t7 = $tk($cA, 'Call', 'Other', '2025-03-15 04:30:00', '2025-03-18 10:00', 'Cancelled'); /* a duplicate */
$t8 = $tk($cA, 'Call', 'No generation', '2025-02-10 04:30:00', '2025-02-11 10:00', 'Resolved', '2025-02-10 06:30:00'); /* February: 2 h */
$job = function ($tid, $cid, $doneUtc, $who, $type, $rating = null, $by = '') use ($db) {
  $db->prepare("INSERT INTO services(ticket_id,customer_id,date,type,status,technician,assigned_to,done_at,rating,rating_by,user) VALUES(?,?,?,?,'Done','',?,?,?,?,'test')")->execute([$tid, $cid, substr($doneUtc, 0, 10), $type, $who, $doneUtc, $rating, $by]);
  return (int)$db->lastInsertId(); };
$j1 = $job($t1, $cA, '2025-03-03 06:30:00', $UE, 'Repair / complaint', 5, 'customer');
$job($t2, $cB, '2025-03-06 06:30:00', $UE, 'Repair / complaint', 2, 'staff');
$job($t4, $cA, '2025-03-12 08:30:00', $UM, 'AMC visit');
$job($t3, $cC, '2025-03-31 19:00:00', $UE, 'Repair / complaint', 4, 'customer'); /* 12:30 am on 1 April in India: April */
$visit($t3, $cC, '2025-03-20', $UE); /* only scheduled */
$db->prepare('UPDATE tickets SET repeat_job=? WHERE id=?')->execute([$j1, $t2]);

$r = call($am, 'service', 'month_report', null, '&month=2025-03');
$s = $r['stats'] ?? []; $p = $r['prev'] ?? [];
chk($r['_code'] === 200 && ($r['month'] ?? '') === '2025-03' && ($s['from'] ?? '') === '2025-03-01' && ($s['to'] ?? '') === '2025-03-31', 'an assistant manager opens March 2025' . ($r['_code'] === 200 ? '' : ': ' . substr(json_encode($r), 0, 400)));
chk(($s['complaints'] ?? -1) === 4 && ($s['amc'] ?? -1) === 1, '4 complaints (India-time edges, no AMC tickets, no cancelled ones) and 1 AMC visit ticket');
$src = array_column($s['sources'] ?? [], 'n', 'k');
chk($src === ['Call' => 2, 'AMC' => 1, 'QR sticker' => 1, 'WhatsApp' => 1], 'where they came from, most first: ' . json_encode($src));
chk(array_column($s['categories'] ?? [], 'n', 'k') === ['No generation' => 2, 'Low generation' => 1, 'Tripping/MCB' => 1], 'what they were about (no AMC visits)');
chk(($s['fixed'] ?? -1) === 2 && ($s['ontime'] ?? -1) === 1, '2 fixed in March, 1 of them on time (the AMC ticket and the April fix left out)');
chk(($s['avg_h'] ?? null) == 27 && ($s['median_h'] ?? null) == 27, 'average time to fix 27 hours (6 and 48)');
chk(($s['late'] ?? -1) === 3, 'late: fixed after the due time (2) or still open past it (1)');
chk(($s['open_end'] ?? -1) === 2, 'open at the month’s end: the open one and the one fixed in April');
chk(($s['repeats'] ?? -1) === 1 && ($s['repeat_rows'][0]['id'] ?? 0) === $t2 && ($s['repeat_rows'][0]['days'] ?? -1) === 2 && ($s['repeat_rows'][0]['tech'] ?? '') === 'Dg Tech', 'the repeat complaint: 2 days after Dg Tech’s visit');
chk(($s['visits'] ?? -1) === 3 && ($s['rated'] ?? -1) === 2 && ($s['avg_rating'] ?? null) == 3.5 && ($s['low'] ?? -1) === 1, '3 visits done in March (not the one finished on 1 April in India), 2 rated, 3.5 average, 1 low');
$te = array_column($s['techs'] ?? [], null, 'name');
chk(($te['Dg Tech']['visits'] ?? 0) === 2 && $te['Dg Tech']['avg'] == 3.5 && $te['Dg Tech']['low'] === 1 && $te['Dg Tech']['phone'] === 1 && $te['Dg Tech']['back'] === 1, 'Dg Tech: 2 visits, 3.5 average, 1 low, 1 from the customer’s phone, 1 came back');
chk(($te['Dg Manager']['visits'] ?? 0) === 1 && $te['Dg Manager']['avg'] === null && $te['Dg Manager']['back'] === 0, 'Dg Manager: 1 visit, not rated');
chk(array_column($s['types'] ?? [], 'n', 'k') === ['Repair / complaint' => 2, 'AMC visit' => 1], 'visits by type');
$lt = array_column($s['late_rows'] ?? [], 'fixed', 'id');
chk(count($lt) === 3 && ($lt[$t3] ?? 'x') === '' && ($lt[$t2] ?? '') === '2025-03-07 10:00', 'the late list in India time, still open shown as not fixed');
chk(($p['month'] ?? '') === '2025-02' && ($p['complaints'] ?? -1) === 1 && ($p['fixed'] ?? -1) === 1 && ($p['avg_h'] ?? null) == 2 && !isset($p['techs']), 'February for comparison: numbers only');
$r = call($admin, 'service', 'month_report', null, '&month=nonsense');
chk($r['_code'] === 200 && $r['month'] === date('Y-m') && ($r['months'][0] ?? '') === date('Y-m') && in_array('2025-03', $r['months'], true) === (date('Y-m', strtotime('-23 months')) <= '2025-03'), 'a bad month gives this month; the months list starts with this month');
chk(isset($r['company']['name']), 'the letterhead for the PDF');
chk(call(actor('nobody'), 'service', 'month_report')['_code'] === 401, 'needs sign-in');

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
