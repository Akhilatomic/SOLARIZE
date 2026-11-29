<?php
// Service desk (Task 1): access per role, ticket numbering, due-by, status moves, reopen, assignment bell alert, notes, delete to the Recycle bin.
// Usage: php tests/service_api_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$dbPath = $argv[2] ?? '';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/sdkjar_' . $name . '_' . getmypid() . '.txt']; }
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
echo "Service desk\n";
call(actor('warm'), 'auth', 'status'); /* the first request makes the database when this test runs on its own */
if ($dbPath === '' || !is_file($dbPath)) { echo "  FAIL needs the sqlite path\n"; exit(1); }
date_default_timezone_set('Asia/Kolkata');
$admin = actor('admin'); $eng = actor('eng'); $sal = actor('sal'); $acc = actor('acc'); $ba = actor('ba'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$mk = fn($n, $u, $role) => (int)(call($admin, 'admin', 'user_save', ['name' => $n, 'username' => $u, 'role' => $role, 'active' => 1, 'password' => $pw])['id'] ?? 0);
$eid = $mk('Esha Engineer', 'sdkeng', 'engineer'); $sid = $mk('Sam Seller', 'sdksal', 'sales'); $aid = $mk('Anu Accounts', 'sdkacc', 'accounts'); $bid = $mk('Biju Partner', 'sdkba', 'ba');
$ok = true; foreach ([[$eng, 'sdkeng'], [$sal, 'sdksal'], [$acc, 'sdkacc'], [$ba, 'sdkba']] as [$who, $u]) $ok = $ok && call($who, 'auth', 'login', ['username' => $u, 'password' => $pw])['_code'] === 200;
chk($ok && $eid && $sid && $aid && $bid, 'engineer, sales, accounts and BA signed in');
$db = new PDO('sqlite:' . $dbPath); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC); $db->exec('PRAGMA busy_timeout=5000');
$one = fn($sql) => $db->query($sql)->fetchColumn();
$adminId = (int)$one("SELECT id FROM users WHERE username='boss'");
chk((int)$one('PRAGMA user_version') >= 85, 'schema is v85');
$tbl = fn($t) => (bool)$one("SELECT 1 FROM sqlite_master WHERE type='table' AND name='$t'");
chk(array_product(array_map($tbl, ['tickets', 'ticket_log', 'service_files', 'amc_plans', 'amc_contracts', 'svc_bills', 'svc_payments', 'warranty_claims', 'spares', 'spare_moves', 'gen_readings', 'wa_queue'])) === 1, 'every Service desk table exists');
$cols = fn($t) => array_column($db->query("PRAGMA table_info($t)")->fetchAll(), 'name');
chk(!array_diff(['ticket_id', 'customer_id', 'assigned_to', 'checklist', 'readings', 'work_done', 'sign_name', 'started_at', 'done_at', 'report_no', 'charge', 'rating', 'feedback'], $cols('services')) && in_array('service_id', $cols('notifs')), 'services has the job columns, notifs has service_id');
$db->exec("PRAGMA user_version=84"); call($admin, 'service', 'boot');
chk((int)$one('PRAGMA user_version') >= 85 && count(array_keys($cols('services'), 'ticket_id')) === 1, 'the v85 upgrade runs again without harm (idempotent)');

$db->exec("INSERT INTO customers(name,phone,district) VALUES('Service Test Customer','9000000071','Testpuram')"); $cid = (int)$db->lastInsertId();
$db->exec("INSERT INTO projects(customer_id,title,kw,stage) VALUES($cid,'3 kW rooftop test',3,'Commissioned')"); $pid = (int)$db->lastInsertId();
$db->exec("INSERT INTO plant(customer_id,data,updated,updated_by) VALUES($cid,'{\"commissioned_on\":\"" . date('Y-m-d', strtotime('-1 year')) . "\",\"panel_make\":\"Test Panel\",\"panels\":[],\"inverters\":[{\"make\":\"Test Inv\",\"serial\":\"INV-T-1\"}]}',CURRENT_TIMESTAMP,'test')");
$db->exec("DELETE FROM tickets"); $db->exec("DELETE FROM settings WHERE k IN ('svc_ticket_seq','svc_settings')");

