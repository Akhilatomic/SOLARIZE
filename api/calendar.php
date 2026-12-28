<?php
// Calendar: team events + lead appointments + project start/finish dates in one place.

const EV_TYPES = ['Site visit', 'Installation', 'Follow-up', 'Meeting', 'KSEB inspection', 'Payment', 'Other'];
const EV_STATUS = ['Scheduled', 'Done', 'Cancelled'];

// Staff see their own events, events assigned to them and team-wide (unassigned) events; admin sees everything.
function ev_scope() { if (is_admin()) return '1=1'; $u = uid(); return "(e.user_id=$u OR e.user_id IS NULL OR e.created_by=$u)"; }
function ev_can_edit($e) { return is_admin() || (int)$e['created_by'] === uid() || (int)$e['user_id'] === uid() || empty($e['user_id']); }
function ev_get($id) { $e = row('SELECT e.* FROM events e WHERE e.id=? AND ' . ev_scope(), [(int)$id]); if (!$e) fail('Event not found', 404); return $e; }
function ev_dt($v, $label) {
  $v = trim((string)$v);
  if (!preg_match('/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2})?$/', $v)) fail("$label: use a valid date/time");
  return $v;
}

/* The new calendar (owner, 2026-12-25): call backs, feasibility end dates, staff leave and holidays are shown next to the events; the Team
   tab shows who is free; New event warns when the person already has a job or is on leave at that time.
   Private: a leave goes out as the person and the dates only - never its type or its reason, to nobody - and a colleague's own event,
   which staff do not see, goes out as "busy" with the time only. A Business Associate gets neither. */
