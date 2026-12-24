<?php
// Customer phone numbers: the third number and the OTP tick (customers.alt_phone2 / code_phone). Usage: php tests/cust_phones_test.php http://localhost:8094 <db path>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
require_once __DIR__ . '/_onboard.php';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/cpjar_' . $name . '_' . getmypid() . '.txt']; }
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

echo "Customer phone numbers and the OTP tick\n";
$admin = actor('admin'); $ba = actor('ba'); $ro = actor('ro'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
call($admin, 'admin', 'user_save', ['name' => 'CPBa', 'username' => 'cpba', 'role' => 'ba', 'active' => 1, 'can_claim' => 0, 'password' => $pw]);
chk(call($ba, 'auth', 'login', ['username' => 'cpba', 'password' => $pw])['_code'] === 200, 'ba signed in');

$cid = (int)(call($admin, 'customers', 'save', ['name' => 'Phones Person', 'phone' => '9111100001', 'alt_phone' => '9111100002'])['id'] ?? 0);
chk($cid > 0, 'customer created');
$get = fn($id = null) => call($admin, 'customers', 'get', null, '&id=' . ($id ?? $cid));
$ps = fn($data, $id = null, $who = null) => call($who ?? $admin, 'profile', 'page_save', ['customer_id' => $id ?? $cid, 'page' => 'contact', 'data' => $data]);
$tick = fn($slot, $id = null, $who = null) => call($who ?? $admin, 'profile', 'code_phone', ['customer_id' => $id ?? $cid, 'slot' => $slot]);

/* the tick */
$g = $get(); chk(array_key_exists('code_phone', $g) && (string)$g['code_phone'] === '' && (string)($g['alt_phone2'] ?? 'x') === '', 'a customer starts with no third number and no tick');
$r = $tick('alt_phone'); chk($r['_code'] === 200 && ($r['customer']['code_phone'] ?? '') === 'alt_phone', 'tick the alternate number');
$r = $tick('phone'); chk($r['_code'] === 200 && ($r['customer']['code_phone'] ?? '') === 'phone', 'ticking another number moves the tick');
$r = $tick(''); chk($r['_code'] === 200 && ($r['customer']['code_phone'] ?? 'x') === '', 'the tick can be removed');
$r = $tick('alt_phone2'); chk($r['_code'] === 400 && (string)$get()['code_phone'] === '', 'an empty number cannot be ticked');
chk($tick('email')['_code'] === 400, 'only a phone number can be ticked');
chk(call($admin, 'profile', 'code_phone', null, "&customer_id=$cid")['_code'] === 405, 'a tick needs POST');
chk($tick('phone', 99999999)['_code'] === 404, 'unknown customer 404');
chk($tick('phone', null, $ba)['_code'] === 404 && (string)$get()['code_phone'] === '', 'a Business Associate cannot tick someone else\'s customer');

/* the third number */
$r = $ps(['alt_phone2' => '9111100003']); chk($r['_code'] === 200 && ($r['customer']['alt_phone2'] ?? '') === '9111100003', 'third number saved from the page');
$r = $tick('alt_phone2'); chk(($r['customer']['code_phone'] ?? '') === 'alt_phone2', 'third number ticked');

/* the same number twice */
$r = $ps(['alt_phone' => '+91 91111 00001']);
chk($r['_code'] === 400 && strpos((string)($r['error'] ?? ''), 'twice') !== false && ($get()['alt_phone'] ?? '') === '9111100002', 'the same number twice is refused, whatever way it is typed');
$r = $ps(['alt_phone' => '9111100009', 'alt_phone2' => '9111100009']); chk($r['_code'] === 400, 'twice in one save is refused too');
$dup = (int)(call($admin, 'customers', 'save', ['name' => 'Old Twice', 'phone' => '9111100021', 'alt_phone' => '9111100021'])['id'] ?? 0);
chk($ps(['landmark' => 'Temple'], $dup)['_code'] === 200, 'a customer already holding a number twice can still save other details');
chk($ps(['alt_phone2' => '9111100022'], $dup)['_code'] === 200, '... and add a different number');

/* the tick belongs to the number */
$r = $ps(['phone' => '9111100003', 'alt_phone2' => '9111100001']); chk($r['_code'] === 200 && ($r['customer']['code_phone'] ?? '') === 'phone', 'numbers swapped: the tick follows its number');
$r = $ps(['phone' => '9111100033']); chk(($r['customer']['code_phone'] ?? '') === 'phone', 'the ticked number corrected: still ticked');
$r = $ps(['email' => 'someone@example.com']); chk(($r['customer']['code_phone'] ?? '') === 'phone', 'saving other details keeps the tick');
$tick('alt_phone2'); $r = $ps(['alt_phone2' => '']); chk($r['_code'] === 200 && ($r['customer']['code_phone'] ?? 'x') === '', 'the ticked number deleted: the tick goes');

/* the general customer save neither blanks nor keeps a dead tick */
$ps(['alt_phone2' => '9111100003']); $tick('alt_phone2');
call($admin, 'customers', 'save', ['id' => $cid, 'name' => 'Phones Person', 'phone' => '9111100033', 'alt_phone' => '9111100002']);
$g = $get(); chk(($g['alt_phone2'] ?? '') === '9111100003' && ($g['code_phone'] ?? '') === 'alt_phone2', 'a customer save without the new fields keeps them');
$tick('alt_phone'); call($admin, 'customers', 'save', ['id' => $cid, 'name' => 'Phones Person', 'phone' => '9111100033', 'alt_phone' => '']);
chk((string)$get()['code_phone'] === '', 'a customer save that empties the ticked number removes the tick');

/* search and the "already in the CRM" check find the third number */
$f = call($admin, 'find', 'go', null, '&q=9111100003');
chk(in_array($cid, array_map('intval', array_column($f['customers'] ?? [], 'id')), true), 'search finds the third number');
$s = call($admin, 'customers', 'same', ['phone' => '91111 00003']);
chk(in_array('Phones Person', array_column($s['rows'] ?? [], 'name'), true), 'the duplicate check finds the third number');
$l = (int)(call($admin, 'leads', 'save', ['name' => 'Same Number Lead', 'phone' => '9111100003', 'lead_type' => 'office', 'source' => 'Walk-in'])['id'] ?? 0);
$row = current(array_filter(call($admin, 'leads', 'list'), fn($x) => is_array($x) && (int)($x['id'] ?? 0) === $l)) ?: [];
chk(($row['dup']['name'] ?? '') === 'Phones Person', 'a lead with that number is marked Duplicate');

/* the audit log shows what changed */
$pdo = new PDO('sqlite:' . ($argv[2] ?? '')); $tick('phone');
$chg = (string)$pdo->query("SELECT chg FROM audit_log WHERE entity='customers' AND entity_id=$cid AND a='code_phone' ORDER BY id DESC LIMIT 1")->fetchColumn();
chk(strpos($chg, '"code_phone"') !== false && strpos($chg, '"phone"') !== false, 'the audit log has the change with its values');

/* read-only access (accounts): sees the tick, cannot change it */
call($admin, 'admin', 'user_save', ['name' => 'CPAcc', 'username' => 'cpacc', 'role' => 'accounts', 'active' => 1, 'can_claim' => 0, 'password' => $pw]);
chk(call($ro, 'auth', 'login', ['username' => 'cpacc', 'password' => $pw])['_code'] === 200, 'accounts signed in');
chk((call($ro, 'customers', 'get', null, "&id=$cid")['code_phone'] ?? '') === 'phone', 'read-only access sees the tick');
chk($tick('', null, $ro)['_code'] === 403 && (string)$get()['code_phone'] === 'phone', 'read-only access cannot change it');

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
