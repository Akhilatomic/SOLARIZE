<?php
// Signed quotations, step 1: storage, version token, state on lists/get, Recycle bin keeps the signed copy.
// Usage: php tests/quote_sign_api_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/'); $dbPath = $argv[2] ?? '';
require_once __DIR__ . '/_onboard.php';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/qsjar_' . $name . '_' . getmypid() . '.txt']; }
function call($who, $m, $a, $body = null, $qs = '') {
  global $base;
  $ch = curl_init("$base/api.php?m=$m&a=$a$qs"); $h = ['X-Solarize: 1'];
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $who['jar'], CURLOPT_COOKIEFILE => $who['jar']]);
  if ($body !== null) { curl_setopt($ch, CURLOPT_POST, true); $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
  curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
  $txt = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  $j = json_decode((string)$txt, true); if (!is_array($j)) $j = ['_text' => $txt];
  $j['_code'] = $code; return $j;
}
echo "Signed quotations: storage, version, state\n";
if ($dbPath === '' || !is_file($dbPath)) { echo "  FAIL needs the sqlite path\n"; exit(1); }
$db = new PDO('sqlite:' . $dbPath); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec('PRAGMA busy_timeout=5000');
$admin = actor('admin'); $sales = actor('sales'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$u = call($admin, 'admin', 'user_save', ['name' => 'QS Seller', 'username' => 'qsseller', 'role' => 'sales', 'active' => 1, 'can_claim' => 0, 'password' => $pw]);
chk(!empty($u['id']), 'sales user created');
chk(call($sales, 'auth', 'login', ['username' => 'qsseller', 'password' => $pw])['_code'] === 200, 'sales signed in');

$cols = fn($t) => array_column($db->query("PRAGMA table_info($t)")->fetchAll(), 'name');
chk($cols('quote_sign') === ['quote_id', 'req_by', 'req_at', 'signed_by', 'signed_at', 'file', 'name', 'size', 'ver'] && $cols('quote_log') === ['id', 'quote_id', 'via', 'to_whom', 'to_addr', 'user_id', 'created'] && in_array('quote_id', $cols('notifs'), true),
  'schema: quote_sign and quote_log exist, notifs has quote_id');
chk((int)$db->query('PRAGMA user_version')->fetchColumn() >= 80, 'schema version is 80');
chk((int)$db->query("SELECT COUNT(*) FROM sqlite_master WHERE type='index' AND tbl_name='notifs' AND sql LIKE '%(quote_id)%'")->fetchColumn() === 1, 'schema: notifs has an index on quote_id');

$doc = fn($name, $price = 150000) => ['price' => $price, 'customer' => ['name' => $name], 'items' => new stdClass()];
$lead = (int)(call($admin, 'leads', 'save', ['name' => 'Test Sign Lead', 'phone' => '9800000401'])['id'] ?? 0);
$cust = (int)(onb($admin, 'customers', 'save', ['name' => 'Test Sign Customer', 'phone' => '9800000402'])['id'] ?? 0);
chk($lead > 0 && $cust > 0, 'lead and customer made');
$q1 = (int)(call($admin, 'qm', 'save', ['lead_id' => $lead, 'status' => 'Draft', 'doc' => $doc('Test Sign Lead')])['id'] ?? 0);
$q2 = (int)(call($admin, 'qm', 'save', ['customer_id' => $cust, 'status' => 'Draft', 'doc' => $doc('Test Sign Customer')])['id'] ?? 0);
chk($q1 > 0 && $q2 > 0, 'two maker quotations saved');

$byId = []; foreach (call($sales, 'quotes', 'list') as $x) if (is_array($x) && isset($x['id'])) $byId[(int)$x['id']] = $x;
chk(isset($byId[$q1]) && $byId[$q1]['sign_state'] === '' && array_key_exists('signed_at', $byId[$q1]) && (int)$byId[$q1]['maker'] === 1, "quotes list: an unsigned quotation has sign_state '' and maker 1");
$g = call($sales, 'quotes', 'get', null, "&id=$q1");
chk(($g['sign']['state'] ?? 'x') === '' && preg_match('/^[0-9a-f]{40}$/', $g['sign']['ver'] ?? '') === 1 && ($g['sign']['sealed'] ?? null) === false, "quotes get: sign.state '' and a 40-char ver");

require_once __DIR__ . '/../api/quote_sign.php';
$a = ['price' => 150000, 'customer' => ['name' => 'X', 'mobile' => '1'], 'items' => ['panels' => [['pid' => 1, 'qty' => 4], ['pid' => 2, 'qty' => 1]]], 'number' => 'QT-1'];
$b = ['number' => 'QT-9', 'seal' => true, 'items' => ['panels' => [['qty' => 4, 'pid' => 1], ['qty' => 1, 'pid' => 2]]], 'customer' => ['mobile' => '1', 'name' => 'X'], 'price' => 150000];
chk(qs_ver($a) === qs_ver($b), 'ver ignores seal and number (and key order)');
chk(qs_ver($a) !== qs_ver(['price' => 160000] + $a), 'ver changes with the price');
$c = $a; $c['items']['panels'] = array_reverse($c['items']['panels']);
chk(qs_ver($a) !== qs_ver($c), 'ver keeps list order');
$v0 = $g['sign']['ver'];
call($admin, 'qm', 'save', ['id' => $q1, 'lead_id' => $lead, 'status' => 'Draft', 'doc' => $doc('Test Sign Lead') + ['seal' => true]]);
$g2 = call($admin, 'quotes', 'get', null, "&id=$q1");
chk(($g2['sign']['sealed'] ?? null) === true && $g2['sign']['ver'] === $v0, 'a sealed save keeps the ver and reports sealed');
call($admin, 'qm', 'save', ['id' => $q1, 'lead_id' => $lead, 'status' => 'Draft', 'doc' => $doc('Test Sign Lead', 160000)]);
chk(call($admin, 'quotes', 'get', null, "&id=$q1")['sign']['ver'] !== $v0, 'a price change changes the ver through the API');

/* a signed copy in uploads goes to the Recycle bin with the quotation and comes back with it */
$dir = dirname($dbPath) . '/uploads'; $tdir = dirname($dbPath) . '/trash'; if (!is_dir($dir)) mkdir($dir, 0750, true);
/* a signed row made by hand: its ver is the version of the stored doc, as `sign` writes it (a row whose ver does not match counts as not signed) */
$mk = function ($qid, $fn) use ($db, $dir) { file_put_contents("$dir/$fn", "%PDF-1.4 signed\n"); $ver = qs_ver(qs_doc(['doc' => $db->query('SELECT doc FROM quotes WHERE id=' . (int)$qid)->fetchColumn()]));
  $db->prepare("INSERT OR REPLACE INTO quote_sign(quote_id,req_by,req_at,signed_by,signed_at,file,name,size,ver) VALUES(?,1,'2026-11-26 10:00:00',1,'2026-11-26 11:00:00',?,?,16,?)")->execute([$qid, $fn, 'signed.pdf', $ver]); };
$stateOf = function ($who, $qid) { foreach (call($who, 'quotes', 'list') as $x) if (is_array($x) && ($x['id'] ?? 0) == $qid) return $x['sign_state'] . '|' . $x['signed_at']; return 'missing'; };
$mk($q1, "qs_test_$q1.pdf");
chk($stateOf($sales, $q1) === 'signed|2026-11-26 11:00:00', 'quotes list shows signed and the date for a signed quotation');
chk(call($sales, 'quotes', 'get', null, "&id=$q1")['sign']['state'] === 'signed', 'quotes get shows signed');
$db->prepare("UPDATE quote_sign SET file='' WHERE quote_id=?")->execute([$q1]);
chk(str_starts_with($stateOf($sales, $q1), 'waiting|'), 'a request without a file is waiting');
$db->prepare('UPDATE quote_sign SET file=? WHERE quote_id=?')->execute(["qs_test_$q1.pdf", $q1]);
$db->prepare('INSERT INTO quote_log(quote_id,via,to_whom) VALUES(?,?,?)')->execute([$q1, 'whatsapp', 'customer']);
$d = call($admin, 'quotes', 'delete', ['id' => $q1]);
chk(($d['ok'] ?? false) && !is_file("$dir/qs_test_$q1.pdf") && !(int)$db->query("SELECT COUNT(*) FROM quote_sign WHERE quote_id=$q1")->fetchColumn() && !(int)$db->query("SELECT COUNT(*) FROM quote_log WHERE quote_id=$q1")->fetchColumn(), 'delete: the signed copy leaves uploads and the rows go');
$tid = 0; foreach (call($admin, 'trash', 'list')['rows'] ?? [] as $t) if ($t['kind'] === 'Quotation' && ($t['files'] ?? 0) == 1) { $tid = (int)$t['id']; break; }
chk($tid > 0 && is_file("$tdir/qs_test_$q1.pdf"), 'the signed copy sits in the Recycle bin');
$rs = call($admin, 'trash', 'restore', ['id' => $tid]);
chk(($rs['ok'] ?? false) && is_file("$dir/qs_test_$q1.pdf") && (int)$db->query("SELECT COUNT(*) FROM quote_sign WHERE quote_id=$q1")->fetchColumn() === 1 && (int)$db->query("SELECT COUNT(*) FROM quotes WHERE id=$q1")->fetchColumn() === 1, 'restore: quotation, row and file are back');
chk(call($admin, 'quotes', 'get', null, "&id=$q1")['sign']['state'] === 'signed', 'restored quotation is signed again');
chk((int)$db->query("SELECT COUNT(*) FROM quote_log WHERE quote_id=$q1 AND via='whatsapp'")->fetchColumn() === 1, 'restore: the share log row is back');

/* customer get rows, and deleting the customer keeps the signed copy in the bin too */
$mk($q2, "qs_test_$q2.pdf");
$cg = call($admin, 'customers', 'get', null, "&id=$cust"); $row = null; foreach ($cg['quotes'] ?? [] as $x) if (($x['id'] ?? 0) == $q2) $row = $x;
chk($row && $row['sign_state'] === 'signed' && $row['signed_at'] === '2026-11-26 11:00:00' && (int)$row['maker'] === 1, 'customer get quotes rows carry sign_state, signed_at and maker');
call($admin, 'customers', 'delete', ['id' => $cust]);
chk(!is_file("$dir/qs_test_$q2.pdf") && is_file("$tdir/qs_test_$q2.pdf") && !(int)$db->query("SELECT COUNT(*) FROM quote_sign WHERE quote_id=$q2")->fetchColumn(), 'deleting a customer moves its signed copies to the Recycle bin');

/* notifications can point at a quotation */
$bossId = (int)$db->query("SELECT id FROM users WHERE username='boss'")->fetchColumn();
$db->prepare('INSERT INTO notifs(user_id,kind,quote_id,text) VALUES(?,?,?,?)')->execute([$bossId, 'sign_req', $q1, 'probe']);
$hit = null; foreach (call($admin, 'disc', 'notifs')['rows'] ?? [] as $n) if (($n['text'] ?? '') === 'probe') $hit = $n;
chk($hit && (int)$hit['quote_id'] === $q1 && ($hit['quote_no'] ?? '') !== '', 'notifs feed returns quote_id and quote_no');
$db->exec("DELETE FROM notifs WHERE text='probe'");

/* ---- step 2: ask an admin to sign / cancel ---- */
$sellerName = (string)$db->query("SELECT name FROM users WHERE username='qsseller'")->fetchColumn();
$sellerId = (int)$db->query("SELECT id FROM users WHERE username='qsseller'")->fetchColumn();
call($admin, 'admin', 'user_save', ['name' => 'QS Other', 'username' => 'qsother', 'role' => 'sales', 'active' => 1, 'can_claim' => 0, 'password' => $pw]);
$other = actor('other'); call($other, 'auth', 'login', ['username' => 'qsother', 'password' => $pw]);
call($admin, 'admin', 'user_save', ['name' => 'QS Associate', 'username' => 'qsba', 'role' => 'ba', 'active' => 1, 'can_claim' => 0, 'password' => $pw]);
$ba = actor('ba'); call($ba, 'auth', 'login', ['username' => 'qsba', 'password' => $pw]);
$q3 = (int)(call($admin, 'qm', 'save', ['lead_id' => $lead, 'status' => 'Draft', 'doc' => $doc('Test Sign Lead', 170000)])['id'] ?? 0);
$no3 = (string)$db->query("SELECT number FROM quotes WHERE id=$q3")->fetchColumn();
$nCount = fn($qid) => (int)$db->query("SELECT COUNT(*) FROM notifs WHERE kind='sign_req' AND quote_id=$qid")->fetchColumn();
$r = call($sales, 'qm', 'sign_req', ['id' => $q3]);
chk(($r['ok'] ?? false) && ($r['sign']['state'] ?? '') === 'waiting' && (int)$r['sign']['req_by'] === $sellerId, 'sign_req: sales asks, answer is ok with sign.state waiting');
$admins = array_map('intval', $db->query("SELECT id FROM users WHERE role='admin' AND active=1")->fetchAll(PDO::FETCH_COLUMN));
$want = "$sellerName asks you to sign quotation $no3 · Test Sign Lead"; $okN = count($admins) > 0;
foreach ($admins as $aid) { $st = $db->prepare("SELECT text FROM notifs WHERE kind='sign_req' AND quote_id=? AND user_id=?"); $st->execute([$q3, $aid]); $t = $st->fetchAll(PDO::FETCH_COLUMN); if ($t !== [$want]) $okN = false; }
chk($okN && $nCount($q3) === count($admins), 'sign_req: every admin gets a sign_req notif with quote_id and the exact text');
$lr = null; foreach (call($sales, 'quotes', 'list') as $x) if (is_array($x) && ($x['id'] ?? 0) == $q3) $lr = $x;
$g3 = call($sales, 'quotes', 'get', null, "&id=$q3");
chk($lr && $lr['sign_state'] === 'waiting' && $g3['sign']['state'] === 'waiting', 'sign_req: state becomes waiting on list and get');
$r = call($sales, 'qm', 'sign_req', ['id' => $q3]);
chk(($r['ok'] ?? false) && $nCount($q3) === count($admins), 'sign_req twice: ok and no second notification');
$cust2 = (int)(onb($admin, 'customers', 'save', ['name' => 'Test Sign Customer Two', 'phone' => '9800000403'])['id'] ?? 0);
$q4 = (int)(call($admin, 'qm', 'save', ['customer_id' => $cust2, 'status' => 'Draft', 'doc' => $doc('Test Sign Customer Two')])['id'] ?? 0);
call($sales, 'qm', 'sign_req', ['id' => $q4]);
chk(strpos((string)$db->query("SELECT text FROM notifs WHERE kind='sign_req' AND quote_id=$q4 LIMIT 1")->fetchColumn(), '· Test Sign Customer Two') !== false, 'sign_req: a customer quotation uses the customer name');
$mk($q4, "qs_test_$q4.pdf");
$r = call($sales, 'qm', 'sign_req', ['id' => $q4]);
chk($r['_code'] === 409 && ($r['error'] ?? '') === 'already signed', 'sign_req on a signed quotation: 409 "already signed"');
$db->exec("INSERT INTO quotes(lead_id,number,date,items,gst_rate,subsidy,terms,status,total,doc,made_by) VALUES($lead,'QS-NODOC','2026-11-26','[]',0,0,'','Draft',0,'',1)");
$q5 = (int)$db->lastInsertId();
chk(call($sales, 'qm', 'sign_req', ['id' => $q5])['_code'] === 400 && call($sales, 'qm', 'sign_req', ['id' => 99999999])['_code'] === 404, 'sign_req on a quotation without a maker doc: 400 (unknown id 404)');
chk(call($ba, 'qm', 'sign_req', ['id' => $q3])['_code'] === 403, 'sign_req: a BA gets 403');
$q6 = (int)(call($admin, 'qm', 'save', ['lead_id' => $lead, 'status' => 'Draft', 'doc' => $doc('Test Sign Lead', 180000)])['id'] ?? 0);
$r = call($admin, 'qm', 'sign_req', ['id' => $q6]);
chk(($r['ok'] ?? false) && $nCount($q6) === 0 && ($r['sign']['state'] ?? 'x') === '', 'sign_req by an admin: ok, no request created, no notification');
chk(call($other, 'qm', 'sign_cancel', ['id' => $q3])['_code'] === 403 && ($db->query("SELECT req_by FROM quote_sign WHERE quote_id=$q3")->fetchColumn() == $sellerId), 'sign_cancel by another sales user: 403, request stays');
$r = call($sales, 'qm', 'sign_cancel', ['id' => $q3]);
chk(($r['ok'] ?? false) && ($r['sign']['state'] ?? 'x') === '' && (int)$db->query("SELECT COUNT(*) FROM quote_sign WHERE quote_id=$q3")->fetchColumn() === 0, 'sign_cancel by the requester clears it');
call($sales, 'qm', 'sign_req', ['id' => $q3]);
$r = call($admin, 'qm', 'sign_cancel', ['id' => $q3]);
chk(($r['ok'] ?? false) && ($r['sign']['state'] ?? 'x') === '', 'sign_cancel by an admin: ok');
$r = call($sales, 'qm', 'sign_cancel', ['id' => $q3]);
chk(($r['ok'] ?? false) && ($r['sign']['state'] ?? 'x') === '', 'sign_cancel with nothing waiting: ok');
chk(call($sales, 'qm', 'sign_cancel', ['id' => $q4])['_code'] === 409, 'sign_cancel on a signed quotation: 409 (the signed copy stays)');
call($sales, 'qm', 'sign_req', ['id' => $q3]);
$db->prepare('INSERT INTO quote_log(quote_id,via,to_whom,to_addr,user_id) VALUES(?,?,?,?,?)')->execute([$q3, 'email', 'customer', 'x@example.com', $sellerId]);
$si = call($sales, 'qm', 'sign_info', null, "&id=$q3");
chk(($si['sign']['state'] ?? '') === 'waiting' && count($si['shares'] ?? []) === 1 && $si['shares'][0]['via'] === 'email' && $si['shares'][0]['to_addr'] === 'x@example.com' && $si['shares'][0]['who'] === $sellerName && !empty($si['shares'][0]['created']), 'sign_info: sales gets state and shares');
chk(call($ba, 'qm', 'sign_info', null, "&id=$q3")['_code'] === 403, 'sign_info: a BA gets 403');
for ($i = 0; $i < 6; $i++) $db->prepare('INSERT INTO quote_log(quote_id,via,to_whom) VALUES(?,?,?)')->execute([$q3, 'whatsapp', 'customer']);
chk(count(call($sales, 'qm', 'sign_info', null, "&id=$q3")['shares']) === 5, 'sign_info: only the latest 5 shares');


/* ---- step 3: the admin signs (uploads the signed PDF), everyone downloads it ---- */
function mcall($who, $a, $fields, $file = true, $qs = '') {
  global $base; $pdf = __DIR__ . '/../assets/kseb/blank.pdf';
  $ch = curl_init("$base/api.php?m=qm&a=$a$qs");
  $post = $fields; if ($file) $post['file'] = new CURLFile($pdf, 'application/pdf', 'Signed Quote.pdf');
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $who['jar'], CURLOPT_COOKIEFILE => $who['jar'], CURLOPT_POST => true, CURLOPT_POSTFIELDS => $post, CURLOPT_HTTPHEADER => ['X-Solarize: 1']]);
  $txt = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  $j = json_decode((string)$txt, true); if (!is_array($j)) $j = ['_text' => $txt]; $j['_code'] = $code; return $j;
}
function rawget($who, $qs) {
  global $base; $ch = curl_init("$base/api.php?m=qm&a=signed$qs");
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIEJAR => $who['jar'], CURLOPT_COOKIEFILE => $who['jar']]);
  $res = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
  return ['code' => $code, 'head' => substr($res, 0, $hs), 'body' => substr($res, $hs)];
}
/* files keep of a quotation's PDF as a browser makes it (not the signed file) */
function keep($who, $cid, $qid) {
  global $base; $pdf = sys_get_temp_dir() . '/qs_keep_' . getmypid() . '.pdf'; file_put_contents($pdf, "%PDF-1.4\n% a quotation pdf made in the browser\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
  $ch = curl_init("$base/api.php?m=files&a=keep&customer_id=$cid&gen=quote:$qid");
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $who['jar'], CURLOPT_COOKIEFILE => $who['jar'], CURLOPT_POST => true, CURLOPT_HTTPHEADER => ['X-Solarize: 1'],
    CURLOPT_POSTFIELDS => ['file' => new CURLFile($pdf, 'application/pdf', 'Quotation.pdf'), 'title' => 'Quotation']]);
  $txt = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch); @unlink($pdf);
  $j = json_decode((string)$txt, true); if (!is_array($j)) $j = ['_text' => $txt]; $j['_code'] = $code; return $j;
}
/* the Recycle bin entry (kind Signed quotation) that holds a signed file */
$binOf = fn($f) => (int)$db->query("SELECT id FROM trash WHERE kind='Signed quotation' AND data LIKE " . $db->quote('%' . $f . '%') . ' ORDER BY id DESC LIMIT 1')->fetchColumn();
$NOMATCH = 'This signed copy no longer matches the quotation — sign it again';
$pdfBytes = file_get_contents(__DIR__ . '/../assets/kseb/blank.pdf');
$adminId = (int)$db->query("SELECT id FROM users WHERE username='boss'")->fetchColumn();
$admName = (string)$db->query("SELECT name FROM users WHERE username='boss'")->fetchColumn();
$qS = (int)(call($admin, 'qm', 'save', ['customer_id' => $cust2, 'status' => 'Draft', 'doc' => $doc('Test Sign Customer Two', 190000)])['id'] ?? 0); $otherId = (int)$db->query("SELECT id FROM users WHERE username='qsother'")->fetchColumn(); $db->exec("UPDATE quotes SET made_by=$otherId WHERE id=$qS");
call($sales, "qm", "sign_req", ["id" => $qS]);
$noS = (string)$db->query("SELECT number FROM quotes WHERE id=$qS")->fetchColumn();
$verS = call($admin, 'quotes', 'get', null, "&id=$qS")['sign']['ver'];
chk(mcall($sales, 'sign', ['id' => $qS, 'ver' => $verS])['_code'] === 403, 'sign: sales gets 403');
chk(mcall($ba, 'sign', ['id' => $qS, 'ver' => $verS])['_code'] === 403, 'sign: a BA gets 403');
chk(mcall($admin, 'sign', ['id' => 99999999, 'ver' => $verS])['_code'] === 404, 'sign: unknown quotation 404');
chk(mcall($admin, 'sign', ['id' => $q5, 'ver' => 'x'])['_code'] === 400, 'sign: a quotation without a maker doc 400');
$r = mcall($admin, 'sign', ['id' => $qS, 'ver' => str_repeat('0', 40)]);
chk($r['_code'] === 409 && ($r['error'] ?? '') === 'This quotation was changed — open it again' && ($r['quiet'] ?? null) === 0 && (string)$db->query("SELECT COALESCE(file,'') FROM quote_sign WHERE quote_id=$qS")->fetchColumn() === '', 'stale version refused (409, nothing stored)');
chk(mcall($admin, 'sign', ['id' => $qS, 'ver' => $verS], false)['_code'] === 400, 'sign: no file 400');
$db->exec("UPDATE quotes SET updated='2026-01-01 00:00:00', edit_by='' WHERE id=$qS"); $beforeEdit = $db->query("SELECT updated||'|'||COALESCE(edit_by,'') FROM quotes WHERE id=$qS")->fetchColumn();
$db->exec("DELETE FROM notifs WHERE quote_id=$qS");
$r = mcall($admin, 'sign', ['id' => $qS, 'ver' => $verS]);
$sr = $db->query("SELECT * FROM quote_sign WHERE quote_id=$qS")->fetch();
$stored = $sr ? $dir . '/' . $sr['file'] : '';
chk(($r['ok'] ?? false) && ($r['sign']['state'] ?? '') === 'signed' && $sr && preg_match('/^[0-9a-f]{24}\.pdf$/', $sr['file']) && is_file($stored) && file_get_contents($stored) === $pdfBytes && $sr['name'] === 'Signed Quote.pdf' && (int)$sr['signed_by'] === $adminId && (int)$sr['req_by'] === 0 && $sr['ver'] === $verS && (int)$sr['size'] === strlen($pdfBytes), 'sign: admin stores the file, state signed, req cleared');
$sd = json_decode((string)$db->query("SELECT doc FROM quotes WHERE id=$qS")->fetchColumn(), true);
chk(($sd['seal'] ?? null) === true && $db->query("SELECT updated||'|'||COALESCE(edit_by,'') FROM quotes WHERE id=$qS")->fetchColumn() === $beforeEdit && call($admin, 'quotes', 'get', null, "&id=$qS")['sign']['ver'] === $verS, 'sign: doc.seal true, updated/edit_by untouched, ver unchanged');
$nt = fn($qid, $uid) => $db->query("SELECT text FROM notifs WHERE kind='signed' AND quote_id=$qid AND user_id=$uid")->fetchAll(PDO::FETCH_COLUMN);
$wantSigned = "$admName added the seal & signature to quotation $noS · Test Sign Customer Two";
chk($nt($qS, $adminId) === [] && $nt($qS, $sellerId) === [$wantSigned] && $nt($qS, $otherId) === [$wantSigned], 'signed: creator and requester notified once each with the exact text; the admin is not');
$cf = $db->query("SELECT * FROM files WHERE customer_id=$cust2 AND gen='quote:$qS'")->fetchAll();
chk(count($cf) === 1 && $cf[0]['kind'] === 'gen' && $cf[0]['item'] === "Quotation $noS · signed" && $cf[0]['life'] !== null && (int)$cf[0]['life'] === 0 && $cf[0]['path'] !== $sr['file'] && is_file("$dir/" . $cf[0]['path']) && file_get_contents("$dir/" . $cf[0]['path']) === $pdfBytes, 'signed: customer quotation → Documents copy gen quote:<id>, life 0, item "Quotation <no> · signed", a separate copy');
/* lead quotation: no files row */
$qL = (int)(call($sales, 'qm', 'save', ['lead_id' => $lead, 'status' => 'Draft', 'doc' => $doc('Test Sign Lead', 195000)])['id'] ?? 0);
$verL = call($admin, 'quotes', 'get', null, "&id=$qL")['sign']['ver'];
$filesBefore = (int)$db->query('SELECT COUNT(*) FROM files')->fetchColumn();
$r = mcall($admin, 'sign', ['id' => $qL, 'ver' => $verL]);
chk(($r['ok'] ?? false) && (int)$db->query('SELECT COUNT(*) FROM files')->fetchColumn() === $filesBefore, 'signed: lead quotation → no files row');
/* re-sign */
$oldFile = $sr['file']; $oldDoc = $cf[0]['path'];
$r = mcall($admin, 'sign', ['id' => $qS, 'ver' => $verS]);
$sr2 = $db->query("SELECT * FROM quote_sign WHERE quote_id=$qS")->fetch();
$tdir2 = dirname($dbPath) . '/trash';
$inBin = (int)$db->query("SELECT COUNT(*) FROM trash WHERE kind='Signed quotation'")->fetchColumn() >= 1;
$cf2 = $db->query("SELECT * FROM files WHERE customer_id=$cust2 AND gen='quote:$qS'")->fetchAll();
chk(($r['ok'] ?? false) && $sr2['file'] !== $oldFile && is_file("$dir/" . $sr2['file']) && !is_file("$dir/$oldFile") && is_file("$tdir2/$oldFile") && $inBin, 're-sign: older file goes to the Recycle bin');
chk(count($cf2) === 1 && $cf2[0]['path'] !== $oldDoc, 're-sign: the Documents copy is replaced, still one');
$wantUpd = "$admName updated the signed quotation $noS · Test Sign Customer Two";
chk($nt($qS, $otherId) === [$wantSigned, $wantUpd], 're-sign: notif text "updated the signed quotation"');
/* the older copy of a re-signed quotation cannot come back over the newer one */
$tOld = $binOf($oldFile); $r = call($admin, 'trash', 'restore', ['id' => $tOld]); clearstatcache();
chk($tOld > 0 && $r['_code'] === 409 && ($r['error'] ?? '') === $NOMATCH && (string)$db->query("SELECT file FROM quote_sign WHERE quote_id=$qS")->fetchColumn() === $sr2['file'] && is_file("$tdir2/$oldFile") && !is_file("$dir/$oldFile")
  && (int)$db->query("SELECT COUNT(*) FROM trash WHERE id=$tOld")->fetchColumn() === 1 && count($db->query("SELECT id FROM files WHERE gen='quote:$qS'")->fetchAll()) === 1, 're-sign: restoring the older signed copy is refused (409), the newer one stays');
