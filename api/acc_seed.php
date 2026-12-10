<?php
// Accounts: the material list, taken from the annexure of the owner's quotation (49 lines, rates left at 0 for the owner to fill in).
// Groups are in the same order as ACC.GROUPS (assets/app32.js). Each line: [name, unit, gst].
function acc_seed_list() {
  return [
    'Inverter & optimizers' => [
      ['SolarEdge SE10K three-phase inverter, 10 kW', 'Nos', 5],
      ['SolarEdge power optimizer', 'Nos', 5],
    ],
    'Solar panels' => [
      ['Premier Energies NeoBlack DCR all-black bifacial TOPCon panel, 600 Wp (PE-132-600 THGB-G12R)', 'Nos', 5],
    ],
    'Structure & supports' => [
      ['GI mounting structure, sheet roof', 'kW', 18],
      ['45*45 channel slotted grey', 'Nos', 18],
    ],
    'Distribution boards' => [
      ['ACDB 8 kW for SolarEdge: Citel 3-phase AC SPD (DS 44-280/G), ABB 32 A 4-pole MCB, GIC indicator MCB, Tribox 12-way DB, Polycab 6 sq mm cable', 'Nos', 18],
      ['DCDB 10 kW 1-in-1-out for SolarEdge, double fuse: Citel DS50 PV 1000 V DC SPD, Mersen 30 A fuse holders, 32 A 1000 V DC isolator, Premium 12-way DB, Polycab 6 sq mm cable', 'Nos', 18],
    ],
    'Metering & isolation' => [
      ['L&T – 3 phase energy meter', 'Nos', 18],
      ['Havells – 40/4P isolator (40 A, 4 pole)', 'Nos', 18],
      ['Excel Earthings – 3 phase powder coated meter box with isolator provision (344x340x135x0.8 mm)', 'Nos', 18],
    ],
    'DC cables & connectors' => [
      ['KEI / Polycab / V-Guard / Microtek – DC 6 sq mm cable, red', 'm', 18],
      ['KEI / Polycab / V-Guard / Microtek – DC 6 sq mm cable, black', 'm', 18],
      ['Microtek – MC4 PV connector pair', 'Nos', 18],
    ],
    'AC cables & lugs' => [
      ['V-Guard / Polycab / Havells / equivalent – AC cable 6 sq mm, red (phase R)', 'm', 18],
      ['V-Guard / Polycab / Havells / equivalent – AC cable 6 sq mm, yellow (phase Y)', 'm', 18],
      ['V-Guard / Polycab / Havells / equivalent – AC cable 6 sq mm, blue (phase B)', 'm', 18],
      ['V-Guard / Polycab / Havells / equivalent – AC cable 6 sq mm, black (neutral)', 'm', 18],
      ['4-6 sq mm CU palm lug', 'Nos', 18],
    ],
    'Earthing & lightning protection' => [
      ['Excel Earthings – SS lightning arrester 14 mm x 1 m, single spike, insulated base', 'Nos', 18],
      ['Excel Earthings – Aluminium down conductor 8 mm, PVC insulated', 'm', 18],
      ['Excel Earthings – ISI nickel sealed copper bonded earth rod 14 mm x 1.2 m', 'Nos', 18],
      ['Excel Earthings – Earth pit chamber 18 x 18 cm PVC', 'Nos', 18],
      ['Excel Earthings – Earthing compound 10 kg bag', 'Nos', 18],
      ['Copper conductor earthing, 10 SWG', 'kg', 18],
      ['Excel Earthings – SS terminal strip, 4 pole', 'Nos', 18],
      ['50 sq mm AL cable MC, yellow with green', 'm', 18],
      ['Earthing 16 sq mm aluminium multi iconic', 'm', 18],
      ['AL 50 sq mm lug', 'Nos', 18],
      ['Ring lug AL 16 sq mm', 'Nos', 18],
    ],
    'Pipes & conduit fittings' => [
      ['PVC conduit pipe 20 mm, 3 m length', 'Nos', 18],
      ['Aizer – 20 mm PVC conduit elbow', 'Nos', 18],
      ['Aizer – 20 mm PVC conduit slip bend', 'Nos', 18],
      ['Aizer – 20 mm PVC conduit tee', 'Nos', 18],
      ['Aizer – 20 mm PVC conduit coupler', 'Nos', 18],
      ['20 mm SS saddle', 'Nos', 18],
      ['Fisher PVC 6 mm', 'Nos', 18],
      ['Screw SS star 6*32', 'Nos', 18],
    ],
    'Cable accessories & consumables' => [
      ['Estera – Nylon cable tie (300*4.8) black', 'Nos', 18],
      ['Insulation tape black', 'Nos', 18],
      ['Insulation tape red', 'Nos', 18],
      ['Insulation tape green', 'Nos', 18],
      ['Insulation tape yellow', 'Nos', 18],
      ['8 mm plastic sleeve', 'Nos', 18],
    ],
    'Services and charges' => [
      ['Structure welding', 'Job', 18],
      ['Installation', 'Job', 18],
      ['KSEB feasibility', 'Job', 18],
      ['KSEB registration', 'Job', 18],
      ['KSEB liaisoning, documentation and subsidy process', 'Job', 18],
      ['Transportation and handling', 'Job', 18],
    ],
  ];
}
/* Dealer prices (before GST) from NetZero ITA: quotation SAL-QTN-2026-00049 (30-10-2026) and tax invoice NZ/26-27/376 (11-11-2026).
   Only items on the price list that are the same product. Where the two papers differ, the invoice (newer, what was bought) wins. */
function acc_prices_v1_list() {
  return [
    '45*45 channel slotted grey' => 115,
    'Microtek – MC4 PV connector pair' => 31,
    '4-6 sq mm CU palm lug' => 15,
    'Excel Earthings – SS lightning arrester 14 mm x 1 m, single spike, insulated base' => 1180,
    'Excel Earthings – ISI nickel sealed copper bonded earth rod 14 mm x 1.2 m' => 307,
    'Excel Earthings – Earth pit chamber 18 x 18 cm PVC' => 278,
    'Copper conductor earthing, 10 SWG' => 1593,
    '50 sq mm AL cable MC, yellow with green' => 75,
    'Earthing 16 sq mm aluminium multi iconic' => 30,
    'AL 50 sq mm lug' => 16,
    'Ring lug AL 16 sq mm' => 8,
    '20 mm SS saddle' => 3,
    'Fisher PVC 6 mm' => 0.59,
    'Screw SS star 6*32' => 1.59,
    'Estera – Nylon cable tie (300*4.8) black' => 237,
    'Insulation tape black' => 9,
    'Insulation tape red' => 9,
    '8 mm plastic sleeve' => 10,
  ];
}
/* Sets those dealer prices once (flag acc_prices_v1), matched by name in any category; an item renamed or deleted is left alone. */
function acc_prices_v1($db) {
  if ($db->query("SELECT 1 FROM settings WHERE k='acc_prices_v1'")->fetch()) return;
  $up = $db->prepare('UPDATE acc_materials SET rate=?, updated=CURRENT_TIMESTAMP WHERE lower(trim(name))=lower(?)');
  foreach (acc_prices_v1_list() as $name => $rate) $up->execute([$rate, $name]);
  $db->exec("INSERT OR REPLACE INTO settings(k,v) VALUES('acc_prices_v1','1')");
}
/* The two suppliers and what their papers of Oct-Nov 2026 say (prices before GST):
   NQ = NetZero ITA quotation SAL-QTN-2026-00049, N375 / N376 = its invoices NZ/26-27/375 and 376;
   G1768 / G2262 = GIG Automation invoices GIGBBTV/26-1768 and 26-2262, G2086 / G2422 = its proformas GIGPI-2086 and GIGPI-2422.
   items: [category, name, unit, GST %, new item?, [[supplier, brand, price, paper, the line as printed on the paper], …]].
   An item that is not new is one of acc_seed_list() and is matched by name. */
