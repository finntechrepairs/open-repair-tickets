<?php
/**
 * Open Repair Tickets: shared start-up code.
 *
 * Every page loads this first. It finds the data folder, reads the shop's
 * settings and holds the small helpers the rest of the app uses. Opening it
 * directly in a browser does nothing.
 */
if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit();
}

const ORT_NAME = 'Open Repair Tickets';
const ORT_VERSION = '1.4.0';
define('ORT_ROOT', dirname(__DIR__));

error_reporting(E_ALL);
ini_set('display_errors', '0'); // errors go to the server's log, never to a visitor
umask(0077); // files the app writes can be read by its own user only

/** A problem to explain to the person using the page. The text is shown as it is. */
class UserError extends RuntimeException {
    public function __construct(string $message, public int $http = 400, public string $kind = '') {
        parent::__construct($message);
    }
}

require __DIR__ . '/files.php';
require __DIR__ . '/tax.php';
require __DIR__ . '/tickets.php';
require __DIR__ . '/guard.php';
require __DIR__ . '/mail.php';
require __DIR__ . '/book.php';

/* ---- where everything is kept ------------------------------------------- */

function ort_config_file(): string {
    return getenv('ORT_CONFIG') ?: ORT_ROOT . '/config.php';
}
function ort_config(): array {
    static $c = null;
    if ($c === null) {
        $f = ort_config_file();
        $c = is_file($f) ? require $f : [];
        if (empty($c['data']) && is_file($f) && function_exists('opcache_invalidate')) {
            // Somebody is editing this file by hand. Do not make them wait for PHP to notice.
            @opcache_invalidate($f, true);
            $c = require $f;
        }
        $c = is_array($c) ? $c : [];
    }
    return $c;
}
/** The data folder, with a file or folder name added if one is given. */
function ort_data(string $name = ''): string {
    return rtrim((string) (ort_config()['data'] ?? ''), '/\\') . ($name === '' ? '' : '/' . $name);
}
function ort_ready(): bool {
    return ort_data() !== '' && is_file(ort_data('settings.json'));
}
function ort_files(): Files {
    static $f = null;
    return $f ??= new Files(ort_data());
}
function ort_tickets(): Tickets {
    static $t = null;
    return $t ??= new Tickets(ort_files());
}

/* ---- wording ------------------------------------------------------------- */

/** The languages the app comes in, as code => the language's own name. English is built in.
 *  Every other one is a file in assets/lang/, which the pages load too. */
