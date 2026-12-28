<?php
// Business Associates page (api/associates.php): a website sign-up is converted from Leads, others are added by hand, who sees what,
// back to Leads, delete and restore. Usage: php tests/assoc_test.php http://localhost:8094 <path to data/crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/asjar_' . $name . '_' . getmypid() . '.txt']; }
function call($who, $m, $a, $body = null, $qs = '', $h = ['X-Solarize: 1'], $raw = null) {
  global $base;
  $ch = curl_init("$base/api.php?m=$m&a=$a$qs");
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $who['jar'], CURLOPT_COOKIEFILE => $who['jar']]);
  if ($body !== null || $raw !== null) { curl_setopt($ch, CURLOPT_POST, true); $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, $raw ?? json_encode($body)); }
  curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
  $txt = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  $j = json_decode((string)$txt, true); if (!is_array($j)) $j = ['_text' => $txt];
  $j['_code'] = $code; return $j;
}
echo "Business Associates page\n";
$admin = actor('admin'); $s1 = actor('s1'); $s2 = actor('s2'); $ba = actor('ba'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$db = new PDO('sqlite:' . $argv[2]); $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC); $db->exec('PRAGMA busy_timeout=5000');
$u = []; foreach ([['asone', 'sales', $s1], ['astwo', 'sales', $s2], ['asba', 'ba', $ba]] as [$n, $role, $who]) {
  $u[$n] = (int)(call($admin, 'admin', 'user_save', ['name' => "User $n", 'username' => $n, 'role' => $role, 'active' => 1, 'can_claim' => $role === 'ba' ? 0 : 1, 'password' => $pw])['id'] ?? 0); call($who, 'auth', 'login', ['username' => $n, 'password' => $pw]); }
$aid0 = (int)$db->query("SELECT id FROM users WHERE username='boss'")->fetchColumn();
$lead = fn($id) => $db->query('SELECT * FROM leads WHERE id=' . (int)$id)->fetch();
$inLeads = fn($who, $id) => in_array((int)$id, array_map(fn($x) => (int)($x['id'] ?? 0), array_filter(call($who, 'leads', 'list'), 'is_array')), true);
$find = function ($who, $name) { foreach (call($who, 'associates', 'list')['rows'] ?? [] as $x) if ($x['name'] === $name) return $x; return null; };

