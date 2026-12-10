<?php
// Owner's rules (2026-12-09) for leads and customers. Usage: php tests/lead_rules_api_test.php http://localhost:8094 <path to crm.sqlite>
// - a lead typed in by hand is its holder's alone: nobody else, the admin included, can release or reassign it;
// - a lead with an appointment or a call back stays with its holder until 24 hours after it, the admin included;
// - when the holder's account is switched off, the admin (only) can release or reassign their leads;
// - a duplicate number (another open lead or a customer) rings a Duplicate bell and shows a Duplicate tag;
// - the customer's owner can assign someone to carry out the project; the owner stays the owner.
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$dbPath = $argv[2] ?? '';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/lrjar_' . $name . '_' . getmypid() . '.txt']; }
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

echo "Leads: sole ownership, appointment / call-back lock, duplicates; customers: project execution\n";
$admin = actor('admin'); $a = actor('a'); $b = actor('b'); $e = actor('e'); $m = actor('m');
$pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
if ($dbPath === '' || !is_file($dbPath)) { echo "  FAIL needs the sqlite path\n"; exit(1); }
$U = []; $spec = ['a' => ['Lena Alpha', 'lralpha', 'sales'], 'b' => ['Lena Beta', 'lrbeta', 'sales'], 'e' => ['Lena Eng', 'lreng', 'engineer'], 'm' => ['Lena Manager', 'lrmgr', 'assistant_manager']];
foreach ($spec as $k => [$n, $un, $role]) $U[$k] = (int)(call($admin, 'admin', 'user_save', ['name' => $n, 'username' => $un, 'role' => $role, 'active' => 1, 'can_claim' => 1, 'password' => $pw])['id'] ?? 0);
foreach (['a' => $a, 'b' => $b, 'e' => $e, 'm' => $m] as $k => $who) call($who, 'auth', 'login', ['username' => $spec[$k][1], 'password' => $pw]);
chk($U['a'] && $U['b'] && $U['e'] && $U['m'], 'two sales users, an engineer and an assistant manager');

$db = new PDO('sqlite:' . $dbPath); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec('PRAGMA busy_timeout=5000');
$holder = fn($id) => (int)$db->query('SELECT COALESCE(assigned_to,0) FROM leads WHERE id=' . (int)$id)->fetchColumn();
$rowOf = function ($who, $id) { foreach (call($who, 'leads', 'list') as $l) if (is_array($l) && (int)($l['id'] ?? 0) === (int)$id) return $l; return null; };
$err = fn($r) => (string)($r['error'] ?? '');

// ---- 1. a typed-in lead is its holder's alone ----
$la = (int)(call($a, 'leads', 'save', ['name' => 'Rules Own Lead', 'phone' => '9811100001', 'status' => 'New'])['id'] ?? 0);
chk($la && $holder($la) === $U['a'], 'a sales user types in a lead: it is theirs');
$r = call($admin, 'leads', 'unclaim', ['id' => $la]);
chk($r['_code'] === 403 && strpos($err($r), "Lena Alpha's own lead") !== false && $holder($la) === $U['a'], 'the admin cannot release it');
$r = call($admin, 'leads', 'assign', ['id' => $la, 'user_id' => $U['b']]);
chk($r['_code'] === 403 && $holder($la) === $U['a'], 'the admin cannot reassign it');
chk(call($m, 'leads', 'assign', ['id' => $la, 'user_id' => $U['b']])['_code'] >= 403 && $holder($la) === $U['a'], 'the assistant manager cannot reassign it');
chk(call($b, 'leads', 'claim', ['id' => $la])['_code'] === 409 && $holder($la) === $U['a'], 'another user cannot claim it');
$row = $rowOf($admin, $la);
chk($row && strpos((string)($row['move_block'] ?? ''), 'own lead') !== false, 'the admin\'s list says why it cannot be moved');
$row = $rowOf($a, $la);
chk($row && ($row['move_block'] ?? 'x') === '', 'its holder sees no block');
$g = call($admin, 'leads', 'get', null, '&id=' . $la);
chk(strpos((string)($g['move_block'] ?? ''), 'own lead') !== false, 'leads/get carries the same reason');
chk(call($admin, 'leads', 'save', ['id' => $la, 'name' => 'Rules Own Lead', 'phone' => '9811100001', 'status' => 'Contacted', 'remark' => 'admin fixed a typo'])['_code'] === 200 && $holder($la) === $U['a'], 'the admin can still edit it; it stays with its holder');
chk(call($a, 'leads', 'assign', ['id' => $la, 'user_id' => $U['b']])['_code'] === 200 && $holder($la) === $U['b'], 'its holder hands it to someone else');
chk(call($a, 'leads', 'assign', ['id' => $la, 'user_id' => $U['a']])['_code'] >= 403 && $holder($la) === $U['b'], 'the old holder cannot take it back');
chk(call($b, 'leads', 'unclaim', ['id' => $la])['_code'] === 200 && $holder($la) === 0, 'the new holder can release it');

