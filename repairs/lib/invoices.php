<?php
/**
 * The app's own invoices, for repairs that are not billed through Stripe.
 *
 * Numbers follow on from one another without gaps and are never used twice. An
 * invoice cannot be changed once it is made. Cancelling one makes a credit note
 * for it, with the next number. Each keeps its own copy of everything printed
 * on it, so changing Settings or the ticket changes only later ones.
 *
 * One file for each ticket in invoices/, and the last number in invoices.json.
 */
if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit();
}

require_once __DIR__ . '/pdf.php';

final class Invoices {
    const MOST_LINES = 40;
    const LAST = 99999999;

    public function __construct(private Files $files) {}

    /** How somebody can pay without Stripe. */
    public static function ways(): array {
        return ['cash' => tr('Cash'), 'card' => tr('Card'), 'transfer' => tr('Bank transfer'), 'other' => tr('Another way')];
    }
    public function get(string $t): array {
        return (Tickets::validId($t) ? $this->files->read("invoices/$t.json") : null) ?? ['ticket' => $t, 'items' => []];
    }
    public function all(): array {
        return array_map(fn($f) => $this->get(basename($f, '.json')), glob($this->files->path('invoices/*.json')) ?: []);
    }
    /** The invoice a ticket has now, if it has one that has not been cancelled. */
    public function current(string $t): ?array {
        foreach ($this->get($t)['items'] as $i) {
            if ($i['kind'] === 'invoice' && $i['state'] !== 'cancelled') {
                return $i;
            }
        }
        return null;
    }
    private function change(string $t, callable $fn) {
        if (!Tickets::validId($t)) {
            throw new UserError(tr('That ticket was not found.'), 404);
        }
        $this->files->folder('invoices');
        // The same lock as Stripe's requests for this ticket, so that it can never end up with a bill from both.
        return $this->files->locked("pay-$t", function () use ($t, $fn) {
            $r = $this->get($t);
            $was = $r;
            $out = $fn($r);
            if ($r !== $was) {
                $this->files->write("invoices/$t.json", $r);
            }
            return $out;
        });
    }

    /* ---- numbers ---------------------------------------------------------- */

    /** Add an invoice or credit note under the next number, and save it while nobody else can take that number. */
    private function add(array &$r, array $i): array {
        return $this->files->locked('invoices.json', function () use (&$r, $i) {
            $d = $this->last();
            $i['n'] = $d['last'] + 1;
            if ($i['n'] > self::LAST) {
                throw new UserError(tr('There are no invoice numbers left.'), 409);
            }
            $i['number'] = setting('invoice_prefix') . str_pad((string) $i['n'], 4, '0', STR_PAD_LEFT);
            $r['items'][] = $i;
            // Said first and done second. If the second step fails, last() sees that the number was never used.
            $this->files->write('invoices.json', ['last' => $i['n'], 'ticket' => $r['ticket']]);
            foreach ($r['items'] as &$x) {
                if ($i['kind'] === 'credit' && $x['number'] === $i['other']) {
                    $x['other'] = $i['number'];
                }
            }
            unset($x);
            $this->files->write("invoices/{$r['ticket']}.json", $r);
            $this->files->write('invoices.json', ['last' => $i['n'], 'ticket' => '']);
            return $i;
        });
    }
    /** The last number used. */
    private function last(): array {
        $d = ($this->files->read('invoices.json') ?? []) + ['last' => 0, 'ticket' => ''];
        if ($d['ticket'] !== '' && !in_array($d['last'], array_column($this->get($d['ticket'])['items'], 'n'), true)) {
            $d['last']--;
        }
        return $d;
    }
    public function next(): int {
        return $this->last()['last'] + 1;
    }
    /** For a shop that has made invoices before: carry on from its own numbers. It can only go up. */
    public function startAt($n): void {
        $n = is_int($n) ? (string) $n : (is_string($n) ? trim($n) : '');
        $this->files->locked('invoices.json', function () use ($n) {
            $next = $this->next();
            if (!preg_match('/^\d{1,8}$/D', $n) || (int) $n < $next) {
                throw new UserError(tr('The next number must be {0} or more, as the ones before it have been used.', $next));
            }
            if ((int) $n !== $next) {
                $this->files->write('invoices.json', ['last' => (int) $n - 1, 'ticket' => '']);
            }
        });
    }

