<?php
// Admin: total reset. Always keeps leads, Meta Ads (connection, sync state, campaigns, ad spend) and the admin's own login.
// A full database backup is written to data/backups/ before anything is deleted.

function backups_dir() { $d = dirname(__DIR__) . '/data/backups'; if (!is_dir($d)) mkdir($d, 0750, true); return $d; }

/* A backup holds every customer's details (Aadhaar, PAN, bank account) and the staff logins. Downloading one asks for the admin's
   password again - a CRM left open on a desk, or a stolen session, cannot take the whole database with one click. The password
   opens the downloads for BK_UNLOCK_SECS, for this sign-in only. Wrong tries count towards the sign-in lock. */
const BK_UNLOCK_SECS = 600;
function bk_unlock_ok() { $u = kv_get('bk_unlock_' . uid(), ['t' => 0, 's' => '']); return time() - (int)$u['t'] < BK_UNLOCK_SECS && session_id() !== '' && hash_equals((string)$u['s'], hash('sha256', session_id())); }
function bk_unlock_set() { kv_set('bk_unlock_' . uid(), ['t' => time(), 's' => hash('sha256', session_id())]); }
function bk_unlock_need() { if (!bk_unlock_ok()) out(['error' => 'Type your password to download a backup', 'unlock' => 1, 'quiet' => 1], 403); }
function bk_unlock($in) {
  if (!empty($in['check'])) out(['ok' => bk_unlock_ok()]);
  $me = row('SELECT * FROM users WHERE id=?', [uid()]); if (!$me) fail('Unauthorized', 401);
  login_guard_check($me['username']);
  if (!password_verify((string)($in['password'] ?? ''), $me['hash'])) { login_guard_fail($me['username']); out(['error' => 'Wrong password', 'quiet' => 1], 403); }
  bk_unlock_set(); audit('backup_unlock', 'security', null, 'from ' . client_ip()); out(['ok' => true]);
}

