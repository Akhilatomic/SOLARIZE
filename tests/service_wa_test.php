<?php
// Service desk (Task 5): automatic WhatsApp messages. A fake Graph server (tests/_fake_graph.php on its own port, owned and stopped by
// this script) stands in for Meta. Covers: event off → no row; WhatsApp not set up → failed at once + one wa_fail bell; on → queued and
// sent with the right template payload (name, language, parameters in order) + the message in the inbox + the ticket timeline; no phone
// → skipped; de-duplication within 10 minutes; a failing template retried up to 3 times then ONE wa_fail bell; job_finish → job_done +
// feedback_request; bill / payment; AMC due / ending; wa_test / wa_retry / wa_run / wa_status / wa_queue_list for managers only (BA and
// engineer 403); wa_fallback gives the click-to-chat text. Made-up data only.
// Usage: php tests/service_wa_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$dbPath = $argv[2] ?? '';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/sdkwa_' . $name . '_' . getmypid() . '.txt']; }
function call($who, $m, $a, $body = null, $qs = '') {
  global $base;
  $ch = curl_init("$base/api.php?m=$m&a=$a$qs"); $h = ['X-Solarize: 1'];
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $who['jar'], CURLOPT_COOKIEFILE => $who['jar'], CURLOPT_TIMEOUT => 120]);
  if ($body !== null) { curl_setopt($ch, CURLOPT_POST, true); $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
  curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
  $txt = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  $j = json_decode((string)$txt, true); if (!is_array($j)) $j = ['_text' => $txt];
  $j['_code'] = $code; return $j;
}
echo "Service desk — automatic WhatsApp\n";
call(actor('warm'), 'auth', 'status');
if ($dbPath === '' || !is_file($dbPath)) { echo "  FAIL needs the sqlite path\n"; exit(1); }
date_default_timezone_set('Asia/Kolkata');

/* ---------- the fake Graph server ---------- */
$sock = stream_socket_server('tcp://127.0.0.1:0', $en, $es); $port = (int)substr(strrchr(stream_socket_get_name($sock, false), ':'), 1); fclose($sock);
$glog = sys_get_temp_dir() . '/sdkwa_graph_' . getmypid() . '.jsonl'; @unlink($glog);
$env = getenv(); $env['FAKE_GRAPH_LOG'] = $glog;
$proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__ . '/_fake_graph.php'], [0 => ['pipe', 'r'], 1 => ['file', sys_get_temp_dir() . '/sdkwa_graph_out_' . getmypid() . '.txt', 'w'], 2 => ['file', sys_get_temp_dir() . '/sdkwa_graph_err_' . getmypid() . '.txt', 'w']], $pipes, null, $env, ['bypass_shell' => true]);
register_shutdown_function(function () use (&$proc, $glog) { if (is_resource($proc)) { proc_terminate($proc); proc_close($proc); } @unlink($glog); });
$up = false; for ($i = 0; $i < 50 && !$up; $i++) { $f = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.2); if ($f) { fclose($f); $up = true; } else usleep(100000); }
chk($up, "fake Graph server listening on 127.0.0.1:$port");
$graph = function () use ($glog) { return is_file($glog) ? array_values(array_filter(array_map(fn($l) => json_decode($l, true), file($glog, FILE_IGNORE_NEW_LINES)))) : []; };

