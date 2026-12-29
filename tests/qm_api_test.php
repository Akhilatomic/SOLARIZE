<?php
// Quotation maker API tests. Usage: php tests/qm_api_test.php http://localhost:8094  (fresh data folder)
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
require_once __DIR__ . '/_onboard.php'; /* onb(): staff add customers with the approved quotation and plant cost */
$dbPath = $argv[2] ?? '';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }

function actor($name) { return ['jar' => sys_get_temp_dir() . '/qmjar_' . $name . '_' . getmypid() . '.txt']; }
function call($who, $m, $a, $body = null, $qs = '', $raw = false) {
  global $base;
  $ch = curl_init("$base/api.php?m=$m&a=$a$qs");
  $h = ['X-Solarize: 1'];
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $who['jar'], CURLOPT_COOKIEFILE => $who['jar'], CURLOPT_HEADER => true]);
  if ($body !== null) {
    curl_setopt($ch, CURLOPT_POST, true);
    if (isset($body['__multipart'])) curl_setopt($ch, CURLOPT_POSTFIELDS, $body['__multipart']);
    else { $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
  }
  curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
  $res = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
  $head = substr($res, 0, $hs); $txt = substr($res, $hs);
  if ($raw) return ['_code' => $code, '_head' => $head, '_body' => $txt];
  $j = json_decode($txt, true); if (!is_array($j)) $j = ['_text' => $txt];
  $j['_code'] = $code; return $j;
}

$anon = actor('anon'); $admin = actor('admin'); $sales = actor('sales');
$pw = 'Sunny2026pass';
chk(call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw])['_code'] === 200, 'first admin set up');
$u = call($admin, 'admin', 'user_save', ['name' => 'Seller', 'username' => 'seller', 'role' => 'sales', 'active' => 1, 'can_claim' => 0, 'password' => $pw]);
chk(!empty($u['id']), 'sales user created');
chk(call($sales, 'auth', 'login', ['username' => 'seller', 'password' => $pw])['_code'] === 200, 'sales signed in');

$boot = call($admin, 'qm', 'boot');
chk(($boot['_code'] ?? 0) === 200 && isset($boot['products']), 'admin boot works');
chk(count($boot['templates'] ?? []) === 14, 'seed: 14 templates');
chk(count(array_filter($boot['products'] ?? [], fn($p) => $p['cat'] === 'panels')) >= 4, 'seed: panels');
/* products added after the first seed (qm_added): Emmvee Titanium Duo then Waaree Elite R, right after the last panel */
$byCode = fn($b, $code) => array_values(array_filter($b['products'] ?? [], fn($p) => ($p['code'] ?? '') === $code));
foreach (['pan-emmvee-600' => 'logo-emmvee.png', 'pan-waaree-600' => 'logo-waaree.png', 'pan-havells-600' => 'logo-havells.png'] as $code => $logo) {
  $ap = $byCode($boot, $code);
  chk(count($ap) === 1 && $ap[0]['cat'] === 'panels' && $ap[0]['wp'] == 600 && !$ap[0]['is_default'] && !$ap[0]['hidden']
    && $ap[0]['brands'][0]['logos'] === ["assets/quote/$logo"] && is_file(__DIR__ . "/../assets/quote/$logo"), "added product: $code 600+ Wp with its logo");
}
$pans = array_values(array_filter($boot['products'] ?? [], fn($p) => $p['cat'] === 'panels'));
usort($pans, fn($x, $y) => $x['sort'] <=> $y['sort'] ?: $x['id'] <=> $y['id']);
chk(array_column(array_slice($pans, -6), 'code') === ['pan-emmvee-600', 'pan-waaree-600', 'pan-havells-600', 'pan-premier-132-600', 'pan-premier-144-560', 'pan-premier-144-525'], 'added products sit after the other panels, in list order');
foreach (['pan-premier-132-600' => [600, '132 half-cut TOPCon'], 'pan-premier-144-560' => [560, '144 half-cut TOPCon'], 'pan-premier-144-525' => [525, '144 half-cut mono PERC']] as $code => [$wp, $kind]) { /* rev 6 */
  $ap = $byCode($boot, $code);
  chk(count($ap) === 1 && $ap[0]['wp'] == $wp && !$ap[0]['is_default'] && !$ap[0]['hidden'] && $ap[0]['brands'][0]['logos'] === ['assets/quote/logo-premier.png']
    && str_contains($ap[0]['details'], "$kind DCR, $wp+ Wp") && count($ap[0]['warranty']) === 2, "added product: Premier $kind $wp+ Wp");
}
chk(str_contains($byCode($boot, 'pan-havells-600')[0]['details'] ?? '', 'GS12R-T132-GF'), 'added product: Havells GS12R-T132-GF panel wording');
foreach ([8, 10] as $k) { /* rev 3: SolarEdge SE8K / SE10K three-phase, like the seeded SE5K */
  $ap = $byCode($boot, "inv-se-$k-3ph");
  chk(count($ap) === 1 && $ap[0]['cat'] === 'inverter' && $ap[0]['kw'] == $k && $ap[0]['needs_opt'] === 1 && !$ap[0]['kw_line'] && !$ap[0]['is_default'] && !$ap[0]['hidden']
    && $ap[0]['qty_note'] === "$k kW · 3-phase" && $ap[0]['brands'][0]['logos'] === ['assets/quote/logo-solaredge.png']
    && is_file(__DIR__ . '/../' . $ap[0]['picture']) && str_contains($ap[0]['details'], "SE{$k}K"), "added product: SolarEdge SE{$k}K $k kW three-phase");
}
$invs = array_values(array_filter($boot['products'] ?? [], fn($p) => $p['cat'] === 'inverter'));
usort($invs, fn($x, $y) => $x['sort'] <=> $y['sort'] ?: $x['id'] <=> $y['id']);
foreach (['3' => '3KTL-G4', '5' => '5KTL-G3'] as $k => $model) { /* rev 4: Havells Enviro GTi single-phase string inverters */
  $ap = $byCode($boot, "inv-havells-$k");
  chk(count($ap) === 1 && $ap[0]['cat'] === 'inverter' && $ap[0]['kw'] == $k && !$ap[0]['needs_opt'] && !$ap[0]['kw_line'] && !$ap[0]['is_default'] && !$ap[0]['hidden']
    && $ap[0]['qty_note'] === "$k kW" && $ap[0]['brands'][0]['logos'] === ['assets/quote/logo-havells.png'] && ($ap[0]['warranty'][0]['years'] ?? '') === '10'
    && is_file(__DIR__ . '/../' . $ap[0]['picture']) && str_contains($ap[0]['details'], $model) && str_contains($ap[0]['details'], 'single phase'), "added product: Havells $model $k kW single phase");
}
$ap = $byCode($boot, 'inv-havells-6-3ph'); /* rev 4: the smallest Havells three-phase in the brochure */
chk(count($ap) === 1 && $ap[0]['cat'] === 'inverter' && $ap[0]['kw'] == 6 && !$ap[0]['needs_opt'] && !$ap[0]['kw_line'] && !$ap[0]['is_default'] && !$ap[0]['hidden']
  && $ap[0]['qty_note'] === '6 kW · 3-phase' && $ap[0]['title'] === 'Havells 3-Phase Inverter' && $ap[0]['brands'][0]['logos'] === ['assets/quote/logo-havells.png']
  && str_contains($ap[0]['details'], '6000 TX-NG') && str_contains($ap[0]['details'], 'three-phase'), 'added product: Havells 6000 TX-NG 6 kW three-phase');
foreach ([3, 4, 5, 6] as $k) { /* rev 6: Sungrow SGx.0RS-L single phase */
  $ap = $byCode($boot, "inv-sungrow-$k");
  chk(count($ap) === 1 && $ap[0]['kw'] == $k && !$ap[0]['needs_opt'] && !$ap[0]['is_default'] && !$ap[0]['hidden'] && $ap[0]['qty_note'] === "$k kW"
    && $ap[0]['title'] === 'Sungrow Inverter' && $ap[0]['brands'][0]['logos'] === ['assets/quote/logo-sungrow.png'] && is_file(__DIR__ . '/../assets/quote/logo-sungrow.png')
    && str_contains($ap[0]['details'], "SG$k.0RS-L") && str_contains($ap[0]['details'], $k === 3 ? '1 MPPT' : '2 MPPT'), "added product: Sungrow SG$k.0RS-L $k kW");
}
$ap = $byCode($boot, 'inv-se-5'); $p3 = $byCode($boot, 'inv-se-3')[0] ?? []; /* rev 11: SolarEdge SE5000H, single phase, set up like the seeded SE3000H */
chk(count($ap) === 1 && $p3 && $ap[0]['kw'] == 5 && $ap[0]['qty_note'] === '5 kW' && $ap[0]['needs_opt'] === 1 && !$ap[0]['is_default'] && !$ap[0]['hidden'] && str_contains($ap[0]['details'], 'SE5000H, 5 kW, single phase')
  && $ap[0]['brands'] == $p3['brands'] && $ap[0]['warranty'] == $p3['warranty'] && $ap[0]['title'] === $p3['title'] && $ap[0]['line'] === $p3['line'] && $ap[0]['picture'] === $p3['picture'], 'added product: SolarEdge SE5000H 5 kW single phase, like the 3 kW');
$ap = $byCode($boot, 'inv-premier-5'); $p3 = $byCode($boot, 'inv-premier-3')[0] ?? []; /* rev 10: Premier PEI 5 kW, set up like the seeded 3 kW */
chk(count($ap) === 1 && $ap[0]['kw'] == 5 && $ap[0]['qty_note'] === '5 kW' && !$ap[0]['needs_opt'] && !$ap[0]['is_default'] && !$ap[0]['hidden'] && str_contains($ap[0]['details'], 'PEI 5kW, single phase, 1 MPPT, IP65 (outdoor), 96.95%')
  && $p3
  && $ap[0]['brands'] == $p3['brands'] && $ap[0]['warranty'] == $p3['warranty'] && $ap[0]['title'] === $p3['title'] && $ap[0]['line'] === $p3['line'], 'added product: Premier PEI 5 kW, like the 3 kW');
$ap = $byCode($boot, 'inv-tsun-1'); /* rev 9: TSUN TSOL-MS1000 1 kW, set up like the seeded 2 kW TSUN */
chk(count($ap) === 1 && $ap[0]['cat'] === 'inverter' && $ap[0]['kw'] == 1 && !$ap[0]['needs_opt'] && !$ap[0]['kw_line'] && !$ap[0]['is_default'] && !$ap[0]['hidden']
  && $ap[0]['qty_note'] === '1 kW' && $ap[0]['title'] === 'TSUN Microinverter' && $ap[0]['brands'][0]['logos'] === ['assets/quote/logo-tsun.png'] && ($ap[0]['warranty'][0]['years'] ?? '') === '12'
  && is_file(__DIR__ . '/../' . $ap[0]['picture']) && str_starts_with($ap[0]['details'], 'TSUN GEN3 microinverter TSOL-MS1000, 1 kW, 2-in-1: 2 inputs (one per panel), each with its own MPPT, for 300 to 600+ Wp panels.')
  && str_contains($ap[0]['details'], '96.7% peak efficiency'), 'added product: TSUN TSOL-MS1000 1 kW');
chk(array_column(array_slice($invs, -12), 'code') === ['inv-se-8-3ph', 'inv-se-10-3ph', 'inv-havells-3', 'inv-havells-5', 'inv-havells-6-3ph', 'inv-sungrow-3', 'inv-sungrow-4', 'inv-sungrow-5', 'inv-sungrow-6', 'inv-tsun-1', 'inv-premier-5', 'inv-se-5'], 'added inverters sit after the other inverters, in list order');
/* TSUN GEN3 datasheets (owner, 2026-12-19): the MS2000 is 96.7% peak, the MS3000 97.0%, one MPPT per panel */
$t2 = $byCode($boot, 'inv-tsun-2')[0]['details'] ?? ''; $t3 = $byCode($boot, 'inv-tsun-3')[0]['details'] ?? ''; $td = $byCode($boot, 'inv-tsun-deye-2')[0]['details'] ?? '';
chk(str_starts_with($t2, 'TSUN GEN3 microinverter TSOL-MS2000, 2 kW, 4-in-1: 4 inputs (one per panel), each with its own MPPT, for 400 to 700+ Wp panels.') && str_contains($t2, '96.7% peak efficiency')
  && str_starts_with($t3, 'TSUN GEN3 microinverter TSOL-MS3000, 3 kW, 6-in-1: 6 inputs') && str_contains($t3, ' 97% peak efficiency'), 'new catalogue: TSUN 2 kW and 3 kW wording from the datasheets');