/* the website sign-up */
$old = $db->query("SELECT v FROM settings WHERE k='web_cfg'")->fetchColumn();
$key = call($admin, 'web', 'newkey', [])['key'] ?? '';
$web = function ($p) use ($key) { $raw = json_encode($p); $t = (string)time(); return call(actor('site'), 'web', 'lead', null, '', ["X-Jasper-Time: $t", 'X-Jasper-Sign: ' . hash_hmac('sha256', "$t.$raw", $key)], $raw); };
$p = ['id' => 'w-assoc-test-0001', 'kind' => 'associate', 'form' => 'Jasper Solar Associates', 'name' => 'Asha Signup', 'phone' => '9000077701', 'place' => '695541', 'details' => [['District', 'Kollam'], ['Profession', 'Electrician']]];
$l1 = (int)($web($p)['lead_id'] ?? 0); $l0 = (int)($web(['id' => 'w-assoc-test-0002', 'kind' => 'lead', 'form' => 'Homes', 'name' => 'Home Owner', 'phone' => '9000077702'])['lead_id'] ?? 0);
chk($l1 && $lead($l1)['web_kind'] === 'associate' && $lead($l0)['web_kind'] === '', 'an associate sign-up is marked, a home enquiry is not');
chk($inLeads($admin, $l1), 'it arrives on the Leads page');
$f = ['lead_id' => $l1, 'name' => 'Asha Signup', 'phone' => '9000077701', 'district' => 'Kollam', 'place' => '695541', 'profession' => 'Electrician', 'status' => 'New'];
call($s1, 'leads', 'claim', ['id' => $l1]);
chk(call($s1, 'associates', 'save', $f)['_code'] === 403 && call($s1, 'associates', 'list')['_code'] === 403 && !(int)$lead($l1)['assoc_id'], 'staff cannot open the page or convert, not even their own lead (admin only)');
chk(call($admin, 'associates', 'save', ['name' => ''] + $f)['_code'] === 400 && call($admin, 'associates', 'save', ['phone' => '123'] + $f)['_code'] === 400 && call($admin, 'associates', 'save', ['email' => 'x'] + $f)['_code'] === 400, 'no name, a short number or a wrong email is refused');
$r = call($admin, 'associates', 'save', $f); $a1 = (int)($r['id'] ?? 0); $l = $lead($l1);
chk($r['_code'] === 200 && (int)$l['assoc_id'] === $a1 && (int)$l['notify'] === 0 && $l['notes'] !== '', 'the admin converts it; the lead and its enquiry are kept');
chk(!$inLeads($s1, $l1) && !$inLeads($admin, $l1), 'it left the Leads page');
chk(call($admin, 'associates', 'save', $f)['_code'] === 409, 'it cannot be converted twice');
$x = $find($admin, 'Asha Signup'); chk($x && $x['district'] === 'Kollam' && str_contains((string)$x['enquiry'], 'Electrician') && (int)$x['owner_id'] === $u['asone'], 'on the page with its details and enquiry');
chk(call($ba, 'associates', 'list')['_code'] === 403 && call($ba, 'associates', 'save', ['name' => 'X', 'phone' => '9000077799'])['_code'] === 403, 'a Business Associate login has no access');
chk(($web($p)['dup'] ?? 0) === 1, 'the website sending it again makes no second lead');

/* the lead rests: no claim clock, no dashboard count, no search result */
$db->exec("UPDATE leads SET claimed_at='2020-01-01 00:00:00', appt='2026-01-01' WHERE id=$l1"); $db->exec("INSERT OR REPLACE INTO settings(k,v) VALUES('hk_last','0')"); call($s1, 'leads', 'list');
chk((int)$lead($l1)['assigned_to'] === $u['asone'], 'its claim does not run out');
$dash = fn() => call($admin, 'dashboard', ''); $d1 = $dash(); $db->exec("UPDATE leads SET assoc_id=0 WHERE id=$l1"); $d2 = $dash(); $db->exec("UPDATE leads SET assoc_id=$a1, appt='' WHERE id=$l1");
chk((int)$d2['leads_total'] === (int)$d1['leads_total'] + 1, 'the dashboard does not count it as an active lead');

/* edit, login, by hand */
chk(call($admin, 'associates', 'save', ['id' => $a1, 'status' => 'Active'])['_code'] === 200 && ($x = $find($admin, 'Asha Signup')) && $x['status'] === 'Active' && $x['phone'] === '9000077701', 'the status changes, the rest stays');
chk((int)($find($admin, 'User asba')['id'] ?? -1) === 0, 'an existing Business Associate login is listed for the admin');
call($admin, 'associates', 'save', ['id' => $a1, 'user_id' => $u['asba']]); $db->exec("INSERT INTO customers(name,phone,owner_id) VALUES('By Asha','9000077703'," . $u['asba'] . ')');
$x = $find($admin, 'Asha Signup'); chk((int)$x['user_id'] === $u['asba'] && (int)$x['n_cust'] === 1 && $find($admin, 'User asba') === null, 'linked to the login: one row, with the customers they brought');
$r = call($admin, 'associates', 'save', ['name' => 'By Hand', 'phone' => '+91 90000 77701']); chk($r['_code'] === 409 && str_contains($r['error'], 'Asha'), 'the same mobile number is refused, naming who has it');
$a2 = (int)(call($admin, 'associates', 'save', ['name' => 'By Hand', 'phone' => '9000077704'])['id'] ?? 0); chk($a2 && $find($admin, 'By Hand')['status'] === 'New', 'one can be added by hand');
chk(call($s1, 'associates', 'delete', ['id' => $a2])['_code'] === 403 && call($s1, 'associates', 'back', ['id' => $a1])['_code'] === 403 && call($admin, 'associates', 'back', ['id' => $a2])['_code'] === 400, "staff cannot delete or move one back; no way back to Leads without a lead");

