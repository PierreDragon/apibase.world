<?php
error_reporting(0);
ini_set('display_errors', '0');

require __DIR__ . '/relay.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type');
header('Access-Control-Allow-Methods: POST, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'ok' => false,
        'error' => 'POST required.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$rawBody = file_get_contents('php://input');
$body = json_decode($rawBody, true);

if (!is_array($body)) {
    http_response_code(400);
    echo json_encode([
        'ok' => false,
        'error' => 'INVALID_JSON',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$host = trim((string) ($body['host'] ?? ''));
$username = trim((string) ($body['username'] ?? ''));
$password = (string) ($body['password'] ?? '');
$idToken = (int) ($body['id_token'] ?? 0);
$base = trim((string) ($body['base'] ?? ''));
$prompt = trim((string) ($body['prompt'] ?? ''));

$context = $body['context'] ?? null;

if (!is_array($context)) {
    $context = null;
}

/*
    LOBOC confirmation: { "program": "...", "token": "..." }.
    Forwarded untouched: the token is signed and bound to this exact program.
*/
$confirm = $body['confirm'] ?? null;

if (!is_array($confirm) || !is_string($confirm['program'] ?? null) || !is_string($confirm['token'] ?? null)) {
    $confirm = null;
} else {
    $confirm = [
        'program' => $confirm['program'],
        'token' => $confirm['token'],
    ];
}

if ($host === '' || $username === '' || $password === '' || $idToken <= 0 || $base === '' || $prompt === '') {
    http_response_code(400);
    echo json_encode([
        'ok' => false,
        'error' => 'Paramètres manquants.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$target = relay_host($host);

if ($target === null) {
    http_response_code(400);
    echo json_encode([
        'ok' => false,
        'error' => 'Hôte invalide.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$payload = [
    'username' => $username,
    'password' => $password,
    'id_token' => $idToken,
    'base' => $base,
    'prompt' => $prompt,
];

if ($context !== null) {
    $payload['context'] = $context;
}

if ($confirm !== null) {
    $payload['confirm'] = $confirm;
}

/*
    Conversation history (APIBASE 5.6): [{ "role": "user"|"assistant", "content": "..." }],
    oldest first, without the current question. Malformed entries are dropped so that
    api_run never answers INVALID_HISTORY; the last 8, each cut to 4000 characters.
*/
$history = $body['history'] ?? null;

if (is_array($history) && array_is_list($history)) {
    $clean = [];
    foreach ($history as $h) {
        if (!is_array($h) || !in_array($h['role'] ?? null, ['user', 'assistant'], true) || !is_string($h['content'] ?? null)) {
            continue;
        }
        $content = trim($h['content']);
        if ($content === '') {
            continue;
        }
        $clean[] = [
            'role' => $h['role'],
            'content' => mb_substr($content, 0, 4000),
        ];
    }
    $clean = array_slice($clean, -8);
    if ($clean) {
        $payload['history'] = $clean;
    }
}

/*
    Memory rating (APIBASE 5.6): { "token": "...", "note": 1..5 }.
    Token forwarded untouched; an invalid note is left to api_run (400 INVALID_NOTE).
*/
$feedback = $body['feedback'] ?? null;

if (is_array($feedback) && is_string($feedback['token'] ?? null) && is_int($feedback['note'] ?? null)) {
    $payload['feedback'] = [
        'token' => $feedback['token'],
        'note' => $feedback['note'],
    ];
}

/*
    NQL mode per call: "loboc" or "tools". Forwarded only when the UI asks;
    without it, the installation setting (configs.nqlmode) applies.
    An unknown value is left to api_run, which answers 400 INVALID_MODE.
*/
$mode = $body['mode'] ?? null;

if (is_string($mode) && trim($mode) !== '') {
    $payload['mode'] = trim($mode);
}

/*
    A known program run again without AI (APIBASE 5.11.114): { "program": "..." }.
    A malformed one is refused here: dropped, the question would go to the AI, at a cost.
*/
$replay = $body['replay'] ?? null;

if ($replay !== null) {
    if (!is_array($replay) || !is_string($replay['program'] ?? null) || trim($replay['program']) === '') {
        relay_answer(['ok' => false, 'error' => 'INVALID_REPLAY'], 400);
    }
    $payload['replay'] = ['program' => $replay['program']];
}

$decoded = relay_run($target, $payload);

/*
    "Questions de l'équipe": a note 5 adds the question, from APIBASE's own answer and never
    from what the browser says; a lower note withdraws it. The note itself is already saved:
    a problem with the list never turns it into an error.
*/
if (isset($payload['feedback']) && ($decoded['status'] ?? '') === 'noted') {
    require __DIR__ . '/team_store.php';
    $team = null;

    try {
        $token = $payload['feedback']['token'];

        if ($payload['feedback']['note'] < 5) {
            $team = team_lower($target, $base, $username, $token, $payload['feedback']['note']);
        } elseif (is_array($offer = $decoded['replay'] ?? null) && is_string($offer['base'] ?? null)
            && is_string($offer['question'] ?? null) && is_string($offer['program'] ?? null) && is_string($offer['reason'] ?? null)) {
            if ($offer['reason'] !== '') {
                $team = ['status' => 'not_replayable', 'reason' => $offer['reason']];
            } else {
                $access = team_access($target, $username, $password, $body['ticket'] ?? null);
                $team   = team_add($target, $username, $access, $offer, $token);
            }
        }
    } catch (Throwable) {
        $team = ['status' => 'failed'];
    }

    if ($team !== null) {
        $decoded['team'] = $team;
    }
}

relay_answer($decoded);
