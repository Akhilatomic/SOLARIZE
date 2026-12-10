<?php
// A tiny mail server stand-in for the API tests (the CRM talks plain TCP to a mail server on 127.0.0.1, see mail_plain()).
// IMAP on PORT, SMTP on PORT+1. Folders are directories under DIR (default: a new temp folder): DIR/INBOX/<uid>.eml, DIR/Sent/<uid>.eml.
// - LOGIN / SMTP AUTH: any password except "wrong";
// - SMTP: RCPT TO an address starting with "reject" gets "550 5.1.1 ... No such user"; each accepted message is saved as DIR/smtp/<n>.eml
//   and answered "250 2.0.0 Ok: queued as FAKE<n>";
// - IMAP: LIST, SELECT / EXAMINE, STATUS, UID SEARCH (only "UID n:*" and a search for mail-server senders are understood: then only
//   messages from mailer-daemon / postmaster or with a delivery-status Content-Type are returned), UID FETCH (headers, BODY[] with or
//   without <0.N>), APPEND, UID STORE. The tests write INBOX messages straight into DIR/INBOX.
// Usage: php tests/fake_imap.php PORT [DIR] — prints "ready" once both ports listen; serves until killed.
$port = (int)($argv[1] ?? 14399); $dir = rtrim((string)($argv[2] ?? ''), '/\\');
if ($dir === '') { $dir = sys_get_temp_dir() . '/fakemail_' . getmypid(); }
foreach (['INBOX', 'Sent', 'smtp'] as $d) if (!is_dir("$dir/$d")) mkdir("$dir/$d", 0777, true);
$imap = @stream_socket_server("tcp://127.0.0.1:$port", $en, $es); $smtp = @stream_socket_server('tcp://127.0.0.1:' . ($port + 1), $en2, $es2);
if (!$imap || !$smtp) { fwrite(STDERR, "listen failed: $es $es2\n"); exit(1); }
echo "ready\n"; fflush(STDOUT);

function box_uids($dir, $box) { $u = []; foreach (glob("$dir/$box/*.eml") ?: [] as $f) $u[] = (int)basename($f, '.eml'); sort($u); return $u; }
function box_raw($dir, $box, $uid) { return (string)@file_get_contents("$dir/$box/$uid.eml"); }
function uid_set($s, $all) { $o = [];
  foreach (explode(',', $s) as $p) { if (strpos($p, ':') !== false) { [$a, $b] = explode(':', $p); $a = (int)$a; $b = $b === '*' ? PHP_INT_MAX : (int)$b; foreach ($all as $u) if ($u >= min($a, $b) && $u <= max($a, $b)) $o[] = $u; } else $o[] = (int)$p; }
  return array_values(array_unique(array_intersect($o, $all))); }
