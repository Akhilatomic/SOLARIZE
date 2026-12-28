<?php
// Recycle bin: every delete first snapshots the item (and everything deleted with it) here and moves its files to data/trash.
// Restore re-inserts the rows with their original ids and moves files back. Items are purged for good after 72 hours.
// Uploaded documents (files table) live 365 days, then go to the bin (and are purged 72 h later).
// Exception: warranty cards (files.kind = 'warranty') are kept forever.

const TRASH_HOURS = 72; /* the built-in values; the ones in force come from rule('trash_hours' | 'doc_days' | 'gen_days') — Settings › Rules */
const DOC_LIFE_DAYS = 365;
/* Documents of a running project are never deleted by age (owner, 2026-12-28). Once the customer's projects are all completed the keeping time
   counts from the day of completion (or of the upload, when that is later). A customer or lead without a project: from the upload, as before.
   SQL for a row of files: running (1 / 0), and the time the days count from. */
const DOC_PROJ = '(dp.id=files.project_id OR dp.customer_id=files.customer_id)';
const DOC_RUN_SQL = 'EXISTS(SELECT 1 FROM projects dp WHERE ' . DOC_PROJ . " AND dp.stage<>'Project completed')";
const DOC_FROM_SQL = "MAX(files.created, COALESCE((SELECT MAX(ds.created) FROM projects dp JOIN project_steps ds ON ds.project_id=dp.id AND ds.stage='Project completed' WHERE " . DOC_PROJ . "), ''))";
const GEN_LIFE_DAYS = 120; /* papers the CRM makes for a customer (they can be made again any time) */
/* Owner's rule (2026-11-14): the KSEB and bank papers made in the CRM are NOT listed on the customer's Documents page; they are kept
   for the project and show on its KSEB documents tab (projects/get kseb_papers). SQL condition for a files query that leaves them out. */
/* Except the vendor-customer agreement (owner, 2026-12-24): it is on the customer's Documents page too, and never deleted by itself. */
const GEN_FOREVER = ['bank:bag'];
const DOCS_NO_PAPERS = "(COALESCE(gen,'')='bank:bag' OR (COALESCE(gen,'') NOT LIKE 'kseb:%' AND COALESCE(gen,'') NOT LIKE 'bank:%'))";
const KSEB_GEN_DAYS = 200; /* owner's rule (2026-11-14): the KSEB papers made in the CRM are kept 200 days (shown on the project's KSEB documents tab) */
/* paper => [area its maker must be able to open, days the copy is kept (0 = until someone deletes it)] — used by files/keep */
const GEN_KEEP = ['kseb' => ['checklist', GEN_LIFE_DAYS], 'bank' => ['loans', GEN_LIFE_DAYS], 'quote' => ['quotes', GEN_LIFE_DAYS], 'receipt' => ['payments', GEN_LIFE_DAYS],
  'tax' => ['finance', 0], 'warranty' => ['customers', 0], 'service' => ['service', 0]]; /* service: the job's service report (app58.js), kept until deleted */
const TRASH_FILE_COLS = ['files' => 'path', 'datasheets' => 'path', 'survey_files' => 'path', 'service_files' => 'path', 'wa_msgs' => 'file_path', 'quote_sign' => 'file'];
/* files kept in the public uploads/ folder (shown before sign-in), not data/uploads: moved to the bin as data.pub and back to uploads/ */
const TRASH_PUB_COLS = ['login_walls' => 'file'];

/* Meta lead forms: the ids of leads somebody deleted. The sync reads the same leads from Meta again and again, so without this list a
   deleted lead came back as a new lead (with its alert) at the next sync - and for good once the Recycle bin had emptied. */
function meta_gone_add($mid) { $mid = trim((string)$mid); if ($mid !== '') q('INSERT OR IGNORE INTO meta_gone(meta_id) VALUES(?)', [$mid]); }
function trash_dir() { $d = dirname(__DIR__) . '/data/trash'; if (!is_dir($d)) mkdir($d, 0750, true); return $d; }
function up_dir() { $d = dirname(__DIR__) . '/data/uploads'; if (!is_dir($d)) mkdir($d, 0750, true); return $d; }
function pub_dir() { return dirname(__DIR__) . '/uploads'; }

