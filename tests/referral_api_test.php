<?php
// Referral tracking (api/referral.php): schema, the pure rules, a referrer person (dedupe by phone), a customer as referrer, self-referral,
// "Referred by" on a lead (kept by a stale save) → convert copies it and starts a Pending reward (kW × rate) with one ref_new alert
// per admin, the amount follows the kW, approve (typed amount) / pay (reference unless Cash) / reject / reopen / undo, removal rules,
// amounts only with Finance, Business Associate scope, the rate, referrer delete, customer delete / revert → Recycle bin → restore.
// Usage: php tests/referral_api_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$dbPath = $argv[2] ?? '';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/refjar_' . $name . '_' . getmypid() . '.txt']; }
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
require __DIR__ . '/_onboard.php';
echo "Referral tracking\n";
/* the pure rules, PHP side: the same cases as tests/referral.test.js (assets/app65.js) */
require __DIR__ . '/../api/referral.php';
$cases = json_decode(file_get_contents(__DIR__ . '/referral_cases.json'), true);
$bad = array_filter($cases['phone_key'], fn($c) => ref_phone_key($c[0]) !== $c[1]);
chk(count($cases['phone_key']) >= 8 && !$bad, 'ref_phone_key matches every shared case' . ($bad ? ': ' . json_encode(array_values($bad)) : ''));
$bad = array_filter($cases['amount'], fn($c) => ref_amount($c[0], $c[1]) != $c[2]);
chk(count($cases['amount']) >= 8 && !$bad, 'ref_amount (kW × rate, whole rupees) matches every shared case' . ($bad ? ': ' . json_encode(array_values($bad)) : ''));
$bad = array_filter($cases['moves'], fn($c) => ref_can_move($c[0], $c[1]) !== $c[2]);
chk(count($cases['moves']) >= 12 && !$bad, 'ref_can_move matches every shared case' . ($bad ? ': ' . json_encode(array_values($bad)) : ''));
$bad = array_filter($cases['totals'], fn($c) => array_map('floatval', ref_totals($c[0])) != array_map('floatval', $c[1]));
chk(count($cases['totals']) >= 4 && !$bad, 'ref_totals matches every shared case' . ($bad ? ': ' . json_encode(array_values($bad)) : ''));

call(actor('warm'), 'auth', 'status');
if ($dbPath === '' || !is_file($dbPath)) { echo "  FAIL needs the sqlite path\n"; exit(1); }
date_default_timezone_set('Asia/Kolkata');
$today = date('Y-m-d'); $tomorrow = date('Y-m-d', strtotime('+1 day'));
$admin = actor('admin'); $am = actor('am'); $sal = actor('sal'); $acc = actor('acc'); $ba = actor('ba'); $ba2 = actor('ba2'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$mk = fn($n, $u, $role) => (int)(call($admin, 'admin', 'user_save', ['name' => $n, 'username' => $u, 'role' => $role, 'active' => 1, 'password' => $pw])['id'] ?? 0);
$amid = $mk('Rema Manager', 'refam', 'assistant_manager'); $sid = $mk('Sajan Sales', 'refsal', 'sales'); $acid = $mk('Anu Accounts', 'refacc', 'accounts'); $bid = $mk('Biju Partner', 'refba', 'ba'); $bid2 = $mk('Binu Partner', 'refba2', 'ba');
$ok = true; foreach ([[$am, 'refam'], [$sal, 'refsal'], [$acc, 'refacc'], [$ba, 'refba'], [$ba2, 'refba2']] as [$who, $u]) $ok = $ok && call($who, 'auth', 'login', ['username' => $u, 'password' => $pw])['_code'] === 200;
chk($ok && $amid && $sid && $acid && $bid && $bid2, 'assistant manager, sales, accounts and two Business Associates signed in');
$db = new PDO('sqlite:' . $dbPath); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC); $db->exec('PRAGMA busy_timeout=5000');
$one = fn($sql) => $db->query($sql)->fetchColumn();
$rowOf = fn($sql) => $db->query($sql)->fetch() ?: [];
$cols = fn($t) => array_column($db->query("PRAGMA table_info($t)")->fetchAll(), 'name');
$aid = (int)$one("SELECT id FROM users WHERE username='boss'");
$admins = (int)$one("SELECT COUNT(*) FROM users WHERE role='admin' AND active=1 AND COALESCE(deleted,0)=0");

/* schema */
chk((int)$one('PRAGMA user_version') >= 87, 'schema is v87');
chk(!array_diff(['name', 'phone', 'phone_key', 'customer_id', 'pay_to', 'note', 'created_by', 'created', 'updated'], $cols('referrers'))
  && !array_diff(['customer_id', 'referrer_id', 'kw', 'rate', 'amount', 'auto', 'status', 'approved_by', 'approved_at', 'paid_on', 'mode', 'ref_no', 'note', 'reject_reason', 'paid_by'], $cols('referral_rewards')), 'referrers and referral_rewards have every column');
chk(in_array('referrer_id', $cols('leads')) && in_array('referrer_id', $cols('customers')) && in_array('ref_id', $cols('notifs')), 'leads.referrer_id, customers.referrer_id and notifs.ref_id exist');
$ix = $db->query("SELECT name FROM sqlite_master WHERE type='index'")->fetchAll(PDO::FETCH_COLUMN);
chk(!array_diff(['refr_phone', 'refr_cust', 'rrw_cust', 'rrw_ref', 'rrw_status', 'lead_referrer', 'cust_referrer', 'notif_ref'], $ix), 'indexes on every link and filter column');
$db->exec('PRAGMA user_version=86'); call($admin, 'referral', 'boot');
chk((int)$one('PRAGMA user_version') >= 87 && count(array_keys($cols('leads'), 'referrer_id')) === 1 && count(array_keys($cols('notifs'), 'ref_id')) === 1, 'the v87 upgrade runs again without harm');
$db->exec('DELETE FROM referral_rewards'); $db->exec('DELETE FROM referrers'); $db->exec('UPDATE leads SET referrer_id=NULL'); $db->exec('UPDATE customers SET referrer_id=NULL');
$db->exec("DELETE FROM notifs WHERE kind='ref_new'"); $db->exec("DELETE FROM settings WHERE k='ref_rate_per_kw'");

