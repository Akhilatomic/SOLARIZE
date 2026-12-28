<?php
// Team discussions on a customer or a lead: chat with @mentions, notifications and "end discussion".
// One open discussion per customer/lead at a time; ended discussions stay as history.
// Customers: anyone with 'customers' read. Leads: whoever can work the lead (owner / admin), plus anyone tagged in its discussions.
// A lead's discussions follow it when it is converted to a customer (and back when reverted).

/* Discussion types (owner's request, 2026-12-03): what a discussion is about, picked when it starts. Each has its own colour on the
   discussion, its History card, bell lines, toasts and alert titles (assets/app9.js DISC_TYPES and app.css .dt-*, the same keys in the
   same order: tests/disc_type.test.js checks). '' = General: discussions started before types existed. */
const DISC_TYPES = ['follow' => 'Follow up', 'subsidy' => 'Subsidy process', 'material' => 'Material status', 'docs' => 'Documentation', 'kseb' => 'KSEB / net meter', 'install' => 'Installation', 'payment' => 'Payment', 'service' => 'Service / complaint', 'general' => 'General'];
function disc_type_label($k) { return DISC_TYPES[(string)$k] ?? 'General'; }
function disc_type_in($v) { // a type sent by the browser: none = General, an unknown one is refused
  $v = strtolower(trim((string)$v)); if ($v === '') return 'general';
  if (!isset(DISC_TYPES[$v])) fail('Choose the type of discussion');
  return $v;
}
function disc_can_end($d, $t) { return (int)$d['created_by'] === uid() || is_admin() || can($t['kind'] === 'lead' ? 'leads' : 'customers', true); }

function disc_role_can($role, $module) {
  $r = roles()[$role] ?? null; if (!$r) return false;
  return $r[0] === '*' || in_array($module, $r[0]);
}
function disc_users($kind) { // who can be tagged
  $mod = $kind === 'lead' ? 'leads' : 'customers';
  return array_values(array_map(fn($u) => ['id' => $u['id'], 'name' => $u['name'], 'role' => $u['role'], 'avatar' => $u['avatar']], array_filter(rows('SELECT id,name,role,can_claim,avatar FROM users WHERE active=1 ORDER BY name'),
    fn($u) => disc_role_can($u['role'], $mod) || ($kind === 'lead' && (int)$u['can_claim'] === 1))));
}
function disc_notify($users, $kind, $disc, $t, $text) {
  $me = uid();
  foreach (array_unique(array_map('intval', $users)) as $u) if ($u && $u !== $me)
    notif_add($u, $kind, mb_substr($text, 0, 200), ['discussion_id' => $disc, 'customer_id' => $t['kind'] === 'customer' ? $t['id'] : 0, 'lead_id' => $t['kind'] === 'lead' ? $t['id'] : 0], $me);
}
function disc_participants($disc) { // who posted, who started it, and everyone tagged in it
  $ids = array_map('intval', array_column(rows('SELECT DISTINCT user_id FROM disc_msgs WHERE discussion_id=? AND user_id>0 UNION SELECT created_by FROM discussions WHERE id=?', [$disc, $disc]), 'user_id'));
  foreach (rows("SELECT mentions FROM disc_msgs WHERE discussion_id=? AND mentions<>'[]'", [$disc]) as $m) $ids = array_merge($ids, array_map('intval', json_decode($m['mentions'], true) ?: []));
  return array_values(array_unique($ids));
}
function disc_in_lead($lid) { // tagged or taking part in a discussion on this lead
  foreach (rows('SELECT id FROM discussions WHERE lead_id=?', [$lid]) as $d) if (in_array(uid(), disc_participants($d['id']))) return true;
  return false;
}
// resolve + authorise the subject of a request: ['kind','id','name','col']
function disc_target($src) {
  if (!empty($src['lead_id'])) {
    need('leads');
    $l = row('SELECT id,name,phone,assigned_to FROM leads WHERE id=?', [(int)$src['lead_id']]); if (!$l) fail('Lead not found', 404);
    if (!lead_can_write($l) && !disc_in_lead($l['id'])) fail('Claim this lead to discuss it', 403);
    return ['kind' => 'lead', 'id' => (int)$l['id'], 'name' => $l['name'], 'col' => 'lead_id'];
  }
  need('customers');
  $c = row('SELECT id,name FROM customers WHERE id=?', [(int)($src['customer_id'] ?? 0)]); if (!$c) fail('Customer not found', 404);
  return ['kind' => 'customer', 'id' => (int)$c['id'], 'name' => $c['name'], 'col' => 'customer_id'];
}

