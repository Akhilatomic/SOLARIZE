<?php
/* Business Associates page (owner, 2026-12-28): people who want to bring us customers. A website sign-up arrives as a lead; "Convert to
   Business Associate" (Leads › ⋯ More, or the lead window's More) makes an associates row from it and takes the lead off the Leads page.
   The lead itself is kept (leads.assoc_id = the associate), so its enquiry text, remarks and history stay and it can go back to Leads.
   Admin only unless the admin ticks "Business Associates" for a role in Settings › User access (owner, 2026-12-28): View = the page, Edit =
   Convert to Business Associate and every change; never a Business Associate login. owner_id = who handles them; only the admin links a login. user_id links the person's own CRM login, if they have one: the page then counts their customers. */

const ASSOC_STATUSES = ['New', 'Contacted', 'Onboarding pending', 'Active', 'Not active'];
const ASSOC_F = ['name' => 120, 'phone' => 40, 'email' => 120, 'district' => 60, 'place' => 120, 'profession' => 120, 'note' => 1000];

function assoc_note($lid, $text) { if ($lid) q("INSERT INTO notes(entity,entity_id,text,user) VALUES('leads',?,?,?)", [(int)$lid, $text, $_SESSION['name'] ?? '']); }
function assoc_log($id, $kind, $text) { q('INSERT INTO assoc_log(assoc_id,kind,text,user) VALUES(?,?,?,?)', [(int)$id, $kind, $text, $_SESSION['name'] ?? '']); }
function assoc_row($id) { $a = row('SELECT a.* FROM associates a WHERE a.id=?', [(int)$id]); if (!$a) fail('Not found', 404); return $a; }
/* The follow-up day has come (owner, 2026-12-28: "add bell and phone alert for follow-up dates"): one alert per day chosen, from 9 in the
   morning, to the one who handles the associate when they may open the page, else to every admin. Bell, desktop, and the phone app's check. */
function assoc_sees($uid) { $r = row('SELECT role FROM users WHERE id=? AND active=1', [(int)$uid]); $l = $r ? roles()[$r['role']][0] ?? [] : []; return $l === '*' || (is_array($l) && in_array('associates', $l, true)) || ($r['role'] ?? '') === 'admin'; }
function assoc_alerts() {
  $td = date('Y-m-d'); $n = 0;
  foreach (rows("SELECT id, name, phone, followup, owner_id FROM associates WHERE followup<>'' AND followup<=? AND COALESCE(fu_sent,'')<>followup AND status<>'Not active'", [$td]) as $a) {
    if ($a['followup'] === $td && (int)date('G') < 9) continue;
    if (!q("UPDATE associates SET fu_sent=followup WHERE id=? AND followup=? AND COALESCE(fu_sent,'')<>followup", [$a['id'], $a['followup']])->rowCount()) continue; /* another poll sent it */
    $to = assoc_sees($a['owner_id']) ? [(int)$a['owner_id']] : ref_admins();
    $t = 'Follow up with ' . $a['name'] . ($a['followup'] === $td ? ' today' : ' (was due on ' . date('j M', strtotime($a['followup'] . ' 12:00')) . ')') . ($a['phone'] !== '' ? ' · ' . $a['phone'] : '');
    foreach ($to as $u) notif_add($u, 'assoc_fu', mb_substr($t, 0, 200), ['ref_id' => $a['id']]); $n++;
  }
  return $n;
}
function assoc_alert_done($id) { q("UPDATE notifs SET seen=1 WHERE kind='assoc_fu' AND ref_id=? AND seen=0", [(int)$id]); } /* a new day, no follow-up any more, or gone */
/* another associate with this phone number (last 10 digits), or null */
function assoc_same($phone, $id) {
  $d = lead_p10($phone); if (strlen($d) < 10) return null;
  foreach (rows('SELECT id, name, phone FROM associates WHERE id<>?', [(int)$id]) as $r) if (lead_p10($r['phone']) === $d) return $r;
  return null;
}
/* off the page: the row to the Recycle bin; restoring it takes the lead off Leads again */
function assoc_remove($a, $leadStatus) {
  $lids = array_map('intval', array_column(rows('SELECT id FROM leads WHERE assoc_id=?', [$a['id']]), 'id'));
  db()->exec('BEGIN IMMEDIATE');
  trash_put('Business associate', $a['name'] . ($a['phone'] ? ' · ' . $a['phone'] : ''), [['associates', 'id=?', [$a['id']]], ['assoc_log', 'assoc_id=?', [$a['id']]]], [], $lids ? [['leads', 'assoc_id', (int)$a['id'], $lids]] : []);
  assoc_alert_done($a['id']);
  q('DELETE FROM associates WHERE id=?', [$a['id']]); q('DELETE FROM assoc_log WHERE assoc_id=?', [$a['id']]);
  foreach ($lids as $l) { q("UPDATE leads SET assoc_id=0, status=?, claimed_at=CASE WHEN assigned_to>0 THEN ? ELSE claimed_at END, updated=CURRENT_TIMESTAMP WHERE id=?", [$leadStatus, gmdate('Y-m-d H:i:s'), $l]);
    assoc_note($l, $leadStatus === 'Lost' ? 'Deleted from Business Associates — marked Lost' : 'Moved back to Leads from Business Associates'); }
  db()->exec('COMMIT');
  return $lids;
}

