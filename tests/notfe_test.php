<?php
// NOT-Fe page (api/notfe.php): leads without transformer capacity wait there, are checked again, the customer is told, back to Leads.
// Usage: php tests/notfe_test.php http://localhost:8094 <path to data/crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/nfjar_' . $name . '_' . getmypid() . '.txt']; }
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

echo "NOT-Fe: leads without transformer capacity\n";
$admin = actor('admin'); $s1 = actor('s1'); $s2 = actor('s2'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$db = new PDO('sqlite:' . $argv[2]); $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC); $db->exec('PRAGMA busy_timeout=5000');
$ids = []; foreach (['nfone' => $s1, 'nftwo' => $s2] as $u => $who) { $ids[$u] = (int)(call($admin, 'admin', 'user_save', ['name' => 'Sales ' . $u, 'username' => $u, 'role' => 'sales', 'active' => 1, 'can_claim' => 1, 'password' => $pw])['id'] ?? 0); call($who, 'auth', 'login', ['username' => $u, 'password' => $pw]); }
$lead = fn($id) => $db->query('SELECT * FROM leads WHERE id=' . (int)$id)->fetch();
$on = function ($who, $id) { foreach (call($who, 'notfe', 'list')['rows'] ?? [] as $l) if ((int)$l['id'] === (int)$id) return $l; return null; };

/* move a lead */
$a = (int)call($s1, 'leads', 'save', ['name' => 'Nofe One', 'phone' => '9000033301', 'lead_type' => 'office', 'location' => 'Demo Nagar', 'remark' => 'keep me'])['id'];
$d = ['id' => $a, 'name' => 'Nofe One', 'phone' => '9000033301', 'consumer_no' => '1146 5330 11286', 'location' => 'Demo Nagar', 'pincode' => '695 541', 'kseb_section' => '', 'transformer' => 'Demo Junction TR'];
chk(call($s2, 'notfe', 'save', $d)['_code'] >= 403, 'someone else cannot move a lead that is locked to a colleague');
chk(call($s1, 'notfe', 'save', ['pincode' => '12'] + $d)['_code'] === 400 && call($s1, 'notfe', 'save', ['phone' => ''] + $d)['_code'] === 400 && !(int)$lead($a)['nofeas'], 'a wrong PIN code or no phone number is refused, nothing moves');
$r = call($s1, 'notfe', 'save', $d); $l = $lead($a);
chk($r['_code'] === 200 && (int)$l['nofeas'] === 1 && $l['tf_status'] === 'no' && $l['tf_kw'] === '0' && $l['tf_on'] !== '', 'the lead is moved: no capacity, checked now');
chk($l['consumer_no'] === '1146533011286' && $l['pincode'] === '695541' && $l['transformer'] === 'Demo Junction TR' && $l['kseb_section'] === 'Chullimanoor', 'details kept; the section comes from the consumer number');
chk($l['remark'] === 'keep me' && $l['status'] === 'New' && (int)$l['assigned_to'] === $ids['nfone'], 'its remark, status and holder stay');
chk($on($s1, $a) !== null && $on($admin, $a) !== null && $on($s2, $a) === null, 'seen by its holder and the admin, not by others');
call($s1, 'leads', 'save', ['id' => $a, 'name' => 'Nofe One', 'phone' => '9000033301', 'lead_type' => 'office', 'consumer_no' => '1146533011286', 'tf_status' => 'no', 'tf_kw' => '0']);
$l = $lead($a); chk((int)$l['nofeas'] === 1 && $l['transformer'] === 'Demo Junction TR', 'saving the lead window leaves it on the page with its details');

$od = fn() => (int)(call($admin, 'dashboard', '')['overdue_leads'] ?? call($admin, 'dashboard', '')['overdue'] ?? -1);
$od0 = $od(); $db->exec("UPDATE leads SET appt='2026-01-01' WHERE id=$a"); $od1 = $od(); $db->exec("UPDATE leads SET nofeas=0 WHERE id=$a"); $od2 = $od(); $db->exec("UPDATE leads SET nofeas=1, appt='' WHERE id=$a");
chk($od0 >= 0 && $od1 === $od0 && $od2 === $od0 + 1, 'an overdue appointment is not counted on the dashboard while the lead is on NOT-Fe');

