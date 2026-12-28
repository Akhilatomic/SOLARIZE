<?php
// Lead claiming: only users the admin enables can see & claim unclaimed leads.
// A claimed lead is locked to its owner (others can't see, edit or contact it). The owner or the admin can unclaim it;
// the owner, the admin or the assistant manager can reassign it (customers too — see cust_guard).

function is_admin() { return ($_SESSION['role'] ?? '') === 'admin'; }
function uid() { return (int)($_SESSION['uid'] ?? 0); }
function can_claim() {
  static $c = null;
  if ($c === null) $c = is_admin() || (int)(row('SELECT can_claim FROM users WHERE id=?', [uid()])['can_claim'] ?? 0) === 1;
  return $c;
}
/* New leads for the team (owner 2026-12-21: "a small switch to turn new leads to other users on and off, only for the admin"): the
   switch on the dashboard card "New leads to contact". Off: leads nobody has claimed are the admin's alone - nobody else sees, opens
   or claims them (dashboard card, bell and pop-up, Leads page, search, WhatsApp, the Android app's alerts), so the admin can call
   them personally. Leads already claimed stay with whoever holds them. On again: the ones still unclaimed go back to everyone who
   can claim. Nobody but the admin is told it is off ("no hint to other users"): not on the card, in a refused claim, in the feed or in
   the audit log. Stored in settings k='lead_share' {on, by, at}; on unless the admin has switched it off. Set by meta/share. */
function lead_share() { static $s = null; if ($s === null) $s = kv_get('lead_share', ['on' => 1, 'by' => '', 'at' => 0]); return $s; }
function leads_shared() { return (int)(lead_share()['on'] ?? 1) === 1; }
/* this user may see and claim the unclaimed leads: the admin always, others when claiming is on for them and the switch is on */
function lead_claimable() { return is_admin() || (can_claim() && leads_shared()); }
function lead_can_read($l) { return is_admin() || (int)$l['assigned_to'] === uid() || cover_mine($l['assigned_to']) || (empty($l['assigned_to']) && lead_claimable()); }
function lead_can_write($l) { return is_admin() || (int)$l['assigned_to'] === uid() || cover_mine($l['assigned_to']); } /* also the one who covers for its owner on leave (api/leave_cover.php) */
function lead_scope($alias = 'l') {
  if (is_admin()) return '1=1';
  return "($alias.assigned_to=" . uid() . cover_sql("$alias.assigned_to") . (lead_claimable() ? " OR $alias.assigned_to IS NULL" : '') . ')';
}
// Unclaimed leads show a masked phone/email to non-admins until claimed, so contacts can't be copied without claiming.
function lead_mask($l) {
  $l['can_edit'] = lead_can_write($l) ? 1 : 0;
  if ($l['can_edit']) return $l;
  $d = preg_replace('/\D/', '', (string)($l['phone'] ?? ''));
  if ($d !== '') $l['phone'] = substr($d, 0, 3) . str_repeat('•', max(0, strlen($d) - 5)) . substr($d, -2);
  if (!empty($l['email'])) $l['email'] = substr($l['email'], 0, 1) . '•••@' . (explode('@', $l['email'])[1] ?? '');
  $cn = (string)($l['consumer_no'] ?? ''); if (strlen($cn) > 4) $l['consumer_no'] = str_repeat('•', strlen($cn) - 4) . substr($cn, -4); /* KSEB consumer no.: last 4 only */
  $l['masked'] = 1;
  return $l;
}
function owner_name($id) { return $id ? (row('SELECT name FROM users WHERE id=?', [(int)$id])['name'] ?? 'another user') : ''; }
function lead_need_write($l) {
  if (lead_can_write($l)) return;
  if (empty($l['assigned_to'])) fail('Claim this lead first', 403);
  fail('This lead is locked to ' . owner_name($l['assigned_to']) . '. Only the admin can unlock it.', 403);
}
function lead_or_404($id) {
  $l = row('SELECT * FROM leads WHERE id=?', [(int)$id]);
  if (!$l || !lead_can_read($l)) fail('Not found', 404);
  return $l;
}

// ---- Business Associate (BA): sees only the customers they own and those customers' projects; never money ----
function is_ba() { return ($_SESSION['role'] ?? '') === 'ba'; }
function cust_scope($alias = 'c') { return is_ba() ? "$alias.owner_id=" . uid() : '1=1'; }
function ba_owns_customer($cid) { return (int)(row('SELECT owner_id FROM customers WHERE id=?', [(int)$cid])['owner_id'] ?? 0) === uid(); }
function ba_owns_project($pid) { $p = row('SELECT c.owner_id FROM projects p JOIN customers c ON c.id=p.customer_id WHERE p.id=?', [(int)$pid]); return $p && (int)$p['owner_id'] === uid(); }
/* Runs before every request a BA makes: whatever customer, project, lead, file or discussion it names must be theirs.
   Lists are narrowed where they are built (cust_scope). Someone else's record answers "Not found", as if it did not exist. */
function ba_gate($m, $a) {
  if (!is_ba()) return;
  $in = body(); $nf = fn() => fail('Not found', 404);
  if ($m === 'customers' && in_array($a, ['delete', 'revert'], true)) fail('Not allowed for your role', 403); // would remove projects and payments
  $cid = []; $pid = []; $lid = [];
  foreach ([$_GET, $in] as $src) {
    if ($m !== 'leads' && (int)($src['customer_id'] ?? 0)) $cid[] = (int)$src['customer_id'];
    if ((int)($src['project_id'] ?? 0)) $pid[] = (int)$src['project_id'];
    if ($m !== 'leads' && (int)($src['lead_id'] ?? 0)) $lid[] = (int)$src['lead_id'];
    $id = (int)($src['id'] ?? 0); if (!$id) continue;
    if ($m === 'customers') $cid[] = $id;
    elseif ($m === 'projects' || ($m === 'pipeline' && $a === 'services')) $pid[] = $id;
    elseif ($m === 'files') { $f = row('SELECT customer_id, project_id FROM files WHERE id=?', [$id]); if (!$f) $nf(); if ($f['customer_id']) $cid[] = (int)$f['customer_id']; elseif ($f['project_id']) $pid[] = (int)$f['project_id']; else $nf(); }
    elseif ($m === 'disc' && $a === 'end') { $d = row('SELECT customer_id, lead_id FROM discussions WHERE id=?', [$id]); if (!$d) $nf(); if ($d['customer_id']) $cid[] = (int)$d['customer_id']; if ($d['lead_id']) $lid[] = (int)$d['lead_id']; }
  }
  if ($m === 'notes' && (int)($in['entity_id'] ?? 0)) { if (($in['entity'] ?? '') === 'customers') $cid[] = (int)$in['entity_id']; if (($in['entity'] ?? '') === 'projects') $pid[] = (int)$in['entity_id']; }
  foreach (array_unique($cid) as $x) if (!ba_owns_customer($x)) $nf();
  foreach (array_unique($pid) as $x) if (!ba_owns_project($x)) $nf();
  foreach (array_unique($lid) as $x) lead_or_404($x);
}