// ---- 2. appointment / call-back lock on a pool lead (Meta) ----
$mkPool = function ($name, $uid, $appt = '', $cb = '') use ($db) {
  $db->prepare("INSERT INTO leads(name,phone,source,status,notify,assigned_to,claimed_at,added_by,meta_id,appt,callback_at,lead_type) VALUES(?,?,'Meta Ads','Contacted',0,?,?,'Meta Ads',?,?,?,'meta')")
     ->execute([$name, '98444' . random_int(10000, 99999), $uid, gmdate('Y-m-d H:i:s'), 'mx' . random_int(1, 1e9), $appt, $cb]);
  return (int)$db->lastInsertId(); };
$tz = new DateTimeZone('Asia/Kolkata');
$cbLead = $mkPool('Rules Callback Lead', $U['a'], '', (new DateTime('tomorrow 11:00', $tz))->format('Y-m-d H:i'));
$r = call($admin, 'leads', 'unclaim', ['id' => $cbLead]);
chk($r['_code'] === 403 && strpos($err($r), 'call back') !== false && $holder($cbLead) === $U['a'], 'call back set: the admin cannot release it');
$r = call($admin, 'leads', 'assign', ['id' => $cbLead, 'user_id' => $U['b']]);
chk($r['_code'] === 403 && strpos($err($r), 'Locked to Lena Alpha until') !== false && $holder($cbLead) === $U['a'], 'call back set: the admin cannot reassign it (says until when)');
$apLead = $mkPool('Rules Appointment Lead', $U['a'], (new DateTime('today', $tz))->format('Y-m-d'));
$r = call($m, 'leads', 'assign', ['id' => $apLead, 'user_id' => $U['b']]);
chk($r['_code'] >= 403 && $holder($apLead) === $U['a'], 'appointment today: the assistant manager cannot reassign it');
$r = call($admin, 'leads', 'unclaim', ['id' => $apLead]);
chk($r['_code'] === 403 && strpos($err($r), 'because of the appointment') !== false && $holder($apLead) === $U['a'], 'appointment today: the admin cannot release it');
$oldLead = $mkPool('Rules Old Callback Lead', $U['a'], '', (new DateTime('-3 days', $tz))->format('Y-m-d H:i'));
chk(call($admin, 'leads', 'assign', ['id' => $oldLead, 'user_id' => $U['b']])['_code'] === 200 && $holder($oldLead) === $U['b'], 'once the lock has run out, the admin can reassign a pool lead again');
$free = $mkPool('Rules Plain Pool Lead', $U['a']);
chk(call($admin, 'leads', 'unclaim', ['id' => $free])['_code'] === 200 && $holder($free) === 0, 'a pool lead without a call back: the admin can still release it');
chk(call($a, 'leads', 'unclaim', ['id' => $cbLead])['_code'] === 200 && $holder($cbLead) === 0, 'its holder can still release a locked lead');

// ---- 3. a switched-off account: the admin (only) can move its leads ----
$lc = (int)(call($a, 'leads', 'save', ['name' => 'Rules Leaver Lead', 'phone' => '9811100003', 'status' => 'New'])['id'] ?? 0);
$ld = (int)(call($a, 'leads', 'save', ['name' => 'Rules Leaver Lead Two', 'phone' => '9811100004', 'status' => 'New'])['id'] ?? 0);
$lockA = $mkPool('Rules Leaver Callback', $U['a'], '', (new DateTime('tomorrow 10:00', $tz))->format('Y-m-d H:i'));
chk(call($admin, 'admin', 'user_save', ['id' => $U['a'], 'name' => 'Lena Alpha', 'username' => 'lralpha', 'role' => 'sales', 'active' => 0, 'can_claim' => 1])['_code'] === 200, 'the admin switches Lena Alpha off');
$r = call($m, 'leads', 'assign', ['id' => $lc, 'user_id' => $U['b']]);
chk($r['_code'] >= 403 && $holder($lc) === $U['a'], 'the assistant manager still cannot move it');
chk(call($admin, 'leads', 'assign', ['id' => $lc, 'user_id' => $U['b']])['_code'] === 200 && $holder($lc) === $U['b'], 'the admin reassigns the switched-off user\'s own lead');
chk(call($admin, 'leads', 'unclaim', ['id' => $ld])['_code'] === 200 && $holder($ld) === 0, 'the admin releases another of their leads');
chk(call($admin, 'leads', 'assign', ['id' => $lockA, 'user_id' => $U['b']])['_code'] === 200 && $holder($lockA) === $U['b'], 'the call-back lock does not hold a switched-off user\'s lead');
call($admin, 'admin', 'user_save', ['id' => $U['a'], 'name' => 'Lena Alpha', 'username' => 'lralpha', 'role' => 'sales', 'active' => 1, 'can_claim' => 1]);
$a = actor('a2'); call($a, 'auth', 'login', ['username' => 'lralpha', 'password' => $pw]); /* switched off = signed out: a fresh session */

