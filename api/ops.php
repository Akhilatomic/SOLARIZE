<?php
// Dashboard, ads, whatsapp, settings, admin

/* the dashboard's Recent activity: work on leads, customers and projects (not sign-ins, settings, security, backups or commissions) */
const RECENT_ENTITIES = "'leads','customers','projects','payments','quotes','subsidy','surveys','files','fees','events','receipts'";
/* … and, for people who read the Service desk, its tickets (audit entity 'tickets': logged, moved, deleted) */
const RECENT_SVC = ",'tickets'";
function handle_dashboard() {
  need('dashboard');
  $today = date('Y-m-d'); $month = date('Y-m');
  $one = fn($sql, $a = []) => (float)(row($sql, $a)['v'] ?? 0);
  // Business Associate: every count covers only their own leads, customers and their customers' projects ('' = everyone's)
  $ba = is_ba(); $u = uid();
  $L = $ba ? " AND assigned_to=$u" : ''; $C = $ba ? " AND owner_id=$u" : ''; $P = $ba ? " AND customer_id IN (SELECT id FROM customers WHERE owner_id=$u)" : '';
  $SC = ['leads' => $L, 'customers' => $C, 'projects' => $P];
  $leadsM = $one("SELECT COUNT(*) v FROM leads WHERE created LIKE ?$L", ["$month%"]);
  $wonM = $one("SELECT COUNT(*) v FROM leads WHERE status='Won' AND updated LIKE ?$L", ["$month%"]);
  $spendM = $one("SELECT COALESCE(SUM(spend),0) v FROM ad_spend WHERE date LIKE ?", ["$month%"]);
  $adLeadsM = $one("SELECT COUNT(*) v FROM leads WHERE campaign_id IS NOT NULL AND created LIKE ?$L", ["$month%"]);
  $pipeline = $one("SELECT COALESCE(SUM(cost),0) v FROM projects WHERE stage<>'Project completed'");
  $billed = $one("SELECT COALESCE(SUM(cost),0) v FROM projects");
  $paid = $one("SELECT COALESCE(SUM(amount),0) v FROM payments");
  $stages = rows("SELECT stage, COUNT(*) n FROM projects WHERE 1=1$P GROUP BY stage");
  /* the dashboard's live pipeline card: every project still running, with its stage, step group (1 registration, 2 execution, 3 closure) and the day it reached the stage */
  $stepOf = []; foreach (PIPE as $s) $stepOf[$s[1]] = $s[2];
  $pipeLive = array_map(fn($r) => $r + ['step' => $stepOf[$r['stage']] ?? 0], rows("SELECT p.id, c.name customer, p.kw, p.stage, COALESCE(" . STAGE_SINCE . ", p.created) since
    FROM projects p LEFT JOIN customers c ON c.id=p.customer_id WHERE p.stage<>'Project completed'" . str_replace('customer_id IN', 'p.customer_id IN', $P) . " ORDER BY since DESC LIMIT 300"));
  $lstat = rows("SELECT status, COUNT(*) n FROM leads WHERE 1=1$L GROUP BY status");
  $follow = rows("SELECT id,name,phone,status,appt followup,'lead' type FROM leads WHERE appt<>'' AND appt<=? AND status NOT IN ('Won','Lost') AND COALESCE(assoc_id,0)=0$L ORDER BY appt LIMIT 15", [$today]);
  $sub = rows("SELECT c.id, c.name title, st.status subsidy_status, COALESCE(pj.amt,0) subsidy_amount FROM subsidy_track st JOIN customers c ON c.id=st.customer_id
    LEFT JOIN (SELECT customer_id, MAX(subsidy_amount) amt FROM projects GROUP BY customer_id) pj ON pj.customer_id=c.id
    WHERE st.status NOT IN ('Subsidy disbursed','Subsidy rejected')" . ($ba ? " AND c.owner_id=$u" : '') . " ORDER BY st.status_date, st.id LIMIT 10"); /* the Subsidy list (api/subsidy.php): everyone still being followed, longest-waiting first */
  if (!can('finance')) foreach ($sub as &$x) unset($x['subsidy_amount']); unset($x);
  $S = settings();
  $ks = rows("SELECT p.id,p.title,cu.name customer, (SELECT COUNT(*) FROM checklist c WHERE c.project_id=p.id AND c.kind='kseb' AND c.status IN ('Approved','NA')) done FROM projects p LEFT JOIN customers cu ON cu.id=p.customer_id WHERE p.stage<>'Project completed'$P");
  $ktotal = count($S['kseb_items']);
  $kpending = array_values(array_filter(array_map(fn($p) => $p + ['total' => $ktotal], $ks), fn($p) => $p['done'] < $ktotal));
  $overdue = can('finance') ? array_map(fn($r) => ['id' => $r['id'], 'title' => $r['title'], 'customer' => $r['customer'], 'due' => $r['due']], acc_pending_rows(false, 500, false)) : []; /* the same list as Accounts > Pending, up to 500 (the dashboard tile counts them and opens the list); no last-reminder lookup */
  $td = date('Y-m-d'); $loc = "date(created,'+330 minutes')";
  $cnt = fn($sql, $a = []) => (int)(row($sql, $a)['v'] ?? 0);
  $pct = fn($n, $p) => $p ? (int)round(($n - $p) / $p * 100) : ($n ? 100 : 0);
  $m0 = date('Y-m'); $m1 = date('Y-m', strtotime('first day of last month'));
  $mc = fn($t, $m) => $cnt("SELECT COUNT(*) v FROM $t WHERE substr($loc,1,7)=?" . $SC[$t], [$m]);
  $tc = fn($t) => $cnt("SELECT COUNT(*) v FROM $t WHERE $loc=?" . $SC[$t], [$td]);
  $extra = [
    'leads_total' => $cnt("SELECT COUNT(*) v FROM leads WHERE status NOT IN ('Won','Lost') AND COALESCE(nofeas,0)=0 AND COALESCE(assoc_id,0)=0$L"), 'leads_today' => $tc('leads'), 'leads_vs' => $pct($mc('leads', $m0), $mc('leads', $m1)),
    'cust_total' => $cnt("SELECT COUNT(*) v FROM customers WHERE 1=1$C"), 'cust_today' => $tc('customers'), 'cust_vs' => $pct($mc('customers', $m0), $mc('customers', $m1)),
    'proj_active' => $cnt("SELECT COUNT(*) v FROM projects WHERE stage<>'Project completed'$P"), 'proj_today' => $tc('projects'), 'proj_vs' => $pct($mc('projects', $m0), $mc('projects', $m1)),
    'overdue' => $cnt("SELECT COUNT(*) v FROM leads WHERE appt<>'' AND appt<? AND status NOT IN ('Won','Lost') AND COALESCE(nofeas,0)=0 AND COALESCE(assoc_id,0)=0$L", [$td]),
    'due_today' => $cnt("SELECT COUNT(*) v FROM leads WHERE appt=? AND status NOT IN ('Won','Lost') AND COALESCE(assoc_id,0)=0$L", [$td]),
    'trend' => rows("SELECT $loc d, COUNT(*) n, SUM(status='Won') won FROM leads WHERE $loc>=date('now','+330 minutes','-29 day')$L GROUP BY d"),
    'sources' => rows("SELECT COALESCE(NULLIF(source,''),'Unknown') s, COUNT(*) n FROM leads WHERE 1=1$L GROUP BY s ORDER BY n DESC"),
    'appts' => rows("SELECT id,name,appt d,status FROM leads WHERE appt<>'' AND appt BETWEEN date('now','-62 day') AND date('now','+180 day') AND COALESCE(assoc_id,0)=0$L"),
    'recent' => rows("SELECT a.user, COALESCE(u.name, a.user) name, a.action, a.entity, a.detail, a.created FROM audit_log a LEFT JOIN users u ON u.username=a.user
      WHERE a.entity IN (" . RECENT_ENTITIES . (can('service') && !$ba ? RECENT_SVC : '') . ") AND a.action NOT IN ('kseb_login_view','download','download_all','kyc_pdf','doc_autosave') AND COALESCE(a.auto,0)=0" . ($ba ? ' AND a.user=?' : '') . " ORDER BY a.id DESC LIMIT 8", $ba ? [$_SESSION['username'] ?? ''] : []), // a BA sees only what they did
    'lead_year' => $cnt("SELECT COUNT(*) v FROM leads WHERE substr($loc,1,4)=?$L", [date('Y')]),
    'lead_target' => (int)settings()['lead_target'], 'customer_target' => (int)settings()['customer_target'],
    'cust_year' => $cnt("SELECT COUNT(*) v FROM customers WHERE substr($loc,1,4)=?" . $SC['customers'], [date('Y')]),
    'converted' => $cnt("SELECT COUNT(*) v FROM leads WHERE customer_id IS NOT NULL$L"), 'leads_all' => $cnt("SELECT COUNT(*) v FROM leads WHERE 1=1$L"),
    /* daily summary: KSEB feasibility / registration fees not paid yet (Finance › Fees "Pending" + "Demanded"), only for Finance › Fees readers */
    'fees_due' => can('fees') ? rows("SELECT f.id, f.customer_id, f.lead_id, f.kind, f.amount, f.demanded, f.demanded_on, COALESCE(c.name, ld.name) customer, COALESCE(c.phone, ld.phone) phone FROM fees f LEFT JOIN customers c ON c.id=f.customer_id LEFT JOIN leads ld ON f.customer_id IS NULL AND ld.id=f.lead_id WHERE (c.id IS NOT NULL OR ld.id IS NOT NULL) AND f.kind IN ('feasibility','registration') AND f.paid=0$C ORDER BY f.demanded DESC, f.id DESC LIMIT 1000") : [],
  ];
  if (can('service') && !$ba) $extra += svc_dash_counts(); /* Service desk tiles (a BA never has the desk) */
  if (can('tasks')) $extra += tsk_dash_counts(); /* my tasks due today / overdue (api/tasks.php) */
  if (can('email')) $extra['mail_acc'] = (int)(row('SELECT COUNT(*) n FROM mail_accounts WHERE user_id=?', [uid()])['n'] ?? 0); /* the "Email delivery" card (app19.js dashMail) */
  if (!can('finance')) { $pipeline = $billed = $paid = $spendM = 0; $overdue = []; }
  out($extra + ['finance' => can('finance') ? 1 : 0, 'leads_month' => $leadsM, 'won_month' => $wonM, 'conversion' => $leadsM ? round($wonM / $leadsM * 100) : 0, 'spend_month' => $spendM,
    'cpl' => $adLeadsM ? round($spendM / $adLeadsM) : 0, 'pipeline' => $pipeline, 'billed' => $billed, 'paid' => $paid, 'outstanding' => max(0, $billed - $paid),
    'stages' => $stages, 'pipe_live' => $pipeLive, 'lead_status' => $lstat, 'followups' => $follow, 'subsidy_open' => $sub, 'kseb_pending' => array_slice($kpending, 0, 500), 'dues' => $overdue,
    'customers' => (int)row("SELECT COUNT(*) c FROM customers WHERE 1=1$C")['c'], 'projects' => (int)row("SELECT COUNT(*) c FROM projects WHERE 1=1$P")['c']]);
}

/* The admin's dashboard (owner 2026-12-24: "build it, but this dashboard is only for admin"; assets/app78.js): what needs doing now, the
   money and the running projects. Everybody else keeps handle_dashboard's page. Nothing here is a guess: a payment has no due date in the
   CRM, so a balance shows the last payment, never "days late". */
function handle_dash_boss() {
  need('dashboard'); if (!is_admin()) fail('Only the admin has this dashboard', 403);
  $td = date('Y-m-d'); $now = date('Y-m-d H:i'); $out = [];
  /* follow-ups: open leads whose appointment day or call-back time has come; one line per lead, the newest due first */
  $fu = [];
  foreach (rows("SELECT l.id, l.name, l.phone, l.city, l.appt, l.appt_time, l.appt_note, l.callback_at, l.callback_note, COALESCE(u.name,'') owner FROM leads l LEFT JOIN users u ON u.id=l.assigned_to
    WHERE l.status NOT IN ('Won','Lost') AND COALESCE(l.nofeas,0)=0 AND COALESCE(l.assoc_id,0)=0 AND ((COALESCE(l.appt,'')<>'' AND l.appt<=?) OR (COALESCE(l.callback_at,'')<>'' AND l.callback_at<=?))", [$td, $now]) as $l) {
    $cb = (string)$l['callback_at'] !== '' && $l['callback_at'] <= $now ? (string)$l['callback_at'] : ''; $ap = (string)$l['appt'] !== '' && $l['appt'] <= $td ? (string)$l['appt'] : '';
    $isCb = $cb !== '' && substr($cb, 0, 10) >= $ap; $d = $isCb ? substr($cb, 0, 10) : $ap;
    $fu[] = ['id' => (int)$l['id'], 'name' => $l['name'], 'phone' => (string)$l['phone'], 'city' => (string)$l['city'], 'owner' => $l['owner'], 'kind' => $isCb ? 'call' : 'appt', 'due' => $d,
      'time' => $isCb ? substr($cb, 11, 5) : (string)$l['appt_time'], 'note' => (string)($isCb ? $l['callback_note'] : $l['appt_note']), 'late' => (int)round((strtotime($td) - strtotime($d)) / 86400)];
  }
  usort($fu, fn($a, $b) => strcmp($b['due'] . $b['time'], $a['due'] . $a['time']) ?: $b['id'] <=> $a['id']);
  $out['follow'] = ['n' => count($fu), 'late' => count(array_filter($fu, fn($r) => $r['late'] > 0)), 'rows' => array_slice($fu, 0, 12)];

  /* money: the same lists as Accounts. due = the Pending tab (projects past the early stages); early = the balance of projects still in them */
  if (can('finance')) {
    $all = acc_pending_rows(true, 0); $late = array_values(array_filter($all, fn($r) => !$r['early']));
    $fy = (int)date('n') >= 4 ? (int)date('Y') : (int)date('Y') - 1;
    $ask = array_values(array_filter($late, fn($r) => !$r['bank_only'] && $r['cust_due'] > 0));
    $soon = gmdate('Y-m-d H:i:s', time() - 3 * 86400); /* reminded in the last 3 days: after the others */
    usort($ask, fn($a, $b) => [($a['last_remind']['at'] ?? '') > $soon, -$a['cust_due']] <=> [($b['last_remind']['at'] ?? '') > $soon, -$b['cust_due']]);
    $out['money'] = ['from' => "$fy-04-01", 'received' => round(array_sum(array_column(acc_received_rows("$fy-04-01", $td, false), 'amount')), 2), 'due' => round(array_sum(array_column($late, 'due')), 2), 'due_n' => count($late),
      'early' => round(array_sum(array_column($all, 'due')) - array_sum(array_column($late, 'due')), 2), 'early_n' => count($all) - count($late)];
    $out['dues'] = ['n' => count($ask), 'rows' => array_slice($ask, 0, 12)];
    $bills = array_values(array_filter(acc_tax_rows('2000-01-01', date('Y-m-t', strtotime('first day of last month'))), fn($r) => $r['filed_at'] === ''));
    $out['tax'] = ['n' => count($bills), 'first' => $bills ? min(array_column($bills, 'date')) : '', 'last' => $bills ? max(array_column($bills, 'date')) : ''];
  }

  /* projects: feasibility about to run out (or run out in the last 7 days) with the registration fee not paid; KSEB papers missing at the papers stage */
  $days = rule('feas_valid_days'); $warn = rule('feas_alert_days'); $pj = [];
  foreach (rows("SELECT f.customer_id, f.paid_on, c.name FROM fees f JOIN customers c ON c.id=f.customer_id WHERE f.kind='feasibility' AND f.paid=1 AND f.paid_on<>''
    AND NOT EXISTS(SELECT 1 FROM fees r WHERE r.customer_id=f.customer_id AND r.kind='registration' AND r.paid=1)
    AND NOT EXISTS(SELECT 1 FROM projects p WHERE p.customer_id=f.customer_id AND p.stage='Project completed')") as $r) {
    $t = strtotime($r['paid_on'] . " +$days days"); if (!$t) continue;
    $left = (int)round(($t - strtotime($td)) / 86400);
    if ($left <= $warn && $left >= -7) $pj[] = ['k' => 'feas', 'id' => (int)$r['customer_id'], 'name' => $r['name'], 'left' => $left];
  }
  usort($pj, fn($a, $b) => $a['left'] <=> $b['left']);
  $items = (array)settings()['kseb_items'];
  foreach (rows("SELECT p.id, c.name, COALESCE(" . STAGE_SINCE . ", p.created) since FROM projects p JOIN customers c ON c.id=p.customer_id WHERE p.stage='KSEB documents submission' ORDER BY since") as $p) {
    $ok = array_column(rows("SELECT item FROM checklist WHERE project_id=? AND kind='kseb' AND status IN ('Approved','NA')", [$p['id']]), 'item');
    $miss = count(array_diff($items, $ok)); if ($miss) $pj[] = ['k' => 'kseb', 'id' => (int)$p['id'], 'name' => $p['name'], 'miss' => $miss, 'total' => count($items), 'since' => $p['since']];
  }
  $out['proj'] = ['n' => count($pj), 'rows' => array_slice($pj, 0, 12)];

  /* running projects by step group, and those longer in one stage than Settings › Rules "slow" days (as on the Customers list) */
  $stepOf = []; foreach (PIPE as $s) $stepOf[$s[1]] = $s[2];
  $slow = rule('slow_days'); $steps = [1 => 0, 2 => 0, 3 => 0]; $L = [];
  foreach (rows("SELECT p.id, c.name, p.stage, COALESCE(" . STAGE_SINCE . ", p.created) since FROM projects p LEFT JOIN customers c ON c.id=p.customer_id WHERE p.stage<>'Project completed'") as $p) {
    $steps[$stepOf[$p['stage']] ?? 1]++;
    $d = (int)floor((time() - strtotime($p['since'] . ' UTC')) / 86400); if ($d > $slow) $L[] = ['id' => (int)$p['id'], 'name' => (string)$p['name'], 'stage' => $p['stage'], 'days' => $d];
  }
  usort($L, fn($a, $b) => $b['days'] <=> $a['days']); $by = array_count_values(array_column($L, 'stage')); arsort($by);
  $out['run'] = ['n' => array_sum($steps), 'steps' => array_values($steps), 'slow_days' => $slow, 'slow_n' => count($L), 'slow' => array_slice($L, 0, 50), 'by' => array_map(fn($k, $n) => [$k, $n], array_keys($by), array_values($by))];
  out($out);
}

/* the dashboard's Service desk figures (api/service*.php): active tickets, overdue ones, AMC visits due within 7 days or overdue (the next
   visit by svc_next_visit, or the visit already planned — the same rule as the AMC tab), and my visits today still to do */
function svc_dash_counts() {
  svc_amc_ready(); $done = "('" . implode("','", SVC_DONE) . "')"; $now = db()->quote(svc_now()); $lim = date('Y-m-d', strtotime('+7 days')); $sc = cust_scope('c');
  $n = fn($sql) => (int)(row($sql)['n'] ?? 0);
  $amc = 0; foreach (svc_amc_rows("a.status='Active'") as $r) { $nv = $r['open_date'] ?: svc_next_visit($r, $r['last_done'] ?? ''); if ($nv && $nv <= $lim) $amc++; }
  return ['svc_open' => $n("SELECT COUNT(*) n FROM tickets t LEFT JOIN customers c ON c.id=t.customer_id WHERE t.status NOT IN $done AND $sc"),
    'svc_overdue' => $n("SELECT COUNT(*) n FROM tickets t LEFT JOIN customers c ON c.id=t.customer_id WHERE t.status NOT IN $done AND t.due_by<>'' AND t.due_by<$now AND $sc"),
    'amc_due' => $amc,
    'my_jobs_today' => $n("SELECT COUNT(*) n FROM services s WHERE s.ticket_id IS NOT NULL AND s.assigned_to=" . (int)uid() . " AND s.date=" . db()->quote(date('Y-m-d')) . " AND s.status IN ('Scheduled','In progress')")]; }

function handle_ads($a) {
  need('ads', in_array($a, ['import']));
  if ($a === 'report') {
    // one grouped pass per table (the old per-campaign subqueries rescanned every lead and project for each campaign)
    out(rows("SELECT c.*, COALESCE(s.spend,0) spent, COALESCE(s.impr,0) impressions, COALESCE(s.clk,0) clicks,
      COALESCE(l.n,0) crm_leads, COALESCE(l.won,0) won, COALESCE(r.revenue,0) revenue
      FROM campaigns c
      LEFT JOIN (SELECT campaign_id, SUM(spend) spend, SUM(impressions) impr, SUM(clicks) clk FROM ad_spend GROUP BY campaign_id) s ON s.campaign_id=c.id
      LEFT JOIN (SELECT campaign_id, COUNT(*) n, SUM(status='Won') won FROM leads WHERE campaign_id IS NOT NULL GROUP BY campaign_id) l ON l.campaign_id=c.id
      LEFT JOIN (SELECT x.campaign_id, SUM(p.cost) revenue FROM (SELECT DISTINCT campaign_id, customer_id FROM leads WHERE campaign_id IS NOT NULL AND customer_id IS NOT NULL) x
        JOIN projects p ON p.customer_id=x.customer_id GROUP BY x.campaign_id) r ON r.campaign_id=c.id
      ORDER BY c.updated DESC"));
  }
  if ($a === 'import') {
    $n = 0; $made = 0;
    foreach ((body()['rows'] ?? []) as $r) {
      $name = trim($r['campaign'] ?? $r['name'] ?? ''); if ($name === '') continue;
      $c = row('SELECT id FROM campaigns WHERE name=?', [$name]);
      if (!$c) { q('INSERT INTO campaigns(name,platform,status) VALUES(?,?,?)', [$name, 'Meta', 'Active']); $c = ['id' => db()->lastInsertId()]; $made++; }
      $d = trim($r['date'] ?? ''); if ($d !== '' && ($t = strtotime($d))) $d = date('Y-m-d', $t);
      q('INSERT INTO ad_spend(campaign_id,date,spend,impressions,clicks,leads) VALUES(?,?,?,?,?,?)', [$c['id'], $d, (float)($r['spend'] ?? 0), (float)($r['impressions'] ?? 0), (float)($r['clicks'] ?? 0), (float)($r['leads'] ?? 0)]);
      $n++;
    }
    audit('import', 'ad_spend', null, "$n rows"); out(['imported' => $n, 'campaigns_created' => $made]);
  }
  fail('Unknown action', 404);
}

function handle_whatsapp($a) {
  need('whatsapp', $a === 'log');
  $in = body();
  if ($a === 'log') {
    if (!empty($in['lead_id'])) lead_need_write(lead_or_404($in['lead_id']));
    if (!empty($in['lead_id'])) q("UPDATE leads SET notify=0, status=CASE WHEN status='New' THEN 'Contacted' ELSE status END WHERE id=?", [(int)$in['lead_id']]);
    q('INSERT INTO messages(customer_id,lead_id,phone,text,user) VALUES(?,?,?,?,?)', [(int)($in['customer_id'] ?? 0) ?: null, (int)($in['lead_id'] ?? 0) ?: null, (string)($in['phone'] ?? ''), (string)($in['text'] ?? ''), $_SESSION['name']]);
    out(['ok' => true]);
  }
  if ($a === 'recent') out(rows('SELECT m.*, c.name cname, l.name lname FROM messages m LEFT JOIN customers c ON c.id=m.customer_id LEFT JOIN leads l ON l.id=m.lead_id'
    . (is_ba() ? ' WHERE (m.customer_id IS NOT NULL AND ' . cust_scope('c') . ') OR (m.lead_id IS NOT NULL AND ' . lead_scope('l') . ')' : '') . ' ORDER BY m.id DESC LIMIT 100'));
  fail('Unknown action', 404);
}

/* what settings/get answers (also sent with auth/status?boot=1) */
function settings_out() {
  if (!can('settings')) { $s = settings(); unset($s['catalog'], $s['role_perms']); return $s + ['modules' => MODULES, 'role_names' => ROLE_NAMES]; }
  return settings() + ['rule_limits' => RULE_LIMITS, 'rule_names' => RULE_NAMES, 'kseb_defaults' => kseb_defaults(), 'incentive' => (function () { $c = incs_for(date('Y-m')); return $c ? ['name' => $c['name'], 'own_rate' => $c['own_rate'], 'tiers' => incs_tiers_out($c['tiers']), 'start' => incs_first()] : null; })() /* this month's scheme (Settings › Incentives) */, 'modules' => MODULES, 'role_names' => ROLE_NAMES, 'role_defaults' => array_map(fn($r) => ['read' => $r[0], 'write' => $r[1]], ROLE_DEFAULTS), 'roles_now' => array_map(fn($r) => ['read' => $r[0], 'write' => $r[1]], roles()), 'role_never' => ROLE_NEVER];
}
/* Settings › Company › Bank account (owner 2026-12-23): the account printed on quotations, tax bills, payment reminders and the bank's report.
   One record only: the 'bank' part of the Quotation maker settings, which all of those already read. Admin only. */
function handle_company_bank($in) {
  if (!is_admin()) fail('Admin only', 403);
  $t = fn($k, $max) => mb_substr(preg_replace('/\s+/u', ' ', trim(is_scalar($in[$k] ?? null) ? (string)$in[$k] : '')), 0, $max);
  $new = ['bank' => $t('bank', 120), 'name' => $t('name', 120), 'account' => preg_replace('/[\s-]/', '', $t('account', 60)), 'ifsc' => strtoupper(str_replace(' ', '', $t('ifsc', 30)))];
  if ($new['bank'] === '') fail('Type the bank name');
  if ($new['name'] === '') fail('Type the account name');
  if (!preg_match('/^\d{9,18}$/', $new['account'])) fail('The account number must be 9 to 18 digits');
  if (!preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', $new['ifsc'])) fail('The IFSC must be 11 characters: 4 letters, a zero, then 6 letters or digits (like SBIN0001234)');
  $old = qm_settings()['bank'];
  if ($new != array_intersect_key($old, $new)) {
    $r = row("SELECT v FROM settings WHERE k='qm_settings'"); $s = $r ? json_decode((string)$r['v'], true) : []; /* only the bank part changes; the rest stays as saved */
    $s = is_array($s) ? $s : []; $s['bank'] = $new + (array)($s['bank'] ?? []); kv_set('qm_settings', $s);
    $w = fn($b) => trim(($b['bank'] ?? '') . ' ····' . substr((string)($b['account'] ?? ''), -4) . ' ' . ($b['ifsc'] ?? ''));
    audit('company_bank', 'settings', null, $w($old) . ' → ' . $w($new)); }
  out(['ok' => true, 'bank' => $new]);
}
function handle_settings($a) {
  if ($a === 'get') out(settings_out());
  need('settings', in_array($a, ['save', 'bank_save', 'wall_add', 'wall_set', 'wall_del']));
  if ($a === 'bank_get') out(['bank' => qm_settings()['bank']]);
  if ($a === 'bank_save') handle_company_bank(body());
  /* Sign-in wallpapers (Settings › Company › Sign-in screen; owner 2026-12-06): a gallery of photos in uploads/ plus the built-in
     goldfish tank; each device shows the next switched-on one each time the sign-in page opens (LG.wallPick, app53.js). Admin only. */
  if ($a === 'walls') out(['nature' => branding()['nature'], 'tank' => branding()['tank'], 'walls' => login_walls(), 'max' => LOGIN_WALLS_MAX]);
  if (in_array($a, ['wall_add', 'wall_set', 'wall_del'], true)) {
    if (($_SESSION['role'] ?? '') !== 'admin') fail('Admin only', 403);
    $dir = dirname(__DIR__) . '/uploads';
    if ($a === 'wall_add') {
      if ((int)row('SELECT COUNT(*) n FROM login_walls')['n'] >= LOGIN_WALLS_MAX) fail('Up to ' . LOGIN_WALLS_MAX . ' wallpapers — delete one first');
      $fl = $_FILES['file'] ?? null; $ext = sec_upload($fl, ['image'], 8);
      if (!is_dir($dir)) mkdir($dir, 0755, true);
      file_put_contents("$dir/.htaccess", "Options -Indexes\n<FilesMatch \"\\.(?!(jpe?g|png|webp)$)[^.]+$\">\n  Require all denied\n</FilesMatch>\n");
      $name = 'login-bg-' . bin2hex(random_bytes(5)) . '.' . $ext;
      if (!move_uploaded_file($fl['tmp_name'], "$dir/$name")) fail('Could not save the wallpaper', 500);
      q('INSERT INTO login_walls(file, shown, dim, added_by) VALUES(?,1,35,?)', [$name, (string)($_SESSION['name'] ?? '')]);
      $id = (int)db()->lastInsertId(); audit('wall_add', 'login_walls', $id, $name);
      out(['ok' => true, 'wall' => array_values(array_filter(login_walls(), fn($w) => $w['id'] === $id))[0] ?? null, 'brand' => branding()]);
    }
    $in = body(); $id = $in['id'] ?? null;
    if ($a === 'wall_set' && ($id === 'tank' || $id === 'nature')) { /* the goldfish tank and the pictures of the day: on or off only, never deleted */
      $cur = (settings()['login'] ?: []) + defaults()['login']; $cur[$id] = !empty($in['shown']) ? 1 : 0;
      q('INSERT INTO settings(k,v) VALUES(?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v', ['login', json_encode($cur, JSON_UNESCAPED_UNICODE)]);
      audit('wall_set', 'settings', null, ($id === 'tank' ? 'goldfish tank ' : 'nature pictures ') . ($cur[$id] ? 'on' : 'off')); out(['ok' => true, 'brand' => branding()]);
    }
    $w = row('SELECT * FROM login_walls WHERE id=?', [(int)$id]); if (!$w) fail('That wallpaper is gone — it may have been deleted', 404);
    if ($a === 'wall_set') {
      $set = []; $p = [];
      if (array_key_exists('shown', $in)) { $set[] = 'shown=?'; $p[] = !empty($in['shown']) ? 1 : 0; }
      if (array_key_exists('dim', $in)) { if (!is_numeric($in['dim'])) fail('Darkness: a number from 0 to 80'); $set[] = 'dim=?'; $p[] = max(0, min(80, (int)round((float)$in['dim']))); }
      if (!$set) fail('Nothing to change');
      $p[] = (int)$w['id']; q('UPDATE login_walls SET ' . implode(',', $set) . ' WHERE id=?', $p);
      audit('wall_set', 'login_walls', (int)$w['id'], implode(', ', array_map(fn($c, $v) => strtok($c, '=') . " $v", $set, array_slice($p, 0, -1))));
      out(['ok' => true, 'brand' => branding()]);
    }
    /* wall_del: to the Recycle bin with its file (api/trash.php TRASH_PUB_COLS), back in uploads/ on restore */
    try { $on = (new DateTime((string)$w['created'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('d M Y'); } catch (Throwable $e) { $on = ''; }
    $tid = trash_put('Sign-in wallpaper', 'Wallpaper' . ($on !== '' ? " added $on" : '') . ($w['added_by'] !== '' ? ' by ' . $w['added_by'] : ''), [['login_walls', 'id=?', [(int)$w['id']]]]);
    q('DELETE FROM login_walls WHERE id=?', [(int)$w['id']]);
    audit('wall_del', 'login_walls', (int)$w['id'], $w['file']); out(['ok' => true, 'trash_id' => $tid, 'brand' => branding()]);
  }
  if ($a === 'save') {
    if (($_SESSION['role'] ?? '') !== 'admin') fail('Admin only', 403);
    $in = body(); $k = $in['key'] ?? ''; if (!array_key_exists($k, defaults())) fail('Unknown setting');
    $val = $in['value'];
    if ($k === 'role_perms') { $clean = []; foreach ((array)$val as $role => $p) { if ($role === 'admin' || !isset(ROLE_DEFAULTS[$role])) continue; $no = ROLE_NEVER[$role] ?? []; $clean[$role] = ['read' => array_values(array_diff(array_intersect((array)($p['read'] ?? []), MODULES), $no)), 'write' => array_values(array_diff(array_intersect((array)($p['write'] ?? []), MODULES), $no))]; } $clean['_modules'] = MODULES; $val = $clean; }
    if ($k === 'company') { /* only the company fields, as text; a field not sent keeps its current value (an empty post once wiped the record) */
      $val = is_array($val) ? $val : []; $cur = settings()['company']; $def = defaults()['company'];
      if (!array_intersect_key($val, $def)) fail('Nothing to save');
      $clean = []; foreach ($def as $ck => $_) $clean[$ck] = array_key_exists($ck, $val) ? mb_substr(trim(is_scalar($val[$ck]) ? (string)$val[$ck] : ''), 0, $ck === 'terms' ? 4000 : 300) : $cur[$ck];
      if ($clean['name'] === '') fail('Type the company name');
      $val = $clean; }
    if ($k === 'rules') { /* whole numbers inside their limits; a rule not sent keeps its value */
      $cur = settings()['rules']; $clean = [];
      foreach (RULE_LIMITS as $rk => [$lo, $hi]) {
        $x = is_array($val) && array_key_exists($rk, $val) ? $val[$rk] : ($cur[$rk] ?? defaults()['rules'][$rk]);
        if (!is_numeric($x) || (int)$x != $x || $x < $lo || $x > $hi) fail(RULE_NAMES[$rk] . ": a whole number from $lo to $hi");
        $clean[$rk] = (int)$x; }
      if ($clean['feas_alert_days'] >= $clean['feas_valid_days']) fail('The feasibility warning must come before the feasibility runs out');
      $val = $clean; }
    if ($k === 'leave_cover') { $val = (int)(is_scalar($val) ? $val : 0); if ($val && !row("SELECT 1 FROM users WHERE id=? AND active=1 AND role<>'ba'", [$val])) fail('Choose an active staff member'); }
    if ($k === 'navy') $val = $val ? 1 : 0;
    if ($k === 'mods_off') $val = array_values(array_intersect(array_keys(MOD_SWITCHES), array_filter((array)$val, 'is_string')));
    if ($k === 'doc_types') { $clean = []; foreach ((array)$val as $x) { if (!is_scalar($x)) continue; $x = mb_substr(trim((string)$x), 0, 60); if ($x !== '' && !in_array($x, $clean, true)) $clean[] = $x; }
      if (!$clean) fail('Keep at least one document type'); $val = array_slice($clean, 0, 60); }
    if ($k === 'login') { $cur = (settings()['login'] ?: []) + defaults()['login']; $val = ['tagline' => mb_substr(trim((string)($val['tagline'] ?? '')), 0, 80), 'nature' => (int)$cur['nature'] ? 1 : 0, 'tank' => (int)$cur['tank'] ? 1 : 0]; } /* these switches have their own action (wall_set) */
    q('INSERT INTO settings(k,v) VALUES(?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v', [$k, json_encode($val, JSON_UNESCAPED_UNICODE)]);
    audit('settings', 'settings', null, $k === 'mods_off' ? 'Modules switched off: ' . (implode(', ', array_map(fn($x) => MOD_SWITCHES[$x], $val)) ?: 'none') : $k); out(['ok' => true]);
  }
  fail('Unknown action', 404);
}

function handle_admin($a) {
  if (($_SESSION['role'] ?? '') !== 'admin') fail('Admin only', 403);
  $in = body();
  switch ($a) {
    case 'users': out(rows('SELECT u.id,u.name,u.username,u.phone,u.role,u.active,u.can_claim,u.created,u.avatar,u.seen_at,u.active_at,(SELECT COUNT(*) FROM customers WHERE owner_id=u.id) customers,(SELECT COUNT(*) FROM leads WHERE assigned_to=u.id) leads,(SELECT COUNT(*) FROM mail_accounts WHERE user_id=u.id) mails FROM users u WHERE COALESCE(u.deleted,0)=0 ORDER BY u.id'));
    case 'user_save':
      $role = $in['role'] ?? 'sales'; if (!isset(ROLE_DEFAULTS[$role])) fail('Bad role');
      $name = trim($in['name'] ?? ''); $u = trim($in['username'] ?? ''); if ($u === '' || $name === '') fail('Name and username required');
      /* the person's phone number (owner, 2026-12-29: "add option to add phone number of each users"): kept as 10 digits, or + and the country code
         for a number abroad. Empty is fine. A page opened before this was added does not send it, and then the saved number stays. */
      $ph = null;
      if (array_key_exists('phone', $in)) {
        $raw = trim((string)$in['phone']); $ph = norm_phone($raw); $abroad = preg_match('/^(\+|00)/', $raw) && strlen($ph) !== 10;
        if ($raw !== '' && (preg_match('/[^\d\s+().-]/', $raw) || ($abroad ? strlen($ph) < 8 || strlen($ph) > 17 : strlen($ph) !== 10))) fail('Check the phone number: it needs 10 digits');
        if ($abroad && $ph !== '') $ph = '+' . preg_replace('/^00/', '', $ph);
      }
      if (!empty($in['id'])) {
        $id = (int)$in['id'];
        if ($id === (int)$_SESSION['uid'] && ($role !== 'admin' || empty($in['active']))) fail('You cannot demote or disable yourself');
        if (!empty($in['password'])) sec_password_ok((string)$in['password'], $u);
        $was = row('SELECT role, active, username FROM users WHERE id=?', [$id]); $was_name = $was['username'] ?? '';
        q('UPDATE users SET name=?,username=?,role=?,active=?,can_claim=? WHERE id=?', [$name, $u, $role, empty($in['active']) ? 0 : 1, empty($in['can_claim']) ? 0 : 1, $id]);
        if (!empty($in['password'])) q('UPDATE users SET hash=?, sess_ver=sess_ver+1 WHERE id=?', [pw_hash($in['password']), $id]); // new password signs them out everywhere
        elseif ($was && ($was['role'] !== $role || ((int)$was['active'] && empty($in['active'])))) q('UPDATE users SET sess_ver=sess_ver+1 WHERE id=?', [$id]);
      } else {
        sec_password_ok((string)($in['password'] ?? ''), $u);
        if (row('SELECT 1 FROM users WHERE username=?', [$u])) fail('Username already exists');
        q('INSERT INTO users(name,username,hash,role,can_claim) VALUES(?,?,?,?,?)', [$name, $u, pw_hash($in['password']), $role, empty($in['can_claim']) ? 0 : 1]); $id = db()->lastInsertId();
      }
      if ($ph !== null) q('UPDATE users SET phone=? WHERE id=?', [$ph, (int)$id]);
      /* "Too many wrong attempts … ask the admin": saving the user (e.g. with a new password) clears their sign-in lock */
      foreach (array_unique([strtolower($u), strtolower((string)($was_name ?? ''))]) as $k) if ($k !== '') q('DELETE FROM login_guard WHERE k=?', ['u:' . $k]);
      if ($role === 'ba') q('UPDATE wa_chats SET assigned_to=NULL WHERE assigned_to=?', [(int)$id]); // BAs never have WhatsApp
      audit('user_save', 'users', (int)$id, "$u ($role)"); out(['id' => $id]);
    case 'user_delete': /* Admin › Users › Edit › Delete. The person can no longer sign in and leaves every list; what they did stays
      under their name (attendance, incentives, notes, audit log), so the row is kept, hidden (users.deleted). Their work is handed on:
      the leads they hold go back to the shared list, their customers go to {to} (or have no owner), their WhatsApp chats are released
      and the email addresses they connected are disconnected. The username becomes free for a new user. */
      $id = (int)($in['id'] ?? 0); $u = row('SELECT * FROM users WHERE id=? AND COALESCE(deleted,0)=0', [$id]); if (!$u) fail('User not found', 404);
      if ($id === (int)$_SESSION['uid']) fail('You cannot delete yourself');
      $to = (int)($in['to'] ?? 0);
      if ($to && ($to === $id || !row('SELECT 1 FROM users WHERE id=? AND active=1 AND COALESCE(deleted,0)=0', [$to]))) fail('Choose an active user to take over their customers');
      $db = db(); $db->exec('BEGIN IMMEDIATE'); $tx = true;
      try {
        $nl = q("UPDATE leads SET assigned_to=NULL, claimed_at='', updated=CURRENT_TIMESTAMP WHERE assigned_to=?", [$id])->rowCount();
        $nc = q('UPDATE customers SET owner_id=? WHERE owner_id=?', [$to ?: null, $id])->rowCount();
        q('UPDATE wa_chats SET assigned_to=NULL WHERE assigned_to=?', [$id]);
        $nm = q('DELETE FROM mail_accounts WHERE user_id=?', [$id])->rowCount(); /* the saved mail passwords go; the mail stays with the provider */
        q('DELETE FROM notifs WHERE user_id=?', [$id]);
        q('DELETE FROM login_guard WHERE k=?', ['u:' . strtolower((string)$u['username'])]);
        q('UPDATE users SET deleted=1, active=0, can_claim=0, sess_ver=sess_ver+1, username=? WHERE id=?', [mb_substr((string)$u['username'], 0, 60) . '~deleted' . $id, $id]);
        $db->exec('COMMIT'); $tx = false;
      } catch (Throwable $e) { if ($tx) { try { $db->exec('ROLLBACK'); } catch (Throwable $_) { } } throw $e; }
      audit('user_delete', 'users', $id, $u['name'] . ' (' . $u['username'] . ', ' . $u['role'] . ") · $nl lead(s) released · $nc customer(s) " . ($to ? 'handed to ' . owner_name($to) : 'left without an owner') . ($nm ? " · $nm email address(es) disconnected" : ''));
      out(['ok' => true, 'leads' => $nl, 'customers' => $nc, 'mails' => $nm]);
    case 'user_signout': /* signs the person out on every device; their password stays as it is */
      $id = (int)($in['id'] ?? 0); $u = row('SELECT id, username FROM users WHERE id=?', [$id]); if (!$u) fail('User not found', 404);
      if ($id === (int)$_SESSION['uid']) fail('To sign out your own other devices, change your password in My account');
      q('UPDATE users SET sess_ver=sess_ver+1 WHERE id=?', [$id]); audit('user_signout', 'users', $id, $u['username']); out(['ok' => true]);
    case 'user_active': /* switch a login on or off without opening the user form */
      $id = (int)($in['id'] ?? 0); $on = empty($in['active']) ? 0 : 1; $u = row('SELECT id, username FROM users WHERE id=?', [$id]); if (!$u) fail('User not found', 404);
      if ($id === (int)$_SESSION['uid'] && !$on) fail('You cannot demote or disable yourself');
      q('UPDATE users SET active=?' . ($on ? '' : ', sess_ver=sess_ver+1') . ' WHERE id=?', [$on, $id]); /* switched off: signed out everywhere at once */
      if ($on) q('DELETE FROM login_guard WHERE k=?', ['u:' . strtolower($u['username'])]);
      audit('user_save', 'users', $id, $u['username'] . ($on ? ' (enabled)' : ' (disabled)')); out(['ok' => true]);
    case 'audit': out(rows("SELECT * FROM audit_log WHERE created >= datetime('now', '-" . ALOG_DAYS . " days') ORDER BY id DESC LIMIT 3000")); /* the page uses alog/list (api/auditlog.php) */
    case 'stats':
      $s = []; foreach (['users', 'leads', 'customers', 'projects', 'quotes', 'files', 'campaigns', 'messages', 'audit_log'] as $t) $s[$t] = (int)row("SELECT COUNT(*) c FROM $t")['c'];
      $s['db_kb'] = round(filesize(dirname(__DIR__) . '/data/crm.sqlite') / 1024); out($s);
    case 'backup':
      bk_unlock_need(); bk_dl_note(false); /* the admin's password again (api/reset.php) */
      db()->exec('PRAGMA wal_checkpoint(TRUNCATE)');
      header_remove('Content-Type'); header('Content-Type: application/octet-stream');
      header('Content-Disposition: attachment; filename="solarize-backup-' . date('Y-m-d') . '.sqlite"');
      readfile(dirname(__DIR__) . '/data/crm.sqlite'); audit('backup', 'db'); exit;
  }
  fail('Unknown action', 404);
}