    /* ---- making and changing ---------------------------------------------- */

    private static function date($v, string $else): string {
        return is_string($v) &&
            preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D', $v, $m) &&
            checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            ? $v
            : $else;
    }
    public static function readLines($v): array {
        $out = [];
        foreach (array_slice(is_array($v) ? $v : [], 0, self::MOST_LINES + 1) as $x) {
            $x = is_array($x) ? $x : [];
            $d = line($x['d'] ?? '', 200);
            $p = $x['p'] ?? null;
            $q = $x['q'] ?? 1;
            if ($d === '' || !is_int($p) || $p === 0 || abs($p) > Payments::MAX) {
                throw new UserError(tr('Every line needs a description and an amount.'));
            }
            if (!is_int($q) || $q < 1 || $q > 999) {
                throw new UserError(tr('Enter a whole number from {0} to {1}.', 1, 999));
            }
            $out[] = ['d' => $d, 'q' => $q, 'p' => $p, 't' => ($x['t'] ?? true) === true];
        }
        if (!$out || count($out) > self::MOST_LINES) {
            throw new UserError(tr('An invoice needs between 1 and {0} lines.', self::MOST_LINES));
        }
        return $out;
    }

    /** Make an invoice. Repeating the same pid returns the first one, so a double tap cannot make two. */
    public function make(array $ticket, array $in): array {
        $s = setting();
        if (!$s['invoice_on']) {
            throw new UserError(tr('Your own invoices are switched off. The owner can switch them on in Settings.'), 409);
        }
        $pid = $in['pid'] ?? '';
        if (!is_string($pid) || !preg_match('/^[a-f0-9]{16}$/D', $pid)) {
            throw new UserError(tr('That request was not understood.'));
        }
        $lines = self::readLines($in['lines'] ?? null);
        $w = Tax::work($lines);
        check_total($w, $in['total'] ?? null);
        if ($w['total'] < 0 || $w['total'] > Payments::MAX) {
            throw new UserError(tr('The total must be between {0} and {1}.', money(0), money(Payments::MAX)));
        }
        $name = line($in['name'] ?? '', 120);
        if ($name === '') {
            throw new UserError(tr('Say who the invoice is for.'));
        }
        $today = date('Y-m-d');
        $how = $in['paid'] ?? '';
        $how = is_string($how) && isset(self::ways()[$how]) && $w['total'] > 0 ? $how : '';
        $done = $how !== '' || $w['total'] === 0;
        $i = [
            'pid' => $pid,
            'kind' => 'invoice',
            'made' => time(),
            'date' => $today,
            'supply' => self::date($in['supply'] ?? '', $today),
            'due' => date('Y-m-d', strtotime("$today 12:00 +{$s['due_days']} days")),
            'currency' => $s['currency'],
            'lang' => ort_language(),
            'from' => [
                'shop' => $s['shop_name'],
                'text' => $s['invoice_from'],
                'email' => $s['shop_email'],
                'tax_id' => $s['tax_id'],
                'pay' => $s['invoice_pay'],
                'footer' => $s['invoice_footer'],
                'accent' => $s['accent'],
                'paper' => $s['paper'],
            ],
            'to' => ['name' => $name, 'address' => text($in['address'] ?? '', 400), 'email' => $ticket['customer']['email']],
            'device' => Tickets::device($ticket),
            'serial' => $ticket['device']['serial'],
            'note' => text($in['note'] ?? '', 1000),
            'lines' => $lines,
            ...$w,
            'state' => $done ? 'paid' : 'open',
            'paid_on' => $done ? $today : '',
            'paid_how' => $how,
            'emailed' => 0,
            'other' => '',
        ];
        $odd = invoice_pdf(['number' => '', 'n' => 0] + $i, $ticket['id'])->missing(
            implode(' ', [$name, $i['to']['address'], $i['device'], $i['serial'], $i['note'], ...array_column($lines, 'd')]),
        );
        if ($odd) {
            throw new UserError(
                tr(
                    'The PDF cannot show these characters: {0}. Please write that part another way.',
                    implode(' ', array_slice($odd, 0, 12)),
                ),
            );
        }
        return $this->change($ticket['id'], function (&$r) use ($i, $ticket) {
            foreach ($r['items'] as $x) {
                if ($x['pid'] === $i['pid']) {
                    return $x;
                }
            }
            if ($this->current($ticket['id'])) {
                throw new UserError(tr('This repair already has an invoice. Cancel it first if you need to change it.'), 409);
            }
            if (ort_payments()->hasBill($ticket['id'])) {
                throw new UserError(tr('This repair is billed through Stripe, which makes its own invoice.'), 409);
            }
            return $this->add($r, $i);
        });
    }
    private function &pick(array &$r, $n): array {
        foreach ($r['items'] as &$i) {
            if ($i['n'] === $n) {
                return $i;
            }
        }
        throw new UserError(tr('That invoice was not found.'), 404);
    }
    /** Cancel an invoice, and make the credit note that says so. */
    public function cancel(string $t, $n): array {
        return $this->change($t, function (&$r) use ($n) {
            $i = &$this->pick($r, $n);
            if ($i['kind'] !== 'invoice' || $i['state'] === 'cancelled') {
                throw new UserError(tr('That has already been cancelled.'), 409);
            }
            $i['state'] = 'cancelled';
            $c =
                [
                    'pid' => bin2hex(random_bytes(8)),
                    'kind' => 'credit',
                    'made' => time(),
                    'date' => date('Y-m-d'),
                    'due' => '',
                    'state' => 'credit',
                    'other' => $i['number'],
                    'other_date' => $i['date'],
                    'paid_on' => '',
                    'paid_how' => '',
                    'emailed' => 0,
                ] + $i;
            unset($i); // or adding to the list would go through it
            return $this->add($r, $c);
        });
    }
    /** Mark an invoice as paid, or as not paid after all when $how is empty. */
    public function paid(string $t, $n, $how, $on): array {
        return $this->change($t, function (&$r) use ($n, $how, $on) {
            $i = &$this->pick($r, $n);
            if ($i['kind'] !== 'invoice' || $i['state'] === 'cancelled') {
                throw new UserError(tr('That has already been cancelled.'), 409);
            }
            if ($i['total'] === 0) {
                return $i;
            }
            $yes = is_string($how) && isset(self::ways()[$how]);
            $today = date('Y-m-d');
            $i['state'] = $yes ? 'paid' : 'open';
            $i['paid_how'] = $yes ? $how : '';
            $i['paid_on'] = $yes ? min($today, self::date($on, $today)) : '';
            return $i;
        });
    }
    public function find(string $t, $n): ?array {
        foreach ($this->get($t)['items'] as $i) {
            if ((string) $i['n'] === (is_scalar($n) ? (string) $n : '')) {
                return $i;
            }
        }
        return null;
    }