/* Unattended team discussions (owner's rule, 2026-11-17): an open discussion with messages a taking-part person has not read yet is
   an unattended one for them. While office is open (Settings > attendance: start to end, not on a weekly off or a holiday) they get
   a reminder - bell, desktop and app alert, kind 'remind' - every rule('disc_remind_min') minutes (60), counted from their oldest
   unread message and from their last reminder, until they open the discussion or it ends. Nothing after office end time; what
   is still waiting is reminded about again when office opens. The earlier reminder is marked read, so the bell holds one per discussion. */
function disc_since($created) { $t = strtotime((string)$created . ' UTC'); return $t ?: 0; }
function disc_wait_txt($sec) { $m = (int)floor(max(0, $sec) / 60); return $m >= 60 ? floor($m / 60) . ' h ' . str_pad((string)($m % 60), 2, '0', STR_PAD_LEFT) . ' m' : $m . ' min'; }
function disc_reminders($force = false) {
  $cfg = hr_cfg(); [$d, $t] = hr_now();
  if ($t < ($cfg['start'] ?: '09:00') || $t >= ($cfg['end'] ?: '18:00')) return 0;
  if (in_array((int)date('w'), array_map('intval', (array)$cfg['week_off']), true) || isset(hr_hol($cfg)[$d])) return 0;
  $last = (int)(row("SELECT v FROM settings WHERE k='disc_rem_last'")['v'] ?? 0);
  if (!$force && time() - $last < 60) return 0; /* looked at once a minute at most, whoever asks */
  kv_set('disc_rem_last', time());
  $now = time(); $every = rule('disc_remind_min') * 60; $sent = 0;
  $active = array_column(rows('SELECT id FROM users WHERE active=1'), 'id', 'id');
  foreach (rows("SELECT d.id, d.customer_id, d.lead_id, COALESCE(c.name, l.name) subject FROM discussions d LEFT JOIN customers c ON c.id=d.customer_id LEFT JOIN leads l ON l.id=d.lead_id WHERE d.status='Open'") as $dz) {
    foreach (disc_participants($dz['id']) as $u) { $u = (int)$u; if (!$u || !isset($active[$u])) continue;
      $un = row("SELECT COUNT(*) n, MIN(created) first, MAX(id) mid FROM disc_msgs WHERE discussion_id=? AND user_id<>? AND kind='msg' AND id > COALESCE((SELECT last_id FROM disc_reads WHERE user_id=? AND discussion_id=?), 0)", [$dz['id'], $u, $u, $dz['id']]);
      if (!$un || (int)$un['n'] < 1) continue;
      $prev = row("SELECT MAX(created) c FROM notifs WHERE user_id=? AND discussion_id=? AND kind='remind'", [$u, $dz['id']]);
      $due = max(disc_since($un['first']), $prev && $prev['c'] ? disc_since($prev['c']) : 0) + $every;
      if ($now < $due) continue;
      $lm = row('SELECT m.user_id, u.name FROM disc_msgs m LEFT JOIN users u ON u.id=m.user_id WHERE m.id=?', [(int)$un['mid']]);
      $text = 'Unattended discussion on ' . ($dz['lead_id'] ? 'lead ' : '') . $dz['subject'] . ': ' . (int)$un['n'] . ' unread message' . ((int)$un['n'] === 1 ? '' : 's') . ', waiting ' . disc_wait_txt($now - disc_since($un['first'])) . ($lm && $lm['name'] ? ' (last from ' . $lm['name'] . ')' : '');
      q("UPDATE notifs SET seen=1 WHERE user_id=? AND discussion_id=? AND kind='remind' AND seen=0", [$u, $dz['id']]);
      notif_add($u, 'remind', mb_substr($text, 0, 200), ['discussion_id' => $dz['id'], 'customer_id' => $dz['customer_id'], 'lead_id' => $dz['lead_id']], $lm ? (int)$lm['user_id'] : null);
      $sent++;
    }
  }
  return $sent;
}

/* Owner's rule (2026-12-23): a discussion nobody has written in for rule('disc_end_hours') hours (48) ends by itself. The clock starts
   again with every message. It is kept in the History like any other ended one (closed_by stays empty = automatic); the next message
   starts a new discussion. Only people who still had unread messages in it get a bell line. Runs with the bell poll, the lists'
   summary and the hourly housekeeping. */
