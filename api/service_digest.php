<?php
/* Service desk › digests (owner 2026-12-13, "build 4 and 5").
   4. The technicians' visit reminder. At the hour set in the Service desk settings (eve_hour; 6 pm unless changed, 0 = off) each person
      with visits the next day gets one bell line: "Tomorrow, Mon 14 Dec: 3 visits — …". A tap opens My jobs with tomorrow's visit list
      (PDF with the route) ready. It runs from the bell poll (svc_alerts), so it goes out at the first poll after the hour, before 10 pm.
      If nobody had the CRM open that evening, the morning (6–11 am) sends "Today, …" instead. Each visit day is covered once
      (settings k='svc_eve_for' = the last day covered). A manager can also send them at once from the settings (eve_send).
   5. The monthly report (month_report, managers): complaints logged (not the cancelled ones) and where they came from, what they were about, how many were fixed
      and how fast, how many on time, late tickets, repeat complaints, the visits and the customers' ratings per technician — with the
      month before for comparison. The page and its one-page PDF are made in the browser (sdkTab 'report', assets/app72.js). */

const SVC_EVE_HOURS = [0, 16, 17, 18, 19, 20]; /* 0 = off */
const SVC_EVE_DEFAULT = 18;
const SVC_EVE_LAST = 22; /* no evening reminder from this hour on */
const SVC_MORN = [6, 11]; /* the morning catch-up: from, till (hours) */
const SVC_DIGEST_GET = ['month_report', 'today'];
const SVC_DIGEST_ACTIONS = ['month_report', 'eve_send', 'today', 'today_seen', 'today_dismiss'];
const SVC_POP_MIN = 15; /* minutes between two pop-ups */
const SVC_POP_BACK = 7; /* a visit nobody dismissed or did keeps coming back for so many days after its date */

/* ---------- 4. the visit reminder ---------- */
/* which day to remind of now, or null: [day, 'eve' | 'morn']. $last = the last day already covered ('' = none) */
function svc_eve_plan($hour, $eveHour, $last, $today) {
  if (!(int)$eveHour) return null;
  $tomorrow = date('Y-m-d', strtotime("$today 12:00 +1 day"));
  if ($hour >= (int)$eveHour && $hour < SVC_EVE_LAST && (string)$last < $tomorrow) return [$tomorrow, 'eve'];
  if ($hour >= SVC_MORN[0] && $hour < SVC_MORN[1] && (string)$last < $today) return [$today, 'morn'];
  return null;
}
function svc_eve_hour() { $h = (int)(svc_settings()['eve_hour'] ?? SVC_EVE_DEFAULT); return in_array($h, SVC_EVE_HOURS, true) ? $h : SVC_EVE_DEFAULT; }
/* from svc_alerts (every bell poll): cheap until the hour comes */
function svc_eve_alerts() {
  $h = (int)date('G'); $eve = svc_eve_hour();
  if (!$eve || !(($h >= $eve && $h < SVC_EVE_LAST) || ($h >= SVC_MORN[0] && $h < SVC_MORN[1]))) return 0;
  $r = row("SELECT v FROM settings WHERE k='svc_eve_for'"); /* only read until there is something to send */
  if (!$r) q("INSERT OR IGNORE INTO settings(k,v) VALUES('svc_eve_for','')"); $last = (string)($r['v'] ?? '');
  $p = svc_eve_plan($h, $eve, $last, date('Y-m-d')); if (!$p) return 0;
  if (!q("UPDATE settings SET v=? WHERE k='svc_eve_for' AND v=?", [$p[0], $last])->rowCount()) return 0; /* another request is sending them */
  return svc_eve_send($p[0], $p[1])['people'];
}
/* the open visits of $day given to someone, by person (the same visits as their visit list, service/visit_list); each person's bell line,
   with the day kept as 20261214 in ref_id for the tap (SVC.eveDay). Returns {people, visits} */