/* a signed copy whose quotation is gone does not come back (it would sit there and turn up on a later quotation of that id) */
$db->prepare("INSERT INTO trash(kind,label,data,deleted_by,deleted_at) VALUES('Signed quotation','gone',?,'Test',CURRENT_TIMESTAMP)")->execute([json_encode(['rows' => [['quote_sign', [['quote_id' => 99999999, 'signed_by' => 1, 'signed_at' => '2026-11-26 11:00:00', 'file' => 'qs_gone.pdf', 'name' => 'x.pdf', 'size' => 1, 'ver' => 'v']]]], 'files' => [], 'needs' => [], 'relink' => []])]);
$tGone = (int)$db->lastInsertId(); $r = call($admin, 'trash', 'restore', ['id' => $tGone]);
chk($r['_code'] === 409 && ($r['error'] ?? '') === $NOMATCH && !(int)$db->query('SELECT COUNT(*) FROM quote_sign WHERE quote_id=99999999')->fetchColumn(), 'restore of a signed copy whose quotation is deleted: refused (409), no row');
$db->exec("DELETE FROM trash WHERE id=$tGone");
/* GET */
$g1 = rawget($sales, "&id=$qS"); $g2 = rawget($sales, "&id=$qS&dl=1");
chk($g1['code'] === 200 && $g1['body'] === $pdfBytes && stripos($g1['head'], 'application/pdf') !== false && stripos($g1['head'], 'inline; filename="Signed Quote.pdf"') !== false && stripos($g1['head'], 'private, no-store') !== false, 'signed GET: sales downloads the same bytes, inline');
chk($g2['code'] === 200 && stripos($g2['head'], 'attachment; filename="Signed Quote.pdf"') !== false, 'signed GET: dl=1 is an attachment');
chk(rawget($ba, "&id=$qS")['code'] === 403 && rawget($sales, '&id=99999999')['code'] === 404 && rawget($sales, "&id=$q6")['code'] === 404, 'signed GET: BA 403; unknown id 404; unsigned quotation 404');

