<?php
/* Audit log — who did what in the CRM, kept 20 days (owner, 2026-12-03: "update each and every change / action performed on this CRM
   by all users, visible only to manager and admin or selected users, activity by timestamp, keep records up to 7 days", 2026-12-26: "keep the history for 20 days"; improve the
   existing Admin › Audit log rather than add a second one).

   Opening a customer page or a lead is recorded too (alog_open, action 'view'; owner asked 2026-12-03).

   Recording. api.php calls alog_ctx() for every request and alog_begin() for every POST that passed the permission checks. When the
   request ends, alog_end() asks SQLite how many rows the request changed (total_changes()): a request that changed nothing writes
   nothing (lists, look-ups, previews), one that changed something gets a line — unless the module already wrote its own audit() line,
   which then only gets the field changes added. The record the call is about (the body's id, else customer_id / lead_id / project_id)
   is read before and after, so a line says which fields changed, old → new. The same call on the same record by the same person within
   5 minutes folds into one line (n = how many times). Never stored: ID numbers, bank account, passwords, tokens ("changed" only).
   Money values and ₹ amounts are hidden from viewers without Finance; incentive lines only reach people who manage incentives; email
   subjects and addresses only reach the admin (mailboxes are private).

   Seeing it. Admin; roles with View on 'auditlog' in Settings → User access (default: assistant manager); single people the admin
   ticks on the page (settings key alog_people). Business Associates never (ROLE_NEVER).

   Keeping. housekeeping() (hourly) deletes lines older than ALOG_DAYS (20) days, except the customer and lead history lines written by audit()
   that the customer / lead timelines read — those stay for the timelines but are no longer listed here. */

const ALOG_DAYS = 20;
const ALOG_FOLD_MIN = 5;
/* POSTs that only read, or only mark something as seen: never a line, even when they touch the database */
const ALOG_SKIP = ['user/nav_save', 'folder/star', 'folder/used', 'disc/seen', 'disc/thread', 'meta/ack', 'fees/feas_seen', 'service/today_seen', 'service/today_dismiss', 'survey/today_ok', 'mail/flag', 'mail/list', 'mail/get', 'mail/folders', 'wa/thread', 'wa/chats', 'auth/status', 'find/go', 'alog/list', 'alog/people'];
const ALOG_READ = '/^(list|get|find|go|timeline|thread|chats|seen|ack|candidates|summary|next|range|month|days|office|offices|milestone|for_customer|cust_find|customer_summary|restore_check|presence|presence_time|poll|notifs|unread|boot|feed|recent|overview|preview)$|_(list|get|history|moves|serials|prefill|info|fallback)$|^ac_(cost|expenses|margin|overview|pending|profit|received|track|tpl_get|tpls|materials)$/';
const ALOG_SKIPCOL = '/^(id|created|updated|updated_at|updated_by|seen_at|active_at|sess_ver|claimed_at|callback_sent|notify|edit_by)$/';
const ALOG_SECRET = '/(aadhaar|pan_no|bank_account|hash|passw|(^|_)pw$|token|secret|otp)/';
const ALOG_MONEY = '/(^|_)(cost|amount|paid|budget|due|total|spend|price|charge|profit|margin|salary|fee|rate|quote|bank_part|balance)(_|$)/';
const ALOG_WHO = '/^(assigned_to|owner_id|user_id|created_by|claimed_by|approved_by|paid_by|callback_by|made_by|engineer_id)$/';

function alog_ctx($m, $a) { $GLOBALS['ALOG'] = ['m' => substr((string)$m, 0, 40), 'a' => substr((string)$a, 0, 40)]; }

/* the people the admin ticked on the page (user ids) */
function alog_people_ids() {
  static $ids = null;
  if ($ids === null) { try { $ids = array_values(array_unique(array_filter(array_map('intval', (array)kv_get('alog_people', []))))); } catch (Throwable $e) { $ids = []; } }
  return $ids;
}
/* is the signed-in person one of them (never a Business Associate) */
function alog_picked() {
  $uid = (int)($_SESSION['uid'] ?? 0);
  return $uid > 0 && ($_SESSION['role'] ?? '') !== 'ba' && in_array($uid, alog_people_ids(), true);
}
function alog_can() { return is_admin() || can('auditlog'); }
/* me(): a ticked person gets the Audit log in their menu */
function alog_read_add($rd) { return is_array($rd) && alog_picked() && !in_array('auditlog', $rd, true) ? array_merge($rd, ['auditlog']) : $rd; }