const CAL_JOB_MIN = 60; /* an entry without an end time counts as one hour */
function cal_leaves($from, $to, $uf = 0) {
  return array_map(fn($l) => ['id' => (int)$l['id'], 'user_id' => (int)$l['user_id'], 'name' => $l['name'], 'from' => $l['from_date'], 'to' => $l['to_date'], 'half' => (string)$l['half']],
    rows("SELECT l.id, l.user_id, u.name, l.from_date, l.to_date, l.half FROM leaves l JOIN users u ON u.id=l.user_id WHERE u.active=1 AND l.status='Approved' AND l.from_date<=? AND l.to_date>=?" . ($uf ? ' AND l.user_id=' . (int)$uf : '') . ' ORDER BY l.from_date, u.name', [$to, $from]));
}
/* times taken by events and lead appointments: [user_id, start, end, all_day, mine (this person may see it), what] */
function cal_taken($from, $to, $skip = 0) {
  $out = [];
  foreach (rows("SELECT e.id, e.user_id, e.start, e.end, e.all_day, e.title, CASE WHEN " . ev_scope() . " THEN 1 ELSE 0 END mine FROM events e
      WHERE e.user_id IS NOT NULL AND e.status='Scheduled' AND e.id<>? AND substr(e.start,1,10)<=? AND substr(COALESCE(NULLIF(e.end,''),e.start),1,10)>=?", [(int)$skip, $to, $from]) as $e)
    $out[] = ['user_id' => (int)$e['user_id'], 'start' => $e['start'], 'end' => (string)$e['end'], 'all_day' => (int)$e['all_day'], 'mine' => (int)$e['mine'], 'what' => $e['title']];
  $see = canR_leads() ? lead_scope('l') : '0';
  foreach (rows("SELECT l.assigned_to, l.name, l.appt, l.appt_time, CASE WHEN $see THEN 1 ELSE 0 END mine FROM leads l WHERE l.assigned_to IS NOT NULL AND l.appt BETWEEN ? AND ? AND l.status<>'Lost' AND COALESCE(l.nofeas,0)=0 AND COALESCE(l.assoc_id,0)=0", [$from, $to]) as $l)
    $out[] = ['user_id' => (int)$l['assigned_to'], 'start' => $l['appt'] . ($l['appt_time'] ? 'T' . $l['appt_time'] : ''), 'end' => '', 'all_day' => $l['appt_time'] ? 0 : 1, 'mine' => (int)$l['mine'], 'what' => 'Lead appointment, ' . $l['name']];
  return $out;
}
/* [first, last) moment of an entry, as local 'Y-m-dTH:i' */
function cal_span($s, $e, $all) {
  $d = substr($s, 0, 10); $ed = $e !== '' ? substr($e, 0, 10) : $d;
  if ($all || strlen($s) <= 10) return [$d . 'T00:00', date('Y-m-d', strtotime($ed . ' +1 day')) . 'T00:00'];
  return [$s, strlen($e) > 10 && $e > $s ? $e : date('Y-m-d\TH:i', strtotime($s) + CAL_JOB_MIN * 60)];
}
/* customers whose feasibility ends between two dates: the same people as the AF column (fees/feas_left) */
function cal_feas($from, $to) {
  $days = (int)rule('feas_valid_days'); $ph = can('customers') ? 'c.phone' : "''"; $out = [];
  foreach (rows("SELECT f.customer_id, f.paid_on, c.name, $ph phone FROM fees f JOIN customers c ON c.id=f.customer_id WHERE f.kind='feasibility' AND f.paid=1 AND f.paid_on<>'' AND " . cust_scope('c') . "
      AND NOT EXISTS(SELECT 1 FROM fees r WHERE r.customer_id=f.customer_id AND r.kind='registration' AND r.paid=1)
      AND NOT EXISTS(SELECT 1 FROM projects p WHERE p.customer_id=f.customer_id AND p.stage='Project completed')") as $r) {
    try { $e = (new DateTime($r['paid_on']))->modify("+$days days")->format('Y-m-d'); } catch (Throwable $x) { continue; }
    if ($e >= $from && $e <= $to) $out[] = ['id' => (int)$r['customer_id'], 'name' => $r['name'], 'phone' => (string)$r['phone'], 'date' => $e];
  }
  return $out;
}
/* a customer or lead for the New event window */
function cal_who_row($k, $r) {
  return ['k' => $k, 'id' => (int)$r['id'], 'name' => $r['name'], 'phone' => (string)$r['phone'], 'place' => implode(', ', array_unique(array_filter([trim((string)$r['place']), trim((string)$r['town'])]))),
    'projects' => $k === 'c' && can('projects') ? rows('SELECT id, title FROM projects WHERE customer_id=? ORDER BY id DESC', [$r['id']]) : []];
}

function handle_calendar($a) {
  $in = body();
  need('calendar', in_array($a, ['save', 'delete', 'move', 'status']));
  switch ($a) {
    case 'list':
      $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from'] ?? '') ? $_GET['from'] : date('Y-m-01');
      $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to'] ?? '') ? $_GET['to'] : date('Y-m-t');
      $uf = (int)($_GET['user'] ?? 0); $extra = $uf ? ' AND e.user_id=' . $uf : '';
      $events = rows("SELECT e.*, u.name user_name, cb.name created_by_name, l.name lead_name, l.phone lead_phone, l.assigned_to lead_owner, l.location lead_loc, l.address lead_addr, l.city lead_city,
        c.name customer_name, c.phone cust_phone, c.address cust_addr, c.district cust_dist, c.owner_id cust_owner, p.title project_title
        FROM events e LEFT JOIN users u ON u.id=e.user_id LEFT JOIN users cb ON cb.id=e.created_by LEFT JOIN leads l ON l.id=e.lead_id
        LEFT JOIN customers c ON c.id=e.customer_id LEFT JOIN projects p ON p.id=e.project_id
        WHERE substr(e.start,1,10)<=? AND substr(COALESCE(NULLIF(e.end,''),e.start),1,10)>=? AND " . ev_scope() . "$extra ORDER BY e.start", [$to, $from]);
      foreach ($events as &$e) { $e['can_edit'] = ev_can_edit($e) ? 1 : 0;
        /* phone and place for the Call / WhatsApp / Map buttons: only of a lead or customer this person may open in full */
        $lok = $e['lead_id'] && canR_leads() && lead_can_write(['assigned_to' => $e['lead_owner']]); $cok = $e['customer_id'] && can('customers') && (!is_ba() || (int)$e['cust_owner'] === uid());
        $e['phone'] = (string)($cok && $e['cust_phone'] ? $e['cust_phone'] : ($lok ? $e['lead_phone'] : ''));
        $e['place'] = $cok ? implode(', ', array_filter([$e['cust_addr'], $e['cust_dist']])) : ($lok ? implode(', ', array_filter([$e['lead_loc'] ?: $e['lead_addr'], $e['lead_city']])) : '');
        unset($e['lead_phone'], $e['lead_owner'], $e['lead_loc'], $e['lead_addr'], $e['lead_city'], $e['cust_phone'], $e['cust_addr'], $e['cust_dist'], $e['cust_owner']); } unset($e);
      $appts = canR_leads() ? array_map('lead_mask', rows("SELECT l.id,l.name,l.phone,l.email,l.city,l.status,l.appt,l.appt_time,l.appt_note,l.remark,l.assigned_to,u.name owner_name FROM leads l LEFT JOIN users u ON u.id=l.assigned_to
        WHERE l.appt BETWEEN ? AND ? AND l.status<>'Lost' AND COALESCE(l.assoc_id,0)=0 AND " . lead_scope('l') . ($uf ? ' AND l.assigned_to=' . $uf : ''), [$from, $to])) : [];
      $projects = can('projects') ? rows("SELECT p.id,p.title,p.start,p.end,p.stage,p.engineer,c.name customer FROM projects p LEFT JOIN customers c ON c.id=p.customer_id
        WHERE (p.start BETWEEN ? AND ?) OR (p.end BETWEEN ? AND ?)", [$from, $to, $from, $to]) : [];
      /* Service desk visits still to do (Scheduled / In progress) on their date, read-only: they are changed on the ticket / job card */
      $jobs = can('service') && !is_ba() ? rows("SELECT s.id, s.ticket_id, s.type, s.date, s.status, s.assigned_to, COALESCE(u.name, s.technician) tech, c.name customer, c.district, c.address, " . (can('customers') ? 'c.phone' : "''") . " phone, t.no ticket_no, t.title ticket_title
        FROM services s JOIN tickets t ON t.id=s.ticket_id LEFT JOIN customers c ON c.id=t.customer_id LEFT JOIN users u ON u.id=s.assigned_to
        WHERE s.ticket_id IS NOT NULL AND s.status IN ('Scheduled','In progress') AND s.date<>'' AND s.date BETWEEN ? AND ? AND " . cust_scope('c') . ($uf ? ' AND s.assigned_to=' . $uf : '') . ' ORDER BY s.date, s.id', [$from, $to]) : [];
      foreach ($jobs as &$j) { $j['id'] = (int)$j['id']; $j['ticket_id'] = (int)$j['ticket_id']; $j['title'] = 'Service: ' . ($j['customer'] ?: $j['ticket_no']) . ' — ' . $j['type']; $j['link'] = '#/service/' . $j['ticket_id'] . '/job/' . $j['id']; } unset($j);
      $tasks = can('tasks') ? tsk_calendar($from, $to, $uf) : []; /* staff tasks with a due date, read-only (changed in the task window) */
      $cbs = canR_leads() ? array_map('lead_mask', rows("SELECT l.id,l.name,l.phone,l.city,l.location,l.status,l.callback_at,l.callback_note,l.assigned_to,u.name owner_name FROM leads l LEFT JOIN users u ON u.id=l.assigned_to
        WHERE COALESCE(l.callback_at,'')<>'' AND substr(l.callback_at,1,10) BETWEEN ? AND ? AND l.status NOT IN ('Won','Lost') AND COALESCE(l.nofeas,0)=0 AND COALESCE(l.assoc_id,0)=0 AND " . lead_scope('l') . ($uf ? ' AND l.assigned_to=' . $uf : '') . ' ORDER BY l.callback_at', [$from, $to])) : [];
      $hol = []; if (!is_ba()) foreach (hr_hol(hr_cfg()) as $d => $n) if ($d >= $from && $d <= $to) $hol[] = ['date' => $d, 'name' => $n];
      $busy = is_ba() ? [] : array_values(array_map(fn($b) => array_diff_key($b, ['mine' => 1, 'what' => 1]), array_filter(cal_taken($from, $to), fn($b) => !$b['mine'] && (!$uf || $b['user_id'] === $uf))));
      out(['callbacks' => $cbs, 'feas' => !$uf && (can('customers') || can('projects')) ? cal_feas($from, $to) : [], 'leaves' => is_ba() ? [] : cal_leaves($from, $to, $uf), 'holidays' => $hol, 'busy' => $busy, 'week_off' => is_ba() ? [] : array_map('intval', hr_cfg()['week_off']),
        'events' => $events, 'appts' => $appts, 'projects' => $projects, 'svc_jobs' => $jobs, 'tasks' => $tasks, 'users' => rows('SELECT id,name,role FROM users WHERE active=1 ORDER BY name'), 'types' => EV_TYPES]);
    /* is this person free? GET user, start, end, all_day, id (the event being changed) -> what stands in the way and who is free */
    case 'clash':
      $u = (int)($_GET['user'] ?? 0); $all = !empty($_GET['all_day']); $s = ev_dt($_GET['start'] ?? '', 'Start'); $e = trim((string)($_GET['end'] ?? '')); if ($e !== '') $e = ev_dt($e, 'End');
      [$f, $t] = cal_span($s, $e, $all); $d1 = substr($f, 0, 10); $d2 = date('Y-m-d', strtotime($t) - 60); $all = $all || strlen($s) <= 10;
      $hol = is_ba() ? [] : array_filter(hr_hol(hr_cfg()), fn($d) => $d >= $d1 && $d <= $d2, ARRAY_FILTER_USE_KEY);
      $out = ['jobs' => [], 'leave' => null, 'holiday' => $hol ? (string)reset($hol) : '', 'free' => []];
      if (!$u || is_ba()) out($out);
      $jobs = []; $off = [];
      foreach (cal_taken($d1, $d2, (int)($_GET['id'] ?? 0)) as $b) {
        if ($all && !$b['all_day']) continue; /* a job for the whole day may stand next to a short one */
        [$bf, $bt] = cal_span($b['start'], $b['end'], $b['all_day']); if ($bf < $t && $bt > $f) $jobs[$b['user_id']][] = $b;
      }
      $noon = hr_cfg()['half_after'] ?: '14:00';
      foreach (cal_leaves($d1, $d2) as $l) {
        if ($l['half'] !== '' && !$all) { [$lf, $lt] = $l['half'] === 'first' ? [$l['from'] . 'T00:00', $l['from'] . 'T' . $noon] : [$l['from'] . 'T' . $noon, $l['from'] . 'T23:59']; if (!($lf < $t && $lt > $f)) continue; }
        $off[$l['user_id']] = $l;
      }
      foreach ($jobs[$u] ?? [] as $b) $out['jobs'][] = ['time' => $b['all_day'] ? '' : substr($b['start'], 11, 5), 'date' => substr($b['start'], 0, 10), 'what' => $b['mine'] ? $b['what'] : ''];
      if (isset($off[$u])) $out['leave'] = ['from' => $off[$u]['from'], 'to' => $off[$u]['to'], 'half' => $off[$u]['half']];
      if ($out['jobs'] || $out['leave']) { /* free at that time: people with the same role first */
        $role = row('SELECT role FROM users WHERE id=?', [$u])['role'] ?? '';
        foreach (rows("SELECT id, name FROM users WHERE active=1 AND role<>'ba' AND id<>? ORDER BY CASE WHEN role=? THEN 0 WHEN role='admin' THEN 2 ELSE 1 END, name", [$u, $role]) as $x)
          if (empty($jobs[$x['id']]) && empty($off[$x['id']]) && count($out['free']) < 2) $out['free'][] = ['id' => (int)$x['id'], 'name' => $x['name']];
      }
      out($out);
    /* customer or lead for an event, by name or phone: GET q (2 letters or more), or customer_id / lead_id for one. Leads as on the Leads page: only
       the person's own (the admin: all), so a number in the unclaimed pool cannot be tried out here. */
    case 'who':
      $q = trim(mb_substr((string)($_GET['q'] ?? ''), 0, 60)); $cid = (int)($_GET['customer_id'] ?? 0); $lid = (int)($_GET['lead_id'] ?? 0); $res = [];
      if (!$cid && !$lid && mb_strlen($q) < 2) out($res);
      $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%'; $dg = preg_replace('/\D/', '', $q); $dl = strlen($dg) >= 4 ? '%' . $dg . '%' : '~';
      if (can('customers') && !$lid) foreach (rows('SELECT c.id, c.name, c.phone, c.address place, c.district town FROM customers c WHERE ' . cust_scope('c') . ' AND ' . ($cid ? 'c.id=?' : "(c.name LIKE ? ESCAPE '\\' OR REPLACE(REPLACE(c.phone,' ',''),'+','') LIKE ?)") . ' ORDER BY c.updated DESC LIMIT 6', $cid ? [$cid] : [$like, $dl]) as $r) $res[] = cal_who_row('c', $r);
      if (canR_leads() && !$cid) foreach (rows("SELECT l.id, l.name, l.phone, COALESCE(NULLIF(l.location,''), l.address) place, l.city town FROM leads l WHERE l.status NOT IN ('Won','Lost') AND COALESCE(l.assoc_id,0)=0 AND " . (is_admin() ? '1=1' : 'l.assigned_to=' . uid()) . ' AND ' . ($lid ? 'l.id=?' : "(l.name LIKE ? ESCAPE '\\' OR REPLACE(REPLACE(l.phone,' ',''),'+','') LIKE ?)") . ' ORDER BY l.updated DESC LIMIT 6', $lid ? [$lid] : [$like, $dl]) as $r) $res[] = cal_who_row('l', $r);
      out($res);
    case 'save':
      $title = trim((string)($in['title'] ?? '')); if ($title === '') fail('Title required');
      $type = in_array($in['type'] ?? '', EV_TYPES) ? $in['type'] : 'Other';
      $all = !empty($in['all_day']) ? 1 : 0;
      $start = ev_dt($in['start'] ?? '', 'Start'); $end = trim((string)($in['end'] ?? '')) !== '' ? ev_dt($in['end'], 'End') : '';
      if ($all) { $start = substr($start, 0, 10); $end = $end ? substr($end, 0, 10) : ''; }
      if ($end && $end < $start) fail('End must be after start');
      $lead = (int)($in['lead_id'] ?? 0) ?: null; if ($lead) lead_or_404($lead);
      $cust = (int)($in['customer_id'] ?? 0) ?: null; $proj = (int)($in['project_id'] ?? 0) ?: null;
      $user = (int)($in['user_id'] ?? 0) ?: null; if ($user && !row('SELECT 1 FROM users WHERE id=? AND active=1', [$user])) fail('Choose an active user');
      $status = in_array($in['status'] ?? '', EV_STATUS) ? $in['status'] : 'Scheduled';
      $v = [$title, $type, $start, $end, $all, $lead, $cust, $proj, $user, mb_substr(trim((string)($in['location'] ?? '')), 0, 200), trim((string)($in['notes'] ?? '')), $status, (int)($in['remind'] ?? 10)];
      if (!empty($in['id'])) {
        $e = ev_get($in['id']); if (!ev_can_edit($e)) fail('You can only edit your own or your team’s events', 403);
        q('UPDATE events SET title=?,type=?,start=?,end=?,all_day=?,lead_id=?,customer_id=?,project_id=?,user_id=?,location=?,notes=?,status=?,remind=?,updated=CURRENT_TIMESTAMP WHERE id=?', array_merge($v, [$e['id']]));
        audit('update', 'events', $e['id'], $title); out(['id' => (int)$e['id']]);
      }
      q('INSERT INTO events(title,type,start,end,all_day,lead_id,customer_id,project_id,user_id,location,notes,status,remind,created_by) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)', array_merge($v, [uid()]));
      $id = (int)db()->lastInsertId(); audit('create', 'events', $id, $title); out(['id' => $id]);
    case 'status':
      $e = ev_get($in['id'] ?? 0); if (!ev_can_edit($e)) fail('Not allowed', 403);
      $s = in_array($in['status'] ?? '', EV_STATUS) ? $in['status'] : 'Scheduled';
      q('UPDATE events SET status=?,updated=CURRENT_TIMESTAMP WHERE id=?', [$s, $e['id']]); audit('status', 'events', $e['id'], $s); out(['ok' => true]);
    case 'move': // drag & drop reschedule
      if (($in['kind'] ?? '') === 'appt') {
        $l = lead_or_404($in['id'] ?? 0); lead_need_write($l);
        $d = ev_dt($in['start'] ?? '', 'Date'); q('UPDATE leads SET appt=?,updated=CURRENT_TIMESTAMP WHERE id=?', [substr($d, 0, 10), $l['id']]);
        audit('reschedule', 'leads', $l['id'], substr($d, 0, 10)); out(['ok' => true]);
      }
      $e = ev_get($in['id'] ?? 0); if (!ev_can_edit($e)) fail('Not allowed', 403);
      $start = ev_dt($in['start'] ?? '', 'Start'); $end = trim((string)($in['end'] ?? '')) !== '' ? ev_dt($in['end'], 'End') : '';
      q('UPDATE events SET start=?,end=?,updated=CURRENT_TIMESTAMP WHERE id=?', [$start, $end, $e['id']]); audit('reschedule', 'events', $e['id'], $start); out(['ok' => true]);
    case 'delete':
      $e = ev_get($in['id'] ?? 0); if (!ev_can_edit($e)) fail('Not allowed', 403);
      trash_put('Calendar event', $e['title'] . ' · ' . substr($e['start'], 0, 16), [['events', 'id=?', [$e['id']]]]);
      q('DELETE FROM events WHERE id=?', [$e['id']]); audit('delete', 'events', $e['id'], $e['title']); out(['ok' => true]);
    case 'upcoming': // for reminders: my events in the next 24h
      $now = date('Y-m-d\TH:i'); $till = date('Y-m-d\TH:i', time() + 86400);
      out(rows("SELECT e.id,e.title,e.type,e.start,e.location,e.remind,e.all_day FROM events e WHERE e.status='Scheduled' AND e.all_day=0 AND e.start>=? AND e.start<=? AND " . (is_admin() ? '(e.user_id=' . uid() . ' OR e.created_by=' . uid() . ' OR e.user_id IS NULL)' : ev_scope()) . ' ORDER BY e.start', [$now, $till]));
  }
  fail('Unknown action', 404);
}
function canR_leads() { return can('leads'); }
