<?php
/* Service desk — automatic WhatsApp messages (Task 5 of docs/superpowers/plans/2026-11-29-service-desk.md). Dispatched from
   handle_service() (api/service.php) for SVC_WA_ACTIONS.

   - An event (SVC_WA_EVENTS) is queued with svc_wa_queue(event, customer, params, ref, ticket) where it happens, after the main
     change is saved; it never throws. A row is added only when the event is switched on in the Service desk settings
     (svc_settings()['wa'][event] = {on, template, lang}) and has a template name. The same event + ref within 10 minutes is added once.
     A customer with no valid mobile number gets a 'skipped' row (with the reason) so the log shows it.
   - svc_wa_run() sends: 'queued' rows, 'failed' rows with tries < SVC_WA_TRIES whose last try is over 15 minutes old, and 'sending'
     rows stuck for 15 minutes (a request that died half-way). Each row is claimed with an atomic UPDATE first, so two requests never
     send it twice. The message is a Cloud API template (works outside the 24-hour window): body parameters {{1}}, {{2}} … in the
     event's order. A sent message is also written to the WhatsApp inbox (wa_chats / wa_msgs, like the send_template action) so staff
     see it there. It runs at the end of the request that queued something (svc_wa_later, after the answer is sent where the server
     allows it), from housekeeping() (api/trash.php) for the retries, and at once for the Send test / Retry / Send now buttons.
   - WhatsApp not set up (wa_on() false): the row fails at once with 'WhatsApp is not set up' and no retries. A row that has failed
     SVC_WA_TRIES times (or at once, as above) sends ONE bell alert 'wa_fail' (wa_queue.fail_alerted) to the ticket's technician, or the
     managers when there is no ticket / nobody on it; notifs.wa_queue_id lets the bell offer "Send by hand" (wa_fallback → click-to-chat
     with the same text). A ticket's timeline gets a 'wa' line when a message is sent, skipped or finally fails.
   - Access: wa_status / wa_queue_list / wa_retry / wa_test / wa_run are for the service managers (admin, assistant manager);
     wa_fallback for anyone with service access who can see that customer. A Business Associate never has 'service' (ROLE_NEVER). */

const SVC_WA_GET = ['wa_status', 'wa_queue_list', 'wa_fallback'];
const SVC_WA_ACTIONS = ['wa_status', 'wa_queue_list', 'wa_fallback', 'wa_retry', 'wa_test', 'wa_run'];
const SVC_WA_TRIES = 3;
const SVC_WA_ST = ['queued', 'sending', 'sent', 'failed', 'skipped'];
const SVC_WA_TEST_PHONE_ID = '1506882145831432'; /* Meta's test number this CRM was first connected with */
/* Each event: the body parameters in template order ({{1}}, {{2}} …), the text for click-to-chat when sending fails ({name},
   {company} and the parameter names), a suggested template name and body for Meta, and sample values for "Send test". */
