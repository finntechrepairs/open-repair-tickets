<?php
/**
 * Where a customer's payment link points. The addresses of Stripe's own
 * payment pages expire, so this asks Stripe for the current one each time and
 * sends the customer there. No card details are ever entered here.
 */
require dirname(__DIR__) . '/lib/boot.php';
require dirname(__DIR__) . '/lib/pay.php';
page_headers();
if (!ort_ready()) {
    notice('Not set up yet', 'This website is not ready.', 503, 1);
}

$say = fn(int $code, string $title, string $text) => notice($title, $text, $code, 1, 'View my repair', '../');
$gone = fn(string $t) => $say(
    410,
    'This request was cancelled',
    "You don't need to pay it. If you were expecting to pay something for $t, look for a newer email from us.",
);
try {
    limit('pay', visitor(), 60, 600);
    $f = ort_payments()->fromLink($_GET['r'] ?? null);
    if (!$f) {
        $say(
            404,
            'Payment link not found',
            "Check you have the whole link from the email. If it still doesn't work, reply to that email and we'll send you a new one.",
        );
    }
    [$t, $i] = $f;
    if ($i['state'] === 'void') {
        $gone($t);
    }
    $r = ort_payments()->sync($t, $i['id'], false);
    $i = $r['item'];
} catch (Throwable $e) {
    if ($e instanceof UserError && $e->kind === 'limit') {
        $say(429, 'Please wait a moment', $e->getMessage());
    }
    error_log(ORT_NAME . ' payment link: ' . $e->getMessage());
    $say(503, "The payment page isn't available", 'Nothing has been charged. Please try the link again in a few minutes.');
}
if ($r['url'] !== '') {
    header('Location: ' . $r['url'], true, 303);
    exit();
}
$amt = money($i['amount'], $i['currency']);
if ($i['state'] === 'paid') {
    $i['refunded'] >= $i['amount']
        ? $say(200, 'This has been refunded', "Your $amt payment for $t has been refunded.")
        : $say(200, 'This has been paid', "Thank you. Your $amt payment for $t has been received.");
}
if ($i['state'] === 'void') {
    $gone($t);
}
$say(503, "The payment page isn't available", 'Nothing has been charged. Please try the link again in a few minutes.');
