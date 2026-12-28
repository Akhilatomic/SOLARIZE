<?php
// Plant details per customer (panels, inverters with serial numbers, structure, rooftop, application) + documents ZIP.

const PLANT_KEYS = [
  'capacity', 'panel_make', 'panel_type', 'panel_wattage', 'panel_count',
  'inverter_make', 'inverter_count', 'inverter_type', 'inverter_capacity',
  'structure_type', 'structure_material', 'panel_arrangement',
  'system_type', 'rooftop_type', 'rooftop_age', 'building_height', 'floors', 'rooftop_penetration', 'slab_thickness', 'slab_slope',
  'meter_make', 'meter_type', 'meter_serial', 'gst_invoice_no', 'application_no', 'application_date', 'commissioned_on', 'warranty_till',
  // asked for by the KSEB / MNRE papers (net metering agreement, joint inspection, DCR declaration, completion report)
  'panel_model', 'panel_efficiency', 'inverter_model', 'inverter_dc_voltage', 'meter_reading',
  'kseb_reg_no', 'spin', 'installed_on', 'inspected_on', 'meter_by', 'net_meter_by',
  'dcr_po_no', 'dcr_po_date', 'cell_maker', 'cell_invoice_no', 'dcr_no', 'dcr_date', // dcr_no / dcr_date = the MNRE DCR certificate (Service desk › Completed work sorts by it)
  'applied_kw', 'approved_kw', 'approved_on', 'etoken_id', 'netmeter_on',
  'ir_total', 'ir_earth', 'ir_between', 'earth_resistance', 'earth_max',
  // found missing when every KSEB / bank paper was checked against the profile (2026-11-14): the DCR declaration's sanction number and
  // the Electrical Inspectorate approval asked by Details of installation and Annexure 3 (only for plants that need one)
  'sanction_no', 'ei_approval_no', 'ei_approval_date',
  'meter2_make', 'meter2_serial', 'meter2_reading', // a hybrid system has two energy meters (owner, 2026-12-28)
];

// lead survey (site condition) and proposed system (plant) — stored as JSON on the lead, copied to the customer on conversion
const LEAD_SITE_KEYS = ['visit_date', 'surveyed_by', 'roof_type', 'roof_area', 'free_area', 'rooftop_age', 'building_height', 'floors', 'slab_thickness', 'slab_slope', 'orientation', 'shading', 'shade_objects',
  'phase', 'sanctioned_load', 'monthly_bill', 'monthly_units', 'meter_location', 'cable_distance', 'earthing', 'access', 'water', 'structure_suggest', 'site_remarks'];
const LEAD_PLANT_KEYS = ['system_type', 'capacity', 'panel_make', 'panel_type', 'panel_wattage', 'panel_count', 'inverter_make', 'inverter_type', 'inverter_capacity', 'inverter_count', 'structure_type', 'plant_remarks'];
function lead_json_clean($raw, array $keys) {
  $v = is_array($raw) ? $raw : (json_decode((string)$raw, true) ?: []);
  $o = []; foreach ($keys as $k) { $x = trim((string)($v[$k] ?? '')); if ($x !== '') $o[$k] = mb_substr($x, 0, $k === 'site_remarks' || $k === 'plant_remarks' ? 1000 : 120); }
  return $o ? json_encode($o, JSON_UNESCAPED_UNICODE) : '';
}
/* KSEB consumer number + transformer feasibility on a lead (owner 2026-12-13: "we need to confirm transformer capacity is available
   before proceeding"). tf_status '' = not checked yet, 'yes' = capacity available, 'no' = not available; tf_kw = the remaining capacity
   in kW as typed ('' = not entered, so 0 kW stays different from blank). A save without one of these keys (a page opened before this
   change) keeps the saved value. Returns [$v, $mark]: $mark = [tf_on, tf_by] to stamp when the check changed, null when it did not. */
