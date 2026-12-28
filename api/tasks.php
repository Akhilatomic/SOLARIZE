<?php
/* Staff tasks — a to-do list for the team (docs/superpowers/specs/2026-11-29-tasks-and-referrals-design.md, Part 1). Module 'tasks'.
   Anyone gives a task to anyone (or themself); a person sees the tasks given to them or by them; the admin and the assistant manager
   see everyone's. A Business Associate's tasks are personal: only for themself, linked only to their own leads / customers / projects.
   A task may link one lead, customer or project (a project link also stores its customer, so the customer's page and delete find it).
   Repeating: Done makes the next one (tsk_next_due — KEEP IN STEP with TSK.nextDue in assets/app63.js; tests/tasks_cases.json).
   Bell: task_assign (given a task by someone else), task_due (due now, once: remind_sent), task_done (finished by someone else → the creator).
   Times: due_date / due_time are local (Asia/Kolkata, set in api.php); a date with no time is due at TSK_DEFAULT_TIME. */

const TSK_REPEATS = ['', 'daily', 'weekly', 'monthly', 'yearly'];
const TSK_PRIORITIES = ['High', 'Normal', 'Low'];
const TSK_DEFAULT_TIME = '09:00';
const TSK_GET = ['list', 'get', 'users']; /* every other action is a write: POST only */

/* ---------- pure rules (mirrored in assets/app63.js) ---------- */
function tsk_ymd($v) { $v = trim((string)$v); if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m)) return '';
  return checkdate((int)$m[2], (int)$m[3], (int)$m[1]) ? $v : ''; }
function tsk_hhmm($v) { $v = trim((string)$v); if (!preg_match('/^(\d{1,2}):(\d{2})$/', $v, $m) || (int)$m[1] > 23 || (int)$m[2] > 59) return '';
  return sprintf('%02d:%s', (int)$m[1], $m[2]); }
function tsk_add_days($s, $n) { return gmdate('Y-m-d', gmmktime(12, 0, 0, (int)substr($s, 5, 2), (int)substr($s, 8, 2) + $n, (int)substr($s, 0, 4))); }
/* $n months on; the series' day ($day, else the date's own) or the month's last day when the month is shorter */
function tsk_add_months($s, $n, $day = 0) { [$y, $m, $d] = array_map('intval', explode('-', $s)); $t = ($m - 1) + max(0, (int)$n);
  $ny = $y + intdiv($t, 12); $nm = $t % 12 + 1; $last = (int)gmdate('t', gmmktime(12, 0, 0, $nm, 1, $ny));
  return sprintf('%04d-%02d-%02d', $ny, $nm, min($day ?: $d, $last)); }
/* The next due date of a repeating task marked Done: one step after the old due date, more steps while it is before today;
   '' when there is no repeat or the next one would be after $until. $anchor = the series' day of month (0 = the old date's). */
function tsk_next_due($due, $rule, $today, $until = '', $anchor = 0) {
  if ($rule === '' || !in_array($rule, TSK_REPEATS, true)) return '';
  $today = tsk_ymd($today); $base = tsk_ymd($due) ?: $today; if ($base === '') return '';
  $day = min(31, max(0, (int)$anchor)) ?: (int)substr($base, 8, 2);
  $step = fn($k) => $rule === 'daily' ? tsk_add_days($base, $k) : ($rule === 'weekly' ? tsk_add_days($base, 7 * $k) : tsk_add_months($base, ($rule === 'monthly' ? 1 : 12) * $k, $day));
  $k = 1; $next = $step(1);
  if ($today !== '' && $next < $today) {
    if ($rule === 'daily' || $rule === 'weekly') { $per = $rule === 'daily' ? 1 : 7; $gap = (int)round((strtotime($today . ' UTC') - strtotime($base . ' UTC')) / 86400); $k = max(1, (int)ceil($gap / $per)); $next = $step($k); }
    while ($next < $today && $k < 100000) $next = $step(++$k);
  }
  $u = tsk_ymd($until);
  return $u !== '' && $next > $u ? '' : $next;
}
function tsk_clean_list($v) { $out = [];
  foreach (is_array($v) ? $v : [] as $x) { $t = mb_substr(trim((string)(is_array($x) ? ($x['t'] ?? '') : '')), 0, 200); if ($t === '') continue;
    $out[] = ['t' => $t, 'done' => is_array($x) && !empty($x['done']) ? 1 : 0]; if (count($out) >= 50) break; }
  return $out; }

