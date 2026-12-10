<?php
// Price list: the one-time load of POM Systems & Services proforma invoice 191 of 10-12-2026 (acc_sup_v8 in api/acc_seed.php).
// Usage: php tests/acc_sup_v8_test.php   (no server needed)
require __DIR__ . '/../api/acc_seed.php';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
echo "Accounts: POM proforma invoice 191 loads into the price list\n";
function fresh($upTo = 7) {
  $db = new PDO('sqlite::memory:'); $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  $db->exec('CREATE TABLE settings(k TEXT PRIMARY KEY, v TEXT)');
  $db->exec("CREATE TABLE acc_materials(id INTEGER PRIMARY KEY AUTOINCREMENT, grp TEXT, name TEXT, unit TEXT DEFAULT 'Nos', gst REAL DEFAULT 18, rate REAL DEFAULT 0, profit REAL, hidden INTEGER DEFAULT 0, sort INTEGER DEFAULT 0, offer_id INTEGER, created TEXT DEFAULT CURRENT_TIMESTAMP, updated TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec('CREATE UNIQUE INDEX accm_name ON acc_materials(grp, lower(name))');
  $db->exec("CREATE TABLE acc_suppliers(id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, tag TEXT DEFAULT '', contact TEXT DEFAULT '', phone TEXT DEFAULT '', email TEXT DEFAULT '', gstin TEXT DEFAULT '', address TEXT DEFAULT '', note TEXT DEFAULT '', created TEXT DEFAULT CURRENT_TIMESTAMP, updated TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec('CREATE UNIQUE INDEX accs_name ON acc_suppliers(lower(name))');
  $db->exec("CREATE TABLE acc_offers(id INTEGER PRIMARY KEY AUTOINCREMENT, material_id INTEGER, supplier_id INTEGER, brand TEXT DEFAULT '', rate REAL DEFAULT 0, ref TEXT DEFAULT '', on_date TEXT DEFAULT '', note TEXT DEFAULT '', created TEXT DEFAULT CURRENT_TIMESTAMP, updated TEXT DEFAULT CURRENT_TIMESTAMP)");
  $db->exec('CREATE UNIQUE INDEX acco_one ON acc_offers(material_id, supplier_id, lower(brand))');
  acc_seed($db); acc_prices_v1($db);
  foreach (['acc_sup_v1', 'acc_sup_v2', 'acc_sup_v3', 'acc_sup_v4', 'acc_sup_v5', 'acc_sup_v6', 'acc_sup_v7'] as $k => $f) if ($k < $upTo) $f($db);
  return $db;
}
$list = acc_sup_v8_data()[0]; $all = $list['items'];
$known = []; foreach (acc_seed_list() as $items) foreach ($items as $i) $known[] = strtolower($i[0]);
foreach (acc_sup_v1_data()['items'] as $i) $known[] = strtolower($i[1]);
foreach ([acc_sup_v2_data()['items'], ...array_column(acc_sup_v3_data(), 'items'), acc_sup_v4_data()[0]['items'], acc_sup_v6_data()[0]['items'], acc_sup_v7_data()[0]['items']] as $l) foreach ($l as $i) $known[] = strtolower($i[1]);
chk(count($all) === 2 && !array_filter($all, fn($i) => !$i[4]), 'both proforma lines are there, as new items');
chk(!array_intersect(array_map('strtolower', array_column($all, 1)), $known), 'neither item is on the list before this proforma');
/* 1,70,000 + 5 % = 8,500 and 72,500 + 18 % = 13,050: the proforma total 2,64,050 */
$tot = 0; $gst = 0; foreach ($all as $i) { $tot += $i[6]; $gst += round($i[6] * $i[3] / 100, 2); }
chk(abs($gst - 21550) < 0.01 && abs($tot + $gst - 264050) < 0.01, 'prices before GST, 5 % inverter + 18 % battery = the total 2,64,050');
chk(!preg_match('/canara|125006021917|CNRB/i', json_encode($list)), 'no bank details in the data');

$db = fresh();
$v = function ($sql, $a = []) use (&$db) { $s = $db->prepare($sql); $s->execute($a); return $s->fetchColumn(); };
$it = function ($name) use (&$db) { $s = $db->prepare('SELECT m.*, (SELECT COUNT(*) FROM acc_offers o WHERE o.material_id=m.id) n, (SELECT s.name FROM acc_offers o JOIN acc_suppliers s ON s.id=o.supplier_id WHERE o.id=m.offer_id) used_by, (SELECT o.brand FROM acc_offers o WHERE o.id=m.offer_id) used_brand, (SELECT o.ref FROM acc_offers o WHERE o.id=m.offer_id) used_ref, (SELECT o.note FROM acc_offers o WHERE o.id=m.offer_id) used_note FROM acc_materials m WHERE m.name=?'); $s->execute([$name]); return $s->fetch(PDO::FETCH_ASSOC); };
$n0 = [(int)$v('SELECT COUNT(*) FROM acc_materials'), (int)$v('SELECT COUNT(*) FROM acc_suppliers'), (int)$v('SELECT COUNT(*) FROM acc_offers')];
$bat = (string)$v("SELECT grp FROM acc_materials WHERE name='Deye SE-F12 LV lithium battery, 230 Ah'");
acc_sup_v8($db);
$s = $db->query("SELECT * FROM acc_suppliers WHERE name='POM Systems & Services Pvt. Ltd.'")->fetch(PDO::FETCH_ASSOC);
chk($s && $s['tag'] === 'POM' && $s['gstin'] === '29AACCP0728K1Z9' && $s['email'] === 'info@pompower.in' && (int)$v('SELECT COUNT(*) FROM acc_suppliers') === $n0[1] + 1, 'POM is added as a new supplier with its GSTIN and e-mail');
chk(strpos($s['note'], '100 % advance') !== false && strpos($s['note'], '6000 cycles') !== false && strpos($s['note'], 'Marketing office') !== false, "the proforma's terms and the marketing office are in the supplier note");
chk((int)$v('SELECT COUNT(*) FROM acc_materials') === $n0[0] + 2 && (int)$v('SELECT COUNT(*) FROM acc_offers') === $n0[2] + 2, '2 new items, 2 supplier prices');
$inv = $it('POM hybrid solar inverter 10 kW, three phase, 48 V, IP66');
chk($inv && $inv['grp'] === 'Inverter & optimizers' && $inv['unit'] === 'Nos' && (float)$inv['gst'] == 5 && (float)$inv['rate'] == 170000, 'inverter: Inverter & optimizers, 5 % GST, dealer price 1,70,000');
chk($inv['used_by'] === 'POM Systems & Services Pvt. Ltd.' && $inv['used_brand'] === 'POM' && $inv['used_ref'] === 'POM/EKM/SPS/FAAB/2026/191' && $inv['used_note'] === 'On the proforma invoice: 10 kWp, 3Ph 48V IP66 Hybrid Solar Inverter', "inverter: POM's price in use, with the proforma no. and the line as printed");
$b = $it('POM LiFePO4 lithium battery 51.2 V, 100 Ah');
chk($b && $bat !== '' && $b['grp'] === $bat && (float)$b['gst'] == 18 && (float)$b['rate'] == 72500 && $b['used_brand'] === 'POM', "battery: in the Deye batteries' category ($bat), 18 % GST, dealer price 72,500");
chk((int)$v("SELECT COUNT(*) FROM acc_offers WHERE ref='POM/EKM/SPS/FAAB/2026/191' AND on_date='2026-12-10'") === 2, 'both prices dated 10-12-2026');
$sorts = $db->query('SELECT sort FROM acc_materials ORDER BY id DESC LIMIT 2')->fetchAll(PDO::FETCH_COLUMN);
chk(count(array_unique($sorts)) === 2 && min($sorts) > (int)$v('SELECT MAX(sort) FROM acc_materials WHERE id NOT IN (SELECT id FROM acc_materials ORDER BY id DESC LIMIT 2)'), 'new items sort after the existing ones');
$n1 = [(int)$v('SELECT COUNT(*) FROM acc_offers'), (int)$v('SELECT COUNT(*) FROM acc_materials')];
$db->exec("UPDATE acc_materials SET rate=1, offer_id=NULL WHERE name='POM LiFePO4 lithium battery 51.2 V, 100 Ah'");
acc_sup_v8($db);
chk($n1 === [(int)$v('SELECT COUNT(*) FROM acc_offers'), (int)$v('SELECT COUNT(*) FROM acc_materials')] && (float)$it('POM LiFePO4 lithium battery 51.2 V, 100 Ah')['rate'] == 1, 'runs once');
/* the owner's own battery category is used when there is one */
$db = fresh(3);
$db->exec("INSERT INTO settings(k,v) VALUES('acc_groups','[\"Battery bank\"]')");
acc_sup_v8($db);
chk((string)$v("SELECT grp FROM acc_materials WHERE name='POM LiFePO4 lithium battery 51.2 V, 100 Ah'") === 'Battery bank' && json_decode((string)$v("SELECT v FROM settings WHERE k='acc_groups'"), true) === ['Battery bank'], "an existing category starting \"batter\" is used, none added");
/* a database without any battery category gets "Batteries" */
$db = fresh(3);
acc_sup_v8($db);
chk((string)$v("SELECT grp FROM acc_materials WHERE name='POM LiFePO4 lithium battery 51.2 V, 100 Ah'") === 'Batteries' && in_array('Batteries', json_decode((string)$v("SELECT v FROM settings WHERE k='acc_groups'"), true) ?: []), 'no battery category yet: "Batteries" is added as a category');
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
