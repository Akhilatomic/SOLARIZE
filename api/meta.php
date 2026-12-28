<?php
// Meta (Facebook / Instagram) Lead Ads sync via the Graph API.
// Config + secrets live in settings key 'meta_cfg' (never exposed by settings()); state in 'meta_state'.

function kv_get($k, $def) { $r = row('SELECT v FROM settings WHERE k=?', [$k]); return $r ? (json_decode($r['v'], true) ?: []) + $def : $def; }
function kv_set($k, $v) { q('INSERT INTO settings(k,v) VALUES(?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v', [$k, json_encode($v, JSON_UNESCAPED_UNICODE)]); }
/* Access tokens and the App Secret are kept encrypted (AES-256-GCM with data/mail.key, the key that also locks the saved email
   passwords and is never put in a backup) - a copy of the database or a backup alone does not give them away. A value saved
   before this is read as it is and locked at that moment. On another server (other key) they read as empty: type them in again. */
function sec_cfg_lock($v) { $v = (string)$v; return $v === '' || strncmp($v, 'enc:', 4) === 0 || !function_exists('openssl_encrypt') ? $v : 'enc:' . mail_enc($v); }
function sec_cfg_open($v) { $v = (string)$v; return strncmp($v, 'enc:', 4) === 0 ? mail_dec(substr($v, 4)) : $v; }
function sec_cfg_get($k, array $secret, array $def) {
  $c = kv_get($k, $def); $plain = false;
  foreach ($secret as $f) { $v = (string)($c[$f] ?? ''); if ($v !== '' && strncmp($v, 'enc:', 4) !== 0) $plain = true; $c[$f] = sec_cfg_open($v); }
  if ($plain) { try { sec_cfg_set($k, $secret, $c); } catch (Throwable $e) { } }
  return $c;
}
function sec_cfg_set($k, array $secret, array $c) { foreach ($secret as $f) $c[$f] = sec_cfg_lock($c[$f] ?? ''); kv_set($k, $c); }
function meta_cfg() { return sec_cfg_get('meta_cfg', ['token'], ['page_id' => '', 'token' => '', 'form_ids' => '', 'cron_key' => '', 'api_base' => 'https://graph.facebook.com/v21.0']); }
function meta_state() { return kv_get('meta_state', ['last_try' => 0, 'last_ok' => 0, 'last_error' => '', 'last_detail' => null, 'last_new' => 0, 'total_new' => 0, 'running' => 0]); }

/* A Meta error keeps what the sync was doing and Meta's own code / subcode / trace id (Meta support asks for it),
   with a plain hint on what to check. "API access blocked" and the like are fixed in Meta, not in the CRM. */
class MetaError extends Exception {
  public $d;
  function __construct(array $d) { $this->d = $d; parent::__construct($d['message']); }
}
function meta_error_detail($j, $step) {
  $e = (array)($j['error'] ?? []);
  $d = ['step' => $step, 'message' => (string)($e['message'] ?? 'Meta API error'), 'code' => (int)($e['code'] ?? 0), 'subcode' => (int)($e['error_subcode'] ?? 0),
    'type' => (string)($e['type'] ?? ''), 'user_msg' => (string)($e['error_user_msg'] ?? ''), 'trace' => (string)($e['fbtrace_id'] ?? '')];
  $d['hint'] = meta_hint($d);
  return $d;
}
function meta_hint(array $d) {
  $c = (int)$d['code']; $m = strtolower((string)$d['message']);
  if (strpos($m, 'api access blocked') !== false || strpos($m, 'blocked') !== false)
    return 'Meta has blocked the API access of the app this token belongs to. It is fixed in Meta, not in the CRM: open developers.facebook.com → My Apps → that app and clear every alert on its dashboard (app restricted, Data Use Checkup, business verification, policy). The app must be Live with Advanced Access to leads_retrieval, pages_show_list, pages_read_engagement and pages_manage_ads, and allowed for the Page in Meta Business Settings → Integrations → Leads Access. Then create a new token and save it here.';
  if ($c === 190) return 'The access token has expired or was revoked (for example after a password change). Create a new long-lived Page access token and save it here.';
  if (in_array($c, [4, 17, 32, 613, 80004], true)) return 'Meta’s request limit was reached. The CRM tries again automatically in 30 minutes.';
  if ($c === 10 || ($c >= 200 && $c < 300)) return 'The token is missing a permission, or the Page has not shared its leads with this app: give the token leads_retrieval, pages_show_list, pages_read_engagement and pages_manage_ads, and allow the app in Meta Business Settings → Integrations → Leads Access. Then create a new token.';
  if ($c === 100) return 'Meta could not find the Page or a lead form: check the Page ID and the form IDs.';
  if ($c === 1 || $c === 2) return 'A temporary problem at Meta. The CRM tries again automatically.';
  return '';
}

