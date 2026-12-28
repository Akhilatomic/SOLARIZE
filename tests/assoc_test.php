<?php
// Business Associates page (api/associates.php): a website sign-up is converted from Leads, others are added by hand, who sees what,
// back to Leads, delete and restore. Usage: php tests/assoc_test.php http://localhost:8094 <path to data/crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/asjar_' . $name . '_' . getmypid() . '.txt']; }
function call($who, $m, $a, $body = null, $qs = '', $h = ['X-Solarize: 1'], $raw = null) {
  global $base;
  $ch = curl_init("$base/api.php?m=$m&a=$a$qs");
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $who['jar'], CURLOPT_COOKIEFILE => $who['jar']]);
  if ($body !== null || $raw !== null) { curl_setopt($ch, CURLOPT_POST, true); $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, $raw ?? json_encode($body)); }
  curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
  $txt = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  $j = json_decode((string)$txt, true); if (!is_array($j)) $j = ['_text' => $txt];
  $j['_code'] = $code; return $j;
}
echo "Business Associates page\n";
$admin = actor('admin'); $s1 = actor('s1'); $s2 = actor('s2'); $ba = actor('ba'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$db = new PDO('sqlite:' . $argv[2]); $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC); $db->exec('PRAGMA busy_timeout=5000');
$u = []; foreach ([['asone', 'sales', $s1], ['astwo', 'sales', $s2], ['asba', 'ba', $ba]] as [$n, $role, $who]) {
  $u[$n] = (int)(call($admin, 'admin', 'user_save', ['name' => "User $n", 'username' => $n, 'role' => $role, 'active' => 1, 'can_claim' => $role === 'ba' ? 0 : 1, 'password' => $pw])['id'] ?? 0); call($who, 'auth', 'login', ['username' => $n, 'password' => $pw]); }
$lead = fn($id) => $db->query('SELECT * FROM leads WHERE id=' . (int)$id)->fetch();
$inLeads = fn($who, $id) => in_array((int)$id, array_map(fn($x) => (int)($x['id'] ?? 0), array_filter(call($who, 'leads', 'list'), 'is_array')), true);
$find = function ($who, $name) { foreach (call($who, 'associates', 'list')['rows'] ?? [] as $x) if ($x['name'] === $name) return $x; return null; };

/* the website sign-up */
$old = $db->query("SELECT v FROM settings WHERE k='web_cfg'")->fetchColumn();
$key = call($admin, 'web', 'newkey', [])['key'] ?? '';
$web = function ($p) use ($key) { $raw = json_encode($p); $t = (string)time(); return call(actor('site'), 'web', 'lead', null, '', ["X-Jasper-Time: $t", 'X-Jasper-Sign: ' . hash_hmac('sha256', "$t.$raw", $key)], $raw); };
$p = ['id' => 'w-assoc-test-0001', 'kind' => 'associate', 'form' => 'Jasper Solar Associates', 'name' => 'Asha Signup', 'phone' => '9000077701', 'place' => '695541', 'details' => [['District', 'Kollam'], ['Profession', 'Electrician']]];
$l1 = (int)($web($p)['lead_id'] ?? 0); $l0 = (int)($web(['id' => 'w-assoc-test-0002', 'kind' => 'lead', 'form' => 'Homes', 'name' => 'Home Owner', 'phone' => '9000077702'])['lead_id'] ?? 0);
chk($l1 && $lead($l1)['web_kind'] === 'associate' && $lead($l0)['web_kind'] === '', 'an associate sign-up is marked, a home enquiry is not');
chk($inLeads($admin, $l1), 'it arrives on the Leads page');
$f = ['lead_id' => $l1, 'name' => 'Asha Signup', 'phone' => '9000077701', 'district' => 'Kollam', 'place' => '695541', 'profession' => 'Electrician', 'status' => 'New'];
chk(call($s1, 'associates', 'save', $f)['_code'] === 403 && !(int)$lead($l1)['assoc_id'], 'an unclaimed lead cannot be converted by staff before claiming it');
call($s1, 'leads', 'claim', ['id' => $l1]);
chk(call($s2, 'associates', 'save', $f)['_code'] >= 403, "nor by a colleague once it is someone's");
chk(call($s1, 'associates', 'save', ['name' => ''] + $f)['_code'] === 400 && call($s1, 'associates', 'save', ['phone' => '123'] + $f)['_code'] === 400 && call($s1, 'associates', 'save', ['email' => 'x'] + $f)['_code'] === 400, 'no name, a short number or a wrong email is refused');
$r = call($s1, 'associates', 'save', $f); $a1 = (int)($r['id'] ?? 0); $l = $lead($l1);
chk($r['_code'] === 200 && (int)$l['assoc_id'] === $a1 && (int)$l['notify'] === 0 && $l['notes'] !== '', 'its holder converts it; the lead and its enquiry are kept');
chk(!$inLeads($s1, $l1) && !$inLeads($admin, $l1), 'it left the Leads page');
chk(call($s1, 'associates', 'save', $f)['_code'] === 409, 'it cannot be converted twice');
$x = $find($s1, 'Asha Signup'); chk($x && $x['district'] === 'Kollam' && str_contains((string)$x['enquiry'], 'Electrician') && (int)$x['owner_id'] === $u['asone'], 'on the page with its details and enquiry');
chk($find($admin, 'Asha Signup') !== null && $find($s2, 'Asha Signup') === null, 'seen by the admin and its handler, not by others');
chk(call($ba, 'associates', 'list')['_code'] === 403 && call($ba, 'associates', 'save', ['name' => 'X', 'phone' => '9000077799'])['_code'] === 403, 'a Business Associate login has no access');
chk(($web($p)['dup'] ?? 0) === 1, 'the website sending it again makes no second lead');