// $spec: list of [table, where, params] in parent-first order. $needs: [[table, id, label]] that must exist to restore.
// $relink: [[table, column, value, ids]] re-applied on restore (links the delete had cleared).
function trash_put($kind, $label, array $spec, array $needs = [], array $relink = []) {
  $data = ['rows' => [], 'files' => [], 'pub' => [], 'needs' => $needs, 'relink' => $relink];
  foreach ($spec as [$t, $w, $p]) {
    $rs = rows("SELECT * FROM $t WHERE $w", $p); if (!$rs) continue;
    $data['rows'][] = [$t, $rs];
    if ($t === 'leads') foreach ($rs as $r) meta_gone_add($r['meta_id'] ?? ''); /* a deleted Meta lead must not come in again with the next sync */
    if (isset(TRASH_FILE_COLS[$t])) foreach ($rs as $r) { $f = basename((string)($r[TRASH_FILE_COLS[$t]] ?? '')); if ($f === '') continue;
      if (is_file(up_dir() . "/$f") && @rename(up_dir() . "/$f", trash_dir() . "/$f")) $data['files'][] = $f; }
    if (isset(TRASH_PUB_COLS[$t])) foreach ($rs as $r) { $f = basename((string)($r[TRASH_PUB_COLS[$t]] ?? '')); if ($f === '') continue;
      if (is_file(pub_dir() . "/$f") && @rename(pub_dir() . "/$f", trash_dir() . "/$f")) $data['pub'][] = $f; }
  }
  if (!$data['rows']) return 0;
  q('INSERT INTO trash(kind,label,data,deleted_by,deleted_at) VALUES(?,?,?,?,CURRENT_TIMESTAMP)', [$kind, mb_substr($label, 0, 200), json_encode($data, JSON_UNESCAPED_UNICODE), $_SESSION['name'] ?? 'System']);
  return (int)db()->lastInsertId();
}
// building blocks
function trash_spec_project($pid) {
  return [['projects', 'id=?', [$pid]], ['project_steps', 'project_id=?', [$pid]], ['stage_data', 'project_id=?', [$pid]], ['services', 'project_id=? AND ticket_id IS NULL', [$pid]], /* Service desk jobs belong to their ticket (the customer's), not the project */
    ['checklist', 'project_id=?', [$pid]], ['payments', 'project_id=?', [$pid]], ['acc_costs', 'project_id=?', [$pid]], ['files', 'project_id=?', [$pid]], ['notes', "entity='projects' AND entity_id=?", [$pid]]];
}
function trash_spec_customer($cid, $withLinked = true) {
  $s = [['customers', 'id=?', [$cid]], ['plant', 'customer_id=?', [$cid]], ['fees', 'customer_id=?', [$cid]], ['gen_docs', 'customer_id=?', [$cid]], ['commissions', 'customer_id=?', [$cid]], ['cust_cost', 'customer_id=?', [$cid]], ['acc_track', 'customer_id=?', [$cid]], ['subsidy_track', 'customer_id=?', [$cid]], ['subsidy_log', 'customer_id=?', [$cid]], ['subsidy_remarks', 'customer_id=?', [$cid]]];
  foreach (rows('SELECT id FROM projects WHERE customer_id=?', [$cid]) as $p) $s = array_merge($s, trash_spec_project($p['id']));
  $s[] = ['files', 'customer_id=? AND (project_id IS NULL OR project_id=0)', [$cid]];
  $s = array_merge($s, trash_spec_service($cid)); /* the Service desk rows go with the customer (also on revert to lead: they cannot follow a lead) */
  $s[] = ['tasks', 'customer_id=?', [$cid]]; /* staff tasks linked to the customer or its projects (api/tasks.php), removed by tsk_purge_for */
  $s[] = ['referral_rewards', 'customer_id=?', [$cid]]; /* the referral reward for this customer (api/referral.php), removed by ref_customer_gone */
  if ($withLinked) { $s[] = ['surveys', 'customer_id=?', [$cid]]; $s[] = ['survey_files', 'survey_id IN (SELECT id FROM surveys WHERE customer_id=?)', [$cid]]; /* its site survey with the photos */
    $s[] = ['quotes', 'customer_id=?', [$cid]]; $s[] = ['quote_sign', 'quote_id IN (SELECT id FROM quotes WHERE customer_id=?)', [$cid]]; $s[] = ['quote_log', 'quote_id IN (SELECT id FROM quotes WHERE customer_id=?)', [$cid]]; $s[] = ['messages', 'customer_id=?', [$cid]]; $s[] = ['notes', "entity='customers' AND entity_id=?", [$cid]];
    $s[] = ['discussions', 'customer_id=?', [$cid]]; $s[] = ['disc_msgs', 'discussion_id IN (SELECT id FROM discussions WHERE customer_id=?)', [$cid]]; }
  return $s;
}
/* Service desk (api/service*.php): a customer's tickets with their timeline, jobs (+ photos / signature files), AMC contracts, warranty
   claims, service bills with their payments, generation readings and automatic WhatsApp rows. Spares used on the jobs (spare_moves) stay:
   the parts really left the stock. */
