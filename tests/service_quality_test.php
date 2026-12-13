<?php
// Service desk › visit quality (owner 2026-12-13, "build 1 and 3"):
// 1. the customer rates a finished visit from the phone: each Done job has its own link (api.php?m=rate&k=<code>, /r/<code> on the live
//    site), no sign-in, 5 stars and a comment; the rating goes on the job as the customer's (the staff cannot change it), the technician
//    gets a bell, a low one tells the managers; closed after 30 days; limits; the link on the job card, the QR sticker page and WhatsApp.
// 2. repeat complaints: a new ticket within 30 days of a finished visit for the same customer is marked (not AMC, not a cleaning
//    request), the managers get a bell, the list filters them, a manager can say "Not a repeat". Made-up data only.
// Usage: php tests/service_quality_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$dbPath = $argv[2] ?? '';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/vqjar_' . $name . '_' . getmypid() . '.txt']; }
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
/* a public page as a phone sees it: a form POST, redirects not followed */
function page($m, $k, $post = null, $who = null, $extra = '') {
  global $base;
  $ch = curl_init("$base/api.php?m=$m&k=" . rawurlencode($k) . $extra);
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false]);
  if ($who) curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $who['jar'], CURLOPT_COOKIEFILE => $who['jar']]);
  if ($post !== null) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post)); }
  $txt = (string)curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
  return ['code' => $code, 'head' => substr($txt, 0, $hs), 'html' => substr($txt, $hs)];
}
$rate = fn($k, $post = null, $who = null, $extra = '') => page('rate', $k, $post, $who, $extra);

echo "Service desk: the customer's rating link and repeat complaints\n";
call(actor('warm'), 'auth', 'status');
if ($dbPath === '' || !is_file($dbPath)) { echo "  FAIL needs the sqlite path\n"; exit(1); }
date_default_timezone_set('Asia/Kolkata'); $T = date('Y-m-d'); $D = fn($n) => date('Y-m-d', strtotime("$n days"));
$admin = actor('admin'); $eng = actor('eng'); $am = actor('am'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$mk = fn($n, $u, $role) => (int)(call($admin, 'admin', 'user_save', ['name' => $n, 'username' => $u, 'role' => $role, 'active' => 1, 'password' => $pw])['id'] ?? 0);
$UE = $mk('Rt Tech', 'rttech', 'engineer'); $UM = $mk('Rt Manager', 'rtmgr', 'assistant_manager');
chk(call($eng, 'auth', 'login', ['username' => 'rttech', 'password' => $pw])['_code'] === 200 && call($am, 'auth', 'login', ['username' => 'rtmgr', 'password' => $pw])['_code'] === 200, 'technician and assistant manager signed in');
call($admin, 'service', 'boot');
$db = new PDO('sqlite:' . $dbPath); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC); $db->exec('PRAGMA busy_timeout=5000');
$one = fn($sql, $a = []) => (function () use ($db, $sql, $a) { $s = $db->prepare($sql); $s->execute($a); return $s->fetchColumn(); })();
$UA = (int)$one("SELECT id FROM users WHERE username='boss'");
$cust = function ($name, $phone) use ($db) {
  $db->prepare("INSERT INTO customers(name,phone,address,district,consumer_no,plant_kw) VALUES(?,?,?,?,?,?)")->execute([$name, $phone, 'House 4, Canal road', 'Ratepuram', '1146700007' . substr($phone, -3), 3]);
  $id = (int)$db->lastInsertId(); $db->prepare('INSERT INTO plant(customer_id,data) VALUES(?,?)')->execute([$id, json_encode(['dcr_date' => '2026-10-02', 'capacity' => '3 kW'])]); return $id; };
