<?php
// Datasheet folder: a file manager - nested folders, files, bulk move/delete, ZIP download, public share links.

const DS_ZIP_MAX = 500 * 1024 * 1024;

function ds_dir() { $d = dirname(__DIR__) . '/data/uploads'; if (!is_dir($d)) mkdir($d, 0750, true); return $d; }
function ds_upload_err($code) {
  return [UPLOAD_ERR_INI_SIZE => 'File is larger than the server upload limit (raise upload_max_filesize in hPanel → PHP Configuration)', UPLOAD_ERR_FORM_SIZE => 'File too large', UPLOAD_ERR_PARTIAL => 'Upload was interrupted, try again', UPLOAD_ERR_NO_FILE => 'Choose a file first'][$code] ?? 'Upload failed';
}
function ds_serve($r, $download) { serve_file(ds_dir() . '/' . basename($r['path']), $r['file_name'], ['download' => $download]); }

// Public, no login: api.php?m=share&t=<token> = one file, &f=<token> = a folder (unguessable tokens)
function handle_share() {
  if (isset($_GET['f'])) ds_share_folder();
  $t = preg_replace('/[^a-f0-9]/', '', (string)($_GET['t'] ?? ''));
  $r = strlen($t) >= 20 ? row('SELECT * FROM datasheets WHERE token=?', [$t]) : null;
  if (!$r) { http_response_code(404); header('Content-Type: text/plain'); echo 'This link is no longer available.'; exit; }
  ds_serve($r, !empty($_GET['dl']));
}

/* A shared folder: a page with everything in it and below it, as it is now (files added later show too). &i=<file id> opens one of its
   files (&dl=1 downloads it), &zip=1 downloads them all. Only files inside the shared folder are ever served. */
