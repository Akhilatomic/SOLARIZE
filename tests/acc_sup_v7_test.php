<?php
// Price list: the one-time load of Green Factory's WhatsApp price list of 06-12-2026 (acc_sup_v7 in api/acc_seed.php).
// Usage: php tests/acc_sup_v7_test.php   (no server needed)
require __DIR__ . '/../api/acc_seed.php';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
echo "Accounts: Green Factory price list loads into the price list as a new supplier\n";
function fresh() {
  $db = new PDO('sqlite::memory:'); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  $db->exec('CREATE TABLE settings(k TEXT PRIMARY KEY, v TEXT)');
  $db->exec("CREATE TABLE acc_materials(id INTEGER PRIMARY KEY AUTOINCREMENT, grp TEXT, name TEXT, unit TEXT DEFAULT 'Nos', gst REAL DEFAULT 18, rate REAL DEFAULT 0, profit REAL, hidden INTEGER DEFAULT 0, sort INTEGER DEFAULT 0, offer_id INTEGER, created TEXT DEFAULT CURRENT_TIMESTAMP, updated TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec('CREATE UNIQUE INDEX accm_name ON acc_materials(grp, lower(name))');
  $db->exec("CREATE TABLE acc_suppliers(id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, tag TEXT DEFAULT '', contact TEXT DEFAULT '', phone TEXT DEFAULT '', email TEXT DEFAULT '', gstin TEXT DEFAULT '', address TEXT DEFAULT '', note TEXT DEFAULT '', created TEXT DEFAULT CURRENT_TIMESTAMP, updated TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec('CREATE UNIQUE INDEX accs_name ON acc_suppliers(lower(name))');
  $db->exec("CREATE TABLE acc_offers(id INTEGER PRIMARY KEY AUTOINCREMENT, material_id INTEGER, supplier_id INTEGER, brand TEXT DEFAULT '', rate REAL DEFAULT 0, ref TEXT DEFAULT '', on_date TEXT DEFAULT '', note TEXT DEFAULT '', created TEXT DEFAULT CURRENT_TIMESTAMP, updated TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec('CREATE UNIQUE INDEX acco_one ON acc_offers(material_id, supplier_id, lower(brand))');
  acc_seed($db); acc_prices_v1($db); acc_sup_v1($db); acc_sup_v2($db); acc_sup_v3($db); acc_sup_v4($db); acc_sup_v5($db); acc_sup_v6($db);
  return $db;
}
$list = acc_sup_v7_data()[0]; $all = $list['items'];
$known = []; foreach (acc_seed_list() as $items) foreach ($items as $i) $known[] = strtolower($i[0]);
foreach (acc_sup_v1_data()['items'] as $i) $known[] = strtolower($i[1]);
foreach ([acc_sup_v2_data()['items'], ...array_column(acc_sup_v3_data(), 'items'), acc_sup_v4_data()[0]['items'], acc_sup_v6_data()[0]['items']] as $l) foreach ($l as $i) $known[] = strtolower($i[1]);
$old = array_filter($all, fn($i) => !$i[4]); $new = array_filter($all, fn($i) => $i[4]);
$newNames = array_unique(array_map('strtolower', array_column($new, 1)));
$pairs = array_map(fn($i) => strtolower($i[1] . '|' . $i[5]), $all);
chk(count($all) === 115, 'all 121 lines of the list are there as 115 prices (coloured sleeves merged, 6 sq mm on both colours) (' . count($all) . ')');
chk(count(array_unique($pairs)) === count($all), 'each item + brand once (one Green Factory price per item and brand)');
chk(!array_diff(array_map('strtolower', array_column($old, 1)), $known), 'every item marked as already listed is on the list before this load');
chk(!array_intersect($newNames, $known), 'items marked new are not on the list yet');
$sameNew = []; foreach ($all as $i) $sameNew[strtolower($i[1])][] = $i[4]; 
chk(!array_filter($sameNew, fn($f) => count(array_unique($f)) > 1), 'an item is new on every line or on none');
chk(!array_filter($all, fn($i) => $i[6] <= 0), 'every price is above 0');
chk(!array_filter($all, fn($i) => $i[3] != (in_array($i[0], ['Inverter & optimizers', 'Solar panels'], true) ? 5 : 18)), 'GST: panels and inverters 5 %, everything else 18 %');
chk(!array_diff(array_column($all, 0), ['Inverter & optimizers', 'Solar panels', 'Structure & supports', 'Distribution boards', 'Metering & isolation', 'DC cables & connectors', 'AC cables & lugs', 'Earthing & lightning protection', 'Pipes & conduit fittings', 'Cable accessories & consumables']), 'only built-in purchase categories are used');
$by = []; foreach ($all as $i) $by[$i[1] . '|' . $i[5]] = $i[6];
chk($by['Adani DCR bifacial panel, 555 Wp|Adani'] == 13597.5 && $by['Adani DCR TOPCon panel, 635 Wp|Adani'] == 17145 && $by['Adani non-DCR TOPCon panel, 630 Wp|Adani'] == 9922.5, 'panels: Wp x price per Wp (555 x 24.5, 635 x 27, 630 x 15.75)');
chk($by['Sungrow on-grid inverter 3 kW|Sungrow'] == 22000 && $by['Sungrow on-grid inverter 125 kW|Sungrow'] == 375000 && count(array_filter($all, fn($i) => str_starts_with($i[1], 'Sungrow'))) === 12, '12 Sungrow inverters, 3 kW 22,000 to 125 kW 3,75,000');
chk($by['Single phase energy meter|L&T'] == 1900 && $by['L&T – 3 phase energy meter|L&T'] == 5120, 'L&T tested meters before GST, as the owner said (1900, 5120)');

$db = fresh();
$v = function ($sql, $a = []) use (&$db) { $s = $db->prepare($sql); $s->execute($a); return $s->fetchColumn(); };
$it = function ($name) use (&$db) { $s = $db->prepare('SELECT m.*, (SELECT COUNT(*) FROM acc_offers o WHERE o.material_id=m.id) n, (SELECT s.name FROM acc_offers o JOIN acc_suppliers s ON s.id=o.supplier_id WHERE o.id=m.offer_id) used_by, (SELECT o.brand FROM acc_offers o WHERE o.id=m.offer_id) used_brand FROM acc_materials m WHERE m.name=?'); $s->execute([$name]); return $s->fetch(PDO::FETCH_ASSOC); };
$gfRow = function ($name, $brand) use (&$db) { $s = $db->prepare("SELECT o.rate FROM acc_offers o JOIN acc_materials m ON m.id=o.material_id JOIN acc_suppliers s ON s.id=o.supplier_id WHERE m.name=? AND s.name='Green Factory' AND o.brand=?"); $s->execute([$name, $brand]); return $s->fetchColumn(); };
$n0 = [(int)$v('SELECT COUNT(*) FROM acc_materials'), (int)$v('SELECT COUNT(*) FROM acc_suppliers'), (int)$v('SELECT COUNT(*) FROM acc_offers')];
$before = []; foreach ($db->query('SELECT name, rate, offer_id FROM acc_materials') as $r) $before[$r['name']] = $r;
acc_sup_v7($db);
$gf = $db->query("SELECT * FROM acc_suppliers WHERE name='Green Factory'")->fetch(PDO::FETCH_ASSOC);
chk($gf && (int)$v('SELECT COUNT(*) FROM acc_suppliers') === $n0[1] + 1, 'Green Factory added as a new supplier');
chk($gf && $gf['tag'] === 'Green Factory' && $gf['phone'] === '77080 00313, 89433 45741, 89433 45715' && $gf['email'] === 'info@greenfactoryindia.com' && str_contains($gf['note'], 'greenfactoryindia.com'), 'with its phones, email and website');
chk((int)$v('SELECT COUNT(*) FROM acc_offers WHERE supplier_id=?', [$gf['id']]) === 115 && (int)$v('SELECT COUNT(*) FROM acc_offers') === $n0[2] + 115, '115 Green Factory prices added, no other price touched');
chk((int)$v("SELECT COUNT(*) FROM acc_offers WHERE supplier_id=? AND ref='WhatsApp price list' AND on_date='2026-12-06' AND note LIKE 'On the price list: %'", [$gf['id']]) === 115, 'each dated 06-12-2026, noted with the line as printed');
chk((int)$v('SELECT COUNT(*) FROM acc_materials') === $n0[0] + count($newNames), count($newNames) . ' new items added');
$bad = []; foreach ($all as [, $name, , , , $brand, $rate]) if (abs((float)$gfRow($name, $brand) - $rate) > 0.001) $bad[] = "$name ($brand)";
chk(!$bad, 'every line: Green Factory price row with the list price' . ($bad ? ' — not: ' . implode('; ', $bad) : ''));
/* rows only: a dealer price already set stays, with its supplier */
$kept = []; foreach ($old as [, $name]) { $b = $before[$name]; $r = $it($name); if ((float)$b['rate'] > 0 && ((float)$r['rate'] != (float)$b['rate'] || (int)$r['offer_id'] !== (int)$b['offer_id'])) $kept[] = $name; }
chk(!$kept, 'items that had a dealer price keep it and its supplier' . ($kept ? ' — changed: ' . implode('; ', $kept) : ''));
$pit = $it('Excel Earthings – Earth pit chamber 18 x 18 cm PVC');
chk((float)$pit['rate'] == 317.80 && $pit['used_by'] === 'Usha Electricals' && (int)$pit['n'] === 6, 'earth pit chamber: Usha 317.80 still in use, Green Factory 290 as a 6th row');
$cu = $it('Copper conductor earthing, 10 SWG');
chk((float)$cu['rate'] == 1550 && $cu['used_by'] === 'Usha Electricals' && (float)$gfRow('Copper conductor earthing, 10 SWG', '') == 1750, '10 SWG copper: Usha 1550 in use, Green Factory 1750 row');
$m1 = $it('Single phase energy meter');
chk((float)$m1['rate'] == 1313.56 && $m1['used_brand'] === 'Visiontek' && (float)$gfRow('Single phase energy meter', 'L&T') == 1900, 'single phase meter: Usha Visiontek in use, Green Factory L&T 1900 row');
$mb = $it('Single phase meter box');
chk((float)$mb['rate'] == 677.97 && (int)$mb['n'] === (int)$v("SELECT COUNT(*) FROM acc_offers o JOIN acc_materials m ON m.id=o.material_id WHERE m.name='Single phase meter box' AND o.supplier_id<>?", [$gf['id']]) + 3, 'meter box: Usha Safe Tech in use, 3 Green Factory rows (Fujitec, Excel, Safe Tech)');
/* items that had no price (0) take Green Factory's */
$zero = []; foreach ($old as [, $name, , , , $brand]) { $b = $before[$name]; if ((float)$b['rate'] > 0) continue; $r = $it($name); if ($r['used_by'] !== 'Green Factory') $zero[] = $name; }
chk(!$zero, 'items at 0 now use Green Factory\'s price' . ($zero ? ' — not: ' . implode('; ', $zero) : ''));
$t3 = $it('L&T – 3 phase energy meter');
chk((float)$t3['rate'] == 5120 && $t3['used_by'] === 'Green Factory' && $t3['used_brand'] === 'L&T', 'L&T 3 phase meter: 0 → 5120 (Green Factory)');
chk((float)$it('ACDB 1-5 kW, single phase')['rate'] == 1550 && (float)$it('DCDB 1-5 kW, 1 in 1 out')['rate'] == 1800 && (float)$it('Excel Earthings – SS terminal strip, 4 pole')['rate'] == 160, 'GF ACDB 1550, GF DCDB 1800, earth bench 160 now priced');
chk((float)$it('Aizer – 20 mm PVC conduit elbow')['rate'] == 7.36 && $it('Aizer – 20 mm PVC conduit elbow')['used_brand'] === 'Balco', '20 mm elbow: Balco 7.36');
/* new items: the first Green Factory price for them is in use */
$nb = []; $first = []; foreach ($new as [, $name, , , , $brand, $rate]) if (!isset($first[$name])) $first[$name] = [$brand, $rate];
foreach ($first as $name => [$brand, $rate]) { $r = $it($name); if (!$r || abs((float)$r['rate'] - $rate) > 0.001 || $r['used_by'] !== 'Green Factory' || (string)$r['used_brand'] !== $brand) $nb[] = $name; }
chk(!$nb, 'every new item: dealer price = Green Factory price, in use' . ($nb ? ' — not: ' . implode('; ', $nb) : ''));
$r4 = $it('DC 4 sq mm cable, red');
chk((float)$r4['rate'] == 95 && $r4['used_brand'] === 'Polycab' && (int)$r4['n'] === 2 && (float)$gfRow('DC 4 sq mm cable, red', 'Lapp') == 66, 'DC 4 sq mm red: Polycab 95 in use, Lapp 66 as a row');
$f = $it('MC4 connector, female');
chk((float)$f['rate'] == 16 && $f['used_brand'] === '' && (float)$gfRow('MC4 connector, female', 'Stäubli') == 56, 'MC4 female: 16 in use, Stäubli 56 as a row');
$sg = $it('Sungrow on-grid inverter 10 kW');
chk($sg && $sg['grp'] === 'Inverter & optimizers' && (float)$sg['gst'] == 5 && (float)$sg['rate'] == 60000, 'Sungrow 10 kW: inverters, 5 % GST, 60,000');
$pn = $it('Adani DCR TOPCon panel, 635 Wp');
chk($pn && $pn['grp'] === 'Solar panels' && (float)$pn['gst'] == 5 && (float)$pn['rate'] == 17145 && $pn['unit'] === 'Nos', 'Adani 635 Wp: panels, 5 % GST, 17,145 per panel');
$st = $it('HDGI mounting structure, 5 kW set');
chk($st && $st['grp'] === 'Structure & supports' && $st['unit'] === 'Set' && (float)$st['rate'] == 20000, '5 kW HDGI structure: a set, 20,000');
$sorts = $db->query('SELECT sort FROM acc_materials ORDER BY id DESC LIMIT ' . count($newNames))->fetchAll(PDO::FETCH_COLUMN);
chk(count(array_unique($sorts)) === count($newNames) && min($sorts) > (int)$v('SELECT MAX(sort) FROM acc_materials WHERE id NOT IN (SELECT id FROM acc_materials ORDER BY id DESC LIMIT ' . count($newNames) . ')'), 'new items sort after the existing ones');
$n1 = [(int)$v('SELECT COUNT(*) FROM acc_offers'), (int)$v('SELECT COUNT(*) FROM acc_materials'), (int)$v('SELECT COUNT(*) FROM acc_suppliers')];
$db->exec("UPDATE acc_materials SET rate=1, offer_id=NULL WHERE name='Sungrow on-grid inverter 3 kW'");
acc_sup_v7($db);
chk($n1 === [(int)$v('SELECT COUNT(*) FROM acc_offers'), (int)$v('SELECT COUNT(*) FROM acc_materials'), (int)$v('SELECT COUNT(*) FROM acc_suppliers')] && (float)$it('Sungrow on-grid inverter 3 kW')['rate'] == 1, 'runs once');
/* the live list may differ: a renamed item is skipped, a hand-typed price is kept, an item of the same name the owner added is reused */
$db = fresh();
$db->exec("UPDATE acc_materials SET name='Single phase meter box (renamed)' WHERE name='Single phase meter box'");
$db->exec("UPDATE acc_materials SET rate=1600, offer_id=NULL WHERE name='ACDB 1-5 kW, single phase'");
$db->exec("INSERT INTO acc_materials(grp,name,unit,gst,rate,sort) VALUES('Inverter & optimizers','Sungrow on-grid inverter 5 kW','Nos',5,31000,999)");
$m0 = (int)$v('SELECT COUNT(*) FROM acc_materials');
acc_sup_v7($db);
chk(!$it('Single phase meter box') && (int)$v("SELECT COUNT(*) FROM acc_offers o JOIN acc_suppliers s ON s.id=o.supplier_id WHERE s.name='Green Factory'") === 112, 'a renamed item is skipped (its 3 lines), the other 112 load');
$ac = $it('ACDB 1-5 kW, single phase');
chk((float)$ac['rate'] == 1600 && !$ac['offer_id'] && (float)$gfRow('ACDB 1-5 kW, single phase', 'GF') == 1550, 'a price the owner typed (1600) stays, Green Factory 1550 as a row');
$s5 = $it('Sungrow on-grid inverter 5 kW');
chk((float)$s5['rate'] == 31000 && (int)$s5['n'] === 1 && (int)$v('SELECT COUNT(*) FROM acc_materials') === $m0 + count($newNames) - 1, 'an item the owner already added is reused (not doubled), its price kept');
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
