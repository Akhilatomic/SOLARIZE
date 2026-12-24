<?php
// Customer profile: one timeline of everything that happened (lead → customer → project stages → payments → documents …)
// plus pipeline progress and the reference numbers collected along the way.

/* which fields each profile page saves; c = customers column, p = plant key, j = latest project column */
const PF_PAGES = [
  'kseb' => ['c' => ['name', 'consumer_no', 'kseb_section', 'kseb_subdivision', 'kseb_division', 'kseb_circle', 'tariff', 'phase', 'sanctioned_load', 'meter_no', 'transformer', 'pole_no', 'address', 'district', 'pincode', 'local_body', 'village_survey', 'premises']],
  'contact' => ['c' => ['phone', 'alt_phone', 'alt_phone2', 'email', 'aadhaar_no', 'pan_no', 'gst_no', 'lead_type', 'landmark', 'notes']],
  'reg' => ['p' => ['application_no', 'application_date', 'applied_kw', 'etoken_id', 'approved_kw', 'approved_on', 'sanction_no', 'ei_approval_no', 'ei_approval_date', 'kseb_reg_no', 'spin', 'installed_on', 'inspected_on', 'netmeter_on', 'commissioned_on'], 'j' => ['subsidy_amount']],
  'loc' => ['c' => ['lat', 'lng', 'landmark']],
  'bank' => ['c' => ['bank_holder', 'bank_name', 'bank_branch', 'bank_account', 'bank_ifsc', 'jansamarth_id', 'loan_bank', 'loan_branch', 'loan_amount', 'loan_sanctioned_on', 'loan_bank_email', 'loan_mgr_name', 'loan_mgr_phone']],
];

/* A customer's phone numbers (owner 2026-12-24): three at most, and customers.code_phone says which of them gets the OTP from the KSEB,
   PM Surya Ghar or bank portal. A note for staff only: the CRM sends no codes. */
const CUST_PHONES = ['phone', 'alt_phone', 'alt_phone2'];
/* one number whatever way it is typed: its last 10 digits (all of them when shorter) */
function phone_key($p) { return substr(preg_replace('/\D/', '', (string)$p), -10); }
/* the tick belongs to the number: after a change it follows its number to another line, stays when the number was corrected, and goes
   when the line is empty. $old / $new = the customer before and after; returns the line to tick */
function cust_code_slot($old, $new) {
  $s = (string)($old['code_phone'] ?? ''); if (!in_array($s, CUST_PHONES, true)) return '';
  $was = phone_key($old[$s] ?? '');
  if ($was !== '' && phone_key($new[$s] ?? '') !== $was) foreach (CUST_PHONES as $k) if (phone_key($new[$k] ?? '') === $was) return $k;
  return trim((string)($new[$s] ?? '')) === '' ? '' : $s;
}
/* a customer was saved: put the tick right ($old = the row before) */
function cust_code_tidy($old) {
  if (!$old || (string)($old['code_phone'] ?? '') === '') return;
  $s = cust_code_slot($old, row('SELECT phone, alt_phone, alt_phone2 FROM customers WHERE id=?', [(int)$old['id']]) ?: []);
  if ($s !== $old['code_phone']) q('UPDATE customers SET code_phone=? WHERE id=?', [$s, (int)$old['id']]);
}
/* POST profile/code_phone {customer_id, slot}: tick a number, '' = no tick */
function cust_code_pick($old, $in) {
  if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('POST required', 405);
  need('customers', true);
  $s = is_string($in['slot'] ?? null) ? $in['slot'] : '';
  if ($s !== '' && !in_array($s, CUST_PHONES, true)) fail('Choose one of the phone numbers');
  if ($s !== '' && trim((string)($old[$s] ?? '')) === '') fail('That number is no longer there. Reload the page and try again.');
  if ($s !== (string)($old['code_phone'] ?? '')) {
    q('UPDATE customers SET code_phone=?, updated=CURRENT_TIMESTAMP WHERE id=?', [$s, (int)$old['id']]);
    audit('update', 'customers', (int)$old['id'], $s === '' ? 'OTP number removed' : 'OTP number: ' . $old[$s]);
  }
  out(['ok' => true, 'customer' => mask_customer(strip_fin(row('SELECT * FROM customers WHERE id=?', [(int)$old['id']])))]);
}