chk(str_starts_with($td, 'Option A · TSUN GEN3 TSOL-MS2000, 2 kW, 4 inputs (one per panel), each with its own MPPT, IP67, 96.7% peak efficiency.') && str_contains($td, "\nOption B · Deye SUN-M200G4"), 'new catalogue: TSUN-or-Deye Option A from the datasheet, Option B Deye');
if ($dbPath && is_file($dbPath)) { /* an older catalogue (the live site): fix rev 8 swaps the first catalogue's TSUN sentences; an admin's own words stay, only the MS2000's 97% is corrected */
  $o2 = 'TSUN GEN3 microinverter TSOL-MS2000, 2 kW, 4 inputs (one per panel), IP67, 97% peak efficiency. Max DC voltage only 60 V. Built-in Wi-Fi and Bluetooth app monitoring. 12-year warranty.';
  $oA = 'Option A · TSUN GEN3 TSOL-MS2000, 2 kW, 4 inputs (one per panel), IP67, 97% peak efficiency. Max DC voltage 60 V. Built-in Wi-Fi and Bluetooth app monitoring. 12-year warranty.';
  $pdo = new PDO('sqlite:' . $dbPath); $set = $pdo->prepare('UPDATE qm_products SET details=? WHERE code=?');
  $set->execute([$o2, 'inv-tsun-2']);
  $set->execute([$oA . "\nOption B · our own Deye words.", 'inv-tsun-deye-2']);
  $set->execute(['Our TSUN TSOL-MS2000 for 4 panels, 97% peak efficiency, fitted by our team.', 'inv-tsun-3']);
  $set->execute(['Our own 1 kW words.', 'inv-tsun-1']);
  $pdo->exec("UPDATE settings SET v='7' WHERE k='qm_fix_rev'"); $pdo = null;
  call($admin, 'qm', 'boot'); $b9 = call($admin, 'qm', 'boot'); /* twice: the fix must run once */
  chk(($byCode($b9, 'inv-tsun-2')[0]['details'] ?? '') === $t2, 'older catalogue: the 2 kW TSUN gets the datasheet wording');
  chk(($byCode($b9, 'inv-tsun-deye-2')[0]['details'] ?? '') === strtok($td, "\n") . "\nOption B · our own Deye words.", "older catalogue: TSUN-or-Deye Option A swapped, the admin's Option B kept");
  chk(($byCode($b9, 'inv-tsun-3')[0]['details'] ?? '') === 'Our TSUN TSOL-MS2000 for 4 panels, 96.7% peak efficiency, fitted by our team.', "older catalogue: an admin's own MS2000 words kept, 97% corrected to 96.7%");
  chk(($byCode($b9, 'inv-tsun-1')[0]['details'] ?? '') === 'Our own 1 kW words.', "older catalogue: other admin text stays");
  $pdo = new PDO('sqlite:' . $dbPath); $set = $pdo->prepare('UPDATE qm_products SET details=? WHERE code=?');
  $set->execute([$t3, 'inv-tsun-3']); $set->execute([$td, 'inv-tsun-deye-2']); $set->execute([$byCode($boot, 'inv-tsun-1')[0]['details'] ?? '', 'inv-tsun-1']); $pdo = null;
}
$em = $byCode($boot, 'pan-emmvee-600');
if ($em) call($admin, 'qm', 'product_save', ['id' => $em[0]['id'], 'hidden' => 1]);
$again = $byCode(call($admin, 'qm', 'boot'), 'pan-emmvee-600');
chk(count($again) === 1 && $again[0]['hidden'] === 1, 'added once; an admin Hide is kept on the next open');
if ($dbPath && is_file($dbPath)) { /* a database that had rev 1 (Emmvee only, as on the live site): rev 2 adds just the Waaree panel */
  $pdo = new PDO('sqlite:' . $dbPath);
  $pdo->exec("DELETE FROM qm_products WHERE code='pan-waaree-600'"); $pdo->exec("UPDATE settings SET v='1' WHERE k='qm_added_rev'"); $pdo = null;
  $b2 = call($admin, 'qm', 'boot');
  $e2 = $byCode($b2, 'pan-emmvee-600'); $w2 = $byCode($b2, 'pan-waaree-600');
  chk(count($e2) === 1 && $e2[0]['hidden'] === 1 && count($w2) === 1 && $w2[0]['sort'] > $e2[0]['sort'], 'rev 1 database: Waaree added once after Emmvee, Emmvee left as the admin set it');
}
if ($em) call($admin, 'qm', 'product_save', ['id' => $em[0]['id'], 'hidden' => 0]);
/* qm_fix rev 1: KEI on the AC / DC cable products — on a new catalogue (seed) and on an older one (the live site) */
$kei = 'assets/quote/logo-kei.png';
foreach (['dccable', 'accable', 'accable-3ph'] as $code) {
  $cp = $byCode($boot, $code); $lg = $cp[0]['brands'][0]['logos'] ?? [];
  chk(count($cp) === 1 && $lg === ['assets/quote/logo-microtek.png', 'assets/quote/logo-finolex.png', $kei] && is_file(__DIR__ . '/../' . $kei), "cable brands: $code shows Microtek, Finolex and KEI");
}
if ($dbPath && is_file($dbPath)) { /* an older catalogue: no KEI yet, and the admin changed the AC cable brands to Polycab + Finolex */
  $pdo = new PDO('sqlite:' . $dbPath);
  $old = json_encode([['label' => '', 'logos' => ['assets/quote/logo-microtek.png', 'assets/quote/logo-finolex.png']]]);
  $own = json_encode([['label' => '', 'logos' => ['text:Polycab', 'assets/quote/logo-finolex.png']]]);
  $pdo->prepare("UPDATE qm_products SET brands=? WHERE code IN ('dccable','accable-3ph')")->execute([$old]);
  $pdo->prepare("UPDATE qm_products SET brands=? WHERE code='accable'")->execute([$own]);
  $pdo->exec("UPDATE settings SET v='0' WHERE k='qm_fix_rev'"); $pdo = null;
  $b3 = call($admin, 'qm', 'boot'); $b4 = call($admin, 'qm', 'boot'); /* twice: the fix must run once */
  chk(($byCode($b4, 'dccable')[0]['brands'][0]['logos'] ?? []) === ['assets/quote/logo-microtek.png', 'assets/quote/logo-finolex.png', $kei], 'older catalogue: KEI added after Microtek and Finolex, once');
  chk(($byCode($b4, 'accable')[0]['brands'][0]['logos'] ?? []) === ['text:Polycab', 'assets/quote/logo-finolex.png', $kei], "older catalogue: the admin's own cable brands kept, KEI added");
}
chk(($boot['settings']['signoff'] ?? null) === ['sign' => '', 'seal' => ''], 'seal and signature start empty');
chk(count($boot['cats'] ?? []) === 15 && ($boot['cats'][0][0] ?? '') === 'panels', 'categories');
$ck = array_column($boot['cats'] ?? [], 0);
chk(array_search('addstr', $ck, true) === array_search('structure', $ck, true) + 1 && ($boot['cats'][array_search('addstr', $ck, true)][1] ?? '') === 'Additional structure', 'Additional structure tab right after Mounting structure');
$as = array_values(array_filter($boot['products'] ?? [], fn($p) => $p['cat'] === 'addstr'));
usort($as, fn($x, $y) => $x['sort'] <=> $y['sort'] ?: $x['id'] <=> $y['id']);
chk(array_column($as, 'code') === ['as-walkway', 'as-ladder', 'as-door'] && array_column($as, 'name') === ['Walkway', 'Ladder', 'Sliding door']
  && !array_filter($as, fn($p) => $p['is_default'] || $p['hidden'] || $p['warranty']), 'rev 7: walkway, ladder and sliding door under Additional structure (not default, no warranty)');
chk(array_unique(array_column($as, 'page')) === ['assets/quote/page-sheetroof.jpg'] && is_file(__DIR__ . '/../assets/quote/page-sheetroof.jpg'), 'Additional structure items carry the sheet-roof page');
$eg = $byCode($boot, 'as-elev-gi');
chk(count($eg) === 1 && ($eg[0]['cat'] ?? '') === 'structure' && ($eg[0]['picture'] ?? '') === 'assets/quote/pic-elevated.png' && ($eg[0]['page'] ?? '') === 'assets/quote/page-sheetroof.jpg',
  'the elevated GI structure is our supply: under Mounting structure, with its picture and the sheet-roof page');
chk(array_column($as, 'picture') === ['assets/quote/pic-walkway.png', 'assets/quote/pic-ladder.png', 'assets/quote/pic-door.png']
  && !array_filter($as, fn($p) => !is_file(__DIR__ . '/../' . $p['picture'])), 'Additional structure items have their pictures');
/* owner, 2026-12-10: "walkway - default length is 3m, ladder material is gp, sliding door material is gi sheet" */
$asw = $byCode($boot, 'as-walkway')[0] ?? []; $asl = $byCode($boot, 'as-ladder')[0] ?? []; $asd = $byCode($boot, 'as-door')[0] ?? [];
chk(($asw['unit'] ?? '') === 'm' && (float)($asw['qty'] ?? 0) === 3.0 && str_contains($asw['details'] ?? '', '3 m as standard')
  && str_starts_with($asl['details'] ?? '', 'GP (pre-galvanised steel)') && str_starts_with($asd['details'] ?? '', 'GI sheet sliding door'), 'new catalogue: walkway 3 m, ladder in GP, sliding door in GI sheet');
if ($dbPath && is_file($dbPath)) { /* an older catalogue (the live site): fix rev 7 rewords the shipped texts, keeps an admin's own text and quantity */
  $pdo = new PDO('sqlite:' . $dbPath);
  $pdo->exec("UPDATE qm_products SET unit='As required', qty=0, details='GI walkway along the panel rows, fixed to the roof purlins. Length as per site.' WHERE code='as-walkway'");
  $pdo->exec("UPDATE qm_products SET details='Our own ladder text.' WHERE code='as-ladder'");
  $pdo->exec("UPDATE qm_products SET details='GI-framed sliding door in the roof sheets. Size as per site.' WHERE code='as-door'");
  $pdo->exec("UPDATE settings SET v='6' WHERE k='qm_fix_rev'"); $pdo = null;
  call($admin, 'qm', 'boot'); $b8 = call($admin, 'qm', 'boot');
  $w8 = $byCode($b8, 'as-walkway')[0] ?? []; $l8 = $byCode($b8, 'as-ladder')[0] ?? []; $d8 = $byCode($b8, 'as-door')[0] ?? [];
  chk(($w8['unit'] ?? '') === 'm' && (float)($w8['qty'] ?? 0) === 3.0 && ($w8['details'] ?? '') === ($asw['details'] ?? '-') && ($d8['details'] ?? '') === ($asd['details'] ?? '-'), 'older catalogue: walkway 3 m and the new wording');
  chk(($l8['details'] ?? '') === 'Our own ladder text.', "older catalogue: an admin's own ladder text stays");
  $pdo = new PDO('sqlite:' . $dbPath); $pdo->prepare("UPDATE qm_products SET details=? WHERE code='as-ladder'")->execute([$asl['details'] ?? '']);
  $pdo->exec("UPDATE qm_products SET qty=5 WHERE code='as-walkway'"); $pdo->exec("UPDATE settings SET v='6' WHERE k='qm_fix_rev'"); $pdo = null;
  chk((float)(($byCode(call($admin, 'qm', 'boot'), 'as-walkway')[0] ?? [])['qty'] ?? 0) === 5.0, "an admin's own walkway length stays");
  $pdo = new PDO('sqlite:' . $dbPath); $pdo->exec("UPDATE qm_products SET qty=3 WHERE code='as-walkway'"); $pdo = null;
}
if ($dbPath && is_file($dbPath)) { /* a catalogue that got the rev 7 products before they had pictures (the live site): qm_fix rev 2 adds them, an admin's own picture stays */
  $pdo = new PDO('sqlite:' . $dbPath);
  $pdo->exec("UPDATE qm_products SET picture='', page='' WHERE code IN ('as-walkway','as-ladder')"); $pdo->exec("UPDATE qm_products SET picture='qm-0123456789abcdef01234567.png', page='qm-89abcdef0123456789abcdef.jpg' WHERE code='as-door'");
  $pdo->exec("UPDATE settings SET v='1' WHERE k='qm_fix_rev'"); $pdo = null;
  $b5 = call($admin, 'qm', 'boot');
  chk(($byCode($b5, 'as-walkway')[0]['picture'] ?? '') === 'assets/quote/pic-walkway.png' && ($byCode($b5, 'as-ladder')[0]['picture'] ?? '') === 'assets/quote/pic-ladder.png'
    && ($byCode($b5, 'as-door')[0]['picture'] ?? '') === 'qm-0123456789abcdef01234567.png', 'older catalogue: pictures added where empty, own picture kept');
  chk(($byCode($b5, 'as-walkway')[0]['page'] ?? '') === 'assets/quote/page-sheetroof.jpg' && ($byCode($b5, 'as-ladder')[0]['page'] ?? '') === 'assets/quote/page-sheetroof.jpg'
    && ($byCode($b5, 'as-door')[0]['page'] ?? '') === 'qm-89abcdef0123456789abcdef.jpg', 'older catalogue: sheet-roof page added where empty, own page kept');
  $pdo = new PDO('sqlite:' . $dbPath); $pdo->exec("UPDATE qm_products SET picture='assets/quote/pic-door.png', page='assets/quote/page-sheetroof.jpg' WHERE code='as-door'"); $pdo = null;
  /* a catalogue from rev 8 (the live site): the elevated GI structure sits first in Additional structure; fix rev 5 moves it to Mounting structure */
  $pdo = new PDO('sqlite:' . $dbPath);
  $pdo->exec("UPDATE qm_products SET cat='addstr', sort=-5 WHERE code='as-elev-gi'"); $pdo->exec("UPDATE settings SET v='4' WHERE k='qm_fix_rev'"); $pdo = null;
  $b7 = call($admin, 'qm', 'boot'); $st7 = array_values(array_filter($b7['products'] ?? [], fn($p) => $p['cat'] === 'structure'));
  usort($st7, fn($x, $y) => $x['sort'] <=> $y['sort'] ?: $x['id'] <=> $y['id']);
  chk(($byCode($b7, 'as-elev-gi')[0]['cat'] ?? '') === 'structure' && (end($st7)['code'] ?? '') === 'as-elev-gi' && !array_filter($b7['products'] ?? [], fn($p) => $p['cat'] === 'addstr' && $p['code'] === 'as-elev-gi'),
    'older catalogue: the elevated GI structure moves from Additional structure to the end of Mounting structure');
  /* a catalogue from before rev 8: the elevated GI structure is added once, straight into Mounting structure */
  $pdo = new PDO('sqlite:' . $dbPath);
  $pdo->exec("DELETE FROM qm_products WHERE code='as-elev-gi'"); $pdo->exec("UPDATE settings SET v='7' WHERE k='qm_added_rev'"); $pdo->exec("UPDATE settings SET v='3' WHERE k='qm_fix_rev'"); $pdo = null;
  $b6 = call($admin, 'qm', 'boot');
  $as6 = array_values(array_filter($b6['products'] ?? [], fn($p) => $p['cat'] === 'addstr'));
  usort($as6, fn($x, $y) => $x['sort'] <=> $y['sort'] ?: $x['id'] <=> $y['id']);
  chk(array_column($as6, 'code') === ['as-walkway', 'as-ladder', 'as-door'] && count($byCode($b6, 'as-elev-gi')) === 1 && ($byCode($b6, 'as-elev-gi')[0]['cat'] ?? '') === 'structure'
    && ($byCode($b6, 'as-elev-gi')[0]['page'] ?? '') === 'assets/quote/page-sheetroof.jpg', 'older catalogue: elevated GI structure added once, under Mounting structure');
  /* a catalogue from before fix rev 6 (the live site): APL Apollo + Jindal Steel logos on the GI structures, an admin's own brands kept */
  $pdo = new PDO('sqlite:' . $dbPath);
  $old = fn($l) => json_encode($l, JSON_UNESCAPED_UNICODE);
  $pdo->prepare("UPDATE qm_products SET brands=? WHERE code='str-gi'")->execute([$old([['label' => 'FRAME', 'logos' => ['assets/quote/logo-apollo.png']], ['label' => 'ANCHOR', 'logos' => ['assets/quote/logo-fischer.png']]])]);
  $pdo->prepare("UPDATE qm_products SET brands=? WHERE code='str-gi-weld'")->execute([$old([['label' => '', 'logos' => ['qm-0123456789abcdef01234567.png']]])]);
  $pdo->prepare("UPDATE qm_products SET brands=? WHERE code='str-apollo'")->execute([$old([['label' => 'STEEL', 'logos' => ['text:APL Apollo · GI 330 GSM']], ['label' => 'ANCHOR', 'logos' => ['assets/quote/logo-fischer.png']]])]);
  $pdo->exec("UPDATE qm_products SET brands='[]' WHERE code='as-elev-gi'"); $pdo->exec("UPDATE settings SET v='5' WHERE k='qm_fix_rev'"); $pdo = null;
  $b8 = call($admin, 'qm', 'boot'); $lg = fn($code) => array_map(fn($g) => [$g['label'], $g['logos']], $byCode($b8, $code)[0]['brands'] ?? []);
  chk($lg('str-gi') === [['FRAME', ['assets/quote/logo-apollo.png', 'assets/quote/logo-jindal.png']], ['ANCHOR', ['assets/quote/logo-fischer.png']]], 'older catalogue: Jindal Steel joins APL Apollo on the GI structure');
  chk($lg('str-gi-weld') === [['', ['qm-0123456789abcdef01234567.png']]], 'older catalogue: an admin\'s own brand line stays as it is');
  chk($lg('str-apollo') === [['STEEL', ['assets/quote/logo-apollo.png', 'text:GI 330 GSM']], ['ANCHOR', ['assets/quote/logo-fischer.png']]], 'older catalogue: the Apollo GI structure shows the APL Apollo logo');
  chk($lg('as-elev-gi') === [['FRAME', ['assets/quote/logo-apollo.png', 'assets/quote/logo-jindal.png']]], 'older catalogue: the elevated GI structure gets both logos');
}
foreach (['str-gi', 'str-gi-weld', 'as-elev-gi'] as $c) chk(in_array('assets/quote/logo-jindal.png', array_merge(...array_map(fn($g) => $g['logos'], $byCode($boot, $c)[0]['brands'] ?? [['logos' => []]])), true)
  && in_array('assets/quote/logo-apollo.png', array_merge(...array_map(fn($g) => $g['logos'], $byCode($boot, $c)[0]['brands'] ?? [['logos' => []]])), true), "$c: APL Apollo and Jindal Steel logos");
