<?php
// Website leads (api/web.php): the jasper.solar forms' lead.php sends each lead here, signed with the website key.
// The admin-only key card, the public intake (signature, time stamp, size), a lead as New / Website with its notes and bell,
// a retry of the same website id is not a second lead, a duplicate number is flagged, Refer & Earn leads go to an admin
// (other staff never see them) with the referrer linked, and a new key stops the old one.
// Usage: php tests/web_lead_api_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$dbPath = $argv[2] ?? '';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/webjar_' . $name . '_' . getmypid() . '.txt']; }
function call($who, $m, $a, $body = null, $qs = '', $hdr = true) {
  global $base;
  $ch = curl_init("$base/api.php?m=$m&a=$a$qs"); $h = $hdr ? ['X-Solarize: 1'] : [];
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $who['jar'], CURLOPT_COOKIEFILE => $who['jar']]);
  if ($body !== null) { curl_setopt($ch, CURLOPT_POST, true); $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
  curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
  $txt = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  $j = json_decode((string)$txt, true); if (!is_array($j)) $j = ['_text' => $txt];
  $j['_code'] = $code; return $j;
}
/* what the website's lead.php sends: no cookie, no X-Solarize header, the body signed with the key */
function web_post($body, $key, $t = null, $raw = null) {
  global $base;
  $raw = $raw ?? json_encode($body, JSON_UNESCAPED_UNICODE); $t = (string)($t ?? time());
  $ch = curl_init("$base/api.php?m=web&a=lead");
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => $raw,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json', "X-Jasper-Time: $t", 'X-Jasper-Sign: ' . ($key === null ? '' : hash_hmac('sha256', "$t.$raw", $key))]]);
  $txt = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  $j = json_decode((string)$txt, true); if (!is_array($j)) $j = ['_text' => $txt];
  $j['_code'] = $code; return $j;
}
echo "Website leads\n";
call(actor('warm'), 'auth', 'status');
if ($dbPath === '' || !is_file($dbPath)) { echo "  FAIL needs the sqlite path\n"; exit(1); }
$admin = actor('admin'); $sal = actor('sal'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$sid = (int)(call($admin, 'admin', 'user_save', ['name' => 'Sajan Web', 'username' => 'websal', 'role' => 'sales', 'active' => 1, 'password' => $pw])['id'] ?? 0);
chk($sid && call($sal, 'auth', 'login', ['username' => 'websal', 'password' => $pw])['_code'] === 200, 'a salesperson signed in');
$db = new PDO('sqlite:' . $dbPath); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC); $db->exec('PRAGMA busy_timeout=5000');
$one = fn($sql, $a = []) => (function ($s) use ($a) { $s->execute($a); return $s->fetchColumn(); })($db->prepare($sql));
$lead = fn($wid) => (function ($s) use ($wid) { $s->execute([$wid]); return $s->fetch() ?: []; })($db->prepare('SELECT * FROM leads WHERE web_id=?'));
$aid = (int)$one("SELECT id FROM users WHERE username='boss'");
$db->exec("UPDATE users SET can_claim=1 WHERE id=$sid"); /* "Can see & claim leads": the staff who see the unclaimed pool */

/* schema */
chk(in_array('web_id', array_column($db->query('PRAGMA table_info(leads)')->fetchAll(), 'name')), 'leads.web_id exists');
chk((bool)$one("SELECT 1 FROM sqlite_master WHERE type='index' AND name='lead_web_id'"), 'a unique index on leads.web_id');
$db->exec("DELETE FROM settings WHERE k IN ('web_cfg','web_state')");

