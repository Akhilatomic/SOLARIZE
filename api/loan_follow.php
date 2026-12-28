<?php
/* Loan follow-up with the bank (owner, 2026-12-28 "Yes, build it"): every loan project that waits for the bank now, and for what.
   Nothing new has to be typed: it reads the project's stage, "Sanctioned on" and "Loan amount" of Bank & loan, and the bank payments.
   - ok: Loan approval. The project came to "Loan registration" and there is no approval date.
   - p1: First payment. Approved, and no payment from the bank yet.
   - p2: Final payment. The first one came and the installation is done; the bank asks for the final tax bill, so a missing one is shown.
   Not listed: not yet at the bank, installation not done after the first payment, the bank paid all (or the final part), the project fully paid.
   The loan letter is the one staff put in the customer's Documents (owner, 2026-12-28 "we upload it in the documents", "when upload this
   document, start loan followup"): adding it there reads it (app31.js) and posts loans/letter, which fills the empty loan details, marks the
   project as a loan project and puts it on this list.
   GET loans/list; POST loans/follow {id, note, next}, loans/approved {id, on}. Area: loans (User access).
   loan_alerts(): once a day from 9 in the morning, when nobody called the bank for Settings › Rules loan_days days, or the date given for the next
   call has come: one bell line per person. To the person picked for "Loan registration" in Settings › Projects, else the one carrying out the
   project, else the customer's owner, when they may edit loans; else to the admins. projects.loan_fu = the last call {on, by, note, next, k}. */

const LOAN_WAIT = ['ok' => 'Loan approval', 'p1' => 'First payment', 'p2' => 'Final payment'];

