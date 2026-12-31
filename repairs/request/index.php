<?php
/**
 * The optional "request a repair" form. Switched on in Settings.
 */
require dirname(__DIR__) . '/lib/boot.php';
require dirname(__DIR__) . '/lib/customer.php';
page_headers(ort_ready() && turnstile_on());
if (!ort_ready()) {
    header('Location: ../setup/', true, 302);
    exit();
}
need_https(1);
if (!setting('request_on')) {
    notice(
        'Requests are closed',
        'This shop is not taking repair requests online.',
        404,
        1,
        'I already have a repair number',
        '../',
    );
}

if (($_GET['api'] ?? '') === 'send') {
    answer(function () {
        if (method() !== 'POST' || !isset($_SERVER['HTTP_X_ORT'])) {
            throw new UserError('Not found', 404);
        }
        $in = body();
        $s = setting();
        // Two quiet checks for robots: a box people cannot see, and a form filled in faster than anyone can type.
        [$made, $sig] = explode('.', is_string($in['made'] ?? null) ? $in['made'] : '', 2) + ['', ''];
        if (($in['website'] ?? '') !== '' || !hash_equals(ort_sign("form|$made"), $sig) || time() - (int) $made < 3) {
            throw new UserError('That was sent too quickly. Please check the form and send it again.', 400);
        }
        if (time() - (int) $made > 86400) {
            throw new UserError('This page has been open too long. Please reload it and send it again.', 400);
        }

        $name = line($in['name'] ?? '', 120);
        $mail = email($in['email'] ?? '');
        $fault = text($in['fault'] ?? '', 5000);
        $model = line($in['model'] ?? '', 160);
        $type = in_array($in['type'] ?? '', $s['devices'], true) ? $in['type'] : '';
        $return = in_array($in['return'] ?? '', $s['returns'], true) ? $in['return'] : '';
        $value = read_money($in['value'] ?? '');
        if ($name === '' || $mail === '' || $type === '' || $model === '' || $fault === '') {
            throw new UserError('Please fill in your name, email address, device, make and model, and what is wrong.');
        }
        if ($s['returns'] && $return === '') {
            throw new UserError('Please choose how you would like to get it back.');
        }
        if (line($in['value'] ?? '', 30) !== '' && ($value === null || $value < 0)) {
            throw new UserError('Please give the value as a number, or leave it empty.');
        }

        limit('request', visitor(), 5, 3600);
        // The spam check comes before the limits shared by everybody, so junk that fails it cannot use them up.
        check_turnstile($in['check'] ?? '', 'request');
        limit('request-email', strtolower($mail), 3, 86400);
        limit('request-all', 'all', 100, 86400);
        $t = ort_tickets()->create(
            $s['prefix'],
            [
                'source' => 'form',
                'customer' => ['name' => $name, 'email' => $mail, 'phone' => line($in['phone'] ?? '', 40)],
                'device' => ['type' => $type, 'model' => $model, 'serial' => line($in['serial'] ?? '', 80)],
                'fault' => $fault,
                'value' => $value,
                'return' => $return,
            ],
            'customer',
        );
        $sent = mail_welcome($t, true);
        mail_shop(
            "New repair request {$t['id']}: " . Tickets::device($t),
            "$name has asked for a repair.\n\nDevice: " .
                Tickets::device($t) .
                "\nHow it goes back: " .
                ($return ?: 'not given') .
                ($value !== null ? "\nValue: " . money($value) : '') .
                "\n\n$fault",
        );
        visit_start($t, 1);
        reply(['id' => $t['id'], 'emailed' => $sent]);
    });
}

$made = (string) time();
$s = setting();
$scripts = ['common.js', 'request.js'];
if (turnstile_on()) {
    array_unshift($scripts, 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit');
}
page(
    'Request a repair | ' . $s['shop_name'],
    $scripts,
    customer_boot() + [
        'made' => $made . '.' . ort_sign("form|$made"),
        'intro' => $s['request_intro'],
        'devices' => $s['devices'],
        'returns' => $s['returns'],
        'symbol' => trim(ORT_CURRENCIES[$s['currency']][0]),
    ],
    1,
);
