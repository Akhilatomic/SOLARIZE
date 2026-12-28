<?php
/* Website leads (owner 2026-12-16: "route the leads to Solarize CRM … and make it faster"). The jasper.solar forms post to the
   website's own lead.php, which keeps a backup copy, answers the visitor at once and sends the lead here, server to server:
     POST api.php?m=web&a=lead   (public, before sign-in; every call signed with the website key)
       headers X-Jasper-Time: <unix seconds>, X-Jasper-Sign: hex HMAC-SHA256 of "<time>.<raw body>" with the key
       body {id, kind: lead|referral|associate, form, name, phone, email, place, kw, referrer: {name, phone}, details: [[label, value]],
             page, ad, received}
   The lead comes in as New, source "Website", with a bell (notify) and the duplicate-number alert, like a Meta or WhatsApp lead.
   leads.web_id is the website's id for it: lead.php retries until it gets an answer, and a retry of one already here is not a
   second lead. Refer & Earn leads (kind referral) are admin only (owner 2026-12-16): they are given to an admin at once, so they
   never sit in the unclaimed pool that other staff see, and the person who referred them is set as the lead's referrer. Every
   active admin gets an alert for one (bell, desktop, phone), since the dashboard's card lists only unclaimed leads.
   The key: Ads page › Website leads (admin only), stored encrypted like the Meta token, sent to the website once by the admin. */

const WEB_MAX_BODY = 32768, WEB_CLOCK_SKEW = 900;

