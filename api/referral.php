<?php
/* Referral tracking (docs/superpowers/specs/2026-11-29-tasks-and-referrals-design.md, Part 2). Module 'referral' (no permission
   module of its own: it follows Leads / Customers, and money follows Finance).
   - A referrer is an existing customer (referrers.customer_id) or any person typed by name + phone. One row per phone (last 10
     digits) and one per customer; a customer referrer's name / phone are copied from the customer (ref_sync).
   - leads.referrer_id / customers.referrer_id say who referred them. They are NOT in the generic save's column list (api/lib.php $E),
     so a stale full-object leads/save or customers/save can never wipe or change them: the only writers are referral/set, the
     referrer_id sent with a NEW lead / customer (handle_crud's create branch → ref_set), lead → customer (ref_on_convert) and
     customer → lead (revert).
   - referral_rewards: one row per referred customer (unique customer_id). Made when a referred lead becomes a customer or a customer
     gets a referrer; amount = kW × rate (ref_amount — KEEP IN STEP with REF.amount in assets/app65.js; tests/referral_cases.json).
     kW = the customer's projects, else their plant capacity, else the lead's kW (the incentive rule, INC_KW in api/comm.php).
     The rate (settings ref_rate_per_kw, default ₹1,000/kW) is kept on the row from the day it was made; while the row is Pending
     and auto = 1 its kW and amount follow the customer. Pending → Approved (admin; another amount typed → auto = 0) → Paid (admin:
     date, mode, reference unless Cash); Rejected (admin, with a reason) → reopened → Pending. undo steps one back.
   - Who: anyone who can edit leads / customers sets "Referred by" and adds a person; the Referrals page needs Leads or Customers
     "View" and is never for a Business Associate; amounts need Finance; approve / pay / reject / reopen / undo / the rate = admin.
   - Bell: ref_new to every admin when a reward becomes Pending (notifs.ref_id = the reward). */

const REF_RATE_DEFAULT = 1000;
const REF_STATUSES = ['Pending', 'Approved', 'Paid', 'Rejected'];
const REF_MODES = ['Cash', 'UPI', 'Bank transfer', 'Cheque'];
const REF_GET = ['boot', 'list', 'referrer_get', 'find', 'rewards']; /* every other action is a write: POST only */
/* status moves: action => [from statuses, to] */
const REF_MOVES = ['approve' => [['Pending'], 'Approved'], 'pay' => [['Approved'], 'Paid'], 'reject' => [['Pending', 'Approved'], 'Rejected'], 'reopen' => [['Rejected'], 'Pending']];
const REF_UNDO = ['Paid' => 'Approved', 'Approved' => 'Pending'];
/* a customer's kW — the same figure as INC_KW (api/comm.php), written per customer so the indexes on customer_id are used */
const REF_KW = "COALESCE(NULLIF((SELECT SUM(p.kw) FROM projects p WHERE p.customer_id=c.id),0), NULLIF(c.plant_kw,0), (SELECT MAX(lk.kw) FROM leads lk WHERE lk.customer_id=c.id), 0)";

/* ---------- pure rules (mirrored in assets/app65.js) ---------- */
/* a phone as the key people are told apart by: its last 10 digits; '' when it has fewer than 10 */
function ref_phone_key($p) { $d = preg_replace('/\D/', '', (string)$p); return strlen($d) >= 10 ? substr($d, -10) : ''; }
/* whole rupees: kW × rate (never negative) */
function ref_amount($kw, $rate) { return (float)round(max(0, (float)$kw) * max(0, (float)$rate)); }
function ref_can_move($action, $status) { return isset(REF_MOVES[$action]) && in_array($status, REF_MOVES[$action][0], true); }
/* what a referrer's reward rows add up to: earned = approved + paid, due = approved and not paid yet, pending = waiting for approval */
function ref_totals(array $rows) { $t = ['n' => 0, 'pending' => 0.0, 'earned' => 0.0, 'paid' => 0.0, 'due' => 0.0];
  foreach ($rows as $r) { $a = (float)($r['amount'] ?? 0); $s = (string)($r['status'] ?? ''); $t['n']++;
    if ($s === 'Pending') $t['pending'] += $a; if ($s === 'Approved') { $t['earned'] += $a; $t['due'] += $a; } if ($s === 'Paid') { $t['earned'] += $a; $t['paid'] += $a; } }
  return $t; }

/* ---------- settings, access ---------- */
function ref_rate() { $r = row("SELECT v FROM settings WHERE k='ref_rate_per_kw'"); $v = $r ? json_decode((string)$r['v'], true) : null;
  return is_numeric($v) && (float)$v >= 0 ? (float)$v : (float)REF_RATE_DEFAULT; }
function ref_can_write() { return can('leads', true) || can('customers', true); }
function ref_can_page() { return !is_ba() && (can('leads') || can('customers')); } /* the Referrals page: never a Business Associate */
function ref_fin() { return is_admin() || can('finance'); }
function ref_kw_txt($kw) { return rtrim(rtrim(number_format((float)$kw, 2, '.', ''), '0'), '.'); }
function ref_money($v, $label) {
  $s = is_int($v) || is_float($v) ? (string)$v : str_replace([',', '₹', ' '], '', trim((string)$v));
  if ($s === '' || !is_numeric($s) || (float)$s < 0 || (float)$s > 1e9) fail("$label: enter an amount in rupees");
  return round((float)$s, 2); }
