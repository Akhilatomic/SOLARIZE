<?php
/* Service desk — warranty claims, spares stock, generation readings and customer feedback (Task 4 of
   docs/superpowers/plans/2026-11-29-service-desk.md). Dispatched from handle_service() (api/service.php) for SVC_MORE_ACTIONS.

   - Claims (warranty_claims): WCL-NNNN, kv counter svc_claim_seq under BEGIN IMMEDIATE, never below the highest in use. Statuses and
     moves are SVC_CLAIM_FWD (anyone with service write) and SVC_CLAIM_BACK (one step back, managers only) — KEEP IDENTICAL to
     SVC.CLAIM_FWD / SVC.CLAIM_BACK in assets/app55.js (tests/svc.test.js compares the two). Each change is appended to the claim's
     log JSON [{status, date, user, note}] and, when a ticket is linked, to that ticket's timeline. "Fitted" needs the new serial and
     swaps it into the customer's plant list (panels / inverters; the meter serial for a Meter), refused when that serial is already in
     any plant; a manager stepping back from Fitted swaps it back. serial_unknown = 1 when a Panel / Inverter claim's serial is not in
     the customer's plant list (allowed, shown as a warning).
   - Spares: stock = SUM(spare_moves.qty) (In > 0, Adjust ±, Used < 0 from jobs in api/service.php). Low = svc_spare_low() (same as
     SVC.spareLow). The rate is money: shown / changed only with finance (stripped otherwise).
   - Generation: gen_readings (Job ones come from job_finish, Manual ones from gen_save). The low-generation rule is svc_low_gen() —
     KEEP IDENTICAL to SVC.lowGen (app55.js; tests/service_more_test.php runs the same cases as tests/svc.test.js).
   - Feedback: rating / feedback of Done jobs (entered on the job card). A rating of 2 or less on a Done job tells the managers once
     (svc_rating_check, called from job_update / job_finish; services.rating_alerted, re-armed when the rating goes above 2).
   Alerts from svc_alerts() (api/service_amc.php), each once: spare_low (spares.low_alerted, re-armed by every stock move once the stock is
   above the minimum again — svc_spare_rearm), gen_low (gen_readings.low_alerted on the customer's latest reading: once per reading). */

const SVC_MORE_GET = ['claim_list', 'claim_get', 'plant_serials', 'spare_list', 'spare_moves', 'gen_list', 'gen_history', 'feedback_list'];
const SVC_MORE_ACTIONS = ['claim_list', 'claim_get', 'plant_serials', 'claim_save', 'claim_status', 'claim_delete',
  'spare_list', 'spare_save', 'spare_move', 'spare_moves', 'gen_list', 'gen_save', 'gen_history', 'gen_delete', 'feedback_list'];
const SVC_CLAIM_ST = ['Raised', 'Sent to maker', 'Approved', 'Rejected', 'Replacement received', 'Fitted', 'Closed'];
const SVC_CLAIM_ITEMS = ['Panel', 'Inverter', 'Meter', 'Other'];
/* Claim moves. KEEP IDENTICAL to SVC.CLAIM_FWD / SVC.CLAIM_BACK in assets/app55.js (tests/svc.test.js reads these two blocks).
   Forward: anyone with service write. Back (one step): managers only; from Closed only to the status it was closed from. */
const SVC_CLAIM_FWD = [
  'Raised' => ['Sent to maker'],
  'Sent to maker' => ['Approved', 'Rejected'],
  'Approved' => ['Replacement received'],
  'Rejected' => ['Closed'],
  'Replacement received' => ['Fitted'],
  'Fitted' => ['Closed'],
  'Closed' => [],
];
const SVC_CLAIM_BACK = [
  'Raised' => [],
  'Sent to maker' => ['Raised'],
  'Approved' => ['Sent to maker'],
  'Rejected' => ['Sent to maker'],
  'Replacement received' => ['Approved'],
  'Fitted' => ['Replacement received'],
  'Closed' => ['Fitted', 'Rejected'],
];
const SVC_SPARE_KINDS = ['In', 'Adjust'];
const SVC_GEN_DONE_STAGES = ['Commissioned', 'Project completed'];

/* the columns of this step, also for a database that reached v85 before it (flag svc_more_v1) */
function svc_more_ready() { static $ok = false; if ($ok) return; $ok = true;
  if (!row("SELECT 1 FROM settings WHERE k='svc_more_v1'")) svc_more_upgrade(db()); }

/* ---------- claims ---------- */
/* allowed next statuses; $from = the status before the current one (from the log), used for the back-step from Closed */
function svc_claim_moves($st, $mgr, $from = '') {
  $m = SVC_CLAIM_FWD[$st] ?? [];
  if ($mgr) { $b = SVC_CLAIM_BACK[$st] ?? []; if ($st === 'Closed' && in_array($from, $b, true)) $b = [$from]; $m = array_merge($m, $b); }
  return $m; }
function svc_claim_no() { $k = kv_get('svc_claim_seq', ['n' => 0]);
  $hi = (int)(row("SELECT MAX(CAST(SUBSTR(no, 5) AS INTEGER)) m FROM warranty_claims WHERE no LIKE 'WCL-%'")['m'] ?? 0);
  $n = max((int)($k['n'] ?? 0), $hi) + 1; kv_set('svc_claim_seq', ['n' => $n]); return sprintf('WCL-%04d', $n); }
function svc_claim($id) { $c = row('SELECT w.* FROM warranty_claims w LEFT JOIN customers c ON c.id=w.customer_id WHERE w.id=? AND ' . cust_scope('c'), [(int)$id]); if (!$c) fail('Warranty claim not found', 404); return $c; }
function svc_claim_log(array $c) { return array_values(svc_json_arr($c['log'] ?? '')); }
/* the status the claim had before its current one (the log's second last entry) */
function svc_claim_prev(array $log) { $n = count($log); return $n >= 2 ? (string)($log[$n - 2]['status'] ?? '') : ''; }
function svc_claim_out(array $c) { $c['log'] = svc_claim_log($c);
  foreach (['id', 'customer_id', 'ticket_id', 'created_by', 'serial_unknown'] as $k) if (array_key_exists($k, $c)) $c[$k] = $c[$k] === null ? null : (int)$c[$k];
  return $c; }
function svc_sn($s) { return mb_strtolower(trim((string)$s)); }
/* which plant list a claim item lives in */
function svc_claim_list_key($item) { return ['Panel' => 'panels', 'Inverter' => 'inverters'][$item] ?? ''; }
/* the index of a serial in a customer's panels / inverters, or -1 */
function svc_plant_idx(array $d, $key, $serial) { $s = svc_sn($serial); if ($s === '' || $key === '') return -1;
  foreach ((array)($d[$key] ?? []) as $i => $x) if (svc_sn($x['serial'] ?? '') === $s) return (int)$i; return -1; }
