<?php
// Router: api.php?m=<module>&a=<action>
ini_set('display_errors', '0'); error_reporting(E_ALL);
require __DIR__ . '/api/security.php';
sec_session_start();
date_default_timezone_set('Asia/Kolkata');
header('Content-Type: application/json; charset=utf-8');
sec_headers();
require __DIR__ . '/api/lib.php';
require __DIR__ . '/api/core.php';
require __DIR__ . '/api/ops.php';
require __DIR__ . '/api/meta.php';
require __DIR__ . '/api/folder.php';
require __DIR__ . '/api/claims.php';
require __DIR__ . '/api/calendar.php';
require __DIR__ . '/api/pipeline.php';
require __DIR__ . '/api/reset.php';
require __DIR__ . '/api/wa.php';
require __DIR__ . '/api/hr.php';
require __DIR__ . '/api/survey.php';
require __DIR__ . '/api/tasks.php';
require __DIR__ . '/api/referral.php';
require __DIR__ . '/api/service.php';
require __DIR__ . '/api/service_amc.php';
require __DIR__ . '/api/service_more.php';
require __DIR__ . '/api/service_wa.php';
require __DIR__ . '/api/service_qr.php';
require __DIR__ . '/api/service_quality.php';
require __DIR__ . '/api/service_digest.php';
require __DIR__ . '/api/disc.php';
require __DIR__ . '/api/trash.php';
require __DIR__ . '/api/profile.php';
require __DIR__ . '/api/plant.php';
require __DIR__ . '/api/fees.php';
require __DIR__ . '/api/user.php';
require __DIR__ . '/api/gen.php';
require __DIR__ . '/api/kseb.php';
require_once __DIR__ . '/api/kseb_offices.php';
require __DIR__ . '/api/bank.php';
require __DIR__ . '/api/mail.php';
require __DIR__ . '/api/quotemaker.php';
require __DIR__ . '/api/quote_sign.php';
require __DIR__ . '/api/comm.php';
require __DIR__ . '/api/incscheme.php';
require __DIR__ . '/api/subsidy.php';
require __DIR__ . '/api/find.php';
require __DIR__ . '/api/accounts.php';
require __DIR__ . '/api/import.php';
require __DIR__ . '/api/onboard.php';
require __DIR__ . '/api/backup.php';
require __DIR__ . '/api/autobackup.php';
require __DIR__ . '/api/app.php';
require __DIR__ . '/api/auditlog.php';
require __DIR__ . '/api/web.php';
require __DIR__ . '/api/notfe.php';
require __DIR__ . '/api/associates.php';
require __DIR__ . '/api/stage_people.php';
require __DIR__ . '/api/quote_follow.php';
require __DIR__ . '/api/after_install.php';
require __DIR__ . '/api/pay_due.php';
require __DIR__ . '/api/loan_follow.php';
require __DIR__ . '/api/sales_report.php';
require __DIR__ . '/api/leave_cover.php';