/* the record a call is about: [table, id, direct] — direct = the call changes that row itself (its field changes are shown) */
function alog_target($m, $a, $in) {
  $T = ['leads' => 'leads', 'customers' => 'customers', 'projects' => 'projects', 'quotes' => 'quotes', 'payments' => 'payments', 'campaigns' => 'campaigns', 'ad_spend' => 'ad_spend', 'tasks' => 'tasks'];
  $id = (int)($in['id'] ?? 0);
  if ($id > 0) {
    if (isset($T[$m])) return [$T[$m], $id, 1];
    if ($m === 'calendar' && in_array($a, ['save', 'status', 'move', 'delete'], true)) return ($in['kind'] ?? '') === 'appt' ? ['leads', $id, 1] : ['events', $id, 1];
    if ($m === 'survey' && in_array($a, ['save', 'skip', 'postpone', 'delete'], true)) return ['surveys', $id, 1];
    if ($m === 'service' && in_array($a, ['save', 'status', 'delete', 'note'], true)) return ['tickets', $id, 1];
    if ($m === 'admin' && in_array($a, ['user_save', 'user_active', 'user_signout', 'user_delete'], true)) return ['users', $id, 1];
  }
  if (in_array($in['entity'] ?? '', ['leads', 'customers', 'projects'], true) && ($x = (int)($in['entity_id'] ?? 0)) > 0) return [$in['entity'], $x, 0]; /* notes */
  foreach (['customer_id' => 'customers', 'lead_id' => 'leads', 'project_id' => 'projects'] as $k => $t)
    if (($x = (int)($in[$k] ?? 0)) > 0) return [$t, $x, in_array($m, ['profile', 'plant', 'pipeline', 'kseb', 'bank'], true) ? 1 : 0];
  return null;
}
function alog_row($t, $id) { try { return row("SELECT * FROM $t WHERE id=?", [(int)$id]) ?: null; } catch (Throwable $e) { return null; } }
function alog_uname($id) {
  static $c = []; $id = (int)$id; if ($id <= 0) return '';
  return $c[$id] ??= (string)(row('SELECT name FROM users WHERE id=?', [$id])['name'] ?? ('#' . $id));
}
/* a record's name for the line: its own name / title / number, and whose it is */
function alog_name($t, $r) {
  if (!$r) return '';
  $n = '';
  foreach (['name', 'title', 'number', 'no'] as $k) if (is_string($r[$k] ?? null) && trim($r[$k]) !== '') { $n = trim($r[$k]); break; }
  if ($t === 'customers' || $t === 'leads' || $t === 'users') return mb_substr($n, 0, 120);
  $who = '';
  if (($cid = (int)($r['customer_id'] ?? 0)) > 0) $who = (string)(row('SELECT name FROM customers WHERE id=?', [$cid])['name'] ?? '');
  elseif (($lid = (int)($r['lead_id'] ?? 0)) > 0) $who = (string)(row('SELECT name FROM leads WHERE id=?', [$lid])['name'] ?? '');
  elseif (($pid = (int)($r['project_id'] ?? 0)) > 0) $who = (string)(row('SELECT c.name FROM projects p JOIN customers c ON c.id=p.customer_id WHERE p.id=?', [$pid])['name'] ?? '');
  if ($who !== '' && $who !== $n) $n = $n !== '' ? "$n · $who" : $who;
  return mb_substr($n, 0, 120);
}
/* which fields changed: [[field, old, new], …]; secrets and long texts as [field, null, null] ("changed") */
function alog_diff($b, $a) {
  $out = [];
  foreach ($a as $k => $v) {
    if (!array_key_exists($k, $b) || preg_match(ALOG_SKIPCOL, $k)) continue;
    $o = $b[$k];
    $jo = is_string($o) && $o !== '' && $o[0] === '{' ? json_decode($o, true) : null; $jv = is_string($v) && $v !== '' && $v[0] === '{' ? json_decode($v, true) : null;
    if ((is_array($jo) || (string)$o === '') && (is_array($jv) || (string)$v === '') && (is_array($jo) || is_array($jv))) { /* a JSON field (plant, settings): which keys changed */
      $jo = is_array($jo) ? $jo : []; $jv = is_array($jv) ? $jv : [];
      foreach (array_unique(array_merge(array_keys($jo), array_keys($jv))) as $s) {
        $x = $jo[$s] ?? ''; $y = $jv[$s] ?? '';
        if (is_array($x) || is_array($y)) { if ($x != $y) $out[] = ["$k.$s", null, null]; continue; }
        $x = is_bool($x) ? ($x ? '1' : '0') : (string)$x; $y = is_bool($y) ? ($y ? '1' : '0') : (string)$y;
        if ($x === $y) continue;
        $out[] = preg_match(ALOG_SECRET, (string)$s) || mb_strlen($x) > 160 || mb_strlen($y) > 160 ? ["$k.$s", null, null] : ["$k.$s", $x, $y];
      }
      if (count($out) >= 40) break;
      continue;
    }
    if ((string)$o === (string)$v || (is_numeric($o) && is_numeric($v) && (float)$o == (float)$v) || ((string)$o === '' && (string)$v === '0') || ((string)$o === '0' && (string)$v === '')) continue;
    if (preg_match(ALOG_SECRET, $k) || mb_strlen((string)$o) > 160 || mb_strlen((string)$v) > 160) $out[] = [$k, null, null];
    elseif (preg_match(ALOG_WHO, $k)) $out[] = [$k, alog_uname($o), alog_uname($v)];
    else $out[] = [$k, (string)$o, (string)$v];
    if (count($out) >= 40) break;
  }
  return $out;
}

