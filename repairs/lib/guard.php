<?php
/**
 * Keeping strangers out and robots down: rate limits, the optional
 * Cloudflare Turnstile check, and staff logins.
 */
if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit();
}

/** The visitor's address. An IPv6 home has a huge range, so it counts as one. */
function visitor(): string {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    if (setting('proxy') === 'cloudflare' && filter_var($_SERVER['HTTP_CF_CONNECTING_IP'] ?? '', FILTER_VALIDATE_IP)) {
        $ip = $_SERVER['HTTP_CF_CONNECTING_IP'];
    }
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? bin2hex(substr((string) inet_pton($ip), 0, 8)) : $ip;
}

/** Count one attempt and stop if there have been too many. Addresses are kept
 *  only as codes, and the counts are deleted when they are no longer needed. */
function limit(string $what, string $who, int $max, int $seconds): void {
    $f = ort_files();
    $f->folder('limits');
    $n = $f->change('limits/' . $what . '-' . (intdiv(time(), $seconds) + 1) * $seconds . '.json', function (&$d) use (
        $who,
        $what,
    ) {
        $k = substr(ort_sign("limit|$what|$who"), 0, 20);
        return $d[$k] = ($d[$k] ?? 0) + 1;
    });
    if ($n > $max) {
        throw new UserError('Too many attempts. Please wait a while and try again.', 429, 'limit');
    }
}
/** Tidy up: finished limits and old logins. */
function tidy_up(): void {
    foreach (glob(ort_data('limits/*.json')) ?: [] as $f) {
        if (preg_match('/-(\d+)\.json$/', $f, $m) && (int) $m[1] < time() - 60) {
            @unlink($f);
            @unlink(ort_data('locks/limits_' . basename($f) . '.lock'));
        }
    }
    foreach (glob(ort_data('sessions/*.json')) ?: [] as $f) {
        if (filemtime($f) < time() - Auth::IDLE) {
            @unlink($f);
        }
    }
}

function turnstile_on(): bool {
    return setting('turnstile_site') !== '' && setting('turnstile_secret') !== '';
}
/** Cloudflare's check that a person is there. Passes when it is not set up. */
function check_turnstile($token, string $action): void {
    if (!turnstile_on()) {
        return;
    }
    $c = curl_init(getenv('ORT_TURNSTILE') ?: 'https://challenges.cloudflare.com/turnstile/v0/siteverify');
    curl_setopt_array($c, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_POSTFIELDS => http_build_query([
            'secret' => setting('turnstile_secret'),
            'response' => is_string($token) ? substr($token, 0, 2048) : '',
        ]),
    ]);
    $j = json_decode((string) curl_exec($c), true);
    if (!is_array($j)) {
        throw new UserError('The spam check is not answering. Please try again in a minute.', 503);
    }
    if (empty($j['success']) || ($j['action'] ?? $action) !== $action) {
        throw new UserError('Please complete the spam check and try again.', 403, 'check');
    }
}

/**
 * Staff logins. Names and password hashes are in users.json. Each login is
 * its own small file, named by a hash of the cookie, so copying the data
 * folder does not give anyone a working login.
 */
final class Auth {
    const COOKIE = 'ort_staff',
        IDLE = 14 * 86400,
        MIN = 10;

