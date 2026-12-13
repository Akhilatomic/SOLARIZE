<?php
// Service desk › QR stickers (owner 2026-12-13, "build 5"): service/qr_keys gives each ticked customer their own code (the same again on a
// reprint, a new one only when a manager asks); the public page api.php?m=qr&k=<code> (/s/<code> on the live site) needs no sign-in, shows
// only the plant size, the place and the last digits of the consumer no., and opens a ticket (source "QR sticker") with a bell to the
// managers — or, while a ticket is open, adds the message to it. Limits per connection and per sticker. Made-up data only.
// Usage: php tests/service_qr_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$dbPath = $argv[2] ?? '';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/qrjar_' . $name . '_' . getmypid() . '.txt']; }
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
/* the public page as a phone sees it: no app header, a form POST, redirects not followed */
function page($k, $post = null, $who = null, $extra = '') {
  global $base;
  $ch = curl_init("$base/api.php?m=qr&k=" . rawurlencode($k) . $extra);
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false]);
  if ($who) curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $who['jar'], CURLOPT_COOKIEFILE => $who['jar']]);
  if ($post !== null) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post)); }
  $txt = (string)curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
  return ['code' => $code, 'head' => substr($txt, 0, $hs), 'html' => substr($txt, $hs)];
}

echo "Service desk: QR stickers and the customer's complaint page\n";
call(actor('warm'), 'auth', 'status');
if ($dbPath === '' || !is_file($dbPath)) { echo "  FAIL needs the sqlite path\n"; exit(1); }
date_default_timezone_set('Asia/Kolkata'); $T = date('Y-m-d');
$admin = actor('admin'); $eng = actor('eng'); $ba = actor('ba'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$mk = fn($n, $u, $role) => (int)(call($admin, 'admin', 'user_save', ['name' => $n, 'username' => $u, 'role' => $role, 'active' => 1, 'password' => $pw])['id'] ?? 0);
$UE = $mk('Qr Tech', 'qrtech', 'engineer'); $mk('Qr Partner', 'qrba', 'ba');
chk(call($eng, 'auth', 'login', ['username' => 'qrtech', 'password' => $pw])['_code'] === 200 && call($ba, 'auth', 'login', ['username' => 'qrba', 'password' => $pw])['_code'] === 200, 'technician and BA signed in');
call($admin, 'service', 'boot');
$db = new PDO('sqlite:' . $dbPath); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC); $db->exec('PRAGMA busy_timeout=5000');
$one = fn($sql, $a = []) => (function () use ($db, $sql, $a) { $s = $db->prepare($sql); $s->execute($a); return $s->fetchColumn(); })();
$cust = function ($name, $phone, $cons) use ($db) {
  $db->prepare("INSERT INTO customers(name,phone,address,district,consumer_no,plant_kw) VALUES(?,?,?,?,?,?)")->execute([$name, $phone, 'House 9, Temple road', 'Qrpuram', $cons, 3]);
  $id = (int)$db->lastInsertId(); $db->prepare('INSERT INTO plant(customer_id,data) VALUES(?,?)')->execute([$id, json_encode(['dcr_date' => '2026-11-02', 'capacity' => '3 kW'])]); return $id; };
$cA = $cust('Qrtest Meera', '9400000071', '1146700005521'); $cB = $cust('Qrtest Joseph', '9400000072', '1146700005522');
$resetHits = fn() => $db->exec('DELETE FROM pub_hits');

/* ---------- the codes ---------- */
chk(call($ba, 'service', 'qr_keys', ['ids' => [$cA]])['_code'] === 403, 'a BA cannot make stickers');
chk(call($admin, 'service', 'qr_keys', ['ids' => []])['_code'] === 400, 'nothing ticked: refused');
chk(call($admin, 'service', 'qr_keys', null, '')['_code'] === 405, 'qr_keys is POST only');
$r = call($eng, 'service', 'qr_keys', ['ids' => [$cA, $cB]]);
$keys = array_column($r['rows'] ?? [], 'key', 'id');
chk($r['_code'] === 200 && count($keys) === 2, 'the technician makes stickers for two customers');
chk(count(array_filter($keys, fn($k) => preg_match('/^[23456789ABCDEFGHJKMNPQRSTUVWXYZ]{10}$/', $k))) === 2 && $keys[$cA] !== $keys[$cB], 'each gets its own 10-letter code (no 0 / O / 1 / I / L)');
chk($one('SELECT qr_at FROM customers WHERE id=?', [$cA]) === $T && $one('SELECT qr_key FROM customers WHERE id=?', [$cA]) === $keys[$cA], 'the code and the day are kept with the customer');
chk(($r['company']['name'] ?? null) !== null, 'the company name and phone come along for the sticker');
$r = call($eng, 'service', 'qr_keys', ['ids' => [$cA]]);
chk(($r['rows'][0]['key'] ?? '') === $keys[$cA] && ($r['rows'][0]['was'] ?? '') === $T, 'a reprint gives the same code (the old sticker keeps working)');
chk(call($eng, 'service', 'qr_keys', ['ids' => [$cA], 'fresh' => 1])['_code'] === 403, 'a technician cannot make new codes');
$d = call($admin, 'service', 'dcr_list'); $row = array_values(array_filter($d['rows'] ?? [], fn($x) => (int)$x['id'] === $cA))[0] ?? [];
chk(($row['qr_at'] ?? '') === $T, 'Completed work shows that the customer has a sticker');

