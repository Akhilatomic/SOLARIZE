<?php
// Email page name chips (api/mail.php mail_people): the CRM's own addresses — every connected mailbox and the company email —
// never show a customer / lead chip, even when a record carries one of them (typed in for a customer with no email of their own,
// which put one customer's name on every email that arrived in that mailbox). Other addresses still match.
// Usage: php tests/mail_people_test.php  (run from a throw-away copy by tests/run_api.sh: it writes to that copy's data/crm.sqlite)
require __DIR__ . '/../api/lib.php';
require __DIR__ . '/../api/mail.php';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }

echo "Email: name chips skip the CRM's own addresses\n";
$_SESSION = ['uid' => 1, 'role' => 'admin', 'name' => 'Test', 'username' => 'test'];
$tag = 'mp' . getmypid();
$own = "office.$tag@example.test";      /* a connected mailbox */
$co = "info.$tag@example.test";         /* the company email (Settings › Company) */
$real = "real.$tag@example.test"; $lead = "lead.$tag@example.test";
$coWas = row("SELECT v FROM settings WHERE k='company'");

q('INSERT INTO mail_accounts(user_id,email) VALUES(?,?)', [1, strtoupper($own)]); /* stored in capitals: matching ignores case */
$acct = (int)db()->lastInsertId();
q('INSERT OR REPLACE INTO settings(k,v) VALUES(?,?)', ['company', json_encode(['name' => 'Test Co', 'email' => $co])]);
settings(true);
$ids = [];
foreach ([['Mailbox Holder', $own], ['Company Holder', " $co "], ['Real Person', $real]] as [$n, $e]) { q('INSERT INTO customers(name,email) VALUES(?,?)', [$n, $e]); $ids[] = (int)db()->lastInsertId(); }
q('INSERT INTO leads(name,email) VALUES(?,?)', ['Lead Person', $lead]); $lid = (int)db()->lastInsertId();

try {
  $p = mail_people([$own, $co, $real, $lead, '']);
  chk(!isset($p[$own]), 'a connected mailbox address shows no customer chip');
  chk(!isset($p[$co]), 'the company email shows no customer chip');
  chk(($p[$real]['name'] ?? '') === 'Real Person' && ($p[$real]['kind'] ?? '') === 'customer', 'a customer\'s own address still shows the customer');
  chk(($p[$lead]['name'] ?? '') === 'Lead Person' && ($p[$lead]['kind'] ?? '') === 'lead', 'a lead\'s address still shows the lead');
  chk(!isset(mail_people([strtoupper($own)])[strtolower($own)]), 'the mailbox address in capitals is skipped too');
  chk(mail_people([$own, $co]) === [], 'only own addresses: nothing to show');
} finally {
  q('DELETE FROM mail_accounts WHERE id=?', [$acct]);
  foreach ($ids as $i) q('DELETE FROM customers WHERE id=?', [$i]);
  q('DELETE FROM leads WHERE id=?', [$lid]);
  if ($coWas) q('INSERT OR REPLACE INTO settings(k,v) VALUES(?,?)', ['company', $coWas['v']]); else q("DELETE FROM settings WHERE k='company'");
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
