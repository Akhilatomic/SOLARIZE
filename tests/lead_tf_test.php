<?php
// Leads: KSEB consumer number + transformer feasibility (owner 2026-12-13: "we need to confirm transformer capacity is available before
// proceeding"). Saved on the lead (api/plant.php lead_tf_save), kept by a save from a page opened before the change, stamped with who
// checked it and when, masked like the phone on a lead you cannot work on, and copied to the customer on conversion.
// Usage: php tests/lead_tf_test.php http://localhost:8094 <path to data/crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/ltfjar_' . $name . '_' . getmypid() . '.txt']; }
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
$get = fn($who, $id) => call($who, 'leads', 'get', null, '&id=' . $id);
$inList = function ($who, $id) { foreach (call($who, 'leads', 'list') as $l) if (is_array($l) && (int)($l['id'] ?? 0) === $id) return $l; return null; };

echo "Leads: KSEB consumer no. + transformer feasibility\n";
$admin = actor('admin'); $s1 = actor('sales'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$uid = (int)(call($admin, 'admin', 'user_save', ['name' => 'Sales Tf', 'username' => 'salestf', 'role' => 'sales', 'active' => 1, 'can_claim' => 1, 'password' => $pw])['id'] ?? 0);
chk($uid && call($s1, 'auth', 'login', ['username' => 'salestf', 'password' => $pw])['_code'] === 200, 'a sales user signed in');
$bossName = 'Boss';

/* new lead with the three fields */
$a = (int)(call($admin, 'leads', 'save', ['name' => 'Tf Lead A', 'phone' => '9000022201', 'lead_type' => 'office', 'kw' => 5,
  'consumer_no' => '1146 0900 00077', 'tf_status' => 'yes', 'tf_kw' => '12.50'])['id'] ?? 0);
$l = $get($admin, $a);
chk($a && $l['consumer_no'] === '1146090000077', 'consumer no. saved without the spaces');
chk($l['tf_status'] === 'yes' && $l['tf_kw'] === '12.5', 'transformer: capacity available, 12.5 kW left');
chk(preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d$/', (string)$l['tf_on']) === 1 && $l['tf_by'] === $bossName, 'the check is stamped with when and by whom');
$on = $l['tf_on'];

/* a page opened before this change sends none of the keys: nothing is lost */
call($admin, 'leads', 'save', ['id' => $a, 'name' => 'Tf Lead A', 'phone' => '9000022201', 'lead_type' => 'office', 'kw' => 5, 'remark' => 'old page']);
$l = $get($admin, $a);
chk($l['consumer_no'] === '1146090000077' && $l['tf_status'] === 'yes' && $l['tf_kw'] === '12.5', 'a save without the new fields keeps them');
chk($l['remark'] === 'old page' && $l['tf_on'] === $on, '...and the check stamp is unchanged');

/* other values: stays, cleaned, cleared */
call($admin, 'leads', 'save', ['id' => $a] + $l + ['remark' => 'same check']);
chk($get($admin, $a)['tf_on'] === $on, 're-saving the same check keeps the old stamp');
call($admin, 'leads', 'save', ['id' => $a, 'name' => 'Tf Lead A', 'lead_type' => 'office', 'consumer_no' => '1146090000077', 'tf_status' => 'maybe', 'tf_kw' => 'lots']);
$l = $get($admin, $a);
chk($l['tf_status'] === '' && $l['tf_kw'] === '', 'an unknown status and a kW that is no number are saved blank');
chk($l['tf_on'] === '' && $l['tf_by'] === '', 'a check cleared back to "not checked" has no stamp');
call($admin, 'leads', 'save', ['id' => $a, 'name' => 'Tf Lead A', 'lead_type' => 'office', 'consumer_no' => '1146090000077', 'tf_status' => 'no', 'tf_kw' => '0']);
$l = $get($admin, $a);
chk($l['tf_status'] === 'no' && $l['tf_kw'] === '0' && $l['tf_on'] !== '', '0 kW stays 0 (not blank) and is stamped');
call($admin, 'leads', 'save', ['id' => $a, 'name' => 'Tf Lead A', 'lead_type' => 'office', 'consumer_no' => '1146090000077', 'tf_status' => 'yes', 'tf_kw' => '-3']);
chk($get($admin, $a)['tf_kw'] === '', 'a negative kW is saved blank');

/* someone who cannot work on the lead sees only the last 4 digits */
$b = (int)(call($admin, 'leads', 'save', ['name' => 'Tf Lead B', 'phone' => '9000022202', 'lead_type' => 'office', 'consumer_no' => '1146090000088'])['id'] ?? 0);
$lb = $inList($s1, $b);
chk($lb && (int)($lb['masked'] ?? 0) === 1 && $lb['consumer_no'] === '•••••••••0088', 'an unclaimed lead shows the consumer no. masked to the last 4 digits');
chk($inList($admin, $b)['consumer_no'] === '1146090000088', 'the admin sees it in full');
$r = call($s1, 'leads', 'claim', ['id' => $b]);
chk($get($s1, $b)['consumer_no'] === '1146090000088', 'after claiming it the sales user sees it in full');

/* conversion: the consumer no. goes to the customer with its KSEB offices */
call($admin, 'leads', 'save', ['id' => $a, 'name' => 'Tf Lead A', 'phone' => '9000022201', 'lead_type' => 'office', 'consumer_no' => '1146090000077', 'tf_status' => 'yes', 'tf_kw' => '12']);
$cid = (int)(call($admin, 'leads', 'convert', ['id' => $a])['customer_id'] ?? 0);
$c = $cid ? call($admin, 'customers', 'get', null, '&id=' . $cid) : [];
chk($cid && ($c['consumer_no'] ?? '') === '1146090000077', 'converted: the customer has the consumer no.');
chk(($c['kseb_section'] ?? '') === 'Adoor' && ($c['kseb_circle'] ?? '') === 'Pathanamthitta', '...and its KSEB section and circle from the number');
$c2 = (int)(call($admin, 'leads', 'convert', ['id' => (int)(call($admin, 'leads', 'save', ['name' => 'Tf Lead C', 'phone' => '9000022203', 'lead_type' => 'office'])['id'] ?? 0)])['customer_id'] ?? 0);
$cu2 = $c2 ? call($admin, 'customers', 'get', null, '&id=' . $c2) : [];
chk((int)($cu2['id'] ?? 0) === $c2 && (string)($cu2['consumer_no'] ?? '') === '', 'a lead without a consumer no. converts as before');

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
