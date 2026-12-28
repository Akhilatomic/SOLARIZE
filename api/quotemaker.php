<?php
// Quotation maker: catalogue, settings and boot data. api.php?m=qm&a=<action>
require_once __DIR__ . '/qm_seed.php';
/* array_is_list is PHP 8.1+; the live server's version is not known */
if (!function_exists('array_is_list')) { function array_is_list(array $a): bool { return $a === [] || array_keys($a) === range(0, count($a) - 1); } }

// Merge saved settings over the defaults: objects merge key by key, lists are replaced as a whole.
function qm_merge($def, $saved) {
  if (!is_array($def) || !is_array($saved)) return $saved === null ? $def : $saved;
  if (array_is_list($def)) return array_is_list($saved) ? $saved : $def;
  $o = $def;
  foreach ($saved as $k => $v) $o[$k] = array_key_exists($k, $def) ? qm_merge($def[$k], $v) : $v;
  return $o;
}
function qm_settings(): array {
  $r = row("SELECT v FROM settings WHERE k='qm_settings'");
  $saved = $r ? json_decode($r['v'], true) : null;
  $s = qm_merge(QM_DEFAULTS, is_array($saved) ? $saved : []);
  /* Nov 2026: 18% GST added to the registration fee — settings saved with the old default label get the new one */
  if (($s['kseb']['reg_label'] ?? '') === 'Registration fee (₹1,000 per kW, 80% refundable)') $s['kseb']['reg_label'] = QM_DEFAULTS['kseb']['reg_label'];
  return $s;
}
// Force a posted value into the shape of its default (unknown keys dropped, numbers stay numbers, lists keep their item shape).
function qm_coerce($v, $def, $depth = 0) {
  if ($depth > 6) return $def;
  if (is_array($def)) {
    if (!is_array($v)) return $def;
    if (array_is_list($def)) {
      if (!array_is_list($v)) return $def;
      $tpl = $def[0] ?? '';
      return array_values(array_map(fn($x) => qm_coerce($x, $tpl, $depth + 1), array_slice($v, 0, 40)));
    }
    $o = [];
    foreach ($def as $k => $d) $o[$k] = qm_coerce($v[$k] ?? $d, $d, $depth + 1);
    return $o;
  }
  if (is_int($def)) { if (!is_numeric($v)) return $def; $f = (float)$v; return floor($f) == $f ? (int)$f : $f; }
  if (is_float($def)) return is_numeric($v) ? (float)$v : $def;
  return is_scalar($v) ? mb_substr(trim((string)$v), 0, 2000) : $def;
}
/* Seal and signature are the admin's alone (owner's rule, 21 Nov 2026: "add option is only for admin, other users not available"):
   only an admin is sent the picture refs, can load the pictures and can save a quotation / tax bill with them; for anyone else they are empty. */
function qm_signoff_mine($s = null): array {
  $none = ['sign' => '', 'seal' => ''];
  if (!is_admin()) return $none;
  $so = (array)((is_array($s) ? $s : qm_settings())['signoff'] ?? []);
  return ['sign' => (string)($so['sign'] ?? ''), 'seal' => (string)($so['seal'] ?? '')];
}
/* the customer's amount before subsidy: the package price + the Additional structure cost (owner, 2026-12-09, "added on top"), which counts only
   while the structure is included and has an item; whole rupees, 0 to 10,00,000. The same rule as QM.addstrCost (assets/app20.js). */
