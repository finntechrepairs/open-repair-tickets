<?php
/**
 * First-time setup. Works only until the app is set up, and only for someone
 * who knows the setup code in config.php, which means whoever uploaded it.
 */
require dirname(__DIR__) . '/lib/boot.php';
page_headers();
if (ort_ready()) {
    header('Location: ../staff/', true, 302);
    exit();
}
// Nothing is saved yet, so use the language asked for, or else the browser's first language that the app has.
$lang = $_GET['lang'] ?? null;
if (!is_string($lang)) {
    $lang = 'en';
    foreach (explode(',', strtolower((string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''))) as $l) {
        $l = substr(trim(explode(';', $l)[0]), 0, 2);
        if (isset(ort_languages()[$l])) {
            $lang = $l;
            break;
        }
    }
}
ort_language($lang);
need_https(1);

/** What this server is missing. */
function missing(): array {
    $m = [];
    if (PHP_VERSION_ID < 80100) {
        $m[] = tr('PHP 8.1 or newer (this server has {0})', PHP_VERSION);
    }
    foreach (['mbstring', 'fileinfo', 'openssl', 'curl'] as $x) {
        if (!extension_loaded($x)) {
            $m[] = tr('the PHP extension "{0}"', $x);
        }
    }
    return $m;
}
/** Work out a path's real place, even if the last folders in it do not exist yet. */
function real_place(string $p): string {
    $p = rtrim(str_replace('\\', '/', $p), '/');
    $rest = '';
    while ($p !== '' && !file_exists($p)) {
        $rest = '/' . basename($p) . $rest;
        $up = dirname($p);
        if ($up === $p) {
            break;
        }
        $p = $up;
    }
    return rtrim(str_replace('\\', '/', (string) realpath($p === '' ? '/' : $p)), '/') . $rest;
}
/** Is a folder somewhere a web server might hand out? */
function on_the_web(string $p): bool {
    foreach ([$_SERVER['DOCUMENT_ROOT'] ?? '', ORT_ROOT] as $root) {
        $r = $root === '' ? '' : real_place($root);
        if ($r !== '' && str_starts_with(strtolower("$p/"), strtolower("$r/"))) {
            return true;
        }
    }
    return (bool) preg_match('#/(public_html|public_www|htdocs|httpdocs|wwwroot|webroot)(/|$)#i', $p);
}
/** A sensible place for the data: beside the web folder, not in it. */
function suggest(): string {
    $p = real_place($_SERVER['DOCUMENT_ROOT'] ?? '' ?: ORT_ROOT);
    while (on_the_web($p) && dirname($p) !== $p) {
        $p = dirname($p);
    }
    return rtrim($p, '/') . '/repair-tickets-data';
}

/** Wrong setup codes this hour. They are counted in the server's temporary folder, as there is no data folder yet. */
function wrong_codes(bool $another = false): int {
    $h = @fopen(sys_get_temp_dir() . '/ort-setup-' . substr(hash('sha256', ORT_ROOT), 0, 16) . '-' . intdiv(time(), 3600), 'c+');
    if (!$h || !flock($h, LOCK_EX)) {
        return 0;
    }
    $n = (int) stream_get_contents($h) + ($another ? 1 : 0);
    if ($another) {
        ftruncate($h, 0);
        rewind($h);
        fwrite($h, (string) $n);
    }
    fclose($h);
    return $n;
}

$code = (string) (ort_config()['setup_code'] ?? '');
if (!is_file(ort_config_file())) {
    notice(
        tr('Almost ready'),
        tr(
            'Make a copy of config.sample.php called config.php, put a setup code in it, then reload this page. The install guide has the steps.',
        ),
        503,
        1,
    );
}
if ($m = missing()) {
    notice(
        tr('This server needs an update'),
        tr('It is missing: {0}. You can usually change this in your hosting control panel, or ask your host.', implode(', ', $m)),
        503,
        1,
    );
}
if (ort_data() !== '' && strlen($code) < 12) {
    notice(
        tr('The data folder is not where it should be'),
        tr(
            'config.php names a data folder that is missing, cannot be read or has no settings in it. If you moved it, correct the path in config.php. To start again, put config.sample.php back in its place.',
        ),
        503,
        1,
    );
}
if (strlen($code) < 12) {
    notice(
        tr('Choose a setup code'),
        tr('Open config.php and put a setup code of at least 12 characters in it, then reload this page.'),
        503,
        1,
    );
}

