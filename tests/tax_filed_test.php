<?php
// Accounts > Tax bill (api/accounts.php ac_tax, tax_filed, tax_zip): the bills of a period, their GST amounts, the filed mark, the ZIP.
// Usage: php tests/tax_filed_test.php http://localhost:8094 <path to data/crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/txjar_' . $name . '_' . getmypid() . '.txt']; }
function call($who, $m, $a, $body = null, $qs = '') {
  global $base;
  $ch = curl_init("$base/api.php?m=$m&a=$a$qs"); $h = ['X-Solarize: 1'];
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $who['jar'], CURLOPT_COOKIEFILE => $who['jar']]);
  if ($body !== null) { curl_setopt($ch, CURLOPT_POST, true); $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
  curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
  $txt = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  $j = json_decode((string)$txt, true); if (!is_array($j)) $j = ['_text' => $txt];
  $j['_code'] = $code; return $j;
}
echo "Accounts: tax bills and GST filing\n";
$admin = actor('admin'); $s1 = actor('s1'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$db = new PDO('sqlite:' . $argv[2]); $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC); $db->exec('PRAGMA busy_timeout=5000');
call($admin, 'admin', 'user_save', ['name' => 'Sales Tx', 'username' => 'txsales', 'role' => 'sales', 'active' => 1, 'password' => $pw]); call($s1, 'auth', 'login', ['username' => 'txsales', 'password' => $pw]);
$cust = []; foreach (['One', 'Two', 'Three'] as $i => $n) { call($admin, 'customers', 'save', ['name' => "Taxfile $n", 'phone' => '900007710' . $i, 'no_quote' => 1, 'plant_cost' => 100000]);
  $cust[] = (int)($db->query("SELECT id FROM customers WHERE name='Taxfile $n'")->fetch()['id'] ?? 0); }
