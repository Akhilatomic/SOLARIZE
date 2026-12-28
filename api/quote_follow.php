<?php
/* Quotation follow-up (owner, 2026-12-28 "build the quotation follow-up"): a customer who was given a quotation is not forgotten.
   - quote_follow(): the quotation of a lead was given to the customer (its PDF downloaded, sent on WhatsApp, a signed one shared with the customer,
     or its status set to Sent). The lead becomes "Quoted" and gets a call-back at 10 in the morning, Settings › Rules quote_days days later (moved
     past weekly offs and holidays; 0 = no call-back). A call-back or appointment still to come is left as it is, and so is a lead that is won,
     lost, a customer, a Business Associate, on NOT-Fe, or held by somebody else.
   - quote_follow_alerts(): once a day from 9 in the morning, the active leads with a quotation and no next call or appointment: one bell line to the
     one who holds them (nobody: the admins), each lead again after QF_AGAIN days. The same leads: Leads › "Quoted, no next call". */

const QF_AGAIN = 7;
function qf_day($days) { $cfg = hr_cfg(); $t = strtotime("+$days days 12:00"); for ($i = 0; $i < 14 && !hr_days(date('Y-m-d', $t), date('Y-m-d', $t), false, $cfg); $i++) $t += 86400; return date('Y-m-d', $t); }

/* null = nothing to do for this quotation, else what changed: {lead_id, name, quoted, at} (at = '' when no call-back was set) */
function quote_follow($quoteId) {
  $q = row('SELECT id, number, lead_id, customer_id FROM quotes WHERE id=?', [(int)$quoteId]); if (!$q || !(int)$q['lead_id'] || (int)$q['customer_id'] || !can('leads', true)) return null;
  $l = row('SELECT * FROM leads WHERE id=?', [(int)$q['lead_id']]);
  if (!$l || (int)$l['customer_id'] || (int)($l['assoc_id'] ?? 0) || (int)($l['nofeas'] ?? 0) || in_array($l['status'], ['Won', 'Lost'], true) || !lead_can_write($l)) return null;
  $now = date('Y-m-d H:i'); $o = ['lead_id' => (int)$l['id'], 'name' => (string)$l['name'], 'quoted' => 0, 'at' => '']; $set = [];
  if ($l['status'] !== 'Quoted' && in_array('Quoted', settings()['lead_statuses'], true)) { $set['status'] = 'Quoted'; $o['quoted'] = 1; }
  if (($n = rule('quote_days')) > 0 && (string)$l['callback_at'] <= $now && (string)$l['appt'] < date('Y-m-d')) { $o['at'] = qf_day($n) . ' 10:00';
    $set += ['callback_at' => $o['at'], 'callback_note' => mb_substr('Quotation ' . $q['number'] . ' given: ask what they decided', 0, 300), 'callback_by' => (int)$l['assigned_to'] ?: uid(), 'callback_sent' => 0]; }
  if (!$set) return null;
  q('UPDATE leads SET ' . implode(',', array_map(fn($k) => "$k=?", array_keys($set))) . ', notify=0, updated=CURRENT_TIMESTAMP WHERE id=?', [...array_values($set), $l['id']]);
  $say = implode(' · ', array_filter([$o['quoted'] ? $l['status'] . ' → Quoted' : '', $o['at'] !== '' ? 'call back ' . $o['at'] : '']));
  q("INSERT INTO notes(entity,entity_id,text,user) VALUES('leads',?,?,?)", [$l['id'], "Quotation {$q['number']} given to the customer: $say (automatic)", $_SESSION['name'] ?? '']);
  audit('quote_follow', 'leads', $l['id'], $l['name'] . " · {$q['number']} · $say");
  return $o;
}
function quote_follow_alerts() {
  if ((int)date('G') < 9 || !rule('quote_days')) return 0; $td = date('Y-m-d');
  if (!q("INSERT INTO settings(k,v) VALUES('qf_day',?) ON CONFLICT(k) DO UPDATE SET v=excluded.v WHERE v<>excluded.v", [json_encode($td)])->rowCount()) return 0; /* done today */
  $by = [];
  foreach (rows("SELECT l.id, l.name, l.assigned_to FROM leads l WHERE l.status NOT IN ('Won','Lost') AND COALESCE(l.customer_id,0)=0 AND COALESCE(l.assoc_id,0)=0 AND COALESCE(l.nofeas,0)=0 AND COALESCE(l.callback_at,'')='' AND COALESCE(l.appt,'')<?
      AND EXISTS(SELECT 1 FROM quotes q WHERE q.lead_id=l.id AND q.date<?) AND COALESCE(l.qf_sent,'')<=? ORDER BY l.updated DESC", [$td, $td, date('Y-m-d', time() - QF_AGAIN * 86400)]) as $l) {
    q('UPDATE leads SET qf_sent=? WHERE id=?', [$td, $l['id']]);
    $u = (int)$l['assigned_to'] ? row('SELECT id FROM users WHERE id=? AND active=1', [(int)$l['assigned_to']]) : null; foreach ($u ? [(int)$u['id']] : ref_admins() as $to) $by[$to][] = $l; }
  foreach ($by as $u => $L) { $n = count($L);
    if ($n === 1) notif_add($u, 'quote_fu', mb_substr($L[0]['name'] . ' has a quotation but no next call. Call them or set a call-back.', 0, 200), ['lead_id' => (int)$L[0]['id']]);
    else notif_add($u, 'quote_fu', mb_substr("$n customers have a quotation but no next call: " . implode(', ', array_column(array_slice($L, 0, 3), 'name')) . ($n > 3 ? ' and ' . ($n - 3) . ' more' : ''), 0, 200)); }
  return count($by);
}