/* status, follow-up and remarks from the page */
$up = fn($o, $who = null) => call($who ?? $admin, 'associates', 'update', ['id' => $a1] + $o); $tm = date('Y-m-d', time() + 86400 * 2);
chk($up(['status' => 'Onboarding pending'])['_code'] === 200 && ($x = $find($admin, 'Asha Signup'))['status'] === 'Onboarding pending' && $x['phone'] === '9000077701', 'status Onboarding pending; nothing else changes');
chk($up(['status' => 'Whatever'])['_code'] === 400 && $up(['followup' => '2020-01-01'])['_code'] === 400 && $up(['followup' => '2027-02-31'])['_code'] === 400 && $up(['remark' => ' '])['_code'] === 400, 'a wrong status, a past or wrong date or an empty remark is refused');
chk($up(['followup' => $tm, 'remark' => 'Will send ID proof'])['_code'] === 200 && ($x = $find($admin, 'Asha Signup'))['followup'] === $tm && $x['remark'] === 'Will send ID proof', 'follow-up day and remark show on the list');
$g = call($admin, 'associates', 'get', null, "&id=$a1")['log'] ?? []; chk(count($g) === 3 && $g[0]['kind'] === 'remark' && $g[1]['text'] === 'Active → Onboarding pending' && $g[1]['user'] === 'Boss', 'the history keeps every remark and status change');
chk($up(['followup' => ''])['_code'] === 200 && $find($admin, 'Asha Signup')['followup'] === '', 'the follow-up can be removed');
chk($up(['remark' => 'x'], $s1)['_code'] === 403 && call($s1, 'associates', 'get', null, "&id=$a1")['_code'] === 403, 'staff cannot read or change it');
$w = (int)($web(['id' => 'w-assoc-test-0003', 'name' => 'Waiting One', 'phone' => '9000077709'] + $p)['lead_id'] ?? 0); $wt = fn() => array_column(call($admin, 'associates', 'list')['waiting'] ?? [], 'id');
chk(in_array($w, array_map('intval', $wt()), true) && !in_array($l1, array_map('intval', $wt()), true) && !in_array($l0, array_map('intval', $wt()), true), 'only sign-ups not converted yet are waiting'); $db->exec("DELETE FROM leads WHERE id=$w");

/* the follow-up alert: bell, and the phone app's check */
$bell = fn($who) => array_values(array_filter(call($who, 'disc', 'notifs')['rows'] ?? [], fn($x) => $x['kind'] === 'assoc_fu' && (int)$x['ref_id'] === $a1));
$due = fn($d, $st = 'Onboarding pending') => $db->exec("UPDATE associates SET followup='$d', fu_sent='', status='$st' WHERE id=$a1"); $yd = date('Y-m-d', time() - 86400);
$p0 = (int)(call($admin, 'app', 'poll', null, '&lead=0&notif=0')['notif'] ?? 0); $due($tm); chk($bell($admin) === [], 'no alert before the day');
$due($yd, 'Not active'); chk($bell($admin) === [], 'none for someone not active');
$due($yd); $b = $bell($admin); chk(count($b) === 1 && str_contains($b[0]['text'], 'Asha Signup') && str_contains($b[0]['text'], '9000077701'), 'the day has come: one bell line with the name and number');
chk(count($bell($admin)) === 1 && (int)$db->query("SELECT COUNT(*) FROM notifs WHERE kind='assoc_fu' AND ref_id=$a1 AND user_id IN ({$u['asone']},{$u['astwo']},{$u['asba']})")->fetchColumn() === 0, 'only once, and never to staff, not even the one who handles them');
$ph = array_values(array_filter(call($admin, 'app', 'poll', null, "&lead=0&notif=$p0")['alerts'] ?? [], fn($x) => $x['kind'] === 'assoc_fu')); chk(count($ph) === 1 && $ph[0]['title'] === 'Business Associate follow-up' && $ph[0]['text'] === $b[0]['text'], 'the phone app gets it with its title');
$up(['followup' => $tm]); chk($bell($admin) === [], 'choosing a new day clears the bell line');
$due($yd); call($admin, 'app', 'poll', null, '&lead=0&notif=0'); chk(count($bell($admin)) === 1, "the phone app's check alone also raises it"); $up(['followup' => '']);