/* who has this serial in their plant (panels, inverters or meter): ['customer_id', 'what'] or null; $skip = [cid, key, idx] not counted */
function svc_serial_owner($serial, array $skip = []) { $s = svc_sn($serial); if ($s === '') return null;
  $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string)$serial)) . '%';
  foreach (rows("SELECT customer_id, data FROM plant WHERE data LIKE ? ESCAPE '\\'", [$like]) as $r) { $d = json_decode((string)$r['data'], true) ?: [];
    foreach (['panels' => 'Panel', 'inverters' => 'Inverter'] as $k => $lbl) foreach ((array)($d[$k] ?? []) as $i => $x)
      if (svc_sn($x['serial'] ?? '') === $s && $skip !== [(int)$r['customer_id'], $k, (int)$i]) return ['customer_id' => (int)$r['customer_id'], 'what' => "$lbl " . ($i + 1)];
    foreach (['meter_serial' => 'Meter', 'meter2_serial' => 'Meter 2'] as $k => $lbl)
      if (svc_sn($d[$k] ?? '') === $s && $skip !== [(int)$r['customer_id'], $k, 0]) return ['customer_id' => (int)$r['customer_id'], 'what' => $lbl]; }
  return null; }
function svc_serial_taken($s, array $o) { fail('Serial ' . $s . ' is already in a plant: ' . $o['what'] . ' of ' . (row('SELECT name FROM customers WHERE id=?', [$o['customer_id']])['name'] ?? 'another customer')); }
/* write the plant JSON back, the same statement plant_patch() uses (panels / inverters kept as they are, capacity untouched) */
function svc_plant_write($cid, array $d) { $d['panels'] = $d['panels'] ?? []; $d['inverters'] = $d['inverters'] ?? [];
  q('INSERT INTO plant(customer_id,data,updated,updated_by) VALUES(?,?,CURRENT_TIMESTAMP,?) ON CONFLICT(customer_id) DO UPDATE SET data=excluded.data, updated=excluded.updated, updated_by=excluded.updated_by', [(int)$cid, json_encode($d, JSON_UNESCAPED_UNICODE), $_SESSION['name'] ?? '']); }
/* swap $old for $new in the claim's plant list; returns where it was swapped ('' when the old serial is not in the list). Refuses a
   new serial that is already in any plant. */
function svc_serial_swap(array $c, $old, $new) {
  $cid = (int)$c['customer_id']; [$d] = plant_get($cid); $key = svc_claim_list_key($c['item']);
  if ($key !== '') { $i = svc_plant_idx($d, $key, $old); if ($i < 0) return '';
    if ($o = svc_serial_owner($new, [$cid, $key, $i])) svc_serial_taken($new, $o);
    $d[$key][$i]['serial'] = mb_substr(trim((string)$new), 0, 80); svc_plant_write($cid, $d); return ($key === 'panels' ? 'Panel ' : 'Inverter ') . ($i + 1); }
  if ($c['item'] === 'Meter') { $cur = svc_sn($d['meter_serial'] ?? ''); $o2 = svc_sn($d['meter2_serial'] ?? ''); /* a hybrid system has two energy meters */
    $k = $o2 !== '' && $o2 === svc_sn($old) ? 'meter2_serial' : 'meter_serial';
    if ($k === 'meter_serial' && $cur !== '' && $cur !== svc_sn($old)) return '';
    if ($o = svc_serial_owner($new, [$cid, $k, 0])) svc_serial_taken($new, $o);
    plant_patch($cid, [$k => $new]); return $k === 'meter2_serial' ? 'Meter 2' : 'Meter'; }
  return ''; }
function svc_claim_tlog(array $c, $text) { if ((int)($c['ticket_id'] ?? 0) && row('SELECT 1 FROM tickets WHERE id=?', [(int)$c['ticket_id']])) svc_log((int)$c['ticket_id'], 'claim', $text); }
/* the serial and the plant: is it a known serial of this customer (only Panel / Inverter are checked) */
function svc_claim_unknown($cid, $item, $serial) { $key = svc_claim_list_key($item); if ($key === '') return 0;
  [$d] = plant_get((int)$cid); return svc_plant_idx($d, $key, $serial) < 0 ? 1 : 0; }

/* ---------- spares ---------- */
/* low stock: a minimum is set and the stock is at or below it, or the stock went below zero. KEEP IDENTICAL to SVC.spareLow (app55.js). */
function svc_spare_low($stock, $min) { $s = (float)$stock; $m = (float)$min; return ($m > 0 && $s <= $m + 1e-9) || $s < -1e-9; }
/* after a stock move or a new minimum: the stock is fine again → the next drop alerts again */
function svc_spare_rearm($sid) { $sp = row('SELECT id, min_qty, low_alerted FROM spares WHERE id=?', [(int)$sid]); if (!$sp || !(int)$sp['low_alerted']) return;
  if (!svc_spare_low(svc_stock($sid), $sp['min_qty'])) q('UPDATE spares SET low_alerted=0 WHERE id=?', [(int)$sid]); }
function svc_spare($id) { $s = row('SELECT * FROM spares WHERE id=?', [(int)$id]); if (!$s) fail('Spare part not found', 404); return $s; }
function svc_spare_out(array $s, $fin) { foreach (['id', 'hidden', 'low_alerted', 'moves'] as $k) if (array_key_exists($k, $s)) $s[$k] = (int)$s[$k];
  foreach (['min_qty', 'stock', 'used_90'] as $k) if (array_key_exists($k, $s)) $s[$k] = round((float)$s[$k], 3);
  $s['low'] = svc_spare_low($s['stock'] ?? 0, $s['min_qty'] ?? 0) ? 1 : 0;
  if ($fin) $s['rate'] = (float)$s['rate']; else unset($s['rate']);
  unset($s['qty']); return $s; }

/* ---------- generation ---------- */
/* Low generation between the last two meter readings (cumulative kWh): avg units/day < lowPct % of kWp × unitsPerKwpDay.
   KEEP IDENTICAL to SVC.lowGen in assets/app55.js: readings with a date and a number, sorted by date (stable), the last two; avg null
   (never low) with fewer than two, the same day, or a meter that went back; avg and expected rounded to 2 decimals (half up, as
   Math.round). */
function svc_low_gen(array $readings, $kwp, $upk, $lowPct) {
  $r2 = fn($n) => floor($n * 100 + 0.5) / 100;
  $expected = $r2(max(0, (float)$kwp) * ((float)$upk ?: 4));
  $rs = [];
  foreach ($readings as $i => $r) { if (!is_array($r) || !isset($r['kwh']) || $r['kwh'] === '' || !is_numeric($r['kwh'])) continue; $d = svc_ymd($r['date'] ?? ''); if ($d === '') continue; $rs[] = [$d, (float)$r['kwh'], $i]; }
  usort($rs, fn($a, $b) => [$a[0], $a[2]] <=> [$b[0], $b[2]]);
  if (count($rs) < 2) return ['avg' => null, 'expected' => $expected, 'low' => false];
  [$a, $b] = array_slice($rs, -2); $days = svc_days_between($a[0], $b[0]);
  if ($days <= 0 || $b[1] < $a[1]) return ['avg' => null, 'expected' => $expected, 'low' => false];
  $avg = $r2(($b[1] - $a[1]) / $days);
  return ['avg' => $avg, 'expected' => $expected, 'low' => $expected > 0 && $avg < $expected * ($lowPct === null ? 70 : (float)$lowPct) / 100]; }