const SVC_WA_EVENTS = [
  'ticket_logged' => ['label' => 'Ticket logged', 'when' => 'A service ticket is logged (not the automatic AMC visit tickets)',
    'params' => ['ticket_no' => 'Ticket number', 'category' => 'Category'],
    'suggest' => 'svc_ticket_logged', 'body' => 'Hello, we have logged your service request {{1}} ({{2}}). Our team will call you soon to fix a visit.',
    'text' => 'Dear {name}, we have logged your service request {ticket_no} ({category}). Our team will call you soon to fix a visit. — {company}',
    'sample' => ['ticket_no' => 'SRV-0000', 'category' => 'Inverter error/display']],
  'visit_scheduled' => ['label' => 'Visit scheduled', 'when' => 'A visit is added or moved to a date',
    'params' => ['technician' => 'Technician', 'date' => 'Visit date', 'ticket_no' => 'Ticket number'],
    'suggest' => 'svc_visit_scheduled', 'body' => 'Hello, our technician {{1}} will visit you on {{2}} for your service request {{3}}.',
    'text' => 'Dear {name}, our technician {technician} will visit you on {date} for your service request {ticket_no}. — {company}',
    'sample' => ['technician' => 'Test Technician', 'date' => '1 Jan 2027', 'ticket_no' => 'SRV-0000']],
  'job_done' => ['label' => 'Job done', 'when' => 'A visit is finished (service report made)',
    'params' => ['report_no' => 'Report number', 'ticket_no' => 'Ticket number'],
    'suggest' => 'svc_job_done', 'body' => 'Hello, the service visit {{1}} for your request {{2}} is complete. Thank you for choosing us.',
    'text' => 'Dear {name}, the service visit {report_no} for your request {ticket_no} is complete. Thank you for choosing {company}.',
    'sample' => ['report_no' => 'JOB-0000', 'ticket_no' => 'SRV-0000']],
  'feedback_request' => ['label' => 'Feedback request', 'when' => 'Right after a visit is finished',
    'params' => ['ticket_no' => 'Ticket number'],
    'suggest' => 'svc_feedback_request', 'body' => 'Hello, how was our service for your request {{1}}? Please reply with a rating from 1 to 5 and any comments.',
    'text' => 'Dear {name}, how was our service for your request {ticket_no}? Please reply with a rating from 1 to 5 and any comments. — {company}',
    'sample' => ['ticket_no' => 'SRV-0000']],
  /* owner 2026-12-13: the customer rates the visit from the phone (api/service_quality.php); when on, sent instead of the feedback request */
  'rate_link' => ['label' => 'Rating link', 'when' => 'Right after a visit is finished, instead of the feedback request',
    'params' => ['visit' => 'Visit day', 'link' => 'Rating link'],
    'suggest' => 'svc_rate_link', 'body' => 'Hello, thank you for letting us service your solar plant on {{1}}. Please rate our visit here: {{2}} It takes ten seconds.',
    'text' => 'Dear {name}, thank you for letting us service your solar plant on {visit}. Please rate our visit here: {link} It takes ten seconds. — {company}',
    'sample' => ['visit' => '12 Dec', 'link' => 'https://solarize.jasper.solar/r/ABCDEFGHJK']],
  'amc_due' => ['label' => 'AMC visit due', 'when' => 'An AMC visit falls due (the automatic AMC visit is made)',
    'params' => ['date' => 'Visit date', 'plan' => 'AMC plan'],
    'suggest' => 'svc_amc_due', 'body' => 'Hello, your solar plant maintenance visit is due on {{1}} under your {{2}} plan. We will call you to fix a time.',
    'text' => 'Dear {name}, your solar plant maintenance visit is due on {date} under your {plan} plan. We will call you to fix a time. — {company}',
    'sample' => ['date' => '1 Jan 2027', 'plan' => 'Annual AMC']],
  'amc_ending' => ['label' => 'AMC ending', 'when' => 'An AMC contract ends within 30 days',
    'params' => ['end_date' => 'End date', 'plan' => 'AMC plan'],
    'suggest' => 'svc_amc_ending', 'body' => 'Hello, your {{2}} maintenance contract ends on {{1}}. Reply to this message to renew it.',
    'text' => 'Dear {name}, your {plan} maintenance contract ends on {end_date}. Reply to this message to renew it. — {company}',
    'sample' => ['end_date' => '31 Jan 2027', 'plan' => 'Annual AMC']],
  'bill_issued' => ['label' => 'Bill issued', 'when' => 'A service or AMC bill is made',
    'params' => ['bill_no' => 'Bill number', 'amount' => 'Amount'],
    'suggest' => 'svc_bill_issued', 'body' => 'Hello, your service bill {{1}} for {{2}} is ready. Please contact us for the payment details.',
    'text' => 'Dear {name}, your service bill {bill_no} for {amount} is ready. Please contact us for the payment details. — {company}',
    'sample' => ['bill_no' => 'JS/SRV/26-27/000', 'amount' => '₹1,180']],
  'payment_received' => ['label' => 'Payment received', 'when' => 'A payment on a service bill is entered',
    'params' => ['receipt_no' => 'Receipt number', 'amount' => 'Amount'],
    'suggest' => 'svc_payment_received', 'body' => 'Hello, we have received your payment of {{2}}. Receipt number {{1}}. Thank you.',
    'text' => 'Dear {name}, we have received your payment of {amount}. Receipt number {receipt_no}. Thank you. — {company}',
    'sample' => ['receipt_no' => 'JS/SRR/26-27/000', 'amount' => '₹1,180']],
];

