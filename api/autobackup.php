<?php
/* Automatic daily backup (owner, 2026-12-28). Once a day, with the first hourly job after midnight (someone using the CRM, the phone app's check
   or the Meta sync job), a copy of the database is saved in data/backups as auto-<date>-<time>.zip: the same kind of ZIP as "Database only", packed,
   so it is listed under Saved backups and restored from there. It is checked before it counts: SQLite's own check, and the packed copy read back.
   Kept: every copy of the last BK_AUTO_DAYS days that have one, and the newest of each of the last BK_AUTO_MONTHS months. Only auto-* files are
   ever removed here. Documents and pictures are not in it, and it is on the same server as the CRM, so the admins are also reminded every
   BK_DL_DAYS days to download a copy to a computer.
   kv bk_auto: {day, at, name, size, err, err_at, slot}; kv bk_dl: {at, files} = the last download; kv bk_dl_ask = when the reminder last went out. */

const BK_AUTO_DAYS = 14, BK_AUTO_MONTHS = 6, BK_DL_DAYS = 14;
const BK_AUTO_RE = '/^auto-(\d{4}-\d\d-\d\d)-\d{4,6}\.zip$/';

function bk_auto_state() { return kv_get('bk_auto', ['day' => '', 'at' => 0, 'name' => '', 'size' => 0, 'err' => '', 'err_at' => 0]); }
function bk_dl_note($files) { kv_set('bk_dl', ['at' => time(), 'files' => $files ? 1 : 0]); q("UPDATE notifs SET seen=1 WHERE kind='backup_dl' AND seen=0"); }