/* GET / POST */
chk(call($sal, 'referral', 'set', null, '&lead_id=1&referrer_id=1')['_code'] === 405 && call($sal, 'referral', 'referrer_save', null, '&name=x')['_code'] === 405 && call($admin, 'referral', 'approve', null, '&id=1')['_code'] === 405
  && call($admin, 'referral', 'pay', null, '&id=1')['_code'] === 405 && call($admin, 'referral', 'rate_save', null, '&rate=5')['_code'] === 405 && call($admin, 'referral', 'referrer_delete', null, '&id=1')['_code'] === 405, 'writes by GET are refused (set, referrer_save, approve, pay, rate_save, referrer_delete)');
chk(call($sal, 'referral', 'referrer_save', ['name' => 'No Header'], '', false)['_code'] === 403 && !$one("SELECT 1 FROM referrers WHERE name='No Header'"), 'a POST without the X-Solarize header is blocked');
chk(call($sal, 'referral', 'list')['_code'] === 200 && call($sal, 'referral', 'rewards')['_code'] === 200 && call($sal, 'referral', 'find', null, '&q=zz')['_code'] === 200 && call($sal, 'referral', 'boot')['_code'] === 200, 'the read actions answer a GET');
chk(call($sal, 'referral', 'nonsense', [])['_code'] === 404, 'an unknown action is 404');

/* a referrer person: name needed, phone optional but whole, one row per phone */
chk(call($sal, 'referral', 'referrer_save', ['name' => '', 'phone' => '9847011122'])['_code'] === 400 && call($sal, 'referral', 'referrer_save', ['name' => 'Short Phone', 'phone' => '98470'])['_code'] === 400, 'a person needs a name; a phone needs all 10 digits');
$r = call($sal, 'referral', 'referrer_save', ['name' => 'Ravi Electrician', 'phone' => '98470 11122', 'pay_to' => 'ravi@upi', 'note' => 'Wiring contractor']); $p1 = (int)($r['id'] ?? 0);
chk($r['_code'] === 200 && $p1 && $r['referrer']['name'] === 'Ravi Electrician' && $r['referrer']['customer_id'] === null && $one("SELECT phone_key FROM referrers WHERE id=$p1") === '9847011122' && (int)$one("SELECT created_by FROM referrers WHERE id=$p1") === $sid, 'sales adds a person (name + phone)');
$r = call($am, 'referral', 'referrer_save', ['name' => 'Ravi K', 'phone' => '+91-9847011122']);
chk($r['_code'] === 200 && (int)$r['id'] === $p1 && (int)($r['existing'] ?? 0) === 1 && (int)$one('SELECT COUNT(*) FROM referrers') === 1 && $one("SELECT name FROM referrers WHERE id=$p1") === 'Ravi Electrician', 'the same phone (any spelling) is the same person, not a second row');
$r = call($sal, 'referral', 'referrer_save', ['name' => 'Meera Contractor']); $p2 = (int)($r['id'] ?? 0);
chk($r['_code'] === 200 && $p2 && $p2 !== $p1, 'a person without a phone can be added');
chk(call($sal, 'referral', 'referrer_save', ['id' => $p2, 'phone' => '9847011122'])['_code'] === 409, 'editing a person onto another referrer’s phone is refused');
$r = call($sal, 'referral', 'referrer_save', ['id' => $p2, 'name' => 'Meera Contractor', 'phone' => '9847011133', 'note' => 'Civil work']);
chk($r['_code'] === 200 && $one("SELECT phone_key FROM referrers WHERE id=$p2") === '9847011133' && $one("SELECT note FROM referrers WHERE id=$p2") === 'Civil work', 'a person is edited');

/* a customer as referrer */
$db->exec("INSERT INTO customers(name, phone, district, owner_id) VALUES('Ref Cust One', '9000000301', 'Testpuram', $sid)"); $c1 = (int)$db->lastInsertId();
$r = call($sal, 'referral', 'referrer_save', ['customer_id' => $c1]); $rc1 = (int)($r['id'] ?? 0);
chk($r['_code'] === 200 && $rc1 && (int)$r['referrer']['customer_id'] === $c1 && $r['referrer']['name'] === 'Ref Cust One', 'a customer becomes a referrer (their name and phone)');
chk((int)(call($am, 'referral', 'referrer_save', ['customer_id' => $c1])['id'] ?? 0) === $rc1 && (int)$one("SELECT COUNT(*) FROM referrers WHERE customer_id=$c1") === 1, 'picking the same customer again reuses the row');
chk(call($sal, 'referral', 'referrer_save', ['customer_id' => 99999999])['_code'] === 404, 'an unknown customer cannot refer');
call($admin, 'customers', 'save', ['id' => $c1, 'name' => 'Ref Cust Uno', 'phone' => '9000000301', 'district' => 'Testpuram', 'lead_type' => 'office']);
chk($one("SELECT name FROM referrers WHERE id=$rc1") === 'Ref Cust Uno', 'the customer is renamed: the referrer’s name follows');
$r = call($sal, 'referral', 'referrer_save', ['name' => 'Anil Typed', 'phone' => '9000000305']); $p5 = (int)($r['id'] ?? 0);
$db->exec("INSERT INTO customers(name, phone, district, owner_id) VALUES('Anil Kumar', '90000 00305', 'Testpuram', $sid)"); $c5 = (int)$db->lastInsertId();
$r = call($sal, 'referral', 'referrer_save', ['customer_id' => $c5]);
chk((int)($r['id'] ?? 0) === $p5 && (int)$one("SELECT customer_id FROM referrers WHERE id=$p5") === $c5 && $one("SELECT name FROM referrers WHERE id=$p5") === 'Anil Kumar', 'a typed person with the customer’s phone becomes that customer (no second row)');

