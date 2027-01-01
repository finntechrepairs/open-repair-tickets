<?php
/**
 * What the dashboard adds up, and which repairs need attention.
 */
if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit();
}

/** When a ticket came to the stage it is in. */
function stage_since(array $t): int {
    for ($i = count($t['history']) - 1; $i >= 0; $i--) {
        if ($t['history'][$i]['kind'] === 'stage') {
            return (int) $t['history'][$i]['ts'];
        }
    }
    return (int) $t['created'];
}
/** Has it been in its stage for as long as the shop's limit, or longer? No limit means no warning. */
function is_stuck(array $t, int $since): bool {
    $days = (int) (setting('stuck')[$t['status']] ?? 0);
    return setting('dash_on') && $days > 0 && !$t['archived'] && time() - $since >= $days * 86400;
}

/**
 * The last 12 months, newest first, in the shop's time zone.
 *
 * A repair counts in the month it was moved to Completed. Its price is the one on the ticket, unless the
 * customer declined it, before tax. Card payments count in the month they were paid, less anything refunded since. The two
 * are separate facts and are never added together: a card payment is usually for a repair counted here too.
 */
function month_figures(): array {
    $months = [];
    $first = new DateTimeImmutable('first day of this month 12:00');
    for ($i = 0; $i < 12; $i++) {
        $months[$first->modify("-$i months")->format('Y-m')] = [
            'done' => 0,
            'unpriced' => 0,
            'price' => 0,
            'tax' => 0,
            'cost' => 0,
            'cards' => [],
        ];
    }
    foreach (ort_tickets()->all() as $t) {
        $m = date('Y-m', stage_since($t));
        if ($t['status'] !== 'completed' || !isset($months[$m])) {
            continue;
        }
        $months[$m]['done']++;
        $months[$m]['cost'] += Tickets::cost($t);
        if ($t['quote'] === null || ($t['decision']['what'] ?? '') === 'declined') {
            $months[$m]['unpriced']++;
        } else {
            $months[$m]['price'] += Tickets::total($t) - Tickets::tax($t);
            $months[$m]['tax'] += Tickets::tax($t);
        }
    }
    $pay = ort_payments();
    $test = $pay->mode() === 'test';
    $cards = false;
    foreach ($pay->all() as $r) {
        foreach ($r['items'] as $i) {
            $m = date('Y-m', $i['paid_at']);
            if ($i['live'] === $test || $i['state'] !== 'paid' || $i['disputed'] || !isset($months[$m])) {
                continue;
            }
            $cards = true;
            $months[$m]['cards'][$i['currency']] = ($months[$m]['cards'][$i['currency']] ?? 0) + $i['amount'] - $i['refunded'];
        }
    }
    $out = [];
    foreach ($months as $m => $x) {
        $x['cards'] = array_map(fn($cur, $n) => money($n, $cur), array_keys($x['cards']), $x['cards']);
        $out[] = ['month' => $m] + $x;
    }
    return ['months' => $out, 'cards' => $cards, 'test' => $test];
}