/* Settings › User access: the admin gives the page to a role */
$st0 = $db->query("SELECT v FROM settings WHERE k='role_perms'")->fetchColumn(); $now = call($admin, 'settings', 'get');
$give = function ($rd, $wt) use ($admin, $now) { $p = []; foreach ($now['roles_now'] as $role => $v) { if ($role === 'admin') continue; $p[$role] = ['read' => array_values(array_diff($v['read'], ['associates'])), 'write' => array_values(array_diff($v['write'], ['associates']))]; }
  if ($rd) $p['sales']['read'][] = 'associates'; if ($wt) $p['sales']['write'][] = 'associates'; $p['ba']['read'][] = 'associates'; $p['ba']['write'][] = 'associates'; return call($admin, 'settings', 'save', ['key' => 'role_perms', 'value' => $p]); };
chk(in_array('associates', $now['modules'], true) && !in_array('associates', $now['roles_now']['sales']['read'], true) && !in_array('associates', $now['roles_now']['assistant_manager']['read'], true), 'listed in User access, off for every role at first');
$give(1, 0); $L = call($s1, 'associates', 'list');
chk($L['_code'] === 200 && $find($s1, 'Asha Signup') !== null && !isset($L['logins']) && $up(['status' => 'Active'], $s1)['_code'] === 403 && call($s1, 'associates', 'delete', ['id' => $a1])['_code'] === 403 && call($s1, 'associates', 'save', ['name' => 'Z', 'phone' => '9000077788'])['_code'] === 403, 'View: sees the page, changes nothing');
chk(call($ba, 'associates', 'list')['_code'] === 403, 'a Business Associate login never gets it, even when ticked');
$lx = (int)($web(['id' => 'w-assoc-test-0004', 'name' => 'Pool One', 'phone' => '9000077710'] + $p)['lead_id'] ?? 0); $wl = array_values(array_filter(call($s1, 'associates', 'list')['waiting'] ?? [], fn($x) => (int)$x['id'] === $lx));
chk(count($wl) === 1 && !(int)$wl[0]['can_edit'] && str_contains($wl[0]['phone'], '•'), 'an unclaimed sign-up shows with its number hidden, as on Leads');
$give(1, 1); chk($up(['status' => 'Contacted'], $s1)['_code'] === 200 && call($s1, 'associates', 'save', ['id' => $a1, 'user_id' => 0])['_code'] === 200 && (int)$find($admin, 'Asha Signup')['user_id'] === $u['asba'], 'Edit: can change them; the linked login stays the admin\'s');
$fx = ['lead_id' => $lx, 'name' => 'Pool One', 'phone' => '9000077710']; $c1 = call($s1, 'associates', 'save', $fx)['_code']; call($s1, 'leads', 'claim', ['id' => $lx]); $c2 = call($s1, 'associates', 'save', $fx)['_code']; chk($c1 === 403 && $c2 === 200, 'and convert a lead once it is claimed');
$due($yd); chk(count($bell($s1)) === 1 && $bell($admin) === [], 'the follow-up alert goes to the one who handles them, now that they have the page'); $up(['followup' => '']);
$db->exec("DELETE FROM associates WHERE lead_id=$lx"); $db->exec("DELETE FROM leads WHERE id=$lx");
$give(0, 0); chk(call($s1, 'associates', 'list')['_code'] === 403, 'taken away again: closed at once');
if ($st0 === false) $db->exec("DELETE FROM settings WHERE k='role_perms'"); else $db->prepare("INSERT OR REPLACE INTO settings(k,v) VALUES('role_perms',?)")->execute([$st0]);