$admin = actor('admin'); $eng = actor('eng'); $am = actor('am'); $ba = actor('ba'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$db = new PDO('sqlite:' . $dbPath); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC); $db->exec('PRAGMA busy_timeout=5000');
$one = fn($sql, $p = []) => (function () use ($db, $sql, $p) { $s = $db->prepare($sql); $s->execute($p); return $s->fetchColumn(); })();
$all = fn($sql, $p = []) => (function () use ($db, $sql, $p) { $s = $db->prepare($sql); $s->execute($p); return $s->fetchAll(); })();
$uidOf = fn($u) => (int)$one('SELECT id FROM users WHERE username=?', [$u]);
$mk = function ($n, $u, $role) use ($admin, $pw, $uidOf) { $id = (int)(call($admin, 'admin', 'user_save', ['name' => $n, 'username' => $u, 'role' => $role, 'active' => 1, 'password' => $pw])['id'] ?? 0); return $id ?: $uidOf($u); };
$eid = $mk('Elan Wa Engineer', 'waeng', 'engineer'); $mid = $mk('Mani Wa Manager', 'waam', 'assistant_manager'); $bid = $mk('Bala Wa Partner', 'waba', 'ba');
$ok = true; foreach ([[$eng, 'waeng'], [$am, 'waam'], [$ba, 'waba']] as [$who, $u]) $ok = $ok && call($who, 'auth', 'login', ['username' => $u, 'password' => $pw])['_code'] === 200;
chk($ok && $eid && $mid && $bid, 'engineer, assistant manager and BA signed in');
$adminId = $uidOf('boss');
call($admin, 'service', 'boot'); /* the columns of this step are made */
$cols = fn($t) => array_column($db->query("PRAGMA table_info($t)")->fetchAll(), 'name');
chk(!array_diff(['ticket_id', 'text', 'created_by', 'tried_at', 'fail_alerted', 'wamid', 'chat_id'], $cols('wa_queue')) && in_array('wa_queue_id', $cols('notifs')), 'the Task 5 columns exist');

/* WhatsApp config, written the way the app keeps it (settings 'wa_cfg'; a plain token is read as it is and locked on first read) */
$wa0 = $one("SELECT v FROM settings WHERE k='wa_cfg'");
$setCfg = fn(array $c) => $db->prepare("INSERT INTO settings(k,v) VALUES('wa_cfg',?) ON CONFLICT(k) DO UPDATE SET v=excluded.v")->execute([json_encode($c + ['waba_id' => '', 'app_secret' => '', 'verify_token' => 'x'])]);
$setCfg(['phone_id' => '', 'token' => '', 'api_base' => 'https://graph.facebook.com/v21.0', 'display' => '']);
$wa = fn($ev) => array_merge(['ticket_logged' => ['on' => 0, 'template' => '', 'lang' => 'en']], $ev);
$save = fn(array $ev) => call($admin, 'service', 'settings_save', ['wa' => $ev, 'amc_remind_days' => 7]);
chk($save([])['_code'] === 200, 'every event off');

/* ---------- customers ---------- */
$db->exec("INSERT INTO customers(name,phone,district) VALUES('Wa Test Ravi','9000000301','Wapuram')"); $c1 = (int)$db->lastInsertId();
$db->exec("INSERT INTO customers(name,phone,district) VALUES('Wa Test Nophone','','Wapuram')"); $c2 = (int)$db->lastInsertId();
$db->exec("INSERT INTO customers(name,phone,district) VALUES('Wa Test Amc','+91 90000 00303','Wapuram')"); $c3 = (int)$db->lastInsertId();
$rowsOf = fn($cid, $ev = null) => $all('SELECT * FROM wa_queue WHERE customer_id=?' . ($ev ? ' AND event=?' : '') . ' ORDER BY id', $ev ? [$cid, $ev] : [$cid]);
$notifs = fn($uid, $qid = null) => (int)$one("SELECT COUNT(*) FROM notifs WHERE user_id=? AND kind='wa_fail'" . ($qid ? ' AND wa_queue_id=' . (int)$qid : ''), [$uid]);

