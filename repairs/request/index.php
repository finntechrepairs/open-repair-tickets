<?php
/**
 * The optional "request a repair" form. Switched on in Settings.
 */
require dirname(__DIR__) . '/lib/boot.php';
require dirname(__DIR__) . '/lib/pay.php';
require dirname(__DIR__) . '/lib/invoices.php';
require dirname(__DIR__) . '/lib/customer.php';
page_headers(ort_ready() && turnstile_on());
if (!ort_ready()) {
    header('Location: ../setup/', true, 302);
    exit();
}
need_https(1);
if (!setting('request_on')) {
    notice(
        tr('Requests are closed'),
        tr('This shop is not taking repair requests online.'),
        404,
        1,
        tr('I already have a repair number'),
        '../',
    );
}

if (($_GET['api'] ?? '') === 'times') {
    answer(function () {
        limit('times', visitor(), 120, 600);
        book_tidy(1);
        reply(['times' => setting('book_on') ? ort_bookings()->times() : []]);
    });
}
if (($_GET['api'] ?? '') === 'send') {
    answer(function () {
        if (method() !== 'POST' || !isset($_SERVER['HTTP_X_ORT'])) {
            throw new UserError(tr('Not found'), 404);
        }
        $in = body();
        $s = setting();
        // Two quiet checks for robots: a box people cannot see, and a form filled in faster than anyone can type.
        [$made, $sig] = explode('.', is_string($in['made'] ?? null) ? $in['made'] : '', 2) + ['', ''];
        if (($in['website'] ?? '') !== '' || !hash_equals(ort_sign("form|$made"), $sig) || time() - (int) $made < 3) {
            throw new UserError(tr('That was sent too quickly. Please check the form and send it again.'), 400);
        }
        if (time() - (int) $made > 86400) {
            throw new UserError(tr('This page has been open too long. Please reload it and send it again.'), 400);
        }

        $name = line($in['name'] ?? '', 120);
        $mail = email($in['email'] ?? '');
        $fault = text($in['fault'] ?? '', 5000);
        $model = line($in['model'] ?? '', 160);
        $type = in_array($in['type'] ?? '', $s['devices'], true) ? $in['type'] : '';
        $return = in_array($in['return'] ?? '', $s['returns'], true) ? $in['return'] : '';
        $value = read_money($in['value'] ?? '');
        if ($name === '' || $mail === '' || $type === '' || $model === '' || $fault === '') {
            throw new UserError(tr('Please fill in your name, email address, device, make and model, and what is wrong.'));
        }
        if ($s['returns'] && $return === '') {
            throw new UserError(tr('Please choose how you would like to get it back.'));
        }
        if (line($in['value'] ?? '', 30) !== '' && ($value === null || $value < 0)) {
            throw new UserError(tr('Please give the value as a number, or leave it empty.'));
        }

        $start = is_int($in['start'] ?? null) && $s['book_on'] ? $in['start'] : null;
        if ($start === null && $s['book_on'] && $s['book_must'] && ort_bookings()->times()) {
            throw new UserError(tr('Please choose a time.'));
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
        // The ticket comes first. If somebody takes the time at the same moment, nothing they typed is lost.
        $b = null;
        $url = '';
        $why = '';
        if ($start !== null) {
            try {
                ['booking' => $b, 'url' => $url] = book_for($t, $start, $in['fee'] ?? null);
            } catch (UserError $e) {
                $why = $e->getMessage();
            }
        }
        $held = $b && $b['until'] > 0;
        $i = $held ? ort_payments()->get($t['id'])['items'][$b['pid']] : null;
        if ($b) {
            $t = ort_tickets()->change($t['id'], function (&$t) use ($b, $held) {
                $at = day_time($b['start']);
                Tickets::log(
                    $t,
                    'system',
                    $held ? tr('Booked {0}', $at) . '. ' . tr('Waiting for the fee.') : tr('Booked {0}', $at),
                    'customer',
                );
            });
        }
        $sent = mail_welcome(
            $t,
            true,
            $b ? book_lines($b, $held ? 'held' : 'booked', $url, $i ? money($i['amount'], $i['currency']) : '') : [],
            $b && !$held ? [book_file($t, $b)] : [],
        );
        mail_shop(
            tr('New repair request {0}: {1}', $t['id'], Tickets::device($t)),
            tr('{0} has asked for a repair.', $name) .
                "\n\n" .
                tr('Device: {0}', Tickets::device($t)) .
                "\n" .
                tr('How it goes back: {0}', $return ?: tr('not given')) .
                ($value !== null ? "\n" . tr('Value: {0}', money($value)) : '') .
                ($b ? "\n" . tr('Booked: {0}', day_time($b['start'])) . ($held ? '. ' . tr('Waiting for the fee.') : '') : '') .
                "\n\n$fault",
        );
        visit_start($t, 1);
        reply([
            'id' => $t['id'],
            'emailed' => $sent,
            'booking' => $b ? ['start' => $b['start'], 'end' => $b['end'], 'until' => $b['until']] : null,
            'pay' => $i ? '../pay/?r=' . $t['id'] . '.' . $i['token'] : '',
            'amount' => $i ? money($i['amount'], $i['currency']) : '',
            'why' => $why,
        ]);
    });
}

$made = (string) time();
$s = setting();
$scripts = ['common.js', 'times.js', 'request.js'];
if (turnstile_on()) {
    array_unshift($scripts, 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit');
}
page(
    tr('Request a repair') . ' | ' . $s['shop_name'],
    $scripts,
    customer_boot() + [
        'made' => $made . '.' . ort_sign("form|$made"),
        'intro' => $s['request_intro'],
        'devices' => $s['devices'],
        'returns' => $s['returns'],
        'must' => $s['book_must'],
        'times' => $s['book_on'] ? ort_bookings()->times() : [],
        'bookNote' => $s['book_note'],
        'fee' => $s['book_on'] ? book_fee(null) : null,
        'symbol' => trim(ORT_CURRENCIES[$s['currency']][0]),
    ],
    1,
);