/* ---------- who sees / changes what ---------- */
function tsk_manager() { return is_admin() || ($_SESSION['role'] ?? '') === 'assistant_manager'; }
function tsk_scope($a = 't') { if (tsk_manager()) return '1=1'; $u = uid(); return "($a.assigned_to=$u OR $a.created_by=$u" . cover_sql("$a.assigned_to") . ')'; }
function tsk_can_edit($t) { return tsk_manager() || (int)$t['assigned_to'] === uid() || cover_mine($t['assigned_to']) || (int)$t['created_by'] === uid(); }
function tsk_can_manage($t) { return tsk_manager() || (int)$t['created_by'] === uid(); } /* cancel, delete */
/* who a task can be given to: a BA only themself; staff anyone active except a BA (a BA's tasks stay personal) */
function tsk_users() {
  if (is_ba()) return rows('SELECT id, name, role FROM users WHERE id=?', [uid()]);
  return rows("SELECT id, name, role FROM users WHERE active=1 AND COALESCE(deleted,0)=0 AND (role<>'ba' OR id=?) ORDER BY name", [uid()]); }
function tsk_user_ok($id) { $id = (int)$id; if ($id <= 0) return false; if (is_ba()) return $id === uid();
  return (bool)row("SELECT 1 FROM users WHERE id=? AND active=1 AND COALESCE(deleted,0)=0 AND (role<>'ba' OR id=?)", [$id, uid()]); }
const TSK_SELECT = "SELECT t.*, ua.name assigned_name, uc.name created_name, ud.name done_name, l.name lead_name, c.name customer_name, p.title project_title
  FROM tasks t LEFT JOIN users ua ON ua.id=t.assigned_to LEFT JOIN users uc ON uc.id=t.created_by LEFT JOIN users ud ON ud.id=t.done_by
  LEFT JOIN leads l ON l.id=t.lead_id LEFT JOIN customers c ON c.id=t.customer_id LEFT JOIN projects p ON p.id=t.project_id";
function tsk_due_sql($a = 't') { return "($a.due_date || ' ' || CASE WHEN COALESCE($a.due_time,'')='' THEN '" . TSK_DEFAULT_TIME . "' ELSE $a.due_time END)"; }
function tsk_out($r) {
  foreach (['id', 'assigned_to', 'created_by', 'done_by', 'lead_id', 'customer_id', 'project_id', 'parent_id', 'remind_sent'] as $k) $r[$k] = $r[$k] === null ? null : (int)$r[$k];
  $cl = json_decode((string)($r['checklist'] ?? ''), true); $r['checklist'] = tsk_clean_list($cl);
  $r['check_total'] = count($r['checklist']); $r['check_done'] = count(array_filter($r['checklist'], fn($x) => $x['done']));
  $at = $r['due_date'] !== '' ? $r['due_date'] . ' ' . ($r['due_time'] !== '' ? $r['due_time'] : TSK_DEFAULT_TIME) : '';
  $r['overdue'] = $r['status'] === 'Open' && $at !== '' && $at <= date('Y-m-d H:i') ? 1 : 0;
  $r['can_edit'] = tsk_can_edit($r) ? 1 : 0; $r['can_manage'] = tsk_can_manage($r) ? 1 : 0;
  return $r; }
function tsk_row($id) { $t = row(TSK_SELECT . ' WHERE t.id=? AND ' . tsk_scope('t'), [(int)$id]); if (!$t) fail('Task not found', 404); return $t; }
/* the one link a task keeps, checked against what the person may open; an unchanged link is not checked again (a manager editing
   someone's task need not see the lead). A project link also stores the project's customer. Returns [lead_id, customer_id, project_id]. */
function tsk_links(array $in, $old = null) {
  $p = (int)($in['project_id'] ?? 0); $c = (int)($in['customer_id'] ?? 0); $l = (int)($in['lead_id'] ?? 0);
  if ($old && $p === (int)$old['project_id'] && $c === (int)$old['customer_id'] && $l === (int)$old['lead_id']) return [$l ?: null, $c ?: null, $p ?: null];
  if ($p) { $pr = row('SELECT p.id, p.customer_id FROM projects p LEFT JOIN customers c ON c.id=p.customer_id WHERE p.id=? AND ' . cust_scope('c'), [$p]);
    if (!$pr || (is_ba() && !ba_owns_project($p))) fail('Project not found', 404); return [null, (int)$pr['customer_id'] ?: null, $p]; }
  if ($c) { if (!row('SELECT 1 FROM customers c WHERE c.id=? AND ' . cust_scope('c'), [$c])) fail('Customer not found', 404); return [null, $c, null]; }
  if ($l) { lead_or_404($l); return [$l, null, null]; }
  return [null, null, null];
}
function tsk_when($d, $t) { return $d === '' ? '' : ' · due ' . date('j M', strtotime($d)) . ($t !== '' ? ' ' . date('g:i A', strtotime("$d $t")) : ''); }