/* PDFs in the customer's Documents that may be the bank's letter, newest first: added as "Loan Papers", or named so */
function loan_papers($cid) {
  return rows("SELECT id, name, item, created FROM files WHERE customer_id=? AND COALESCE(gen,'')='' AND LOWER(name) LIKE '%.pdf' AND (item='Loan Papers' OR LOWER(name) LIKE '%sanction%' OR LOWER(name) LIKE '%approval%letter%') ORDER BY id DESC LIMIT 3", [(int)$cid]);
}
/* [rows, later]: later = loan projects that do not wait for the bank now */
function loan_rows($where) {
  $lab = pipe_labels(); $from = fn($i) => implode(',', array_map(fn($s) => db()->quote($s), array_slice($lab, $i)));
  $reach = fn($i) => "(SELECT MIN(s.created) FROM project_steps s WHERE s.project_id=p.id AND s.stage IN (" . $from($i) . '))';
  $day = fn($utc) => $utc ? date('Y-m-d', strtotime($utc . ' UTC')) : ''; $td = date('Y-m-d'); $o = []; $later = 0; $days = rule('loan_days');
  foreach (rows("SELECT p.id, p.title, p.kw, p.stage, p.pending, p.cost, p.created, p.loan_fu, p.loan_sent, COALESCE(p.loan_start,'') loan_start, p.customer_id, c.name, c.phone, c.district, c.loan_bank, c.loan_branch, c.loan_amount, c.loan_sanctioned_on, c.loan_mgr_name, c.loan_mgr_phone,
      COALESCE((SELECT SUM(amount) FROM payments WHERE project_id=p.id),0) paid, COALESCE((SELECT SUM(amount) FROM payments WHERE project_id=p.id AND src='bank'),0) bank,
      (SELECT MAX(date) FROM payments WHERE project_id=p.id AND src='bank') bank_on, (SELECT COUNT(*) FROM payments WHERE project_id=p.id AND src='bank' AND bank_part='2') part2,
      (SELECT MAX(issued_on) FROM gen_docs WHERE customer_id=p.customer_id AND kind='tax') tax_on, " . $reach(pipe_idx('Loan registration')) . ' loan_at, ' . $reach(pipe_idx('Electrical installation') + 1) . " done_at
    FROM projects p JOIN customers c ON c.id=p.customer_id WHERE p.loan='Yes' AND $where") as $p) {
    $cost = (float)$p['cost']; $loan = acc_loan_amt($p['loan_amount']); $bank = (float)$p['bank']; $ok = substr((string)$p['loan_sanctioned_on'], 0, 10);
    if ($cost > 0 && $cost - (float)$p['paid'] <= 1 || (int)$p['part2'] || $loan > 0 && $bank > 0 && $loan - $bank <= 1) continue; /* the bank is done */
    if ($bank <= 0) {
      if ($ok !== '') { $k = 'p1'; $since = $ok; }
      elseif ($p['loan_start'] !== '' || pipe_idx($p['stage']) >= pipe_idx('Loan registration')) { $k = 'ok'; $since = min(array_filter([$p['loan_start'], $day($p['loan_at'])]) ?: [$day($p['created'])]); }
      else { $later++; continue; }
    } else {
      if ($p['stage'] !== 'Project completed' && !pipe_step_done($p, 'electrical')) { $later++; continue; }
      $k = 'p2'; $since = max((string)$p['bank_on'], $day($p['done_at']), (string)$p['tax_on']);
    }
    $since = min($since, $td); $f = json_decode((string)$p['loan_fu'], true) ?: []; $next = ($f['k'] ?? '') === $k ? (string)($f['next'] ?? '') : '';
    $quiet = fn($d) => (int)round((strtotime("$td 12:00") - strtotime("$d 12:00")) / 86400); $last = max($since, (string)($f['on'] ?? ''));
    $o[] = ['id' => (int)$p['id'], 'customer_id' => (int)$p['customer_id'], 'name' => $p['name'] ?: $p['title'], 'phone' => (string)$p['phone'], 'district' => (string)$p['district'], 'kw' => $p['kw'], 'stage' => $p['stage'],
      'bank' => (string)$p['loan_bank'], 'branch' => (string)$p['loan_branch'], 'mgr' => (string)$p['loan_mgr_name'], 'mgr_phone' => (string)$p['loan_mgr_phone'], 'k' => $k, 'since' => $since, 'days' => $quiet($since),
      'tax' => $k === 'p2' ? ((string)$p['tax_on'] !== '' ? 1 : 0) : null, 'fu' => $f ? ['on' => $f['on'], 'by' => (string)($f['by'] ?? ''), 'note' => (string)($f['note'] ?? '')] : null, 'next' => $next,
      'call' => $next !== '' ? ($next <= $td ? 1 : 0) : ($days && $quiet($last) >= $days ? 1 : 0), 'cost' => $cost, 'due' => round($cost - (float)$p['paid'], 2), 'come' => $loan > 0 ? round($loan - $bank, 2) : null, 'last' => $last, 'sent' => (string)$p['loan_sent']];
  }
  usort($o, fn($a, $b) => [$b['call'], $b['days']] <=> [$a['call'], $a['days']]); return [$o, $later];
}
function loan_row_write($id) {
  need('loans', true); $p = row("SELECT p.id, p.customer_id, c.name FROM projects p JOIN customers c ON c.id=p.customer_id WHERE p.id=? AND p.loan='Yes' AND " . cust_scope('c'), [(int)$id]);
  if (!$p) fail('Loan project not found', 404); return $p;
}
function loan_day($v, $what) { $v = trim((string)$v); if ($v === '') return ''; $t = DateTime::createFromFormat('!Y-m-d', $v); if (!$t || $t->format('Y-m-d') !== $v) fail("$what: the date is not valid"); return $v; }
function loan_note($p, $text) { q("INSERT INTO notes(entity,entity_id,text,user) VALUES('customers',?,?,?)", [$p['customer_id'], $text, $_SESSION['name'] ?? '']); q("UPDATE notifs SET seen=1 WHERE kind='loan_fu' AND ref_id=? AND seen=0", [$p['id']]); }

function handle_loans($a) {
  $in = body();
  switch ($a) {
    case 'list':
      need('loans'); [$L, $later] = loan_rows(cust_scope('c')); $m = pay_sees(); $docs = can('files') && can('customers');
      out(['rows' => array_map(function ($r) use ($m, $docs) { $r['papers'] = $docs ? loan_papers($r['customer_id']) : []; unset($r['last'], $r['sent']); if (!$m) unset($r['cost'], $r['due'], $r['come']); return $r; }, $L), 'later' => $later, 'wait' => LOAN_WAIT, 'days' => rule('loan_days'), 'money' => $m ? 1 : 0, 'docs' => $docs ? 1 : 0]);
    case 'follow':
      $p = loan_row_write($in['id'] ?? 0); $note = mb_substr(trim((string)($in['note'] ?? '')), 0, 300); $next = loan_day($in['next'] ?? '', 'Next call');
      if ($next !== '' && $next < date('Y-m-d')) fail('The next call cannot be in the past');
      $r = array_values(array_filter(loan_rows('p.id=' . (int)$p['id'])[0]))[0] ?? null; if (!$r) fail('This loan is not waiting for the bank any more. Reload the page.', 409);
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
      $pid = $p ? (int)$p['id'] : proj_ensure($cid, 'Added to the pipeline with the bank’s loan letter')['id'];
      q("UPDATE projects SET loan='Yes', loan_start=CASE WHEN COALESCE(loan_start,'')='' THEN ? ELSE loan_start END, updated=CURRENT_TIMESTAMP WHERE id=?", [date('Y-m-d'), $pid]);
      $r = loan_rows('p.id=' . $pid)[0][0] ?? null; $t = 'Loan letter added in Documents' . ($r ? ': loan follow-up started, waiting for the ' . mb_strtolower(LOAN_WAIT[$r['k']]) : '');
      loan_note(['id' => $pid, 'customer_id' => $cid], $t); audit('loan_follow', 'customers', $cid, $c['name'] . " · $t");
      out(['ok' => true, 'id' => $pid, 'k' => $r['k'] ?? '', 'wait' => $r ? LOAN_WAIT[$r['k']] : '', 'filled' => count($set), 'kept' => $kept]);
    case 'approved':
      $p = loan_row_write($in['id'] ?? 0); $on = loan_day($in['on'] ?? '', 'Approved on'); if ($on === '') fail('Enter the date the bank approved the loan'); if ($on > date('Y-m-d')) fail('The approval date cannot be in the future');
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
  foreach (loan_rows('1=1')[0] as $r) {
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