function svc_eve_send($day, $kind) {
  $open = "s.status IN ('Scheduled','In progress') AND s.ticket_id IS NOT NULL";
  $rs = rows("SELECT s.id, s.assigned_to, s.type, c.name, c.district FROM services s LEFT JOIN customers c ON c.id=s.customer_id
    JOIN users u ON u.id=s.assigned_to AND u.active=1 AND COALESCE(u.deleted,0)=0 WHERE $open AND s.date=? ORDER BY s.assigned_to, c.district, c.name", [$day]);
  $by = []; foreach ($rs as $r) $by[(int)$r['assigned_to']][] = $r;
  $od = []; foreach (rows("SELECT s.assigned_to u, COUNT(*) n FROM services s WHERE $open AND s.assigned_to IS NOT NULL AND COALESCE(s.date,'')<>'' AND s.date<? GROUP BY s.assigned_to", [date('Y-m-d')]) as $r) $od[(int)$r['u']] = (int)$r['n']; /* overdue = before today, as in My jobs */
  $when = ($kind === 'eve' ? 'Tomorrow' : 'Today') . ', ' . date('D j M', strtotime("$day 12:00"));
  foreach ($by as $u => $vs) {
    $n = count($vs); $names = array_map(fn($v) => trim(($v['name'] ?? '') . ((string)($v['district'] ?? '') !== '' ? ', ' . $v['district'] : '')), array_slice($vs, 0, 2));
    $txt = "$when: $n visit" . ($n === 1 ? '' : 's') . ' — ' . implode('; ', $names) . ($n > 2 ? ' and ' . ($n - 2) . ' more' : '')
      . (($od[$u] ?? 0) ? ' · ' . $od[$u] . ' overdue still open' : '') . '. Tap for the list and the route.';
    notif_add($u, $kind === 'eve' ? 'svc_eve' : 'svc_morn', mb_substr($txt, 0, 200), ['ref_id' => (int)str_replace('-', '', $day)]);
  }
  return ['people' => count($by), 'visits' => count($rs)];
}

/* ---------- 5. the monthly report ---------- */
function svc_rep_month($m) { return preg_match('/^(20\d\d)-(0[1-9]|1[0-2])$/', (string)$m) ? (string)$m : date('Y-m'); }
function svc_rep_bounds($m) { $a = "$m-01"; return [$a, date('Y-m-t', strtotime("$a 12:00"))]; }
function svc_rep_prev($m) { return date('Y-m', strtotime("$m-01 12:00 -1 month")); }
/* the month's numbers; $full = also the lists (the month before needs only the numbers) */
function svc_rep_stats($m, $full = true) {
  [$a, $b] = svc_rep_bounds($m); $sc = cust_scope('c'); $now = svc_now();
  $cd = "date(t.created, '+330 minutes')"; $fx = 'COALESCE(t.resolved_at, t.closed_at)'; $fd = "date($fx, '+330 minutes')"; $fl = "substr(datetime($fx, '+330 minutes'), 1, 16)";
  $sd = "COALESCE(date(s.done_at, '+330 minutes'), s.date)"; /* done_at is UTC: the day it was finished in India */
  $T = "FROM tickets t LEFT JOIN customers c ON c.id=t.customer_id LEFT JOIN users u ON u.id=t.assigned_to WHERE $sc";
  $o = ['month' => $m, 'from' => $a, 'to' => $b];
  $src = []; foreach (rows("SELECT t.source k, COUNT(*) n $T AND t.status<>'Cancelled' AND $cd BETWEEN ? AND ? GROUP BY t.source ORDER BY n DESC, t.source", [$a, $b]) as $r) $src[$r['k'] !== '' ? $r['k'] : 'Not set'] = (int)$r['n'];
  $o['amc'] = (int)($src['AMC'] ?? 0); $o['complaints'] = array_sum($src) - $o['amc'];
  $fix = rows("SELECT (julianday($fx) - julianday(t.created)) * 24 h, CASE WHEN t.due_by<>'' AND $fl <= t.due_by THEN 1 ELSE 0 END ontime
    $T AND t.source<>'AMC' AND t.status IN ('Resolved','Closed') AND $fx IS NOT NULL AND $fd BETWEEN ? AND ?", [$a, $b]);
  $hs = array_map(fn($r) => max(0, (float)$r['h']), $fix); sort($hs); $n = count($hs);
  $o['fixed'] = $n; $o['ontime'] = (int)array_sum(array_column($fix, 'ontime'));
  $o['avg_h'] = $n ? round(array_sum($hs) / $n, 1) : null;
  $o['median_h'] = $n ? round($n % 2 ? $hs[intdiv($n, 2)] : ($hs[$n / 2 - 1] + $hs[$n / 2]) / 2, 1) : null;
  $lateW = "t.source<>'AMC' AND t.status<>'Cancelled' AND t.due_by<>'' AND substr(t.due_by,1,10) BETWEEN ? AND ? AND (($fx IS NOT NULL AND t.status IN ('Resolved','Closed') AND $fl > t.due_by) OR (NOT t.status IN ('Resolved','Closed') AND t.due_by < ?))";
  $o['late'] = (int)row("SELECT COUNT(*) n $T AND $lateW", [$a, $b, $now])['n'];
  $o['open_end'] = (int)row("SELECT COUNT(*) n $T AND t.source<>'AMC' AND t.status<>'Cancelled' AND $cd <= ? AND NOT (t.status IN ('Resolved','Closed') AND $fx IS NOT NULL AND $fd <= ?)", [$b, $b])['n'];
  $rep = rows("SELECT t.id, t.no, t.title, t.created, c.name, s.id job_id, s.ticket_id job_ticket, s.date, s.done_at, s.type, s.assigned_to, COALESCE(uu.name, NULLIF(s.technician,''), 'Not given') tech
    FROM tickets t LEFT JOIN customers c ON c.id=t.customer_id JOIN services s ON s.id=t.repeat_job LEFT JOIN users uu ON uu.id=s.assigned_to WHERE $sc AND COALESCE(t.repeat_job,0)>0 AND $cd BETWEEN ? AND ? ORDER BY t.id", [$a, $b]);
  $o['repeats'] = count($rep);
  $vis = rows("SELECT s.assigned_to uid, COALESCE(uu.name, NULLIF(s.technician,''), 'Not given') tname, COUNT(*) visits, COUNT(s.rating) rated, AVG(s.rating) avg,
      SUM(CASE WHEN s.rating IS NOT NULL AND s.rating<=2 THEN 1 ELSE 0 END) low, SUM(CASE WHEN COALESCE(s.rating_by,'')='customer' THEN 1 ELSE 0 END) phone
    FROM services s JOIN tickets t ON t.id=s.ticket_id LEFT JOIN customers c ON c.id=t.customer_id LEFT JOIN users uu ON uu.id=s.assigned_to
    WHERE $sc AND s.status='Done' AND $sd BETWEEN ? AND ? GROUP BY s.assigned_to, tname ORDER BY visits DESC, tname", [$a, $b]);
  $o['visits'] = (int)array_sum(array_column($vis, 'visits')); $o['rated'] = (int)array_sum(array_column($vis, 'rated'));
  $o['avg_rating'] = $o['rated'] ? round(array_sum(array_map(fn($r) => (float)$r['avg'] * (int)$r['rated'], $vis)) / $o['rated'], 2) : null;
  $o['low'] = (int)array_sum(array_column($vis, 'low'));
  if (!$full) return $o;
  $o['sources'] = array_map(fn($k, $v) => ['k' => $k, 'n' => $v], array_keys($src), array_values($src));
  $o['categories'] = array_map(fn($r) => ['k' => $r['k'], 'n' => (int)$r['n']], rows("SELECT CASE WHEN t.category='' THEN 'Not set' ELSE t.category END k, COUNT(*) n $T AND t.source<>'AMC' AND t.status<>'Cancelled' AND $cd BETWEEN ? AND ? GROUP BY k ORDER BY n DESC, k", [$a, $b]));
  $o['types'] = array_map(fn($r) => ['k' => $r['k'], 'n' => (int)$r['n']], rows("SELECT CASE WHEN COALESCE(s.type,'')='' THEN 'Visit' ELSE s.type END k, COUNT(*) n FROM services s JOIN tickets t ON t.id=s.ticket_id LEFT JOIN customers c ON c.id=t.customer_id WHERE $sc AND s.status='Done' AND $sd BETWEEN ? AND ? GROUP BY k ORDER BY n DESC, k", [$a, $b]));
  $back = []; foreach ($rep as $r) { $k = (int)$r['assigned_to'] . '|' . $r['tech']; $back[$k] = ($back[$k] ?? 0) + 1; }
  $o['techs'] = array_map(function ($r) use (&$back) { $k = (int)$r['uid'] . '|' . $r['tname']; $cb = $back[$k] ?? 0; unset($back[$k]);
    return ['name' => $r['tname'], 'visits' => (int)$r['visits'], 'rated' => (int)$r['rated'], 'avg' => $r['avg'] === null ? null : round((float)$r['avg'], 2), 'low' => (int)$r['low'], 'phone' => (int)$r['phone'], 'back' => $cb]; }, $vis);
  foreach ($back as $k => $cb) $o['techs'][] = ['name' => explode('|', $k, 2)[1], 'visits' => 0, 'rated' => 0, 'avg' => null, 'low' => 0, 'phone' => 0, 'back' => $cb]; /* came back on an earlier month's visit */
  $o['repeat_rows'] = array_map(function ($r) { $day = substr(svc_local($r['created']), 0, 10); $vd = (string)$r['date'] !== '' ? $r['date'] : substr((string)$r['done_at'], 0, 10);
    return ['id' => (int)$r['id'], 'no' => $r['no'], 'title' => $r['title'], 'customer' => (string)$r['name'], 'day' => $day, 'visit_day' => $vd, 'days' => max(0, (int)round((strtotime("$day 12:00") - strtotime("$vd 12:00")) / 86400)), 'type' => (string)$r['type'], 'tech' => (string)$r['tech'], 'job_id' => (int)$r['job_id'], 'job_ticket' => (int)$r['job_ticket']]; }, $rep);
  $o['late_rows'] = array_map(fn($r) => ['id' => (int)$r['id'], 'no' => $r['no'], 'title' => $r['title'], 'customer' => (string)$r['name'], 'due_by' => $r['due_by'], 'fixed' => $r['fx'] ? svc_local($r['fx']) : '', 'tech' => (string)$r['tech']],
    rows("SELECT t.id, t.no, t.title, t.due_by, CASE WHEN t.status IN ('Resolved','Closed') THEN $fx END fx, c.name, COALESCE(u.name,'') tech $T AND $lateW ORDER BY t.due_by LIMIT 50", [$a, $b, $now]));
  return $o;
}
/* the months there is something to show for, newest first (at most 24) */
function svc_rep_months() {
  $first = (string)(row("SELECT MIN(date(created, '+330 minutes')) d FROM tickets")['d'] ?? '') ?: date('Y-m-d');
  $out = []; $m = date('Y-m'); $stop = max(substr($first, 0, 7), date('Y-m', strtotime(date('Y-m-01') . ' -23 months')));
  while ($m >= $stop && count($out) < 24) { $out[] = $m; $m = svc_rep_prev($m); }
  return $out;
}

/* ---------- the pop-up on the visit's day (owner, 2026-12-25) ----------
   On the scheduled date of a ticket a pop-up comes every 15 minutes until the person dismisses it. Who gets it: the technician of the visit
   (or of the ticket) and whoever made the ticket; when it is given to nobody, the service managers. It ends by itself once the visit is
   started, done or cancelled or the ticket is finished; a new date brings it back. The person who made a ticket is left alone for the first
   15 minutes. Kept per person in settings svcpop_<user id> {seen, dis: {ticket id: date}}, so phone and computer agree. */
function svc_today_rows($uid) {
  $td = date('Y-m-d'); $from = date('Y-m-d', strtotime("$td 12:00 -" . SVC_POP_BACK . ' days')); $mgr = svc_manager() ? 1 : 0; $out = [];
  $live = "t.status NOT IN ('Resolved','Closed','Cancelled')"; $cols = 't.id id, t.no, t.title, t.category, t.priority, t.created_by, t.created, c.name customer, c.phone, c.address, c.district';
  $rs = rows("SELECT $cols, s.date date, s.type type, COALESCE(s.assigned_to, t.assigned_to) who FROM services s JOIN tickets t ON t.id=s.ticket_id LEFT JOIN customers c ON c.id=t.customer_id
      WHERE s.status='Scheduled' AND s.date BETWEEN ? AND ? AND $live
    UNION ALL SELECT $cols, t.visit_date date, '' type, t.assigned_to who FROM tickets t LEFT JOIN customers c ON c.id=t.customer_id
      WHERE t.status IN ('Open','Assigned','Visit scheduled') AND t.visit_date BETWEEN ? AND ? AND NOT EXISTS(SELECT 1 FROM services s WHERE s.ticket_id=t.id AND s.status<>'Cancelled')
    ORDER BY date DESC, id", [$from, $td, $from, $td]);
  foreach ($rs as $r) {
    $who = (int)$r['who']; $made = (int)$r['created_by'] === $uid;
    if ($who !== $uid && !$made && !(!$who && $mgr)) continue;
    if ($made && strtotime($r['created'] . ' UTC') > time() - SVC_POP_MIN * 60) continue;
    if (isset($out[(int)$r['id']])) continue; /* one line per ticket */
    $out[(int)$r['id']] = ['id' => (int)$r['id'], 'no' => $r['no'], 'title' => $r['title'] !== '' ? $r['title'] : $r['category'], 'type' => $r['type'], 'priority' => $r['priority'], 'date' => $r['date'], 'days' => (int)round((strtotime("$td 12:00") - strtotime($r['date'] . ' 12:00')) / 86400),
      'customer' => (string)$r['customer'], 'phone' => (string)$r['phone'], 'place' => implode(', ', array_filter([trim((string)$r['address']), trim((string)$r['district'])])), 'mine' => $who === $uid ? 1 : 0, 'who' => $who ? owner_name($who) : ''];
  }
  return array_values($out);
}
function svc_pop_get() { $s = kv_get('svcpop_' . uid(), []); return ['seen' => (int)($s['seen'] ?? 0), 'dis' => (array)($s['dis'] ?? [])]; }

function svc_digest_handle($a, $in) {
  switch ($a) {
    case 'today': /* GET: this person's visits to be reminded of now */
      need('service'); if (is_ba()) out(['rows' => [], 'seen' => 0, 'every' => SVC_POP_MIN * 60, 'now' => time()]);
      $st = svc_pop_get(); $rs = array_values(array_filter(svc_today_rows(uid()), fn($r) => ($st['dis'][$r['id']] ?? '') !== $r['date']));
      out(['rows' => $rs, 'seen' => $st['seen'], 'every' => SVC_POP_MIN * 60, 'now' => time()]);
    case 'today_seen': /* POST: shown or closed — the next one 15 minutes from now, on every device */
      need('service'); $st = svc_pop_get(); $st['seen'] = time(); kv_set('svcpop_' . uid(), $st); out(['ok' => true]);
    case 'today_dismiss': /* POST {ids: [ticket id, …]}: no more pop-ups for these visits, unless they get a new date */
      need('service'); $st = svc_pop_get(); $ids = array_map('intval', (array)($in['ids'] ?? []));
      foreach (svc_today_rows(uid()) as $r) if (in_array($r['id'], $ids, true)) $st['dis'][$r['id']] = $r['date'];
      $old = date('Y-m-d', strtotime('-' . (SVC_POP_BACK + 1) . ' days')); $st['dis'] = array_filter($st['dis'], fn($d) => $d >= $old); /* forget the old ones */
      kv_set('svcpop_' . uid(), $st); out(['ok' => true]);
    case 'month_report': /* GET month = YYYY-MM (default this month): managers */
      need('service'); if (!svc_manager()) fail('Only the admin or an assistant manager can see the monthly report', 403);
      $m = svc_rep_month($_GET['month'] ?? ''); $co = function_exists('acc_company') ? acc_company() : [];
      out(['month' => $m, 'today' => date('Y-m-d'), 'months' => svc_rep_months(), 'stats' => svc_rep_stats($m), 'prev' => svc_rep_stats(svc_rep_prev($m), false),
        'repeat_days' => SVC_REPEAT_DAYS, 'company' => ['name' => (string)($co['name'] ?? ''), 'address' => (string)($co['address'] ?? ''), 'phone' => (string)($co['phone'] ?? ''), 'email' => (string)($co['email'] ?? ''), 'gstin' => (string)($co['gstin'] ?? '')]]);

    case 'eve_send': /* POST {day: 'today' | 'tomorrow'}: managers — send the visit reminders now (they are sent by themselves at the hour) */
      need('service', true); if (!svc_manager()) fail('Only the admin or an assistant manager can send the reminders', 403);
      $tm = ($in['day'] ?? 'tomorrow') !== 'today'; $day = $tm ? date('Y-m-d', strtotime('tomorrow 12:00')) : date('Y-m-d');
      $r = svc_eve_send($day, $tm ? 'eve' : 'morn');
      if (!$r['people']) fail('No open visits are given to anyone for ' . ($tm ? 'tomorrow' : 'today'));
      q("INSERT OR IGNORE INTO settings(k,v) VALUES('svc_eve_for','')"); q("UPDATE settings SET v=? WHERE k='svc_eve_for' AND v<?", [$day, $day]); /* the hour does not send them again */
      audit('svc_eve_send', 'services', null, ($tm ? 'Tomorrow' : 'Today') . "’s visit reminders: {$r['visits']} visits, {$r['people']} people");
      out(['ok' => true] + $r + ['day' => $day]);
  }
}