// ---- 4. duplicates ----
$notes = fn($uid, $kind = 'dup') => $db->query("SELECT * FROM notifs WHERE user_id=$uid AND kind='$kind' ORDER BY id")->fetchAll();
$cu = (int)(call($admin, 'customers', 'save', ['name' => 'Rules Dup Customer', 'phone' => '98222 00001'])['id'] ?? 0);
chk($cu && call($admin, 'customers', 'reassign', ['id' => $cu, 'user_id' => $U['b']])['_code'] === 200, 'a customer owned by Lena Beta');
$nA = count($notes($U['a'])); $nB = count($notes($U['b']));
$dl = (int)(call($a, 'leads', 'save', ['name' => 'Rules Dup Lead', 'phone' => '+91 98222-00001', 'status' => 'New'])['id'] ?? 0);
$na = $notes($U['a']); $nb = $notes($U['b']);
chk($dl && count($na) === $nA + 1 && (int)end($na)['lead_id'] === $dl && strpos(end($na)['text'], 'same number as the customer Rules Dup Customer, with Lena Beta') !== false, 'Duplicate bell for whoever added it, about the new lead');
chk(count($nb) === $nB + 1 && (int)end($nb)['customer_id'] === $cu && strpos(end($nb)['text'], 'Rules Dup Lead added by Lena Alpha has the same number as your customer Rules Dup Customer') !== false, 'Duplicate bell for the customer\'s owner, about their customer');
$row = $rowOf($a, $dl);
chk(($row['dup']['t'] ?? '') === 'customer' && ($row['dup']['name'] ?? '') === 'Rules Dup Customer' && ($row['dup']['owner'] ?? '') === 'Lena Beta' && (int)($row['dup']['n'] ?? 0) === 1, 'the list tags the lead Duplicate: the customer and who has it');
chk(array_key_exists('dup', call($a, 'leads', 'get', null, '&id=' . $dl)) && (call($a, 'leads', 'get', null, '&id=' . $dl)['dup']['t'] ?? '') === 'customer', 'leads/get carries the tag too');
$x1 = (int)(call($admin, 'leads', 'save', ['name' => 'Rules Twin One', 'phone' => '9833300001', 'status' => 'New'])['id'] ?? 0);
$nAdm = count($notes((int)$db->query("SELECT id FROM users WHERE username='boss'")->fetchColumn()));
$x2 = (int)(call($admin, 'leads', 'save', ['name' => 'Rules Twin Two', 'phone' => '9833300001', 'status' => 'New'])['id'] ?? 0);
chk(count($notes((int)$db->query("SELECT id FROM users WHERE username='boss'")->fetchColumn())) === $nAdm + 1, 'the admin adding a second lead with the same number is told');
$t1 = $rowOf($admin, $x1); $t2 = $rowOf($admin, $x2);
chk(($t1['dup']['name'] ?? '') === 'Rules Twin Two' && ($t2['dup']['name'] ?? '') === 'Rules Twin One', 'both leads with the same number carry the tag');
$solo = (int)(call($b, 'leads', 'save', ['name' => 'Rules Unique Lead', 'phone' => '9855500001', 'status' => 'New'])['id'] ?? 0);
$x = $rowOf($b, $solo); chk($x && array_key_exists('dup', $x) && $x['dup'] === null, 'a lead with a number nobody else has: no tag');
$nB = count($notes($U['b']));
chk(call($b, 'leads', 'save', ['id' => $solo, 'name' => 'Rules Unique Lead', 'phone' => '9855500001', 'status' => 'Contacted'])['_code'] === 200 && count($notes($U['b'])) === $nB, 'saving without changing the number: no bell');
call($b, 'leads', 'save', ['id' => $solo, 'name' => 'Rules Unique Lead', 'phone' => '9833300001', 'status' => 'Contacted']);
chk(count($notes($U['b'])) === $nB + 1, 'changing the number to one already in the CRM rings the bell');
$db->exec("UPDATE leads SET customer_id=$cu WHERE id=$dl");
$x = $rowOf($a, $dl); chk($x && array_key_exists('dup', $x) && $x['dup'] === null, 'a lead that is already the customer is not tagged');

