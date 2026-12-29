<?php
/* Loan follow-up with the bank (owner, 2026-12-28; made a plain list 2026-12-29: "like feasibility and registration fee, add option to add to loan
   follow up. it reduces complexity"). A customer is on the list only when somebody added them (loans/add: the page's "Add customers", a customer's
   menu) or put the bank's loan letter in their Documents (loans/letter; "when upload this document, start loan followup"). projects.loan_start =
   the day they were added, '' = not on the list. Nothing is listed by the project's stage any more.
   Three ticks, read from what is saved already: Approved (customers.loan_sanctioned_on), First payment and Final payment (the bank payments).
   What it waits for: ok approval, p1 first payment, p2 final payment, done.
   GET loans/list, candidates, member; POST loans/add {customer_ids}, remove {id}, follow {id, note, next}, approved {id, on | clear}, letter. Area: loans.
   loan_alerts(): once a day from 9 in the morning, when nobody called the bank for Settings › Rules loan_days days, or the date given for the next
   call has come (the final payment: only once the installation is done): one bell line per person. To the person picked for "Loan registration" in
   Settings › Projects, else the one carrying out the project, else the customer's owner, when they may edit loans; else to the admins.
   projects.loan_fu = the last call {on, by, note, next, k}. */

const LOAN_WAIT = ['ok' => 'Loan approval', 'p1' => 'First payment', 'p2' => 'Final payment', 'done' => 'Completed'];

