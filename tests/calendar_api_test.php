<?php
// Calendar (api/calendar.php): what each person sees, leave stays private, "already has a job", finding a customer or lead.
// Usage: php tests/calendar_api_test.php http://localhost:8094 <path to data/crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/'); $pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/caljar_' . $name . '_' . getmypid() . '.txt']; }
function call($who, $m, $a, $body = null, $qs = '') {
  global $base, $raw;
  $ch = curl_init("$base/api.php?m=$m&a=$a$qs"); $h = ['X-Solarize: 1'];
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $who['jar'], CURLOPT_COOKIEFILE => $who['jar']]);
  if ($body !== null) { curl_setopt($ch, CURLOPT_POST, true); $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
  curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
  $raw = (string)curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  $j = json_decode($raw, true); if (!is_array($j)) $j = ['_text' => $raw];
  $j['_code'] = $code; return $j;
}
echo "Calendar: call backs, feasibility, leave, busy times\n";
date_default_timezone_set('Asia/Kolkata');
$admin = actor('admin'); $s1 = actor('s1'); $s2 = actor('s2'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$db = new PDO('sqlite:' . $argv[2]); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->exec('PRAGMA busy_timeout=5000');
$id = []; foreach (['calone' => $s1, 'caltwo' => $s2] as $u => $w) { $id[$u] = (int)(call($admin, 'admin', 'user_save', ['name' => 'Cal ' . $u, 'username' => $u, 'role' => 'sales', 'active' => 1, 'password' => $pw])['id'] ?? 0); call($w, 'auth', 'login', ['username' => $u, 'password' => $pw]); }
[$one, $two] = [$id['calone'], $id['caltwo']]; chk($one > 0 && $two > 0, 'two staff');
$oldHr = $db->query("SELECT v FROM settings WHERE k='hr'")->fetchColumn();
$day = fn($n) => date('Y-m-d', strtotime("+$n day")); $D = $day(40); $H = $day(41); $qs = "&from=$D&to=$H";
$db->prepare("INSERT OR REPLACE INTO settings(k,v) VALUES('hr',?)")->execute([json_encode(['start' => '09:00', 'end' => '18:00', 'half_after' => '14:00', 'week_off' => [0], 'holidays' => [['date' => $H, 'name' => 'Test Feast']], 'holidays_set' => 1])]);
$has = fn($r, $k, $f, $v) => (bool)array_filter($r[$k] ?? [], fn($x) => ($x[$f] ?? null) === $v);

/* leave: the dates only, for everybody */
$db->prepare("INSERT INTO leaves(user_id,type,from_date,to_date,half,days,reason,status) VALUES(?,'SL',?,?,'',1,'TOPSECRETREASON','Approved')")->execute([$two, $H, $H]);
$db->prepare("INSERT INTO leaves(user_id,type,from_date,to_date,half,days,reason,status) VALUES(?,'PE',?,?,'',1,'STILLWAITING','Pending')")->execute([$one, $H, $H]);
foreach (['staff' => $s1, 'admin' => $admin] as $n => $w) { $r = call($w, 'calendar', 'list', null, $qs); $lv = array_values(array_filter($r['leaves'], fn($l) => $l['user_id'] === $two));
  chk(count($lv) === 1 && array_keys($lv[0]) === ['id', 'user_id', 'name', 'from', 'to', 'half'] && !str_contains($raw, 'TOPSECRETREASON'), "$n sees who is away, without type or reason"); }
chk(!$has($r, 'leaves', 'user_id', $one), 'a leave not approved yet is not shown');
chk($r['holidays'] === [['date' => $H, 'name' => 'Test Feast']] && $r['week_off'] === [0], 'holidays and the weekly day off');

/* a colleague's own event: the time only */
$cu = (int)call($admin, 'customers', 'save', ['name' => 'Calendar Customer', 'phone' => '9000044401', 'address' => 'Demo Lane 4', 'district' => 'Ernakulam'])['id'];
$e = (int)call($admin, 'calendar', 'save', ['title' => 'Private talk', 'type' => 'Site visit', 'start' => $D . 'T10:00', 'end' => $D . 'T11:00', 'user_id' => $two, 'customer_id' => $cu])['id'];
$r = call($s1, 'calendar', 'list', null, $qs); $b = array_values(array_filter($r['busy'], fn($x) => $x['user_id'] === $two));
chk(!$has($r, 'events', 'id', $e) && !str_contains($raw, 'Private talk') && count($b) === 1 && array_keys($b[0]) === ['user_id', 'start', 'end', 'all_day'], 'a colleague sees "busy" with the time, not the title');
$r = call($s2, 'calendar', 'list', null, $qs); $x = array_values(array_filter($r['events'], fn($x) => $x['id'] === $e))[0] ?? [];
chk(($x['phone'] ?? '') === '9000044401' && str_contains($x['place'] ?? '', 'Demo Lane 4') && !isset($x['cust_phone']), 'the person it belongs to gets phone and place for the buttons');

/* already a job at that time */
$cl = fn($w, $u, $s, $en, $x = '') => call($w, 'calendar', 'clash', null, "&user=$u&start=$s&end=$en$x");
$r = $cl($admin, $two, $D . 'T10:30', $D . 'T11:30'); chk(count($r['jobs']) === 1 && $r['jobs'][0]['what'] === 'Private talk' && $r['jobs'][0]['time'] === '10:00' && $r['free'] && !in_array($two, array_column($r['free'], 'id'), true), 'the clash is found, and who is free');
chk($cl($s1, $two, $D . 'T10:30', $D . 'T11:30')['jobs'][0]['what'] === '' && !str_contains($raw, 'Private talk'), 'staff learn that there is a job, not which one');
chk(!$cl($admin, $two, $D . 'T11:00', $D . 'T12:00')['jobs'], 'one after the other is no clash');
chk(!$cl($admin, $two, $D . 'T10:30', $D . 'T11:30', "&id=$e")['jobs'], 'an event does not clash with itself');
$r = $cl($admin, $two, $H . 'T10:00', $H . 'T11:00'); chk(($r['leave']['from'] ?? '') === $H && $r['holiday'] === 'Test Feast' && !str_contains($raw, 'TOPSECRET') && !str_contains($raw, '"SL"'), 'on leave and a holiday are said, without the reason');
$db->exec("UPDATE leaves SET half='second' WHERE user_id=$two"); chk($cl($admin, $two, $H . 'T10:00', $H . 'T11:00')['leave'] === null && $cl($admin, $two, $H . 'T15:00', $H . 'T16:00')['leave'] !== null, 'half a day of leave only counts in its half');
call($admin, 'calendar', 'status', ['id' => $e, 'status' => 'Done']); chk(!$cl($admin, $two, $D . 'T10:30', $D . 'T11:30')['jobs'], 'a finished job is no clash');
chk($cl($admin, $two, 'rubbish', '')['_code'] === 400, 'a wrong date is refused');

/* call backs */
$ld = (int)call($s1, 'leads', 'save', ['name' => 'Calendar Lead', 'phone' => '9000044402', 'lead_type' => 'office', 'city' => 'Kochi'])['id']; $db->exec("UPDATE leads SET assigned_to=$one WHERE id=$ld");
chk(call($s1, 'leads', 'callback', ['id' => $ld, 'at' => "$D 16:00", 'note' => 'after bank'])['_code'] === 200, 'call back set');
$r = call($s1, 'calendar', 'list', null, $qs); chk($has($r, 'callbacks', 'id', $ld), 'it stands in the calendar of its owner');
chk(!$has(call($s2, 'calendar', 'list', null, $qs), 'callbacks', 'id', $ld), 'not in a colleague’s');
$db->exec("UPDATE leads SET status='Won' WHERE id=$ld"); chk(!$has(call($s1, 'calendar', 'list', null, $qs), 'callbacks', 'id', $ld), 'not once the lead is won'); $db->exec("UPDATE leads SET status='New' WHERE id=$ld");

/* feasibility end date */
$valid = (int)call($admin, 'fees', 'list', null, '&kind=feasibility')['valid_days']; $db->prepare("INSERT INTO fees(customer_id,kind,amount,paid,paid_on) VALUES(?,'feasibility',1,1,?)")->execute([$cu, date('Y-m-d', strtotime("$D -$valid day"))]);
$r = call($s1, 'calendar', 'list', null, $qs); chk($has($r, 'feas', 'id', $cu) && $r['feas'][0]['date'] === $D, "feasibility ends after $valid days");
$db->prepare("INSERT INTO fees(customer_id,kind,amount,paid,paid_on) VALUES(?,'registration',1,1,?)")->execute([$cu, date('Y-m-d')]); chk(!$has(call($s1, 'calendar', 'list', null, $qs), 'feas', 'id', $cu), 'not once the registration fee is paid');

/* find a customer or lead */
$f = fn($w, $q) => array_filter(call($w, 'calendar', 'who', null, $q), 'is_array'); $ids = fn($r, $k) => array_column(array_filter($r, fn($x) => $x['k'] === $k), 'id');
chk(in_array($cu, $ids($f($s1, '&q=calendar'), 'c'), true) && in_array($ld, $ids($f($s1, '&q=calendar'), 'l'), true), 'found by a part of the name');
chk($ids($f($s1, '&q=9000044401'), 'c') === [$cu], 'found by phone number');
chk(!$ids($f($s2, '&q=9000044402'), 'l') && !$ids($f($s2, "&lead_id=$ld"), 'l'), 'a colleague’s lead is not found, by number or id');
chk(!$f($s1, '&q=c') && !$f($s1, '&q=%25%25'), 'one letter or % finds nothing');

if ($oldHr === false) $db->exec("DELETE FROM settings WHERE k='hr'"); else $db->prepare("UPDATE settings SET v=? WHERE k='hr'")->execute([$oldHr]);
$db->exec("DELETE FROM leaves WHERE user_id IN ($one,$two)"); $db->exec("DELETE FROM fees WHERE customer_id=$cu"); $db->exec("DELETE FROM events WHERE id=$e");
echo "\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