function ort_languages(): array {
    static $all = null;
    if ($all === null) {
        $all = ['en' => 'English'];
        foreach (glob(ORT_ROOT . '/assets/lang/*.js') ?: [] as $f) {
            $code = basename($f, '.js');
            $name = ort_wording($code)['@name'] ?? '';
            if (is_string($name) && $name !== '') {
                $all[$code] = $name;
            }
        }
    }
    return $all;
}
/** The wording of one language: English text => that language's text. */
function ort_wording(string $code): array {
    static $got = [];
    if (!isset($got[$code])) {
        $got[$code] = [];
        $f = ORT_ROOT . '/assets/lang/' . $code . '.js';
        if (preg_match('/^[a-z]{2,3}(-[A-Z]{2})?$/D', $code) && is_file($f)) {
            // The file is "ORT_LANG = { ... };" so that a page can load it as a script. The part in brackets is JSON.
            $s = (string) file_get_contents($f);
            $from = strpos($s, '{');
            $to = strrpos($s, '}');
            $j = $from !== false && $to !== false ? json_decode(substr($s, $from, $to - $from + 1), true) : null;
            $got[$code] = is_array($j) ? $j : [];
        }
    }
    return $got[$code];
}
/** The language in use: the shop's, unless one is given for this request (the setup page does that). */
function ort_language(?string $use = null): string {
    static $now = null;
    if ($use !== null) {
        $now = isset(ort_languages()[$use]) ? $use : 'en';
    }
    if ($now === null) {
        $l = setting('language');
        $now = is_string($l) && isset(ort_languages()[$l]) ? $l : 'en';
    }
    return $now;
}
/** Wording in the shop's language: tr('Hello {0},', $name). Anything a language does not have stays in English. */
function tr(string $s, ...$a): string {
    $l = ort_language();
    if ($l !== 'en') {
        $w = ort_wording($l)[$s] ?? null;
        $s = is_string($w) && $w !== '' ? $w : $s;
    }
    return $a
        ? (string) preg_replace_callback(
            '/\{(\d+)\}/',
            fn($m) => array_key_exists((int) $m[1], $a) ? (string) $a[(int) $m[1]] : $m[0],
            $s,
        )
        : $s;
}
/** A date in words, such as 1 January 2027. */
function long_date(string $d): string {
    [$y, $m, $day] = array_map('intval', explode('-', $d));
    return [
        tr('{0} January {1}', $day, $y),
        tr('{0} February {1}', $day, $y),
        tr('{0} March {1}', $day, $y),
        tr('{0} April {1}', $day, $y),
        tr('{0} May {1}', $day, $y),
        tr('{0} June {1}', $day, $y),
        tr('{0} July {1}', $day, $y),
        tr('{0} August {1}', $day, $y),
        tr('{0} September {1}', $day, $y),
        tr('{0} October {1}', $day, $y),
        tr('{0} November {1}', $day, $y),
        tr('{0} December {1}', $day, $y),
    ][$m - 1];
}
/** The lists a new shop starts with, in its language. The shop can change them all in Settings. */
function ort_starting_lists(): array {
    return [
        'labels' => Tickets::stages(),
        'devices' => [
            tr('Phone'),
            tr('Tablet'),
            tr('Laptop'),
            tr('Desktop PC'),
            tr('Graphics card'),
            tr('Games console'),
            tr('Something else'),
        ],
        'returns' => [tr('I will collect it'), tr('Send it back to me')],
        'fee_label' => 'Diagnostic fee',
    ];
}

/* ---- the shop's settings ------------------------------------------------ */

/** Currencies the app can show: symbol, and the least a card payment can be
 *  (in pennies or cents). Stripe has its own minimum for each currency and
 *  closes a smaller invoice as "paid" without charging anyone, so these are
 *  all set above it: https://docs.stripe.com/currencies#minimum-and-maximum-charge-amounts */
const ORT_CURRENCIES = [
    'gbp' => ['£', 100],
    'eur' => ['€', 100],
    'usd' => ['$', 100],
    'cad' => ['$', 100],
    'aud' => ['$', 100],
    'nzd' => ['$', 100],
    'sgd' => ['$', 100],
    'hkd' => ['HK$', 500],
    'chf' => ['CHF ', 100],
    'sek' => ['SEK ', 500],
    'nok' => ['NOK ', 500],
    'dkk' => ['DKK ', 500],
    'pln' => ['PLN ', 500],
    'czk' => ['CZK ', 2000],
    'ron' => ['RON ', 500],
    'mxn' => ['MXN ', 2000],
    'brl' => ['R$', 500],
    'zar' => ['R', 1000],
    'myr' => ['RM', 500],
    'aed' => ['AED ', 500],
    'inr' => ['₹', 5000],
    // Stripe has no dinar minimum of its own: the charge must be worth its minimum in the shop's payout
    // currency, which was under 100 dinars in December 2026. 200 leaves room for the rate to move.
    'dzd' => ['DZD ', 20000],
];