function graph($cfg, $url, $params = []) {
  if (!preg_match('#^https?://#', $url)) $url = rtrim($cfg['api_base'], '/') . '/' . ltrim($url, '/');
  // never send the token to a host other than the configured API host
  if (parse_url($url, PHP_URL_HOST) !== parse_url($cfg['api_base'], PHP_URL_HOST)) return [0, ['error' => ['message' => 'Unexpected paging host']]];
  if ($params) $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($params);
  $hdr = ['Authorization: Bearer ' . $cfg['token'], 'Accept: application/json'];
  if (function_exists('curl_init')) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $hdr, CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_FOLLOWLOCATION => false]);
    $body = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
    if ($body === false) return [0, ['error' => ['message' => 'Network error: ' . $err]]];
  } else {
    $ctx = stream_context_create(['http' => ['method' => 'GET', 'header' => implode("\r\n", $hdr), 'timeout' => 25, 'ignore_errors' => true]]);
    $body = @file_get_contents($url, false, $ctx); $code = 0;
    if ($body === false) return [0, ['error' => ['message' => 'Network error (enable curl or allow_url_fopen)']]];
    if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) $code = (int)$m[1];
  }
  return [$code, json_decode($body, true) ?: ['error' => ['message' => 'Bad response from Meta']]];
}
function graph_all($cfg, $path, $params, $maxPages = 10, $step = 'Reading from Meta') {
  $out = []; $url = $path; $p = $params;
  for ($i = 0; $i < $maxPages; $i++) {
    [$code, $j] = graph($cfg, $url, $p);
    if (isset($j['error'])) throw new MetaError(meta_error_detail($j, $step));
    foreach ($j['data'] ?? [] as $d) $out[] = $d;
    $next = $j['paging']['next'] ?? null; if (!$next) break;
    $url = $next; $p = [];
  }
  return $out;
}

// Lead forms and leads must be read with a Page access token. If the saved token is a user or
// system-user token, ask Meta for the page's own token (works when the page is assigned to that user).
function meta_page_cfg($cfg) {
  [$code, $j] = graph($cfg, $cfg['page_id'], ['fields' => 'access_token,name']);
  /* a blocked app or a dead token fails here first: report this step (other errors keep the saved token, as before) */
  if (isset($j['error'])) { $d = meta_error_detail($j, 'Reading the Page'); if ($d['code'] === 190 || stripos($d['message'], 'blocked') !== false) throw new MetaError($d); }
  if (!empty($j['access_token'])) $cfg['token'] = $j['access_token'];
  $cfg['page_name'] = $j['name'] ?? '';
  return $cfg;
}

function norm_phone($p) {
  $d = preg_replace('/\D/', '', (string)$p);
  if (strlen($d) === 12 && strpos($d, '91') === 0) $d = substr($d, 2);
  if (strlen($d) === 11 && $d[0] === '0') $d = substr($d, 1);
  return $d;
}

