<?php
// Staff tasks (api/tasks.php): schema, access per role, give / see / edit, checklist, done + task_done, repeats (each rule, month end,
// until), the due alert once, calendar, dashboard, delete → Recycle bin → restore, customer and lead delete take their tasks, BA rules.
// Usage: php tests/tasks_api_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$dbPath = $argv[2] ?? '';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/tskjar_' . $name . '_' . getmypid() . '.txt']; }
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
echo "Staff tasks\n";
/* the pure rule, PHP side: the same cases as tests/tasks.test.js (assets/app63.js) */
require __DIR__ . '/../api/tasks.php';
$cases = json_decode(file_get_contents(__DIR__ . '/tasks_cases.json'), true)['next_due'];
$bad = array_filter($cases, fn($c) => tsk_next_due($c[0], $c[1], $c[2], $c[3], $c[4]) !== $c[5]);
chk(count($cases) >= 20 && !$bad, 'tsk_next_due matches every shared case (' . count($cases) . ')' . ($bad ? ': ' . json_encode(array_values($bad)) : ''));

call(actor('warm'), 'auth', 'status');
if ($dbPath === '' || !is_file($dbPath)) { echo "  FAIL needs the sqlite path\n"; exit(1); }
date_default_timezone_set('Asia/Kolkata');
$today = date('Y-m-d'); $tomorrow = date('Y-m-d', strtotime('+1 day')); $yesterday = date('Y-m-d', strtotime('-1 day'));
$admin = actor('admin'); $am = actor('am'); $sal = actor('sal'); $eng = actor('eng'); $ba = actor('ba'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$mk = fn($n, $u, $role) => (int)(call($admin, 'admin', 'user_save', ['name' => $n, 'username' => $u, 'role' => $role, 'active' => 1, 'password' => $pw])['id'] ?? 0);
$amid = $mk('Asha Manager', 'tskam', 'assistant_manager'); $sid = $mk('Sonu Sales', 'tsksal', 'sales'); $eid = $mk('Eldho Engineer', 'tskeng', 'engineer'); $bid = $mk('Bala Partner', 'tskba', 'ba');
$ok = true; foreach ([[$am, 'tskam'], [$sal, 'tsksal'], [$eng, 'tskeng'], [$ba, 'tskba']] as [$who, $u]) $ok = $ok && call($who, 'auth', 'login', ['username' => $u, 'password' => $pw])['_code'] === 200;
chk($ok && $amid && $sid && $eid && $bid, 'assistant manager, sales, engineer and BA signed in');
$db = new PDO('sqlite:' . $dbPath); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC); $db->exec('PRAGMA busy_timeout=5000');
$one = fn($sql) => $db->query($sql)->fetchColumn();
$cols = fn($t) => array_column($db->query("PRAGMA table_info($t)")->fetchAll(), 'name');

/* schema */
chk((int)$one('PRAGMA user_version') >= 86, 'schema is v86');
chk(!array_diff(['title', 'notes', 'assigned_to', 'created_by', 'due_date', 'due_time', 'priority', 'status', 'done_at', 'done_by', 'lead_id', 'customer_id', 'project_id', 'repeat', 'repeat_until', 'parent_id', 'checklist', 'remind_sent', 'created', 'updated'], $cols('tasks')) && in_array('task_id', $cols('notifs')), 'tasks table has every column; notifs has task_id');
$ix = $db->query("SELECT name FROM sqlite_master WHERE type='index' AND tbl_name='tasks'")->fetchAll(PDO::FETCH_COLUMN);
chk(!array_diff(['tsk_to', 'tsk_cust', 'tsk_lead', 'tsk_proj', 'tsk_due'], $ix), 'tasks indexes: assignee/status/due, customer, lead, project, due alert');
$db->exec('PRAGMA user_version=85'); call($admin, 'tasks', 'users');
chk((int)$one('PRAGMA user_version') >= 86 && count(array_keys($cols('notifs'), 'task_id')) === 1, 'the v86 upgrade runs again without harm');
$db->exec('DELETE FROM tasks'); $db->exec("DELETE FROM notifs WHERE kind LIKE 'task_%'");