const LEAD_TF = ['', 'yes', 'no'];
function lead_tf_save(array $v, array $in, $old) {
  foreach (['consumer_no', 'tf_status', 'tf_kw'] as $k) if (!array_key_exists($k, $in) && $old) $v[$k] = (string)($old[$k] ?? '');
  $v['consumer_no'] = mb_substr(preg_replace('/[\s\-\/.]+/', '', (string)($v['consumer_no'] ?? '')), 0, 30);
  $v['tf_status'] = in_array((string)($v['tf_status'] ?? ''), LEAD_TF, true) ? (string)$v['tf_status'] : '';
  $kw = str_replace([',', ' '], '', (string)($v['tf_kw'] ?? ''));
  $v['tf_kw'] = is_numeric($kw) && (float)$kw >= 0 ? rtrim(rtrim(number_format(min((float)$kw, 99999), 2, '.', ''), '0'), '.') : '';
  $was = [(string)($old['tf_status'] ?? ''), (string)($old['tf_kw'] ?? '')];
  if ([$v['tf_status'], $v['tf_kw']] === $was) return [$v, null];
  return [$v, $v['tf_status'] === '' && $v['tf_kw'] === '' ? ['', ''] : [date('Y-m-d H:i'), (string)($_SESSION['name'] ?? '')]];
}
// on conversion: site condition + proposed plant become the customer's plant details & KSEB fields
function lead_to_customer_plant($lead, $cid) {
  $s = json_decode((string)($lead['site'] ?? ''), true) ?: []; $pl = json_decode((string)($lead['plant'] ?? ''), true) ?: [];
  if (!$s && !$pl) return;
  $map = ['RCC flat' => 'RCC flat', 'RCC sloped' => 'Other', 'Sheet / tin' => 'Sheet / tin', 'Tile' => 'Tile'];
  $cu = [];
  if (!empty($s['roof_type'])) $cu['roof_type'] = $map[$s['roof_type']] ?? 'Other';
  if (!empty($s['sanctioned_load'])) $cu['sanctioned_load'] = (float)$s['sanctioned_load'];
  if (!empty($s['phase'])) $cu['phase'] = $s['phase'];
  foreach ($cu as $k => $v) q("UPDATE customers SET $k=? WHERE id=? AND (COALESCE($k,'')='' OR $k=0)", [$v, $cid]);
  [$d] = plant_get($cid);
  $from = ['system_type' => $pl['system_type'] ?? '', 'capacity' => $pl['capacity'] ?? '', 'panel_make' => $pl['panel_make'] ?? '', 'panel_type' => $pl['panel_type'] ?? '', 'panel_wattage' => $pl['panel_wattage'] ?? '', 'panel_count' => $pl['panel_count'] ?? '',
    'inverter_make' => $pl['inverter_make'] ?? '', 'inverter_type' => $pl['inverter_type'] ?? '', 'inverter_capacity' => $pl['inverter_capacity'] ?? '', 'inverter_count' => $pl['inverter_count'] ?? '', 'structure_type' => $pl['structure_type'] ?? ($s['structure_suggest'] ?? ''),
    'rooftop_type' => $s['roof_type'] ?? '', 'rooftop_age' => $s['rooftop_age'] ?? '', 'building_height' => $s['building_height'] ?? '', 'floors' => $s['floors'] ?? '', 'slab_thickness' => $s['slab_thickness'] ?? '', 'slab_slope' => $s['slab_slope'] ?? ''];
  foreach ($from as $k => $v) if ($v !== '' && empty($d[$k])) $d[$k] = mb_substr((string)$v, 0, 120);
  $d['panels'] = $d['panels'] ?? []; $d['inverters'] = $d['inverters'] ?? [];
  q('INSERT INTO plant(customer_id,data,updated,updated_by) VALUES(?,?,CURRENT_TIMESTAMP,?) ON CONFLICT(customer_id) DO UPDATE SET data=excluded.data, updated=excluded.updated, updated_by=excluded.updated_by', [$cid, json_encode($d, JSON_UNESCAPED_UNICODE), $_SESSION['name'] ?? '']);
}
function plant_get($cid) { $r = row('SELECT data, updated, updated_by FROM plant WHERE customer_id=?', [$cid]); $d = $r ? (json_decode($r['data'], true) ?: []) : [];
  $kw = cap_get($cid); if ($kw > 0) $d['capacity'] = cap_txt($kw); /* the one capacity held for the customer (api/capacity.php) */
  return [$d, $r]; }