const SVC_TRASH_JOBS = '(SELECT id FROM services WHERE ticket_id IN (SELECT id FROM tickets WHERE customer_id=?) OR (customer_id=? AND ticket_id IS NOT NULL))';
function trash_spec_service($cid) { $cid = (int)$cid;
  return [['tickets', 'customer_id=?', [$cid]], ['ticket_log', 'ticket_id IN (SELECT id FROM tickets WHERE customer_id=?)', [$cid]],
    ['services', 'id IN ' . SVC_TRASH_JOBS, [$cid, $cid]], ['service_files', 'job_id IN ' . SVC_TRASH_JOBS, [$cid, $cid]],
    ['amc_contracts', 'customer_id=?', [$cid]], ['warranty_claims', 'customer_id=?', [$cid]], ['svc_bills', 'customer_id=?', [$cid]],
    ['svc_payments', 'bill_id IN (SELECT id FROM svc_bills WHERE customer_id=?)', [$cid]], ['gen_readings', 'customer_id=?', [$cid]], ['wa_queue', 'customer_id=?', [$cid]]]; }
/* after trash_put(trash_spec_customer(…)): remove the same Service desk rows (their files are in the bin already) */
function trash_purge_service($cid) { $cid = (int)$cid;
  q('DELETE FROM service_files WHERE job_id IN ' . SVC_TRASH_JOBS, [$cid, $cid]);
  q('DELETE FROM notifs WHERE service_id IN (SELECT id FROM tickets WHERE customer_id=?)', [$cid]);
  q('DELETE FROM services WHERE id IN ' . SVC_TRASH_JOBS, [$cid, $cid]);
  q('DELETE FROM ticket_log WHERE ticket_id IN (SELECT id FROM tickets WHERE customer_id=?)', [$cid]);
  q('DELETE FROM svc_payments WHERE bill_id IN (SELECT id FROM svc_bills WHERE customer_id=?)', [$cid]);
  foreach (['tickets', 'amc_contracts', 'warranty_claims', 'svc_bills', 'gen_readings', 'wa_queue'] as $t) q("DELETE FROM $t WHERE customer_id=?", [$cid]); }
/* a lead's own quotations: made for the lead and not yet the customer's (a converted lead's quotations belong to the customer and stay) */
const LEAD_OWN_QUOTES = 'lead_id=? AND COALESCE(customer_id,0)=0';
/* how many quotations go with the lead if it is deleted, and how many of them the customer has signed (delete prompt + lead_guard) */
function lead_own_quotes($lid): array {
  $lid = (int)$lid; $lq = 'SELECT id FROM quotes WHERE ' . LEAD_OWN_QUOTES;
  return ['n' => (int)(row('SELECT COUNT(*) n FROM quotes WHERE ' . LEAD_OWN_QUOTES, [$lid])['n'] ?? 0),
    'signed' => (int)(row("SELECT COUNT(*) n FROM quote_sign WHERE COALESCE(file,'')<>'' AND quote_id IN ($lq)", [$lid])['n'] ?? 0)];
}
function trash_spec_lead($lid) {
  $lq = 'SELECT id FROM quotes WHERE ' . LEAD_OWN_QUOTES;
  /* owner's rule (2026-11-27): deleting a lead deletes its quotations too — with their signed copies, share history and notes, restored together */
  return [['leads', 'id=?', [$lid]], ['notes', "entity='leads' AND entity_id=?", [$lid]], ['discussions', 'lead_id=?', [$lid]], ['disc_msgs', 'discussion_id IN (SELECT id FROM discussions WHERE lead_id=?)', [$lid]],
    ['surveys', 'lead_id=?', [$lid]], ['survey_files', 'survey_id IN (SELECT id FROM surveys WHERE lead_id=?)', [$lid]], /* its site survey with the photos (api/survey.php) */
    ['tasks', 'lead_id=? AND customer_id IS NULL', [$lid]], /* staff tasks linked to the lead (api/tasks.php); once it is a customer they stay with the customer */
    ['quotes', LEAD_OWN_QUOTES, [$lid]], ['quote_sign', "quote_id IN ($lq)", [$lid]], ['quote_log', "quote_id IN ($lq)", [$lid]], ['notes', "entity='quotes' AND entity_id IN ($lq)", [$lid]]];
}