/* a signed row whose ver is not the version of the stored doc (the content changed, the file was not taken off) counts as not signed */
$db->exec("UPDATE quote_sign SET ver='stale' WHERE quote_id=$qS");
$gS = call($sales, 'quotes', 'get', null, "&id=$qS"); $slS = call($sales, 'qm', 'share_log', ['id' => $qS, 'via' => 'pdf', 'to_whom' => 'customer']);
chk(($gS['sign']['state'] ?? 'x') === '' && ($gS['sign']['signed_at'] ?? 'x') === '' && (call($sales, 'qm', 'sign_info', null, "&id=$qS")['sign']['state'] ?? 'x') === '', 'a row whose ver no longer matches: quotes get and sign_info report it unsigned');
chk(rawget($sales, "&id=$qS")['code'] === 404 && $slS['_code'] === 409 && ($slS['error'] ?? '') === 'This quotation is not signed', 'a row whose ver no longer matches: signed GET 404, share_log 409');
$k = keep($sales, $cust2, $qS); $dS = $db->query("SELECT * FROM files WHERE gen='quote:$qS'")->fetch();
chk($k['_code'] === 200 && !isset($k['signed']) && (int)($k['life'] ?? -1) === 120 && $dS && $dS['item'] === 'Quotation' && file_get_contents("$dir/" . $dS['path']) !== $pdfBytes, 'a row whose ver no longer matches: files keep stores the browser copy, not the signed file');
$db->prepare('UPDATE quote_sign SET ver=? WHERE quote_id=?')->execute([$verS, $qS]);
chk((call($sales, 'quotes', 'get', null, "&id=$qS")['sign']['state'] ?? '') === 'signed' && rawget($sales, "&id=$qS")['code'] === 200, 'the ver matching again: signed again');

