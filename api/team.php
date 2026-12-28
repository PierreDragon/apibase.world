<?php
/*
    "Questions de l'équipe".
    POST { action, host, username, password, id_token, base, ticket?, ... }
    - list
    - decide: { ids: [...], decision: "approve" | "refuse" }   owner of the base only
    - replay: { id }   runs the program kept here, with the caller's own token
*/
error_reporting(0);
ini_set('display_errors', '0');
require __DIR__ . '/relay.php';
require __DIR__ . '/team_store.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type');
header('Access-Control-Allow-Methods: POST, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') relay_answer(['ok' => false, 'error' => 'POST required.'], 405);

$body = json_decode(file_get_contents('php://input'), true);
if (!is_array($body)) relay_answer(['ok' => false, 'error' => 'INVALID_JSON'], 400);

$text = fn(string $k): string => is_string($body[$k] ?? null) ? $body[$k] : '';

$action   = $text('action');
$host     = relay_host($text('host'));
$username = trim($text('username'));
$password = $text('password');
$base     = trim($text('base'));
$idToken  = is_int($body['id_token'] ?? null) ? $body['id_token'] : 0;

if ($host === null || $username === '' || $password === '' || $base === '' || $idToken <= 0
    || !in_array($action, ['list', 'decide', 'replay'], true)) {
    relay_answer(['ok' => false, 'error' => 'Paramètres manquants.'], 400);
}

try {
    // Deciding always asks APIBASE again; reading and replaying accept a check of the last 10 minutes.
    $access = team_access($host, $username, $password, $body['ticket'] ?? null, $action === 'decide');

    if (!$access['ok']) relay_answer(['ok' => false, 'error' => $access['error']], 401);
    if (!$access['supported']) relay_answer(['ok' => true, 'supported' => false, 'ticket' => $access['ticket']]);
    if (!team_reaches($access, $base)) relay_answer(['ok' => false, 'error' => 'Aucun de vos tokens n\'atteint cette base.'], 403);

    $owner = team_owns($access, $base);

    if ($action === 'decide') {
        if (!$owner) relay_answer(['ok' => false, 'error' => 'Réservé au propriétaire de la base.'], 403);

        $ids      = array_filter((array) ($body['ids'] ?? []), 'is_string');
        $decision = $text('decision');
        if (!$ids || !in_array($decision, ['approve', 'refuse'], true)) {
            relay_answer(['ok' => false, 'error' => 'Paramètres manquants.'], 400);
        }

        team_list($host['name'], $base, function (array &$questions) use ($ids, $decision, $username): void {
            foreach ($questions as &$q) {
                if (!in_array($q['id'], $ids, true)) continue;
                $q['status']     = $decision === 'approve' ? 'approved' : 'refused';
                $q['decided']    = time();
                $q['decided_by'] = $username;
                $q['lowered']    = null; // the owner has seen the lower note and decided
            }
        });
    }

    if ($action === 'replay') {
        if (!team_reaches($access, $base, $idToken)) {
            relay_answer(['ok' => false, 'error' => 'Ce token n\'atteint pas cette base.'], 403);
        }

        $id    = $text('id');
        $entry = team_list($host['name'], $base, function (array &$questions) use ($id): ?array {
            foreach ($questions as $q) {
                if ($q['id'] === $id && $q['status'] === 'approved') return $q;
            }
            return null;
        });

        if ($entry === null) relay_answer(['ok' => false, 'error' => 'TEAM_QUESTION_GONE'], 404);

        // The lock is not held here: a long program must not block the list.
        $out = relay_run($host, [
            'username' => $username,
            'password' => $password,
            'id_token' => $idToken,
            'base'     => $base,
            'prompt'   => $entry['question'],
            'replay'   => ['program' => $entry['program']],
        ]);

        $done = ($out['ok'] ?? false) === true && ($out['status'] ?? '') === 'success';
        $dead = ($out['status'] ?? '') === 'error' && ($out['code'] ?? '') === 'NOT_REPLAYABLE';

        if ($done || $dead) {
            try {
                team_list($host['name'], $base, function (array &$questions) use ($id, $dead): void {
                    foreach ($questions as $i => $q) {
                        if ($q['id'] !== $id) continue;
                        if ($dead) {
                            unset($questions[$i]);
                        } else {
                            $questions[$i]['uses']++;
                            $questions[$i]['last_used'] = time();
                        }
                        return;
                    }
                });
            } catch (Throwable) {
                // The answer is paid for: a counter that cannot be written does not hide it.
            }
        }

        relay_answer($out + ['ticket' => $access['ticket']]);
    }

    $questions = team_list($host['name'], $base, fn(array &$questions): array => $questions);
    $approved  = array_values(array_filter($questions, fn($q) => $q['status'] === 'approved'));
    usort($approved, fn($a, $b) => [$b['uses'], $b['created']] <=> [$a['uses'], $a['created']]);

    $answer = [
        'ok'        => true,
        'supported' => true,
        'ticket'    => $access['ticket'],
        'owner'     => $owner,
        'questions' => array_map(fn($q) => ['id' => $q['id'], 'question' => $q['question'], 'author' => $q['author'], 'uses' => $q['uses']], $approved),
    ];

    if ($owner) {
        // Everything but the fingerprints, newest first.
        $answer['review'] = array_reverse(array_map(fn($q) => array_diff_key($q, ['rated' => 0]), array_values($questions)));
    }

    relay_answer($answer);
} catch (Throwable) {
    relay_answer(['ok' => false, 'error' => 'TEAM_STORAGE'], 500);
}
