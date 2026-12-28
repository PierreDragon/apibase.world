<?php
/* Calls to an APIBASE host, shared by nql.php and team.php. */

/**
    Keeps only a clean hostname (apibase.work, api.example.com): no scheme, slash, port or path.

    Local development only: when the relay itself runs on localhost / *.local, a *.local
    target may carry a port and is reached over plain http (e.g. apibase.local:8082).

    @return array{name: string, url: string}|null
*/
function relay_host(string $host): ?array
{
    $host  = trim($host);
    $relay = strtolower((string) ($_SERVER['SERVER_NAME'] ?? ''));
    $isDev = $relay === 'localhost' || $relay === '127.0.0.1' || str_ends_with($relay, '.local');

    if ($isDev && preg_match('/^([a-zA-Z0-9.\-]+\.local)(?::(\d{1,5}))?$/', $host, $m)) {
        $name = strtolower($m[1]) . (isset($m[2]) ? ':' . $m[2] : '');
        return ['name' => $name, 'url' => 'http://' . $name];
    }

    $host = strtolower(trim((string) preg_replace('/[^a-zA-Z0-9.\-]/', '', $host), '.'));

    if ($host === '' || str_contains($host, '..') || !str_contains($host, '.')) {
        return null;
    }

    return ['name' => $host, 'url' => 'https://' . $host];
}

/** @return array{http: int, data: ?array, error: string} http 0: the host was not reached */
function relay_post(string $url, array $payload, int $timeout): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Accept: application/json',
        ],
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FOLLOWLOCATION => false,
    ]);

    $resp = curl_exec($ch);
    $data = is_string($resp) ? json_decode($resp, true) : null;

    return [
        'http'  => $resp === false ? 0 : (int) curl_getinfo($ch, CURLINFO_HTTP_CODE),
        'data'  => is_array($data) ? $data : null,
        'error' => curl_error($ch),
    ];
}

function relay_answer(array $data, int $http = 200): never
{
    http_response_code($http);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

/** api_run's answer, or the error to show; ends the request when the host did not answer properly. */
function relay_run(array $host, array $payload): array
{
    $r = relay_post($host['url'] . '/nql/api_run', $payload, 90);

    if ($r['http'] === 0) {
        relay_answer([
            'ok' => false,
            'error' => 'Hôte inaccessible : ' . $host['name'] . ($r['error'] ? ' (' . $r['error'] . ')' : ''),
        ], 502);
    }

    if ($r['data'] === null) {
        relay_answer(['ok' => false, 'error' => 'Réponse invalide du node HTTP ' . $r['http'] . '.'], 502);
    }

    if ($r['http'] < 200 || $r['http'] >= 300) {
        relay_answer([
            'ok' => false,
            'error' => $r['data']['error'] ?? ('Erreur du node HTTP ' . $r['http'] . '.'),
            'status' => $r['http'],
        ], $r['http']);
    }

    return $r['data'];
}