function ort_defaults(): array {
    return [
        'shop_name' => 'My repair shop',
        'shop_email' => '',
        'home_url' => '',
        'url' => '',
        'privacy_url' => '',
        'prefix' => 'FIX',
        'timezone' => 'UTC',
        'currency' => 'gbp',
        'language' => 'en',
        'theme' => 'dark',
        'accent' => '#4aa3ff',
        'labels' => Tickets::STAGES,
        'devices' => ['Phone', 'Tablet', 'Laptop', 'Desktop PC', 'Graphics card', 'Games console', 'Something else'],
        'returns' => ['I will collect it', 'Send it back to me'],
        'photos_on' => true,
        'request_on' => false,
        'request_intro' => '',
        'mail_how' => 'php',
        'mail_from' => '',
        'mail_host' => '',
        'mail_port' => 587,
        'mail_secure' => 'starttls',
        'mail_user' => '',
        'mail_pass' => '',
        'turnstile_site' => '',
        'turnstile_secret' => '',
        'proxy' => 'none',
        'fee_amount' => 0,
        'fee_label' => 'Diagnostic fee',
        'fee_note' => '',
        'bill_note' => '',
        'invoice_footer' => '',
        'due_days' => 14,
        'tax_on' => false,
        'tax_mode' => 'in', // the shop's prices include tax ('in'), or it is added on top ('on')
        'tax_rates' => [], // [name, rate in thousandths of a percent]
        'tax_id' => '',
        'fee_taxed' => true,
        'invoice_on' => false,
        'invoice_from' => '',
        'invoice_prefix' => 'INV-',
        'invoice_pay' => '',
        'paper' => 'a4',
        'book_on' => false,
        'book_must' => false, // has everybody who sends the request form to choose a time?
        'book_hours' => [
            'mon' => [['09:00', '17:00']],
            'tue' => [['09:00', '17:00']],
            'wed' => [['09:00', '17:00']],
            'thu' => [['09:00', '17:00']],
            'fri' => [['09:00', '17:00']],
            'sat' => [],
            'sun' => [],
        ],
        'book_closed' => [], // [first day, last day]
        'book_length' => 30, // minutes
        'book_buffer' => 15, // minutes to clear up after each one
        'book_places' => 1, // how many at the same time
        'book_notice' => 2, // hours
        'book_ahead' => 30, // days
        'book_note' => '',
        'book_fee' => false,
        'book_terms' => '',
        'dash_on' => false,
        'assign_on' => false,
        'stock_on' => false,
        'stock_mail' => true,
        // Days in a stage before the dashboard says a repair is stuck. 0 is never.
        'stuck' => [
            'received' => 3,
            'diagnosing' => 3,
            'quote_sent' => 7,
            'awaiting_parts' => 14,
            'in_progress' => 5,
            'ready' => 14,
        ],
        'secret' => '',
    ];
}
/** One setting, or all of them. Settings added by a newer version use their default. */
function setting(?string $key = null, bool $fresh = false) {
    static $s = null;
    if ($s === null || $fresh) {
        $s = (ort_ready() ? ort_files()->read('settings.json') ?? [] : []) + ort_defaults();
        $s['labels'] += Tickets::STAGES;
        $s['stuck'] += ort_defaults()['stuck'];
        @date_default_timezone_set($s['timezone']) || date_default_timezone_set('UTC');
    }
    return $key === null ? $s : $s[$key];
}
/** The address of a page in this app, for links in emails. It comes from the
 *  settings, never from the request, so a visitor cannot change it. */
function ort_url(string $path = ''): string {
    return rtrim(setting('url'), '/') . '/' . ltrim($path, '/');
}
/** A code only this installation can make. */
function ort_sign(string $what): string {
    $secret = setting('secret');
    if (strlen($secret) < 32) {
        throw new RuntimeException('settings.json has lost its secret'); // never sign with an empty one
    }
    return hash_hmac('sha256', $what, $secret);
}

/* ---- money: always whole pennies or cents, never decimals ---------------- */

