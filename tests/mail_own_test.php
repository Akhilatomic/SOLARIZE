<?php
// The company's own email address never stays on a customer or lead (owner, 2026-12-01: "also remove company email id from customer profile").
// Own addresses = the company email (Settings › Company) and every mailbox connected in Email. The hourly housekeeping takes them off
// customer and lead records (logged in the audit log); the customer / lead forms and the profile pages refuse them; a KSEB / bank
// paper never copies one into the profile.
// Usage: php tests/mail_own_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$dbPath = $argv[2] ?? '';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/ownjar_' . $name . '_' . getmypid() . '.txt']; }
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

echo "Email: the company's own address is kept off customers and leads\n";
if ($dbPath === '' || !is_file($dbPath)) { echo "  FAIL needs the sqlite path\n"; exit(1); }
$admin = actor('admin'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$db = new PDO('sqlite:' . $dbPath); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->exec('PRAGMA busy_timeout=5000');
$one = fn($sql, $a = []) => ($s = $db->prepare($sql)) && $s->execute($a) ? $s->fetchColumn() : null;
$exec = function ($sql, $a = []) use ($db) { $db->prepare($sql)->execute($a); return (int)$db->lastInsertId(); };

$tag = 'own' . getmypid();
$co = "info.$tag@example.test"; $box = "office.$tag@example.test"; $real = "real.$tag@example.test";
$coWas = $one("SELECT v FROM settings WHERE k='company'");
$uid = (int)$one("SELECT id FROM users WHERE username='boss'");
$exec('INSERT OR REPLACE INTO settings(k,v) VALUES(?,?)', ['company', json_encode(['name' => 'Test Co', 'email' => $co])]);
$acct = $exec('INSERT INTO mail_accounts(user_id,email) VALUES(?,?)', [$uid, $box]);
$made = []; $leads = [];
try {
  /* 1. the forms refuse it */
  $r = call($admin, 'customers', 'save', ['name' => 'Form Test', 'email' => '  ' . strtoupper($co) . ' ']);
  chk($r['_code'] === 400 && stripos($r['error'] ?? '', "company's own email") !== false, 'new customer with the company email (capitals, spaces): refused with a clear message');
  $r = call($admin, 'customers', 'save', ['name' => 'Form Test', 'email' => $box]);
  chk($r['_code'] === 400, 'new customer with a connected mailbox address: refused');
  $r = call($admin, 'leads', 'save', ['name' => 'Lead Form Test', 'phone' => '9000000001', 'email' => $co]);
  chk($r['_code'] === 400, 'lead with the company email: refused');
  $r = call($admin, 'customers', 'save', ['name' => 'Form Test', 'email' => $real]);
  chk($r['_code'] === 200 && ($made[] = (int)$r['id']) > 0, 'a real customer email is saved');
  $cid = end($made);
  $r = call($admin, 'customers', 'save', ['id' => $cid, 'name' => 'Form Test', 'email' => '']);
  chk($r['_code'] === 200, 'an empty email is fine');
  $r = call($admin, 'profile', 'page_save', ['customer_id' => $cid, 'page' => 'contact', 'data' => ['email' => $co]]);
  chk($r['_code'] === 400 && $one('SELECT email FROM customers WHERE id=?', [$cid]) === '', 'profile page: the company email is refused and nothing changes');
  $r = call($admin, 'profile', 'page_save', ['customer_id' => $cid, 'page' => 'contact', 'data' => ['email' => $real]]);
  chk($r['_code'] === 200 && $one('SELECT email FROM customers WHERE id=?', [$cid]) === $real, 'profile page: a real email is saved');

  /* 2. a KSEB paper never copies it into the profile */
  $r = call($admin, 'kseb', 'save', ['customer_id' => $cid, 'doc' => 'wcr', 'data' => new stdClass, 'fill' => [['k' => 'cust_email', 't' => 'c', 'col' => 'email', 'v' => $co]]]);
  chk($one('SELECT email FROM customers WHERE id=?', [$cid]) === $real, 'a KSEB paper with the company email leaves the profile email alone');

  /* 3. records that already carry it are cleaned by the hourly housekeeping */
  $made[] = $vim = $exec('INSERT INTO customers(name,email) VALUES(?,?)', ['Old Record Test', ' ' . strtoupper($co)]);
  $made[] = $boxc = $exec('INSERT INTO customers(name,email) VALUES(?,?)', ['Mailbox Test', $box]);
  $made[] = $keep = $exec('INSERT INTO customers(name,email) VALUES(?,?)', ['Keep Test', "keep.$tag@example.test"]);
  $leads[] = $lid = $exec('INSERT INTO leads(name,email) VALUES(?,?)', ['Lead Clean Test', $co]);
  $exec("INSERT OR REPLACE INTO settings(k,v) VALUES('hk_last','0')"); /* the next request runs the hourly jobs */
  call($admin, 'settings', 'get');
  chk($one('SELECT email FROM customers WHERE id=?', [$vim]) === '', 'customer with the company email: email cleared');
  chk($one('SELECT email FROM customers WHERE id=?', [$boxc]) === '', 'customer with a mailbox address: email cleared');
  chk($one('SELECT email FROM leads WHERE id=?', [$lid]) === '', 'lead with the company email: email cleared');
  chk($one('SELECT email FROM customers WHERE id=?', [$keep]) === "keep.$tag@example.test" && $one('SELECT email FROM customers WHERE id=?', [$cid]) === $real, 'other emails are left alone');
  chk((int)$one("SELECT COUNT(*) FROM audit_log WHERE action='own_email_removed' AND ((entity='customers' AND entity_id IN (?,?)) OR (entity='leads' AND entity_id=?))", [$vim, $boxc, $lid]) === 3, 'each removal is in the audit log');
} finally {
  foreach ($made as $i) $exec('DELETE FROM customers WHERE id=?', [$i]);
  foreach ($leads as $i) $exec('DELETE FROM leads WHERE id=?', [$i]);
  $exec("DELETE FROM leads WHERE name IN ('Lead Form Test')");
  $exec('DELETE FROM mail_accounts WHERE id=?', [$acct]);
  if ($coWas !== false && $coWas !== null) $exec('INSERT OR REPLACE INTO settings(k,v) VALUES(?,?)', ['company', $coWas]); else $exec("DELETE FROM settings WHERE k='company'");
  @unlink($admin['jar']);
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