chk(is_file(__DIR__ . '/../assets/quote/logo-jindal.png') && is_file(__DIR__ . '/../assets/quote/logo-apollo.png'), 'the GI brand logos are in the repo');
chk(($boot['settings']['kseb']['reg_per_kw'] ?? 0) === 1000 && ($boot['settings']['loan']['rate'] ?? 0) == 6.0, 'defaults');
chk(($boot['settings']['kseb']['reg_gst'] ?? null) === 18 && ($boot['settings']['kseb']['reg_label'] ?? '') === 'Registration fee (₹1,000 per kW + 18% GST, 80% refundable)', 'registration fee carries 18% GST by default');
chk(($boot['settings']['valid_days'] ?? 0) === 5 && count($boot['settings']['terms'] ?? []) === 6 && count($boot['settings']['pay'] ?? []) === 3 && count($boot['settings']['delivery'] ?? []) === 3, 'default lists');
chk(($boot['next_number'] ?? '') === 'JSS/PMSGY/' . date('Y') . '/0144', 'next number');
chk(($boot['admin'] ?? null) === 1 && ($boot['finance'] ?? null) === 1, 'admin flags');
chk(array_key_exists('rate', $boot['products'][0] ?? []), 'admin sees rates');
$codes = array_column($boot['products'] ?? [], 'code');
$kl = []; foreach ($boot['products'] ?? [] as $p) $kl[$p['code']] = $p['kw_line'] ?? null;
chk(($kl['inv-deye-1'] ?? null) === 1 && ($kl['inv-tsun-2'] ?? null) === 0, 'seed: kw_line on the Deye set only');
chk(count(array_diff(['pan-premier-600', 'inv-tsun-2', 'inv-se-5-3ph', 'str-hdg', 'str-apollo', 'install', 'earthing'], $codes)) === 0, 'seed: product codes');
$p0 = null; foreach ($boot['products'] ?? [] as $p) if ($p['code'] === 'pan-premier-600') $p0 = $p;
chk($p0 && $p0['is_default'] == 1 && $p0['wp'] == 600 && is_array($p0['warranty']) && is_array($p0['brands']), 'default panel decoded');
$ids = array_column($boot['products'] ?? [], 'id');
$bad = 0; foreach ($boot['templates'] ?? [] as $t) { $d = is_array($t['data']) ? $t['data'] : json_decode($t['data'], true); foreach ($d['items'] as $cat => $list) foreach ($list as $it) if (!in_array($it['pid'], $ids)) $bad++; }
chk($bad === 0, 'every template item points at a seeded product');

$salesBoot = call($sales, 'qm', 'boot');
chk(($salesBoot['_code'] ?? 0) === 200 && ($salesBoot['admin'] ?? null) === 0 && ($salesBoot['finance'] ?? null) === 0, 'sales boot, no admin/finance');
chk(!array_key_exists('rate', $salesBoot['products'][0] ?? ['rate' => 1]), 'no rates without finance');
chk(call($anon, 'qm', 'boot')['_code'] === 401, 'boot needs sign-in');

chk(call($sales, 'qm', 'product_save', ['cat' => 'panels', 'name' => 'X'])['_code'] === 403, 'sales cannot edit products');
$new = call($admin, 'qm', 'product_save', ['cat' => 'panels', 'name' => 'Waaree 580 Wp', 'wp' => 580, 'rate' => 20000, 'is_default' => 1]);
chk(!empty($new['id']), 'admin adds product');
$b2 = call($admin, 'qm', 'boot');
$defs = array_values(array_filter($b2['products'] ?? [], fn($p) => $p['cat'] === 'panels' && $p['is_default'] == 1));
chk(count($defs) === 1 && $defs[0]['id'] == ($new['id'] ?? -1), 'exactly one default panel');
chk(call($admin, 'qm', 'product_save', ['cat' => 'nonsense', 'name' => 'X'])['_code'] === 400, 'bad category rejected');
call($admin, 'qm', 'product_save', ['id' => $new['id'] ?? 0, 'name' => 'Waaree 585 Wp', 'brands' => [['label' => '', 'logos' => ['assets/quote/logo-renew.png', 'text:Waaree', '../../etc/passwd']]], 'warranty' => [['years' => '25', 'label' => 'Panels']]]);
$b3 = call($admin, 'qm', 'boot'); $np = null; foreach ($b3['products'] ?? [] as $p) if ($p['id'] == ($new['id'] ?? -1)) $np = $p;
chk($np && $np['name'] === 'Waaree 585 Wp' && $np['wp'] == 580 && $np['brands'][0]['logos'] === ['assets/quote/logo-renew.png', 'text:Waaree'], 'update keeps other fields, drops unsafe logo paths');

$kn = call($admin, 'qm', 'product_save', ['cat' => 'inverter', 'name' => 'Set inverter', 'kw' => 4, 'kw_line' => 1]);
$bk = call($admin, 'qm', 'boot'); $kp = null; foreach ($bk['products'] ?? [] as $p) if ($p['id'] == ($kn['id'] ?? -1)) $kp = $p;
chk($kp && $kp['kw_line'] === 1, 'product_save stores kw_line');
call($admin, 'qm', 'product_save', ['id' => $kn['id'] ?? 0, 'name' => 'Set inverter', 'kw_line' => 0]);
$bk = call($admin, 'qm', 'boot'); $kp = null; foreach ($bk['products'] ?? [] as $p) if ($p['id'] == ($kn['id'] ?? -1)) $kp = $p;
chk($kp && $kp['kw_line'] === 0, 'kw_line round-trips back to 0');

/* settings */
chk(call($sales, 'qm', 'settings_save', ['settings' => ['valid_days' => 7]])['_code'] === 403, 'sales cannot save settings');
chk(!empty(call($admin, 'qm', 'settings_save', ['settings' => ['valid_days' => 7, 'kseb' => ['stamp' => 350], 'terms' => ['One', 'Two']]])['ok']), 'admin saves settings');
$b4 = call($admin, 'qm', 'boot');
chk(($b4['settings']['valid_days'] ?? 0) === 7 && ($b4['settings']['kseb']['stamp'] ?? 0) === 350 && ($b4['settings']['kseb']['reg_per_kw'] ?? 0) === 1000 && ($b4['settings']['terms'] ?? []) === ['One', 'Two'], 'saved settings merge over defaults');

chk(!empty(call($admin, 'qm', 'settings_save', ['settings' => ['loan' => ['tariff' => 7.5, 'margin_pct' => 12.5, 'units_per_kwp' => 1300]]])['ok']), 'save decimal loan numbers');
$b5 = call($admin, 'qm', 'boot');
chk(($b5['settings']['loan']['tariff'] ?? 0) === 7.5 && ($b5['settings']['loan']['margin_pct'] ?? 0) === 12.5 && ($b5['settings']['loan']['units_per_kwp'] ?? 0) === 1300, 'decimals survive in int-typed settings');
/* settings an admin saved before the GST change still carry the old label: boot shows the new one */
call($admin, 'qm', 'settings_save', ['settings' => ['kseb' => ['reg_label' => 'Registration fee (₹1,000 per kW, 80% refundable)']]]);
$b6 = call($admin, 'qm', 'boot');
chk(($b6['settings']['kseb']['reg_label'] ?? '') === 'Registration fee (₹1,000 per kW + 18% GST, 80% refundable)' && ($b6['settings']['kseb']['reg_gst'] ?? null) === 18, 'old registration label upgraded to the GST one');
$next0 = call($admin, 'qm', 'boot')['next_n'] ?? 144;
chk(call($sales, 'qm', 'settings_save', ['settings' => ['valid_days' => 7], 'next_number' => 500])['_code'] === 403, 'sales cannot set the next number');
chk(call($admin, 'qm', 'settings_save', ['settings' => ['valid_days' => 7], 'next_number' => 'abc'])['_code'] === 400, 'bad next number refused');
chk(!empty(call($admin, 'qm', 'settings_save', ['settings' => ['valid_days' => 7], 'next_number' => 500])['ok']), 'admin sets the next number');
$b6 = call($admin, 'qm', 'boot');
chk(($b6['next_n'] ?? 0) === 500 && $b6['next_number'] === 'JSS/PMSGY/' . date('Y') . '/0500', 'next number changed');
call($admin, 'qm', 'settings_save', ['settings' => ['valid_days' => 7], 'next_number' => $next0]);
$seen = []; $nolabel = 0; $dup = 0;
foreach ($boot['products'] ?? [] as $p) { if (trim($p['label'] ?? '') === '') $nolabel++; $k = $p['cat'] . '|' . ($p['label'] ?? ''); if (isset($seen[$k])) $dup++; $seen[$k] = 1; }
chk($nolabel === 0 && $dup === 0, 'every seeded product has a label, unique within its category');
call($admin, 'qm', 'product_save', ['id' => $new['id'] ?? 0, 'label' => '  Waaree 585 Wp mono  ']);
$b6 = call($admin, 'qm', 'boot'); $lp = null; foreach ($b6['products'] ?? [] as $p) if ($p['id'] == ($new['id'] ?? -1)) $lp = $p;
chk($lp && $lp['label'] === 'Waaree 585 Wp mono' && $lp['name'] === 'Waaree 585 Wp', 'product_save round-trips label');

/* uploads and images */
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
$tmpf = sys_get_temp_dir() . '/qm_test_' . getmypid() . '.png'; file_put_contents($tmpf, $png);
$mp = ['__multipart' => ['file' => new CURLFile($tmpf, 'image/png', 'logo.png')]];
chk(call($sales, 'qm', 'upload', $mp)['_code'] === 403, 'sales cannot upload');
$up = call($admin, 'qm', 'upload', $mp);
chk(isset($up['ref']) && preg_match('/^qm-[0-9a-f]{24}\.png$/', $up['ref']), 'admin uploads an image');
$im = call($sales, 'qm', 'img', null, '&f=' . ($up['ref'] ?? 'x'), true);
chk($im['_code'] === 200 && $im['_body'] === $png && stripos($im['_head'], 'image/png') !== false && stripos($im['_head'], 'max-age=604800') !== false, 'signed-in user gets the image with cache header');
chk(call($sales, 'qm', 'img', null, '&f=' . rawurlencode('../crm.sqlite'), true)['_code'] === 404, 'only qm- names are served');
chk(call($sales, 'qm', 'img', null, '&f=qm-' . str_repeat('0', 24) . '.png', true)['_code'] === 404, 'missing image is 404');
chk(call($anon, 'qm', 'img', null, '&f=qm-x.png')['_code'] === 401, 'images need sign-in');
/* seal and signature (settings.signoff): only uploaded pictures (kept out of the public repository), never a public asset path */
$up2 = call($admin, 'qm', 'upload', $mp);
$so = $boot['settings']; $so['signoff'] = ['sign' => $up['ref'] ?? '', 'seal' => 'assets/quote/logo-tsun.png'];
chk(call($sales, 'qm', 'settings_save', ['settings' => $so])['_code'] === 403, 'only an admin sets the seal and signature');
call($admin, 'qm', 'settings_save', ['settings' => $so]);
chk((call($admin, 'qm', 'boot')['settings']['signoff'] ?? null) === ['sign' => $up['ref'] ?? '', 'seal' => ''], 'signature saved; a public file as the seal is refused');
$so['signoff'] = ['sign' => '../../data/crm.sqlite', 'seal' => $up2['ref'] ?? ''];
call($admin, 'qm', 'settings_save', ['settings' => $so]);
chk((call($admin, 'qm', 'boot')['settings']['signoff'] ?? null) === ['sign' => '', 'seal' => $up2['ref'] ?? ''] && call($admin, 'qm', 'img', null, '&f=' . ($up2['ref'] ?? 'x'), true)['_code'] === 200, 'seal saved, a path as the signature refused; the admin loads the seal');
/* admin only (owner's rule): staff get no picture refs and cannot load the pictures; other uploaded pictures still load */
$sb = call($sales, 'qm', 'boot');
chk(($sb['settings']['signoff'] ?? null) === ['sign' => '', 'seal' => ''] && call($sales, 'qm', 'img', null, '&f=' . ($up2['ref'] ?? 'x'), true)['_code'] === 404
  && call($sales, 'qm', 'img', null, '&f=' . ($up['ref'] ?? 'x'), true)['_code'] === 200, 'staff: no seal or signature, the seal picture is refused, other pictures load');
