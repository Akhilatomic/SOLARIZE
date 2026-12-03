<?php
// Team discussions: the type of a discussion (Follow up, Subsidy process, Material status, Documentation, ...), kept with it, changeable
// while it is open by whoever may end it (the starter, an admin, anyone who can edit customers), and sent with every bell line and
// app alert about it (each type has its own colour).
// Usage: php tests/disc_type_test.php http://localhost:8094
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/dtjar_' . $name . '_' . getmypid() . '.txt']; }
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

echo "Discussions: type of discussion\n";
$admin = actor('admin'); $sales = actor('sales'); $acct = actor('acct'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$un = 'typoseller' . random_int(1000, 9999);
$sid = (int)(call($admin, 'admin', 'user_save', ['name' => 'Typo Seller', 'username' => $un, 'role' => 'sales', 'active' => 1, 'password' => $pw])['id'] ?? 0);
chk($sid && call($sales, 'auth', 'login', ['username' => $un, 'password' => $pw])['_code'] === 200, 'second user signed in');
$ua = 'typoacct' . random_int(1000, 9999); /* accounts: reads customers, cannot edit them */
$aid = (int)(call($admin, 'admin', 'user_save', ['name' => 'Typo Accounts', 'username' => $ua, 'role' => 'accounts', 'active' => 1, 'password' => $pw])['id'] ?? 0);
chk($aid && call($acct, 'auth', 'login', ['username' => $ua, 'password' => $pw])['_code'] === 200, 'an accounts user signed in');
$cid = (int)(call($admin, 'customers', 'save', ['name' => 'Disc Type Test', 'phone' => '9' . random_int(100000000, 999999999)])['id'] ?? 0);
chk($cid > 0, 'customer created');
$thread = fn($who) => call($who, 'disc', 'thread', null, "&customer_id=$cid");
$open = fn($who) => array_values(array_filter($thread($who)['discussions'] ?? [], fn($d) => $d['status'] === 'Open'))[0] ?? null;

/* an unknown type is refused and starts nothing */
$e = call($admin, 'disc', 'post', ['customer_id' => $cid, 'body' => 'Hello', 'type' => 'gossip']);
chk($e['_code'] === 400 && stripos((string)($e['error'] ?? ''), 'type of discussion') !== false, 'an unknown type is refused');
chk($open($admin) === null, 'a refused start leaves no discussion behind');

/* started as Subsidy process: kept, shown in the summary, sent with the bell line */
$s = call($admin, 'disc', 'post', ['customer_id' => $cid, 'body' => 'PM Surya Ghar portal stuck at inspection', 'mentions' => [$sid], 'topic' => 'Portal', 'type' => 'subsidy']);
chk($s['_code'] === 200, 'a discussion starts with a type');
$d = $open($admin);
chk($d && $d['type'] === 'subsidy' && $d['topic'] === 'Portal', 'its type is kept beside its topic');
$sum = array_values(array_filter(call($admin, 'disc', 'summary')['customers'] ?? [], fn($x) => (int)$x['customer_id'] === $cid));
chk(($sum[0]['type'] ?? '') === 'subsidy', 'the customers list summary carries the type (live toasts name it)');
$bell = array_values(array_filter(call($sales, 'disc', 'notifs')['rows'] ?? [], fn($x) => (int)$x['customer_id'] === $cid && $x['kind'] === 'mention'));
chk(count($bell) === 1 && ($bell[0]['disc_type'] ?? '') === 'subsidy', 'the bell line of the tag carries the type (its colour)');

/* a later message ignores a type: the open discussion keeps its own */
call($sales, 'disc', 'post', ['customer_id' => $cid, 'body' => 'I will call the inspector', 'type' => 'payment']);
$bell = array_values(array_filter(call($admin, 'disc', 'notifs')['rows'] ?? [], fn($x) => (int)$x['customer_id'] === $cid && $x['kind'] === 'reply')); /* before opening it: opening marks it read */
chk(count($bell) >= 1 && ($bell[0]['disc_type'] ?? '') === 'subsidy', 'the reply alert carries the type too');
chk(($open($admin)['type'] ?? '') === 'subsidy', 'a reply does not change the type');

/* the Android app alert names the type in its title */
$app = call($sales, 'app', 'poll', null, '&lead=-1&notif=0');
$al = array_values(array_filter($app['alerts'] ?? [], fn($x) => (int)$x['customer_id'] === $cid && $x['kind'] === 'mention'));
chk(count($al) === 1 && strpos($al[0]['title'], 'Subsidy process') === 0, 'the phone app alert title starts with the type');

/* change of type: only who may end it (the starter, an admin, anyone who can edit customers), only while it is open */
$did = (int)$d['id'];
$e = call($acct, 'disc', 'retype', ['id' => $did, 'type' => 'docs']);
chk($e['_code'] === 403, 'someone who only reads customers cannot change its type');
$e = call($sales, 'disc', 'retype', ['id' => $did, 'type' => 'install']);
chk($e['_code'] === 200 && ($open($admin)['type'] ?? '') === 'install', 'a teammate who edits customers can (the same people as End discussion)');
$e = call($admin, 'disc', 'retype', ['id' => $did, 'type' => 'nonsense']);
chk($e['_code'] === 400, 'an unknown type is refused on a change');
$e = call($admin, 'disc', 'retype', ['id' => $did, 'type' => 'docs']);
chk($e['_code'] === 200 && ($open($admin)['type'] ?? '') === 'docs', 'the starter changes it to Documentation');
call($admin, 'disc', 'end', ['id' => $did, 'note' => 'Uploaded']);
$e = call($admin, 'disc', 'retype', ['id' => $did, 'type' => 'follow']);
chk($e['_code'] === 400, 'an ended discussion keeps its type');
$past = array_values(array_filter($thread($admin)['discussions'] ?? [], fn($x) => (int)$x['id'] === $did));
chk(($past[0]['type'] ?? '') === 'docs', 'History shows the type it ended with');

/* no type sent (an older screen): General */
call($admin, 'disc', 'post', ['customer_id' => $cid, 'body' => 'Next one']);
chk(($open($admin)['type'] ?? '') === 'general', 'a discussion started without a type is General');

echo "  $pass ok, $fail FAIL\n";
exit($fail ? 1 : 0);