/* the key card: admin only, new key by POST */
chk(call($sal, 'web', 'config')['_code'] === 403 && call($sal, 'web', 'newkey', [])['_code'] === 403, 'a salesperson cannot see or change the key');
chk(call($admin, 'web', 'newkey')['_code'] === 405, 'a new key needs a POST');
chk((call($admin, 'web', 'config')['key'] ?? 'x') === '', 'no key at first');
$p = ['id' => 'w-20261216-1015-aa11', 'kind' => 'lead', 'form' => 'Homes page – Book a FREE Consultation', 'name' => 'Ravi Kumar', 'phone' => '+91 98470 12345', 'place' => '695541',
  'kw' => '3.3 kW', 'details' => [['Monthly bill', '₹2,500 – ₹4,000'], ['Segment', 'Homes'], ['Empty', '']], 'page' => 'https://www.jasper.solar/homes.html?gclid=abc', 'ad' => 'gclid=abc', 'received' => '16 Dec 2026, 10:15'];
$r = web_post($p, 'anything');
chk($r['_code'] === 503 && !$lead($p['id']), 'without a key the website is told it is not set up, and nothing is saved');
$k = call($admin, 'web', 'newkey', []); $key = (string)($k['key'] ?? '');
chk(preg_match('/^[0-9a-f]{64}$/', $key) === 1 && (call($admin, 'web', 'config')['key'] ?? '') === $key, 'the admin makes a 64-character key and sees it on the card');
chk(strpos((string)$one("SELECT v FROM settings WHERE k='web_cfg'"), $key) === false, 'the key is stored encrypted');
chk(strpos(json_encode(call($sal, 'settings', 'get')), $key) === false, 'the key is not in the settings anyone can read');

/* the public intake refuses what is not signed with the key */
chk(web_post($p, null)['_code'] === 401, 'no signature: refused');
chk(web_post($p, 'wrong-key')['_code'] === 401, 'a wrong key: refused');
chk(web_post($p, $key, time() - 3600)['_code'] === 401, 'a signature from an hour ago: refused');
chk(web_post($p, $key, null, json_encode($p) . str_repeat(' ', 40000))['_code'] === 413, 'a body over 32 KB: refused');
chk(!$lead($p['id']), 'none of those made a lead');
$c = call($admin, 'web', 'config'); chk(($c['last_error'] ?? '') !== '' && (int)$c['total'] === 0, 'the card shows the last refusal');
$ch = curl_init("$base/api.php?m=web&a=lead"); curl_setopt($ch, CURLOPT_RETURNTRANSFER, true); curl_exec($ch);
chk(curl_getinfo($ch, CURLINFO_HTTP_CODE) === 405, 'a GET is refused');

/* a lead */
$r = web_post($p, $key); $L = $lead($p['id']);
chk($r['_code'] === 200 && !empty($r['ok']) && (int)($r['lead_id'] ?? 0) === (int)($L['id'] ?? -1), 'a signed lead is saved and its id returned');
chk(($L['name'] ?? '') === 'Ravi Kumar' && $L['phone'] === '9847012345' && $L['city'] === '695541' && $L['location'] === '695541' && (float)$L['kw'] === 3.3, 'name, phone (10 digits), place and the calculator kW');
chk($L['source'] === 'Website' && $L['status'] === 'New' && $L['added_by'] === 'Website' && (int)$L['notify'] === 1 && $L['lead_type'] === 'office' && $L['assigned_to'] === null, 'New, source Website, bell on, Office lead, unclaimed');
chk(strpos($L['notes'], 'Website form: Homes page – Book a FREE Consultation') === 0 && strpos($L['notes'], 'Monthly bill: ₹2,500 – ₹4,000') !== false && strpos($L['notes'], 'Page: https://www.jasper.solar/homes.html?gclid=abc') !== false
  && strpos($L['notes'], 'Ad click: gclid=abc') !== false && strpos($L['notes'], 'Empty') === false, 'the notes carry the form, each answer, the page and the ad click, and skip empty answers');