/* a stored doc that is not a JSON object cannot be signed: 400, no file, no row */
$qB = (int)(call($admin, 'qm', 'save', ['lead_id' => $lead, 'status' => 'Draft', 'doc' => $doc('Test Sign Lead', 196000)])['id'] ?? 0);
$db->exec("UPDATE quotes SET doc='[1,2]' WHERE id=$qB");
$upBefore = count(glob("$dir/*.pdf"));
$r = mcall($admin, 'sign', ['id' => $qB, 'ver' => qs_ver([1, 2])]);
chk($r['_code'] === 400 && ($r['error'] ?? '') === 'This quotation cannot be signed' && !(int)$db->query("SELECT COUNT(*) FROM quote_sign WHERE quote_id=$qB")->fetchColumn() && count(glob("$dir/*.pdf")) === $upBefore, 'sign: a non-object doc is refused (400), nothing stored');
/* the Documents copy failing (copy() returns false) is not reachable without breaking the filesystem: not tested */


/* ---- step 4: edits after signing, the Documents copy, the lead clock ---- */
$cust3 = (int)(onb($admin, 'customers', 'save', ['name' => 'Test Sign Customer Three', 'phone' => '9800000404'])['id'] ?? 0);
$adminIds = array_map('intval', $db->query("SELECT id FROM users WHERE role='admin' AND active=1")->fetchAll(PDO::FETCH_COLUMN));
$signNew = function ($doc3, $cid = null, $leadId = null) use ($admin, $sales) {
  $body = ['status' => 'Draft', 'doc' => $doc3]; if ($cid) $body['customer_id'] = $cid; else $body['lead_id'] = $leadId;
  $id = (int)(call($sales, 'qm', 'save', $body)['id'] ?? 0);
  $ver = call($admin, 'quotes', 'get', null, "&id=$id")['sign']['ver'];
  $r = mcall($admin, 'sign', ['id' => $id, 'ver' => $ver]);
  return [$id, $r];
};
$fileOf = fn($qid) => (string)$db->query("SELECT COALESCE(file,'') FROM quote_sign WHERE quote_id=$qid")->fetchColumn();
$sealOf = fn($qid) => (json_decode((string)$db->query("SELECT doc FROM quotes WHERE id=$qid")->fetchColumn(), true)['seal'] ?? false);
$lostN = fn($qid) => $db->query("SELECT user_id||':'||text FROM notifs WHERE kind='sign_lost' AND quote_id=$qid ORDER BY user_id")->fetchAll(PDO::FETCH_COLUMN);
$dcopy = fn($qid) => $db->query("SELECT * FROM files WHERE gen='quote:$qid'")->fetch();