/* a POST is starting: remember the database's change count and the record as it is now */
function alog_begin($m, $a) {
  if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || in_array("$m/$a", ALOG_SKIP, true) || preg_match(ALOG_READ, (string)$a)) return;
  try {
    $in = body(); $in = is_array($in) ? $in : [];
    $t = alog_target($m, $a, $in);
    $nm = '';
    if ($m !== 'mail') foreach (['name', 'title', 'file_name', 'filename'] as $k) if (is_string($in[$k] ?? null) && trim($in[$k]) !== '') { $nm = mb_substr(trim($in[$k]), 0, 120); break; }
    $GLOBALS['ALOG'] = ['m' => $GLOBALS['ALOG']['m'] ?? $m, 'a' => $GLOBALS['ALOG']['a'] ?? $a, 'on' => 1, 'first' => 0, 't' => $t, 'before' => $t ? alog_row($t[0], $t[1]) : null, 'name' => $nm,
      'tc' => (int)db()->query('SELECT total_changes()')->fetchColumn()];
    register_shutdown_function('alog_end');
  } catch (Throwable $e) { error_log('audit log begin: ' . $e->getMessage()); }
}
/* audit() wrote a line in this request: the recorder adds its field changes to it instead of a second line */
function alog_mark($id, $entity, $eid) {
  if (empty($GLOBALS['ALOG']['on']) || !empty($GLOBALS['ALOG']['first'])) return;
  $GLOBALS['ALOG']['first'] = (int)$id;
}
/* the request is over: one line if it changed anything */
function alog_end() {
  $c = $GLOBALS['ALOG'] ?? []; if (empty($c['on'])) return;
  $GLOBALS['ALOG']['on'] = 0;
  if ((int)http_response_code() >= 400 || empty($_SESSION['uid'])) return;
  try {
    if ((int)db()->query('SELECT total_changes()')->fetchColumn() <= (int)$c['tc']) return; /* nothing changed */
    $t = $c['t']; $b = $c['before']; $af = $t ? alog_row($t[0], $t[1]) : null;
    $chg = $b && $af ? alog_diff($b, $af) : [];
    $J = fn($v) => $v ? json_encode($v, JSON_UNESCAPED_UNICODE) : null;
    if (!empty($c['first'])) { if ($chg) q('UPDATE audit_log SET chg=? WHERE id=? AND chg IS NULL', [$J($chg), $c['first']]); return; }
    $m = (string)$c['m']; $a = (string)$c['a']; $act = $a;
    if ($t && $t[2] && $a === 'save') $act = $b ? ($af ? 'update' : 'delete') : 'create';
    $ent = $t ? $t[0] : $m; $eid = $t ? (int)$t[1] : 0;
    $detail = $t ? alog_name($t[0], $af ?: $b) : '';
    if ($detail === '') $detail = (string)$c['name'];
    $uid = (int)$_SESSION['uid'];
    /* the same call on the same record by the same person, their last line, within 5 minutes: fold */
    $prev = row("SELECT id, chg, action FROM audit_log WHERE id=(SELECT MAX(id) FROM audit_log WHERE uid=$uid) AND auto=1 AND m=? AND a=? AND entity=? AND COALESCE(entity_id,0)=$eid AND created >= datetime('now', '-" . ALOG_FOLD_MIN . " minutes')", [$m, $a, $ent]);
    if ($prev) {
      $mg = [];
      foreach (array_merge(json_decode((string)$prev['chg'], true) ?: [], $chg) as $x) { $f = $x[0]; $mg[$f] = isset($mg[$f]) ? [$f, $mg[$f][1], $x[2]] : $x; }
      $mg = array_values(array_filter($mg, fn($x) => $x[1] === null || $x[1] !== $x[2]));
      q('UPDATE audit_log SET n=COALESCE(n,1)+1, chg=?, detail=?, action=?, created=CURRENT_TIMESTAMP WHERE id=?', [$J($mg), $detail, $prev['action'] === 'create' ? 'create' : $act, $prev['id']]);
      return;
    }
    q('INSERT INTO audit_log(user,action,entity,entity_id,detail,uid,role,m,a,ip,chg,auto) VALUES(?,?,?,?,?,?,?,?,?,?,?,1)',
      [$_SESSION['username'] ?? '-', $act, $ent, $eid ?: null, $detail, $uid, (string)($_SESSION['role'] ?? ''), $m, $a, client_ip(), $J($chg)]);
  } catch (Throwable $e) { error_log('audit log: ' . $e->getMessage()); }
}

