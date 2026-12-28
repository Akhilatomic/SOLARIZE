<?php
/* Who is told when a project reaches a stage, and when it is stuck there (owner, 2026-12-28).
   Settings › Projects › "Who is told at each stage": the admin picks a person per pipeline stage (settings key stage_people, {stage key: user id}).
   A stage with nobody picked goes to the person carrying out the project (customers.exec_id), else the customer's owner, else every admin.
   - stage_tell(): a project came to a stage (pipeline/move) → one bell line; an unread older line about the same project is marked read first.
   - stuck_alerts(): once a day from 9 in the morning, projects longer in one stage than Settings › Rules "slow" days, one line per person however
     many they are; the same project again only after as many days more. */

function stage_map() { $m = kv_get('stage_people', []); $o = []; foreach (PIPE as $s) if ((int)($m[$s[0]] ?? 0)) $o[$s[0]] = (int)$m[$s[0]]; return $o; }
function stage_ok_user($uid) { static $c = []; $uid = (int)$uid; if (!$uid) return null;
  if (!array_key_exists($uid, $c)) { $u = row("SELECT id, name, role, can_claim FROM users WHERE id=? AND active=1 AND role<>'ba'", [$uid]); $c[$uid] = $u && user_can_work($u, 'projects') ? $u : null; } return $c[$uid]; }
/* the one person for a project at a stage: ['id', 'name', 'picked'] or null (then it is for the admins). $p has customer_id */
function stage_person($p, $label) {
  $i = pipe_idx($label); if ($i < 0) return null;
  if ($u = stage_ok_user(stage_map()[PIPE[$i][0]] ?? 0)) return ['id' => (int)$u['id'], 'name' => $u['name'], 'picked' => 1];
  $c = row('SELECT exec_id, owner_id FROM customers WHERE id=?', [(int)($p['customer_id'] ?? 0)]);
  foreach ([$c['exec_id'] ?? 0, $c['owner_id'] ?? 0] as $id) if ($u = stage_ok_user($id)) return ['id' => (int)$u['id'], 'name' => $u['name'], 'picked' => 0];
  return null;
}
function stage_alert_done($pid) { q("UPDATE notifs SET seen=1 WHERE kind IN ('stage','stuck') AND ref_id=? AND seen=0", [(int)$pid]); }
/* $only = tell only a person picked for this stage (a project just started: the others know). Returns the name told, '' when nobody but me */
function stage_tell($pid, $only = false) {
  $p = row('SELECT p.*, c.name customer FROM projects p LEFT JOIN customers c ON c.id=p.customer_id WHERE p.id=?', [(int)$pid]); if (!$p) return '';
  stage_alert_done($pid);
  $w = stage_person($p, $p['stage']); if ($only && empty($w['picked'])) return '';
  if ($p['stage'] === 'Project completed' && empty($w['picked'])) return ''; /* nothing left to do */
  $t = ($p['customer'] ?: $p['title']) . ' is now at “' . $p['stage'] . '”'; $ref = ['customer_id' => (int)$p['customer_id'], 'ref_id' => (int)$pid];
  if (!$w) { foreach (ref_admins() as $u) notif_from_me($u, 'stage', $t, $ref); return ''; }
  notif_from_me($w['id'], 'stage', $t, $ref); return $w['id'] === uid() ? '' : $w['name'] . (($cv = cover_name($w['id'])) !== '' ? " (on leave, $cv covers)" : '');
}
function stuck_alerts() {
  if ((int)date('G') < 9) return 0; $td = date('Y-m-d');
  if (!q("INSERT INTO settings(k,v) VALUES('stuck_day',?) ON CONFLICT(k) DO UPDATE SET v=excluded.v WHERE v<>excluded.v", [json_encode($td)])->rowCount()) return 0; /* done today */
  $slow = rule('slow_days'); $by = [];
  foreach (rows("SELECT p.id, p.stage, p.customer_id, p.title, p.stuck_sent, c.name customer, COALESCE(" . STAGE_SINCE . ", p.created) since FROM projects p LEFT JOIN customers c ON c.id=p.customer_id WHERE p.stage<>'Project completed'") as $p) {
    $d = (int)floor((time() - strtotime($p['since'] . ' UTC')) / 86400); if ($d <= $slow) continue;
    $key = $p['stage'] . '|' . $p['since'] . '|' . (int)floor($d / $slow); if ($key === (string)$p['stuck_sent']) continue;
    q('UPDATE projects SET stuck_sent=? WHERE id=?', [$key, $p['id']]);
    $w = stage_person($p, $p['stage']); foreach ($w ? [$w['id']] : ref_admins() as $u) $by[$u][] = ['d' => $d] + $p;
  }
  foreach ($by as $u => $L) {
    usort($L, fn($a, $b) => $b['d'] <=> $a['d']); $n = count($L); $nm = fn($p) => $p['customer'] ?: $p['title'];
    if ($n === 1) notif_add($u, 'stuck', mb_substr($nm($L[0]) . ' has been at “' . $L[0]['stage'] . '” for ' . $L[0]['d'] . ' days', 0, 200), ['customer_id' => (int)$L[0]['customer_id'], 'ref_id' => (int)$L[0]['id']]);
    else notif_add($u, 'stuck', mb_substr("$n projects need you: " . implode(', ', array_map(fn($p) => $nm($p) . ' (' . $p['d'] . ' days)', array_slice($L, 0, 3))) . ($n > 3 ? ' and ' . ($n - 3) . ' more' : ''), 0, 200));
  }
  return count($by);
}