/* the lead rests: no claim clock, no dashboard count, no search result */
$db->exec("UPDATE leads SET claimed_at='2020-01-01 00:00:00', appt='2026-01-01' WHERE id=$l1"); $db->exec("INSERT OR REPLACE INTO settings(k,v) VALUES('hk_last','0')"); call($s1, 'leads', 'list');
chk((int)$lead($l1)['assigned_to'] === $u['asone'], 'its claim does not run out');
$dash = fn() => call($admin, 'dashboard', ''); $d1 = $dash(); $db->exec("UPDATE leads SET assoc_id=0 WHERE id=$l1"); $d2 = $dash(); $db->exec("UPDATE leads SET assoc_id=$a1, appt='' WHERE id=$l1");
chk((int)$d2['leads_total'] === (int)$d1['leads_total'] + 1, 'the dashboard does not count it as an active lead');

/* edit, login, by hand */
chk(call($s1, 'associates', 'save', ['id' => $a1, 'status' => 'Active', 'user_id' => $u['asba']])['_code'] === 200 && ($x = $find($s1, 'Asha Signup')) && $x['status'] === 'Active' && $x['phone'] === '9000077701' && !(int)$x['user_id'], 'its handler changes the status; the rest stays; only the admin links a login');
chk((int)($find($admin, 'User asba')['id'] ?? -1) === 0, 'an existing Business Associate login is listed for the admin');
call($admin, 'associates', 'save', ['id' => $a1, 'user_id' => $u['asba']]); $db->exec("INSERT INTO customers(name,phone,owner_id) VALUES('By Asha','9000077703'," . $u['asba'] . ')');
$x = $find($admin, 'Asha Signup'); chk((int)$x['user_id'] === $u['asba'] && (int)$x['n_cust'] === 1 && $find($admin, 'User asba') === null, 'linked to the login: one row, with the customers they brought');
$r = call($s2, 'associates', 'save', ['name' => 'By Hand', 'phone' => '+91 90000 77701']); chk($r['_code'] === 409 && !str_contains($r['error'], 'Asha'), 'the same mobile number is refused, without telling staff whose it is');
$a2 = (int)(call($s2, 'associates', 'save', ['name' => 'By Hand', 'phone' => '9000077704'])['id'] ?? 0); chk($a2 && $find($s2, 'By Hand')['status'] === 'New', 'one can be added by hand');
chk(call($s1, 'associates', 'delete', ['id' => $a2])['_code'] === 404 && call($s2, 'associates', 'back', ['id' => $a2])['_code'] === 400, "not deleted by a colleague; no way back to Leads without a lead");

/* back, delete, restore */
chk(call($s1, 'associates', 'back', ['id' => $a1])['_code'] === 200 && $inLeads($s1, $l1) && $lead($l1)['status'] === 'Contacted' && $find($s1, 'Asha Signup') === null, 'moved back to Leads');
$a3 = (int)call($s1, 'associates', 'save', $f)['id']; call($s1, 'associates', 'delete', ['id' => $a3]);
chk($lead($l1)['status'] === 'Lost' && !(int)$lead($l1)['assoc_id'] && $find($s1, 'Asha Signup') === null, 'deleted: the enquiry goes to Lost leads');
$t = (int)$db->query("SELECT id FROM trash WHERE kind='Business associate' ORDER BY id DESC LIMIT 1")->fetchColumn(); call($admin, 'trash', 'restore', ['id' => $t]);
chk($find($s1, 'Asha Signup') !== null && (int)$lead($l1)['assoc_id'] === $a3 && !$inLeads($s1, $l1), 'restored from the Recycle bin: back on the page and off Leads');
if ($old !== false) $db->prepare("INSERT OR REPLACE INTO settings(k,v) VALUES('web_cfg',?)")->execute([$old]);
echo "\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