function handle_associates($a) {
  need('associates', !in_array($a, ['list', 'get'], true));
  $in = body();
  switch ($a) {
    case 'list':
      $rs = rows("SELECT a.*, (SELECT text FROM assoc_log g WHERE g.assoc_id=a.id AND g.kind='remark' ORDER BY g.id DESC LIMIT 1) remark, u.name owner_name, b.name login_name, l.notes enquiry, l.source, l.assigned_to lead_owner,
          CASE WHEN a.user_id>0 THEN (SELECT COUNT(*) FROM customers c WHERE c.owner_id=a.user_id) END n_cust
        FROM associates a LEFT JOIN users u ON u.id=a.owner_id LEFT JOIN users b ON b.id=a.user_id LEFT JOIN leads l ON l.id=a.lead_id ORDER BY a.id DESC");
      $o = ['rows' => $rs, 'statuses' => ASSOC_STATUSES];
      /* website sign-ups still on the Leads page: converted from here too */
      $o['waiting'] = !can('leads') ? [] : array_map('lead_mask', rows("SELECT l.id, l.name, l.phone, l.email, l.city, l.location, l.notes, l.assigned_to, l.created, u.name owner_name FROM leads l LEFT JOIN users u ON u.id=l.assigned_to
        WHERE l.web_kind='associate' AND COALESCE(l.assoc_id,0)=0 AND COALESCE(l.customer_id,0)=0 AND l.status NOT IN ('Won','Lost') AND " . lead_scope() . ' ORDER BY l.id DESC LIMIT 200'));
      $o['staff'] = rows("SELECT id, name FROM users WHERE active=1 AND role<>'ba' ORDER BY name COLLATE NOCASE");
      if (!is_admin()) out($o);
      $o['logins'] = rows("SELECT id, name, active FROM users WHERE role='ba' ORDER BY name COLLATE NOCASE");
      /* people who already have a Business Associate login but no row here yet: shown too, saved as a row when edited (id 0) */
      foreach (rows("SELECT u.id, u.name, (SELECT COUNT(*) FROM customers c WHERE c.owner_id=u.id) n FROM users u WHERE u.role='ba' AND u.active=1 AND NOT EXISTS(SELECT 1 FROM associates a WHERE a.user_id=u.id) ORDER BY u.name COLLATE NOCASE") as $b)
        $o['rows'][] = array_fill_keys(array_keys(ASSOC_F), '') + ['id' => 0, 'status' => 'Active', 'user_id' => (int)$b['id'], 'login_name' => $b['name'], 'n_cust' => (int)$b['n'], 'owner_id' => 0, 'owner_name' => '', 'lead_id' => 0, 'enquiry' => '', 'created' => '', 'followup' => '', 'remark' => ''];
      foreach ($o['rows'] as &$r) if (!$r['id']) $r['name'] = $r['login_name']; unset($r);
      out($o);
    case 'get': /* one associate's remarks and status changes, newest first */
      $r = assoc_row($_GET['id'] ?? 0); out(['log' => rows('SELECT id, kind, text, user, created FROM assoc_log WHERE assoc_id=? ORDER BY id DESC LIMIT 200', [$r['id']])]);
    /* update {id, status?, followup? ('' = none), remark?}: only what is sent changes */
    case 'update':
      $r = assoc_row($in['id'] ?? 0); $set = []; $what = [];
      if (array_key_exists('status', $in) && $in['status'] !== $r['status']) { if (!in_array($in['status'], ASSOC_STATUSES, true)) fail('Choose a status'); $set['status'] = $in['status']; $what[] = $r['status'] . ' → ' . $in['status']; }
      if (array_key_exists('followup', $in) && (string)$in['followup'] !== (string)$r['followup']) { $f = trim((string)$in['followup']);
        if ($f !== '' && (!preg_match('/^(\d{4})-(\d\d)-(\d\d)$/', $f, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1]))) fail('Choose a date');
        if ($f !== '' && $f < date('Y-m-d')) fail('The follow-up day has already passed');
        $set['followup'] = $f; $set['fu_sent'] = ''; $what[] = $f === '' ? 'follow-up removed' : 'follow-up on ' . date('d-m-Y', strtotime($f)); }
      $t = array_key_exists('remark', $in) ? mb_substr(trim((string)$in['remark']), 0, 1000) : null; if ($t === '') fail('Type the remark'); if ($t !== null) $what[] = 'remark';
      if (!$what) out(['ok' => true, 'same' => 1]);
      db()->exec('BEGIN IMMEDIATE');
      if ($set) q('UPDATE associates SET ' . implode(',', array_map(fn($k) => "$k=?", array_keys($set))) . ', updated=CURRENT_TIMESTAMP WHERE id=?', [...array_values($set), $r['id']]);
      if (isset($set['status'])) { assoc_log($r['id'], 'status', $what[0]); assoc_note($r['lead_id'], 'Business Associate: ' . $what[0]); }
      if (isset($set['followup']) || ($set['status'] ?? '') === 'Not active') assoc_alert_done($r['id']);
      if ($t !== null) assoc_log($r['id'], 'remark', $t);
      db()->exec('COMMIT'); audit('update', 'associates', $r['id'], $r['name'] . ' · ' . implode(', ', $what)); out(['ok' => true]);
    /* save {id, lead_id, name, phone, email, district, place, profession, status, note, owner_id, user_id}: lead_id with no id = convert
       that lead; no id and no lead = added by hand */
    case 'save':
      $id = (int)($in['id'] ?? 0); $lid = $id ? 0 : (int)($in['lead_id'] ?? 0); $old = $id ? assoc_row($id) : null; $l = null;
      if ($lid) { $l = lead_or_404($lid); lead_need_write($l);
        if (!empty($l['customer_id'])) fail('This lead is already a customer');
        if ((int)$l['assoc_id']) fail('This lead is already a Business Associate', 409); }
      $v = []; foreach (ASSOC_F as $k => $n) $v[$k] = mb_substr(trim((string)($in[$k] ?? $old[$k] ?? '')), 0, $n);
      $link = is_admin() ? (int)($in['user_id'] ?? $old['user_id'] ?? 0) : (int)($old['user_id'] ?? 0);
      if ($v['name'] === '') fail('Name required');
      if ($v['phone'] === '' && !$link) fail('Mobile number required');
      if ($v['phone'] !== '' && strlen(preg_replace('/\D/', '', $v['phone'])) < 10) fail('The mobile number has 10 digits');
      if ($v['email'] !== '' && !filter_var($v['email'], FILTER_VALIDATE_EMAIL)) fail('Check the email address');
      $v['status'] = (string)($in['status'] ?? $old['status'] ?? 'New'); if (!in_array($v['status'], ASSOC_STATUSES, true)) fail('Choose a status');
      if ($d = assoc_same($v['phone'], $id)) fail('This mobile number is already on the Business Associates page: ' . $d['name'], 409);
      if ($link && !row("SELECT 1 FROM users WHERE id=? AND role='ba'", [$link])) fail('Choose a Business Associate login');
      if ($link && row('SELECT 1 FROM associates WHERE user_id=? AND id<>?', [$link, $id])) fail('That CRM login already belongs to another associate', 409);
      $v['user_id'] = $link;
      $own = (int)($old['owner_id'] ?? ($l && $l['assigned_to'] ? $l['assigned_to'] : uid()));
      if ((int)($in['owner_id'] ?? 0)) { $own = (int)$in['owner_id'];
        if ($own !== (int)($old['owner_id'] ?? 0) && !row("SELECT 1 FROM users WHERE id=? AND active=1 AND role<>'ba'", [$own])) fail('Choose who handles this associate'); }
      $v['owner_id'] = $own; $me = (string)($_SESSION['name'] ?? '');
      db()->exec('BEGIN IMMEDIATE');
      if ($old) q('UPDATE associates SET ' . implode(',', array_map(fn($k) => "$k=?", array_keys($v))) . ', updated=CURRENT_TIMESTAMP WHERE id=?', [...array_values($v), $id]);
      else {
        /* two people converting the same lead at once: only the first UPDATE below finds it free */
        q('INSERT INTO associates(' . implode(',', array_keys($v)) . ',lead_id,added_by) VALUES(' . implode(',', array_fill(0, count($v) + 2, '?')) . ')', [...array_values($v), $lid ?: null, $me]);
        $id = (int)db()->lastInsertId();
        if ($lid) {
          if (!q('UPDATE leads SET assoc_id=?, notify=0, nofeas=0, assigned_to=COALESCE(NULLIF(assigned_to,0),?), updated=CURRENT_TIMESTAMP WHERE id=? AND COALESCE(assoc_id,0)=0', [$id, $own, $lid])->rowCount()) { db()->exec('ROLLBACK'); fail('This lead is already a Business Associate', 409); }
          assoc_note($lid, 'Converted to Business Associate');
        }
      }
      if ($old && $old['status'] !== $v['status']) assoc_log($id, 'status', $old['status'] . ' → ' . $v['status']);
      if ($old && $old['status'] !== $v['status']) assoc_note($old['lead_id'], 'Business Associate: ' . $old['status'] . ' → ' . $v['status']);
      db()->exec('COMMIT');
      audit($old ? 'update' : ($lid ? 'assoc_convert' : 'create'), 'associates', $id, $v['name']);
      out(['id' => $id]);
    case 'back': /* back to the Leads page, open again */
      $r = assoc_row($in['id'] ?? 0); if (!row('SELECT 1 FROM leads WHERE assoc_id=?', [$r['id']])) fail('This associate did not come from a lead');
      assoc_remove($r, 'Contacted'); audit('assoc_back', 'associates', $r['id'], $r['name']); out(['ok' => true]);
    case 'delete':
      $r = assoc_row($in['id'] ?? 0); assoc_remove($r, 'Lost'); audit('delete', 'associates', $r['id'], $r['name']); out(['ok' => true]);
  }
  fail('Unknown action', 404);
}