$cA = $cust('Ratetest Mini', '9400000081'); $cB = $cust('Ratetest Varghese', '9400000082'); $cC = $cust('Ratetest Old', '9400000083');
$ticket = fn($cid, $cat, $extra = []) => (int)(call($admin, 'service', 'save', ['customer_id' => $cid, 'category' => $cat] + $extra)['id'] ?? 0);
/* a finished visit, as the job card leaves it */
$done = function ($tid, $day, $type = 'Repair / complaint', $no = '') use ($db, $UE) {
  $db->prepare("INSERT INTO services(ticket_id,date,type,status,technician,assigned_to,done_at,report_no,user) VALUES(?,?,?,'Done','',?,?,?,'test')")->execute([$tid, $day, $type, $UE, "$day 06:30:00", $no]);
  $id = (int)$db->lastInsertId(); $db->prepare("UPDATE tickets SET status='Closed' WHERE id=?")->execute([$tid]); return $id; };
$bells = fn($uid, $kind) => (int)$one('SELECT COUNT(*) FROM notifs WHERE user_id=? AND kind=?', [$uid, $kind]);
$resetHits = fn() => $db->exec('DELETE FROM pub_hits');
$resetHits();

/* ---------- 1. the rating link ---------- */
$t1 = $ticket($cA, 'No generation'); $j1 = $done($t1, $D(-2), 'Repair / complaint', 'JOB-T001');
$g = call($eng, 'service', 'job_get', null, "&id=$j1");
$url = $g['rate']['url'] ?? ''; preg_match('#/r/([23456789ABCDEFGHJKMNPQRSTUVWXYZ]{10})$#', $url, $mm); $K = $mm[1] ?? '';
chk($g['_code'] === 200 && $K !== '' && (int)($g['rate']['open'] ?? 0) === 1 && (int)($g['rate']['days'] ?? 0) === 30, 'a finished visit has its own rating link (open for 30 days)');
chk($one('SELECT rate_key FROM services WHERE id=?', [$j1]) === $K && (call($eng, 'service', 'job_get', null, "&id=$j1")['rate']['url'] ?? '') === $url, 'the code is kept: the same link every time');
$j0 = (int)(call($admin, 'service', 'job_save', ['ticket_id' => $ticket($cB, 'Low generation'), 'type' => 'Inspection', 'date' => $T, 'assigned_to' => $UE])['id'] ?? 0);
$g0 = call($eng, 'service', 'job_get', null, "&id=$j0");
chk($j0 && array_key_exists('rate', $g0) && $g0['rate'] === null, 'a visit not finished yet has no link');

$p = $rate(strtolower($K));
chk($p['code'] === 200 && str_contains($p['html'], 'How was our visit?') && substr_count($p['html'], 'type="radio" id="r') === 5, 'the link opens without signing in (small letters too): 5 stars');
chk(str_contains($p['html'], date('l, j M Y', strtotime($D(-2)))) && str_contains($p['html'], 'Repair / complaint') && str_contains($p['html'], 'Technician: <b>Rt Tech</b>') && str_contains($p['html'], $one('SELECT no FROM tickets WHERE id=?', [$t1])), 'it shows the visit: day, type, technician, complaint no.');
chk(!str_contains($p['html'], 'Ratetest Mini') && !str_contains($p['html'], '9400000081') && !str_contains($p['html'], 'Canal road') && !str_contains($p['html'], '<script'), 'no name, phone or address on the page, and no script');
chk(str_contains($p['head'], "default-src 'none'") && str_contains($p['head'], 'X-Frame-Options: DENY') && stripos($p['head'], 'X-Robots-Tag: noindex') !== false, 'the same locked-down headers as the sticker page');
chk($rate('ZZZZZZZZZZ')['code'] === 404 && str_contains($rate('ZZZZZZZZZZ')['html'], 'This link is not active') && $rate('ABC')['code'] === 404, 'a wrong or short code: "not active"');
$db->prepare("UPDATE services SET rate_key='KKKKKKKKKK' WHERE id=?")->execute([$j0]);
chk($rate('KKKKKKKKKK')['code'] === 404, 'a visit that is not finished: "not active"');