    /* ---- sending ------------------------------------------------------------ */

    public function pdf(string $t, array $i): string {
        $was = ort_language();
        ort_language($i['lang']);
        try {
            return invoice_pdf($i, $t)->output();
        } finally {
            ort_language($was);
        }
    }
    public static function fileName(array $i): string {
        return preg_replace('/[^A-Za-z0-9._-]+/', '-', $i['number']) . '.pdf';
    }
    /** Email it to the customer as a PDF. */
    public function mail(array $t, array $i): bool {
        $amt = money($i['total'], $i['currency']);
        $credit = $i['kind'] === 'credit';
        $l = [
            $credit
                ? tr('Credit note {0} for {1} is attached. It cancels invoice {2}.', $i['number'], $amt, $i['other'])
                : tr('Invoice {0} for {1} is attached.', $i['number'], $amt),
        ];
        if (!$credit && $i['state'] === 'paid') {
            $l[] = tr('It has been paid. Thank you.');
        } elseif (!$credit && $i['total'] > 0) {
            $l[] = tr('Please pay by {0}.', long_date($i['due']));
            if ($i['from']['pay'] !== '') {
                array_push($l, '', $i['from']['pay']);
            }
        }
        $ok = mail_customer(
            $t,
            $credit
                ? tr('Credit note {0} for repair {1}', $i['number'], $t['id'])
                : tr('Invoice {0} for repair {1}', $i['number'], $t['id']),
            $l,
            true,
            [[self::fileName($i), 'application/pdf', $this->pdf($t['id'], $i)]],
        );
        if ($ok) {
            $this->change($t['id'], function (&$r) use ($i) {
                $x = &$this->pick($r, $i['n']);
                $x['emailed'] = time();
            });
        }
        return $ok;
    }