chk(min($cust) > 0, 'three customers');
$parts = ['total' => 217800, 'share' => 70, 'a' => ['title' => 'Supply', 'hsn' => '85414300', 'gst' => 5], 'b' => ['title' => 'Install', 'hsn' => '995461', 'gst' => 18]];
$bill = fn($c, $no, $on, $data) => call($admin, 'gen', 'save', ['kind' => 'tax', 'customer_id' => $c, 'early' => 1, 'issued_on' => $on, 'number' => $no, 'data' => $data]);
$ok = $bill($cust[0], 'TXF/01', '2025-05-10', ['bill_name' => 'Taxfile One', 'parts' => $parts, 'taxable' => 200000, 'tax' => 17800, 'grand' => 217800])['_code'];
$ok2 = $bill($cust[1], 'TXF/02', '2025-05-31', ['bill_name' => 'Two Traders', 'cust_gstin' => '29ABCDE1234F1Z5', 'interstate' => 1, 'items' => [['desc' => 'Panel', 'hsn' => '85414300', 'qty' => 2, 'rate' => 1000, 'gst' => 5], ['desc' => 'More panels', 'hsn' => '85414300', 'qty' => 1, 'rate' => 500, 'gst' => 5]]])['_code'];
$ok3 = $bill($cust[2], 'TXF/03', '2025-06-01', ['bill_name' => 'Taxfile Three', 'parts' => $parts, 'grand' => 217800])['_code'];
chk($ok === 200 && $ok2 === 200 && $ok3 === 200, 'three final bills');
$L = function ($per) use ($admin) { $o = []; $r = call($admin, 'acc', 'ac_tax', null, "&period=$per"); foreach ($r['rows'] ?? [] as $x) $o[$x['number']] = $x; return [$o, $r]; };
[$may, $raw] = $L('2025-05');
chk(isset($may['TXF/01'], $may['TXF/02']) && !isset($may['TXF/03']), 'a month lists its own bills, with their numbers');
[$fy] = $L('fy-25-26'); chk(isset($fy['TXF/01'], $fy['TXF/03']), 'the financial year lists them all');
$a = $may['TXF/01']; $ln = array_column($a['lines'], null, 'hsn');
chk((float)$ln['85414300']['tv'] === 140000.0 && (float)$ln['85414300']['t'] === 7000.0 && (float)$ln['995461']['tv'] === 60000.0 && (float)$ln['995461']['t'] === 10800.0, 'Part A and Part B amounts as on the bill');
$b = $may['TXF/02'];
chk(count($b['lines']) === 1 && (float)$b['lines'][0]['qty'] === 3.0 && (float)$b['taxable'] === 2500.0 && (float)$b['tax'] === 125.0 && (float)$b['grand'] === 2625.0 && $b['inter'] === 1 && $b['gstin'] !== '', 'item lines add up by HSN and rate; IGST and GSTIN kept');
$gid = (int)$a['id'];
chk(call($s1, 'acc', 'ac_tax', null, '&period=2025-05')['_code'] === 403 && call($s1, 'acc', 'tax_filed', ['id' => $gid, 'filed' => 1])['_code'] === 403, 'sales staff cannot see or mark them');
$r = call($admin, 'acc', 'tax_filed', ['id' => $gid, 'filed' => 1]); [$may] = $L('2025-05');
chk($r['_code'] === 200 && $may['TXF/01']['filed_at'] !== '' && $may['TXF/01']['filed_by'] === 'Boss' && !$may['TXF/01']['changed'] && $may['TXF/02']['filed_at'] === '', 'one bill marked as filed');
$db->exec("UPDATE gen_docs SET filed_at='2025-06-10 05:00:00' WHERE id=$gid"); $bill($cust[0], 'TXF/01', '2025-05-10', ['bill_name' => 'Taxfile One', 'parts' => $parts, 'grand' => 217800]); [$may] = $L('2025-05');
chk($may['TXF/01']['filed_at'] !== '' && $may['TXF/01']['changed'] === 1, 'a bill edited after filing keeps its mark and is flagged');
call($admin, 'acc', 'tax_filed', ['id' => $gid, 'filed' => 0]); [$may, $raw] = $L('2025-05');
chk($may['TXF/01']['filed_at'] === '' && in_array('2025-05-10', $raw['open'], true), 'the mark can be taken back');
chk(call($admin, 'acc', 'tax_filed', ['till' => '2099-01-01'])['_code'] === 400 && call($admin, 'acc', 'tax_filed', ['till' => 'x'])['_code'] === 400, 'a wrong or future date is refused');
$r = call($admin, 'acc', 'tax_filed', ['till' => '2025-05-31']); [$fy] = $L('fy-25-26');
chk($r['n'] === 2 && $fy['TXF/01']['filed_at'] !== '' && $fy['TXF/02']['filed_at'] !== '' && $fy['TXF/03']['filed_at'] === '', 'marked till a date: that day included, later bills not');
chk(call($admin, 'acc', 'tax_zip', null, "&period=2025-05&ids=$gid")['_code'] === 404, 'no PDF kept yet: a clear answer instead of an empty ZIP');
$up = dirname($argv[2]) . '/uploads'; if (!is_dir($up)) mkdir($up, 0775, true); file_put_contents("$up/txtest.pdf", '%PDF-1.4 demo');
$db->exec("INSERT INTO files(customer_id,kind,item,name,path,size,life,gen) VALUES({$cust[0]},'gen','Tax invoice TXF/01','Tax invoice TXF-01.pdf','txtest.pdf',13,0,'tax')");
$z = call($admin, 'acc', 'tax_zip', null, "&period=2025-05&ids=$gid,{$fy['TXF/03']['id']}");
chk($z['_code'] === 200 && strncmp((string)($z['_text'] ?? ''), "PK\x03\x04", 4) === 0 && strpos($z['_text'], 'Tax invoice TXF-01.pdf') !== false, 'the kept PDFs come as one ZIP');
chk(strncmp((string)(call($admin, 'files', 'zip', null, "&customer_id={$cust[0]}")['_text'] ?? ''), "PK\x03\x04", 4) === 0, 'Download all on the Documents page still gives its ZIP');
foreach (['70', '9', '61'] as $i => $n) $bill($cust[$i], $n, '2025-05-1' . $i, ['bill_name' => 'x', 'grand' => 1]);
chk(array_column($L('2025-05')[1]['rows'], 'number') === ['9', '61', '70'], 'listed by bill number, 9 before 61, whatever the bill dates');
// another number for a bill: bills 70, 9 and 61 belong to customers One, Two and Three
$db->exec("UPDATE files SET item='Tax invoice 70' WHERE gen='tax' AND customer_id={$cust[0]}"); [$m] = $L('2025-05'); $id = (int)$m['70']['id'];
chk($m['70']['file_id'] > 0, 'the PDF copy with the present number is used');
chk(call($s1, 'acc', 'tax_number', ['id' => $id, 'number' => '64'])['_code'] === 403, 'staff cannot change a bill number');
$r = call($admin, 'acc', 'tax_number', ['id' => $id, 'number' => ' 61 ']); chk($r['_code'] === 409 && strpos($r['error'], 'Taxfile Three') !== false, 'a number in use is refused, saying whose bill has it');
chk(call($admin, 'acc', 'tax_number', ['id' => $id, 'number' => ' '])['_code'] === 400, 'an empty number is refused');
call($admin, 'acc', 'tax_filed', ['id' => $id, 'filed' => 1]); $db->exec("UPDATE gen_docs SET filed_at='2025-06-10 05:00:00' WHERE id=$id");
$r = call($admin, 'acc', 'tax_number', ['id' => $id, 'number' => ' 64 ']); [$m] = $L('2025-05');
chk($r['_code'] === 200 && $r['number'] === '64' && isset($m['64']) && !isset($m['70']), 'the number is changed');
chk($m['64']['changed'] === 1 && $m['64']['file_id'] === 0, 'a filed bill is flagged, and the PDF with the old number is not handed out');
chk((json_decode((string)$db->query("SELECT data FROM plant WHERE customer_id={$cust[0]}")->fetch()['data'], true)['gst_invoice_no'] ?? '') === '64', 'Plant details has the new number');
// Match old bills: numbers of bills made outside the CRM (customers now: One = 64, Two = 9, Three = 61)
foreach ([['Mr. OLDBILL KUMAR P', '695004'], ['Oldbill Ravi', '695001']] as $i => [$n, $pin]) { call($admin, 'customers', 'save', ['name' => preg_replace('/^Mr\. /', '', $n), 'phone' => '900007720' . $i, 'pincode' => $pin, 'no_quote' => 1]);
  $cust[] = (int)($db->query("SELECT id FROM customers WHERE phone='900007720$i'")->fetch()['id'] ?? 0); }
