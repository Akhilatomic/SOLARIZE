<?php
// Incentive schemes (Settings › Incentives; owner 2026-12-09: "admin can add new incentive scheme; when users login they get
// notification; on/off"). A scheme = the rates Finance › Incentive calculates with, for the months it covers: an own-lead rate per kW
// and the company-lead steps (the n-th approved Meta / Office project in the person's calendar month earns the step's rate per kW).
// A month uses the scheme with the latest start that covers it (start <= month and no end or end >= month; same start: the newest).
// A month no scheme covers works like the months before the first scheme: amounts typed by hand, no approval step.
// notice = shown to staff when they sign in (owner: the on/off switch is for the notice only; a scheme pays either way).
// Admin only. Changes re-work the auto amounts not paid on yet (inc_recalc in api/comm.php); delete goes to the Recycle bin.

const INCS_MAX_RATE = 100000;   // ₹ per kW, a sanity cap
const INCS_MAX_STEPS = 10;
const INCS_NAME_MAX = 80;
const INCS_MSG_MAX = 500;
const INCS_BIN = 'Incentive scheme'; // Recycle bin kind (restore: admin only, api/trash.php)
const INCS_YM = '/^\d{4}-(0[1-9]|1[0-2])$/';

function incs_row(array $r): array {
  $t = json_decode((string)$r['tiers'], true);
  return ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'start_ym' => (string)$r['start_ym'], 'end_ym' => (string)$r['end_ym'],
    'own_rate' => (float)$r['own_rate'], 'tiers' => is_array($t) ? $t : [], 'msg' => (string)$r['msg'], 'notice' => (int)$r['notice'],
    'updated' => (string)$r['updated'], 'updated_by' => (string)$r['updated_by']];
}
/* every scheme, oldest start first; read once per request ($fresh after a change) */
function incs_all(bool $fresh = false): array {
  static $c = null;
  if ($c === null || $fresh) $c = array_map('incs_row', rows('SELECT * FROM inc_schemes ORDER BY start_ym, id'));
  return $c;
}
/* the scheme in force in a month ('YYYY-MM'), or null */
function incs_for(string $ym): ?array {
  $best = null;
  foreach (incs_all() as $s) {
    if ($s['start_ym'] > $ym || ($s['end_ym'] !== '' && $s['end_ym'] < $ym)) continue;
    if (!$best || [$s['start_ym'], $s['id']] > [$best['start_ym'], $best['id']]) $best = $s;
  }
  return $best;
}
/* the first month any scheme covers ('' = no scheme at all) */
function incs_first(): string { $f = ''; foreach (incs_all() as $s) if ($f === '' || $s['start_ym'] < $f) $f = $s['start_ym']; return $f; }
/* the steps as the client shows them: [[up to n | null = and onwards, rate], …] */
function incs_tiers_out(array $t): array { return array_map(fn($x) => [$x[0] === null ? null : (int)$x[0], incs_num($x[1])], $t); }
function incs_num($v) { $f = (float)$v; return $f == floor($f) ? (int)$f : $f; } /* 1000, not 1000.0 */

/* the admin's form → clean fields, or a 400 with a plain message */
function incs_check(array $in): array {
  $name = trim((string)($in['name'] ?? ''));
  if ($name === '') fail('Give the scheme a name');
  if (mb_strlen($name) > INCS_NAME_MAX) fail('The name is too long (' . INCS_NAME_MAX . ' characters at most)');
  $start = trim((string)($in['start_ym'] ?? '')); $end = trim((string)($in['end_ym'] ?? ''));
  if (!preg_match(INCS_YM, $start)) fail('Choose the month the scheme starts');
  if ($end !== '' && !preg_match(INCS_YM, $end)) fail('Choose a valid end month, or leave it empty');
  if ($end !== '' && $end < $start) fail('The end month is before the start month');
  $rate = function ($v, $label) {
    $s = is_int($v) || is_float($v) ? (string)$v : str_replace([',', '₹', ' '], '', trim((string)$v));
    if ($s === '' || !is_numeric($s) || (float)$s < 0 || (float)$s > INCS_MAX_RATE) fail("$label: enter a rate in rupees per kW (0 to " . number_format(INCS_MAX_RATE) . ')');
    return round((float)$s, 2);
  };
  $own = $rate($in['own_rate'] ?? '', 'Own lead');
  $raw = $in['tiers'] ?? null;
  if (!is_array($raw) || !$raw) fail('Add at least one step for company leads');
  if (count($raw) > INCS_MAX_STEPS) fail('At most ' . INCS_MAX_STEPS . ' steps');
  $tiers = []; $prev = 0; $last = count($raw) - 1;
  foreach (array_values($raw) as $i => $t) {
    if (!is_array($t) || count($t) !== 2) fail('Step ' . ($i + 1) . ': enter up to which project and the rate');
    [$up, $r] = array_values($t);
    if ($i === $last) { $up = null; }
    else {
      $u = is_int($up) ? $up : (is_string($up) && ctype_digit(trim($up)) ? (int)trim($up) : 0);
      if ($u < 1) fail('Step ' . ($i + 1) . ': enter up to which project of the month it counts');
      if ($u <= $prev) fail('Step ' . ($i + 1) . ': each step must go higher than the one before (' . ($prev + 1) . ' or more)');
      $up = $prev = $u;
    }
    $tiers[] = [$up, $rate($r, 'Step ' . ($i + 1))];
  }
  $msg = trim((string)($in['msg'] ?? ''));
  if (mb_strlen($msg) > INCS_MSG_MAX) fail('The message is too long (' . INCS_MSG_MAX . ' characters at most)');
  return ['name' => $name, 'start_ym' => $start, 'end_ym' => $end, 'own_rate' => $own, 'tiers' => $tiers, 'msg' => $msg, 'notice' => empty($in['notice']) ? 0 : 1];
}
function incs_label(array $s): string { return $s['name'] . ' · from ' . inc_month_label($s['start_ym']) . ($s['end_ym'] !== '' ? ' to ' . inc_month_label($s['end_ym']) : ''); }

