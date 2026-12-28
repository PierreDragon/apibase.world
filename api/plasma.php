<?php
/*
    Plasma sessions (screen + phone), shared by session.php, nql_mobile.php and poll.php.

    The sid is 32 random bytes known only to the browser, the screen and the phone.
    The server keeps neither the sid nor the key: the file name and the AES-256-GCM key
    are both derived from it, so the files alone reveal nothing.
    A session ends 12 hours after it was opened.
*/

const PLASMA_TTL = 43200;
const PLASMA_DIR = __DIR__ . '/sessions';

function plasma_sid_ok($sid): bool
{
    return is_string($sid) && preg_match('/\A[0-9a-f]{64}\z/', $sid) === 1;
}

/** $kind: "session" (credentials) or "answer" (last result shown on the screen). */
function plasma_file(string $sid, string $kind): string
{
    return PLASMA_DIR . '/' . bin2hex(hash_hkdf('sha256', hex2bin($sid), 32, 'plasma-file-' . $kind)) . '.bin';
}

function plasma_key(string $sid, string $kind): string
{
    return hash_hkdf('sha256', hex2bin($sid), 32, 'plasma-key-' . $kind);
}

function plasma_write(string $sid, string $kind, array $data): bool
{
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) return false;

    $iv  = random_bytes(12);
    $tag = '';
    $enc = openssl_encrypt($json, 'aes-256-gcm', plasma_key($sid, $kind), OPENSSL_RAW_DATA, $iv, $tag);
    if ($enc === false) return false;

    // Written aside, then renamed: a reader never sees half a file.
    $file = plasma_file($sid, $kind);
    $tmp  = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (@file_put_contents($tmp, $iv . $tag . $enc) === false) return false;
    @chmod($tmp, 0600);
    if (!@rename($tmp, $file)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

function plasma_read(string $sid, string $kind): ?array
{
    $raw = @file_get_contents(plasma_file($sid, $kind));
    if ($raw === false || strlen($raw) <= 28) return null;

    $json = openssl_decrypt(
        substr($raw, 28), 'aes-256-gcm', plasma_key($sid, $kind), OPENSSL_RAW_DATA,
        substr($raw, 0, 12), substr($raw, 12, 16)
    );
    $data = $json === false ? null : json_decode($json, true);
    return is_array($data) ? $data : null;
}

/** The session's credentials, or null when it is unknown or older than 12 hours. */
function plasma_session($sid): ?array
{
    if (!plasma_sid_ok($sid)) return null;
    $sess = plasma_read($sid, 'session');
    return $sess !== null && (int) ($sess['expires'] ?? 0) > time() ? $sess : null;
}

/** Deletes ended sessions, and every file of the old format (password in clear). */
function plasma_purge(): void
{
    foreach (glob(PLASMA_DIR . '/*') ?: [] as $file) {
        $name = basename($file);
        $old  = preg_match('/\Anql_(sess|display)_.*\.json\z/', $name) === 1;
        $ours = preg_match('/\A[0-9a-f]{64}\.bin(\.[0-9a-f]{8}\.tmp)?\z/', $name) === 1;
        if ($old || ($ours && (int) @filemtime($file) < time() - PLASMA_TTL)) @unlink($file);
    }
}