// ---- owners: reassigning a lead or a customer ----
// Who may hand a record to someone else: its current owner, the admin and the assistant manager.
function can_reassign($owner_id) { return is_admin() || ($_SESSION['role'] ?? '') === 'assistant_manager' || ((int)$owner_id > 0 && (int)$owner_id === uid()); }
// Who can receive it: an active user whose access lets them work that list (for leads also anyone with "Can see & claim leads").
function user_can_work($u, $mod) {
  if (($u['role'] ?? '') === 'admin') return true;
  $r = roles()[$u['role'] ?? ''] ?? null; if (!$r) return false;
  return $r[1] === '*' || in_array($mod, (array)$r[1]) || (in_array($mod, claim_grants($u['role'] ?? '')) && (int)($u['can_claim'] ?? 0) === 1);
}
function owner_candidates($mod) {
  $ok = array_filter(rows('SELECT id,name,role,can_claim,avatar FROM users WHERE active=1 ORDER BY name'), fn($u) => user_can_work($u, $mod));
  return array_values(array_map(fn($u) => ['id' => (int)$u['id'], 'name' => $u['name'], 'role' => $u['role'], 'role_name' => ROLE_NAMES[$u['role']] ?? $u['role'], 'avatar' => (string)$u['avatar']], $ok));
}
function owner_target($in, $mod) {
  $u = row('SELECT id,name,role,can_claim FROM users WHERE id=? AND active=1', [(int)($in['user_id'] ?? 0)]);
  if (!$u) fail('Choose an active user');
  if (!user_can_work($u, $mod)) fail($u['name'] . ' has no access to work on ' . $mod . '. Change their access in Settings first.');
  return $u;
}
// bell + desktop notification for the new owner (not when you hand it to yourself)
function owner_notify($to, $col, $id, $text) {
  notif_from_me($to, 'assign', $text, [$col => $id]);
}
// Runs before the generic CRUD for customers: owner list and reassign. Owning a customer does not hide it from anyone.
/* The same phone number already in the CRM (asked by the lead and customer forms while a number is typed in by hand, so the
   same contact is not entered twice or worked by two people). POST leads/same or customers/same {phone, skip_lead, skip_customer}.
   Numbers are compared by their last 10 digits, whatever spaces, dashes or +91 they were typed with. The answer names the record
   and who has it - nothing more; a Business Associate (an outside partner) is only told that the number is already with the
   company. `open` = this person may open that record. A warning only: saving is never refused. A lead also says when it came in
   (at, UTC; newest first), so the box reads "Anil K (Lost, enquired 12 Oct)". */
function phone_same($in) {
  $d = preg_replace('/\D/', '', (string)($in['phone'] ?? '')); if (strlen($d) < 10) out(['rows' => []]);
  $d = substr($d, -10); $like = '%' . $d;
  $clean = fn($col) => "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE($col,''),' ',''),'-',''),'+',''),'(',''),')','')";
  $out = [];
  foreach (rows('SELECT c.id, c.name, c.owner_id, u.name owner FROM customers c LEFT JOIN users u ON u.id=c.owner_id WHERE c.id<>? AND (' . $clean('c.phone') . ' LIKE ? OR ' . $clean('c.alt_phone') . ' LIKE ? OR ' . $clean('c.alt_phone2') . ' LIKE ?) ORDER BY c.id DESC LIMIT 5', [(int)($in['skip_customer'] ?? 0), $like, $like, $like]) as $c)
    $out[] = ['type' => 'customer', 'id' => (int)$c['id'], 'name' => $c['name'], 'owner' => (string)($c['owner'] ?? ''), 'open' => can('customers') && (!is_ba() || (int)$c['owner_id'] === uid()) ? 1 : 0];
  foreach (rows('SELECT l.id, l.name, l.status, l.created, l.assigned_to, u.name owner FROM leads l LEFT JOIN users u ON u.id=l.assigned_to WHERE l.id<>? AND COALESCE(l.customer_id,0)=0 AND ' . $clean('l.phone') . ' LIKE ? ORDER BY l.created DESC, l.id DESC LIMIT 5', [(int)($in['skip_lead'] ?? 0), $like]) as $l)
    $out[] = ['type' => 'lead', 'id' => (int)$l['id'], 'name' => $l['name'], 'status' => (string)$l['status'], 'at' => (string)($l['created'] ?? ''), 'owner' => (string)($l['owner'] ?? ''), 'open' => can('leads') && lead_can_read($l) ? 1 : 0];
  if (is_ba()) $out = array_map(fn($r) => $r['open'] ? $r : ['type' => $r['type'], 'id' => 0, 'name' => '', 'owner' => '', 'open' => 0], $out);
  out(['rows' => $out]);
}
/* Owner's rules (2026-12-09): who may release (unclaim) or reassign a lead that someone else holds.
   - A lead typed in by hand (lead_by_hand) belongs to its holder alone: nobody else, the admin included, can release or reassign it.
   - A lead with an appointment or a call back (claim_hold: until 24 hours after it) stays with its holder until then; nobody else can
     release or reassign it, the admin included.
   - When the holder's account is switched off, the admin (only) can release or reassign it, so the leads of someone who left are not stuck.
   - The holder can always release their own lead or hand it to someone else.
   Returns '' when the signed-in user may move it (the usual checks still apply), else the reason. $l may carry owner_name and owner_active. */
function lead_move_block($l) {
  $h = (int)($l['assigned_to'] ?? 0); if (!$h || $h === uid()) return '';
  $who = (string)($l['owner_name'] ?? '') !== '' ? (string)$l['owner_name'] : owner_name($h);
  $on = array_key_exists('owner_active', $l) ? (int)$l['owner_active'] : (int)(row('SELECT active FROM users WHERE id=?', [$h])['active'] ?? 0);
  if (!$on) return is_admin() ? '' : "$who's account is switched off: only the admin can release or reassign this lead";
  if (lead_by_hand($l)) return "$who's own lead: only $who can release it or hand it to someone else";
  [$at, $why] = claim_hold($l);
  if ($at > time()) return "Locked to $who until " . (new DateTime('@' . $at))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('j M, g:i a') . ' because of the ' . ($why === 'appt' ? 'appointment' : 'call back');
  return '';
}