function acc_sup_v1_data() {
  $E = 'Earthing & lightning protection'; $M = 'Metering & isolation'; $D = 'Distribution boards'; $P = 'Pipes & conduit fittings'; $C = 'Cable accessories & consumables';
  return [
    'papers' => ['NQ' => ['SAL-QTN-2026-00049', '2026-10-30'], 'N375' => ['NZ/26-27/375', '2026-11-11'], 'N376' => ['NZ/26-27/376', '2026-11-11'],
      'G1768' => ['GIGBBTV/26-1768', '2026-10-14'], 'G2086' => ['GIGPI-2086', '2026-10-17'], 'G2422' => ['GIGPI-2422', '2026-11-02'], 'G2262' => ['GIGBBTV/26-2262', '2026-11-07']],
    'suppliers' => [
      'nz' => ['NetZero ITA', 'NetZero', '8590412347', 'mail@netzeroita.com', '32AYBPK5504G2ZW', 'Mudippura Road, near Mudippura Temple, Jagathy, Thiruvananthapuram 695014'],
      'gig' => ['GIG Automation', 'GIG', '', '', '32AEVPJ2210A1Z6', 'Chittazha, near Vattappara, Trivandrum'],
    ],
    'items' => [
      ['Structure & supports', '45*45 channel slotted grey', 'Nos', 18, 0, [['nz', '', 115, 'NQ', '45*45 CHANNEL SLOTTED GREY']]],
      ['DC cables & connectors', 'Microtek – MC4 PV connector pair', 'Nos', 18, 0, [['nz', 'Microtek', 31, 'N376', 'MC4 PV CONNECTOR PAIR MICROTEK']]],
      ['DC cables & connectors', 'KEI / Polycab / V-Guard / Microtek – DC 6 sq mm cable, red', 'm', 18, 0, [['gig', 'Polycab', 87.80, 'G2422', 'DC 6 SQMM POLYCAB RED']]],
      ['DC cables & connectors', 'KEI / Polycab / V-Guard / Microtek – DC 6 sq mm cable, black', 'm', 18, 0, [['gig', 'V-Guard', 85.06, 'G2422', 'DC 6 SQMM V GUARD BLACK 100 MTR (1 coil)']]],
      ['AC cables & lugs', '4-6 sq mm CU palm lug', 'Nos', 18, 0, [['nz', '', 15, 'NQ', '4-6 SQMM CU PALM LUG']]],
      [$M, 'Havells – 40/4P isolator (40 A, 4 pole)', 'Nos', 18, 0, [['gig', 'Havells', 530, 'G2422', '40/4P ISOLATOR HAVELLS']]],
      [$M, 'Excel Earthings – 3 phase powder coated meter box with isolator provision (344x340x135x0.8 mm)', 'Nos', 18, 0, [['gig', '', 1065, 'G2422', '3 PHASE METER BOX']]],
      [$E, 'Excel Earthings – SS lightning arrester 14 mm x 1 m, single spike, insulated base', 'Nos', 18, 0, [['nz', '', 1180, 'N376', 'LIGHTNING ARRESTOR SS SINGLESPIKE']]],
      [$E, 'Excel Earthings – ISI nickel sealed copper bonded earth rod 14 mm x 1.2 m', 'Nos', 18, 0, [['nz', 'Excel', 307, 'N376', 'CB ROD 4 FEET EXCEL 250 MICRON'], ['gig', '', 203, 'G2086', '4 FT EARTH ROD']]],
      [$E, 'Excel Earthings – Earth pit chamber 18 x 18 cm PVC', 'Nos', 18, 0, [['nz', 'Estera', 278, 'N376', 'EARTH PIT CHAMBER-PVC 18*18 ESTERA'], ['nz', '', 170, 'NQ', '18*18 EARTH PIT CHAMBER N'], ['gig', '', 175, 'G1768', 'EARTH PIT CHAMBER']]],
      [$E, 'Excel Earthings – Earthing compound 10 kg bag', 'Nos', 18, 0, [['gig', 'Excel', 220, 'G1768', 'COMPOUND 10 KG EXCEL']]],
      [$E, 'Copper conductor earthing, 10 SWG', 'kg', 18, 0, [['nz', '', 1593, 'N376', 'COPPER CONDUCTOR EARTHING-10SWG'], ['gig', '', 1530, 'G2086', '10 SWG BARE COPPER']]],
      [$E, 'Excel Earthings – SS terminal strip, 4 pole', 'Nos', 18, 0, [['gig', 'Excel', 170, 'G2086', 'EARTH BENCH 4 HOLES SS EXCEL'], ['nz', '', 106, 'N376', 'EARTH BENCH 4 HOLE']]],
      [$E, '50 sq mm AL cable MC, yellow with green', 'm', 18, 0, [['nz', '', 75, 'NQ', '50 SQMM AL CABLE MC YELLOW WITH GREEN'], ['gig', 'Giga', 61.50, 'G1768', 'EARTHING -50 SQMM ALUMINIUM SINGLE GIGA']]],
      [$E, 'Earthing 16 sq mm aluminium multi iconic', 'm', 18, 0, [['gig', 'Iconic', 22, 'G2422', 'EARTHING-16SQMM ALUMINIUM MULTI ICONIC'], ['nz', '', 30, 'NQ', '16 SQMM AL CABLE MC YELLOW WITH GREEN']]],
      [$E, 'AL 50 sq mm lug', 'Nos', 18, 0, [['gig', '', 13, 'G2422', 'AL 50 SQ MM LUG'], ['nz', '', 16, 'NQ', 'RINGLUG AL50SQMM']]],
      [$E, 'Ring lug AL 16 sq mm', 'Nos', 18, 0, [['nz', '', 8, 'NQ', 'RINGLUG AL 16SQMM']]],
      [$P, 'Aizer – 20 mm PVC conduit elbow', 'Nos', 18, 0, [['nz', 'Anchor', 6.60, 'NQ', '20mm Elbow – ANCHOR CA20EBWIV']]],
      [$P, 'Aizer – 20 mm PVC conduit slip bend', 'Nos', 18, 0, [['nz', 'Anchor', 7.70, 'NQ', '20mm PVC SLIP BEND - ANCHOR CA20SLBIV']]],
      [$P, 'Aizer – 20 mm PVC conduit tee', 'Nos', 18, 0, [['nz', 'Anchor', 9.90, 'NQ', '20mm PVC CONDUIT TEE - ANCHOR CA20TEEIV']]],
      [$P, 'Aizer – 20 mm PVC conduit coupler', 'Nos', 18, 0, [['nz', 'Anchor', 5.44, 'NQ', '20 mm COUPLER - ANCHOR CA20CPLIV']]],
      [$P, '20 mm SS saddle', 'Nos', 18, 0, [['nz', '', 3, 'NQ', '20MM SS SADDLE']]],
      [$P, 'Fisher PVC 6 mm', 'Nos', 18, 0, [['nz', '', 0.59, 'NQ', 'FISHER PVC 6MM']]],
      [$P, 'Screw SS star 6*32', 'Nos', 18, 0, [['nz', '', 1.59, 'NQ', 'SCREW SS STAR 6*32']]],
      [$C, 'Estera – Nylon cable tie (300*4.8) black', 'Nos', 18, 0, [['nz', 'Estera', 237, 'NQ', 'NYLONE CABLE TIE (300*4.8) BLACK ESTERA']]],
      [$C, 'Insulation tape black', 'Nos', 18, 0, [['nz', '', 9, 'N376', 'INSULATION TAPE BLACK']]],
      [$C, 'Insulation tape red', 'Nos', 18, 0, [['nz', '', 9, 'NQ', 'INSULATION TAPE RED']]],
      [$C, '8 mm plastic sleeve', 'Nos', 18, 0, [['nz', '', 10, 'NQ', '8MM PLASTIC SLEEVE']]],
      /* new items */
      ['Inverter & optimizers', 'INVT XG 3KTL-S grid-tie inverter, 3 kW (with Wi-Fi stick)', 'Nos', 5, 1, [['nz', 'INVT', 16200, 'NQ', 'INVT-XG 3KTL-S GRID-TIE INVERTER (WITH WI-FI STICK)']]],
      ['Solar panels', 'ReNew DCR bifacial PV module, 550 Wp (RPS2MH72BD550)', 'Nos', 5, 1, [['nz', 'ReNew', 12100, 'N375', 'RENEW DCR550 BIFACIAL PV MODULE RPS2MH72BD550']]],
      [$D, 'ACDB 1-5 kW, single phase', 'Nos', 18, 1, [['nz', 'L&T / Schutz', 1499, 'N376', '1-5KW SINGLE PHASE ACDB L&T/SCHUTZ'], ['gig', 'Havells Premium CH', 1500, 'G2086', 'ACDB 1-5 KW 1 PH HAVELLS PREMIUM CH']]],
      [$D, 'DCDB 1-5 kW, 1 in 1 out', 'Nos', 18, 1, [['nz', 'L&T / Schutz', 1749, 'N376', 'DCDB 1-5KW 1IN1 OUT L&T/SCHUTZ'], ['gig', 'Havells Premium CH', 1650, 'G2086', 'DCDB 1 IN 1 OUT 1 - 5 KW HAVELLS PREMIUM CH']]],
      [$D, 'ACDB 5-12 kW, three phase', 'Nos', 18, 1, [['gig', 'Havells Premium', 3500, 'G2422', 'ACDB 5-12 KW 3 PH HAVELLS PREMIUM']]],
      [$D, 'DCDB 4-8 kW, 2 in 2 out', 'Nos', 18, 1, [['gig', 'Havells / V-Guard Premium', 3400, 'G2422', 'DCDB 2 IN 2 OUT 4-8 KW HAVELLS VGUARD PREMIUM']]],
      [$M, 'Single phase energy meter', 'Nos', 18, 1, [['nz', 'L&T', 1689, 'N376', 'SINGLE PHASE ENERGY METER L&T'], ['gig', 'Visiontek', 1202.54, 'G2086', '1 PHASE ENERGY VISIONTEK']]],
      [$M, 'Single phase net meter', 'Nos', 18, 1, [['gig', 'Visiontek', 2734.74, 'G2262', '1 PHASE NET METER - VISIONTEK']]],
      [$M, '40 A DP isolator (2 pole)', 'Nos', 18, 1, [['nz', 'V-Guard', 224, 'N376', 'DP 40A ISOLATOR VGUARD(40ADPSWV-G)'], ['nz', 'Luker', 301.86, 'NQ', '40A DP ISOLATOR LUKER'], ['gig', 'V-Guard', 208.83, 'G1768', '40 /2P ISOLATOR V GUARD']]],
      [$M, 'Single phase meter box', 'Nos', 18, 1, [['nz', 'Estera', 679, 'N376', 'METER BOX 1-PHASE ESTERA'], ['gig', '', 510, 'G2086', '1 PHASE METER BOX']]],
      ['DC cables & connectors', 'DC 4 sq mm cable, black', 'm', 18, 1, [['nz', 'KEI', 57, 'NQ', 'DC BLACK 4 sq mm CABLE-KEI']]],
      ['AC cables & lugs', 'AC cable 4 sq mm copper, black', 'm', 18, 1, [['nz', 'Anchor', 61, 'NQ', 'AC ANCHOR 4 SQMM BLACK CU CABLE']]],
      ['AC cables & lugs', 'AC cable 4 sq mm copper, red', 'm', 18, 1, [['nz', 'Anchor', 61, 'NQ', 'AC ANCHOR 4 SQMM RED CU CABLE']]],
      [$E, 'SS lightning arrester, multi spike', 'Nos', 18, 1, [['gig', 'Excel', 1100, 'G1768', 'LA MULTI - EXCEL']]],
      [$E, 'Copper bonded earth rod 13.5 mm x 3 ft', 'Nos', 18, 1, [['nz', '', 251.80, 'NQ', 'CB EARTH ROD 3FEET 13.5MM']]],
      [$E, 'Earth pit chamber, square', 'Nos', 18, 1, [['gig', '', 200, 'G2086', 'EARTH PIT CHAMBER SQUARE']]],
      [$E, 'Earthing compound 8 kg', 'Nos', 18, 1, [['nz', 'Estera', 205.85, 'N376', 'EARTHING COMPOUND 8KG ESTERA'], ['gig', '', 109, 'G2086', 'COMPOUND 8KG']]],
      [$E, '50 sq mm T holder', 'Nos', 18, 1, [['gig', '', 6.35, 'G2422', '50 SQMM T HOLDER']]],
      [$C, 'Nylon cable tie (400*4.8) white', 'Nos', 18, 1, [['nz', 'Estera', 260, 'N376', 'NYLONE CABLE TIE (400*4.8) WHITE ESTERA']]],
      [$C, 'Cable tie 4.8*350 mm white', 'Nos', 18, 1, [['gig', '', 181, 'G2422', 'CABLE TIE 4.8*350MM WHITE']]],
    ],
  ];
}
/* Loads that once (flag acc_sup_v1). A listed item is found by name in any category, and skipped when it was renamed or deleted; a new
   item is added unless one of that name is there. The dealer price is never changed for an item that has one: it is only linked to the
   supplier price of the same amount (NetZero's first: v51 took them from its papers). An item with no dealer price and one supplier
   price uses it when it is a new item or the price is for the brand in the item's name; otherwise the owner picks. */