/* the plant size used for the expected units: the customer's capacity (plant), else the latest project's kW */
function svc_kwp($cid, $projKw = null) { $k = cap_get((int)$cid);
  if ($k <= 0) { [$d] = plant_get((int)$cid); $k = (float)($d['capacity'] ?? 0); }
  if ($k <= 0) $k = (float)($projKw ?? (row('SELECT kw FROM projects WHERE customer_id=? ORDER BY id DESC LIMIT 1', [(int)$cid])['kw'] ?? 0));
  return round($k, 3); }
/* one row per customer with readings or a finished plant. $scope false = every customer (the alerts run in anyone's request). */
function svc_gen_rows($scope = true, $cid = 0, $alerts = false) { /* $alerts: only customers with two readings or more (the only ones that can be low) */
  $s = svc_settings(); $upk = (float)$s['units_per_kwp_day']; $lp = (int)$s['low_pct'];
  $st = "'" . implode("','", SVC_GEN_DONE_STAGES) . "'";
  $ids = $alerts ? 'SELECT customer_id FROM gen_readings GROUP BY customer_id HAVING COUNT(*)>=2' : "SELECT customer_id FROM gen_readings UNION SELECT customer_id FROM projects WHERE stage IN ($st) UNION SELECT customer_id FROM plant WHERE COALESCE(CASE WHEN json_valid(data) THEN json_extract(data,'$.commissioned_on') END,'')<>''";
  $rs = rows("SELECT c.id customer_id, c.name, c.phone, c.district, c.plant_kw,
      (SELECT kw FROM projects p WHERE p.customer_id=c.id ORDER BY p.id DESC LIMIT 1) proj_kw,
      (SELECT t.id FROM tickets t WHERE t.customer_id=c.id AND t.category='Low generation' AND t.status NOT IN ('" . implode("','", SVC_DONE) . "') ORDER BY t.id DESC LIMIT 1) low_ticket,
      (SELECT COUNT(*) FROM gen_readings g WHERE g.customer_id=c.id) readings
    FROM customers c WHERE c.id IN ($ids)" . ($cid ? ' AND c.id=' . (int)$cid : '') . ' AND ' . ($scope ? cust_scope('c') : '1=1') . ' ORDER BY c.name');
  if (!$rs) return [];
  $last = [];
  foreach (rows("SELECT id, customer_id, date, kwh, source, low_alerted FROM (SELECT g.*, ROW_NUMBER() OVER (PARTITION BY customer_id ORDER BY date DESC, id DESC) rn FROM gen_readings g" . ($cid ? ' WHERE g.customer_id=' . (int)$cid : '') . ") WHERE rn<=2 ORDER BY customer_id, date, id") as $g) $last[(int)$g['customer_id']][] = $g;
  $out = [];
  foreach ($rs as $r) { $c = (int)$r['customer_id']; $g = $last[$c] ?? []; $kwp = (float)$r['plant_kw'] > 0 ? round((float)$r['plant_kw'], 3) : svc_kwp($c, $r['proj_kw']);
    $lg = svc_low_gen(array_map(fn($x) => ['date' => $x['date'], 'kwh' => $x['kwh']], $g), $kwp, $upk, $lp); $l = $g ? $g[count($g) - 1] : null; $p = count($g) > 1 ? $g[0] : null;
    $out[] = ['customer_id' => $c, 'name' => $r['name'], 'phone' => $r['phone'], 'district' => $r['district'], 'kwp' => $kwp, 'readings' => (int)$r['readings'],
      'last_id' => $l ? (int)$l['id'] : null, 'last_date' => $l['date'] ?? '', 'last_kwh' => $l ? (float)$l['kwh'] : null, 'last_source' => $l['source'] ?? '', 'last_alerted' => $l ? (int)$l['low_alerted'] : 0,
      'prev_date' => $p['date'] ?? '', 'prev_kwh' => $p ? (float)$p['kwh'] : null,
      'avg' => $lg['avg'], 'expected' => $lg['expected'], 'low' => $lg['low'] ? 1 : 0, 'low_ticket' => $r['low_ticket'] === null ? null : (int)$r['low_ticket']]; }
  return $out; }

/* ---------- feedback ---------- */
/* a Done job rated 2 or less: the managers hear once (re-armed when the rating goes above 2) */
function svc_rating_check($jid) {
  $j = row('SELECT s.id, s.ticket_id, s.status, s.rating, s.feedback, s.rating_alerted, s.type, s.report_no, s.technician, t.no, t.customer_id, c.name FROM services s JOIN tickets t ON t.id=s.ticket_id LEFT JOIN customers c ON c.id=t.customer_id WHERE s.id=?', [(int)$jid]);
  if (!$j) return 0; $r = (int)$j['rating'];
  if ($r > 2 && (int)$j['rating_alerted']) { q('UPDATE services SET rating_alerted=0 WHERE id=?', [(int)$jid]); return 0; }
  if ($j['status'] !== 'Done' || $r < 1 || $r > 2) return 0;
  if (!q('UPDATE services SET rating_alerted=1 WHERE id=? AND COALESCE(rating_alerted,0)=0', [(int)$jid])->rowCount()) return 0;
  foreach (svc_managers() as $u) notif_from_me($u, 'svc_rating', mb_substr("Low rating $r of 5: " . ($j['name'] ?? '') . ' · ' . $j['no'] . ($j['report_no'] ? ' · ' . $j['report_no'] : '') . ($j['technician'] ? ' · ' . $j['technician'] : '') . ((string)$j['feedback'] !== '' ? ' — “' . mb_substr($j['feedback'], 0, 80) . '”' : ''), 0, 200),
    ['service_id' => (int)$j['ticket_id'], 'customer_id' => (int)$j['customer_id']]);
  return 1; }

/* ---------- alerts (from svc_alerts) ---------- */
/* cheap, every call: spares at or below their minimum, once until the stock is fine again */
function svc_more_alerts_fast() { svc_more_ready(); $n = 0; if (!mod_on('svc_spares')) return ['spare_low' => 0];
  $low = rows('SELECT s.id, s.name, s.unit, s.min_qty, ROUND(COALESCE((SELECT SUM(m.qty) FROM spare_moves m WHERE m.spare_id=s.id),0),3) stock FROM spares s WHERE COALESCE(s.hidden,0)=0 AND COALESCE(s.low_alerted,0)=0');
  $mg = null;
  foreach ($low as $s) { if (!svc_spare_low($s['stock'], $s['min_qty'])) continue;
    if (!q('UPDATE spares SET low_alerted=1 WHERE id=? AND COALESCE(low_alerted,0)=0', [(int)$s['id']])->rowCount()) continue;
    $mg = $mg ?? svc_managers();
    foreach ($mg as $u) notif_add($u, 'spare_low', mb_substr('Spares running low: ' . $s['name'] . ' — ' . (0 + round((float)$s['stock'], 3)) . ' ' . $s['unit'] . ' left (minimum ' . (0 + round((float)$s['min_qty'], 3)) . ')', 0, 200));
    $n++; }
  return ['spare_low' => $n]; }
/* with the AMC part (at most every 10 minutes): customers whose latest reading shows low generation, once per reading. A customer
   with an open Low generation ticket is marked without an alert (someone is on it already). */
function svc_more_alerts_slow() { svc_more_ready(); $n = 0; $mg = null; if (!mod_on('svc_gen')) return ['gen_low' => 0];
  foreach (svc_gen_rows(false, 0, true) as $g) { if (!$g['low'] || !$g['last_id'] || $g['last_alerted']) continue;
    if (!q('UPDATE gen_readings SET low_alerted=1 WHERE id=? AND COALESCE(low_alerted,0)=0', [$g['last_id']])->rowCount()) continue;
    if ($g['low_ticket']) continue;
    $mg = $mg ?? svc_managers();
    foreach ($mg as $u) notif_add($u, 'gen_low', mb_substr('Low generation: ' . $g['name'] . ' — avg ' . $g['avg'] . ' units/day vs ' . $g['expected'] . ' expected (' . (0 + $g['kwp']) . ' kWp). Raise a ticket from the Generation tab', 0, 200), ['customer_id' => $g['customer_id']]);
    $n++; }
  return ['gen_low' => $n]; }

function svc_more_handle($a, array $in) {
  $uid = uid(); $fin = can('finance'); $mgr = svc_manager(); $now = svc_now(); $me = $_SESSION['name'] ?? '';
  $like = fn($q) => '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
  switch ($a) {
    /* ===== warranty claims ===== */
    case 'claim_list': /* GET status ('' all | open | a status), item, customer_id, ticket_id, q (no., serial, new serial, customer, make, maker ref); limit / offset */
      need('service'); $w = ['1=1']; $p = [];
      $st = (string)($_GET['status'] ?? '');
      if ($st === 'open') $w[] = "w.status<>'Closed'"; elseif (in_array($st, SVC_CLAIM_ST, true)) { $w[] = 'w.status=?'; $p[] = $st; }
      if (in_array($_GET['item'] ?? '', SVC_CLAIM_ITEMS, true)) { $w[] = 'w.item=?'; $p[] = $_GET['item']; }
      if ((int)($_GET['customer_id'] ?? 0)) $w[] = 'w.customer_id=' . (int)$_GET['customer_id'];
      if ((int)($_GET['ticket_id'] ?? 0)) $w[] = 'w.ticket_id=' . (int)$_GET['ticket_id'];
      $q = svc_txt($_GET['q'] ?? '', 60);
      if ($q !== '') { $l = $like($q); $w[] = "(w.no LIKE ? ESCAPE '\\' OR w.serial LIKE ? ESCAPE '\\' OR w.new_serial LIKE ? ESCAPE '\\' OR w.make LIKE ? ESCAPE '\\' OR w.maker_ref LIKE ? ESCAPE '\\' OR c.name LIKE ? ESCAPE '\\' OR c.phone LIKE ? ESCAPE '\\')"; array_push($p, $l, $l, $l, $l, $l, $l, $l); }
      $w[] = cust_scope('c');
      $from = 'FROM warranty_claims w LEFT JOIN customers c ON c.id=w.customer_id LEFT JOIN tickets t ON t.id=w.ticket_id WHERE ' . implode(' AND ', $w);
      $lim = max(1, min(1000, (int)($_GET['limit'] ?? 500))); $off = max(0, (int)($_GET['offset'] ?? 0));
      $rs = rows("SELECT w.id, w.no, w.customer_id, w.ticket_id, w.item, w.make, w.model, w.serial, w.fault, w.maker_ref, w.status, w.new_serial, w.serial_unknown, w.created, w.updated,
          c.name customer_name, c.phone, c.district, t.no ticket_no $from ORDER BY CASE WHEN w.status='Closed' THEN 1 ELSE 0 END, w.id DESC LIMIT $lim OFFSET $off", $p);
      $cnt = []; foreach (rows('SELECT status, COUNT(*) n FROM warranty_claims GROUP BY status') as $r) $cnt[$r['status']] = (int)$r['n'];
      out(['rows' => array_map('svc_claim_out', $rs), 'total' => (int)row("SELECT COUNT(*) n $from", $p)['n'], 'statuses' => SVC_CLAIM_ST, 'items' => SVC_CLAIM_ITEMS,
        'counts' => ['by_status' => (object)$cnt, 'open' => array_sum($cnt) - ($cnt['Closed'] ?? 0)], 'can_write' => can('service', true) ? 1 : 0, 'can_manage' => $mgr ? 1 : 0]);

    case 'claim_get': /* GET id: the claim, its log, customer, ticket, the moves allowed for this person and the plant serials */
      need('service'); $c = svc_claim($_GET['id'] ?? 0); $log = svc_claim_log($c);
      $cu = svc_cust($c['customer_id']); $t = $c['ticket_id'] ? row('SELECT id, no, title, status FROM tickets WHERE id=?', [(int)$c['ticket_id']]) : null;
      [$d] = plant_get((int)$c['customer_id']); $key = svc_claim_list_key($c['item']);
      out(['claim' => svc_claim_out($c), 'customer' => $cu, 'ticket' => $t, 'moves' => can('service', true) ? svc_claim_moves($c['status'], $mgr, svc_claim_prev($log)) : [],
        'back' => $mgr ? (SVC_CLAIM_BACK[$c['status']] ?? []) : [], 'statuses' => SVC_CLAIM_ST, 'in_plant' => $key !== '' ? (svc_plant_idx($d, $key, $c['status'] === 'Fitted' || $c['status'] === 'Closed' ? ($c['new_serial'] ?: $c['serial']) : $c['serial']) >= 0 ? 1 : 0) : null,
        'can_write' => can('service', true) ? 1 : 0, 'can_manage' => $mgr ? 1 : 0]);

    case 'plant_serials': /* GET customer_id: the serial picker of the New claim window (panels, inverters, meter) and the customer's open tickets */
      need('service'); $cid = (int)($_GET['customer_id'] ?? 0); if (!svc_cust($cid)) fail('Customer not found', 404); [$d] = plant_get($cid);
      $ls = fn($k, $f) => array_values(array_filter(array_map(fn($x) => array_intersect_key((array)$x, array_flip($f)), (array)($d[$k] ?? [])), fn($x) => trim((string)($x['serial'] ?? '')) !== ''));
      out(['panels' => $ls('panels', ['make', 'wattage', 'serial']), 'inverters' => $ls('inverters', ['make', 'type', 'capacity', 'serial']), 'meter_serial' => (string)($d['meter_serial'] ?? ''), 'meter_make' => (string)($d['meter_make'] ?? ''), 'meter2_serial' => (string)($d['meter2_serial'] ?? ''), 'meter2_make' => (string)($d['meter2_make'] ?? ''),
        'panel_make' => (string)($d['panel_make'] ?? ''), 'inverter_make' => (string)($d['inverter_make'] ?? ''), 'panel_model' => (string)($d['panel_model'] ?? ''), 'inverter_model' => (string)($d['inverter_model'] ?? ''),
        'tickets' => rows("SELECT id, no, title, status FROM tickets WHERE customer_id=? AND status NOT IN ('" . implode("','", SVC_DONE) . "') ORDER BY id DESC LIMIT 30", [$cid])]);

    case 'claim_save': /* POST create {customer_id*, ticket_id, item, make, model, serial, fault*, maker_ref, note} or edit {id, …} (item / serial only before Fitted) */
      need('service', true); $id = (int)($in['id'] ?? 0); $old = $id ? svc_claim($id) : null;
      $cid = $old ? (int)$old['customer_id'] : (int)($in['customer_id'] ?? 0);
      if (!$old && (!$cid || !svc_cust($cid))) fail('Choose the customer');
      $f = []; $late = $old && in_array($old['status'], ['Fitted', 'Closed'], true);
      if (!$old || array_key_exists('ticket_id', $in)) { $tid = (int)($in['ticket_id'] ?? 0); if ($tid && !row('SELECT 1 FROM tickets WHERE id=? AND customer_id=?', [$tid, $cid])) fail('That ticket is not this customer’s'); $f['ticket_id'] = $tid ?: null; }
      if (!$late && (!$old || isset($in['item']))) { if (!in_array($in['item'] ?? '', SVC_CLAIM_ITEMS, true)) fail('Choose what the claim is for'); $f['item'] = $in['item']; }
      if (!$late && (!$old || array_key_exists('serial', $in))) $f['serial'] = svc_txt($in['serial'] ?? '', 80);
      foreach (['make' => 80, 'model' => 80, 'fault' => 1000, 'maker_ref' => 80, 'note' => 1000] as $k => $n) if (!$old || array_key_exists($k, $in)) $f[$k] = svc_txt($in[$k] ?? '', $n);
      if ((!$old || isset($f['fault'])) && ($f['fault'] ?? $old['fault']) === '') fail('Say what is wrong with it');
      $item = $f['item'] ?? $old['item']; $ser = $f['serial'] ?? $old['serial'];
      /* a serial found in the plant list is kept as the plant spells it (so Fitted / undo put back exactly that) */
      if (isset($f['serial']) && ($k = svc_claim_list_key($item)) !== '') { [$d] = plant_get($cid); $i = svc_plant_idx($d, $k, $ser); if ($i >= 0) $ser = $f['serial'] = svc_txt($d[$k][$i]['serial'], 80); }
      /* make from the plant list when it was left empty */
      if (($f['make'] ?? ($old['make'] ?? '')) === '' && ($k = svc_claim_list_key($item)) !== '') { [$d] = plant_get($cid); $i = svc_plant_idx($d, $k, $ser);
        $f['make'] = svc_txt($i >= 0 ? ($d[$k][$i]['make'] ?? '') : '', 80) ?: svc_txt($d[$k === 'panels' ? 'panel_make' : 'inverter_make'] ?? '', 80); }
      if (!$late) $f['serial_unknown'] = svc_claim_unknown($cid, $item, $ser);
      if (!$old) {
        $f += ['customer_id' => $cid, 'status' => 'Raised', 'created_by' => $uid, 'log' => json_encode([['status' => 'Raised', 'date' => $now, 'user' => $me, 'note' => '']], JSON_UNESCAPED_UNICODE)];
        db()->exec('BEGIN IMMEDIATE');
        try { $f['no'] = svc_claim_no(); q('INSERT INTO warranty_claims(' . implode(',', array_keys($f)) . ') VALUES(' . implode(',', array_fill(0, count($f), '?')) . ')', array_values($f));
          $id = (int)db()->lastInsertId(); db()->exec('COMMIT'); } catch (Throwable $e) { db()->exec('ROLLBACK'); throw $e; }
        $c = svc_claim($id); $cn = row('SELECT name FROM customers WHERE id=?', [$cid])['name'] ?? '';
        svc_claim_tlog($c, 'Warranty claim raised · ' . $c['no'] . ' · ' . $c['item'] . ($c['make'] ? ' · ' . $c['make'] : '') . ($c['serial'] !== '' ? ' · S/N ' . $c['serial'] : ''));
        audit('svc_claim_add', 'warranty_claims', $id, $c['no'] . ' · ' . $cn . ' · ' . $c['item'] . ' ' . $c['serial']);
        out(['id' => $id, 'no' => $c['no'], 'status' => 'Raised', 'serial_unknown' => (int)$c['serial_unknown']]);
      }
      $ch = svc_changed($f, $old);
      if ($ch) { q('UPDATE warranty_claims SET ' . implode(', ', array_map(fn($k) => "$k=?", array_keys($ch))) . ', updated=CURRENT_TIMESTAMP WHERE id=?', [...array_values($ch), $id]);
        $what = array_values(array_diff(array_keys($ch), ['serial_unknown']));
        if ($what) { audit('svc_claim_edit', 'warranty_claims', $id, $old['no'] . ' · ' . implode(', ', $what));
          if (array_key_exists('ticket_id', $ch) && $ch['ticket_id']) svc_claim_tlog(svc_claim($id), 'Warranty claim linked · ' . $old['no'] . ' · ' . $old['status']); } }
      $c = svc_claim($id); out(['id' => $id, 'no' => $c['no'], 'status' => $c['status'], 'serial_unknown' => (int)$c['serial_unknown'], 'changed' => array_keys($ch)]);

    case 'claim_status': /* POST {id, status, note?, new_serial (Fitted), maker_ref?}: a move allowed by SVC_CLAIM_FWD (or a manager's back-step) */
      need('service', true); $c = svc_claim($in['id'] ?? 0); $to = (string)($in['status'] ?? ''); $log = svc_claim_log($c);
      if (!in_array($to, SVC_CLAIM_ST, true)) fail('Unknown status');
      $back = in_array($to, SVC_CLAIM_BACK[$c['status']] ?? [], true) && !in_array($to, SVC_CLAIM_FWD[$c['status']] ?? [], true);
      if ($back && !$mgr) fail('Only the admin or an assistant manager can move a claim back', 403);
      if (!in_array($to, svc_claim_moves($c['status'], $mgr, svc_claim_prev($log)), true)) fail('A claim that is ' . $c['status'] . ' cannot be moved to ' . $to);
      $note = svc_txt($in['note'] ?? '', 500); $set = ['status' => $to]; $extra = '';
      if (array_key_exists('maker_ref', $in) && svc_txt($in['maker_ref'], 80) !== '') $set['maker_ref'] = svc_txt($in['maker_ref'], 80);
      if ($to === 'Fitted') { $ns = svc_txt($in['new_serial'] ?? '', 80); if ($ns === '') fail('Type the serial number of the new ' . strtolower($c['item']));
        if (svc_sn($ns) === svc_sn($c['serial'])) fail('The new serial is the same as the old one');
        if ($o = svc_serial_owner($ns)) svc_serial_taken($ns, $o); }
      db()->exec('BEGIN IMMEDIATE');
      try {
        if ($to === 'Fitted') { $where = svc_serial_swap($c, $c['serial'], $ns); $set['new_serial'] = $ns;
          if ($where !== '') { audit('serial_swap', 'customers', (int)$c['customer_id'], 'serial swap ' . $c['serial'] . '→' . $ns . ' · ' . $where . ' · ' . $c['no']); $extra = ' · ' . $where . ' serial ' . ($c['serial'] ?: '—') . ' → ' . $ns; }
          else $extra = ' · new serial ' . $ns . ' (not put in the plant list: ' . (svc_claim_list_key($c['item']) === '' && $c['item'] !== 'Meter' ? 'no plant list for ' . $c['item'] : 'old serial not found there') . ')'; }
        if ($c['status'] === 'Fitted' && $to === 'Replacement received' && $c['new_serial'] !== '') { /* a manager undoing Fitted: the old serial goes back */
          $where = $c['serial'] !== '' ? svc_serial_swap(array_merge($c, ['serial' => $c['new_serial']]), $c['new_serial'], $c['serial']) : '';
          if ($where !== '') { audit('serial_swap', 'customers', (int)$c['customer_id'], 'serial swap ' . $c['new_serial'] . '→' . $c['serial'] . ' (undo) · ' . $where . ' · ' . $c['no']); $extra = ' · ' . $where . ' serial back to ' . $c['serial']; }
          $set['new_serial'] = ''; }
        $log[] = ['status' => $to, 'date' => $now, 'user' => $me, 'note' => $note . ($extra !== '' ? ($note !== '' ? ' ' : '') . ltrim($extra, ' ·') : '')];
        $set['log'] = json_encode($log, JSON_UNESCAPED_UNICODE);
        q('UPDATE warranty_claims SET ' . implode(', ', array_map(fn($k) => "$k=?", array_keys($set))) . ', updated=CURRENT_TIMESTAMP WHERE id=?', [...array_values($set), (int)$c['id']]);
        db()->exec('COMMIT'); } catch (Throwable $e) { db()->exec('ROLLBACK'); throw $e; }
      svc_claim_tlog($c, 'Warranty claim ' . $c['no'] . ' · ' . $c['status'] . ' → ' . $to . ($note !== '' ? ' · ' . $note : '') . $extra);
      audit('svc_claim_status', 'warranty_claims', (int)$c['id'], $c['no'] . ' · ' . $to);
      $n = svc_claim($c['id']); out(['ok' => true, 'status' => $to, 'new_serial' => $n['new_serial'], 'moves' => svc_claim_moves($to, $mgr, $c['status'])]);

    case 'claim_delete': /* POST managers {id}: to the Recycle bin */
      need('service', true); if (!$mgr) fail('Only the admin or an assistant manager can delete a warranty claim', 403);
      $c = svc_claim($in['id'] ?? 0); $cn = row('SELECT name FROM customers WHERE id=?', [(int)$c['customer_id']])['name'] ?? '';
      trash_put('Warranty claim', $c['no'] . ' · ' . $cn . ' · ' . $c['item'] . ($c['serial'] !== '' ? ' ' . $c['serial'] : ''), [['warranty_claims', 'id=?', [(int)$c['id']]]], [['customers', (int)$c['customer_id'], 'the customer']]);
      q('DELETE FROM warranty_claims WHERE id=?', [(int)$c['id']]);
      svc_claim_tlog($c, 'Warranty claim deleted · ' . $c['no']); audit('svc_claim_delete', 'warranty_claims', (int)$c['id'], $c['no']); out(['ok' => true]);

    /* ===== spares ===== */
    case 'spare_list': /* GET all=1 (hidden ones too), q, low=1. Stock = the sum of the moves; rate only with finance. */
      need('service'); $w = [];
      if (empty($_GET['all'])) $w[] = 'COALESCE(s.hidden,0)=0';
      $q = svc_txt($_GET['q'] ?? '', 60); $p = [];
      if ($q !== '') { $w[] = "s.name LIKE ? ESCAPE '\\'"; $p[] = $like($q); }
      $rs = rows('SELECT s.*, ROUND(COALESCE((SELECT SUM(m.qty) FROM spare_moves m WHERE m.spare_id=s.id),0),3) stock, (SELECT COUNT(*) FROM spare_moves m WHERE m.spare_id=s.id) moves,
          ROUND(COALESCE((SELECT -SUM(m.qty) FROM spare_moves m WHERE m.spare_id=s.id AND m.kind=\'Used\' AND m.created>=datetime(\'now\',\'-90 days\')),0),3) used_90
        FROM spares s' . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY COALESCE(s.hidden,0), s.name COLLATE NOCASE', $p);
      $rs = array_map(fn($s) => svc_spare_out($s, $fin), $rs);
      if (!empty($_GET['low'])) $rs = array_values(array_filter($rs, fn($s) => $s['low']));
      out(['rows' => $rs, 'low' => count(array_filter($rs, fn($s) => $s['low'] && !$s['hidden'])), 'fin' => $fin ? 1 : 0, 'fin_write' => can('finance', true) ? 1 : 0, 'can_write' => can('service', true) ? 1 : 0]);

    case 'spare_save': /* POST {id?, name*, unit, min_qty, rate (finance write only, ignored otherwise), hidden, opening (new spare: stock in)} */
      need('service', true); $id = (int)($in['id'] ?? 0); $old = $id ? svc_spare($id) : null;
      $f = ['name' => svc_txt($in['name'] ?? ($old['name'] ?? ''), 80), 'unit' => svc_txt($in['unit'] ?? ($old['unit'] ?? 'Nos'), 20) ?: 'Nos',
        'min_qty' => max(0, min(1000000, round((float)($in['min_qty'] ?? ($old['min_qty'] ?? 0)), 3))), 'hidden' => !empty($in['hidden'] ?? ($old['hidden'] ?? 0)) ? 1 : 0];
      if ($f['name'] === '') fail('Give the spare part a name');
      if (row('SELECT 1 FROM spares WHERE lower(name)=lower(?) AND id<>?', [$f['name'], $id])) fail('There is a spare part with this name already');
      foreach (rows('SELECT name FROM spares WHERE id<>?', [$id]) as $x) if (mb_strtolower($x['name']) === mb_strtolower($f['name'])) fail('There is a spare part with this name already');
      $f['rate'] = $old ? (float)$old['rate'] : 0;
      if (can('finance', true) && array_key_exists('rate', $in) && (string)$in['rate'] !== '') $f['rate'] = max(0, min(10000000, svc_money($in['rate']))); /* without finance the rate is stripped */
      if ($old) { $ch = svc_changed($f, $old);
        if ($ch) q('UPDATE spares SET ' . implode(', ', array_map(fn($k) => "$k=?", array_keys($ch))) . ', updated=CURRENT_TIMESTAMP WHERE id=?', [...array_values($ch), $id]);
        if (isset($ch['min_qty'])) svc_spare_rearm($id);
        if ($ch) audit('svc_spare_edit', 'spares', $id, $f['name'] . ' · ' . implode(', ', array_keys($ch))); out(['id' => $id, 'changed' => array_keys($ch)]); }
      q('INSERT INTO spares(' . implode(',', array_keys($f)) . ') VALUES(' . implode(',', array_fill(0, count($f), '?')) . ')', array_values($f)); $id = (int)db()->lastInsertId();
      $op = round((float)($in['opening'] ?? 0), 3);
      if ($op > 0 && $op <= 1000000) q("INSERT INTO spare_moves(spare_id,qty,kind,note,user) VALUES(?,?,'In','Opening stock',?)", [$id, $op, $me]);
      audit('svc_spare_add', 'spares', $id, $f['name']); out(['id' => $id, 'stock' => svc_stock($id)]);

    case 'spare_move': /* POST {spare_id*, kind In (qty > 0) | Adjust (qty ≠ 0, note required), qty, note}. Used moves come from jobs (service/spare_use). */
      need('service', true); $sp = svc_spare($in['spare_id'] ?? 0); $k = (string)($in['kind'] ?? '');
      if (!in_array($k, SVC_SPARE_KINDS, true)) fail('Choose In or Adjust');
      $qty = round((float)($in['qty'] ?? 0), 3); $note = svc_txt($in['note'] ?? '', 200);
      if ($k === 'In' && ($qty <= 0 || $qty > 1000000)) fail('Say how many came in');
      if ($k === 'Adjust') { if ($qty == 0 || abs($qty) > 1000000) fail('Say how much to add (+) or take off (−)'); if ($note === '') fail('Say why the stock is adjusted'); }
      q('INSERT INTO spare_moves(spare_id,qty,kind,note,user) VALUES(?,?,?,?,?)', [(int)$sp['id'], $qty, $k, $note, $me]); $mid = (int)db()->lastInsertId();
      svc_spare_rearm($sp['id']); $stock = svc_stock($sp['id']);
      audit('svc_spare_' . strtolower($k), 'spares', (int)$sp['id'], $sp['name'] . ' · ' . ($qty > 0 ? '+' : '') . (0 + $qty) . ($note !== '' ? ' · ' . $note : ''));
      out(['id' => $mid, 'stock' => $stock, 'low' => svc_spare_low($stock, $sp['min_qty']) ? 1 : 0]);

    case 'spare_moves': /* GET spare_id: the history, newest first, with the job / ticket it was used on */
      need('service'); $sp = svc_spare($_GET['spare_id'] ?? 0);
      $rs = rows('SELECT m.id, m.qty, m.kind, m.job_id, m.note, m.user, m.created, s.ticket_id, s.report_no, s.type job_type, s.date job_date, t.no ticket_no, c.name customer_name
        FROM spare_moves m LEFT JOIN services s ON s.id=m.job_id LEFT JOIN tickets t ON t.id=s.ticket_id LEFT JOIN customers c ON c.id=t.customer_id WHERE m.spare_id=? ORDER BY m.id DESC LIMIT 1000', [(int)$sp['id']]);
      $bal = svc_stock($sp['id']);
      foreach ($rs as &$r) { foreach (['id', 'job_id', 'ticket_id'] as $x) $r[$x] = $r[$x] === null ? null : (int)$r[$x]; $r['qty'] = (float)$r['qty']; $r['balance'] = round($bal, 3); $bal -= $r['qty']; } unset($r);
      out(['spare' => svc_spare_out($sp + ['stock' => svc_stock($sp['id'])], $fin), 'rows' => $rs]);

    /* ===== generation ===== */
    case 'gen_list': /* GET low=1, q: one row per customer with readings or a finished plant */
      need('service'); $rs = svc_gen_rows();
      $q = mb_strtolower(svc_txt($_GET['q'] ?? '', 60));
      if ($q !== '') $rs = array_values(array_filter($rs, fn($r) => str_contains(mb_strtolower($r['name'] . ' ' . $r['phone'] . ' ' . $r['district']), $q)));
      $low = count(array_filter($rs, fn($r) => $r['low']));
      if (!empty($_GET['low'])) $rs = array_values(array_filter($rs, fn($r) => $r['low']));
      usort($rs, fn($x, $y) => [-$x['low'], $x['last_date'] === '' ? 1 : 0, $x['name']] <=> [-$y['low'], $y['last_date'] === '' ? 1 : 0, $y['name']]);
      $s = svc_settings();
      out(['rows' => $rs, 'low' => $low, 'units_per_kwp_day' => (float)$s['units_per_kwp_day'], 'low_pct' => (int)$s['low_pct'], 'today' => date('Y-m-d'), 'can_write' => can('service', true) ? 1 : 0, 'can_manage' => $mgr ? 1 : 0]);

    case 'gen_save': /* POST {customer_id*, date*, kwh*, confirm}: a manual meter reading. A meter going backwards against an earlier reading
                        (or past a later one) is refused with need_confirm unless confirm=1 (the meter was replaced). */
      need('service', true); $cid = (int)($in['customer_id'] ?? 0); if (!$cid || !svc_cust($cid)) fail('Choose the customer');
      $d = svc_date($in['date'] ?? ''); if ($d === '') fail('Choose the date of the reading'); if ($d > date('Y-m-d')) fail('The reading date cannot be in the future');
      $kv = str_replace(',', '', trim((string)($in['kwh'] ?? ''))); if ($kv === '' || !is_numeric($kv) || (float)$kv < 0 || (float)$kv > 1e9) fail('The meter reading must be a number of kWh');
      $kwh = round((float)$kv, 2);
      if ($x = row('SELECT id, source FROM gen_readings WHERE customer_id=? AND date=?', [$cid, $d])) fail('There is a reading on ' . date('j M Y', strtotime($d)) . ' already' . ($x['source'] === 'Job' ? ' (from a service visit)' : '') . '. Delete it first to enter a new one');
      $prev = row('SELECT date, kwh FROM gen_readings WHERE customer_id=? AND date<? ORDER BY date DESC, id DESC LIMIT 1', [$cid, $d]);
      $next = row('SELECT date, kwh FROM gen_readings WHERE customer_id=? AND date>? ORDER BY date, id LIMIT 1', [$cid, $d]);
      $why = $prev && (float)$prev['kwh'] > $kwh ? 'This is less than the reading of ' . date('j M Y', strtotime($prev['date'])) . ' (' . (0 + (float)$prev['kwh']) . ' kWh)'
        : ($next && (float)$next['kwh'] < $kwh ? 'This is more than the later reading of ' . date('j M Y', strtotime($next['date'])) . ' (' . (0 + (float)$next['kwh']) . ' kWh)' : '');
      if ($why !== '' && empty($in['confirm'])) out(['ok' => false, 'need_confirm' => 1, 'message' => $why . '. Was the meter replaced or reset?']);
      q("INSERT INTO gen_readings(customer_id,date,kwh,source,user) VALUES(?,?,?,'Manual',?)", [$cid, $d, $kwh, $me]); $id = (int)db()->lastInsertId();
      audit('svc_gen_add', 'gen_readings', $id, (row('SELECT name FROM customers WHERE id=?', [$cid])['name'] ?? '') . " · $d · $kwh kWh" . ($why !== '' ? ' · confirmed: ' . $why : ''));
      $g = svc_gen_rows(true, $cid); out(['ok' => true, 'id' => $id, 'row' => $g[0] ?? null]);

    case 'gen_history': /* GET customer_id: every reading (newest first) with units/day since the one before, and the low-generation figures */
      need('service'); $cid = (int)($_GET['customer_id'] ?? 0); $cu = svc_cust($cid); if (!$cu) fail('Customer not found', 404);
      $rs = rows('SELECT g.id, g.date, g.kwh, g.source, g.job_id, g.user, g.created, s.ticket_id, s.report_no FROM gen_readings g LEFT JOIN services s ON s.id=g.job_id WHERE g.customer_id=? ORDER BY g.date, g.id', [$cid]);
      $pv = null;
      foreach ($rs as &$r) { foreach (['id', 'job_id', 'ticket_id'] as $x) $r[$x] = $r[$x] === null ? null : (int)$r[$x]; $r['kwh'] = (float)$r['kwh'];
        $days = $pv ? svc_days_between($pv['date'], $r['date']) : 0;
        $r['days'] = $pv ? $days : null; $r['per_day'] = $pv && $days > 0 && $r['kwh'] >= $pv['kwh'] ? floor(($r['kwh'] - $pv['kwh']) / $days * 100 + 0.5) / 100 : null; $pv = $r; } unset($r);
      $g = svc_gen_rows(true, $cid);
      out(['customer' => $cu, 'rows' => array_reverse($rs), 'summary' => $g[0] ?? ['kwp' => svc_kwp($cid), 'avg' => null, 'expected' => 0, 'low' => 0, 'low_ticket' => null],
        'units_per_kwp_day' => (float)svc_settings()['units_per_kwp_day'], 'low_pct' => (int)svc_settings()['low_pct'], 'can_write' => can('service', true) ? 1 : 0, 'can_manage' => $mgr ? 1 : 0]);

    case 'gen_delete': /* POST managers {id}: a reading to the Recycle bin */
      need('service', true); if (!$mgr) fail('Only the admin or an assistant manager can delete a meter reading', 403);
      $g = row('SELECT g.* FROM gen_readings g LEFT JOIN customers c ON c.id=g.customer_id WHERE g.id=? AND ' . cust_scope('c'), [(int)($in['id'] ?? 0)]); if (!$g) fail('Reading not found', 404);
      $cn = row('SELECT name FROM customers WHERE id=?', [(int)$g['customer_id']])['name'] ?? '';
      trash_put('Meter reading', $cn . ' · ' . $g['date'] . ' · ' . (0 + (float)$g['kwh']) . ' kWh', [['gen_readings', 'id=?', [(int)$g['id']]]], [['customers', (int)$g['customer_id'], 'the customer']]);
      q('DELETE FROM gen_readings WHERE id=?', [(int)$g['id']]); audit('svc_gen_delete', 'gen_readings', (int)$g['id'], $cn . ' · ' . $g['date']); out(['ok' => true]);

    /* ===== feedback ===== */
    case 'feedback_list': /* GET rating = N (N or less), from / to (done date), q, limit: Done jobs with a rating or a comment; average, count, low (≤ 2), by stars */
      need('service'); $w = ["s.ticket_id IS NOT NULL", "s.status='Done'", "(s.rating IS NOT NULL OR COALESCE(s.feedback,'')<>'')"]; $p = [];
      $rt = (int)($_GET['rating'] ?? 0); if ($rt >= 1 && $rt <= 5) $w[] = 's.rating IS NOT NULL AND s.rating<=' . $rt;
      $dd = "COALESCE(date(s.done_at, '+330 minutes'), s.date)"; /* done_at is UTC: the day it was finished in India */
      if (($f = svc_date($_GET['from'] ?? '')) !== '') { $w[] = "$dd>=?"; $p[] = $f; }
      if (($t = svc_date($_GET['to'] ?? '')) !== '') { $w[] = "$dd<=?"; $p[] = $t; }
      $q = svc_txt($_GET['q'] ?? '', 60);
      if ($q !== '') { $l = $like($q); $w[] = "(c.name LIKE ? ESCAPE '\\' OR t.no LIKE ? ESCAPE '\\' OR s.feedback LIKE ? ESCAPE '\\' OR s.technician LIKE ? ESCAPE '\\' OR u.name LIKE ? ESCAPE '\\')"; array_push($p, $l, $l, $l, $l, $l); }
      $w[] = cust_scope('c');
      $from = 'FROM services s JOIN tickets t ON t.id=s.ticket_id LEFT JOIN customers c ON c.id=t.customer_id LEFT JOIN users u ON u.id=s.assigned_to WHERE ' . implode(' AND ', $w);
      $lim = max(1, min(2000, (int)($_GET['limit'] ?? 1000)));
      $rs = rows("SELECT s.id, s.ticket_id, s.type, s.date, s.done_at, s.report_no, s.rating, s.feedback, COALESCE(s.rating_by,'') rating_by, COALESCE(u.name, s.technician) technician, t.no ticket_no, t.customer_id, c.name customer_name, c.phone $from ORDER BY s.done_at DESC, s.id DESC LIMIT $lim", $p);
      foreach ($rs as &$r) { foreach (['id', 'ticket_id', 'customer_id', 'rating'] as $x) $r[$x] = $r[$x] === null ? null : (int)$r[$x]; $r['low'] = $r['rating'] !== null && $r['rating'] <= 2 ? 1 : 0; } unset($r);
      $st = row("SELECT COUNT(*) n, COUNT(s.rating) rated, AVG(s.rating) av, SUM(CASE WHEN s.rating<=2 THEN 1 ELSE 0 END) low $from", $p);
      $dist = array_fill(1, 5, 0); foreach (rows("SELECT s.rating r, COUNT(*) n $from AND s.rating BETWEEN 1 AND 5 GROUP BY s.rating", $p) as $x) $dist[(int)$x['r']] = (int)$x['n'];
      out(['rows' => $rs, 'count' => (int)$st['n'], 'rated' => (int)$st['rated'], 'avg' => $st['av'] === null ? null : round((float)$st['av'], 2), 'low' => (int)$st['low'], 'by_stars' => (object)$dist]);
  }
  fail('Unknown action', 404);
}