function profile_page_save($cid, $old) {
  $in = body(); $page = (string)($in['page'] ?? ''); $data = $in['data'] ?? [];
  if (!isset(PF_PAGES[$page])) fail('Unknown page');
  if (!is_array($data) || !$data) fail('Nothing to save');
  $spec = PF_PAGES[$page]; $cc = $spec['c'] ?? []; $pc = $spec['p'] ?? []; $jc = $spec['j'] ?? [];
  $loanKeys = LOAN_COLS;
  $proj = row('SELECT * FROM projects WHERE customer_id=? ORDER BY id DESC LIMIT 1', [$cid]);
  foreach ($data as $k => $v) {
    if (!in_array($k, array_merge($cc, $pc, $jc), true)) fail('Not on this page: ' . $k);
    if (is_array($v)) fail('Not on this page: ' . $k);
  }
  foreach ($data as $k => $v) {
    if (in_array($k, $loanKeys, true)) { if (!can('loans', true)) fail('No access to loan details', 403); }
    elseif (in_array($k, $cc, true)) need('customers', true);
    elseif (in_array($k, $jc, true) && (!can('finance') || !can('projects', true) || !$proj)) fail('Not allowed to change ' . $k, 403);
    elseif (in_array($k, $pc, true)) need('customers', true);
  }
  if (array_key_exists('name', $data) && trim((string)$data['name']) === '') fail('Name required');
  if (array_key_exists('email', $data) && mail_is_own($data['email'])) fail(MAIL_OWN_MSG); /* api/mail.php */
  $c = []; $p = []; $j = [];
  foreach ($data as $k => $v) {
    $v = is_string($v) ? trim($v) : (string)$v;
    if (in_array($k, ['bank_account', 'aadhaar_no', 'pan_no'], true) && strpos($v, '•') !== false) continue;
    if (in_array($k, $cc, true)) $c[$k] = $k === 'sanctioned_load' ? (float)$v : $v;
    elseif (in_array($k, $pc, true)) $p[$k] = $v;
    else $j[$k] = (float)$v;
  }
  /* the same number twice on one customer: refused, but only for a number typed now (one that was already there twice stops nothing) */
  foreach (CUST_PHONES as $k) if (($pk = phone_key($c[$k] ?? '')) !== '' && $pk !== phone_key($old[$k] ?? ''))
    foreach (CUST_PHONES as $o) if ($o !== $k && phone_key($c[$o] ?? ($old[$o] ?? '')) === $pk) fail($c[$k] . ' is entered twice. Each phone number is kept only once for a customer.');
  if (array_key_exists('lead_type', $c)) $c['lead_type'] = lead_type_save('customers', $c, $cid);
  if (array_key_exists('consumer_no', $c) || array_key_exists('kseb_section', $c)) {
    $nv = kseb_autofill(array_merge($old, $c), $old);
    foreach (KSEB_OFFICE_FIELDS as $col => $_) if (!array_key_exists($col, $c) && (string)($nv[$col] ?? '') !== (string)($old[$col] ?? '')) $c[$col] = $nv[$col];
  }
  if ($c) q('UPDATE customers SET ' . implode(',', array_map(fn($k) => "$k=:$k", array_keys($c))) . ', updated=CURRENT_TIMESTAMP WHERE id=:__id', $c + ['__id' => $cid]);
  if (array_intersect(CUST_PHONES, array_keys($c))) cust_code_tidy($old);
  if ($p) {
    plant_patch($cid, $p);
    if (array_key_exists('application_no', $p) && $proj) q('UPDATE projects SET application_no=? WHERE id=?', [mb_substr(trim((string)$p['application_no']), 0, 120), $proj['id']]);
  }
  if ($j && $proj) q('UPDATE projects SET subsidy_amount=?, updated=CURRENT_TIMESTAMP WHERE id=?', [$j['subsidy_amount'], $proj['id']]);
  audit('update', 'customers', $cid, 'Profile page: ' . $page);
  $np = row('SELECT * FROM projects WHERE customer_id=? ORDER BY id DESC LIMIT 1', [$cid]);
  out(['ok' => true, 'customer' => mask_customer(strip_fin(row('SELECT * FROM customers WHERE id=?', [$cid]))), 'plant' => plant_get($cid)[0], 'project' => $np ? strip_fin($np) : null]);
}