chk((bool)$one("SELECT 1 FROM audit_log WHERE user='Website' AND entity='leads' AND entity_id=?", [$L['id']]), 'an audit line from Website');
chk(strpos(json_encode(call($sal, 'leads', 'list')), 'Ravi Kumar') !== false, 'staff who can claim leads see it in the unclaimed pool');
$r2 = web_post($p, $key);
chk($r2['_code'] === 200 && !empty($r2['dup']) && (int)$r2['lead_id'] === (int)$L['id'] && (int)$one('SELECT COUNT(*) FROM leads WHERE web_id=?', [$p['id']]) === 1, 'the same website id again is answered with the same lead, not a second one');
$c = call($admin, 'web', 'config'); chk((int)$c['total'] === 1 && (int)$c['last_id'] === (int)$L['id'] && (int)$c['last_at'] > 0 && ($c['last_error'] ?? '') === '', 'the card shows the last lead and the count');

/* checks on what comes in */
chk(web_post(['id' => 'w-bad'] + $p, $key)['_code'] === 400, 'a malformed website id is refused');
chk(web_post(['id' => 'w-20261216-1016-bb22', 'name' => '', 'phone' => ''] + $p, $key)['_code'] === 400, 'no name and no phone is refused');
$q = ['id' => 'w-20261216-1017-cc33', 'name' => 'Ravi K', 'phone' => '9847012345', 'form' => 'Get Free Quote popup', 'kw' => ''] + $p;
$r = web_post($q, $key); $L2 = $lead($q['id']);
chk($r['_code'] === 200 && strpos($L2['notes'], "Possible duplicate of lead #{$L['id']}") === 0 && $L2['kw'] === null, 'the same number again: flagged as a possible duplicate (and no kW when none was sent)');

/* Refer & Earn: an admin's lead, the referrer linked */
$f = ['id' => 'w-20261216-1018-dd44', 'kind' => 'referral', 'form' => 'Refer & Earn page', 'name' => 'Friend Fathima', 'phone' => '9995011122', 'place' => 'Kattakada',
  'referrer' => ['name' => 'Suresh Referrer', 'phone' => '9446033344'], 'details' => [['Consent', 'Yes']], 'page' => 'https://www.jasper.solar/refer.html'];