function disc_autoend() {
  $h = rule('disc_end_hours'); $n = 0; $cut = gmdate('Y-m-d H:i:s', time() - $h * 3600);
  $idle = "status='Open' AND COALESCE((SELECT MAX(created) FROM disc_msgs WHERE discussion_id=discussions.id AND kind='msg'), created) <= ?";
  $note = 'No new message for ' . $h . ' hour' . ($h === 1 ? '' : 's');
  foreach (rows("SELECT id, customer_id, lead_id FROM discussions WHERE $idle LIMIT 200", [$cut]) as $d) {
    if (!q("UPDATE discussions SET status='Closed', closed_by=NULL, closed_at=CURRENT_TIMESTAMP, outcome=?, updated=CURRENT_TIMESTAMP WHERE id=? AND $idle", [$note, $d['id'], $cut])->rowCount()) continue; /* another run got it, or somebody just wrote */
    q("INSERT INTO disc_msgs(discussion_id,user_id,body,kind) VALUES(?,0,?, 'end')", [$d['id'], $note]);
    $lead = !empty($d['lead_id']); $ref = ['discussion_id' => $d['id'], 'customer_id' => $d['customer_id'], 'lead_id' => $d['lead_id']];
    $name = (string)(row('SELECT name FROM ' . ($lead ? 'leads' : 'customers') . ' WHERE id=?', [$lead ? $d['lead_id'] : $d['customer_id']])['name'] ?? '');
    q("UPDATE notifs SET seen=1 WHERE discussion_id=? AND kind='remind' AND seen=0", [$d['id']]);
    foreach (disc_participants($d['id']) as $u) {
      $un = (int)row("SELECT COUNT(*) n FROM disc_msgs WHERE discussion_id=? AND user_id<>? AND kind='msg' AND id > COALESCE((SELECT last_id FROM disc_reads WHERE user_id=? AND discussion_id=?), 0)", [$d['id'], $u, $u, $d['id']])['n'];
      if ($un) notif_add($u, 'end', mb_substr('Discussion on ' . ($lead ? 'lead ' : '') . $name . ' ended automatically: ' . $note . ' (' . $un . ' unread)', 0, 200), $ref);
    }
    $was = $GLOBALS['ALOG_SYS'] ?? null; $GLOBALS['ALOG_SYS'] = 1; /* the System's line in the Audit log, not the person whose request ran it */
    try { audit('disc_end', $lead ? 'leads' : 'customers', $lead ? $d['lead_id'] : $d['customer_id'], 'Automatic: ' . $note); } finally { if ($was === null) unset($GLOBALS['ALOG_SYS']); else $GLOBALS['ALOG_SYS'] = $was; }
    $n++;
  }
  return $n;
}

