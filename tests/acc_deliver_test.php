<?php
// Project cost sheet: Delivered / Not delivered per material line (delivered, delivered_on), kept by cost_save and sent back by ac_cost.
// Usage: php tests/acc_deliver_test.php http://localhost:8094
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/dljar_' . $name . '_' . getmypid() . '.txt']; }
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

echo "Project cost sheet: Delivered\n";
$admin = actor('admin'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$cid = (int)(call($admin, 'customers', 'save', ['name' => 'Test Person Dl', 'phone' => '9000000091'])['id'] ?? 0);
$pid = (int)(call($admin, 'projects', 'save', ['customer_id' => $cid, 'title' => 'Roof 3 kW', 'kw' => 3, 'cost' => 180000, 'stage' => 'New'])['id'] ?? 0);
chk($cid > 0 && $pid > 0, 'customer and project created');

$L = fn($g, $n, $extra = []) => array_merge(['grp' => $g, 'name' => $n, 'qty' => 2, 'unit' => 'Nos', 'rate' => 100, 'gst' => 5], $extra);
$byName = fn($r) => array_column($r['lines'] ?? [], null, 'name');
$get = fn() => call($admin, 'acc', 'ac_cost', null, "&project_id=$pid");

$s = call($admin, 'acc', 'cost_save', ['project_id' => $pid, 'lines' => [
  $L('Solar panels', 'Test Panel Dl', ['bought' => 1, 'bought_on' => '2026-11-28', 'delivered' => 1, 'delivered_on' => '2026-12-02']),
  $L('Structure & supports', 'Test Rail Dl', ['delivered' => 1, 'delivered_on' => '2026-12-01']),
  $L('Earthing & lightning protection', 'Test Earth Dl'),
  $L('Services and charges', 'Test Labour Dl', ['delivered' => 1, 'delivered_on' => '2026-12-01']),
]]);
chk($s['_code'] === 200, 'a sheet with delivered lines saves');
$b = $byName($get());
chk(($b['Test Panel Dl']['delivered'] ?? null) === 1 && ($b['Test Panel Dl']['delivered_on'] ?? '') === '2026-12-02', 'a delivered line comes back Delivered with its day (as an integer flag)');
chk(($b['Test Panel Dl']['bought'] ?? 0) === 1, 'purchased and delivered are kept side by side');
chk(($b['Test Rail Dl']['delivered'] ?? 0) === 1 && ($b['Test Rail Dl']['bought'] ?? 1) === 0, 'a material can be delivered before it is marked purchased');
chk(($b['Test Earth Dl']['delivered'] ?? null) === 0 && ($b['Test Earth Dl']['delivered_on'] ?? null) === '', 'a line not marked is Not delivered, no day');
chk(($b['Test Labour Dl']['delivered'] ?? null) === 0 && ($b['Test Labour Dl']['delivered_on'] ?? null) === '', 'a service is never delivered (flag and day dropped)');

$e = call($admin, 'acc', 'cost_save', ['project_id' => $pid, 'lines' => [$L('Solar panels', 'Test Panel Dl', ['delivered' => 1])]]);
chk($e['_code'] === 400 && stripos((string)($e['error'] ?? ''), 'delivery date') !== false, 'Delivered without a day is refused');
$e = call($admin, 'acc', 'cost_save', ['project_id' => $pid, 'lines' => [$L('Solar panels', 'Test Panel Dl', ['delivered' => 1, 'delivered_on' => '2026-02-30'])]]);
chk($e['_code'] === 400 && stripos((string)($e['error'] ?? ''), 'not a valid date') !== false, 'an impossible delivery day is refused');
$b = $byName($get());
chk(count($b) === 4 && ($b['Test Rail Dl']['delivered'] ?? 0) === 1, 'a refused save changes nothing');

/* Undo: delivered 0 clears the day, even when the browser still sends it */
$lines = array_map(fn($l) => $l['name'] === 'Test Rail Dl' ? array_merge($l, ['delivered' => 0]) : $l, $get()['lines']);
chk(call($admin, 'acc', 'cost_save', ['project_id' => $pid, 'lines' => $lines])['_code'] === 200, 'the sheet saves with one line put back');
$b = $byName($get());
chk(($b['Test Rail Dl']['delivered'] ?? 1) === 0 && ($b['Test Rail Dl']['delivered_on'] ?? 'x') === '', 'Undo puts a line back to Not delivered and clears its day');
chk(($b['Test Panel Dl']['delivered_on'] ?? '') === '2026-12-02', 'saving the sheet again keeps the other lines delivered');

echo "  $pass ok, $fail FAIL\n";
exit($fail ? 1 : 0);