$p = $rate($K, ['msg' => 'No stars']);
chk($p['code'] === 200 && str_contains($p['html'], 'Please tap a star') && str_contains($p['html'], 'No stars') && $one('SELECT rating FROM services WHERE id=?', [$j1]) === null, 'no star picked: asked again, the comment kept, nothing saved');
chk($rate($K, ['r' => 4, 'website' => 'http://spam.example'])['code'] === 303 && $one('SELECT rating FROM services WHERE id=?', [$j1]) === null, 'the hidden robot box filled: nothing saved');
chk($rate($K, ['r' => 9])['code'] === 200 && $one('SELECT rating FROM services WHERE id=?', [$j1]) === null, 'a rating outside 1–5: refused');

$b0 = $bells($UE, 'svc_rated'); $m0 = $bells($UA, 'svc_rating');
$p = $rate($K, ['r' => 5, 'msg' => 'Very neat work, thank you'], $admin);
$sv = $db->query("SELECT * FROM services WHERE id=$j1")->fetch();
chk($p['code'] === 303 && str_contains($p['head'], 'sent=1'), 'sent: back to the page (a reload does not send twice)');
chk((int)$sv['rating'] === 5 && $sv['feedback'] === 'Very neat work, thank you' && $sv['rating_by'] === 'customer' && $sv['rated_at'] !== null, 'the rating and the comment go on the job as the customer’s');
$lg = $db->query("SELECT * FROM ticket_log WHERE ticket_id=$t1 AND kind='rating' ORDER BY id DESC LIMIT 1")->fetch();
chk($lg && $lg['user'] === 'Customer (rating link)' && $lg['user_id'] === null && str_contains($lg['text'], 'The customer rated the visit 5 of 5 · JOB-T001 — “Very neat work, thank you”'), 'the timeline says the customer rated it');
chk($bells($UE, 'svc_rated') === $b0 + 1 && str_contains($one("SELECT text FROM notifs WHERE user_id=? AND kind='svc_rated' ORDER BY id DESC LIMIT 1", [$UE]), 'Ratetest Mini rated your visit 5 of 5'), 'the technician gets a bell');
chk($bells($UA, 'svc_rating') === $m0, 'a good rating: no low-rating bell for the managers');
chk(call($admin, 'auth', 'status')['_code'] === 200 && (int)$one("SELECT COUNT(*) FROM audit_log WHERE action='svc_rate' AND user='System'") >= 1, 'staff signed in on the same phone stay signed in; the audit line is the system’s');
$p = $rate($K, null, null, '&sent=1');
chk(str_contains($p['html'], 'Thank you for rating our visit') && str_contains($p['html'], 'You rated it 5 of 5 · Excellent') && str_contains($p['html'], 'Change your rating') && preg_match('/id="r5" name="r" value="5" required checked/', $p['html']), 'the thank-you page; the form shows their rating to change');

$r = call($eng, 'service', 'job_update', ['id' => $j1, 'rating' => 2, 'feedback' => 'typed by staff']);
chk($r['_code'] === 200 && (int)$one('SELECT rating FROM services WHERE id=?', [$j1]) === 5 && $one('SELECT feedback FROM services WHERE id=?', [$j1]) === 'Very neat work, thank you', 'the staff cannot change a rating the customer gave');
$g = call($eng, 'service', 'job_get', null, "&id=$j1");
chk(($g['job']['rating_by'] ?? '') === 'customer' && ($g['job']['rated_at'] ?? '') !== '', 'the job card knows the customer rated it');
$fb = array_values(array_filter(call($admin, 'service', 'feedback_list')['rows'] ?? [], fn($x) => (int)$x['id'] === $j1))[0] ?? [];
chk(($fb['rating_by'] ?? '') === 'customer' && (int)($fb['rating'] ?? 0) === 5, 'the Feedback tab knows it came from the customer’s phone');