/* ---------- access ---------- */
$bad = [];
foreach (['wa_status', 'wa_queue_list', 'wa_fallback'] as $a) { if (($c = call($ba, 'service', $a, null, '&id=1')['_code']) !== 403) $bad[] = "BA $a $c"; }
foreach (['wa_retry', 'wa_test', 'wa_run'] as $a) { if (($c = call($ba, 'service', $a, ['id' => 1, 'event' => 'ticket_logged'])['_code']) !== 403) $bad[] = "BA $a $c"; }
chk(in_array(call($ba, 'service', 'wa_test', ['event' => 'ticket_logged', 'customer_id' => $c1])['_code'], [403, 404], true), 'BA wa_test on a customer not theirs: refused by the BA gate');
foreach (['wa_status', 'wa_queue_list'] as $a) { if (($c = call($eng, 'service', $a)['_code']) !== 403) $bad[] = "engineer $a $c"; }
foreach (['wa_retry', 'wa_test', 'wa_run'] as $a) { if (($c = call($eng, 'service', $a, ['id' => 1, 'event' => 'ticket_logged', 'customer_id' => $c1])['_code']) !== 403) $bad[] = "engineer $a $c"; }
if ($bad) echo '    ' . implode(', ', $bad) . "\n";
chk(!$bad, 'BA gets 403 on every WhatsApp action; the engineer on the manager ones');
chk(call($admin, 'service', 'wa_run', null)['_code'] === 405, 'a write by GET is refused');
$st = call($am, 'service', 'wa_status');
chk($st['_code'] === 200 && !$st['on'] && count($st['events']) === 8 && array_column($st['events'][1]['params'], 'key') === ['technician', 'date', 'ticket_no'], 'wa_status (assistant manager): not set up, 8 events with their parameters');

/* ---------- event off → nothing ---------- */
$t0 = call($eng, 'service', 'save', ['customer_id' => $c1, 'category' => 'Low generation', 'title' => 'Low units', 'assigned_to' => $eid]);
chk(($t0['id'] ?? 0) && !$rowsOf($c1), 'event off: a new ticket queues nothing');

/* ---------- on, but WhatsApp not set up → failed at once, one bell to the ticket's technician ---------- */
$save($wa(['ticket_logged' => ['on' => 1, 'template' => 'svc_ticket_logged', 'lang' => 'en']]));
$t1 = call($eng, 'service', 'save', ['customer_id' => $c1, 'category' => 'Inverter error/display', 'title' => 'Grid fault', 'assigned_to' => $eid]);
$rs = $rowsOf($c1, 'ticket_logged');
chk(count($rs) === 1 && $rs[0]['status'] === 'failed' && $rs[0]['error'] === 'WhatsApp is not set up' && (int)$rs[0]['tries'] === 3 && (int)$rs[0]['ticket_id'] === (int)$t1['id'], 'not set up: the row failed at once with "WhatsApp is not set up", no retries');
$q1 = (int)$rs[0]['id'];
chk($notifs($eid, $q1) === 1 && $notifs($adminId, $q1) === 0, 'one wa_fail bell, to the ticket\'s technician');
chk((int)$one("SELECT COUNT(*) FROM notifs WHERE kind='wa_fail' AND wa_queue_id=? AND service_id=? AND customer_id=?", [$q1, (int)$t1['id'], $c1]) === 1, 'the bell links the ticket, the customer and the queue row');
chk((int)$one("SELECT COUNT(*) FROM ticket_log WHERE ticket_id=? AND kind='wa' AND text LIKE 'WhatsApp not sent%'", [(int)$t1['id']]) === 1, 'the ticket timeline says it was not sent');
chk(strpos($rs[0]['text'], 'Wa Test Ravi') !== false && strpos($rs[0]['text'], $t1['no']) !== false, 'the click-to-chat text has the name and the ticket number');
call($admin, 'service', 'wa_run', []); call($admin, 'service', 'wa_run', []);
chk($notifs($eid, $q1) === 1, 'running again sends no second bell');
$nid = (int)$one("SELECT id FROM notifs WHERE user_id=? AND kind='wa_fail' AND wa_queue_id=?", [$eid, $q1]);
$fb = call($eng, 'service', 'wa_fallback', null, '&notif=' . $nid);
chk($fb['_code'] === 200 && $fb['phone'] === '9000000301' && $fb['text'] === $rs[0]['text'] && $fb['name'] === 'Wa Test Ravi', 'wa_fallback from the engineer\'s bell: the phone and the same text');
chk(call($admin, 'service', 'wa_fallback', null, '&notif=' . $nid)['_code'] === 404, 'someone else\'s bell line is not found');