function imap_serve($c, $dir) {
  $box = 'INBOX'; fwrite($c, "* OK fake IMAP ready\r\n");
  while (($l = fgets($c)) !== false) {
    $l = rtrim($l, "\r\n"); $p = explode(' ', $l, 3); $tag = $p[0]; $cmd = strtoupper($p[1] ?? ''); $rest = $p[2] ?? '';
    if ($cmd === 'UID') { [$sub, $args] = array_pad(explode(' ', $rest, 2), 2, ''); $cmd = 'UID ' . strtoupper($sub); $rest = $args; }
    if ($cmd === 'LOGIN') fwrite($c, strpos($l, '"wrong"') === false ? "$tag OK LOGIN completed\r\n" : "$tag NO [AUTHENTICATIONFAILED] Invalid credentials\r\n");
    elseif ($cmd === 'CAPABILITY') fwrite($c, "* CAPABILITY IMAP4rev1 MOVE\r\n$tag OK CAPABILITY completed\r\n");
    elseif ($cmd === 'LIST') fwrite($c, "* LIST (\\HasNoChildren) \".\" \"INBOX\"\r\n* LIST (\\HasNoChildren \\Sent) \".\" \"Sent\"\r\n$tag OK LIST completed\r\n");
    elseif ($cmd === 'STATUS') fwrite($c, "* STATUS \"INBOX\" (UNSEEN 2 MESSAGES " . count(box_uids($dir, 'INBOX')) . ")\r\n$tag OK STATUS completed\r\n");
    elseif ($cmd === 'SELECT' || $cmd === 'EXAMINE') { $box = trim($rest, '"') === 'Sent' ? 'Sent' : 'INBOX'; fwrite($c, '* ' . count(box_uids($dir, $box)) . " EXISTS\r\n* OK [UIDVALIDITY 1]\r\n$tag OK [READ-WRITE] done\r\n"); }
    elseif ($cmd === 'UID SEARCH') { $all = box_uids($dir, $box); $from = preg_match('/\bUID (\d+):\*/i', $rest, $m) ? (int)$m[1] : 0;
      $hit = array_values(array_filter($all, fn($u) => $u >= $from)); if (!$hit && $from && $all) $hit = [max($all)]; // IMAP: n:* always includes the last message
      if (stripos($rest, 'mailer-daemon') !== false) $hit = array_values(array_filter($hit, function ($u) use ($dir, $box) { [$h] = explode("\r\n\r\n", box_raw($dir, $box, $u) . "\r\n\r\n", 2);
        return preg_match('/^From:[^\n]*(mailer-daemon|postmaster)/im', $h) || preg_match('/^Content-Type:[^\n]*delivery-status/im', $h); }));
      fwrite($c, '* SEARCH' . ($hit ? ' ' . implode(' ', $hit) : '') . "\r\n$tag OK SEARCH completed\r\n"); }
    elseif ($cmd === 'UID FETCH') { [$set, $items] = array_pad(explode(' ', $rest, 2), 2, ''); $all = box_uids($dir, $box);
      foreach (uid_set($set, $all) as $u) { $raw = box_raw($dir, $box, $u); [$h] = explode("\r\n\r\n", $raw . "\r\n\r\n", 2);
        $data = stripos($items, 'HEADER.FIELDS') !== false ? $h . "\r\n\r\n" : (preg_match('/BODY\.PEEK\[\]<0\.(\d+)>/i', $items, $m) ? substr($raw, 0, (int)$m[1]) : $raw);
        $seq = array_search($u, $all) + 1;
        fwrite($c, "* $seq FETCH (UID $u FLAGS (\\Seen) RFC822.SIZE " . strlen($raw) . ' INTERNALDATE "09-Dec-2026 10:00:00 +0530" BODYSTRUCTURE ("text" "plain" NIL NIL NIL "7bit" 10 1) BODY[] {' . strlen($data) . "}\r\n$data)\r\n"); }
      fwrite($c, "$tag OK FETCH completed\r\n"); }
    elseif ($cmd === 'APPEND' && preg_match('/^"?([^" ]+)"?.*\{(\d+)\}$/', $rest, $m)) { fwrite($c, "+ Ready for literal data\r\n"); $n = (int)$m[2]; $d = '';
      while (strlen($d) < $n) { $x = fread($c, $n - strlen($d)); if ($x === false || $x === '') break; $d .= $x; } fgets($c);
      $b = $m[1] === 'Sent' ? 'Sent' : 'INBOX'; $nx = (max(box_uids($dir, $b) ?: [0]) + 1); file_put_contents("$dir/$b/$nx.eml", $d); fwrite($c, "$tag OK [APPENDUID 1 $nx] APPEND completed\r\n"); }
    elseif ($cmd === 'LOGOUT') { fwrite($c, "* BYE logging out\r\n$tag OK LOGOUT completed\r\n"); break; }
    else fwrite($c, "$tag OK done\r\n");
  }
}
function smtp_serve($c, $dir) {
  fwrite($c, "220 fake ESMTP\r\n"); $st = '';
  while (($l = fgets($c)) !== false) { $t = rtrim($l, "\r\n"); $u = strtoupper($t);
    if ($st === 'user') { $st = 'pass'; fwrite($c, "334 UGFzc3dvcmQ6\r\n"); continue; }
    if ($st === 'pass') { $st = ''; fwrite($c, base64_decode($t) === 'wrong' ? "535 5.7.8 Authentication failed\r\n" : "235 2.7.0 Authentication successful\r\n"); continue; }
    if (strpos($u, 'EHLO') === 0) fwrite($c, "250-fake.local\r\n250-PIPELINING\r\n250 AUTH PLAIN LOGIN\r\n");
    elseif ($u === 'AUTH LOGIN') { $st = 'user'; fwrite($c, "334 VXNlcm5hbWU6\r\n"); }
    elseif (strpos($u, 'MAIL FROM') === 0) fwrite($c, "250 2.1.0 Ok\r\n");
    elseif (strpos($u, 'RCPT TO') === 0) fwrite($c, preg_match('/<reject/i', $t) ? '550 5.1.1 <' . trim(substr($t, 8), ' <>') . ">: Recipient address rejected: No such user\r\n" : "250 2.1.5 Ok\r\n");
    elseif ($u === 'DATA') { fwrite($c, "354 End data with <CR><LF>.<CR><LF>\r\n"); $m = '';
      while (($x = fgets($c)) !== false && rtrim($x, "\r\n") !== '.') $m .= (strpos($x, '..') === 0 ? substr($x, 1) : $x);
      $n = count(glob("$dir/smtp/*.eml") ?: []) + 1; file_put_contents("$dir/smtp/$n.eml", $m); fwrite($c, "250 2.0.0 Ok: queued as FAKE$n\r\n"); }
    elseif ($u === 'QUIT') { fwrite($c, "221 2.0.0 Bye\r\n"); break; }
    else fwrite($c, "250 Ok\r\n");
  }
}
while (true) {
  $r = [$imap, $smtp]; $w = $e = null; if (!@stream_select($r, $w, $e, 600)) continue;
  foreach ($r as $srv) { $c = @stream_socket_accept($srv, 5); if (!$c) continue; stream_set_timeout($c, 60);
    if ($srv === $imap) imap_serve($c, $dir); else smtp_serve($c, $dir); fclose($c); }
}
