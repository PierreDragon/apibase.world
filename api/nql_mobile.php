<?php
error_reporting(0);
ini_set('display_errors', '0');
require __DIR__ . '/plasma.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { exit; }

$body   = json_decode(file_get_contents('php://input'), true);
$sid    = $body['sid'] ?? '';
$prompt = trim($body['prompt'] ?? '');

if (!$sid || !$prompt) {
    echo json_encode(['ok' => false, 'error' => 'Paramètres manquants.']);
    exit;
}

plasma_purge();
$sess = plasma_session($sid);
if ($sess === null) {
    echo json_encode(['ok' => false, 'error' => 'Session expirée. Rescannez le QR code.']);
    exit;
}

$host     = preg_replace('/[^a-zA-Z0-9.\-]/', '', $sess['host']     ?? '');
$username = $sess['username'] ?? '';
$password = $sess['password'] ?? '';
$idToken  = (int)($sess['id_token'] ?? 0);
$base     = $sess['base'] ?? '';

if (!$host || !$username || !$password || !$idToken || !$base) {
    echo json_encode(['ok' => false, 'error' => 'Session invalide.']);
    exit;
}

$url = 'https://' . $host . '/nql/api_run';
$ch  = curl_init($url);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => 60,
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => json_encode([
        'username' => $username,
        'password' => $password,
        'id_token' => $idToken,
        'base'     => $base,
        'prompt'   => $prompt,
    ]),
    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,
    CURLOPT_FOLLOWLOCATION => false,
]);
$resp = curl_exec($ch);
$http = curl_getinfo($ch, CURLINFO_HTTP_CODE);

if ($resp === false || $http === 0) {
    echo json_encode(['ok' => false, 'error' => 'Hôte inaccessible.']);
    exit;
}

// Push result to display
$result  = json_decode($resp, true);
$payload = [
    'query'  => $prompt,
    'answer' => $result['answer'] ?? '',
    'ts'     => time(),
];
plasma_write($sid, 'answer', $payload);

echo $resp;