/* ---------- set up (fake Graph) → sent ---------- */
$setCfg(['phone_id' => '111222333', 'token' => 'TESTTOKEN123', 'api_base' => "http://127.0.0.1:$port/v21.0", 'display' => 'Wa Test · +91 90000 00999']);
$st = call($admin, 'service', 'wa_status');
chk($st['on'] && !$st['test_mode'] && $st['display'] === 'Wa Test · +91 90000 00999', 'wa_status: connected, not the test number');
$setCfg(['phone_id' => '1506882145831432', 'token' => 'TESTTOKEN123', 'api_base' => "http://127.0.0.1:$port/v21.0", 'display' => 'Test Number · +1 555-123-4567']);
chk(call($admin, 'service', 'wa_status')['test_mode'] === 1, 'wa_status: the Meta test number is flagged');
$setCfg(['phone_id' => '111222333', 'token' => 'TESTTOKEN123', 'api_base' => "http://127.0.0.1:$port/v21.0", 'display' => 'Wa Test · +91 90000 00999']);
$save($wa(['ticket_logged' => ['on' => 1, 'template' => 'svc_ticket_logged', 'lang' => 'en_US'], 'visit_scheduled' => ['on' => 1, 'template' => 'svc_visit_scheduled', 'lang' => 'en'],
  'job_done' => ['on' => 1, 'template' => 'svc_job_done', 'lang' => 'en'], 'feedback_request' => ['on' => 1, 'template' => 'svc_feedback_request', 'lang' => 'en'],
  'bill_issued' => ['on' => 1, 'template' => 'svc_bill_issued', 'lang' => 'en'], 'payment_received' => ['on' => 1, 'template' => 'svc_payment_received', 'lang' => 'en']]));
$n0 = count($graph());
$t2 = call($eng, 'service', 'save', ['customer_id' => $c1, 'category' => 'No generation', 'title' => 'Zero units today']);
$r2 = $all("SELECT * FROM wa_queue WHERE event='ticket_logged' AND ticket_id=?", [(int)$t2['id']]);
chk(count($r2) === 1 && $r2[0]['status'] === 'sent' && strpos($r2[0]['wamid'], 'wamid.TEST.') === 0 && $r2[0]['sent_at'] && (int)$r2[0]['tries'] === 1, 'set up: the ticket\'s message went out at the end of the request (status sent, wamid, sent_at)');
$g = array_slice($graph(), $n0); $m = $g[0] ?? [];
chk(count($g) === 1 && $m['method'] === 'POST' && $m['path'] === '/v21.0/111222333/messages' && $m['auth'] === 'Bearer TESTTOKEN123', 'one POST to {api_base}/{phone_id}/messages with the token');
chk(($m['body'] ?? null) == ['messaging_product' => 'whatsapp', 'to' => '919000000301', 'type' => 'template', 'template' => ['name' => 'svc_ticket_logged', 'language' => ['code' => 'en_US'],
  'components' => [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => $t2['no']], ['type' => 'text', 'text' => 'No generation']]]]]], 'the template payload: name, language, {{1}} ticket no. then {{2}} category');