/* A panel, inverter or meter serial belongs to one customer (owner, 2026-12-23, after one inverter serial was found saved for two
   customers). Serials are compared without case, spaces or dashes. Only serials new to this customer's plant are checked, so a
   duplicate saved before this check does not block other edits of either plant; it is fixed by correcting the wrong serial.
   Callers: plant/save (refused), import (the customer is skipped), kseb_fill (the meter no. is not copied to the profile).
   The service desk's serial swap has its own check (svc_serial_owner, api/service_more.php). */
function plant_sn($s) { return strtolower(preg_replace('/[\s\-]+/u', '', (string)$s)); }
/* the serials of a plant: [normalised => [as typed, 'Panel 3' / 'Inverter 1' / 'Meter']] */
function plant_serials(array $d): array {
  $out = [];
  foreach (['panels' => 'Panel', 'inverters' => 'Inverter'] as $k => $l) foreach (array_values((array)($d[$k] ?? [])) as $i => $x) {
    $n = plant_sn(is_array($x) ? ($x['serial'] ?? '') : ''); if ($n !== '' && !isset($out[$n])) $out[$n] = [trim((string)$x['serial']), $l . ' ' . ($i + 1)]; }
  $two = plant_sn($d['meter2_serial'] ?? '') !== '';
  foreach (['meter_serial' => $two ? 'Meter 1' : 'Meter', 'meter2_serial' => 'Meter 2'] as $k => $l) {
    $n = plant_sn($d[$k] ?? ''); if ($n !== '' && !isset($out[$n])) $out[$n] = [trim((string)$d[$k]), $l]; }
  return $out;
}
/* the first serial of $new that is not in $old and is in another customer's plant: [serial, customer id, where] or null */
function plant_serial_clash(int $cid, array $new, array $old) {
  $fresh = array_diff_key(plant_serials($new), plant_serials($old)); if (!$fresh) return null;
  foreach (rows('SELECT customer_id, data FROM plant WHERE customer_id<>? ORDER BY customer_id', [$cid]) as $r) {
    $have = plant_serials(json_decode((string)$r['data'], true) ?: []);
    foreach ($fresh as $n => $f) if (isset($have[$n])) return [$f[0], (int)$r['customer_id'], $have[$n][1]];
  }
  return null;
}
/* "Serial number X is already saved for NAME (Inverter 1)"; a customer the user may not see is not named */
function plant_serial_msg(array $c) {
  $o = row('SELECT c.name FROM customers c WHERE c.id=? AND ' . cust_scope('c'), [$c[1]]);
  return 'Serial number ' . $c[0] . ' is already saved for ' . ($o ? $o['name'] . ' (' . $c[2] . ')' : 'another customer') . '. Check the serial number.';
}

/* Plant details editor: the warning under a serial as it is typed (owner, 2026-12-23: "also show duplicate warning as the serial
   number types"). For each serial given, the other customers' plants that already hold it (panels, inverters or meter):
   [plant_sn => [['customer_id' => id|null, 'name' => ..., 'what' => 'Inverter 1']]], up to 3 each. A customer the user may not see
   (a business associate's view) is "another customer". Repeats inside the form itself are found on the page (SVC.serialMarks). */