function ds_share_folder() {
  if (session_status() === PHP_SESSION_ACTIVE) session_write_close(); /* a long download must not hold up the visitor's other requests */
  header('X-Robots-Tag: noindex, nofollow');
  $t = is_string($_GET['f']) ? preg_replace('/[^a-f0-9]/', '', $_GET['f']) : '';
  $f = strlen($t) >= 20 ? row('SELECT * FROM ds_folders WHERE token=?', [$t]) : null;
  if (!$f) ds_share_page('Link not available', '<h1>This link is no longer available</h1><p>Please ask us for a new one.</p>', 404);
  $sub = ds_subtree([$f['id']]);
  if (isset($_GET['i'])) {
    $r = row('SELECT * FROM datasheets WHERE id=? AND folder_id IN (' . ds_in($sub) . ')', [(int)$_GET['i']]);
    if (!$r) ds_share_page('File not available', '<h1>This file is no longer here</h1><p>Go back to the folder to see the files in it now.</p>', 404);
    ds_serve($r, !empty($_GET['dl']));
  }
  $files = rows('SELECT id,folder_id,file_name,size FROM datasheets WHERE folder_id IN (' . ds_in($sub) . ') ORDER BY file_name COLLATE NOCASE');
  $total = array_sum(array_column($files, 'size'));
  if (!empty($_GET['zip'])) {
    @set_time_limit(0);
    $es = ds_zip_entries([], [(int)$f['id']]);
    if (!$es || array_sum(array_column($es, 2)) > DS_ZIP_MAX) ds_share_page('Download not available', '<h1>These files cannot be downloaded together</h1><p>Please open them one by one.</p>', $es ? 413 : 404);
    ds_zip_send($es, ds_zip_name($f));
  }
  $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); $url = 'api.php?m=share&amp;f=' . $t; $n = count($files);
  $size = fn($b) => $b > 1048576 ? number_format($b / 1048576, 1) . ' MB' : max(1, (int)round($b / 1024)) . ' KB';
  $by = []; foreach ($files as $r) $by[(int)$r['folder_id']][] = $r;
  $kids = []; foreach (rows('SELECT id,parent_id,name FROM ds_folders WHERE id IN (' . ds_in($sub) . ') ORDER BY name COLLATE NOCASE') as $d) $kids[(int)$d['parent_id']][] = $d;
  $list = function ($id, $path) use (&$list, $by, $kids, $e, $size, $url) {
    $h = '';
    if (!empty($by[$id])) {
      if ($path !== '') $h .= '<h2>' . $e($path) . '</h2>';
      foreach ($by[$id] as $r) $h .= '<a class="r" href="' . $url . '&amp;i=' . (int)$r['id'] . '" target="_blank" rel="noopener"><span class="t">' . $e(strtoupper(substr(pathinfo($r['file_name'], PATHINFO_EXTENSION), 0, 4))) . '</span><span class="n"><b>' . $e($r['file_name']) . '</b><small>' . $size($r['size']) . '</small></span><span class="o">Open</span></a>';
    }
    foreach ($kids[$id] ?? [] as $d) $h .= $list((int)$d['id'], ($path === '' ? '' : $path . ' › ') . $d['name']);
    return $h;
  };
  ds_share_page($f['name'], '<h1>' . $e($f['name']) . '</h1><p>' . ($n ? $n . ' file' . ($n === 1 ? '' : 's') . ' · ' . $size($total) : 'There are no files here yet.') . '</p>' . $list((int)$f['id'], '')
    . ($n > 1 && $total <= DS_ZIP_MAX ? '<a class="z" href="' . $url . '&amp;zip=1">Download all</a>' : ''));
}
function ds_share_page($title, $inner, $code = 200) {
  $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); $co = trim((string)(settings()['company']['name'] ?? '')) ?: 'Shared files';
  http_response_code($code); header_remove('Content-Type'); header('Content-Type: text/html; charset=utf-8');
  header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");
  echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>' . $e($title) . ' · ' . $e($co) . '</title><style>'
    . '*{box-sizing:border-box}body{margin:0;background:#f4f7fb;font:16px/1.45 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Arial,sans-serif;color:#14253d;-webkit-text-size-adjust:100%}'
    . 'header{background:#fff;border-bottom:1px solid #e0e6ee}header div,main{max-width:640px;margin:0 auto;padding:16px}header div{display:flex;align-items:center;gap:12px;font-weight:600}header img{height:42px;border-radius:6px}'
    . 'h1{font-size:23px;line-height:1.25;margin:8px 0 2px;overflow-wrap:anywhere}p{margin:0 0 16px;color:#5a6b82;font-size:15px}h2{font-size:15px;margin:22px 0 8px;color:#44546b;overflow-wrap:anywhere}'
    . '.r{display:flex;align-items:center;gap:12px;background:#fff;border:1px solid #dfe6ee;border-radius:12px;padding:13px;margin:0 0 10px;color:inherit;text-decoration:none}.r:hover{border-color:#9db4cf}.n{flex:1;min-width:0}.n b{display:block;font-weight:600;overflow-wrap:anywhere}.n small{color:#5a6b82;font-size:14px}'
    . '.t{min-width:42px;text-align:center;font-size:12px;font-weight:700;color:#44546b;background:#f1f5fa;border:1px solid #d5dee9;border-radius:6px;padding:6px 4px}.o{color:#12609f;font-weight:600}'
    . '.z{display:block;margin-top:18px;background:#12365f;color:#fff;text-align:center;text-decoration:none;font-weight:600;border-radius:12px;padding:14px}a:focus-visible{outline:3px solid #7fb2e5;outline-offset:2px}'
    . '</style></head><body><header><div><img src="assets/logo.png" alt=""><span>' . $e($co) . '</span></div></header><main>' . $inner . '</main></body></html>';
  exit;
}