function meta_sync($minGap) {
  $cfg = meta_cfg(); $st = meta_state(); $now = time();
  if ($cfg['token'] === '' || $cfg['page_id'] === '') return ['error' => 'Meta is not connected yet (admin: add Page ID and access token on the Meta Ads page).'];
  if ($st['running'] && $now - $st['running'] < 120) return ['skipped' => 'A sync is already running'];
  if ($now - $st['last_try'] < $minGap) return ['skipped' => 'Synced recently', 'new' => 0];
  $st['running'] = $now; $st['last_try'] = $now; kv_set('meta_state', $st);
  $new = 0; $err = '';
  try {
    $cfg = meta_page_cfg($cfg);
    $forms = [];
    foreach (preg_split('/[\s,]+/', trim($cfg['form_ids']), -1, PREG_SPLIT_NO_EMPTY) as $f) $forms[] = ['id' => $f, 'name' => ''];
    if (!$forms) $forms = graph_all($cfg, $cfg['page_id'] . '/leadgen_forms', ['fields' => 'id,name,status', 'limit' => 100], 3, 'Reading the lead forms of the Page');
    $since = $st['last_ok'] ? $st['last_ok'] - 86400 : 0; // overlap by a day; dedupe by meta_id
    foreach ($forms as $f) {
      $params = ['fields' => 'id,created_time,field_data,campaign_name,adset_name,ad_name,form_id', 'limit' => 100];
      if ($since) $params['filtering'] = json_encode([['field' => 'time_created', 'operator' => 'GREATER_THAN', 'value' => $since]]);
      foreach (graph_all($cfg, $f['id'] . '/leads', $params, $since ? 5 : 20, 'Reading the leads of form ' . ($f['name'] ?: $f['id'])) as $L) $new += meta_ingest($L, $f);
    }
    $st['last_ok'] = $now; $st['last_error'] = '';
  } catch (Throwable $e) { $err = $e->getMessage(); $st['last_error'] = $err; $det = $e instanceof MetaError ? $e->d : null; }
  $st = meta_state() + $st; $st['running'] = 0; $st['last_try'] = $now; $st['last_error'] = $err; $st['last_detail'] = $err ? ($det ?? null) : null; if (!$err) $st['last_ok'] = $now;
  $st['last_new'] = $new; $st['total_new'] = ($st['total_new'] ?? 0) + $new; kv_set('meta_state', $st);
  if ($new) q('INSERT INTO audit_log(user,action,entity,entity_id,detail) VALUES(?,?,?,?,?)', ['Meta Ads', 'sync', 'leads', null, "$new new lead(s)"]);
  return $err ? ['error' => $err, 'new' => $new] : ['ok' => true, 'new' => $new];
}

function meta_ingest($L, $form) {
  $mid = (string)($L['id'] ?? ''); if ($mid === '' || row('SELECT 1 FROM leads WHERE meta_id=?', [$mid]) || row('SELECT 1 FROM meta_gone WHERE meta_id=?', [$mid])) return 0; /* already here, or deleted by someone (trash.php meta_gone_add) */
  $f = []; $extra = [];
  foreach ($L['field_data'] ?? [] as $fd) {
    $k = strtolower($fd['name'] ?? ''); $v = trim(implode(', ', $fd['values'] ?? []));
    if ($v === '') continue;
    if (in_array($k, ['full_name', 'name'])) $f['name'] = $v;
    elseif ($k === 'first_name') $f['first'] = $v; elseif ($k === 'last_name') $f['last'] = $v;
    elseif (in_array($k, ['phone_number', 'phone', 'mobile', 'mobile_number'])) $f['phone'] = $v;
    elseif ($k === 'email') $f['email'] = $v;
    elseif ($k === 'city') $f['city'] = $v;
    elseif (in_array($k, ['street_address', 'address'])) $f['addr'] = $v;
    else $extra[] = ucfirst(str_replace('_', ' ', $fd['name'])) . ': ' . $v;
  }
  $name = $f['name'] ?? trim(($f['first'] ?? '') . ' ' . ($f['last'] ?? '')); if ($name === '') $name = 'Meta lead ' . substr($mid, -5);
  $phone = norm_phone($f['phone'] ?? '');
  $notes = $extra;
  if ($phone !== '') { $dup = row("SELECT id,name FROM leads WHERE phone<>'' AND substr(replace(replace(phone,' ',''),'+',''),-10)=? LIMIT 1", [substr($phone, -10)]); if ($dup) array_unshift($notes, "Possible duplicate of lead #{$dup['id']} ({$dup['name']})"); }
  $camp = trim((string)($L['campaign_name'] ?? '')); $cid = null;
  if ($camp !== '') { $c = row('SELECT id FROM campaigns WHERE name=?', [$camp]); if (!$c) { q('INSERT INTO campaigns(name,platform,status,objective) VALUES(?,?,?,?)', [$camp, 'Meta', 'Active', 'Leads']); $cid = (int)db()->lastInsertId(); } else $cid = (int)$c['id']; }
  $ts = strtotime($L['created_time'] ?? '') ?: time();
  q("INSERT INTO leads(name,phone,email,city,location,address,source,campaign_id,status,added_by,notes,meta_id,meta_form,meta_ad,meta_campaign,notify,created,updated,lead_type) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,1,?,?,'meta')",
    [$name, $phone, $f['email'] ?? '', $f['city'] ?? '', $f['city'] ?? '', $f['addr'] ?? '', 'Meta Ads', $cid, 'New', 'Meta Ads', implode("\n", $notes), $mid, $form['name'] ?? '', (string)($L['ad_name'] ?? ''), $camp, gmdate('Y-m-d H:i:s', $ts), gmdate('Y-m-d H:i:s')]);
  if (function_exists('lead_dup_alert')) lead_dup_alert((int)db()->lastInsertId(), 'Meta'); /* same number already a lead or customer: Duplicate bell (api/claims.php) */
  return 1;
}