/* access: every role reads and writes by default; GET / POST */
$st = call($ba, 'auth', 'status');
chk(in_array('tasks', (array)($st['read'] ?? $st['user']['read'] ?? [])) || call($ba, 'tasks', 'list')['_code'] === 200, 'BA has the tasks module');
chk(call($eng, 'tasks', 'list')['_code'] === 200 && call($sal, 'tasks', 'list', null, '&tab=given')['_code'] === 200, 'engineer and sales can read their lists');
chk(call($sal, 'tasks', 'save', null, '&title=x')['_code'] === 405 && call($sal, 'tasks', 'done', null, '&id=1')['_code'] === 405 && call($sal, 'tasks', 'delete', null, '&id=1')['_code'] === 405, 'writes by GET are refused (save, done, delete)');
chk(call($sal, 'tasks', 'save', ['title' => ''])['_code'] === 400, 'a task needs a title');
$u = call($sal, 'tasks', 'users');
$uids = array_map('intval', array_column($u['users'] ?? [], 'id'));
chk(in_array($eid, $uids) && in_array($sid, $uids) && !in_array($bid, $uids), 'staff can give tasks to staff, never to a BA');
$u = call($ba, 'tasks', 'users');
chk(array_map('intval', array_column($u['users'] ?? [], 'id')) === [$bid], 'a BA can only give a task to themself');

/* create: for self (no bell), for someone else (task_assign) */
$r = call($sal, 'tasks', 'save', ['title' => 'Call the panel supplier', 'due_date' => $today, 'priority' => 'High']); $t1 = (int)($r['id'] ?? 0);
chk($r['_code'] === 200 && $t1 && (int)$r['task']['assigned_to'] === $sid && (int)$r['task']['created_by'] === $sid && $r['task']['status'] === 'Open' && $r['task']['priority'] === 'High', 'sales adds a task for themself (no person = me)');
chk((int)$one("SELECT COUNT(*) FROM notifs WHERE kind='task_assign'") === 0, 'no task_assign alert for a task given to yourself');
$r = call($sal, 'tasks', 'save', ['title' => 'Check the inverter earthing', 'notes' => 'Before Friday', 'assigned_to' => $eid, 'due_date' => $tomorrow, 'due_time' => '14:30']); $t2 = (int)($r['id'] ?? 0);
chk($r['_code'] === 200 && (int)$r['task']['assigned_to'] === $eid && $r['task']['due_time'] === '14:30' && $r['task']['assigned_name'] === 'Eldho Engineer' && (int)$r['task']['can_manage'] === 1, 'sales gives a task to the engineer');
chk((int)$one("SELECT COUNT(*) FROM notifs WHERE kind='task_assign' AND user_id=$eid AND task_id=$t2 AND from_id=$sid") === 1, 'the engineer gets a task_assign bell alert with the task id');
chk(call($sal, 'tasks', 'save', ['title' => 'x', 'assigned_to' => $bid])['_code'] === 400 && call($sal, 'tasks', 'save', ['title' => 'x', 'assigned_to' => 999999])['_code'] === 400, 'not to a BA, not to an unknown user');
chk(call($sal, 'tasks', 'save', ['title' => 'x', 'due_date' => '2026-02-30'])['_code'] === 400 && call($sal, 'tasks', 'save', ['title' => 'x', 'due_date' => $today, 'due_time' => '25:00'])['_code'] === 400, 'a bad date or time is refused');
chk(call($sal, 'tasks', 'save', ['title' => 'x', 'repeat' => 'weekly'])['_code'] === 400, 'a repeating task needs a due date');
$r = call($sal, 'tasks', 'save', ['title' => 'No date task', 'due_time' => '10:00']); $t3 = (int)($r['id'] ?? 0);
chk($r['_code'] === 200 && $r['task']['due_date'] === '' && $r['task']['due_time'] === '', 'no date: the time is dropped too');