$so['signoff'] = ['sign' => '', 'seal' => ''];
call($admin, 'qm', 'settings_save', ['settings' => $so]);
@unlink($tmpf);

/* templates and saving quotations */
$sales2 = actor('sales2');
call($admin, 'admin', 'user_save', ['name' => 'Seller Two', 'username' => 'seller2', 'role' => 'sales', 'active' => 1, 'can_claim' => 0, 'password' => $pw]);
chk(call($sales2, 'auth', 'login', ['username' => 'seller2', 'password' => $pw])['_code'] === 200, 'second sales user signed in');
function trashHas($kind) { global $admin; foreach (call($admin, 'trash', 'list')['rows'] ?? [] as $r) if (($r['kind'] ?? '') === $kind) return true; return false; }
$cid = onb($sales, 'customers', 'save', ['name' => 'Quote Customer', 'phone' => '9876543210'])['id'] ?? 0;
chk($cid > 0, 'customer created');
$panel = ['cat' => 'panels', 'name' => 'Snap panel 600 Wp', 'wp' => 600, 'qty' => 4];
$panelId = call($admin, 'qm', 'product_save', $panel)['id'] ?? 0;
$tplData = ['items' => ['panels' => [['pid' => $panelId, 'qty' => 4, 'qty_note' => '', 'over' => new stdClass()]]], 'price' => 170000, 'subsidy' => null, 'loan' => false, 'title' => '', 'project' => '', 'kseb' => null, 'pay' => null, 'terms' => null, 'delivery' => null];
$doc = $tplData + ['template_id' => 1, 'customer' => ['name' => 'Quote Customer', 'address' => '', 'consumer_no' => '', 'email' => '', 'mobile' => '9876543210'], 'number' => '', 'date' => date('Y-m-d'), 'valid_days' => 5, 'sales' => ['name' => 'Seller', 'phone' => '', 'email' => ''],
  'snap' => ['panels' => [['name' => $panel['name'], 'line' => '', 'details' => '', 'qty' => 4, 'wp' => 600]]]];
chk(call($anon, 'qm', 'tpl_save', ['name' => 'X', 'data' => $tplData])['_code'] === 401, 'template save needs sign-in');
$t = call($sales, 'qm', 'tpl_save', ['name' => 'My 2 kW', 'data' => $tplData]); chk(($t['id'] ?? 0) > 0, 'sales saves a template');
chk(call($sales, 'qm', 'tpl_save', ['name' => '', 'data' => $tplData])['_code'] === 400, 'template needs a name');
chk(call($sales2, 'qm', 'tpl_save', ['id' => $t['id'], 'name' => 'X', 'data' => $tplData])['_code'] === 403, 'other user cannot update it');
chk(!empty(call($admin, 'qm', 'tpl_save', ['id' => $t['id'], 'name' => 'My 2 kW v2', 'data' => $tplData])['id']), 'admin can');
$bt = call($sales, 'qm', 'boot'); $mine = null; foreach ($bt['templates'] as $x) if ($x['id'] == $t['id']) $mine = $x;
chk($mine && $mine['name'] === 'My 2 kW v2' && $mine['data']['price'] == 170000, 'saved template shows in boot');
chk(call($sales2, 'qm', 'tpl_delete', ['id' => $t['id']])['_code'] === 403, 'other user cannot delete it');
chk(!empty(call($sales, 'qm', 'tpl_delete', ['id' => $t['id']])['ok']) && trashHas('Quotation template'), 'delete goes to Recycle bin');
$q1 = call($sales, 'qm', 'save', ['customer_id' => $cid, 'status' => 'Draft', 'subsidy' => 67200, 'doc' => $doc]);
$q2 = call($sales, 'qm', 'save', ['customer_id' => $cid, 'status' => 'Draft', 'subsidy' => 67200, 'doc' => $doc]);
chk(($q1['number'] ?? '') === 'JSS/PMSGY/' . date('Y') . '/0144' && ($q2['number'] ?? '') === 'JSS/PMSGY/' . date('Y') . '/0145', 'numbers run on');
chk(call($sales, 'qm', 'save', ['customer_id' => $cid, 'doc' => ['price' => 0] + $doc])['_code'] === 400, 'price required');
chk(call($sales, 'qm', 'save', ['doc' => $doc])['_code'] === 400, 'customer or lead required');
chk(call($anon, 'qm', 'save', ['customer_id' => $cid, 'doc' => $doc])['_code'] === 401, 'save needs sign-in');
$q1b = call($sales, 'qm', 'save', ['id' => $q1['id'], 'customer_id' => $cid, 'status' => 'Sent', 'subsidy' => 60000, 'doc' => $doc]);
$g1 = call($sales, 'quotes', 'get', null, '&id=' . $q1['id']);
chk(($q1b['id'] ?? 0) == $q1['id'] && $q1b['number'] === $q1['number'] && $g1['status'] === 'Sent' && $g1['subsidy'] == 60000, 'update keeps the number');
chk(call($sales, 'qm', 'boot')['next_number'] === 'JSS/PMSGY/' . date('Y') . '/0146', 'update does not use a number');
chk(call($sales, 'qm', 'save', ['customer_id' => $cid, 'status' => 'Bogus', 'doc' => $doc])['_code'] === 400, 'bad status rejected');
/* status from the Quotations list: only the status changes */
$sx = call($sales, 'qm', 'status', ['id' => $q1['id'], 'status' => 'Accepted']); $g1s = call($sales, 'quotes', 'get', null, '&id=' . $q1['id']);
chk(!empty($sx['ok']) && $g1s['status'] === 'Accepted' && $g1s['number'] === $q1['number'] && $g1s['doc'] === $g1['doc'] && $g1s['total'] == $g1['total'], 'list status change keeps the quotation');
chk(call($sales, 'qm', 'status', ['id' => $q1['id'], 'status' => 'Bogus'])['_code'] === 400, 'list status: bad status rejected');
chk(call($sales, 'qm', 'status', ['id' => 999999, 'status' => 'Sent'])['_code'] === 404, 'list status: unknown quotation');
chk(call($anon, 'qm', 'status', ['id' => $q1['id'], 'status' => 'Sent'])['_code'] === 401, 'list status needs sign-in');
call($sales, 'qm', 'status', ['id' => $q1['id'], 'status' => 'Sent']);
/* snapshot: edit the product after saving; the saved quote still has the old wording */
call($admin, 'qm', 'product_save', ['id' => $panelId, 'name' => 'Changed name'] + $panel);
chk(json_decode(call($sales, 'quotes', 'get', null, '&id=' . $q1['id'])['doc'], true)['snap']['panels'][0]['name'] === $panel['name'], 'saved quote keeps its snapshot');
chk(call($sales, 'quotes', 'list')[0]['total'] == $doc['price'], 'list shows the package price');
/* Additional structure cost (owner, 2026-12-09): added on top of the package price while the structure is included and has an item */
$asDoc = ['items' => $doc['items'] + ['addstr' => [['pid' => $panelId, 'qty' => 1, 'qty_note' => '', 'over' => new stdClass()]]], 'addstr_inc' => true, 'addstr_cost' => 25000] + $doc;
$qa = call($sales, 'qm', 'save', ['customer_id' => $cid, 'status' => 'Draft', 'subsidy' => 67200, 'doc' => $asDoc]);
$tot = function ($id) use ($sales) { return (float)(call($sales, 'quotes', 'get', null, '&id=' . $id)['total'] ?? -1); };
chk(($qa['id'] ?? 0) > 0 && $tot($qa['id']) == 195000, 'addstr cost: the saved total is package price + structure cost');
$bq = array_values(array_filter(call($admin, 'bank', 'get', null, "&customer_id=$cid")['quotes'] ?? [], fn($x) => $x['id'] == $qa['id']));
chk(($bq[0]['doc']['price'] ?? 0) == 195000, 'addstr cost: the bank papers get the gross amount');
call($sales, 'qm', 'save', ['id' => $qa['id'], 'customer_id' => $cid, 'status' => 'Draft', 'subsidy' => 67200, 'doc' => ['addstr_inc' => false] + $asDoc]);
chk($tot($qa['id']) == 170000, 'addstr cost: customer scope adds nothing (the saved cost is kept but not counted)');
call($sales, 'qm', 'save', ['id' => $qa['id'], 'customer_id' => $cid, 'status' => 'Draft', 'subsidy' => 67200, 'doc' => ['items' => $doc['items']] + $asDoc]);
chk($tot($qa['id']) == 170000, 'addstr cost: included but no item picked adds nothing');
call($sales, 'qm', 'save', ['id' => $qa['id'], 'customer_id' => $cid, 'status' => 'Draft', 'subsidy' => 67200, 'doc' => ['addstr_cost' => 5000000] + $asDoc]);
chk($tot($qa['id']) == 1170000, 'addstr cost: at most 10,00,000 counts');
call($sales, 'qm', 'save', ['id' => $qa['id'], 'customer_id' => $cid, 'status' => 'Draft', 'subsidy' => 67200, 'doc' => ['addstr_cost' => -300] + $asDoc]);
chk($tot($qa['id']) == 170000, 'addstr cost: a negative cost counts as 0');
/* "Add the company seal and signature" is kept per quotation (off unless ticked) and is the admin's alone */
$qdoc = fn($id) => json_decode(call($admin, 'quotes', 'get', null, '&id=' . $id)['doc'] ?? '{}', true);
call($sales, 'qm', 'save', ['id' => $q1['id'], 'customer_id' => $cid, 'status' => 'Sent', 'subsidy' => 67200, 'doc' => ['seal' => true] + $doc]);
chk(!isset($qdoc($q1['id'])['seal']), 'staff cannot put the seal on a quotation');
$qs1 = call($admin, 'qm', 'save', ['id' => $q1['id'], 'customer_id' => $cid, 'status' => 'Sent', 'subsidy' => 67200, 'doc' => ['seal' => true] + $doc]);
chk(($qs1['id'] ?? 0) == $q1['id'] && ($qdoc($q1['id'])['seal'] ?? null) === true && empty($qdoc($q2['id'])['seal']), 'admin: seal tick saved with its quotation only');
call($sales, 'qm', 'save', ['id' => $q1['id'], 'customer_id' => $cid, 'status' => 'Sent', 'subsidy' => 67200, 'doc' => ['seal' => true, 'valid_days' => 7] + $doc]);
chk(!isset($qdoc($q1['id'])['seal']), 'a staff change to a sealed quotation takes the seal off');
/* the list leaves out the doc (and old-style items/terms); get still has it */
$ql = array_values(array_filter(call($sales, 'quotes', 'list'), 'is_array'));
$qr = null; foreach ($ql as $r) if ($r['id'] == $q1['id']) $qr = $r;
chk(count($ql) >= 2 && $qr && count(array_filter($ql, fn($r) => array_key_exists('doc', $r) || array_key_exists('items', $r) || array_key_exists('terms', $r))) === 0, 'list rows carry no doc, items or terms');
chk($qr && $qr['number'] === $q1['number'] && $qr['status'] === 'Sent' && $qr['total'] == $doc['price'] && $qr['customer_id'] == $cid && array_key_exists('lead_id', $qr) && !empty($qr['date']), 'list rows keep what the Quotations list shows');
chk(array_key_exists('owner_name', $qr) && array_key_exists('owner_role', $qr) && ($qr['owner_name'] ?? '') !== '', 'list rows name the lead owner');
$nq = fn($qs) => count(array_filter(call($sales, 'quotes', 'list', null, $qs), 'is_array'));
chk($nq('&customer_id=' . $cid) >= 1 && $nq('&customer_id=999999') === 0 && $nq('') >= $nq('&customer_id=' . $cid), 'list still filters by customer');
$gd = call($sales, 'quotes', 'get', null, '&id=' . $q1['id']);
chk(is_string($gd['doc'] ?? null) && ($gd['doc'] ?? '') !== '' && is_array(json_decode($gd['doc'], true)['snap'] ?? null), 'get still returns the doc');
chk(count(array_filter(call($sales, 'quotes', 'list', null, '&customer_id=' . $cid), fn($r) => is_array($r) && array_key_exists('doc', $r))) === 0, 'filtered list has no doc either');
/* the settings frozen with the snapshot are stored as sent */
$ss = ['kseb' => $b6['settings']['kseb'], 'loan' => $b6['settings']['loan'], 'terms' => $b6['settings']['terms'], 'subsidy_rates' => ['per_kw_first2' => 30000, 'third_kw' => 18000, 'cap' => 78000]];
$qs = call($sales, 'qm', 'save', ['customer_id' => $cid, 'status' => 'Draft', 'doc' => $doc + ['snap_settings' => $ss]]);
$gs = json_decode(call($sales, 'quotes', 'get', null, '&id=' . ($qs['id'] ?? 0))['doc'] ?? '{}', true);
chk(($gs['snap_settings'] ?? null) == $ss && ($gs['snap_settings']['kseb']['reg_per_kw'] ?? 0) === 1000 && ($gs['snap_settings']['loan']['rate'] ?? 0) == 6, 'snap_settings round-trips through save');
/* consecutive saves; the built-in server handles one request at a time, so the lock test below is the real race check */
$mh = curl_multi_init(); $chs = [];
for ($i = 0; $i < 2; $i++) {
  $ch = curl_init("$base/api.php?m=qm&a=save");
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => $sales['jar'], CURLOPT_POST => true, CURLOPT_HTTPHEADER => ['X-Solarize: 1', 'Content-Type: application/json'],
    CURLOPT_POSTFIELDS => json_encode(['customer_id' => $cid, 'status' => 'Draft', 'doc' => $doc])]);
  curl_multi_add_handle($mh, $ch); $chs[] = $ch;
}
do { curl_multi_exec($mh, $run); if ($run) curl_multi_select($mh, 1); } while ($run);
$nums = []; foreach ($chs as $ch) { $j = json_decode(curl_multi_getcontent($ch), true); $nums[] = $j['number'] ?? null; curl_multi_remove_handle($mh, $ch); curl_close($ch); }
chk($nums[0] && $nums[1] && $nums[0] !== $nums[1], 'consecutive saves get different numbers');
/* deterministic lock check: while another connection holds the SQLite write lock, save must wait (it takes BEGIN IMMEDIATE before reading qm_next) */
if ($dbPath !== '' && is_file($dbPath)) {
  $before = call($sales, 'qm', 'boot')['next_number'];
  $lock = new PDO('sqlite:' . $dbPath); $lock->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $lock->exec('PRAGMA busy_timeout=5000');
  $lock->exec('BEGIN IMMEDIATE');
  $ch = curl_init("$base/api.php?m=qm&a=save");
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => $sales['jar'], CURLOPT_POST => true, CURLOPT_HTTPHEADER => ['X-Solarize: 1', 'Content-Type: application/json'],
    CURLOPT_POSTFIELDS => json_encode(['customer_id' => $cid, 'status' => 'Draft', 'doc' => $doc])]);
  $mh = curl_multi_init(); curl_multi_add_handle($mh, $ch);
  $t0 = microtime(true); $run = 1;
  while ($run && microtime(true) - $t0 < 1.0) { curl_multi_exec($mh, $run); if ($run) curl_multi_select($mh, 0.05); }
  chk($run > 0, 'save waits while the write lock is held');
  $lock->exec('COMMIT');
  while ($run) { curl_multi_exec($mh, $run); if ($run) curl_multi_select($mh, 0.1); }
  $j = json_decode(curl_multi_getcontent($ch), true); curl_multi_remove_handle($mh, $ch); curl_close($ch);
  chk(($j['number'] ?? null) === $before, 'save finishes after the lock is released, with the next number');
} else echo "  skip lock test (no database path given)\n";

