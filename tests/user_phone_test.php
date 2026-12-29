<?php
// A phone number for each user (owner, 2026-12-29: "add option to add phone number of each users"): Users > Edit user / New user, admin only.
// Usage: php tests/user_phone_test.php http://localhost:8094
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/upjar_' . $name . '_' . getmypid() . '.txt']; }
function call($who, $m, $a, $body = null, $qs = '') {
  global $base;
  $ch = curl_init("$base/api.php?m=$m&a=$a$qs");
  $h = ['X-Solarize: 1'];
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $who['jar'], CURLOPT_COOKIEFILE => $who['jar'], CURLOPT_TIMEOUT => 60]);
  if ($body !== null) { curl_setopt($ch, CURLOPT_POST, true); $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
  curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
  $txt = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  $j = json_decode((string)$txt, true); if (!is_array($j)) $j = ['_text' => $txt];
  $j['_code'] = $code; return $j;
}

echo "Users: phone number\n";
$admin = actor('admin'); $s = actor('s'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
$u = ['name' => 'Phone Person', 'username' => 'upperson', 'role' => 'sales', 'active' => 1, 'can_claim' => 1];
$get = function ($id) use ($admin) { $l = call($admin, 'admin', 'users'); foreach ($l as $x) if (is_array($x) && (int)($x['id'] ?? 0) === $id) return $x['phone']; return null; };
$save = fn($more) => call($admin, 'admin', 'user_save', $more + $u);
$id = (int)($save(['password' => 'Rainy2026pass', 'phone' => '+91 98470 12345'])['id'] ?? 0);
chk($id > 0 && $get($id) === '9847012345', 'a new user with a phone number, kept as 10 digits');
$save(['id' => $id, 'phone' => '098470 55555']); chk($get($id) === '9847055555', 'changed in Edit user');
$save(['id' => $id]); chk($get($id) === '9847055555', 'a page that does not send the number leaves it as it is');
foreach (['12345', '98470123456', 'call me', '9847012345 / 9847012346'] as $bad) { $r = $save(['id' => $id, 'phone' => $bad, 'name' => 'Changed']); chk($r['_code'] >= 400 && $get($id) === '9847055555', "refused: $bad"); }
$save(['id' => $id, 'phone' => '+971 50 123 4567']); chk($get($id) === '+971501234567', 'a number abroad keeps its country code');
$save(['id' => $id, 'phone' => '+971501234567']); chk($get($id) === '+971501234567', 'and saving again changes nothing');
$save(['id' => $id, 'phone' => '']); chk($get($id) === '', 'emptied');
$n2 = (int)($save(['username' => 'upperson2', 'password' => 'Rainy2026pass'])['id'] ?? 0); chk($n2 > 0 && $get($n2) === '', 'a user without a number');
$s = actor('s'); call($s, 'auth', 'login', ['username' => 'upperson', 'password' => 'Rainy2026pass']);
chk(call($s, 'admin', 'users')['_code'] === 403 && call($s, 'admin', 'user_save', ['id' => $id, 'phone' => '9847000000'] + $u)['_code'] === 403 && $get($id) === '', 'only the admin sees and changes the numbers');
echo "\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