/* the columns of this step, also for a database that reached v85 before it (flag svc_wa_v1; svc_wa_upgrade is in api/lib.php) */
function svc_wa_ready() { static $ok = false; if ($ok) return; $ok = true;
  if (!row("SELECT 1 FROM settings WHERE k='svc_wa_v1'")) svc_wa_upgrade(db()); }
function svc_wa_ev($event) { return (array)(svc_settings()['wa'][$event] ?? []); }
/* the customer's number for WhatsApp (digits with the country code), '' when neither phone is a valid mobile number */
function svc_wa_phone(array $c) { foreach (['phone', 'alt_phone'] as $k) { $d = wa_digits($c[$k] ?? ''); if ($d !== '') return $d; } return ''; }
/* the body parameters in template order; Meta refuses an empty parameter, so a blank one is sent as '-' */
function svc_wa_vals($event, array $params) {
  return array_map(fn($k) => ($v = trim(preg_replace('/\s+/', ' ', (string)($params[$k] ?? '')))) === '' ? '-' : mb_substr($v, 0, 200), array_keys(SVC_WA_EVENTS[$event]['params'])); }
function svc_wa_company() { return (string)(settings()['company']['name'] ?? ''); }
function svc_wa_fill($event, array $vals, $name) {
  $rep = ['{name}' => trim((string)$name) ?: 'Customer', '{company}' => svc_wa_company()]; $i = 0;
  foreach (array_keys(SVC_WA_EVENTS[$event]['params']) as $k) $rep['{' . $k . '}'] = $vals[$i++] ?? '';
  return preg_replace('/[\s—]+$/u', '', trim(strtr(SVC_WA_EVENTS[$event]['text'], $rep))); }
function svc_wa_tlog($tid, $text) {
  if ((int)$tid && row('SELECT 1 FROM tickets WHERE id=?', [(int)$tid])) q("INSERT INTO ticket_log(ticket_id, kind, text, user_id, user) VALUES(?, 'wa', ?, NULL, 'System')", [(int)$tid, mb_substr((string)$text, 0, 1000)]); }
function svc_wa_test_mode(array $c) {
  return $c['phone_id'] === SVC_WA_TEST_PHONE_ID || (bool)preg_match('/(^|\D)\+?1[\s-]*555/', (string)$c['display']); }

/* queue one event; never throws (a WhatsApp problem must not break the action that called it). Returns the row id, or 0. */
function svc_wa_queue($event, $cid, array $params, $ref, $ticketId = null) {
  try { return svc_wa_add($event, $cid, $params, $ref, $ticketId); } catch (Throwable $e) { error_log('service WhatsApp: ' . $e->getMessage()); return 0; } }