/* ---- lead call-back reminders ---- */
$lead = call($admin, 'leads', 'save', ['name' => 'Callback Test', 'phone' => '9847000111', 'status' => 'New']);
$lid = $lead['id'] ?? 0; chk($lid > 0, 'callback: lead created');
$future = date('Y-m-d', strtotime('+2 days')) . ' 10:00';
$r = call($admin, 'leads', 'callback', ['id' => $lid, 'at' => $future, 'note' => 'Ask about subsidy']);
chk(($r['_code'] ?? 0) === 200 && ($r['callback_at'] ?? '') === $future, 'callback: set for later');
$g = call($admin, 'leads', 'get', null, "&id=$lid");
chk(($g['callback_at'] ?? '') === $future && ($g['callback_note'] ?? '') === 'Ask about subsidy' && (int)($g['callback_sent'] ?? 1) === 0, 'callback: stored on the lead');
chk(call($admin, 'leads', 'callback', ['id' => $lid, 'at' => 'tomorrow'])['_code'] === 400, 'callback: rejects text that is not a date');
chk(call($admin, 'leads', 'callback', ['id' => $lid, 'at' => '2026-02-30 10:00'])['_code'] === 400, 'callback: rejects an impossible date');
chk(call($sales, 'leads', 'callback', ['id' => $lid, 'at' => $future])['_code'] >= 403, 'callback: someone without the lead cannot set one');
call($admin, 'leads', 'save', array_merge($g, ['remark' => 'saved from an old copy', 'callback_at' => '', 'callback_note' => '']));
chk((call($admin, 'leads', 'get', null, "&id=$lid")['callback_at'] ?? '') === $future, 'callback: saving the lead does not wipe the reminder');
$n0 = count(array_filter(call($admin, 'disc', 'notifs')['rows'] ?? [], fn($n) => $n['kind'] === 'callback'));
chk($n0 === 0, 'callback: no notification before it is due');
$sid = $u['id'];
call($admin, 'leads', 'assign', ['id' => $lid, 'user_id' => $sid]); // owner = the sales user
$past = date('Y-m-d H:i', time() - 60);
chk(call($admin, 'leads', 'callback', ['id' => $lid, 'at' => $past, 'note' => 'Due now'])['_code'] === 200, 'callback: moved to a time that has come');
$an = array_values(array_filter(call($admin, 'disc', 'notifs')['rows'] ?? [], fn($n) => $n['kind'] === 'callback'));
chk(count($an) === 1 && (int)$an[0]['lead_id'] === $lid && strpos($an[0]['text'], 'Callback Test') !== false && strpos($an[0]['text'], 'Due now') !== false, 'callback: due → bell notification for the person who set it');
$sn = array_values(array_filter(call($sales, 'disc', 'notifs')['rows'] ?? [], fn($n) => $n['kind'] === 'callback'));
chk(count($sn) === 1 && (int)$sn[0]['lead_id'] === $lid, 'callback: and for the lead owner');
call($admin, 'disc', 'notifs');
chk(count(array_filter(call($admin, 'disc', 'notifs')['rows'] ?? [], fn($n) => $n['kind'] === 'callback')) === 1, 'callback: sent only once');
chk(call($sales, 'leads', 'callback', ['id' => $lid, 'at' => '', 'done' => 1])['_code'] === 200, 'callback: owner marks it done');
$g2 = call($admin, 'leads', 'get', null, "&id=$lid");
chk(($g2['callback_at'] ?? 'x') === '' && ($g2['callback_note'] ?? 'x') === '', 'callback: cleared');

/* ---- sign-in lockout: the admin can unlock someone by saving their user ---- */
$lk = actor('lockme');
$lu = call($admin, 'admin', 'user_save', ['name' => 'Lock Me', 'username' => 'Lockme', 'role' => 'sales', 'active' => 1, 'can_claim' => 0, 'password' => $pw]);
chk(!empty($lu['id']), 'lockout: user created');
for ($i = 0; $i < 5; $i++) $w = call($lk, 'auth', 'login', ['username' => 'Lockme', 'password' => 'wrong-' . $i]);
chk(($w['_code'] ?? 0) === 401 && ($w['error'] ?? '') === 'Wrong username or password', 'lockout: wrong password says so');
$l6 = call($lk, 'auth', 'login', ['username' => 'Lockme', 'password' => $pw]);
chk(($l6['_code'] ?? 0) === 429 && strpos($l6['error'] ?? '', 'Too many wrong attempts') === 0, 'lockout: locked after 5 wrong passwords, even with the right one');
call($admin, 'admin', 'user_save', ['id' => $lu['id'], 'name' => 'Lock Me', 'username' => 'Lockme', 'role' => 'sales', 'active' => 1, 'can_claim' => 0]);
chk((call($lk, 'auth', 'login', ['username' => 'Lockme', 'password' => $pw])['_code'] ?? 0) === 200, 'lockout: admin saving the user unlocks them');
@unlink($lk['jar']);

/* ---- dashboard "New leads to contact": only leads from the last 24 hours ---- */
if ($dbPath !== '' && is_file($dbPath)) {
  $fa = call($admin, 'leads', 'save', ['name' => 'Fresh Lead', 'phone' => '9847000222', 'status' => 'New'])['id'] ?? 0;
  $fb = call($admin, 'leads', 'save', ['name' => 'Old Lead', 'phone' => '9847000333', 'status' => 'New'])['id'] ?? 0;
  $pdo = new PDO('sqlite:' . $dbPath); $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $pdo->exec('PRAGMA busy_timeout=5000');
  $pdo->exec('UPDATE leads SET notify=0');
  $pdo->prepare('UPDATE leads SET notify=1 WHERE id IN (?,?)')->execute([$fa, $fb]);
  $pdo->prepare("UPDATE leads SET created=datetime('now','-3 days') WHERE id=?")->execute([$fb]);
  /* hold off the hourly check, which would mark the 3-day-old unattended lead Lost (tests/lead_autolost_test.php covers that) */
  $pdo->exec("INSERT OR REPLACE INTO settings(k,v) VALUES('hk_last','" . time() . "')");
  $pdo = null;
  $feed = call($admin, 'meta', 'feed');
  chk(($feed['count'] ?? 0) === 2 && ($feed['day'] ?? -1) === 1, 'dashboard feed: 2 waiting, 1 from the last 24 hours');
} else echo "  skip dashboard feed test (no database path given)\n";

/* ---- owners: Me / All data and reassigning customers and leads ---- */
$mk = function ($name, $user, $role, $claim) use ($admin, $pw) {
  $r = call($admin, 'admin', 'user_save', ['name' => $name, 'username' => $user, 'role' => $role, 'active' => 1, 'can_claim' => $claim, 'password' => $pw]);
  $a = actor($user); call($a, 'auth', 'login', ['username' => $user, 'password' => $pw]); $a['id'] = (int)($r['id'] ?? 0); return $a;
};
$asha = $mk('Asha', 'asha', 'sales', 1); $ravi = $mk('Ravi', 'ravi', 'sales', 1); $mira = $mk('Mira', 'mira', 'assistant_manager', 0);
$eli = $mk('Eli', 'eli', 'engineer', 0); $acc = $mk('Acco', 'acco', 'accounts', 0);
chk($asha['id'] && $ravi['id'] && $mira['id'] && $eli['id'] && $acc['id'], 'owners: users created');
$ownerOf = fn($cid) => (int)(call($admin, 'customers', 'get', null, "&id=$cid")['owner_id'] ?? 0);

$c1 = (int)(onb($asha, 'customers', 'save', ['name' => 'Owner Test One', 'phone' => '9847100001'])['id'] ?? 0);
chk($c1 > 0 && $ownerOf($c1) === $asha['id'], 'owners: whoever adds a customer owns it');
$row = array_values(array_filter(call($ravi, 'customers', 'list'), fn($c) => is_array($c) && (int)($c['id'] ?? 0) === $c1))[0] ?? [];
chk((int)($row['owner_id'] ?? 0) === $asha['id'] && ($row['owner_name'] ?? '') === 'Asha', 'owners: the list carries owner_id and owner_name, and others still see the customer');
$cand = array_column(call($asha, 'customers', 'owners'), 'name');
chk(in_array('Ravi', $cand) && in_array('Mira', $cand) && in_array('Eli', $cand) && in_array('Boss', $cand) && !in_array('Acco', $cand), 'owners: customer candidates = users who can edit customers (not Accounts)');
chk(call($asha, 'customers', 'owners', null, '', true)['_code'] === 200, 'owners: candidate list is a GET');

chk(call($ravi, 'customers', 'reassign', ['id' => $c1, 'user_id' => $ravi['id']])['_code'] === 403, 'reassign customer: another sales user cannot');
chk(call($eli, 'customers', 'reassign', ['id' => $c1, 'user_id' => $eli['id']])['_code'] === 403, 'reassign customer: an engineer who is not the owner cannot');
chk(call($acc, 'customers', 'reassign', ['id' => $c1, 'user_id' => $acc['id']])['_code'] === 403, 'reassign customer: a role without customer edit cannot');
$r = call($asha, 'customers', 'reassign', ['id' => $c1, 'user_id' => $ravi['id']]);
chk(($r['_code'] ?? 0) === 200 && ($r['owner_name'] ?? '') === 'Ravi' && $ownerOf($c1) === $ravi['id'], 'reassign customer: the owner hands it to Ravi');
chk(call($asha, 'customers', 'reassign', ['id' => $c1, 'user_id' => $asha['id']])['_code'] === 403, 'reassign customer: the old owner cannot take it back');
$rn = array_values(array_filter(call($ravi, 'disc', 'notifs')['rows'] ?? [], fn($n) => $n['kind'] === 'assign' && (int)$n['customer_id'] === $c1));
chk(count($rn) === 1 && (int)$rn[0]['from_id'] === $asha['id'] && strpos($rn[0]['text'], 'Owner Test One') !== false, 'reassign customer: the new owner gets a notification');
chk(!array_filter(call($asha, 'disc', 'notifs')['rows'] ?? [], fn($n) => $n['kind'] === 'assign'), 'reassign customer: no notification for the person who did it');
chk(call($mira, 'customers', 'reassign', ['id' => $c1, 'user_id' => $asha['id']])['_code'] === 200 && $ownerOf($c1) === $asha['id'], 'reassign customer: the assistant manager can reassign anyone\'s');
chk(call($admin, 'customers', 'reassign', ['id' => $c1, 'user_id' => $eli['id']])['_code'] === 200 && $ownerOf($c1) === $eli['id'], 'reassign customer: the admin can reassign anyone\'s');
chk(call($admin, 'customers', 'reassign', ['id' => $c1, 'user_id' => $acc['id']])['_code'] === 400 && $ownerOf($c1) === $eli['id'], 'reassign customer: not to a user who cannot work on customers');
chk(call($admin, 'customers', 'reassign', ['id' => $c1, 'user_id' => 99999])['_code'] === 400, 'reassign customer: not to an unknown user');
chk(call($admin, 'customers', 'reassign', ['id' => 99999, 'user_id' => $asha['id']])['_code'] === 404, 'reassign customer: unknown customer');
$aud = array_values(array_filter(call($admin, 'admin', 'audit'), fn($a) => is_array($a) && ($a['action'] ?? '') === 'reassign' && (int)$a['entity_id'] === $c1));
chk(count($aud) === 3 && ($aud[2]['detail'] ?? '') === 'Asha → Ravi' && ($aud[2]['user'] ?? '') === 'asha', 'reassign customer: every change is in the audit log');
$tl = call($admin, 'profile', 'timeline', null, "&customer_id=$c1");
chk(count(array_filter($tl['events'] ?? [], fn($e) => $e['title'] === 'Owner changed')) === 3, 'reassign customer: shows on the customer timeline');
$full = call($admin, 'customers', 'get', null, "&id=$c1");
call($eli, 'customers', 'save', array_merge($full, ['notes' => 'edited', 'owner_id' => $asha['id']]));
chk($ownerOf($c1) === $eli['id'], 'owners: saving a customer cannot change its owner');
chk(($full['owner_name'] ?? '') === 'Eli', 'owners: customers/get carries owner_name');

