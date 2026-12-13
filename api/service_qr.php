<?php
/* Service desk › QR stickers (owner 2026-12-13, "build 5"): a sticker on the inverter with the customer's own QR code. The customer scans
   it, picks what is wrong and a service ticket opens (source "QR sticker"); the admin and the assistant managers get a bell line.
   - No sign-in: the code (customers.qr_key, 10 letters and digits, about 50 bits) is the only key. The page shows only the plant size,
     the place and the last 4 digits of the consumer number and the phone, and takes no files.
   - While the customer has an open ticket, what they send is added to it (a note, and a bell line to whoever has it) instead of a
     second ticket; the page shows how far that ticket is.
   - Limits: 60 page loads an hour from one connection; 5 messages a day per sticker and 10 an hour from one connection.
   - Staff: service/qr_keys (POST, Completed work › tick › QR stickers) gives each ticked customer a code — a new one only on request and
     only by a manager (the old sticker then stops working) — and notes the day (customers.qr_at). The sticker PDF is made in the browser
     (sdkQrStickers, app71.js; the QR code itself is SVC.qr, app55.js). The short link /s/<code> is a rewrite in .htaccess. */

const SVC_QR_ALPHA = '23456789ABCDEFGHJKMNPQRSTUVWXYZ'; /* no 0 / O, 1 / I / L: someone may type the code from the sticker */
const SVC_QR_LEN = 10;
/* what the customer picks: [their words, the ticket category (SVC_DEFAULTS categories), priority] */
const SVC_QR_PROBLEMS = [
  'nogen' => ['No power from the solar plant, or the inverter is off', 'No generation', 'High'],
  'low' => ['Generation is lower than usual', 'Low generation', 'Normal'],
  'error' => ['An error or a red light on the inverter', 'Inverter error/display', 'High'],
  'trip' => ['The MCB or switch keeps tripping', 'Tripping/MCB', 'High'],
  'clean' => ['The panels need cleaning', 'Cleaning request', 'Low'],
  'other' => ['Something else', 'Other', 'Normal'],
];
const SVC_QR_LIMITS = ['page' => [60, 3600], 'post' => [5, 86400], 'postip' => [10, 3600]]; /* [times, seconds] */
/* how far the open ticket is, in the customer's words ({date} = the visit day) */
const SVC_QR_ST = ['Open' => 'We have it. Our team will call you to fix a visit.', 'Assigned' => 'Our technician has it and will call you to fix a visit.',
  'Visit scheduled' => 'Our technician will visit you{date}.', 'In progress' => 'Our technician is working on it.',
  'Waiting for parts' => 'We are waiting for a spare part and will call you when it comes.'];

