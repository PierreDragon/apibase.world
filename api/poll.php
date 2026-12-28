<?php
error_reporting(0);
ini_set('display_errors', '0');
require __DIR__ . '/plasma.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { exit; }

// By POST only: in the address, the sid would be written in the server's logs.
$body = json_decode(file_get_contents('php://input'), true);
$sid  = $body['sid'] ?? null;

if (plasma_session($sid) === null) {
    echo '{"expired":true}';
    exit;
}

// null: no answer yet
echo json_encode(plasma_read($sid, 'answer'), JSON_UNESCAPED_UNICODE);