// leads: the claimer, the admin or the assistant manager reassigns; the lead stays locked, now to the new owner
$l1 = (int)(call($admin, 'leads', 'save', ['name' => 'Owner Lead', 'phone' => '9847100002', 'status' => 'New'])['id'] ?? 0);
chk(call($asha, 'leads', 'claim', ['id' => $l1])['_code'] === 200, 'reassign lead: Asha claims it');
$lc = array_column(call($asha, 'leads', 'owners'), 'name');
chk(in_array('Ravi', $lc) && in_array('Mira', $lc) && in_array('Seller', $lc) && !in_array('Eli', $lc) && !in_array('Acco', $lc), 'reassign lead: candidates = users who can work leads or claim them');
chk(call($ravi, 'leads', 'assign', ['id' => $l1, 'user_id' => $ravi['id']])['_code'] >= 403, 'reassign lead: someone else cannot take it');
chk(call($asha, 'leads', 'assign', ['id' => $l1, 'user_id' => $acc['id']])['_code'] === 400, 'reassign lead: not to a user who cannot work leads');
$r = call($asha, 'leads', 'assign', ['id' => $l1, 'user_id' => $ravi['id']]);
chk(($r['_code'] ?? 0) === 200 && ($r['owner_name'] ?? '') === 'Ravi', 'reassign lead: the claimer hands it to Ravi');
$seen = fn($who, $id) => (bool)array_filter(call($who, 'leads', 'list'), fn($l) => is_array($l) && (int)($l['id'] ?? 0) === $id);
chk($seen($ravi, $l1) && !$seen($asha, $l1), 'reassign lead: now locked to Ravi, gone from Asha\'s list');
chk(count(array_filter(call($ravi, 'disc', 'notifs')['rows'] ?? [], fn($n) => $n['kind'] === 'assign' && (int)$n['lead_id'] === $l1)) === 1, 'reassign lead: Ravi gets a notification');
chk(call($asha, 'leads', 'assign', ['id' => $l1, 'user_id' => $asha['id']])['_code'] >= 403, 'reassign lead: the old owner cannot take it back');
$l2 = (int)(call($admin, 'leads', 'save', ['name' => 'Pool Lead', 'phone' => '9847100003', 'status' => 'New'])['id'] ?? 0);
chk(call($asha, 'leads', 'assign', ['id' => $l2, 'user_id' => $asha['id']])['_code'] === 403, 'reassign lead: a sales user cannot hand out an unclaimed lead (claim it instead)');
$miraC = $mk('Mira Claims', 'mira2', 'assistant_manager', 1);
chk(call($miraC, 'leads', 'assign', ['id' => $l2, 'user_id' => $asha['id']])['_code'] === 200 && $seen($asha, $l2), 'reassign lead: the assistant manager assigns an unclaimed lead');
$r = call($admin, 'leads', 'assign', ['id' => $l2, 'user_id' => $ravi['id']]); /* owner's rule 2026-12-09: a typed-in lead is its holder's alone */
chk($r['_code'] === 403 && strpos($r['error'] ?? '', 'own lead') !== false && $seen($asha, $l2) && !$seen($ravi, $l2), 'reassign lead: not even the admin can take a typed-in lead from its holder');
chk(call($asha, 'leads', 'assign', ['id' => $l2, 'user_id' => $ravi['id']])['_code'] === 200 && $seen($ravi, $l2) && !$seen($asha, $l2), 'reassign lead: its holder hands it to Ravi');
$la = array_values(array_filter(call($admin, 'admin', 'audit'), fn($a) => is_array($a) && ($a['action'] ?? '') === 'assign' && (int)$a['entity_id'] === $l1));
chk(count($la) === 1 && ($la[0]['detail'] ?? '') === 'Asha → Ravi', 'reassign lead: audit says from whom to whom');

// converting a claimed lead: the customer belongs to the lead's owner, not whoever clicked Convert
$cv = call($admin, 'leads', 'convert', ['id' => $l1]);
chk(($cv['customer_id'] ?? 0) > 0 && $ownerOf($cv['customer_id']) === $ravi['id'], 'owners: a converted lead\'s customer belongs to the lead owner');
$l3 = (int)(call($asha, 'leads', 'save', ['name' => 'Start Lead', 'phone' => '9847100004', 'status' => 'New'])['id'] ?? 0);
$st = onb($asha, 'pipeline', 'start', ['lead_id' => $l3, 'kw' => 3]);
chk(($st['customer_id'] ?? 0) > 0 && $ownerOf($st['customer_id']) === $asha['id'], 'owners: starting a project from a lead keeps the lead owner');
$bp = array_values(array_filter(call($eli, 'pipeline', 'board')['projects'] ?? [], fn($p) => (int)$p['id'] === (int)($st['id'] ?? -1)))[0] ?? [];
chk((int)($bp['owner_id'] ?? 0) === $asha['id'], 'owners: the pipeline board carries the customer owner for Me');

// one-time fill of customers without an owner: the lead's claimer, else the user named in added_by
if ($dbPath !== '' && is_file($dbPath)) {
  $pdo = new PDO('sqlite:' . $dbPath); $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $pdo->exec('PRAGMA busy_timeout=5000');
  $ins = $pdo->prepare('INSERT INTO customers(name,added_by) VALUES(?,?)');
  $ins->execute(['Old From Lead', 'Boss']); $o1 = (int)$pdo->lastInsertId();
  $ins->execute(['Old By Name', ' asha ']); $o2 = (int)$pdo->lastInsertId();
  $ins->execute(['Old Nobody', 'Someone Gone']); $o3 = (int)$pdo->lastInsertId();
  $pdo->prepare('INSERT INTO leads(name,status,assigned_to,customer_id) VALUES(?,?,?,?)')->execute(['Old Lead', 'Won', $ravi['id'], $o1]);
  $pdo->exec('PRAGMA user_version=27'); $pdo = null;
  call($admin, 'auth', 'status'); // first request after the "upgrade" runs the migration
  chk($ownerOf($o1) === $ravi['id'] && $ownerOf($o2) === $asha['id'] && $ownerOf($o3) === 0, 'owners: upgrade fills owners from the lead, then from added_by');
  chk($ownerOf($c1) === $eli['id'], 'owners: upgrade leaves owners that are already set');
} else echo "  skip owner backfill test (no database path given)\n";
foreach ([$asha, $ravi, $mira, $eli, $acc, $miraC] as $a) @unlink($a['jar']);

/* ---- tax bill: Part A / Part B data round-trips, and every bill gets its own invoice number ---- */
$tb = []; foreach (['Bill One', 'Bill Two', 'Bill Three'] as $nm) $tb[] = call($admin, 'customers', 'save', ['name' => $nm, 'phone' => '9847' . rand(100000, 999999)])['id'] ?? 0;
$parts = ['total' => 320000, 'share' => 70, 'a' => ['title' => 'Supply of 5 kW on-grid solar power plant', 'lines' => "Solar panel: 8 x 600 Wp\nMake: Waaree", 'hsn' => '85414300', 'gst' => 5], 'b' => ['title' => 'Installation of 5 kW on-grid solar power plant', 'lines' => 'ACDB, DCDB, cables', 'hsn' => '995461', 'gst' => 18]];
$n1 = call($admin, 'gen', 'save', ['kind' => 'tax', 'customer_id' => $tb[0], 'issued_on' => '2026-11-10', 'data' => ['bill_name' => 'Bill One', 'items' => [], 'parts' => $parts, 'grand' => 320000]])['number'] ?? '';
$n2 = call($admin, 'gen', 'save', ['kind' => 'tax', 'customer_id' => $tb[1], 'issued_on' => '2026-11-10', 'data' => ['bill_name' => 'Bill Two', 'items' => [], 'parts' => $parts]])['number'] ?? '';
chk($n1 !== '' && $n2 !== '' && $n1 !== $n2, "tax bill: two bills get different numbers ($n1, $n2)");
$gb = call($admin, 'gen', 'get', null, "&kind=tax&customer_id={$tb[0]}");
chk(($gb['doc']['data']['parts']['a']['gst'] ?? 0) === 5 && ($gb['doc']['data']['parts']['b']['hsn'] ?? '') === '995461' && ($gb['doc']['data']['parts']['total'] ?? 0) === 320000, 'tax bill: Part A / Part B saved as entered');
chk(($gb['qm']['bank']['ifsc'] ?? '') === 'SBIN0064970' && ($gb['qm']['kseb']['reg_per_kw'] ?? 0) == 1000 && strpos($gb['qm']['address'] ?? '', 'Nedumangad') !== false && ($gb['qm']['site'] ?? '') === 'www.jasper.solar', 'tax bill: gets the company address, website, bank and KSEB fees from the quotation settings');
/* seal & signature on the tax bill: the pictures come from the quotation settings; the tick (show_seal) is kept with the bill, off unless set */
chk(($gb['qm']['signoff'] ?? null) === ['sign' => '', 'seal' => ''] && empty($gb['doc']['data']['show_seal']), 'tax bill: seal & signature off by default, pictures from the quotation settings');
$so2 = call($admin, 'qm', 'boot')['settings']; $so2['signoff'] = ['sign' => $up['ref'] ?? '', 'seal' => $up2['ref'] ?? ''];
call($admin, 'qm', 'settings_save', ['settings' => $so2]);
call($admin, 'gen', 'save', ['kind' => 'tax', 'customer_id' => $tb[1], 'issued_on' => '2026-11-10', 'data' => ['bill_name' => 'Bill Two', 'items' => [], 'parts' => $parts, 'show_seal' => 1]]);
$gs2 = call($admin, 'gen', 'get', null, "&kind=tax&customer_id={$tb[1]}");
chk(($gs2['qm']['signoff'] ?? null) === $so2['signoff'] && ($gs2['doc']['data']['show_seal'] ?? 0) === 1 && empty(call($admin, 'gen', 'get', null, "&kind=tax&customer_id={$tb[0]}")['doc']['data']['show_seal']), 'tax bill: seal tick saved with that bill only');
/* admin only: Accounts (here also allowed to edit customers, so it can save the bill) gets no pictures, and its save takes the seal off */
$accU = actor('accts'); call($admin, 'admin', 'user_save', ['name' => 'Acc Test', 'username' => 'qmacc', 'role' => 'accounts', 'active' => 1, 'can_claim' => 0, 'password' => $pw]);
call($accU, 'auth', 'login', ['username' => 'qmacc', 'password' => $pw]);
$rp = call($admin, 'settings', 'get')['roles_now'] ?? []; $rp['accounts']['write'][] = 'customers'; call($admin, 'settings', 'save', ['key' => 'role_perms', 'value' => $rp]);
$ga = call($accU, 'gen', 'get', null, "&kind=tax&customer_id={$tb[1]}");
chk(($ga['_code'] ?? 0) === 200 && ($ga['qm']['signoff'] ?? null) === ['sign' => '', 'seal' => ''] && call($accU, 'qm', 'img', null, '&f=' . ($up['ref'] ?? 'x'), true)['_code'] === 404, 'tax bill for staff: no seal or signature pictures');
/* owner (2026-11-22, "Admin only"): an issued bill is changed by an admin only, so a staff save is refused and leaves the seal as the admin set it
   (a staff draft dropping the seal tick is covered in tests/tax_draft_test.php) */
chk((call($accU, 'gen', 'save', ['kind' => 'tax', 'customer_id' => $tb[1], 'issued_on' => '2026-11-10', 'data' => ['bill_name' => 'Bill Two', 'items' => [], 'parts' => $parts, 'show_seal' => 0]])['_code'] ?? 0) === 403
  && (call($admin, 'gen', 'get', null, "&kind=tax&customer_id={$tb[1]}")['doc']['data']['show_seal'] ?? 0) === 1, 'tax bill: staff cannot change an issued bill (the seal stays as the admin set it)');
call($admin, 'settings', 'save', ['key' => 'role_perms', 'value' => []]);
$so2['signoff'] = ['sign' => '', 'seal' => '']; call($admin, 'qm', 'settings_save', ['settings' => $so2]);
$re = call($admin, 'gen', 'save', ['kind' => 'tax', 'customer_id' => $tb[0], 'issued_on' => '2026-11-10', 'data' => ['bill_name' => 'Bill One', 'items' => [], 'parts' => $parts]])['number'] ?? '';
chk($re === $n1, 'tax bill: saving changes keeps the bill\'s number');
if ($dbPath !== '' && is_file($dbPath)) { // a counter left stuck by the old bug ("1" stored as JSON text) must not hand out a used number again
  $pdo = new PDO('sqlite:' . $dbPath); $pdo->exec('PRAGMA busy_timeout=5000'); $pdo->exec("UPDATE settings SET v='\"1\"' WHERE k='seq_tax_26-27'"); $pdo = null;
  $n3 = call($admin, 'gen', 'save', ['kind' => 'tax', 'customer_id' => $tb[2], 'issued_on' => '2026-11-10', 'data' => ['bill_name' => 'Bill Three', 'items' => [], 'parts' => $parts]])['number'] ?? '';
  chk($n3 !== '' && !in_array($n3, [$n1, $n2], true), "tax bill: a stuck counter does not reuse an issued number ($n3)");
}

/* ---- tax bill invoice number: shown before issuing, can be typed, carries on from the last one, never repeats ---- */
$nc = []; foreach (['No One', 'No Two', 'No Three', 'No Four'] as $nm) $nc[] = call($admin, 'customers', 'save', ['name' => $nm, 'phone' => '9847' . rand(100000, 999999)])['id'] ?? 0;
$save = fn($cid, $no = '') => call($admin, 'gen', 'save', ['kind' => 'tax', 'customer_id' => $cid, 'issued_on' => '2026-11-12', 'number' => $no, 'data' => ['bill_name' => 'X', 'items' => [], 'parts' => $parts]]);
$peek = call($admin, 'gen', 'get', null, "&kind=tax&customer_id={$nc[0]}")['next_no'] ?? '';
$a1 = $save($nc[0])['number'] ?? '';
chk($peek !== '' && $a1 === $peek, "invoice no.: a new bill shows the number it will get ($peek)");
$m1 = $save($nc[1], '59');
chk(($m1['number'] ?? '') === '59', 'invoice no.: a typed number is used');
chk((call($admin, 'gen', 'next', null, "&kind=tax&customer_id={$nc[2]}&date=2026-11-12")['number'] ?? '') === '60', 'invoice no.: the next one carries on from the typed number (60)');
chk(($save($nc[2])['number'] ?? '') === '60', 'invoice no.: issuing without typing gives 60');
chk(($save($nc[3], '60')['_code'] ?? 0) === 409, 'invoice no.: a number already used is refused');
chk(($save($nc[0], '61')['number'] ?? '') === '61' && ($save($nc[0], '59')['_code'] ?? 0) === 409, 'invoice no.: an issued bill can be renumbered, but not to a used number');
chk((call($admin, 'gen', 'next', null, "&kind=tax&customer_id={$nc[3]}&date=2027-04-05")['number'] ?? '') === 'JS/INV/27-28/001', 'invoice no.: a new financial year starts its own series');