try {
  $m = $_GET['m'] ?? ''; $a = $_GET['a'] ?? '';
  alog_ctx($m, $a); /* Audit log: which call each audit() line came from (api/auditlog.php) */
  if ($m === 'meta' && $a === 'cron') handle_meta_cron();
  if ($m === 'share') handle_share();                    // public datasheet link (token-protected)
  if ($m === 'mt') handle_mail_track($a);               // email delivery confirmation: open picture / "I received it" (token-protected)
  if ($m === 'wa' && $a === 'hook') handle_wa_hook();   // WhatsApp webhook (public, signature-checked)
  if ($m === 'qr') handle_qr_public();                   // the customer's QR sticker page: report a problem (public, code-protected, api/service_qr.php)
  if ($m === 'rate') handle_rate_public();               // the customer rates a finished visit (public, code-protected, api/service_quality.php)
  if ($m === 'web' && $a === 'lead') handle_web_lead();  // a lead from the jasper.solar forms (public, signed with the website key, api/web.php)
  header('Cross-Origin-Resource-Policy: same-origin');   // signed-in answers can never be loaded into another website's page
  sec_csrf();                                        // every other POST must come from this app
  if (!empty($_SESSION['uid'])) sec_session_check($m === 'auth'); // still active, same password, not idle
  if ($m === 'auth') handle_auth($a);
  app_header_auth($m); /* the Android app's background check signs in with its device token */
  if (empty($_SESSION['uid'])) fail('Unauthorized', 401);
  // Speed: nothing below writes the session, so release its file lock now. Otherwise every request from this browser
  // waits in line behind a slow one (Meta sync, mailbox, WhatsApp) instead of running in parallel. $_SESSION stays readable.
  session_write_close();
  try { housekeeping(); } catch (Throwable $e) { } // hourly: expire 200-day documents, purge the 72-hour recycle bin
  ba_gate($m, $a); // Business Associate: only their own customers, projects and leads
  // CSRF-light: state-changing calls must be POST
  if ($a !== '' && !in_array($a, ['list', 'get', 'report', 'recent', 'users', 'audit', 'stats', 'backup', 'overview', 'feed', 'config', 'upcoming', 'clash', 'who', 'board', 'services', 'backups', 'backup_get', 'chats', 'thread', 'templates', 'media', 'unread', 'status', 'me', 'today', 'month', 'range', 'pending', 'summary', 'notifs', 'timeline', 'serial', 'dups', 'zip', 'candidates', 'member', 'feas_left', 'feas_alerts', 'trk_recent', 'inc_list', 'inc_notice', 'go', 'remarks', 'poll', 'kl_get', 'avatar', 'leaves', 'balances', 'days', 'folders', 'att', 'admin_list', 'boot', 'img', 'owners', 'execs', 'next', 'presence', 'presence_time', 'office', 'offices', 'milestone', 'review', 'ac_cost', 'ac_materials', 'ac_pending', 'ac_received', 'ac_profit', 'ac_tax', 'tax_zip', 'boss', 'ac_expenses', 'ac_overview', 'ac_tpl', 'ac_receipt', 'ac_margin', 'ac_tpls', 'ac_tpl_get', 'for_customer', 'cost_get', 'backup_info', 'backup_zip', 'ac_track', 'sign_info', 'signed', 'cust_find', 'dcr_list', 'visit_list', 'month_report', 'job_sheet', 'area_places', 'area_who', 'customer_summary', 'job_get', 'jobs_list', 'plan_list', 'amc_list', 'amc_get', 'bill_list', 'bill_get', 'bill_prefill', 'pay_list', 'ticket_bills', 'claim_list', 'claim_get', 'plant_serials', 'spare_list', 'spare_moves', 'gen_list', 'gen_history', 'feedback_list', 'wa_status', 'wa_queue_list', 'wa_fallback', 'referrer_get', 'find', 'rewards', 'people', 'walls', 'bank_get']) && $_SERVER['REQUEST_METHOD'] !== 'POST') fail('POST required', 405);
  alog_begin($m, $a); /* Audit log: every POST that changes something gets a line (api/auditlog.php) */
  if (isset($E[$m])) handle_crud($m, $a);
  switch ($m) {
    case 'dashboard': if ($a === 'boss') handle_dash_boss(); handle_dashboard();
    case 'app': handle_app($a);
    case 'checklist': handle_checklist($a);
    case 'files': handle_files($a);
    case 'notes': handle_notes($a);
    case 'ads': handle_ads($a);
    case 'whatsapp': handle_whatsapp($a);
    case 'settings': handle_settings($a);
    case 'admin': handle_admin($a);
    case 'meta': handle_meta($a);
    case 'folder': handle_folder($a);
    case 'calendar': handle_calendar($a);
    case 'pipeline': handle_pipeline($a);
    case 'reset': handle_reset($a);
    case 'wa': handle_wa($a);
    case 'hr': handle_hr($a);
    case 'survey': handle_survey($a);
    case 'tasks': handle_tasks($a);
    case 'referral': handle_referral($a);
    case 'service': handle_service($a);
    case 'disc': handle_disc($a);
    case 'trash': handle_trash($a);
    case 'profile': handle_profile($a);
    case 'plant': handle_plant($a);
    case 'sec': handle_sec($a);
    case 'fees': handle_fees($a);
    case 'user': handle_user($a);
    case 'gen': handle_gen($a);
    case 'kseb': handle_kseb($a);
    case 'bank': handle_bank($a);
    case 'mail': handle_mail($a);
    case 'qm': handle_qm($a);
    case 'comm': handle_comm($a);
    case 'subsidy': handle_subsidy($a);
    case 'loans': handle_loans($a);
    case 'salesrep': handle_salesrep($a);
    case 'find': handle_find($a);
    case 'acc': handle_acc($a);
    case 'import': handle_import($a);
    case 'alog': handle_alog($a);
    case 'web': handle_web($a);
    case 'notfe': handle_notfe($a);
    case 'associates': handle_associates($a);
  }
  fail('Unknown module', 404);
} catch (Throwable $e) {
  sec_fail_server($e);
}