function plant_serial_owners(int $cid, array $serials): array {
  $want = []; foreach (array_slice($serials, 0, 500) as $s) { $n = plant_sn(mb_substr((string)$s, 0, 80)); if ($n !== '') $want[$n] = true; }
  if (!$want) return [];
  $see = is_ba() ? array_flip(array_map('intval', array_column(rows('SELECT id FROM customers c WHERE ' . cust_scope('c')), 'id'))) : null;
  $out = [];
  foreach (rows('SELECT p.customer_id, p.data, c.name FROM plant p JOIN customers c ON c.id=p.customer_id WHERE p.customer_id<>? ORDER BY c.name COLLATE NOCASE, p.customer_id', [$cid]) as $r) {
    foreach (plant_serials(json_decode((string)$r['data'], true) ?: []) as $n => [$typed, $what]) {
      if (!isset($want[$n]) || count($out[$n] ?? []) >= 3) continue;
      $ok = $see === null || isset($see[(int)$r['customer_id']]);
      $out[$n][] = ['customer_id' => $ok ? (int)$r['customer_id'] : null, 'name' => $ok ? (string)$r['name'] : 'another customer', 'what' => $ok ? $what : ''];
    }
  }
  return $out;
}

/* Service desk › Duplicate serials (owner, 2026-12-23: "introduce to find duplicate serial number … for inverter and panels").
   Every inverter and panel serial saved more than once: in two or more customers' plants (where 'customers'), or twice in one plant
   (where 'plant'; saved before plant/save refused that). Serials compare as plant_sn (case, spaces and dashes ignored).
   A copy in a customer the user may not see (a business associate's view) shows as "Another customer", with no details; a group with
   no copy the user may see is left out. Returns ['groups' => [...], 'checked' => [plants, inverters, panels]]. */
function plant_serial_dups(): array {
  $all = []; $n = ['plants' => 0, 'inverters' => 0, 'panels' => 0];
  foreach (rows('SELECT p.customer_id, p.data, p.updated, p.updated_by, c.name, c.phone, c.district FROM plant p JOIN customers c ON c.id=p.customer_id ORDER BY c.name COLLATE NOCASE, p.customer_id') as $r) {
    $d = json_decode((string)$r['data'], true) ?: []; $any = false;
    foreach (['inverters' => 'Inverter', 'panels' => 'Panel'] as $k => $l) foreach (array_values((array)($d[$k] ?? [])) as $i => $x) {
      $s = trim((string)(is_array($x) ? ($x['serial'] ?? '') : '')); $sn = plant_sn($s); if ($sn === '') continue;
      $n[$k]++; $any = true;
      $what = $k === 'inverters' ? trim(($x['make'] ?? '') . ((float)($x['capacity'] ?? 0) > 0 ? ' · ' . (float)$x['capacity'] . ' kW' : ''), ' ·')
        : trim(($x['make'] ?? '') . ((float)($x['wattage'] ?? 0) > 0 ? ' · ' . (float)$x['wattage'] . ' Wp' : ''), ' ·');
      $all[$sn][] = ['customer_id' => (int)$r['customer_id'], 'name' => (string)$r['name'], 'phone' => (string)($r['phone'] ?? ''), 'district' => (string)($r['district'] ?? ''),
        'item' => $l, 'no' => $i + 1, 'of' => count((array)$d[$k]), 'serial' => $s, 'detail' => $what, 'updated' => (string)($r['updated'] ?? ''), 'updated_by' => (string)($r['updated_by'] ?? '')];
    }
    if ($any) $n['plants']++;
  }
  $see = is_ba() ? array_flip(array_map('intval', array_column(rows('SELECT id FROM customers c WHERE ' . cust_scope('c')), 'id'))) : null;
  $groups = [];
  foreach ($all as $copies) {
    if (count($copies) < 2) continue;
    if ($see !== null && !array_filter($copies, fn($c) => isset($see[$c['customer_id']]))) continue;
    $items = array_unique(array_column($copies, 'item')); $cids = array_unique(array_column($copies, 'customer_id'));
    if ($see !== null) $copies = array_map(fn($c) => isset($see[$c['customer_id']]) ? $c : ['customer_id' => null, 'name' => 'Another customer', 'phone' => '', 'district' => '', 'item' => $c['item'], 'no' => $c['no'], 'of' => $c['of'], 'serial' => $c['serial'], 'detail' => '', 'updated' => '', 'updated_by' => ''], $copies);
    $groups[] = ['serial' => $copies[0]['serial'], 'kind' => count($items) > 1 ? 'Inverter and panel' : $items[0], 'where' => count($cids) > 1 ? 'customers' : 'plant', 'customers' => count($cids), 'copies' => $copies];
  }
  /* most urgent first: across customers, inverters before panels, then by serial */
  usort($groups, fn($a, $b) => [$a['where'] !== 'customers', $a['kind'] === 'Panel', strtolower($a['serial'])] <=> [$b['where'] !== 'customers', $b['kind'] === 'Panel', strtolower($b['serial'])]);
  return ['groups' => $groups, 'checked' => $n];
}