if (($_GET['api'] ?? '') === 'go') {
    answer(function () use ($code) {
        if (method() !== 'POST' || !isset($_SERVER['HTTP_X_ORT'])) {
            throw new UserError(tr('Not found'), 404);
        }
        $in = body();
        if (is_string($in['language'] ?? null)) {
            ort_language($in['language']);
        }
        usleep(400000);
        if (wrong_codes() >= 30) {
            throw new UserError(tr('Too many wrong setup codes. Wait an hour and try again.'), 429);
        }
        if (!hash_equals($code, trim((string) ($in['code'] ?? '')))) {
            wrong_codes(true);
            throw new UserError(tr('That is not the setup code in config.php.'), 403);
        }

        // Check everything before anything is written.
        $data = is_string($in['data'] ?? null) ? trim($in['data']) : '';
        if ($data === '') {
            $data = suggest(); // told to nobody until the setup code has been given
        }
        if (!preg_match('#^(/|[A-Za-z]:[\\\\/])#', $data) || preg_match('/[\x00-\x1f\[\]{}*?]/', $data)) {
            throw new UserError(
                tr('Give the whole path of the data folder, starting with /, without any brackets or stars in it.'),
            );
        }
        $data = real_place($data);
        if (on_the_web($data)) {
            throw new UserError(
                tr('That folder is inside your website, where anyone could open it. Choose one outside, such as {0}', suggest()),
            );
        }
        $files = new Files($data);
        $again = is_file("$data/settings.json") && is_file("$data/users.json");
        if (!$again) {
            if (is_dir($data) && count(scandir($data)) > 2) {
                throw new UserError(tr('That folder already has other files in it. Choose a new one.'));
            }
            $shop = line($in['shop'] ?? '', 80);
            $mail = email($in['email'] ?? '');
            $name = Auth::readName($in['name'] ?? '');
            $hash = Auth::checkPassword($in['pass'] ?? '');
            if ($shop === '' || $mail === '') {
                throw new UserError(tr('Enter your shop name and a working email address.'));
            }
            $url = rtrim(web_address($in['url'] ?? ''), '/');
            if ($url === '') {
                throw new UserError(tr('Your browser did not send the address of this page. Try another browser.'));
            }
            $cur = $in['currency'] ?? '';
            $zone = $in['timezone'] ?? '';
            if (!is_string($cur) || !isset(ORT_CURRENCIES[$cur])) {
                throw new UserError(tr('Choose a currency.'));
            }
        }
        if (!is_dir($data) && !@mkdir($data, 0700, true)) {
            throw new UserError(
                tr("The folder {0} could not be made. Make it yourself in your host's file manager, or choose another.", $data),
            );
        }
        if (!is_writable($data)) {
            throw new UserError(
                tr('The folder {0} cannot be written to. Allow the web server to write there, or choose another.', $data),
            );
        }
        if (!$again) {
            // A second line of defence, in case the folder is ever moved somewhere public.
            file_put_contents("$data/.htaccess", "Require all denied\n");
            file_put_contents("$data/index.html", '');
            $files->write('users.json', [
                $name => ['role' => 'owner', 'hash' => $hash, 'totp' => '', 'totp_last' => 0, 'created' => time()],
            ]);
            $files->write(
                'settings.json',
                [
                    'shop_name' => $shop,
                    'shop_email' => $mail,
                    'url' => $url,
                    'currency' => $cur,
                    'language' => ort_language(),
                    'timezone' => in_array($zone, DateTimeZone::listIdentifiers(), true) ? $zone : 'UTC',
                    'secret' => bin2hex(random_bytes(32)),
                ] + (ort_language() === 'en' ? [] : ort_starting_lists()),
            );
        }
        $config =
            "<?php\n// Written by the setup page. This is where the app keeps its tickets, photos and settings.\nreturn ['data' => " .
            var_export($data, true) .
            "];\n";
        $f = ort_config_file();
        $saved = is_writable($f) && @file_put_contents($f, $config) === strlen($config);
        if ($saved && function_exists('opcache_invalidate')) {
            @opcache_invalidate($f, true);
        }
        reply(['saved' => $saved, 'config' => $saved ? '' : $config, 'again' => $again]);
    });
}

page(
    tr('Set up {0}', ORT_NAME),
    ['common.js', 'setup.js'],
    [
        'min' => Auth::MIN,
        'currencies' => array_map(fn($c) => trim($c[0]), ORT_CURRENCIES),
        'languages' => ort_languages(),
        'language' => ort_language(),
        'photos' => extension_loaded('gd'),
    ],
    1,
);