    public static function users(): array {
        return ort_files()->read('users.json') ?? [];
    }
    public static function readName($v): string {
        $n = strtolower(line($v, 60));
        if (!preg_match('/^[a-z0-9][a-z0-9._@-]{1,59}$/', $n)) {
            throw new UserError('A login name needs at least 2 characters: letters, numbers, dots, dashes, underscores or @.');
        }
        return $n;
    }
    public static function checkPassword($p): string {
        if (!is_string($p) || mb_strlen($p) < self::MIN) {
            throw new UserError('Use a password of at least ' . self::MIN . ' characters.');
        }
        if (strlen($p) > 72) {
            throw new UserError('That password is too long. Use up to 72 characters.');
        }
        return password_hash($p, PASSWORD_DEFAULT);
    }
    public static function save(string $name, array $changes): void {
        ort_files()->change('users.json', function (&$u) use ($name, $changes) {
            $u[$name] =
                $changes + ($u[$name] ?? ['role' => 'staff', 'hash' => '', 'totp' => '', 'totp_last' => 0, 'created' => time()]);
        });
    }
    /** Check a login. Throws, saying as little as possible, unless it is right. */
    public static function login($name, $pass, $code): string {
        limit('login', visitor(), 20, 900);
        $name = strtolower(line($name, 60));
        limit('login-name', $name, 100, 3600);
        $u = self::users()[$name] ?? null;
        // Takes as long for a name that does not exist, so names cannot be found by timing.
        $ok = password_verify(
            is_string($pass) ? substr($pass, 0, 72) : '',
            $u['hash'] ?? '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG',
        );
        if (!$u || !$ok) {
            throw new UserError('That login name or password is not right.', 403);
        }
        if ($u['totp'] !== '') {
            if (!is_string($code) || trim($code) === '') {
                throw new UserError('Enter the 6-digit code from your authenticator app.', 403, 'code');
            }
            ort_files()->change('users.json', function (&$all) use ($name, $code) {
                $step = self::totpStep($all[$name]['totp'], $code);
                if ($step === null || $step <= $all[$name]['totp_last']) {
                    throw new UserError('That code is not right. Wait for the next one and try again.', 403, 'code');
                }
                $all[$name]['totp_last'] = $step; // each code works once
            });
        }
        return $name;
    }
    public static function start(string $name): void {
        $token = bin2hex(random_bytes(32));
        $f = ort_files();
        $f->folder('sessions');
        $f->write('sessions/' . hash('sha256', $token) . '.json', ['user' => $name, 'started' => time()]);
        send_cookie(self::COOKIE, $token, 400 * 86400, base_path(0) . '/');
    }
    /** Who is logged in, or null: name, role and the code their changes must carry. */
    public static function current(): ?array {
        $c = $_COOKIE[self::COOKIE] ?? '';
        if (!is_string($c) || !preg_match('/^[a-f0-9]{64}$/D', $c)) {
            return null;
        }
        $file = 'sessions/' . hash('sha256', $c) . '.json';
        $s = ort_files()->read($file);
        if (!$s || (filemtime(ort_files()->path($file)) ?: 0) < time() - self::IDLE) {
            return null;
        }
        $u = self::users()[$s['user']] ?? null;
        if (!$u) {
            return null;
        }
        if (filemtime(ort_files()->path($file)) < time() - 3600) {
            @touch(ort_files()->path($file));
        }
        return [
            'name' => $s['user'],
            'role' => $u['role'],
            'totp' => $u['totp'] !== '',
            'csrf' => substr(ort_sign("csrf|$c"), 0, 32),
            'file' => basename($file),
        ];
    }
    public static function end(): void {
        $me = self::current();
        if ($me) {
            ort_files()->remove('sessions/' . $me['file']);
        }
        send_cookie(self::COOKIE, '', 0, base_path(0) . '/');
    }
    /** Log somebody out everywhere, except on the device whose session file is given. */
    public static function endAll(string $name, string $except = ''): void {
        foreach (glob(ort_data('sessions/*.json')) ?: [] as $f) {
            $s = json_decode((string) file_get_contents($f), true);
            if (basename($f) !== $except && ($s['user'] ?? '') === $name) {
                @unlink($f);
            }
        }
    }

    /* ---- two-step login: standard six-digit codes (RFC 6238) ---- */
    const B32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    public static function newTotp(): string {
        $s = '';
        for ($i = 0; $i < 32; $i++) {
            $s .= self::B32[random_int(0, 31)];
        }
        return $s;
    }
    public static function totpCode(string $secret, int $step): string {
        $bits = '';
        foreach (str_split($secret) as $c) {
            $bits .= str_pad(decbin((int) strpos(self::B32, $c)), 5, '0', STR_PAD_LEFT);
        }
        $key = '';
        foreach (str_split(substr($bits, 0, intdiv(strlen($bits), 8) * 8), 8) as $b) {
            $key .= chr((int) bindec($b));
        }
        $h = hash_hmac('sha1', pack('J', $step), $key, true);
        $o = ord($h[19]) & 15;
        return str_pad((string) ((unpack('N', substr($h, $o, 4))[1] & 0x7fffffff) % 1000000), 6, '0', STR_PAD_LEFT);
    }
    /** Which half-minute a code belongs to, allowing for a clock that is slightly out. */
    public static function totpStep(string $secret, string $code): ?int {
        $code = preg_replace('/\s/', '', $code);
        $now = intdiv(time(), 30);
        foreach ([0, -1, 1] as $d) {
            if (hash_equals(self::totpCode($secret, $now + $d), $code)) {
                return $now + $d;
            }
        }
        return null;
    }
}