/* no-change save and a status change keep the signature */
[$qK, $r] = $signNew($doc('Test Sign Customer Three', 210000), $cust3);
$noK = (string)$db->query("SELECT number FROM quotes WHERE id=$qK")->fetchColumn(); $fK = $fileOf($qK);
chk(($r['ok'] ?? false) && $fK !== '' && $sealOf($qK) === true, 'step 4 set-up: a quotation made by sales is signed');
$r = call($sales, 'qm', 'save', ['id' => $qK, 'customer_id' => $cust3, 'status' => 'Draft', 'doc' => $doc('Test Sign Customer Three', 210000)]);
chk(($r['id'] ?? 0) == $qK && ($r['sign']['state'] ?? '') === 'signed' && ($r['sign']['sealed'] ?? null) === true && preg_match('/^[0-9a-f]{40}$/', $r['ver'] ?? '') === 1 && $r['ver'] === $r['sign']['ver'], 'no-change staff save keeps the signature (answer carries sign and ver)');
chk($fileOf($qK) === $fK && is_file("$dir/$fK") && $sealOf($qK) === true && $lostN($qK) === [], 'no-change staff save: file still there, doc.seal true, no notification');
$r = call($sales, 'qm', 'status', ['id' => $qK, 'status' => 'Accepted']);
chk(($r['ok'] ?? false) && $fileOf($qK) === $fK && call($sales, 'quotes', 'get', null, "&id=$qK")['sign']['state'] === 'signed', 'staff status change keeps the signature');
$r = call($sales, 'qm', 'save', ['id' => $qK, 'customer_id' => $cust3, 'status' => 'Accepted', 'doc' => $doc('Test Sign Customer Three', 210000) + ['seal' => true]]);
chk(($r['sign']['state'] ?? '') === 'signed' && $sealOf($qK) === true, 'staff save that sends the seal flag for unchanged content: still signed');

