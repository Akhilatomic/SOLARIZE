<?php
/* Service desk › visit quality (owner 2026-12-13, "build 1 and 3").
   1. The customer rates the visit from the phone. Each finished visit gets its own link /r/<code> (services.rate_key, made when the job is
      finished or first opened Done). The page needs no sign-in and shows only the visit (day, type, technician, ticket no.) with 5 stars
      and a comment box. The rating goes on the job (rating, feedback, rating_by = 'customer', rated_at): the timeline says so, the
      technician of the visit gets a bell, a rating of 2 or less tells the managers (svc_rating_check). The customer can change it for
      SVC_RATE_DAYS days after the visit; the staff cannot change a rating the customer gave (job_update drops it).
      The link goes out in the report's "Share on WhatsApp" text, by "Ask the customer" on the job card (WhatsApp / copy), on the QR sticker
      page (the newest visit of the last SVC_RATE_DAYS days that the customer has not rated) and by the automatic WhatsApp 'rate_link'
      (api/service_wa.php: when that one is on, it is sent instead of 'feedback_request').
   2. Repeat complaints: a new ticket within SVC_REPEAT_DAYS days of a finished visit for the same customer (not an AMC ticket, not a
      cleaning or AMC-visit category) is marked with that visit (tickets.repeat_job): the ticket says "Repeat", the managers get a bell,
      the list has a Repeat tag and filter. A manager can say "Not a repeat" (repeat_job = 0: kept, so it is not marked again).
   Limits on the public page: 60 page loads an hour from one connection; 5 ratings a day per link and 20 an hour from one connection. */

const SVC_RATE_DAYS = 30;
const SVC_REPEAT_DAYS = 30;
const SVC_REPEAT_SKIP = ['Cleaning request', 'AMC visit']; /* categories that are not a complaint about the work */
const SVC_RATE_WORDS = [1 => 'Very bad', 2 => 'Bad', 3 => 'Okay', 4 => 'Good', 5 => 'Excellent'];
const SVC_RATE_LIMITS = ['page' => [60, 3600], 'post' => [5, 86400], 'postip' => [20, 3600]];