/* merge a few keys into the stored plant JSON (panels / inverters untouched); returns the new plant data */
function plant_patch(int $cid, array $kv): array {
  [$d, $r0] = plant_get($cid);
  if (!$r0 && ($pj = row('SELECT kw, panel, inverter FROM projects WHERE customer_id=? ORDER BY id DESC LIMIT 1', [$cid])))
    foreach (['capacity' => 'kw', 'panel_make' => 'panel', 'inverter_make' => 'inverter'] as $k => $col) if (empty($d[$k]) && (string)($pj[$col] ?? '') !== '') $d[$k] = mb_substr(trim((string)$pj[$col]), 0, 120);
  foreach (PLANT_KEYS as $k) if (array_key_exists($k, $kv)) $d[$k] = mb_substr(trim((string)$kv[$k]), 0, 120);
  $d['panels'] = $d['panels'] ?? []; $d['inverters'] = $d['inverters'] ?? [];
  q('INSERT INTO plant(customer_id,data,updated,updated_by) VALUES(?,?,CURRENT_TIMESTAMP,?) ON CONFLICT(customer_id) DO UPDATE SET data=excluded.data, updated=excluded.updated, updated_by=excluded.updated_by', [$cid, json_encode($d, JSON_UNESCAPED_UNICODE), $_SESSION['name'] ?? '']);
  cap_from_plant($cid, $kv);
  return $d;
}

