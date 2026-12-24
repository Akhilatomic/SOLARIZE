<?php
/* NOT-Fe (owner, 2026-12-24): enquiries whose KSEB transformer has no capacity left. The lead is moved from Leads to this page and waits
   here; the team checks the transformer again from time to time, tells the customer when there is room and puts the lead back in Leads.
   A row here IS the lead (leads.nofeas = 1), so who may see and change it is the Leads rule (lead_scope, lead_need_write).
   leads.tf_status / tf_kw / tf_on / tf_by (api/plant.php) hold the latest check; leads.pincode, kseb_section, transformer are filled in here;
   nf_on / nf_by = when and by whom it was moved, nf_told / nf_told_by = when the customer was told that there is capacity. */

function notfe_note($id, $text) { q("INSERT INTO notes(entity,entity_id,text,user) VALUES('leads',?,?,?)", [(int)$id, $text, $_SESSION['name'] ?? '']); }
/* a lead on the page that this person may change */
function notfe_row($id) {
  $l = lead_or_404($id); lead_need_write($l);
  if (!(int)$l['nofeas'] || !empty($l['customer_id'])) fail('This lead is not on the NOT-Fe page any more', 409);
  return $l;
}
function handle_notfe($a) {
  $in = body(); need('leads', $a !== 'list');
  $me = (string)($_SESSION['name'] ?? ''); $now = date('Y-m-d H:i');
  switch ($a) {
    case 'list':
      out(['rows' => array_map(fn($l) => lead_mask($l), rows("SELECT l.id, l.name, l.phone, l.email, l.consumer_no, l.location, l.address, l.city, l.pincode, l.kseb_section, l.transformer, l.kw, l.remark, l.status,
          l.assigned_to, l.tf_status, l.tf_kw, l.tf_on, l.tf_by, l.nf_on, l.nf_by, l.nf_told, l.nf_told_by, u.name owner_name
        FROM leads l LEFT JOIN users u ON u.id=l.assigned_to WHERE l.nofeas=1 AND COALESCE(l.customer_id,0)=0 AND l.status NOT IN ('Won','Lost') AND " . lead_scope() . ' ORDER BY l.tf_on, l.id'))]);
    /* save {id, name, phone, consumer_no, location, pincode, kseb_section, transformer}: id = a lead (moves it here, or changes one that is
       here); no id = a new enquiry, made as a lead of the person who types it. */
    case 'save':
      $id = (int)($in['id'] ?? 0); $l = null;
      if ($id) { $l = lead_or_404($id); lead_need_write($l); if (!empty($l['customer_id'])) fail('This lead is already a customer'); if ($l['status'] === 'Lost') fail('This lead is marked Lost. Reopen it first.'); }
      $t = fn($k, $n) => mb_substr(trim((string)($in[$k] ?? '')), 0, $n);
      $v = ['name' => $t('name', 120), 'phone' => $t('phone', 40), 'consumer_no' => mb_substr(preg_replace('/[\s\-\/.]+/', '', (string)($in['consumer_no'] ?? '')), 0, 30), 'location' => $t('location', 300),
        'pincode' => preg_replace('/\s+/', '', $t('pincode', 12)), 'kseb_section' => $t('kseb_section', 80), 'transformer' => $t('transformer', 120)];
      if ($v['name'] === '') fail('Name required');
      if ($v['phone'] === '') fail('Phone number required');
      if ($v['pincode'] !== '' && !preg_match('/^[1-9]\d{5}$/', $v['pincode'])) fail('The PIN code has 6 digits');
      if ($v['kseb_section'] === '' && ($o = kseb_office($v['consumer_no'], ''))) $v['kseb_section'] = $o['section']; /* the consumer number names the section */
      db()->exec('BEGIN IMMEDIATE');
      if (!$l) {
        q("INSERT INTO leads(name,phone,source,status,lead_type,added_by,assigned_to,claimed_at,notify) VALUES(?,?,?,'New',?,?,?,?,0)",
          [$v['name'], $v['phone'], '', is_ba() ? 'own' : lead_type_save('leads', $in, 0), $me, uid(), gmdate('Y-m-d H:i:s')]);
        $id = (int)db()->lastInsertId(); audit('create', 'leads', $id, $v['name']);
      }
      q('UPDATE leads SET name=?, phone=?, consumer_no=?, location=?, pincode=?, kseb_section=?, transformer=?, notify=0, updated=CURRENT_TIMESTAMP WHERE id=?', [...array_values($v), $id]);
      if (!$l || !(int)$l['nofeas']) { /* moved here now: no capacity, checked today */
        q("UPDATE leads SET nofeas=1, nf_on=?, nf_by=?, nf_told='', nf_told_by='', tf_status='no', tf_kw='0', tf_on=?, tf_by=? WHERE id=?", [$now, $me, $now, $me, $id]);
        notfe_note($id, 'Moved to NOT-Fe: no transformer capacity' . ($v['transformer'] !== '' ? ' (' . $v['transformer'] . ')' : ''));
        audit('notfe_move', 'leads', $id, $v['name']);
      } else audit('update', 'leads', $id, $v['name']);
      db()->exec('COMMIT');
      if (!$l || lead_p10($v['phone']) !== lead_p10($l['phone'])) lead_dup_alert($id);
      out(['id' => $id] + $v);
    case 'check': /* the transformer was checked again: {id, ok: 0 | 1, kw} */
      $l = notfe_row($in['id'] ?? 0); $ok = !empty($in['ok']); $kw = '0';
      if ($ok) { $kw = str_replace([',', ' '], '', (string)($in['kw'] ?? ''));
        if ($kw !== '' && (!is_numeric($kw) || (float)$kw <= 0)) fail('Type the kW available, more than 0 (or leave it empty)');
        if ($kw !== '') $kw = rtrim(rtrim(number_format(min((float)$kw, 99999), 2, '.', ''), '0'), '.'); }
      q('UPDATE leads SET tf_status=?, tf_kw=?, tf_on=?, tf_by=?' . ($ok ? '' : ", nf_told='', nf_told_by=''") . ', updated=CURRENT_TIMESTAMP WHERE id=?', [$ok ? 'yes' : 'no', $kw, $now, $me, $l['id']]);
      notfe_note($l['id'], $ok ? 'Transformer checked: capacity available' . ($kw !== '' ? " ($kw kW)" : '') : 'Transformer checked: still no capacity');
      audit('notfe_check', 'leads', $l['id'], $l['name'] . ($ok ? ' — capacity available' : ' — still no capacity'));
      if ($ok && $l['tf_status'] !== 'yes') notif_from_me($l['assigned_to'], 'callback', 'Transformer capacity is now available for ' . $l['name'] . ' — tell the customer', ['lead_id' => $l['id']]);
      out(['ok' => true, 'tf_status' => $ok ? 'yes' : 'no', 'tf_kw' => $kw, 'tf_on' => $now, 'tf_by' => $me]);
    case 'told': /* the customer was told */
      $l = notfe_row($in['id'] ?? 0); if ($l['tf_status'] !== 'yes') fail('There is no transformer capacity yet');
      q('UPDATE leads SET nf_told=?, nf_told_by=?, updated=CURRENT_TIMESTAMP WHERE id=?', [$now, $me, $l['id']]);
      notfe_note($l['id'], 'Customer informed: transformer capacity is available'); audit('notfe_told', 'leads', $l['id'], $l['name']);
      out(['ok' => true]);
    case 'back': /* back to Leads › Active leads; the 36-hour claim clock starts again */
      $l = notfe_row($in['id'] ?? 0);
      q("UPDATE leads SET nofeas=0, claimed_at=CASE WHEN assigned_to>0 THEN ? ELSE claimed_at END, updated=CURRENT_TIMESTAMP WHERE id=?", [gmdate('Y-m-d H:i:s'), $l['id']]);
      notfe_note($l['id'], 'Moved back to Leads from NOT-Fe'); audit('notfe_back', 'leads', $l['id'], $l['name']);
      out(['ok' => true]);
  }
  fail('Unknown action', 404);
}
/* The lead became a customer: PIN code, section and transformer go along (only into empty fields) */
function notfe_to_customer($l, $cid) {
  foreach (['pincode', 'kseb_section', 'transformer'] as $k) if (trim((string)($l[$k] ?? '')) !== '') q("UPDATE customers SET $k=? WHERE id=? AND COALESCE($k,'')=''", [$l[$k], $cid]);
}
