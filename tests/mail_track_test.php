<?php
// Owner's request (2026-12-09): "some report they didn't receive emails from our company — implement email delivery confirmation".
// Every email sent from the CRM is followed: the outgoing server's receipt, bounces found in the sender's inbox (Not delivered /
// Delayed), Delivered after 10 minutes without a bounce, Opened (picture) and Confirmed ("I received this email" page), with bell lines.
// Runs against tests/fake_imap.php (IMAP + SMTP stand-in). Usage: php tests/mail_track_test.php http://localhost:8094 <path to crm.sqlite>
$base = rtrim($argv[1] ?? 'http://localhost:8094', '/');
$dbPath = $argv[2] ?? '';
$pass = 0; $fail = 0;
function chk($ok, $label) { global $pass, $fail; if ($ok) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label\n"; } }
function actor($name) { return ['jar' => sys_get_temp_dir() . '/mtjar_' . $name . '_' . getmypid() . '.txt']; }
function call($who, $m, $a, $body = null, $qs = '') {
  global $base;
  $ch = curl_init("$base/api.php?m=$m&a=$a$qs");
  $h = ['X-Solarize: 1'];
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $who['jar'], CURLOPT_COOKIEFILE => $who['jar'], CURLOPT_TIMEOUT => 60]);
  if ($body !== null) { curl_setopt($ch, CURLOPT_POST, true); $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
  curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
  $txt = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  $j = json_decode((string)$txt, true); if (!is_array($j)) $j = ['_text' => $txt];
  $j['_code'] = $code; return $j;
}
// email send is a form post: data = JSON
function send($who, $data, $acct = 0) {
  global $base;
  $ch = curl_init("$base/api.php?m=mail&a=send" . ($acct ? "&acct=$acct" : ''));
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $who['jar'], CURLOPT_COOKIEFILE => $who['jar'], CURLOPT_TIMEOUT => 60, CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => ['X-Solarize: 1'], CURLOPT_POSTFIELDS => ['data' => json_encode($data)]]);
  $txt = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  $j = json_decode((string)$txt, true); if (!is_array($j)) $j = ['_text' => $txt]; $j['_code'] = $code; return $j;
}
// a public page (no cookies): [code, body, content-type]
function pub($url, $post = null) {
  $ch = curl_init($url); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
  if ($post !== null) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, $post); }
  $txt = curl_exec($ch); $r = [curl_getinfo($ch, CURLINFO_HTTP_CODE), (string)$txt, (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE)]; curl_close($ch); return $r;
}
// every base64 part of a message, decoded, plus the headers
function eml_text($raw) { $o = explode("\r\n\r\n", $raw, 2)[0];
  if (preg_match_all('/Content-Transfer-Encoding: base64\r\n\r\n([A-Za-z0-9+\/=\r\n]+)/', $raw, $m)) foreach ($m[1] as $b) $o .= "\n" . base64_decode(preg_replace('/\s+/', '', $b));
  return $o; }
function msgid_of($raw) { return preg_match('/^Message-ID:\s*(<[^>]+>)/mi', $raw, $m) ? $m[1] : ''; }
function newest($dir) { $f = glob("$dir/*.eml") ?: []; usort($f, fn($a, $b) => (int)basename($a, '.eml') <=> (int)basename($b, '.eml')); return $f ? file_get_contents(end($f)) : ''; }

echo "Email: delivery confirmation\n";
$port = 15000 + getmypid() % 1000; $dir = sys_get_temp_dir() . '/mtmail_' . getmypid(); @mkdir($dir);
$fake = proc_open([PHP_BINARY, __DIR__ . '/fake_imap.php', (string)$port, $dir], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $fp);
$ready = trim((string)fgets($fp[1]));
register_shutdown_function(function () use ($fake) { proc_terminate($fake); });
chk($ready === 'ready', 'stand-in mail server listening (IMAP + SMTP)');
/* the database (for the time-travel steps) exists once the first request has run */
$dbx = function ($sql, $args = []) use ($dbPath) { static $db; $db = $db ?: new PDO('sqlite:' . $dbPath); $s = $db->prepare($sql); $s->execute($args); return $s; };
$srv = ['provider' => 'other', 'imap_host' => '127.0.0.1', 'imap_port' => $port, 'smtp_host' => '127.0.0.1', 'smtp_port' => $port + 1];