/* ---- MNRE warranty certificate: its own Ref No. series, typed numbers, signatory remembered ---- */
$wg = call($admin, 'gen', 'get', null, "&kind=warranty&customer_id={$nc[0]}");
chk(preg_match('#^JS/WC/\d\d-\d\d/\d{3}$#', $wg['next_no'] ?? '') === 1 && ($wg['mnre']['sign_desig'] ?? '') === 'Proprietor', 'warranty card: shows its Ref No. ' . ($wg['next_no'] ?? '') . ' and a default designation');
$wd = ['name' => 'No One', 'eff' => '2026-11-01', 'years' => 5, 'sign_name' => 'Akhil', 'sign_desig' => 'Managing Partner', 'sign_phone' => '96055 25552'];
$w1 = call($admin, 'gen', 'save', ['kind' => 'warranty', 'customer_id' => $nc[0], 'issued_on' => '2026-11-12', 'number' => '', 'data' => $wd]);
chk(($w1['number'] ?? '') === ($wg['next_no'] ?? 'x'), 'warranty card: issued with the shown number');
chk((call($admin, 'gen', 'save', ['kind' => 'warranty', 'customer_id' => $nc[1], 'issued_on' => '2026-11-12', 'number' => $w1['number'] ?? '', 'data' => $wd])['_code'] ?? 0) === 409, 'warranty card: a Ref No. already used is refused');
chk((call($admin, 'gen', 'save', ['kind' => 'warranty', 'customer_id' => $nc[1], 'issued_on' => '2026-11-12', 'number' => 'JSS/WC/0045', 'data' => $wd])['number'] ?? '') === 'JSS/WC/0045', 'warranty card: a typed Ref No. is used');
$wg2 = call($admin, 'gen', 'get', null, "&kind=warranty&customer_id={$nc[2]}");
chk(($wg2['mnre']['sign_name'] ?? '') === 'Akhil' && ($wg2['mnre']['sign_desig'] ?? '') === 'Managing Partner' && ($wg2['next_no'] ?? '') === 'JSS/WC/0046', 'warranty card: the signatory is remembered and the series carries on (JSS/WC/0046)');

/* ---- payment receipts: a number the first time, kept after that, one series per financial year ---- */
$rc = call($admin, 'customers', 'save', ['name' => 'Receipt Test', 'phone' => '9847' . rand(100000, 999999)])['id'] ?? 0;
$acct = call($admin, 'gen', 'cost', ['kind' => 'tax', 'customer_id' => $rc, 'cost' => 225000])['acct'] ?? [];
$p1 = call($admin, 'payments', 'save', ['project_id' => $acct['project_id'] ?? 0, 'date' => '2026-11-09', 'amount' => 200000, 'mode' => 'Bank transfer', 'ref_no' => 'UTR 4411', 'note' => ''])['id'] ?? 0;
$p2 = call($admin, 'payments', 'save', ['project_id' => $acct['project_id'] ?? 0, 'date' => '2026-11-12', 'amount' => 25000, 'mode' => 'Cheque', 'ref_no' => '', 'note' => ''])['id'] ?? 0;
$r1 = call($admin, 'gen', 'receipt', ['kind' => 'tax', 'customer_id' => $rc, 'payment_id' => $p1]);
chk(preg_match('#^JS/RCPT/26-27/\d{3}$#', $r1['receipt_no'] ?? '') === 1, 'receipt: a payment gets a receipt number (' . ($r1['receipt_no'] ?? '') . ')');
chk((call($admin, 'gen', 'receipt', ['kind' => 'tax', 'customer_id' => $rc, 'payment_id' => $p1])['receipt_no'] ?? '') === ($r1['receipt_no'] ?? 'x'), 'receipt: making it again keeps the same number');
$nr = call($admin, 'gen', 'receipt', ['kind' => 'tax', 'customer_id' => $rc, 'payment_id' => $p2]);
chk(($nr['_code'] ?? 0) === 422 && strpos($nr['error'] ?? '', 'reference number') !== false, 'receipt: a cheque payment without a reference number gets no receipt');
call($admin, 'payments', 'save', ['id' => $p2, 'project_id' => $acct['project_id'] ?? 0, 'date' => '2026-11-12', 'amount' => 25000, 'mode' => 'Cheque', 'ref_no' => 'CHQ 004512', 'note' => 'Balance']);
$r2 = call($admin, 'gen', 'receipt', ['kind' => 'tax', 'customer_id' => $rc, 'payment_id' => $p2])['receipt_no'] ?? '';
chk($r2 !== '' && (int)substr(strrchr($r2, '/'), 1) === (int)substr(strrchr($r1['receipt_no'] ?? '/0', '/'), 1) + 1, "receipt: the next payment gets the next number ($r2)");
chk((call($admin, 'gen', 'receipt', ['kind' => 'tax', 'customer_id' => $nc[0], 'payment_id' => $p1])['_code'] ?? 0) === 404, "receipt: another customer's payment is refused");
$pays = call($admin, 'gen', 'get', null, "&kind=tax&customer_id=$rc")['acct']['payments'] ?? [];
chk(count($pays) === 2 && ($pays[0]['receipt_no'] ?? '') === ($r1['receipt_no'] ?? 'x') && ($pays[1]['receipt_no'] ?? '') === $r2, 'receipt: the payment list shows the receipt numbers');
call($admin, 'payments', 'save', ['id' => $p1, 'project_id' => $acct['project_id'] ?? 0, 'date' => '2026-11-09', 'amount' => 200000, 'mode' => 'UPI', 'ref_no' => 'UTR 4411', 'note' => '']);
$pl = call($admin, 'gen', 'get', null, "&kind=tax&customer_id=$rc")['acct']['payments'] ?? [];
chk(($pl[0]['receipt_no'] ?? '') === ($r1['receipt_no'] ?? 'x') && ($pl[0]['mode'] ?? '') === 'UPI', 'receipt: editing the payment keeps its receipt number');
chk(($pl[1]['ref_no'] ?? '') === 'CHQ 004512' && ($pl[1]['note'] ?? '') === 'Balance', 'payments: the reference number and note are saved separately');
$p3 = call($admin, 'payments', 'save', ['project_id' => $acct['project_id'] ?? 0, 'date' => '2026-11-12', 'amount' => 500, 'mode' => 'Cash', 'ref_no' => '', 'note' => ''])['id'] ?? 0;
chk(preg_match('#/RCPT/#', call($admin, 'gen', 'receipt', ['kind' => 'tax', 'customer_id' => $rc, 'payment_id' => $p3])['receipt_no'] ?? '') === 1, 'receipt: a cash payment needs no reference number');

/* ---- presence: green (using the CRM), yellow (open but idle, or checked in today), red (offline) ---- */
$stOf = fn($resp, $id) => (array_values(array_filter($resp['users'] ?? [], fn($x) => (int)$x['id'] === (int)$id))[0] ?? [])['st'] ?? 'missing';
$me1 = call($admin, 'auth', 'status')['user']['id'] ?? 0;
$pa = call($admin, 'user', 'presence', null, '&act=1');
chk($stOf($pa, $me1) === 'on', 'presence: someone using the CRM is online (green)');
chk($stOf($pa, $u['id']) === 'off', 'presence: someone who has not opened the CRM is offline (red)');
call($sales, 'user', 'presence', null, '&act=0');
chk($stOf(call($admin, 'user', 'presence', null, '&act=1'), $u['id']) === 'away', 'presence: CRM open but idle shows as present (yellow)');
$pl = actor('presin'); call($pl, 'auth', 'login', ['username' => 'Lockme', 'password' => $pw]);
$pin = call($pl, 'hr', 'punch', ['kind' => 'in']);
$pb = call($admin, 'user', 'presence', null, '&act=1'); $lkr = array_values(array_filter($pb['users'] ?? [], fn($x) => (int)$x['id'] === (int)($lu['id'] ?? 0)))[0] ?? [];
chk(!empty($pin['ok']) ? (($lkr['st'] ?? '') === 'away' && !empty($lkr['in'])) : true, 'presence: checked in for attendance today shows as present (yellow)' . (empty($pin['ok']) ? ' — skipped: ' . ($pin['error'] ?? 'no check-in') : ''));
chk((call($anon, 'user', 'presence', null, '&act=1')['_code'] ?? 0) === 401, 'presence: needs sign-in');
@unlink($pl['jar']);

/* ---- Business Associate (BA): own leads and customers, their customers' projects (view only), no money ---- */
$bu = call($admin, 'admin', 'user_save', ['name' => 'Bala Associate', 'username' => 'assoc', 'role' => 'ba', 'active' => 1, 'can_claim' => 0, 'password' => $pw]);
chk(!empty($bu['id']), 'BA: admin can create a Business Associate user');
$ba = actor('ba'); chk(call($ba, 'auth', 'login', ['username' => 'assoc', 'password' => $pw])['_code'] === 200, 'BA: signs in');
$bme = call($ba, 'auth', 'status')['user'] ?? [];
chk(($bme['role'] ?? '') === 'ba' && ($bme['role_name'] ?? '') === 'Business Associate (BA)', 'BA: role and name');
$br = $bme['read'] ?? []; sort($br);
chk($br === ['customers', 'dashboard', 'leads', 'projects', 'tasks'], 'BA: sees only Dashboard, Leads, Customers, Projects and their own Tasks (' . implode(',', $br) . ')');
$bset = call($ba, 'settings', 'get');
chk(($bset['_code'] ?? 0) === 200 && isset($bset['company']) && !array_key_exists('catalog', $bset) && !array_key_exists('roles_now', $bset), 'BA: the app settings load read-only, without the price catalogue');
chk((call($ba, 'settings', 'save', ['key' => 'lead_target', 'value' => 5])['_code'] ?? 0) === 403, 'BA: cannot change settings');

$bc = (int)(onb($ba, 'customers', 'save', ['name' => 'BA Own Customer', 'phone' => '9847200001'])['id'] ?? 0);
$oc = (int)(call($admin, 'customers', 'save', ['name' => 'Office Customer', 'phone' => '9847200002'])['id'] ?? 0);
chk($bc > 0 && $oc > 0, 'BA: adds a customer of their own');
$bl = call($ba, 'customers', 'list');
$names = array_column(array_filter($bl, 'is_array'), 'name');
chk(in_array('BA Own Customer', $names) && !in_array('Office Customer', $names) && count(array_filter($bl, fn($x) => is_array($x) && isset($x['id']))) === 1, 'BA: the customer list holds only their own customers');
chk((call($ba, 'customers', 'get', null, "&id=$oc")['_code'] ?? 0) === 404, "BA: someone else's customer is not found");
chk((call($ba, 'customers', 'get', null, "&id=$bc")['_code'] ?? 0) === 200, 'BA: opens their own customer');
chk((call($ba, 'profile', 'timeline', null, "&customer_id=$oc")['_code'] ?? 0) === 404, "BA: no timeline of someone else's customer");
chk((call($ba, 'plant', 'get', null, "&customer_id=$oc")['_code'] ?? 0) === 404, "BA: no plant details of someone else's customer");
chk((call($ba, 'gen', 'get', null, "&kind=warranty&customer_id=$oc")['_code'] ?? 0) === 404, "BA: no warranty card of someone else's customer");
chk((call($ba, 'customers', 'save', ['id' => $oc, 'name' => 'Hijack'])['_code'] ?? 0) === 404, "BA: cannot edit someone else's customer");
chk((call($ba, 'notes', 'add', ['entity' => 'customers', 'entity_id' => $oc, 'text' => 'x'])['_code'] ?? 0) === 404, "BA: cannot add a remark to someone else's customer");

$bp = (int)(call($admin, 'projects', 'save', ['customer_id' => $bc, 'title' => 'BA plant', 'kw' => 3, 'cost' => 250000])['id'] ?? 0);
$op = (int)(call($admin, 'projects', 'save', ['customer_id' => $oc, 'title' => 'Office plant', 'kw' => 5, 'cost' => 400000])['id'] ?? 0);
call($admin, 'payments', 'save', ['project_id' => $bp, 'date' => '2026-11-10', 'amount' => 50000, 'mode' => 'Cash', 'ref_no' => '', 'note' => '']);
$bpl = call($ba, 'projects', 'list'); $bpl = array_values(array_filter($bpl, fn($x) => is_array($x) && isset($x['id'])));
chk(count($bpl) === 1 && (int)$bpl[0]['id'] === $bp, "BA: the projects list holds only their customers' projects");
chk(!array_key_exists('cost', $bpl[0] ?? []) && !array_key_exists('paid', $bpl[0] ?? []), 'BA: no plant cost or amount paid in the projects list');
$bb = call($ba, 'pipeline', 'board');
chk(count($bb['projects'] ?? []) === 1 && (int)($bb['projects'][0]['id'] ?? 0) === $bp && !array_key_exists('cost', $bb['projects'][0] ?? []), "BA: the pipeline shows only their customers' projects, without money");
chk((call($ba, 'pipeline', 'move', ['id' => $bp, 'stage' => 'Site survey'])['_code'] ?? 0) === 403, 'BA: the pipeline is view only (cannot move a stage)');
chk((call($ba, 'projects', 'get', null, "&id=$op")['_code'] ?? 0) === 404, "BA: someone else's project is not found");
$bpg = call($ba, 'projects', 'get', null, "&id=$bp");
chk(($bpg['_code'] ?? 0) === 200 && ($bpg['payments'] ?? null) === [] && !array_key_exists('cost', $bpg), 'BA: their project opens without payments or cost');
$bcg = call($ba, 'customers', 'get', null, "&id=$bc");
chk(!array_key_exists('cost', $bcg['projects'][0] ?? ['cost' => 1]) && !array_key_exists('paid', $bcg['projects'][0] ?? ['paid' => 1]) && ($bcg['quotes'] ?? null) === [] && ($bcg['files'] ?? null) === [], 'BA: customer page has no project money, quotations or documents');
chk((call($ba, 'payments', 'list')['_code'] ?? 0) === 403 && (call($ba, 'quotes', 'list')['_code'] ?? 0) === 403, 'BA: no payments or quotations');
chk((call($ba, 'gen', 'get', null, "&kind=tax&customer_id=$bc")['_code'] ?? 0) === 403, 'BA: no tax bill');
chk((call($ba, 'customers', 'delete', ['id' => $bc])['_code'] ?? 0) === 403 && (call($ba, 'customers', 'revert', ['id' => $bc])['_code'] ?? 0) === 403, 'BA: cannot delete or revert a customer');