/* onboarding papers */
$L = call($admin, 'associates', 'list')['papers'] ?? []; $pp = $L[0] ?? ''; chk(count($L) === 5 && $up(['paper' => $pp, 'on' => 1])['_code'] === 200 && ($find($admin, 'Asha Signup')['papers'][$pp]['by'] ?? '') === 'Boss', 'a paper is ticked with the day and who');
chk($up(['paper' => 'Nonsense', 'on' => 1])['_code'] === 400 && call($s1, 'associates', 'papers_save', ['items' => ['X']])['_code'] === 403, 'only papers on the list; only the admin changes the list');
chk((call($admin, 'associates', 'papers_save', ['items' => [' ID proof ', '', 'ID proof', 'Agreement']])['papers'] ?? []) === ['ID proof', 'Agreement'] && call($admin, 'associates', 'papers_save', ['items' => ['']])['_code'] === 400, 'the list is edited, blanks and repeats dropped'); $db->exec("DELETE FROM settings WHERE k='assoc_papers'");
$up(['paper' => $pp, 'on' => 0]); chk(empty($find($admin, 'Asha Signup')['papers']), 'and unticked');

/* customers and commission without a login, then the login */
$a5 = (int)call($admin, 'associates', 'save', ['name' => 'No Login', 'phone' => '9000077720'])['id'];
$db->exec("INSERT INTO customers(name,phone,owner_id) VALUES('Free Cust','9000077721',$aid0),('Staff Cust','9000077722',{$u['asone']}),('Taken Cust','9000077723',$aid0)"); $cx = fn($n) => (int)$db->query("SELECT id FROM customers WHERE name='$n'")->fetchColumn();
$db->exec("INSERT INTO commissions(customer_id,user_id) VALUES({$cx('Taken Cust')},{$u['astwo']})");
$link = fn($n, $o = []) => call($admin, 'associates', 'link', ['id' => $a5, 'customer_id' => $cx($n)] + $o); $one5 = fn() => call($admin, 'associates', 'get', null, "&id=$a5");
chk(call($s1, 'associates', 'link', ['id' => $a5, 'customer_id' => $cx('Free Cust')])['_code'] === 403 && call($s1, 'associates', 'login', ['id' => $a5, 'username' => 'zzz', 'password' => $pw])['_code'] === 403, 'customers and logins: admin only');
chk($link('Free Cust')['_code'] === 200 && array_column($one5()['customers'], 'name') === ['Free Cust'] && $one5()['login'] === null && (int)$find($admin, 'No Login')['n_cust'] === 1, 'a customer is put to an associate who has no login');
$cu = $db->query("SELECT u.* FROM users u JOIN associates a ON a.user_id=u.id WHERE a.id=$a5")->fetch(); $x1 = actor('off'); chk((int)$cu['active'] === 0 && $cu['role'] === 'ba' && call($x1, 'auth', 'login', ['username' => $cu['username'], 'password' => $pw])['_code'] !== 200, 'the record behind them is switched off');
chk($link('Free Cust')['_code'] === 409 && $link('Taken Cust')['_code'] === 409, 'not twice, and not one recorded for somebody else');
$n = $link('Staff Cust'); chk(($n['need_confirm'] ?? 0) === 1 && $n['owner'] === 'User asone' && count($one5()['customers']) === 1 && $link('Staff Cust', ['confirm' => 1])['_code'] === 200 && (int)$db->query("SELECT owner_id FROM customers WHERE id={$cx('Staff Cust')}")->fetchColumn() === $u['asone'], "a staff member's customer needs a yes, and stays theirs to work on");
$fc = $cx('Free Cust'); $sv = call($admin, 'comm', 'save', ['customer_id' => $fc, 'amount' => 5000, 'p1_amount' => 2000, 'p1_date' => date('Y-m-d')]); $inFin = in_array($fc, array_column(call($admin, 'comm', 'list', null, '&kind=commission')['rows'] ?? [], 'customer_id'), true); $c0 = array_values(array_filter($one5()['customers'], fn($c) => (int)$c['id'] === $fc))[0];
chk($sv['_code'] === 200 && $inFin && (float)$c0['amount'] == 5000 && (float)$c0['paid'] == 2000, 'commission works for them, the same record in Finance');
call($admin, 'associates', 'save', ['id' => $a5, 'name' => 'No Login', 'user_id' => '']); chk((int)$find($admin, 'No Login')['n_cust'] === 2 && !array_filter(call($admin, 'associates', 'list')['logins'], fn($x) => $x['name'] === 'No Login'), 'editing them keeps it; it is not offered as a login');
$lg = fn($un, $p) => call($admin, 'associates', 'login', ['id' => $a5, 'username' => $un, 'password' => $p])['_code'];
chk($lg('no', 'Bright2026pass') === 400 && $lg('nologin', 'short') === 400 && $lg('ASONE', 'Bright2026pass') === 409, 'a bad username, weak password or taken username is refused');
$c1 = $lg('nologin', 'Bright2026pass'); $nl = actor('nl'); $in1 = call($nl, 'auth', 'login', ['username' => 'nologin', 'password' => 'Bright2026pass']);
chk($c1 === 200 && $in1['_code'] === 200 && count($one5()['customers']) === 2 && ($one5()['login']['username'] ?? '') === 'nologin' && call($nl, 'associates', 'list')['_code'] === 403, 'the login works, keeps their customers and commission, and does not open this page');
chk($lg('another1', 'Bright2026pass') === 409, 'only one login each');
$db->exec("DELETE FROM commissions WHERE customer_id IN (SELECT id FROM customers WHERE phone IN ('9000077721','9000077722','9000077723'))"); $db->exec("DELETE FROM customers WHERE phone IN ('9000077721','9000077722','9000077723')"); $db->exec("DELETE FROM associates WHERE id=$a5"); $db->exec("UPDATE users SET active=0, deleted=1 WHERE username='nologin'");

