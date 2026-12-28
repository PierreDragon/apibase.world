<?php
error_reporting(0);
ini_set('display_errors', '0');
require __DIR__ . '/plasma.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { exit; }

if (!is_dir(PLASMA_DIR)) mkdir(PLASMA_DIR, 0750, true);
plasma_purge();

$body = json_decode(file_get_contents('php://input'), true);
$sess = ['id_token' => (int) ($body['id_token'] ?? 0)];

foreach (['host', 'username', 'password', 'base'] as $k) {
    $v = $body[$k] ?? null;
    if (!is_string($v) || $v === '' || strlen($v) > 1000) {
        echo json_encode(['ok' => false, 'error' => 'Paramètres manquants.']);
        exit;
    }
    $sess[$k] = $v;
}

if ($sess['id_token'] <= 0) {
    echo json_encode(['ok' => false, 'error' => 'Paramètres manquants.']);
    exit;
}

// The number is drawn here, never proposed by the browser: it cannot be guessed.
$sid = bin2hex(random_bytes(32));
$sess['expires'] = time() + PLASMA_TTL;

if (!plasma_write($sid, 'session', $sess)) {
    echo json_encode(['ok' => false, 'error' => 'Écriture impossible.']);
    exit;
}

echo json_encode(['ok' => true, 'sid' => $sid]);