/* $test = [template, lang]: the "Send test" button — no on / off check and no de-duplication */
function svc_wa_add($event, $cid, array $params, $ref, $ticketId = null, $test = null) {
  svc_wa_ready(); if (!isset(SVC_WA_EVENTS[$event])) return 0;
  $s = svc_wa_ev($event); $tpl = $test ? $test[0] : (string)($s['template'] ?? ''); $lang = $test ? $test[1] : ((string)($s['lang'] ?? '') ?: 'en');
  $tpl = preg_replace('/[^a-z0-9_]/', '', strtolower($tpl)); $lang = preg_replace('/[^A-Za-z_]/', '', $lang) ?: 'en';
  if ($tpl === '' || (!$test && empty($s['on']))) return 0;
  $ref = mb_substr((string)$ref, 0, 80);
  if (!$test && ($d = row("SELECT id FROM wa_queue WHERE event=? AND ref=? AND created >= datetime('now', '-10 minutes') ORDER BY id DESC LIMIT 1", [$event, $ref]))) return (int)$d['id'];
  $c = row('SELECT id, name, phone, alt_phone FROM customers WHERE id=?', [(int)$cid]); if (!$c) return 0;
  $ph = svc_wa_phone($c); $vals = svc_wa_vals($event, $params); $tid = (int)$ticketId ?: null;
  q('INSERT INTO wa_queue(customer_id, phone, event, template, lang, params, ref, status, error, ticket_id, text, created_by) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)',
    [(int)$c['id'], $ph, $event, $tpl, $lang, json_encode($vals, JSON_UNESCAPED_UNICODE), $ref, $ph === '' ? 'skipped' : 'queued', $ph === '' ? 'No valid mobile number for this customer' : '',
     $tid, svc_wa_fill($event, $vals, $c['name']), uid() ?: null]);
  $id = (int)db()->lastInsertId();
  if ($ph === '') svc_wa_tlog($tid, 'WhatsApp not sent · ' . SVC_WA_EVENTS[$event]['label'] . ' · no valid mobile number for the customer');
  elseif (!$test) svc_wa_later();
  return $id; }
/* send what was queued once this request is done (the answer goes out first where the server allows it) */
function svc_wa_later() { static $on = false; if ($on) return; $on = true;
  register_shutdown_function(function () {
    if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request(); elseif (function_exists('litespeed_finish_request')) @litespeed_finish_request();
    ignore_user_abort(true);
    try { svc_wa_run(5); } catch (Throwable $e) { error_log('service WhatsApp: ' . $e->getMessage()); } }); }

/* send the rows that are due (or just row $onlyId, for the buttons). Returns {sent, failed}. */
function svc_wa_run($limit = 20, $onlyId = 0) {
  svc_wa_ready(); $n = ['sent' => 0, 'failed' => 0]; $old = gmdate('Y-m-d H:i:s', time() - 900);
  $rs = $onlyId ? rows("SELECT * FROM wa_queue WHERE id=? AND status IN ('queued','failed','sending')", [(int)$onlyId])
    : rows("SELECT * FROM wa_queue WHERE status='queued' OR (status='failed' AND tries<" . SVC_WA_TRIES . " AND COALESCE(tried_at,'')<?) OR (status='sending' AND COALESCE(tried_at,'')<?) ORDER BY id LIMIT " . max(1, min(100, (int)$limit)), [$old, $old]);
  if (!$rs) return $n;
  $on = wa_on(); $cfg = wa_cfg();
  foreach ($rs as $r) {
    $now = gmdate('Y-m-d H:i:s');
    if (!q("UPDATE wa_queue SET status='sending', tried_at=? WHERE id=? AND status=? AND tries=?", [$now, (int)$r['id'], $r['status'], (int)$r['tries']])->rowCount()) continue; /* another request has it */
    $label = SVC_WA_EVENTS[$r['event']]['label'] ?? $r['event'];
    if (!$on) { q("UPDATE wa_queue SET status='failed', error='WhatsApp is not set up', tries=? WHERE id=?", [SVC_WA_TRIES, (int)$r['id']]);
      $r['error'] = 'WhatsApp is not set up'; svc_wa_failed($r, $label); $n['failed']++; continue; }
    $vals = json_decode((string)$r['params'], true); $vals = is_array($vals) ? array_values($vals) : [];
    $tpl = ['name' => $r['template'], 'language' => ['code' => $r['lang'] ?: 'en']];
    if ($vals) $tpl['components'] = [['type' => 'body', 'parameters' => array_map(fn($p) => ['type' => 'text', 'text' => (string)$p], $vals)]];
    $err = ''; $wamid = '';
    try { [$code, $j] = wa_http('POST', $cfg['phone_id'] . '/messages', ['messaging_product' => 'whatsapp', 'to' => $r['phone'], 'type' => 'template', 'template' => $tpl]);
      $err = wa_err($j); $wamid = (string)($j['messages'][0]['id'] ?? '');
      if ($err === '' && $wamid === '') $err = 'No message id from WhatsApp (HTTP ' . (int)$code . ')'; }
    catch (Throwable $e) { $err = 'Could not reach WhatsApp: ' . $e->getMessage(); }
    $tries = (int)$r['tries'] + 1;
    if ($err === '') {
      q("UPDATE wa_queue SET status='sent', error='', tries=?, sent_at=?, wamid=? WHERE id=?", [$tries, gmdate('Y-m-d H:i:s'), $wamid, (int)$r['id']]);
      try { $chat = svc_wa_inbox($r, $wamid); if ($chat) q('UPDATE wa_queue SET chat_id=? WHERE id=?', [$chat, (int)$r['id']]); } catch (Throwable $e) { error_log('service WhatsApp inbox: ' . $e->getMessage()); }
      svc_wa_tlog($r['ticket_id'], 'WhatsApp sent · ' . $label . ' (' . $r['template'] . ')'); $n['sent']++; continue; }
    q("UPDATE wa_queue SET status='failed', error=?, tries=? WHERE id=?", [mb_substr($err, 0, 500), $tries, (int)$r['id']]); $n['failed']++;
    if ($tries >= SVC_WA_TRIES) { $r['error'] = $err; svc_wa_failed($r, $label); } }
  return $n; }
