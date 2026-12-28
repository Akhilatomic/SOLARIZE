<?php
/* Leave cover (owner, 2026-12-28 "One fixed person"): Settings › Attendance & leave › "Who covers when someone is on leave" (settings key
   leave_cover = a user id, 0 = off). While a person is on APPROVED FULL-DAY leave (a half day is not covered):
   - the work alerts they get (COVER_KINDS) also go to the cover, as "For <name> (on leave): …". The person keeps their own line for when they
     are back. A cover who may not open that part of the CRM, is on leave too or is switched off: the admins get it instead.
   - the cover may see and work on their claimed leads, tasks and site surveys. The owner of a lead does not change, so the sale stays theirs.
   - on the first day (from 9 in the morning, or when the leave is approved later) the cover gets one line with what they take over.
   It all ends by itself when the leave ends or is cancelled. */

const COVER_KINDS = ['callback' => 'leads', 'assign' => 'leads', 'quote_fu' => 'leads', 'mention' => 'customers', 'stage' => 'projects', 'stuck' => 'projects', 'exec' => 'projects', 'pay_due' => 'accounts', 'loan_fu' => 'loans',
  'assoc_fu' => 'associates', 'survey' => 'survey', 'svc_assign' => 'service', 'svc_due' => 'service', 'task_assign' => 'tasks', 'task_due' => 'tasks'];

function cover_user() { static $u = false; if ($u === false) { $id = (int)(settings()['leave_cover'] ?? 0); $u = $id ? row("SELECT id, name, role, can_claim FROM users WHERE id=? AND active=1 AND role<>'ba'", [$id]) : null; } return $u ?: null; }
/* everyone on approved full-day leave today: user id => last day of it */
function cover_away() { static $a = null; if ($a === null) { $a = []; $td = date('Y-m-d'); foreach (rows("SELECT user_id, MAX(to_date) t FROM leaves WHERE status='Approved' AND COALESCE(half,'')='' AND from_date<=? AND to_date>=? GROUP BY user_id", [$td, $td]) as $r) $a[(int)$r['user_id']] = $r['t']; } return $a; }
function cover_on() { return (int)(settings()['leave_cover'] ?? 0) > 0; }
/* whose work the signed-in person covers today: user ids */
function cover_ids() { static $c = null; if ($c !== null) return $c; $c = []; if (!uid() || !cover_on() || !($u = cover_user()) || (int)$u['id'] !== uid() || is_ba()) return $c;
  return $c = array_values(array_filter(array_keys(cover_away()), fn($id) => $id !== uid())); }
function cover_mine($owner) { return (int)$owner > 0 && in_array((int)$owner, cover_ids(), true); }
/* SQL: " OR <column> IN (…)" for the people covered, '' when nobody */
function cover_sql($col) { $c = cover_ids(); return $c ? " OR $col IN (" . implode(',', $c) . ')' : ''; }
/* the name of the one who covers for this person today, '' when they are here or nobody does */
function cover_name($id) { $u = cover_on() && isset(cover_away()[(int)$id]) ? cover_user() : null; return $u && (int)$u['id'] !== (int)$id && !isset(cover_away()[(int)$u['id']]) ? $u['name'] : ''; }