/* Someone opened a customer page or a lead (customers/get, leads/get with &open=1 — sent by the page when the person goes to it,
   not by its refreshes). Opening the same one again within 5 minutes, with nothing else done in between, folds (n). */
function alog_open($t, $id, $name) {
  $uid = (int)($_SESSION['uid'] ?? 0); $id = (int)$id; if ($uid <= 0 || $id <= 0) return;
  try {
    $prev = row("SELECT id FROM audit_log WHERE id=(SELECT MAX(id) FROM audit_log WHERE uid=$uid) AND action='view' AND entity=? AND entity_id=$id AND created >= datetime('now', '-" . ALOG_FOLD_MIN . " minutes')", [$t]);
    if ($prev) { q('UPDATE audit_log SET n=COALESCE(n,1)+1, created=CURRENT_TIMESTAMP WHERE id=?', [$prev['id']]); return; }
    q('INSERT INTO audit_log(user,action,entity,entity_id,detail,uid,role,m,a,ip,auto) VALUES(?,?,?,?,?,?,?,?,?,?,1)',
      [$_SESSION['username'] ?? '-', 'view', $t, $id, mb_substr($name, 0, 120), $uid, (string)($_SESSION['role'] ?? ''), $t, 'open', client_ip()]);
  } catch (Throwable $e) { error_log('audit log open: ' . $e->getMessage()); }
}

/* hourly (housekeeping): lines older than ALOG_DAYS go, the customer / lead history the timelines read stays */
function alog_purge() {
  q("DELETE FROM audit_log WHERE created < datetime('now', ?) AND NOT (COALESCE(auto,0)=0 AND entity IN ('customers','leads'))", ['-' . ALOG_DAYS . ' days']);
}

/* the last ALOG_DAYS days, today first (local dates) */
function alog_days() { $d = []; for ($i = 0; $i < ALOG_DAYS; $i++) $d[] = date('Y-m-d', strtotime("-$i day")); return $d; }

