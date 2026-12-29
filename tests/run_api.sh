#!/bin/bash
# Runs the API tests against a throw-away copy of the working tree with an empty data folder.
# Usage: bash tests/run_api.sh   (set PHP=/path/to/php if php is not on PATH)
set -u
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
PHP="${PHP:-php}"
if ! command -v "$PHP" >/dev/null 2>&1; then
  PHP="/c/Users/gotjo/AppData/Local/Microsoft/WinGet/Packages/PHP.PHP.8.3_Microsoft.Winget.Source_8wekyb3d8bbwe/php.exe"
fi
PORT="${PORT:-8094}"
TMP="$(mktemp -d)"
PID=""
trap '[ -n "$PID" ] && kill $PID 2>/dev/null; rm -rf "$TMP"' EXIT
tar -C "$ROOT" --exclude=.git --exclude=data --exclude='*.zip' --exclude=.superpowers --exclude=.claude --exclude=tools/out -cf - . | tar -C "$TMP" -xf -
"$PHP" -d upload_max_filesize=64M -d post_max_size=80M -S "localhost:$PORT" -t "$TMP" >/dev/null 2>&1 & # room to upload a backup of the test database
PID=$!
for i in $(seq 1 50); do curl -s -o /dev/null "http://localhost:$PORT/" && break; sleep 0.2; done
RC=0
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/qm_api_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/kseb_api_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/meta_err_test.php" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/mail_people_test.php" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/mail_own_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/comm_api_test.php" "http://localhost:$PORT" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/ba_whatsapp_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/milestone_api_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/profile_pages_api_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/cust_phones_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/folder_api_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/import_api_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/plant_serial_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/acc_api_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/acc_deliver_test.php" "http://localhost:$PORT" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/lead_autolost_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/claim_unlock_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/lead_share_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/lead_rules_api_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/lead_tf_test.php" "http://localhost:$PORT" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/notfe_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/assoc_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/calendar_api_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/tax_filed_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/dash_boss_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/lead_appt_test.php" "http://localhost:$PORT" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/user_phone_test.php" "http://localhost:$PORT" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/nav_test.php" "http://localhost:$PORT" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/mail_for_user_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/mail_track_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/pipe_flex_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/stage_people_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/disc_remind_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/disc_type_test.php" "http://localhost:$PORT" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/signin_walls_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/audit_log_api_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/presence_time_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/proj_dupe_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/fee_sync_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/dash_fees_test.php" "http://localhost:$PORT" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/lead_feas_test.php" "http://localhost:$PORT" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/company_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/doc_keep_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/upload_scan_test.php" "http://localhost:$PORT" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/onboard_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/control_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/backup_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/autobackup_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/track_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/remember_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/meta_gone_test.php" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/acc_groups_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/acc_prices_test.php" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/capacity_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/harden_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/att_auto_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/leave_sync_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/survey_api_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/survey_gone_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/survey_remind_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/acc_sup_load_test.php" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/acc_sup_v2_test.php" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/acc_sup_v3_test.php" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/acc_sup_v4_test.php" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/acc_sup_v6_test.php" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/acc_sup_v7_test.php" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/acc_sup_v8_test.php" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/qm_no_sbi_test.php" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/acc_sup_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/sec_fix_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/workflow_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/subsidy_api_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/leave_cover_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/sales_report_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/loan_follow_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/pay_due_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/after_install_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/tax_draft_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/lead_quote_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/quote_follow_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/quote_sign_api_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/feas_pop_test.php" "http://localhost:$PORT" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/feas_reset_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/find_test.php" "http://localhost:$PORT" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/service_api_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/service_job_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/service_amc_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/service_more_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/service_wa_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/service_integration_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/service_dcr_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/service_give_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/service_visits_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/service_sheet_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/service_place_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/service_paper_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/service_qr_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/service_quality_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/service_digest_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/service_today_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/tasks_api_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/referral_api_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/inc_scheme_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/web_lead_api_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/mods_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
# last: a total reset wipes the shared test database
"$PHP" -d date.timezone=Asia/Kolkata "$TMP/tests/quote_sign_reset_test.php" "http://localhost:$PORT" "$(cygpath -m "$TMP" 2>/dev/null || echo "$TMP")/data/crm.sqlite" || RC=1
exit $RC