function handle_reset($a) {
  if (($_SESSION['role'] ?? '') !== 'admin') fail('Admin only', 403);
  $in = body();
  /* full backup to download, and restoring from one (api/backup.php) */
  if ($a === 'unlock') bk_unlock($in);
  if ($a === 'backup_zip') { bk_unlock_need(); bk_download(); }
  if ($a === 'backup_info') bk_info();
  if ($a === 'backup_now') { $s = bk_auto_run(); if ($s['err'] !== '') fail('The backup did not work: ' . $s['err'], 500); audit('backup', 'db', null, 'saved on the server: ' . $s['name']); out(['ok' => true] + $s); }
  if ($a === 'restore_check') bk_check();
  if ($a === 'restore_run') bk_run($in);
  if ($a === 'backups') {
    $out = [];
    foreach (array_merge(glob(backups_dir() . '/*.sqlite') ?: [], glob(backups_dir() . '/*.zip') ?: []) as $f) if (!preg_match('/^(restore|snap)-/', basename($f))) $out[] = ['name' => basename($f), 'size' => filesize($f), 'time' => date('Y-m-d H:i', filemtime($f))]; /* not the working copies of a restore */
    usort($out, fn($x, $y) => strcmp($y['name'], $x['name'])); out($out);
  }
  if ($a === 'backup_get') {
    bk_unlock_need();
    $f = backups_dir() . '/' . basename((string)($_GET['name'] ?? ''));
    if (!preg_match('/^[\w.-]+\.(sqlite|zip)$/', basename($f)) || preg_match('/^(restore|snap)-/', basename($f)) || !is_file($f)) fail('Backup not found', 404);
    header_remove('Content-Type'); header('Content-Type: application/octet-stream'); header('Content-Disposition: attachment; filename="' . basename($f) . '"'); bk_dl_note(false); readfile($f); exit;
  }
  if ($a !== 'reset') fail('Unknown action', 404);

  $me = row('SELECT * FROM users WHERE id=?', [uid()]);
  if (!$me || !password_verify((string)($in['password'] ?? ''), $me['hash'])) fail('Wrong admin password', 401);
  if (($in['confirm'] ?? '') !== 'RESET') fail('Type RESET to confirm');
  bk_unlock_set(); /* the password was just given: the backup made before the reset can be downloaded straight away */
  $o = $in['opts'] ?? [];
  $db = db();

  // 1) safety backup
  $db->exec('PRAGMA wal_checkpoint(TRUNCATE)');
  $name = 'pre-reset-' . date('Y-m-d-His') . '-' . bin2hex(random_bytes(3)) . '.sqlite';
  if (!copy(dirname(__DIR__) . '/data/crm.sqlite', backups_dir() . "/$name")) fail('Could not create the safety backup — nothing was deleted', 500);

  // 2) collect files to remove from disk after the database is cleared
  $up = dirname(__DIR__) . '/data/uploads'; $paths = array_merge(array_column(rows('SELECT path FROM files'), 'path'), array_column(rows("SELECT file FROM quote_sign WHERE file<>''"), 'file')); /* signed quotations' PDFs are not in files */
  if (!empty($o['datasheets'])) $paths = array_merge($paths, array_column(rows('SELECT path FROM datasheets'), 'path'));

  $db->beginTransaction();
  try {
    foreach (['customers', 'projects', 'quotes', 'quote_sign', 'quote_log', 'payments', 'checklist', 'files', 'project_steps', 'stage_data', 'services', 'events', 'notes', 'messages', 'wa_chats', 'wa_msgs', 'plant', 'fees', 'gen_docs', 'commissions', 'cust_cost', 'acc_track', 'subsidy_track', 'subsidy_log', 'subsidy_remarks', 'referral_rewards'] as $t) $db->exec("DELETE FROM $t"); /* quote_sign / quote_log too: the quotation numbers start again, so a new quotation would take over an old signature */
    $db->exec('DELETE FROM disc_msgs WHERE discussion_id IN (SELECT id FROM discussions WHERE customer_id IS NOT NULL)'); $db->exec('DELETE FROM disc_reads WHERE discussion_id IN (SELECT id FROM discussions WHERE customer_id IS NOT NULL)');
    $db->exec('DELETE FROM discussions WHERE customer_id IS NOT NULL'); $db->exec('DELETE FROM notifs WHERE customer_id IS NOT NULL OR quote_id IS NOT NULL');
    $db->exec("UPDATE leads SET customer_id=NULL, status=CASE WHEN status='Won' THEN 'Contacted' ELSE status END"); // leads stay; links to deleted customers removed
    $db->exec('UPDATE referrers SET customer_id=NULL WHERE customer_id IS NOT NULL'); $db->exec('DELETE FROM notifs WHERE ref_id IS NOT NULL'); /* referrers stay as people (the leads keep who referred them); the rewards went with the customers */
    if (!empty($o['audit'])) $db->exec('DELETE FROM audit_log');
    if (!empty($o['datasheets'])) { $db->exec('DELETE FROM datasheets'); $db->exec("DELETE FROM ds_marks WHERE kind='f'"); } /* the file numbers start again: old stars must not land on new files */
    if (!empty($o['settings'])) $db->exec("DELETE FROM settings WHERE k NOT IN ('meta_cfg','meta_state','v1_migrated','pipe_v2')");
    if (!empty($o['users'])) { $db->prepare('DELETE FROM users WHERE id<>?')->execute([uid()]); $db->prepare('DELETE FROM mail_accounts WHERE user_id<>?')->execute([uid()]); /* their saved email passwords go too */ $db->exec('UPDATE leads SET assigned_to=NULL, claimed_at=\'\' WHERE assigned_to IS NOT NULL'); }
    try { $db->exec("DELETE FROM sqlite_sequence WHERE name IN ('customers','projects','quotes','quote_log','payments','checklist','files','project_steps','services','events','notes','messages'" . (!empty($o['datasheets']) ? ",'datasheets'" : '') . ')'); } catch (Throwable $e) { }
    $db->commit();
  } catch (Throwable $e) { $db->rollBack(); fail('Reset failed, nothing was changed: ' . $e->getMessage(), 500); }

  foreach ($paths as $p) @unlink("$up/" . basename($p));
  try { $db->exec('VACUUM'); } catch (Throwable $e) { }
  audit('reset', 'system', null, 'Total reset · backup ' . $name . ' · options ' . json_encode(array_keys(array_filter($o))));
  out(['ok' => true, 'backup' => $name, 'leads_kept' => (int)row('SELECT COUNT(*) c FROM leads')['c']]);
}
