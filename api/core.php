<?php
// Auth + generic CRUD + domain modules (leads, customers, projects, quotes, checklist, files)

function handle_auth($a) {
  $in = body();
  $count = (int)row('SELECT COUNT(*) c FROM users')['c'];
  $old = dirname(__DIR__) . '/data/config.php'; // v1 single-password install -> first admin
  if ($count === 0 && is_file($old)) { $cfg = include $old; q('INSERT INTO users(name,username,hash,role) VALUES(?,?,?,?)', ['Admin', 'admin', $cfg['hash'], 'admin']); $count = 1; }
  $status = fn($boot) => ['setup' => $count === 0, 'auth' => !empty($_SESSION['uid']), 'user' => me(), 'brand' => branding(), 'stay' => !empty($_SESSION['uid']) ? (int)($_SESSION['stay'] ?? 0) : 0, 'app' => ['latest' => APP_LATEST, 'url' => APP_URL]] + (!empty($_SESSION['uid']) && $boot ? ['settings' => settings_out()] : []);
  if ($a === 'status') out($status(!empty($_GET['boot']))); /* boot=1: the settings come along, one request less at every start */
  if ($a === 'setup') {
    if ($count) fail('Already set up', 403);
    $u = trim($in['username'] ?? ''); $pw = $in['password'] ?? ''; $n = trim($in['name'] ?? '') ?: $u;
    if ($u === '') fail('Username is required'); sec_password_ok($pw, $u);
    q('INSERT INTO users(name,username,hash,role) VALUES(?,?,?,?)', [$n, $u, pw_hash($pw), 'admin']);
    login_as(row('SELECT * FROM users WHERE username=?', [$u])); audit('setup', 'users'); out(['ok' => true]);
  }
  if ($a === 'app_login') { /* the Android app opens: its device token signs the user in again without the password */
    $u = app_token_user($in['token'] ?? '');
    if ($u) { login_as($u); out(['ok' => true]); }
    fail('Please sign in again', 401);
  }
  if ($a === 'login') {
    $un = mb_substr(trim((string)($in['username'] ?? '')), 0, 60);
    login_guard_check($un);
    $u = row('SELECT * FROM users WHERE username=? AND active=1', [$un]);
    if (!$u) password_verify((string)($in['password'] ?? ''), PW_DUMMY); /* same work for an unknown username, so the answer time does not tell which usernames exist */
    if ($u && password_verify((string)($in['password'] ?? ''), $u['hash'])) {
      if (pw_stale($u['hash'])) q('UPDATE users SET hash=? WHERE id=?', [pw_hash($in['password']), $u['id']]);
      login_guard_ok($un); login_as($u);
      $stay = !empty($in['phone']) && empty($in['app']) ? sec_stay_until() : 0; /* a phone: signed in until office end time (the Android app has its own device token) */
      $rem = !empty($in['remember']) && empty($in['app']); /* "Remember this device": signed in for REMEMBER_DAYS on this browser, phone or computer, closed or not */
      if ($rem) { $stay = time() + REMEMBER_DAYS * 86400; $_SESSION['rem'] = 1; }
      if ($stay) { $_SESSION['stay'] = $stay; sec_stay_cookie($stay); }
      audit('login', 'users', $u['id'], 'from ' . client_ip() . ($rem ? ' · device remembered until ' . date('d M H:i', $stay) : ($stay ? ' · phone, until ' . date('H:i', $stay) : ''))); out(['ok' => true, 'stay' => $stay, 'status' => $status(true)] + (!empty($in['app']) ? ['app_token' => app_token_issue($u['id'], (string)($in['device'] ?? ''))] : [])); } /* status: what boot() would ask for next, so the app opens without one more round trip */
    usleep(400000); /* a wrong guess waits (a right password does not) */
    login_guard_fail($un);
    fail('Wrong username or password', 401);
  }
  if ($a === 'logout') { if (!empty($_SESSION['uid'])) audit('logout', 'users', (int)$_SESSION['uid']); if (!empty($in['app_token'])) app_token_drop($in['app_token']); session_unset(); session_destroy(); setcookie(session_name(), '', ['expires' => 1, 'path' => '/', 'httponly' => true, 'samesite' => 'Strict', 'secure' => !empty($_SERVER['HTTPS'])]); out(['ok' => true]); }
  if (empty($_SESSION['uid'])) fail('Unauthorized', 401);
  if ($a === 'password') {
    $u = row('SELECT * FROM users WHERE id=?', [$_SESSION['uid']]);
    if (!password_verify($in['old'] ?? '', $u['hash'])) fail('Wrong current password', 401);
    sec_password_ok((string)($in['new'] ?? ''), $u['username']);
    q('UPDATE users SET hash=?, sess_ver=sess_ver+1 WHERE id=?', [pw_hash($in['new']), $u['id']]); // signs out every other device
    $_SESSION['sv'] = (int)row('SELECT sess_ver FROM users WHERE id=?', [$u['id']])['sess_ver']; audit('password', 'users', $u['id']); out(['ok' => true]);
  }
  fail('Unknown action', 404);
}
function login_as($u) { session_regenerate_id(true); $_SESSION['sv'] = (int)($u['sess_ver'] ?? 0); $_SESSION['seen'] = time(); $_SESSION['uid'] = (int)$u['id']; $_SESSION['role'] = $u['role']; $_SESSION['username'] = $u['username']; $_SESSION['name'] = $u['name']; }
function me() {
  if (empty($_SESSION['uid'])) return null;
  $r = roles()[$_SESSION['role']] ?? [[], []]; $cc = can_claim();
  $u = row('SELECT avatar, nav FROM users WHERE id=?', [$_SESSION['uid']]); $nav = json_decode((string)($u['nav'] ?? ''), true);
  return ['avatar' => (string)($u['avatar'] ?? ''), 'nav' => is_array($nav) ? $nav : null, 'id' => $_SESSION['uid'], 'name' => $_SESSION['name'], 'username' => $_SESSION['username'], 'role' => $_SESSION['role'], 'role_name' => ROLE_NAMES[$_SESSION['role']] ?? $_SESSION['role'], 'read' => alog_read_add($cc && $r[0] !== '*' ? array_values(array_unique(array_merge($r[0], claim_grants($_SESSION['role'])))) : $r[0]), 'write' => $cc && $r[1] !== '*' ? array_values(array_unique(array_merge($r[1], claim_grants($_SESSION['role'])))) : $r[1], 'can_claim' => $cc ? 1 : 0];
}

