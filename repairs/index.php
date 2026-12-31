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
if ($api !== '') {
    answer(function () use ($api) {
        if ($api === 'me') {
            $t = visit();
            reply($t ? customer_view($t) : ['view' => null]);
        }
        if (method() !== 'POST') {
            throw new UserError('Not found', 404);
        }

        if ($api === 'open') {
            // Only this site's own pages can send this header.
            if (!isset($_SERVER['HTTP_X_ORT'])) {
                throw new UserError('Not found', 404);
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
                    "Those details didn't match. Check the repair number and the email address you gave us.",
                    404,
                    'match',
                );
            }
            visit_start($t, 0);
            reply(customer_view($t));
        }

        $t = visit();
        if (!$t) {
            throw new UserError('Your visit has ended. Please enter your repair number again.', 401, 'ended');
        }
        if (!hash_equals(visit_code($t), (string) ($_SERVER['HTTP_X_ORT'] ?? ''))) {
            throw new UserError('This page is out of date. Please reload it.', 403, 'ended');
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
                throw new UserError('Write a message first.');
            }
            limit('message', $id, 20, 3600);
            if (count(array_filter($t['history'], fn($x) => $x['kind'] === 'customer')) >= 300) {
                throw new UserError('This repair has reached its limit for messages. Please email us instead.', 409);
            }
            $t = $board->change($id, function (&$t) use ($text) {
                Tickets::log($t, 'customer', $text, 'customer');
            });
            mail_shop("New message on repair $id", "The customer sent a message about $id:\n\n$text");
            reply(customer_view($t));
        }
        if ($api === 'answer') {
            $in = body();
            $what = $in['what'] ?? '';
            $note = text($in['note'] ?? '', 1000);
            if (!in_array($what, ['approved', 'declined'], true)) {
                throw new UserError('That was not understood.');
            }
            $t = $board->change($id, function (&$t) use ($what, $note, $in) {
                if ($t['status'] !== 'quote_sent' || $t['quote'] === null || $t['decision']) {
                    throw new UserError('This quote is no longer waiting for an answer. Please reload the page.', 409);
                }
                if ($t['quote'] !== ($in['amount'] ?? null)) {
                    throw new UserError('The quote has just changed. Please reload the page and check it again.', 409);
                }
                $t['decision'] = ['what' => $what, 'amount' => $t['quote'], 'ts' => time()];
                Tickets::log(
                    $t,
                    'customer',
                    ($what === 'approved' ? 'Approved' : 'Declined') .
                        ' the quote of ' .
                        money($t['quote']) .
                        ($note !== '' ? ': ' . $note : ''),
                    'customer',
                );
            });
            mail_shop(
                "Quote $what: $id",
                "The customer has $what the quote of " .
                    money($t['decision']['amount']) .
                    " for $id." .
                    ($note !== '' ? "\n\nTheir note: $note" : ''),
            );
            reply(customer_view($t));
        }
        if ($api === 'upload') {
            if (!setting('photos_on')) {
                throw new UserError('Photos are switched off.', 403);
            }
            limit('upload', visitor(), 40, 3600);
            limit('upload-day', visitor(), 60, 86400);
            if (count(array_filter($t['files'], fn($f) => $f['from'] === 'customer')) >= 20) {
                throw new UserError('You have reached the limit of 20 photos for this repair.', 409, 'full');
            }
            $up = $_FILES['file'] ?? null;
            if (is_array($up) && ($up['error'] ?? null) === UPLOAD_ERR_OK) {
                // So strangers cannot fill the website's disk. Only real files count, and one place cannot use it all up.
                limit('upload-all', 'all', 400, 86400);
            }
            $t = $board->attach($id, $up, 'customer', 15, 'Sent a photo: ', 'customer', 20);
            // One email for a batch of photos, not one each.
            $sent = array_filter(
                $t['history'],
                fn($x) => $x['kind'] === 'customer' && str_starts_with($x['text'], 'Sent a photo: ') && $x['ts'] > time() - 600,
            );
            if (count($sent) === 1) {
                mail_shop("New photos on repair $id", "The customer is sending photos for $id.");
            }
            reply(customer_view($t));
        }
    });
}

$scripts = ['common.js', 'customer.js'];
if (turnstile_on()) {
    array_unshift($scripts, 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit');
}
page('My repair | ' . setting('shop_name'), $scripts, customer_boot(), 0);