function svc_qr_upgrade($db) {
  $have = array_column($db->query('PRAGMA table_info(customers)')->fetchAll(), 'name');
  foreach (['qr_key' => 'TEXT', 'qr_at' => 'TEXT'] as $col => $def) if (!in_array($col, $have, true)) {
    try { $db->exec("ALTER TABLE customers ADD COLUMN $col $def"); } catch (PDOException $e) { if (stripos($e->getMessage(), 'duplicate column') === false) throw $e; } }
  $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS cust_qr ON customers(qr_key)');
  $db->exec('CREATE TABLE IF NOT EXISTS pub_hits(k TEXT PRIMARY KEY, n INTEGER DEFAULT 0, since INTEGER DEFAULT 0)');
  $db->exec("INSERT OR REPLACE INTO settings(k,v) VALUES('svc_qr_v1','1')");
}
function svc_qr_ready() { static $ok = false; if ($ok) return; $ok = true; if (!row("SELECT 1 FROM settings WHERE k='svc_qr_v1'")) svc_qr_upgrade(db()); }
function svc_qr_new() { $k = ''; for ($i = 0; $i < SVC_QR_LEN; $i++) $k .= SVC_QR_ALPHA[random_int(0, strlen(SVC_QR_ALPHA) - 1)]; return $k; }
/* a fixed-window counter: false once $k was counted $max times within $win seconds of its first count */
function svc_qr_hit($k, $max, $win) {
  $now = time(); $k = substr((string)$k, 0, 90);
  if (random_int(1, 50) === 1) q('DELETE FROM pub_hits WHERE since<?', [$now - 2 * 86400]);
  $r = row('SELECT n, since FROM pub_hits WHERE k=?', [$k]);
  if (!$r || $now - (int)$r['since'] >= $win) { q('INSERT OR REPLACE INTO pub_hits(k,n,since) VALUES(?,1,?)', [$k, $now]); return true; }
  if ((int)$r['n'] >= $max) return false;
  q('UPDATE pub_hits SET n=n+1 WHERE k=?', [$k]); return true;
}
function svc_qr_tail($v) { $d = preg_replace('/\D/', '', (string)$v); return strlen($d) >= 4 ? substr($d, -4) : ''; }
/* the customer's open ticket (the newest) with the day of its visit, or null */
function svc_qr_open($cid) {
  $t = row("SELECT id, no, category, title, status, visit_date, assigned_to, created FROM tickets WHERE customer_id=? AND status NOT IN ('" . implode("','", SVC_DONE) . "') ORDER BY id DESC LIMIT 1", [(int)$cid]);
  if ($t && ($t['visit_date'] ?? '') === '') $t['visit_date'] = (string)(row("SELECT date FROM services WHERE ticket_id=? AND status IN ('Scheduled','In progress') AND COALESCE(date,'')<>'' ORDER BY date LIMIT 1", [(int)$t['id']])['date'] ?? '');
  return $t ?: null;
}
/* a timeline line written by the customer (not by whoever happens to be signed in on this phone) */
function svc_qr_log($tid, $kind, $text) { q('INSERT INTO ticket_log(ticket_id,kind,text,user_id,user) VALUES(?,?,?,?,?)', [(int)$tid, $kind, mb_substr((string)$text, 0, 1000), null, 'Customer (QR sticker)']); }