/* access */
chk(call($ba, 'service', 'list')['_code'] === 403 && call($ba, 'service', 'boot')['_code'] === 403, 'BA: no Service desk (list, boot)');
chk(call($ba, 'service', 'save', ['title' => 'x'])['_code'] === 403, 'BA cannot log a ticket');
$b = call($acc, 'service', 'boot');
chk($b['_code'] === 200 && empty($b['can_write']) && call($acc, 'service', 'list')['_code'] === 200, 'accounts can read the desk');
chk(call($acc, 'service', 'save', ['customer_id' => $cid, 'title' => 'Not allowed'])['_code'] === 403, 'accounts cannot log a ticket');
$b = call($sal, 'service', 'boot');
chk($b['_code'] === 200 && (int)$b['can_write'] === 1 && empty($b['can_manage']) && $b['settings']['due_hours']['Urgent'] === 24 && count($b['settings']['checklist']) >= 8 && in_array('No generation', $b['categories']), 'sales: boot gives the default settings');
chk(!in_array($bid, array_map('intval', array_column($b['users'], 'id'))) && in_array($eid, array_map('intval', array_column($b['users'], 'id'))), 'assignee list: staff, never BAs');
chk(call($sal, 'service', 'status', null, '&id=1&status=Closed')['_code'] === 405, 'a status change by GET is refused');
$f = call($sal, 'service', 'cust_find', null, '&q=Service%20Test');
chk($f['_code'] === 200 && (int)($f['rows'][0]['id'] ?? 0) === $cid && (int)($f['rows'][0]['projects'][0]['id'] ?? 0) === $pid, 'customer search finds the customer with the project');

/* create, numbering, due-by */
$before = time();
$r = call($sal, 'service', 'save', ['customer_id' => $cid, 'project_id' => $pid, 'category' => 'No generation', 'priority' => 'Urgent', 'source' => 'Call', 'title' => 'No output since morning', 'details' => 'Display blank']);
$t1 = (int)($r['id'] ?? 0);
chk($r['_code'] === 200 && $r['no'] === 'SRV-0001' && $r['status'] === 'Open', 'sales logs a ticket: SRV-0001, Open');
$due = strtotime($r['due_by'] ?? '');
chk($due >= $before + 24 * 3600 - 120 && $due <= time() + 24 * 3600 + 60, 'Urgent: due by in 24 hours');
chk(($r['warranty'] ?? '') === 'in', 'warranty worked out from the plant (commissioned a year ago = in)');
$r = call($sal, 'service', 'save', ['customer_id' => $cid, 'category' => 'Cleaning request', 'priority' => 'Low', 'title' => '']); $t2 = (int)($r['id'] ?? 0);
chk($r['_code'] === 200 && $r['no'] === 'SRV-0002' && abs(strtotime($r['due_by']) - (time() + 168 * 3600)) < 180, 'SRV-0002; Low = 7 days; an empty title takes the category');
chk(call($sal, 'service', 'save', ['customer_id' => 999999, 'title' => 'Ghost'])['_code'] !== 200 && call($sal, 'service', 'save', ['customer_id' => $cid, 'project_id' => 999999, 'title' => 'x'])['_code'] !== 200, 'unknown customer or another customer’s project refused');
chk(call($sal, 'service', 'save', ['customer_id' => $cid, 'title' => 'x', 'assigned_to' => $bid])['_code'] !== 200, 'a BA cannot be given a ticket');
$r = call($sal, 'service', 'save', ['customer_id' => $cid, 'title' => 'Given ticket', 'priority' => 'High', 'due_by' => '2030-01-02', 'assigned_to' => $eid, 'visit_date' => '2030-01-01']); $t3 = (int)($r['id'] ?? 0);
chk($r['no'] === 'SRV-0003' && $r['status'] === 'Visit scheduled' && $r['due_by'] === '2030-01-02 23:59', 'given + visit date → Visit scheduled; a due date given is kept');
chk((int)$one("SELECT COUNT(*) FROM notifs WHERE kind='svc_assign' AND user_id=$eid AND service_id=$t3 AND customer_id=$cid") === 1, 'the technician gets a svc_assign bell alert with the ticket id');

/* edit: priority change resets due-by from creation */
$r = call($sal, 'service', 'save', ['id' => $t2, 'priority' => 'High']);
$cr = strtotime($one("SELECT created FROM tickets WHERE id=$t2") . ' UTC');
chk($r['_code'] === 200 && abs(strtotime($r['due_by']) - ($cr + 48 * 3600)) <= 60, 'a new priority gives a new due-by, counted from when it was logged');