/* Duplicates (owner's rule, 2026-12-09): a lead whose phone number is already another open lead or a customer.
   Numbers compare by their last 10 digits. lead_p10 = that key ('' when shorter). phone_hits(keys) = key => the leads not yet
   customers and the customers with that number (any of their three), with who has them, when they came in (at, UTC), and for a
   lead its status and source (owner 2026-12-10: when a lead arrives, show whether the same person enquired before). */
function lead_p10($p) { $d = preg_replace('/\D/', '', (string)$p); return strlen($d) >= 10 ? substr($d, -10) : ''; }
function phone_hits(array $want) {
  $hit = []; if (!$want) return $hit;
  foreach (rows("SELECT l.id, l.name, l.phone, l.created, l.status, l.source, l.assigned_to oid, u.name owner FROM leads l LEFT JOIN users u ON u.id=l.assigned_to WHERE COALESCE(l.customer_id,0)=0 AND COALESCE(l.phone,'')<>''") as $x)
    if (isset($want[$k = lead_p10($x['phone'])])) $hit[$k][] = ['t' => 'lead', 'id' => (int)$x['id'], 'name' => (string)$x['name'], 'owner' => (string)($x['owner'] ?? ''), 'oid' => (int)$x['oid'], 'at' => (string)($x['created'] ?? ''), 'st' => (string)($x['status'] ?? ''), 'src' => (string)($x['source'] ?? '')];
  foreach (rows("SELECT c.id, c.name, c.phone, c.alt_phone, c.alt_phone2, c.created, c.owner_id oid, u.name owner FROM customers c LEFT JOIN users u ON u.id=c.owner_id WHERE COALESCE(c.phone,'')<>'' OR COALESCE(c.alt_phone,'')<>'' OR COALESCE(c.alt_phone2,'')<>''") as $x)
    foreach (array_unique(array_filter([lead_p10($x['phone']), lead_p10($x['alt_phone'] ?? ''), lead_p10($x['alt_phone2'] ?? '')])) as $k) if (isset($want[$k])) $hit[$k][] = ['t' => 'customer', 'id' => (int)$x['id'], 'name' => (string)$x['name'], 'owner' => (string)($x['owner'] ?? ''), 'oid' => (int)$x['oid'], 'at' => (string)($x['created'] ?? ''), 'st' => '', 'src' => ''];
  return $hit;
}
/* the order of the matches: a customer first, then the leads newest first by when they came in (an import or a Meta sync can add an
   older enquiry after a newer one, so the record number is only the tie-break). dup_before: that match came before lead $r. */
function dup_order($a, $b) { return [$a['t'] === 'customer' ? 0 : 1, $b['at'] ?? '', $b['id']] <=> [$b['t'] === 'customer' ? 0 : 1, $a['at'] ?? '', $a['id']]; }
function dup_before(array $m, array $r) { return $m['t'] === 'customer' || [(string)($m['at'] ?? ''), $m['id']] < [(string)($r['created'] ?? ''), (int)($r['id'] ?? 0)] ? 1 : 0; }
/* the Duplicate tag on the Leads list and the lead popup: dup = {n, t, name, owner} (a customer first, then the newest lead: dup_order); none
   on a lead that is already a customer. A Business Associate is only told that the number is already with the company.
   Also pre = how many of them came before this lead (a customer, or a lead added earlier) and hist = the first five, in the same
   order, each {t, name, owner, at (UTC), st, src, pre}: the new-leads card says "Enquired before · 12 Oct via Meta Ads · Lost". */