/* visibility */
$l = call($eng, 'tasks', 'list');
chk(in_array($t2, array_map('intval', array_column($l['rows'], 'id'))) && !in_array($t1, array_map('intval', array_column($l['rows'], 'id'))) && (int)$l['counts']['mine'] === 1 && empty($l['manager']), 'engineer: My tasks has the given task only');
$l = call($sal, 'tasks', 'list', null, '&tab=given');
chk(array_map('intval', array_column($l['rows'], 'id')) === [$t2] && (int)$l['counts']['given'] === 1 && (int)$l['counts']['mine'] === 2, 'sales: Given by me lists it; My tasks counts 2');
chk(call($eng, 'tasks', 'get', null, "&id=$t1")['_code'] === 404 && call($ba, 'tasks', 'get', null, "&id=$t2")['_code'] === 404, 'someone else’s task answers Not found');
chk(call($sal, 'tasks', 'list', null, '&tab=all')['_code'] === 403, 'the All tab is for managers only');
$l = call($am, 'tasks', 'list', null, '&tab=all');
chk($l['_code'] === 200 && (int)$l['manager'] === 1 && count(array_intersect([$t1, $t2, $t3], array_map('intval', array_column($l['rows'], 'id')))) === 3 && (int)$l['counts']['all'] >= 3, 'assistant manager: All shows everyone’s open tasks');
chk(array_map('intval', array_column(call($admin, 'tasks', 'list', null, "&tab=all&user=$eid")['rows'], 'id')) === [$t2], 'All filtered to one person');
chk(call($am, 'tasks', 'get', null, "&id=$t1")['_code'] === 200, 'a manager opens anyone’s task');
$l = call($sal, 'tasks', 'list', null, '&q=earthing&tab=given');
chk(count($l['rows']) === 1, 'search by title');

/* edit (assignee may change it), due moment change re-arms the alert, checklist */
$db->exec("UPDATE tasks SET remind_sent=1 WHERE id=$t2");
$r = call($eng, 'tasks', 'save', ['id' => $t2, 'notes' => 'Bring the clamp meter', 'due_date' => $today, 'due_time' => '23:59', 'checklist' => [['t' => 'Earth pit', 'done' => 0], ['t' => '  ', 'done' => 1], ['t' => 'Lightning arrester', 'done' => true]]]);
chk($r['_code'] === 200 && $r['task']['notes'] === 'Bring the clamp meter' && $r['task']['title'] === 'Check the inverter earthing' && $r['task']['due_date'] === $today && (int)$r['task']['check_total'] === 2 && (int)$r['task']['check_done'] === 1, 'the assignee edits notes, due date and the checklist (empty lines dropped); the title is kept');
chk((int)$one("SELECT remind_sent FROM tasks WHERE id=$t2") === 0, 'a new due moment re-arms the due alert');
chk(call($eng, 'tasks', 'save', ['id' => $t1, 'title' => 'Hijack'])['_code'] === 404, 'cannot edit a task you cannot see');
$r = call($eng, 'tasks', 'checklist', ['id' => $t2, 'checklist' => [['t' => 'Earth pit', 'done' => 1], ['t' => 'Lightning arrester', 'done' => 1], ['t' => 'Photo of the meter', 'done' => 0]]]);
chk($r['_code'] === 200 && count($r['checklist']) === 3 && json_decode($one("SELECT checklist FROM tasks WHERE id=$t2"), true)[0] === ['t' => 'Earth pit', 'done' => 1], 'checklist ticks are saved on their own');
chk((int)$one("SELECT COUNT(*) FROM notifs WHERE kind='task_assign' AND task_id=$t2") === 1, 'an edit that keeps the person sends no new task_assign');
$r = call($sal, 'tasks', 'save', ['id' => $t3, 'assigned_to' => $eid]);
chk($r['_code'] === 200 && (int)$one("SELECT COUNT(*) FROM notifs WHERE kind='task_assign' AND task_id=$t3 AND user_id=$eid") === 1, 'handing a task to someone else alerts them');