$msg = $all("SELECT m.*, c.customer_id FROM wa_msgs m JOIN wa_chats c ON c.id=m.chat_id WHERE m.wamid=?", [$r2[0]['wamid']]);
chk(count($msg) === 1 && $msg[0]['dir'] === 'out' && $msg[0]['type'] === 'template' && (int)$msg[0]['customer_id'] === $c1 && $msg[0]['body'] === $r2[0]['text'] && (int)$r2[0]['chat_id'] === (int)$msg[0]['chat_id'], 'the message is in the WhatsApp inbox, on the customer\'s chat');
chk((int)$one("SELECT COUNT(*) FROM ticket_log WHERE ticket_id=? AND kind='wa' AND text LIKE 'WhatsApp sent%'", [(int)$t2['id']]) === 1, 'the ticket timeline says it was sent');
chk(call($eng, 'service', 'get', null, '&id=' . (int)$t2['id'])['log'][0]['kind'] === 'wa', 'the ticket page shows the wa line');
$ta = call($admin, 'service', 'save', ['customer_id' => $c1, 'source' => 'AMC', 'category' => 'AMC visit', 'title' => 'AMC by hand']);
chk(!$all("SELECT 1 FROM wa_queue WHERE ticket_id=?", [(int)$ta['id']]), 'a ticket from source AMC sends no "ticket logged"');

/* ---------- no phone → skipped ---------- */
$t3 = call($eng, 'service', 'save', ['customer_id' => $c2, 'category' => 'Other', 'title' => 'No phone customer']);
$r3 = $rowsOf($c2);
chk(count($r3) === 1 && $r3[0]['status'] === 'skipped' && $r3[0]['error'] !== '' && (int)$one("SELECT COUNT(*) FROM ticket_log WHERE ticket_id=? AND kind='wa'", [(int)$t3['id']]) === 1, 'a customer with no mobile number: skipped, with the reason, on the timeline');
chk(!$all("SELECT 1 FROM notifs WHERE kind='wa_fail' AND wa_queue_id=?", [(int)$r3[0]['id']]), 'a skipped message rings no bell');

/* ---------- visit scheduled + de-duplication within 10 minutes ---------- */
$d1 = date('Y-m-d', strtotime('+3 days')); $d2 = date('Y-m-d', strtotime('+4 days'));
$j1 = call($admin, 'service', 'job_save', ['ticket_id' => (int)$t2['id'], 'type' => 'Repair / complaint', 'date' => $d1, 'assigned_to' => $eid]);
$vs = $all("SELECT * FROM wa_queue WHERE event='visit_scheduled' AND ref LIKE ? ORDER BY id", ['visit:' . (int)$j1['id'] . ':%']);
chk(count($vs) === 1 && $vs[0]['status'] === 'sent' && json_decode($vs[0]['params'], true) === ['Elan Wa Engineer', date('j M Y', strtotime($d1)), $t2['no']], 'a visit with a date and a technician: visit_scheduled sent with technician, date, ticket no.');
call($admin, 'service', 'job_save', ['id' => (int)$j1['id'], 'date' => $d2]);
call($admin, 'service', 'job_save', ['id' => (int)$j1['id'], 'date' => $d1]);
chk((int)$one("SELECT COUNT(*) FROM wa_queue WHERE event='visit_scheduled' AND ref LIKE ?", ['visit:' . (int)$j1['id'] . ':%']) === 2, 'moved to another date and back within 10 minutes: 2 messages, not 3');
call($admin, 'service', 'job_save', ['id' => (int)$j1['id'], 'notes' => 'Bring a ladder']);
chk((int)$one("SELECT COUNT(*) FROM wa_queue WHERE event='visit_scheduled' AND ref LIKE ?", ['visit:' . (int)$j1['id'] . ':%']) === 2, 'changing only the notes sends nothing');
$jn = call($admin, 'service', 'job_save', ['ticket_id' => (int)$t2['id'], 'type' => 'Repair / complaint', 'date' => $d1]);
chk(!(int)$one("SELECT COUNT(*) FROM wa_queue WHERE ref LIKE ?", ['visit:' . (int)$jn['id'] . ':%']), 'a visit with no technician sends nothing yet');
call($admin, 'service', 'job_save', ['id' => (int)$jn['id'], 'status' => 'Cancelled']);