function acc_sup_v1($db) {
  if ($db->query("SELECT 1 FROM settings WHERE k='acc_sup_v1'")->fetch()) return;
  $d = acc_sup_v1_data();
  $one = function ($sql, $a) use ($db) { $s = $db->prepare($sql); $s->execute($a); return $s->fetch(PDO::FETCH_ASSOC); };
  $db->exec('BEGIN');
  try {
    $sid = [];
    foreach ($d['suppliers'] as $k => [$name, $tag, $phone, $email, $gstin, $addr]) {
      $r = $one('SELECT id FROM acc_suppliers WHERE lower(name)=lower(?)', [$name]);
      if (!$r) { $db->prepare('INSERT INTO acc_suppliers(name,tag,phone,email,gstin,address) VALUES(?,?,?,?,?,?)')->execute([$name, $tag, $phone, $email, $gstin, $addr]); $sid[$k] = (int)$db->lastInsertId(); }
      else $sid[$k] = (int)$r['id'];
    }
    $sort = (int)$db->query('SELECT COALESCE(MAX(sort),0) FROM acc_materials')->fetchColumn();
    foreach ($d['items'] as [$grp, $name, $unit, $gst, $new, $offers]) {
      $m = $one('SELECT id, rate, offer_id FROM acc_materials WHERE lower(trim(name))=lower(?)', [$name]);
      if (!$m) {
        if (!$new) continue;
        $db->prepare('INSERT INTO acc_materials(grp,name,unit,gst,rate,sort) VALUES(?,?,?,?,0,?)')->execute([$grp, $name, $unit, $gst, ++$sort]);
        $m = ['id' => (int)$db->lastInsertId(), 'rate' => 0, 'offer_id' => null];
      }
      $mid = (int)$m['id']; $ids = [];
      foreach ($offers as [$sk, $brand, $rate, $paper, $line]) {
        [$ref, $date] = $d['papers'][$paper];
        if ($one('SELECT id FROM acc_offers WHERE material_id=? AND supplier_id=? AND lower(brand)=lower(?)', [$mid, $sid[$sk], $brand])) continue;
        $db->prepare('INSERT INTO acc_offers(material_id,supplier_id,brand,rate,ref,on_date,note) VALUES(?,?,?,?,?,?,?)')->execute([$mid, $sid[$sk], $brand, $rate, $ref, $date, 'On the bill: ' . $line]);
        $ids[] = [(int)$db->lastInsertId(), (float)$rate, $sk];
      }
      if ($m['offer_id'] || !$ids) continue;
      $use = 0;
      if ((float)$m['rate'] > 0) {
        foreach (['nz', ''] as $pref) foreach ($ids as [$oid, $r, $sk]) if (!$use && abs($r - (float)$m['rate']) < 0.005 && ($pref === '' || $sk === $pref)) $use = $oid;
        if ($use) $db->prepare('UPDATE acc_materials SET offer_id=? WHERE id=?')->execute([$use, $mid]);
      } elseif (count($ids) === 1 && count($offers) === 1 && ($new || ($offers[0][1] !== '' && stripos($name, $offers[0][1]) !== false))) $db->prepare('UPDATE acc_materials SET rate=?, offer_id=?, updated=CURRENT_TIMESTAMP WHERE id=?')->execute([$ids[0][1], $ids[0][0], $mid]);
    }
    $db->exec("INSERT OR REPLACE INTO settings(k,v) VALUES('acc_sup_v1','1')");
    $db->exec('COMMIT');
  } catch (Throwable $e) { try { $db->exec('ROLLBACK'); } catch (Throwable $e2) { } throw $e; }
}
/* Usha Electricals, Trivandrum: tax invoice 23405/26-27 of 26-11-2026 (prices before GST, all 18 %). The owner sent the bill and asked
   to update the price list with it (2026-11-26), so unlike v1 these prices become the dealer prices in use; the older supplier prices
   stay under each item to switch back with Use. The bill gives no colour for the 6 sq mm cables, so the price goes on every colour.
   items: [category, name, unit, GST %, new item?, brand, price, the line as printed on the bill]. */
