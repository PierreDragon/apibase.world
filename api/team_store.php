<?php
/*
    "Questions de l'équipe": one list per host + base, kept out of public_html.

    A list holds questions, programs, authors, states, dates and use counts. Never a
    password, a token or an answer. "rated" holds SHA-256 fingerprints of rating tokens:
    they only serve to recognise the question when its author changes the note.
*/

const TEAM_MAX          = 300;   // questions per list
const TEAM_MAX_LISTS    = 5000;
const TEAM_MAX_QUESTION = 4000;  // bytes
const TEAM_MAX_PROGRAM  = 20000; // bytes
const TEAM_TICKET_TTL   = 600;

function team_dir(string $sub): string
{
    $relay = strtolower((string) ($_SERVER['SERVER_NAME'] ?? ''));
    $isDev = $relay === 'localhost' || $relay === '127.0.0.1' || str_ends_with($relay, '.local');

    // Production: /home/com/domains/apibase.world/data. Development: the parent
    // folder is itself served by the local web server, so the temp folder is used.
    $root = $isDev ? sys_get_temp_dir() . '/apibase.world-data' : dirname(__DIR__, 2) . '/data';
    $dir  = $root . '/' . $sub;

    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException('TEAM_STORAGE');
    }

    return $dir;
}

function team_save(string $file, array $data): void
{
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
    $tmp  = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';

    if ($json === false || @file_put_contents($tmp, $json) !== strlen($json) || !@chmod($tmp, 0600) || !@rename($tmp, $file)) {
        @unlink($tmp);
        throw new RuntimeException('TEAM_STORAGE');
    }
}