function money(?int $minor, ?string $currency = null): string {
    $n = abs((int) $minor);
    return ($minor < 0 ? '-' : '') .
        ORT_CURRENCIES[$currency ?? setting('currency')][0] .
        number_format($n / 100, $n % 100 ? 2 : 0);
}
/** Read an amount somebody typed, such as 12, 12.50, 12,50 or £1,200. Null if it is not one. */
function read_money($v): ?int {
    if (is_int($v) || is_float($v)) {
        $v = (string) $v;
    }
    if (!is_string($v)) {
        return null;
    }
    $v = preg_replace('/[^\d.,-]/', '', $v);
    $v = preg_match('/^-?\d+,\d{1,2}$/', $v) ? str_replace(',', '.', $v) : str_replace(',', '', $v);
    if (!preg_match('/^(-?)(\d{1,7})(?:\.(\d{1,2}))?$/', $v, $m)) {
        return null;
    }
    return ($m[1] ? -1 : 1) * ((int) $m[2] * 100 + (int) str_pad($m[3] ?? '', 2, '0'));
}

/* ---- reading what a browser sends ---------------------------------------- */

/** Text over several lines, without control characters. */
function text($v, int $max): string {
    if (!is_string($v)) {
        return '';
    }
    $v = str_replace(["\r\n", "\r"], "\n", mb_scrub($v, 'UTF-8'));
    return trim(mb_substr(trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v)), 0, $max));
}
/** Text on one line. */
function line($v, int $max): string {
    return text(is_string($v) ? preg_replace('/\s+/u', ' ', mb_scrub($v, 'UTF-8')) : '', $max);
}
function email($v): string {
    $v = is_string($v) ? trim($v) : '';
    // Plain addresses only. PHP's own check also passes a quoted kind that can hide line
    // breaks, and those would reach the mail server as commands of the sender's choosing.
    return strlen($v) <= 254 && !preg_match('/[\s"\\\\<>\x00-\x1f\x7f]/', $v) && filter_var($v, FILTER_VALIDATE_EMAIL) ? $v : '';
}
function web_address($v): string {
    $v = is_string($v) ? trim($v) : '';
    return strlen($v) <= 300 && preg_match('#^https?://#i', $v) && filter_var($v, FILTER_VALIDATE_URL) ? $v : '';
}
function body(): array {
    static $b = null;
    if ($b === null) {
        // Nothing the pages send is near this size. Reading more would only use up the server's memory.
        $raw = (string) file_get_contents('php://input', false, null, 0, 300001);
        if (strlen($raw) > 300000) {
            throw new UserError(tr('That is too long.'), 413);
        }
        $j = json_decode($raw, true, 16);
        $b = is_array($j) ? $j : [];
    }
    return $b;
}
function method(): string {
    return $_SERVER['REQUEST_METHOD'] ?? 'GET';
}
function h($s): string {
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/* ---- answering ----------------------------------------------------------- */

function reply(array $data, int $code = 200): never {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data + ['ok' => true], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit();
}
/** Run some API code. A UserError is explained; anything else is logged and kept vague. */
function answer(callable $fn): never {
    try {
        $fn();
    } catch (UserError $e) {
        reply(['ok' => false, 'error' => $e->getMessage(), 'kind' => $e->kind], $e->http);
    } catch (Throwable $e) {
        error_log(ORT_NAME . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
        reply(['ok' => false, 'error' => tr('Something went wrong on the server. Please try again.')], 500);
    }
    reply(['ok' => false, 'error' => tr('Not found')], 404);
}

function is_https(): bool {
    return (($_SERVER['HTTPS'] ?? '') !== '' && strtolower($_SERVER['HTTPS']) !== 'off') ||
        ($_SERVER['SERVER_PORT'] ?? '') == 443 ||
        strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
}
/** True on your own computer, where https is not needed. */
function is_local(): bool {
    return (bool) preg_match('/^(localhost|127\.0\.0\.1|\[::1\])(:\d+)?$/', $_SERVER['HTTP_HOST'] ?? '');
}
/** This folder's address on the website, such as /repairs. */
function base_path(int $up): string {
    $p = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '/');
    for ($i = 0; $i <= $up; $i++) {
        $p = dirname($p);
    }
    return rtrim(str_replace('\\', '/', $p), '/');
}
function send_cookie(string $name, string $value, int $lasts, string $path): void {
    setcookie($name, $value, [
        'expires' => $value === '' ? 1 : time() + $lasts,
        'path' => $path,
        'secure' => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

/** Headers for every page. $turnstile lets Cloudflare's spam check load. */
function page_headers(bool $turnstile = false): void {
    $cf = $turnstile ? ' https://challenges.cloudflare.com' : '';
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('X-Robots-Tag: noindex');
    header('Referrer-Policy: no-referrer');
    header(
        "Content-Security-Policy: default-src 'none'; img-src 'self' blob: data:; style-src 'self'; script-src 'self'{$cf}; frame-src{$cf}" .
            ($cf === '' ? " 'none'" : '') .
            "; connect-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'",
    );
}
/** Draw a page. The scripts build what is on it from $boot. */
function page(string $title, array $scripts, array $boot, int $up, int $code = 200, string $html = ''): never {
    $s = setting();
    $b = str_repeat('../', $up) ?: './';
    $v = '?v=' . ORT_VERSION;
    $look = '?v=' . substr(md5($s['accent'] . $s['theme'] . ORT_VERSION), 0, 8);
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    $lang = ort_language();
    $dir = (ort_wording($lang)['@dir'] ?? '') === 'rtl' ? 'rtl' : 'ltr'; // Arabic, for one, reads right to left
    echo '<!DOCTYPE html><html lang="',
        h($lang),
        '" dir="',
        $dir,
        '" data-theme="',
        h($s['theme']),
        '"><head><meta charset="utf-8">',
        '<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content"><meta name="robots" content="noindex, nofollow">',
        '<title>',
        h($title),
        '</title><link rel="stylesheet" href="',
        $b,
        'assets/style.css',
        $v,
        '"><link rel="stylesheet" href="',
        $b,
        'assets/look.php',
        $look,
        '"></head>',
        '<body data-boot="',
        h(json_encode($boot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)),
        '">',
        $html;
    if ($scripts) {
        echo '<noscript><p class="plain">', h(tr('This page needs JavaScript turned on.')), '</p></noscript>';
        if ($lang !== 'en') {
            echo '<script src="', $b, 'assets/lang/', h($lang), '.js', $v, '"></script>';
        }
    }
    foreach ($scripts as $f) {
        echo '<script src="',
            str_starts_with($f, 'https:') ? h($f) : $b . 'assets/' . $f . $v,
            '"',
            str_starts_with($f, 'https:') ? ' defer' : '',
            '></script>';
    }
    echo '</body></html>';
    exit();
}
/** A page with only a message on it. */
function notice(string $title, string $text, int $code = 200, int $up = 0, string $linkText = '', string $link = ''): never {
    page(
        $title . ' | ' . setting('shop_name'),
        [],
        [],
        $up,
        $code,
        '<div class="wrap"><div class="brand"><b>' .
            h(setting('shop_name')) .
            '</b></div><div class="center"><div class="panel narrow"><h1>' .
            h($title) .
            '</h1><p class="muted">' .
            h($text) .
            '</p>' .
            ($linkText !== '' ? '<p><a class="btn primary wide" href="' . h($link) . '">' . h($linkText) . '</a></p>' : '') .
            '</div></div></div>',
    );
}
/** Passwords and customer details must not cross the internet unencrypted. */
function need_https(int $up): void {
    if (is_https() || is_local()) {
        return;
    }
    notice(
        tr('This page needs https'),
        tr(
            'Your browser is using an unencrypted connection. Change http:// to https:// at the start of the address. If that does not work, turn on SSL for this website first. Most hosts include it free.',
        ),
        403,
        $up,
    );
}
