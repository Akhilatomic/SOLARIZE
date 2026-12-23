<?php
// Project steps are a guide, not a lock: a step can be left for later and done afterwards.
// Usage: php tests/pipe_flex_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$dbPath = $argv[2] ?? '';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/pfjar_' . $name . '_' . getmypid() . '.txt']; }
function call($who, $m, $a, $body = null, $qs = '', $multi = false) {
  global $base;
  $ch = curl_init("$base/api.php?m=$m&a=$a$qs");
  $h = ['X-Solarize: 1'];
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $who['jar'], CURLOPT_COOKIEFILE => $who['jar']]);
  if ($body !== null) { curl_setopt($ch, CURLOPT_POST, true);
    if ($multi) curl_setopt($ch, CURLOPT_POSTFIELDS, $body); else { $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); } }
  curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
  $txt = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  $j = json_decode((string)$txt, true); if (!is_array($j)) $j = ['_text' => $txt];
  $j['_code'] = $code; return $j;
}

echo "Pipeline: steps can be left for later\n";
if ($dbPath === '' || !is_file($dbPath)) { echo "  FAIL needs the sqlite path\n"; exit(1); }
$admin = actor('admin'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$db = new PDO('sqlite:' . $dbPath); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec('PRAGMA busy_timeout=5000');

$B = call($admin, 'pipeline', 'board'); $keys = array_column($B['stages'] ?? [], 0);
chk(array_search('reg_pay', $keys, true) === array_search('feas_pay', $keys, true) + 1 && array_search('pmsg', $keys, true) === array_search('reg_pay', $keys, true) + 1, 'the registration fee payment comes right after the feasibility payment');

$mk = function ($name, $loan = '') use ($admin) {
  $cid = (int)(call($admin, 'customers', 'save', ['name' => $name, 'phone' => '9' . random_int(100000000, 999999999)])['id'] ?? 0);
  return (int)(call($admin, 'pipeline', 'start', ['customer_id' => $cid, 'kw' => 3, 'loan' => $loan])['id'] ?? 0);
};
$proj = fn($pid) => $db->query('SELECT stage, pending FROM projects WHERE id=' . (int)$pid)->fetch();
$pend = fn($pid) => json_decode($proj($pid)['pending'] ?: '[]', true);
$move = fn($pid, $to, $x = []) => call($admin, 'pipeline', 'move', ['id' => $pid, 'stage' => $to] + $x);
$pdf = sys_get_temp_dir() . '/pf_receipt_' . getmypid() . '.pdf';
file_put_contents($pdf, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n");
$receipt = fn($pid, $key) => call($admin, 'pipeline', 'receipt', ['project_id' => $pid, 'stage' => $key, 'amount' => '1000', 'date' => date('Y-m-d'), 'ref' => 'T1', 'file' => new CURLFile($pdf, 'application/pdf', 'receipt.pdf')], '', true);

/* one step at a time: nothing is left behind */
$p = $mk('Flex One Test');
$m = $move($p, 'KSEB feasibility check');
chk($m['_code'] === 200 && $m['left'] === [] && $pend($p) === [], 'moving to the next step leaves nothing behind');
$move($p, 'Loan registration'); $move($p, 'KSEB feasibility payment');

/* a payment step without its receipt no longer blocks: it is left for later */
$m = $move($p, 'KSEB registration fee payment');
chk($m['_code'] === 200 && $m['left'] === ['KSEB feasibility payment'] && $pend($p) === ['feas_pay'], 'moving past a payment step without a receipt is allowed and keeps it as still to do');
$m = $move($p, 'Material delivery');
chk($m['_code'] === 200 && $pend($p) === ['feas_pay', 'reg_pay', 'pmsg'] && $proj($p)['stage'] === 'Material delivery', 'jumping ahead keeps every step jumped over as still to do');
chk(call($admin, 'pipeline', 'step_done', ['id' => $p, 'key' => 'reg_pay'])['_code'] === 409, 'a payment step is not marked done without its receipt');
$d = call($admin, 'pipeline', 'step_done', ['id' => $p, 'key' => 'pmsg']);
chk($d['_code'] === 200 && $pend($p) === ['feas_pay', 'reg_pay'], 'a step left for later can be marked done');
chk((int)$db->query("SELECT COUNT(*) FROM project_steps WHERE project_id=$p AND stage='PMSG portal registration'")->fetchColumn() === 1, 'and the history records when');
$u = $receipt($p, 'reg_pay');
chk($u['_code'] === 200 && $pend($p) === ['feas_pay'], 'uploading the receipt marks a payment step done');
$bp = array_values(array_filter($B = call($admin, 'pipeline', 'board')['projects'] ?? [], fn($x) => (int)$x['id'] === $p))[0] ?? null;
chk($bp && $bp['pending'] === ['feas_pay'] && $bp['receipts']['reg_pay'] === true, 'the pipeline list carries what is still to do');

/* skip the step being worked on */
$m = $move($p, 'Structure installation', ['skip' => 1]);
chk($m['left'] === ['Material delivery'] && $pend($p) === ['feas_pay', 'delivery'], '"Skip for now" keeps the current step as still to do');
/* moving back: steps from there on are simply not reached yet */
$move($p, 'KSEB registration fee payment');
chk($pend($p) === ['feas_pay'] && $proj($p)['stage'] === 'KSEB registration fee payment', 'moving back forgets the later steps that were left');
/* a receipt uploaded early: the step is not left for later when passed */
$p2 = $mk('Flex Two Test', 'No');
$receipt($p2, 'feas_pay'); $receipt($p2, 'reg_pay');
$m = $move($p2, 'Material delivery');
chk($pend($p2) === ['feasibility', 'pmsg'], 'a paid step and Loan registration (no loan) are not left for later');
/* completing with steps open is allowed; they stay listed */
$m = $move($p2, 'Project completed');
chk($m['_code'] === 200 && $proj($p2)['stage'] === 'Project completed' && in_array('pmsg', $pend($p2), true), 'a project can be completed with steps still to do');
chk($move($p2, 'No such stage')['_code'] === 400, 'an unknown stage is refused');
chk(call($admin, 'pipeline', 'step_done', ['id' => $p2, 'key' => 'nope'])['_code'] === 400, 'an unknown step is refused');

/* feasibility days left: shown while the feasibility is paid and the registration fee is not */
$p3 = $mk('Flex Three Test'); $c3 = (int)$db->query("SELECT customer_id FROM projects WHERE id=$p3")->fetchColumn();
chk(!isset(call($admin, 'fees', 'feas_left')[$c3]), 'no feasibility clock before the feasibility is paid');
$dem = fn() => ((array)(call($admin, 'fees', 'feas_left')['dem'] ?? []))[$c3] ?? null;
$setd = function ($kind) use ($admin, $c3, $db) { call($admin, 'fees', 'add', ['kind' => $kind, 'customer_ids' => [$c3]]);
  call($admin, 'fees', 'set', ['id' => (int)$db->query("SELECT id FROM fees WHERE customer_id=$c3 AND kind='$kind'")->fetchColumn(), 'demanded' => 1, 'demanded_on' => date('Y-m-d')]); };
chk($dem() === null, 'nothing demanded yet');
$setd('feasibility'); $d = $dem();
chk($d && $d['k'] === 'AF' && $d['on'] === date('Y-m-d') && !isset(call($admin, 'fees', 'feas_left')[$c3]), 'feasibility demanded → AF demanded, no clock yet');
$receipt($p3, 'feas_pay');
chk($dem() === null, 'AF paid: no longer demanded');
$setd('registration'); chk(($dem()['k'] ?? '') === 'RF' && isset(call($admin, 'fees', 'feas_left')[$c3]['days_left']), 'registration fee demanded → RF demanded, the clock still runs');
$fl = call($admin, 'fees', 'feas_left')[$c3] ?? null;
chk($fl && (int)$fl['days_left'] === 30 && $fl['expires'] === date('Y-m-d', strtotime('+30 days')) && !isset($fl['amount']), 'feasibility paid today → 30 days left, dates only');
$db->exec("UPDATE fees SET paid_on='" . date('Y-m-d', strtotime('-33 days')) . "' WHERE customer_id=$c3 AND kind='feasibility'");
chk((int)(call($admin, 'fees', 'feas_left')[$c3]['days_left'] ?? 0) === -3, 'past the 30 days it counts the days since it expired');
$receipt($p3, 'reg_pay'); chk($dem() === null, 'RF paid: no longer demanded');
$fl = call($admin, 'fees', 'feas_left')[$c3] ?? null;
chk($fl && (int)($fl['rf'] ?? 0) === 1 && $fl['rf_on'] === date('Y-m-d') && !isset($fl['days_left']), 'once the registration fee is paid it says RF paid instead of the days left');
chk(call(actor('nobody'), 'fees', 'feas_left')['_code'] === 401, 'feasibility days left needs sign-in');

/* the project page lists the KSEB papers kept for the customer */
$kp = call($admin, 'files', 'keep', ['file' => new CURLFile($pdf, 'application/pdf', 'Cover Page - Flex.pdf'), 'title' => 'KSEB · Cover Page'], "&customer_id=$c3&gen=kseb:cov", true);
$pg = call($admin, 'projects', 'get', null, '&id=' . $p3);
chk(($kp['life'] ?? 0) === 200 && (int)($pg['kseb_days'] ?? 0) === 200 && count($pg['kseb_papers'] ?? []) === 1 && $pg['kseb_papers'][0]['gen'] === 'kseb:cov' && (int)$pg['kseb_papers'][0]['life'] === 200, 'the project carries the KSEB papers made for its customer, kept 200 days');
chk(count(call($admin, 'projects', 'get', null, '&id=' . $p2)['kseb_papers'] ?? [1]) === 0, 'another customer\'s project does not list them');

/* profile page 3 takes the fields the papers were missing (sanction number, Electrical Inspectorate approval) */
$sv = call($admin, 'profile', 'page_save', ['customer_id' => $c3, 'page' => 'reg', 'data' => ['sanction_no' => 'KS/FEAS/123', 'ei_approval_no' => 'EI/TVM/77', 'ei_approval_date' => '2026-11-02']]);
$pl = json_decode((string)$db->query("SELECT data FROM plant WHERE customer_id=$c3")->fetchColumn(), true) ?: [];
chk($sv['_code'] === 200 && ($pl['sanction_no'] ?? '') === 'KS/FEAS/123' && ($pl['ei_approval_no'] ?? '') === 'EI/TVM/77' && ($pl['ei_approval_date'] ?? '') === '2026-11-02', 'the sanction number and the Electrical Inspectorate approval are saved with the plant details');
chk(call($admin, 'profile', 'page_save', ['customer_id' => $c3, 'page' => 'kseb', 'data' => ['sanction_no' => 'x']])['_code'] === 400, 'they belong to page 3 only');

/* the first payment puts a customer on the pipeline: pipeline/ensure starts the project when there is none */
$c5 = (int)(call($admin, 'customers', 'save', ['name' => 'Flex Five Test', 'phone' => '9' . random_int(100000000, 999999999)])['id'] ?? 0);
chk((int)$db->query("SELECT COUNT(*) FROM projects WHERE customer_id=$c5")->fetchColumn() === 0, 'a new customer has no project yet');
$e1 = call($admin, 'pipeline', 'ensure', ['customer_id' => $c5, 'cost' => 210000]);
$pr5 = $db->query("SELECT id, stage, cost FROM projects WHERE customer_id=$c5")->fetchAll();
chk($e1['_code'] === 200 && (int)$e1['created'] === 1 && count($pr5) === 1 && $pr5[0]['stage'] === 'Customer' && (float)$pr5[0]['cost'] == 210000.0 && (int)$pr5[0]['id'] === (int)$e1['id'], 'ensure starts the project at Customer with the plant cost');
$e2 = call($admin, 'pipeline', 'ensure', ['customer_id' => $c5]);
chk((int)$e2['created'] === 0 && (int)$e2['id'] === (int)$e1['id'] && (int)$db->query("SELECT COUNT(*) FROM projects WHERE customer_id=$c5")->fetchColumn() === 1, 'asking again gives the same project, no second one');
chk(in_array($e1['id'], array_map(fn($x) => (int)$x['id'], call($admin, 'pipeline', 'board')['projects'] ?? []), true), 'the customer is on the Project pipeline');
$pay = call($admin, 'payments', 'save', ['project_id' => $e1['id'], 'amount' => 50000, 'date' => date('Y-m-d'), 'mode' => 'Cash']);
chk($pay['_code'] === 200 && !empty($pay['id']), 'and the payment is recorded against it');
chk(call($admin, 'pipeline', 'ensure', ['customer_id' => 999999])['_code'] === 404 && call(actor('nobody2'), 'pipeline', 'ensure', ['customer_id' => $c5])['_code'] === 401, 'ensure: unknown customer 404, signed out 401');

/* Download all (ZIP) on the KSEB documents tab: the papers kept for the customer */
$z = call($admin, 'files', 'zip', null, "&customer_id=$c3&set=kseb&project_id=$p3");
chk($z['_code'] === 200 && substr((string)($z['_text'] ?? ''), 0, 2) === 'PK' && strpos($z['_text'], 'Cover Page - Flex.pdf') !== false && strpos($z['_text'], 'receipt') === false, 'the ZIP holds the kept KSEB paper under its own file name, not the fee receipts');
chk(call($admin, 'files', 'zip', null, "&customer_id=$c5&set=kseb&project_id=" . (int)$e1['id'])['_code'] === 404, 'nothing saved yet → 404');

/* saving a paper made in the CRM marks its line on the project's KSEB submission checklist as Ready */
$p6 = $mk('Flex Six Test'); $c6 = (int)$db->query("SELECT customer_id FROM projects WHERE id=$p6")->fetchColumn();
$keep = fn($gen, $name) => call($admin, 'files', 'keep', ['file' => new CURLFile($pdf, 'application/pdf', $name), 'title' => 'KSEB · ' . $name], "&customer_id=$c6&gen=$gen", true);
$chkOf = function ($item) use ($db, $p6) { $r = $db->query("SELECT status, date, notes FROM checklist WHERE project_id=$p6 AND kind='kseb' AND item=" . $db->quote($item))->fetch(); return $r ?: ['status' => 'Pending', 'date' => '', 'notes' => '']; };
$k1 = $keep('kseb:wcr', 'Work Completion Report.pdf');
$w = $chkOf('Work completion report');
chk($w['status'] === 'Ready' && $w['date'] === date('Y-m-d') && $w['notes'] === 'Made in the CRM', 'a saved Work completion report marks its checklist line Ready, dated today');
$keep('kseb:an2', 'Annexure 2.pdf'); $keep('kseb:almm', 'ALMM Declaration.pdf'); $keep('kseb:cov', 'Cover Page.pdf');
chk($chkOf('Annexure II')['status'] === 'Ready' && $chkOf('Vendor declaration associated with the implementation of ALMM order')['status'] === 'Ready', 'Annexure II and the ALMM declaration lines too');
chk((int)$db->query("SELECT COUNT(*) FROM checklist WHERE project_id=$p6 AND kind='kseb'")->fetchColumn() === 3, 'a paper with no line on the checklist (cover page) marks nothing');
$pg6 = call($admin, 'projects', 'get', null, '&id=' . $p6);
chk((array_values(array_filter($pg6['checklist_kseb'], fn($i) => $i['item'] === 'Work completion report'))[0]['status'] ?? '') === 'Ready', 'the project page shows it');
/* the office's own answers are never overwritten */
call($admin, 'checklist', 'save', ['project_id' => $p6, 'kind' => 'kseb', 'item' => 'Annexure II', 'status' => 'Submitted', 'date' => '2026-11-01', 'notes' => 'handed in']);
$keep('kseb:an2', 'Annexure 2.pdf');
$a2 = $chkOf('Annexure II'); chk($a2['status'] === 'Submitted' && $a2['date'] === '2026-11-01' && $a2['notes'] === 'handed in', 'saving the paper again leaves a Submitted line as it is');
chk(call($admin, 'checklist', 'save', ['project_id' => $p6, 'kind' => 'kseb', 'item' => 'Solar agreement', 'status' => 'Ready', 'date' => '', 'notes' => ''])['_code'] === 200 && $chkOf('Solar agreement')['status'] === 'Ready', 'Ready can also be chosen by hand');
/* deleting the saved copy: a line that is still Ready goes back to Pending; a Submitted one stays */
call($admin, 'files', 'delete', ['id' => $k1['id']]);
$w = $chkOf('Work completion report'); chk($w['status'] === 'Pending' && $w['notes'] === '', 'deleting the saved copy puts a Ready line back to Pending');
$an2id = (int)$db->query("SELECT id FROM files WHERE customer_id=$c6 AND gen='kseb:an2'")->fetchColumn(); call($admin, 'files', 'delete', ['id' => $an2id]);
chk($chkOf('Annexure II')['status'] === 'Submitted', 'but a Submitted line stays Submitted');

/* customer profile › KSEB login: User ID + password kept with the customer, the password encrypted and never sent unasked */
$kg = fn($who = null) => call($who ?? $admin, 'profile', 'kl_get', null, "&customer_id=$c3");
chk($kg()['_code'] === 200 && $kg()['user_id'] === '' && $kg()['has_pw'] === false, 'no KSEB login saved yet');
$ks = call($admin, 'profile', 'kl_save', ['customer_id' => $c3, 'user_id' => ' testuser123 ', 'password' => 'Secret#Pw-1']);
chk($ks['_code'] === 200 && $ks['user_id'] === 'testuser123' && $ks['has_pw'] === true && !isset($ks['password']) && !isset($ks['pw']), 'saving gives back the User ID, not the password');
$rawPw = (string)$db->query("SELECT pw FROM kseb_logins WHERE customer_id=$c3")->fetchColumn();
chk($rawPw !== '' && strpos($rawPw, 'Secret#Pw-1') === false, 'the password is encrypted in the database');
chk(strpos(json_encode(call($admin, 'customers', 'get', null, '&id=' . $c3)), 'Secret#Pw-1') === false && strpos(json_encode($kg()), 'Secret#Pw-1') === false, 'neither the customer record nor kl_get carries the password');
chk(call($admin, 'profile', 'kl_pw', ['customer_id' => $c3])['password'] === 'Secret#Pw-1', 'Show / Copy fetches it');
chk((int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action='kseb_login_view' AND entity_id=$c3")->fetchColumn() === 1 && (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE detail LIKE '%Secret#Pw-1%'")->fetchColumn() === 0, 'each look is logged, and the log never holds the password');
call($admin, 'profile', 'kl_save', ['customer_id' => $c3, 'user_id' => 'newuser']);
chk($kg()['user_id'] === 'newuser' && call($admin, 'profile', 'kl_pw', ['customer_id' => $c3])['password'] === 'Secret#Pw-1', 'changing only the User ID keeps the saved password');
chk(call(actor('nobody3'), 'profile', 'kl_get', null, "&customer_id=$c3")['_code'] === 401 && call(actor('nobody3'), 'profile', 'kl_pw', ['customer_id' => $c3])['_code'] === 401, 'signed out: nothing');
chk(call($admin, 'profile', 'kl_get', null, '&customer_id=999999')['_code'] === 404, 'unknown customer 404');
$kx = call($admin, 'profile', 'kl_save', ['customer_id' => $c3, 'user_id' => '', 'password' => '']);
chk($kx['has_pw'] === false && (int)$db->query("SELECT COUNT(*) FROM kseb_logins WHERE customer_id=$c3")->fetchColumn() === 0, 'clearing both removes the saved login');
@unlink($pdf);

echo "  $pass ok, $fail FAIL\n";
exit($fail ? 1 : 0);