/* "Referred by" on a lead; self-referral; a stale save keeps it */
$db->exec("INSERT INTO leads(name, phone, status, assigned_to, source, kw, lead_type) VALUES('Ref Lead One', '9000000311', 'New', $sid, 'Referral', 5, 'office')"); $l1 = (int)$db->lastInsertId();
$db->exec("INSERT INTO leads(name, phone, status, assigned_to, source, kw, lead_type) VALUES('Ravi Himself', '98470-11122', 'New', $sid, 'Referral', 3, 'office')"); $lself = (int)$db->lastInsertId();
chk(call($sal, 'referral', 'set', ['lead_id' => $l1, 'customer_id' => $c1, 'referrer_id' => $p1])['_code'] === 400 && call($sal, 'referral', 'set', ['referrer_id' => $p1])['_code'] === 400, 'set needs one lead or one customer');
chk(call($sal, 'referral', 'set', ['lead_id' => $l1, 'referrer_id' => 99999999])['_code'] === 404, 'an unknown referrer is refused');
$r = call($sal, 'referral', 'set', ['lead_id' => $l1, 'referrer_id' => $p1]);
chk($r['_code'] === 200 && (int)$r['referrer']['id'] === $p1 && (int)$one("SELECT referrer_id FROM leads WHERE id=$l1") === $p1, 'sales sets who referred their lead');
chk(call($am, 'referral', 'set', ['lead_id' => $l1, 'referrer_id' => $p2])['_code'] >= 403 && (int)$one("SELECT referrer_id FROM leads WHERE id=$l1") === $p1, 'a lead locked to someone else cannot be changed by another staff member');
chk(call($sal, 'referral', 'set', ['lead_id' => $lself, 'referrer_id' => $p1])['_code'] === 400 && !$one("SELECT referrer_id FROM leads WHERE id=$lself"), 'a lead with the referrer’s own phone number is refused (nobody refers themself)');
chk(call($sal, 'referral', 'set', ['customer_id' => $c1, 'referrer_id' => $rc1])['_code'] === 400 && !$one("SELECT referrer_id FROM customers WHERE id=$c1"), 'a customer cannot be their own referrer');
$g = call($sal, 'leads', 'get', null, "&id=$l1");
chk(($g['referrer']['name'] ?? '') === 'Ravi Electrician' && (int)($g['referrer_id'] ?? 0) === $p1, 'leads/get shows the referrer');
$lst = call($sal, 'leads', 'list'); $mine = array_values(array_filter(array_filter($lst, 'is_array'), fn($x) => (int)($x['id'] ?? 0) === $l1));
chk(($mine[0]['referrer_name'] ?? '') === 'Ravi Electrician', 'the leads list carries referrer_name');
$stale = ['id' => $l1, 'name' => 'Ref Lead One', 'phone' => '9000000311', 'status' => 'Contacted', 'source' => 'Referral', 'kw' => 5, 'lead_type' => 'office'];
call($sal, 'leads', 'save', $stale);
chk((int)$one("SELECT referrer_id FROM leads WHERE id=$l1") === $p1 && $one("SELECT status FROM leads WHERE id=$l1") === 'Contacted', 'a full-object leads/save without referrer_id does not wipe it');
call($sal, 'leads', 'save', $stale + ['referrer_id' => $p2]); call($sal, 'leads', 'save', ['referrer_id' => 0] + $stale);
chk((int)$one("SELECT referrer_id FROM leads WHERE id=$l1") === $p1, 'leads/save on an existing lead cannot change it either (only referral/set)');
$r = call($sal, 'leads', 'save', ['name' => 'Ref Lead New', 'phone' => '9000000312', 'source' => 'Referral', 'status' => 'New', 'lead_type' => 'office', 'kw' => 4, 'referrer_id' => $p2]); $l2 = (int)($r['id'] ?? 0);
chk($r['_code'] === 200 && $l2 && (int)$one("SELECT referrer_id FROM leads WHERE id=$l2") === $p2 && !isset($r['referrer_error']), 'a NEW lead takes the referrer chosen on the form');
$r = call($sal, 'leads', 'save', ['name' => 'Ref Lead Selfish', 'phone' => '9847011133', 'source' => 'Referral', 'status' => 'New', 'lead_type' => 'office', 'referrer_id' => $p2]); $l3 = (int)($r['id'] ?? 0);
chk($r['_code'] === 200 && $l3 && !$one("SELECT referrer_id FROM leads WHERE id=$l3") && ($r['referrer_error'] ?? '') !== '', 'a new lead with its own phone as referrer is saved without it, and says why');
$r = call($sal, 'referral', 'set', ['lead_id' => $l2, 'referrer_id' => 0]);
chk($r['_code'] === 200 && $r['referrer'] === null && !$one("SELECT referrer_id FROM leads WHERE id=$l2"), 'the referrer is removed from a lead');
call($sal, 'referral', 'set', ['lead_id' => $l2, 'referrer_id' => $p2]);

/* convert: the customer takes the referrer; a Pending reward = kW × rate; one ref_new alert per admin */
$r = onb($sal, 'leads', 'convert', ['id' => $l1]); $cu1 = (int)($r['customer_id'] ?? 0);
$w = $rowOf("SELECT * FROM referral_rewards WHERE customer_id=$cu1"); $w1 = (int)($w['id'] ?? 0);
chk($r['_code'] === 200 && $cu1 && (int)$one("SELECT referrer_id FROM customers WHERE id=$cu1") === $p1, 'convert copies the referrer to the new customer');
chk($w1 && $w['status'] === 'Pending' && (int)$w['referrer_id'] === $p1 && (float)$w['kw'] == 5 && (float)$w['rate'] == 1000 && (float)$w['amount'] == 5000 && (int)$w['auto'] === 1, 'a Pending reward is made: 5 kW × ₹1,000 = ₹5,000 (default rate)');
chk((int)$one("SELECT COUNT(*) FROM notifs WHERE kind='ref_new' AND ref_id=$w1 AND user_id=$aid") === 1 && (int)$one("SELECT COUNT(*) FROM notifs WHERE kind='ref_new' AND ref_id=$w1") === $admins, 'every admin gets one ref_new bell alert with the reward id');
call($admin, 'referral', 'rewards'); call($admin, 'referral', 'list'); call($sal, 'referral', 'set', ['customer_id' => $cu1, 'referrer_id' => $p1]);
chk((int)$one("SELECT COUNT(*) FROM notifs WHERE kind='ref_new' AND ref_id=$w1 AND user_id=$aid") === 1 && (int)$one("SELECT COUNT(*) FROM referral_rewards WHERE customer_id=$cu1") === 1, 'reading the lists or setting the same referrer again adds no second reward or alert');
$n = call($admin, 'disc', 'notifs'); $bell = array_values(array_filter($n['rows'] ?? [], fn($x) => $x['kind'] === 'ref_new' && (int)$x['ref_id'] === $w1));
chk(count($bell) === 1 && strpos($bell[0]['text'], 'Ravi Electrician') !== false && strpos($bell[0]['text'], 'Ref Lead One') !== false, 'the bell line names the referrer and the customer');
$g = call($sal, 'customers', 'get', null, "&id=$cu1");
chk(($g['referrer']['name'] ?? '') === 'Ravi Electrician' && array_key_exists('ref_as', $g) && $g['ref_as'] === null, 'customers/get shows the referrer');
call($sal, 'customers', 'save', ['id' => $cu1, 'name' => 'Ref Lead One', 'phone' => '9000000311', 'district' => 'Testpuram', 'lead_type' => 'office', 'referrer_id' => 0]);
chk((int)$one("SELECT referrer_id FROM customers WHERE id=$cu1") === $p1 && (int)$one("SELECT COUNT(*) FROM referral_rewards WHERE customer_id=$cu1") === 1, 'a full-object customers/save does not wipe the referrer or the reward');