function ref_ymd($v) { $v = trim((string)$v); $d = DateTime::createFromFormat('!Y-m-d', $v); return $d && $d->format('Y-m-d') === $v ? $v : ''; }
/* a Business Associate sees the people they added, the ones on their own leads / customers and their own customers who refer */
function ref_scope($a = 'r') { if (!is_ba()) return '1=1'; $u = uid();
  return "($a.created_by=$u OR $a.customer_id IN (SELECT id FROM customers WHERE owner_id=$u) OR $a.id IN (SELECT referrer_id FROM leads WHERE assigned_to=$u AND referrer_id>0) OR $a.id IN (SELECT referrer_id FROM customers WHERE owner_id=$u AND referrer_id>0))"; }
function ref_row($id) { $r = row('SELECT r.* FROM referrers r WHERE r.id=? AND ' . ref_scope('r'), [(int)$id]); if (!$r) fail('Referrer not found', 404); return $r; }
function ref_brief($r) { return $r ? ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'phone' => (string)$r['phone'], 'customer_id' => (int)$r['customer_id'] ?: null] : null; }

/* a customer referrer's name and phone follow the customer ($cid = one customer, 0 = all of them); cheap: only rows that differ */
function ref_sync($cid = 0) {
  foreach (rows("SELECT r.id, c.name, COALESCE(c.phone,'') phone FROM referrers r JOIN customers c ON c.id=r.customer_id WHERE (r.name<>c.name OR r.phone<>COALESCE(c.phone,''))" . ($cid ? ' AND r.customer_id=' . (int)$cid : '')) as $x)
    q('UPDATE referrers SET name=?, phone=?, phone_key=?, updated=CURRENT_TIMESTAMP WHERE id=?', [$x['name'], $x['phone'], ref_phone_key($x['phone']), $x['id']]);
}
/* the referrers row of a customer who refers: found, or made (a typed person with the same phone becomes that customer) */
function ref_for_customer($cid) {
  $c = row("SELECT id, name, COALESCE(phone,'') phone FROM customers c WHERE c.id=? AND " . cust_scope('c'), [(int)$cid]); if (!$c) fail('Customer not found', 404);
  $r = row('SELECT * FROM referrers WHERE customer_id=? ORDER BY id LIMIT 1', [$c['id']]);
  if ($r) { ref_sync($c['id']); return (int)$r['id']; }
  $key = ref_phone_key($c['phone']);
  $p = $key !== '' ? row('SELECT * FROM referrers WHERE phone_key=? AND customer_id IS NULL ORDER BY id LIMIT 1', [$key]) : null;
  if ($p) { q('UPDATE referrers SET customer_id=?, name=?, phone=?, updated=CURRENT_TIMESTAMP WHERE id=?', [$c['id'], $c['name'], $c['phone'], $p['id']]);
    audit('referrer_link', 'referrers', $p['id'], "{$p['name']} is the customer {$c['name']}"); return (int)$p['id']; }
  q('INSERT INTO referrers(name, phone, phone_key, customer_id, created_by) VALUES(?,?,?,?,?)', [$c['name'], $c['phone'], $key, $c['id'], uid() ?: null]);
  $id = (int)db()->lastInsertId(); audit('referrer_add', 'referrers', $id, $c['name'] . ' (customer)'); return $id;
}

/* ---------- the reward row ---------- */
function ref_admins() { return array_map('intval', array_column(rows("SELECT id FROM users WHERE role='admin' AND active=1 AND COALESCE(deleted,0)=0"), 'id')); }
/* the bell: a reward waits for approval → every admin ($skip = not this one), once per time it becomes Pending */
function ref_notify($rw, $skip = 0) {
  if (!mod_on('referral')) return;
  q("DELETE FROM notifs WHERE ref_id=? AND kind='ref_new' AND seen=0", [(int)$rw['id']]);
  $x = row('SELECT c.name customer, r.name referrer FROM referral_rewards w LEFT JOIN customers c ON c.id=w.customer_id LEFT JOIN referrers r ON r.id=w.referrer_id WHERE w.id=?', [(int)$rw['id']]);
  $txt = 'Referral reward to approve: ' . ($x['referrer'] ?? 'Someone') . ' referred ' . ($x['customer'] ?? 'a customer')
    . ((float)$rw['amount'] > 0 ? ' · ' . ref_kw_txt($rw['kw']) . ' kW × ₹' . number_format((float)$rw['rate']) . ' = ₹' . number_format((float)$rw['amount']) : ' · kW not set yet');
  foreach (ref_admins() as $u) if ($u !== (int)$skip) notif_add($u, 'ref_new', mb_substr($txt, 0, 200), ['ref_id' => (int)$rw['id']], uid() ?: null);
}
function ref_notif_done($id) { q("UPDATE notifs SET seen=1 WHERE ref_id=? AND kind='ref_new' AND seen=0", [(int)$id]); }
/* The reward row follows the rule. $cid = 0: every Pending auto row takes the customer's kW of today (cheap; run before the lists).
   $cid = one customer: its row is made (a referrer, no row yet), moved to the new referrer, brought up to date, or removed (no
   referrer any more) — only while it is Pending or Rejected; an Approved / Paid row is never touched here. Returns the row or null. */