function svc_quality_upgrade($db) {
  $col = function ($t, array $cols) use ($db) { $have = array_column($db->query("PRAGMA table_info($t)")->fetchAll(), 'name');
    foreach ($cols as $c => $def) if (!in_array($c, $have, true)) {
      try { $db->exec("ALTER TABLE $t ADD COLUMN $c $def"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } } };
  $col('services', ['rate_key' => 'TEXT', 'rating_by' => "TEXT DEFAULT ''", 'rated_at' => 'TEXT']);
  $col('tickets', ['repeat_job' => 'INTEGER']);
  $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS svc_rate_key ON services(rate_key)');
  $db->exec('CREATE TABLE IF NOT EXISTS pub_hits(k TEXT PRIMARY KEY, n INTEGER DEFAULT 0, since INTEGER DEFAULT 0)');
  $db->exec("INSERT OR REPLACE INTO settings(k,v) VALUES('svc_quality_v1','1')");
}
function svc_quality_ready() { static $ok = false; if ($ok) return; $ok = true; if (!row("SELECT 1 FROM settings WHERE k='svc_quality_v1'")) svc_quality_upgrade(db()); }
/* a timeline line that is not a signed-in user's */
function svc_sys_log($tid, $kind, $text, $user = 'System') { q('INSERT INTO ticket_log(ticket_id,kind,text,user_id,user) VALUES(?,?,?,?,?)', [(int)$tid, $kind, mb_substr((string)$text, 0, 1000), null, $user]); }
/* the day of a visit: its date, else the day it was finished */
const SVC_VISIT_DAY = "COALESCE(NULLIF(s.date,''), substr(s.done_at,1,10))";
function svc_visit_day(array $j) { return (string)($j['date'] ?? '') !== '' ? (string)$j['date'] : substr((string)($j['done_at'] ?? ''), 0, 10); }

/* ---------- 1. the rating link ---------- */
function svc_rate_key($jid) {
  $k = (string)(row('SELECT rate_key FROM services WHERE id=?', [(int)$jid])['rate_key'] ?? '');
  if ($k !== '') return $k;
  for ($i = 0; $i < 20; $i++) { $k = svc_qr_new(); /* the sticker's letters: no 0 / O, 1 / I / L */
    try { if (q("UPDATE services SET rate_key=? WHERE id=? AND COALESCE(rate_key,'')=''", [$k, (int)$jid])->rowCount()) return $k; }
    catch (PDOException $e) { continue; } /* the same code already on another visit: another one */
    return (string)(row('SELECT rate_key FROM services WHERE id=?', [(int)$jid])['rate_key'] ?? ''); } /* someone else just made it */
  return '';
}
function svc_pub_base() {
  $h = preg_replace('/[^a-z0-9.:\[\]-]/i', '', (string)($_SERVER['HTTP_HOST'] ?? '')) ?: 'localhost';
  $s = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https' || str_ends_with($h, 'jasper.solar');
  return ($s ? 'https' : 'http') . '://' . $h;
}
function svc_rate_url($k) { return svc_pub_base() . '/r/' . $k; }
/* a link from one public page to another: the short form when this page was reached by its short link (the rewrite is there), else api.php */
function svc_rate_href($k) { return preg_match('#/[sr]/[A-Za-z0-9]+/?$#', strtok((string)($_SERVER['REQUEST_URI'] ?? ''), '?')) ? '/r/' . $k : 'api.php?m=rate&k=' . rawurlencode($k); }
function svc_rate_open(array $j) { return $j['status'] === 'Done' && svc_visit_day($j) >= date('Y-m-d', strtotime('-' . SVC_RATE_DAYS . ' days')); }
/* for the job card: the link, and whether the customer can still use it */
function svc_rate_info(array $j) {
  if ($j['status'] !== 'Done') return null;
  $k = (string)($j['rate_key'] ?? '') ?: svc_rate_key((int)$j['id']);
  return ['url' => svc_rate_url($k), 'open' => svc_rate_open($j) ? 1 : 0, 'days' => SVC_RATE_DAYS];
}
/* the newest finished visit of the last SVC_RATE_DAYS days that the customer has not rated (for the QR sticker page), with its key */
function svc_rate_pending($cid) {
  svc_quality_ready();
  $j = row("SELECT s.id, s.date, s.done_at, s.status, s.type, s.rate_key FROM services s JOIN tickets t ON t.id=s.ticket_id WHERE t.customer_id=? AND s.status='Done'
    AND COALESCE(s.rating_by,'')<>'customer' AND " . SVC_VISIT_DAY . ' >= ? ORDER BY ' . SVC_VISIT_DAY . ' DESC, s.id DESC LIMIT 1', [(int)$cid, date('Y-m-d', strtotime('-' . SVC_RATE_DAYS . ' days'))]);
  if (!$j) return null;
  if ((string)$j['rate_key'] === '') $j['rate_key'] = svc_rate_key((int)$j['id']);
  return $j['rate_key'] !== '' ? $j : null;
}

/* the public page: GET shows it, POST saves the rating (routed from api.php before the sign-in check, like the QR sticker page) */
function handle_rate_public() {
  session_write_close(); $_SESSION = []; /* staff signed in on this phone stay signed in, and nothing here acts as them */
  svc_qr_ready(); svc_quality_ready(); svc_pub_headers();
  $co = svc_company_out(); $ip = 'rt:' . client_ip(); $foot = 'This page is only for this one service visit.';
  $k = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($_GET['k'] ?? '')));
  if (!svc_qr_hit($ip, ...SVC_RATE_LIMITS['page'])) svc_qr_msg(429, $co, 'Please try a little later', 'Too many tries from this connection. Try again in an hour, or call us.', $foot);
  $j = strlen($k) === SVC_QR_LEN ? row('SELECT s.id, s.ticket_id, s.date, s.done_at, s.type, s.status, s.technician, s.assigned_to, s.rating, s.feedback, s.rating_by, s.report_no,
      t.no, t.customer_id, c.name FROM services s JOIN tickets t ON t.id=s.ticket_id LEFT JOIN customers c ON c.id=t.customer_id WHERE s.rate_key=?', [$k]) : null;
  if (!$j || $j['status'] !== 'Done') svc_qr_msg(404, $co, 'This link is not active', 'Please call us if you want to tell us about our visit.', $foot);
  $open = svc_rate_open($j); $mine = $j['rating_by'] === 'customer';
  $v = ['r' => $mine ? (int)$j['rating'] : 0, 'msg' => $mine ? (string)$j['feedback'] : '']; $err = '';
  if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $open) {
    if (trim((string)($_POST['website'] ?? '')) !== '') svc_rate_back($k); /* the hidden box: only a robot fills it */
    $v = ['r' => (int)($_POST['r'] ?? 0), 'msg' => svc_txt(preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/u', '', (string)($_POST['msg'] ?? '')), 1000)];
    if ($v['r'] < 1 || $v['r'] > 5) $err = 'Please tap a star to rate our visit.';
    else {
      if (!svc_qr_hit('rtk:' . $k, ...SVC_RATE_LIMITS['post']) || !svc_qr_hit($ip . ':post', ...SVC_RATE_LIMITS['postip']))
        svc_qr_msg(429, $co, 'We already have your rating', 'Thank you. Please call us if you want to tell us more.', $foot);
      svc_rate_save($j, $v['r'], $v['msg']);
      svc_rate_back($k);
    }
  }
  svc_rate_form($co, $j, $open, $v, $err, !empty($_GET['sent']), $foot);
}
function svc_rate_save(array $j, $r, $msg) {
  $again = $j['rating_by'] === 'customer';
  /* an empty comment keeps what the staff wrote from the customer's words; the customer's own comment can be emptied by them */
  q("UPDATE services SET rating=?, feedback=CASE WHEN ?='' AND COALESCE(rating_by,'')<>'customer' THEN feedback ELSE ? END, rating_by='customer', rated_at=CURRENT_TIMESTAMP WHERE id=?", [$r, $msg, $msg, (int)$j['id']]);
  $say = "$r of 5" . ((string)$j['report_no'] !== '' ? ' · ' . $j['report_no'] : '') . ($msg !== '' ? ' — “' . mb_substr($msg, 0, 300) . '”' : '');
  svc_sys_log($j['ticket_id'], 'rating', ($again ? 'The customer changed the rating to ' : 'The customer rated the visit ') . $say, 'Customer (rating link)');
  $GLOBALS['ALOG_SYS'] = true; /* the audit line is the system's, not a signed-in user's */
  audit('svc_rate', 'services', (int)$j['id'], $j['no'] . ' · ' . ($j['name'] ?? '') . " · $r of 5 from the customer's phone");
  svc_rating_check($j['id']); /* 2 or less: the managers hear (api/service_more.php) */
  if ((int)$j['assigned_to']) notif_add((int)$j['assigned_to'], 'svc_rated', mb_substr(((string)$j['name'] !== '' ? $j['name'] : 'The customer') . ' rated your visit ' . $say . ' · ' . $j['no'], 0, 200),
    ['service_id' => (int)$j['ticket_id'], 'customer_id' => (int)$j['customer_id']]);
}
function svc_rate_back($k) {
  $path = strtok((string)($_SERVER['REQUEST_URI'] ?? ''), '?');
  header('Location: ' . (preg_match('#/r/[A-Za-z0-9]+/?$#', $path) ? $path . '?sent=1' : 'api.php?m=rate&k=' . rawurlencode($k) . '&sent=1'), true, 303); exit;
}
const SVC_RATE_CSS = '.vt{font-weight:700;font-size:17px;margin:0 0 4px}.yr{margin:12px 0 0;font-weight:600}.yr .s{color:#f5a400;letter-spacing:2px;margin-right:6px}'
  . '.vh{position:absolute!important;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}'
  . '.sr{position:relative;display:flex;flex-direction:row-reverse;justify-content:center;gap:2px;margin:16px 0 2px}'
  . '.sr input{position:absolute;opacity:0;width:1px;height:1px;margin:0}'
  . '.sr label{font-size:48px;line-height:1;color:#d2d2d7;cursor:pointer;padding:2px 5px;border-radius:12px;user-select:none;-webkit-tap-highlight-color:transparent}'
  . '.sr input:checked~label{color:#f5a400}.sr input:focus-visible+label{outline:3px solid rgba(0,113,227,.35)}'
  . '@media (hover:hover){.sr label:hover,.sr label:hover~label{color:#ffc94d}}'
  . '.sw{text-align:center;font-weight:600;min-height:24px;margin:0;color:#6e6e73}.sw span{display:none}.sw .w0{display:inline}'
  . '.stars:has(input:checked) .w0{display:none}'
  . '.stars:has(#r1:checked) .w1,.stars:has(#r2:checked) .w2,.stars:has(#r3:checked) .w3,.stars:has(#r4:checked) .w4,.stars:has(#r5:checked) .w5{display:inline;color:#1d1d1f}';
function svc_rate_form(array $co, array $j, $open, array $v, $err, $sent, $foot) {
  $e = 'svc_qr_e'; $day = svc_visit_day($j); $by = svc_uname($j['assigned_to']) ?: trim((string)$j['technician']);
  $mine = $j['rating_by'] === 'customer'; $r = (int)$j['rating']; $h = '';
  if ($sent && $mine) $h .= '<div class="c ok" role="status"><b>Thank you for rating our visit.</b>' . ($r <= 2 ? 'We are sorry it did not go well. Our manager will look into it.' : 'It helps our team do better.') . '</div>';
  $h .= '<div class="c"><h2>Your service visit</h2><p class="vt">' . $e(date('l, j M Y', strtotime("$day 12:00"))) . '</p><div class="pl">'
    . ((string)$j['type'] !== '' ? '<span>' . $e($j['type']) . '</span>' : '') . ($by !== '' ? '<span>Technician: <b>' . $e($by) . '</b></span>' : '') . '<span>Complaint ' . $e($j['no']) . '</span></div>'
    . ($mine && $r ? '<p class="yr"><span class="s" aria-hidden="true">' . str_repeat('★', $r) . '<span style="color:#d2d2d7">' . str_repeat('★', 5 - $r) . '</span></span>You rated it ' . $r . ' of 5 · ' . $e(SVC_RATE_WORDS[$r] ?? '') . '</p>' : '') . '</div>';
  if (!$open) {
    $h .= '<div class="c"><h1>Rating is closed</h1><p class="m">A visit can be rated for ' . SVC_RATE_DAYS . ' days. Please call us to tell us about it.</p></div>';
    svc_qr_html($co, 'Rate our visit', $h, 200, $foot, SVC_RATE_CSS);
  }
  $h .= '<form class="c" method="post" autocomplete="off">' . ($err !== '' ? '<div class="err" role="alert">' . $e($err) . '</div>' : '')
    . '<h1>' . ($mine ? 'Change your rating' : 'How was our visit?') . '</h1><p class="m">Tap a star: 1 is very bad, 5 is excellent.</p>'
    . '<fieldset class="stars"><legend class="vh">Your rating</legend><div class="sr">';
  for ($n = 5; $n >= 1; $n--) $h .= '<input type="radio" id="r' . $n . '" name="r" value="' . $n . '" required' . ($v['r'] === $n ? ' checked' : '') . '>'
    . '<label for="r' . $n . '" title="' . $e(SVC_RATE_WORDS[$n]) . '"><span class="vh">' . $n . ' of 5, ' . $e(SVC_RATE_WORDS[$n]) . '</span><span aria-hidden="true">★</span></label>';
  $h .= '</div><p class="sw" aria-hidden="true"><span class="w0">Not rated yet</span>';
  foreach (SVC_RATE_WORDS as $n => $w) $h .= '<span class="w' . $n . '">' . $e($w) . '</span>';
  $h .= '</p></fieldset><label class="f" for="msg">Anything to tell us? <span>· optional</span></label>'
    . '<textarea id="msg" name="msg" maxlength="1000" placeholder="What went well, or what we should do better">' . $e($v['msg']) . '</textarea>'
    . '<div class="hp" aria-hidden="true"><label>Leave this empty <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>'
    . '<button type="submit">' . ($mine ? 'Save my rating' : 'Send rating') . '</button></form>';
  svc_qr_html($co, 'Rate our visit', $h, 200, $foot, SVC_RATE_CSS);
}

/* ---------- 2. repeat complaints ---------- */
/* the newest finished visit for this customer within SVC_REPEAT_DAYS days of $day, on another ticket */
function svc_repeat_find($cid, $tid, $day) {
  return row('SELECT s.id, s.ticket_id, s.date, s.done_at, s.type, s.technician, s.assigned_to, s.report_no, t.no FROM services s JOIN tickets t ON t.id=s.ticket_id
    WHERE t.customer_id=? AND s.status=\'Done\' AND s.ticket_id<>? AND ' . SVC_VISIT_DAY . ' >= ? AND ' . SVC_VISIT_DAY . ' <= ? ORDER BY ' . SVC_VISIT_DAY . ' DESC, s.id DESC LIMIT 1',
    [(int)$cid, (int)$tid, date('Y-m-d', strtotime("$day -" . SVC_REPEAT_DAYS . ' days')), $day]) ?: null;
}
/* "9 days after the visit on 12 Dec · Repair by Anil Kumar" */
function svc_repeat_text(array $j, $day) {
  $vd = svc_visit_day($j); $n = max(0, (int)round((strtotime("$day 12:00") - strtotime("$vd 12:00")) / 86400)); $by = svc_uname($j['assigned_to']) ?: trim((string)$j['technician']);
  return ($n === 0 ? 'the same day as' : $n . ' day' . ($n === 1 ? '' : 's') . ' after') . ' the visit on ' . svc_dm($vd) . ((string)$j['type'] !== '' || $by !== '' ? ' · ' . trim($j['type'] . ($by !== '' ? ' by ' . $by : '')) : '');
}
/* called when a ticket is made (service/save, the QR sticker page): marks it, notes it and tells the managers */
function svc_repeat_mark($tid) {
  svc_quality_ready();
  $t = row('SELECT t.id, t.no, t.customer_id, t.source, t.category, t.created, t.repeat_job, c.name FROM tickets t LEFT JOIN customers c ON c.id=t.customer_id WHERE t.id=?', [(int)$tid]);
  if (!$t || $t['repeat_job'] !== null || $t['source'] === 'AMC' || in_array($t['category'], SVC_REPEAT_SKIP, true)) return 0;
  $day = substr(svc_local($t['created']), 0, 10); $j = svc_repeat_find($t['customer_id'], $t['id'], $day);
  if (!$j || !q('UPDATE tickets SET repeat_job=? WHERE id=? AND repeat_job IS NULL', [(int)$j['id'], (int)$t['id']])->rowCount()) return 0;
  $txt = svc_repeat_text($j, $day);
  svc_sys_log($t['id'], 'repeat', 'Repeat complaint · ' . $txt . ' · ' . $j['no'] . ((string)$j['report_no'] !== '' ? ' · ' . $j['report_no'] : ''));
  foreach (svc_managers() as $u) notif_add($u, 'svc_repeat', mb_substr('Repeat complaint: ' . $t['no'] . ' · ' . ($t['name'] ?? '') . ' — ' . $txt, 0, 200), ['service_id' => (int)$t['id'], 'customer_id' => (int)$t['customer_id']]);
  return (int)$j['id'];
}
/* for the ticket page: the earlier visit, or null */
function svc_repeat_info(array $t) {
  if ((int)($t['repeat_job'] ?? 0) <= 0) return null;
  $j = row('SELECT s.id, s.ticket_id, s.date, s.done_at, s.type, s.technician, s.assigned_to, s.report_no, t.no FROM services s JOIN tickets t ON t.id=s.ticket_id WHERE s.id=?', [(int)$t['repeat_job']]);
  if (!$j) return null;
  return ['job_id' => (int)$j['id'], 'ticket_id' => (int)$j['ticket_id'], 'no' => $j['no'], 'report_no' => (string)$j['report_no'], 'day' => svc_visit_day($j),
    'text' => svc_repeat_text($j, substr(svc_local($t['created']), 0, 10))];
}

/* ---------- staff ---------- */
const SVC_QUALITY_ACTIONS = ['repeat_clear'];
function svc_quality_handle($a, $in) {
  switch ($a) {
    case 'repeat_clear': /* POST {id}: managers — this ticket is not a repeat of the earlier visit (it stays unmarked) */
      need('service', true); if (!svc_manager()) fail('Only the admin or an assistant manager can change this', 403);
      $t = svc_ticket($in['id'] ?? 0); if (!svc_cust($t['customer_id'])) fail('Service ticket not found', 404);
      $was = svc_repeat_info($t); if (!$was) fail('This ticket is not marked as a repeat');
      q('UPDATE tickets SET repeat_job=0 WHERE id=?', [(int)$t['id']]);
      svc_log($t['id'], 'repeat', 'Not a repeat (it was marked: the visit on ' . svc_dm($was['day']) . ', ' . $was['no'] . ')');
      audit('svc_repeat', 'tickets', (int)$t['id'], $t['no'] . ' · not a repeat');
      out(['ok' => true]);
  }
}