/* the amount follows the kW while it is Pending */
$db->exec("DELETE FROM projects WHERE customer_id=$cu1"); $db->exec("INSERT INTO projects(customer_id, title, kw, stage) VALUES($cu1, 'Referral test plant', 8, 'Customer')"); $pj = (int)$db->lastInsertId();
$rw = call($admin, 'referral', 'rewards'); $x = array_values(array_filter($rw['rows'] ?? [], fn($y) => (int)$y['id'] === $w1))[0] ?? [];
chk((float)($x['kw'] ?? 0) == 8 && (float)($x['amount'] ?? 0) == 8000 && (float)$one("SELECT amount FROM referral_rewards WHERE id=$w1") == 8000, 'the project is 8 kW now: the waiting reward becomes ₹8,000');
call($admin, 'projects', 'save', ['id' => $pj, 'customer_id' => $cu1, 'title' => 'Referral test plant', 'kw' => 6]);
chk((float)$one("SELECT amount FROM referral_rewards WHERE id=$w1") == 6000, 'saving the project with 6 kW updates it at once (₹6,000)');

/* amounts only with Finance */
$rs = call($sal, 'referral', 'rewards'); $x = array_values(array_filter($rs['rows'] ?? [], fn($y) => (int)$y['id'] === $w1))[0] ?? null;
chk($x && !array_key_exists('amount', $x) && !array_key_exists('rate', $x) && $x['status'] === 'Pending' && $x['referrer_name'] === 'Ravi Electrician' && (int)$rs['finance'] === 0, 'sales (no Finance) sees the reward without rate or amount');
$ls = call($am, 'referral', 'list'); $x = array_values(array_filter($ls['rows'] ?? [], fn($y) => (int)$y['id'] === $p1))[0] ?? null;
chk($x && !array_key_exists('earned', $x) && !array_key_exists('due', $x) && !array_key_exists('pay_to', $x) && (int)$x['referred'] === 1 && (int)$x['converted'] === 1, 'the assistant manager sees names and counts, no rupees');
$ls = call($acc, 'referral', 'list'); $x = array_values(array_filter($ls['rows'] ?? [], fn($y) => (int)$y['id'] === $p1))[0] ?? null;
chk($x && array_key_exists('earned', $x) && (float)$x['pending'] == 6000 && $x['pay_to'] === 'ravi@upi' && (int)$ls['finance'] === 1 && (int)$ls['admin'] === 0, 'accounts (Finance) sees the amounts');

/* approve: admin only; a typed amount stays */
chk(call($sal, 'referral', 'approve', ['id' => $w1])['_code'] === 403 && call($acc, 'referral', 'approve', ['id' => $w1])['_code'] === 403 && $one("SELECT status FROM referral_rewards WHERE id=$w1") === 'Pending', 'only the admin approves (not sales, not accounts)');
chk(call($admin, 'referral', 'pay', ['id' => $w1, 'paid_on' => $today, 'mode' => 'Cash'])['_code'] === 409, 'a waiting reward cannot be paid before it is approved');
chk(call($admin, 'referral', 'approve', ['id' => $w1, 'amount' => 'lots'])['_code'] === 400, 'a bad amount is refused');
$r = call($admin, 'referral', 'approve', ['id' => $w1, 'amount' => '7,500']);
chk($r['_code'] === 200 && $r['reward']['status'] === 'Approved' && (float)$r['reward']['amount'] == 7500 && (int)$r['reward']['auto'] === 0 && (int)$one("SELECT approved_by FROM referral_rewards WHERE id=$w1") === $aid, 'the admin approves with another amount: ₹7,500, no longer calculated');
chk((int)$one("SELECT COUNT(*) FROM notifs WHERE kind='ref_new' AND ref_id=$w1 AND seen=0") === 0, 'the ref_new alerts are marked read once it is decided');
chk(call($admin, 'referral', 'approve', ['id' => $w1])['_code'] === 409, 'approving twice is refused');
$db->exec("UPDATE projects SET kw=10 WHERE id=$pj"); call($admin, 'referral', 'rewards');
chk((float)$one("SELECT amount FROM referral_rewards WHERE id=$w1") == 7500, 'an approved amount no longer follows the kW');

/* removal rules: Approved / Paid keep the referrer */
$r = call($sal, 'referral', 'set', ['customer_id' => $cu1, 'referrer_id' => 0]);
chk($r['_code'] === 409 && strpos($r['error'] ?? '', 'approved') !== false && (int)$one("SELECT referrer_id FROM customers WHERE id=$cu1") === $p1, 'the referrer of an approved reward cannot be removed (clear message)');
chk(call($sal, 'referral', 'set', ['customer_id' => $cu1, 'referrer_id' => $p2])['_code'] === 409, '…or changed');

