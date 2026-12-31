<?php
/** Payment notices from Stripe. See Payments::verify() and Payments::heard(). */
require dirname(__DIR__) . '/lib/boot.php';
require dirname(__DIR__) . '/lib/pay.php';

function done(int $code, string $m): never {
    http_response_code($code);
    header('Content-Type: text/plain');
    header('Cache-Control: no-store');
    echo $m;
    exit();
}

if (method() !== 'POST') {
    done(405, 'method');
}
$raw = (string) file_get_contents('php://input', false, null, 0, 1000001);
if ($raw === '' || strlen($raw) > 1000000 || !ort_ready()) {
    done(400, 'bad request');
}
try {
    $e = ort_payments()->verify($raw, (string) ($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? ''));
    if (!$e) {
        done(400, 'signature');
    }
    done(200, ort_payments()->heard($e));
} catch (Throwable $x) {
    error_log(ORT_NAME . ' payment notice: ' . $x->getMessage());
    done(500, 'try again');
} // Stripe sends it again later