function handle_plant($a) {
  $in = body();
  switch ($a) {
    case 'get':
      need('customers');
      $cid = (int)($_GET['customer_id'] ?? 0); if (!row('SELECT 1 FROM customers WHERE id=?', [$cid])) fail('Customer not found', 404);
      [$d, $r] = plant_get($cid);
      $p = row('SELECT * FROM projects WHERE customer_id=? ORDER BY id DESC LIMIT 1', [$cid]);
      if (!$r && $p) foreach (['capacity' => 'kw', 'panel_make' => 'panel', 'inverter_make' => 'inverter'] as $k => $col) if (empty($d[$k])) $d[$k] = $p[$col] ?? ''; // first time: start from the project
      $pay = null;
      if ($p && can('finance')) { $paid = (float)row('SELECT COALESCE(SUM(amount),0) s FROM payments WHERE project_id=?', [$p['id']])['s']; $n = (int)row('SELECT COUNT(*) c FROM payments WHERE project_id=?', [$p['id']])['c'];
        $cost = (float)($p['cost'] ?? 0); $pay = ['cost' => $cost, 'paid' => $paid, 'count' => $n, 'pending' => max(0, $cost - $paid), 'status' => $cost <= 0 ? 'Not set' : ($paid >= $cost ? 'Fully paid' : ($paid > 0 ? 'Partly paid' : 'Unpaid'))]; }
      out(['data' => $d, 'updated' => $r['updated'] ?? null, 'updated_by' => $r['updated_by'] ?? '', 'project' => $p ? ['id' => (int)$p['id'], 'title' => $p['title'], 'stage' => $p['stage'], 'kw' => $p['kw']] : null, 'payment' => $pay]);

    case 'save':
      need('customers', true);
      $cid = (int)($in['customer_id'] ?? 0); if (!row('SELECT 1 FROM customers WHERE id=?', [$cid])) fail('Customer not found', 404);
      $v = (array)($in['data'] ?? []); [$d] = plant_get($cid); $was = $d;
      foreach (PLANT_KEYS as $k) if (array_key_exists($k, $v)) $d[$k] = mb_substr(trim((string)$v[$k]), 0, 120);
      $clean = fn($list, $keys) => array_values(array_map(fn($x) => array_combine($keys, array_map(fn($k) => mb_substr(trim((string)($x[$k] ?? '')), 0, 80), $keys)), array_slice((array)$list, 0, 400)));
      if (array_key_exists('panels', $v)) $d['panels'] = $clean($v['panels'], ['make', 'wattage', 'serial']);
      if (array_key_exists('inverters', $v)) $d['inverters'] = $clean($v['inverters'], ['make', 'type', 'capacity', 'serial']);
      $d['panels'] = $d['panels'] ?? []; $d['inverters'] = $d['inverters'] ?? [];
      $serials = array_filter(array_merge(array_column($d['panels'], 'serial'), array_column($d['inverters'], 'serial')));
      $dup = array_keys(array_filter(array_count_values($serials), fn($c) => $c > 1));
      if ($dup) fail('Duplicate serial number: ' . implode(', ', array_slice($dup, 0, 3)));
      $m2 = plant_sn($d['meter2_serial'] ?? '');
      if ($m2 !== '' && $m2 === plant_sn($d['meter_serial'] ?? '')) fail('Both energy meters have the same serial number: ' . $d['meter2_serial']);
      if ($cl = plant_serial_clash($cid, $d, $was)) fail(plant_serial_msg($cl)); /* in another customer's plant */
      q('INSERT INTO plant(customer_id,data,updated,updated_by) VALUES(?,?,CURRENT_TIMESTAMP,?) ON CONFLICT(customer_id) DO UPDATE SET data=excluded.data, updated=excluded.updated, updated_by=excluded.updated_by', [$cid, json_encode($d, JSON_UNESCAPED_UNICODE), $_SESSION['name'] ?? '']);
      cap_from_plant($cid, $v);
      audit('plant', 'customers', $cid, count($d['panels']) . ' panels, ' . count($d['inverters']) . ' inverters');
      out(['ok' => true]);

    case 'check_serials': // the Plant details editor, as serials are typed: who else has them (POST: a pasted list can be long; changes nothing)
      need('customers');
      $cid = (int)($in['customer_id'] ?? 0); if (!row('SELECT 1 FROM customers WHERE id=?', [$cid])) fail('Customer not found', 404);
      out(['owners' => (object)plant_serial_owners($cid, array_values((array)($in['serials'] ?? [])))]);

    case 'dups': // every inverter / panel serial saved more than once (Service desk › Duplicate serials)
      need('customers');
      out(plant_serial_dups());

    case 'serial': // find which customer has a panel / inverter serial number
      need('customers');
      $s = trim((string)($_GET['q'] ?? '')); if (mb_strlen($s) < 3) out([]);
      $hits = [];
      foreach (rows("SELECT p.customer_id, p.data, c.name FROM plant p JOIN customers c ON c.id=p.customer_id WHERE p.data LIKE ? AND " . cust_scope('c'), ['%' . $s . '%']) as $r) {
        $d = json_decode($r['data'], true) ?: [];
        foreach (['panels' => 'Panel', 'inverters' => 'Inverter'] as $k => $lbl) foreach ($d[$k] ?? [] as $i => $x) if (stripos($x['serial'] ?? '', $s) !== false) $hits[] = ['customer_id' => (int)$r['customer_id'], 'name' => $r['name'], 'what' => "$lbl " . ($i + 1), 'serial' => $x['serial']];
      }
      out(array_slice($hits, 0, 20));
  }
  fail('Unknown action', 404);
}

