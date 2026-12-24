<?php
// Sign-in wallpapers (owner 2026-12-06, "enable this to upload new sign in background wallpapers"; gallery picked):
// Settings › Company › Sign-in screen keeps up to 20 photos in uploads/ plus the built-in goldfish tank; admins add, switch on/off,
// set each photo's darkness and delete (to the Recycle bin, restored back into uploads/). The sign-in page (auth/status brand)
// gets the switched-on photos whose file is there. The single photo of before becomes the first wallpaper (v94).
// Usage: php tests/signin_walls_test.php http://localhost:8094 <path to data/crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$dbPath = $argv[2] ?? '';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/swjar_' . $name . '_' . getmypid() . '.txt']; }
function call($who, $m, $a, $body = null, $qs = '', $file = null) {
  global $base;
  $ch = curl_init("$base/api.php?m=$m&a=$a$qs");
  $h = ['X-Solarize: 1'];
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $who['jar'], CURLOPT_COOKIEFILE => $who['jar']]);
  if ($file !== null) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, ['file' => new CURLFile($file, 'image/png', basename($file))]); }
  elseif ($body !== null) { curl_setopt($ch, CURLOPT_POST, true); $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
  curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
  $txt = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  $j = json_decode((string)$txt, true); if (!is_array($j)) $j = ['_text' => $txt];
  $j['_code'] = $code; return $j;
}
function get_code($url) { $ch = curl_init($url); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_NOBODY => true]); curl_exec($ch); $c = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch); return $c; }

/* a real 1 x 1 PNG (no GD needed) */
$png = sys_get_temp_dir() . '/sw_' . getmypid() . '.png';
file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));