$admin = actor('admin'); $pw = 'Sunny2026pass';
$r = call($admin, 'auth', 'setup', ['name' => 'Boss', 'username' => 'boss', 'password' => $pw]);
if ($r['_code'] !== 200) $r = call($admin, 'auth', 'login', ['username' => 'boss', 'password' => $pw]);
chk($r['_code'] === 200, 'admin signed in');
$r = call($admin, 'mail', 'setup', $srv + ['email' => 'boss.mt@jasper.test', 'password' => 'x', 'name' => 'Boss']); $acct = (int)($r['id'] ?? 0);
chk($acct > 0, 'mailbox connected');
chk($dbPath !== '' && is_file($dbPath), 'database reachable for the time-travel steps');
$poll = function () use ($admin, $dbx, $acct) { $dbx('UPDATE mail_accounts SET unread_at=0 WHERE id=?', [$acct]); return call($admin, 'mail', 'unread'); };
$sentList = function () use ($admin, $acct) { $l = call($admin, 'mail', 'list', null, "&folder=Sent&acct=$acct"); $o = []; foreach ($l['items'] ?? [] as $it) $o[$it['subject']] = $it['trk'] ?? null; return $o; };

// 1. sent with delivery confirmation: the receipt, the button and picture go out, the Sent copy has neither
$r = send($admin, ['to' => 'priya@customer.test', 'subject' => 'Quotation 5 kW', 'body' => "Dear Priya,\nPlease find the quotation.", 'track' => 1], $acct);
chk($r['_code'] === 200 && stripos($r['receipt'] ?? '', 'queued as FAKE') !== false, 'the outgoing server\'s receipt comes back (' . ($r['receipt'] ?? '') . ')');
chk(($r['server'] ?? '') === '127.0.0.1' && ($r['to'] ?? []) === ['priya@customer.test'] && (int)($r['track'] ?? 0) === 1, 'the answer names the server, the recipient and that it is tracked');
$out = newest("$dir/smtp"); $txt = eml_text($out); $mid = msgid_of($out);
preg_match('/m=mt&(?:amp;)?a=c&(?:amp;)?k=([a-f0-9]{32})/', $txt, $km); $tok = $km[1] ?? '';
chk(strlen($tok) === 32 && strpos($txt, 'I received this email') !== false, 'the email that went out has the "I received this email" button');
chk(strpos($txt, "m=mt&amp;a=o&amp;k=$tok") !== false, 'and the open picture with the same token');
chk(strpos($txt, "Please let us know this email reached you: $base/api.php?m=mt&a=c&k=$tok") !== false, 'the plain-text part has the link too, at this CRM\'s address');
$copy = newest("$dir/Sent"); $ctxt = eml_text($copy);
chk(msgid_of($copy) === $mid && $mid !== '', 'the Sent copy has the same Message-ID');
chk(strpos($ctxt, 'I received this email') === false && strpos($ctxt, 'm=mt') === false && strpos($ctxt, 'Dear Priya') !== false, 'the Sent copy has neither the button nor the picture (the sender reading it does not count)');
$t = $sentList()['Quotation 5 kW'] ?? null;
chk(($t['st'] ?? '') === 'sent' && stripos($t['receipt'] ?? '', 'queued as') !== false, 'Sent folder: "Sent", with the receipt');

// 2. opened: the picture
[$c, $b, $ct] = pub("$base/api.php?m=mt&a=o&k=$tok");
chk($c === 200 && strpos($ct, 'image/gif') === 0 && strpos($b, 'GIF89a') === 0 && strlen($b) < 100, 'the open picture is a 1×1 GIF');
pub("$base/api.php?m=mt&a=o&k=$tok");
$t = $sentList()['Quotation 5 kW'] ?? null;
chk(($t['st'] ?? '') === 'opened' && (int)$t['opens'] === 2 && !empty($t['opened_at']), 'opened twice → "Opened", 2 opens');
$nOpen = (int)$dbx("SELECT COUNT(*) FROM notifs WHERE kind='mail_open' AND user_id=1")->fetchColumn();
chk($nOpen === 1, 'one bell line for the first open only');
chk(strpos((string)$dbx("SELECT text FROM notifs WHERE kind='mail_open' ORDER BY id DESC LIMIT 1")->fetchColumn(), 'Quotation 5 kW') !== false, 'the bell line names the email');