function acc_sup_v2_data() {
  $A = 'AC cables & lugs'; $DC = 'DC cables & connectors'; $P = 'Pipes & conduit fittings'; $C = 'Cable accessories & consumables';
  $dc = ['FINOLEX SOLAR CABLE 6SQ.MM', 'Finolex', 80.51]; $cu = ['6SQ.MM CU WIRE', '', 132];
  $items = [];
  foreach (['red', 'black'] as $col) $items[] = [$DC, "KEI / Polycab / V-Guard / Microtek – DC 6 sq mm cable, $col", 'm', 18, 0, $dc[1], $dc[2], $dc[0]];
  foreach (['red (phase R)', 'yellow (phase Y)', 'blue (phase B)', 'black (neutral)'] as $col) $items[] = [$A, "V-Guard / Polycab / Havells / equivalent – AC cable 6 sq mm, $col", 'm', 18, 0, $cu[1], $cu[2], $cu[0]];
  return [
    'supplier' => ['Usha Electricals', 'Usha', '0471-3570534, 9446435522', 'ushaelectricals@ymail.com', '32AAGFU0623D1ZS', 'Attakulangara, Trivandrum 695036', 'Other numbers: 8111889585, 9847492324'],
    'paper' => ['23405/26-27', '2026-11-26'],
    'items' => array_merge($items, [
      [$C, 'Heat shrink tube 5 mm', 'm', 18, 1, '', 12, 'H.S.TUBE 5 MM'],
      [$C, 'Heat shrink tube 7 mm', 'm', 18, 1, '', 13, 'H.S.TUBE 7 MM'],
      [$P, 'Precision – 20 mm PVC conduit adaptor', 'Nos', 18, 1, 'Precision', 7.88, 'PRECISION PVC ADAPTOR 20 M'],
      [$P, 'Steel reinforced flexible pipe 20 mm', 'm', 18, 1, '', 48, 'STEEL REINFORCED FLE PIPE 20MM'],
      [$P, 'PVC flexible coupling 20 mm', 'Nos', 18, 1, '', 7.10, 'FLEXIBLE COUPLING PVC 20'],
      [$C, 'Portable gas torch', 'Nos', 18, 1, '', 161.02, 'GAS PORTABLE'],
    ]),
  ];
}
/* Loads that once (flag acc_sup_v2): see acc_sup_bills. */
function acc_sup_v2($db) { acc_sup_bills($db, 'acc_sup_v2', [acc_sup_v2_data()]); }
/* GIG Automation tax invoice GIGBBTV/26-2711 of 27-11-2026 and Transformers and Electrical Industries tax invoice A 18176/26-27 of
   23-11-2026 (prices before GST, all 18 %). Sent by the owner on 2026-11-28 to update the price list, so as in v2 the prices become the
   dealer prices in use. Owner's rule (2026-11-28): only the Visiontek 3 phase meter is a new item; the cable tie,
   J hook and ACDB 10 kW lines are left out (already on the owner's list). GIG prints a brand (EXCEL) on lines it billed earlier without one: those get a row of their own, the older row stays. */
function acc_sup_v3_data() {
  $E = 'Earthing & lightning protection'; $M = 'Metering & isolation'; $D = 'Distribution boards';
  return [
    ['supplier' => ['GIG Automation', 'GIG', '', '', '32AEVPJ2210A1Z6', 'Chittazha, near Vattappara, Trivandrum', ''],
     'paper' => ['GIGBBTV/26-2711', '2026-11-27'],
     'items' => [
      [$M, 'Three phase energy meter', 'Nos', 18, 1, 'Visiontek', 3562.71, '3 PHASE ENERGY METER - VISIONTEK'],
      [$E, 'Excel Earthings – Earthing compound 10 kg bag', 'Nos', 18, 0, 'Excel', 220, 'COMPOUND 10 KG EXCEL'],
      [$E, 'Copper conductor earthing, 10 SWG', 'kg', 18, 0, '', 1490, '10 SWG BARE COPPER'],
      [$E, 'Excel Earthings – SS lightning arrester 14 mm x 1 m, single spike, insulated base', 'Nos', 18, 0, 'Excel', 620, 'LA SINGLE - EXCEL'],
      [$E, 'Excel Earthings – ISI nickel sealed copper bonded earth rod 14 mm x 1.2 m', 'Nos', 18, 0, '', 203, '4 FT EARTH ROD'],
      [$M, 'Excel Earthings – 3 phase powder coated meter box with isolator provision (344x340x135x0.8 mm)', 'Nos', 18, 0, 'Excel', 1200, '3 PHASE METER BOX EXCEL'],
      [$E, 'Excel Earthings – Earth pit chamber 18 x 18 cm PVC', 'Nos', 18, 0, 'Excel', 300, 'EARTH PIT CHAMBER EXCEL'],
      [$E, '50 sq mm T holder', 'Nos', 18, 0, '', 6, '50 SQMM T HOLDER'],
     ]],
    ['supplier' => ['Transformers and Electrical Industries', 'TEI', '9495221386, 9142548600', 'rappaimenacherry@gmail.com', '32BWAPM8507K1ZH', 'Thathappilly, N. Paravur, Ernakulam, Kerala 683520', ''],
     'paper' => ['A 18176/26-27', '2026-11-23'],
     'items' => [
      [$D, 'DCDB 10 kW 1-in-1-out for SolarEdge, double fuse: Citel DS50 PV 1000 V DC SPD, Mersen 30 A fuse holders, 32 A 1000 V DC isolator, Premium 12-way DB, Polycab 6 sq mm cable', 'Nos', 18, 0, 'Premium', 5800, 'DCDB 1 IN 1 OUT 10KW , PREMIUM DB'],
     ]],
  ];
}
function acc_sup_v3($db) { acc_sup_bills($db, 'acc_sup_v3', acc_sup_v3_data()); }
/* Deye hybrid inverters and lithium batteries: price list the owner got on WhatsApp, sent 2026-11-28 ("+ means GST": prices are before
   GST). No supplier was named, so these are plain dealer prices. GST: solar inverters 5 % (as the other inverters), lithium batteries 18 %.
   items: [category, name, unit, GST %, new item?, brand, price, the line as sent]; the battery category is set in acc_sup_v4. */
function acc_sup_v4_data($bat = 'Batteries') {
  $I = 'Inverter & optimizers'; $items = [];
  foreach ([['3 kW, single phase, 24 V', 69204, '3KW 1PH 24V'], ['3 kW, single phase, 48 V', 69505, '3KW 1PH 48V'], ['3.6 kW, single phase, 48 V', 76841, '3.6KW 1PH 48V'],
            ['5 kW, single phase, 48 V', 81975, '5KW 1PH 48V'], ['6 kW, single phase, 48 V', 84910, '6KW 1PH 48V'], ['8 kW, single phase, 48 V', 119387, '8KW 1PH 48V'],
            ['5 kW, three phase, 48 V', 123055, '5KW 3PH 48V'], ['8 kW, three phase, 48 V', 156065, '8KW 3PH 48V'], ['10 kW, three phase, 48 V', 161933, '10KW 3PH 48V'],
            ['12 kW, three phase, 48 V', 167069, '12KW 3PH 48V'], ['15 kW, three phase, 48 V', 212550, '15KW 3PH 48V']] as [$n, $r, $l])
    $items[] = [$I, "Deye hybrid inverter $n", 'Nos', 5, 1, 'Deye', $r, "DEYE HYBRID $l INVERTER"];
  $items[] = [$bat, 'Deye SE-F5 Plus LV lithium battery, 100 Ah (rack/wall)', 'Nos', 18, 1, 'Deye', 87245, 'BATTERY SE-F5 PLUS (RACK/WALL) 100AH'];
  $items[] = [$bat, 'Deye SE-F12 LV lithium battery, 230 Ah', 'Nos', 18, 1, 'Deye', 170017, 'BATTERY LV SE-F12 230AH'];
  $items[] = [$bat, 'Deye SE-F16 LV lithium battery, 314 Ah', 'Nos', 18, 1, 'Deye', 201336, 'BATTERY LV SE- F16 314 AH'];
  return [['supplier' => null, 'paper' => ['', '2026-11-28'], 'items' => $items]];
}
/* Once (flag acc_sup_v4). Batteries go in a category the owner already made whose name starts with "batter" (any case), else a new
   category "Batteries" (added to settings acc_groups so it shows as an added category). */
