<?php
/* Payments still to collect (owner, 2026-12-28 "Yes, build it"). What a customer owes is worked out in one place only: acc_pending_rows
   (api/accounts.php), the list of Accounts › Pending payments; the bank's part of a loan is never asked from the customer.
   - pay_owes(): completing a project with money still to come: the page asks first (pipeline/move ask_due). Someone who may not see money is
     told that there is a balance, never how much.
   - pay_due_alerts(): once a day from 9 in the morning. The material is delivered (or the electrical work done), the customer still owes, and for
     Settings › Rules pay_days days nothing was paid, no reminder was sent and no alert went out: one bell line per person however many customers.
     It goes to the person carrying out the project, else the customer's owner, when they may open Accounts; else to everyone who may edit
     Accounts; else to the admins. 0 days = off. */

function pay_sees() { return can('finance') || can('accounts'); }
/* null = nothing to collect, else {due, cust, bank} in rupees, or {hidden: 1} */
function pay_owes($pid) {
  $r = acc_pending_rows(true, 0, false, 'p.id=' . (int)$pid)[0] ?? null; if (!$r) return null;
  return pay_sees() ? ['due' => $r['due'], 'cust' => $r['cust_due'] > 1 ? $r['cust_due'] : 0, 'bank' => max(0, round($r['due'] - $r['cust_due'], 2))] : ['hidden' => 1];
}
/* who collects: user ids */
function pay_people($cid) {
  $c = row('SELECT exec_id, owner_id FROM customers WHERE id=?', [(int)$cid]);
  foreach ([$c['exec_id'] ?? 0, $c['owner_id'] ?? 0] as $id) if ($u = stage_ok_user($id)) if (disc_role_can($u['role'], 'accounts')) return [(int)$u['id']];
  static $acc = null;
  if ($acc === null) $acc = array_map(fn($u) => (int)$u['id'], array_values(array_filter(rows("SELECT id, role, can_claim FROM users WHERE active=1 AND role NOT IN ('admin','ba')"), fn($u) => user_can_work($u, 'accounts'))));
  return $acc ?: ref_admins();
}
/* the projects to collect for today, each with 'quiet' = days since the last payment, reminder, alert or the delivery */
function pay_due_rows($days) {
  $after = implode(',', array_map(fn($s) => db()->quote($s), array_slice(pipe_labels(), pipe_idx('Material delivery') + 1)));
  $x = []; foreach (rows("SELECT p.id, p.stage, p.pending, COALESCE(p.pay_sent,'') pay_sent, COALESCE((SELECT MIN(s.created) FROM project_steps s WHERE s.project_id=p.id AND s.stage IN ($after)), p.created) since FROM projects p WHERE p.stage IN ($after)") as $p) $x[(int)$p['id']] = $p;
  $day = fn($utc) => $utc ? date('Y-m-d', strtotime($utc . ' UTC')) : ''; $o = [];
  foreach (acc_pending_rows(false, 0, true, '1=1') as $r) {
    $p = $x[$r['id']] ?? null; if (!$p || $r['cust_due'] <= 1 || !subsidy_ready($p)) continue;
    $last = max($day($p['since']), substr((string)$r['last_pay'], 0, 10), $day($r['last_remind']['at'] ?? ''), $p['pay_sent']);
    $q = (int)round((strtotime(date('Y-m-d') . ' 12:00') - strtotime($last . ' 12:00')) / 86400);
    if ($q >= $days) $o[] = ['quiet' => $q] + $r;
  }
  return $o;
}
function pay_due_alerts() {
  $days = rule('pay_days'); if ((int)date('G') < 9 || !$days || !mod_on('accounts')) return 0; $td = date('Y-m-d');
  if (!q("INSERT INTO settings(k,v) VALUES('pay_day',?) ON CONFLICT(k) DO UPDATE SET v=excluded.v WHERE v<>excluded.v", [json_encode($td)])->rowCount()) return 0; /* done today */
  $by = [];
  foreach (pay_due_rows($days) as $r) { q('UPDATE projects SET pay_sent=? WHERE id=?', [$td, $r['id']]); foreach (pay_people($r['customer_id']) as $u) $by[$u][] = $r; }
  foreach ($by as $u => $L) {
    usort($L, fn($a, $b) => $b['cust_due'] <=> $a['cust_due']); $n = count($L); $rs = fn($v) => acc_inr(round($v)); $nm = fn($r) => $r['customer'] ?: $r['title'];
    q("UPDATE notifs SET seen=1 WHERE kind='pay_due' AND user_id=? AND seen=0", [$u]); /* the new line replaces an unread older one */
    if ($n === 1) notif_add($u, 'pay_due', mb_substr($nm($L[0]) . ' still owes ' . $rs($L[0]['cust_due']) . '. ' . ($L[0]['last_pay'] ? 'Last payment ' . date('d M Y', strtotime($L[0]['last_pay'])) : 'No payment yet') . '.', 0, 200), ['customer_id' => (int)$L[0]['customer_id'], 'ref_id' => (int)$L[0]['id']]);
    else notif_add($u, 'pay_due', mb_substr("$n customers still owe " . $rs(array_sum(array_column($L, 'cust_due'))) . ': ' . implode(', ', array_map(fn($r) => $nm($r) . ' (' . $rs($r['cust_due']) . ')', array_slice($L, 0, 3))) . ($n > 3 ? ' and ' . ($n - 3) . ' more' : ''), 0, 200));
  }
  return count($by);
}