// called by the generic CRUD delete before it removes anything
function trash_crud($t, $id) {
  $r = row("SELECT * FROM $t WHERE id=?", [$id]); if (!$r) return;
  switch ($t) {
    case 'leads': { $nq = (int)(row('SELECT COUNT(*) n FROM quotes WHERE ' . LEAD_OWN_QUOTES, [$id])['n'] ?? 0);
      trash_put('Lead', $r['name'] . ($r['phone'] ? ' · ' . $r['phone'] : '') . ($nq ? ' (with ' . $nq . ' quotation' . ($nq === 1 ? '' : 's') . ')' : ''), trash_spec_lead($id)); break; }
    case 'customers': trash_put('Customer', $r['name'] . ' (with projects, documents, quotes)', trash_spec_customer($id), [], array_merge([['leads', 'customer_id', $id, array_column(rows('SELECT id FROM leads WHERE customer_id=?', [$id]), 'id')]], ref_relink($id))); break; /* ref_relink: a referrers row of this customer gets its link back on restore */
    case 'projects': trash_put('Project', ($r['title'] ?: 'Project') . ' · ' . (row('SELECT name FROM customers WHERE id=?', [$r['customer_id']])['name'] ?? ''), trash_spec_project($id), [['customers', $r['customer_id'], 'the customer']]); break;
    case 'quotes': trash_put('Quotation', ($r['number'] ?: 'Quote') . ' · ₹' . number_format((float)$r['total']), [['quotes', 'id=?', [$id]], ['quote_sign', 'quote_id=?', [$id]], ['quote_log', 'quote_id=?', [$id]], ['notes', "entity='quotes' AND entity_id=?", [$id]]]); break;
    case 'payments': trash_put('Payment', '₹' . number_format((float)$r['amount']) . ' · ' . $r['date'] . ' · ' . (row('SELECT title FROM projects WHERE id=?', [$r['project_id']])['title'] ?? ''), [['payments', 'id=?', [$id]]], [['projects', $r['project_id'], 'the project']]); break;
    case 'campaigns': trash_put('Ad campaign', $r['name'], [['campaigns', 'id=?', [$id]], ['ad_spend', 'campaign_id=?', [$id]]], [], [['leads', 'campaign_id', $id, array_column(rows('SELECT id FROM leads WHERE campaign_id=?', [$id]), 'id')]]); break;
    case 'ad_spend': trash_put('Ad spend', $r['date'] . ' · ₹' . number_format((float)$r['spend']), [['ad_spend', 'id=?', [$id]]], [['campaigns', $r['campaign_id'], 'the campaign']]); break;
    default: trash_put(ucfirst($t), "#$id", [[$t, 'id=?', [$id]]]);
  }
}
function trash_file_row($f, $why = '') { // one uploaded document
  $owner = $f['project_id'] ? (row('SELECT title FROM projects WHERE id=?', [$f['project_id']])['title'] ?? '') : (row('SELECT name FROM customers WHERE id=?', [$f['customer_id']])['name'] ?? '');
  $needs = $f['project_id'] ? [['projects', $f['project_id'], 'the project']] : ($f['customer_id'] ? [['customers', $f['customer_id'], 'the customer']] : []);
  $relink = [];
  foreach (rows('SELECT project_id, stage FROM stage_data WHERE file_id=?', [$f['id']]) as $sd) $relink[] = ['stage_data', 'file_id', $f['id'], [], $sd['project_id'], $sd['stage']];
  return trash_put($why ? 'Document (expired)' : 'Document', $f['name'] . ($owner ? ' · ' . $owner : '') . ($why ? " · $why" : ''), [['files', 'id=?', [$f['id']]]], $needs, $relink);
}