/* a ZIP of the info and the packed database; the sizes are written into the header afterwards, so it never needs the whole file in memory */
function bk_auto_pack($dbf, $zip) {
  $o = fopen($zip, 'wb'); if (!$o) throw new RuntimeException('the backup file could not be written'); $cd = ''; $off = 0; $dt = bk_dos(time());
  $put = function ($s) use ($o) { if (fwrite($o, $s) !== strlen($s)) throw new RuntimeException('the disk is full'); };
  $info = json_encode(['kind' => BK_MARK, 'version' => 1, 'made' => gmdate('Y-m-d\TH:i:s\Z'), 'schema' => SCHEMA_VERSION, 'with_files' => false, 'files' => 0, 'auto' => true]);
  foreach ([['solarize-backup.json', null, 0], ['crm.sqlite', $dbf, 8]] as [$n, $p, $method]) {
    $head = fn($crc, $cs, $s) => pack('VvvvVVVVvv', 0x04034b50, 20, 0x0800, $method, $dt, $crc, $cs, $s, strlen($n), 0) . $n;
    $put($head(0, 0, 0)); $cs = $s = 0; $h = hash_init('crc32b');
    if ($p === null) { hash_update($h, $info); $put($info); $cs = $s = strlen($info); }
    else { $in = fopen($p, 'rb'); $z = deflate_init(ZLIB_ENCODING_RAW, ['level' => 6]);
      while (!feof($in)) { $c = (string)fread($in, 1048576); $s += strlen($c); hash_update($h, $c); $d = deflate_add($z, $c, feof($in) ? ZLIB_FINISH : ZLIB_NO_FLUSH); $cs += strlen($d); $put($d); }
      fclose($in); }
    $crc = hexdec(hash_final($h)); fseek($o, $off); $put($head($crc, $cs, $s)); fseek($o, 0, SEEK_END);
    $cd .= pack('VvvvvVVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, $method, $dt, $crc, $cs, $s, strlen($n), 0, 0, 0, 0, 0, $off) . $n; $off += 30 + strlen($n) + $cs;
  }
  $put($cd . pack('VvvvvVVv', 0x06054b50, 0, 0, 2, 2, strlen($cd), $off, 0)); if (!fclose($o)) throw new RuntimeException('the disk is full');
}
/* old automatic copies: which names to remove (pure, the newest first decides) */
function bk_auto_old(array $names) {
  $L = array_values(array_filter($names, fn($n) => preg_match(BK_AUTO_RE, $n))); rsort($L); $days = $months = []; $drop = [];
  foreach ($L as $n) { preg_match(BK_AUTO_RE, $n, $m); $d = $m[1]; $mo = substr($d, 0, 7); $keep = false;
    if (isset($days[$d]) || count($days) < BK_AUTO_DAYS) { $days[$d] = 1; $keep = true; }
    if (!isset($months[$mo]) && count($months) < BK_AUTO_MONTHS) { $months[$mo] = 1; $keep = true; }
    if (!$keep) $drop[] = $n; }
  return $drop;
}
/* makes one now; returns the state. Never throws */
function bk_auto_run() {
  @set_time_limit(600); clearstatcache(true); $st = bk_auto_state(); $dir = backups_dir(); $snap = "$dir/snap-" . bin2hex(random_bytes(6)); $name = 'auto-' . date('Y-m-d-His') . '.zip';
  try {
    $sz = (int)@filesize(dirname(__DIR__) . '/data/crm.sqlite'); $free = @disk_free_space($dir);
    if ($free !== false && $free < 2 * $sz + 20971520) throw new RuntimeException('there is not enough space on the server');
    db()->exec('VACUUM INTO ' . db()->quote("$snap.sqlite"));
    $c = new PDO("sqlite:$snap.sqlite", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    if ($c->query('PRAGMA quick_check')->fetchColumn() !== 'ok' || !(int)$c->query('SELECT COUNT(*) FROM users')->fetchColumn()) throw new RuntimeException('the copy did not pass its check'); $c = null;
    bk_auto_pack("$snap.sqlite", "$snap.zip");
    $ix = bk_zip_index("$snap.zip"); if (!$ix || !isset($ix['crm.sqlite']) || !bk_zip_extract("$snap.zip", $ix['crm.sqlite'], "$snap-back") || md5_file("$snap-back") !== md5_file("$snap.sqlite")) throw new RuntimeException('the packed copy did not pass its check');
    if (!rename("$snap.zip", "$dir/$name")) throw new RuntimeException('the backup file could not be saved');
    $st = ['day' => date('Y-m-d'), 'at' => time(), 'name' => $name, 'size' => (int)filesize("$dir/$name"), 'err' => '', 'err_at' => 0]; kv_set('bk_auto', $st);
    foreach (bk_auto_old(array_map('basename', glob("$dir/auto-*.zip") ?: [])) as $n) if ($n !== $name) @unlink("$dir/$n");
    q("UPDATE notifs SET seen=1 WHERE kind='backup' AND seen=0");
  } catch (Throwable $e) {
    error_log('automatic backup: ' . $e->getMessage()); $was = $st['err_at']; $msg = $e instanceof RuntimeException && !($e instanceof PDOException) ? $e->getMessage() : 'the database could not be copied';
    $st = ['err' => $msg, 'err_at' => time()] + $st; try { kv_set('bk_auto', $st);
      if (date('Y-m-d', (int)$was) !== date('Y-m-d')) foreach (ref_admins() as $u) notif_add($u, 'backup', mb_substr("Today's automatic backup did not work: $msg. The CRM tries again every hour.", 0, 200)); } catch (Throwable $x) { }
  }
  foreach (["$snap.sqlite", "$snap.sqlite-journal", "$snap.zip", "$snap-back"] as $f) if (is_file($f)) @unlink($f);
  return $st;
}
/* called by the hourly jobs and the Meta sync job: due today and not tried this hour → after this answer has been sent */
function bk_auto_due() {
  if (bk_auto_state()['day'] !== date('Y-m-d') && q("INSERT INTO settings(k,v) VALUES('bk_auto_slot',?) ON CONFLICT(k) DO UPDATE SET v=excluded.v WHERE v<>excluded.v", [json_encode(date('Y-m-d H'))])->rowCount())
    register_shutdown_function(function () {
      if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request(); elseif (function_exists('litespeed_finish_request')) @litespeed_finish_request();
      ignore_user_abort(true); bk_auto_run(); });
  /* a copy on a computer too: from 9 in the morning, when the last download is BK_DL_DAYS days old (or there was none) */
  $ask = (int)(kv_get('bk_dl_ask', ['at' => 0])['at']); $dl = (int)(kv_get('bk_dl', ['at' => 0])['at']); $lim = time() - BK_DL_DAYS * 86400;
  if ((int)date('G') >= 9 && $dl < $lim && $ask < $lim) { kv_set('bk_dl_ask', ['at' => time()]);
    foreach (ref_admins() as $u) notif_add($u, 'backup_dl', $dl ? 'The last backup was downloaded on ' . date('j M', $dl) . '. Download a new one, with files, to your computer.' : 'Download a backup, with files, to your computer. The automatic backups are only on the server.'); }
}
