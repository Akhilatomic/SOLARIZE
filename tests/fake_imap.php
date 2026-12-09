<?php
// A tiny IMAP stand-in for the API tests (the CRM talks plain TCP to a mail server on 127.0.0.1, see mail_plain()).
// Any LOGIN works except the password "wrong"; CAPABILITY, STATUS and LOGOUT get short answers.
// Usage: php tests/fake_imap.php PORT  — prints "ready" once it listens; serves until killed.
$port = (int)($argv[1] ?? 14399);
$srv = @stream_socket_server("tcp://127.0.0.1:$port", $en, $es);
if (!$srv) { fwrite(STDERR, "listen failed: $es\n"); exit(1); }
echo "ready\n"; fflush(STDOUT);
while (true) {
  $c = @stream_socket_accept($srv, 600); if (!$c) continue;
  fwrite($c, "* OK fake IMAP ready\r\n");
  while (($l = fgets($c)) !== false) {
    $l = rtrim($l, "\r\n"); $p = explode(' ', $l, 3); $tag = $p[0]; $cmd = strtoupper($p[1] ?? '');
    if ($cmd === 'LOGIN') fwrite($c, strpos($l, '"wrong"') === false ? "$tag OK LOGIN completed\r\n" : "$tag NO [AUTHENTICATIONFAILED] Invalid credentials\r\n");
    elseif ($cmd === 'CAPABILITY') fwrite($c, "* CAPABILITY IMAP4rev1 MOVE\r\n$tag OK CAPABILITY completed\r\n");
    elseif ($cmd === 'STATUS') fwrite($c, "* STATUS \"INBOX\" (UNSEEN 2 MESSAGES 5)\r\n$tag OK STATUS completed\r\n");
    elseif ($cmd === 'LOGOUT') { fwrite($c, "* BYE logging out\r\n$tag OK LOGOUT completed\r\n"); break; }
    else fwrite($c, "$tag OK done\r\n");
  }
  fclose($c);
}