// 3. confirmed: GET only shows the question (link scanners), POST records it
[$c, $b] = pub("$base/api.php?m=mt&a=c&k=$tok");
chk($c === 200 && strpos($b, 'Did this email reach you?') !== false && strpos($b, 'Quotation 5 kW') !== false && strpos($b, 'method="post"') !== false, 'the confirm page asks, with a button');
chk(($sentList()['Quotation 5 kW']['st'] ?? '') === 'opened', 'just opening the link confirms nothing');
[$c, $b] = pub("$base/api.php?m=mt&a=c", ['k' => $tok]);
chk($c === 200 && strpos($b, 'Thank you!') !== false && strpos($b, 'Boss') !== false, 'pressing the button: "Thank you! Boss … has been told"');
$t = $sentList()['Quotation 5 kW'] ?? null;
chk(($t['st'] ?? '') === 'confirmed' && !empty($t['confirmed_at']), 'Sent folder: "Confirmed"');
pub("$base/api.php?m=mt&a=c", ['k' => $tok]);
chk((int)$dbx("SELECT COUNT(*) FROM notifs WHERE kind='mail_ok' AND user_id=1")->fetchColumn() === 1, 'one "confirmed" bell line, even when pressed twice');
[$c, $b] = pub("$base/api.php?m=mt&a=c&k=$tok");
chk(strpos($b, 'Already confirmed') !== false, 'the link afterwards says it is already confirmed');
[$c, $b] = pub("$base/api.php?m=mt&a=c&k=" . str_repeat('0', 32));
chk($c === 404 && strpos($b, 'no longer valid') !== false, 'an unknown token: "This link is no longer valid"');
[$c, $b, $ct] = pub("$base/api.php?m=mt&a=o&k=" . str_repeat('0', 32));
chk($c === 200 && strpos($ct, 'image/gif') === 0, 'an unknown token still gets a picture (nothing to learn)');
[$c, $b] = pub("$base/api.php?m=mt&a=c&k=<script>");
chk($c === 404 && strpos($b, '<script>') === false, 'nothing from the address is echoed back');

// 4. without delivery confirmation: no button, no picture, opens are not counted
$r = send($admin, ['to' => 'gone@customer.test', 'subject' => 'Site visit', 'body' => 'See you on Monday.', 'track' => 0], $acct);
$out2 = newest("$dir/smtp"); $mid2 = msgid_of($out2);
chk($r['_code'] === 200 && (int)$r['track'] === 0 && strpos(eml_text($out2), 'I received this email') === false && strpos($out2, 'm=mt') === false, 'unticked: the email has no button and no picture');
$tok2 = (string)$dbx('SELECT token FROM mail_sent WHERE msgid=?', [$mid2])->fetchColumn();
pub("$base/api.php?m=mt&a=o&k=$tok2"); [$c] = pub("$base/api.php?m=mt&a=c&k=$tok2");
chk(($sentList()['Site visit']['opens'] ?? -1) === 0 && $c === 404, 'and its token records nothing');

// 5. refused at once by the outgoing server: an error, nothing recorded
$before = (int)$dbx('SELECT COUNT(*) FROM mail_sent')->fetchColumn();
$r = send($admin, ['to' => 'reject.me@customer.test', 'subject' => 'Never', 'body' => 'x', 'track' => 1], $acct);
chk($r['_code'] === 502 && stripos($r['error'] ?? '', 'No such user') !== false, 'a recipient refused by the outgoing server: the error says why');
chk((int)$dbx('SELECT COUNT(*) FROM mail_sent')->fetchColumn() === $before, 'and nothing is recorded as sent');

// 6. a bounce in the inbox: "Not delivered", with the reason in plain words and a bell line
$nid = 0; $put = function ($raw) use ($dir, &$nid) { $u = (max(array_map(fn($f) => (int)basename($f, '.eml'), glob("$dir/INBOX/*.eml") ?: []) ?: [0]) + 1); file_put_contents("$dir/INBOX/$u.eml", str_replace("\n", "\r\n", str_replace("\r\n", "\n", $raw))); return $u; };
$dsn = function ($mid, $rcpt, $action, $status, $diag) { return "From: Mail Delivery Subsystem <mailer-daemon@mail.test>\nTo: boss.mt@jasper.test\nSubject: Delivery Status Notification\nMIME-Version: 1.0\n"
  . "Content-Type: multipart/report; report-type=delivery-status; boundary=\"BB\"\n\n--BB\nContent-Type: text/plain\n\nYour message could not be delivered.\n\n--BB\nContent-Type: message/delivery-status\n\n"
  . "Reporting-MTA: dns; mx.mail.test\n\nFinal-Recipient: rfc822; $rcpt\nAction: $action\nStatus: $status\nDiagnostic-Code: smtp; $diag\n\n--BB\nContent-Type: text/rfc822-headers\n\n"
  . "From: Boss <boss.mt@jasper.test>\nTo: $rcpt\nSubject: x\nMessage-ID: $mid\n\n--BB--\n"; };