function qm_gross(array $doc): float {
  $price = is_numeric($doc['price'] ?? null) ? (float)$doc['price'] : 0.0;
  $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
  if (empty($doc['addstr_inc']) || !is_array($items['addstr'] ?? null) || !$items['addstr'] || !is_numeric($doc['addstr_cost'] ?? null)) return $price;
  return $price + min(1000000, max(0, round((float)$doc['addstr_cost'])));
}
function qm_next_n(): int { $r = row("SELECT v FROM settings WHERE k='qm_next'"); $n = $r ? (int)json_decode($r['v'], true) : 144; return $n < 1 ? 144 : $n; }
function qm_number($n = null): string {
  if ($n === null) { $r = row("SELECT v FROM settings WHERE k='qm_next'"); $n = $r ? (int)json_decode($r['v'], true) : 144; if ($n < 1) $n = 144; }
  return str_replace(['{YYYY}', '{NNNN}'], [date('Y'), str_pad((string)$n, 4, '0', STR_PAD_LEFT)], qm_settings()['number_format']);
}
function qm_cat_keys(): array { return array_column(QM_CATS, 0); }
// An image reference: built-in picture, an uploaded name, or (logos only) plain text written as "text:Name".
function qm_img_ok($s, $allowText = false): bool {
  if (!is_string($s) || $s === '') return false;
  if ($allowText && preg_match('/^text:.{1,60}$/us', $s)) return true;
  return (bool)preg_match('#^(assets/quote/[A-Za-z0-9._-]{1,80}\.(png|jpe?g|webp)|qm-[0-9a-f]{24}\.(png|jpe?g|webp))$#', $s);
}
function qm_product_out(array $p, bool $finance): array {
  $p['id'] = (int)$p['id'];
  foreach (['qty', 'wp', 'kw', 'rate'] as $c) $p[$c] = (float)$p[$c];
  foreach (['needs_opt', 'kw_line', 'is_default', 'hidden', 'sort'] as $c) $p[$c] = (int)$p[$c];
  $p['warranty'] = json_decode((string)$p['warranty'], true) ?: [];
  $p['brands'] = json_decode((string)$p['brands'], true) ?: [];
  unset($p['created'], $p['updated']);
  if (!$finance) unset($p['rate']);
  return $p;
}
function qm_clean_warranty($v): array {
  $o = [];
  foreach (is_array($v) ? array_slice($v, 0, 8) : [] as $w) {
    if (!is_array($w)) continue;
    $y = mb_substr(trim((string)($w['years'] ?? '')), 0, 12); $l = mb_substr(trim((string)($w['label'] ?? '')), 0, 80);
    if ($y !== '' || $l !== '') $o[] = ['years' => $y, 'label' => $l];
  }
  return $o;
}
function qm_clean_brands($v): array {
  $o = [];
  foreach (is_array($v) ? array_slice($v, 0, 8) : [] as $b) {
    if (!is_array($b)) continue;
    $logos = [];
    foreach (is_array($b['logos'] ?? null) ? array_slice($b['logos'], 0, 10) : [] as $l) if (qm_img_ok($l, true)) $logos[] = $l;
    $label = mb_substr(trim((string)($b['label'] ?? '')), 0, 30);
    if ($logos) $o[] = ['label' => $label, 'logos' => $logos];
  }
  return $o;
}