function acc_sup_v4($db) {
  if ($db->query("SELECT 1 FROM settings WHERE k='acc_sup_v4'")->fetch()) return;
  acc_sup_bills($db, 'acc_sup_v4', acc_sup_v4_data(acc_bat_grp($db)));
}
/* The battery category: one the owner already made whose name starts with "batter" (any case), else "Batteries" is added to settings
   acc_groups so it shows as an added category. */
function acc_bat_grp($db) {
  $own = json_decode((string)($db->query("SELECT v FROM settings WHERE k='acc_groups'")->fetchColumn() ?: ''), true);
  $own = is_array($own) ? array_values(array_map('strval', $own)) : [];
  $bat = '';
  foreach (array_merge($own, $db->query("SELECT DISTINCT grp FROM acc_materials WHERE grp IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN)) as $g) if (!$bat && stripos(trim((string)$g), 'batter') === 0) $bat = (string)$g;
  if (!$bat) { $bat = 'Batteries'; $own[] = $bat; $db->prepare("INSERT OR REPLACE INTO settings(k,v) VALUES('acc_groups',?)")->execute([json_encode($own)]); }
  return $bat;
}
/* The owner named the supplier of the Deye list afterwards (2026-11-28): Rensolve, distributor. Once (flag acc_sup_v5): Rensolve is added
   and each Deye item still on the list (by name) gets Rensolve's price as a supplier price, which its dealer price follows; nothing new
   is added, and a price the owner changed since v4 is replaced by the list price. */
function acc_sup_v5_data() {
  $d = acc_sup_v4_data()[0];
  return [['supplier' => ['Rensolve', 'Rensolve', '', '', '', '', 'Distributor (Deye inverters and batteries)'],
    'paper' => ['WhatsApp price list', '2026-11-28'],
    'items' => array_map(function ($i) { $i[4] = 0; return $i; }, $d['items'])]];
}
function acc_sup_v5($db) { acc_sup_bills($db, 'acc_sup_v5', acc_sup_v5_data()); }
/* Usha Electricals tax invoice 23961/26-27 of 02-12-2026 (prices before GST, all 18 %). The owner sent it on 2026-12-03 to add to the
   price list and update Usha's prices, so as in v2 the bill's prices become the dealer prices in use; older prices stay under each item.
   Lines that are a product already on the list go there (Usha's price row per brand); the rest are new items. The 4 sq mm wire and the
   screw packets are billed per coil / packet, so they are items of their own in that unit, not the per-metre / per-piece items. */
function acc_sup_v6_data() {
  $A = 'AC cables & lugs'; $DC = 'DC cables & connectors'; $M = 'Metering & isolation'; $E = 'Earthing & lightning protection';
  $P = 'Pipes & conduit fittings'; $C = 'Cable accessories & consumables';
  return [['supplier' => ['Usha Electricals', 'Usha', '0471-3570534, 9446435522', 'ushaelectricals@ymail.com', '32AAGFU0623D1ZS', 'Attakulangara, Trivandrum 695036', 'Other numbers: 8111889585, 9847492324'],
    'paper' => ['23961/26-27', '2026-12-02'],
    'items' => [
      [$E, 'Copper conductor earthing, 10 SWG', 'kg', 18, 0, '', 1550, 'COPPER'],
      [$A, 'Polycab Etira copper wire 4 sq mm, coil', 'Coil', 18, 1, 'Polycab', 5677.97, 'POLYCAB ETIRA COPPER WIRE 4 SQ.MM'],
      [$M, '40 A DP isolator (2 pole)', 'Nos', 18, 0, 'L&T', 457.50, 'L&T MCB ISOLATOR 40A 2P'],
      [$M, 'Single phase meter box', 'Nos', 18, 0, 'Safe Tech', 677.97, 'SAFE TECH METER BOX SINGLE PHASE METER ONLY'],
      [$P, 'Precision – PVC trunking 100 x 50 mm', 'm', 18, 1, 'Precision', 540, 'PRECISION PVC TRUNKING 100X50'],
      [$P, 'Precision – PVC trunking end cap 100 x 50 mm (PMTC100X50)', 'Nos', 18, 1, 'Precision', 45.75, 'PRECISION END CAP PMTC100X50'],
      [$P, 'Philips head SS sheet metal screw 25 x 6 mm, packet of 1000', 'Packet', 18, 1, '', 529.66, 'PHILIPS HEAD SS SHEET METAL SCREW 25X6 PKT 1000NOS'],
      [$P, 'Philips head SS sheet metal screw 32 x 6 mm, packet of 500', 'Packet', 18, 1, '', 326.27, 'PHILIPS HEAD SS SHEET METAL SCREW 32X6 PKT 500NOS'],
      [$E, 'Earthing 16 sq mm aluminium multi iconic', 'm', 18, 0, 'Empire', 30, 'EMPIRE ALU WIRE 1C X 16 SQ MM'],
      [$E, 'Excel Earthings – Aluminium down conductor 8 mm, PVC insulated', 'm', 18, 0, '', 83.05, 'ALUMINIUM CONDUCTOR 8MM'],
      [$E, 'Nylon supporter for 8 mm aluminium conductor', 'Nos', 18, 1, '', 8, 'NYLON SUPPORTER FOR ALU CONDUCTOR 8MM'],
      [$P, 'Self screw (25 x 8, 32 x 6, 38 x 6 mm)', 'Nos', 18, 1, '', 1.50, 'SELF SCREW 25X8 32X6 38X6'],
      [$DC, 'Microtek – MC4 PV connector pair', 'Nos', 18, 0, '', 25, 'MC 4 CONNECTOR SOLAR CAT.SY-MC4-1'],
      [$C, 'MC4 crimping tool (2546B)', 'Nos', 18, 1, '', 932.20, 'CRIMPING TOOL FOR MC4 2546B'],
      [$E, 'Excel Earthings – Earth pit chamber 18 x 18 cm PVC', 'Nos', 18, 0, 'Excel', 317.80, 'EXCEL DRAIN BOX 18X18'],
      [$E, 'SS lightning arrester, multi spike', 'Nos', 18, 0, 'Excel', 1228.81, 'EXCEL LIGHTING ARRESTOR 1MTR M/SPIKE'],
      [$E, 'Copper bonded earth rod 13.5 mm x 3 ft', 'Nos', 18, 0, '', 177.97, 'CB EARTH ROD 3 FT 13MM'],
      [$M, 'Single phase energy meter', 'Nos', 18, 0, 'Visiontek', 1313.56, 'VISIONTEK ENERGY METER SP'],
    ]]];
}
function acc_sup_v6($db) { acc_sup_bills($db, 'acc_sup_v6', acc_sup_v6_data()); }
/* Green Factory ("India's first renewable energy supermarket"): WhatsApp price list the owner sent on 2026-12-06 ("update price list,
   add Green Factory as new supplier"). "+" = GST extra, so prices are before GST; the owner said the two L&T meters (no "+") are too.
   Owner's choices (2026-12-06): every line goes in, the ones not on the list as new items; Green Factory's prices are rows only, so an
   item that already has a dealer price keeps it, and an item at 0 or a new one takes Green Factory's ('keep'). Panels are priced per Wp
   on the list, so the item price is Wp x rate. Where the list gives no size or unit the line is kept as printed (Lapp DC cable is taken
   as 4 sq mm, the price of Polycab 4 sq mm; the 20 / 25 mm RPVC pipe is per metre, as its price says; the Solis inverter has no kW).
   items: [category, name, unit, GST %, new item?, brand, price, the line as printed]. */
function acc_sup_v7_data() {
  $I = 'Inverter & optimizers'; $SP = 'Solar panels'; $ST = 'Structure & supports'; $D = 'Distribution boards'; $M = 'Metering & isolation';
  $DC = 'DC cables & connectors'; $A = 'AC cables & lugs'; $E = 'Earthing & lightning protection'; $P = 'Pipes & conduit fittings';
  $C = 'Cable accessories & consumables';
  $ac6 = 'V-Guard / Polycab / Havells / equivalent – AC cable 6 sq mm, '; $dc6 = 'KEI / Polycab / V-Guard / Microtek – DC 6 sq mm cable, ';
  $items = [
    [$D, 'ACDB 1-5 kW, single phase', 'Nos', 18, 0, 'GF', 1550, 'GF ACDB 1-5KW 1PH'],
    [$D, 'DCDB 1-5 kW, 1 in 1 out', 'Nos', 18, 0, 'GF', 1800, 'GF DCDB 2-5KW 1 IN 1 OUT'],
    [$D, 'DCDB 4-8 kW, 2 in 2 out', 'Nos', 18, 0, 'Havells Premium', 4000, 'PREMIUM DCDB 4-8KW 2 IN 2 OUT – HAVELLS'],
    [$D, 'ACDB 5-12 kW, three phase', 'Nos', 18, 0, 'Havells Premium', 3600, 'PREMIUM ACDB 5-10KW 3PH – HAVELLS'],
    [$D, 'DCDB 10-12 kW, 2 in 2 out', 'Nos', 18, 1, 'Havells Premium', 5750, 'PREMIUM DCDB 10-12KW 2 IN 2 OUT – HAVELLS'],
    [$DC, 'DC 4 sq mm cable, black', 'm', 18, 0, 'Polycab', 66, 'DC CABLE POLYCAB - BLACK 4 SQMM'],
    [$DC, 'DC 4 sq mm cable, black', 'm', 18, 0, 'Lapp', 66, 'DC CABLE LAPP – BLACK'],
    [$DC, 'DC 4 sq mm cable, red', 'm', 18, 1, 'Polycab', 95, 'DC CABLE POLYCAB - RED 4 SQMM'],
    [$DC, 'DC 4 sq mm cable, red', 'm', 18, 1, 'Lapp', 66, 'DC CABLE LAPP – RED'],
    [$DC, $dc6 . 'red', 'm', 18, 0, 'Polycab', 95, 'DC CABLE POLYCAB - 6 SQMM'],
    [$DC, $dc6 . 'black', 'm', 18, 0, 'Polycab', 95, 'DC CABLE POLYCAB - 6 SQMM'],
    [$A, 'AC cable 4 sq mm copper, red', 'm', 18, 0, 'RR', 70, 'AC CABLE RR- 4 SQMM RED'],
    [$A, 'AC cable 4 sq mm copper, black', 'm', 18, 0, 'RR', 70, 'AC CABLE RR - 4 SQMM BLACK'],
    [$A, 'AC cable 4 sq mm copper, blue', 'm', 18, 1, 'RR', 70, 'AC CABLE RR- 4 SQMM BLUE'],
    [$A, 'AC cable 4 sq mm copper, yellow', 'm', 18, 1, 'RR', 70, 'AC CABLE RR - 4 SQMM YELLOW'],
    [$A, 'Earth wire 2.5 sq mm copper, green', 'm', 18, 1, 'RR', 42, 'EARTH RR - 2.5 SQMM GREEN'],
    [$A, $ac6 . 'black (neutral)', 'm', 18, 0, 'RR', 95, 'AC CABLE RR - 6 SQMM BLACK'],
    [$A, $ac6 . 'green (earth)', 'm', 18, 1, 'RR', 95, 'AC CABLE RR - 6 SQMM GREEN'],
    [$A, $ac6 . 'red (phase R)', 'm', 18, 0, 'RR', 95, 'AC CABLE RR - 6 SQMM RED'],
    [$A, $ac6 . 'blue (phase B)', 'm', 18, 0, 'RR', 95, 'AC CABLE RR - 6 SQMM BLUE'],
    [$A, $ac6 . 'yellow (phase Y)', 'm', 18, 0, 'RR', 95, 'AC CABLE RR - 6 SQMM YELLOW'],
    [$M, 'Single phase energy meter', 'Nos', 18, 0, 'L&T', 1900, '1PH METER (TESTED)- L&T'],
    [$M, 'L&T – 3 phase energy meter', 'Nos', 18, 0, 'L&T', 5120, '3PH METER (TESTED)- L&T'],
    [$M, 'Single phase meter box', 'Nos', 18, 0, 'Fujitec', 742, 'FUJITEC METER BOX'],
    [$M, 'Single phase meter box', 'Nos', 18, 0, 'Excel', 900, 'EXCEL METER BOX SINGLE PHASE'],
    [$M, 'Single phase meter box', 'Nos', 18, 0, 'Safe Tech', 1050, 'SAFETECH METER BOX'],
    [$E, 'Excel Earthings – ISI nickel sealed copper bonded earth rod 14 mm x 1.2 m', 'Nos', 18, 0, 'Excel', 320, 'COPPER BONDED ROD 14X1220MMX 100MICRONS (EXCEL)'],
    [$E, 'Excel Earthings – Earthing compound 10 kg bag', 'Nos', 18, 0, 'Excel', 190, 'EARTHING COMPOUND 10 KG (EXCEL)'],
    [$E, 'Excel Earthings – Earth pit chamber 18 x 18 cm PVC', 'Nos', 18, 0, 'Excel', 290, 'EARTH PIT CHAMBER 18X18CM (EXCEL)'],
    [$E, 'Excel Earthings – SS terminal strip, 4 pole', 'Nos', 18, 0, 'Excel', 160, 'EARTH BENCH- 4 HOLE (EXCEL)'],
    [$E, 'SS lightning arrester, multi spike', 'Nos', 18, 0, 'Excel', 1050, 'LIGHTNING ARRESTOR 20X1000MM MULTI SPIKE (EXCEL)'],
    [$E, '50 sq mm AL cable MC, yellow with green', 'm', 18, 0, 'Excel', 95, 'AL 50 SQMM CABLE (EXCEL)'],
    [$DC, 'MC4 connector, female', 'Nos', 18, 1, '', 16, 'MC4 CONNECTOR - FEMALE'],
    [$DC, 'MC4 connector, male', 'Nos', 18, 1, '', 16, 'MC4 CONNECTOR – MALE'],
    [$DC, 'MC4 connector, female', 'Nos', 18, 1, 'Stäubli', 56, 'MC4 CONNECTOR – FEMALE (STAUBLI)'],
    [$DC, 'MC4 connector, male', 'Nos', 18, 1, 'Stäubli', 56, 'MC4 CONNECTOR – MALE (STAUBLI)'],
    [$D, 'DC MCB 2 pole 20 A', 'Nos', 18, 1, 'ABB', 850, '2P 20A DC MCB – ABB'],
    [$D, 'AC MCB 2 pole 32 A', 'Nos', 18, 1, 'ABB', 453, '2P 32A AC MCB – ABB'],
    [$D, 'AC MCB 2 pole 25 A', 'Nos', 18, 1, 'ABB', 453, '2P 25A AC MCB – ABB'],
    [$D, 'AC MCB 2 pole 20 A', 'Nos', 18, 1, 'ABB', 453, '2P 20A AC MCB – ABB'],
    [$M, '40 A DP isolator (2 pole)', 'Nos', 18, 0, 'ABB', 398, '2P 40A ISOLATOR - ABB'],
    [$M, 'DC isolator 4 pole 32 A, 1000 V', 'Nos', 18, 1, 'ABB', 3000, '4P 1000V 32A DC ISOLAOR – ABB'],
    [$D, 'DC MCB 2 pole 32 A, 500 V', 'Nos', 18, 1, 'ABB', 815, '2P 500V 32A DC MCB – ABB'],
    [$D, 'DC SPD 1000 V', 'Nos', 18, 1, 'Mersen', 2200, 'DC SPD 1000V – MERSEN'],
    [$D, 'DC SPD 600 V', 'Nos', 18, 1, 'Mersen', 828, 'DC SPD 600V – MERSEN'],
    [$D, 'AC SPD single phase, 2 pole 320 V', 'Nos', 18, 1, 'Mersen', 828, '1PH AC SPD - MERSEN (2P 320V AC SPD - MERSEN)'],
    [$D, 'Fibox enclosure 380 x 280 x 130 mm', 'Nos', 18, 1, 'Fibox', 1824, 'FIBOX - 380*280*130'],
    [$D, 'Fibox enclosure 255 x 180 x 100 mm', 'Nos', 18, 1, 'Fibox', 1104, 'FIBOX - 255*180*100'],
    [$D, 'Fibox enclosure 180 x 180 x 100 mm', 'Nos', 18, 1, 'Fibox', 682, 'FIBOX - 180*180*100'],
    [$D, 'Fibox enclosure 180 x 130 x 100 mm', 'Nos', 18, 1, 'Fibox', 650, 'FIBOX - 180*130*100'],
    [$P, 'RPVC conduit pipe 20 mm, medium', 'm', 18, 1, 'Balco', 23.66, '20MM MEDIUM BALCO RPVC'],
    [$P, 'Aizer – 20 mm PVC conduit slip bend', 'Nos', 18, 0, 'Balco', 7.50, '20MM MEDIUM BALCO PVC BEND'],
    [$P, 'Aizer – 20 mm PVC conduit elbow', 'Nos', 18, 0, 'Balco', 7.36, '20MM BALCO PP ELBOW'],
    [$P, 'Aizer – 20 mm PVC conduit coupler', 'Nos', 18, 0, 'Balco', 3.36, '20MM BALCO PVC COUPLER'],
    [$P, 'Aizer – 20 mm PVC conduit tee', 'Nos', 18, 0, 'Balco', 3.84, '20MM BALCO PP TEE'],
    [$P, 'RPVC conduit pipe 25 mm, medium', 'm', 18, 1, 'Balco', 28.56, '25MM MEDIUM BALCO RPVC'],
    [$P, '25 mm PVC conduit bend', 'Nos', 18, 1, 'Balco', 6.70, '25MM MEDIUM BALCO PVC BEND'],
    [$P, '25 mm PVC conduit coupler', 'Nos', 18, 1, 'Balco', 7.70, '25MM BALCO PVC COUPLER'],
    [$P, '25 mm PVC conduit elbow', 'Nos', 18, 1, 'Balco', 7.70, '25MM MEDIUM BALCO PVC ELBOW'],
    [$P, '25 mm PVC conduit tee', 'Nos', 18, 1, 'Balco', 5.06, '25MM BALCO PP TEE'],
    [$P, 'Conduit saddle 20 mm', 'Nos', 18, 1, '', 1.38, 'SADDLE 20MM'],
    [$P, 'Conduit saddle 25 mm', 'Nos', 18, 1, '', 1.92, 'SADDLE 25MM'],
    [$C, 'Nylon cable tie 150 x 3.6 mm, packet', 'Packet', 18, 1, '', 90, 'CABLE TIE 150X3.6MM'],
    [$E, 'Copper conductor earthing, 12 SWG', 'kg', 18, 1, '', 1750, '12 SWG CU'],
    [$E, 'Copper conductor earthing, 10 SWG', 'kg', 18, 0, '', 1750, '10 SWG CU'],
    [$E, 'Copper conductor earthing, 8 SWG', 'kg', 18, 1, '', 1750, '8 SWG CU'],
    [$C, 'Cable sleeve 5 mm', 'Nos', 18, 1, '', 10, 'CABLE SLEEV 5MM RED / BLACK / BLUE / YELLOW @ ₹10 (GREEN 5MM @ ₹13)'],
    [$C, '8 mm plastic sleeve', 'Nos', 18, 0, '', 11, 'CABLE SLEEV 8MM RED / BLACK / YELLOW / BLUE'],
    [$ST, 'Nut bolt 4 mm', 'Nos', 18, 1, '', 4, '4MM NUT BOLT'],
    [$ST, 'Nut bolt 6 mm', 'Nos', 18, 1, '', 10, '6MM NUT BOLT'],
    [$ST, 'Nut bolt 8 mm x 2 1/2"', 'Nos', 18, 1, '', 23.5, "8MM NUT BOLT 2 1/2''"],
    [$A, 'Eye lug 4-6 sq mm', 'Nos', 18, 1, '', 7.21, '4*6 EYE LUG'],
    [$A, 'Flat lug 4 sq mm', 'Nos', 18, 1, '', 3, '4 FLAT LUG'],
    [$A, 'Ring lug 4 sq mm', 'Nos', 18, 1, '', 4, '4 RING'],
    [$A, 'Eye lug 10 sq mm', 'Nos', 18, 1, '', 8, '10 EYE LUG'],
    [$A, 'Ring lug 10 sq mm', 'Nos', 18, 1, '', 7.2, '10 RING LUG'],
    [$C, 'Paint, 1 litre', 'Nos', 18, 1, '', 600, 'PAINT 1L'],
    [$C, 'Paint roller', 'Nos', 18, 1, '', 25, 'ROLLER'],
    [$C, 'Thinner', 'Nos', 18, 1, '', 106, 'THINNER'],
    [$ST, 'Mid clamp', 'Nos', 18, 1, '', 22, 'MID CLAMP'],
    [$ST, 'End clamp', 'Nos', 18, 1, '', 20, 'END CLAMP'],
    [$ST, 'FRP walkway', 'Nos', 18, 1, '', 650, 'FRP WALKWAY'],
    [$DC, 'MC4 Y connector', 'Nos', 18, 1, '', 225, 'Y CONNECTOR'],
    [$ST, 'Anchor bolt 8 mm', 'Nos', 18, 1, '', 12.20, '8MM ANCHOR BOLT'],
    [$P, 'Drywall screw 3.5 x 50 mm', 'Nos', 18, 1, '', 1.50, 'DRY WALL SCREW 3.5*50'],
    [$P, 'Drywall screw 1 1/4"', 'Nos', 18, 1, '', 1, 'DRY WALL SCREW 1 1/4”'],
    [$P, 'Self screw 3/4"', 'Nos', 18, 1, '', 3, "SELF SCREW 3/4''"],
    [$P, 'Self screw 1 1/2"', 'Nos', 18, 1, '', 8, "1 1/2'' SELF SCREW"],
    [$P, 'Fischer plug, packet', 'Packet', 18, 1, 'Fischer', 50, 'FISCHER PLUG'],
    [$ST, 'Tar sheet', 'Nos', 18, 1, '', 111.86, 'TAR SHEET'],
    [$D, 'MCB DIN rail', 'Nos', 18, 1, '', 75, 'MCB RAIL'],
    [$D, 'MCB channel, 1 m', 'Nos', 18, 1, '', 81.6, 'MCB CHANNEL 1M'],
    [$C, 'Welding rod', 'Packet', 18, 1, '', 450, 'WELDING ROD'],
    [$C, 'Cutting wheel 4"', 'Nos', 18, 1, 'Bullet', 12.204, 'CUTTING WHEEL BULLET GREEN 4"'],
    [$C, 'Nylon holder', 'Nos', 18, 1, '', 10.50, 'NYLON HOLDER'],
    [$ST, 'HDGI mounting structure, 3 kW set', 'Set', 18, 1, '', 12000, '3KW HDGI STRUCTURE'],
    [$ST, 'HDGI mounting structure, 5 kW set', 'Set', 18, 1, '', 20000, '5KW HDGI STRUCTURE'],
    [$SP, 'Adani DCR bifacial panel, 555 Wp', 'Nos', 5, 1, 'Adani', 555 * 24.5, 'Adani Bifacial 555wp 24.5+tax (₹24.5 per Wp)'],
    [$SP, 'Adani DCR TOPCon panel, 635 Wp', 'Nos', 5, 1, 'Adani', 635 * 27, 'AdaniTopcon 635wp. 27+tax (₹27 per Wp)'],
    [$SP, 'Adani non-DCR TOPCon panel, 630 Wp', 'Nos', 5, 1, 'Adani', 630 * 15.75, 'AdaniTopcon non dcr. 630wp15.75tax (₹15.75 per Wp)'],
    [$I, 'Solis on-grid string inverter (kW not on the list)', 'Nos', 5, 1, 'Solis', 18500, 'STRING INVERTER SOLIS INVERTER'],
  ];
  foreach ([[3, 22000], [4, 27500], [5, 33000], [6, 56000], [8, 58000], [10, 60000], [12, 70000], [15, 86000], [20, 91000], [33, 135000], [50, 171000], [125, 375000]] as [$kw, $r])
    $items[] = [$I, "Sungrow on-grid inverter $kw kW", 'Nos', 5, 1, 'Sungrow', $r, "SUNGROW {$kw}KW"];
  $items[] = [$I, 'Sparq advanced micro inverter', 'Nos', 5, 1, 'Sparq', 21000, 'SPARQ ADVANCED MICRO INVERTER'];
  $items[] = [$I, 'JSG micro inverter', 'Nos', 5, 1, 'JSG', 9000, 'JSG'];
  return [['supplier' => ['Green Factory', 'Green Factory', '77080 00313, 89433 45741, 89433 45715', 'info@greenfactoryindia.com', '', '', "India's first renewable energy supermarket · www.greenfactoryindia.com"],
    'paper' => ['WhatsApp price list', '2026-12-06'], 'said' => 'On the price list: ', 'keep' => true, 'items' => $items]];
}
function acc_sup_v7($db) { acc_sup_bills($db, 'acc_sup_v7', acc_sup_v7_data()); }
/* POM Systems & Services Pvt. Ltd., Bengaluru (maker of POM hybrid inverters and LiFePO4 batteries): proforma invoice
   POM/EKM/SPS/FAAB/2026/191 of 10-12-2026, sent by the owner the same day ("update product and price list"). Prices before GST:
   the inverter at 5 % (8,500 on 1,70,000), the battery at 18 % (13,050 on 72,500); total 2,64,050. Both are new items, so POM's
   prices are their dealer prices in use. The paper's terms go in the supplier note; its bank details stay out of code.
   items: [category, name, unit, GST %, new item?, brand, price, the line as printed]; the battery category is set in acc_sup_v8. */
function acc_sup_v8_data($bat = 'Batteries') {
  return [['supplier' => ['POM Systems & Services Pvt. Ltd.', 'POM', '+91 9663370222, 080-28372296, +91 9844034106', 'info@pompower.in', '29AACCP0728K1Z9',
      'No-75, 6th Main, 3rd Phase, Peenya Industrial Area, Bengaluru 560058 (registered office & factory)',
      'Marketing office: No-2, D-01, 1st Floor, Solus Jain Heights, 1st Cross, JC Road, opp. Bangalore Stock Exchange, Bengaluru 560027. Also pompower@pompower.in. '
      . 'Terms on proforma 191 (10-12-2026): 100 % advance; delivery 1-2 weeks from the purchase order; warranty 10 years for hybrid inverters with LiFePO4 batteries, 6000 cycles for batteries (whichever is earlier).'],
    'paper' => ['POM/EKM/SPS/FAAB/2026/191', '2026-12-10'], 'said' => 'On the proforma invoice: ',
    'items' => [
      ['Inverter & optimizers', 'POM hybrid solar inverter 10 kW, three phase, 48 V, IP66', 'Nos', 5, 1, 'POM', 170000, '10 kWp, 3Ph 48V IP66 Hybrid Solar Inverter'],
      [$bat, 'POM LiFePO4 lithium battery 51.2 V, 100 Ah', 'Nos', 18, 1, 'POM', 72500, '51.2 V, 100Ah Life PO4 Battery'],
    ]]];
}
function acc_sup_v8($db) {
  if ($db->query("SELECT 1 FROM settings WHERE k='acc_sup_v8'")->fetch()) return;
  acc_sup_bills($db, 'acc_sup_v8', acc_sup_v8_data(acc_bat_grp($db)));
}
/* Loads supplier bills once (flag $flag): the supplier is found by name or added; a listed item is found by name in any category and
   skipped when it was renamed or deleted; a new item is added unless one of that name is there. Each item gets the bill's price (one per
   item + supplier + brand, so a price already there is replaced) and its dealer price follows it. A list with supplier null only sets
   the dealer price (not linked to a supplier price). Optional per list: 'keep' => true adds the prices as rows only, so an item that
   already has a dealer price keeps it (an item at 0, or one just added, takes the first of the list's prices for it); 'said' = the
   note's prefix before the line as printed (default "On the bill: "). */
function acc_sup_bills($db, $flag, $bills) {
  $chk = $db->prepare('SELECT 1 FROM settings WHERE k=?'); $chk->execute([$flag]);
  if ($chk->fetch()) return;
  $one = function ($sql, $a) use ($db) { $s = $db->prepare($sql); $s->execute($a); return $s->fetch(PDO::FETCH_ASSOC); };
  $db->exec('BEGIN');
  try {
    foreach ($bills as $d) {
      $sid = 0;
      if ($d['supplier']) {
        [$name, $tag, $phone, $email, $gstin, $addr, $note] = $d['supplier'];
        $r = $one('SELECT id FROM acc_suppliers WHERE lower(name)=lower(?)', [$name]);
        if (!$r) { $db->prepare('INSERT INTO acc_suppliers(name,tag,phone,email,gstin,address,note) VALUES(?,?,?,?,?,?,?)')->execute([$name, $tag, $phone, $email, $gstin, $addr, $note]); $sid = (int)$db->lastInsertId(); }
        else $sid = (int)$r['id'];
      }
      [$ref, $date] = $d['paper'];
      $said = $d['said'] ?? 'On the bill: '; $keep = !empty($d['keep']);
      $sort = (int)$db->query('SELECT COALESCE(MAX(sort),0) FROM acc_materials')->fetchColumn();
      foreach ($d['items'] as [$grp, $iname, $unit, $gst, $new, $brand, $rate, $line]) {
        $m = $one('SELECT id, rate, offer_id FROM acc_materials WHERE lower(trim(name))=lower(?)', [$iname]);
        if (!$m) {
          if (!$new) continue;
          $db->prepare('INSERT INTO acc_materials(grp,name,unit,gst,rate,sort) VALUES(?,?,?,?,0,?)')->execute([$grp, $iname, $unit, $gst, ++$sort]);
          $m = ['id' => (int)$db->lastInsertId(), 'rate' => 0, 'offer_id' => null];
        }
        $mid = (int)$m['id'];
        if (!$sid) { $db->prepare('UPDATE acc_materials SET rate=?, offer_id=NULL, updated=CURRENT_TIMESTAMP WHERE id=?')->execute([$rate, $mid]); continue; } /* no supplier: a plain dealer price */
        $o = $one('SELECT id FROM acc_offers WHERE material_id=? AND supplier_id=? AND lower(brand)=lower(?)', [$mid, $sid, $brand]);
        if ($o) { $oid = (int)$o['id']; $db->prepare('UPDATE acc_offers SET rate=?, ref=?, on_date=?, note=?, updated=CURRENT_TIMESTAMP WHERE id=?')->execute([$rate, $ref, $date, $said . $line, $oid]); }
        else { $db->prepare('INSERT INTO acc_offers(material_id,supplier_id,brand,rate,ref,on_date,note) VALUES(?,?,?,?,?,?,?)')->execute([$mid, $sid, $brand, $rate, $ref, $date, $said . $line]); $oid = (int)$db->lastInsertId(); }
        if ($keep && (float)$m['rate'] > 0 && (int)$m['offer_id'] !== $oid) continue; /* rows only: the dealer price in use stays (unless it is this very price) */
        $db->prepare('UPDATE acc_materials SET rate=?, offer_id=?, updated=CURRENT_TIMESTAMP WHERE id=?')->execute([$rate, $oid, $mid]);
      }
    }
    $db->prepare('INSERT OR REPLACE INTO settings(k,v) VALUES(?,?)')->execute([$flag, '1']);
    $db->exec('COMMIT');
  } catch (Throwable $e) { try { $db->exec('ROLLBACK'); } catch (Throwable $e2) { } throw $e; }
}
function acc_seed($db) {
  if ((int)$db->query('SELECT COUNT(*) FROM acc_materials')->fetchColumn() > 0) return; // only fills an empty list
  $ins = $db->prepare('INSERT OR IGNORE INTO acc_materials(grp,name,unit,gst,rate,sort) VALUES(?,?,?,?,0,?)');
  $n = 0;
  $db->exec('BEGIN');
  try {
    foreach (acc_seed_list() as $grp => $items) foreach ($items as [$name, $unit, $gst]) $ins->execute([$grp, $name, $unit, $gst, ++$n]);
    $db->exec('COMMIT');
  } catch (Throwable $e) { try { $db->exec('ROLLBACK'); } catch (Throwable $e2) { } throw $e; }
}
