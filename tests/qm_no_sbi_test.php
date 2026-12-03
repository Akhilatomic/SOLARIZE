<?php
// Quotation loan page: "SBI" becomes "the bank" and the dark bar carries the confirm note (qm_no_sbi / qm_loan_no_sbi in api/qm_seed.php).
// tests/qm_loan_sbi_old.json = the loan texts as shipped before 2026-12-03 (with SBI). Usage: php tests/qm_no_sbi_test.php (no server)
require __DIR__ . '/../api/qm_seed.php';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
echo "Quotation loan page: SBI -> bank, confirm note\n";
$old = json_decode(file_get_contents(__DIR__ . '/qm_loan_sbi_old.json'), true);
$new = QM_DEFAULTS['loan'];
$strs = function ($v, $p = '') use (&$strs) { $o = []; if (is_string($v)) return [$p => $v]; foreach ((array)$v as $k => $x) $o += $strs($x, $p === '' ? (string)$k : "$p.$k"); return $o; };
$nowS = $strs(['texts' => $new['texts'], 'texts_small' => $new['texts_small']]);
$oldS = $strs($old);
chk(!array_filter($nowS, fn($s) => strpos($s, 'SBI') !== false || stripos($s, 'sbi.bank') !== false), 'no default loan text mentions SBI');
chk(!isset($new['texts']['helpline']) && ($new['texts']['confirm'] ?? '') === 'Please **confirm this with the bank** before signing any documents. This is a **representation only**.', 'the SBI helpline is gone; the confirm note is the default');
chk(count(array_filter($oldS, fn($s) => strpos($s, 'SBI') !== false)) >= 12, 'the fixture holds the old SBI texts');
$bad = [];
foreach ($oldS as $p => $s) { if ($p === 'texts.helpline') continue; if (qm_no_sbi($s) !== ($nowS[$p] ?? null)) $bad[] = $p . ' => ' . qm_no_sbi($s); }
chk(!$bad, 'every shipped text is reworded into exactly today\'s default' . ($bad ? "\n         " . implode("\n         ", $bad) : ''));
/* an admin's own wording */
chk(qm_no_sbi('SBI gives 6%. Call SBI or visit SBI’s branch.') === 'The bank gives 6%. Call the bank or visit the bank’s branch.', 'own wording: sentence start "The bank", elsewhere "the bank"');
chk(qm_no_sbi('Bring your SBI passbook') === 'Bring your bank passbook' && qm_no_sbi('Open an SBI account') === 'Open a bank account' && qm_no_sbi('An SBI branch near you') === 'A bank branch near you', '"your SBI" / "an SBI" read "your bank" / "a bank"');
chk(qm_no_sbi('SBI loan terms') === 'Bank loan terms' && qm_no_sbi('Our SBI loan partner') === 'Our bank loan partner' && qm_no_sbi('SBI LOAN 90%') === 'BANK LOAN 90%', '"SBI loan" becomes "bank loan", capital at the start');
chk(qm_no_sbi('IFSC SBIN0064970') === 'IFSC SBIN0064970' && qm_no_sbi('No bank named here') === 'No bank named here', 'an IFSC and texts without SBI are left alone');

/* the saved settings on a database */
function fresh($saved) {
  $db = new PDO('sqlite::memory:'); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  $db->exec('CREATE TABLE settings(k TEXT PRIMARY KEY, v TEXT)');
  if ($saved !== null) $db->prepare("INSERT INTO settings(k,v) VALUES('qm_settings',?)")->execute([json_encode($saved, JSON_UNESCAPED_UNICODE)]);
  return $db;
}
$saved = QM_DEFAULTS; $saved['loan']['texts'] = $old['texts']; $saved['loan']['texts_small'] = $old['texts_small'];
$saved['loan']['texts']['sub'] = 'Our own sub-line, kept.';
$saved['loan']['texts']['who'][] = 'Bring your SBI passbook';
$saved['signoff'] = new stdClass(); /* an empty object elsewhere must stay an object */
$db = fresh($saved);
qm_loan_no_sbi($db);
$raw = $db->query("SELECT v FROM settings WHERE k='qm_settings'")->fetchColumn();
$got = json_decode($raw, true);
$T = $got['loan']['texts'];
chk(strpos(json_encode($got['loan'], JSON_UNESCAPED_UNICODE), 'SBI') === false && strpos($raw, QM_DEFAULTS['bank']['ifsc']) !== false, 'no SBI left in the saved loan texts (the company IFSC stays)');
chk(!array_key_exists('helpline', $T) && !array_key_exists('confirm', $T), 'saved helpline removed; the confirm note comes from the defaults');
chk($T['title'] === $new['texts']['title'] && $T['steps'][2]['d'] === $new['texts']['steps'][2]['d'] && $got['loan']['texts_small']['loan_label'] === 'BANK LOAN ({loan_pct}%)', 'shipped texts now read as the new defaults (title, steps, small-loan label)');
chk($T['sub'] === 'Our own sub-line, kept.' && end($T['who']) === 'Bring your bank passbook', 'an admin\'s own texts are kept (SBI in them reworded)');
chk(strpos($raw, '"signoff":{}') !== false && $got['bank']['ifsc'] === QM_DEFAULTS['bank']['ifsc'] && $got['company'] === QM_DEFAULTS['company'], 'the rest of the settings is untouched, empty objects stay objects');
chk($db->query("SELECT v FROM settings WHERE k='qm_no_sbi_v1'")->fetchColumn() === '1', 'flag set');
$db->exec("UPDATE settings SET v=replace(v, 'Bank loan terms', 'SBI loan terms') WHERE k='qm_settings'");
qm_loan_no_sbi($db);
chk(strpos($db->query("SELECT v FROM settings WHERE k='qm_settings'")->fetchColumn(), 'SBI loan terms') !== false, 'runs once');
$db = fresh(null); qm_loan_no_sbi($db);
chk($db->query("SELECT COUNT(*) FROM settings WHERE k='qm_settings'")->fetchColumn() == 0 && $db->query("SELECT v FROM settings WHERE k='qm_no_sbi_v1'")->fetchColumn() === '1', 'no saved settings: nothing written but the flag');
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