function handle_qm($a) {
  $in = body();
  switch ($a) {
    case 'boot': {
      need('quotes');
      qm_add_new(db()); /* products added after the first seed, once per database */
      qm_fix(db()); /* changes to products already in the catalogue (qm_seed.php), once per database */
      $fin = can('finance');
      $products =array_map(fn($p) => qm_product_out($p, $fin), rows('SELECT * FROM qm_products ORDER BY sort, id'));
      $templates = array_map(function ($t) { $t['id'] = (int)$t['id']; $t['data'] = json_decode((string)$t['data'], true) ?: new stdClass(); $t['created_by'] = $t['created_by'] === null ? null : (int)$t['created_by']; $t['created_name'] = (string)($t['created_name'] ?? ''); return $t; },
        rows('SELECT t.id,t.name,t.data,t.created_by,u.name AS created_name,t.updated FROM qm_templates t LEFT JOIN users u ON u.id=t.created_by ORDER BY t.id'));
      $st = qm_settings(); $st['signoff'] = qm_signoff_mine($st);
      out(['cats' => QM_CATS, 'products' => $products, 'templates' => $templates, 'settings' => $st, 'admin' => is_admin() ? 1 : 0, 'finance' => $fin ? 1 : 0, 'next_number' => qm_number(), 'next_n' => qm_next_n(), 'share_tpl' => qs_tpl()]);
    }
    case 'product_save': {
      if (!is_admin()) fail('Only an admin can change the product list', 403);
      $id = (int)($in['id'] ?? 0);
      $cur = $id ? row('SELECT * FROM qm_products WHERE id=?', [$id]) : null;
      if ($id && !$cur) fail('Product not found', 404);
      $get = fn($k, $def) => array_key_exists($k, $in) ? $in[$k] : ($cur[$k] ?? $def);
      $cat = (string)$get('cat', '');
      if (!in_array($cat, qm_cat_keys(), true)) fail('Choose a category');
      $name = mb_substr(trim((string)$get('name', '')), 0, 120);
      if ($name === '') fail('Enter a name');
      $txt = fn($k, $max) => mb_substr(trim((string)$get($k, '')), 0, $max);
      $num = fn($k, $def) => max(0, (float)$get($k, $def));
      $warranty = array_key_exists('warranty', $in) ? qm_clean_warranty($in['warranty']) : (json_decode((string)($cur['warranty'] ?? '[]'), true) ?: []);
      $brands = array_key_exists('brands', $in) ? qm_clean_brands($in['brands']) : (json_decode((string)($cur['brands'] ?? '[]'), true) ?: []);
      $pic = (string)$get('picture', ''); $page = (string)$get('page', '');
      if ($pic !== '' && !qm_img_ok($pic)) fail('That picture is not valid');
      if ($page !== '' && !qm_img_ok($page)) fail('That page image is not valid');
      $vals = [$txt('label', 80), $cat, $name, $txt('line', 300), $txt('details', 2000), $txt('title', 80), $txt('unit', 30) ?: 'no', $num('qty', 1), $txt('qty_note', 80), $num('wp', 0), $num('kw', 0), (int)(!empty($get('needs_opt', 0))),
        json_encode($warranty, JSON_UNESCAPED_UNICODE), json_encode($brands, JSON_UNESCAPED_UNICODE), $pic, $page, $num('rate', 0), (int)(!empty($get('is_default', 0))), (int)(!empty($get('hidden', 0))), (int)(!empty($get('kw_line', 0)))];
      $db = db(); $db->beginTransaction();
      try {
        if ($cur) {
          q("UPDATE qm_products SET label=?,cat=?,name=?,line=?,details=?,title=?,unit=?,qty=?,qty_note=?,wp=?,kw=?,needs_opt=?,warranty=?,brands=?,picture=?,page=?,rate=?,is_default=?,hidden=?,kw_line=?,updated=CURRENT_TIMESTAMP WHERE id=?", array_merge($vals, [$id]));
        } else {
          $sort = (int)row('SELECT COALESCE(MAX(sort),0)+10 s FROM qm_products')['s'];
          q('INSERT INTO qm_products(label,cat,name,line,details,title,unit,qty,qty_note,wp,kw,needs_opt,warranty,brands,picture,page,rate,is_default,hidden,kw_line,sort) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)', array_merge($vals, [$sort]));
          $id = (int)$db->lastInsertId();
        }
        if ($vals[17]) q('UPDATE qm_products SET is_default=0 WHERE cat=? AND id<>?', [$cat, $id]);
        $db->commit();
      } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
      audit('qm_product_save', 'qm_products', $id, $name);
      out(['id' => $id]);
    }
    case 'upload': {
      if (!is_admin()) fail('Only an admin can upload pictures', 403);
      $ext = sec_upload($_FILES['file'] ?? null, ['image'], 5);
      $ref = 'qm-' . bin2hex(random_bytes(12)) . '.' . $ext;
      if (!move_uploaded_file($_FILES['file']['tmp_name'], up_dir() . '/' . $ref)) fail('Could not save the picture', 500);
      audit('qm_upload', 'qm_products', null, $ref);
      out(['ref' => $ref]);
    }
    case 'img': {
      $f = basename((string)($_GET['f'] ?? ''));
      if (!preg_match('/^qm-[0-9a-f]{24}\.(png|jpg|webp)$/', $f) || !is_file(up_dir() . '/' . $f)) fail('Not found', 404);
      if (!is_admin() && in_array($f, array_values((array)(qm_settings()['signoff'] ?? [])), true)) fail('Not found', 404); /* the seal and signature: admin only */
      serve_file(up_dir() . '/' . $f, $f, ['cache' => 'private, max-age=604800']);
    }
    case 'settings_save': {
      if (!is_admin()) fail('Only an admin can change the quotation settings', 403);
      if (!is_array($in['settings'] ?? null)) fail('Nothing to save');
      $clean = qm_coerce(qm_merge(QM_DEFAULTS, $in['settings']), QM_DEFAULTS);
      if ($clean['valid_days'] < 1) $clean['valid_days'] = QM_DEFAULTS['valid_days'];
      if (strpos($clean['number_format'], '{NNNN}') === false) $clean['number_format'] = QM_DEFAULTS['number_format'];
      /* seal and signature: only pictures uploaded here (data/uploads, served to signed-in staff), never a public file — the repository is public */
      foreach (['sign', 'seal'] as $k) if (!preg_match('/^qm-[0-9a-f]{24}\.(png|jpg|webp)$/', $clean['signoff'][$k])) $clean['signoff'][$k] = '';
      kv_set('qm_settings', $clean);
      if (array_key_exists('next_number', $in)) {
        $nn = $in['next_number'];
        if (!is_numeric($nn) || (int)$nn < 1 || (int)$nn > 99999999) fail('The next quotation number must be a whole number, 1 or more');
        kv_set('qm_next', (int)$nn);
      }
      audit('qm_settings', 'settings');
      out(['ok' => true]);
    }
    case 'tpl_save': {
      need('quotes', true);
      $id = (int)($in['id'] ?? 0);
      $name = mb_substr(trim((string)($in['name'] ?? '')), 0, 120);
      if ($name === '') fail('Enter a name for the template');
      if (!is_array($in['data'] ?? null)) fail('Nothing to save');
      $json = json_encode($in['data'], JSON_UNESCAPED_UNICODE);
      if ($json === false || strlen($json) > 200000) fail('That template is too large');
      if ($id) {
        $cur = row('SELECT * FROM qm_templates WHERE id=?', [$id]);
        if (!$cur) fail('Template not found', 404);
        if (!is_admin() && (int)$cur['created_by'] !== uid()) fail('Only the person who made this template or an admin can change it', 403);
        q('UPDATE qm_templates SET name=?,data=?,updated=CURRENT_TIMESTAMP WHERE id=?', [$name, $json, $id]);
      } else {
        q('INSERT INTO qm_templates(name,data,created_by) VALUES(?,?,?)', [$name, $json, uid()]);
        $id = (int)db()->lastInsertId();
      }
      audit('qm_template_save', 'qm_templates', $id, $name);
      out(['id' => $id]);
    }
    case 'tpl_delete': {
      need('quotes', true);
      $id = (int)($in['id'] ?? 0);
      $cur = row('SELECT * FROM qm_templates WHERE id=?', [$id]);
      if (!$cur) fail('Template not found', 404);
      if (!is_admin() && (int)$cur['created_by'] !== uid()) fail('Only the person who made this template or an admin can delete it', 403);
      trash_put('Quotation template', (string)$cur['name'], [['qm_templates', 'id=?', [$id]]]);
      q('DELETE FROM qm_templates WHERE id=?', [$id]);
      audit('qm_template_delete', 'qm_templates', $id, (string)$cur['name']);
      out(['ok' => true]);
    }
    case 'sign_req': case 'sign_cancel': case 'sign_info': case 'sign': case 'signed': case 'share_log': case 'share_tpl_save': qs_handle($a, $in); /* signed quotations: api/quote_sign.php */
    case 'status': { /* Quotations list: change the status without opening the quotation */
      need('quotes', true);
      $id = (int)($in['id'] ?? 0); $status = (string)($in['status'] ?? '');
      if (!in_array($status, ['Draft', 'Sent', 'Accepted', 'Rejected'], true)) fail('Unknown status');
      $cur = row('SELECT number, status FROM quotes WHERE id=?', [$id]);
      if (!$cur) fail('Quotation not found', 404); $was = (string)$cur['status'];
      q('UPDATE quotes SET status=?, updated=CURRENT_TIMESTAMP WHERE id=?', [$status, $id]);
      audit('quote_status', 'quotes', $id, $cur['number'] . ' → ' . $status);
      out(['ok' => true, 'status' => $status, 'follow' => $status === 'Sent' && $was !== 'Sent' ? quote_follow($id) : null]);
    }
    case 'given': { /* {id}: the PDF was downloaded, or it was sent on WhatsApp: the lead's follow-up (api/quote_follow.php) */
      need('quotes'); out(['ok' => true, 'follow' => quote_follow($in['id'] ?? 0)]); }
    case 'save': {
      need('quotes', true);
      $id = (int)($in['id'] ?? 0);
      $cust = (int)($in['customer_id'] ?? 0) ?: null; $lead = (int)($in['lead_id'] ?? 0) ?: null;
      if (!$cust && !$lead) fail('Choose a customer or lead for this quotation');
      if ($cust && !row('SELECT id FROM customers WHERE id=?', [$cust])) fail('Customer not found', 404);
      if ($lead && !row('SELECT id FROM leads WHERE id=?', [$lead])) fail('Lead not found', 404);
      $doc = $in['doc'] ?? null;
      if (!is_array($doc)) fail('Nothing to save');
      if (!is_admin()) unset($doc['seal']); /* only an admin puts the seal and signature on a quotation; a change by anyone else takes it off */
      $price = $doc['price'] ?? 0;
      if (!is_numeric($price) || (float)$price <= 0) fail('Enter the package price');
      $status = (string)($in['status'] ?? 'Draft');
      if (!in_array($status, ['Draft', 'Sent', 'Accepted', 'Rejected'], true)) fail('Unknown status');
      $subsidy = max(0, (float)($in['subsidy'] ?? 0));
      $cur = $id ? row('SELECT * FROM quotes WHERE id=?', [$id]) : null;
      if ($id && !$cur) fail('Quotation not found', 404);
      $date = (isset($doc['date']) && is_string($doc['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $doc['date'])) ? $doc['date'] : (($cur['date'] ?? '') ?: date('Y-m-d'));
      $db = db();
      /* $tx tracks the transaction ourselves: PDO's inTransaction() stays false for one started with exec('BEGIN IMMEDIATE') */
      $db->exec('BEGIN IMMEDIATE'); $tx = true;
      try {
        if ($cur) {
          $number = (string)$cur['number'];
        } else {
          $r = row("SELECT v FROM settings WHERE k='qm_next'");
          $n = $r ? (int)json_decode($r['v'], true) : 144; if ($n < 1) $n = 144;
          $number = qm_number($n);
          kv_set('qm_next', $n + 1);
        }
        $doc['number'] = $number; $doc['date'] = $date;
        $old = $cur ? qs_doc($cur) : [];
        if (!is_admin() && ($old['seal'] ?? false) === true && qs_ver($old) === qs_ver($doc)) $doc['seal'] = true; /* nothing but the status or the like changed: the signature stays, whoever saves */
        $json = json_encode($doc, JSON_UNESCAPED_UNICODE);
        if ($json === false || strlen($json) > 500000) { $db->exec('ROLLBACK'); $tx = false; fail('That quotation is too large'); }
        if ($cur) {
          q('UPDATE quotes SET customer_id=?,lead_id=?,date=?,status=?,total=?,subsidy=?,doc=?,edit_by=?,updated=CURRENT_TIMESTAMP WHERE id=?', [$cust, $lead, $date, $status, qm_gross($doc), $subsidy, $json, uid(), $id]);
        } else {
          q("INSERT INTO quotes(customer_id,lead_id,number,date,items,gst_rate,subsidy,terms,status,total,doc,made_by,edit_by) VALUES(?,?,?,?,'[]',0,?,'',?,?,?,?,?)", [$cust, $lead, $number, $date, $subsidy, $status, qm_gross($doc), $json, uid(), uid()]);
          $id = (int)$db->lastInsertId();
        }
        $db->exec('COMMIT'); $tx = false;
      } catch (Throwable $e) { if ($tx) { try { $db->exec('ROLLBACK'); } catch (Throwable $_) { } } throw $e; }
      audit('quote_save', 'quotes', $id, $number);
      if ($cur) qs_after_save($id, $old, $doc, is_admin());
      out(['id' => $id, 'number' => $number, 'sign' => qs_out($id), 'ver' => qs_ver($doc), 'follow' => $status === 'Sent' && ($cur['status'] ?? '') !== 'Sent' ? quote_follow($id) : null]);
    }
  }
  fail('Unknown action', 404);
}