function handle_alog($a) {
  if (!alog_can()) fail('Not allowed for your role', 403);
  $in = body();
  switch ($a) {
    case 'list': /* GET ?day=YYYY-MM-DD (local) — that day's lines, newest first, and how many lines each kept day has */
      $days = alog_days(); $day = (string)($_GET['day'] ?? $days[0]);
      if (!in_array($day, $days, true)) fail('The audit log keeps the last ' . ALOG_DAYS . ' days only');
      $adm = is_admin(); $fin = can('finance'); $inc = $adm || can('incentive', true);
      /* the admin's "Show to team" switch for new leads (api/claims.php lead_share): only admins see that it was used, in the lines and the counts */
      $hide = $adm ? '' : " AND COALESCE(a.action,'')<>'lead_share' AND NOT (COALESCE(a.m,'')='meta' AND COALESCE(a.a,'')='share')";
      $cnt = []; foreach (rows("SELECT date(a.created, '+330 minutes') d, COUNT(*) n FROM audit_log a WHERE a.created >= datetime(?, '-330 minutes')$hide GROUP BY d", [end($days)]) as $r) $cnt[$r['d']] = (int)$r['n'];
      $rows = rows("SELECT a.id, a.created, COALESCE(a.uid, u2.id) uid, COALESCE(u.name, u2.name, a.user) name, COALESCE(NULLIF(a.role,''), u.role, u2.role, '') role, COALESCE(u.avatar, u2.avatar, '') avatar,
          a.user, a.action, a.entity, a.entity_id, a.detail, a.chg, a.m, a.a, a.ip, COALESCE(a.auto,0) auto, COALESCE(a.n,1) n
        FROM audit_log a LEFT JOIN users u ON u.id=a.uid LEFT JOIN users u2 ON a.uid IS NULL AND u2.username=a.user
        WHERE a.created >= datetime(?, '-330 minutes') AND a.created < datetime(?, '+1 day', '-330 minutes')$hide ORDER BY a.created DESC, a.id DESC LIMIT 5000", [$day, $day]);
      $out = [];
      foreach ($rows as $r) {
        if (!$inc && ($r['entity'] === 'commissions' || $r['m'] === 'comm')) continue; /* incentives: only the people who manage them */
        $r['chg'] = json_decode((string)$r['chg'], true) ?: [];
        if (!$fin) {
          foreach ($r['chg'] as &$x) if (preg_match(ALOG_MONEY, preg_replace('/^.*\./', '', (string)$x[0]))) { $x[1] = null; $x[2] = null; } /* plant.cost → cost */
          unset($x);
          $r['detail'] = trim(preg_replace('/\s*(·\s*)?₹\s?[\d,]+(\.\d+)?/u', '', (string)$r['detail']), " ·");
        }
        $r['role_name'] = ROLE_NAMES[$r['role']] ?? (string)$r['role'];
        if (!$adm && in_array($r['action'], ['login', 'login_failed'], true)) $r['detail'] = trim(preg_replace('/\bfrom [0-9a-fA-F:.]+/', '', (string)$r['detail']), ' ·'); /* addresses: admin only */
        if (!$adm) { $r['ip'] = ''; if ($r['m'] === 'mail' || str_starts_with((string)$r['action'], 'mail_')) $r['detail'] = ''; } /* mailboxes are private */
        $out[] = $r;
      }
      out(['day' => $day, 'days' => array_map(fn($d) => ['d' => $d, 'n' => $cnt[$d] ?? 0], $days), 'rows' => $out, 'more' => count($rows) >= 5000, 'admin' => $adm, 'fin' => $fin, 'keep' => ALOG_DAYS]);
    case 'people': /* GET (admin): who can see the log — by role, and the people ticked one by one */
      if (!is_admin()) fail('Only the admin chooses who can see the audit log', 403);
      $R = roles(); $ids = alog_people_ids();
      out(['users' => array_map(fn($u) => ['id' => (int)$u['id'], 'name' => $u['name'], 'role' => $u['role'], 'role_name' => ROLE_NAMES[$u['role']] ?? $u['role'], 'avatar' => (string)$u['avatar'],
          'by_role' => is_array($R[$u['role']][0] ?? null) && in_array('auditlog', $R[$u['role']][0], true) ? 1 : 0, 'picked' => in_array((int)$u['id'], $ids, true) ? 1 : 0],
        rows("SELECT id, name, role, COALESCE(avatar,'') avatar FROM users WHERE active=1 AND COALESCE(deleted,0)=0 AND role NOT IN ('admin','ba') ORDER BY name COLLATE NOCASE"))]);
    case 'people_save': /* POST {ids: [user id, …]} (admin) */
      if (!is_admin()) fail('Only the admin chooses who can see the audit log', 403);
      $want = array_values(array_unique(array_filter(array_map('intval', (array)($in['ids'] ?? [])))));
      $ok = $want ? rows('SELECT id, name FROM users WHERE active=1 AND COALESCE(deleted,0)=0 AND role NOT IN (\'admin\',\'ba\') AND id IN (' . implode(',', $want) . ') ORDER BY name COLLATE NOCASE') : [];
      kv_set('alog_people', array_map(fn($u) => (int)$u['id'], $ok));
      audit('alog_people', 'settings', null, $ok ? 'Also see the audit log: ' . implode(', ', array_column($ok, 'name')) : 'No one picked one by one');
      out(['ok' => true, 'ids' => array_map(fn($u) => (int)$u['id'], $ok)]);
  }
  fail('Unknown action', 404);
}