echo "Sign-in wallpapers\n";
$admin = actor('admin'); $sales = actor('sales'); $guest = actor('guest'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$un = 'wallseller' . random_int(1000, 9999);
$sid = (int)(call($admin, 'admin', 'user_save', ['name' => 'Wall Seller', 'username' => $un, 'role' => 'sales', 'active' => 1, 'password' => $pw])['id'] ?? 0);
chk($sid && call($sales, 'auth', 'login', ['username' => $un, 'password' => $pw])['_code'] === 200, 'a sales user signed in');

$brand = fn() => call($guest, 'auth', 'status')['brand'] ?? [];
$walls = fn() => call($admin, 'settings', 'walls');
/* start clean: delete anything an earlier run left */
foreach ($walls()['walls'] ?? [] as $w) call($admin, 'settings', 'wall_del', ['id' => $w['id']]);
call($admin, 'settings', 'wall_set', ['id' => 'tank', 'shown' => 1]);

$b = $brand();
chk(($b['tank'] ?? null) === true && ($b['walls'] ?? null) === [], 'nothing uploaded: the sign-in page gets the goldfish tank only');
chk(!array_key_exists('bg', $b), 'the old single-photo field is gone from the sign-in brand');

/* only an admin changes wallpapers */
chk(call($sales, 'settings', 'wall_add', null, '', $png)['_code'] === 403, 'a non-admin cannot add a wallpaper');
chk(call($guest, 'settings', 'wall_add', null, '', $png)['_code'] === 401, 'signed out: no upload');

/* add two */
$a1 = call($admin, 'settings', 'wall_add', null, '', $png);
chk($a1['_code'] === 200 && ($a1['wall']['id'] ?? 0) > 0, 'admin adds a wallpaper (the upload works again)');
$a2 = call($admin, 'settings', 'wall_add', null, '', $png);
$id1 = (int)($a1['wall']['id'] ?? 0); $id2 = (int)($a2['wall']['id'] ?? 0);
chk($id2 > $id1, 'a second wallpaper is added');
$l = $walls();
chk(count($l['walls'] ?? []) === 2 && $l['walls'][0]['id'] === $id1 && $l['walls'][0]['shown'] === 1 && $l['walls'][0]['dim'] === 35, 'listed oldest first, switched on, darkness 35');
chk(($l['max'] ?? 0) === 20, 'the limit is 20');
chk(($l['walls'][0]['added_by'] ?? '') === 'Boss', 'who added it is kept');
$u1 = (string)($l['walls'][0]['url'] ?? '');
chk(preg_match('~^uploads/login-bg-[0-9a-f]{10}\.png\?v=\d+$~', $u1) === 1, 'stored as uploads/login-bg-<random>.png with a version');
chk(get_code($base . '/' . $u1) === 200, 'the photo is served before sign-in');
$b = $brand();
chk(array_column($b['walls'] ?? [], 'id') === [$id1, $id2] && !array_key_exists('shown', $b['walls'][0]), 'the sign-in page gets both, oldest first');
chk(call($sales, 'settings', 'walls')['_code'] === 200, 'Settings readers can see the list');

/* switch, darkness */
chk(call($admin, 'settings', 'wall_set', ['id' => $id1, 'dim' => 90])['_code'] === 200 && $walls()['walls'][0]['dim'] === 80, 'darkness above 80 is stored as 80');
chk(call($admin, 'settings', 'wall_set', ['id' => $id1, 'dim' => -5])['_code'] === 200 && $walls()['walls'][0]['dim'] === 0, 'darkness below 0 is stored as 0');
chk(call($admin, 'settings', 'wall_set', ['id' => $id1, 'dim' => 'dark'])['_code'] === 400, 'darkness must be a number');
chk(call($admin, 'settings', 'wall_set', ['id' => $id1])['_code'] === 400, 'nothing to change is refused');
chk(call($sales, 'settings', 'wall_set', ['id' => $id1, 'shown' => 0])['_code'] === 403, 'a non-admin cannot switch one off');
call($admin, 'settings', 'wall_set', ['id' => $id1, 'shown' => 0]);
chk(array_column($brand()['walls'] ?? [], 'id') === [$id2], 'switched off: left out of the sign-in page');
chk(count($walls()['walls']) === 2 && $walls()['walls'][0]['shown'] === 0, 'but still in the Settings list, marked off');
call($admin, 'settings', 'wall_set', ['id' => 'tank', 'shown' => 0]);
chk(($brand()['tank'] ?? null) === false, 'the goldfish tank can be switched off');
call($admin, 'settings', 'wall_set', ['id' => $id1, 'shown' => 1]);
chk(call($admin, 'settings', 'wall_set', ['id' => 999999, 'shown' => 1])['_code'] === 404, 'an unknown wallpaper is 404');

/* the pictures of the day (owner 2026-12-24): on from the start, on or off only, admin only; the rest stays as it was */
chk(($brand()['nature'] ?? null) === true && ($walls()['nature'] ?? null) === true, 'the nature pictures are on from the start');
chk(call($sales, 'settings', 'wall_set', ['id' => 'nature', 'shown' => 0])['_code'] === 403, 'a non-admin cannot switch them off');
call($admin, 'settings', 'wall_set', ['id' => 'nature', 'shown' => 0]); $b = $brand();
chk($b['nature'] === false && $b['tank'] === false && count($b['walls']) === 2, 'switched off; the tank switch and the wallpapers are untouched');
call($admin, 'settings', 'save', ['key' => 'login', 'value' => ['tagline' => 'x', 'nature' => 1]]);
chk(($brand()['nature'] ?? null) === false, 'saving the tagline leaves the switch alone');
call($admin, 'settings', 'wall_set', ['id' => 'nature', 'shown' => 1]);
/* the tagline save keeps the tank switch */
call($admin, 'settings', 'save', ['key' => 'login', 'value' => ['tagline' => '  Max speed CRM  ', 'tank' => 1, 'bg' => 'x.png']]);
$b = $brand();
chk(($b['tagline'] ?? '') === 'Max speed CRM' && ($b['tank'] ?? null) === false, 'saving the tagline trims it and leaves the tank switch alone');
call($admin, 'settings', 'wall_set', ['id' => 'tank', 'shown' => 1]);

/* a file removed by hand */
if ($dbPath) {
  $root = dirname(dirname($dbPath)); $f2 = basename(parse_url($walls()['walls'][1]['url'], PHP_URL_PATH));
  rename("$root/uploads/$f2", "$root/uploads/$f2.away");
  chk(array_column($brand()['walls'] ?? [], 'id') === [$id1], 'a wallpaper whose file is missing is left out (no broken background)');
  rename("$root/uploads/$f2.away", "$root/uploads/$f2");
}

/* delete → Recycle bin → restore */
$f1 = basename(parse_url($walls()['walls'][0]['url'], PHP_URL_PATH));
chk(call($sales, 'settings', 'wall_del', ['id' => $id1])['_code'] === 403, 'a non-admin cannot delete');
$d = call($admin, 'settings', 'wall_del', ['id' => $id1]);
chk($d['_code'] === 200 && ($d['trash_id'] ?? 0) > 0, 'admin deletes a wallpaper');
chk(array_column($walls()['walls'], 'id') === [$id2], 'gone from the list');
chk(get_code("$base/uploads/$f1") === 404, 'its file left uploads/');
$t = array_values(array_filter(call($admin, 'trash', 'list')['rows'] ?? [], fn($x) => (int)$x['id'] === (int)$d['trash_id']))[0] ?? null;
chk($t && $t['kind'] === 'Sign-in wallpaper', 'it is in the Recycle bin as "Sign-in wallpaper"');
chk($t && preg_match('~^Wallpaper added \d\d [A-Z][a-z]{2} \d{4} by Boss$~', (string)$t['label']) === 1, 'labelled with the day it was added and by whom, not the file name');
chk(call($admin, 'trash', 'restore', ['id' => $d['trash_id']])['_code'] === 200, 'restored from the Recycle bin');
chk(array_column($walls()['walls'], 'id') === [$id1, $id2], 'back in the list with its own id');
chk(get_code("$base/uploads/$f1") === 200, 'its file is back in uploads/');

/* at most 20 */
for ($i = count($walls()['walls']); $i < 20; $i++) call($admin, 'settings', 'wall_add', null, '', $png);
chk(count($walls()['walls']) === 20, '20 wallpapers');
$x = call($admin, 'settings', 'wall_add', null, '', $png);
chk($x['_code'] === 400 && stripos((string)($x['error'] ?? ''), 'delete one first') !== false, 'the 21st is refused');
chk(call($admin, 'settings', 'wall_add', null, '', __FILE__)['_code'] === 400, 'a non-image is refused');

/* the single photo of before becomes the first wallpaper (v94), once */
if ($dbPath) {
  foreach ($walls()['walls'] as $w) call($admin, 'settings', 'wall_del', ['id' => $w['id']]);
  $root = dirname(dirname($dbPath)); copy($png, "$root/uploads/login-bg-old0000aa.png");
  $db = new PDO('sqlite:' . $dbPath); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->exec('PRAGMA busy_timeout=5000');
  $db->prepare("INSERT INTO settings(k,v) VALUES('login',?) ON CONFLICT(k) DO UPDATE SET v=excluded.v")->execute([json_encode(['bg' => 'login-bg-old0000aa.png', 'tagline' => 'Old tag', 'dim' => 50])]);
  $db->exec('PRAGMA user_version=93'); $db = null;
  $b = $brand();
  $w = $walls()['walls'] ?? [];
  chk(count($w) === 1 && str_starts_with($w[0]['url'], 'uploads/login-bg-old0000aa.png') && $w[0]['dim'] === 50 && $w[0]['shown'] === 1, 'the old photo is wallpaper #1 with its darkness');
  chk(($b['tagline'] ?? '') === 'Old tag' && ($b['tank'] ?? null) === true, 'the tagline is kept and the tank stays on');
  $db = new PDO('sqlite:' . $dbPath); $v = json_decode($db->query("SELECT v FROM settings WHERE k='login'")->fetchColumn(), true); $db->exec('PRAGMA user_version=93'); $db = null;
  chk(!array_key_exists('bg', $v) && !array_key_exists('dim', $v), 'the old fields are cleared');
  $brand();
  chk(count($walls()['walls']) === 1, 'running the upgrade again adds nothing');
  foreach ($walls()['walls'] as $w) call($admin, 'settings', 'wall_del', ['id' => $w['id']]);
}

@unlink($png); foreach (['admin', 'sales', 'guest'] as $n) @unlink(sys_get_temp_dir() . "/swjar_{$n}_" . getmypid() . '.txt');
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