function ref_recalc($cid = 0) {
  $cid = (int)$cid;
  if (!$cid) {
    foreach (rows("SELECT w.id, w.kw, w.rate, w.amount, " . REF_KW . " kw_now FROM referral_rewards w JOIN customers c ON c.id=w.customer_id WHERE w.status='Pending' AND w.auto=1") as $w) {
      $amt = ref_amount($w['kw_now'], $w['rate']);
      if (abs((float)$w['kw'] - (float)$w['kw_now']) > 0.0005 || abs((float)$w['amount'] - $amt) > 0.004) q('UPDATE referral_rewards SET kw=?, amount=?, updated=CURRENT_TIMESTAMP WHERE id=?', [(float)$w['kw_now'], $amt, $w['id']]);
    }
    return null;
  }
  $c = row('SELECT c.id, c.name, c.referrer_id, ' . REF_KW . ' kw FROM customers c WHERE c.id=?', [$cid]); if (!$c) return null;
  $rid = (int)$c['referrer_id']; $rf = $rid ? row('SELECT id, name FROM referrers WHERE id=?', [$rid]) : null; if (!$rf) $rid = 0;
  $w = row('SELECT * FROM referral_rewards WHERE customer_id=?', [$cid]);
  $open = $w && in_array($w['status'], ['Pending', 'Rejected'], true);
  if (!$rid) {
    if ($open) { q("DELETE FROM notifs WHERE ref_id=? AND kind='ref_new'", [$w['id']]); q('DELETE FROM referral_rewards WHERE id=?', [$w['id']]);
      audit('reward_remove', 'referral_rewards', $w['id'], "{$c['name']} · no referrer any more · the {$w['status']} reward is removed"); return null; }
    return $w;
  }
  $kw = (float)$c['kw'];
  if (!$w) {
    $rate = ref_rate(); $amt = ref_amount($kw, $rate);
    q("INSERT INTO referral_rewards(customer_id, referrer_id, kw, rate, amount, auto, status) VALUES(?,?,?,?,?,1,'Pending')", [$cid, $rid, $kw, $rate, $amt]);
    $w = row('SELECT * FROM referral_rewards WHERE id=?', [(int)db()->lastInsertId()]);
    audit('reward_new', 'referral_rewards', $w['id'], "{$c['name']} · referred by {$rf['name']} · " . ref_kw_txt($kw) . ' kW × ₹' . number_format($rate) . ' = ₹' . number_format($amt));
    ref_notify($w); return $w;
  }
  if (!$open) return $w; /* Approved / Paid: fixed */
  if ((int)$w['referrer_id'] !== $rid) { /* another referrer: a fresh Pending reward at today's rate */
    $rate = ref_rate(); $amt = ref_amount($kw, $rate);
    q("UPDATE referral_rewards SET referrer_id=?, kw=?, rate=?, amount=?, auto=1, status='Pending', reject_reason='', approved_by=NULL, approved_at=NULL, updated=CURRENT_TIMESTAMP WHERE id=?", [$rid, $kw, $rate, $amt, $w['id']]);
    $w = row('SELECT * FROM referral_rewards WHERE id=?', [$w['id']]);
    audit('reward_new', 'referral_rewards', $w['id'], "{$c['name']} · now referred by {$rf['name']} · ₹" . number_format($amt));
    ref_notify($w); return $w;
  }
  if ($w['status'] === 'Pending' && (int)$w['auto']) { $amt = ref_amount($kw, $w['rate']);
    if (abs((float)$w['kw'] - $kw) > 0.0005 || abs((float)$w['amount'] - $amt) > 0.004) { q('UPDATE referral_rewards SET kw=?, amount=?, updated=CURRENT_TIMESTAMP WHERE id=?', [$kw, $amt, $w['id']]); $w['kw'] = $kw; $w['amount'] = $amt; } }
  return $w;
}

/* ---------- "Referred by" on a lead or a customer ---------- */
/* Sets (or, $rid = 0, removes) who referred a lead / customer. Returns '' or why not — the caller decides whether that is an
   error (referral/set) or only a note (a new record that is already saved). $t = 'leads' | 'customers'.
   A Business Associate may use a person outside their own list only when they know the phone number ($phone = the proof): that is
   how a person someone else added is found again by phone (referrer_save) without ids giving away other people's contacts. */
function ref_set($t, $id, $rid, $phone = '') {
  $id = (int)$id; $rid = (int)$rid; if (!in_array($t, ['leads', 'customers'], true)) return 'Unknown record';
  $rec = row("SELECT * FROM $t WHERE id=?", [$id]); if (!$rec) return 'Not found';
  $old = (int)($rec['referrer_id'] ?? 0); $rf = null;
  if ($rid) {
    $rf = row('SELECT r.* FROM referrers r WHERE r.id=?', [$rid]); if (!$rf) return 'Referrer not found';
    if (is_ba() && !row('SELECT 1 FROM referrers r WHERE r.id=? AND ' . ref_scope('r'), [$rid]) && (ref_phone_key($phone) === '' || ref_phone_key($phone) !== (string)$rf['phone_key'])) return 'Referrer not found';
    $selfC = $t === 'customers' ? $id : (int)($rec['customer_id'] ?? 0);
    if ($selfC && (int)$rf['customer_id'] === $selfC) return 'A customer cannot be their own referrer';
    $k = ref_phone_key($rec['phone'] ?? '');
    if ($k !== '' && $k === (string)$rf['phone_key']) return 'The referrer has the same phone number as this ' . ($t === 'leads' ? 'lead' : 'customer') . ' — nobody refers themself';
  }
  if ($rid === $old) return '';
  if ($t === 'customers') {
    $w = row('SELECT id, status FROM referral_rewards WHERE customer_id=?', [$id]);
    if ($w && in_array($w['status'], ['Approved', 'Paid'], true)) return 'The referral reward for this customer is already ' . strtolower($w['status']) . '. The admin has to undo it on the Referrals page before the referrer can be ' . ($rid ? 'changed' : 'removed') . '.';
  }
  q("UPDATE $t SET referrer_id=? WHERE id=?", [$rid ?: null, $id]); /* not "updated": the record keeps its place in the lists */
  $was = $old ? (string)(row('SELECT name FROM referrers WHERE id=?', [$old])['name'] ?? '') : '';
  audit('referrer', $t, $id, $rf ? $rf['name'] . ($was !== '' ? " (was $was)" : '') : 'Nobody' . ($was !== '' ? " (was $was)" : '')); /* shown on the customer's timeline as "Referred by" (api/profile.php) */
  if ($t === 'customers') ref_recalc($id);
  return '';
}
/* lead → customer (lead_convert in api/core.php, pipeline/start): the customer takes the lead's referrer and the reward starts */
function ref_on_convert($lid, $cid) {
  $rid = (int)(row('SELECT referrer_id FROM leads WHERE id=?', [(int)$lid])['referrer_id'] ?? 0); if (!$rid) return;
  $rf = row('SELECT id, customer_id FROM referrers WHERE id=?', [$rid]); if (!$rf || (int)$rf['customer_id'] === (int)$cid) return;
  q('UPDATE customers SET referrer_id=? WHERE id=?', [$rid, (int)$cid]);
  ref_recalc((int)$cid);
}
/* a customer is deleted or reverted to a lead (api/core.php), after trash_put kept the rows: the reward goes with it
   (trash_spec_customer); a referrers row of this customer stays as a person with the name and phone it had (ref_relink puts the
   link back on restore). */
