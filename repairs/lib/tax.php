<?php
/**
 * Tax: the shop's own named rates, either already in its prices or added on
 * top. Every rate applies to the whole taxed amount, so state and county taxes
 * are two rates. assets/invoices.js does the same sums to show them as you type.
 */
if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit();
}

final class Tax {
    const WHOLE = 100000; // rates are whole thousandths of a percent, so 20% is 20000 and 8.875% is 8875
    const MOST = 5;

    public static function on(): bool {
        return setting('tax_on') && setting('tax_rates');
    }
    /** Work out the tax on some lines. Each has 'p', its amount, 't', whether it is taxed, and perhaps 'q', how many.
     *  Each rate is rounded to the nearest penny once, on the total and not on each line. */
    public static function work(array $lines): array {
        $on = self::on();
        $taxed = 0;
        $rest = 0;
        $any = false;
        foreach ($lines as $l) {
            $n = $l['p'] * ($l['q'] ?? 1);
            if ($on && ($l['t'] ?? true)) {
                $taxed += $n;
                $any = true;
            } else {
                $rest += $n;
            }
        }
        $in = setting('tax_mode') === 'in';
        $rates = $any ? setting('tax_rates') : [];
        $whole = self::WHOLE + ($in ? array_sum(array_column($rates, 'rate')) : 0);
        $taxes = [];
        foreach ($rates as $r) {
            $part = intdiv(2 * abs($taxed) * $r['rate'] + $whole, 2 * $whole);
            $taxes[] = ['name' => $r['name'], 'rate' => $r['rate'], 'amount' => $taxed < 0 ? -$part : $part];
        }
        $tax = array_sum(array_column($taxes, 'amount'));
        $total = $taxed + $rest + ($in ? 0 : $tax);
        return [
            'mode' => $any ? ($in ? 'in' : 'on') : '',
            'net' => $total - $tax,
            'taxes' => $taxes,
            'tax' => $tax,
            'total' => $total,
        ];
    }
    /** The same for a quote. $taxed is how much of it is taxed, or null for all of it. */
    public static function quote(?int $quote, ?int $taxed): ?array {
        if ($quote === null || !self::on()) {
            return null;
        }
        $taxed ??= $quote;
        $w = self::work($taxed === 0 && $quote !== 0 ? [] : [['p' => $taxed]]);
        $rest = $quote - $taxed;
        return ['net' => $w['net'] + $rest, 'total' => $w['total'] + $rest] + $w;
    }
    /** A tax and its rate, such as "VAT 20%". */
    public static function name(array $t): string {
        return $t['name'] . ' ' . self::percent($t['rate']);
    }
    public static function percent(int $rate): string {
        return rtrim(rtrim(number_format($rate / 1000, 3, '.', ''), '0'), '.') . '%';
    }
    /** Read a rate somebody typed, such as 20, 8.875 or 5,5%. Null if it is not one. */
    public static function read($v): ?int {
        $v = is_int($v) || is_float($v) ? (string) $v : (is_string($v) ? trim($v) : '');
        if (!preg_match('/^(\d{1,3})(?:[.,](\d{1,3}))?\s*%?$/D', $v, $m)) {
            return null;
        }
        $r = (int) $m[1] * 1000 + (int) str_pad($m[2] ?? '', 3, '0');
        return $r <= self::WHOLE ? $r : null;
    }
    /** For emails and the customer's page: what of a total is tax, such as "Includes VAT 20%: £20". */
    public static function lines(array $taxes, ?string $currency = null): array {
        return array_map(fn($t) => tr('Includes {0}: {1}', self::name($t), money($t['amount'], $currency)), $taxes);
    }
}
/** The browser says which total it showed. If the tax has changed since, nothing is made, so nobody sends a surprise. */
function check_total(array $w, $shown): void {
    if ($shown !== $w['total'] && ($shown !== null || $w['mode'] !== '')) {
        throw new UserError(
            tr('The tax settings have changed, so the total is now {0}. Reload the page and check it.', money($w['total'])),
            409,
        );
    }
}