/* the headers of the public pages (this one and the rating page, api/service_quality.php): no scripts, no frames, not indexed */
function svc_pub_headers() {
  header('Content-Type: text/html; charset=utf-8'); header('X-Frame-Options: DENY'); header('Referrer-Policy: no-referrer'); header('Cache-Control: no-store'); header('X-Robots-Tag: noindex, nofollow');
  header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
}
/* ---------- the public page: GET shows it, POST sends the complaint (routed from api.php before the sign-in check) ---------- */
function handle_qr_public() {
  session_write_close(); $_SESSION = []; /* staff signed in on this phone stay signed in, and nothing here acts as them */
  svc_qr_ready(); svc_pub_headers();
  $co = svc_company_out(); $ip = 'qr:' . client_ip();
  $k = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($_GET['k'] ?? '')));
  if (!svc_qr_hit($ip, ...SVC_QR_LIMITS['page'])) svc_qr_msg(429, $co, 'Please try a little later', 'Too many tries from this connection. Try again in an hour, or call us.');
  $c = strlen($k) === SVC_QR_LEN ? row('SELECT id, name, phone, alt_phone, district, consumer_no FROM customers WHERE qr_key=?', [$k]) : null;
  if (!$c) svc_qr_msg(404, $co, 'This code is not active', 'The sticker may be old or damaged. Please call us and we will help you.');
  $cid = (int)$c['id']; $open = svc_qr_open($cid);
  $v = ['p' => '', 'msg' => '', 'code' => '', 'phone' => '']; $err = '';
  if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $clean = fn($s, $n) => svc_txt(preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/u', '', (string)$s), $n);
    $v = ['p' => (string)($_POST['p'] ?? ''), 'msg' => $clean($_POST['msg'] ?? '', 1000), 'code' => $clean($_POST['code'] ?? '', 60), 'phone' => $clean($_POST['phone'] ?? '', 20)];
    if (trim((string)($_POST['website'] ?? '')) !== '') svc_qr_back($k); /* the hidden box: only a robot fills it */
    $ph = preg_replace('/\D/', '', $v['phone']); if (strlen($ph) === 12 && str_starts_with($ph, '91')) $ph = substr($ph, 2);
    if (!$open && !isset(SVC_QR_PROBLEMS[$v['p']])) $err = 'Please pick what is wrong.';
    elseif (!$open && $v['p'] === 'other' && $v['msg'] === '') $err = 'Please tell us what is wrong.';
    elseif ($open && $v['msg'] === '' && $v['code'] === '' && $ph === '') $err = 'Please write your message.';
    elseif ($ph !== '' && !preg_match('/^[6-9]\d{9}$/', $ph)) $err = 'Please check the phone number: 10 digits.';
    if ($err === '') {
      if (!svc_qr_hit('qrk:' . $k, ...SVC_QR_LIMITS['post']) || !svc_qr_hit($ip . ':post', ...SVC_QR_LIMITS['postip']))
        svc_qr_msg(429, $co, 'We already have your messages', 'Please call us if it is urgent.');
      $lines = array_values(array_filter([$v['msg'], $v['code'] !== '' ? 'On the inverter screen: ' . $v['code'] : '', $ph !== '' ? 'Call back on ' . $ph : '']));
      $GLOBALS['ALOG_SYS'] = true; /* the audit line is the system's, not a signed-in user's */
      if (!$open) svc_qr_ticket($c, $v['p'], $v['msg'], $lines);
      else {
        svc_qr_log($open['id'], 'note', 'Message from the customer (QR sticker): ' . implode(' · ', $lines));
        q('UPDATE tickets SET updated=CURRENT_TIMESTAMP WHERE id=?', [(int)$open['id']]);
        $to = array_unique(array_filter([...svc_managers(), (int)$open['assigned_to']]));
        foreach ($to as $u) notif_add($u, 'svc_qr', mb_substr('Message from the customer on ' . $open['no'] . ' · ' . $c['name'] . ': ' . implode(' · ', $lines), 0, 200), ['service_id' => (int)$open['id'], 'customer_id' => $cid]);
      }
      svc_qr_back($k);
    }
  }
  svc_qr_form($co, $c, $open, $v, $err, !empty($_GET['sent']));
}
/* a new ticket, as service/save makes one (number, deadline from the priority, warranty, WhatsApp "ticket logged"), from the customer */
function svc_qr_ticket(array $c, $p, $msg, array $lines) {
  [$label, $cat, $prio] = SVC_QR_PROBLEMS[$p]; $cid = (int)$c['id'];
  /* the title is what they picked (their words are in the details); for Something else, the first line of their words */
  $title = $p === 'other' && $msg !== '' ? mb_substr(trim(strtok($msg, "\n")), 0, 100) : $label;
  $f = ['customer_id' => $cid, 'source' => 'QR sticker', 'category' => $cat, 'priority' => $prio, 'title' => $title, 'details' => implode("\n", $lines),
    'status' => 'Open', 'due_by' => svc_due(svc_now(), $prio), 'warranty' => svc_plant($cid)['warranty'], 'visit_date' => ''];
  db()->exec('BEGIN IMMEDIATE');
  try { $f['no'] = svc_next_no();
    q('INSERT INTO tickets(' . implode(',', array_keys($f)) . ') VALUES(' . implode(',', array_fill(0, count($f), '?')) . ')', array_values($f));
    $id = (int)db()->lastInsertId(); db()->exec('COMMIT'); } catch (Throwable $e) { db()->exec('ROLLBACK'); throw $e; }
  svc_qr_log($id, 'create', 'Ticket logged · ' . $prio . ' · ' . $cat . ' · from QR sticker · the customer picked “' . $label . '”');
  svc_repeat_mark($id); /* a visit in the last 30 days: Repeat (api/service_quality.php) */
  audit('svc_create', 'tickets', $id, $f['no'] . ' · ' . $c['name'] . ' · from the QR sticker');
  svc_wa_queue('ticket_logged', $cid, ['ticket_no' => $f['no'], 'category' => $cat], 'ticket:' . $id, $id);
  foreach (svc_managers() as $u) notif_add($u, 'svc_qr', mb_substr('Complaint from a QR sticker: ' . $f['no'] . ' · ' . $c['name'] . ' · ' . $cat, 0, 200), ['service_id' => $id, 'customer_id' => $cid]);
  return $id;
}
/* after sending: back to the page (a reload then shows it again instead of sending twice) */
function svc_qr_back($k) {
  $path = strtok((string)($_SERVER['REQUEST_URI'] ?? ''), '?');
  header('Location: ' . (preg_match('#/s/[A-Za-z0-9]+/?$#', $path) ? $path . '?sent=1' : 'api.php?m=qr&k=' . rawurlencode($k) . '&sent=1'), true, 303); exit;
}