    /* ---- what the pages show ---------------------------------------------- */

    public function forStaff(string $t): array {
        return array_map(
            fn($i) => array_diff_key($i, ['from' => 1, 'pid' => 1, 'lang' => 1]) + [
                'symbol' => ORT_CURRENCIES[$i['currency']][0],
                'late' => $i['state'] === 'open' && $i['due'] < date('Y-m-d'),
            ],
            $this->get($t)['items'],
        );
    }
    public function forCustomer(string $t): array {
        return array_map(
            fn($i) => [
                'n' => $i['n'],
                'number' => $i['number'],
                'credit' => $i['kind'] === 'credit',
                'amount' => money($i['total'], $i['currency']),
                'state' => $i['state'],
                'made' => $i['made'],
                'due' => $i['due'],
            ],
            $this->get($t)['items'],
        );
    }
    /** For the board: [text, is it paid?] by ticket. */
    public function tags(): array {
        $out = [];
        foreach ($this->all() as $r) {
            foreach ($r['items'] as $i) {
                if ($i['kind'] === 'invoice' && $i['state'] !== 'cancelled' && $i['total'] > 0) {
                    $paid = $i['state'] === 'paid';
                    $amt = money($i['total'], $i['currency']);
                    $out[$r['ticket']][] = [$paid ? tr('{0} paid', $amt) : tr('{0} unpaid', $amt), $paid];
                }
            }
        }
        return $out;
    }
    /** Every invoice and credit note, and every real Stripe request, newest first. Credit notes are below zero. */
    public function list(): array {
        $out = [];
        $names = [];
        foreach ($this->all() as $r) {
            foreach ($r['items'] as $i) {
                $by = $i['kind'] === 'credit' ? -1 : 1;
                $out[] = [
                    'ts' => $i['made'],
                    'date' => $i['date'],
                    'number' => $i['number'],
                    'n' => $i['n'],
                    'kind' => $i['kind'],
                    'ticket' => $r['ticket'],
                    'name' => $i['to']['name'],
                    'currency' => $i['currency'],
                    'net' => $by * $i['net'],
                    'tax' => $by * $i['tax'],
                    'taxes' => array_map(fn($t) => [Tax::name($t), $by * $t['amount']], $i['taxes']),
                    'total' => $by * $i['total'],
                    'state' => $i['state'],
                    'late' => $i['state'] === 'open' && $i['due'] < date('Y-m-d'),
                    'paid_on' => $i['paid_on'],
                    'paid_how' => self::ways()[$i['paid_how']] ?? '',
                    'refunded' => 0,
                ];
            }
        }
        $pay = ort_payments();
        foreach ($pay->all() as $r) {
            foreach ($r['items'] as $i) {
                if (!$i['live'] || !in_array($i['state'], ['open', 'paid'], true)) {
                    continue;
                }
                $names[$r['ticket']] ??= ort_tickets()->get($r['ticket'])['customer']['name'] ?? '';
                $out[] = [
                    'ts' => $i['created'],
                    'date' => date('Y-m-d', $i['created']),
                    'number' => $i['number'],
                    'n' => 0,
                    'kind' => 'stripe',
                    'ticket' => $r['ticket'],
                    'name' => $names[$r['ticket']],
                    'currency' => $i['currency'],
                    'net' => $i['amount'] - ($i['tax'] ?? 0),
                    'tax' => $i['tax'] ?? 0,
                    'taxes' => array_map(fn($t) => [Tax::name($t), $t['amount']], $i['taxes'] ?? []),
                    'total' => $i['amount'],
                    'state' => $i['state'],
                    'late' => false,
                    'paid_on' => $i['paid_at'] ? date('Y-m-d', $i['paid_at']) : '',
                    'paid_how' => $i['paid_at'] ? 'Stripe' : '',
                    'refunded' => $i['refunded'],
                ];
            }
        }
        usort($out, fn($a, $b) => [$b['ts'], $b['n']] <=> [$a['ts'], $a['n']]);
        return $out;
    }
    /** The list as a spreadsheet file. $month is such as 2027-01, or empty for everything. */
    public function csv(string $month): string {
        $rows = array_reverse(array_filter($this->list(), fn($x) => $month === '' || str_starts_with($x['date'], $month)));
        $taxes = array_values(array_unique(array_merge(...array_map(fn($x) => array_column($x['taxes'], 0), $rows), ...[[]])));
        $kinds = ['invoice' => tr('Invoice'), 'credit' => tr('Credit note'), 'stripe' => tr('Stripe invoice')];
        $states = ['open' => tr('Unpaid'), 'paid' => tr('Paid'), 'cancelled' => tr('Cancelled'), 'credit' => ''];
        $sum = fn(int $n) => number_format($n / 100, 2, '.', '');
        $out = [
            [
                tr('Date'),
                tr('Number'),
                tr('Type'),
                tr('Repair'),
                tr('Customer'),
                tr('Currency'),
                tr('Before tax'),
                ...$taxes,
                tr('Total'),
                tr('State'),
                tr('Paid on'),
                tr('Paid by'),
                tr('Refunded in Stripe'),
            ],
        ];
        foreach ($rows as $x) {
            $by = array_column($x['taxes'], 1, 0);
            $out[] = [
                $x['date'],
                $x['number'],
                $kinds[$x['kind']],
                $x['ticket'],
                $x['name'],
                strtoupper($x['currency']),
                $sum($x['net']),
                ...array_map(fn($t) => $sum($by[$t] ?? 0), $taxes),
                $sum($x['total']),
                $states[$x['state']],
                $x['paid_on'],
                $x['paid_how'],
                $sum($x['refunded']),
            ];
        }
        $cell = function (string $v): string {
            // A name that starts like a sum would be worked out by a spreadsheet. A quote mark in front stops that.
            $v = preg_match('/^[=+\-@\t\r]/', $v) && !preg_match('/^-?\d+\.\d\d$/D', $v) ? "'" . $v : $v;
            return '"' . str_replace('"', '""', $v) . '"';
        };
        return "\u{FEFF}" . implode('', array_map(fn($r) => implode(',', array_map($cell, $r)) . "\r\n", $out));
    }
}
function ort_invoices(): Invoices {
    static $i = null;
    return $i ??= new Invoices(ort_files());
}
/** Send an invoice to the browser as a file to keep. */
function send_invoice(string $ticket, array $i): never {
    $pdf = ort_invoices()->pdf($ticket, $i);
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . Invoices::fileName($i) . '"');
    header('Content-Length: ' . strlen($pdf));
    header('Cache-Control: private, no-store');
    echo $pdf;
    exit();
}
/** A date in words, such as 1 January 2027. */
function long_date(string $d): string {
    [$y, $m, $day] = array_map('intval', explode('-', $d));
    return [
        tr('{0} January {1}', $day, $y),
        tr('{0} February {1}', $day, $y),
        tr('{0} March {1}', $day, $y),
        tr('{0} April {1}', $day, $y),
        tr('{0} May {1}', $day, $y),
        tr('{0} June {1}', $day, $y),
        tr('{0} July {1}', $day, $y),
        tr('{0} August {1}', $day, $y),
        tr('{0} September {1}', $day, $y),
        tr('{0} October {1}', $day, $y),
        tr('{0} November {1}', $day, $y),
        tr('{0} December {1}', $day, $y),
    ][$m - 1];
}