/* ---------- job finished → job done + feedback request ---------- */
$fin = call($eng, 'service', 'job_finish', ['id' => (int)$j1['id'], 'checklist' => [['item' => 'Panels cleaned', 'state' => 'OK', 'note' => '']], 'work_done' => 'Reset the inverter', 'no_sign_reason' => 'Customer away']);
chk(($fin['report_no'] ?? '') !== '', 'job finished');
$jd = $all("SELECT * FROM wa_queue WHERE event='job_done' AND ticket_id=?", [(int)$t2['id']]); $fr = $all("SELECT * FROM wa_queue WHERE event='feedback_request' AND ticket_id=?", [(int)$t2['id']]);
chk(count($jd) === 1 && $jd[0]['status'] === 'sent' && json_decode($jd[0]['params'], true) === [$fin['report_no'], $t2['no']], 'job_done sent with report no., ticket no.');
chk(count($fr) === 1 && $fr[0]['status'] === 'sent' && json_decode($fr[0]['params'], true) === [$t2['no']] && $fr[0]['template'] === 'svc_feedback_request', 'feedback_request sent with the ticket no.');

/* ---------- bill and payment ---------- */
$bill = call($admin, 'service', 'bill_save', ['customer_id' => $c1, 'kind' => 'service', 'lines' => [['item' => 'Panel cleaning', 'qty' => 1, 'rate' => 1000, 'gst' => 18]]]);
$bi = $all("SELECT * FROM wa_queue WHERE event='bill_issued' AND ref=?", ['bill:' . (int)($bill['id'] ?? 0)]);
chk(count($bi) === 1 && $bi[0]['status'] === 'sent' && json_decode($bi[0]['params'], true) === [$bill['no'], '₹1,180'], 'bill_issued sent with bill no. and amount (total)');
$pay = call($admin, 'service', 'pay_save', ['bill_id' => (int)$bill['id'], 'amount' => 500, 'mode' => 'Cash']);
$pr = $all("SELECT * FROM wa_queue WHERE event='payment_received' AND ref=?", ['pay:' . (int)($pay['id'] ?? 0)]);
chk(count($pr) === 1 && $pr[0]['status'] === 'sent' && json_decode($pr[0]['params'], true) === [$pay['receipt_no'], '₹500'], 'payment_received sent with receipt no. and amount');
call($admin, 'service', 'pay_save', ['id' => (int)$pay['id'], 'amount' => 400, 'mode' => 'Cash']);
chk((int)$one("SELECT COUNT(*) FROM wa_queue WHERE event='payment_received' AND customer_id=?", [$c1]) === 1, 'editing a payment sends nothing');