/* cancel / reopen / done */
chk(call($eng, 'tasks', 'cancel', ['id' => $t3])['_code'] === 403 && call($eng, 'tasks', 'delete', ['id' => $t3])['_code'] === 403, 'the assignee cannot cancel or delete a task someone gave them');
chk(call($sal, 'tasks', 'cancel', ['id' => $t3])['_code'] === 200 && $one("SELECT status FROM tasks WHERE id=$t3") === 'Cancelled', 'the giver cancels it');
chk(call($eng, 'tasks', 'reopen', ['id' => $t3])['_code'] === 403 && call($sal, 'tasks', 'reopen', ['id' => $t3])['_code'] === 200 && $one("SELECT status FROM tasks WHERE id=$t3") === 'Open', 'only the giver reopens a cancelled task');
$r = call($eng, 'tasks', 'done', ['id' => $t2]);
chk($r['_code'] === 200 && $r['next_id'] === null && $one("SELECT status FROM tasks WHERE id=$t2") === 'Done' && (int)$one("SELECT done_by FROM tasks WHERE id=$t2") === $eid && $one("SELECT done_at FROM tasks WHERE id=$t2"), 'the engineer marks it Done (who and when kept)');
chk((int)$one("SELECT COUNT(*) FROM notifs WHERE kind='task_done' AND user_id=$sid AND task_id=$t2 AND from_id=$eid") === 1, 'the giver gets a task_done bell alert');
chk(call($eng, 'tasks', 'done', ['id' => $t2])['_code'] === 400, 'a task is marked Done once');
chk(call($sal, 'tasks', 'done', ['id' => $t1])['_code'] === 200 && (int)$one("SELECT COUNT(*) FROM notifs WHERE kind='task_done' AND task_id=$t1") === 0, 'no task_done alert when you finish your own task');
$l = call($sal, 'tasks', 'list', null, '&tab=done');
chk(count(array_intersect([$t1, $t2], array_map('intval', array_column($l['rows'], 'id')))) === 2, 'Done tab: finished tasks given to or by me');
chk(call($eng, 'tasks', 'reopen', ['id' => $t2])['_code'] === 200 && $one("SELECT status FROM tasks WHERE id=$t2") === 'Open' && $one("SELECT done_at FROM tasks WHERE id=$t2") === null, 'reopen');

/* repeating tasks: each rule, month end, until, the series' own day */
$rep = function ($rule, $due, $until = '') use ($sal) { return (int)(call($sal, 'tasks', 'save', ['title' => "Repeat $rule $due", 'due_date' => $due, 'due_time' => '08:15', 'repeat' => $rule, 'repeat_until' => $until, 'checklist' => [['t' => 'Step', 'done' => 1]]])['id'] ?? 0); };
$next = function ($id) use ($sal, $db) { $r = call($sal, 'tasks', 'done', ['id' => $id]); return [$r['next_id'] ?? null, $r['next_due'] ?? '']; };
$d = $rep('daily', $today); [$n, $nd] = $next($d);
$nr = $db->query("SELECT * FROM tasks WHERE id=" . (int)$n)->fetch();
chk($n && $nd === $tomorrow && $nr['due_date'] === $tomorrow && $nr['due_time'] === '08:15' && $nr['status'] === 'Open' && (int)$nr['parent_id'] === $d && $nr['repeat'] === 'daily' && json_decode($nr['checklist'], true) === [['t' => 'Step', 'done' => 0]] && (int)$nr['created_by'] === $sid, 'daily: Done makes tomorrow’s task (same time, checklist unticked, parent = the first)');
[$n2] = $next($n); chk((int)$one("SELECT parent_id FROM tasks WHERE id=" . (int)$n2) === $d, 'the series keeps pointing at its first task');
$w = $rep('weekly', $yesterday); [, $nd] = $next($w); chk($nd === date('Y-m-d', strtotime($yesterday . ' +7 days')), 'weekly: a week after the old due date');
$old = $rep('weekly', date('Y-m-d', strtotime('-20 days'))); [, $nd] = $next($old); chk($nd === tsk_next_due(date('Y-m-d', strtotime('-20 days')), 'weekly', $today) && $nd >= $today && $nd < date('Y-m-d', strtotime('+7 days')), 'weekly, long overdue: the next one is on or after today');
$m = $rep('monthly', '2030-01-31'); [$mn, $nd] = $next($m); chk($nd === '2030-02-28', 'monthly: 31 Jan → 28 Feb (month end)');
[, $nd] = $next($mn); chk($nd === '2030-03-31', 'monthly: back on the 31st after February (the series’ own day)');
$y = $rep('yearly', '2028-02-29'); [, $nd] = $next($y); chk($nd === '2029-02-28', 'yearly: 29 Feb → 28 Feb');
$un = $rep('daily', '2030-05-10', '2030-05-10'); [$unn, $nd] = $next($un); chk($unn === null && $nd === '' && $one("SELECT status FROM tasks WHERE id=$un") === 'Done', 'until: no next task after the last date');
chk(call($sal, 'tasks', 'save', ['title' => 'x', 'due_date' => '2030-05-10', 'repeat' => 'daily', 'repeat_until' => '2030-05-01'])['_code'] === 400, 'until before the due date is refused');