/* where a click on the cover's line goes (a lead opens its own window) */
function cover_go($kind, $ref) {
  $i = fn($k) => (int)($ref[$k] ?? 0); $c = $i('customer_id') ? '#/customers/' . $i('customer_id') : '';
  if (in_array($kind, ['callback', 'assign', 'quote_fu', 'mention'], true)) return $i('lead_id') ? '' : ($c ?: ($kind === 'quote_fu' ? '#/leads/quoted' : '#/leads'));
  return ['stage' => '#/projects' . ($i('ref_id') ? '/' . $i('ref_id') : ''), 'stuck' => '#/projects' . ($i('ref_id') ? '/' . $i('ref_id') : ''), 'exec' => $c, 'pay_due' => '#/accounts/pending', 'loan_fu' => '#/loans', 'assoc_fu' => '#/associates/' . $i('ref_id'),
    'survey' => '#/survey' . ($i('ref_id') ? '/' . $i('ref_id') : ''), 'svc_assign' => '#/service/' . ($i('service_id') ?: ''), 'svc_due' => '#/service/' . ($i('service_id') ?: ''), 'task_assign' => '#/tasks' . ($i('task_id') ? '/' . $i('task_id') : ''), 'task_due' => '#/tasks' . ($i('task_id') ? '/' . $i('task_id') : '')][$kind] ?? '';
}
function cover_put($to, $text, $go, $ref = []) {
  $id = fn($k) => (int)($ref[$k] ?? 0) ?: null;
  q('INSERT INTO notifs(user_id,kind,customer_id,lead_id,ref_id,text,go) VALUES(?,?,?,?,?,?,?)', [(int)$to, 'cover', $id('customer_id'), $id('lead_id'), $id('ref_id'), mb_substr($text, 0, 240), $go]);
}
/* called by notif_add (api/lib.php) for every alert: $to is told, and so is the cover */
function cover_copy($to, $kind, $text, $ref, $from) {
  if (!isset(COVER_KINDS[$kind]) || !cover_on() || !isset(cover_away()[$to])) return;
  $u = cover_user(); $ok = $u && (int)$u['id'] !== $to && !isset(cover_away()[(int)$u['id']]) && user_can_work($u, COVER_KINDS[$kind]);
  $name = row('SELECT name FROM users WHERE id=?', [$to])['name'] ?? 'Someone';
  foreach ($ok ? [(int)$u['id']] : ref_admins() as $c) {
    if ((int)$c === $to || (int)$c === (int)$from) continue; /* never the person themself, nor the one who caused it */
    if (row("SELECT 1 FROM notifs WHERE user_id=? AND kind=? AND text=? AND seen=0 AND created>=datetime('now','-10 minutes')", [$c, $kind, $text])) continue; /* the same alert came to them anyway */
    cover_put($c, "For $name (on leave): $text", cover_go($kind, $ref), $ref);
  }
}
/* the first day of a leave: what the cover takes over, once per leave */
function cover_start() {
  if ((int)date('G') < 9 || !cover_on()) return 0; $td = date('Y-m-d'); $n = 0;
  foreach (rows("SELECT l.id, l.user_id, l.to_date, u.name, u.role FROM leaves l JOIN users u ON u.id=l.user_id WHERE l.status='Approved' AND COALESCE(l.half,'')='' AND l.from_date<=? AND l.to_date>=? AND COALESCE(l.cover_told,0)=0 AND u.active=1", [$td, $td]) as $l) {
    if (!q('UPDATE leaves SET cover_told=1 WHERE id=? AND COALESCE(cover_told,0)=0', [$l['id']])->rowCount()) continue; $id = (int)$l['user_id'];
    $u = cover_user(); $to = $u && (int)$u['id'] !== $id && !isset(cover_away()[(int)$u['id']]) ? [(int)$u['id']] : array_diff(ref_admins(), [$id]);
    $L = (int)row("SELECT COUNT(*) n FROM leads WHERE assigned_to=? AND status NOT IN ('Won','Lost') AND COALESCE(customer_id,0)=0 AND COALESCE(assoc_id,0)=0", [$id])['n'];
    $T = (int)row("SELECT COUNT(*) n FROM tasks WHERE assigned_to=? AND status NOT IN ('Done','Cancelled')", [$id])['n']; $P = 0;
    foreach (rows("SELECT id, stage, customer_id FROM projects WHERE stage<>'Project completed'") as $p) if ((stage_person($p, $p['stage'])['id'] ?? 0) === $id) $P++;
    $w = array_filter([$L ? "$L lead" . ($L > 1 ? 's' : '') : '', $P ? "$P project" . ($P > 1 ? 's' : '') : '', $T ? "$T task" . ($T > 1 ? 's' : '') : '']);
    foreach ($to as $c) cover_put($c, $l['name'] . ' is on leave ' . ($l['to_date'] === $td ? 'today' : 'until ' . date('d M', strtotime($l['to_date']))) . '. You cover: ' . ($w ? implode(', ', $w) : 'nothing open now') . '.', $L ? '#/leads/of/' . $id : ($P ? '#/projects' : '#/tasks'));
    $n++;
  }
  return $n;
}