// ---- documents: download all as one ZIP (stored, no compression needed for PDF/JPG; works without the zip extension) ----
function docs_zip($cid) {
  need('files');
  $c = row('SELECT name FROM customers WHERE id=?', [$cid]); if (!$c) fail('Customer not found', 404);
  /* set=kseb (project › KSEB documents): only the KSEB / bank papers made in the CRM for this customer and the files
     uploaded against the KSEB checklist of that project */
  $kseb = ($_GET['set'] ?? '') === 'kseb'; $pid = (int)($_GET['project_id'] ?? 0);
  $fs = $kseb ? rows("SELECT * FROM files WHERE (customer_id=? AND (gen LIKE 'kseb:%' OR gen LIKE 'bank:%')) OR (project_id=? AND ? > 0 AND kind='kseb' AND project_id IN (SELECT id FROM projects WHERE customer_id=?)) ORDER BY id", [$cid, $pid, $pid, $cid])
    : rows('SELECT * FROM files WHERE customer_id=? AND ' . DOCS_NO_PAPERS . ' ORDER BY id', [$cid]);
  if ($kseb && !can('loans')) $fs = array_values(array_filter($fs, fn($f) => strpos((string)($f['gen'] ?? ''), 'bank:') !== 0));
  if (!$fs) fail('No documents', 404);
  [$out, $n] = zip_files($fs);
  audit('download_all', 'customers', $cid, $n . ' document(s)');
  zip_send($out, preg_replace('/[^\w\- ]+/', '', $c['name']) . ($kseb ? ' - KSEB documents.zip' : ' - documents.zip'));
}
function zip_send($out, $fn) {
  header_remove('Content-Type'); header('Content-Type: application/zip'); header('Content-Length: ' . strlen($out));
  header('Content-Disposition: attachment; filename="' . $fn . '"'); echo $out; exit;
}
/* rows of the files table -> [the ZIP, how many files are in it]; a file missing on the disk is left out */
function zip_files($fs) {
  $dir = dirname(__DIR__) . '/data/uploads'; $used = []; $entries = []; $out = ''; $off = 0;
  foreach ($fs as $f) {
    $p = "$dir/" . basename($f['path']); if (!is_file($p)) continue;
    $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
    /* a paper made in the CRM keeps its own file name ("Cover Page - <customer>"); an upload is named after its checklist item */
    $base = preg_replace('/[^\w\- .()]+/u', '_', trim(((string)($f['gen'] ?? '') !== '' ? pathinfo($f['name'], PATHINFO_FILENAME) : ($f['item'] ?: pathinfo($f['name'], PATHINFO_FILENAME))))) ?: 'document';
    $n = "$base.$ext"; $k = 2; while (isset($used[strtolower($n)])) $n = "$base ($k++).$ext"; $used[strtolower($n)] = 1;
    $data = file_get_contents($p); $crc = crc32($data); $len = strlen($data);
    $t = strtotime($f['created'] ?: 'now'); $dt = ((date('Y', $t) - 1980) << 25) | (date('n', $t) << 21) | (date('j', $t) << 16) | (date('G', $t) << 11) | ((int)date('i', $t) << 5) | ((int)date('s', $t) >> 1);
    $hdr = pack('VvvvVVVVvv', 0x04034b50, 20, 0x0800, 0, $dt, $crc, $len, $len, strlen($n), 0) . $n;
    $entries[] = [$n, $crc, $len, $dt, $off];
    $out .= $hdr . $data; $off += strlen($hdr) + $len;
  }
  $cd = '';
  foreach ($entries as [$n, $crc, $len, $dt, $o]) $cd .= pack('VvvvvVVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, 0, $dt, $crc, $len, $len, strlen($n), 0, 0, 0, 0, 0, $o) . $n;
  $out .= $cd . pack('VvvvvVVv', 0x06054b50, 0, 0, count($entries), count($entries), strlen($cd), $off, 0);
  return [$out, count($entries)];
}