function ds_ids($v) { return array_values(array_unique(array_filter(array_map('intval', is_array($v) ? $v : preg_split('/[,\s]+/', (string)$v)), fn($x) => $x > 0))); }
function ds_in(array $ids) { return $ids ? implode(',', array_map('intval', $ids)) : '0'; }
function ds_fid($v) { $v = (int)$v; return $v > 0 ? $v : null; }
function ds_folder($id) { return row('SELECT * FROM ds_folders WHERE id=?', [(int)$id]); }
function ds_name($v) {
  $n = trim((string)$v);
  if ($n === '' || mb_strlen($n) > 80) fail('Names must be 1 to 80 characters');
  if (strpbrk($n, '/\\') !== false) fail('Names cannot contain / or \\');
  if ($n === '.' || $n === '..' || preg_match('/[\x00-\x1f\x7f]/', $n)) fail('That name is not allowed');
  return $n;
}
// ids of the given folders and everything below them
function ds_subtree(array $ids) {
  $all = []; $todo = array_map('intval', $ids);
  while ($todo) {
    $todo = array_values(array_diff($todo, $all)); if (!$todo) break;
    $all = array_merge($all, $todo);
    $todo = array_map('intval', array_column(rows('SELECT id FROM ds_folders WHERE parent_id IN (' . ds_in($todo) . ')'), 'id'));
  }
  return $all;
}
function ds_path($id) {
  $p = []; $n = 0;
  while ($id && $n++ < 50) { $f = ds_folder($id); if (!$f) break; array_unshift($p, $f['name']); $id = $f['parent_id']; }
  return implode(' / ', $p);
}
function ds_folder_clash($parent, $name, $skip = 0) {
  return (bool)row('SELECT 1 FROM ds_folders WHERE COALESCE(parent_id,0)=' . (int)$parent . ' AND name=? COLLATE NOCASE AND id<>' . (int)$skip, [$name]);
}
function ds_file_clash($folder, $name, $skip = 0) {
  return row('SELECT id FROM datasheets WHERE COALESCE(folder_id,0)=' . (int)$folder . ' AND file_name=? COLLATE NOCASE AND id<>' . (int)$skip, [$name]);
}
// one file to the Recycle bin (asks for its folder to be restored first when it is deleted on its own)
function ds_trash_file($r, $label, $needParent = true) {
  $needs = [];
  if ($needParent && $r['folder_id'] && ($pf = ds_folder($r['folder_id']))) $needs[] = ['ds_folders', $pf['id'], 'the folder "' . $pf['name'] . '"'];
  trash_put('Datasheet', $label, [['datasheets', 'id=?', [$r['id']]]], $needs);
  q('DELETE FROM datasheets WHERE id=?', [$r['id']]);
}

// ZIP entries: [zip path, file path on disk, size, dos time]
function ds_zip_entries(array $fileIds, array $folderIds) {
  $out = []; $used = [];
  $add = function ($path, $r) use (&$out, &$used) {
    $path = implode('/', array_map(fn($s) => preg_replace('/[:*?"<>|]/', '_', $s), explode('/', $path)));
    $p = ds_dir() . '/' . basename($r['path']); if (!is_file($p)) return;
    $ext = pathinfo($path, PATHINFO_EXTENSION); $base = $ext === '' ? $path : substr($path, 0, -(strlen($ext) + 1)); $n = $path; $k = 2;
    while (isset($used[mb_strtolower($n)])) $n = $base . ' (' . $k++ . ')' . ($ext === '' ? '' : ".$ext");
    $used[mb_strtolower($n)] = 1;
    $t = strtotime($r['updated'] ?: ($r['created'] ?: 'now')) ?: time(); $t = max($t, 315532800);
    $dt = ((date('Y', $t) - 1980) << 25) | (date('n', $t) << 21) | (date('j', $t) << 16) | (date('G', $t) << 11) | ((int)date('i', $t) << 5) | ((int)date('s', $t) >> 1);
    $out[] = [$n, $p, filesize($p), $dt];
  };
  $walk = function ($fid, $prefix) use (&$walk, $add) {
    foreach (rows('SELECT * FROM datasheets WHERE folder_id=? ORDER BY file_name COLLATE NOCASE', [$fid]) as $r) $add($prefix . $r['file_name'], $r);
    foreach (rows('SELECT * FROM ds_folders WHERE parent_id=? ORDER BY name COLLATE NOCASE', [$fid]) as $f) $walk($f['id'], $prefix . $f['name'] . '/');
  };
  foreach ($folderIds as $id) if ($f = ds_folder($id)) $walk($f['id'], $f['name'] . '/');
  $inside = $folderIds ? ds_subtree($folderIds) : [];
  if ($fileIds) foreach (rows('SELECT * FROM datasheets WHERE id IN (' . ds_in($fileIds) . ') ORDER BY file_name COLLATE NOCASE') as $r) { if ($r['folder_id'] && in_array((int)$r['folder_id'], $inside)) continue; $add($r['file_name'], $r); }
  return $out;
}