function meta_public_state() {
  $st = meta_state(); $cfg = meta_cfg();
  return ['connected' => $cfg['token'] !== '' && $cfg['page_id'] !== '', 'last_try' => $st['last_try'], 'last_ok' => $st['last_ok'], 'last_error' => $st['last_error'], 'last_detail' => $st['last_detail'] ?? null, 'last_new' => $st['last_new'], 'total_new' => $st['total_new'], 'running' => ($st['running'] && time() - $st['running'] < 120), 'next_due' => $st['last_try'] ? $st['last_try'] + 1800 : 0, 'now' => time()];
}

function handle_meta($a) {
  $in = body();
  if (in_array($a, ['feed', 'sync', 'ack'])) need('leads', $a !== 'feed');
  if ($a === 'feed') {
    $sc = lead_scope('l');
    /* dup (api/claims.php lead_dup_tags, read before the number is masked): whether the same number enquired before */
    out(['leads' => array_map('lead_mask', lead_dup_tags(rows("SELECT l.id,l.name,l.phone,l.email,l.city,l.created,l.meta_campaign,l.meta_form,l.meta_ad,l.notes,l.source,l.status,l.assigned_to,l.customer_id,u.name owner_name FROM leads l LEFT JOIN users u ON u.id=l.assigned_to WHERE l.notify=1 AND $sc ORDER BY l.created DESC LIMIT 50"))),
      'count' => (int)row("SELECT COUNT(*) c FROM leads l WHERE l.notify=1 AND $sc")['c'],
      'day' => (int)row("SELECT COUNT(*) c FROM leads l WHERE l.notify=1 AND $sc AND l.created >= datetime('now','-1 day')")['c'], // the dashboard lists only leads from the last 24 hours
      /* "New leads to contact" on the dashboard (owner 2026-12-09, narrowed 2026-12-10 "dashboard - only show new leads"): open
         leads nobody has claimed yet that came in during the last 24 hours (created is UTC, like datetime('now')). A lead leaves
         the card when someone claims it, it is won, lost or becomes a customer, or it turns 24 hours old; older unclaimed leads
         stay on the Leads page and in the bell. Admins see them all, claimers the pool. Only the dashboard card uses pool. */
      'pool' => array_map('lead_mask', lead_dup_tags(rows("SELECT l.id,l.name,l.phone,l.email,l.city,l.created,l.meta_campaign,l.notes,l.source,l.status,l.assigned_to,l.customer_id FROM leads l
        WHERE (l.assigned_to IS NULL OR l.assigned_to=0) AND COALESCE(l.customer_id,0)=0 AND l.status NOT IN ('Won','Lost') AND COALESCE(l.nofeas,0)=0 AND l.created >= datetime('now','-1 day') AND $sc ORDER BY l.created DESC LIMIT 30"))),
      'pool_n' => (int)row("SELECT COUNT(*) c FROM leads l WHERE (l.assigned_to IS NULL OR l.assigned_to=0) AND COALESCE(l.customer_id,0)=0 AND l.status NOT IN ('Won','Lost') AND COALESCE(l.nofeas,0)=0 AND l.created >= datetime('now','-1 day') AND $sc")['c'],
      'state' => meta_public_state()]
      /* the admin's switch (api/claims.php lead_share), who switched it and when: the admin only. Nobody else is told it exists (owner
         2026-12-21: "no hint to other users"); with it off they simply get no unclaimed leads, as if a colleague had claimed them. */
      + (is_admin() ? ['share' => leads_shared() ? 1 : 0, 'share_by' => (string)(lead_share()['by'] ?? ''), 'share_at' => (int)(lead_share()['at'] ?? 0)] : []));
  }
  if ($a === 'sync') { $r = meta_sync(!empty($in['manual']) ? 20 : 1500); out($r + ['state' => meta_public_state()]); }
  if ($a === 'ack') {
    $id = (int)($in['id'] ?? 0);
    if (!empty($in['all'])) { q('UPDATE leads SET notify=0 WHERE notify=1 AND ' . (is_admin() ? '1=1' : 'assigned_to=' . uid())); out(['ok' => true]); }
    lead_need_write(lead_or_404($id));
    if (!empty($in['contacted'])) q("UPDATE leads SET notify=0, status=CASE WHEN status='New' THEN 'Contacted' ELSE status END, updated=CURRENT_TIMESTAMP WHERE id=?", [$id]);
    else q('UPDATE leads SET notify=0, updated=CURRENT_TIMESTAMP WHERE id=?', [$id]);
    audit('ack', 'leads', $id, !empty($in['contacted']) ? 'contacted' : 'seen'); out(['ok' => true]);
  }
  if (($_SESSION['role'] ?? '') !== 'admin') fail('Admin only', 403);
  /* POST meta/share {on: 1|0}: the switch on the dashboard card - share leads nobody has claimed with the team, or keep them for the admin */
  if ($a === 'share') {
    $on = !empty($in['on']) ? 1 : 0;
    kv_set('lead_share', ['on' => $on, 'by' => (string)($_SESSION['name'] ?? ''), 'at' => time()]);
    audit('lead_share', 'settings', null, $on ? 'new leads shared with the team' : 'new leads kept for the admin');
    out(['ok' => true, 'share' => $on]);
  }
  if ($a === 'config') {
    $c = meta_cfg();
    if ($c['cron_key'] === '') { $c['cron_key'] = bin2hex(random_bytes(16)); sec_cfg_set('meta_cfg', ['token'], $c); }
    out(['page_id' => $c['page_id'], 'form_ids' => $c['form_ids'], 'token_set' => $c['token'] !== '', 'token_hint' => $c['token'] !== '' ? '••••' . substr($c['token'], -4) : '', 'cron_key' => $c['cron_key'], 'state' => meta_public_state()]);
  }
  if ($a === 'save') {
    $c = meta_cfg();
    $c['page_id'] = preg_replace('/\D/', '', (string)($in['page_id'] ?? ''));
    $c['form_ids'] = preg_replace('/[^\d,\s]/', '', (string)($in['form_ids'] ?? ''));
    if (!empty($in['token'])) $c['token'] = trim((string)$in['token']);
    if (!empty($in['clear_token'])) $c['token'] = '';
    if ($c['cron_key'] === '') $c['cron_key'] = bin2hex(random_bytes(16));
    if (!empty($in['regen_key'])) $c['cron_key'] = bin2hex(random_bytes(16));
    sec_cfg_set('meta_cfg', ['token'], $c); audit('meta_config', 'settings', null, 'updated'); out(['ok' => true]);
  }
  if ($a === 'test') {
    $c = meta_cfg(); if ($c['token'] === '' || $c['page_id'] === '') fail('Save the Page ID and access token first');
    [$code, $j] = graph($c, $c['page_id'], ['fields' => 'name']);
    if (isset($j['error'])) { $d = meta_error_detail($j, 'Reading the Page'); out(['ok' => false, 'error' => $d['message'], 'detail' => $d]); }
    try { $c = meta_page_cfg($c); $forms = graph_all($c, $c['page_id'] . '/leadgen_forms', ['fields' => 'id,name,status', 'limit' => 50], 2, 'Reading the lead forms of the Page'); }
    catch (MetaError $e) { out(['ok' => false, 'error' => 'Connected to the page, but could not read lead forms: ' . $e->getMessage(), 'detail' => $e->d]); }
    out(['ok' => true, 'page' => $j['name'] ?? $c['page_id'], 'forms' => array_map(fn($f) => ['id' => $f['id'], 'name' => $f['name'] ?? ''], $forms)]);
  }
  fail('Unknown action', 404);
}

// Cron entry point (no session): api.php?m=meta&a=cron&key=...
function handle_meta_cron() {
  header('Content-Type: text/plain');
  $c = meta_cfg();
  /* the key comes in the X-Cron-Key header (an address with the key in it is written to the server's access log); a job set up before that still sends it in the address */
  $key = (string)($_SERVER['HTTP_X_CRON_KEY'] ?? ($_GET['key'] ?? ''));
  if ($c['cron_key'] === '' || $key === '' || !hash_equals($c['cron_key'], $key)) { http_response_code(403); echo 'forbidden'; exit; }
  $r = meta_sync(600);
  try { lead_autolost(); } catch (Throwable $e) { } /* the cron also runs when nobody has the CRM open */
  try { bk_auto_due(); } catch (Throwable $e) { error_log('automatic backup: ' . $e->getMessage()); }
  echo isset($r['error']) ? 'ERROR ' . $r['error'] : (isset($r['skipped']) ? 'SKIPPED ' . $r['skipped'] : 'OK ' . $r['new'] . ' new');
  exit;
}