/* list */
$l = call($acc, 'service', 'list', null, '&status=active');
chk($l['_code'] === 200 && (int)$l['total'] === 3 && ($l['rows'][0]['customer_name'] ?? '') === 'Service Test Customer' && isset($l['rows'][0]['overdue']), 'list: active tickets with customer name and overdue flag');
$db->exec("UPDATE tickets SET due_by='2020-01-01 10:00' WHERE id=$t2");
$l = call($admin, 'service', 'list', null, '&overdue=1');
chk((int)$l['total'] === 1 && (int)$l['rows'][0]['id'] === $t2 && (int)$l['rows'][0]['overdue'] === 1 && (int)$l['counts']['overdue'] === 1, 'overdue filter and count');
chk((int)call($admin, 'service', 'list', null, '&priority=Urgent')['total'] === 1 && (int)call($admin, 'service', 'list', null, "&assigned_to=$eid")['total'] === 1 && (int)call($eng, 'service', 'list', null, '&assigned_to=me')['total'] === 1, 'priority and technician filters (and "me")');
chk((int)call($admin, 'service', 'list', null, '&q=SRV-0003')['total'] === 1 && (int)call($admin, 'service', 'list', null, '&q=9000000071')['total'] === 3 && (int)call($admin, 'service', 'list', null, '&category=Cleaning%20request')['total'] === 1, 'search by number and phone; category filter');

/* status moves */
$st = fn($who, $id, $to, $x = []) => call($who, 'service', 'status', ['id' => $id, 'status' => $to] + $x);
chk($st($sal, $t1, 'Closed')['_code'] === 400, 'Open → Closed refused (resolve first)');
chk($st($sal, $t1, 'In progress')['_code'] === 400, 'In progress without anyone handling it refused');
chk(call($sal, 'service', 'save', ['id' => $t1, 'assigned_to' => $eid])['status'] === 'Assigned', 'giving an open ticket to someone makes it Assigned');
chk((int)$one("SELECT COUNT(*) FROM notifs WHERE kind='svc_assign' AND user_id=$eid AND service_id=$t1") === 1, 'reassignment alerts the new technician');
call($eng, 'service', 'save', ['id' => $t1, 'assigned_to' => $eid]);
chk((int)$one("SELECT COUNT(*) FROM notifs WHERE kind='svc_assign' AND service_id=$t1") === 1, 'saving the same technician again sends nothing');
call($eng, 'service', 'save', ['id' => $t2, 'assigned_to' => $eid]);
chk((int)$one("SELECT COUNT(*) FROM notifs WHERE kind='svc_assign' AND service_id=$t2") === 0, 'taking a ticket yourself sends no alert to yourself');
call($eng, 'service', 'save', ['id' => $t2, 'assigned_to' => $sid]);
chk((int)$one("SELECT COUNT(*) FROM notifs WHERE kind='svc_assign' AND user_id=$sid AND service_id=$t2 AND from_id=$eid") === 1, 'handing it on to someone else alerts them');
call($eng, 'service', 'save', ['id' => $t2, 'assigned_to' => $eid]);
$r = $st($eng, $t1, 'Visit scheduled', ['visit_date' => '2030-02-03']);
chk($r['_code'] === 200 && $one("SELECT visit_date FROM tickets WHERE id=$t1") === '2030-02-03', 'Assigned → Visit scheduled with a visit date');
chk($st($eng, $t1, 'In progress')['_code'] === 200 && $st($eng, $t1, 'Waiting for parts')['_code'] === 200 && $st($eng, $t1, 'In progress')['_code'] === 200, 'In progress ⇄ Waiting for parts');
$r = $st($eng, $t1, 'Resolved', ['note' => 'Reset the inverter']);
chk($r['_code'] === 200 && $one("SELECT resolved_at FROM tickets WHERE id=$t1") !== null && $r['moves'] === ['Closed', 'Open', 'Cancelled'], 'Resolved sets resolved_at');
chk($st($eng, $t1, 'In progress')['_code'] === 400, 'Resolved → In progress refused');
chk($st($eng, $t1, 'Closed')['_code'] === 200 && $one("SELECT closed_at FROM tickets WHERE id=$t1") !== null, 'Resolved → Closed sets closed_at');
chk($st($eng, $t1, 'Cancelled')['_code'] === 400, 'a closed ticket cannot be cancelled');
$r = $st($eng, $t1, 'Open');
$tk = $db->query("SELECT * FROM tickets WHERE id=$t1")->fetch();
chk($r['_code'] === 200 && $tk['status'] === 'Open' && $tk['resolved_at'] === null && $tk['closed_at'] === null && strtotime($tk['due_by']) > time() + 23 * 3600, 'reopen: back to Open, dates cleared, a fresh due-by');
chk($st($acc, $t1, 'Cancelled')['_code'] === 403, 'accounts cannot change a status');
chk($st($sal, $t3, 'Cancelled')['_code'] === 200 && (int)call($admin, 'service', 'list', null, '&status=active')['total'] === 2, 'cancel; cancelled tickets leave the active list');
chk($st($sal, $t3, 'Bogus')['_code'] === 400, 'unknown status refused');