function ref_relink($cid) { $ids = array_map('intval', array_column(rows('SELECT id FROM referrers WHERE customer_id=?', [(int)$cid]), 'id')); return $ids ? [['referrers', 'customer_id', (int)$cid, $ids]] : []; }
function ref_customer_gone($cid) { $cid = (int)$cid;
  ref_sync($cid);
  q("DELETE FROM notifs WHERE kind='ref_new' AND ref_id IN (SELECT id FROM referral_rewards WHERE customer_id=?)", [$cid]);
  q('DELETE FROM referral_rewards WHERE customer_id=?', [$cid]);
  q('UPDATE referrers SET customer_id=NULL WHERE customer_id=?', [$cid]);
}
/* leads/get and customers/get (detail() in api/core.php): who referred it; a customer who refers: how many */
function ref_detail($t, $r) {
  $out = ['referrer' => null];
  $rid = (int)($r['referrer_id'] ?? 0);
  if ($rid) $out['referrer'] = ref_brief(row('SELECT * FROM referrers WHERE id=?', [$rid]));
  if ($t === 'customers') { $out['ref_as'] = null;
    $me = row('SELECT id FROM referrers WHERE customer_id=? ORDER BY id LIMIT 1', [(int)$r['id']]);
    if ($me) { $n = row('SELECT (SELECT COUNT(*) FROM customers WHERE referrer_id=' . (int)$me['id'] . ') c, (SELECT COUNT(*) FROM leads WHERE referrer_id=' . (int)$me['id'] . ' AND COALESCE(customer_id,0)=0) l');
      $out['ref_as'] = ['id' => (int)$me['id'], 'customers' => (int)$n['c'], 'leads' => (int)$n['l']]; } }
  return $out;
}