/* ---------- the page ---------- */
function svc_qr_e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function svc_qr_html(array $co, $title, $inner, $code = 200, $foot = null, $css = '') {
  http_response_code($code); $e = 'svc_qr_e'; $tel = preg_replace('/[^\d+]/', '', (string)$co['phone']);
  echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>' . $e($title) . '</title><style>'
    . '*{box-sizing:border-box}body{margin:0;background:#f5f5f7;font:16px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Arial,sans-serif;color:#1d1d1f;-webkit-text-size-adjust:100%}'
    . 'main{max-width:520px;margin:0 auto;padding:18px 16px 32px}.hd{display:flex;align-items:center;gap:12px;margin:4px 2px 18px}.hd img{width:46px;height:46px;border-radius:10px}'
    . '.hd b{display:block;font-size:17px;line-height:1.25}.hd small{color:#6e6e73;font-size:14px}'
    . '.c{background:#fff;border-radius:18px;box-shadow:0 1px 2px rgba(0,0,0,.05),0 8px 28px rgba(0,0,0,.06);padding:18px;margin:0 0 14px}'
    . 'h1{font-size:23px;line-height:1.25;margin:0 0 6px}h2{font-size:15px;margin:0 0 8px;color:#6e6e73;font-weight:600}p{margin:0 0 8px}.m{color:#6e6e73;font-size:14px}'
    . '.pl{display:flex;flex-wrap:wrap;gap:6px 14px;font-size:15px}.pl b{font-weight:600}'
    . '.ok{background:#e9f8ee;border:1px solid #bfe9cc;color:#14632f}.ok b{display:block;font-size:17px;margin-bottom:2px}'
    . '.tk{border-left:4px solid #0071e3}.tk .no{font-weight:700;font-size:17px}.st{margin-top:6px;font-weight:600;color:#0b5cad}'
    . 'fieldset{border:0;margin:0;padding:0}legend{font-weight:700;font-size:17px;margin:0 0 10px;padding:0}'
    . '.opt{display:flex;align-items:center;gap:12px;border:1.5px solid #d2d2d7;border-radius:14px;padding:13px 14px;margin:0 0 9px;cursor:pointer;background:#fff;font-size:16px}'
    . '.opt input{width:22px;height:22px;margin:0;flex:none;accent-color:#0071e3}.opt:has(input:checked){border-color:#0071e3;background:#eef5ff}'
    . 'label.f{display:block;font-weight:600;font-size:15px;margin:16px 0 6px}label.f span{font-weight:400;color:#6e6e73}'
    . 'textarea,input[type=text],input[type=tel]{width:100%;font:inherit;font-size:16px;border:1.5px solid #d2d2d7;border-radius:12px;padding:12px 13px;background:#fff;color:inherit}'
    . 'textarea{min-height:96px;resize:vertical}textarea:focus,input:focus{outline:none;border-color:#0071e3;box-shadow:0 0 0 3px rgba(0,113,227,.18)}'
    . '.hint{font-size:13px;color:#6e6e73;margin:5px 2px 0}.err{background:#fff1f0;border:1px solid #ffc9c5;color:#b42318;border-radius:12px;padding:11px 13px;margin:0 0 12px;font-weight:600}'
    . 'button{display:block;width:100%;margin:20px 0 0;font:inherit;font-size:17px;font-weight:600;border:0;border-radius:14px;background:#0071e3;color:#fff;padding:16px;cursor:pointer;box-shadow:0 8px 20px rgba(0,113,227,.28)}button:active{background:#0a5fc0}'
    . '.call{display:block;text-align:center;font-weight:600;color:#0071e3;text-decoration:none;padding:12px;border:1.5px solid #cfe3fb;border-radius:14px;background:#fff;margin-top:6px}'
    . '.hp{position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden}.ft{text-align:center;font-size:13px;color:#86868b;margin-top:18px}'
    . '.rv{display:flex;align-items:center;justify-content:space-between;gap:12px;text-decoration:none;color:inherit;border:1.5px solid #ffe3a6;background:#fffaf0}'
    . '.rv b{display:block;font-size:17px}.rv small{display:block;color:#6e6e73;font-size:14px}.rv .rs{color:#f5a400;font-size:24px;letter-spacing:1px;white-space:nowrap}'
    . $css . '</style></head><body><main><div class="hd"><img src="/assets/logo.png" alt=""><div><b>' . $e($co['name'] ?: 'Solar service') . '</b><small>Solar plant service</small></div></div>'
    . $inner . ($tel !== '' ? '<a class="call" href="tel:' . $e($tel) . '">Urgent? Call ' . $e($co['phone']) . '</a>' : '')
    . '<p class="ft">' . $e($foot ?? 'This page is only for the solar plant this sticker is on.') . '</p></main></body></html>';
  exit;
}
function svc_qr_msg($code, array $co, $title, $text, $foot = null) { svc_qr_html($co, $title, '<div class="c"><h1>' . svc_qr_e($title) . '</h1><p>' . svc_qr_e($text) . '</p></div>', $code, $foot); }
function svc_qr_form(array $co, array $c, $open, array $v, $err, $sent) {
  $e = 'svc_qr_e'; $pl = svc_plant((int)$c['id']); $kw = trim((string)$pl['capacity']); $cn = svc_qr_tail($c['consumer_no']); $pt = svc_qr_tail($c['phone']) ?: svc_qr_tail($c['alt_phone']);
  $h = '';
  if ($sent) $h .= '<div class="c ok" role="status"><b>Thank you. We have your message.</b>' . ($open ? 'Your complaint number is ' . $e($open['no']) . '. ' : '') . 'Our team will call you soon.</div>';
  $h .= '<div class="c"><h2>Your solar plant</h2><div class="pl">' . ($kw !== '' ? '<span><b>' . $e(preg_match('/kw/i', $kw) ? $kw : $kw . ' kW') . '</b></span>' : '')
    . ($c['district'] !== '' ? '<span>' . $e($c['district']) . '</span>' : '') . ($cn !== '' ? '<span>Consumer no. ending ' . $e($cn) . '</span>' : '') . '</div></div>';
  /* a visit of the last 30 days that they have not rated: a way to rate it (api/service_quality.php) */
  if (!$open && ($rv = svc_rate_pending((int)$c['id']))) $h .= '<a class="c rv" href="' . $e(svc_rate_href($rv['rate_key'])) . '"><span><b>How was our visit on ' . $e(date('j M', strtotime(svc_visit_day($rv) . ' 12:00'))) . '?</b><small>Tap to rate it</small></span><span class="rs" aria-hidden="true">★★★★★</span></a>';
  if ($open) {
    $st = SVC_QR_ST[$open['status']] ?? SVC_QR_ST['Open'];
    $st = str_replace('{date}', $open['visit_date'] !== '' ? ' on ' . date('l, j M', strtotime($open['visit_date'] . ' 12:00')) : ' soon', $st);
    $h .= '<div class="c tk"><h2>Your open complaint</h2><div class="no">' . $e($open['no']) . '</div><p>' . $e($open['title'] !== '' ? $open['title'] : $open['category']) . '</p>'
      . '<p class="m">Told us on ' . $e(date('j M Y', strtotime($open['created'] . ' UTC'))) . '</p><p class="st">' . $e($st) . '</p></div>';
  }
  $h .= '<form class="c" method="post" autocomplete="off">' . ($err !== '' ? '<div class="err" role="alert">' . $e($err) . '</div>' : '');
  if (!$open) {
    $h .= '<h1>Problem with your solar plant?</h1><p class="m">Tell us here. A service request opens and our team calls you back.</p><fieldset style="margin-top:14px"><legend>What is wrong?</legend>';
    foreach (SVC_QR_PROBLEMS as $key => [$label]) $h .= '<label class="opt"><input type="radio" name="p" value="' . $key . '" required' . ($v['p'] === $key ? ' checked' : '') . '><span>' . $e($label) . '</span></label>';
    $h .= '</fieldset><label class="f" for="msg">Tell us more <span>· needed for Something else</span></label>';
  } else $h .= '<h1>Add to this complaint</h1><p class="m">Anything new? It goes to the same complaint, so you need not start again.</p><label class="f" for="msg">Your message</label>';
  $h .= '<textarea id="msg" name="msg" maxlength="1000" placeholder="What happened, and since when?">' . $e($v['msg']) . '</textarea>'
    . '<label class="f" for="code">Code or message on the inverter screen <span>· if any</span></label><input type="text" id="code" name="code" maxlength="60" value="' . $e($v['code']) . '" placeholder="For example F01 or Grid fault">'
    . '<label class="f" for="phone">Phone number to call you back <span>· optional</span></label><input type="tel" id="phone" name="phone" maxlength="20" inputmode="tel" value="' . $e($v['phone']) . '" placeholder="10 digits">'
    . '<p class="hint">' . ($pt !== '' ? 'Leave it empty and we call your number ending ' . $e($pt) . '.' : 'So that we can call you back.') . '</p>'
    . '<div class="hp" aria-hidden="true"><label>Leave this empty <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>'
    . '<button type="submit">Send</button></form>';
  svc_qr_html($co, $open ? 'Your complaint ' . $open['no'] : 'Problem with your solar plant?', $h);
}