/* Customer profile › KSEB login: the customer's KSEB portal User ID and password, for downloading their bill.
   kl_get (GET): the User ID and whether a password is saved — never the password. kl_pw (POST): the password itself, only for
   staff who can edit customers, and every look is written to the audit log. kl_save: User ID and, when sent, the password
   (encrypted at rest with mail_enc); an empty User ID and password remove the row. The password is never put in the audit log. */
function kseb_login_handle($a) {
  mod_need('kseblogin');
  $in = body(); $cid = (int)($_GET['customer_id'] ?? ($in['customer_id'] ?? 0));
  if (!$cid || !row('SELECT 1 FROM customers WHERE id=?', [$cid])) fail('Customer not found', 404);
  $r = row('SELECT * FROM kseb_logins WHERE customer_id=?', [$cid]);
  $pub = fn($r) => ['user_id' => (string)($r['user_id'] ?? ''), 'has_pw' => (string)($r['pw'] ?? '') !== '', 'updated' => (string)($r['updated'] ?? ''), 'updated_by' => (string)($r['updated_by'] ?? ''), 'can_edit' => can('customers', true) ? 1 : 0];
  if ($a === 'kl_get') out($pub($r));
  if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('POST required', 405);
  need('customers', true);
  if ($a === 'kl_pw') { audit('kseb_login_view', 'customers', $cid, 'password shown or copied'); out(['password' => $r && (string)$r['pw'] !== '' ? mail_dec($r['pw']) : '']); }
  $uid = mb_substr(trim((string)($in['user_id'] ?? '')), 0, 120);
  $pw = array_key_exists('password', $in) ? (string)$in['password'] : null; /* not sent = keep the saved one */
  if ($pw !== null && mb_strlen($pw) > 200) fail('That password is too long');
  $enc = $pw === null ? (string)($r['pw'] ?? '') : ($pw === '' ? '' : mail_enc($pw));
  if ($uid === '' && $enc === '') { q('DELETE FROM kseb_logins WHERE customer_id=?', [$cid]); if ($r) audit('kseb_login_remove', 'customers', $cid, ''); out($pub(null) + ['ok' => true]); }
  q('INSERT INTO kseb_logins(customer_id,user_id,pw,updated,updated_by) VALUES(?,?,?,CURRENT_TIMESTAMP,?) ON CONFLICT(customer_id) DO UPDATE SET user_id=excluded.user_id, pw=excluded.pw, updated=excluded.updated, updated_by=excluded.updated_by', [$cid, $uid, $enc, $_SESSION['name'] ?? '']);
  audit('kseb_login_save', 'customers', $cid, 'User ID ' . ($uid === '' ? 'cleared' : 'saved') . ($pw === null ? '' : ($pw === '' ? ', password cleared' : ', password saved')));
  out($pub(row('SELECT * FROM kseb_logins WHERE customer_id=?', [$cid])) + ['ok' => true]);
}

