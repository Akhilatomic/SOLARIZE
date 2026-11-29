<?php
// A stand-in for the WhatsApp Cloud API (Graph) for tests/service_wa_test.php. Run with the PHP built-in server:
//   FAKE_GRAPH_LOG=<file> php -S 127.0.0.1:<port> tests/_fake_graph.php
// Every request is appended to FAKE_GRAPH_LOG as one JSON line {method, path, auth, body}. A message send answers
// {messages:[{id:'wamid.TEST…'}]}, or a Graph error when the template name contains 'fail'. Made-up data only.
if (PHP_SAPI !== 'cli-server') { http_response_code(404); exit; } /* only ever as a local test server */
$log = getenv('FAKE_GRAPH_LOG') ?: (sys_get_temp_dir() . '/fake_graph.jsonl');
$raw = file_get_contents('php://input'); $body = json_decode((string)$raw, true);
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
file_put_contents($log, json_encode(['method' => $_SERVER['REQUEST_METHOD'] ?? '', 'path' => $path, 'auth' => $_SERVER['HTTP_AUTHORIZATION'] ?? '', 'body' => $body], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
header('Content-Type: application/json');
if (preg_match('#/messages$#', (string)$path)) {
  if (strpos((string)($body['template']['name'] ?? ''), 'fail') !== false) {
    http_response_code(404);
    echo json_encode(['error' => ['message' => '(#132001) Template name does not exist in the translation', 'type' => 'OAuthException', 'code' => 132001]]); return;
  }
  echo json_encode(['messaging_product' => 'whatsapp', 'contacts' => [['input' => $body['to'] ?? '', 'wa_id' => $body['to'] ?? '']], 'messages' => [['id' => 'wamid.TEST.' . bin2hex(random_bytes(6))]]]); return;
}
echo json_encode(['id' => 'fake']);