$p = $rate($K, ['r' => 2, 'msg' => 'Panels still dusty']);
chk($p['code'] === 303 && (int)$one('SELECT rating FROM services WHERE id=?', [$j1]) === 2 && $one('SELECT feedback FROM services WHERE id=?', [$j1]) === 'Panels still dusty', 'the customer changes the rating');
chk(str_contains($one("SELECT text FROM ticket_log WHERE ticket_id=$t1 AND kind='rating' ORDER BY id DESC LIMIT 1"), 'The customer changed the rating to 2 of 5'), 'the timeline says it was changed');
chk($bells($UA, 'svc_rating') === $m0 + 1 && $bells($UM, 'svc_rating') >= 1, 'a low rating: the managers hear (once)');
chk(str_contains($rate($K, null, null, '&sent=1')['html'], 'We are sorry it did not go well'), 'a low rating: the thank-you says sorry');

/* staff wrote what the customer said; the customer then rates without a comment: the staff's words stay */
$t4 = $ticket($cB, 'Low generation'); $j4 = $done($t4, $D(-1), 'Panel cleaning');
$db->prepare("UPDATE services SET rating=4, feedback='Happy, said the son' WHERE id=?")->execute([$j4]);
$K4 = substr(call($eng, 'service', 'job_get', null, "&id=$j4")['rate']['url'] ?? '', -10);
$rate($K4, ['r' => 5]);
chk((int)$one('SELECT rating FROM services WHERE id=?', [$j4]) === 5 && $one('SELECT feedback FROM services WHERE id=?', [$j4]) === 'Happy, said the son', 'no comment from the customer: the comment the staff wrote stays');

/* older than 30 days: closed */
$t5 = $ticket($cC, 'Low generation'); $j5 = $done($t5, $D(-40));
$g = call($eng, 'service', 'job_get', null, "&id=$j5"); $K5 = substr($g['rate']['url'] ?? '', -10);
chk((int)($g['rate']['open'] ?? 1) === 0, 'the job card knows the link is closed after 30 days');
$p = $rate($K5);
chk($p['code'] === 200 && str_contains($p['html'], 'Rating is closed') && !str_contains($p['html'], '<form'), 'after 30 days the page says it is closed');
chk($rate($K5, ['r' => 5])['code'] === 200 && $one('SELECT rating FROM services WHERE id=?', [$j5]) === null, 'after 30 days a rating is not saved');

/* limits */
$resetHits();
$sent = 0; for ($i = 0; $i < 6; $i++) { $q = $rate($K, ['r' => 4]); if ($q['code'] === 303) $sent++; else $last = $q; }
chk($sent === 5 && ($last['code'] ?? 0) === 429 && str_contains($last['html'] ?? '', 'We already have your rating'), 'at most 5 ratings a day on one link');
$resetHits();
foreach (['rt:127.0.0.1', 'rt:::1'] as $ipk) $db->prepare('INSERT OR REPLACE INTO pub_hits(k,n,since) VALUES(?,?,?)')->execute([$ipk, 60, time()]);
chk($rate($K)['code'] === 429, 'at most 60 page loads an hour from one connection');
$resetHits();

/* the QR sticker page offers it */
$r = call($admin, 'service', 'qr_keys', ['ids' => [$cB, $cA]]); $Q = array_column($r['rows'] ?? [], 'key', 'id');
$db->exec("UPDATE tickets SET status='Closed' WHERE customer_id=$cB"); /* the sticker page asks only when no complaint is open */
$t6 = $ticket($cB, 'Inverter error/display'); $j6 = $done($t6, $D(0), 'Repair / complaint');
$p = page('qr', $Q[$cB]);
chk(str_contains($p['html'], 'How was our visit on ' . date('j M')) && preg_match('#href="api\.php\?m=rate&amp;k=([A-Z0-9]{10})"#', $p['html'], $qm) && $qm[1] === $one('SELECT rate_key FROM services WHERE id=?', [$j6]), 'the sticker page offers to rate the newest visit');
$rate($qm[1] ?? '', ['r' => 5]);
chk(!str_contains(page('qr', $Q[$cB])['html'], 'How was our visit on'), 'once they rated it, the sticker page stops asking');
chk(!str_contains(page('qr', $Q[$cA])['html'], 'How was our visit on'), 'a customer whose visits are all rated: not asked');