/* pay: date, mode, reference unless Cash */
chk(call($sal, 'referral', 'pay', ['id' => $w1, 'paid_on' => $today, 'mode' => 'Cash'])['_code'] === 403, 'only the admin records the payment');
chk(call($admin, 'referral', 'pay', ['id' => $w1, 'paid_on' => $today, 'mode' => 'UPI'])['_code'] === 400 && call($admin, 'referral', 'pay', ['id' => $w1, 'paid_on' => $today, 'mode' => 'Cheque', 'ref_no' => '  '])['_code'] === 400, 'UPI / Cheque need the reference number');
chk(call($admin, 'referral', 'pay', ['id' => $w1, 'paid_on' => '', 'mode' => 'Cash'])['_code'] === 400 && call($admin, 'referral', 'pay', ['id' => $w1, 'paid_on' => $tomorrow, 'mode' => 'Cash'])['_code'] === 400 && call($admin, 'referral', 'pay', ['id' => $w1, 'paid_on' => $today, 'mode' => 'Barter', 'ref_no' => 'x'])['_code'] === 400, 'a date (not in the future) and a known mode are needed');
$r = call($admin, 'referral', 'pay', ['id' => $w1, 'paid_on' => $today, 'mode' => 'UPI', 'ref_no' => 'UPI-REF-778899', 'note' => 'Paid to ravi@upi']);
chk($r['_code'] === 200 && $r['reward']['status'] === 'Paid' && $r['reward']['ref_no'] === 'UPI-REF-778899' && $r['reward']['paid_on'] === $today && (int)$one("SELECT paid_by FROM referral_rewards WHERE id=$w1") === $aid, 'paid by UPI with its reference');
chk(call($admin, 'referral', 'pay', ['id' => $w1, 'paid_on' => $today, 'mode' => 'Cash'])['_code'] === 409 && call($admin, 'referral', 'reject', ['id' => $w1, 'reason' => 'x'])['_code'] === 409, 'a paid reward cannot be paid again or rejected');
$ls = call($admin, 'referral', 'list'); $x = array_values(array_filter($ls['rows'] ?? [], fn($y) => (int)$y['id'] === $p1))[0] ?? [];
chk((float)($x['earned'] ?? 0) == 7500 && (float)($x['paid'] ?? 0) == 7500 && (float)($x['due'] ?? -1) == 0 && (int)$ls['admin'] === 1, 'the referrers list: earned ₹7,500, paid ₹7,500, due ₹0');
/* undo: Paid → Approved → Pending */
chk(call($acc, 'referral', 'undo', ['id' => $w1])['_code'] === 403, 'only the admin undoes');
$r = call($admin, 'referral', 'undo', ['id' => $w1]);
chk($r['_code'] === 200 && $r['reward']['status'] === 'Approved' && $r['reward']['paid_on'] === '' && $r['reward']['ref_no'] === '' && (float)$r['reward']['amount'] == 7500, 'undo: the payment is cleared, the reward is Approved again');
$r = call($admin, 'referral', 'undo', ['id' => $w1]);
chk($r['_code'] === 200 && $r['reward']['status'] === 'Pending' && (int)$r['reward']['auto'] === 1 && (float)$r['reward']['amount'] == 10000, 'undo again: Pending, calculated again (10 kW × ₹1,000)');
chk(call($admin, 'referral', 'undo', ['id' => $w1])['_code'] === 409, 'nothing to undo on a waiting reward');

/* reject (with a reason) / reopen */
chk(call($admin, 'referral', 'reject', ['id' => $w1, 'reason' => ' '])['_code'] === 400 && call($sal, 'referral', 'reject', ['id' => $w1, 'reason' => 'no'])['_code'] === 403, 'a rejection needs a reason, and the admin');
$r = call($admin, 'referral', 'reject', ['id' => $w1, 'reason' => 'Referrer is the installer']);
chk($r['_code'] === 200 && $r['reward']['status'] === 'Rejected' && $r['reward']['reject_reason'] === 'Referrer is the installer', 'rejected with the reason');
chk(call($admin, 'referral', 'approve', ['id' => $w1])['_code'] === 409 && call($admin, 'referral', 'pay', ['id' => $w1, 'paid_on' => $today, 'mode' => 'Cash'])['_code'] === 409, 'a rejected reward cannot be approved or paid');
chk(call($sal, 'referral', 'reopen', ['id' => $w1])['_code'] === 403, 'only the admin reopens');
$r = call($admin, 'referral', 'reopen', ['id' => $w1]);
chk($r['_code'] === 200 && $r['reward']['status'] === 'Pending' && $r['reward']['reject_reason'] === '' && (float)$r['reward']['amount'] == 10000, 'reopened: Pending again');
chk(call($admin, 'referral', 'reopen', ['id' => $w1])['_code'] === 409, 'only a rejected reward can be reopened');

/* a waiting reward: the referrer can change (the row moves) or go (the row is removed) */
$r = call($sal, 'referral', 'set', ['customer_id' => $cu1, 'referrer_id' => $p2]);
chk($r['_code'] === 200 && (int)$one("SELECT referrer_id FROM referral_rewards WHERE id=$w1") === $p2 && $one("SELECT status FROM referral_rewards WHERE id=$w1") === 'Pending', 'another referrer on a waiting reward: the same row, now theirs');
$r = call($sal, 'referral', 'set', ['customer_id' => $cu1, 'referrer_id' => 0]);
chk($r['_code'] === 200 && !$one("SELECT 1 FROM referral_rewards WHERE customer_id=$cu1") && (int)$one("SELECT COUNT(*) FROM notifs WHERE ref_id=$w1") === 0 && !$one("SELECT referrer_id FROM customers WHERE id=$cu1"), 'no referrer any more: the waiting reward and its alerts are removed');
$r = call($sal, 'referral', 'set', ['customer_id' => $cu1, 'referrer_id' => $p1]); $w1 = (int)$one("SELECT id FROM referral_rewards WHERE customer_id=$cu1");
chk($r['_code'] === 200 && $w1 && $one("SELECT status FROM referral_rewards WHERE id=$w1") === 'Pending' && (float)$one("SELECT amount FROM referral_rewards WHERE id=$w1") == 10000 && !array_key_exists('reward', array_filter($r, fn($v) => $v !== null)), 'a customer gets a referrer: a new waiting reward (no amount in the answer without Finance)');