/* the last try failed: one timeline line and ONE bell alert per failure (a Retry re-arms it); a "Send test" row only shows its result */
function svc_wa_failed(array $r, $label) {
  if (strncmp((string)$r['ref'], 'test:', 5) === 0) return;
  if (!q('UPDATE wa_queue SET fail_alerted=1 WHERE id=? AND COALESCE(fail_alerted,0)=0', [(int)$r['id']])->rowCount()) return;
  svc_wa_tlog($r['ticket_id'], 'WhatsApp not sent · ' . $label . ' · ' . $r['error']);
  $t = (int)$r['ticket_id'] ? row('SELECT id, no, assigned_to FROM tickets WHERE id=?', [(int)$r['ticket_id']]) : null;
  $c = row('SELECT name FROM customers WHERE id=?', [(int)$r['customer_id']]);
  $to = $t && $t['assigned_to'] && svc_user_ok($t['assigned_to']) ? [(int)$t['assigned_to']] : svc_managers();
  $tx = mb_substr('WhatsApp not sent: ' . $label . ' · ' . ($c['name'] ?? 'customer') . ($t ? ' · ' . $t['no'] : '') . ' — ' . $r['error'] . '. Send it by hand.', 0, 200);
  foreach ($to as $u) { notif_add($u, 'wa_fail', $tx, ['service_id' => $t ? (int)$t['id'] : 0, 'customer_id' => (int)$r['customer_id']]);
    q('UPDATE notifs SET wa_queue_id=? WHERE id=?', [(int)$r['id'], (int)db()->lastInsertId()]); } }
/* a sent message in the WhatsApp inbox (as the send_template action logs it, without taking the chat for whoever's request ran this) */
function svc_wa_inbox(array $r, $wamid) {
  $c = row('SELECT id, name FROM customers WHERE id=?', [(int)$r['customer_id']]);
  $chat = wa_chat_for('+' . $r['phone'], $c['name'] ?? '');
  if (!$chat['customer_id'] && $c) q('UPDATE wa_chats SET customer_id=? WHERE id=?', [(int)$c['id'], (int)$chat['id']]);
  $body = (string)$r['text'] !== '' ? (string)$r['text'] : $r['template'];
  q("INSERT INTO wa_msgs(chat_id, dir, type, body, wamid, status, error, user) VALUES(?, 'out', 'template', ?, ?, 'sent', '', ?)", [(int)$chat['id'], $body, (string)$wamid, 'Service desk (automatic)']);
  q('UPDATE wa_chats SET last_msg=?, last_at=CURRENT_TIMESTAMP WHERE id=?', [mb_substr('[template] ' . $body, 0, 120), (int)$chat['id']]);
  return (int)$chat['id']; }