/* the due alert: once, to the person, from the bell poll */
$db->exec("INSERT INTO tasks(title, assigned_to, created_by, due_date, due_time, status, checklist) VALUES('Overdue seeded task', $eid, $sid, '$yesterday', '', 'Open', '[]')"); $od = (int)$db->lastInsertId();
$db->exec("INSERT INTO tasks(title, assigned_to, created_by, due_date, due_time, status, checklist) VALUES('Future seeded task', $eid, $sid, '$tomorrow', '', 'Open', '[]')"); $fu = (int)$db->lastInsertId();
$db->exec("INSERT INTO tasks(title, assigned_to, created_by, due_date, due_time, status, checklist) VALUES('Done seeded task', $eid, $sid, '$yesterday', '', 'Done', '[]')"); $dn = (int)$db->lastInsertId();
$b = call($eng, 'disc', 'notifs');
chk($b['_code'] === 200 && (int)$one("SELECT COUNT(*) FROM notifs WHERE kind='task_due' AND task_id=$od AND user_id=$eid") === 1 && (int)$one("SELECT remind_sent FROM tasks WHERE id=$od") === 1, 'a past-due task alerts its person (task_due) from the bell poll');
$hit = array_values(array_filter($b['rows'], fn($n) => $n['kind'] === 'task_due' && (int)$n['task_id'] === $od));
chk($hit && ($hit[0]['task_title'] ?? '') === 'Overdue seeded task', 'the bell row carries the task id and title');
call($eng, 'disc', 'notifs'); call($admin, 'disc', 'notifs');
chk((int)$one("SELECT COUNT(*) FROM notifs WHERE kind='task_due' AND task_id=$od") === 1, 'the due alert fires once');
chk((int)$one("SELECT COUNT(*) FROM notifs WHERE kind='task_due' AND task_id IN ($fu, $dn)") === 0, 'not for a task due later, nor a finished one');

/* calendar and dashboard */
$c = call($eng, 'calendar', 'list', null, "&from=$yesterday&to=$tomorrow");
$cid_ = array_map('intval', array_column($c['tasks'] ?? [], 'id'));
chk(in_array($od, $cid_) && in_array($fu, $cid_) && !in_array($t1, $cid_) && ($c['tasks'][0]['link'] ?? '') !== '' && isset($c['tasks'][0]['assigned_name']), 'calendar: my tasks with a due date in range (with link and person), not other people’s');
chk(!in_array($od, array_map('intval', array_column(call($sal, 'calendar', 'list', null, "&from=$yesterday&to=$tomorrow&user=$sid")['tasks'] ?? [], 'id'))), 'calendar person filter');
$dd = call($eng, 'dashboard', '');
chk(isset($dd['tasks_today'], $dd['tasks_overdue']) && (int)$dd['tasks_overdue'] === (int)$one("SELECT COUNT(*) FROM tasks WHERE assigned_to=$eid AND status='Open' AND due_date<>'' AND due_date<'$today'") && (int)$dd['tasks_overdue'] >= 1, 'dashboard: tasks_today and tasks_overdue for me');