/* the sign-in notice: staff with Incentive access (not the admin, not a BA) — the schemes with the notice on that are in force
   this month or start later */
function incs_notice_rows(): array {
  if (is_admin() || is_ba() || !can('incentive')) return [];
  $now = date('Y-m'); $cur = incs_for($now);
  $out = [];
  foreach (incs_all() as $s) if ($s['notice'] && (($cur && $s['id'] === $cur['id']) || $s['start_ym'] > $now))
    $out[] = ['id' => $s['id'], 'name' => $s['name'], 'start_ym' => $s['start_ym'], 'end_ym' => $s['end_ym'], 'own_rate' => $s['own_rate'], 'tiers' => incs_tiers_out($s['tiers']), 'msg' => $s['msg'], 'current' => $cur && $s['id'] === $cur['id'] ? 1 : 0];
  return $out;
}

/* comm/inc_list (GET) | scheme_save | scheme_notice | scheme_delete (POST, admin) | inc_notice (GET, staff) */
function handle_incs($a, array $in) {
  if ($a === 'inc_notice') out(['rows' => incs_notice_rows()]);
  if (!is_admin()) fail('Only the admin manages incentive schemes', 403);
  $by = $_SESSION['name'] ?? '';
  switch ($a) {
    case 'inc_list':
      $now = date('Y-m'); $cur = incs_for($now);
      out(['rows' => array_map(fn($s) => ['tiers' => incs_tiers_out($s['tiers'])] + $s, incs_all()), 'now' => $now, 'current' => $cur ? $cur['id'] : 0]);
    case 'scheme_save':
      $f = incs_check($in); $id = (int)($in['id'] ?? 0);
      $v = [$f['name'], $f['start_ym'], $f['end_ym'], $f['own_rate'], json_encode($f['tiers']), $f['msg'], $f['notice'], $by];
      if ($id) {
        if (!row('SELECT id FROM inc_schemes WHERE id=?', [$id])) fail('This scheme was deleted', 404);
        q('UPDATE inc_schemes SET name=?, start_ym=?, end_ym=?, own_rate=?, tiers=?, msg=?, notice=?, updated_by=?, updated=CURRENT_TIMESTAMP WHERE id=?', array_merge($v, [$id]));
        audit('update', 'inc_schemes', $id, incs_label($f));
      } else {
        q('INSERT INTO inc_schemes(name, start_ym, end_ym, own_rate, tiers, msg, notice, updated_by) VALUES(?,?,?,?,?,?,?,?)', $v);
        $id = (int)db()->lastInsertId();
        audit('create', 'inc_schemes', $id, incs_label($f));
      }
      incs_all(true); inc_recalc();
      out(['ok' => true, 'id' => $id]);
    case 'scheme_notice':
      $id = (int)($in['id'] ?? 0); $s = row('SELECT * FROM inc_schemes WHERE id=?', [$id]); if (!$s) fail('This scheme was deleted', 404);
      $on = empty($in['on']) ? 0 : 1;
      q('UPDATE inc_schemes SET notice=?, updated_by=?, updated=CURRENT_TIMESTAMP WHERE id=?', [$on, $by, $id]);
      audit('notice', 'inc_schemes', $id, $s['name'] . ' · sign-in notice ' . ($on ? 'on' : 'off'));
      out(['ok' => true, 'notice' => $on]);
    case 'scheme_delete':
      $id = (int)($in['id'] ?? 0); $s = row('SELECT * FROM inc_schemes WHERE id=?', [$id]); if (!$s) fail('This scheme was deleted', 404);
      trash_put(INCS_BIN, incs_label(incs_row($s)), [['inc_schemes', 'id=?', [$id]]]);
      q('DELETE FROM inc_schemes WHERE id=?', [$id]);
      audit('delete', 'inc_schemes', $id, incs_label(incs_row($s)));
      incs_all(true); inc_recalc();
      out(['ok' => true]);
  }
  fail('Unknown action', 404);
}
