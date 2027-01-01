<?php
/** The staff page: log in, then the ticket board. What it can do is in lib/staff-api.php. */
require dirname(__DIR__) . '/lib/boot.php';
require dirname(__DIR__) . '/lib/pay.php';
page_headers();
if (!ort_ready()) {
    header('Location: ../setup/', true, 302);
    exit();
}
need_https(1);
require dirname(__DIR__) . '/lib/invoices.php';
require dirname(__DIR__) . '/lib/stock.php';
require dirname(__DIR__) . '/lib/dash.php';
require dirname(__DIR__) . '/lib/staff-api.php';

$api = $_GET['api'] ?? '';
if ($api !== '') {
    answer(fn() => staff_api(is_string($api) ? $api : ''));
}

$me = Auth::current();
$s = setting();
if (!$me) {
    page(tr('Log in') . ' | ' . $s['shop_name'], ['common.js', 'login.js'], ['shop' => $s['shop_name'], 'min' => Auth::MIN], 1);
}
page(
    tr('Repair tickets') . ' | ' . $s['shop_name'],
    ['common.js', 'times.js', 'staff.js', 'payments.js', 'invoices.js', 'calendar.js', 'shop.js', 'settings.js'],
    staff_boot($me),
    1,
);