/* streams the entries of ds_zip_entries() as one stored (uncompressed) ZIP, then ends the request */
function ds_zip_send(array $es, $fn) {
  $len = 22; foreach ($es as $e) $len += 30 + strlen($e[0]) + $e[2] + 46 + strlen($e[0]);
  if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
  while (ob_get_level()) ob_end_clean();
  header_remove('Content-Type'); header('Content-Type: application/zip'); header('Content-Length: ' . $len);
  header('Content-Disposition: attachment; filename="' . $fn . '"'); header('X-Content-Type-Options: nosniff');
  $off = 0; $cd = '';
  foreach ($es as [$n, $p, $size, $dt]) {
    $crc = hexdec(hash_file('crc32b', $p)); $size = filesize($p);
    $h = pack('VvvvVVVVvv', 0x04034b50, 20, 0x0800, 0, $dt, $crc, $size, $size, strlen($n), 0) . $n;
    $cd .= pack('VvvvvVVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, 0, $dt, $crc, $size, $size, strlen($n), 0, 0, 0, 0, 0, $off) . $n;
    echo $h; readfile($p); $off += strlen($h) + $size;
  }
  echo $cd . pack('VvvvvVVv', 0x06054b50, 0, 0, count($es), count($es), strlen($cd), $off, 0);
  exit;
}
function ds_zip_name($folder) { return preg_replace('/[^\w\- .()]+/u', '_', $folder['name']) . '.zip'; }

function handle_folder($a) {
  $in = body();
  need('folder', in_array($a, ['folder_new', 'folder_rename', 'folder_unlink', 'upload', 'rename', 'move', 'delete']));
  switch ($a) {
    case 'list':
      out(['folders' => rows('SELECT id,parent_id,name,created,user,token FROM ds_folders ORDER BY name COLLATE NOCASE'),
        'items' => rows('SELECT id,folder_id,title,file_name,size,token,created,updated,user,brand,model,notes FROM datasheets ORDER BY title COLLATE NOCASE'),
        'marks' => rows('SELECT kind,item_id,star,used FROM ds_marks WHERE user_id=?', [uid()])]);
    case 'get':
      $r = row('SELECT * FROM datasheets WHERE id=?', [(int)($_GET['id'] ?? 0)]); if (!$r) fail('Not found', 404);
      ds_serve($r, !empty($_GET['dl']));
    case 'folder_new':
      $parent = ds_fid($in['parent_id'] ?? 0); $name = ds_name($in['name'] ?? '');
      if ($parent && !ds_folder($parent)) fail('Folder not found', 404);
      if (ds_folder_clash($parent, $name)) fail('A folder with this name is already here', 409);
      q('INSERT INTO ds_folders(parent_id,name,user) VALUES(?,?,?)', [$parent, $name, $_SESSION['name'] ?? '']);
      $id = (int)db()->lastInsertId(); audit('create', 'ds_folder', $id, $name); out(['id' => $id]);
    case 'folder_rename':
      $f = ds_folder($in['id'] ?? 0); if (!$f) fail('Folder not found', 404);
      $name = ds_name($in['name'] ?? '');
      if (ds_folder_clash($f['parent_id'], $name, $f['id'])) fail('A folder with this name is already here', 409);
      q('UPDATE ds_folders SET name=? WHERE id=?', [$name, $f['id']]); audit('update', 'ds_folder', $f['id'], $name); out(['ok' => true]);
    /* the folder's public link: made the first time somebody shares it (like the file links, anyone who can open the Folder page may) */
    case 'folder_link':
      if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fail('POST only', 405);
      $f = ds_folder($in['id'] ?? 0); if (!$f) fail('Folder not found', 404);
      if ((string)$f['token'] === '') {
        q("UPDATE ds_folders SET token=? WHERE id=? AND COALESCE(token,'')=''", [bin2hex(random_bytes(12)), $f['id']]);
        $f = ds_folder($f['id']); audit('share', 'ds_folder', $f['id'], $f['name']);
      }
      out(['token' => $f['token']]);
    case 'folder_unlink':
      $f = ds_folder($in['id'] ?? 0); if (!$f) fail('Folder not found', 404);
      q('UPDATE ds_folders SET token=NULL WHERE id=?', [$f['id']]); audit('unshare', 'ds_folder', $f['id'], $f['name']); out(['ok' => true]);
    /* a person's own marks: star on / off, and "I opened or shared this file" (the Starred and Recent rows of the page) */
    case 'star': case 'used':
      if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fail('POST only', 405);
      $k = ($in['kind'] ?? '') === 'd' && $a === 'star' ? 'd' : 'f'; $id = (int)($in['id'] ?? 0);
      if (!($k === 'd' ? ds_folder($id) : row('SELECT id FROM datasheets WHERE id=?', [$id]))) fail('Not found', 404);
      $col = $a; $v = $a === 'star' ? (empty($in['on']) ? 0 : 1) : (int)round(microtime(true) * 1000);
      q("INSERT INTO ds_marks(user_id,kind,item_id,$col) VALUES(?,?,?,?) ON CONFLICT(user_id,kind,item_id) DO UPDATE SET $col=excluded.$col", [uid(), $k, $id, $v]);
      /* only the last 30 used files are kept, and no empty marks */
      q("UPDATE ds_marks SET used=0 WHERE user_id=? AND used>0 AND used NOT IN (SELECT used FROM ds_marks WHERE user_id=? ORDER BY used DESC LIMIT 30)", [uid(), uid()]);
      q('DELETE FROM ds_marks WHERE user_id=? AND star=0 AND used=0', [uid()]);
      out(['ok' => true]);
    case 'upload':
      $folder = ds_fid($_POST['folder_id'] ?? 0); if ($folder && !ds_folder($folder)) fail('Folder not found', 404);
      $fl = $_FILES['file'] ?? null; if (!$fl || $fl['error'] !== UPLOAD_ERR_OK) fail(ds_upload_err($fl['error'] ?? UPLOAD_ERR_NO_FILE));
      $ext = sec_upload($fl, ['image', 'pdf', 'office'], 25);
      $fname = basename(str_replace('\\', '/', (string)$fl['name']));
      $name = 'ds-' . bin2hex(random_bytes(10)) . '.' . $ext;
      if (!move_uploaded_file($fl['tmp_name'], ds_dir() . "/$name")) fail('Could not save file', 500);
      /* a new version takes over the link of the old one, so links already sent open the new file; the old one gets a new link of its own */
      $replaced = false; $token = bin2hex(random_bytes(12));
      if ($old = ds_file_clash($folder, $fname)) {
        $o = row('SELECT * FROM datasheets WHERE id=?', [$old['id']]);
        if ((string)$o['token'] !== '') { q('UPDATE datasheets SET token=? WHERE id=?', [$token, $o['id']]); $token = $o['token']; }
        ds_trash_file($o, $o['file_name'] . ' (replaced by a new version)'); $replaced = true;
      }
      q('INSERT INTO datasheets(folder_id,category,title,brand,model,notes,file_name,path,size,available,avail_note,token,user) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)',
        [$folder, '', pathinfo($fname, PATHINFO_FILENAME), '', '', '', $fname, $name, $fl['size'], 1, '', $token, $_SESSION['name'] ?? '']);
      $id = (int)db()->lastInsertId();
      if ($old) q("UPDATE ds_marks SET item_id=? WHERE kind='f' AND item_id=?", [$id, $old['id']]); /* people's stars go to the new version */
      audit('upload', 'datasheet', $id, $fname); out(['id' => $id, 'replaced' => $replaced]);
    case 'rename':
      $r = row('SELECT * FROM datasheets WHERE id=?', [(int)($in['id'] ?? 0)]); if (!$r) fail('Not found', 404);
      $name = ds_name($in['name'] ?? ''); $oe = pathinfo($r['file_name'], PATHINFO_EXTENSION);
      if ($oe !== '' && strcasecmp(pathinfo($name, PATHINFO_EXTENSION), $oe) !== 0) $name .= ".$oe";
      if (ds_file_clash($r['folder_id'], $name, $r['id'])) fail('A file with this name is already here', 409);
      q('UPDATE datasheets SET file_name=?, title=?, updated=CURRENT_TIMESTAMP WHERE id=?', [$name, pathinfo($name, PATHINFO_FILENAME), $r['id']]);
      audit('update', 'datasheet', $r['id'], $name); out(['ok' => true]);
    case 'move':
      $files = ds_ids($in['files'] ?? []); $folders = ds_ids($in['folders'] ?? []); $to = ds_fid($in['to'] ?? 0);
      if (!$files && !$folders) fail('Nothing selected');
      if ($to && !ds_folder($to)) fail('Folder not found', 404);
      $sub = ds_subtree($folders);
      if ($to && in_array($to, $sub)) fail('A folder cannot go inside itself');
      $fr = $files ? rows('SELECT * FROM datasheets WHERE id IN (' . ds_in($files) . ')') : [];
      $fr = array_values(array_filter($fr, fn($r) => !($r['folder_id'] && in_array((int)$r['folder_id'], $sub))));
      $dr = $folders ? rows('SELECT * FROM ds_folders WHERE id IN (' . ds_in($folders) . ')') : [];
      $bad = []; $seen = [];
      foreach ($fr as $r) { $k = 'f:' . mb_strtolower($r['file_name']); if (isset($seen[$k]) || ds_file_clash($to, $r['file_name'], $r['id'])) $bad[] = $r['file_name']; $seen[$k] = 1; }
      foreach ($dr as $f) { $k = 'd:' . mb_strtolower($f['name']); if (isset($seen[$k]) || ds_folder_clash($to, $f['name'], $f['id'])) $bad[] = $f['name']; $seen[$k] = 1; }
      if ($bad) fail('Already in the destination: ' . implode(', ', array_unique($bad)), 409);
      $db = db(); $db->beginTransaction();
      try {
        foreach ($fr as $r) { q('UPDATE datasheets SET folder_id=?, updated=CURRENT_TIMESTAMP WHERE id=?', [$to, $r['id']]); audit('move', 'datasheet', $r['id'], $r['file_name']); }
        foreach ($dr as $f) { q('UPDATE ds_folders SET parent_id=? WHERE id=?', [$to, $f['id']]); audit('move', 'ds_folder', $f['id'], $f['name']); }
        $db->commit();
      } catch (Throwable $e) { $db->rollBack(); fail('Could not move: ' . $e->getMessage(), 500); }
      out(['ok' => true]);
    case 'delete':
      $files = ds_ids($in['files'] ?? []); $folders = ds_ids($in['folders'] ?? []);
      if (!$files && !$folders) fail('Nothing selected');
      // a selected folder that sits inside another selected folder goes with its parent
      $top = [];
      foreach ($folders as $id) {
        $f = ds_folder($id); if (!$f) continue; $inner = false; $p = $f['parent_id']; $n = 0;
        while ($p && $n++ < 50) { if (in_array((int)$p, $folders)) { $inner = true; break; } $pf = ds_folder($p); $p = $pf ? $pf['parent_id'] : null; }
        if (!$inner) $top[] = $f;
      }
      foreach ($top as $f) {
        $sub = ds_in(ds_subtree([$f['id']])); $needs = [];
        if ($f['parent_id'] && ($pf = ds_folder($f['parent_id']))) $needs[] = ['ds_folders', $pf['id'], 'the folder "' . $pf['name'] . '"'];
        trash_put('Folder', ds_path($f['id']), [['ds_folders', "id IN ($sub)", []], ['datasheets', "folder_id IN ($sub)", []]], $needs);
        foreach (rows("SELECT id,file_name FROM datasheets WHERE folder_id IN ($sub)") as $r) audit('delete', 'datasheet', $r['id'], $r['file_name']);
        q("DELETE FROM datasheets WHERE folder_id IN ($sub)"); q("DELETE FROM ds_folders WHERE id IN ($sub)");
        audit('delete', 'ds_folder', $f['id'], $f['name']);
      }
      foreach ($files as $id) {
        $r = row('SELECT * FROM datasheets WHERE id=?', [$id]); if (!$r) continue;
        ds_trash_file($r, $r['title']); audit('delete', 'datasheet', $r['id'], $r['title']);
      }
      out(['ok' => true]);
    case 'zip':
      @set_time_limit(0);
      $files = ds_ids($_GET['files'] ?? ''); $folders = ds_ids($_GET['folders'] ?? '');
      $es = ds_zip_entries($files, $folders); if (!$es) fail('Nothing to download', 404);
      $total = array_sum(array_column($es, 2)); if ($total > DS_ZIP_MAX) fail('Too much to download at once — select fewer files', 413);
      $one = (count($folders) === 1 && !$files) ? ds_folder($folders[0]) : null;
      $fn = $one ? ds_zip_name($one) : 'Files ' . date('Y-m-d') . '.zip';
      audit('download', 'datasheet', null, count($es) . ' file(s)');
      ds_zip_send($es, $fn);
  }
  fail('Unknown action', 404);
}