/* links: project stores its customer; the record's box lists its open tasks; BA rules */
$db->exec("INSERT INTO customers(name, phone, district) VALUES('Task Test Customer', '9000000081', 'Testpuram')"); $cu = (int)$db->lastInsertId();
$db->exec("INSERT INTO projects(customer_id, title, kw, stage) VALUES($cu, '5 kW task test', 5, 'Installation')"); $pj = (int)$db->lastInsertId();
$db->exec("INSERT INTO customers(name, phone, district, owner_id) VALUES('BA Own Customer', '9000000082', 'Testpuram', $bid)"); $bcu = (int)$db->lastInsertId();
$db->exec("INSERT INTO leads(name, phone, status, assigned_to, source) VALUES('Task Test Lead', '9000000083', 'New', $sid, 'Walk-in')"); $ld = (int)$db->lastInsertId();
$r = call($sal, 'tasks', 'save', ['title' => 'Send the structure drawing', 'project_id' => $pj, 'customer_id' => 0, 'assigned_to' => $eid, 'due_date' => $tomorrow]); $tp = (int)($r['id'] ?? 0);
chk($r['_code'] === 200 && (int)$r['task']['project_id'] === $pj && (int)$r['task']['customer_id'] === $cu && $r['task']['project_title'] === '5 kW task test' && $r['task']['customer_name'] === 'Task Test Customer', 'a project link stores the project’s customer');
$r = call($sal, 'tasks', 'save', ['title' => 'Collect the KSEB form', 'customer_id' => $cu]); $tc = (int)($r['id'] ?? 0);
$r = call($sal, 'tasks', 'save', ['title' => 'Call back about the quote', 'lead_id' => $ld]); $tl = (int)($r['id'] ?? 0);
chk($tc && $tl && (int)$one("SELECT lead_id FROM tasks WHERE id=$tl") === $ld, 'customer and lead links');
chk(call($eng, 'tasks', 'save', ['title' => 'x', 'lead_id' => $ld])['_code'] === 404, 'cannot link a lead you cannot see');
$l = call($sal, 'tasks', 'list', null, "&customer_id=$cu");
chk($l['tab'] === 'link' && count(array_intersect([$tp, $tc], array_map('intval', array_column($l['rows'], 'id')))) === 2, 'the customer’s box lists its open tasks (incl. the project’s)');
chk(array_map('intval', array_column(call($sal, 'tasks', 'list', null, "&lead_id=$ld")['rows'], 'id')) === [$tl] && array_map('intval', array_column(call($eng, 'tasks', 'list', null, "&project_id=$pj")['rows'], 'id')) === [$tp], 'the lead’s and the project’s boxes');
chk(call($ba, 'tasks', 'save', ['title' => 'x', 'assigned_to' => $sid])['_code'] === 403, 'a BA cannot give a task to someone else');
chk(call($ba, 'tasks', 'save', ['title' => 'x', 'customer_id' => $cu])['_code'] === 404 && call($ba, 'tasks', 'save', ['title' => 'x', 'project_id' => $pj])['_code'] === 404 && call($ba, 'tasks', 'list', null, "&customer_id=$cu")['_code'] === 404, 'a BA cannot link (or list) another owner’s customer or project');
$r = call($ba, 'tasks', 'save', ['title' => 'Visit my customer', 'customer_id' => $bcu, 'due_date' => $tomorrow]); $tb = (int)($r['id'] ?? 0);
chk($r['_code'] === 200 && (int)$r['task']['assigned_to'] === $bid && (int)$r['task']['customer_id'] === $bcu, 'a BA adds a task for themself on their own customer');
chk(array_map('intval', array_column(call($ba, 'tasks', 'list')['rows'], 'id')) === [$tb], 'a BA sees only their own tasks');