function handle_crud($t, $a) {
  global $E;
  [$mod, $cols] = $E[$t];
  $in = body();
  need($mod, in_array($a, ['save', 'delete', 'convert', 'revert']));
  if ($t === 'leads') lead_guard($a, $in);
  if ($t === 'customers') cust_guard($a, $in);
  switch ($a) {
    case 'list':
      if ($t === 'customers') out(array_map(fn($r) => mask_customer(strip_fin($r)), rows("SELECT c.*, p.id project_id, p.stage, COALESCE(" . STAGE_SINCE . ", p.created) stage_since, COALESCE(NULLIF(c.plant_kw,0), p.kw) kw, (SELECT COUNT(*) FROM projects WHERE customer_id=c.id) projects, (SELECT f.paid FROM fees f WHERE f.customer_id=c.id AND f.kind='feasibility') feas, ou.name owner_name, ou.role owner_role, (SELECT rf.name FROM referrers rf WHERE rf.id=c.referrer_id) referrer_name
        FROM customers c LEFT JOIN projects p ON p.id=(SELECT id FROM projects WHERE customer_id=c.id ORDER BY id DESC LIMIT 1) LEFT JOIN users ou ON ou.id=c.owner_id WHERE " . cust_scope('c') . " ORDER BY c.created DESC, c.id DESC")));
      if ($t === 'projects') out(array_map('strip_fin', rows('SELECT p.*, c.name customer, c.phone, COALESCE((SELECT SUM(amount) FROM payments WHERE project_id=p.id),0) paid FROM projects p LEFT JOIN customers c ON c.id=p.customer_id WHERE ' . cust_scope('c') . ' ORDER BY p.updated DESC')));
      $w = []; $args = [];
      foreach (['customer_id','project_id','campaign_id','lead_id','status','stage','source','assigned_to'] as $f)
        if (in_array($f, $cols) && isset($_GET[$f]) && $_GET[$f] !== '') { $w[] = "$f=?"; $args[] = $_GET[$f]; }
      /* quotes: the list needs no doc (a maker quotation's doc is 8-10 KB) or old-style items/terms; quotes/get still returns them */
      /* ...plus who owns it: the customer's owner, else whoever claimed the lead (name + role, so the list can mark a Business Associate) */
      if ($t === 'quotes') out(rows('SELECT q.id,q.customer_id,q.lead_id,q.number,q.date,q.gst_rate,q.subsidy,q.status,q.total,q.created,q.updated, u.id owner_id, u.name owner_name, u.role owner_role, CASE WHEN s.file<>\'\' THEN \'signed\' WHEN s.req_by>0 THEN \'waiting\' ELSE \'\' END sign_state, s.signed_at, CASE WHEN COALESCE(q.doc,\'\') NOT IN (\'\',\'null\',\'{}\',\'[]\') THEN 1 ELSE 0 END maker
        FROM quotes q LEFT JOIN quote_sign s ON s.quote_id=q.id LEFT JOIN customers c ON c.id=q.customer_id LEFT JOIN leads l ON l.id=q.lead_id LEFT JOIN users u ON u.id=COALESCE(NULLIF(c.owner_id,0), NULLIF(l.assigned_to,0))'
        . ($w ? ' WHERE ' . implode(' AND ', array_map(fn($x) => 'q.' . $x, $w)) : '') . ' ORDER BY q.updated DESC, q.id DESC', $args));
      $sel = '*';
      out(rows("SELECT $sel FROM $t" . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY updated DESC, id DESC', $args));
    case 'get':
      $r = row("SELECT * FROM $t WHERE id=?", [(int)($_GET['id'] ?? 0)]); if (!$r) fail('Not found', 404);
      $r = in_array($t, ['projects', 'customers', 'leads']) ? strip_fin(detail($t, $r)) : detail($t, $r);
      if ($t === 'customers') { $r['owner_name'] = owner_name($r['owner_id'] ?? 0); $r['exec_name'] = owner_name($r['exec_id'] ?? 0); if (!can('quotes')) $r['quotes'] = []; if (!can('files')) $r['files'] = []; }
      if (!empty($_GET['open']) && $t === 'customers') alog_open($t, (int)$r['id'], (string)($r['name'] ?? '')); /* Audit log: who opened it (api/auditlog.php) */
      out($t === 'customers' ? mask_customer($r) : $r);
    case 'save':
      $v = pick($in, $cols);
      if ($t === 'leads' || $t === 'customers') $v['lead_type'] = lead_type_save($t, $in, (int)($in['id'] ?? 0));
      if ($t === 'payments') {
        $v['src'] = strtolower($v['src']) === 'bank' ? 'bank' : 'customer'; /* who paid: always exactly 'bank' (loan disbursement) or 'customer' */
        /* bank_part: which loan disbursement a bank payment is, '1' or '2' (owner, 2026-11-30: "payment for bank loan party - customer
           portion, part 1 and part 2"); '' = not set. A customer payment has none. A save without the field (an older page) keeps the saved one. */
        $was = !empty($in['id']) ? (string)(row('SELECT bank_part FROM payments WHERE id=?', [(int)$in['id']])['bank_part'] ?? '') : '';
        $bp = array_key_exists('bank_part', $in) ? (string)$in['bank_part'] : $was;
        $v['bank_part'] = $v['src'] === 'bank' && in_array($bp, ['1', '2'], true) ? $bp : '';
      }
      /* KSEB sub division / division / circle follow the consumer number or section office (api/kseb_offices.php) */
      if ($t === 'customers') $v = kseb_autofill($v, !empty($in['id']) ? row('SELECT consumer_no, kseb_section, kseb_subdivision, kseb_division, kseb_circle FROM customers WHERE id=?', [(int)$in['id']]) : null);
      if (isset($v['name']) && $v['name'] === '') fail('Name required');
      if (($t === 'customers' || $t === 'leads') && mail_is_own($v['email'] ?? '')) fail(MAIL_OWN_MSG); /* api/mail.php */
      $onb =($t === 'customers' && empty($in['id'])) ? onboard_check($in) : null; /* a new customer comes with the approved quotation and the plant cost (api/onboard.php) */
      if ($t === 'projects' && !$v['customer_id']) fail('Select a customer');
      if ($t === 'quotes') { $v = prep_quote($v, $in); }
      if ($t === 'projects') $v['stage'] = 'Customer';
      /* a project nobody has worked on yet is already there for this customer: New project fills that one in (no duplicate; api/pipeline.php) */
      $reuse = false; if ($t === 'projects' && empty($in['id']) && ($bl = proj_blank((int)$v['customer_id']))) { $in['id'] = $bl; $reuse = true; }
      if ($t === 'leads' && $v['status'] === '') $v['status'] = 'New';
      if ($t === 'leads') { $v['site'] = lead_json_clean($in['site'] ?? '', LEAD_SITE_KEYS); $v['plant'] = lead_json_clean($in['plant'] ?? '', LEAD_PLANT_KEYS);
        [$v['kw'], $v['plant']] = cap_lead_sync($v['kw'], $v['plant'], !empty($in['id']) ? row('SELECT kw FROM leads WHERE id=?', [(int)$in['id']]) : null); } /* Interested kW and Proposed capacity are one figure */
      $tfMark = null; /* KSEB consumer no. + transformer feasibility (api/plant.php): a page opened before the change keeps them; [tf_on, tf_by] when the check changed */
      if ($t === 'leads') [$v, $tfMark] = lead_tf_save($v, $in, !empty($in['id']) ? row('SELECT consumer_no, tf_status, tf_kw FROM leads WHERE id=?', [(int)$in['id']]) : null);
      $refWhy = ''; /* referrer_id is not a saved column (api/referral.php): only a NEW lead / customer takes it, below */
      if (!empty($in['id'])) {
        $id = (int)$in['id'];
        if ($t === 'projects') { $prot = ['stage', 'amc_start', 'amc_end', 'amc_interval']; if (!can('finance')) array_push($prot, 'cost', 'subsidy_amount'); foreach ($prot as $k) unset($v[$k]); $cols = array_values(array_diff($cols, $prot)); }
        if ($t === 'leads' && !can('finance')) { unset($v['budget']); $cols = array_values(array_diff($cols, ['budget'])); }
        if ($t === 'customers') { unset($v['added_by']); $cols = array_values(array_diff($cols, ['added_by'])); if (strpos((string)($v['bank_account'] ?? ''), '•') !== false) { unset($v['bank_account']); $cols = array_values(array_diff($cols, ['bank_account'])); }
          $drop = []; foreach (['aadhaar_no', 'pan_no'] as $k) if (strpos((string)($v[$k] ?? ''), '•') !== false) $drop[] = $k;
          if (!can('loans', true)) $drop = array_merge($drop, LOAN_COLS);
          foreach ($drop as $k) unset($v[$k]); $cols = array_values(array_diff($cols, $drop)); }
        if ($t === 'leads') { $keep = ['added_by','meta_id','meta_form','meta_ad','meta_campaign','notify','assigned_to','claimed_at']; foreach ($keep as $k) unset($v[$k]); $cols = array_values(array_diff($cols, $keep)); }
        $set = implode(',', array_map(fn($c) => "$c=:$c", $cols));
        $v['id'] = $id;
        $oldL = $t === 'leads' ? (row('SELECT remark, phone, status FROM leads WHERE id=?', [$id]) ?: []) : []; $oldRm = (string)($oldL['remark'] ?? '');
        $oldC = $t === 'customers' ? row('SELECT id, phone, alt_phone, alt_phone2, code_phone FROM customers WHERE id=?', [$id]) : null;
        q("UPDATE $t SET $set, updated=CURRENT_TIMESTAMP WHERE id=:id", $v);
        if ($oldC) cust_code_tidy($oldC); /* the OTP tick follows its number, or goes with it (api/profile.php) */
        if ($t === 'leads' && array_key_exists('remark', $v)) lead_remark_log($id, $oldRm, (string)$v['remark']); /* remark history */
        if ($t === 'leads') q('UPDATE leads SET notify=0 WHERE id=? AND notify=1', [$id]); // edited → no longer a "new lead to contact"
        if ($t === 'leads' && array_key_exists('phone', $v) && lead_p10($v['phone']) !== lead_p10($oldL['phone'] ?? '')) lead_dup_alert($id); /* a number changed to one already in the CRM */
        if ($t === 'leads' && ($v['status'] ?? '') === 'Lost' && ($oldL['status'] ?? '') !== 'Lost') q("UPDATE leads SET callback_at='', callback_note='', callback_sent=0 WHERE id=?", [$id]); /* a lost lead gets no more call-back reminders (owner 2026-12-09) */
        if ($t === 'leads' && isset($v['status']) && ($v['status'] === 'Lost') !== (($oldL['status'] ?? '') === 'Lost')) $v['status'] === 'Lost' ? lead_lost_set($id, lost_reason_in($in['lost_why'] ?? ''), empty($in['lost_new']) ? '' : (string)($in['lost_note'] ?? ''), $_SESSION['name'] ?? '') : lead_lost_clear($id); /* api/sales_report.php */
        audit('update', $t, $id, $v['name'] ?? ($v['title'] ?? ''));
        if ($reuse) { sv_on_pipeline($v['customer_id'], $id); cust_cost_to_project($v['customer_id'], $id); }
        if ($t === 'quotes') q('UPDATE quotes SET edit_by=? WHERE id=?', [uid(), $id]);
        if ($t === 'customers') ref_sync($id); /* a customer who refers others: the referrer's name and phone follow */
      } else {
        if ($t === 'customers') $v['added_by'] = $_SESSION['name'] ?? '';
        if ($t === 'leads') { $v['added_by'] = $_SESSION['name'] ?? ''; $v['notify'] = 0;
          // a lead added by a staff member is automatically claimed by them; admin-added leads start unclaimed
          if (!is_admin()) { $v['assigned_to'] = uid(); $v['claimed_at'] = gmdate('Y-m-d H:i:s'); } else { $v['assigned_to'] = (int)($in['assigned_to'] ?? 0) ?: null; $v['claimed_at'] = $v['assigned_to'] ? gmdate('Y-m-d H:i:s') : ''; } }
        q("INSERT INTO $t(" . implode(',', $cols) . ') VALUES(' . implode(',', array_map(fn($c) => ":$c", $cols)) . ')', $v);
        $id = (int)db()->lastInsertId(); audit('create', $t, $id, $v['name'] ?? ($v['title'] ?? ''));
        if ($t === 'customers') q('UPDATE customers SET owner_id=? WHERE id=?', [uid(), $id]); // whoever adds a customer owns it
        if ($t === 'leads') { lead_remark_log($id, '', (string)($v['remark'] ?? '')); lead_dup_alert($id); } /* same number already a lead or customer: Duplicate bell */
        if ($t === 'customers') onboard_store($id, $onb);
        if (($t === 'leads' || $t === 'customers') && (int)($in['referrer_id'] ?? 0)) $refWhy = ref_set($t, $id, (int)$in['referrer_id'], (string)($in['referrer_phone'] ?? '')); /* "Referred by" chosen on the new-lead / new-customer form */
        if ($t === 'projects') { step_log($id, 'Customer', 'Project created'); sv_on_pipeline($v['customer_id'], $id); /* on the pipeline → on the site survey list */ }
        if ($t === 'projects') cust_cost_to_project($v['customer_id'], $id); /* no value typed: the plant cost agreed with the customer */
        if ($t === 'quotes') q('UPDATE quotes SET made_by=?, edit_by=? WHERE id=?', [uid(), uid(), $id]);
        if ($t === 'quotes' && $v['number'] === '') {
          $c = settings()['company'];
          q('UPDATE quotes SET number=? WHERE id=?', [($c['quote_prefix'] ?: 'Q') . '-' . date('y') . '-' . str_pad($id, 4, '0', STR_PAD_LEFT), $id]);
        }
      }
      if ($t === 'projects' && trim((string)($v['application_no'] ?? '')) !== '' && (int)($v['customer_id'] ?? 0)) {
        $an = mb_substr(trim((string)$v['application_no']), 0, 120); [$pd] = plant_get((int)$v['customer_id']);
        if ($an !== (string)($pd['application_no'] ?? '')) plant_patch((int)$v['customer_id'], ['application_no' => $an]);
      }
      if ($t === 'leads' && $tfMark !== null) q('UPDATE leads SET tf_on=?, tf_by=? WHERE id=?', [$tfMark[0], $tfMark[1], $id]);
      if ($t === 'leads' && array_key_exists('appt', $v) && (string)$v['appt'] === '') q("UPDATE leads SET appt_time='', appt_note='' WHERE id=? AND (appt_time<>'' OR appt_note<>'')", [$id]); /* appointment date cleared on the form: its time and note go too */
      if ($t === 'projects') cap_from_project($id); /* the system size is the customer's plant capacity, shown everywhere */
      if ($t === 'projects' && (int)($v['customer_id'] ?? 0)) ref_recalc((int)$v['customer_id']); /* a waiting referral reward follows the kW */
      out(['id' => $id] + ($refWhy !== '' ? ['referrer_error' => $refWhy] : []) + ($t === 'leads' ? claim_state($id) : [])); /* leads: the claim clock may have moved with the appointment */
    case 'delete':
      $id = (int)($in['id'] ?? 0);
      /* All or nothing: the write lock is taken before the first step, so the delete cannot stop half-way (another request holding
         the database) and leave a record with part of its projects, papers and notes gone. An error undoes every step. */
      db()->exec('BEGIN IMMEDIATE');
      if ($t === 'leads') sv_keep_for_customer($id); /* already a customer: the site survey stays with the customer */
      trash_crud($t, $id); // snapshot into the Recycle bin first (restorable for 72 hours)
      if ($t === 'customers') {
        q('DELETE FROM kseb_logins WHERE customer_id=?', [$id]); q('DELETE FROM plant WHERE customer_id=?', [$id]); q('DELETE FROM subsidy_log WHERE customer_id=?', [$id]); q('DELETE FROM subsidy_remarks WHERE customer_id=?', [$id]); q('DELETE FROM subsidy_track WHERE customer_id=?', [$id]); q('DELETE FROM fees WHERE customer_id=?', [$id]); q('DELETE FROM gen_docs WHERE customer_id=?', [$id]); q('DELETE FROM commissions WHERE customer_id=?', [$id]); q('DELETE FROM cust_cost WHERE customer_id=?', [$id]); q('DELETE FROM acc_track WHERE customer_id=?', [$id]);
        foreach (rows('SELECT id FROM projects WHERE customer_id=?', [$id]) as $p) purge_project($p['id']);
        trash_purge_service($id); /* tickets, jobs, AMC, claims, bills, readings: in the bin with the customer (trash_spec_customer) */
        ref_customer_gone($id); /* its referral reward too; if this customer referred others, they keep the referrer as a person */
        qs_purge_where('customer_id=?', [$id]); q('DELETE FROM quotes WHERE customer_id=?', [$id]); q('DELETE FROM messages WHERE customer_id=?', [$id]); q('UPDATE leads SET customer_id=NULL WHERE customer_id=?', [$id]);
      }
      if ($t === 'projects') { purge_project($id); q('DELETE FROM project_steps WHERE project_id=?', [$id]); q('DELETE FROM stage_data WHERE project_id=?', [$id]); q('DELETE FROM services WHERE project_id=? AND ticket_id IS NULL', [$id]); q('UPDATE tasks SET project_id=NULL WHERE project_id=?', [$id]); /* its tasks stay, linked to the customer */ }
      if ($t === 'leads' || $t === 'customers') { $col = $t === 'leads' ? 'lead_id' : 'customer_id';
        foreach (rows("SELECT id FROM discussions WHERE $col=?", [$id]) as $d) { q('DELETE FROM disc_msgs WHERE discussion_id=?', [$d['id']]); q('DELETE FROM disc_reads WHERE discussion_id=?', [$d['id']]); }
        q("DELETE FROM discussions WHERE $col=?", [$id]); q("DELETE FROM notifs WHERE $col=?", [$id]); tsk_purge_for($col, $id); /* linked tasks: in the bin with the record */ sv_purge_for($col, $id); /* and the site survey */ }
      if ($t === 'campaigns') { q('DELETE FROM ad_spend WHERE campaign_id=?', [$id]); q('UPDATE leads SET campaign_id=NULL WHERE campaign_id=?', [$id]); }
      if ($t === 'quotes') qs_purge_where('id=?', [$id]);
      if ($t === 'leads') { /* the lead's own quotations go with it (snapshotted into the same Recycle bin entry by trash_spec_lead) */
        $lq = 'SELECT id FROM quotes WHERE ' . LEAD_OWN_QUOTES;
        foreach (rows('SELECT id, number FROM quotes WHERE ' . LEAD_OWN_QUOTES, [$id]) as $oq) audit('delete', 'quotes', (int)$oq['id'], trim(($oq['number'] ?: 'Quotation') . ' · with lead #' . $id)); /* its own Audit log line */
        q("DELETE FROM notes WHERE entity='quotes' AND entity_id IN ($lq)", [$id]); q("DELETE FROM notifs WHERE quote_id IN ($lq)", [$id]);
        qs_purge_where(LEAD_OWN_QUOTES, [$id]); q('DELETE FROM quotes WHERE ' . LEAD_OWN_QUOTES, [$id]); }
      q("DELETE FROM $t WHERE id=?", [$id]); q('DELETE FROM notes WHERE entity=? AND entity_id=?', [$t, $id]);
      audit('delete', $t, $id); db()->exec('COMMIT'); out(['ok' => true]);
    case 'revert': // customer → back to leads (undo a conversion)
      if ($t !== 'customers') fail('Unknown action', 404);
      need('leads', true);
      $cu = row('SELECT * FROM customers WHERE id=?', [(int)($in['id'] ?? 0)]); if (!$cu) fail('Customer not found', 404);
      // what a revert would delete: projects (status, steps, checklist, payments) and every uploaded document
      $projs = rows('SELECT id, title, stage, kw FROM projects WHERE customer_id=?', [$cu['id']]);
      $pids = array_map(fn($p) => (int)$p['id'], $projs); $pin = $pids ? implode(',', $pids) : '0';
      $nf = (int)row("SELECT COUNT(*) c FROM files WHERE customer_id=? OR project_id IN ($pin)", [$cu['id']])['c'];
      $pay = row("SELECT COUNT(*) n, COALESCE(SUM(amount),0) s FROM payments WHERE project_id IN ($pin)");
      if (($projs || $nf) && empty($in['confirm'])) {
        $o = ['confirm' => 1, 'name' => $cu['name'], 'projects' => array_map(fn($p) => ['title' => $p['title'], 'stage' => $p['stage'], 'kw' => $p['kw']], $projs), 'docs' => $nf, 'payments' => (int)$pay['n']];
        if (can('finance')) $o['paid'] = (float)$pay['s'];
        out($o);
      }
      if ((int)$pay['n'] && !is_admin()) fail('This customer has recorded payments. Only an admin can revert it to a lead.', 403);
      $linked = array_column(rows('SELECT id FROM leads WHERE customer_id=?', [$cu['id']]), 'id');
      db()->exec('BEGIN IMMEDIATE'); /* all or nothing, as in delete */
      trash_put('Customer (reverted to lead)', $cu['name'] . ($projs ? ' · ' . count($projs) . ' project(s)' : '') . ($nf ? " · $nf document(s)" : ''), trash_spec_customer($cu['id'], false), [], array_merge([['leads', 'customer_id', $cu['id'], $linked]], ref_relink($cu['id'])));
      foreach ($pids as $pid) { purge_project($pid); q('DELETE FROM project_steps WHERE project_id=?', [$pid]); q('DELETE FROM stage_data WHERE project_id=?', [$pid]); q('DELETE FROM services WHERE project_id=? AND ticket_id IS NULL', [$pid]); q('DELETE FROM projects WHERE id=?', [$pid]); }
      trash_purge_service($cu['id']); /* in the bin with the customer (trash_spec_customer) */
      tsk_purge_for('customer_id', $cu['id']); /* linked staff tasks too */
      foreach (rows('SELECT path FROM files WHERE customer_id=?', [$cu['id']]) as $f) @unlink(dirname(__DIR__) . '/data/uploads/' . basename($f['path']));
      q('DELETE FROM files WHERE customer_id=?', [$cu['id']]);
      $gone = ($projs ? count($projs) . ' project(s) incl. status & ' . (int)$pay['n'] . ' payment(s), ' : '') . ($nf ? "$nf document(s)" : '');
      $why = mb_substr(trim((string)($in['reason'] ?? '')), 0, 300);
      $stamp = date('d M Y') . ' · reverted from customer by ' . ($_SESSION['name'] ?? '') . ($why ? ": $why" : '');
      $hasQuote = (int)row('SELECT COUNT(*) c FROM quotes WHERE customer_id=?', [$cu['id']])['c'] > 0;
      $l = row('SELECT * FROM leads WHERE customer_id=? ORDER BY id DESC LIMIT 1', [$cu['id']]);
      if ($l) { // the lead it came from: reopen it
        $old = trim((string)($l['notes'] ?? ''));
        q('UPDATE leads SET customer_id=NULL, status=?, notes=?, updated=CURRENT_TIMESTAMP WHERE id=?', [$hasQuote ? 'Quoted' : 'Contacted', $old === '' ? $stamp : $old . "\n" . $stamp, $l['id']]);
        $lid = (int)$l['id'];
      } else { // customer was added directly: create a lead from it
        q('INSERT INTO leads(name,phone,email,address,city,location,source,status,added_by,assigned_to,claimed_at,kw,notes) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)',
          [$cu['name'], $cu['phone'], $cu['email'], $cu['address'], $cu['district'], $cu['address'], 'Customer (reverted)', $hasQuote ? 'Quoted' : 'Contacted', $_SESSION['name'] ?? '', uid(), date('Y-m-d H:i:s'), $cu['kw'] ?? null, trim(($cu['notes'] ?? '') . "\n" . $stamp)]);
        $lid = (int)db()->lastInsertId(); q('UPDATE leads SET lead_type=? WHERE id=?', [lead_type_of($cu, 'customers'), $lid]);
      }
      q('UPDATE leads SET customer_id=NULL WHERE customer_id=?', [$cu['id']]);
      q('UPDATE leads SET referrer_id=? WHERE id=?', [(int)($cu['referrer_id'] ?? 0) ?: null, $lid]); /* who referred them goes back to the lead */
      ref_customer_gone($cu['id']); /* the referral reward went to the bin with the customer */
      q('UPDATE quotes SET lead_id=COALESCE(lead_id, ?), customer_id=NULL WHERE customer_id=?', [$lid, $cu['id']]); // quotes stay with the lead
      q("UPDATE notes SET entity='leads', entity_id=? WHERE entity='customers' AND entity_id=?", [$lid, $cu['id']]);
      q('UPDATE discussions SET lead_id=?, customer_id=NULL WHERE customer_id=?', [$lid, $cu['id']]); q('UPDATE notifs SET lead_id=?, customer_id=NULL WHERE customer_id=?', [$lid, $cu['id']]); // discussions follow it back
      q('UPDATE surveys SET lead_id=?, customer_id=NULL WHERE customer_id=?', [$lid, $cu['id']]); // so does the site survey
      q('UPDATE messages SET lead_id=COALESCE(lead_id, ?), customer_id=NULL WHERE customer_id=?', [$lid, $cu['id']]); // WhatsApp log stays with the lead
      q('DELETE FROM kseb_logins WHERE customer_id=?', [$cu['id']]); q('DELETE FROM plant WHERE customer_id=?', [$cu['id']]); q('DELETE FROM subsidy_log WHERE customer_id=?', [$cu['id']]); q('DELETE FROM subsidy_remarks WHERE customer_id=?', [$cu['id']]); q('DELETE FROM subsidy_track WHERE customer_id=?', [$cu['id']]); q('DELETE FROM fees WHERE customer_id=?', [$cu['id']]); q('DELETE FROM gen_docs WHERE customer_id=?', [$cu['id']]); q('DELETE FROM commissions WHERE customer_id=?', [$cu['id']]); q('DELETE FROM cust_cost WHERE customer_id=?', [$cu['id']]); q('DELETE FROM acc_track WHERE customer_id=?', [$cu['id']]); q('DELETE FROM customers WHERE id=?', [$cu['id']]);
      audit('revert', 'customers', $cu['id'], "{$cu['name']} → lead $lid" . ($why ? " · $why" : '') . ($gone ? " · deleted $gone" : ''));
      db()->exec('COMMIT');
      out(['lead_id' => $lid, 'reopened' => $l ? 1 : 0]);
    case 'convert':
      if ($t !== 'leads') fail('Unknown action', 404);
      $l = row('SELECT * FROM leads WHERE id=?', [(int)($in['id'] ?? 0)]); if (!$l) fail('Not found', 404);
      if ($l['customer_id']) out(['customer_id' => $l['customer_id']]);
      $onb = onboard_check($in); /* approved quotation + plant cost */
      out(['customer_id' => lead_convert($l, $onb)]);
  }
  fail('Unknown action', 404);
}

/* Lead → customer. $onb = approved quotation + plant cost (null when the lead converts itself because its feasibility was paid);
   $owner = who keeps the customer when nobody claimed the lead (default: the person doing it). Returns the new customer id. */
function lead_convert(array $l, $onb, $owner = 0, $why = '') {
  q('INSERT INTO customers(name,phone,email,address,district,notes,added_by,owner_id) VALUES(?,?,?,?,?,?,?,?)', [$l['name'], $l['phone'], $l['email'], trim(($l['city'] ? $l['city'] . ', ' : '') . ($l['location'] ?: $l['address'])), $l['city'] ?? '', $l['notes'], $_SESSION['name'] ?? '', (int)$l['assigned_to'] ?: ((int)$owner ?: uid())]); // the lead's owner keeps the customer
  $cid = (int)db()->lastInsertId(); q('UPDATE customers SET lead_type=? WHERE id=?', [lead_type_of($l), $cid]); // the incentive follows the lead type
  if (($cn = trim((string)($l['consumer_no'] ?? ''))) !== '') { /* the lead's KSEB consumer no. → the customer, with its section / sub division / division / circle */
    $kv = kseb_autofill(['consumer_no' => $cn] + array_fill_keys(array_keys(KSEB_OFFICE_FIELDS), ''));
    q('UPDATE customers SET consumer_no=?, kseb_section=?, kseb_subdivision=?, kseb_division=?, kseb_circle=? WHERE id=?', [$kv['consumer_no'], $kv['kseb_section'], $kv['kseb_subdivision'], $kv['kseb_division'], $kv['kseb_circle'], $cid]); }
  q("UPDATE leads SET customer_id=?, status='Won', updated=CURRENT_TIMESTAMP WHERE id=?", [$cid, $l['id']]);
  q('UPDATE tasks SET customer_id=? WHERE lead_id=? AND customer_id IS NULL', [$cid, $l['id']]); /* the lead's tasks show on the new customer too */
  notfe_to_customer($l, $cid); lead_to_customer_plant($l, $cid); cap_reconcile($cid); /* the capacity asked for on the lead is the customer's plant capacity until changed */
  // site condition + proposed plant → customer's Plant details
  onboard_store($cid, $onb);
  q('UPDATE quotes SET customer_id=? WHERE lead_id=? AND customer_id IS NULL', [$cid, $l['id']]);
  q('UPDATE discussions SET customer_id=?, lead_id=NULL WHERE lead_id=?', [$cid, $l['id']]); q('UPDATE notifs SET customer_id=?, lead_id=NULL WHERE lead_id=?', [$cid, $l['id']]);
  q('UPDATE fees SET customer_id=? WHERE lead_id=? AND customer_id IS NULL', [$cid, $l['id']]); /* its Finance lists (Feasibility fee) follow */
  ref_on_convert($l['id'], $cid); /* who referred the lead → the customer, and the referral reward starts (api/referral.php) */
  audit('convert', 'leads', $l['id'], "→ customer $cid" . ($why ? " · $why" : ''));
  return $cid;
}

function purge_project($id) { // files were already moved to the Recycle bin by trash_put
  foreach (rows('SELECT path FROM files WHERE project_id=?', [$id]) as $f) @unlink(dirname(__DIR__) . '/data/uploads/' . basename($f['path']));
  q('DELETE FROM files WHERE project_id=?', [$id]); q('DELETE FROM checklist WHERE project_id=?', [$id]);
  q('DELETE FROM payments WHERE project_id=?', [$id]); q('DELETE FROM acc_costs WHERE project_id=?', [$id]); q('DELETE FROM notes WHERE entity=? AND entity_id=?', ['projects', $id]);
}

function prep_quote($v, $in) {
  $items = $in['items'] ?? []; if (is_string($items)) $items = json_decode($items, true) ?: [];
  $clean = []; $sub = 0;
  foreach ($items as $i) { $d = trim($i['desc'] ?? ''); if ($d === '') continue; $qty = (float)($i['qty'] ?? 1); $rate = (float)($i['rate'] ?? 0); $clean[] = ['desc' => $d, 'qty' => $qty, 'rate' => $rate]; $sub += $qty * $rate; }
  $v['items'] = json_encode($clean, JSON_UNESCAPED_UNICODE);
  $v['total'] = round($sub + $sub * $v['gst_rate'] / 100, 2);
  if ($v['status'] === '') $v['status'] = 'Draft';
  if ($v['date'] === '') $v['date'] = date('Y-m-d');
  return $v;
}

function detail($t, $r) {
  $id = (int)$r['id'];
  $notes = fn() => rows('SELECT * FROM notes WHERE entity=? AND entity_id=? ORDER BY id DESC', [$t, $id]);
  if ($t === 'leads') { $r['notes_log'] = $notes(); $r['messages'] = is_ba() ? [] : rows('SELECT * FROM messages WHERE lead_id=? ORDER BY id DESC', [$id]);
    $r['own_quotes'] = lead_own_quotes($id); $r['own_survey'] = $r['customer_id'] ? 0 : (int)row('SELECT COUNT(*) n FROM surveys WHERE lead_id=?', [$id])['n']; } /* {n, signed}: what the delete prompt says goes to the Recycle bin with the lead */
  if ($t === 'projects' && can('survey')) $r['survey'] = sv_brief($r['customer_id']); /* the project page shows where the site survey stands */
  if ($t === 'customers') {
    $r['notes_log'] = $notes();
    $r['projects'] = rows('SELECT p.*, COALESCE((SELECT SUM(amount) FROM payments WHERE project_id=p.id),0) paid FROM projects p WHERE customer_id=? ORDER BY id DESC', [$id]);
    $r['quotes'] = rows('SELECT q.id,q.number,q.date,q.total,q.status,q.created,q.updated, m.name made_name, e.name edit_name, CASE WHEN s.file<>\'\' THEN \'signed\' WHEN s.req_by>0 THEN \'waiting\' ELSE \'\' END sign_state, s.signed_at, CASE WHEN COALESCE(q.doc,\'\') NOT IN (\'\',\'null\',\'{}\',\'[]\') THEN 1 ELSE 0 END maker FROM quotes q LEFT JOIN quote_sign s ON s.quote_id=q.id LEFT JOIN users m ON m.id=q.made_by LEFT JOIN users e ON e.id=q.edit_by WHERE q.customer_id=? ORDER BY q.id DESC', [$id]); /* with who made it and who changed it last */
    $r['files'] = rows('SELECT id,name,kind,item,size,created,life,gen, ' . DOC_RUN_SQL . ' run, ' . DOC_FROM_SQL . ' kept_from,(SELECT name FROM users WHERE username=files.user) by_name FROM files WHERE customer_id=? AND ' . DOCS_NO_PAPERS . ' ORDER BY id DESC', [$id]); /* KSEB / bank papers: on the project's KSEB documents tab */
    $r['messages'] = is_ba() ? [] : rows('SELECT * FROM messages WHERE customer_id=? ORDER BY id DESC', [$id]); // BA: no WhatsApp history
  }
  if ($t === 'projects') {
    $S = settings();
    $r['notes_log'] = $notes();
    $r['customer'] = row('SELECT id,name,phone,address,consumer_no FROM customers WHERE id=?', [$r['customer_id']]);
    $r['payments'] = rows('SELECT * FROM payments WHERE project_id=? ORDER BY date DESC, id DESC', [$id]);
    $r['steps'] = rows('SELECT * FROM project_steps WHERE project_id=? ORDER BY id', [$id]);
    $r['with'] = $r['stage'] === 'Project completed' ? '' : (($sp = stage_person($r, $r['stage']))['name'] ?? ''); $r['with_cover'] = $r['with'] !== '' ? cover_name($sp['id']) : ''; /* whose turn it is (api/stage_people.php), and who covers while they are on leave */
    $r['stage_data'] = rows('SELECT d.*, f.name file_name FROM stage_data d LEFT JOIN files f ON f.id=d.file_id WHERE d.project_id=?', [$id]);
    $r['services'] = rows('SELECT * FROM services WHERE project_id=? ORDER BY date DESC, id DESC', [$id]);
    $r['files'] = rows('SELECT id,name,kind,item,size,created,life,gen, ' . DOC_RUN_SQL . ' run, ' . DOC_FROM_SQL . ' kept_from FROM files WHERE project_id=? ORDER BY id DESC', [$id]);
    /* the KSEB papers made in the CRM for this customer (kept copies, files.gen = kseb:<paper>) — the project's KSEB documents tab */
    $r['kseb_papers'] = can('files') || can('checklist') ? rows("SELECT id,name,item,size,created,life,gen,user, " . DOC_RUN_SQL . " run, " . DOC_FROM_SQL . " kept_from FROM files WHERE customer_id=? AND (gen LIKE 'kseb:%'" . (can('loans') ? " OR gen LIKE 'bank:%'" : '') . ") ORDER BY id DESC", [$r['customer_id']]) : [];
    $r['kseb_days'] = KSEB_GEN_DAYS;
    $saved = [];
    foreach (rows('SELECT * FROM checklist WHERE project_id=?', [$id]) as $c) $saved[$c['kind'] . '|' . $c['item']] = $c;
    foreach (['subsidy' => $S['subsidy_steps'], 'kseb' => $S['kseb_items']] as $kind => $items) {
      $r['checklist_' . $kind] = array_map(fn($it) => $saved["$kind|$it"] ?? ['kind' => $kind, 'item' => $it, 'status' => 'Pending', 'date' => '', 'notes' => ''], $items);
    }
  }
  if ($t === 'quotes') { $r['items'] = json_decode($r['items'] ?: '[]', true); $r['sign'] = qs_out($id, $r); }
  if ($t === 'leads' || $t === 'customers') $r = ref_detail($t, $r) + $r; /* referrer {id, name, phone, customer_id} | null; a customer who refers: ref_as */
  return $r;
}

/* Owner's rule (2026-11-14): saving a paper made in the CRM marks its line on the project's KSEB submission checklist as Ready
   (made, not handed in yet). paper key (files.gen) => checklist item, as named in the default list (KSEB_ITEMS); an item the
   office renamed or removed in Settings is simply not marked. Only a Pending line is changed, and deleting the saved copy puts a
   line that is still Ready back to Pending — Submitted / Approved / Not needed are the office's own answers and are left alone. */
const KSEB_PAPER_ITEMS = ['kseb:an2' => 'Annexure II', 'kseb:an3' => 'Annexure III', 'kseb:doi' => 'Details of installation and checklist',
  'kseb:wcr' => 'Work completion report', 'kseb:almm' => 'Vendor declaration associated with the implementation of ALMM order',
  'kseb:dcr' => 'DCR certificate', 'kseb:agr' => 'Solar agreement', 'warranty' => 'Warranty certificate'];
const CHK_AUTO_NOTE = 'Made in the CRM';
function kseb_paper_mark($cid, $gen, $made) {
  $want = KSEB_PAPER_ITEMS[(string)$gen] ?? null; if (!$want || !$cid) return;
  $item = null; foreach ((array)(settings()['kseb_items'] ?? []) as $it) if (mb_strtolower(trim((string)$it)) === mb_strtolower($want)) { $item = (string)$it; break; }
  $p = $item === null ? null : row('SELECT id FROM projects WHERE customer_id=? ORDER BY id DESC LIMIT 1', [(int)$cid]); if (!$p) return;
  $cur = row("SELECT status, notes FROM checklist WHERE project_id=? AND kind='kseb' AND item=?", [$p['id'], $item]);
  $st = $cur ? (string)$cur['status'] : 'Pending';
  if ($made && $st === 'Pending') {
    q("INSERT INTO checklist(project_id,kind,item,status,date,notes) VALUES(?,'kseb',?,'Ready',?,?) ON CONFLICT(project_id,kind,item) DO UPDATE SET status='Ready', date=excluded.date, notes=CASE WHEN COALESCE(notes,'')='' THEN excluded.notes ELSE notes END",
      [$p['id'], $item, date('Y-m-d'), CHK_AUTO_NOTE]);
    audit('checklist', 'projects', (int)$p['id'], "kseb: $item → Ready (paper saved)");
  } elseif (!$made && $st === 'Ready') {
    q("UPDATE checklist SET status='Pending', date='', notes=CASE WHEN notes=? THEN '' ELSE notes END WHERE project_id=? AND kind='kseb' AND item=?", [CHK_AUTO_NOTE, $p['id'], $item]);
    audit('checklist', 'projects', (int)$p['id'], "kseb: $item → Pending (saved paper deleted)");
  }
}

function handle_checklist($a) {
  $in = body();
  if ($a === 'list') { // overview for subsidy / kseb pages
    need('checklist'); $kind = $_GET['kind'] === 'kseb' ? 'kseb' : 'subsidy'; $S = settings();
    $total = count($kind === 'kseb' ? $S['kseb_items'] : $S['subsidy_steps']); $items = $kind === 'kseb' ? $S['kseb_items'] : $S['subsidy_steps'];
    $res = []; $want = array_flip($items); $cnt = [];
    foreach (rows('SELECT project_id,item,status FROM checklist WHERE kind=?', [$kind]) as $c) { // one query for all projects (was one per project)
      if (!isset($want[$c['item']])) continue;
      $k = $c['status'] === 'Approved' || $c['status'] === 'NA' ? 'a' : ($c['status'] === 'Submitted' ? 's' : '');
      if ($k !== '') $cnt[$c['project_id']][$k] = ($cnt[$c['project_id']][$k] ?? 0) + 1;
    }
    foreach (rows('SELECT p.id,p.title,p.kw,p.stage,p.application_no,p.subsidy_status,p.subsidy_amount,c.name customer FROM projects p LEFT JOIN customers c ON c.id=p.customer_id ORDER BY p.updated DESC') as $p) {
      $p['total'] = $total; $p['approved'] = $cnt[$p['id']]['a'] ?? 0; $p['submitted'] = $cnt[$p['id']]['s'] ?? 0; $res[] = $p;
    }
    out($res);
  }
  need('checklist', true);
  if ($a === 'save') {
    $kind = $in['kind'] === 'kseb' ? 'kseb' : 'subsidy';
    $status = in_array($in['status'] ?? '', ['Pending', 'Ready', 'Submitted', 'Approved', 'NA']) ? $in['status'] : 'Pending';
    q('INSERT INTO checklist(project_id,kind,item,status,date,notes) VALUES(?,?,?,?,?,?) ON CONFLICT(project_id,kind,item) DO UPDATE SET status=excluded.status,date=excluded.date,notes=excluded.notes',
      [(int)$in['project_id'], $kind, (string)$in['item'], $status, (string)($in['date'] ?? ''), (string)($in['notes'] ?? '')]);
    q('UPDATE projects SET updated=CURRENT_TIMESTAMP WHERE id=?', [(int)$in['project_id']]);
    audit('checklist', 'projects', (int)$in['project_id'], "$kind: {$in['item']} → $status"); out(['ok' => true]);
  }
  fail('Unknown action', 404);
}

function handle_files($a) {
  $dir = dirname(__DIR__) . '/data/uploads';
  if ($a === 'get') {
    need('files'); need('customers'); $f = row('SELECT * FROM files WHERE id=?', [(int)($_GET['id'] ?? 0)]); if (!$f) fail('Not found', 404);
    if (!empty($_GET['dl']) || !empty($_GET['v'])) audit(!empty($_GET['dl']) ? 'doc_download' : 'doc_view', 'files', $f['id'], $f['name'] . ($f['item'] ? ' · ' . $f['item'] : '') . ' · customer ' . (int)$f['customer_id']);
    serve_file("$dir/" . basename($f['path']), $f['name'], ['download' => !empty($_GET['dl']), 'cache' => 'private, no-store',
      'csp' => file_mime($f['name']) === 'application/pdf' ? "default-src 'none'; object-src 'self'; frame-ancestors 'self'" : "sandbox; default-src 'none'; img-src 'self'; frame-ancestors 'self'"]);
  }
  if ($a === 'zip') docs_zip((int)($_GET['customer_id'] ?? 0));
  /* keep: a copy of a paper the CRM made for the customer (KSEB, bank, quotation, tax bill, receipt, warranty certificate). The browser builds the PDF
     and posts it here; it shows on the customer's Documents page. One copy per paper — a newer one takes the place of the older (the paper can be made
     again any time, so the old copy does not go to the Recycle bin). Kept GEN_LIFE_DAYS; tax bills, warranty certificates (GEN_KEEP)
     and the vendor-customer agreement (GEN_FOREVER) until deleted.
     Whoever may make the paper may keep it, so this sits before the Documents write check. customer_id and gen come in the URL (ba_gate reads it there). */
  if ($a === 'keep') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('POST required', 405);
    $cid = (int)($_GET['customer_id'] ?? 0); $key = (string)($_GET['gen'] ?? '');
    if (!preg_match('/^([a-z]+)(?::[a-z0-9_-]{1,40})?$/', $key, $mm) || !isset(GEN_KEEP[$mm[1]])) fail('Unknown paper');
    [$mod, $life] = GEN_KEEP[$mm[1]]; if ($life) $life = $mm[1] === 'kseb' ? KSEB_GEN_DAYS : rule('gen_days'); if (in_array($key, GEN_FOREVER, true)) $life = 0; need('customers'); need($mod);
    if ($mm[1] === 'quote' && preg_match('/^quote:(\d+)$/', $key, $qm) && (int)(row('SELECT lead_id FROM quotes WHERE id=?', [(int)$qm[1]])['lead_id'] ?? 0) > 0) $life = LEAD_QUOTE_DOC_DAYS; /* the quotation of a converted lead: 200 days */
    if (!$cid || !row('SELECT id FROM customers WHERE id=?', [$cid])) fail('Customer not found', 404);
    $qn = isset($qm[1]) ? row('SELECT id,number,customer_id,doc FROM quotes WHERE id=?', [(int)$qm[1]]) : null;
    if ($qn && ($sg = qs_live((int)$qn['id'], $qn))) { /* a signed quotation: its Documents copy is the signed file, whatever the browser built (also for a lead that became a customer) */
      if ((int)$qn['customer_id'] !== $cid) fail('This quotation belongs to another customer', 409); /* the signed file goes only into its own customer's Documents */
      $cp = qs_doc_make((string)$sg['file']); if ($cp === '') fail('Could not save the signed copy to the customer Documents', 500);
      $id = qs_doc_put((int)$qn['id'], $cid, (string)$qn['number'], $cp, (string)$sg['name'], (int)$sg['size']); audit('doc_autosave', 'files', $id, 'Quotation ' . $qn['number'] . ' · signed · customer ' . $cid);
      out(['id' => $id, 'life' => 0, 'signed' => 1]);
    }
    $fl = $_FILES['file'] ?? null; sec_upload($fl, ['pdf'], 25);
    $title = mb_substr(trim((string)($_POST['title'] ?? '')), 0, 120); if ($title === '') $title = 'Document';
    $fname = mb_substr(trim(preg_replace('~[\\\\/:*?"<>|\x00-\x1f]+~', '-', basename((string)$fl['name']))), 0, 190); if (!preg_match('/\.pdf$/i', $fname)) $fname = ($fname === '' ? $title : $fname) . '.pdf';
    $name = bin2hex(random_bytes(12)) . '.pdf';
    if (!move_uploaded_file($fl['tmp_name'], "$dir/$name")) fail('Could not save file', 500);
    foreach (rows('SELECT id, path FROM files WHERE customer_id=? AND gen=?', [$cid, $key]) as $old) { @unlink("$dir/" . basename($old['path'])); q('DELETE FROM files WHERE id=?', [$old['id']]); }
    q('INSERT INTO files(customer_id,kind,item,name,path,size,user,life,gen) VALUES(?,?,?,?,?,?,?,?,?)', [$cid, 'gen', $title, $fname, $name, $fl['size'], $_SESSION['username'], $life, $key]);
    $id = (int)db()->lastInsertId(); audit('doc_autosave', 'files', $id, $title . ' · customer ' . $cid);
    try { kseb_paper_mark($cid, $key, true); } catch (Throwable $e) { } /* its line on the submission checklist → Ready */
    out(['id' => $id, 'life' => $life]);
  }
  need('files', true);
  if ($a === 'upload') {
    $fl = $_FILES['file'] ?? null;
    $ext = sec_upload($fl, ['image', 'pdf', 'office'], 10); // documents & images only, checked by content
    $name = bin2hex(random_bytes(12)) . '.' . $ext;
    if (!move_uploaded_file($fl['tmp_name'], "$dir/$name")) fail('Could not save file', 500);
    $kind = (string)($_POST['kind'] ?? ''); $item = $kind === 'approved' ? 'Approved quotation' : (string)($_POST['item'] ?? '');
    if ($kind === 'approved' && !is_admin() && !can('quotes', true)) { @unlink("$dir/$name"); fail('Your role cannot add an approved quotation', 403); } /* staff who make quotations may add one (customer profile); only an admin deletes */
    $pid = (int)($_POST['project_id'] ?? 0) ?: null; $cid = (int)($_POST['customer_id'] ?? 0) ?: null;
    if ($pid && !$cid) $cid = (row('SELECT customer_id FROM projects WHERE id=?', [$pid])['customer_id'] ?? null);
    q('INSERT INTO files(customer_id,project_id,kind,item,name,path,size,user,life) VALUES(?,?,?,?,?,?,?,?,?)', [$cid, $pid, $kind, $item, basename($fl['name']), $name, $fl['size'], $_SESSION['username'], in_array($kind, ['warranty', 'approved'], true) ? 0 : null]); /* warranty cards and approved quotations are kept until deleted */
    $id = (int)db()->lastInsertId(); audit('upload', 'files', $id, $fl['name']); out(['id' => $id]);
  }
  if ($a === 'delete') {
    $f = row('SELECT * FROM files WHERE id=?', [(int)(body()['id'] ?? 0)]); if (!$f) fail('Not found', 404);
    if ($f['kind'] === 'warranty' && !is_admin()) fail('Only an admin can delete a warranty card', 403);
    if ($f['kind'] === 'approved' && !is_admin()) fail('Only an admin can delete the approved quotation', 403);
    trash_file_row($f); @unlink("$dir/" . basename($f['path'])); q('UPDATE stage_data SET file_id=NULL WHERE file_id=?', [$f['id']]); q('DELETE FROM files WHERE id=?', [$f['id']]); audit('delete', 'files', $f['id'], $f['name']);
    try { if ((string)($f['gen'] ?? '') !== '') kseb_paper_mark((int)$f['customer_id'], $f['gen'], false); } catch (Throwable $e) { } /* a Ready line goes back to Pending */
    out(['ok' => true]);
  }
  fail('Unknown action', 404);
}

function handle_notes($a) {
  $in = body();
  if ($a !== 'add') fail('Unknown action', 404);
  $ent = $in['entity'] ?? ''; if (!in_array($ent, ['leads', 'customers', 'projects'])) fail('Bad entity');
  need($ent, true); if ($ent === 'leads') lead_need_write(lead_or_404($in['entity_id'] ?? 0));
  $t = trim($in['text'] ?? ''); if ($t === '') fail('Empty note');
  q('INSERT INTO notes(entity,entity_id,text,user) VALUES(?,?,?,?)', [$ent, (int)$in['entity_id'], $t, $_SESSION['name']]);
  q("UPDATE $ent SET updated=CURRENT_TIMESTAMP WHERE id=?", [(int)$in['entity_id']]); out(['ok' => true]);
}