/* ---------- the page ---------- */
$resetHits();
$g = page('ZZZZZZZZZZ');
chk($g['code'] === 404 && str_contains($g['html'], 'This code is not active'), 'a wrong code: "not active"');
chk(page('ABC')['code'] === 404, 'a short code: "not active"');
$K = $keys[$cA]; $g = page(strtolower($K));
chk($g['code'] === 200 && str_contains($g['html'], 'Problem with your solar plant?'), 'the right code opens the page without signing in (small letters too)');
chk(stripos($g['head'], 'Content-Type: text/html') !== false && stripos($g['head'], "default-src 'none'") !== false && stripos($g['head'], 'X-Robots-Tag: noindex') !== false && stripos($g['head'], 'X-Frame-Options: DENY') !== false, 'a locked-down HTML page: no scripts, not framed, not indexed');
chk(str_contains($g['html'], 'Consumer no. ending 5521') && str_contains($g['html'], 'Qrpuram') && str_contains($g['html'], '3 kW') && str_contains($g['html'], 'ending 0071'), 'it shows the plant, the place and the last digits only');
chk(!str_contains($g['html'], 'Qrtest Meera') && !str_contains($g['html'], '1146700005521') && !str_contains($g['html'], '9400000071') && !str_contains($g['html'], 'Temple road'), 'no name, full consumer no., phone or address');
chk(substr_count($g['html'], 'type="radio" name="p"') === 6 && str_contains($g['html'], 'name="website"'), 'six problems to pick from, and the hidden robot box');

/* ---------- sending ---------- */
$n0 = (int)$one('SELECT COUNT(*) FROM tickets');
$p = page($K, ['msg' => 'Dim since Monday']);
chk($p['code'] === 200 && str_contains($p['html'], 'Please pick what is wrong') && str_contains($p['html'], 'Dim since Monday'), 'nothing picked: asked again, the text kept');
$p = page($K, ['p' => 'other']);
chk(str_contains($p['html'], 'Please tell us what is wrong'), 'Something else needs a few words');
$p = page($K, ['p' => 'low', 'phone' => '12345']);
chk(str_contains($p['html'], 'Please check the phone number'), 'a wrong phone number: asked again');
$p = page($K, ['p' => 'low', 'website' => 'http://spam.example']);
chk($p['code'] === 303 && (int)$one('SELECT COUNT(*) FROM tickets') === $n0, 'the robot box filled: looks sent, no ticket');
$p = page($K, ['p' => 'low', 'msg' => "Generation half of usual\nsince the rain", 'code' => 'F23', 'phone' => '+91 94000 00099'], $admin);
chk($p['code'] === 303 && preg_match('#Location: api\.php\?m=qr&k=' . $K . '&sent=1#i', $p['head']), 'sent: back to the page (a reload does not send twice)');
$t = $db->query("SELECT * FROM tickets WHERE customer_id=$cA ORDER BY id DESC LIMIT 1")->fetch();
chk($t && $t['source'] === 'QR sticker' && $t['category'] === 'Low generation' && $t['priority'] === 'Normal' && $t['status'] === 'Open', 'a ticket opens: QR sticker, Low generation, Normal, Open');
chk($t && $t['title'] === 'Generation is lower than usual' && str_contains($t['details'], "Generation half of usual\nsince the rain") && str_contains($t['details'], 'On the inverter screen: F23') && str_contains($t['details'], 'Call back on 9400000099') && $t['created_by'] === null, 'the title is what they picked; their words, the code and the call-back number in the details; made by nobody on the staff');
chk($t && $t['due_by'] !== '' && in_array($t['warranty'], ['in', 'out', 'unknown'], true), 'a deadline from the priority, and the warranty');
$lg = $db->query("SELECT * FROM ticket_log WHERE ticket_id={$t['id']} ORDER BY id")->fetchAll();
chk(count($lg) === 1 && $lg[0]['kind'] === 'create' && $lg[0]['user'] === 'Customer (QR sticker)' && $lg[0]['user_id'] === null && str_contains($lg[0]['text'], 'Generation is lower than usual'), 'the timeline says the customer logged it (not the staff member signed in on that phone)');
$UA = (int)$one("SELECT id FROM users WHERE username='boss'");
chk((int)$one("SELECT COUNT(*) FROM notifs WHERE user_id=? AND kind='svc_qr' AND service_id=?", [$UA, $t['id']]) === 1, 'the admin gets a bell line about it');
chk(call($admin, 'service', 'boot')['_code'] === 200, 'the admin signed in on the same phone is still signed in');
$g = page($K, null, null, '&sent=1');
chk(str_contains($g['html'], 'Thank you. We have your message') && str_contains($g['html'], $t['no']) && str_contains($g['html'], 'Your open complaint') && str_contains($g['html'], 'Add to this complaint'), 'then: thank you, the complaint number, how far it is, and a box to add to it');
chk(!str_contains($g['html'], 'type="radio"'), 'no second complaint while one is open');

