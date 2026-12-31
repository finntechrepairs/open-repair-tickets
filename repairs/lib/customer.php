<?php
/**
 * The customer's side: a short signed cookie that opens one repair only.
 */
if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit();
}

const VISIT_COOKIE = 'ort_repair',
    VISIT_LASTS = 3600;

function visit_mark(array $t): string {
    return substr(ort_sign('visit-email|' . strtolower($t['customer']['email'])), 0, 16);
}
/** Let this browser see one repair for an hour. $up: folders between the page and the app's front page. */
function visit_start(array $t, int $up): void {
    $p = $t['id'] . '|' . visit_mark($t) . '|' . (time() + VISIT_LASTS);
    send_cookie(VISIT_COOKIE, $p . '|' . ort_sign("visit|$p"), VISIT_LASTS, base_path($up) . '/');
}
function visit_end(): void {
    send_cookie(VISIT_COOKIE, '', 0, base_path(0) . '/');
}
/** The ticket this browser may see, or null. Changing the email address on a ticket ends the visit. */
function visit(): ?array {
    $c = $_COOKIE[VISIT_COOKIE] ?? '';
    if (!is_string($c) || substr_count($c, '|') !== 3) {
        return null;
    }
    [$id, $mark, $until, $sig] = explode('|', $c);
    if (!hash_equals(ort_sign("visit|$id|$mark|$until"), $sig) || (int) $until < time()) {
        return null;
    }
    $t = ort_tickets()->get($id);
    return $t && !$t['archived'] && $t['customer']['email'] !== '' && hash_equals(visit_mark($t), $mark) ? $t : null;
}
function visit_code(array $t): string {
    return substr(ort_sign('visit-change|' . $t['id'] . '|' . visit_mark($t)), 0, 24);
}

function customer_view(array $t): array {
    require_once __DIR__ . '/pay.php';
    $v = Tickets::forCustomer($t);
    if ($v['quote']) {
        $v['quote']['shown'] = money($v['quote']['amount']);
    }
    try {
        $v['payments'] = ort_payments()->forCustomer($t['id']);
    } catch (Throwable $e) {
        error_log(ORT_NAME . ': ' . $e->getMessage());
        $v['payments'] = [];
    }
    return ['view' => $v, 'code' => visit_code($t)];
}
/** What every customer page needs to draw itself. */
function customer_boot(): array {
    $s = setting();
    return [
        'shop' => $s['shop_name'],
        'home' => $s['home_url'],
        'privacy' => $s['privacy_url'],
        'prefix' => $s['prefix'],
        'stages' => $s['labels'],
        'photos' => $s['photos_on'],
        'request' => $s['request_on'],
        'check' => turnstile_on() ? $s['turnstile_site'] : '',
    ];
}