/* delete → Recycle bin → restore */
$n0 = (int)$one('SELECT COUNT(*) FROM trash');
$r = call($sal, 'tasks', 'delete', ['id' => $t3]);
chk($r['_code'] === 200 && !$one("SELECT 1 FROM tasks WHERE id=$t3") && (int)$one("SELECT COUNT(*) FROM notifs WHERE task_id=$t3") === 0 && (int)$one('SELECT COUNT(*) FROM trash') === $n0 + 1 && $one('SELECT kind FROM trash ORDER BY id DESC LIMIT 1') === 'Task', 'the giver deletes a task: to the Recycle bin, its alerts gone');
$trid = (int)$one('SELECT id FROM trash ORDER BY id DESC LIMIT 1');
chk(call($admin, 'trash', 'restore', ['id' => $trid])['_code'] === 200 && $one("SELECT title FROM tasks WHERE id=$t3") === 'No date task', 'restored from the Recycle bin with its id');

/* a customer delete takes its tasks (with the project's) into the same bin entry; restore brings them back */
$r = call($admin, 'customers', 'delete', ['id' => $cu]);
$tr = json_decode((string)$one('SELECT data FROM trash ORDER BY id DESC LIMIT 1'), true); $trc = (int)$one('SELECT id FROM trash ORDER BY id DESC LIMIT 1');
$rowsOf = function ($tr, $t) { foreach ($tr['rows'] ?? [] as [$tb, $rs]) if ($tb === $t) return array_map('intval', array_column($rs, 'id')); return []; };
chk($r['_code'] === 200 && !$one("SELECT 1 FROM tasks WHERE id IN ($tp, $tc)") && count(array_intersect([$tp, $tc], $rowsOf($tr, 'tasks'))) === 2 && $one('SELECT kind FROM trash ORDER BY id DESC LIMIT 1') === 'Customer', 'customer delete: its tasks go to the Recycle bin with it');
chk(call($admin, 'trash', 'restore', ['id' => $trc])['_code'] === 200 && (int)$one("SELECT COUNT(*) FROM tasks WHERE id IN ($tp, $tc)") === 2, 'customer restore brings the tasks back');
/* revert to lead: the same */
$r = call($admin, 'customers', 'revert', ['id' => $cu, 'confirm' => 1]);
$tr = json_decode((string)$one('SELECT data FROM trash ORDER BY id DESC LIMIT 1'), true);
chk($r['_code'] === 200 && !$one("SELECT 1 FROM tasks WHERE id=$tc") && in_array($tc, $rowsOf($tr, 'tasks')), 'revert to lead: the customer’s tasks go to the Recycle bin entry');
/* lead delete */
$r = call($admin, 'leads', 'delete', ['id' => $ld]);
$tr = json_decode((string)$one('SELECT data FROM trash ORDER BY id DESC LIMIT 1'), true); $trl = (int)$one('SELECT id FROM trash ORDER BY id DESC LIMIT 1');
chk($r['_code'] === 200 && !$one("SELECT 1 FROM tasks WHERE id=$tl") && in_array($tl, $rowsOf($tr, 'tasks')), 'lead delete: its tasks go to the Recycle bin with it');
chk(call($admin, 'trash', 'restore', ['id' => $trl])['_code'] === 200 && (int)$one("SELECT lead_id FROM tasks WHERE id=$tl") === $ld, 'lead restore brings the task back');
$tr = call($admin, 'trash', 'list');
chk($tr['_code'] === 200, 'Recycle bin list still works');

/* tidy: leave no seeded rows behind for later tests */
$db->exec('DELETE FROM tasks'); $db->exec("DELETE FROM notifs WHERE kind LIKE 'task_%'");
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