function handle_profile($a) {
  need('customers');
  if (in_array($a, ['kl_get', 'kl_pw', 'kl_save'], true)) kseb_login_handle($a);
  if ($a === 'cost_get' || $a === 'cost_save' || $a === 'cost_delete') handle_cust_cost($a); /* Overview › Plant cost and payments, admin only (api/onboard.php) */
  if ($a === 'kyc_log') { $kc = (int)(body()['customer_id'] ?? 0); if (!row('SELECT 1 FROM customers WHERE id=?', [$kc])) fail('Customer not found', 404); audit('kyc_pdf', 'customers', $kc, 'Jasper Solar KYC Doc downloaded'); out(['ok' => true]); } /* who took a customer's details out as a PDF */
  if ($a === 'page_save') { $pcid = (int)(body()['customer_id'] ?? 0); $po = row('SELECT * FROM customers WHERE id=?', [$pcid]); if (!$po) fail('Customer not found', 404); profile_page_save($pcid, $po); }
  if ($a === 'code_phone') { $in = body(); $po = row('SELECT * FROM customers WHERE id=?', [(int)($in['customer_id'] ?? ($_GET['customer_id'] ?? 0))]); if (!$po) fail('Customer not found', 404); cust_code_pick($po, $in); }
  $cid = (int)($_GET['customer_id'] ?? 0);
  $c = row('SELECT * FROM customers WHERE id=?', [$cid]); if (!$c) fail('Customer not found', 404);
  $fin = can('finance'); $ev = [];
  $add = function ($ts, $kind, $title, $detail = '', $user = '', $extra = []) use (&$ev, $fin) { if (!$ts) return;
    if (!$fin) $detail = trim(preg_replace('/\s*(·\s*)?₹\s?[\d,]+(\.\d+)?/u', '', (string)$detail), " ·"); // no money in the timeline without finance access (e.g. "Tax bill saved · 59 · ₹2,25,000")
    $ev[] = ['seq' => count($ev), 'ts' => $ts, 'kind' => $kind, 'title' => $title, 'detail' => (string)$detail, 'user' => (string)$user] + $extra; };
  $money = fn($v) => $fin ? ' · ₹' . number_format((float)$v) : '';
  $svcR = can('service') && !is_ba(); /* Service desk events (below) only for people who may open it; a Business Associate never */

  // lead origin
  foreach (rows('SELECT * FROM leads WHERE customer_id=?', [$cid]) as $l) {
    $add($l['created'], 'lead', 'Lead added', trim(($l['source'] ?: '') . ($l['meta_campaign'] ? ' · ' . $l['meta_campaign'] : '') . ($l['city'] ? ' · ' . $l['city'] : ''), ' ·'), $l['added_by']);
    foreach (rows("SELECT * FROM audit_log WHERE entity='leads' AND entity_id=? AND action IN ('convert','claim','unclaim','assign') AND COALESCE(auto,0)=0", [$l['id']]) as $a2)
      $add($a2['created'], $a2['action'] === 'convert' ? 'convert' : 'lead', ['convert' => 'Converted to customer', 'claim' => 'Lead claimed', 'unclaim' => 'Lead released', 'assign' => 'Lead reassigned'][$a2['action']], $a2['action'] === 'assign' ? $a2['detail'] : '', $a2['user']);
  }
  $add($c['created'], 'customer', 'Customer created', $c['district'] ?? '', $c['added_by']);
  foreach (rows("SELECT * FROM audit_log WHERE entity='customers' AND entity_id=? AND action IN ('update','plant','download_all','fees_paid','fees_unpaid','fees_demanded','tax_bill','tax_bill_edit','warranty_card','reassign','referrer') AND COALESCE(auto,0)=0 ORDER BY id", [$cid]) as $a2)
    $add($a2['created'], in_array($a2['action'], ['fees_paid', 'fees_unpaid', 'fees_demanded', 'tax_bill', 'tax_bill_edit']) ? 'payment' : ($a2['action'] === 'warranty_card' ? 'file' : ($a2['action'] === 'plant' ? 'project' : 'edit')), ['update' => 'Profile updated', 'plant' => 'Plant details updated', 'download_all' => 'All documents downloaded', 'fees_paid' => 'Fee paid', 'fees_unpaid' => 'Fee marked unpaid', 'fees_demanded' => 'Fee demanded', 'tax_bill' => 'Tax bill saved', 'tax_bill_edit' => 'Issued tax bill changed (admin)', 'warranty_card' => 'Warranty card saved', 'reassign' => 'Owner changed', 'referrer' => 'Referred by'][$a2['action']], $a2['action'] === 'update' ? '' : $a2['detail'], $a2['user']);

  // projects and pipeline
  $S = settings(); $labels = function_exists('pipe_labels') ? pipe_labels() : ($S['project_stages'] ?? []);
  $progress = []; $refs = [];
  $feeOn = []; if (defined('PIPE_FEE')) foreach (PIPE_FEE as $k => $kind) $feeOn[$k] = pipe_fee_on($cid, $k); /* fee paid in Finance = the payment step is paid */
  foreach (rows('SELECT * FROM projects WHERE customer_id=? ORDER BY id', [$cid]) as $p) {
    $add($p['created'], 'project', 'Project created', trim(($p['title'] ?: '') . ($p['kw'] ? " · {$p['kw']} kW" : '') . $money($p['cost']), ' ·'), '', ['link' => '#/projects/' . $p['id']]);
    $steps = rows('SELECT * FROM project_steps WHERE project_id=? ORDER BY id', [$p['id']]);
    foreach ($steps as $s) $add($s['created'], 'stage', $s['stage'], $s['note'], $s['user'], ['link' => '#/projects/' . $p['id']]);
    foreach (rows('SELECT sd.*, f.name fname FROM stage_data sd LEFT JOIN files f ON f.id=sd.file_id WHERE sd.project_id=?', [$p['id']]) as $sd) {
      $lbl = defined('PIPE') ? (array_values(array_filter(PIPE, fn($x) => $x[0] === $sd['stage']))[0][1] ?? $sd['stage']) : $sd['stage'];
      $add($sd['updated'], 'receipt', $lbl . ' — details recorded', trim(($sd['ref'] ? 'Ref ' . $sd['ref'] : '') . ((float)$sd['amount'] ? $money($sd['amount']) : '') . ($sd['date'] ? ' · ' . $sd['date'] : '') . ($sd['fname'] ? ' · receipt ' . $sd['fname'] : ''), ' ·'), $sd['user']);
      $refs[] = ['stage' => $lbl, 'ref' => $sd['ref'], 'date' => $sd['date'], 'amount' => $fin ? (float)$sd['amount'] : null, 'project' => $p['title']];
    }
    foreach (rows('SELECT * FROM payments WHERE project_id=? ORDER BY id', [$p['id']]) as $pay) if ($fin) $add($pay['created'] ?: $pay['date'], 'payment', 'Payment received', '₹' . number_format((float)$pay['amount']) . ($pay['mode'] ? ' · ' . $pay['mode'] : '') . ($pay['note'] ? ' · ' . $pay['note'] : ''));
    foreach (rows('SELECT * FROM services WHERE project_id=? ORDER BY id', [$p['id']]) as $sv) $add($sv['date'] . ' 00:00:00', 'service', $sv['type'] . ' — ' . $sv['status'], trim(($sv['technician'] ? 'by ' . $sv['technician'] : '') . ($sv['notes'] ? ' · ' . $sv['notes'] : ''), ' ·'), $sv['user'], ['local' => 1] + ($svcR && $sv['ticket_id'] ? ['link' => '#/service/' . (int)$sv['ticket_id'] . '/job/' . (int)$sv['id']] : []));
    $idx = array_search($p['stage'], $labels, true);
    $done = []; foreach ($steps as $s) $done[$s['stage']] = $s['created'];
    $progress[] = ['id' => (int)$p['id'], 'title' => $p['title'], 'kw' => $p['kw'], 'stage' => $p['stage'], 'idx' => $idx === false ? -1 : $idx, 'key' => $idx === false ? '' : (PIPE[$idx][0] ?? ''), 'loan' => (string)($p['loan'] ?? ''), 'total' => count($labels),
      'stages' => array_map(fn($lb, $i) => ['label' => $lb, 'step' => defined('PIPE') ? PIPE[$i][2] : 0, 'at' => $done[$lb] ?? null, 'paid' => defined('PIPE') ? ($feeOn[PIPE[$i][0]] ?? '') : ''], $labels, array_keys($labels))];
  }
  foreach (rows('SELECT * FROM quotes WHERE customer_id=? ORDER BY id', [$cid]) as $q) $add($q['created'], 'quote', 'Quotation ' . $q['number'], $q['status'] . $money($q['total']), '', ['link' => '#/quotes/' . $q['id']]);
  foreach (rows('SELECT f.* FROM files f WHERE f.customer_id=? ORDER BY id', [$cid]) as $f) $add($f['created'], 'file', ($f['gen'] ?? '') !== '' ? 'Document generated' : 'Document uploaded', $f['name'] . ($f['item'] ? ' · ' . $f['item'] : ''), $f['user'], ['file' => (int)$f['id']]);
  foreach (rows("SELECT * FROM notes WHERE entity='customers' AND entity_id=? ORDER BY id", [$cid]) as $n) $add($n['created'], 'note', 'Note', $n['text'], $n['user']);
  if (!is_ba()) foreach (rows('SELECT * FROM messages WHERE customer_id=? ORDER BY id', [$cid]) as $m) $add($m['created'], 'wa', 'WhatsApp sent', $m['text'], $m['user']);
  foreach (rows('SELECT d.*, a.name an, b.name bn FROM discussions d LEFT JOIN users a ON a.id=d.created_by LEFT JOIN users b ON b.id=d.closed_by WHERE d.customer_id=?', [$cid]) as $d) {
    $add($d['created'], 'disc', 'Discussion started · ' . disc_type_label($d['type'] ?? ''), $d['topic'], $d['an']);
    if ($d['status'] === 'Closed') $add($d['closed_at'], 'disc', 'Discussion ended', $d['outcome'], $d['bn']);
  }
  foreach (rows('SELECT e.*, u.name un FROM events e LEFT JOIN users u ON u.id=e.user_id WHERE e.customer_id=? OR e.project_id IN (SELECT id FROM projects WHERE customer_id=?)', [$cid, $cid]) as $e)
    $add($e['start'], 'event', ($e['type'] ?: 'Event') . ': ' . $e['title'], $e['status'] . ($e['location'] ? ' · ' . $e['location'] : ''), $e['un'], ['local' => 1]);

  /* Service desk (api/service*.php): tickets logged / resolved / closed, visits not on a project, warranty claims raised / fitted, AMC
     contracts added / renewed, and (finance) service bills and payments. Ticket, contract and bill times are UTC; claim steps and visit dates local. */
  if ($svcR) {
    foreach (rows('SELECT t.*, u.name cn FROM tickets t LEFT JOIN users u ON u.id=t.created_by WHERE t.customer_id=? ORDER BY t.id', [$cid]) as $t) {
      $l = ['link' => '#/service/' . (int)$t['id']]; $tt = $t['no'] . ' · ' . $t['title'];
      $add($t['created'], 'ticket', 'Service ticket logged: ' . $tt, trim($t['priority'] . ($t['category'] !== '' && $t['category'] !== $t['title'] ? ' · ' . $t['category'] : '') . ' · from ' . $t['source'], ' ·'), $t['cn'] ?? ($t['source'] === 'AMC' ? 'System' : ''), $l);
      if ($t['resolved_at']) $add($t['resolved_at'], 'ticket_done', 'Service ticket resolved: ' . $tt, '', '', $l);
      if ($t['closed_at']) $add($t['closed_at'], $t['status'] === 'Cancelled' ? 'ticket' : 'ticket_done', ($t['status'] === 'Cancelled' ? 'Service ticket cancelled: ' : 'Service ticket closed: ') . $tt, '', '', $l); }
    foreach (rows('SELECT * FROM services WHERE ticket_id IS NOT NULL AND customer_id=? AND (project_id IS NULL OR project_id NOT IN (SELECT id FROM projects WHERE customer_id=?)) ORDER BY id', [$cid, $cid]) as $sv)
      if ($sv['date']) $add($sv['date'] . ' 00:00:00', 'service', $sv['type'] . ' — ' . $sv['status'], trim(($sv['technician'] ? 'by ' . $sv['technician'] : '') . ($sv['report_no'] ? ' · ' . $sv['report_no'] : ''), ' ·'), $sv['user'], ['local' => 1, 'link' => '#/service/' . (int)$sv['ticket_id'] . '/job/' . (int)$sv['id']]);
    foreach (rows('SELECT * FROM warranty_claims WHERE customer_id=? ORDER BY id', [$cid]) as $w) {
      $l = ['link' => $w['ticket_id'] ? '#/service/' . (int)$w['ticket_id'] : '#/service/claims']; $what = $w['no'] . ' · ' . $w['item'] . ($w['make'] !== '' ? ' ' . $w['make'] : '');
      $add($w['created'], 'claim', 'Warranty claim raised: ' . $what, trim(($w['serial'] !== '' ? 'Serial ' . $w['serial'] : '') . ($w['fault'] !== '' ? ' · ' . $w['fault'] : ''), ' ·'), '', $l);
      foreach (svc_json_arr($w['log']) as $g) if (($g['status'] ?? '') === 'Fitted' && !empty($g['date']))
        $add(strlen($g['date']) === 16 ? $g['date'] . ':00' : $g['date'], 'claim', 'Warranty replacement fitted: ' . $what, trim(($w['new_serial'] !== '' ? 'New serial ' . $w['new_serial'] : '') . (($g['note'] ?? '') !== '' ? ' · ' . $g['note'] : ''), ' ·'), $g['user'] ?? '', $l + ['local' => 1]); }
    foreach (rows('SELECT a.*, pl.name plan FROM amc_contracts a LEFT JOIN amc_plans pl ON pl.id=a.plan_id WHERE a.customer_id=? ORDER BY a.id', [$cid]) as $k)
      $add($k['created'], 'amc', ($k['renewed_from'] ? 'AMC renewed' : 'AMC contract added') . ($k['plan'] ? ': ' . $k['plan'] : ''), trim($k['start'] . ' to ' . ($k['end'] ?: 'open') . ' · a visit every ' . (int)$k['interval_months'] . ' months' . ((float)$k['price'] ? $money($k['price']) : '') . ($k['status'] !== 'Active' ? ' · ' . $k['status'] : ''), ' ·'), '', ['link' => '#/service/amc']);
    if ($fin) foreach (rows('SELECT * FROM svc_bills WHERE customer_id=? ORDER BY id', [$cid]) as $b) {
      $add($b['created'], 'svc_bill', 'Service bill ' . $b['no'], trim(['amc' => 'AMC', 'service' => 'Service', 'spares' => 'Spares'][$b['kind']] ?? $b['kind']) . $money($b['total']) . ' · ' . $b['status'], '', ['link' => '#/service/bills']);
      foreach (rows('SELECT * FROM svc_payments WHERE bill_id=? ORDER BY id', [(int)$b['id']]) as $y)
        $add($y['created'], 'payment', 'Service payment received', '₹' . number_format((float)$y['amount']) . ' · ' . $y['mode'] . ($y['receipt_no'] ? ' · receipt ' . $y['receipt_no'] : '') . ' · bill ' . $b['no'], $y['user'], ['link' => '#/service/bills']); }
  }

  usort($ev, fn($x, $y) => strcmp($y['ts'], $x['ts']) ?: $y['seq'] <=> $x['seq']); // newest first; same second → later step first
  out(['events' => $ev, 'progress' => $progress, 'pipe' => array_column(PIPE, 0), 'refs' => array_values(array_filter($refs, fn($r) => $r['ref'] || $r['date'] || $r['amount']))]);
}