/* ---------- alerts: due now → the assignee, once (bell poll + hourly housekeeping) ---------- */
function tasks_alerts() {
  if (!mod_on('tasks')) return;
  $now = date('Y-m-d H:i');
  foreach (rows("SELECT id, title, assigned_to, due_date, due_time FROM tasks t WHERE t.remind_sent=0 AND t.status='Open' AND t.due_date<>'' AND t.due_date<=? AND " . tsk_due_sql('t') . "<=? ORDER BY t.id LIMIT 200", [substr($now, 0, 10), $now]) as $t) {
    if (!q('UPDATE tasks SET remind_sent=1 WHERE id=? AND remind_sent=0', [$t['id']])->rowCount()) continue; /* another poll sent it already */
    notif_add($t['assigned_to'], 'task_due', 'Task due: ' . mb_substr($t['title'], 0, 150) . tsk_when($t['due_date'], (string)$t['due_time']), ['task_id' => (int)$t['id']]);
  }
}
/* dashboard: the signed-in person's open tasks due today / overdue (api/ops.php) */
function tsk_dash_counts() { $u = uid(); $td = date('Y-m-d');
  $r = row("SELECT SUM(due_date=?) today, SUM(due_date<>'' AND due_date<?) overdue FROM tasks WHERE assigned_to=$u AND status='Open'", [$td, $td]);
  return ['tasks_today' => (int)($r['today'] ?? 0), 'tasks_overdue' => (int)($r['overdue'] ?? 0)]; }