/* zero kW: nothing to calculate until an amount is typed; Cash needs no reference */
$db->exec("INSERT INTO customers(name, phone, district, owner_id) VALUES('Ref Cust Two', '9000000302', 'Testpuram', $sid)"); $c2 = (int)$db->lastInsertId();
$r = call($admin, 'referral', 'set', ['customer_id' => $c2, 'referrer_id' => $rc1]); $w2 = (int)($r['reward']['id'] ?? 0);
chk($r['_code'] === 200 && $w2 && (float)$r['reward']['amount'] == 0 && (float)$r['reward']['kw'] == 0 && $r['reward']['referrer_name'] === 'Ref Cust Uno', 'a customer referred by a customer, kW not known yet: ₹0 waiting');
chk(call($admin, 'referral', 'approve', ['id' => $w2])['_code'] === 400, 'approving ₹0 is refused: type the amount');
$r = call($admin, 'referral', 'approve', ['id' => $w2, 'amount' => 2500]);
chk($r['_code'] === 200 && (float)$r['reward']['amount'] == 2500 && (int)$r['reward']['auto'] === 0, 'approved with a typed ₹2,500');
$r = call($admin, 'referral', 'pay', ['id' => $w2, 'paid_on' => $today, 'mode' => 'Cash']);
chk($r['_code'] === 200 && $r['reward']['status'] === 'Paid' && $r['reward']['mode'] === 'Cash' && $r['reward']['ref_no'] === '', 'paid in Cash without a reference');
$g = call($sal, 'customers', 'get', null, "&id=$c1");
chk((int)($g['ref_as']['id'] ?? 0) === $rc1 && (int)($g['ref_as']['customers'] ?? 0) === 1, 'the referring customer’s profile says how many they referred');
$lc = call($sal, 'customers', 'list'); $x = array_values(array_filter(array_filter($lc, 'is_array'), fn($y) => (int)($y['id'] ?? 0) === $c2))[0] ?? [];
chk(($x['referrer_name'] ?? '') === 'Ref Cust Uno', 'the customers list carries referrer_name');
/* approve without typing keeps the calculation */
$db->exec("INSERT INTO customers(name, phone, district, owner_id, plant_kw) VALUES('Ref Cust Three', '9000000303', 'Testpuram', $sid, 3.3)"); $c3 = (int)$db->lastInsertId();
$r = call($admin, 'referral', 'set', ['customer_id' => $c3, 'referrer_id' => $p1]); $w3 = (int)($r['reward']['id'] ?? 0);
$r = call($admin, 'referral', 'approve', ['id' => $w3]);
chk($r['_code'] === 200 && (float)$r['reward']['amount'] == 3300 && (int)$r['reward']['auto'] === 1 && $r['reward']['status'] === 'Approved', 'approved as calculated: 3.3 kW × ₹1,000 = ₹3,300');

/* the referrer window */
$g = call($am, 'referral', 'referrer_get', null, "&id=$p1");
chk($g['_code'] === 200 && $g['referrer']['name'] === 'Ravi Electrician' && in_array($cu1, array_map('intval', array_column($g['customers'], 'id'))) && in_array($c3, array_map('intval', array_column($g['customers'], 'id')))
  && count($g['rewards']) === 2 && !array_key_exists('amount', $g['rewards'][0]), 'referrer_get: their customers and rewards (no amounts for the assistant manager)');
$g = call($admin, 'referral', 'referrer_get', null, "&id=$p2");
chk($g['_code'] === 200 && in_array($l2, array_map('intval', array_column($g['leads'], 'id'))) && (int)$g['referrer']['n_leads'] === 1 && (int)$g['referrer']['converted'] === 0, 'referrer_get: their open leads');
chk(call($admin, 'referral', 'referrer_get', null, '&id=99999999')['_code'] === 404, 'an unknown referrer is 404');
$rs = call($admin, 'referral', 'rewards', null, '&status=Approved');
chk($rs['_code'] === 200 && array_map('intval', array_column($rs['rows'], 'id')) === [$w3] && (int)($rs['by_status']['Paid']['n'] ?? 0) === 1 && (float)($rs['by_status']['Paid']['amount'] ?? 0) == 2500, 'rewards filtered by status, with totals by status');
$rs = call($admin, 'referral', 'rewards', null, '&referrer=' . $rc1 . '&q=' . rawurlencode('Cust Two'));
chk(array_map('intval', array_column($rs['rows'], 'id')) === [$w2], 'rewards filtered by referrer and search');

/* find: the picker */
$f = call($sal, 'referral', 'find', null, '&q=' . rawurlencode('ravi'));
chk(array_map('intval', array_column($f['referrers'], 'id')) === [$p1] && $f['referrers'][0]['phone'] === '98470 11122', 'find by name');
$f = call($sal, 'referral', 'find', null, '&q=9847011133');
chk(array_map('intval', array_column($f['referrers'], 'id')) === [$p2], 'find by phone digits');
$f = call($sal, 'referral', 'find', null, '&q=' . rawurlencode('Ref Cust'));
chk(in_array($rc1, array_map('intval', array_column($f['referrers'], 'id'))) && in_array($c2, array_map('intval', array_column($f['customers'], 'id'))) && !in_array($c1, array_map('intval', array_column($f['customers'], 'id'))), 'find: a customer who already refers is under referrers, the others under customers');
$f = call($sal, 'referral', 'find', null, '&q=' . rawurlencode('Ref Cust') . "&skip_customer=$c1");
chk(!in_array($rc1, array_map('intval', array_column($f['referrers'], 'id'))), 'find leaves out the customer being edited');

/* Business Associate: own leads and customers only; no Referrals page */
$db->exec("INSERT INTO leads(name, phone, status, assigned_to, source, kw, lead_type) VALUES('BA Lead Kiran', '9000000321', 'New', $bid, 'Referral', 3, 'own')"); $lb = (int)$db->lastInsertId();
$db->exec("INSERT INTO customers(name, phone, district, owner_id, plant_kw) VALUES('BA Own Kiran', '9000000322', 'Testpuram', $bid, 4)"); $cb = (int)$db->lastInsertId();
chk(call($ba, 'referral', 'list')['_code'] === 403 && call($ba, 'referral', 'rewards')['_code'] === 403 && call($ba, 'referral', 'boot')['_code'] === 403 && call($ba, 'referral', 'referrer_get', null, "&id=$p1")['_code'] === 403, 'a BA has no Referrals page (list, rewards, boot, referrer_get: 403)');
chk(call($ba, 'referral', 'approve', ['id' => $w3])['_code'] === 403 && call($ba, 'referral', 'rate_save', ['rate' => 5])['_code'] === 403 && call($ba, 'referral', 'referrer_delete', ['id' => $p2])['_code'] === 403, 'a BA cannot approve, change the rate or delete a referrer');
chk(call($ba, 'referral', 'set', ['lead_id' => $l2, 'referrer_id' => 0])['_code'] === 404 && call($ba, 'referral', 'set', ['customer_id' => $c2, 'referrer_id' => 0])['_code'] === 404 && (int)$one("SELECT referrer_id FROM leads WHERE id=$l2") === $p2, 'a BA cannot touch someone else’s lead or customer');
$f = call($ba, 'referral', 'find', null, '&q=' . rawurlencode('Ref'));
chk($f['_code'] === 200 && !$f['referrers'] && !$f['customers'], 'a BA’s picker shows nobody else’s referrers or customers');
chk(call($ba, 'referral', 'set', ['lead_id' => $lb, 'referrer_id' => $p2])['_code'] === 404 && !$one("SELECT referrer_id FROM leads WHERE id=$lb"), 'a BA cannot attach a referrer they cannot see by guessing its id');
$r = call($ba, 'referral', 'referrer_save', ['name' => 'BA Friend', 'phone' => '9000000399']); $pb = (int)($r['id'] ?? 0);
chk($r['_code'] === 200 && $pb && call($ba, 'referral', 'set', ['lead_id' => $lb, 'referrer_id' => $pb])['_code'] === 200 && (int)$one("SELECT referrer_id FROM leads WHERE id=$lb") === $pb, 'a BA adds a person and sets them on their own lead');
$r = call($ba, 'referral', 'referrer_save', ['name' => 'Meera', 'phone' => '98470 11133']);
chk($r['_code'] === 200 && (int)$r['id'] === $p2 && (int)($r['existing'] ?? 0) === 1 && call($ba, 'referral', 'set', ['customer_id' => $cb, 'referrer_id' => $p2, 'referrer_phone' => '9847011133'])['_code'] === 200 && (int)$one("SELECT referrer_id FROM customers WHERE id=$cb") === $p2,
  'a BA who types a known phone gets that person and can use them (the phone is the proof)');