function trash_restore($id) {
  $t = row('SELECT * FROM trash WHERE id=?', [$id]); if (!$t) fail('Not found — it may have been removed for good', 404);
  $d = json_decode($t['data'], true) ?: [];
  foreach ($d['needs'] ?? [] as [$tb, $nid, $lbl]) if ($nid && !row("SELECT 1 FROM $tb WHERE id=?", [$nid])) fail("Restore $lbl first — it is deleted too (look for it in the Recycle bin).");
  $qs = $t['kind'] === QS_BIN ? qs_restore_check($d) : []; /* a signed quotation's copy comes back only while it matches the quotation (api/quote_sign.php) */
  $db = db(); $db->beginTransaction();
  try {
    foreach ($d['rows'] ?? [] as [$tb, $rs]) {
      $cols = array_column($db->query("PRAGMA table_info($tb)")->fetchAll(), 'name');
      foreach ($rs as $r) { $r = array_intersect_key($r, array_flip($cols)); if (!$r) continue;
        $k = array_keys($r); q("INSERT OR REPLACE INTO $tb(" . implode(',', $k) . ') VALUES(' . implode(',', array_fill(0, count($k), '?')) . ')', array_values($r)); }
    }
    foreach ($d['relink'] ?? [] as $rl) {
      if ($rl[0] === 'stage_data') { q('UPDATE stage_data SET file_id=? WHERE project_id=? AND stage=?', [$rl[2], $rl[4], $rl[5]]); continue; }
      [$tb, $col, $val, $ids] = $rl; $ids = array_map('intval', (array)$ids);
      if ($ids) q("UPDATE $tb SET $col=? WHERE id IN (" . implode(',', $ids) . ") AND ($col IS NULL OR $col='' OR $col=0)", [$val]);
      if ($tb === 'leads' && $col === 'customer_id' && $ids) q("UPDATE leads SET status='Won' WHERE id IN (" . implode(',', $ids) . ')');
    }
    $db->commit();
  } catch (Throwable $e) { $db->rollBack(); qs_restore_done($qs, false); fail('Could not restore: ' . $e->getMessage()); }
  foreach ($d['files'] ?? [] as $f) if (is_file(trash_dir() . "/$f")) @rename(trash_dir() . "/$f", up_dir() . "/$f");
  foreach ($d['pub'] ?? [] as $f) { $f = basename($f); if (is_file(trash_dir() . "/$f")) { if (!is_dir(pub_dir())) mkdir(pub_dir(), 0755, true); @rename(trash_dir() . "/$f", pub_dir() . "/$f"); } }
  qs_restore_done($qs, true); /* the seal back on the stored doc, the customer's Documents copy signed again */
  if ($t['kind'] === 'Document (expired)') foreach ($d['rows'] ?? [] as [$tb, $rs]) if ($tb === 'files') foreach ($rs as $r) q('UPDATE files SET created=CURRENT_TIMESTAMP WHERE id=?', [$r['id']]); /* a fresh keeping time */
  q('DELETE FROM trash WHERE id=?', [$id]);
  return $t;
}
function trash_purge_row($t) {
  $d = json_decode($t['data'], true) ?: [];
  foreach (array_merge($d['files'] ?? [], $d['pub'] ?? []) as $f) @unlink(trash_dir() . '/' . basename($f));
  q('DELETE FROM trash WHERE id=?', [$t['id']]);
}

// hourly upkeep (runs on any request): expire old documents, purge the bin
/* Owner's rule (2026-11-20): a quotation made for a lead goes to the Recycle bin LEAD_QUOTE_DAYS after it was last saved, unless the lead
   has become a customer (then the quotation belongs to the customer and stays; a PDF copy is kept in Documents LEAD_QUOTE_DOC_DAYS). */