/* ---------- while the ticket is open ---------- */
call($admin, 'service', 'save', ['id' => (int)$t['id'], 'assigned_to' => $UE, 'visit_date' => date('Y-m-d', strtotime('+2 days'))]);
call($admin, 'service', 'status', ['id' => (int)$t['id'], 'status' => 'Visit scheduled']);
$g = page($K);
chk(str_contains($g['html'], 'Our technician will visit you on ' . date('l, j M', strtotime('+2 days'))), 'the page says when the technician comes');
$p = page($K, ['msg' => '']);
chk(str_contains($p['html'], 'Please write your message'), 'an empty message: asked again');
$n1 = (int)$one('SELECT COUNT(*) FROM tickets');
$p = page($K, ['p' => 'nogen', 'msg' => 'Now it is completely off']);
chk($p['code'] === 303 && (int)$one('SELECT COUNT(*) FROM tickets') === $n1, 'a second message: no second ticket');
$nt = $db->query("SELECT * FROM ticket_log WHERE ticket_id={$t['id']} AND kind='note' ORDER BY id DESC LIMIT 1")->fetch();
chk($nt && $nt['user'] === 'Customer (QR sticker)' && str_contains($nt['text'], 'Now it is completely off'), 'it is added to the open ticket as the customer’s note');
chk((int)$one("SELECT COUNT(*) FROM notifs WHERE user_id=? AND kind='svc_qr' AND service_id=?", [$UE, $t['id']]) === 1, 'the technician who has the ticket gets a bell line too');
$e = call($admin, 'service', 'save', ['id' => (int)$t['id'], 'source' => 'QR sticker', 'priority' => 'High']);
chk($e['_code'] === 200 && $one('SELECT source FROM tickets WHERE id=?', [$t['id']]) === 'QR sticker', 'editing the ticket keeps "QR sticker" as where it came from');

/* ---------- limits ---------- */
$resetHits();
$sent = 0; for ($i = 0; $i < 6; $i++) { $q = page($K, ['msg' => "Note $i"]); if ($q['code'] === 303) $sent++; else $last = $q; }
chk($sent === 5 && ($last['code'] ?? 0) === 429 && str_contains($last['html'] ?? '', 'We already have your messages'), 'at most 5 messages a day from one sticker');
$resetHits();
$db->prepare('INSERT OR REPLACE INTO pub_hits(k,n,since) VALUES(?,?,?)')->execute(['qr:127.0.0.1', 60, time()]);
$db->prepare('INSERT OR REPLACE INTO pub_hits(k,n,since) VALUES(?,?,?)')->execute(['qr:::1', 60, time()]);
$g = page($K);
chk($g['code'] === 429 && str_contains($g['html'], 'Please try a little later'), 'at most 60 page loads an hour from one connection');
$resetHits();

/* ---------- after the ticket is closed; a new code ---------- */
$db->exec("UPDATE tickets SET status='Closed' WHERE id=" . (int)$t['id']);
$p = page($K, ['p' => 'clean']);
$t2 = $db->query("SELECT * FROM tickets WHERE customer_id=$cA ORDER BY id DESC LIMIT 1")->fetch();
chk($p['code'] === 303 && (int)$t2['id'] !== (int)$t['id'] && $t2['category'] === 'Cleaning request' && $t2['priority'] === 'Low' && $t2['title'] === 'The panels need cleaning', 'once closed, the next message opens a new ticket');
$db->exec("UPDATE tickets SET status='Closed' WHERE id=" . (int)$t2['id']);
page($K, ['p' => 'other', 'msg' => "Water leaking near the walkway\nafter the storm"]);
$t3 = $db->query("SELECT * FROM tickets WHERE customer_id=$cA ORDER BY id DESC LIMIT 1")->fetch();
chk($t3['category'] === 'Other' && $t3['title'] === 'Water leaking near the walkway', 'Something else: the first line of their words is the title');
$r = call($admin, 'service', 'qr_keys', ['ids' => [$cA], 'fresh' => 1]);
$K2 = $r['rows'][0]['key'] ?? '';
chk($r['_code'] === 200 && $K2 !== '' && $K2 !== $K, 'a manager makes a new code');
chk(page($K)['code'] === 404 && page($K2)['code'] === 200, 'the old sticker stops working, the new one works');
$resetHits();

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
