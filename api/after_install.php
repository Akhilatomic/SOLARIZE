<?php
/* After the installation nobody is forgotten (owner, 2026-12-28):
   - Subsidy (owner: "customer would join the subsidy list when their material delivered or electrical work complete"): when "Material delivery" or
     "Electrical installation" of a project is done (moved on with that step done, or the step marked done later) its customer goes on the Subsidy
     list by itself, as "Waiting for net meter". When the net meter step is done too, that becomes "Netmeter installed" by itself. Added only once per
     customer (customers.subsidy_seen = 1): one taken off the list, or marked "Not needed", never comes back by itself. Not for a shop or factory
     tariff: PM Surya Ghar is for homes. Customers past those steps before this existed are offered on the Subsidy page (subsidy_missed).
   - Service plan: the owner gives plans only to customers picked (2026-12-12), so completing a project only ASKS: whoever completes it, if they may
     edit the Service desk, else the admins get a bell line. */

function subsidy_home($tariff) { $t = trim((string)$tariff); return $t === '' || strcasecmp($t, 'Other') === 0 || (bool)preg_match('/domestic/i', $t) && !preg_match('/non-?\s*domestic/i', $t); }
/* a pipeline step is behind the project and was not left for later */
function pipe_step_done($p, $key) { return pipe_idx($p['stage']) > array_search($key, array_column(PIPE, 0), true) && !in_array($key, pipe_pending($p), true); }
function subsidy_ready($p) { return pipe_step_done($p, 'delivery') || pipe_step_done($p, 'electrical'); }
/* the first status by where the project is, and its date (the net meter day of Plant details when there is one) */
function subsidy_start($p) {
  if (!pipe_step_done($p, 'netmeter')) return [SUBSIDY_WAIT, date('Y-m-d')];
  $on = (string)(plant_get((int)$p['customer_id'])[0]['netmeter_on'] ?? ''); return ['Netmeter installed', preg_match('/^\d{4}-\d\d-\d\d$/', $on) && $on <= date('Y-m-d') ? $on : date('Y-m-d')];
}
/* after a move: 0 = nothing, 1 = just put on the list, 2 = went from waiting to Netmeter installed */
function subsidy_auto($pid) {
  $p = row('SELECT * FROM projects WHERE id=?', [(int)$pid]); if (!$p || !(int)$p['customer_id'] || !subsidy_ready($p)) return 0; $cid = (int)$p['customer_id'];
  $c = row('SELECT id, name, tariff, COALESCE(subsidy_seen,0) seen FROM customers WHERE id=?', [$cid]); if (!$c) return 0; [$st, $on] = subsidy_start($p);
  if ($t = row('SELECT status FROM subsidy_track WHERE customer_id=?', [$cid])) {
    if ($t['status'] !== SUBSIDY_WAIT || $st === SUBSIDY_WAIT) return 0;
    subsidy_put($cid, $st, $on, 'Automatic: the net meter is done', false); audit('status', 'subsidy', $cid, "{$c['name']} · subsidy: " . SUBSIDY_WAIT . " → $st (automatic)"); return 2; }
  if ((int)$c['seen'] || !subsidy_home($c['tariff'])) return 0;
  if (!q('UPDATE customers SET subsidy_seen=1 WHERE id=? AND COALESCE(subsidy_seen,0)=0', [$cid])->rowCount()) return 0; /* another click got it */
  subsidy_put($cid, $st, $on, 'Added automatically: ' . (pipe_step_done($p, 'electrical') ? 'the electrical work is done' : 'the material is delivered'), true);
  audit('add', 'subsidy', $cid, "{$c['name']} · added to the subsidy list (automatic) · $st"); return 1;
}
/* past those steps, on no list and never decided: for the Subsidy page. start = the status they would get */
function subsidy_missed() {
  $after = array_slice(pipe_labels(), pipe_idx('Material delivery') + 1); $in = implode(',', array_fill(0, count($after), '?')); $o = [];
  foreach (rows("SELECT p.stage, p.pending, p.customer_id, c.id, c.name, c.phone, c.district, c.tariff FROM projects p JOIN customers c ON c.id=p.customer_id LEFT JOIN subsidy_track st ON st.customer_id=c.id
      WHERE st.id IS NULL AND COALESCE(c.subsidy_seen,0)=0 AND p.stage IN ($in) AND " . cust_scope('c') . ' ORDER BY p.updated DESC, p.id DESC', $after) as $r)
    if (!isset($o[$r['id']]) && subsidy_ready($r) && subsidy_home($r['tariff'])) $o[$r['id']] = ['id' => (int)$r['id'], 'name' => $r['name'], 'phone' => (string)$r['phone'], 'district' => (string)$r['district'], 'stage' => $r['stage'], 'start' => pipe_step_done($r, 'netmeter') ? 'Netmeter installed' : SUBSIDY_WAIT];
  return array_values($o);
}
/* the project was just completed: null = nothing to ask, else the customer for the Give service window */
function plan_ask($pid) {
  if (!mod_on('svc_amc')) return null;
  $c = row("SELECT c.id, c.name FROM projects p JOIN customers c ON c.id=p.customer_id WHERE p.id=? AND p.stage='Project completed'", [(int)$pid]);
  if (!$c || row("SELECT 1 FROM amc_contracts WHERE customer_id=? AND status='Active'", [(int)$c['id']])) return null;
  if (can('service', true)) return ['id' => (int)$c['id'], 'name' => $c['name'], 'dcr_date' => svc_dcr_of((int)$c['id']), 'plans' => []];
  if (!row("SELECT 1 FROM notifs WHERE kind='plan_ask' AND customer_id=? AND seen=0", [(int)$c['id']])) foreach (ref_admins() as $u) notif_from_me($u, 'plan_ask', $c['name'] . ' is completed. Give a service plan?', ['customer_id' => (int)$c['id']]);
  return null;
}