/* the claim clock stands still there */
$db->exec("UPDATE leads SET added_by='meta', claimed_at='2020-01-01 00:00:00' WHERE id=$a"); $db->exec("INSERT OR REPLACE INTO settings(k,v) VALUES('hk_last','0')"); call($s1, 'leads', 'list');
chk((int)$lead($a)['assigned_to'] === $ids['nfone'], 'a claimed lead does not unlock while it waits');

/* checks, told, back */
chk(call($s1, 'notfe', 'told', ['id' => $a])['_code'] === 400, 'the customer cannot be marked informed while there is no capacity');
$db->exec("UPDATE leads SET tf_on='2026-01-01 10:00' WHERE id=$a"); call($s1, 'notfe', 'check', ['id' => $a, 'ok' => 0]);
chk(substr($lead($a)['tf_on'], 0, 4) !== '' && $lead($a)['tf_on'] > '2026-01-01 10:00' && $lead($a)['tf_status'] === 'no', 'still no capacity: only the check date moves');
chk(call($s1, 'notfe', 'check', ['id' => $a, 'ok' => 1, 'kw' => '-2'])['_code'] === 400, 'a negative kW is refused');
$nn = fn() => (int)$db->query("SELECT COUNT(*) FROM notifs WHERE lead_id=$a AND user_id=" . $ids['nfone'] . " AND text LIKE 'Transformer capacity%'")->fetchColumn();
call($admin, 'notfe', 'check', ['id' => $a, 'ok' => 1, 'kw' => '7.50']);
chk($lead($a)['tf_status'] === 'yes' && $lead($a)['tf_kw'] === '7.5' && $nn() === 1, 'capacity found by the admin: 7.5 kW, and the holder gets a bell');
call($s1, 'notfe', 'told', ['id' => $a]); chk($on($s1, $a)['nf_told'] !== '' && $on($s1, $a)['nf_told_by'] === 'Sales nfone', 'marked as informed, by whom');
call($s1, 'notfe', 'check', ['id' => $a, 'ok' => 0]); chk($lead($a)['nf_told'] === '', 'no capacity again: it waits again');
call($s1, 'notfe', 'check', ['id' => $a, 'ok' => 1]); chk(call($s1, 'notfe', 'back', ['id' => $a])['_code'] === 200 && !(int)$lead($a)['nofeas'] && $on($s1, $a) === null, 'back to Leads');
call($s1, 'leads', 'list'); chk((int)$lead($a)['assigned_to'] === $ids['nfone'], '...with a fresh claim clock');
chk(call($s1, 'notfe', 'back', ['id' => $a])['_code'] === 409, 'a lead that is not there is refused');

/* a new customer typed in there; Recycle bin; conversion */
$n = call($s1, 'notfe', 'save', ['name' => 'Nofe Two', 'phone' => '9000033302', 'kseb_section' => 'Demo Section', 'transformer' => 'TR 2', 'lead_type' => 'own']); $b = (int)($n['id'] ?? 0);
chk($b && (int)$lead($b)['nofeas'] === 1 && (int)$lead($b)['assigned_to'] === $ids['nfone'] && $lead($b)['lead_type'] === 'own', 'a new customer becomes a lead on the page, held by who typed it');
call($s1, 'leads', 'delete', ['id' => $b]); chk($on($s1, $b) === null, 'deleted with the lead');
$tid = (int)$db->query("SELECT id FROM trash WHERE label LIKE 'Nofe Two%' ORDER BY id DESC")->fetchColumn(); call($admin, 'trash', 'restore', ['id' => $tid]);
chk(($on($admin, $b)['transformer'] ?? '') === 'TR 2', 'restored from the Recycle bin with its details');
$c = (int)(call($s1, 'leads', 'convert', ['id' => $a, 'plant_cost' => '100000', 'no_quote' => 1])['customer_id'] ?? 0);
$cu = $c ? $db->query("SELECT * FROM customers WHERE id=$c")->fetch() : [];
chk(($cu['transformer'] ?? '') === 'Demo Junction TR' && ($cu['pincode'] ?? '') === '695541' && ($cu['kseb_section'] ?? '') === 'Chullimanoor', 'as a customer it keeps the transformer, PIN code and section');
chk(call(actor('out'), 'notfe', 'list')['_code'] === 401, 'signed out: refused');
echo "\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