/* ---- what the PDF looks like ---------------------------------------------- */

function invoice_pdf(array $i, string $ticket): Pdf {
    $from = $i['from'];
    $credit = $i['kind'] === 'credit';
    $title = $credit ? tr('Credit note') : tr('Invoice');
    [$w, $h] = $from['paper'] === 'letter' ? [612.0, 792.0] : [595.28, 841.89];
    $rtl = (ort_wording(ort_language())['@dir'] ?? '') === 'rtl';
    $pdf = new Pdf($w, $h, $rtl, $title . ' ' . $i['number'], ort_language());
    $edge = 48.0;
    $far = $w - $edge;
    $grey = '#5b6772';
    $line = '#d5dce2';
    $y = 0.0;
    $amt = fn(int $n) => ($n < 0 ? '-' : '') . ORT_CURRENCIES[$i['currency']][0] . number_format(abs($n) / 100, 2);
    $page = function () use ($pdf, $w, $from, $edge, &$y): void {
        $pdf->page();
        $pdf->box(0, 0, $w, 6, preg_match('/^#[0-9a-f]{6}$/Di', $from['accent']) ? $from['accent'] : '#4aa3ff');
        $y = $edge + 12;
    };
    /** Start a new page unless there is this much room left above the page number. */
    $room = function (float $need) use ($page, $h, $edge, &$y): bool {
        if ($y + $need <= $h - $edge - 14) {
            return false;
        }
        $page();
        return true;
    };
    /** Lines of text, one under another. */
    $say = function (float $x, string $s, float $size, float $wide, bool $bold = false, string $colour = '#1b232b') use (
        $pdf,
        $room,
        &$y,
    ): void {
        foreach ($s === '' ? [] : explode("\n", $s) as $para) {
            $way = Letters::rtl($para);
            foreach ($pdf->wrap($para, $wide, $size, $bold) as $l) {
                $room($size * 1.4);
                $pdf->text($x, $y, $l, $size, $bold, $colour, false, $way);
                $y += $size * 1.4;
            }
        }
    };

    $page();
    /* Who it is from, and its number and dates beside that. */
    $top = $y;
    $half = ($far - $edge) * 0.52;
    $y += 8;
    $say($edge, $from['shop'], 17, $half, true);
    $say($edge, $from['text'], 9.5, $half, false, $grey);
    $say($edge, $from['email'], 9.5, $half, false, $grey);
    $say($edge, $i['tax'] !== 0 || $i['taxes'] ? $from['tax_id'] : '', 9.5, $half, false, $grey);
    $left = $y;
    $y = $top + 8;
    $pdf->text($far, $y, $title, 20, true, '#1b232b', true);
    $y += 24;
    $facts = [
        [tr('Number'), $i['number']],
        [tr('Date'), long_date($i['date'])],
        $credit ? [tr('For invoice'), $i['other'] . ', ' . long_date($i['other_date'])] : null,
        !$credit && $i['supply'] !== $i['date'] ? [tr('Work done'), long_date($i['supply'])] : null,
        !$credit && $i['state'] === 'open' && $i['total'] > 0 ? [tr('Pay by'), long_date($i['due'])] : null,
        [tr('Repair'), $ticket],
    ];
    foreach (array_filter($facts) as [$k, $v]) {
        $pdf->text($far, $y, $v, 9.5, false, '#1b232b', true);
        $pdf->text($far - max(96, $pdf->width($v, 9.5) + 12), $y, $k, 9.5, false, $grey, true);
        $y += 14;
    }
    $y = max($y, $left) + 16;

    /* Who it is for, and what was repaired. */
    $top = $y;
    $say($edge, $credit ? tr('Credit to') : tr('Invoice to'), 9, $half, false, $grey);
    $say($edge, $i['to']['name'], 10.5, $half, true);
    $say($edge, $i['to']['address'], 9.5, $half);
    $say($edge, $i['to']['email'], 9.5, $half);
    $left = $y;
    if ($i['device'] !== '' && $pdf->pages() === 1) {
        $y = $top;
        $x = $edge + $half + 20;
        $say($x, tr('Device'), 9, $far - $x, false, $grey);
        $say($x, $i['device'], 9.5, $far - $x);
        $say($x, $i['serial'] !== '' ? tr('Serial number {0}', $i['serial']) : '', 9.5, $far - $x);
    }
    $y = max($y, $left) + 14;

    /* The lines. */
    $taxed = $i['mode'] !== '';
    $cols = [$far, $far - 94, $far - 184, $far - 232]; // where the amount, the price each and the quantity end, and the rest starts
    $rates = implode(' + ', array_map(fn($t) => Tax::name($t), $i['taxes']));
    $head = function () use ($pdf, $cols, $edge, $far, $grey, $line, &$y): void {
        $y += 8;
        $pdf->text($edge, $y, tr('Description'), 9, false, $grey);
        $pdf->text($cols[2], $y, tr('Quantity'), 9, false, $grey, true);
        $pdf->text($cols[1], $y, tr('Price each'), 9, false, $grey, true);
        $pdf->text($cols[0], $y, tr('Amount'), 9, false, $grey, true);
        $y += 7;
        $pdf->box($edge, $y, $far - $edge, 0.8, '#1b232b');
        $y += 15;
    };
    $head();
    foreach ($i['lines'] as $l) {
        $text = $pdf->wrap($l['d'], $cols[3] - $edge, 9.5);
        // With one rate for everything, the totals say it. With a mixture, each line has to.
        $note = $taxed && in_array(false, array_column($i['lines'], 't'), true) ? ($l['t'] ? $rates : tr('No tax')) : '';
        $note = $note === '' ? [] : $pdf->wrap($note, $cols[3] - $edge, 8);
        if ($room(13.3 * count($text) + 11 * count($note) + 8)) {
            $head();
        }
        $pdf->text($cols[2], $y, (string) $l['q'], 9.5, false, '#1b232b', true);
        $pdf->text($cols[1], $y, $amt($l['p']), 9.5, false, '#1b232b', true);
        $pdf->text($cols[0], $y, $amt($l['p'] * $l['q']), 9.5, false, '#1b232b', true);
        foreach ($text as $x) {
            $pdf->text($edge, $y, $x, 9.5, rtl: Letters::rtl($l['d']));
            $y += 13.3;
        }
        foreach ($note as $x) {
            $pdf->text($edge, $y - 1, $x, 8, false, $grey);
            $y += 11;
        }
        $pdf->box($edge, $y - 5, $far - $edge, 0.5, $line);
        $y += 11;
    }

    /* The totals. */
    $sums = [];
    if ($taxed) {
        $sums[] = [tr('Total before tax'), $i['net']];
        foreach ($i['taxes'] as $t) {
            $sums[] = [Tax::name($t), $t['amount']];
        }
    }
    $room(16 * count($sums) + 60);
    $y += 4;
    foreach ($sums as [$k, $v]) {
        $pdf->text($far - 100, $y, $k, 9.5, false, $grey, true);
        $pdf->text($far, $y, $amt($v), 9.5, false, '#1b232b', true);
        $y += 15;
    }
    $y += 4;
    $pdf->text($far - 100, $y, $credit ? tr('Total credited') : tr('Total'), 12, true, '#1b232b', true);
    $pdf->text($far, $y, $amt($i['total']), 12, true, '#1b232b', true);
    $y += 15;
    if ($taxed && $i['mode'] === 'in') {
        $pdf->text($far, $y, tr('The prices on each line include tax.'), 8.5, false, $grey, true);
        $y += 13;
    }
    $y += 10;

    /* Whether it has been paid, and how to. */
    $all = $far - $edge;
    if (!$credit && $i['state'] === 'cancelled') {
        $say($edge, tr('Cancelled. See credit note {0}.', $i['other']), 11, $all, true, '#a5281b');
    } elseif (!$credit && $i['total'] === 0) {
        $say($edge, tr('Nothing to pay'), 11, $all, true);
    } elseif (!$credit && $i['state'] === 'paid') {
        $how = Invoices::ways()[$i['paid_how']] ?? '';
        $say($edge, tr('Paid on {0} ({1})', long_date($i['paid_on']), $how), 11, $all, true, '#14663f');
    } elseif (!$credit && $i['total'] > 0) {
        $say($edge, tr('To pay: {0} by {1}', $amt($i['total']), long_date($i['due'])), 11, $all, true);
        if ($from['pay'] !== '') {
            $y += 2;
            $say($edge, $from['pay'], 9.5, $all);
        }
    }
    foreach ([$i['note'], $from['footer']] as $k => $s) {
        if ($s !== '') {
            $y += 10;
            $say($edge, $s, $k ? 8.5 : 9.5, $all, false, $k ? $grey : '#1b232b');
        }
    }
    if ($pdf->pages() > 1) {
        $pdf->onEach(
            fn(int $n, int $of) => $pdf->text($far, $h - $edge + 14, tr('Page {0} of {1}', $n, $of), 8.5, false, $grey, true),
        );
    }
    return $pdf;
}