/* notes and the ticket page */
chk(call($sal, 'service', 'note', ['id' => $t1, 'text' => 'Customer will be home after 3 pm'])['_code'] === 200, 'note added');
chk(call($sal, 'service', 'note', ['id' => $t1, 'text' => '  '])['_code'] === 400, 'an empty note refused');
$g = call($acc, 'service', 'get', null, "&id=$t1");
$kinds = array_column($g['log'] ?? [], 'kind');
chk($g['_code'] === 200 && $g['ticket']['no'] === 'SRV-0001' && $g['customer']['name'] === 'Service Test Customer' && (int)$g['project']['id'] === $pid, 'ticket page: ticket, customer and project');
chk(($g['log'][0]['kind'] ?? '') === 'note' && $g['log'][0]['text'] === 'Customer will be home after 3 pm' && $g['log'][0]['user'] === 'Sam Seller' && in_array('create', $kinds) && in_array('status', $kinds) && in_array('assign', $kinds), 'timeline: the note on top, with create / assign / status entries');
chk(($g['plant']['warranty'] ?? '') === 'in' && ($g['plant']['inverters'][0]['serial'] ?? '') === 'INV-T-1' && $g['plant']['panel_make'] === 'Test Panel', 'plant summary with the inverter serial');
chk(is_array($g['jobs']) && $g['moves'] === ['Assigned', 'Visit scheduled', 'In progress', 'Waiting for parts', 'Resolved', 'Cancelled'], 'jobs list and allowed moves for an open ticket');
chk(call($ba, 'service', 'get', null, "&id=$t1")['_code'] === 403, 'BA cannot open a ticket');

/* settings */
chk(call($sal, 'service', 'settings_save', ['low_pct' => 50])['_code'] === 403, 'settings: only managers');
$r = call($admin, 'service', 'settings_save', ['due_hours' => ['Urgent' => 6], 'categories' => ['Inverter error/display', ' Bird nest ', ''], 'low_pct' => 500]);
$b = call($admin, 'service', 'boot');
chk($r['_code'] === 200 && $b['settings']['due_hours']['Urgent'] === 6 && $b['settings']['due_hours']['Low'] === 168 && $b['categories'] === ['Inverter error/display', 'Bird nest'] && $b['settings']['low_pct'] === 100, 'settings saved and cleaned (limits kept)');
$r = call($sal, 'service', 'save', ['customer_id' => $cid, 'title' => 'Quick one', 'priority' => 'Urgent']); $t4 = (int)$r['id'];
chk($r['no'] === 'SRV-0004' && abs(strtotime($r['due_by']) - (time() + 6 * 3600)) < 180, 'new due hours are used');

/* delete */
chk(call($sal, 'service', 'delete', ['id' => $t4])['_code'] === 403, 'sales cannot delete a ticket');
$n = (int)$one('SELECT COUNT(*) FROM trash');
$r = call($admin, 'service', 'delete', ['id' => $t1]);
chk($r['_code'] === 200 && (int)$one('SELECT COUNT(*) FROM trash') === $n + 1 && !$one("SELECT 1 FROM tickets WHERE id=$t1") && !$one("SELECT 1 FROM ticket_log WHERE ticket_id=$t1") && (int)$one("SELECT COUNT(*) FROM notifs WHERE service_id=$t1") === 0, 'admin deletes: to the Recycle bin with its timeline; its bell lines go');
$tr = json_decode($one("SELECT data FROM trash ORDER BY id DESC LIMIT 1"), true);
chk($one("SELECT kind FROM trash ORDER BY id DESC LIMIT 1") === 'Service ticket' && in_array('tickets', array_column($tr['rows'], 0)) && in_array('ticket_log', array_column($tr['rows'], 0)), 'the bin keeps the ticket and its timeline');
$r = call($sal, 'service', 'save', ['customer_id' => $cid, 'title' => 'After delete']);
chk($r['no'] === 'SRV-0005', 'numbers are never reused after a delete');

/* clean up */
$db->exec("DELETE FROM tickets"); $db->exec("DELETE FROM ticket_log"); $db->exec("DELETE FROM notifs WHERE kind='svc_assign'"); $db->exec("DELETE FROM settings WHERE k IN ('svc_ticket_seq','svc_settings')");
$db->exec("DELETE FROM plant WHERE customer_id=$cid"); $db->exec("DELETE FROM projects WHERE id=$pid"); $db->exec("DELETE FROM customers WHERE id=$cid");
echo "  $pass passed, $fail failed\n"; exit($fail ? 1 : 0);
