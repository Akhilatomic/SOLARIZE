<?php
// The side menu (owner, 2026-12-29): everyone's own pages on top (user/nav_save) and the numbers that come with the presence check.
// Usage: php tests/nav_test.php http://localhost:8094
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/nvjar_' . $name . '_' . getmypid() . '.txt']; }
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


echo "Side menu: my pages and numbers\n";
$ad = actor('admin'); $pw = 'Sunny2026pass';
$r = call($ad, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($ad, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
$id = (int)(call($ad, 'admin', 'user_save', ['name' => 'Menu Person', 'username' => 'nvperson', 'role' => 'sales', 'active' => 1, 'can_claim' => 1, 'password' => 'Rainy2026pass'])['id'] ?? 0);
$s = actor('s'); call($s, 'auth', 'login', ['username' => 'nvperson', 'password' => 'Rainy2026pass']);
$nav = fn($w) => call($w, 'auth', 'status')['user']['nav'] ?? null; $save = fn($p) => call($s, 'user', 'nav_save', ['pages' => $p]);
$was = $nav($ad);
chk($id > 0 && $nav($s) === null, 'nothing chosen: the usual pages');
chk($save(['dashboard', 'quotes', 's:loans', 'quotes'])['_code'] === 200 && $nav($s) === ['dashboard', 'quotes', 's:loans'], 'own pages kept with the login, each once');
chk($nav($ad) === $was, "nobody else's menu changes");
foreach ([['<b>'], [['x']], array_fill(0, 11, 'leads'), 'leads'] as $bad) chk($save($bad)['_code'] >= 400 && $nav($s) === ['dashboard', 'quotes', 's:loans'], 'refused: ' . json_encode($bad));
chk($save([])['_code'] === 200 && $nav($s) === [], 'none on top is a choice too'); chk($save(null)['_code'] === 200 && $nav($s) === null, 'back to the usual pages');
$cnt = fn($w) => call($w, 'user', 'presence', null, '&nav=1')['nav'] ?? null; $c0 = $cnt($s);
chk($c0 === ['tasks' => 0, 'survey' => 0] && !isset(call($s, 'user', 'presence')['nav']), 'numbers only when asked for');
foreach ([[date('Y-m-d'), $id], [date('Y-m-d', strtotime('+3 days')), $id]] as $i => [$d, $u]) { $x = call($ad, 'tasks', 'save', ['title' => "Menu task $i", 'assigned_to' => $u, 'due_date' => $d, 'priority' => 'Normal']); chk($x['_code'] === 200, 'task made ' . ($x['error'] ?? '')); }
chk($cnt($s)['tasks'] === 1, 'the task due today counts, the later one does not');
chk(call(actor('nobody'), 'user', 'nav_save', ['pages' => ['leads']])['_code'] === 401, 'signed out: refused');
echo "\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