$r = web_post($f, $key); $L3 = $lead($f['id']);
chk($r['_code'] === 200 && (int)$L3['assigned_to'] === $aid && $L3['claimed_at'] !== null, 'a Refer & Earn lead goes to an admin at once');
$rf = (int)$L3['referrer_id']; $rrow = $rf ? $db->query("SELECT * FROM referrers WHERE id=$rf")->fetch() : [];
chk($rf && ($rrow['name'] ?? '') === 'Suresh Referrer' && $rrow['phone_key'] === '9446033344', 'the person who referred is the lead\'s referrer');
chk(strpos($L3['notes'], 'Referred by: Suresh Referrer 9446033344') !== false, 'and is named in the notes');
$list = json_encode(call($sal, 'leads', 'list'));
chk(strpos($list, 'Friend Fathima') === false && strpos($list, 'Ravi Kumar') !== false, 'staff who can claim leads still do not see the Refer & Earn lead');
chk(strpos(json_encode(call($admin, 'leads', 'list')), 'Friend Fathima') !== false, 'the admin does');
/* the admins' alert: the lead skips the dashboard's unclaimed card, so each admin gets a bell line (desktop and phone alert too) that opens it */
$an = $db->query("SELECT * FROM notifs WHERE kind='assign' AND lead_id={$L3['id']}")->fetchAll();
chk(count($an) === 1 && (int)$an[0]['user_id'] === $aid && $an[0]['kind'] === 'assign' && $an[0]['from_id'] === null, 'the admin gets one "lead for you" alert for it, from the CRM');
chk(strpos($an[0]['text'] ?? '', 'Refer & Earn lead: Friend Fathima · Kattakada') === 0 && strpos($an[0]['text'], 'referred by Suresh Referrer 9446033344') !== false, 'the alert says it is a Refer & Earn lead, where, and who referred');
$bell = call($admin, 'disc', 'notifs')['rows'] ?? [];
chk((bool)array_filter($bell, fn($n) => (int)$n['lead_id'] === (int)$L3['id'] && $n['kind'] === 'assign' && $n['customer_name'] === 'Friend Fathima'), 'it is in the admin\'s bell, named by the lead');
chk(!array_filter(call($sal, 'disc', 'notifs')['rows'] ?? [], fn($n) => (int)$n['lead_id'] === (int)$L3['id'] && $n['kind'] === 'assign'), 'the salesperson gets no alert for it');
chk(!(int)$one('SELECT COUNT(*) FROM notifs WHERE kind=\'assign\' AND lead_id IN (?,?)', [$L['id'], $L2['id']]), 'ordinary website leads send no such alert (they are on the dashboard card)');
web_post($f, $key); chk((int)$one('SELECT COUNT(*) FROM notifs WHERE kind=\'assign\' AND lead_id=?', [$L3['id']]) === 1, 'a resend of the same Refer & Earn lead does not alert again');
$a2 = (int)(call($admin, 'admin', 'user_save', ['name' => 'Second Admin', 'username' => 'webadm2', 'role' => 'admin', 'active' => 1, 'password' => $pw])['id'] ?? 0);
$o2 = (int)(call($admin, 'admin', 'user_save', ['name' => 'Gone Admin', 'username' => 'webadm3', 'role' => 'admin', 'active' => 0, 'password' => $pw])['id'] ?? 0);
$db->exec("UPDATE users SET active=0 WHERE id=$o2"); /* a new user is saved active; switched off as an edit would */
$k2 = ['id' => 'w-20261216-1022-hh88', 'name' => 'Friend Four', 'phone' => '9995011155', 'place' => '', 'referrer' => []] + $f;
web_post($k2, $key); $L5 = $lead($k2['id']);
$to = array_map('intval', array_column($db->query("SELECT user_id FROM notifs WHERE kind='assign' AND lead_id={$L5['id']} ORDER BY user_id")->fetchAll(), 'user_id'));
chk($a2 && $o2 && $to === [$aid, $a2], 'with two admins both are alerted; an inactive admin is not');
chk($one("SELECT text FROM notifs WHERE kind='assign' AND lead_id=? LIMIT 1", [$L5['id']]) === 'Refer & Earn lead: Friend Four', 'no place and no referrer: just the name');
$g = ['id' => 'w-20261216-1019-ee55', 'name' => 'Friend Two', 'phone' => '9995011133', 'referrer' => ['name' => 'Suresh R', 'phone' => '+91 94460 33344']] + $f;
web_post($g, $key);
chk((int)$lead($g['id'])['referrer_id'] === $rf && (int)$one("SELECT COUNT(*) FROM referrers WHERE phone_key='9446033344'") === 1, 'the same referrer again is the same person, not a second one');
$h2 = ['id' => 'w-20261216-1021-gg77', 'name' => 'Friend Three', 'phone' => '9995011144', 'referrer' => ['name' => 'Plus Ninetyone', 'phone' => '+91 94460 55566']] + $f;
web_post($h2, $key); $L4 = $lead($h2['id']);
chk($one("SELECT phone FROM referrers WHERE phone_key='9446055566'") === '9446055566' && strpos($L4['notes'], 'Referred by: Plus Ninetyone 9446055566') !== false, 'a referrer phone typed as +91 98… is kept as 10 digits, like the lead\'s own');

/* a new key stops the old one */
call($admin, 'web', 'newkey', []); $key2 = (string)(call($admin, 'web', 'config')['key'] ?? '');
$h = ['id' => 'w-20261216-1020-ff66'] + $p;
chk($key2 !== $key && web_post($h, $key)['_code'] === 401 && web_post($h, $key2)['_code'] === 200, 'after a new key the old one is refused and the new one works');

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