/* a staff content change removes it */
$db->exec("UPDATE files SET created='2020-01-01 00:00:00' WHERE gen='quote:$qK'"); $db->exec("DELETE FROM notifs WHERE quote_id=$qK");
$trashBefore = (int)$db->query("SELECT COUNT(*) FROM trash WHERE kind='Signed quotation'")->fetchColumn();
$r = call($sales, 'qm', 'save', ['id' => $qK, 'customer_id' => $cust3, 'status' => 'Accepted', 'doc' => $doc('Test Sign Customer Three', 215000)]);
chk(($r['sign']['state'] ?? 'x') === '' && ($r['sign']['sealed'] ?? null) === false && (int)$db->query("SELECT COUNT(*) FROM quote_sign WHERE quote_id=$qK")->fetchColumn() === 0 && $sealOf($qK) === false, "staff content change: state '', quote_sign row gone, seal off");
clearstatcache();
chk(!is_file("$dir/$fK") && is_file("$tdir/$fK") && (int)$db->query("SELECT COUNT(*) FROM trash WHERE kind='Signed quotation'")->fetchColumn() === $trashBefore + 1, 'staff content change: the signed file is in the Recycle bin');
$wantLost = array_map(fn($i) => "$i:Quotation $noK · Test Sign Customer Three was changed after signing by $sellerName — sign it again", $adminIds); sort($wantLost, SORT_STRING);
$gotLost = $lostN($qK); sort($gotLost, SORT_STRING);
chk($wantLost && $gotLost === $wantLost, 'staff content change: every admin gets sign_lost with the exact text');
$dc = $dcopy($qK);
chk($dc && (int)$dc['life'] === 120 && $dc['created'] > '2026-01-01', 'staff content change: Documents life is gen_days (120), clock restarted from today');
chk($dc && $dc['item'] === "Quotation $noK", 'staff content change: the Documents copy is no longer named "· signed"');
$tK = $binOf($fK); $r = call($admin, 'trash', 'restore', ['id' => $tK]); clearstatcache();
chk($tK > 0 && $r['_code'] === 409 && ($r['error'] ?? '') === $NOMATCH && $fileOf($qK) === '' && is_file("$tdir/$fK") && $sealOf($qK) === false && (call($sales, 'quotes', 'get', null, "&id=$qK")['sign']['state'] ?? 'x') === '',
  'staff content change: restoring the signed copy is refused (409), the quotation stays unsigned');

/* the admin unticks */
$db->exec("UPDATE files SET life=0 WHERE gen='quote:$qK'");
$verK = call($admin, 'quotes', 'get', null, "&id=$qK")['sign']['ver'];
$r = mcall($admin, 'sign', ['id' => $qK, 'ver' => $verK]); $fK2 = $fileOf($qK);
chk(($r['ok'] ?? false) && $fK2 !== '' && (int)$dcopy($qK)['life'] === 0, 'step 4 set-up: signed again, Documents copy life 0');
$db->exec("DELETE FROM notifs WHERE quote_id=$qK"); $db->exec("UPDATE files SET created='2020-01-01 00:00:00' WHERE gen='quote:$qK'");
$r = call($admin, 'qm', 'save', ['id' => $qK, 'customer_id' => $cust3, 'status' => 'Accepted', 'doc' => $doc('Test Sign Customer Three', 215000)]);
clearstatcache();
chk(($r['sign']['state'] ?? 'x') === '' && $fileOf($qK) === '' && !is_file("$dir/$fK2") && is_file("$tdir/$fK2") && $sealOf($qK) === false, 'admin unticks: the signed copy goes to the Recycle bin, state cleared');
chk($lostN($qK) === [] && (int)$db->query("SELECT COUNT(*) FROM notifs WHERE quote_id=$qK")->fetchColumn() === 0 && (int)$dcopy($qK)['life'] === 120 && $dcopy($qK)['created'] > '2026-01-01', 'admin unticks: no notification, Documents life back to gen_days');
/* ...and the unticked copy can be put back from the Recycle bin: the content is still the one it was signed for */
$tK2 = $binOf($fK2); $r = call($admin, 'trash', 'restore', ['id' => $tK2]); clearstatcache(); $dc = $dcopy($qK);
chk($tK2 > 0 && ($r['ok'] ?? false) && $fileOf($qK) === $fK2 && is_file("$dir/$fK2") && !is_file("$tdir/$fK2") && $sealOf($qK) === true && (call($sales, 'quotes', 'get', null, "&id=$qK")['sign']['state'] ?? '') === 'signed', 'admin unticked: restoring the signed copy is allowed, signed and sealed again');
chk($dc && $dc['item'] === "Quotation $noK · signed" && (int)$dc['life'] === 0 && $dc['path'] !== $fK2 && file_get_contents("$dir/" . $dc['path']) === file_get_contents("$dir/$fK2") && (int)$db->query("SELECT COUNT(*) FROM files WHERE gen='quote:$qK'")->fetchColumn() === 1,
  'restored: the Documents copy is the signed file again (life 0, named "· signed", a separate copy, still one)');

/* admin ticks with changed content: the old signed file goes, no notification */
$verK = call($admin, 'quotes', 'get', null, "&id=$qK")['sign']['ver'];
mcall($admin, 'sign', ['id' => $qK, 'ver' => $verK]); $fK3 = $fileOf($qK);
$r = call($admin, 'qm', 'save', ['id' => $qK, 'customer_id' => $cust3, 'status' => 'Accepted', 'doc' => $doc('Test Sign Customer Three', 220000) + ['seal' => true]]);
clearstatcache();
chk($fK3 !== '' && $fileOf($qK) === '' && is_file("$tdir/$fK3") && $sealOf($qK) === true && ($r['sign']['state'] ?? 'x') === '' && ($r['sign']['sealed'] ?? null) === true && $lostN($qK) === [], 'admin saves seal true with changed content: old signed file in the bin, seal stays, no notification');

/* the admin's browser signs again right after that save and says so (resign=1): the creator hears "updated", though no signed row was left */
$db->exec("DELETE FROM notifs WHERE quote_id=$qK");
$verK = call($admin, 'quotes', 'get', null, "&id=$qK")['sign']['ver'];
$r = mcall($admin, 'sign', ['id' => $qK, 'ver' => $verK, 'resign' => 1]);
chk(($r['sign']['state'] ?? '') === 'signed' && $nt($qK, $sellerId) === ["$admName updated the signed quotation $noK · Test Sign Customer Three"], 'sign with resign=1 and no signed row: the creator is told "updated the signed quotation"');