/* calendar (api/calendar.php): tasks with a due date in the range that the person sees; read-only there */
function tsk_calendar($from, $to, $user = 0) {
  $rs = rows("SELECT t.id, t.title, t.due_date, t.due_time, t.status, t.priority, t.assigned_to, ua.name assigned_name FROM tasks t LEFT JOIN users ua ON ua.id=t.assigned_to
    WHERE t.status<>'Cancelled' AND t.due_date<>'' AND t.due_date BETWEEN ? AND ? AND " . tsk_scope('t') . ($user ? ' AND t.assigned_to=' . (int)$user : '') . ' ORDER BY t.due_date, t.due_time, t.id LIMIT 1000', [$from, $to]);
  foreach ($rs as &$r) { $r['id'] = (int)$r['id']; $r['assigned_to'] = (int)$r['assigned_to']; $r['link'] = '#/tasks/' . $r['id']; } unset($r);
  return $rs; }
/* a customer / lead deleted (api/core.php, after trash_spec_* put the same rows in the Recycle bin) */
function tsk_purge_for($col, $id) { if (!in_array($col, ['customer_id', 'lead_id'], true)) return;
  $w = $col === 'lead_id' ? 'lead_id=? AND customer_id IS NULL' : 'customer_id=?'; /* same rows as trash_spec_lead / trash_spec_customer */
  q("DELETE FROM notifs WHERE task_id IN (SELECT id FROM tasks WHERE $w)", [(int)$id]); q("DELETE FROM tasks WHERE $w", [(int)$id]); }

function handle_tasks($a) {
  $in = body(); $uid = uid();
  if (!in_array($a, TSK_GET, true) && $_SERVER['REQUEST_METHOD'] !== 'POST') fail('POST required', 405);
  need('tasks', !in_array($a, TSK_GET, true));
  switch ($a) {
    case 'users': /* GET: who a task can be given to */
      out(['users' => tsk_users(), 'me' => $uid, 'manager' => tsk_manager() ? 1 : 0]);

    case 'list': /* GET tab = mine | given | all (managers) | done; q; user (All / Done, managers); or customer_id | lead_id | project_id = the open tasks of that record */
      $tab = (string)($_GET['tab'] ?? 'mine'); $w = []; $args = []; $mgr = tsk_manager(); $user = (int)($_GET['user'] ?? 0);
      $link = null; foreach (['project_id', 'customer_id', 'lead_id'] as $k) if ((int)($_GET[$k] ?? 0)) { $link = [$k, (int)$_GET[$k]]; break; }
      if ($link) { $w[] = "t.status='Open'"; $w[] = tsk_scope('t'); $w[] = "t.{$link[0]}=" . $link[1]; $tab = 'link'; }
      elseif ($tab === 'given') { $w[] = "t.status='Open'"; $w[] = "t.created_by=$uid"; $w[] = "COALESCE(t.assigned_to,0)<>$uid"; }
      elseif ($tab === 'all') { if (!$mgr) fail('Only the admin and the assistant manager see everyone’s tasks', 403); $w[] = "t.status='Open'"; if ($user) $w[] = "t.assigned_to=$user"; }
      elseif ($tab === 'done') { $w[] = "t.status IN ('Done','Cancelled')"; $w[] = $mgr && $user ? "t.assigned_to=$user" : "(t.assigned_to=$uid OR t.created_by=$uid)"; }
      else { $tab = 'mine'; $w[] = "t.status='Open'"; $w[] = "(t.assigned_to=$uid" . cover_sql('t.assigned_to') . ')'; } /* and those of the people this person covers for (api/leave_cover.php) */
      $q = trim(mb_substr((string)($_GET['q'] ?? ''), 0, 60));
      if ($q !== '') { $w[] = "(t.title LIKE ? ESCAPE '\\' OR t.notes LIKE ? ESCAPE '\\' OR l.name LIKE ? ESCAPE '\\' OR c.name LIKE ? ESCAPE '\\')"; $lk = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%'; array_push($args, $lk, $lk, $lk, $lk); }
      $order = $tab === 'done' ? 'ORDER BY COALESCE(t.done_at, t.updated) DESC, t.id DESC LIMIT 200'
        : "ORDER BY CASE WHEN t.due_date='' THEN 1 ELSE 0 END, " . tsk_due_sql('t') . ", CASE t.priority WHEN 'High' THEN 0 WHEN 'Low' THEN 2 ELSE 1 END, t.id LIMIT 500";
      $rs = array_map('tsk_out', rows(TSK_SELECT . ' WHERE ' . implode(' AND ', $w) . " $order", $args));
      $td = date('Y-m-d');
      $cn = row("SELECT SUM(assigned_to=$uid" . cover_sql('assigned_to') . ") mine, SUM(created_by=$uid AND COALESCE(assigned_to,0)<>$uid) given, SUM(assigned_to=$uid AND due_date<>'' AND due_date<?) overdue, SUM(assigned_to=$uid AND due_date=?) today, COUNT(*) total FROM tasks WHERE status='Open'", [$td, $td]);
      $counts = ['mine' => (int)$cn['mine'], 'given' => (int)$cn['given'], 'overdue' => (int)$cn['overdue'], 'today' => (int)$cn['today']] + ($mgr ? ['all' => (int)$cn['total']] : []);
      out(['tab' => $tab, 'rows' => $rs, 'counts' => $counts, 'users' => tsk_users(), 'me' => $uid, 'manager' => $mgr ? 1 : 0, 'today' => $td, 'now' => date('Y-m-d H:i'),
        'repeats' => TSK_REPEATS, 'priorities' => TSK_PRIORITIES]);

    case 'get': /* GET id */
      out(['task' => tsk_out(tsk_row((int)($_GET['id'] ?? 0))), 'users' => tsk_users(), 'me' => $uid, 'manager' => tsk_manager() ? 1 : 0, 'now' => date('Y-m-d H:i')]);

    case 'save': /* POST {id?, title, notes, assigned_to, due_date, due_time, priority, lead_id | customer_id | project_id, repeat, repeat_until, checklist [{t, done}]} */
      $id = (int)($in['id'] ?? 0); $old = $id ? tsk_row($id) : null;
      if ($old && !tsk_can_edit($old)) fail('Only the person it is given to, the person who gave it or a manager can change this task', 403);
      $has = fn($k) => array_key_exists($k, $in);
      $title = $has('title') || !$old ? mb_substr(trim((string)($in['title'] ?? '')), 0, 200) : $old['title']; if ($title === '') fail('Write what is to be done');
      $to = (int)($in['assigned_to'] ?? 0) ?: ($old ? (int)$old['assigned_to'] : $uid);
      if (!$old || $to !== (int)$old['assigned_to']) {
        if (is_ba() && $to !== $uid) fail('A Business Associate’s tasks are for themself only', 403);
        if (!tsk_user_ok($to)) fail('Choose an active user to give the task to'); }
      $date = $has('due_date') || !$old ? trim((string)($in['due_date'] ?? '')) : $old['due_date'];
      if ($date !== '' && tsk_ymd($date) === '') fail('Due date: use a valid date');
      $time = $has('due_time') || !$old ? trim((string)($in['due_time'] ?? '')) : $old['due_time'];
      if ($time !== '' && tsk_hhmm($time) === '') fail('Time: use a valid time'); $time = $date === '' ? '' : tsk_hhmm($time);
      $prio = $has('priority') || !$old ? (string)($in['priority'] ?? 'Normal') : $old['priority']; if (!in_array($prio, TSK_PRIORITIES, true)) $prio = 'Normal';
      $rep = $has('repeat') || !$old ? (string)($in['repeat'] ?? '') : $old['repeat']; if (!in_array($rep, TSK_REPEATS, true)) $rep = '';
      $until = $rep === '' ? '' : ($has('repeat_until') || !$old ? tsk_ymd($in['repeat_until'] ?? '') : $old['repeat_until']);
      if ($rep !== '' && $date === '') fail('A repeating task needs a due date');
      if ($until !== '' && $until < $date) fail('Repeat until must be on or after the due date');
      $notes = $has('notes') || !$old ? mb_substr(trim((string)($in['notes'] ?? '')), 0, 2000) : $old['notes'];
      $cl = json_encode($has('checklist') || !$old ? tsk_clean_list($in['checklist'] ?? []) : tsk_clean_list(json_decode((string)$old['checklist'], true)), JSON_UNESCAPED_UNICODE);
      [$lead, $cust, $proj] = $has('lead_id') || $has('customer_id') || $has('project_id') || !$old ? tsk_links($in, $old) : [$old['lead_id'] ?: null, $old['customer_id'] ?: null, $old['project_id'] ?: null];
      if ($old) {
        $rearm = $date !== $old['due_date'] || $time !== $old['due_time'] ? 0 : (int)$old['remind_sent']; /* a new due moment: the due alert can go out again */
        q('UPDATE tasks SET title=?, notes=?, assigned_to=?, due_date=?, due_time=?, priority=?, repeat=?, repeat_until=?, checklist=?, lead_id=?, customer_id=?, project_id=?, remind_sent=?, updated=CURRENT_TIMESTAMP WHERE id=?',
          [$title, $notes, $to, $date, $time, $prio, $rep, $until, $cl, $lead, $cust, $proj, $rearm, $id]);
        audit('task_edit', 'tasks', $id, $title);
      } else {
        q('INSERT INTO tasks(title, notes, assigned_to, created_by, due_date, due_time, priority, status, repeat, repeat_until, checklist, lead_id, customer_id, project_id) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
          [$title, $notes, $to, $uid, $date, $time, $prio, 'Open', $rep, $until, $cl, $lead, $cust, $proj]);
        $id = (int)db()->lastInsertId(); audit('task_add', 'tasks', $id, $title);
      }
      if (!$old || $to !== (int)$old['assigned_to']) notif_from_me($to, 'task_assign', ($_SESSION['name'] ?? 'Someone') . ' gave you a task: ' . $title . tsk_when($date, $time), ['task_id' => $id]);
      out(['id' => $id, 'task' => tsk_out(tsk_row($id))]);

    case 'checklist': /* POST {id, checklist [{t, done}]}: ticks saved at once from the task window */
      $t = tsk_row((int)($in['id'] ?? 0)); if (!tsk_can_edit($t)) fail('Not allowed', 403);
      $cl = tsk_clean_list($in['checklist'] ?? []);
      q('UPDATE tasks SET checklist=?, updated=CURRENT_TIMESTAMP WHERE id=?', [json_encode($cl, JSON_UNESCAPED_UNICODE), $t['id']]);
      out(['ok' => true, 'checklist' => $cl]);

    case 'done': /* POST {id}: Done; a repeating task makes its next one (unless past repeat_until) */
      $t = tsk_row((int)($in['id'] ?? 0)); if (!tsk_can_edit($t)) fail('Not allowed', 403);
      db()->exec('BEGIN IMMEDIATE');
      try {
        if (!q("UPDATE tasks SET status='Done', done_at=CURRENT_TIMESTAMP, done_by=?, updated=CURRENT_TIMESTAMP WHERE id=? AND status='Open'", [$uid, $t['id']])->rowCount()) { db()->exec('ROLLBACK'); fail('This task is not open'); }
        $next = ''; $nid = null;
        if ($t['repeat'] !== '') {
          $root = $t['parent_id'] ? row('SELECT due_date FROM tasks WHERE id=?', [(int)$t['parent_id']]) : null;
          $anchor = in_array($t['repeat'], ['monthly', 'yearly'], true) ? (int)substr((string)(($root['due_date'] ?? '') ?: $t['due_date']), 8, 2) : 0;
          $next = tsk_next_due($t['due_date'], $t['repeat'], date('Y-m-d'), $t['repeat_until'], $anchor);
          if ($next !== '') {
            $cl = array_map(fn($x) => ['t' => $x['t'], 'done' => 0], tsk_clean_list(json_decode((string)$t['checklist'], true)));
            q('INSERT INTO tasks(title, notes, assigned_to, created_by, due_date, due_time, priority, status, repeat, repeat_until, checklist, lead_id, customer_id, project_id, parent_id) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
              [$t['title'], $t['notes'], $t['assigned_to'], $t['created_by'], $next, $t['due_time'], $t['priority'], 'Open', $t['repeat'], $t['repeat_until'], json_encode($cl, JSON_UNESCAPED_UNICODE), $t['lead_id'], $t['customer_id'], $t['project_id'], (int)$t['parent_id'] ?: (int)$t['id']]);
            $nid = (int)db()->lastInsertId();
          }
        }
        notif_from_me((int)$t['created_by'], 'task_done', ($_SESSION['name'] ?? 'Someone') . ' finished: ' . $t['title'], ['task_id' => (int)$t['id']]);
        audit('task_done', 'tasks', $t['id'], $t['title'] . ($next !== '' ? ' · next ' . $next : ''));
        db()->exec('COMMIT');
      } catch (Throwable $e) { try { db()->exec('ROLLBACK'); } catch (Throwable $x) { } throw $e; }
      out(['ok' => true, 'next_id' => $nid, 'next_due' => $next]);

    case 'reopen': /* POST {id}: a Done or Cancelled task is Open again */
      $t = tsk_row((int)($in['id'] ?? 0)); if (!tsk_can_edit($t)) fail('Not allowed', 403);
      if ($t['status'] === 'Open') fail('This task is already open');
      if ($t['status'] === 'Cancelled' && !tsk_can_manage($t)) fail('Only the person who gave it or a manager can reopen a cancelled task', 403);
      q("UPDATE tasks SET status='Open', done_at=NULL, done_by=NULL, updated=CURRENT_TIMESTAMP WHERE id=?", [$t['id']]);
      audit('task_reopen', 'tasks', $t['id'], $t['title']); out(['ok' => true]);

    case 'cancel': /* POST {id}: the person who gave it, or a manager */
      $t = tsk_row((int)($in['id'] ?? 0)); if (!tsk_can_manage($t)) fail('Only the person who gave this task or a manager can cancel it', 403);
      if ($t['status'] !== 'Open') fail('This task is not open');
      q("UPDATE tasks SET status='Cancelled', updated=CURRENT_TIMESTAMP WHERE id=?", [$t['id']]);
      audit('task_cancel', 'tasks', $t['id'], $t['title']); out(['ok' => true]);

    case 'delete': /* POST {id}: to the Recycle bin (restorable while the bin keeps it) */
      $t = tsk_row((int)($in['id'] ?? 0)); if (!tsk_can_manage($t)) fail('Only the person who gave this task or a manager can delete it', 403);
      $needs = $t['project_id'] ? [['projects', (int)$t['project_id'], 'the project']] : ($t['customer_id'] ? [['customers', (int)$t['customer_id'], 'the customer']] : ($t['lead_id'] ? [['leads', (int)$t['lead_id'], 'the lead']] : []));
      db()->exec('BEGIN IMMEDIATE');
      try {
        trash_put('Task', mb_substr($t['title'], 0, 120) . ($t['assigned_name'] ? ' · ' . $t['assigned_name'] : ''), [['tasks', 'id=?', [(int)$t['id']]]], $needs);
        q('DELETE FROM notifs WHERE task_id=?', [$t['id']]); q('DELETE FROM tasks WHERE id=?', [$t['id']]);
        audit('task_delete', 'tasks', $t['id'], $t['title']); db()->exec('COMMIT');
      } catch (Throwable $e) { try { db()->exec('ROLLBACK'); } catch (Throwable $x) { } throw $e; }
      out(['ok' => true]);
  }
  fail('Unknown action', 404);
}