function web_cfg() { return sec_cfg_get('web_cfg', ['key'], ['key' => '']); }
function web_state() { return kv_get('web_state', ['last_at' => 0, 'last_id' => 0, 'total' => 0, 'last_error' => '', 'last_error_at' => 0]); }
function web_str($v, $max = 200) { return mb_substr(trim(preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', ' ', (string)(is_scalar($v) ? $v : ''))), 0, $max); }
function web_reject($msg, $code) { /* the last refusal shows on the Ads page card; written at most once a minute */
  $st = web_state(); if (time() - (int)$st['last_error_at'] >= 60) { $st['last_error'] = $msg; $st['last_error_at'] = time(); kv_set('web_state', $st); }
  out(['ok' => false, 'error' => $msg], $code);
}

/* the referrers row for the person who referred: the customer with that phone, else the person with that phone, else a new one */
function web_referrer($name, $phone) {
  $key = ref_phone_key($phone); if ($key === '' || $name === '') return 0;
  $c = row("SELECT id, name, COALESCE(phone,'') phone FROM customers WHERE COALESCE(phone,'')<>'' AND substr(replace(replace(replace(phone,' ',''),'+',''),'-',''),-10)=? ORDER BY id LIMIT 1", [$key]);
  if ($c) {
    $r = row('SELECT id FROM referrers WHERE customer_id=? ORDER BY id LIMIT 1', [$c['id']]); if ($r) return (int)$r['id'];
    $p = row('SELECT id FROM referrers WHERE phone_key=? AND customer_id IS NULL ORDER BY id LIMIT 1', [$key]);
    if ($p) { q('UPDATE referrers SET customer_id=?, name=?, phone=?, updated=CURRENT_TIMESTAMP WHERE id=?', [$c['id'], $c['name'], $c['phone'], $p['id']]); return (int)$p['id']; }
    q('INSERT INTO referrers(name, phone, phone_key, customer_id) VALUES(?,?,?,?)', [$c['name'], $c['phone'], $key, $c['id']]); return (int)db()->lastInsertId();
  }
  $p = row('SELECT id FROM referrers WHERE phone_key=? ORDER BY id LIMIT 1', [$key]); if ($p) return (int)$p['id'];
  q('INSERT INTO referrers(name, phone, phone_key) VALUES(?,?,?)', [$name, mb_substr($phone, 0, 30), $key]);
  $id = (int)db()->lastInsertId(); audit('referrer_add', 'referrers', $id, "$name · $phone (website Refer & Earn)"); return $id;
}

function handle_web_lead() {
  if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['ok' => false, 'error' => 'POST required'], 405);
  $GLOBALS['ALOG_SYS'] = true; /* audit lines from here read "System", not a signed-in user */
  $raw = file_get_contents('php://input', false, null, 0, WEB_MAX_BODY + 1);
  if ($raw === false || strlen($raw) > WEB_MAX_BODY) web_reject('Too large', 413);
  $key = web_cfg()['key'];
  if ($key === '') web_reject('Website leads are not set up: create the key on the Ads page', 503);
  $t = (string)($_SERVER['HTTP_X_JASPER_TIME'] ?? ''); $sig = strtolower((string)($_SERVER['HTTP_X_JASPER_SIGN'] ?? ''));
  if (!ctype_digit($t) || abs(time() - (int)$t) > WEB_CLOCK_SKEW) web_reject('Bad or old time stamp', 401);
  if ($sig === '' || !hash_equals(hash_hmac('sha256', $t . '.' . $raw, $key), $sig)) web_reject('Bad signature: the key on the website does not match', 401);
  $in = json_decode($raw, true); if (!is_array($in)) web_reject('Not JSON', 400);

  $wid = web_str($in['id'] ?? '', 60); if (!preg_match('/^[A-Za-z0-9-]{8,60}$/', $wid)) web_reject('Missing lead id', 400);
  $have = row('SELECT id FROM leads WHERE web_id=?', [$wid]); if ($have) out(['ok' => true, 'lead_id' => (int)$have['id'], 'dup' => 1]); /* a retry */
  $kind = in_array($in['kind'] ?? '', ['lead', 'referral', 'associate'], true) ? $in['kind'] : 'lead';
  $name = web_str($in['name'] ?? '', 120); $phone = norm_phone(web_str($in['phone'] ?? '', 30));
  $email = web_str($in['email'] ?? '', 120); $place = web_str($in['place'] ?? '', 120); $form = web_str($in['form'] ?? '', 120);
  if ($name === '' && $phone === '') web_reject('No name or phone', 400);
  if ($name === '') $name = 'Website lead ' . substr($phone, -4);
  $kw = (float)preg_replace('/[^\d.]/', '', (string)($in['kw'] ?? '')); $kw = $kw > 0 && $kw < 1000 ? $kw : null;

  $notes = ['Website form: ' . ($form !== '' ? $form : 'Website')];
  foreach (array_slice(is_array($in['details'] ?? null) ? $in['details'] : [], 0, 30) as $d) {
    if (!is_array($d) || count($d) < 2) continue; $l = web_str($d[0], 60); $v = web_str($d[1], 500);
    if ($l !== '' && $v !== '') $notes[] = "$l: $v";
  }
  $ref = is_array($in['referrer'] ?? null) ? $in['referrer'] : [];
  $rn = web_str($ref['name'] ?? '', 120); $rp = web_str($ref['phone'] ?? '', 30); $rp10 = norm_phone($rp); if (strlen($rp10) === 10) $rp = $rp10; /* +91 98470 12345 → 9847012345, like the lead's own phone */
  if ($kind === 'referral' && ($rn !== '' || $rp !== '')) $notes[] = 'Referred by: ' . trim("$rn $rp");
  foreach (['page' => 'Page', 'ad' => 'Ad click', 'received' => 'Sent from the website'] as $k => $l) { $v = web_str($in[$k] ?? '', 500); if ($v !== '') $notes[] = "$l: $v"; }
  if ($phone !== '') { $dup = row("SELECT id,name FROM leads WHERE phone<>'' AND substr(replace(replace(phone,' ',''),'+',''),-10)=? LIMIT 1", [substr($phone, -10)]); if ($dup) array_unshift($notes, "Possible duplicate of lead #{$dup['id']} ({$dup['name']})"); }

  /* Refer & Earn: an admin's lead from the start, so only admins see it */
  $owner = null; if ($kind === 'referral') { $adm = ref_admins(); $owner = $adm ? min($adm) : null; }
  $now = gmdate('Y-m-d H:i:s');
  try {
    q("INSERT INTO leads(name,phone,email,city,location,source,status,added_by,assigned_to,claimed_at,kw,notes,notify,created,updated,lead_type,web_id,web_kind) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,1,?,?,'office',?,?)",
      [$name, $phone, $email, $place, $place, 'Website', 'New', 'Website', $owner, $owner ? $now : null, $kw, implode("\n", $notes), $now, $now, $wid, $kind === 'associate' ? 'associate' : '']);
  } catch (PDOException $e) { /* the same id sent twice at once: the unique index let one in */
    $have = row('SELECT id FROM leads WHERE web_id=?', [$wid]); if ($have) out(['ok' => true, 'lead_id' => (int)$have['id'], 'dup' => 1]); throw $e;
  }
  $lid = (int)db()->lastInsertId();
  q('INSERT INTO audit_log(user,action,entity,entity_id,detail) VALUES(?,?,?,?,?)', ['Website', 'create', 'leads', $lid, ($form !== '' ? $form : 'Website form') . ": $name"]);
  if ($kind === 'referral') { $rid = web_referrer($rn, $rp); if ($rid) { $err = ref_set('leads', $lid, $rid, $rp); if ($err !== '') q("UPDATE leads SET notes=notes || ? WHERE id=?", ["\nReferrer not linked: $err", $lid]); }
    /* the admins' alert (owner 2026-12-16 "show alert for admin to notice the leads"): an admin's lead skips the dashboard's
       unclaimed card, so every active admin gets a "lead for you" alert - a bell line, a desktop pop-up and a phone alert that open it */
    $txt = mb_substr('Refer & Earn lead: ' . $name . ($place !== '' ? " · $place" : '') . ($rn !== '' || $rp !== '' ? ' — referred by ' . trim("$rn $rp") : ''), 0, 200);
    foreach ($adm as $u) notif_add($u, 'assign', $txt, ['lead_id' => $lid]); }
  if (function_exists('lead_dup_alert')) lead_dup_alert($lid, 'the website');
  $st = web_state(); $st['last_at'] = time(); $st['last_id'] = $lid; $st['total'] = (int)$st['total'] + 1; $st['last_error'] = ''; kv_set('web_state', $st);
  out(['ok' => true, 'lead_id' => $lid]);
}

/* Ads page › Website leads card (admin only): the key and when the last website lead came in */
function handle_web($a) {
  if (!is_admin()) fail('Admin only', 403);
  if ($a === 'config') {
    $c = web_cfg(); $st = web_state();
    out(['key' => $c['key'], 'last_at' => (int)$st['last_at'], 'last_id' => (int)$st['last_id'], 'total' => (int)$st['total'],
      'last_error' => $st['last_error_at'] > $st['last_at'] ? (string)$st['last_error'] : '', 'last_error_at' => (int)$st['last_error_at']]);
  }
  if ($a === 'newkey') { /* POST: a new key; the website's lead-config.php needs the new one before its leads come in again */
    sec_cfg_set('web_cfg', ['key'], ['key' => bin2hex(random_bytes(32))]); audit('web_key', 'settings', null, 'new website lead key');
    out(['ok' => true, 'key' => web_cfg()['key']]);
  }
  fail('Unknown action', 404);
}