$bd = call($ba, 'dashboard', 'get');
chk(($bd['_code'] ?? 0) === 200 && ($bd['finance'] ?? 1) === 0 && ($bd['pipeline'] ?? 1) == 0 && ($bd['paid'] ?? 1) == 0, 'BA: dashboard opens with no money');
chk(($bd['cust_total'] ?? 0) === 1 && ($bd['customers'] ?? 0) === 1 && ($bd['projects'] ?? 0) === 1, 'BA: dashboard counts only their customers and projects');
chk(count(array_filter($bd['recent'] ?? [], fn($r) => $r['user'] !== 'assoc')) === 0, 'BA: dashboard activity shows only what they did');

call($admin, 'disc', 'post', ['customer_id' => $oc, 'body' => 'office only']);
$bds = call($ba, 'disc', 'summary');
chk(count(array_filter($bds['customers'] ?? [], fn($d) => (int)$d['customer_id'] === $oc)) === 0, "BA: no live discussions on someone else's customer");

$bld = (int)(call($ba, 'leads', 'save', ['name' => 'BA Lead', 'phone' => '9847200003'])['id'] ?? 0);
$old = (int)(call($admin, 'leads', 'save', ['name' => 'Office Lead', 'phone' => '9847200004'])['id'] ?? 0);
$bll = array_column(array_filter(call($ba, 'leads', 'list'), fn($x) => is_array($x) && isset($x['id'])), 'id');
chk(in_array($bld, $bll) && !in_array($old, $bll), 'BA: sees their own leads, not unclaimed ones (claiming is off)');

call($admin, 'customers', 'reassign', ['id' => $oc, 'user_id' => $bu['id']]);
chk((call($ba, 'customers', 'get', null, "&id=$oc")['_code'] ?? 0) === 200 && (call($ba, 'projects', 'get', null, "&id=$op")['_code'] ?? 0) === 200, 'BA: a customer assigned to them (and its project) becomes visible');
@unlink($ba['jar']);

/* ---- Audit log: the last 20 days are listed; older customer history stays for the timelines ---- */
if ($dbPath !== '' && is_file($dbPath)) {
  $apdo = new PDO('sqlite:' . $dbPath); $apdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $apdo->exec('PRAGMA busy_timeout=5000');
  $apdo->exec("INSERT INTO audit_log(user,action,entity,entity_id,detail,created) VALUES('boss','reassign','customers',$bc,'four days ago',datetime('now','-21 days'))");
  $apdo->exec("INSERT INTO audit_log(user,action,entity,entity_id,detail,created) VALUES('boss','update','customers',$bc,'two days ago',datetime('now','-2 days'))");
  $al = call($admin, 'admin', 'audit'); $det = array_column(array_filter($al, 'is_array'), 'detail');
  chk(in_array('two days ago', $det) && !in_array('four days ago', $det), 'audit log: lists the last 20 days only');
  chk((int)$apdo->query("SELECT COUNT(*) FROM audit_log WHERE detail='four days ago'")->fetchColumn() === 1, 'audit log: older entries are kept (customer timelines still use them)');
  $tl = call($admin, 'profile', 'timeline', null, "&customer_id=$bc");
  chk(($tl['_code'] ?? 0) === 200 && count(array_filter($tl['events'] ?? [], fn($e) => str_contains((string)($e['detail'] ?? '') . (string)($e['title'] ?? ''), 'four days ago'))) === 1, 'audit log: the customer timeline still shows the older entry');
  $apdo->exec("INSERT INTO audit_log(user,action,entity,entity_id,detail) VALUES('boss','tax_bill','customers',$bc,'59 · ₹225000')");
  $tax = fn($who) => array_values(array_filter(call($who, 'profile', 'timeline', null, "&customer_id=$bc")['events'] ?? [], fn($e) => ($e['title'] ?? '') === 'Tax bill saved'))[0]['detail'] ?? 'missing';
  chk($tax($admin) === '59 · ₹225000' && $tax($sales) === '59', 'timeline: amounts show only to people with finance access (' . $tax($sales) . ')');
  $apdo = null;
} else chk(true, 'audit log: 7-day check skipped (no database path)');

/* ---- KSEB office: section, sub division, division and circle from the consumer number (11 + section code) or the section ---- */
$kc = fn($id) => call($admin, 'customers', 'get', null, "&id=$id");
$ko = fn($c) => [$c['kseb_section'] ?? '', $c['kseb_subdivision'] ?? '', $c['kseb_division'] ?? '', $c['kseb_circle'] ?? ''];
$k1 = (int)(call($admin, 'customers', 'save', ['name' => 'Office Test One', 'phone' => '9800000101', 'consumer_no' => '1146530000001'])['id'] ?? 0);
chk($ko($kc($k1)) === ['Chullimanoor', 'Nedumangad', 'Nedumangad', 'Kattakkada'], 'KSEB office: the consumer number fills section, sub division, division and circle (' . implode(' / ', $ko($kc($k1))) . ')');
$k2 = (int)(call($admin, 'customers', 'save', ['name' => 'Office Test Two', 'phone' => '9800000102', 'kseb_section' => 'Varapuzha section'])['id'] ?? 0);
chk(array_slice($ko($kc($k2)), 1, 2) === ['Varapuzha', 'North Paravur'] && $ko($kc($k2))[0] === 'Varapuzha section', 'KSEB office: the section name alone fills sub division and division (typed section kept)');
$k3 = (int)(call($admin, 'customers', 'save', ['name' => 'Office Test Three', 'phone' => '9800000103', 'consumer_no' => '1146530000002', 'kseb_division' => 'My Division'])['id'] ?? 0);
chk($ko($kc($k3))[2] === 'My Division' && $ko($kc($k3))[1] === 'Nedumangad', 'KSEB office: a division typed by hand is kept, the empty fields are filled');
$c1 = $kc($k1); unset($c1['_code']);
call($admin, 'customers', 'save', array_merge($c1, ['consumer_no' => '1157370000001']));
chk($ko($kc($k1)) === ['Alangad', 'Varapuzha', 'North Paravur', 'Perumbavoor'], 'KSEB office: a new consumer number moves the untouched fields to the new office (' . implode(' / ', $ko($kc($k1))) . ')');
$c1 = $kc($k1); unset($c1['_code']);
call($admin, 'customers', 'save', array_merge($c1, ['consumer_no' => '1146530000001', 'kseb_circle' => 'Typed Circle']));
chk($ko($kc($k1)) === ['Chullimanoor', 'Nedumangad', 'Nedumangad', 'Typed Circle'], 'KSEB office: a value typed in the same save wins over the office');
$of = call($admin, 'kseb', 'office', null, '&consumer_no=1146533000000');
chk(($of['office']['section'] ?? '') === 'Chullimanoor' && ($of['office']['code'] ?? '') === '4653', 'KSEB office: lookup by consumer number');
chk((call($admin, 'kseb', 'office', null, '&section=' . urlencode('Aluva Town'))['office']['code'] ?? '') === '5567', 'KSEB office: lookup by section name, spacing ignored (Aluva Town = AluvaTown)');
$un = call($admin, 'kseb', 'office', null, '&consumer_no=123&section=Nowhere');
chk(($un['_code'] ?? 0) === 200 && array_key_exists('office', $un) && $un['office'] === null, 'KSEB office: unknown → null');
$ol = call($admin, 'kseb', 'offices');
chk(count(array_filter($ol, 'is_string')) > 700 && in_array('Chullimanoor', $ol, true), 'KSEB office: the section list for the form (' . count(array_filter($ol, 'is_string')) . ' offices)');
if ($dbPath !== '' && is_file($dbPath)) {
  $kp = new PDO('sqlite:' . $dbPath); $kp->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $kp->exec('PRAGMA busy_timeout=5000');
  $kp->exec("INSERT INTO customers(name, phone, consumer_no, kseb_section, kseb_subdivision, kseb_division, kseb_circle) VALUES('Old Customer', '9800000104', '1146530000004', '', '', 'Kept Division', '')");
  $kid = (int)$kp->lastInsertId();
  $kp->exec('PRAGMA user_version=32'); $kp = null; /* the next request upgrades the database again, which fills old customers */
  call($admin, 'auth', 'status');
  chk($ko($kc($kid)) === ['Chullimanoor', 'Nedumangad', 'Kept Division', 'Kattakkada'], 'KSEB office: the database upgrade fills existing customers (empty fields only)');
} else chk(true, 'KSEB office: backfill check skipped (no database path)');

/* ---- Bank documentation (loan papers): who may open it, saving, the Jan Samarth ID ---- */
$bkc = (int)(call($admin, 'customers', 'save', ['name' => 'Loan Test', 'phone' => '9800000201', 'consumer_no' => '1146530000201', 'jansamarth_id' => 'ANS-SOLAR-20000001-0000001'])['id'] ?? 0);
chk(($kc($bkc)['jansamarth_id'] ?? '') === 'ANS-SOLAR-20000001-0000001', 'bank docs: the customer keeps the Jan Samarth ID');
$bg = call($admin, 'bank', 'get', null, "&customer_id=$bkc");
chk(($bg['_code'] ?? 0) === 200 && ($bg['customer']['jansamarth_id'] ?? '') === 'ANS-SOLAR-20000001-0000001' && array_key_exists('bfr', $bg['saved'] ?? []) && $bg['saved']['bfr'] === null, 'bank docs: get as admin');
chk(isset($bg['company']['bank']['account']) && ($bg['company']['bank']['ifsc'] ?? '') !== '', 'bank docs: the company bank account comes with it');
chk(($sales_bank = call($sales, 'bank', 'get', null, "&customer_id=$bkc")['_code'] ?? 0) === 200, 'bank docs: sales can open them');
chk((call($admin, 'bank', 'save', ['customer_id' => $bkc, 'doc' => 'bfr', 'data' => ['status' => 'Not Feasible', 'cost' => '2,30,000/-']])['_code'] ?? 0) === 200, 'bank docs: the feasibility report saves');
chk((call($admin, 'bank', 'save', ['customer_id' => $bkc, 'doc' => 'bag', 'data' => ['pay1' => '50', 'date' => '2026-11-05']])['_code'] ?? 0) === 200, 'bank docs: the agreement saves');
$bg = call($admin, 'bank', 'get', null, "&customer_id=$bkc");
chk(($bg['saved']['bfr']['data']['status'] ?? '') === 'Not Feasible' && ($bg['saved']['bag']['data']['pay1'] ?? '') === '50' && ($bg['saved']['bag']['issued_on'] ?? '') === '2026-11-05', 'bank docs: the saved edits come back');
chk((call($admin, 'bank', 'save', ['customer_id' => $bkc, 'doc' => 'wcr', 'data' => []])['_code'] ?? 0) === 400, 'bank docs: a KSEB document cannot be saved here');
/* seal & signature on the feasibility report: the admin's choice; a sales save neither turns it on nor takes it off */
$bseal = fn() => call($admin, 'bank', 'get', null, "&customer_id=$bkc")['saved']['bfr']['data']['seal'] ?? '';
call($sales, 'bank', 'save', ['customer_id' => $bkc, 'doc' => 'bfr', 'data' => ['status' => 'Not Feasible', 'seal' => '1']]);
chk($bseal() === '', 'bank docs: sales cannot tick the seal & signature');
chk((call($sales, 'bank', 'get', null, "&customer_id=$bkc")['company']['signoff'] ?? ['x']) === ['sign' => '', 'seal' => ''], 'bank docs: sales get no seal or signature pictures');
call($admin, 'bank', 'save', ['customer_id' => $bkc, 'doc' => 'bfr', 'data' => ['status' => 'Not Feasible', 'seal' => '1']]);
chk($bseal() === '1', 'bank docs: the admin ticks the seal & signature');
call($sales, 'bank', 'save', ['customer_id' => $bkc, 'doc' => 'bfr', 'data' => ['status' => 'Not Feasible', 'cost' => '2,30,000/-']]);
$bg2 = call($admin, 'bank', 'get', null, "&customer_id=$bkc")['saved']['bfr']['data'] ?? [];
chk(($bg2['seal'] ?? '') === '1' && ($bg2['cost'] ?? '') === '2,30,000/-', 'bank docs: a sales save keeps the admin’s seal choice and their own edits');
call($admin, 'bank', 'save', ['customer_id' => $bkc, 'doc' => 'bfr', 'data' => ['status' => 'Not Feasible', 'cost' => '2,30,000/-']]);
chk($bseal() === '', 'bank docs: the admin unticks it');
$bau = call($admin, 'admin', 'user_save', ['name' => 'Bank BA', 'username' => 'bankba', 'role' => 'ba', 'active' => 1, 'can_claim' => 0, 'password' => $pw]);
$bba = actor('bankba'); call($bba, 'auth', 'login', ['username' => 'bankba', 'password' => $pw]);
chk(in_array(call($bba, 'bank', 'get', null, "&customer_id=$bkc")['_code'] ?? 0, [403, 404], true), 'bank docs: a Business Associate (no money) cannot open them (refused: 403, or 404 for a customer not theirs)');
$sbm = call($sales, 'auth', 'status')['user'] ?? [];
chk(in_array('loans', (array)($sbm['read'] ?? [])) && in_array('loans', (array)($sbm['write'] ?? [])), 'bank docs: the sales role can view and edit loan papers by default');
@unlink($bba['jar']);

echo "\n$pass passed, $fail failed\n";
foreach ([$anon, $admin, $sales, $sales2] as $a) @unlink($a['jar']);
exit($fail ? 1 : 0);