/* the automatic WhatsApp: rate_link instead of feedback_request when it is on */
$s = json_decode((string)$one("SELECT v FROM settings WHERE k='svc_settings'"), true) ?: [];
$s['wa'] = ['rate_link' => ['on' => 1, 'template' => 'svc_rate_link', 'lang' => 'en'], 'feedback_request' => ['on' => 1, 'template' => 'svc_feedback_request', 'lang' => 'en']];
$db->prepare("INSERT INTO settings(k,v) VALUES('svc_settings',?) ON CONFLICT(k) DO UPDATE SET v=excluded.v")->execute([json_encode($s)]);
$t7 = $ticket($cC, 'Tripping/MCB'); $j7 = (int)(call($admin, 'service', 'job_save', ['ticket_id' => $t7, 'type' => 'Repair / complaint', 'date' => $T, 'assigned_to' => $UE])['id'] ?? 0);
$r = call($eng, 'service', 'job_finish', ['id' => $j7, 'checklist' => [['item' => 'Earthing', 'state' => 'OK']], 'work_done' => 'Changed the MCB', 'no_sign_reason' => 'Customer away']);
$wq = $db->query("SELECT * FROM wa_queue WHERE ticket_id=$t7 ORDER BY id")->fetchAll(); $ev = array_column($wq, 'event');
$rl = array_values(array_filter($wq, fn($x) => $x['event'] === 'rate_link'))[0] ?? [];
$vals = json_decode($rl['params'] ?? '[]', true);
chk($r['_code'] === 200 && in_array('rate_link', $ev, true) && !in_array('feedback_request', $ev, true), 'finishing a visit sends the rating link instead of the feedback request');
chk(($vals[0] ?? '') === date('j M') && preg_match('#^http://[^/]+/r/([A-Z0-9]{10})$#', $vals[1] ?? '', $wm) && $wm[1] === $one('SELECT rate_key FROM services WHERE id=?', [$j7]), 'its parameters: the visit day and the link');
chk(str_contains($rl['text'] ?? '', 'Please rate our visit here: http'), 'the message text has the link');
$s['wa']['rate_link']['on'] = 0; $db->prepare("UPDATE settings SET v=? WHERE k='svc_settings'")->execute([json_encode($s)]);
$t8 = $ticket($cC, 'Physical damage'); $j8 = (int)(call($admin, 'service', 'job_save', ['ticket_id' => $t8, 'type' => 'Repair / complaint', 'date' => $T, 'assigned_to' => $UE])['id'] ?? 0);
call($eng, 'service', 'job_finish', ['id' => $j8, 'checklist' => [['item' => 'Earthing', 'state' => 'OK']], 'work_done' => 'Fixed the clamp', 'no_sign_reason' => 'Customer away']);
$ev = array_column($db->query("SELECT event FROM wa_queue WHERE ticket_id=$t8")->fetchAll(), 'event');
chk(in_array('feedback_request', $ev, true) && !in_array('rate_link', $ev, true), 'with the rating link off, the feedback request goes as before');
$db->exec("DELETE FROM settings WHERE k='svc_settings'");