/* ---------- a failing template: 3 tries, then ONE bell ---------- */
$save($wa(['visit_scheduled' => ['on' => 1, 'template' => 'svc_visit_fail', 'lang' => 'en']]));
$t4 = call($admin, 'service', 'save', ['customer_id' => $c1, 'category' => 'Tripping/MCB', 'title' => 'MCB trips', 'assigned_to' => $eid]);
$j4 = call($admin, 'service', 'job_save', ['ticket_id' => (int)$t4['id'], 'date' => $d1, 'assigned_to' => $eid]);
$fq = fn() => $all("SELECT * FROM wa_queue WHERE event='visit_scheduled' AND ticket_id=?", [(int)$t4['id']]);
$f = $fq();
chk(count($f) === 1 && $f[0]['status'] === 'failed' && (int)$f[0]['tries'] === 1 && strpos($f[0]['error'], '132001') !== false && $notifs($eid, (int)$f[0]['id']) === 0, 'a Graph error: failed, try 1, the error kept, no bell yet');
$qf = (int)$f[0]['id']; $age = fn() => $db->prepare("UPDATE wa_queue SET tried_at=datetime('now','-20 minutes') WHERE id=?")->execute([$qf]);
call($admin, 'service', 'wa_run', []);
chk((int)$fq()[0]['tries'] === 1, 'not tried again within 15 minutes');
$age(); call($admin, 'service', 'wa_run', []);
chk((int)$fq()[0]['tries'] === 2 && $fq()[0]['status'] === 'failed' && $notifs($eid, $qf) === 0, 'tried again after 15 minutes: try 2, still no bell');
$age(); call($admin, 'service', 'wa_run', []);
chk((int)$fq()[0]['tries'] === 3 && $notifs($eid, $qf) === 1 && $notifs($adminId, $qf) === 0, 'third failure: ONE wa_fail bell to the ticket\'s technician');
$age(); call($admin, 'service', 'wa_run', []);
chk((int)$fq()[0]['tries'] === 3 && $notifs($eid, $qf) === 1, 'no fourth try, no second bell');
chk((int)$one("SELECT COUNT(*) FROM ticket_log WHERE ticket_id=? AND kind='wa' AND text LIKE 'WhatsApp not sent%'", [(int)$t4['id']]) === 1, 'the timeline says not sent, once');
$lst = call($admin, 'service', 'wa_queue_list', null, '&status=failed');
chk($lst['_code'] === 200 && in_array($qf, array_column($lst['rows'], 'id')) && !array_diff(array_unique(array_column($lst['rows'], 'status')), ['failed']) && ($lst['rows'][0]['customer_name'] ?? '') !== '', 'wa_queue_list filters by status, with the customer name');
chk(count(call($admin, 'service', 'wa_queue_list', null, '&event=bill_issued')['rows']) >= 1 && !array_diff(array_column(call($admin, 'service', 'wa_queue_list', null, '&event=bill_issued')['rows'], 'event'), ['bill_issued']), 'wa_queue_list filters by event');
$fb2 = call($admin, 'service', 'wa_fallback', null, '&id=' . $qf);
chk($fb2['_code'] === 200 && strpos($fb2['text'], 'Elan Wa Engineer') !== false && $fb2['phone'] === '9000000301', 'wa_fallback by row id (manager)');

/* ---------- Retry: back to the queue and tried now ---------- */
$rt = call($am, 'service', 'wa_retry', ['id' => $qf]);
chk($rt['_code'] === 200 && $rt['row']['status'] === 'failed' && $rt['row']['tries'] === 1 && $rt['row']['fail_alerted'] === 0, 'wa_retry (assistant manager): tries reset, tried again at once (still failing: try 1)');
$save($wa(['visit_scheduled' => ['on' => 1, 'template' => 'svc_visit_scheduled', 'lang' => 'en']]));
$db->prepare("UPDATE wa_queue SET template='svc_visit_scheduled' WHERE id=?")->execute([$qf]);
$rt = call($admin, 'service', 'wa_retry', ['id' => $qf]);
chk($rt['row']['status'] === 'sent', 'Retry after the template is fixed: sent');
chk(call($admin, 'service', 'wa_retry', ['id' => $qf])['_code'] === 400, 'a sent message cannot be retried');
chk(call($admin, 'service', 'wa_retry', ['id' => (int)$r3[0]['id']])['_code'] === 400 && $one('SELECT status FROM wa_queue WHERE id=?', [(int)$r3[0]['id']]) === 'skipped', 'Retry with still no phone: refused, stays skipped');

/* ---------- Send test ---------- */
$n0 = count($graph());
$wt = call($admin, 'service', 'wa_test', ['event' => 'amc_due', 'customer_id' => $c3, 'template' => 'svc_amc_due', 'lang' => 'ml']);
$g = array_slice($graph(), $n0);
chk($wt['_code'] === 200 && $wt['row']['status'] === 'sent' && count($g) === 1 && $g[0]['body']['to'] === '919000000303' && $g[0]['body']['template']['name'] === 'svc_amc_due' && $g[0]['body']['template']['language']['code'] === 'ml'
  && count($g[0]['body']['template']['components'][0]['parameters']) === 2, 'wa_test: sent at once (event off is fine), sample values, the given template and language');