/* ---------- staff: the codes for the stickers ---------- */
const SVC_QR_ACTIONS = ['qr_keys'];
function svc_qr_handle($a, $in) {
  svc_qr_ready();
  switch ($a) {
    case 'qr_keys': /* POST {ids: customer ids, fresh?: 1 (managers: new codes, the old stickers stop working)} → rows [{id, name, district, consumer_no, key, was}] */
      need('service', true);
      $ids = array_values(array_unique(array_filter(array_map('intval', (array)($in['ids'] ?? [])), fn($x) => $x > 0)));
      if (!$ids) fail('Tick the customers first');
      if (count($ids) > 400) fail('At most 400 stickers at a time');
      $fresh = !empty($in['fresh']); if ($fresh && !svc_manager()) fail('Only the admin or an assistant manager can make new codes', 403);
      $rs = rows('SELECT c.id, c.name, c.district, c.consumer_no, c.qr_key, c.qr_at FROM customers c WHERE c.id IN (' . implode(',', $ids) . ') AND ' . cust_scope('c') . ' ORDER BY c.name, c.id');
      if (!$rs) fail('Customer not found', 404);
      $day = date('Y-m-d'); $out = []; $new = 0;
      db()->exec('BEGIN IMMEDIATE');
      try { foreach ($rs as $r) { $k = (string)$r['qr_key'];
          if ($fresh || $k === '') { do { $k = svc_qr_new(); } while (row('SELECT 1 FROM customers WHERE qr_key=?', [$k])); $new++; }
          q('UPDATE customers SET qr_key=?, qr_at=? WHERE id=?', [$k, $day, (int)$r['id']]);
          $out[] = ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'district' => (string)$r['district'], 'consumer_no' => (string)$r['consumer_no'], 'key' => $k, 'was' => (string)($r['qr_at'] ?? '')]; }
        db()->exec('COMMIT'); } catch (Throwable $e) { db()->exec('ROLLBACK'); throw $e; }
      audit('svc_qr', 'customers', count($out) === 1 ? $out[0]['id'] : null, count($out) . ' QR sticker' . (count($out) === 1 ? '' : 's') . ($fresh ? ' · new codes, the old stickers no longer work' : ($new ? " · $new new code" . ($new === 1 ? '' : 's') : '')));
      out(['rows' => $out, 'company' => svc_company_out(), 'day' => $day]);
  }
}
