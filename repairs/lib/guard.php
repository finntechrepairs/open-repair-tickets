<?php
/**
 * Keeping strangers out and robots down: rate limits, the optional
 * Cloudflare Turnstile check, and staff logins.
 */
if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit();
}

/** Cloudflare's own addresses, from https://www.cloudflare.com/ips/ (last changed in 2023). */
const ORT_CLOUDFLARE = [
    '173.245.48.0/20',
    '103.21.244.0/22',
    '103.22.200.0/22',
    '103.31.4.0/22',
    '141.101.64.0/18',
    '108.162.192.0/18',
    '190.93.240.0/20',
    '188.114.96.0/20',
    '197.234.240.0/22',
    '198.41.128.0/17',
    '162.158.0.0/15',
    '104.16.0.0/13',
    '104.24.0.0/14',
    '172.64.0.0/13',
    '131.0.72.0/22',
    '2400:cb00::/32',
    '2606:4700::/32',
    '2803:f800::/32',
    '2405:b500::/32',
    '2405:8100::/32',
    '2a06:98c0::/29',
    '2c0f:f248::/32',
];
/** A web server can write an IPv4 visitor's address the IPv6 way (::ffff:1.2.3.4). This gives the plain form,
 *  so those visitors are not all counted as one. */
function plain_ip(string $ip): string {
    $b = @inet_pton($ip);
    $mapped = ["\0\0\0\0\0\0\0\0\0\0\xff\xff", "\x00\x64\xff\x9b\0\0\0\0\0\0\0\0"];
    return $b !== false && strlen($b) === 16 && in_array(substr($b, 0, 12), $mapped, true) ? inet_ntop(substr($b, 12)) : $ip;
}
/** Is this address Cloudflare's, or a proxy on this machine or its private network (such as a tunnel)? */
function from_proxy(string $ip): bool {
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
        return true;
    }
    $a = inet_pton($ip);
    foreach (ORT_CLOUDFLARE as $range) {
        [$net, $bits] = explode('/', $range);
        $b = inet_pton($net);
        $whole = intdiv((int) $bits, 8);
        $rest = 8 - ((int) $bits % 8);
        if (
            strlen($a) === strlen($b) &&
            substr($a, 0, $whole) === substr($b, 0, $whole) &&
            ($rest === 8 || ord($a[$whole]) >> $rest === ord($b[$whole]) >> $rest)
        ) {
            return true;
        }
    }
    return false;
}
/** The visitor's address. A home or office with IPv6 has a huge range (a /56), so that counts as one. */
function visitor(): string {
    $ip = plain_ip($_SERVER['REMOTE_ADDR'] ?? '');
    $says = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '';
    // Cloudflare's word for who the visitor is counts only when the request really came through Cloudflare.
    // Otherwise anybody could claim to be a new visitor each time and never reach a limit.
    if (setting('proxy') === 'cloudflare' && is_string($says) && filter_var($says, FILTER_VALIDATE_IP) && from_proxy($ip)) {
        $ip = plain_ip($says);
    }
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? bin2hex(substr((string) inet_pton($ip), 0, 7)) : $ip;
}

/** Count one attempt and stop if there have been too many. Addresses are kept
 *  only as codes, and the counts are deleted when they are no longer needed.
 *  They are spread over 256 files, so a flood from many addresses cannot make
 *  one file so big that it slows everybody down. */
function limit(string $what, string $who, int $max, int $seconds): void {
    $f = ort_files();
    $f->folder('limits');
    $k = substr(ort_sign("limit|$what|$who"), 0, 20);
    $until = (intdiv(time(), $seconds) + 1) * $seconds;
    $n = $f->change("limits/$what-" . substr($k, 0, 2) . "-$until.json", function (&$d) use ($k) {
        return $d[$k] = ($d[$k] ?? 0) + 1;
    });
    if (random_int(1, 500) === 1) {
        tidy_up(); // in case nobody has the ticket board open for a long time
    }
    if ($n > $max) {
        throw new UserError(tr('Too many attempts. Please wait a while and try again.'), 429, 'limit');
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
        throw new UserError(tr('The spam check is not answering. Please try again in a minute.'), 503);
    }
    if (empty($j['success']) || ($j['action'] ?? $action) !== $action) {
        throw new UserError(tr('Please complete the spam check and try again.'), 403, 'check');
    }
}

/**
 * Staff logins. Names and password hashes are in users.json. Each login is
 * its own small file, named by a hash of the cookie, so copying the data
 * folder does not give anyone a working login.
 */
final class Auth {
    const COOKIE = 'ort_staff',
        KNOWN = 'ort_known',
        IDLE = 14 * 86400, // logged out after two weeks away
        LONGEST = 90 * 86400, // and every three months in any case
        MIN = 10;