function lead_dup_tags(array $rs) {
  $want = []; foreach ($rs as $r) if (empty($r['customer_id']) && ($k = lead_p10($r['phone'] ?? '')) !== '') $want[$k] = 1;
  $hit = phone_hits($want);
  foreach ($rs as &$r) {
    $k = empty($r['customer_id']) ? lead_p10($r['phone'] ?? '') : ''; $o = $k === '' ? [] : array_values(array_filter($hit[$k] ?? [], fn($m) => !($m['t'] === 'lead' && $m['id'] === (int)$r['id'])));
    if (!$o) { $r['dup'] = null; continue; }
    usort($o, 'dup_order');
    $pre = fn($m) => dup_before($m, $r);
    $r['dup'] = is_ba() ? ['n' => count($o), 't' => '', 'name' => '', 'owner' => ''] : ['n' => count($o), 't' => $o[0]['t'], 'name' => $o[0]['name'], 'owner' => $o[0]['owner'],
      'pre' => count(array_filter($o, $pre)), 'hist' => array_map(fn($m) => ['t' => $m['t'], 'name' => $m['name'], 'owner' => $m['owner'], 'at' => $m['at'], 'st' => $m['st'], 'src' => $m['src'], 'pre' => $pre($m)], array_slice($o, 0, 5))];
  }
  return $rs;
}
/* " (enquired 12 Oct, Lost)" after the name of a matching lead: when that earlier enquiry came in (India time) and how it stands */
function dup_when(array $m) {
  if ($m['t'] !== 'lead' || ($m['at'] ?? '') === '') return '';
  try { $d = (new DateTime($m['at'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Kolkata')); } catch (Throwable $e) { return ''; }
  return ' (enquired ' . $d->format($d->format('Y') === date('Y') ? 'j M' : 'j M Y') . (($m['st'] ?? '') !== '' ? ', ' . $m['st'] : '') . ')';
}
/* A duplicate came in (typed in, imported, a Meta form or a WhatsApp chat; $via = 'Meta' | 'WhatsApp' | ''): a bell for whoever added
   it (about the new lead) and for whoever has the matching lead or customer (about their own record). When nobody is told that way
   (a Meta or WhatsApp lead matching records nobody holds), the admins are. */
function lead_dup_alert($lid, $via = '') {
  $l = row('SELECT id, name, phone, customer_id FROM leads WHERE id=?', [(int)$lid]); if (!$l || !empty($l['customer_id'])) return;
  $k = lead_p10($l['phone']); if ($k === '') return;
  $o = array_values(array_filter(phone_hits([$k => 1])[$k] ?? [], fn($m) => !($m['t'] === 'lead' && $m['id'] === (int)$l['id']))); if (!$o) return;
  usort($o, 'dup_order');
  $m = $o[0]; $more = count($o) > 1 ? ' (+' . (count($o) - 1) . ' more)' : '';
  $new = (string)($l['name'] ?: 'A new lead'); $by = $via !== '' ? " from $via" : (uid() ? ' added by ' . ($_SESSION['name'] ?? '') : '');
  $told = []; $me = uid();
  if ($me) { $told[$me] = 1;
    $txt = is_ba() ? "Duplicate: the number of $new is already with the company" : "Duplicate: $new has the same number as the {$m['t']} {$m['name']}" . dup_when($m) . ($m['owner'] !== '' ? ', with ' . ($m['oid'] === $me ? 'you' : $m['owner']) : '') . $more;
    notif_add($me, 'dup', mb_substr($txt, 0, 200), ['lead_id' => $l['id']]); }
  foreach ($o as $x) { if (!$x['oid'] || isset($told[$x['oid']])) continue; $told[$x['oid']] = 1;
    notif_add($x['oid'], 'dup', mb_substr("Duplicate: a new lead $new$by has the same number as your {$x['t']} {$x['name']}" . dup_when($x), 0, 200), [$x['t'] === 'lead' ? 'lead_id' : 'customer_id' => $x['id']], $me ?: null); }
  if (!$told) foreach (rows("SELECT id FROM users WHERE role='admin' AND active=1") as $a)
    notif_add((int)$a['id'], 'dup', mb_substr("Duplicate: a new lead $new$by has the same number as the {$m['t']} {$m['name']}" . dup_when($m) . ($m['owner'] !== '' ? ", with {$m['owner']}" : '') . $more, 0, 200), ['lead_id' => $l['id']]);
}

function cust_guard($a, $in) {
  switch ($a) {
    case 'same': phone_same($in);
    case 'owners':
      out(owner_candidates('customers'));
    case 'reassign':
      need('customers', true);
      $c = row('SELECT id,name,owner_id FROM customers WHERE id=?', [(int)($in['id'] ?? 0)]); if (!$c) fail('Customer not found', 404);
      if (!can_reassign($c['owner_id'])) fail('Only the customer owner, an admin or the assistant manager can reassign this customer', 403);
      $u = owner_target($in, 'customers');
      if ((int)$c['owner_id'] === (int)$u['id']) out(['ok' => true, 'unchanged' => 1, 'owner_id' => (int)$u['id'], 'owner_name' => $u['name']]);
      q('UPDATE customers SET owner_id=?, updated=CURRENT_TIMESTAMP WHERE id=?', [$u['id'], $c['id']]);
      audit('reassign', 'customers', $c['id'], (owner_name($c['owner_id']) ?: 'No owner') . ' → ' . $u['name']);
      owner_notify($u['id'], 'customer_id', $c['id'], ($_SESSION['name'] ?? 'Someone') . ' made you the owner of customer ' . $c['name']);
      out(['ok' => true, 'owner_id' => (int)$u['id'], 'owner_name' => $u['name']]);
    /* Project execution (owner's rule, 2026-12-09): the customer's owner (or the admin / assistant manager) picks who carries out the
       project. That person is told and finds the customer and its projects under Me; the customer, its owner and the incentive
       stay as they are. GET customers/execs = who can take it (staff who can work on projects); POST customers/exec {id, user_id | 0}. */
    case 'execs':
      need('customers'); out(array_values(array_filter(owner_candidates('projects'), fn($u) => $u['role'] !== 'ba')));
    case 'exec':
      need('customers', true);
      $c = row('SELECT id,name,owner_id,exec_id FROM customers WHERE id=?', [(int)($in['id'] ?? 0)]); if (!$c) fail('Customer not found', 404);
      if (!can_reassign($c['owner_id'])) fail('Only the customer owner, an admin or the assistant manager can assign the project execution', 403);
      $to = (int)($in['user_id'] ?? 0); $u = null;
      if ($to) { $u = owner_target($in, 'projects'); if ($u['role'] === 'ba') fail('A Business Associate cannot carry out a project'); }
      if ((int)$c['exec_id'] === $to) out(['ok' => true, 'unchanged' => 1, 'exec_id' => $to ?: null, 'exec_name' => $u['name'] ?? '']);
      q('UPDATE customers SET exec_id=? WHERE id=?', [$to ?: null, $c['id']]);
      audit('exec', 'customers', $c['id'], 'Project execution: ' . ((int)$c['exec_id'] ? owner_name($c['exec_id']) : 'nobody') . ' → ' . ($u['name'] ?? 'nobody'));
      if ($u) notif_from_me($u['id'], 'exec', ($_SESSION['name'] ?? 'Someone') . ' assigned you the project execution of ' . $c['name'], ['customer_id' => $c['id']]);
      out(['ok' => true, 'exec_id' => $to ?: null, 'exec_name' => $u['name'] ?? '']);
  }
}

// Call-back reminders that came due → bell + desktop notification for whoever set it and the lead's owner.
// Runs on every bell poll: one indexed lookup, and it only writes when something is due.
function callback_alerts() {
  foreach (rows("SELECT id,name,phone,callback_note,callback_by,assigned_to FROM leads WHERE callback_sent=0 AND callback_at<>'' AND callback_at<=? AND status<>'Lost' AND COALESCE(assoc_id,0)=0", [date('Y-m-d H:i')]) as $l) {
    if (!q('UPDATE leads SET callback_sent=1 WHERE id=? AND callback_sent=0', [$l['id']])->rowCount()) continue; // another poll sent it already
    $text = 'Call back ' . $l['name'] . ($l['phone'] !== '' ? ' · ' . $l['phone'] : '') . ($l['callback_note'] !== '' ? ' — ' . $l['callback_note'] : '');
    foreach (array_unique(array_filter([(int)$l['callback_by'], (int)$l['assigned_to']])) as $u)
      notif_add($u, 'callback', $text, ['lead_id' => $l['id']]);
  }
}

// Owner's rule (2026-11-12): a lead that arrived as new (Meta, notify=1) and that nobody attended — opened, called,
// marked contacted or edited, all of which clear notify — within LEAD_STALE_HOURS of arriving is marked Lost. It leaves
// the bell and the default (Active) Leads list but stays under the Lost filter and can be reopened by changing its status.
// Runs from the hourly housekeeping and the Meta cron; one indexed lookup (leads_notify) and it writes only when something is due.
const LEAD_STALE_HOURS = 24;
function lead_autolost() {
  $rs = rows("SELECT id FROM leads WHERE notify=1 AND status NOT IN ('Won','Lost') AND (customer_id IS NULL OR customer_id=0)
    AND created <= datetime('now', ?)", ['-' . rule('lead_lost_hours') . ' hours']);
  $n = 0;
  foreach ($rs as $l) {
    if (!q("UPDATE leads SET status='Lost', notify=0, updated=CURRENT_TIMESTAMP WHERE id=? AND notify=1", [$l['id']])->rowCount()) continue; // another run got it
    lead_lost_set($l['id'], LOST_AUTO, '', 'System');
    q("INSERT INTO notes(entity,entity_id,text,user) VALUES('leads',?,?,'System')", [$l['id'], 'Not attended within ' . rule('lead_lost_hours') . ' hours (automatic) — marked Lost']);
    $n++;
  }
  if ($n) audit('leads_autolost', 'leads', null, "$n new lead(s) not attended within " . rule('lead_lost_hours') . ' hours marked Lost');
  return $n;
}

// Owner's rule (2026-11-14): a claim lasts rule('claim_hours') hours (36). A lead that is still not a customer by then
// is unlocked, so anyone who can claim may take it. The clock starts when the lead is claimed or handed to someone
// (claimed_at); claims made before this rule went live count from the moment it went live, so nothing unlocks at once.
// A lead typed in by hand is not on the clock (lead_by_hand below): only Meta and WhatsApp leads are.
// Grace period (owner's rule, 2026-11-14): whoever holds the lead can add CLAIM_GRACE_HOURS to a running claim, up to
// CLAIM_GRACE_MAX times per claim. leads.claim_ext counts them for the claim that began at leads.claim_ext_for (that claim's
// claimed_at) — a new claim, a reassignment or an unlock changes claimed_at, so the count starts again without touching it.
const CLAIM_GRACE_HOURS = 12;
const CLAIM_GRACE_MAX = 3;
function claim_ext_used($l) { return (string)($l['claim_ext_for'] ?? '') === (string)($l['claimed_at'] ?? '') ? max(0, min(CLAIM_GRACE_MAX, (int)($l['claim_ext'] ?? 0))) : 0; }
function claim_from() {
  static $f = null;
  if ($f === null) { $r = row("SELECT v FROM settings WHERE k='claim_unlock_from'"); $f = $r ? (int)json_decode((string)$r['v'], true) : 0; if ($f < 1) { $f = time(); kv_set('claim_unlock_from', $f); } }
  return $f;
}
/* Owner's rule (2026-11-16): a lead with an appointment or a call back set stays locked to its holder until that date
   + CLAIM_HOLD_HOURS, however old the claim is. The appointment has no time of day, so it counts to the end of that day;
   the call back counts from its date and time. Whichever is later wins, and the claim clock still applies when it ends later.
   A call back marked done keeps its 24 hours (leads.claim_hold, for the claim that began at claim_hold_for), so finishing
   the call does not unlock the lead at once. Returns [unix seconds or 0, 'appt' | 'cb' | '']. */
const CLAIM_HOLD_HOURS = 24;
function claim_hold($l) {
  $tz = new DateTimeZone('Asia/Kolkata'); $at = 0; $why = '';
  $a = DateTime::createFromFormat('!Y-m-d', (string)($l['appt'] ?? ''), $tz);
  if ($a) { $at = $a->getTimestamp() + 86400 + CLAIM_HOLD_HOURS * 3600; $why = 'appt'; }
  $c = DateTime::createFromFormat('!Y-m-d H:i', (string)($l['callback_at'] ?? ''), $tz);
  if ($c && $c->getTimestamp() + CLAIM_HOLD_HOURS * 3600 > $at) { $at = $c->getTimestamp() + CLAIM_HOLD_HOURS * 3600; $why = 'cb'; }
  $k = (string)($l['claimed_at'] ?? '') !== '' && (string)($l['claim_hold_for'] ?? '') === (string)$l['claimed_at'] ? (int)($l['claim_hold'] ?? 0) : 0;
  if ($k > $at) { $at = $k; $why = 'cb'; }
  return [$at, $why];
}
/* when this lead's claim ends (unix seconds); 0 = no clock. Needs assigned_to, customer_id, claimed_at, added_by, owner_name,
   and appt, callback_at, claim_hold, claim_hold_for for the appointment / call-back hold. */
function claim_unlock_at($l) { $b = claim_base_at($l); return $b ? max($b, claim_hold($l)[0]) : 0; }
/* 'appt' or 'cb' when the appointment / call back is what keeps the lead locked now, else '' */
function claim_held_by($l) { $b = claim_base_at($l); [$h, $why] = claim_hold($l); return $b && $h > $b ? $why : ''; }
/* what the lead save and the call-back save hand back, so the time chip is right without reading the list again */
function claim_state($id) {
  $l = row('SELECT l.*, u.name owner_name FROM leads l LEFT JOIN users u ON u.id=l.assigned_to WHERE l.id=?', [(int)$id]);
  return $l ? ['unlock_at' => claim_unlock_at($l), 'hold' => claim_held_by($l)] : [];
}
/* Owner's rule (2026-11-16): a lead somebody typed in by hand never unlocks - it stays with its holder until it becomes a customer,
   is unclaimed or is reassigned, whoever typed it (the admin for a salesperson, or the holder). Only leads that came into the shared
   pool by themselves run the claim clock: Meta lead forms (meta_id) and WhatsApp chats. leads.added_by is not editable. */
const LEAD_POOL_BY = ['', 'meta', 'meta ads', 'whatsapp'];
function lead_by_hand($l) { return (string)($l['meta_id'] ?? '') === '' && !in_array(mb_strtolower(trim((string)($l['added_by'] ?? ''))), LEAD_POOL_BY, true); }
/* Once, when that rule came in (migrate, flag claim_hand_restored): typed-in leads the clock had already unlocked go back to whoever
   held them (the user the unlock notice went to), unless someone has claimed them since or that user is no longer active. */
function claim_hand_restore($db) {
  $n = 0;
  foreach ($db->query("SELECT id,name,added_by,meta_id FROM leads WHERE (assigned_to IS NULL OR assigned_to=0) AND (customer_id IS NULL OR customer_id=0)")->fetchAll() as $l) {
    if (!lead_by_hand($l)) continue;
    $s = $db->prepare("SELECT n.user_id, u.name FROM notifs n JOIN users u ON u.id=n.user_id AND u.active=1 AND COALESCE(u.deleted,0)=0
      WHERE n.lead_id=? AND n.kind='assign' AND n.from_id IS NULL AND n.text LIKE 'Your claim on %' ORDER BY n.id DESC LIMIT 1"); $s->execute([$l['id']]); $u = $s->fetch();
    if (!$u) continue;
    $s = $db->prepare("UPDATE leads SET assigned_to=?, claimed_at=? WHERE id=? AND (assigned_to IS NULL OR assigned_to=0)"); $s->execute([(int)$u['user_id'], gmdate('Y-m-d H:i:s'), $l['id']]);
    if (!$s->rowCount()) continue;
    $db->prepare("INSERT INTO notes(entity,entity_id,text,user) VALUES('leads',?,?,'System')")->execute([$l['id'], 'Given back to ' . $u['name'] . ': a lead added by hand no longer unlocks (automatic)']);
    $db->prepare("INSERT INTO notifs(user_id,kind,lead_id,from_id,text) VALUES(?,'assign',?,NULL,?)")->execute([(int)$u['user_id'], $l['id'], mb_substr($l['name'] . ' is back with you — leads added by hand no longer unlock', 0, 200)]);
    $n++;
  }
  if ($n) $db->prepare("INSERT INTO audit_log(user,action,entity,entity_id,detail) VALUES('System','leads_given_back','leads',NULL,?)")->execute(["$n typed-in lead(s) the claim clock had unlocked given back to their holders"]);
  return $n;
}
function claim_base_at($l) {
  if (empty($l['assigned_to']) || !empty($l['customer_id'])) return 0;
  if (lead_by_hand($l)) return 0;
  if (!empty($l['assoc_id'])) return 0; /* converted to a Business Associate (api/associates.php) */
  if (!empty($l['nofeas'])) return 0; /* waiting on the NOT-Fe page for transformer capacity: stays with its holder (api/notfe.php) */
  $t = ($l['claimed_at'] ?? '') !== '' ? (int)strtotime($l['claimed_at'] . ' UTC') : 0;
  return max($t, claim_from()) + rule('claim_hours') * 3600 + claim_ext_used($l) * CLAIM_GRACE_HOURS * 3600;
}
/* Runs when the Leads list is read and from the hourly housekeeping: one indexed lookup, writes only when a claim has run out. */
function claim_release() {
  $now = time(); $h = rule('claim_hours'); $n = 0;
  $rs = rows("SELECT l.id,l.name,l.assigned_to,l.customer_id,l.claimed_at,l.added_by,l.meta_id,l.claim_ext,l.claim_ext_for,l.appt,l.callback_at,l.claim_hold,l.claim_hold_for,l.nofeas,l.assoc_id,u.name owner_name FROM leads l LEFT JOIN users u ON u.id=l.assigned_to
    WHERE l.assigned_to>0 AND (l.customer_id IS NULL OR l.customer_id=0) AND COALESCE(l.claimed_at,'')<=?", [gmdate('Y-m-d H:i:s', $now - $h * 3600)]);
  foreach ($rs as $l) {
    $at = claim_unlock_at($l); if (!$at || $at > $now) continue;
    if (!q("UPDATE leads SET assigned_to=NULL, claimed_at='', updated=CURRENT_TIMESTAMP WHERE id=? AND assigned_to=?", [$l['id'], $l['assigned_to']])->rowCount()) continue; /* another request got it */
    $who = (string)($l['owner_name'] ?? '') !== '' ? $l['owner_name'] : 'its holder';
    $held = claim_held_by($l); $what = $held === 'appt' ? 'the appointment' : 'the call back'; $hh = CLAIM_HOLD_HOURS;
    q("INSERT INTO notes(entity,entity_id,text,user) VALUES('leads',?,?,'System')", [$l['id'], $held ? "Not converted to a customer within $hh hours after $what (claimed by $who) (automatic) — unlocked for everyone" : "Not converted to a customer within $h hours of being claimed by $who (automatic) — unlocked for everyone"]);
    notif_add($l['assigned_to'], 'assign', mb_substr($held ? "Your claim on {$l['name']} ended $hh hours after $what — the lead is open to everyone again" : "Your claim on {$l['name']} ended after $h hours — the lead is open to everyone again", 0, 200), ['lead_id' => $l['id']]);
    $n++;
  }
  if ($n) audit('leads_unlocked', 'leads', null, "$n claimed lead(s) not converted within $h hours unlocked");
  return $n;
}

// Runs before the generic CRUD for leads. Handles list/get/claim/unlock/assign; checks ownership for writes.
/* Remark history: one row each time a lead's remark really changes (an emptied remark is kept as an empty entry). */
function lead_remark_log($lid, $old, $new) {
  if (trim((string)$old) === trim((string)$new)) return;
  q('INSERT INTO lead_remarks(lead_id,text,user_id,user) VALUES(?,?,?,?)', [(int)$lid, trim((string)$new), uid(), $_SESSION['name'] ?? '']);
}
function lead_guard($a, $in) {
  switch ($a) {
    case 'same': phone_same($in);
    case 'remarks': /* GET leads/remarks&id= : newest first; only for a lead this person may see */
      need('leads'); $lid = (int)($_GET['id'] ?? 0);
      if (!row('SELECT l.id FROM leads l WHERE l.id=? AND ' . lead_scope(), [$lid])) fail('Not found', 404);
      out(['rows' => rows('SELECT r.id, r.text, r.old, r.created, COALESCE(u.name, r.user) user FROM lead_remarks r LEFT JOIN users u ON u.id=r.user_id WHERE r.lead_id=? ORDER BY r.id DESC', [$lid])]);
    case 'list':
      need('leads');
      try { claim_release(); } catch (Throwable $e) { } /* claims that ran out are open again before the list is read */
      out(array_map(fn($x) => strip_fin(lead_mask($x + ['unlock_at' => claim_unlock_at($x), 'hold' => claim_held_by($x), 'grace_used' => claim_ext_used($x), 'grace_max' => CLAIM_GRACE_MAX, 'move_block' => lead_move_block($x)])), lead_dup_tags(rows('SELECT l.*, u.name owner_name, u.avatar owner_av, u.active owner_active, COALESCE(rc.n,0) rm_n, COALESCE(qq.ids,\'\') q_ids, ' . (can('survey') ? '(SELECT s.id || \'|\' || s.status || \'|\' || COALESCE(s.visit_date,\'\') FROM surveys s WHERE s.lead_id=l.id OR (l.customer_id>0 AND s.customer_id=l.customer_id) ORDER BY s.id DESC LIMIT 1) sv,' : '') . ' (SELECT f.paid FROM fees f WHERE f.lead_id=l.id AND f.kind=\'feasibility\' LIMIT 1) feas, rf.name referrer_name FROM leads l LEFT JOIN users u ON u.id=l.assigned_to LEFT JOIN referrers rf ON rf.id=l.referrer_id LEFT JOIN (SELECT lead_id, COUNT(*) n FROM lead_remarks GROUP BY lead_id) rc ON rc.lead_id=l.id LEFT JOIN (SELECT lead_id, GROUP_CONCAT(id) ids FROM (SELECT id, lead_id FROM quotes WHERE lead_id>0 ORDER BY id DESC) GROUP BY lead_id) qq ON qq.lead_id=l.id WHERE COALESCE(l.assoc_id,0)=0 AND ' . lead_scope() . ' ORDER BY l.updated DESC, l.id DESC')))); /* move_block: why this user may not release / reassign it (lead_move_block); dup: the Duplicate tag (lead_dup_tags); rm_n: entries in the remark history (the number on the history button); q_ids: the lead's saved quotations, newest first (Show quotation); sv: its site survey, id|status|visit date */
    case 'get':
      need('leads');
      $l = lead_or_404($_GET['id'] ?? 0);
      if ((int)$l['notify'] && lead_can_write($l)) { q('UPDATE leads SET notify=0 WHERE id=?', [$l['id']]); $l['notify'] = 0; audit('ack', 'leads', $l['id'], 'viewed'); } // opened by its owner / admin → off the dashboard's "new leads"
      $r = strip_fin(lead_mask(detail('leads', $l))); $r['owner_name'] = owner_name($l['assigned_to']);
      $r['move_block'] = lead_move_block(['owner_name' => $r['owner_name']] + $l); $r['dup'] = lead_dup_tags([$l])[0]['dup'];
      $r['unlock_at'] = claim_unlock_at(['owner_name' => $r['owner_name']] + $l); $r['hold'] = claim_held_by(['owner_name' => $r['owner_name']] + $l); $r['grace_used'] = claim_ext_used($l); $r['grace_max'] = CLAIM_GRACE_MAX;
      if (!empty($r['masked'])) { $r['messages'] = []; if (!empty($r['referrer'])) $r['referrer']['phone'] = ''; } /* an unclaimed lead: no way round the hidden number through its referrer */
      if (!empty($_GET['open'])) alog_open('leads', (int)$l['id'], (string)($l['name'] ?? '')); /* Audit log: who opened it (api/auditlog.php) */
      out($r);
    case 'claim':
      need('leads');
      if (!can_claim()) fail('Lead claiming is not enabled for your account. Ask the admin.', 403);
      if (!lead_claimable()) fail('This lead is no longer available', 404); /* the switch is off: the same answer as a lead that is gone, no hint */
      $id = (int)($in['id'] ?? 0);
      $n = q("UPDATE leads SET assigned_to=?, claimed_at=?, updated=CURRENT_TIMESTAMP WHERE id=? AND (assigned_to IS NULL OR assigned_to=0)", [uid(), gmdate('Y-m-d H:i:s'), $id])->rowCount();
      /* One conditional UPDATE: when two people click Claim at the same moment, SQLite runs them one after the other and only
         the first finds the lead still unclaimed; the second gets 409 with the winner's name (tests/lead_rules_api_test.php). */
      if (!$n) { $l = row('SELECT assigned_to FROM leads WHERE id=?', [$id]); if (!$l) fail('Not found', 404); $who = owner_name($l['assigned_to']);
        out(['error' => 'Already claimed by ' . $who, 'taken_by' => $who, 'mine' => (int)$l['assigned_to'] === uid() ? 1 : 0, 'quiet' => !empty($in['quiet']) ? 1 : 0], 409); }
      audit('claim', 'leads', $id, $_SESSION['name'] ?? '');
      $l = row('SELECT assigned_to,customer_id,claimed_at,added_by,meta_id,appt,callback_at,claim_hold,claim_hold_for FROM leads WHERE id=?', [$id]) + ['owner_name' => $_SESSION['name'] ?? ''];
      out(['ok' => true, 'unlock_at' => claim_unlock_at($l), 'hold' => claim_held_by($l), 'hours' => rule('claim_hours')]);
    case 'extend': // grace period: whoever holds the lead adds CLAIM_GRACE_HOURS to its running claim (CLAIM_GRACE_MAX times per claim)
      need('leads');
      $l = lead_or_404($in['id'] ?? 0);
      if (!is_admin() && (int)$l['assigned_to'] !== uid()) fail('Only the person holding this lead can add time', 403);
      $l['owner_name'] = owner_name($l['assigned_to']);
      if (!claim_unlock_at($l)) fail('This lead has no claim clock running');
      $used = claim_ext_used($l);
      if ($used >= CLAIM_GRACE_MAX) fail('All ' . CLAIM_GRACE_MAX . ' grace periods are used for this claim', 409);
      q('UPDATE leads SET claim_ext=?, claim_ext_for=? WHERE id=?', [$used + 1, (string)$l['claimed_at'], $l['id']]); /* not "updated": the lead keeps its place in the list */
      $l['claim_ext'] = $used + 1; $l['claim_ext_for'] = (string)$l['claimed_at'];
      q("INSERT INTO notes(entity,entity_id,text,user) VALUES('leads',?,?,?)", [$l['id'], 'Grace period ' . ($used + 1) . ' of ' . CLAIM_GRACE_MAX . ' activated: ' . CLAIM_GRACE_HOURS . ' more hours on the claim', $_SESSION['name'] ?? '']);
      audit('claim_grace', 'leads', $l['id'], ($used + 1) . ' of ' . CLAIM_GRACE_MAX . ' · +' . CLAIM_GRACE_HOURS . ' h');
      out(['ok' => true, 'unlock_at' => claim_unlock_at($l), 'hold' => claim_held_by($l), 'used' => $used + 1, 'left' => CLAIM_GRACE_MAX - $used - 1, 'max' => CLAIM_GRACE_MAX, 'hours' => CLAIM_GRACE_HOURS]);
    case 'unlock': case 'unclaim':
      // the owner can release their own lead; the admin can release any lead
      $l = lead_or_404($in['id'] ?? 0); $id = (int)$l['id'];
      if (empty($l['assigned_to'])) out(['ok' => true]);
      if (!is_admin() && (int)$l['assigned_to'] !== uid()) fail('Only the owner or the admin can unclaim this lead', 403);
      if (($b = lead_move_block($l)) !== '') fail($b, 403);
      $prev = owner_name($l['assigned_to']);
      q("UPDATE leads SET assigned_to=NULL, claimed_at='', updated=CURRENT_TIMESTAMP WHERE id=?", [$id]);
      audit('unclaim', 'leads', $id, 'released by ' . ($_SESSION['name'] ?? '') . ' (was ' . $prev . ')'); out(['ok' => true]);
    case 'owners': // who this user may hand a lead to
      need('leads'); out(owner_candidates('leads'));
    case 'assign': // reassign: the lead's owner, the admin or the assistant manager hands it to another user (it stays locked, now to them)
      need('leads', true);
      $l = lead_or_404($in['id'] ?? 0);
      if (!can_reassign($l['assigned_to'])) fail('Only the lead owner, an admin or the assistant manager can reassign this lead', 403);
      if (($b = lead_move_block($l)) !== '') fail($b, 403);
      $u = owner_target($in, 'leads');
      if ((int)$l['assigned_to'] === (int)$u['id']) out(['ok' => true, 'unchanged' => 1, 'owner_id' => (int)$u['id'], 'owner_name' => $u['name']]);
      q('UPDATE leads SET assigned_to=?, claimed_at=?, updated=CURRENT_TIMESTAMP WHERE id=?', [$u['id'], gmdate('Y-m-d H:i:s'), $l['id']]);
      audit('assign', 'leads', $l['id'], ($l['assigned_to'] ? owner_name($l['assigned_to']) . ' ' : '') . '→ ' . $u['name']);
      owner_notify($u['id'], 'lead_id', $l['id'], ($_SESSION['name'] ?? 'Someone') . ' assigned you the lead ' . $l['name']);
      out(['ok' => true, 'owner_id' => (int)$u['id'], 'owner_name' => $u['name']]);
    /* Schedule appointment (owner 2026-12-13: replaces WhatsApp in the lead window): {id, date:'Y-m-d' or '' (= remove), time:'H:i' or '',
       note}. The date is the lead's appointment (leads.appt: Calendar, Leads list, claim hold); time and note ride with it. A date already
       saved may stay in the past (to edit its note); a new one must be today or later, and a time today must still be ahead. */
    case 'appt':
      need('leads', true);
      $l = lead_or_404($in['id'] ?? 0); lead_need_write($l);
      $d = trim((string)($in['date'] ?? '')); $tm = $d === '' ? '' : trim((string)($in['time'] ?? ''));
      if ($d !== '') { $x = DateTime::createFromFormat('!Y-m-d', $d); if (!$x || $x->format('Y-m-d') !== $d) fail('Pick a valid date'); }
      if ($tm !== '') { $x = DateTime::createFromFormat('!H:i', $tm); if (!$x || $x->format('H:i') !== $tm) fail('Pick a valid time'); }
      if ($d !== '' && $d !== (string)$l['appt']) { if ($d < date('Y-m-d')) fail('Pick today or a later date');
        if ($d === date('Y-m-d') && $tm !== '' && $tm <= date('H:i')) fail('That time has already passed — pick a later time.'); }
      $note = $d === '' ? '' : mb_substr(trim((string)($in['note'] ?? '')), 0, 500);
      q('UPDATE leads SET appt=?, appt_time=?, appt_note=?, updated=CURRENT_TIMESTAMP WHERE id=?', [$d, $tm, $note, $l['id']]);
      audit('appt', 'leads', $l['id'], $d === '' ? 'appointment removed' : 'appointment ' . $d . ($tm !== '' ? " $tm" : '') . ($note !== '' ? ' — ' . $note : ''));
      out(['ok' => true, 'appt' => $d, 'appt_time' => $tm, 'appt_note' => $note] + claim_state($l['id']));
    case 'callback': // set, move or clear the call-back reminder: {id, at:'Y-m-d H:i' or '', note, done}
      need('leads', true);
      $l = lead_or_404($in['id'] ?? 0); lead_need_write($l);
      $at = trim((string)($in['at'] ?? ''));
      if ($at !== '') { $d = DateTime::createFromFormat('!Y-m-d H:i', $at); if (!$d || $d->format('Y-m-d H:i') !== $at) fail('Pick a valid date and time'); }
      $note = $at === '' ? '' : mb_substr(trim((string)($in['note'] ?? '')), 0, 300);
      q('UPDATE leads SET callback_at=?, callback_note=?, callback_by=?, callback_sent=0, updated=CURRENT_TIMESTAMP WHERE id=?', [$at, $note, $at === '' ? null : uid(), $l['id']]);
      /* call back done: its 24 hours of lock stay (from the call-back time, or from now when it was done early) */
      $was = DateTime::createFromFormat('!Y-m-d H:i', (string)$l['callback_at'], new DateTimeZone('Asia/Kolkata'));
      if ($at === '' && !empty($in['done']) && $was && !empty($l['assigned_to']) && (string)$l['claimed_at'] !== '')
        q('UPDATE leads SET claim_hold=?, claim_hold_for=? WHERE id=?', [min($was->getTimestamp(), time()) + CLAIM_HOLD_HOURS * 3600, (string)$l['claimed_at'], $l['id']]);
      audit('callback', 'leads', $l['id'], $at === '' ? (!empty($in['done']) ? 'call back done' : 'call back removed') : 'call back ' . $at . ($note !== '' ? ' — ' . $note : ''));
      out(['ok' => true, 'callback_at' => $at, 'callback_note' => $note] + claim_state($l['id']));
    /* Mark lost (owner's rule 2026-12-09): the lead leaves Leads › Active leads and is found under Lost leads. Its call-back reminder
       is cleared (no more reminders for a lost lead) and a note says who marked it and why. POST leads/lost {id, why, reason}. */
    case 'lost':
      need('leads', true);
      $l = lead_or_404($in['id'] ?? 0); lead_need_write($l);
      if (!empty($l['customer_id'])) fail('This lead is already a customer');
      $own = mb_substr(trim((string)($in['reason'] ?? '')), 0, 300); $pick = lost_reason_in($in['why'] ?? ''); $why = implode(' · ', array_filter([$pick, $own], fn($x) => $x !== '')); /* why = one of the list, reason = own words */
      q("UPDATE leads SET status='Lost', notify=0, callback_at='', callback_note='', callback_sent=0, updated=CURRENT_TIMESTAMP WHERE id=?", [$l['id']]); lead_lost_set($l['id'], $pick, $own, $_SESSION['name'] ?? '');
      q("INSERT INTO notes(entity,entity_id,text,user) VALUES('leads',?,?,?)", [$l['id'], 'Marked lost' . ($why !== '' ? ": $why" : ''), $_SESSION['name'] ?? '']);
      audit('lost', 'leads', $l['id'], (string)$l['name'] . ($why !== '' ? " — $why" : ''));
      out(['ok' => true, 'status' => 'Lost']);
    case 'reopen': /* a lost lead back to the Active leads (status Contacted). POST leads/reopen {id} */
      need('leads', true);
      $l = lead_or_404($in['id'] ?? 0); lead_need_write($l);
      if ($l['status'] !== 'Lost') out(['ok' => true, 'unchanged' => 1, 'status' => (string)$l['status']]);
      q("UPDATE leads SET status='Contacted', updated=CURRENT_TIMESTAMP WHERE id=?", [$l['id']]); lead_lost_clear($l['id']);
      q("INSERT INTO notes(entity,entity_id,text,user) VALUES('leads',?,?,?)", [$l['id'], 'Reopened (was Lost)', $_SESSION['name'] ?? '']);
      audit('reopen', 'leads', $l['id'], (string)$l['name']);
      out(['ok' => true, 'status' => 'Contacted']);
    case 'save':
      if (!empty($in['id'])) lead_need_write(lead_or_404($in['id']));
      return; // generic save continues (assigned_to / claimed_at are protected there)
    case 'delete': case 'convert':
      $l = lead_or_404($in['id'] ?? 0); lead_need_write($l);
      /* the lead's own quotations go to the Recycle bin with it (trash_spec_lead): someone without Quotations access may not remove them */
      if ($a === 'delete' && !can('quotes', true) && ($nq = lead_own_quotes($l['id'])['n'])) fail('This lead has ' . ($nq === 1 ? 'a quotation' : $nq . ' quotations') . ' — ask someone with Quotations access to delete it.', 403);
      return;
  }
}