/* ---------- 2. repeat complaints ---------- */
/* $cA: visit $j1 two days ago (Repair, Rt Tech) */
$m0 = $bells($UA, 'svc_repeat'); $mm0 = $bells($UM, 'svc_repeat');
$tr = $ticket($cA, 'Inverter error/display', ['title' => 'Red light again']);
$tk = $db->query("SELECT * FROM tickets WHERE id=$tr")->fetch();
chk((int)$tk['repeat_job'] === $j1, 'a complaint 2 days after a finished visit is marked as a repeat of it');
$g = call($eng, 'service', 'get', null, "&id=$tr");
chk(($g['repeat']['job_id'] ?? 0) === $j1 && ($g['repeat']['ticket_id'] ?? 0) === $t1 && ($g['repeat']['report_no'] ?? '') === 'JOB-T001' && ($g['repeat']['text'] ?? '') === '2 days after the visit on ' . date('j M', strtotime($D(-2))) . ' · Repair / complaint by Rt Tech', 'the ticket shows the earlier visit: when, what, by whom');
chk($bells($UA, 'svc_repeat') === $m0 + 1 && $bells($UM, 'svc_repeat') === $mm0 + 1 && str_contains($one("SELECT text FROM notifs WHERE user_id=? AND kind='svc_repeat' ORDER BY id DESC LIMIT 1", [$UM]), 'Repeat complaint: ' . $tk['no'] . ' · Ratetest Mini — 2 days after'), 'the admin and the assistant manager get a bell');
chk(str_contains($one("SELECT text FROM ticket_log WHERE ticket_id=$tr AND kind='repeat'"), 'Repeat complaint · 2 days after the visit'), 'the timeline says so');
$l = call($admin, 'service', 'list', null, '&status=&repeat=1'); $ids = array_map('intval', array_column($l['rows'] ?? [], 'id'));
chk(in_array($tr, $ids, true) && !in_array($t1, $ids, true) && (int)(array_values(array_filter($l['rows'], fn($x) => (int)$x['id'] === $tr))[0]['rpt'] ?? 0) === 1, 'the list: Repeat only shows it, with the tag');
chk((int)$one('SELECT repeat_job FROM tickets WHERE id=?', [$t1]) === 0 || $one('SELECT repeat_job FROM tickets WHERE id=?', [$t1]) === null, 'the earlier ticket itself is not a repeat');
$db->exec("UPDATE tickets SET status='Closed' WHERE id=$tr");
chk($one('SELECT repeat_job FROM tickets WHERE id=?', [$ticket($cA, 'Cleaning request')]) === null, 'a cleaning request is not a repeat');
chk($one('SELECT repeat_job FROM tickets WHERE id=?', [$ticket($cA, 'Low generation', ['source' => 'AMC'])]) === null, 'an AMC ticket is not a repeat');
$db->exec("UPDATE tickets SET status='Closed' WHERE customer_id=$cA");
chk($one('SELECT repeat_job FROM tickets WHERE id=?', [$ticket($cC, 'Net meter/KSEB')]) !== null, 'customer C: a visit finished today counts');
$cD = $cust('Ratetest Fresh', '9400000084'); $tD = $ticket($cD, 'Low generation'); $done($tD, $D(-31));
chk($one('SELECT repeat_job FROM tickets WHERE id=?', [$ticket($cD, 'No generation')]) === null, 'a visit 31 days ago: not a repeat');
/* the QR sticker page marks it too */
page('qr', $Q[$cA], ['p' => 'nogen']);
$tq = $db->query("SELECT * FROM tickets WHERE customer_id=$cA ORDER BY id DESC LIMIT 1")->fetch();
chk($tq['source'] === 'QR sticker' && (int)$tq['repeat_job'] === $j1, 'a complaint from the QR sticker is marked too');

/* Not a repeat */
chk(call($eng, 'service', 'repeat_clear', ['id' => $tr])['_code'] === 403, 'a technician cannot clear the mark');
$r = call($am, 'service', 'repeat_clear', ['id' => $tr]);
$g = call($admin, 'service', 'get', null, "&id=$tr");
chk($r['_code'] === 200 && (int)$one('SELECT repeat_job FROM tickets WHERE id=?', [$tr]) === 0 && array_key_exists('repeat', $g) && $g['repeat'] === null, 'the assistant manager says Not a repeat: the mark goes');
chk(str_contains($one("SELECT text FROM ticket_log WHERE ticket_id=$tr AND kind='repeat' ORDER BY id DESC LIMIT 1"), 'Not a repeat (it was marked: the visit on'), 'the timeline keeps a line');
chk(call($am, 'service', 'repeat_clear', ['id' => $tr])['_code'] === 400, 'clearing it again: refused');
chk(call($am, 'service', 'repeat_clear', null)['_code'] === 405 || call($am, 'service', 'repeat_clear', null)['_code'] === 400, 'repeat_clear is POST only');

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