/* files keep of a signed quotation stores the signed file */
$verK = call($admin, 'quotes', 'get', null, "&id=$qK")['sign']['ver'];
mcall($admin, 'sign', ['id' => $qK, 'ver' => $verK]); $fK4 = $fileOf($qK); $noK = (string)$db->query("SELECT number FROM quotes WHERE id=$qK")->fetchColumn();
$other = sys_get_temp_dir() . '/qs_other_' . getmypid() . '.pdf'; file_put_contents($other, "%PDF-1.4\n% some other quotation pdf\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
$ch = curl_init("$base/api.php?m=files&a=keep&customer_id=$cust3&gen=quote:$qK");
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $sales['jar'], CURLOPT_COOKIEFILE => $sales['jar'], CURLOPT_POST => true, CURLOPT_HTTPHEADER => ['X-Solarize: 1'],
  CURLOPT_POSTFIELDS => ['file' => new CURLFile($other, 'application/pdf', 'Quotation.pdf'), 'title' => 'Quotation']]);
$kj = json_decode((string)curl_exec($ch), true); curl_close($ch); @unlink($other);
$dc = $dcopy($qK); $dn = (int)$db->query("SELECT COUNT(*) FROM files WHERE gen='quote:$qK'")->fetchColumn();
chk(is_array($kj) && (int)($kj['life'] ?? -1) === 0 && ($kj['signed'] ?? 0) === 1 && ($kj['id'] ?? 0) == ($dc['id'] ?? -1) && $dn === 1 && (int)$dc['life'] === 0 && $dc['item'] === "Quotation $noK · signed"
  && is_file("$dir/" . $dc['path']) && file_get_contents("$dir/" . $dc['path']) === $pdfBytes && $dc['path'] !== $fK4, 'files keep of a signed quotation stores the signed file (life 0, signed 1, separate copy)');
$k = keep($sales, $cust2, $qK);
chk($k['_code'] === 409 && ($k['error'] ?? '') === 'This quotation belongs to another customer' && !(int)$db->query("SELECT COUNT(*) FROM files WHERE customer_id=$cust2 AND gen='quote:$qK'")->fetchColumn(), 'files keep of a signed quotation named for another customer: refused (409), nothing stored there');

/* lead clock */
[$qC, $r] = $signNew($doc('Test Sign Lead', 230000), null, $lead);
$qU = (int)(call($sales, 'qm', 'save', ['lead_id' => $lead, 'status' => 'Draft', 'doc' => $doc('Test Sign Lead', 231000)])['id'] ?? 0);
chk(($r['ok'] ?? false) && $qU > 0, 'lead clock set-up: one signed and one unsigned lead quotation');
$db->exec("UPDATE quotes SET updated=datetime('now','-100 days'), created=datetime('now','-100 days') WHERE id IN ($qC,$qU)");
$db->exec("DELETE FROM settings WHERE k='hk_last'");
call($admin, 'quotes', 'list');
$has = fn($qid) => (int)$db->query("SELECT COUNT(*) FROM quotes WHERE id=$qid")->fetchColumn();
chk($has($qU) === 0, 'lead clock: housekeeping ran and expired the unsigned lead quotation older than 90 days');
chk($has($qC) === 1 && $fileOf($qC) !== '', 'lead clock: a signed lead quotation older than 90 days by updated but signed today is not expired');
$db->exec("UPDATE quote_sign SET signed_at=datetime('now','-100 days') WHERE quote_id=$qC"); $db->exec("DELETE FROM settings WHERE k='hk_last'");
call($admin, 'quotes', 'list');
chk($has($qC) === 0, 'lead clock: once the signature itself is over 90 days old it expires');