/* ---------- lists ---------- */
function ref_list_rows($where = '1=1', $args = []) {
  $fin = ref_fin();
  $rs = rows("SELECT r.id, r.name, r.phone, r.customer_id, r.pay_to, r.note, r.created, r.created_by, u.name created_name,
      (SELECT COUNT(*) FROM leads l WHERE l.referrer_id=r.id AND COALESCE(l.customer_id,0)=0) n_leads, (SELECT COUNT(*) FROM customers x WHERE x.referrer_id=r.id) n_customers,
      COALESCE(w.n,0) n_rewards, COALESCE(w.n_pending,0) n_pending, COALESCE(w.pending,0) pending, COALESCE(w.earned,0) earned, COALESCE(w.paid,0) paid, COALESCE(w.due,0) due
    FROM referrers r LEFT JOIN users u ON u.id=r.created_by
    LEFT JOIN (SELECT referrer_id, COUNT(*) n, SUM(status='Pending') n_pending, SUM(CASE WHEN status='Pending' THEN amount ELSE 0 END) pending, SUM(CASE WHEN status IN ('Approved','Paid') THEN amount ELSE 0 END) earned,
      SUM(CASE WHEN status='Paid' THEN amount ELSE 0 END) paid, SUM(CASE WHEN status='Approved' THEN amount ELSE 0 END) due FROM referral_rewards GROUP BY referrer_id) w ON w.referrer_id=r.id
    WHERE $where ORDER BY r.id DESC LIMIT 3000", $args);
  foreach ($rs as &$r) {
    foreach (['id', 'n_leads', 'n_customers', 'n_rewards', 'n_pending', 'created_by'] as $k) $r[$k] = (int)$r[$k];
    $r['customer_id'] = (int)$r['customer_id'] ?: null; $r['referred'] = $r['n_leads'] + $r['n_customers']; $r['converted'] = $r['n_customers'];
    foreach (['pending', 'earned', 'paid', 'due'] as $k) { if ($fin) $r[$k] = (float)$r[$k]; else unset($r[$k]); }
    if (!$fin) unset($r['pay_to']); /* where to pay: with the money */
  }
  unset($r); return $rs;
}
function ref_reward_rows($where = '1=1', $args = []) {
  $fin = ref_fin();
  $rs = rows("SELECT w.*, c.name customer_name, COALESCE(c.phone,'') customer_phone, COALESCE(c.district,'') district, r.name referrer_name, COALESCE(r.phone,'') referrer_phone, r.customer_id referrer_customer_id, COALESCE(r.pay_to,'') pay_to,
      ua.name approved_name, up.name paid_name
    FROM referral_rewards w LEFT JOIN customers c ON c.id=w.customer_id LEFT JOIN referrers r ON r.id=w.referrer_id LEFT JOIN users ua ON ua.id=w.approved_by LEFT JOIN users up ON up.id=w.paid_by
    WHERE $where ORDER BY CASE w.status WHEN 'Pending' THEN 0 WHEN 'Approved' THEN 1 WHEN 'Rejected' THEN 3 ELSE 2 END, w.id DESC LIMIT 3000", $args);
  foreach ($rs as &$r) {
    foreach (['id', 'customer_id', 'referrer_id', 'auto'] as $k) $r[$k] = (int)$r[$k];
    $r['referrer_customer_id'] = (int)$r['referrer_customer_id'] ?: null; $r['kw'] = (float)$r['kw'];
    if ($fin) { $r['rate'] = (float)$r['rate']; $r['amount'] = (float)$r['amount']; }
    else foreach (['rate', 'amount', 'auto', 'paid_on', 'mode', 'ref_no', 'note', 'pay_to', 'approved_by', 'paid_by', 'approved_name', 'paid_name'] as $k) unset($r[$k]); /* no money without Finance */
  }
  unset($r); return $rs;
}
function ref_reward_or_404($id) { $w = row('SELECT * FROM referral_rewards WHERE id=?', [(int)$id]); if (!$w) fail('Reward not found', 404); return $w; }
function ref_reward_label($w) { $x = row('SELECT c.name c, r.name r FROM referral_rewards w LEFT JOIN customers c ON c.id=w.customer_id LEFT JOIN referrers r ON r.id=w.referrer_id WHERE w.id=?', [(int)$w['id']]);
  return ($x['c'] ?? 'customer') . ' · referred by ' . ($x['r'] ?? '—'); }
function ref_boot() { $admin = is_admin();
  $n = row("SELECT (SELECT COUNT(*) FROM referrers) referrers, (SELECT COUNT(*) FROM referral_rewards WHERE status='Pending') pending, (SELECT COUNT(*) FROM referral_rewards WHERE status='Approved') approved");
  return ['rate' => ref_fin() ? ref_rate() : null, 'rate_default' => REF_RATE_DEFAULT, 'modes' => REF_MODES, 'statuses' => REF_STATUSES, 'finance' => ref_fin() ? 1 : 0, 'admin' => $admin ? 1 : 0, 'write' => ref_can_write() ? 1 : 0,
    'counts' => ['referrers' => (int)$n['referrers'], 'pending' => (int)$n['pending'], 'approved' => (int)$n['approved']], 'today' => date('Y-m-d')]; }

function handle_referral($a) {
  mod_need('referral');
  $in = body(); $uid = uid();
  if (!in_array($a, REF_GET, true) && $_SERVER['REQUEST_METHOD'] !== 'POST') fail('POST required', 405);
  $adminOnly = function ($what) { if (!is_admin()) fail("Only the admin can $what", 403); };
  switch ($a) {
    case 'boot': /* GET: the rate (with Finance only, like every rupee here), what this person may do, how many wait */
      if (!ref_can_page()) fail('Not allowed for your role', 403);
      out(ref_boot());

    case 'list': /* GET: every referrer with counts (amounts only with Finance) */
      if (!ref_can_page()) fail('Not allowed for your role', 403);
      ref_sync(); ref_recalc();
      out(ref_boot() + ['rows' => ref_list_rows()]);

    case 'referrer_get': /* GET id: one referrer with the leads and customers they referred and their rewards */
      if (!ref_can_page()) fail('Not allowed for your role', 403);
      ref_sync(); ref_recalc();
      $id = (int)($_GET['id'] ?? 0); $r = ref_list_rows('r.id=?', [$id])[0] ?? null; if (!$r) fail('Referrer not found', 404);
      $leads = can('leads') ? rows("SELECT l.id, l.name, l.status, l.source, l.city, l.kw, l.created, l.assigned_to, u.name owner_name FROM leads l LEFT JOIN users u ON u.id=l.assigned_to
        WHERE l.referrer_id=? AND COALESCE(l.customer_id,0)=0 AND " . lead_scope('l') . ' ORDER BY l.id DESC LIMIT 500', [$id]) : [];
      $custs = can('customers') ? rows('SELECT c.id, c.name, COALESCE(c.phone,\'\') phone, COALESCE(c.district,\'\') district, c.created, ' . REF_KW . ' kw, u.name owner_name FROM customers c LEFT JOIN users u ON u.id=c.owner_id
        WHERE c.referrer_id=? ORDER BY c.id DESC LIMIT 500', [$id]) : [];
      out(ref_boot() + ['referrer' => $r, 'leads' => $leads, 'leads_hidden' => max(0, $r['n_leads'] - count($leads)), 'customers' => $custs, 'rewards' => ref_reward_rows('w.referrer_id=?', [$id])]);

    case 'find': /* GET q, skip_customer: the "Referred by" picker — referrers and customers by name or phone (a BA: their own) */
      if (!ref_can_write() && !ref_can_page()) fail('Not allowed for your role', 403);
      ref_sync();
      $qv = trim(mb_substr((string)($_GET['q'] ?? ''), 0, 60)); $skip = (int)($_GET['skip_customer'] ?? 0);
      $lk = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $qv) . '%'; $dg = preg_replace('/\D/', '', $qv); $dlk = '%' . $dg . '%';
      $w = ref_scope('r') . ($skip ? ' AND COALESCE(r.customer_id,0)<>' . $skip : ''); $args = [];
      if ($qv !== '') { $w .= " AND (r.name LIKE ? ESCAPE '\\'" . (strlen($dg) >= 3 ? ' OR r.phone_key LIKE ?' : '') . ')'; $args[] = $lk; if (strlen($dg) >= 3) $args[] = $dlk; }
      $refs = array_map(fn($r) => ref_brief($r), rows("SELECT r.* FROM referrers r WHERE $w ORDER BY r.updated DESC, r.id DESC LIMIT 8", $args));
      $custs = [];
      if (mb_strlen($qv) >= 2 && can('customers')) {
        $clean = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(c.phone,''),' ',''),'-',''),'+',''),'(',''),')','')";
        $w = cust_scope('c') . ' AND c.id<>' . $skip . ' AND c.id NOT IN (SELECT customer_id FROM referrers WHERE customer_id IS NOT NULL)'; $args = [$lk];
        $w .= " AND (c.name LIKE ? ESCAPE '\\'" . (strlen($dg) >= 3 ? " OR $clean LIKE ?" : '') . ')'; if (strlen($dg) >= 3) $args[] = $dlk;
        $custs = array_map(fn($c) => ['id' => (int)$c['id'], 'name' => $c['name'], 'phone' => (string)$c['phone'], 'district' => (string)$c['district']],
          rows("SELECT c.id, c.name, COALESCE(c.phone,'') phone, COALESCE(c.district,'') district FROM customers c WHERE $w ORDER BY c.id DESC LIMIT 8", $args));
      }
      out(['referrers' => $refs, 'customers' => $custs, 'q' => $qv]);

    case 'referrer_save': /* POST {customer_id} → the referrers row of that customer (made if needed) · {id?, name, phone, pay_to, note} → a person */
      if (!ref_can_write()) fail('Not allowed for your role', 403);
      $id = (int)($in['id'] ?? 0); $has = fn($k) => array_key_exists($k, $in);
      $payNote = function ($rid) use ($in, $has) { $set = []; $args = [];
        if ($has('pay_to')) { $set[] = 'pay_to=?'; $args[] = mb_substr(trim((string)$in['pay_to']), 0, 200); }
        if ($has('note')) { $set[] = 'note=?'; $args[] = mb_substr(trim((string)$in['note']), 0, 500); }
        if ($set) { $args[] = $rid; q('UPDATE referrers SET ' . implode(', ', $set) . ', updated=CURRENT_TIMESTAMP WHERE id=?', $args); } };
      if (!$id && (int)($in['customer_id'] ?? 0)) { /* an existing customer refers */
        need('customers'); $rid = ref_for_customer((int)$in['customer_id']); $payNote($rid);
        out(['id' => $rid, 'referrer' => ref_brief(row('SELECT * FROM referrers WHERE id=?', [$rid]))]);
      }
      $old = $id ? ref_row($id) : null;
      if ($old && is_ba() && (int)$old['created_by'] !== $uid) fail('You can only change a person you added', 403);
      if ($old && (int)$old['customer_id']) { /* a customer: the name and phone are the customer's */
        $payNote($id); audit('referrer_edit', 'referrers', $id, $old['name']); ref_sync((int)$old['customer_id']);
        out(['id' => $id, 'referrer' => ref_brief(row('SELECT * FROM referrers WHERE id=?', [$id]))]);
      }
      $name = $has('name') || !$old ? mb_substr(trim((string)($in['name'] ?? '')), 0, 120) : $old['name']; if ($name === '') fail('Enter the name of the person');
      $phone = $has('phone') || !$old ? mb_substr(trim((string)($in['phone'] ?? '')), 0, 30) : $old['phone']; $key = ref_phone_key($phone);
      if ($phone !== '' && $key === '') fail('Phone: enter all 10 digits, or leave it empty');
      $same = $key !== '' ? row('SELECT * FROM referrers WHERE phone_key=? AND id<>? ORDER BY id LIMIT 1', [$key, $id]) : null;
      if ($same && $old) fail('Another referrer already has this phone number: ' . $same['name'], 409);
      if ($same) out(['id' => (int)$same['id'], 'existing' => 1, 'referrer' => ref_brief($same)]); /* the same phone: that person, not a second row */
      if ($old) { q('UPDATE referrers SET name=?, phone=?, phone_key=?, updated=CURRENT_TIMESTAMP WHERE id=?', [$name, $phone, $key, $id]); $payNote($id); audit('referrer_edit', 'referrers', $id, $name); }
      else { q('INSERT INTO referrers(name, phone, phone_key, created_by) VALUES(?,?,?,?)', [$name, $phone, $key, $uid]); $id = (int)db()->lastInsertId(); $payNote($id); audit('referrer_add', 'referrers', $id, $name . ($phone !== '' ? " · $phone" : '')); }
      out(['id' => $id, 'referrer' => ref_brief(row('SELECT * FROM referrers WHERE id=?', [$id]))]);

    case 'referrer_delete': /* POST {id}: only someone nobody is referred by and with no reward; to the Recycle bin */
      if (!ref_can_write() || is_ba()) fail('Not allowed for your role', 403);
      $r = ref_row((int)($in['id'] ?? 0)); $id = (int)$r['id'];
      $n = row('SELECT (SELECT COUNT(*) FROM leads WHERE referrer_id=' . $id . ') l, (SELECT COUNT(*) FROM customers WHERE referrer_id=' . $id . ') c, (SELECT COUNT(*) FROM referral_rewards WHERE referrer_id=' . $id . ') w');
      if ((int)$n['l'] || (int)$n['c'] || (int)$n['w']) fail($r['name'] . ' is still the referrer of ' . trim(((int)$n['l'] ? (int)$n['l'] . ' lead(s) ' : '') . ((int)$n['c'] ? (int)$n['c'] . ' customer(s) ' : '') . ((int)$n['w'] && !(int)$n['c'] ? (int)$n['w'] . ' reward(s)' : '')) . '. Remove them from those records first.', 409);
      db()->exec('BEGIN IMMEDIATE');
      try { trash_put('Referrer', $r['name'] . ($r['phone'] !== '' ? ' · ' . $r['phone'] : ''), [['referrers', 'id=?', [$id]]]);
        q('DELETE FROM referrers WHERE id=?', [$id]); audit('referrer_delete', 'referrers', $id, $r['name']); db()->exec('COMMIT');
      } catch (Throwable $e) { try { db()->exec('ROLLBACK'); } catch (Throwable $x) { } throw $e; }
      out(['ok' => true]);

    case 'set': /* POST {lead_id | customer_id, referrer_id (0 = nobody), referrer_phone? (a BA's proof for a person outside their list)} */
      $lid = (int)($in['lead_id'] ?? 0); $cid = (int)($in['customer_id'] ?? 0); if (!$lid === !$cid) fail('Choose one lead or one customer');
      if ($lid) { need('leads', true); lead_need_write(lead_or_404($lid)); }
      else { need('customers', true); if (!row('SELECT 1 FROM customers c WHERE c.id=? AND ' . cust_scope('c'), [$cid])) fail('Customer not found', 404); }
      db()->exec('BEGIN IMMEDIATE');
      try { $why = ref_set($lid ? 'leads' : 'customers', $lid ?: $cid, (int)($in['referrer_id'] ?? 0), (string)($in['referrer_phone'] ?? ''));
        if ($why !== '') { db()->exec('ROLLBACK'); fail($why, in_array($why, ['Referrer not found', 'Not found'], true) ? 404 : (strpos($why, 'already') !== false ? 409 : 400)); }
        db()->exec('COMMIT');
      } catch (Throwable $e) { try { db()->exec('ROLLBACK'); } catch (Throwable $x) { } throw $e; }
      $rec = row('SELECT referrer_id FROM ' . ($lid ? 'leads' : 'customers') . ' WHERE id=?', [$lid ?: $cid]);
      $w = $cid && ref_fin() ? (ref_reward_rows('w.customer_id=?', [$cid])[0] ?? null) : null;
      out(['ok' => true, 'referrer' => (int)$rec['referrer_id'] ? ref_brief(row('SELECT * FROM referrers WHERE id=?', [(int)$rec['referrer_id']])) : null, 'reward' => $w]);

    case 'rewards': /* GET status, referrer, q: the reward rows (amounts only with Finance) */
      if (!ref_can_page()) fail('Not allowed for your role', 403);
      ref_sync(); ref_recalc();
      $w = ['1=1']; $args = [];
      if (in_array($_GET['status'] ?? '', REF_STATUSES, true)) { $w[] = 'w.status=?'; $args[] = $_GET['status']; }
      if ((int)($_GET['referrer'] ?? 0)) $w[] = 'w.referrer_id=' . (int)$_GET['referrer'];
      $qv = trim(mb_substr((string)($_GET['q'] ?? ''), 0, 60));
      if ($qv !== '') { $w[] = "(c.name LIKE ? ESCAPE '\\' OR r.name LIKE ? ESCAPE '\\' OR c.phone LIKE ? ESCAPE '\\' OR r.phone LIKE ? ESCAPE '\\')"; $lk = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $qv) . '%'; array_push($args, $lk, $lk, $lk, $lk); }
      $rs = ref_reward_rows(implode(' AND ', $w), $args);
      $cn = []; foreach (rows('SELECT status, COUNT(*) n, SUM(amount) s FROM referral_rewards GROUP BY status') as $x) $cn[$x['status']] = ['n' => (int)$x['n']] + (ref_fin() ? ['amount' => (float)$x['s']] : []);
      out(ref_boot() + ['rows' => $rs, 'by_status' => $cn]);

    case 'approve': /* POST {id, amount?}: admin. Another amount than the calculated one → it stays as typed (auto = 0) */
      $adminOnly('approve a referral reward');
      $w = ref_reward_or_404($in['id'] ?? 0);
      if ($w['status'] === 'Pending') { ref_recalc((int)$w['customer_id']); $w = ref_reward_or_404($w['id']); } /* today's kW first */
      if (!ref_can_move('approve', $w['status'])) fail('Only a reward that is waiting can be approved (this one is ' . $w['status'] . ')', 409);
      $amt = (float)$w['amount']; $auto = (int)$w['auto'];
      if (array_key_exists('amount', $in) && trim((string)$in['amount']) !== '') { $typed = ref_money($in['amount'], 'Reward amount'); if (abs($typed - $amt) > 0.004) { $amt = $typed; $auto = 0; } }
      if ($amt <= 0) fail('The plant’s kW is not known yet, so there is nothing to calculate. Type the reward amount.');
      q("UPDATE referral_rewards SET status='Approved', amount=?, auto=?, approved_by=?, approved_at=CURRENT_TIMESTAMP, reject_reason='', updated=CURRENT_TIMESTAMP WHERE id=? AND status='Pending'", [$amt, $auto, $uid, $w['id']]);
      ref_notif_done($w['id']);
      audit('reward_approve', 'referral_rewards', $w['id'], ref_reward_label($w) . ' · ₹' . number_format($amt) . ($auto ? ' (' . ref_kw_txt($w['kw']) . ' kW × ₹' . number_format((float)$w['rate']) . ')' : ' (typed amount)'));
      out(['ok' => true, 'reward' => ref_reward_rows('w.id=?', [$w['id']])[0] ?? null]);

    case 'pay': /* POST {id, paid_on, mode, ref_no, note}: admin; the reference is needed unless Cash */
      $adminOnly('record a referral payment');
      $w = ref_reward_or_404($in['id'] ?? 0);
      if (!ref_can_move('pay', $w['status'])) fail($w['status'] === 'Paid' ? 'This reward is already paid' : 'Approve the reward before paying it', 409);
      $on = ref_ymd($in['paid_on'] ?? ''); if ($on === '') fail('Enter the date it was paid'); if ($on > date('Y-m-d')) fail('The payment date cannot be in the future');
      $mode = (string)($in['mode'] ?? ''); if (!in_array($mode, REF_MODES, true)) fail('Choose how it was paid: ' . implode(', ', REF_MODES));
      $ref = mb_substr(trim((string)($in['ref_no'] ?? '')), 0, 80); if ($mode !== 'Cash' && $ref === '') fail('Enter the transaction / cheque number (not needed for Cash)');
      $note = mb_substr(trim((string)($in['note'] ?? '')), 0, 300);
      q("UPDATE referral_rewards SET status='Paid', paid_on=?, mode=?, ref_no=?, note=?, paid_by=?, updated=CURRENT_TIMESTAMP WHERE id=? AND status='Approved'", [$on, $mode, $ref, $note, $uid, $w['id']]);
      audit('reward_pay', 'referral_rewards', $w['id'], ref_reward_label($w) . ' · ₹' . number_format((float)$w['amount']) . " paid $on · $mode" . ($ref !== '' ? " · $ref" : ''));
      out(['ok' => true, 'reward' => ref_reward_rows('w.id=?', [$w['id']])[0] ?? null]);

    case 'reject': /* POST {id, reason}: admin; a waiting or approved (not paid) reward */
      $adminOnly('reject a referral reward');
      $w = ref_reward_or_404($in['id'] ?? 0);
      if (!ref_can_move('reject', $w['status'])) fail($w['status'] === 'Paid' ? 'This reward is paid. Undo the payment first.' : 'This reward is already rejected', 409);
      $why = mb_substr(trim((string)($in['reason'] ?? '')), 0, 300); if ($why === '') fail('Write why the reward is rejected');
      q("UPDATE referral_rewards SET status='Rejected', reject_reason=?, approved_by=NULL, approved_at=NULL, updated=CURRENT_TIMESTAMP WHERE id=?", [$why, $w['id']]);
      ref_notif_done($w['id']);
      audit('reward_reject', 'referral_rewards', $w['id'], ref_reward_label($w) . " · rejected: $why");
      out(['ok' => true, 'reward' => ref_reward_rows('w.id=?', [$w['id']])[0] ?? null]);

    case 'reopen': /* POST {id}: admin; Rejected → Pending again (the amount follows kW × the row's rate) */
      $adminOnly('reopen a referral reward');
      $w = ref_reward_or_404($in['id'] ?? 0);
      if (!ref_can_move('reopen', $w['status'])) fail('Only a rejected reward can be reopened', 409);
      q("UPDATE referral_rewards SET status='Pending', auto=1, reject_reason='', updated=CURRENT_TIMESTAMP WHERE id=?", [$w['id']]);
      ref_recalc((int)$w['customer_id']); $w = ref_reward_or_404($w['id']);
      ref_notify($w, $uid); /* the other admins: it waits again */
      audit('reward_reopen', 'referral_rewards', $w['id'], ref_reward_label($w));
      out(['ok' => true, 'reward' => ref_reward_rows('w.id=?', [$w['id']])[0] ?? null]);

    case 'undo': /* POST {id}: admin; one step back — Paid → Approved (the payment is cleared), Approved → Pending */
      $adminOnly('undo this');
      $w = ref_reward_or_404($in['id'] ?? 0); $to = REF_UNDO[$w['status']] ?? ''; if ($to === '') fail('Nothing to undo on a ' . strtolower($w['status']) . ' reward', 409);
      if ($to === 'Approved') q("UPDATE referral_rewards SET status='Approved', paid_on='', mode='', ref_no='', note='', paid_by=NULL, updated=CURRENT_TIMESTAMP WHERE id=?", [$w['id']]);
      else { q("UPDATE referral_rewards SET status='Pending', auto=1, approved_by=NULL, approved_at=NULL, updated=CURRENT_TIMESTAMP WHERE id=?", [$w['id']]); ref_recalc((int)$w['customer_id']); }
      audit('reward_undo', 'referral_rewards', $w['id'], ref_reward_label($w) . " · {$w['status']} → $to");
      out(['ok' => true, 'reward' => ref_reward_rows('w.id=?', [$w['id']])[0] ?? null]);

    case 'rate_save': /* POST {rate, apply_pending?}: admin. New rewards use it; apply_pending = the waiting calculated ones too */
      $adminOnly('change the referral rate');
      $rate = ref_money($in['rate'] ?? '', 'Rate per kW'); if ($rate > 100000) fail('Rate per kW: at most ₹1,00,000');
      $was = ref_rate(); kv_set('ref_rate_per_kw', $rate); $n = 0;
      if (!empty($in['apply_pending'])) { $n = q("UPDATE referral_rewards SET rate=?, updated=CURRENT_TIMESTAMP WHERE status='Pending' AND auto=1 AND rate<>?", [$rate, $rate])->rowCount();
        q("UPDATE referral_rewards SET amount=ROUND(MAX(0,kw)*rate) WHERE status='Pending' AND auto=1"); ref_recalc(); }
      audit('ref_rate', 'settings', null, 'Referral reward: ₹' . number_format($was) . ' → ₹' . number_format($rate) . ' per kW' . ($n ? " · $n waiting reward(s) recalculated" : ''));
      out(['ok' => true, 'rate' => $rate, 'updated' => $n]);
  }
  fail('Unknown action', 404);
}