/* back, delete, restore */
chk(call($admin, 'associates', 'back', ['id' => $a1])['_code'] === 200 && $inLeads($s1, $l1) && $lead($l1)['status'] === 'Contacted' && $find($admin, 'Asha Signup') === null, 'moved back to Leads');
$a3 = (int)call($admin, 'associates', 'save', $f)['id']; call($admin, 'associates', 'update', ['id' => $a3, 'remark' => 'kept']); call($admin, 'associates', 'delete', ['id' => $a3]);
chk($lead($l1)['status'] === 'Lost' && !(int)$lead($l1)['assoc_id'] && $find($admin, 'Asha Signup') === null, 'deleted: the enquiry goes to Lost leads');
$t = (int)$db->query("SELECT id FROM trash WHERE kind='Business associate' ORDER BY id DESC LIMIT 1")->fetchColumn(); call($admin, 'trash', 'restore', ['id' => $t]);
chk($find($admin, 'Asha Signup') !== null && (int)$lead($l1)['assoc_id'] === $a3 && !$inLeads($s1, $l1), 'restored from the Recycle bin: back on the page and off Leads');
chk($find($admin, 'Asha Signup')['remark'] === 'kept', 'with its remarks');
if ($old !== false) $db->prepare("INSERT OR REPLACE INTO settings(k,v) VALUES('web_cfg',?)")->execute([$old]);
echo "\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