// ---- 4b. repeat enquiries (owner 2026-12-10): when a lead arrives, whether the same number enquired before, when, how and with whom ----
$ist = fn($id) => (new DateTime((string)$db->query("SELECT created FROM leads WHERE id=" . (int)$id)->fetchColumn(), new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('j M');
$nbl = $notes($U['b']);
chk(strpos((string)end($nbl)['text'], 'same number as the lead Rules Twin Two (enquired ' . $ist($x2) . ', New)') !== false, 'the Duplicate bell says when the earlier enquiry came in and how it stands');
$ts = $rowOf($b, $solo); $h = $ts['dup']['hist'] ?? [];
chk((int)($ts['dup']['pre'] ?? -1) === 2 && count($h) === 2 && ($h[0]['name'] ?? '') === 'Rules Twin Two' && ($h[0]['st'] ?? '') === 'New' && (int)($h[0]['pre'] ?? 0) === 1 && (int)($h[1]['pre'] ?? 0) === 1
  && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', (string)($h[0]['at'] ?? '')) && array_key_exists('src', $h[0]), 'a lead whose number came twice before: pre 2, newest first, each with its date, status and source');
$t1 = $rowOf($admin, $x1);
chk((int)($t1['dup']['pre'] ?? -1) === 0 && !array_filter($t1['dup']['hist'] ?? [], fn($x) => $x['pre']), 'the first lead with that number: the others came later (pre 0)');
$t2 = $rowOf($admin, $x2);
chk((int)($t2['dup']['pre'] ?? -1) === 1 && ($t2['dup']['hist'][0]['name'] ?? '') === 'Rules Unique Lead' && (int)($t2['dup']['hist'][0]['pre'] ?? 1) === 0 && (int)($t2['dup']['hist'][1]['pre'] ?? 0) === 1, 'the middle one: one before, one after');
$ca = (int)(call($b, 'leads', 'save', ['name' => 'Rules Customer Again', 'phone' => '9822200001', 'status' => 'New'])['id'] ?? 0);
$g = call($b, 'leads', 'get', null, '&id=' . $ca);
chk(($g['dup']['t'] ?? '') === 'customer' && ($g['dup']['hist'][0]['t'] ?? '') === 'customer' && (int)($g['dup']['hist'][0]['pre'] ?? 0) === 1 && (int)($g['dup']['pre'] ?? 0) === 1, 'an existing customer enquiring again: the customer comes first and counts as before');
$db->exec("INSERT INTO leads(name,phone,status,source,created,notify) VALUES('Rules Meta Again','+91 98333 00001','New','Meta Ads',datetime('now'),1)"); $ma = (int)$db->lastInsertId();
$db->exec("INSERT INTO leads(name,phone,status,source,created,notify) VALUES('Rules Meta Fresh','9877700999','New','Meta Ads',datetime('now'),1)"); $mf = (int)$db->lastInsertId();
$find = fn($rs, $id) => array_values(array_filter($rs ?? [], fn($x) => (int)($x['id'] ?? 0) === $id))[0] ?? null;
$fd = call($admin, 'meta', 'feed');
$pl = $find($fd['pool'] ?? [], $ma); $fl = $find($fd['leads'] ?? [], $ma);
chk($pl && $fl && (int)($pl['dup']['pre'] ?? 0) === 3 && ($pl['dup']['hist'][0]['name'] ?? '') === 'Rules Unique Lead' && ($pl['dup']['hist'][0]['st'] ?? '') === 'Contacted' && (int)($fl['dup']['pre'] ?? 0) === 3, 'the new-leads card and pop-up (meta/feed pool and leads) carry the earlier enquiries');
$pf = $find($fd['pool'] ?? [], $mf);
chk($pf && array_key_exists('dup', $pf) && $pf['dup'] === null, 'a lead whose number never came before: dup null (the card says First enquiry)');
$fb = call($b, 'meta', 'feed'); $pb = $find($fb['pool'] ?? [], $ma);
chk($pb && !empty($pb['masked']) && strpos((string)$pb['phone'], '•') !== false && (int)($pb['dup']['pre'] ?? 0) === 3, 'a claimer sees the earlier enquiries on an unclaimed lead while its number stays masked');
$db->exec("DELETE FROM leads WHERE id IN ($ma,$mf)");

// an older enquiry entered later (an import, a Meta sync): the latest by date comes first, and "before" goes by date, not record number
$db->exec("INSERT INTO leads(name,phone,status,source,created) VALUES('Rules Order Oct','9866600001','Lost','Meta Ads','2026-10-12 05:00:00')"); $oo = (int)$db->lastInsertId();
$db->exec("INSERT INTO leads(name,phone,status,source,created) VALUES('Rules Order Aug','9866600001','Lost','Walk-in','2026-08-03 05:00:00')"); $oa = (int)$db->lastInsertId();
$db->exec("INSERT INTO leads(name,phone,status,source,created) VALUES('Rules Order Now','9866600001','New','Meta Ads',datetime('now'))"); $on = (int)$db->lastInsertId();
$gn = call($admin, 'leads', 'get', null, '&id=' . $on); $go = call($admin, 'leads', 'get', null, '&id=' . $oo); $ga = call($admin, 'leads', 'get', null, '&id=' . $oa);
chk(($gn['dup']['hist'][0]['name'] ?? '') === 'Rules Order Oct' && ($gn['dup']['hist'][1]['name'] ?? '') === 'Rules Order Aug' && (int)($gn['dup']['pre'] ?? 0) === 2, 'an older enquiry entered later: the latest by date comes first');
chk((int)($go['dup']['pre'] ?? -1) === 1 && (int)($ga['dup']['pre'] ?? -1) === 0, 'before or after goes by when each came in, not by record number');
$ps = call($admin, 'leads', 'same', ['phone' => '98666 00001', 'skip_lead' => $on]);
$pq = array_values(array_filter($ps['rows'] ?? [], fn($x) => ($x['type'] ?? '') === 'lead'));
chk(count($pq) === 2 && $pq[0]['name'] === 'Rules Order Oct' && ($pq[0]['at'] ?? '') === '2026-10-12 05:00:00' && $pq[1]['name'] === 'Rules Order Aug', 'the lead form box "already a lead": each with when it came in, newest first');
$db->exec("DELETE FROM leads WHERE id IN ($oo,$oa,$on)");

// ---- 5. project execution ----
$ex = call($b, 'customers', 'execs');
chk(in_array($U['e'], array_map('intval', array_column($ex, 'id'))) && !in_array('ba', array_column($ex, 'role')), 'execs: staff who can work on projects');
chk(call($a, 'customers', 'exec', ['id' => $cu, 'user_id' => $U['e']])['_code'] === 403, 'someone who does not own the customer cannot assign it');
$r = call($b, 'customers', 'exec', ['id' => $cu, 'user_id' => $U['e']]);
chk($r['_code'] === 200 && ($r['exec_name'] ?? '') === 'Lena Eng', 'its owner assigns the project execution to the engineer');
$c = call($e, 'customers', 'get', null, '&id=' . $cu);
chk((int)($c['exec_id'] ?? 0) === $U['e'] && ($c['exec_name'] ?? '') === 'Lena Eng' && (int)$c['owner_id'] === $U['b'], 'customers/get: the engineer is on it, Lena Beta is still the owner');
$ne = $notes($U['e'], 'exec');
chk(count($ne) === 1 && (int)$ne[0]['customer_id'] === $cu && strpos($ne[0]['text'], 'Lena Beta assigned you the project execution of Rules Dup Customer') !== false, 'the engineer is told');
call($admin, 'customers', 'save', ['id' => $cu, 'name' => 'Rules Dup Customer', 'phone' => '98222 00001', 'exec_id' => $U['a'], 'owner_id' => $U['a']]);
$c = call($admin, 'customers', 'get', null, '&id=' . $cu);
chk((int)$c['exec_id'] === $U['e'] && (int)$c['owner_id'] === $U['b'], 'saving the customer cannot change who executes it or who owns it');
chk(call($b, 'customers', 'exec', ['id' => $cu, 'user_id' => $U['e']])['unchanged'] ?? 0, 'the same person again: nothing changes');
chk(count($notes($U['e'], 'exec')) === 1, '…and no second bell');
chk(call($admin, 'customers', 'exec', ['id' => $cu, 'user_id' => $U['a']])['_code'] === 200, 'the admin can change it');
chk(call($b, 'customers', 'exec', ['id' => $cu, 'user_id' => 0])['_code'] === 200 && call($b, 'customers', 'get', null, '&id=' . $cu)['exec_id'] === null, 'the owner can clear it');
$au = $db->query("SELECT detail FROM audit_log WHERE action='exec' AND entity_id=$cu ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
chk(count($au) === 3 && $au[0] === 'Project execution: nobody → Lena Eng' && $au[2] === 'Project execution: Lena Alpha → nobody', 'the audit log says from whom to whom');
$pp = call($e, 'pipeline', 'board');
chk($pp['_code'] === 200, 'the project pipeline still loads');

// ---- 6. Mark lost / Reopen ----
$lo = (int)(call($b, 'leads', 'save', ['name' => 'Rules Lost Lead', 'phone' => '9866600001', 'status' => 'Contacted'])['id'] ?? 0);
call($b, 'leads', 'callback', ['id' => $lo, 'at' => (new DateTime('tomorrow 10:00', $tz))->format('Y-m-d H:i'), 'note' => 'ring']);
chk(call($a, 'leads', 'lost', ['id' => $lo, 'reason' => 'x'])['_code'] >= 403, 'mark lost: someone else cannot');
$r = call($b, 'leads', 'lost', ['id' => $lo, 'reason' => 'Went with another company']);
$x = $db->query("SELECT status, callback_at FROM leads WHERE id=$lo")->fetch();
chk($r['_code'] === 200 && $x['status'] === 'Lost' && $x['callback_at'] === '', 'mark lost: status Lost, call-back reminder cleared');
chk((int)$db->query("SELECT COUNT(*) FROM notes WHERE entity='leads' AND entity_id=$lo AND text='Marked lost: Went with another company' AND user='Lena Beta'")->fetchColumn() === 1, 'mark lost: a note says who and why');
chk(($rowOf($b, $lo)['status'] ?? '') === 'Lost', 'a lost lead is still in the list data (the Lost leads view shows it)');
chk(call($a, 'leads', 'lost', ['id' => $dl])['_code'] === 400, 'a lead that is already a customer cannot be marked lost');
$r = call($b, 'leads', 'reopen', ['id' => $lo]);
chk($r['_code'] === 200 && $db->query("SELECT status FROM leads WHERE id=$lo")->fetchColumn() === 'Contacted', 'reopen: back to Contacted');
chk((call($b, 'leads', 'reopen', ['id' => $lo])['unchanged'] ?? 0) === 1, 'reopen an open lead: nothing changes');
// Lost through the Status dropdown (popup Save or the Status cell): the call back goes too; no reminder, no calendar entry
$ap = (new DateTime('tomorrow', $tz))->format('Y-m-d');
call($b, 'leads', 'save', ['id' => $lo, 'name' => 'Rules Lost Lead', 'phone' => '9866600001', 'status' => 'Contacted', 'appt' => $ap]);
call($b, 'leads', 'callback', ['id' => $lo, 'at' => (new DateTime('tomorrow 09:00', $tz))->format('Y-m-d H:i'), 'note' => 'ring']);
$inCal = fn() => (bool)array_filter(call($b, 'calendar', 'list', null, "&from=$ap&to=$ap")['appts'] ?? [], fn($x) => (int)$x['id'] === $lo);
chk($inCal(), 'an open lead with an appointment is on the calendar');
call($b, 'leads', 'save', ['id' => $lo, 'name' => 'Rules Lost Lead', 'phone' => '9866600001', 'status' => 'Lost', 'appt' => $ap]);
chk($db->query("SELECT callback_at FROM leads WHERE id=$lo")->fetchColumn() === '', 'status set to Lost by Save: the call back is cleared');
chk(!$inCal(), 'a lost lead leaves the calendar');
$db->exec("UPDATE leads SET callback_at='2020-01-01 09:00', callback_sent=0 WHERE id=$lo");
call($b, 'disc', 'notifs');
chk((int)$db->query("SELECT callback_sent FROM leads WHERE id=$lo")->fetchColumn() === 0 && !(int)$db->query("SELECT COUNT(*) FROM notifs WHERE kind='callback' AND lead_id=$lo")->fetchColumn(), 'no call-back reminder for a lost lead');
$db->exec("UPDATE leads SET status='Contacted' WHERE id=$lo"); call($b, 'disc', 'notifs');
chk((int)$db->query("SELECT callback_sent FROM leads WHERE id=$lo")->fetchColumn() === 1, 'the same due call back on an open lead does send its reminder');

// ---- 7. The dashboard card: unclaimed leads from the last 24 hours, until someone claims one; two people claiming at once ----
$poolHas = fn($who, $id) => (bool)array_filter(call($who, 'meta', 'feed')['pool'] ?? [], fn($x) => (int)$x['id'] === (int)$id);
$db->exec("INSERT INTO leads(name,phone,status,source,notify,created) VALUES('Pool Old Lead','9877700001','New','Meta Ads',0,datetime('now','-3 day'))"); $pold = (int)$db->lastInsertId();
$db->exec("INSERT INTO leads(name,phone,status,source,notify,created) VALUES('Pool Day Old Lead','9877700004','New','Meta Ads',1,datetime('now','-25 hours'))"); $pday = (int)$db->lastInsertId();
$db->exec("INSERT INTO leads(name,phone,status,source,notify,created) VALUES('Pool Edge Lead','9877700005','New','Meta Ads',0,datetime('now','-23 hours'))"); $pedge = (int)$db->lastInsertId();
$db->exec("INSERT INTO leads(name,phone,status,source,notify,created) VALUES('Pool New Lead','9877700003','New','Meta Ads',0,datetime('now','-2 hours'))"); $po = (int)$db->lastInsertId();
chk(!$poolHas($admin, $pold) && !$poolHas($a, $pold) && !$poolHas($admin, $pday), 'only new leads in the card (owner 2026-12-10): unclaimed leads 3 days or 25 hours old are not in it');
chk($rowOf($admin, $pold) && ($rowOf($admin, $pold)['assigned_to'] ?? 0) == 0, '…they are still on the Leads page, unclaimed');
chk((bool)array_filter(call($admin, 'meta', 'feed')['leads'] ?? [], fn($x) => (int)$x['id'] === $pday), '…and a 25-hour-old lead not yet seen is still in the bell');
chk($poolHas($admin, $pedge) && $poolHas($a, $pedge), 'an unclaimed lead 23 hours old is still in the card');
chk($poolHas($admin, $po) && $poolHas($a, $po), 'a new unclaimed lead is in the card, even already seen');
$f = call($a, 'meta', 'feed'); $pr = array_values(array_filter($f['pool'] ?? [], fn($x) => (int)$x['id'] === $po))[0] ?? [];
chk(!empty($pr['masked']) && strpos((string)$pr['phone'], '•') !== false && ($f['pool_n'] ?? 0) >= 1, 'a claimer sees it masked until it is claimed; the card gets the count');
$fa = call($admin, 'meta', 'feed');
$want = (int)$db->query("SELECT COUNT(*) FROM leads WHERE COALESCE(assigned_to,0)=0 AND COALESCE(customer_id,0)=0 AND status NOT IN ('Won','Lost') AND created >= datetime('now','-1 day')")->fetchColumn();
chk(($fa['pool_n'] ?? -1) === $want && !array_filter($fa['pool'] ?? [], fn($x) => strtotime($x['created'] . ' UTC') < time() - 86400), "the card's count is the unclaimed leads of the last 24 hours only ($want), and no row is older");
$db->exec("DELETE FROM leads WHERE id IN ($pold,$pday,$pedge)");
// both click Claim at the same moment (curl_multi)
$mh = curl_multi_init(); $hs = [];
foreach (['a' => $a, 'b' => $b] as $k => $who) { $ch = curl_init("$base/api.php?m=leads&a=claim"); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => $who['jar'], CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode(['id' => $po, 'quiet' => 1]), CURLOPT_HTTPHEADER => ['X-Solarize: 1', 'Content-Type: application/json']]); curl_multi_add_handle($mh, $ch); $hs[$k] = $ch; }
do { curl_multi_exec($mh, $run); curl_multi_select($mh); } while ($run);
$res = []; foreach ($hs as $k => $ch) { $res[$k] = ['code' => curl_getinfo($ch, CURLINFO_HTTP_CODE), 'j' => json_decode(curl_multi_getcontent($ch), true) ?: []]; curl_multi_remove_handle($mh, $ch); }
$codes = [$res['a']['code'], $res['b']['code']]; sort($codes);
$win = $res['a']['code'] === 200 ? 'a' : 'b'; $lose = $win === 'a' ? 'b' : 'a'; $wName = $win === 'a' ? 'Lena Alpha' : 'Lena Beta';
chk($codes === [200, 409] && $holder($po) === $U[$win], 'two claims at the same moment: one gets the lead, the other 409');
chk(($res[$lose]['j']['taken_by'] ?? '') === $wName && ($res[$lose]['j']['quiet'] ?? 0) === 1 && ($res[$lose]['j']['mine'] ?? 1) === 0, 'the other is told who claimed it first (quietly: the claim window shows it)');
$again = call($win === 'a' ? $a : $b, 'leads', 'claim', ['id' => $po, 'quiet' => 1]);
chk($again['_code'] === 409 && ($again['mine'] ?? 0) === 1, 'claiming your own lead again says it is already yours');
chk(!$poolHas($admin, $po) && !$poolHas($a, $po) && !$poolHas($b, $po), 'a claimed lead leaves everyone\'s card');
$db->exec("INSERT INTO leads(name,phone,status,source,created) VALUES('Pool Lost Lead','9877700002','Lost','Meta Ads',datetime('now'))");
chk(!$poolHas($admin, (int)$db->lastInsertId()), 'a lost lead is not waiting to be claimed');
// the same claim statement raced by two separate PHP processes (the live server runs several workers): each lead is won once
// the pause between claims spins rather than sleeps: on Windows a sleep ends on the 15.6 ms clock tick, so both processes woke in step,
// the first to the lock took it again every tick and the other waited out the whole run (about 1 run in 3 ended 20 + 0)
$ids = []; for ($i = 0; $i < 20; $i++) { $db->exec("INSERT INTO leads(name,phone,status,source,created) VALUES('Race $i','98777100" . str_pad((string)$i, 2, '0', STR_PAD_LEFT) . "','New','Meta Ads',datetime('now'))"); $ids[] = (int)$db->lastInsertId(); }
$sql = (string)preg_match('/\$n = q\("(UPDATE leads SET assigned_to=\?, claimed_at=\?, updated=CURRENT_TIMESTAMP WHERE id=\? AND \(assigned_to IS NULL OR assigned_to=0\))"/', file_get_contents(dirname(__DIR__) . '/api/claims.php'), $mm) ? $mm[1] : '';
chk($sql !== '', 'the claim endpoint still uses the one conditional update');
$code = '$d=new PDO("sqlite:".$argv[1]);$d->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$d->exec("PRAGMA busy_timeout=10000");$s=$d->prepare($argv[3]);$w=[];while(microtime(true)<(float)$argv[4])usleep(200);foreach(explode(",",$argv[2]) as $i){$s->execute([(int)$argv[5],gmdate("Y-m-d H:i:s"),(int)$i]);if($s->rowCount())$w[]=$i;$z=microtime(true)+0.004;while(microtime(true)<$z);}echo implode(",",$w);';
$go = sprintf('%.3f', microtime(true) + 1.5); $pp = []; $out = [];
foreach ([$U['a'], $U['b']] as $k => $uidN) { $cmd = [PHP_BINARY, '-r', $code, $dbPath, implode(',', $k ? array_reverse($ids) : $ids), $sql, $go, (string)$uidN]; $pp[$k] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$k]); }
foreach ($pp as $k => $p) { $out[$k] = array_filter(explode(',', trim(stream_get_contents($pipes[$k][1])))); $er = trim(stream_get_contents($pipes[$k][2])); if ($er !== '') echo "  race stderr $k: " . substr($er, 0, 300) . "
"; fclose($pipes[$k][1]); fclose($pipes[$k][2]); proc_close($p); }
$both = array_intersect($out[0], $out[1]); $all = array_unique(array_merge($out[0], $out[1]));
$okHold = true; foreach ($ids as $i) { $h = $holder($i); if (in_array((string)$i, $out[0], true) ? $h !== $U['a'] : (in_array((string)$i, $out[1], true) ? $h !== $U['b'] : true)) $okHold = false; }
chk(!$both && count($all) === 20 && $okHold && $out[0] && $out[1], 'two processes racing for 20 leads: every lead won exactly once (' . count($out[0]) . ' + ' . count($out[1]) . ')');
// the admin names themself
$r = call($a, 'user', 'myname', ['name' => 'Someone Else']);
chk($r['_code'] === 403, 'only the admin uses Add your name (others are named on the Users page)');
chk(call($admin, 'user', 'myname', ['name' => 'Admin'])['_code'] === 400 && call($admin, 'user', 'myname', ['name' => 'J'])['_code'] === 400, 'not the role word, not one letter');
$r = call($admin, 'user', 'myname', ['name' => '  Akhil   Joseph ']); $st = call($admin, 'auth', 'status'); if ($r['_code'] !== 200 || ($st['user']['name'] ?? '') !== 'Akhil Joseph') echo '  debug: ' . json_encode($r) . ' ' . json_encode($st['user'] ?? null) . "
";
chk($r['_code'] === 200 && $r['name'] === 'Akhil Joseph' && (call($admin, 'auth', 'status')['user']['name'] ?? '') === 'Akhil Joseph', 'the admin\'s name is saved and the session greets them with it');
call($admin, 'user', 'myname', ['name' => 'Boss']);

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
