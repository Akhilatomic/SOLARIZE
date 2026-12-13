<?php
// Leads › Schedule appointment (owner 2026-12-13: replaces WhatsApp in the lead window): leads/appt sets the lead's appointment date
// (leads.appt) with an optional time and a note; the Calendar shows them; a lead save from the form keeps them unless the date is cleared.
// Usage: php tests/lead_appt_test.php http://localhost:8094
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
date_default_timezone_set('Asia/Kolkata');
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/lapjar_' . $name . '_' . getmypid() . '.txt']; }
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
$get = fn($who, $id) => call($who, 'leads', 'get', null, '&id=' . $id);

echo "Leads: schedule appointment with a note\n";
$admin = actor('admin'); $s1 = actor('sales'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$uid = (int)(call($admin, 'admin', 'user_save', ['name' => 'Sales Appt', 'username' => 'salesappt', 'role' => 'sales', 'active' => 1, 'can_claim' => 1, 'password' => $pw])['id'] ?? 0);
chk($uid && call($s1, 'auth', 'login', ['username' => 'salesappt', 'password' => $pw])['_code'] === 200, 'a sales user signed in');

$a = (int)(call($s1, 'leads', 'save', ['name' => 'Appt Lead A', 'phone' => '9000033301', 'lead_type' => 'own'])['id'] ?? 0); /* a sales user's own lead: claimed by them */
$tmr = date('Y-m-d', time() + 86400); $yday = date('Y-m-d', time() - 86400);

$r = call($s1, 'leads', 'appt', ['id' => $a, 'date' => $tmr, 'time' => '11:30', 'note' => '  Site visit with the engineer  ']);
chk($r['_code'] === 200 && $r['appt'] === $tmr && $r['appt_time'] === '11:30' && $r['appt_note'] === 'Site visit with the engineer', 'appointment set with a time and a note');
chk(isset($r['unlock_at']), '...and the answer carries the claim clock');
$l = $get($s1, $a);
chk($l['appt'] === $tmr && $l['appt_time'] === '11:30' && $l['appt_note'] === 'Site visit with the engineer', 'the lead has the date, time and note');

$cal = call($s1, 'calendar', 'list', null, "&from=$tmr&to=$tmr");
$ca = array_values(array_filter($cal['appts'] ?? [], fn($x) => (int)$x['id'] === $a));
chk($ca && $ca[0]['appt_time'] === '11:30' && $ca[0]['appt_note'] === 'Site visit with the engineer', 'the Calendar lists it with the time and note');

chk(call($s1, 'leads', 'appt', ['id' => $a, 'date' => $yday, 'time' => '', 'note' => 'x'])['_code'] === 400, 'a new date in the past is refused');
chk(call($s1, 'leads', 'appt', ['id' => $a, 'date' => date('Y-m-d'), 'time' => '00:00', 'note' => 'x'])['_code'] === 400, 'a time today that has passed is refused');
chk(call($s1, 'leads', 'appt', ['id' => $a, 'date' => $tmr, 'time' => '25:00', 'note' => 'x'])['_code'] === 400, 'a time that is no time is refused');
chk(call($s1, 'leads', 'appt', ['id' => $a, 'date' => '2026-02-30'])['_code'] === 400, 'a date that is no date is refused');
$r = call($s1, 'leads', 'appt', ['id' => $a, 'date' => $tmr, 'time' => '', 'note' => 'Bring the brochure']);
chk($r['_code'] === 200 && $r['appt_time'] === '' && $r['appt_note'] === 'Bring the brochure', 'the time is optional');

/* the lead form: a save keeps the time and note; clearing the date clears them */
$l = $get($s1, $a); unset($l['_code']); $l['remark'] = 'form save';
call($s1, 'leads', 'save', $l);
$l = $get($s1, $a);
chk($l['appt'] === $tmr && $l['appt_note'] === 'Bring the brochure' && $l['remark'] === 'form save', 'saving the lead form keeps the appointment and its note');
$l2 = $l; unset($l2['_code']); $l2['appt'] = $yday; call($s1, 'leads', 'save', $l2);
$r = call($s1, 'leads', 'appt', ['id' => $a, 'date' => $yday, 'time' => '', 'note' => 'Moved — call first']);
chk($r['_code'] === 200 && $r['appt_note'] === 'Moved — call first', 'an appointment already in the past can still get its note edited');
$l = $get($s1, $a); unset($l['_code']); $l['appt'] = ''; call($s1, 'leads', 'save', $l);
$l = $get($s1, $a);
chk($l['appt'] === '' && $l['appt_time'] === '' && $l['appt_note'] === '', 'clearing the date on the form clears the time and note too');

/* remove, and who may */
call($s1, 'leads', 'appt', ['id' => $a, 'date' => $tmr, 'time' => '10:00', 'note' => 'Meet at the office']);
$r = call($s1, 'leads', 'appt', ['id' => $a, 'date' => '', 'time' => '10:00', 'note' => 'ignored']);
$l = $get($s1, $a);
chk($r['_code'] === 200 && $l['appt'] === '' && $l['appt_time'] === '' && $l['appt_note'] === '', 'Remove clears the date, time and note');
$b = (int)(call($admin, 'leads', 'save', ['name' => 'Appt Lead B', 'phone' => '9000033302', 'lead_type' => 'office'])['id'] ?? 0); /* the admin's lead starts unclaimed */
chk(call($s1, 'leads', 'appt', ['id' => $b, 'date' => $tmr, 'time' => '', 'note' => ''])['_code'] === 403, 'someone who cannot work on the lead cannot schedule it');
chk(call($admin, 'leads', 'appt', ['id' => $b, 'date' => $tmr, 'time' => '09:15', 'note' => 'Admin visit'])['_code'] === 200, 'the admin can');

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