$put("From: Priya <priya@customer.test>\nTo: boss.mt@jasper.test\nSubject: Re: Site visit\nIn-Reply-To: $mid2\n\nThanks, see you. (quoting $mid2)\n"); // a person's reply quoting it: not a bounce
$put($dsn('<0000aaaa1111bbbb2222cccc@jasper.test>', 'someone@else.test', 'failed', '5.1.1', '550 5.1.1 unknown')); // a bounce about another email
$put($dsn($mid2, 'gone@customer.test', 'failed', '5.1.1', "550-5.1.1 The email account that you tried to reach does not exist.\n 550 5.1.1 Please try double-checking the recipient's email address"));
$poll();
$t = $sentList()['Site visit'] ?? null;
chk(($t['st'] ?? '') === 'failed', 'the bounce makes it "Not delivered"');
chk(($t['bounce'][0]['rcpt'] ?? '') === 'gone@customer.test' && stripos($t['bounce'][0]['why'] ?? '', 'does not exist') !== false && ($t['bounce'][0]['code'] ?? '') === '5.1.1', 'with who and why in plain words ("This address does not exist…")');
chk(stripos($t['bounce'][0]['diag'] ?? '', 'tried to reach does not exist') !== false, 'and the server\'s own words, folded lines joined');
chk(($sentList()['Quotation 5 kW']['st'] ?? '') === 'confirmed', 'the other emails are untouched by it');
$nf = $dbx("SELECT text FROM notifs WHERE kind='mail_fail' AND user_id=1")->fetchAll(PDO::FETCH_COLUMN);
chk(count($nf) === 1 && strpos($nf[0], 'Site visit') !== false && strpos($nf[0], 'gone@customer.test') !== false && strpos($nf[0], 'does not exist') !== false, 'one "not delivered" bell line: email, address, reason');
$bu = (int)$dbx('SELECT bounce_uid FROM mail_accounts WHERE id=?', [$acct])->fetchColumn();
$poll();
chk((int)$dbx("SELECT COUNT(*) FROM notifs WHERE kind='mail_fail'")->fetchColumn() === 1 && $bu === 3, 'the inbox is read from where it left off (no second bell line)');

// 7. delayed, then failed: the failure replaces the delay
$r = send($admin, ['to' => 'slow@customer.test', 'subject' => 'Agreement', 'body' => 'x', 'track' => 1], $acct); $mid3 = msgid_of(newest("$dir/smtp"));
$put($dsn($mid3, 'slow@customer.test', 'delayed', '4.4.7', '421 4.4.7 Temporary failure, will retry')); $poll();
$t = $sentList()['Agreement'] ?? null;
chk(($t['st'] ?? '') === 'delayed' && stripos($t['bounce'][0]['why'] ?? '', 'keeps trying') !== false, 'a delay notice: "Delayed — your mail server keeps trying"');
chk((int)$dbx("SELECT COUNT(*) FROM notifs WHERE kind='mail_fail'")->fetchColumn() === 1, 'a delay rings no bell');
$put($dsn($mid3, 'slow@customer.test', 'failed', '5.2.2', '552 5.2.2 Mailbox full')); $poll();
$t = $sentList()['Agreement'] ?? null;
chk(($t['st'] ?? '') === 'failed' && count($t['bounce']) === 1 && stripos($t['bounce'][0]['why'], 'mailbox is full') !== false, 'then a failure: "Not delivered — their mailbox is full", the delay gone');

// 8. delivered: no bounce 10 minutes after sending, once the inbox was checked after that
$r = send($admin, ['to' => 'arun@customer.test', 'subject' => 'Invoice', 'body' => 'x', 'track' => 1], $acct); $mid4 = msgid_of(newest("$dir/smtp"));
$poll();
chk(($sentList()['Invoice']['st'] ?? '') === 'sent', 'right after sending: still "Sent" (checking)');
$dbx('UPDATE mail_sent SET sent_at=sent_at-700 WHERE msgid=?', [$mid4]); $dbx('UPDATE mail_accounts SET bounce_at=bounce_at-700 WHERE id=?', [$acct]); // as if both happened 700 s ago
chk(($sentList()['Invoice']['st'] ?? '') === 'sent', '10 minutes later but the inbox not checked since: not yet "Delivered"');
$poll();
$t = $sentList()['Invoice'] ?? null;
chk(($t['st'] ?? '') === 'delivered' && !empty($t['delivered_at']) && (int)$t['dsn'] === 0, 'checked, no bounce: "Delivered"');