function svc_wa_row_out(array $r) {
  foreach (['id', 'customer_id', 'ticket_id', 'tries', 'created_by', 'fail_alerted', 'chat_id'] as $k) if (array_key_exists($k, $r)) $r[$k] = $r[$k] === null ? null : (int)$r[$k];
  $p = json_decode((string)($r['params'] ?? '[]'), true); $r['params'] = is_array($p) ? array_values($p) : [];
  $r['label'] = SVC_WA_EVENTS[$r['event']]['label'] ?? $r['event']; return $r; }
function svc_wa_get($id) { $r = row('SELECT q.*, c.name customer_name, t.no ticket_no FROM wa_queue q LEFT JOIN customers c ON c.id=q.customer_id LEFT JOIN tickets t ON t.id=q.ticket_id WHERE q.id=?', [(int)$id]);
  if (!$r) fail('Message not found', 404); return svc_wa_row_out($r); }

function svc_wa_handle($a, array $in) {
  svc_wa_ready(); need('service', !in_array($a, SVC_WA_GET, true));
  if ($a !== 'wa_fallback' && !svc_manager()) fail('Only the admin or an assistant manager can manage the WhatsApp messages', 403);
  switch ($a) {
    case 'wa_status': /* GET: is WhatsApp connected, the test-number caution, the events with their parameters and settings */
      $c = wa_cfg(); $s = svc_settings()['wa']; $cnt = [];
      foreach (rows('SELECT status, COUNT(*) n FROM wa_queue GROUP BY status') as $r) $cnt[$r['status']] = (int)$r['n'];
      $ev = [];
      foreach (SVC_WA_EVENTS as $k => $e) { $x = (array)($s[$k] ?? []);
        $ev[] = ['key' => $k, 'label' => $e['label'], 'when' => $e['when'], 'suggest' => $e['suggest'], 'body' => $e['body'], 'text' => $e['text'],
          'params' => array_values(array_map(fn($p, $l) => ['key' => $p, 'label' => $l], array_keys($e['params']), $e['params'])),
          'on' => !empty($x['on']) ? 1 : 0, 'template' => (string)($x['template'] ?? ''), 'lang' => (string)($x['lang'] ?? '') ?: 'en']; }
      out(['on' => wa_on() ? 1 : 0, 'display' => (string)$c['display'], 'phone_id_set' => $c['phone_id'] !== '' ? 1 : 0, 'token_set' => $c['token'] !== '' ? 1 : 0,
        'test_mode' => wa_on() && svc_wa_test_mode($c) ? 1 : 0, 'events' => $ev, 'counts' => (object)$cnt, 'tries' => SVC_WA_TRIES]);

    case 'wa_queue_list': /* GET status, event: the latest 200 */
      $w = ['1=1']; $p = [];
      if (in_array($_GET['status'] ?? '', SVC_WA_ST, true)) { $w[] = 'q.status=?'; $p[] = $_GET['status']; }
      if (isset(SVC_WA_EVENTS[$_GET['event'] ?? ''])) { $w[] = 'q.event=?'; $p[] = $_GET['event']; }
      if ((int)($_GET['ticket_id'] ?? 0)) $w[] = 'q.ticket_id=' . (int)$_GET['ticket_id'];
      $rs = array_map('svc_wa_row_out', rows('SELECT q.*, c.name customer_name, t.no ticket_no FROM wa_queue q LEFT JOIN customers c ON c.id=q.customer_id LEFT JOIN tickets t ON t.id=q.ticket_id WHERE ' . implode(' AND ', $w) . ' ORDER BY q.id DESC LIMIT 200', $p));
      $cnt = []; foreach (rows('SELECT status, COUNT(*) n FROM wa_queue GROUP BY status') as $r) $cnt[$r['status']] = (int)$r['n'];
      out(['rows' => $rs, 'counts' => (object)$cnt, 'events' => array_map(fn($e) => $e['label'], SVC_WA_EVENTS), 'on' => wa_on() ? 1 : 0, 'tries' => SVC_WA_TRIES]);

    case 'wa_retry': /* POST id: a failed / skipped message goes again now (the phone is read from the customer again) */
      $r = svc_wa_get($in['id'] ?? 0); if (!in_array($r['status'], ['failed', 'skipped'], true)) fail('Only a failed or skipped message can be sent again');
      $c = row('SELECT id, name, phone, alt_phone FROM customers WHERE id=?', [(int)$r['customer_id']]); $ph = $c ? svc_wa_phone($c) : '';
      if ($ph === '') { q("UPDATE wa_queue SET status='skipped', error='No valid mobile number for this customer' WHERE id=?", [$r['id']]); fail('This customer has no valid mobile number. Add it on the customer first'); }
      q("UPDATE wa_queue SET status='queued', tries=0, error='', fail_alerted=0, tried_at=NULL, phone=? WHERE id=?", [$ph, $r['id']]);
      audit('svc_wa_retry', 'wa_queue', $r['id'], $r['event'] . ' · ' . ($r['customer_name'] ?? ''));
      svc_wa_run(1, $r['id']); out(['row' => svc_wa_get($r['id'])]);

    case 'wa_test': /* POST {event, customer_id, template?, lang?}: one message with sample values, sent now; returns the row */
      $ev = (string)($in['event'] ?? ''); if (!isset(SVC_WA_EVENTS[$ev])) fail('Choose the message');
      $c = svc_cust($in['customer_id'] ?? 0); if (!$c) fail('Choose the customer');
      $s = svc_wa_ev($ev); $tpl = (string)($in['template'] ?? ($s['template'] ?? '')); $lang = (string)($in['lang'] ?? ($s['lang'] ?? 'en'));
      if (preg_replace('/[^a-z0-9_]/', '', strtolower($tpl)) === '') fail('Type the template name first');
      $id = svc_wa_add($ev, $c['id'], SVC_WA_EVENTS[$ev]['sample'], 'test:' . uid() . ':' . time(), null, [$tpl, $lang]);
      if (!$id) fail('Could not add the test message');
      audit('svc_wa_test', 'wa_queue', $id, $ev . ' · ' . $c['name']);
      svc_wa_run(1, $id); out(['row' => svc_wa_get($id)]);

    case 'wa_run': /* POST: send what is due now */
      out(['ok' => true] + svc_wa_run(50));

    case 'wa_fallback': /* GET id (a queue row) or notif (a wa_fail bell line of mine): the number and the text for click-to-chat */
      if ((int)($_GET['notif'] ?? 0)) { $nf = row("SELECT wa_queue_id FROM notifs WHERE id=? AND user_id=? AND kind='wa_fail'", [(int)$_GET['notif'], uid()]); $qid = (int)($nf['wa_queue_id'] ?? 0); }
      else $qid = (int)($_GET['id'] ?? 0);
      $r = $qid ? row('SELECT * FROM wa_queue WHERE id=?', [$qid]) : null; if (!$r) fail('Message not found', 404);
      $c = svc_cust($r['customer_id']); if (!$c) fail('Message not found', 404);
      $ph = trim((string)$c['phone']) !== '' ? (string)$c['phone'] : ((string)$r['phone'] !== '' ? '+' . $r['phone'] : (string)$c['alt_phone']);
      out(['id' => (int)$r['id'], 'customer_id' => (int)$c['id'], 'name' => $c['name'], 'phone' => $ph, 'text' => (string)$r['text'], 'event' => $r['event'],
        'label' => SVC_WA_EVENTS[$r['event']]['label'] ?? $r['event'], 'ticket_id' => $r['ticket_id'] === null ? null : (int)$r['ticket_id']]);
  }
  fail('Unknown action', 404); }

/* a visit with a date and a technician: 'visit_scheduled' (a new date or technician later is a new message) */
function svc_wa_visit(array $j, array $t) {
  if ((string)$j['date'] === '' || !(int)$j['assigned_to'] || $j['status'] !== 'Scheduled') return 0;
  return svc_wa_queue('visit_scheduled', $t['customer_id'], ['technician' => $j['technician'] ?: svc_uname($j['assigned_to']), 'date' => date('j M Y', strtotime($j['date'])), 'ticket_no' => $t['no']],
    'visit:' . (int)$j['id'] . ':' . $j['date'] . ':' . (int)$j['assigned_to'], $t['id']); }