chk(call($admin, 'service', 'wa_test', ['event' => 'job_done', 'customer_id' => $c3])['_code'] === 400, 'wa_test with no template name: refused');
$wt = call($admin, 'service', 'wa_test', ['event' => 'job_done', 'customer_id' => $c3, 'template' => 'svc_test_fail']);
chk($wt['row']['status'] === 'failed' && !$all("SELECT 1 FROM notifs WHERE wa_queue_id=?", [(int)$wt['row']['id']]), 'a failing test shows the error and rings no bell');

/* ---------- AMC visit due / ending (svc_alerts) ---------- */
$save($wa(['amc_due' => ['on' => 1, 'template' => 'svc_amc_due', 'lang' => 'en'], 'amc_ending' => ['on' => 1, 'template' => 'svc_amc_ending', 'lang' => 'en']]));
$db->prepare("INSERT INTO amc_contracts(customer_id, start, end, interval_months, price, status, note) VALUES(?,?,?,6,0,'Active','wa test')")->execute([$c3, date('Y-m-d', strtotime('-6 months +3 days')), date('Y-m-d', strtotime('+20 days'))]);
$k = (int)$db->lastInsertId();
call($admin, 'service', 'alerts_run', []);
$ad = $rowsOf($c3, 'amc_due'); $ad = array_values(array_filter($ad, fn($x) => strpos($x['ref'], "amc_due:$k:") === 0));
$ae = $all("SELECT * FROM wa_queue WHERE event='amc_ending' AND ref LIKE ?", ["amc_end:$k:%"]);
chk(count($ad) === 1 && $ad[0]['status'] === 'sent' && (int)$ad[0]['ticket_id'] > 0 && json_decode($ad[0]['params'], true)[1] === 'AMC', 'AMC visit due: amc_due sent, linked to the automatic AMC ticket');
chk(!$all("SELECT 1 FROM wa_queue WHERE event='ticket_logged' AND ticket_id=?", [(int)($ad[0]['ticket_id'] ?? 0)]), 'the automatic AMC ticket sends no "ticket logged"');
chk(count($ae) === 1 && $ae[0]['status'] === 'sent' && json_decode($ae[0]['params'], true)[0] === date('j M Y', strtotime('+20 days')), 'AMC ending: amc_ending sent with the end date');
call($admin, 'service', 'alerts_run', []);
chk(count($all("SELECT 1 FROM wa_queue WHERE ref LIKE ?", ["amc_%:$k:%"])) === 2, 'the alerts run again: no repeats');

/* ---------- not set up again: a real event fails at once, ONE bell to the managers when no ticket ---------- */
$setCfg(['phone_id' => '', 'token' => '', 'api_base' => 'https://graph.facebook.com/v21.0', 'display' => '']);
$save($wa(['bill_issued' => ['on' => 1, 'template' => 'svc_bill_issued', 'lang' => 'en']]));
$b2 = call($admin, 'service', 'bill_save', ['customer_id' => $c3, 'kind' => 'service', 'lines' => [['item' => 'Visit', 'qty' => 1, 'rate' => 500, 'gst' => 0]]]);
$q2 = $all("SELECT * FROM wa_queue WHERE ref=?", ['bill:' . (int)$b2['id']]);
chk(count($q2) === 1 && $q2[0]['status'] === 'failed' && $q2[0]['error'] === 'WhatsApp is not set up', 'not set up: the bill message failed at once');
chk($notifs($adminId, (int)$q2[0]['id']) === 1 && $notifs($mid, (int)$q2[0]['id']) === 1 && $notifs($eid, (int)$q2[0]['id']) === 0, 'no ticket: one wa_fail bell to each manager (admin, assistant manager)');

/* ---------- leave things as they were ---------- */
$save([]);
if ($wa0 !== false) $db->prepare("UPDATE settings SET v=? WHERE k='wa_cfg'")->execute([$wa0]); else $db->exec("DELETE FROM settings WHERE k='wa_cfg'");
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
