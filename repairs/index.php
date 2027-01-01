<?php
/**
 * The customer's page: enter a repair number and email address, then see the
 * repair, send messages and photos, answer a quote and pay.
 */
require __DIR__ . '/lib/boot.php';
require __DIR__ . '/lib/customer.php';
page_headers(ort_ready() && turnstile_on());
if (!ort_ready()) {
    header('Location: setup/', true, 302);
    exit();
}
need_https(0);

$api = $_GET['api'] ?? '';
if ($api === 'photo') {
    $t = visit();
    $f = null;
    foreach ($t['files'] ?? [] as $x) {
        if ($x['id'] === ($_GET['f'] ?? '') && $x['from'] === 'customer') {
            $f = $x;
        }
    }
    if (!$f) {
        http_response_code(404);
        exit();
    }
    ort_tickets()->send($t, $f, !empty($_GET['thumb']));
}
if ($api === 'ics') {
    $t = visit();
    $b = $t ? ort_bookings()->get($t['id']) : null;
    if (!$b || $b['until'] !== 0 || $b['lost']) {
        http_response_code(404);
        exit();
    }
    [$name, $type, $file] = book_file($t, $b);
    header('Content-Type: ' . $type);
    header('Content-Disposition: attachment; filename="' . $name . '"');
    echo $file;
    exit();
}
if ($api === 'invoice') {
    require_once __DIR__ . '/lib/pay.php';
    require_once __DIR__ . '/lib/invoices.php';
    $t = visit();
    $i = $t ? ort_invoices()->find($t['id'], $_GET['n'] ?? '') : null;
    if (!$i) {
        http_response_code(404);
        exit();
    }
    send_invoice($t['id'], $i);
}
if ($api !== '') {
    answer(function () use ($api) {
        if ($api === 'me') {
            $t = visit();
            reply($t ? customer_view($t) : ['view' => null]);
        }
        if ($api === 'times') {
            $t = visit();
            reply(['times' => $t && setting('book_on') ? ort_bookings()->times($t['id']) : []]);
        }
        if (method() !== 'POST') {
            throw new UserError(tr('Not found'), 404);
        }

        if ($api === 'open') {
            // Only this site's own pages can send this header.
            if (!isset($_SERVER['HTTP_X_ORT'])) {
                throw new UserError(tr('Not found'), 404);
            }
            $in = body();
            limit('open', visitor(), 20, 900);
            check_turnstile($in['check'] ?? '', 'open');
            $id = Tickets::readId($in['number'] ?? '', setting('prefix'));
            $mail = email($in['email'] ?? '');
            // Wrong guesses at one repair or one email address are limited from each place, with a higher
            // limit for everywhere together. A stranger then cannot easily lock the real customer out.
            if ($id !== '') {
                limit('open-number', $id . '|' . visitor(), 20, 3600);
                limit('open-number-all', $id, 200, 3600);
            }
            if ($mail !== '') {
                limit('open-email', strtolower($mail), 200, 3600);
            }
            $t = $id !== '' && $mail !== '' ? ort_tickets()->get($id) : null;
            // The same answer whichever part is wrong, so repair numbers cannot be guessed at.
            if (
                !$t ||
                $t['archived'] ||
                $t['customer']['email'] === '' ||
                !hash_equals(ort_sign('email|' . strtolower($t['customer']['email'])), ort_sign('email|' . strtolower($mail)))
            ) {
                throw new UserError(
                    tr("Those details didn't match. Check the repair number and the email address you gave us."),
                    404,
                    'match',
                );
            }
            visit_start($t, 0);
            reply(customer_view($t));
        }

        $t = visit();
        if (!$t) {
            throw new UserError(tr('Your visit has ended. Please enter your repair number again.'), 401, 'ended');
        }
        if (!hash_equals(visit_code($t), (string) ($_SERVER['HTTP_X_ORT'] ?? ''))) {
            throw new UserError(tr('This page is out of date. Please reload it.'), 403, 'ended');
        }
        $id = $t['id'];
        $board = ort_tickets();

        if ($api === 'leave') {
            visit_end($t);
            reply([]);
        }

        if ($api === 'message') {
            $text = text(body()['text'] ?? '', 2000);
            if ($text === '') {
                throw new UserError(tr('Write a message first.'));
            }
            limit('message', $id, 20, 3600);
            if (count(array_filter($t['history'], fn($x) => $x['kind'] === 'customer')) >= 300) {
                throw new UserError(tr('This repair has reached its limit for messages. Please email us instead.'), 409);
            }
            $t = $board->change($id, function (&$t) use ($text) {
                Tickets::log($t, 'customer', $text, 'customer');
            });
            mail_shop(tr('New message on repair {0}', $id), tr('The customer sent a message about {0}:', $id) . "\n\n$text");
            reply(customer_view($t));
        }
        if ($api === 'book' || $api === 'unbook') {
            require_once __DIR__ . '/lib/pay.php';
            require_once __DIR__ . '/lib/invoices.php';
            limit('book', $id, 12, 86400);
            $was = ort_bookings()->get($id);
            $was = $was && Bookings::holds($was) && $was['end'] > time() ? $was : null;
            $url = '';
            if ($api === 'unbook') {
                if (!$was) {
                    throw new UserError(tr('There is no booking to cancel. Please reload the page.'), 409);
                }
                if (!book_open($was)) {
                    throw new UserError(tr('It is too late to change this online. Please send us a message instead.'), 409);
                }
                book_drop($id, $was);
                $say = tr('Cancelled the booking for {0}', day_time($was['start']));
                mail_booking($t, $was, 'cancelled');
            } else {
                $in = body();
                ['booking' => $b, 'url' => $url] = book_for($t, $in['start'] ?? null, $in['fee'] ?? null);
                $at = day_time($b['start']);
                $held = $b['until'] > 0;
                $say = $was ? tr('Moved the booking to {0}', $at) : tr('Booked {0}', $at);
                $i = $held ? ort_payments()->get($id)['items'][$b['pid']] : null;
                mail_booking(
                    $t,
                    $b,
                    $held ? 'held' : ($was ? 'moved' : 'booked'),
                    $url,
                    $i ? money($i['amount'], $i['currency']) : '',
                );
                $say .= $held ? '. ' . tr('Waiting for the fee.') : '';
            }
            $t = $board->change($id, function (&$t) use ($say) {
                Tickets::log($t, 'customer', $say, 'customer');
            });
            mail_shop(tr('Booking on repair {0}', $id), tr('The customer, about {0}:', $id) . "\n\n$say");
            reply(customer_view($t) + ['pay' => $url]);
        }
        if ($api === 'answer') {
            $in = body();
            $what = $in['what'] ?? '';
            $note = text($in['note'] ?? '', 1000);
            if (!in_array($what, ['approved', 'declined'], true)) {
                throw new UserError(tr('That was not understood.'));
            }
            $t = $board->change($id, function (&$t) use ($what, $note, $in) {
                if ($t['status'] !== 'quote_sent' || $t['quote'] === null || $t['decision']) {
                    throw new UserError(tr('This quote is no longer waiting for an answer. Please reload the page.'), 409);
                }
                $total = Tickets::total($t);
                if ($total !== ($in['amount'] ?? null)) {
                    throw new UserError(tr('The quote has just changed. Please reload the page and check it again.'), 409);
                }
                $t['decision'] = ['what' => $what, 'amount' => $total, 'ts' => time()];
                Tickets::log(
                    $t,
                    'customer',
                    ($what === 'approved'
                        ? tr('Approved the quote of {0}', money($total))
                        : tr('Declined the quote of {0}', money($total))) . ($note !== '' ? ': ' . $note : ''),
                    'customer',
                );
            });
            mail_shop(
                $what === 'approved' ? tr('Quote approved: {0}', $id) : tr('Quote declined: {0}', $id),
                ($what === 'approved'
                    ? tr('The customer has approved the quote of {0} for {1}.', money($t['decision']['amount']), $id)
                    : tr('The customer has declined the quote of {0} for {1}.', money($t['decision']['amount']), $id)) .
                    ($note !== '' ? "\n\n" . tr('Their note: {0}', $note) : ''),
            );
            reply(customer_view($t));
        }
        if ($api === 'upload') {
            if (!setting('photos_on')) {
                throw new UserError(tr('Photos are switched off.'), 403);
            }
            limit('upload', visitor(), 40, 3600);
            limit('upload-day', visitor(), 60, 86400);
            if (count(array_filter($t['files'], fn($f) => $f['from'] === 'customer')) >= 20) {
                throw new UserError(tr('You have reached the limit of 20 photos for this repair.'), 409, 'full');
            }
            $up = $_FILES['file'] ?? null;
            if (is_array($up) && ($up['error'] ?? null) === UPLOAD_ERR_OK) {
                // So strangers cannot fill the website's disk. Only real files count, and one place cannot use it all up.
                limit('upload-all', 'all', 400, 86400);
            }
            $t = $board->attach($id, $up, 'customer', 15, tr('Sent a photo:') . ' ', 'customer', 20);
            // One email for a batch of photos, not one each.
            $sent = array_filter(
                $t['history'],
                fn($x) => $x['kind'] === 'customer' &&
                    str_starts_with($x['text'], tr('Sent a photo:') . ' ') &&
                    $x['ts'] > time() - 600,
            );
            if (count($sent) === 1) {
                mail_shop(tr('New photos on repair {0}', $id), tr('The customer is sending photos for {0}.', $id));
            }
            reply(customer_view($t));
        }
    });
}

$scripts = ['common.js', 'times.js', 'customer.js'];
if (turnstile_on()) {
    array_unshift($scripts, 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit');
}
page(tr('My repair') . ' | ' . setting('shop_name'), $scripts, customer_boot(), 0);