$mt = fn($b) => call($admin, 'acc', 'tax_match', ['bills' => $b])['rows'] ?? [];
$r = $mt([['number' => 'OLD-1', 'name' => 'Mr. P Oldbill Kumar', 'pin' => '695004'], ['number' => 'OLD-1', 'name' => 'OLDBILL KUMAR P', 'pin' => '690000'], ['number' => '9', 'name' => 'Taxfile One', 'pin' => ''], ['number' => 'x', 'name' => 'Nobody Here', 'pin' => '']]);
chk(($r[0]['cand'][0]['id'] ?? 0) === $cust[3] && $r[0]['cand'][0]['sure'] === 1 && $r[0]['cand'][0]['bill'] === null, 'found by name, without Mr and in any word order');
chk(($r[1]['cand'][0]['id'] ?? 0) === $cust[3] && $r[1]['cand'][0]['sure'] === 0, 'another PIN code: offered, but not sure');
chk($r[2]['used'] === 'Taxfile Two' && $r[2]['cand'][0]['now'] === '64' && isset($r[2]['cand'][0]['bill']['total']), 'says who has the number, and the number and bill of the customer now');
chk($r[3]['cand'] === [], 'an unknown name finds nobody');
chk(call($s1, 'acc', 'tax_match', ['bills' => []])['_code'] === 403 && call($s1, 'acc', 'tax_match_save', ['rows' => [['customer_id' => $cust[0], 'number' => 'Z']]])['_code'] === 403, 'admin only');
chk(call($admin, 'acc', 'tax_match_save', ['rows' => [['customer_id' => $cust[0], 'number' => 'A1'], ['customer_id' => $cust[0], 'number' => 'A2']]])['_code'] === 400, 'two bills for one customer are refused');
$r = call($admin, 'acc', 'tax_match_save', ['rows' => [['customer_id' => $cust[0], 'number' => 'INV-FY25-000014'], ['customer_id' => $cust[3], 'number' => 'INV-FY25-000015'], ['customer_id' => $cust[4], 'number' => '9']]]);
$pn = fn($c) => json_decode((string)($db->query("SELECT data FROM plant WHERE customer_id=$c")->fetch()['data'] ?? ''), true)['gst_invoice_no'] ?? ''; [$m] = $L('2025-05');
chk(array_column($r['rows'], 'ok') === [1, 1, 0] && strpos($r['rows'][2]['error'], 'Taxfile Two') !== false && $pn($cust[4]) === '', 'a number in use is left out, the others are saved');
chk(isset($m['INV-FY25-000014']) && $pn($cust[0]) === 'INV-FY25-000014' && $pn($cust[3]) === 'INV-FY25-000015', 'on the tax bill, or in Plant details when there is none');
chk(call($admin, 'acc', 'tax_match_save', ['rows' => [['customer_id' => $cust[4], 'number' => 'inv-fy25-000015']]])['rows'][0]['ok'] === 0, 'a number kept only in Plant details counts as used');
// Payment complete but no final bill: listed whatever the period, until the bill is final
$W = function () use ($admin) { return array_column(call($admin, 'acc', 'ac_tax', null, '&period=2025-05')['waiting'] ?? [], null, 'customer_id'); };
foreach (['Full', 'Part'] as $i => $n) { call($admin, 'customers', 'save', ['name' => "Taxwait $n", 'phone' => '900007730' . $i, 'no_quote' => 1, 'plant_cost' => 100000]);
  $w = (int)($db->query("SELECT id FROM customers WHERE phone='900007730$i'")->fetch()['id'] ?? 0); $cust[] = $w;
  $db->exec("INSERT INTO projects(customer_id,title,cost) VALUES($w,'Taxwait',100000)"); $p = (int)$db->lastInsertId();
  $db->exec("INSERT INTO payments(project_id,date,amount,mode) VALUES($p,'2026-01-05'," . ($i ? 40000 : 100000) . ",'Cash')"); }