const LEAD_QUOTE_DAYS = 90;
const LEAD_QUOTE_DOC_DAYS = 200;
function lead_quotes_expire() {
  $n = 0;
  foreach (rows("SELECT q.id, q.number, l.name FROM quotes q LEFT JOIN leads l ON l.id=q.lead_id LEFT JOIN quote_sign s ON s.quote_id=q.id WHERE q.lead_id>0 AND COALESCE(q.customer_id,0)=0 AND COALESCE(l.customer_id,0)=0
      AND MAX(COALESCE(q.updated, q.created), COALESCE(s.signed_at, '')) < datetime('now', ?) LIMIT 200", ['-' . LEAD_QUOTE_DAYS . ' days']) as $qr) {
    trash_put('Quotation', 'Quotation ' . $qr['number'] . ($qr['name'] ? ' · lead ' . $qr['name'] : '') . ' · ' . LEAD_QUOTE_DAYS . ' days old', [['quotes', 'id=?', [$qr['id']]], ['quote_sign', 'quote_id=?', [$qr['id']]], ['quote_log', 'quote_id=?', [$qr['id']]]]);
    qs_purge_where('id=?', [$qr['id']]); q('DELETE FROM quotes WHERE id=?', [$qr['id']]); $n++;
  }
  if ($n) audit('quotes_expired', 'quotes', null, "$n lead quotation(s) older than " . LEAD_QUOTE_DAYS . ' days moved to the Recycle bin');
  return $n;
}
function housekeeping($force = false) {
  $last = (int)(row("SELECT v FROM settings WHERE k='hk_last'")['v'] ?? 0);
  if (!$force && time() - $last < 3600) return;
  kv_set('hk_last', time()); /* a number, so the (int) read above works — a string was stored JSON-quoted, read back as 0, and this "hourly" job ran on every request */
  $GLOBALS['ALOG_SYS'] = 1; /* what these jobs do is the System's in the Audit log, not the person whose request ran them */
  try { hk_jobs(); } finally { unset($GLOBALS['ALOG_SYS']); }
}
function hk_jobs() {
  $n = 0;
  /* each document has its own keeping time: files.life days (NULL = DOC_LIFE_DAYS, 0 = kept until deleted); not while the project runs */
  foreach (rows("SELECT * FROM files WHERE COALESCE(kind,'') <> 'warranty' AND COALESCE(life, " . rule('doc_days') . ") > 0 AND created < datetime('now', '-' || COALESCE(life, " . rule('doc_days') . ") || ' days')
      AND NOT " . DOC_RUN_SQL . ' AND ' . DOC_FROM_SQL . " < datetime('now', '-' || COALESCE(life, " . rule('doc_days') . ") || ' days') LIMIT 200") as $f) {
    trash_file_row($f, 'older than ' . ($f['life'] === null ? rule('doc_days') : (int)$f['life']) . ' days');
    q('UPDATE stage_data SET file_id=NULL WHERE file_id=?', [$f['id']]); q('DELETE FROM files WHERE id=?', [$f['id']]); $n++;
  }
  if ($n) { audit('docs_expired', 'files', null, "$n document(s) past their keeping time moved to the Recycle bin"); }
  try { fee_alerts(); } catch (Throwable $e) { }
  /* once: duplicate projects made before "Start a project" reused the automatic one are merged (api/pipeline.php proj_dupes) */
  if (!row("SELECT 1 FROM settings WHERE k='proj_dupes_v1'")) { try { proj_dupes(); } catch (Throwable $e) { error_log('duplicate projects: ' . $e->getMessage()); } q("INSERT OR REPLACE INTO settings(k,v) VALUES('proj_dupes_v1','1')"); }
  try { callback_alerts(); } catch (Throwable $e) { } /* also when nobody has the CRM open */
  try { bk_auto_due(); } catch (Throwable $e) { error_log('automatic backup: ' . $e->getMessage()); } /* once a day (api/autobackup.php) */
  try { cover_start(); } catch (Throwable $e) { error_log('leave cover: ' . $e->getMessage()); }
  try { loan_alerts(); } catch (Throwable $e) { error_log('loan follow-up: ' . $e->getMessage()); }
  try { pay_due_alerts(); } catch (Throwable $e) { error_log('payments to collect: ' . $e->getMessage()); }
  try { quote_follow_alerts(); } catch (Throwable $e) { error_log('quotation follow-up: ' . $e->getMessage()); }
  try { stuck_alerts(); } catch (Throwable $e) { error_log('stuck projects: ' . $e->getMessage()); }
  try { assoc_alerts(); } catch (Throwable $e) { error_log('associate alerts: ' . $e->getMessage()); }
  try { svc_alerts(true); } catch (Throwable $e) { error_log('service alerts: ' . $e->getMessage()); } /* Service desk: overdue tickets, AMC visits due / ending, expiry (api/service_amc.php) */
  try { tasks_alerts(); } catch (Throwable $e) { error_log('task alerts: ' . $e->getMessage()); } /* staff tasks due now (api/tasks.php) */
  try { svc_wa_run(); } catch (Throwable $e) { error_log('service WhatsApp: ' . $e->getMessage()); } /* automatic WhatsApp messages: retries of failed ones (api/service_wa.php) */
  try { disc_autoend(); } catch (Throwable $e) { error_log('discussions auto end: ' . $e->getMessage()); } /* no message for 48 hours → ended (api/disc.php) */
  try { disc_reminders(true); } catch (Throwable $e) { }
  try { claim_release(); } catch (Throwable $e) { } /* claimed leads not converted in time → unlocked */
  try { lead_autolost(); } catch (Throwable $e) { } /* new leads nobody attended within 24 hours → Lost */
  try { lead_quotes_expire(); } catch (Throwable $e) { error_log('lead quotations: ' . $e->getMessage()); }
  try { mail_own_cleanup(); } catch (Throwable $e) { error_log('own email cleanup: ' . $e->getMessage()); } /* the company's own email off customers and leads (api/mail.php) */
  foreach (rows("SELECT id,data FROM trash WHERE deleted_at < datetime('now', ?)", ['-' . rule('trash_hours') . ' hours']) as $t) trash_purge_row($t);
  try { alog_purge(); } catch (Throwable $e) { error_log('audit log purge: ' . $e->getMessage()); } /* Audit log: 7 days (api/auditlog.php) */
  try { db()->exec('PRAGMA optimize'); } catch (Throwable $e) { } // keeps the query planner's statistics current (cheap, usually a no-op)
}

function handle_trash($a) {
  $in = body();
  switch ($a) {
    case 'list':
      need('recycle'); housekeeping();
      out(['hours' => rule('trash_hours'), 'doc_days' => rule('doc_days'), 'gen_days' => rule('gen_days'), 'now' => gmdate('Y-m-d H:i:s'),
        'rows' => array_map(function ($t) { $d = json_decode($t['data'], true) ?: []; unset($t['data']);
          $t['count'] = array_sum(array_map(fn($x) => count($x[1]), $d['rows'] ?? [])); $t['files'] = count($d['files'] ?? []); return $t; },
          rows('SELECT * FROM trash ORDER BY id DESC LIMIT 500'))]);
    case 'restore':
      need('recycle', true);
      if (!is_admin() && (row('SELECT kind FROM trash WHERE id=?', [(int)($in['id'] ?? 0)])['kind'] ?? '') === INCS_BIN) fail('Only the admin can restore an incentive scheme', 403); /* it changes incentive amounts */
      $t = trash_restore((int)($in['id'] ?? 0)); audit('restore', 'trash', $t['id'], $t['kind'] . ': ' . $t['label']); out(['ok' => true, 'kind' => $t['kind']]);
    case 'purge': // delete forever (admin)
      if (!is_admin()) fail('Only an admin can delete items for good', 403);
      if (!empty($in['all'])) { foreach (rows('SELECT id,data FROM trash') as $t) trash_purge_row($t); audit('trash_empty', 'trash'); out(['ok' => true]); }
      $t = row('SELECT * FROM trash WHERE id=?', [(int)($in['id'] ?? 0)]); if (!$t) fail('Not found', 404);
      trash_purge_row($t); audit('trash_purge', 'trash', $t['id'], $t['kind'] . ': ' . $t['label']); out(['ok' => true]);
  }
  fail('Unknown action', 404);
}