/* ---- step 5: share log and share templates ---- */
$sl = call($sales, 'qm', 'share_log', ['id' => $q4, 'via' => 'whatsapp', 'to_whom' => 'customer', 'to_addr' => '  9800000999  ']);
$si = call($admin, 'qm', 'sign_info', null, "&id=$q4");
$sh = $si['shares'][0] ?? [];
chk(($sl['ok'] ?? false) && ($sh['via'] ?? '') === 'whatsapp' && ($sh['to_whom'] ?? '') === 'customer' && ($sh['to_addr'] ?? '') === '9800000999' && ($sh['who'] ?? '') === $sellerName, 'share_log: sales logs a WhatsApp share to the customer; sign_info shows it with who');
call($sales, 'qm', 'share_log', ['id' => $q4, 'via' => 'email', 'to_whom' => 'bank', 'to_addr' => str_repeat('a', 200)]);
$si = call($sales, 'qm', 'sign_info', null, "&id=$q4");
chk(strlen($si['shares'][0]['to_addr'] ?? '') === 120 && ($si['shares'][0]['via'] ?? '') === 'email' && (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action='quote_share'")->fetchColumn() >= 2, 'share_log: to_addr cut to 120, audit quote_share written');
/* without Loans read the bank's phone / email in the share history are blank (the customer's stay) */
$perm = call($admin, 'settings', 'get')['roles_now'] ?? [];
foreach (['read', 'write'] as $rw) $perm['sales'][$rw] = array_values(array_diff($perm['sales'][$rw] ?? [], ['loans']));
call($admin, 'settings', 'save', ['key' => 'role_perms', 'value' => $perm]);
$si = call($sales, 'qm', 'sign_info', null, "&id=$q4"); $byTo = []; foreach ($si['shares'] ?? [] as $x) $byTo[$x['to_whom']][] = $x['to_addr'];
call($admin, 'settings', 'save', ['key' => 'role_perms', 'value' => []]); /* back to defaults */
$si2 = call($sales, 'qm', 'sign_info', null, "&id=$q4");
chk(($byTo['bank'] ?? null) === [''] && ($byTo['customer'] ?? null) === ['9800000999'] && strlen($si2['shares'][0]['to_addr'] ?? '') === 120, 'sign_info: without Loans read the bank address is blank, the customer one stays; with Loans read it shows');
chk(call($sales, 'qm', 'share_log', ['id' => $q4, 'via' => 'sms', 'to_whom' => 'customer'])['_code'] === 400 && call($sales, 'qm', 'share_log', ['id' => $q4, 'via' => 'pdf', 'to_whom' => 'neighbour'])['_code'] === 400, 'share_log: unknown via or to_whom 400');
$r = call($sales, 'qm', 'share_log', ['id' => $q6, 'via' => 'pdf', 'to_whom' => 'customer']);
chk($r['_code'] === 409 && ($r['error'] ?? '') === 'This quotation is not signed' && call($sales, 'qm', 'share_log', ['id' => 99999999, 'via' => 'pdf', 'to_whom' => 'customer'])['_code'] === 404 && call($ba, 'qm', 'share_log', ['id' => $q4, 'via' => 'pdf', 'to_whom' => 'customer'])['_code'] === 403, 'share_log: unsigned quotation 409, unknown 404, BA 403');
$tb = call($sales, 'qm', 'boot')['share_tpl'] ?? [];
chk(array_keys($tb) === ['cust_subject', 'cust_body', 'bank_subject', 'bank_body'] && str_contains($tb['cust_body'], '{quote_no}') && str_contains($tb['bank_body'], 'Dear Sir/Madam,') && str_contains($tb['bank_body'], '{name}'), 'share_tpl: boot has defaults');
chk(call($sales, 'qm', 'share_tpl_save', ['bank_body' => 'x'])['_code'] === 403, 'share_tpl: sales cannot save (403)');
$r = call($admin, 'qm', 'share_tpl_save', ['bank_body' => 'Hello bank {name} {quote_no}', 'bogus' => 'zzz', 'cust_subject' => str_repeat('s', 5000)]);
$tb = call($sales, 'qm', 'boot')['share_tpl'] ?? [];
chk(($r['ok'] ?? false) && $tb['bank_body'] === 'Hello bank {name} {quote_no}' && strlen($tb['cust_subject']) === 4000 && !isset($tb['bogus']) && str_contains($tb['cust_body'], 'Dear {name}'), 'share_tpl: admin saves bank_body and boot returns it (limit 4000, unknown keys ignored, rest default)');

/* owner's rule (2026-11-27): deleting a lead deletes its own quotations — with the signed copy and share log — and restoring the lead brings them back; a quotation already the customer's stays */
$cnt = fn($sql) => (int)$db->query($sql)->fetchColumn();
$ld = (int)(call($admin, 'leads', 'save', ['name' => 'Test Delete Lead', 'phone' => '9800000701'])['id'] ?? 0);
$lq1 = (int)(call($admin, 'qm', 'save', ['lead_id' => $ld, 'status' => 'Draft', 'doc' => $doc('Test Delete Lead')])['id'] ?? 0);
$dcust = (int)(onb($admin, 'customers', 'save', ['name' => 'Test Delete Customer', 'phone' => '9800000702'])['id'] ?? 0); /* its own: $cust is deleted further up */
$lq2 = (int)(call($admin, 'qm', 'save', ['lead_id' => $ld, 'customer_id' => $dcust, 'status' => 'Draft', 'doc' => $doc('Test Delete Lead')])['id'] ?? 0);
$mk($lq1, "qs_del_$lq1.pdf");
$db->prepare("INSERT INTO quote_log(quote_id,via,to_whom,to_addr,user_id) VALUES(?,'pdf','customer','',1)")->execute([$lq1]);
chk($ld > 0 && $lq1 > 0 && $lq2 > 0 && call($admin, 'leads', 'delete', ['id' => $ld])['_code'] === 200, 'a lead with a signed quotation is deleted');
clearstatcache();
chk(!$cnt("SELECT COUNT(*) FROM quotes WHERE id=$lq1") && !$cnt("SELECT COUNT(*) FROM quote_sign WHERE quote_id=$lq1") && !$cnt("SELECT COUNT(*) FROM quote_log WHERE quote_id=$lq1") && !is_file("$dir/qs_del_$lq1.pdf") && is_file("$tdir/qs_del_$lq1.pdf"), "deleting a lead deletes its quotation, signed copy and share log (the file waits in the Recycle bin)");
chk($cnt("SELECT COUNT(*) FROM quotes WHERE id=$lq2") === 1, "a quotation that is already the customer's stays");
$ltid = $cnt("SELECT id FROM trash WHERE kind='Lead' AND label LIKE 'Test Delete Lead%' ORDER BY id DESC LIMIT 1");
chk(str_contains((string)$db->query("SELECT label FROM trash WHERE id=$ltid")->fetchColumn(), '(with 1 quotation)'), 'the Recycle bin entry says it holds the quotation');
$rs = call($admin, 'trash', 'restore', ['id' => $ltid]);
clearstatcache();
chk(($rs['ok'] ?? false) && $cnt("SELECT COUNT(*) FROM quotes WHERE id=$lq1") === 1 && $cnt("SELECT COUNT(*) FROM quote_sign WHERE quote_id=$lq1") === 1 && $cnt("SELECT COUNT(*) FROM quote_log WHERE quote_id=$lq1") === 1 && is_file("$dir/qs_del_$lq1.pdf") && (call($admin, 'quotes', 'get', null, "&id=$lq1")['sign']['state'] ?? '') === 'signed', 'restoring the lead brings its quotation back, still signed');

/* the lead's quotations, step 2 (2026-12-11): the lead window tells how many go with it and how many are signed; someone without
   Quotations access may not delete a lead that has any; each quotation removed with the lead gets its own Audit log line */
chk((int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action='delete' AND entity='quotes' AND entity_id=$lq1 AND detail LIKE '% · with lead #$ld'")->fetchColumn() === 1, 'the quotation deleted with the lead has its own Audit log line');
$am = actor('am');
chk(!empty(call($admin, 'admin', 'user_save', ['name' => 'QS Manager', 'username' => 'qsam', 'role' => 'assistant_manager', 'active' => 1, 'can_claim' => 1, 'password' => $pw])['id']) && call($am, 'auth', 'login', ['username' => 'qsam', 'password' => $pw])['_code'] === 200, 'assistant manager signed in');
$al = (int)(call($am, 'leads', 'save', ['name' => 'Test AM Lead', 'phone' => '9800000711'])['id'] ?? 0);
$g = call($am, 'leads', 'get', null, "&id=$al");
chk($al > 0 && ($g['own_quotes'] ?? null) === ['n' => 0, 'signed' => 0], 'a lead with no quotations: own_quotes is 0 / 0');
$aq1 = (int)(call($admin, 'qm', 'save', ['lead_id' => $al, 'status' => 'Draft', 'doc' => $doc('Test AM Lead')])['id'] ?? 0);
$aq2 = (int)(call($admin, 'qm', 'save', ['lead_id' => $al, 'status' => 'Draft', 'doc' => $doc('Test AM Lead', 180000)])['id'] ?? 0);
$mk($aq2, "qs_am_$aq2.pdf");
$g = call($am, 'leads', 'get', null, "&id=$al");
chk($aq1 > 0 && $aq2 > 0 && ($g['own_quotes'] ?? null) === ['n' => 2, 'signed' => 1], 'the lead tells how many quotations go with it and how many are signed (2 / 1)');
$r = call($am, 'leads', 'delete', ['id' => $al]);
chk($r['_code'] === 403 && str_contains((string)($r['error'] ?? ''), '2 quotations') && str_contains((string)($r['error'] ?? ''), 'Quotations access'), 'without Quotations access the lead with quotations is not deleted (403, says why)');
chk($cnt("SELECT COUNT(*) FROM leads WHERE id=$al") === 1 && $cnt("SELECT COUNT(*) FROM quotes WHERE id IN ($aq1,$aq2)") === 2 && $cnt("SELECT COUNT(*) FROM quote_sign WHERE quote_id=$aq2") === 1, 'the refused delete left the lead, both quotations and the signed copy');
$al2 = (int)(call($am, 'leads', 'save', ['name' => 'Test AM Lead Two', 'phone' => '9800000712'])['id'] ?? 0);
chk($al2 > 0 && call($am, 'leads', 'delete', ['id' => $al2])['_code'] === 200, 'without Quotations access a lead with no quotations is still deleted');
chk(call($admin, 'leads', 'delete', ['id' => $al])['_code'] === 200 && $cnt("SELECT COUNT(*) FROM quotes WHERE id IN ($aq1,$aq2)") === 0, 'the admin deletes the lead with its quotations');
chk($cnt("SELECT COUNT(*) FROM audit_log WHERE action='delete' AND entity='quotes' AND entity_id IN ($aq1,$aq2)") === 2, 'each of the two quotations has its own Audit log line');

echo "\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