$wb = (int)$one("SELECT id FROM referral_rewards WHERE customer_id=$cb");
chk($wb && (float)$one("SELECT amount FROM referral_rewards WHERE id=$wb") == 4000, 'the BA’s customer gets a waiting reward (4 kW × ₹1,000)');
chk(call($ba, 'referral', 'referrer_save', ['customer_id' => $c2])['_code'] === 404 && (int)(call($ba, 'referral', 'referrer_save', ['customer_id' => $cb])['id'] ?? 0) > 0, 'a BA can make only their own customer a referrer');
chk(call($ba2, 'referral', 'referrer_save', ['id' => $pb, 'name' => 'Hijacked'])['_code'] === 404 && call($ba, 'referral', 'referrer_save', ['id' => $p2, 'name' => 'Hijacked'])['_code'] === 403 && $one("SELECT name FROM referrers WHERE id=$p2") === 'Meera Contractor', 'a BA edits only a person they added');
$f = call($ba, 'referral', 'find', null, '');
$ids = array_map('intval', array_column($f['referrers'], 'id'));
chk(in_array($pb, $ids) && in_array($p2, $ids) && !in_array($p1, $ids) && !in_array($rc1, $ids), 'the BA’s picker now lists their own people and the ones on their records');
$g = call($ba, 'customers', 'get', null, "&id=$cb");
chk(($g['referrer']['name'] ?? '') === 'Meera Contractor', 'the BA sees "Referred by" on their own customer');

/* the rate: admin only; new rewards use it; waiting ones only when asked */
chk(call($sal, 'referral', 'rate_save', ['rate' => 1500])['_code'] === 403 && call($acc, 'referral', 'rate_save', ['rate' => 1500])['_code'] === 403, 'only the admin changes the rate');
chk(call($admin, 'referral', 'rate_save', ['rate' => 'abc'])['_code'] === 400 && call($admin, 'referral', 'rate_save', ['rate' => -5])['_code'] === 400 && call($admin, 'referral', 'rate_save', ['rate' => 500000])['_code'] === 400, 'a bad rate is refused');
$r = call($admin, 'referral', 'rate_save', ['rate' => 1500]);
chk($r['_code'] === 200 && (float)$r['rate'] == 1500 && (float)call($acc, 'referral', 'boot')['rate'] == 1500 && json_decode((string)$one("SELECT v FROM settings WHERE k='ref_rate_per_kw'"), true) == 1500, 'the rate is ₹1,500/kW now (stored as JSON)');
$b = call($sal, 'referral', 'boot');
chk($b['_code'] === 200 && $b['rate'] === null && (int)$b['finance'] === 0 && (int)$b['write'] === 1 && (int)$b['counts']['referrers'] >= 3, 'without Finance the rate is not told either (counts are)');
chk((float)$one("SELECT rate FROM referral_rewards WHERE id=$wb") == 1000 && (float)$one("SELECT amount FROM referral_rewards WHERE id=$wb") == 4000, 'a reward already waiting keeps the rate it was made with');
$db->exec("INSERT INTO customers(name, phone, district, owner_id, plant_kw) VALUES('Ref Cust Four', '9000000304', 'Testpuram', $sid, 2)"); $c4 = (int)$db->lastInsertId();
call($sal, 'referral', 'set', ['customer_id' => $c4, 'referrer_id' => $p1]); $w4 = (int)$one("SELECT id FROM referral_rewards WHERE customer_id=$c4");
chk((float)$one("SELECT rate FROM referral_rewards WHERE id=$w4") == 1500 && (float)$one("SELECT amount FROM referral_rewards WHERE id=$w4") == 3000, 'a new reward uses the new rate (2 kW × ₹1,500)');
$r = call($admin, 'referral', 'rate_save', ['rate' => 2000, 'apply_pending' => 1]);
chk($r['_code'] === 200 && (float)$one("SELECT amount FROM referral_rewards WHERE id=$wb") == 8000 && (float)$one("SELECT amount FROM referral_rewards WHERE id=$w4") == 4000 && (float)$one("SELECT amount FROM referral_rewards WHERE id=$w3") == 3300 && (float)$one("SELECT amount FROM referral_rewards WHERE id=$w2") == 2500,
  'apply to waiting: the Pending ones are recalculated, approved and paid ones stay');
call($admin, 'referral', 'rate_save', ['rate' => 1000]);

/* referrer delete: refused while in use, else the Recycle bin */
$r = call($admin, 'referral', 'referrer_delete', ['id' => $p1]);
chk($r['_code'] === 409 && $one("SELECT 1 FROM referrers WHERE id=$p1"), 'a referrer who referred someone cannot be deleted');
$r = call($sal, 'referral', 'referrer_save', ['name' => 'Nobody Referred', 'phone' => '9000000398']); $px = (int)($r['id'] ?? 0); $n0 = (int)$one('SELECT COUNT(*) FROM trash');
$r = call($sal, 'referral', 'referrer_delete', ['id' => $px]);
chk($r['_code'] === 200 && !$one("SELECT 1 FROM referrers WHERE id=$px") && (int)$one('SELECT COUNT(*) FROM trash') === $n0 + 1 && $one('SELECT kind FROM trash ORDER BY id DESC LIMIT 1') === 'Referrer', 'an unused referrer goes to the Recycle bin');
$trid = (int)$one('SELECT id FROM trash ORDER BY id DESC LIMIT 1');
chk(call($admin, 'trash', 'restore', ['id' => $trid])['_code'] === 200 && $one("SELECT name FROM referrers WHERE id=$px") === 'Nobody Referred', '…and comes back from it with its id');

