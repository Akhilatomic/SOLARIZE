<?php
// Price list: the one-time load of Usha Electricals bill 23961/26-27 (acc_sup_v6 in api/acc_seed.php).
// Usage: php tests/acc_sup_v6_test.php   (no server needed)
require __DIR__ . '/../api/acc_seed.php';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
echo "Accounts: Usha Electricals bill 23961/26-27 loads into the price list\n";
function fresh() {
  $db = new PDO('sqlite::memory:'); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  $db->exec('CREATE TABLE settings(k TEXT PRIMARY KEY, v TEXT)');
  $db->exec("CREATE TABLE acc_materials(id INTEGER PRIMARY KEY AUTOINCREMENT, grp TEXT, name TEXT, unit TEXT DEFAULT 'Nos', gst REAL DEFAULT 18, rate REAL DEFAULT 0, profit REAL, hidden INTEGER DEFAULT 0, sort INTEGER DEFAULT 0, offer_id INTEGER, created TEXT DEFAULT CURRENT_TIMESTAMP, updated TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec('CREATE UNIQUE INDEX accm_name ON acc_materials(grp, lower(name))');
  $db->exec("CREATE TABLE acc_suppliers(id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, tag TEXT DEFAULT '', contact TEXT DEFAULT '', phone TEXT DEFAULT '', email TEXT DEFAULT '', gstin TEXT DEFAULT '', address TEXT DEFAULT '', note TEXT DEFAULT '', created TEXT DEFAULT CURRENT_TIMESTAMP, updated TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec('CREATE UNIQUE INDEX accs_name ON acc_suppliers(lower(name))');
  $db->exec("CREATE TABLE acc_offers(id INTEGER PRIMARY KEY AUTOINCREMENT, material_id INTEGER, supplier_id INTEGER, brand TEXT DEFAULT '', rate REAL DEFAULT 0, ref TEXT DEFAULT '', on_date TEXT DEFAULT '', note TEXT DEFAULT '', created TEXT DEFAULT CURRENT_TIMESTAMP, updated TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec('CREATE UNIQUE INDEX acco_one ON acc_offers(material_id, supplier_id, lower(brand))');
  acc_seed($db); acc_prices_v1($db); acc_sup_v1($db); acc_sup_v2($db); acc_sup_v3($db); acc_sup_v4($db); acc_sup_v5($db);
  return $db;
}
$bill = acc_sup_v6_data()[0]; $all = $bill['items'];
$known = []; foreach (acc_seed_list() as $items) foreach ($items as $i) $known[] = strtolower($i[0]);
foreach (acc_sup_v1_data()['items'] as $i) $known[] = strtolower($i[1]);
foreach ([acc_sup_v2_data()['items'], ...array_column(acc_sup_v3_data(), 'items'), acc_sup_v4_data()[0]['items']] as $list) foreach ($list as $i) $known[] = strtolower($i[1]);
$old = array_filter($all, fn($i) => !$i[4]); $new = array_filter($all, fn($i) => $i[4]);
chk(count($all) === 18 && count(array_unique(array_column($all, 7))) === 18, 'all 18 bill lines are there, each once');
chk(!array_diff(array_map('strtolower', array_column($old, 1)), $known), 'every item marked as already listed is on the list before this bill');
chk(!array_intersect(array_map('strtolower', array_column($new, 1)), $known) && count(array_unique(array_map('strtolower', array_column($all, 1)))) === 18, 'new items are new, and no item is listed twice');
chk(!array_filter($all, fn($i) => $i[6] <= 0 || $i[3] != 18), 'every price is above 0 and 18 % GST, as on the bill');
/* quantity x price adds up to the bill's taxable value 39,142.97 */
$q = ['COPPER' => 3.68, 'POLYCAB ETIRA COPPER WIRE 4 SQ.MM' => 3, 'L&T MCB ISOLATOR 40A 2P' => 1, 'SAFE TECH METER BOX SINGLE PHASE METER ONLY' => 1, 'PRECISION PVC TRUNKING 100X50' => 2,
  'PRECISION END CAP PMTC100X50' => 20, 'PHILIPS HEAD SS SHEET METAL SCREW 25X6 PKT 1000NOS' => 1, 'PHILIPS HEAD SS SHEET METAL SCREW 32X6 PKT 500NOS' => 1, 'EMPIRE ALU WIRE 1C X 16 SQ MM' => 20,
  'ALUMINIUM CONDUCTOR 8MM' => 20, 'NYLON SUPPORTER FOR ALU CONDUCTOR 8MM' => 100, 'SELF SCREW 25X8 32X6 38X6' => 100, 'MC 4 CONNECTOR SOLAR CAT.SY-MC4-1' => 50, 'CRIMPING TOOL FOR MC4 2546B' => 1,
  'EXCEL DRAIN BOX 18X18' => 8, 'EXCEL LIGHTING ARRESTOR 1MTR M/SPIKE' => 2, 'CB EARTH ROD 3 FT 13MM' => 4, 'VISIONTEK ENERGY METER SP' => 1];
$byLine = array_column($all, 6, 7); $sum = 0; foreach ($q as $l => $n) $sum += $n * ($byLine[$l] ?? 0);
chk(count($byLine) === count($q) && abs($sum - 39142.97) < 0.05, '23961/26-27: the lines add up to the bill (' . number_format($sum, 2) . ')');
chk(abs(round($sum * 1.18) - 46189) < 1, 'with 18 % GST the bill total is 46,189');

$db = fresh();
$v = function ($sql, $a = []) use (&$db) { $s = $db->prepare($sql); $s->execute($a); return $s->fetchColumn(); };
$it = function ($name) use (&$db) { $s = $db->prepare('SELECT m.*, (SELECT COUNT(*) FROM acc_offers o WHERE o.material_id=m.id) n, (SELECT s.name FROM acc_offers o JOIN acc_suppliers s ON s.id=o.supplier_id WHERE o.id=m.offer_id) used_by, (SELECT o.brand FROM acc_offers o WHERE o.id=m.offer_id) used_brand, (SELECT o.ref FROM acc_offers o WHERE o.id=m.offer_id) used_ref FROM acc_materials m WHERE m.name=?'); $s->execute([$name]); return $s->fetch(PDO::FETCH_ASSOC); };
$n0 = [(int)$v('SELECT COUNT(*) FROM acc_materials'), (int)$v('SELECT COUNT(*) FROM acc_suppliers')];
$usha = (int)$v("SELECT id FROM acc_suppliers WHERE name='Usha Electricals'");
$ushaN0 = (int)$v('SELECT COUNT(*) FROM acc_offers WHERE supplier_id=?', [$usha]);
$mtr0 = $it('Single phase energy meter');
acc_sup_v6($db);
chk($usha > 0 && (int)$v('SELECT COUNT(*) FROM acc_suppliers') === $n0[1] && (int)$v("SELECT id FROM acc_suppliers WHERE name='Usha Electricals'") === $usha, 'Usha Electricals is reused, no supplier added');
chk((int)$v('SELECT COUNT(*) FROM acc_offers WHERE supplier_id=?', [$usha]) === $ushaN0 + 18, "18 Usha prices added (Usha had $ushaN0 before)");
chk((int)$v("SELECT COUNT(*) FROM acc_offers WHERE supplier_id=? AND ref='23961/26-27' AND on_date='2026-12-02' AND note LIKE 'On the bill: %'", [$usha]) === 18, 'each dated 02-12-2026 with the bill no. and the line as printed');
chk((int)$v('SELECT COUNT(*) FROM acc_materials') === $n0[0] + 8 && count($new) === 8, '8 new items added');
$bad = []; foreach ($all as [$grp, $name, $unit, $gst, $isNew, $brand, $rate]) { $r = $it($name); if (!$r || abs((float)$r['rate'] - $rate) > 0.001 || $r['used_by'] !== 'Usha Electricals' || $r['used_ref'] !== '23961/26-27' || (string)$r['used_brand'] !== $brand) $bad[] = $name; }
chk(!$bad, 'every bill line: dealer price = Usha bill price, Usha price in use' . ($bad ? ' — not: ' . implode('; ', $bad) : ''));
$mtr = $it('Single phase energy meter');
chk((float)$mtr['rate'] == 1313.56 && $mtr['used_brand'] === 'Visiontek' && (int)$mtr['n'] === (int)$mtr0['n'] + 1 && (int)$v("SELECT COUNT(*) FROM acc_offers o JOIN acc_materials m ON m.id=o.material_id JOIN acc_suppliers s ON s.id=o.supplier_id WHERE m.name='Single phase energy meter' AND s.name='GIG Automation' AND o.brand='Visiontek' AND o.rate=1202.54") === 1, 'energy meter: Usha Visiontek 1313.56 in use, GIG Visiontek 1202.54 and L&T rows kept');
$la = $it('SS lightning arrester, multi spike');
chk((float)$la['rate'] == 1228.81 && (int)$la['n'] === 2, 'multi spike LA: Usha Excel 1228.81 in use, GIG Excel 1100 kept');
$pit = $it('Excel Earthings – Earth pit chamber 18 x 18 cm PVC');
chk((float)$pit['rate'] == 317.80 && (int)$pit['n'] === 5, 'earth pit chamber 18x18 (drain box): Usha Excel 317.80 in use, 4 older prices kept');
$cu = $it('Copper conductor earthing, 10 SWG');
chk((float)$cu['rate'] == 1550 && (int)$cu['n'] === 3 && $cu['unit'] === 'kg', 'copper: 1550 per kg, NetZero and GIG rows kept');
$w = $it('Polycab Etira copper wire 4 sq mm, coil');
chk($w && $w['grp'] === 'AC cables & lugs' && $w['unit'] === 'Coil' && (float)$w['rate'] == 5677.97 && $w['used_brand'] === 'Polycab', 'Polycab Etira 4 sq mm: a coil item in AC cables, 5677.97');
chk((float)$it('AC cable 4 sq mm copper, black')['rate'] == 61 && (float)$it('Screw SS star 6*32')['rate'] == 1.59, 'per-metre 4 sq mm cable and per-piece star screw are left alone');
$s25 = $it('Philips head SS sheet metal screw 25 x 6 mm, packet of 1000');
chk($s25 && $s25['grp'] === 'Pipes & conduit fittings' && $s25['unit'] === 'Packet' && (float)$s25['rate'] == 529.66, 'screw packet of 1000: Pipes & conduit fittings, per packet');
$t = $it('MC4 crimping tool (2546B)');
chk($t && $t['grp'] === 'Cable accessories & consumables' && (float)$t['rate'] == 932.20, 'MC4 crimping tool in Cable accessories & consumables');
$sorts = $db->query('SELECT sort FROM acc_materials ORDER BY id DESC LIMIT 8')->fetchAll(PDO::FETCH_COLUMN);
chk(count(array_unique($sorts)) === 8 && min($sorts) > (int)$v('SELECT MAX(sort) FROM acc_materials WHERE id NOT IN (SELECT id FROM acc_materials ORDER BY id DESC LIMIT 8)'), 'new items sort after the existing ones');
$n1 = [(int)$v('SELECT COUNT(*) FROM acc_offers'), (int)$v('SELECT COUNT(*) FROM acc_materials')];
$db->exec("UPDATE acc_materials SET rate=1, offer_id=NULL WHERE name='Copper bonded earth rod 13.5 mm x 3 ft'");
acc_sup_v6($db);
chk($n1 === [(int)$v('SELECT COUNT(*) FROM acc_offers'), (int)$v('SELECT COUNT(*) FROM acc_materials')] && (float)$it('Copper bonded earth rod 13.5 mm x 3 ft')['rate'] == 1, 'runs once');
/* an item the owner renamed is skipped, nothing else breaks */
$db = fresh();
$db->exec("UPDATE acc_materials SET name='Single phase meter box (renamed)' WHERE name='Single phase meter box'");
acc_sup_v6($db);
chk(!$it('Single phase meter box') && (int)$v("SELECT COUNT(*) FROM acc_offers WHERE ref='23961/26-27'") === 17, 'a renamed item is skipped, the other 17 lines load');
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