[$wf, $wp] = array_slice($cust, -2); $x = $W();
chk(isset($x[$wf]) && $x[$wf]['number'] === '' && $x[$wf]['draft'] === 0 && !isset($x[$wp]), 'paid in full without a bill: listed; part paid: not');
call($admin, 'gen', 'draft', ['kind' => 'tax', 'customer_id' => $wf, 'issued_on' => '2026-01-06', 'number' => '', 'data' => ['bill_name' => 'x', 'grand' => 1]]);
chk(($W()[$wf]['draft'] ?? 0) === 1, 'a draft bill is shown as a draft');
call($admin, 'acc', 'tax_match_save', ['rows' => [['customer_id' => $wf, 'number' => 'OUTSIDE-7']]]);
chk(($W()[$wf]['number'] ?? '') === 'OUTSIDE-7', 'a bill made outside the CRM is shown with its number');
$r = $bill($wf, 'TXW/01', '2025-05-20', ['bill_name' => 'Taxwait Full', 'grand' => 100000]); [$m] = $L('2025-05');
chk($r['_code'] === 200 && isset($m['TXW/01']) && !isset($W()[$wf]), 'once final it moves to the bills of its month');
foreach ($cust as $c) call($admin, 'customers', 'delete', ['id' => $c, 'confirm' => 1]);
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