/* customer delete → Recycle bin holds the reward → restore */
$rowsOf = fn($tr, $t) => array_merge([], ...array_map(fn($x) => $x[0] === $t ? array_column($x[1], 'id') : [], $tr['rows'] ?? []));
$r = call($admin, 'customers', 'delete', ['id' => $c3]);
$tr = json_decode((string)$one('SELECT data FROM trash ORDER BY id DESC LIMIT 1'), true); $trc = (int)$one('SELECT id FROM trash ORDER BY id DESC LIMIT 1');
chk($r['_code'] === 200 && !$one("SELECT 1 FROM referral_rewards WHERE id=$w3") && in_array($w3, array_map('intval', $rowsOf($tr, 'referral_rewards'))) && $one('SELECT kind FROM trash ORDER BY id DESC LIMIT 1') === 'Customer', 'customer delete: the reward goes to the Recycle bin with the customer');
$x = array_values(array_filter(call($admin, 'referral', 'list')['rows'] ?? [], fn($y) => (int)$y['id'] === $p1))[0] ?? [];
chk((int)($x['n_rewards'] ?? -1) === 2 && (int)($x['converted'] ?? -1) === 2, 'the referrer’s counts drop with it');
$r = call($admin, 'trash', 'restore', ['id' => $trc]); $w = $rowOf("SELECT * FROM referral_rewards WHERE id=$w3");
chk($r['_code'] === 200 && ($w['status'] ?? '') === 'Approved' && (float)$w['amount'] == 3300 && (int)$w['customer_id'] === $c3 && (int)$one("SELECT referrer_id FROM customers WHERE id=$c3") === $p1, 'restore brings the customer, the referrer link and the approved reward back');
/* a customer who refers others is deleted: the referrer stays as a person; restore links it again */
$r = call($admin, 'customers', 'delete', ['id' => $c1]); $trc = (int)$one('SELECT id FROM trash ORDER BY id DESC LIMIT 1');
$w = $rowOf("SELECT * FROM referrers WHERE id=$rc1");
chk($r['_code'] === 200 && $w && $w['customer_id'] === null && $w['name'] === 'Ref Cust Uno' && (int)$one("SELECT referrer_id FROM customers WHERE id=$c2") === $rc1 && $one("SELECT status FROM referral_rewards WHERE id=$w2") === 'Paid', 'a referring customer is deleted: the referrer stays as a person, what they referred is untouched');
chk(call($admin, 'trash', 'restore', ['id' => $trc])['_code'] === 200 && (int)$one("SELECT customer_id FROM referrers WHERE id=$rc1") === $c1, 'restoring that customer links the referrer to them again');

/* revert to lead: the referrer goes back to the lead, the reward to the Recycle bin; converting again starts a new one */
call($sal, 'referral', 'set', ['customer_id' => $cu1, 'referrer_id' => $p2]); $w1 = (int)$one("SELECT id FROM referral_rewards WHERE customer_id=$cu1");
$r = call($admin, 'customers', 'revert', ['id' => $cu1, 'confirm' => 1]);
$tr = json_decode((string)$one('SELECT data FROM trash ORDER BY id DESC LIMIT 1'), true);
chk($r['_code'] === 200 && (int)($r['lead_id'] ?? 0) === $l1 && (int)$one("SELECT referrer_id FROM leads WHERE id=$l1") === $p2 && !$one("SELECT 1 FROM referral_rewards WHERE id=$w1") && in_array($w1, array_map('intval', $rowsOf($tr, 'referral_rewards'))),
  'revert to lead: the lead has the customer’s referrer, the reward is in the Recycle bin entry');
$r = onb($sal, 'leads', 'convert', ['id' => $l1]); $cu1b = (int)($r['customer_id'] ?? 0); $w = $rowOf("SELECT * FROM referral_rewards WHERE customer_id=$cu1b");
chk($cu1b && $cu1b !== $cu1 && ($w['status'] ?? '') === 'Pending' && (int)$w['referrer_id'] === $p2 && (float)$w['amount'] == 5000, 'converted again: a fresh waiting reward for the new customer');
/* pipeline/start converts a lead too */
$r = onb($sal, 'pipeline', 'start', ['lead_id' => $l2, 'kw' => 4]); $cu2 = (int)$one("SELECT customer_id FROM leads WHERE id=$l2");
chk($cu2 && (int)$one("SELECT referrer_id FROM customers WHERE id=$cu2") === $p2 && (int)$one("SELECT COUNT(*) FROM referral_rewards WHERE customer_id=$cu2 AND status='Pending'") === 1, 'starting a project from a lead (pipeline/start) carries the referrer and makes the reward');

/* audit trail */
chk((int)$one("SELECT COUNT(*) FROM audit_log WHERE entity='referral_rewards' AND action IN ('reward_new','reward_approve','reward_pay','reward_reject','reward_reopen','reward_undo','reward_remove')") >= 10
  && (int)$one("SELECT COUNT(*) FROM audit_log WHERE entity IN ('leads','customers') AND action='referrer'") >= 6 && (int)$one("SELECT COUNT(*) FROM audit_log WHERE action='ref_rate'") >= 3, 'every step is in the audit log');
$tl = call($admin, 'profile', 'timeline', null, "&customer_id=$c2");
chk(count(array_filter($tl['events'] ?? [], fn($e) => $e['title'] === 'Referred by' && strpos($e['detail'], 'Ref Cust Uno') !== false)) === 1, 'the customer timeline shows "Referred by"');

/* tidy up: nothing of this suite stays behind for the next ones */
foreach ([$cu1b, $cu2, $c1, $c2, $c3, $c4, $c5, $cb] as $x) if ($x) call($admin, 'customers', 'delete', ['id' => $x]);
foreach ([$l1, $l2, $l3, $lself, $lb] as $x) if ($x) call($admin, 'leads', 'delete', ['id' => $x]);
chk((int)$one('SELECT COUNT(*) FROM referral_rewards') === 0 && (int)$one("SELECT COUNT(*) FROM notifs WHERE kind='ref_new'") === 0 && (int)$one('SELECT COUNT(*) FROM referrers WHERE customer_id IS NOT NULL') === 0, 'deleting the customers leaves no reward, alert or customer link behind');
$db->exec('DELETE FROM referrers'); $db->exec("DELETE FROM settings WHERE k='ref_rate_per_kw'"); $db->exec("DELETE FROM trash WHERE kind='Referrer'");

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