/**
    Runs $change on the list under an exclusive lock. $change receives the questions by
    reference and its return value is returned; the file is written only when they changed.
    Only $create may start a new list: reading an absent one leaves no file behind.
*/
function team_list(string $host, string $base, callable $change, bool $create = false): mixed
{
    $dir  = team_dir('team');
    $file = $dir . '/' . hash('sha256', $host . "\n" . $base) . '.json';

    if (!is_file($file)) {
        if (!$create) {
            $none = [];
            return $change($none);
        }
        if (count(glob($dir . '/*.json') ?: []) >= TEAM_MAX_LISTS) {
            throw new RuntimeException('TEAM_STORAGE');
        }
    }

    $lock = @fopen($file . '.lock', 'c');

    if ($lock === false || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('TEAM_STORAGE');
    }

    try {
        $questions = [];

        if (is_file($file)) {
            $data = json_decode((string) @file_get_contents($file), true);
            // An unreadable list is never taken for an empty one: it would be overwritten.
            if (!is_array($data) || !is_array($data['questions'] ?? null)) {
                throw new RuntimeException('TEAM_STORAGE');
            }
            $questions = $data['questions'];
        }

        $before = $questions;
        $result = $change($questions);

        if ($questions !== $before) {
            team_save($file, ['host' => $host, 'base' => $base, 'questions' => array_values($questions)]);
        }

        return $result;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
    What the person may do, from /login/api_auth. A check is kept 10 minutes behind a
    random ticket held by the browser; the file is named by the ticket's fingerprint and
    holds no password nor anything derived from it. $fresh: always ask APIBASE again.

    @return array{ok: bool, error?: string, ticket?: string, supported?: bool, tokens?: array}
*/
function team_access(array $host, string $username, string $password, mixed $ticket, bool $fresh = false): array
{
    $dir = team_dir('tickets');

    if (!$fresh && is_string($ticket) && preg_match('/\A[0-9a-f]{64}\z/', $ticket)) {
        $kept = json_decode((string) @file_get_contents($dir . '/' . hash('sha256', $ticket) . '.json'), true);
        if (is_array($kept) && $kept['expires'] > time() && $kept['host'] === $host['name'] && $kept['username'] === $username) {
            return ['ok' => true, 'ticket' => $ticket, 'supported' => $kept['supported'], 'tokens' => $kept['tokens']];
        }
    }

    $r = relay_post($host['url'] . '/login/api_auth', ['username' => $username, 'password' => $password], 20);

    if (($r['data']['ok'] ?? false) !== true || !is_array($r['data']['tokens'] ?? null)) {
        return ['ok' => false, 'error' => is_string($r['data']['error'] ?? null) ? $r['data']['error'] : 'Hôte inaccessible : ' . $host['name']];
    }

    $supported = true;
    $tokens    = [];

    foreach ($r['data']['tokens'] as $t) {
        $scope = $t['scope'] ?? null;
        if ($scope !== 'full' && $scope !== 'hive') {
            $supported = false; // APIBASE before 5.11.115
            continue;
        }
        $tokens[] = ['id' => (int) ($t['id_token'] ?? 0), 'scope' => $scope, 'bases' => array_values(array_filter((array) ($t['bases'] ?? []), 'is_string'))];
    }

    foreach (glob($dir . '/*') ?: [] as $old) {
        if ((int) @filemtime($old) < time() - TEAM_TICKET_TTL) @unlink($old);
    }

    $ticket = bin2hex(random_bytes(32));
    team_save($dir . '/' . hash('sha256', $ticket) . '.json', [
        'host' => $host['name'], 'username' => $username, 'supported' => $supported, 'tokens' => $tokens,
        'expires' => time() + TEAM_TICKET_TTL,
    ]);

    return ['ok' => true, 'ticket' => $ticket, 'supported' => $supported, 'tokens' => $tokens];
}

/** @param ?int $idToken this token only, or null for any of the person's tokens */
function team_reaches(array $access, string $base, ?int $idToken = null): bool
{
    foreach ($access['tokens'] as $t) {
        if (($idToken === null || $t['id'] === $idToken) && in_array($base, $t['bases'], true)) return true;
    }
    return false;
}

function team_owns(array $access, string $base): bool
{
    foreach ($access['tokens'] as $t) {
        if ($t['scope'] === 'full' && in_array($base, $t['bases'], true)) return true;
    }
    return false;
}

/** After APIBASE accepted a note 5. @return array{status: string, reason?: string} */
function team_add(array $host, string $username, array $access, array $replay, string $token): array
{
    $base     = $replay['base'];
    $question = $replay['question'];
    $program  = $replay['program'];

    if (!$access['ok'] || !$access['supported'] || !team_reaches($access, $base)) {
        return ['status' => 'unsupported'];
    }

    if (strlen($question) > TEAM_MAX_QUESTION || strlen($program) > TEAM_MAX_PROGRAM) {
        return ['status' => 'full'];
    }

    $owner = team_owns($access, $base);
    $print = hash('sha256', $token);

    return team_list($host['name'], $base, function (array &$questions) use ($username, $question, $program, $owner, $print): array {
        $now = time();

        foreach ($questions as &$q) {
            if ($q['question'] !== $question || $q['program'] !== $program) continue;

            if ($q['author'] === $username) {
                $q['lowered'] = null;
                $q['rated']   = array_slice(array_values(array_unique([...$q['rated'], $print])), -20);
            }
            if ($owner && $q['status'] !== 'approved') {
                $q = ['status' => 'approved', 'decided' => $now, 'decided_by' => $username] + $q;
            }
            // A refused question stays refused: rating it again does not bring it back.
            return ['status' => $q['status']];
        }
        unset($q);

        if (count($questions) >= TEAM_MAX) {
            // Make room with the oldest refused question, never with a useful one.
            $refused = array_keys(array_filter($questions, fn($q) => $q['status'] === 'refused'));
            if (!$refused) return ['status' => 'full'];
            unset($questions[$refused[0]]);
        }

        $questions[] = [
            'id'         => bin2hex(random_bytes(8)),
            'question'   => $question,
            'program'    => $program,
            'author'     => $username,
            'status'     => $owner ? 'approved' : 'pending',
            'created'    => $now,
            'decided'    => $owner ? $now : null,
            'decided_by' => $owner ? $username : null,
            'uses'       => 0,
            'last_used'  => null,
            'lowered'    => null,
            'rated'      => [$print],
        ];

        return ['status' => $owner ? 'approved' : 'pending'];
    }, true);
}

/** After APIBASE accepted a note below 5: concerns the author's own question only. */
function team_lower(array $host, string $base, string $username, string $token, int $note): ?array
{
    $print = hash('sha256', $token);

    return team_list($host['name'], $base, function (array &$questions) use ($username, $print, $note): ?array {
        foreach ($questions as $i => $q) {
            if ($q['author'] !== $username || !in_array($print, $q['rated'], true)) continue;

            if ($q['status'] === 'pending') {
                unset($questions[$i]);
                return ['status' => 'withdrawn'];
            }
            if ($q['status'] === 'approved') {
                $questions[$i]['lowered'] = ['note' => $note, 'at' => time()];
                return ['status' => 'lowered'];
            }
        }
        return null;
    });
}