// 9. a server that does send "delivered" reports
$r = send($admin, ['to' => 'dsn@customer.test', 'subject' => 'Warranty card', 'body' => 'x', 'track' => 1], $acct); $mid5 = msgid_of(newest("$dir/smtp"));
$put($dsn($mid5, 'dsn@customer.test', 'delivered', '2.0.0', '250 2.0.0 OK')); $poll();
$t = $sentList()['Warranty card'] ?? null;
chk(($t['st'] ?? '') === 'delivered' && (int)$t['dsn'] === 1, 'a "delivered" report: "Delivered", confirmed by their server');

// 10. only the sender sees the status; the message view has it too
$s = actor('s'); call($admin, 'admin', 'user_save', ['name' => 'Mira Sales', 'username' => 'mtmira', 'role' => 'sales', 'active' => 1, 'password' => $pw]);
call($s, 'auth', 'login', ['username' => 'mtmira', 'password' => $pw]);
$ra = call($s, 'mail', 'setup', $srv + ['email' => 'mira@jasper.test', 'password' => 'x']);
$ml = call($s, 'mail', 'list', null, '&folder=Sent&acct=' . (int)($ra['id'] ?? 0)); // the stand-in has one Sent folder for everyone
chk(count($ml['items'] ?? []) >= 5 && !array_filter($ml['items'], fn($it) => isset($it['trk'])), 'another user sees no delivery status of the admin\'s emails');
$uid = (int)(array_values(array_filter(call($admin, 'mail', 'list', null, "&folder=Sent&acct=$acct")['items'] ?? [], fn($it) => $it['subject'] === 'Quotation 5 kW'))[0]['uid'] ?? 0);
$g = call($admin, 'mail', 'get', null, "&folder=Sent&uid=$uid&acct=$acct");
chk(($g['trk']['st'] ?? '') === 'confirmed' && ($g['trk']['rcpts'] ?? '') === 'priya@customer.test', 'opening the email shows its delivery status');

// 11. the dashboard "Email delivery" card (trk_recent): my emails of the last 7 / 30 days, each with its status, and the counts
$tr = call($admin, 'mail', 'trk_recent'); $byS = array_column(array_map(fn($r) => [$r['subject'], $r['trk']['st']], $tr['rows'] ?? []), 1, 0);
chk(($tr['days'] ?? 0) === 7 && $tr['total'] === count($tr['rows']) && array_sum($tr['n']) === $tr['total'] && $tr['total'] >= 5, 'trk_recent: 7 days by default; one count per status, adding up to the emails listed');
chk(($byS['Quotation 5 kW'] ?? '') === 'confirmed' && ($byS['Site visit'] ?? '') === 'failed' && $tr['n']['confirmed'] >= 1 && $tr['n']['failed'] >= 1, 'each email carries the same status as in Sent (confirmed, not delivered)');
$at = array_map(fn($r) => $r['trk']['sent_at'], $tr['rows']); $at2 = $at; rsort($at2);
chk($at === $at2 && !array_filter($tr['rows'], fn($r) => $r['from'] !== 'boss.mt@jasper.test'), 'newest first, each with the address it was sent from');
$dbx("UPDATE mail_sent SET sent_at=sent_at-8*86400 WHERE subject='Invoice'");
$t7 = call($admin, 'mail', 'trk_recent', null, '&days=7'); $t30 = call($admin, 'mail', 'trk_recent', null, '&days=30'); $t5 = call($admin, 'mail', 'trk_recent', null, '&days=5');
chk(!in_array('Invoice', array_column($t7['rows'], 'subject')) && in_array('Invoice', array_column($t30['rows'], 'subject')) && $t30['total'] === $t7['total'] + 1 && ($t5['days'] ?? 0) === 7, 'an email of 8 days ago shows under 30 days only; other periods mean 7');
chk((call($s, 'mail', 'trk_recent')['total'] ?? -1) === 0, "another user sees none of the admin's emails on their card");
chk((call($admin, 'dashboard', 'get')['mail_acc'] ?? 0) >= 1 && (call($s, 'dashboard', 'get')['mail_acc'] ?? 0) === 1, 'the dashboard knows who has an address (the card shows only for them)');

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
