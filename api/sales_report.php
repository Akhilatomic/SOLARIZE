<?php
/* Lost reasons and sales by person (owner, 2026-12-28 "Lost reasons and sales"). Page #/salesrep, area 'salesrep': the admin's until ticked for a
   role in Settings › User access, never a Business Associate's.
   - Why a lead was lost: leads.lost_why (one of Settings › Leads "Reasons a lead is lost"), lost_note (own words), lost_on (the day), lost_by.
     A lead the CRM marked Lost itself because nobody attended to it has LOST_AUTO. Reopening clears them. Older ones have no reason ('').
   - GET salesrep/report&from=&to= (Y-m-d; both or none = all time). Per person:
     leads = leads that came in the period and are theirs now, won = how many of these leads are customers by now, quotes = quotations they made
     (by its date), sales = customers of theirs added in the period (kw, and value = price of their projects, only for who may see money),
     lost = leads of theirs marked lost in the period. Business Associate sign-ups are not leads for this. */

const LOST_AUTO = 'Nobody attended in time';

function lost_reason_in($v) { $v = trim(is_scalar($v) ? (string)$v : ''); return in_array($v, (array)settings()['lost_reasons'], true) ? $v : ''; }
/* a lead was just marked lost */
function lead_lost_set($id, $why, $note, $by) { q('UPDATE leads SET lost_why=?, lost_note=?, lost_on=?, lost_by=? WHERE id=?', [$why, mb_substr(trim((string)$note), 0, 300), date('Y-m-d'), (string)$by, (int)$id]); }
function lead_lost_clear($id) { q("UPDATE leads SET lost_why='', lost_note='', lost_on='', lost_by='' WHERE id=?", [(int)$id]); }

function handle_salesrep($a) {
  need('salesrep'); if (is_ba()) fail('Not allowed for your role', 403);
  if ($a !== 'report') fail('Unknown action', 404);
  $dt = function ($k) { $v = trim((string)($_GET[$k] ?? '')); if ($v === '') return ''; $t = DateTime::createFromFormat('!Y-m-d', $v); if (!$t || $t->format('Y-m-d') !== $v) fail('The date is not valid'); return $v; };
  $f = $dt('from') ?: '0000-00-00'; $t = $dt('to') ?: '9999-12-31'; if ($f > $t) fail('The first date is after the last date');
  $day = fn($c) => "date($c,'+330 minutes')"; $m = pay_sees(); $P = [];
  $add = function ($rs) use (&$P) { foreach ($rs as $r) { $u = (int)$r['u']; unset($r['u']); foreach ($r as $k => $v) $P[$u][$k] = round((float)$v, 2); } };
  $lead = "COALESCE(l.web_kind,'')<>'associate' AND COALESCE(l.assoc_id,0)=0";
  $add(rows("SELECT COALESCE(l.assigned_to,0) u, COUNT(*) leads, SUM(CASE WHEN COALESCE(l.customer_id,0)>0 THEN 1 ELSE 0 END) won FROM leads l WHERE $lead AND " . $day('l.created') . ' BETWEEN ? AND ? GROUP BY u', [$f, $t]));
  $add(rows('SELECT COALESCE(made_by,0) u, COUNT(*) quotes FROM quotes WHERE date BETWEEN ? AND ? GROUP BY u', [$f, $t]));
  $add(rows("SELECT COALESCE(c.owner_id,0) u, COUNT(*) sales, SUM(COALESCE(NULLIF(c.plant_kw,0),(SELECT SUM(p.kw) FROM projects p WHERE p.customer_id=c.id),0)) kw" . ($m ? ', SUM(COALESCE((SELECT SUM(p.cost) FROM projects p WHERE p.customer_id=c.id),0)) value' : '')
    . ' FROM customers c WHERE ' . $day('c.created') . ' BETWEEN ? AND ? GROUP BY u', [$f, $t]));
  $L = rows("SELECT l.id, l.name, l.city, COALESCE(l.assigned_to,0) u, COALESCE(l.lost_why,'') why, COALESCE(l.lost_note,'') note, l.lost_on dt FROM leads l WHERE l.status='Lost' AND $lead AND COALESCE(l.lost_on,'')<>'' AND l.lost_on BETWEEN ? AND ? ORDER BY l.lost_on DESC, l.id DESC", [$f, $t]);
  $us = array_column(rows('SELECT id, name, role, active, avatar FROM users'), null, 'id'); $why = [];
  foreach ($L as &$l) { $l['id'] = (int)$l['id']; $l['u'] = (int)$l['u']; $l['owner'] = $us[$l['u']]['name'] ?? ''; $why[$l['why']] = ($why[$l['why']] ?? 0) + 1; if ($l['why'] !== LOST_AUTO) $P[$l['u']]['lost'] = ($P[$l['u']]['lost'] ?? 0) + 1; } unset($l);
  arsort($why); $o = []; $z = ['leads' => 0, 'won' => 0, 'quotes' => 0, 'sales' => 0, 'kw' => 0, 'lost' => 0] + ($m ? ['value' => 0] : []); $sum = $z;
  foreach ($P as $u => $r) { $r += $z; foreach ($z as $k => $_) $sum[$k] = round($sum[$k] + $r[$k], 2);
    $o[] = ['id' => $u, 'name' => $us[$u]['name'] ?? ($u ? 'Removed user' : 'Nobody'), 'role' => $u ? (ROLE_NAMES[$us[$u]['role'] ?? ''] ?? '') : 'Not claimed by anyone', 'off' => $u && !(int)($us[$u]['active'] ?? 0) ? 1 : 0] + $r; }
  usort($o, fn($a, $b) => [$a['id'] === 0, -$a['sales'], -$a['won'], -$a['leads'], $a['name']] <=> [$b['id'] === 0, -$b['sales'], -$b['won'], -$b['leads'], $b['name']]);
  out(['people' => $o, 'total' => $sum, 'why' => array_map(fn($k, $n) => ['why' => (string)$k, 'n' => $n], array_keys($why), $why), 'lost' => array_slice($L, 0, 1000), 'lost_n' => count($L), 'auto' => LOST_AUTO, 'money' => $m ? 1 : 0]);
}