function handle_disc($a) {
  $in = body(); $uid = uid();
  switch ($a) {
    case 'summary': // open discussions for the customers and leads lists
      try { disc_autoend(); } catch (Throwable $e) { error_log('discussions auto end: ' . $e->getMessage()); }
      $sel = "SELECT d.customer_id, d.lead_id, d.id, d.topic, d.type, d.created_by, d.created, (SELECT name FROM users WHERE id=d.created_by) created_name, COUNT(m.id) msgs, MAX(m.created) last_at,
          SUM(CASE WHEN m.id > COALESCE((SELECT last_id FROM disc_reads r WHERE r.user_id=? AND r.discussion_id=d.id), 0) AND m.user_id<>? THEN 1 ELSE 0 END) unread";
      $cust = can('customers') ? rows("$sel, (SELECT name FROM customers WHERE id=d.customer_id) subject FROM discussions d LEFT JOIN disc_msgs m ON m.discussion_id=d.id WHERE d.status='Open' AND d.customer_id IS NOT NULL" . (is_ba() ? ' AND d.customer_id IN (SELECT id FROM customers c WHERE ' . cust_scope('c') . ')' : '') . " GROUP BY d.id", [$uid, $uid]) : [];
      $leads = [];
      if (can('leads')) foreach (rows("$sel, l.name subject, l.assigned_to FROM discussions d JOIN leads l ON l.id=d.lead_id LEFT JOIN disc_msgs m ON m.discussion_id=d.id WHERE d.status='Open' GROUP BY d.id", [$uid, $uid]) as $r)
        if (lead_can_write($r) || in_array($uid, disc_participants($r['id']))) { unset($r['assigned_to']); $leads[] = $r; }
      out(['customers' => $cust, 'leads' => $leads]);

    case 'thread':
      $t = disc_target($_GET);
      $ds = rows("SELECT d.*, a.name created_name, b.name closed_name FROM discussions d LEFT JOIN users a ON a.id=d.created_by LEFT JOIN users b ON b.id=d.closed_by WHERE d.{$t['col']}=? ORDER BY d.status='Open' DESC, d.id DESC LIMIT 20", [$t['id']]);
      foreach ($ds as &$d) {
        $d['msgs'] = rows('SELECT m.id,m.user_id,m.body,m.mentions,m.kind,m.created,u.name user_name,u.avatar user_av FROM disc_msgs m LEFT JOIN users u ON u.id=m.user_id WHERE m.discussion_id=? ORDER BY m.id', [$d['id']]);
        foreach ($d['msgs'] as &$m) $m['mentions'] = json_decode($m['mentions'] ?: '[]', true) ?: [];
        unset($m);
        $last = $d['msgs'] ? end($d['msgs'])['id'] : 0;
        if ($last) q('INSERT INTO disc_reads(user_id,discussion_id,last_id) VALUES(?,?,?) ON CONFLICT(user_id,discussion_id) DO UPDATE SET last_id=excluded.last_id', [$uid, $d['id'], $last]);
        $d['can_end'] = $d['status'] === 'Open' && disc_can_end($d, $t) ? 1 : 0;
      }
      unset($d);
      q("UPDATE notifs SET seen=1 WHERE user_id=? AND {$t['col']}=? AND seen=0", [$uid, $t['id']]);
      out(['subject' => ['kind' => $t['kind'], 'id' => $t['id'], 'name' => $t['name']], 'customer' => ['id' => $t['id'], 'name' => $t['name']], 'discussions' => $ds, 'users' => disc_users($t['kind']), 'me' => $uid]);

    case 'post':
      $t = disc_target($in);
      $text = trim((string)($in['body'] ?? '')); if ($text === '') fail('Write a message'); $text = mb_substr($text, 0, 2000);
      $ok = array_column(disc_users($t['kind']), 'name', 'id');
      $mentions = array_values(array_unique(array_filter(array_map('intval', (array)($in['mentions'] ?? [])), fn($x) => isset($ok[$x]))));
      $d = row("SELECT * FROM discussions WHERE {$t['col']}=? AND status='Open' ORDER BY id DESC LIMIT 1", [$t['id']]);
      if (!$d) { $topic = mb_substr(trim((string)($in['topic'] ?? '')), 0, 120); $type = disc_type_in($in['type'] ?? ''); /* a reply never changes it: see 'retype' */
        q("INSERT INTO discussions({$t['col']},topic,type,created_by) VALUES(?,?,?,?)", [$t['id'], $topic, $type, $uid]); $d = row('SELECT * FROM discussions WHERE id=?', [(int)db()->lastInsertId()]);
        audit('disc_start', $t['kind'] === 'lead' ? 'leads' : 'customers', $t['id'], disc_type_label($type) . ($topic !== '' ? ' · ' . $topic : '')); }
      q('INSERT INTO disc_msgs(discussion_id,user_id,body,mentions) VALUES(?,?,?,?)', [$d['id'], $uid, $text, json_encode($mentions)]);
      $mid = (int)db()->lastInsertId(); q('UPDATE discussions SET updated=CURRENT_TIMESTAMP WHERE id=?', [$d['id']]);
      q('INSERT INTO disc_reads(user_id,discussion_id,last_id) VALUES(?,?,?) ON CONFLICT(user_id,discussion_id) DO UPDATE SET last_id=excluded.last_id', [$uid, $d['id'], $mid]);
      $who = $_SESSION['name'] ?? 'Someone'; $what = ($t['kind'] === 'lead' ? 'lead ' : '') . $t['name'];
      disc_notify($mentions, 'mention', $d['id'], $t, "$who tagged you on $what: $text");
      disc_notify(array_diff(disc_participants($d['id']), $mentions), 'reply', $d['id'], $t, "$who on $what: $text");
      out(['ok' => true, 'id' => $mid, 'discussion_id' => (int)$d['id']]);

    case 'end':
      $d = row('SELECT * FROM discussions WHERE id=?', [(int)($in['id'] ?? 0)]); if (!$d) fail('Not found', 404);
      $t = disc_target(['customer_id' => $d['customer_id'], 'lead_id' => $d['lead_id']]);
      if ($d['status'] !== 'Open') fail('This discussion has already ended');
      if (!disc_can_end($d, $t)) fail('Only the person who started it or an admin can end this discussion', 403);
      $note = mb_substr(trim((string)($in['note'] ?? '')), 0, 500);
      q("UPDATE discussions SET status='Closed', closed_by=?, closed_at=CURRENT_TIMESTAMP, outcome=?, updated=CURRENT_TIMESTAMP WHERE id=?", [$uid, $note, $d['id']]);
      q("INSERT INTO disc_msgs(discussion_id,user_id,body,kind) VALUES(?,?,?, 'end')", [$d['id'], $uid, $note]);
      $who = $_SESSION['name'] ?? 'Someone';
      disc_notify(disc_participants($d['id']), 'end', $d['id'], $t, "$who ended the discussion on " . ($t['kind'] === 'lead' ? 'lead ' : '') . $t['name'] . ($note ? ": $note" : ''));
      audit('disc_end', $t['kind'] === 'lead' ? 'leads' : 'customers', $t['id'], $note); out(['ok' => true]);

    case 'retype': // change what an open discussion is about: whoever may end it (the starter, an admin, anyone who can edit customers / leads)
      $d = row('SELECT * FROM discussions WHERE id=?', [(int)($in['id'] ?? 0)]); if (!$d) fail('Not found', 404);
      $t = disc_target(['customer_id' => $d['customer_id'], 'lead_id' => $d['lead_id']]);
      if ($d['status'] !== 'Open') fail('This discussion has already ended');
      if (!disc_can_end($d, $t)) fail('Only the person who started it or an admin can change its type', 403);
      $type = disc_type_in($in['type'] ?? '');
      q('UPDATE discussions SET type=?, updated=CURRENT_TIMESTAMP WHERE id=?', [$type, $d['id']]);
      audit('disc_type', $t['kind'] === 'lead' ? 'leads' : 'customers', $t['id'], disc_type_label($d['type']) . ' → ' . disc_type_label($type)); out(['ok' => true, 'type' => $type]);

    case 'notifs': // my unseen notifications (bell)
      try { callback_alerts(); } catch (Throwable $e) { }
      try { cover_start(); } catch (Throwable $e) { error_log('leave cover: ' . $e->getMessage()); }
      try { loan_alerts(); } catch (Throwable $e) { error_log('loan follow-up: ' . $e->getMessage()); }
      try { pay_due_alerts(); } catch (Throwable $e) { error_log('payments to collect: ' . $e->getMessage()); } /* once a day (api/pay_due.php) */
      try { quote_follow_alerts(); } catch (Throwable $e) { error_log('quotation follow-up: ' . $e->getMessage()); } /* once a day (api/quote_follow.php) */
      try { stuck_alerts(); } catch (Throwable $e) { error_log('stuck projects: ' . $e->getMessage()); } /* once a day (api/stage_people.php) */
      try { assoc_alerts(); } catch (Throwable $e) { error_log('associate alerts: ' . $e->getMessage()); } /* Business Associates: the follow-up day (api/associates.php) */
      try { svc_alerts(); } catch (Throwable $e) { error_log('service alerts: ' . $e->getMessage()); } /* overdue tickets every poll; the AMC part at most every 10 minutes */
      try { sv_alerts(); } catch (Throwable $e) { error_log('survey alerts: ' . $e->getMessage()); } /* site surveys: the day before, the morning, the evening (api/survey.php) */
      try { tasks_alerts(); } catch (Throwable $e) { error_log('task alerts: ' . $e->getMessage()); } /* staff tasks due now (api/tasks.php), once each */
      try { disc_autoend(); } catch (Throwable $e) { error_log('discussions auto end: ' . $e->getMessage()); } /* quiet for 48 hours: ended, before anyone is reminded about it */
      try { disc_reminders(); } catch (Throwable $e) { error_log('discussion reminders: ' . $e->getMessage()); } /* hourly reminders about unread discussions while office is open */
      $r = rows('SELECT n.*, COALESCE(c.name, l.name) customer_name, u.name from_name, u.avatar from_av, qq.number quote_no, tk.no ticket_no, tsk.title task_title, dd.type disc_type FROM notifs n LEFT JOIN customers c ON c.id=n.customer_id LEFT JOIN leads l ON l.id=n.lead_id LEFT JOIN quotes qq ON qq.id=n.quote_id LEFT JOIN tickets tk ON tk.id=n.service_id LEFT JOIN tasks tsk ON tsk.id=n.task_id LEFT JOIN discussions dd ON dd.id=n.discussion_id LEFT JOIN users u ON u.id=n.from_id WHERE n.user_id=? AND n.seen=0 ORDER BY n.id DESC LIMIT 30', [$uid]);
      out(['rows' => $r, 'count' => (int)row('SELECT COUNT(*) c FROM notifs WHERE user_id=? AND seen=0', [$uid])['c']]);

    case 'seen':
      if (!empty($in['all'])) q('UPDATE notifs SET seen=1 WHERE user_id=? AND seen=0', [$uid]);
      else q('UPDATE notifs SET seen=1 WHERE user_id=? AND id=?', [$uid, (int)($in['id'] ?? 0)]);
      out(['ok' => true]);
  }
  fail('Unknown action', 404);
}