/* PDFs in the customer's Documents that may be the bank's letter, newest first: added as "Loan Papers", or named so */
function loan_papers($cid) {
  return rows("SELECT id, name, item, created FROM files WHERE customer_id=? AND COALESCE(gen,'')='' AND LOWER(name) LIKE '%.pdf' AND (item='Loan Papers' OR LOWER(name) LIKE '%sanction%' OR LOWER(name) LIKE '%approval%letter%') ORDER BY id DESC LIMIT 3", [(int)$cid]);
}
/* the list: the ones waiting first (call now, then the longest), the completed ones last */
function loan_rows($where) {
  $after = implode(',', array_map(fn($s) => db()->quote($s), array_slice(pipe_labels(), pipe_idx('Electrical installation') + 1)));
  $pay = fn($what, $x = '') => "(SELECT $what FROM payments WHERE project_id=p.id AND src='bank'$x)"; $td = date('Y-m-d'); $o = []; $days = rule('loan_days');
  $quiet = fn($d) => (int)round((strtotime("$td 12:00") - strtotime("$d 12:00")) / 86400);
  foreach (rows("SELECT p.id, p.title, p.kw, p.stage, p.pending, p.cost, p.loan_fu, p.loan_sent, p.loan_start, p.customer_id, c.name, c.phone, c.district, c.loan_bank, c.loan_branch, c.loan_amount, c.loan_sanctioned_on, c.loan_mgr_name, c.loan_mgr_phone,
      COALESCE((SELECT SUM(amount) FROM payments WHERE project_id=p.id),0) paid, COALESCE(" . $pay('SUM(amount)') . ',0) bank, ' . $pay('MIN(date)') . ' p1_on, ' . $pay('MAX(date)', " AND bank_part='2'") . ' p2_on, ' . $pay('MAX(date)') . " bank_on,
      (SELECT MAX(issued_on) FROM gen_docs WHERE customer_id=p.customer_id AND kind='tax') tax_on, (SELECT MIN(s.created) FROM project_steps s WHERE s.project_id=p.id AND s.stage IN ($after)) done_at
    FROM projects p JOIN customers c ON c.id=p.customer_id WHERE COALESCE(p.loan_start,'')<>'' AND $where") as $p) {
    $cost = (float)$p['cost']; $loan = acc_loan_amt($p['loan_amount']); $bank = (float)$p['bank']; $ok = substr((string)$p['loan_sanctioned_on'], 0, 10);
    $inst = $p['stage'] === 'Project completed' || pipe_step_done($p, 'electrical');
    $k = $cost > 0 && $cost - (float)$p['paid'] <= 1 || (string)$p['p2_on'] !== '' || $loan > 0 && $bank > 0 && $loan - $bank <= 1 ? 'done' : ($bank > 0 ? 'p2' : ($ok !== '' ? 'p1' : 'ok'));
    $since = min($td, ['ok' => $p['loan_start'], 'p1' => $ok, 'p2' => max((string)$p['bank_on'], $p['done_at'] ? date('Y-m-d', strtotime($p['done_at'] . ' UTC')) : '', (string)$p['tax_on']), 'done' => (string)$p['bank_on'] ?: $td][$k]);
    $f = json_decode((string)$p['loan_fu'], true) ?: []; $next = ($f['k'] ?? '') === $k ? (string)($f['next'] ?? '') : ''; $last = max($since, (string)($f['on'] ?? ''));
    $o[] = ['id' => (int)$p['id'], 'customer_id' => (int)$p['customer_id'], 'name' => $p['name'] ?: $p['title'], 'phone' => (string)$p['phone'], 'district' => (string)$p['district'], 'kw' => $p['kw'],
      'bank' => (string)$p['loan_bank'], 'branch' => (string)$p['loan_branch'], 'mgr' => (string)$p['loan_mgr_name'], 'mgr_phone' => (string)$p['loan_mgr_phone'], 'amount' => $loan, 'k' => $k, 'since' => $since, 'days' => $quiet($since),
      'ok_on' => $ok, 'p1_on' => (string)$p['p1_on'], 'p2_on' => (string)$p['p2_on'], 'inst' => $inst ? 1 : 0, 'tax' => (string)$p['tax_on'] !== '' ? 1 : 0,
      'fu' => $f ? ['on' => $f['on'], 'by' => (string)($f['by'] ?? ''), 'note' => (string)($f['note'] ?? '')] : null, 'next' => $next,
      'call' => $k === 'done' || $k === 'p2' && !$inst ? 0 : ($next !== '' ? ($next <= $td ? 1 : 0) : ($days && $quiet($last) >= $days ? 1 : 0)),
      'cost' => $cost, 'due' => round($cost - (float)$p['paid'], 2), 'bank_paid' => $bank, 'sent' => (string)$p['loan_sent']];
  }
  usort($o, fn($a, $b) => [$a['k'] === 'done', $b['call'], $b['days'], $a['name']] <=> [$b['k'] === 'done', $a['call'], $a['days'], $b['name']]); return $o;
}
/* put a customer on the list: their newest project (started when there is none) becomes a loan project. Returns [project id, 1 = was not on it] */
function loan_add($cid, $why) {
  $pid = (int)(row("SELECT id FROM projects WHERE customer_id=? AND COALESCE(loan_start,'')<>'' ORDER BY id DESC LIMIT 1", [$cid])['id'] ?? 0); if ($pid) { q("UPDATE projects SET loan='Yes' WHERE id=?", [$pid]); return [$pid, 0]; }
  $pid = proj_ensure($cid, $why)['id']; q("UPDATE projects SET loan='Yes', loan_start=?, loan_fu='', loan_sent='', updated=CURRENT_TIMESTAMP WHERE id=?", [date('Y-m-d'), $pid]); return [$pid, 1];
}
function loan_row_write($id) {
  need('loans', true); $p = row("SELECT p.id, p.customer_id, c.name FROM projects p JOIN customers c ON c.id=p.customer_id WHERE p.id=? AND COALESCE(p.loan_start,'')<>'' AND " . cust_scope('c'), [(int)$id]);
  if (!$p) fail('This customer is not on the loan list any more', 404); return $p;
}
function loan_day($v, $what) { $v = trim((string)$v); if ($v === '') return ''; $t = DateTime::createFromFormat('!Y-m-d', $v); if (!$t || $t->format('Y-m-d') !== $v) fail("$what: the date is not valid"); return $v; }
function loan_note($p, $text) { q("INSERT INTO notes(entity,entity_id,text,user) VALUES('customers',?,?,?)", [$p['customer_id'], $text, $_SESSION['name'] ?? '']); q("UPDATE notifs SET seen=1 WHERE kind='loan_fu' AND ref_id=? AND seen=0", [$p['id']]); }

function handle_loans($a) {
  $in = body();
  switch ($a) {
    case 'list':
      need('loans'); $m = pay_sees(); $docs = can('files') && can('customers');
      out(['rows' => array_map(function ($r) use ($m, $docs) { $r['papers'] = $docs ? loan_papers($r['customer_id']) : []; unset($r['sent']); if (!$m) unset($r['cost'], $r['due'], $r['bank_paid']); return $r; }, loan_rows(cust_scope('c'))),
        'wait' => LOAN_WAIT, 'days' => rule('loan_days'), 'money' => $m ? 1 : 0, 'docs' => $docs ? 1 : 0]);
    case 'member': /* {customer id: 1 = completed, 0 = still waiting}: for the customer menus */
      need('loans'); $cid = (int)($_GET['customer_id'] ?? 0); $o = []; foreach (loan_rows(cust_scope('c') . ($cid ? ' AND c.id=' . $cid : '')) as $r) $o[$r['customer_id']] = $r['k'] === 'done' ? 1 : 0; out($o ?: new stdClass);
    case 'candidates': /* customers not on the list, newest first */
      need('loans', true); out(rows("SELECT c.id, c.name, c.phone, c.consumer_no, c.district, c.loan_bank FROM customers c WHERE " . cust_scope('c') . " AND c.id NOT IN (SELECT customer_id FROM projects WHERE COALESCE(loan_start,'')<>'' AND customer_id IS NOT NULL) ORDER BY c.created DESC LIMIT 1000"));
    case 'add':
      need('loans', true); $n = 0;
      foreach (array_slice(array_unique(array_map('intval', (array)($in['customer_ids'] ?? []))), 0, 500) as $cid) { $c = row('SELECT c.id, c.name FROM customers c WHERE c.id=? AND ' . cust_scope('c'), [$cid]); if (!$c) continue;
        [$pid, $new] = loan_add($cid, 'Added to the pipeline with the Loan follow-up'); if (!$new) continue; $n++; loan_note(['id' => $pid, 'customer_id' => $cid], 'Added to Loan follow-up'); audit('loan_follow', 'customers', $cid, $c['name'] . ' · added to the list'); }
      out(['ok' => true, 'added' => $n]);
    case 'remove': /* off the list; the loan details and payments stay */
      $p = loan_row_write($in['id'] ?? 0); q("UPDATE projects SET loan_start='', loan_fu='', loan_sent='', updated=CURRENT_TIMESTAMP WHERE id=?", [$p['id']]);
      loan_note($p, 'Removed from Loan follow-up'); audit('loan_follow', 'customers', $p['customer_id'], $p['name'] . ' · removed from the list'); out(['ok' => true]);
    case 'follow':
      $p = loan_row_write($in['id'] ?? 0); $note = mb_substr(trim((string)($in['note'] ?? '')), 0, 300); $next = loan_day($in['next'] ?? '', 'Next call');
      if ($next !== '' && $next < date('Y-m-d')) fail('The next call cannot be in the past');
      $r = loan_rows('p.id=' . (int)$p['id'])[0] ?? null; if (!$r || $r['k'] === 'done') fail('This loan is not waiting for the bank any more. Reload the page.', 409);
      q('UPDATE projects SET loan_fu=? WHERE id=?', [json_encode(['on' => date('Y-m-d'), 'by' => $_SESSION['name'] ?? '', 'note' => $note, 'next' => $next, 'k' => $r['k']], JSON_UNESCAPED_UNICODE), $p['id']]);
      $t = 'Bank called about the ' . mb_strtolower(LOAN_WAIT[$r['k']]) . ($note !== '' ? ": $note" : '') . ($next !== '' ? " · call again on " . date('d M Y', strtotime($next)) : '');
      loan_note($p, $t); audit('loan_follow', 'customers', $p['customer_id'], $p['name'] . " · $t"); out(['ok' => true]);
    case 'letter': /* {customer_id, file_id, fields}: the bank's letter was put in the customer's Documents */
      need('loans', true); $cid = (int)($in['customer_id'] ?? 0); $c = row('SELECT * FROM customers c WHERE c.id=? AND ' . cust_scope('c'), [$cid]); if (!$c) fail('Customer not found', 404);
      $f = row("SELECT name FROM files WHERE id=? AND customer_id=? AND LOWER(name) LIKE '%.pdf'", [(int)($in['file_id'] ?? 0), $cid]); if (!$f) fail('The letter is not in this customer’s Documents', 404);
      $in = is_array($in['fields'] ?? null) ? $in['fields'] : []; $set = []; $kept = [];
      foreach (['jansamarth_id' => 'Jan Samarth ID', 'loan_bank' => 'bank', 'loan_branch' => 'branch', 'loan_amount' => 'loan amount', 'loan_sanctioned_on' => 'approval date'] as $k => $l) {
        $v = mb_substr(trim(is_scalar($in[$k] ?? '') ? (string)($in[$k] ?? '') : ''), 0, 120); if ($v === '') continue;
        if ($k === 'loan_amount' && acc_loan_amt($v) < 10000) continue; if ($k === 'loan_sanctioned_on') { $v = loan_day($v, 'Approval date'); if ($v > date('Y-m-d')) continue; }
        $now = trim((string)$c[$k]); if ($now === '') $set[$k] = $v; elseif ($k === 'loan_amount' ? abs(acc_loan_amt($now) - acc_loan_amt($v)) > 0.5 : mb_strtolower($now) !== mb_strtolower($v)) $kept[] = $l; }
      $p = row('SELECT id, stage, loan FROM projects WHERE customer_id=? ORDER BY id DESC LIMIT 1', [$cid]);
      if ($p && $p['stage'] === 'Project completed' && $p['loan'] !== 'Yes') fail('This customer’s project is completed without a loan, so no loan follow-up was started.', 409);
      if ($set) q('UPDATE customers SET ' . implode(',', array_map(fn($k) => "$k=?", array_keys($set))) . ', updated=CURRENT_TIMESTAMP WHERE id=?', [...array_values($set), $cid]);
      [$pid] = loan_add($cid, 'Added to the pipeline with the bank’s loan letter');
      $r = loan_rows('p.id=' . $pid)[0] ?? null; if ($r && $r['k'] === 'done') $r = null; $t = 'Loan letter added in Documents' . ($r ? ': loan follow-up started, waiting for the ' . mb_strtolower(LOAN_WAIT[$r['k']]) : '');
      loan_note(['id' => $pid, 'customer_id' => $cid], $t); audit('loan_follow', 'customers', $cid, $c['name'] . " · $t");
      out(['ok' => true, 'id' => $pid, 'k' => $r['k'] ?? '', 'wait' => $r ? LOAN_WAIT[$r['k']] : '', 'filled' => count($set), 'kept' => $kept]);
    case 'approved':
      $p = loan_row_write($in['id'] ?? 0);
      if (!empty($in['clear'])) { q("UPDATE customers SET loan_sanctioned_on='', updated=CURRENT_TIMESTAMP WHERE id=?", [$p['customer_id']]); loan_note($p, 'Loan marked as not approved'); audit('loan_follow', 'customers', $p['customer_id'], $p['name'] . ' · not approved'); out(['ok' => true]); }
      $on = loan_day($in['on'] ?? '', 'Approved on'); if ($on === '') fail('Enter the date the bank approved the loan'); if ($on > date('Y-m-d')) fail('The approval date cannot be in the future');
      q('UPDATE customers SET loan_sanctioned_on=?, updated=CURRENT_TIMESTAMP WHERE id=?', [$on, $p['customer_id']]); $t = 'Loan approved by the bank on ' . date('d M Y', strtotime($on));
      loan_note($p, $t); audit('loan_follow', 'customers', $p['customer_id'], $p['name'] . " · $t"); out(['ok' => true]);
  }
  fail('Unknown action', 404);
}

function loan_people($cid) {
  $c = row('SELECT exec_id, owner_id FROM customers WHERE id=?', [(int)$cid]);
  foreach ([stage_map()['loan'] ?? 0, $c['exec_id'] ?? 0, $c['owner_id'] ?? 0] as $id) if (($u = stage_ok_user($id)) && user_can_work($u, 'loans')) return [(int)$u['id']];
  return ref_admins();
}
function loan_alerts() {
  $days = rule('loan_days'); if ((int)date('G') < 9 || !$days) return 0; $td = date('Y-m-d');
  if (!q("INSERT INTO settings(k,v) VALUES('loan_day',?) ON CONFLICT(k) DO UPDATE SET v=excluded.v WHERE v<>excluded.v", [json_encode($td)])->rowCount()) return 0; /* done today */
  $by = []; $old = date('Y-m-d', strtotime("-$days days"));
  foreach (loan_rows('1=1') as $r) {
    if (!$r['call'] || $r['sent'] > $old && !($r['next'] !== '' && $r['sent'] < $r['next'])) continue; /* told less than $days days ago (a call date that came since counts again) */
    q('UPDATE projects SET loan_sent=? WHERE id=?', [$td, $r['id']]); foreach (loan_people($r['customer_id']) as $u) $by[$u][] = $r;
  }
  foreach ($by as $u => $L) {
    q("UPDATE notifs SET seen=1 WHERE kind='loan_fu' AND user_id=? AND seen=0", [$u]); $n = count($L); $w = fn($r) => mb_strtolower(LOAN_WAIT[$r['k']]);
    if ($n === 1) notif_add($u, 'loan_fu', mb_substr("Call the bank about {$L[0]['name']}: waiting for the {$w($L[0])} for {$L[0]['days']} day" . ($L[0]['days'] === 1 ? '' : 's') . '.', 0, 200), ['customer_id' => $L[0]['customer_id'], 'ref_id' => $L[0]['id']]);
    else notif_add($u, 'loan_fu', mb_substr("Call the bank about $n loans: " . implode(', ', array_map(fn($r) => $r['name'] . ' (' . $w($r) . ')', array_slice($L, 0, 3))) . ($n > 3 ? ' and ' . ($n - 3) . ' more' : ''), 0, 200));
  }
  return count($by);
}