    public static function users(): array {
        return ort_files()->read('users.json') ?? [];
    }
    public static function readName($v): string {
        $n = strtolower(line($v, 60));
        if (!preg_match('/^[a-z0-9][a-z0-9._@-]{1,59}$/', $n)) {
            throw new UserError(
                tr('A login name needs at least 2 characters: letters, numbers, dots, dashes, underscores or @.'),
            );
        }
        return $n;
    }
    public static function checkPassword($p): string {
        if (!is_string($p) || mb_strlen($p) < self::MIN) {
            throw new UserError(tr('Use a password of at least {0} characters.', self::MIN));
        }
        if (str_contains($p, "\0")) {
            throw new UserError(tr('That password has a character in it that cannot be used.'));
        }
        if (strlen($p) > 72) {
            throw new UserError(tr('That password is too long. Use up to 72 characters.'));
        }
        return password_hash($p, PASSWORD_DEFAULT);
    }
    public static function add(string $name, string $hash, string $role): void {
        ort_files()->change('users.json', function (&$u) use ($name, $hash, $role) {
            if (isset($u[$name])) {
                throw new UserError(tr('There is already a login with that name.'), 409);
            }
            // 'v' goes up when the password or two-step login changes. A login made for an earlier one stops working.
            $u[$name] = ['role' => $role, 'hash' => $hash, 'totp' => '', 'totp_last' => 0, 'created' => time(), 'v' => time()];
        });
    }
    /** Change a login. It must still exist: somebody who has just been removed must not come back. */
    public static function save(string $name, array $changes, bool $endLogins = true): int {
        return ort_files()->change('users.json', function (&$u) use ($name, $changes, $endLogins) {
            if (!isset($u[$name])) {
                throw new UserError(tr('That login no longer exists.'), 403, 'login');
            }
            $u[$name] = $changes + $u[$name];
            if ($endLogins && (isset($changes['hash']) || isset($changes['totp']))) {
                $u[$name]['v'] = max(($u[$name]['v'] ?? 0) + 1, time());
            }
            return $u[$name]['v'] ?? 0;
        });
    }
    /** For changes that could let somebody keep a login they borrowed: being logged in is not enough. */
    public static function confirm(string $name, $pass): void {
        if (!is_string($pass) || $pass === '') {
            throw new UserError(tr('Type your password to do that.'), 403, 'confirm');
        }
        limit('my-password', $name, 60, 3600);
        if (!is_string($pass) || !password_verify(substr($pass, 0, 72), self::users()[$name]['hash'] ?? '')) {
            throw new UserError(tr('Your current password is not right.'), 403);
        }
    }
    /** Check a login. Throws, saying as little as possible, unless it is right. */
    public static function login($name, $pass, $code): array {
        limit('login', visitor(), 20, 900);
        $name = strtolower(line($name, 60));
        if (!self::known($name)) {
            // Strangers share this limit. A browser that has logged in as this person before
            // does not, so nobody can lock the owner out by guessing at their name.
            limit('login-name', $name, 100, 3600);
        }
        $pass = is_string($pass) ? substr($pass, 0, 72) : '';
        if (str_contains($pass, "\0")) {
            $pass = ''; // PHP refuses to hash this character, and how it refuses would give away which names exist
        }
        $u = self::users()[$name] ?? null;
        if (!$u) {
            // The same work as checking a real one, so names cannot be found by timing the answer.
            password_hash($pass, PASSWORD_DEFAULT);
        }
        if (!$u || !password_verify($pass, $u['hash'])) {
            throw new UserError(tr('That login name or password is not right.'), 403);
        }
        if (password_needs_rehash($u['hash'], PASSWORD_DEFAULT)) {
            self::save($name, ['hash' => password_hash($pass, PASSWORD_DEFAULT)], false); // a newer PHP uses a stronger one
        }
        if ($u['totp'] !== '') {
            if (!is_string($code) || trim($code) === '') {
                throw new UserError(tr('Enter the 6-digit code from your authenticator app.'), 403, 'code');
            }
            limit('login-code', $name, 10, 3600); // somebody who knows the password must not get to guess for long
            ort_files()->change('users.json', function (&$all) use ($name, $code) {
                $step = self::totpStep($all[$name]['totp'], $code);
                if ($step === null || $step <= $all[$name]['totp_last']) {
                    throw new UserError(tr('That code is not right. Wait for the next one and try again.'), 403, 'code');
                }
                $all[$name]['totp_last'] = $step; // each code works once
            });
        }
        // The password and code were checked against version 'v' of this login. If either is changed
        // while this request is still running, the login it starts must not work.
        return [$name, $u['v'] ?? 0];
    }
    public static function start(string $name, int $v): void {
        $token = bin2hex(random_bytes(32));
        $f = ort_files();
        $f->folder('sessions');
        $f->write('sessions/' . hash('sha256', $token) . '.json', ['user' => $name, 'started' => time(), 'v' => $v]);
        send_cookie(self::COOKIE, $token, 400 * 86400, base_path(0) . '/');
        self::remember($name);
    }
    /** After changing your own password or two-step login: keep this device logged in. */
    public static function keep(string $file, string $name, int $v): void {
        ort_files()->change('sessions/' . basename($file), function (&$s) use ($v) {
            $s['v'] = $v;
        });
        self::remember($name);
    }
    /** A browser that has logged in with the current password is not held up by strangers' guesses. */
    private static function knownCode(string $name, string $hash): string {
        return substr(ort_sign("known|$name|$hash"), 0, 32);
    }
    private static function remember(string $name): void {
        $u = self::users()[$name] ?? null; // the login may have been removed a moment ago
        if ($u) {
            send_cookie(self::KNOWN, self::knownCode($name, $u['hash']), 400 * 86400, base_path(0) . '/');
        }
    }
    private static function known(string $name): bool {
        $c = $_COOKIE[self::KNOWN] ?? '';
        $u = self::users()[$name] ?? null;
        return $u && is_string($c) && hash_equals(self::knownCode($name, $u['hash']), $c);
    }
    /** Who is logged in, or null: name, role and the code their changes must carry. */
    public static function current(): ?array {
        $c = $_COOKIE[self::COOKIE] ?? '';
        if (!is_string($c) || !preg_match('/^[a-f0-9]{64}$/D', $c)) {
            return null;
        }
        $file = 'sessions/' . hash('sha256', $c) . '.json';
        $s = ort_files()->read($file);
        if (!$s || (filemtime(ort_files()->path($file)) ?: 0) < time() - self::IDLE || $s['started'] < time() - self::LONGEST) {
            return null;
        }
        $u = self::users()[$s['user']] ?? null;
        if (!$u || ($s['v'] ?? 0) !== ($u['v'] ?? 0)) {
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
