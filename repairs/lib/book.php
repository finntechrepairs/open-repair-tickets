<?php
/**
 * Bookings: opening hours, the times on offer, and who has which one.
 *
 * A ticket has one booking at most. They are all in one file, bookings.json,
 * so that two people can never be given the same time. When a fee is due up
 * front, a time is only held for half an hour. It is free for others again the
 * moment that runs out, whether or not anything has cleared it away yet.
 */
if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit();
}

final class Bookings {
    const DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];
    const HOLD = 1800; // how long a time is kept while the customer pays
    const GRACE = 120; // and a little more before their payment link is closed, for somebody who is typing a card number
    const KEEP = 400 * 86400; // old bookings are forgotten after this
    const MOST = 5000;

    public function __construct(private Files $files) {}

    private function items(): array {
        return $this->files->read('bookings.json')['items'] ?? [];
    }
    private function change(callable $fn) {
        return $this->files->change('bookings.json', function (&$d) use ($fn) {
            $old = time() - self::KEEP;
            $d = ['items' => array_filter($d['items'] ?? [], fn($b) => $b['end'] > $old)];
            return $fn($d['items']);
        });
    }
    public function get(string $id): ?array {
        return $this->items()[$id] ?? null;
    }
    public function all(): array {
        return $this->items();
    }
    /** Does this booking keep its time from other people? */
    public static function holds(array $b): bool {
        return !$b['lost'] && ($b['until'] === 0 || $b['until'] > time());
    }
    /** Is it waiting for a fee, with time left? */
    public static function waiting(array $b): bool {
        return $b['until'] > time() && !$b['lost'];
    }

    /* ---- opening hours and free times ------------------------------------- */

    /** A time on a day where the shop is, or null if there is no such time, as when the clocks go forward. */
    public static function at($date, $time): ?int {
        if (!is_string($date) || !is_string($time) || !preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d$/D', "$date $time")) {
            return null;
        }
        $t = strtotime("$date $time:00");
        return $t !== false && date('Y-m-d H:i', $t) === "$date $time" ? $t : null;
    }
    /** When the shop is open on a day: [from, to] for each part of it. */
    public static function hours(string $date): array {
        foreach (setting('book_closed') as [$a, $z]) {
            if ($date >= $a && $date <= $z) {
                return [];
            }
        }
        $out = [];
        $day = self::DAYS[(int) date('N', (int) strtotime("$date 12:00")) - 1];
        foreach (setting('book_hours')[$day] ?? [] as [$a, $z]) {
            $out[] = [(int) strtotime("$date $a:00"), (int) strtotime("$date $z:00")];
        }
        return $out;
    }
    /** How many bookings are going on at the busiest moment of a stretch of time, leaving one of them out. */
    private static function busiest(array $items, int $from, int $to, string $but): int {
        $in = [];
        foreach ($items as $id => $b) {
            $end = $b['end'] + $b['buffer'];
            if ((string) $id !== $but && $b['start'] < $to && $end > $from && self::holds($b)) {
                if ($b['all']) {
                    return PHP_INT_MAX; // time blocked out for the whole shop
                }
                $in[] = [max($from, $b['start']), $end];
            }
        }
        $most = 0;
        foreach ($in as [$at]) {
            $most = max($most, count(array_filter($in, fn($x) => $x[0] <= $at && $x[1] > $at)));
        }
        return $most;
    }
    /** The times on offer on one day. Staff can use ones that are too soon for a customer. */
    private static function offered(array $items, string $date, string $but, bool $staff): array {
        $s = setting();
        $length = $s['book_length'] * 60;
        $buffer = $s['book_buffer'] * 60;
        // With a fee up front there has to be time to pay it before the booking starts.
        $first = time() + ($staff ? 0 : max($s['book_notice'] * 3600, $s['book_fee'] ? self::HOLD : 0));
        $out = [];
        foreach (self::hours($date) as [$open, $shut]) {
            // Only the bookings near this stretch of the day, so that a full calendar stays quick.
            $near = array_filter($items, fn($b) => $b['start'] < $shut + $buffer && $b['end'] + $b['buffer'] > $open);
            for ($t = $open; $t + $length <= $shut; $t += $length + $buffer) {
                if ($t > $first && self::busiest($near, $t, $t + $length + $buffer, $but) < $s['book_places']) {
                    $out[] = $t;
                }
            }
        }
        return $out;
    }
    /** Every time on offer, by day. $but is a booking to leave out, as somebody moving it can use its own time. */
    public function times(string $but = '', bool $staff = false): array {
        $items = array_filter($this->items(), fn($b) => $b['end'] + $b['buffer'] > time());
        $out = [];
        for ($i = 0; $i <= setting('book_ahead'); $i++) {
            $date = date('Y-m-d', (int) strtotime("today 12:00 +$i days"));
            $day = self::offered($items, $date, $but, $staff);
            if ($day) {
                $out[$date] = $day;
            }
        }
        return $out;
    }

    /* ---- taking and giving up a time -------------------------------------- */

    /**
     * Give a ticket a time, in place of any it has. Returns the booking, or null if the time is not free.
     * A customer can only have a time that is on offer. Staff can have any, and with $force even one that is taken.
     */
    public function take(string $id, int $start, string $by, array $o = []): ?array {
        $o += ['offered' => false, 'force' => false, 'until' => 0, 'pid' => '', 'label' => '', 'all' => false];
        $length = (int) ($o['length'] ?? setting('book_length')) * 60;
        $buffer = (int) ($o['buffer'] ?? setting('book_buffer')) * 60;
        return $this->change(function (&$items) use ($id, $start, $by, $o, $length, $buffer) {
            if ($o['offered']) {
                $ok =
                    $start < strtotime('today +' . (setting('book_ahead') + 1) . ' days') &&
                    in_array($start, self::offered($items, date('Y-m-d', $start), $id, false), true);
            } else {
                $ok = $o['force'] || self::busiest($items, $start, $start + $length + $buffer, $id) < setting('book_places');
            }
            if (!$ok) {
                return null;
            }
            if (!isset($items[$id]) && count($items) >= self::MOST) {
                throw new UserError(tr('The calendar is full.'), 409);
            }
            return $items[$id] = [
                'start' => $start,
                'end' => $start + $length,
                'buffer' => $buffer,
                'label' => $o['label'],
                'all' => $o['all'],
                'until' => $o['until'],
                'pid' => $o['pid'],
                'lost' => false,
                'seq' => ($items[$id]['seq'] ?? -1) + 1,
                'made' => time(),
                'by' => $by,
                'tried' => 0,
            ];
        });
    }
    /** Put a booking back as it was, when what came after it could not be done. Null takes it out. */
    public function undo(string $id, ?array $was): void {
        $this->change(function (&$items) use ($id, $was) {
            if ($was) {
                $items[$id] = $was;
            } else {
                unset($items[$id]);
            }
        });
    }
    /** Remember which payment a held time is waiting for. */
    public function waitFor(string $id, string $pid): void {
        $this->change(function (&$items) use ($id, $pid) {
            if (isset($items[$id])) {
                $items[$id]['pid'] = $pid;
            }
        });
    }
    /** The fee is paid, or staff say it need not be ($sure). Says 'kept', 'lost' if the time had run out and somebody
     *  else has it, or '' if it was not waiting. */
    public function keep(string $id, bool $sure = false): string {
        return $this->change(function (&$items) use ($id, $sure) {
            $b = $items[$id] ?? null;
            if (!$b || $b['until'] === 0 || $b['lost']) {
                return '';
            }
            $free =
                $b['start'] > time() &&
                self::busiest($items, $b['start'], $b['end'] + $b['buffer'], $id) < setting('book_places');
            if (!$sure && $b['until'] <= time() && !$free) {
                $items[$id]['lost'] = true;
                return 'lost';
            }
            $items[$id]['until'] = 0;
            return 'kept';
        });
    }
    /** Take a booking out. With $same, only if it has not changed since it was read. Returns what it was. */
    public function drop(string $id, ?array $same = null): ?array {
        return $this->change(function (&$items) use ($id, $same) {
            $b = $items[$id] ?? null;
            if (!$b || ($same && [$b['seq'], $b['until'], $b['lost']] !== [$same['seq'], $same['until'], $same['lost']])) {
                return null;
            }
            unset($items[$id]);
            return $b;
        });
    }
    /** Held times that have run out, for book_tidy(). Each is handed to one visitor at a time. */
    public function claimLate(int $most, string $only = ''): array {
        $late = fn($b) => $b['until'] > 0 && !$b['lost'] && $b['until'] < time() - self::GRACE && $b['tried'] < time() - 60;
        if (!array_filter($this->items(), $late)) {
            return []; // nearly always, and without waiting for anybody
        }
        return $this->change(function (&$items) use ($late, $most, $only) {
            $out = [];
            foreach ($items as $id => $b) {
                if (count($out) < $most && ($only === '' || $only === (string) $id) && $late($b)) {
                    $items[$id]['tried'] = time();
                    $out[$id] = $items[$id];
                }
            }
            return $out;
        });
    }
}
function ort_bookings(): Bookings {
    static $b = null;
    return $b ??= new Bookings(ort_files());
}

/* ---- a customer books ------------------------------------------------------ */

/** What somebody has to pay to keep a time, or null if nothing: no fee up front, or it has been paid. */
function book_fee(?array $t): ?array {
    $s = setting();
    $pay = ort_payments();
    // Only real payments. In test mode a customer would be asked for money that cannot move.
    if (!$s['book_fee'] || $s['fee_amount'] < 1 || $pay->mode() !== 'live' || ($t && $pay->fee($t['id'], ['paid']))) {
        return null;
    }
    $i = $t ? $pay->fee($t['id'], ['making', 'open']) : null;
    $w = Tax::work($pay->feeLines($t ?? []));
    $cur = $i['currency'] ?? $s['currency'];
    return [
        'label' => $i['label'] ?? $s['fee_label'],
        'total' => $i['amount'] ?? $w['total'],
        'shown' => money($i['amount'] ?? $w['total'], $cur),
        'taxes' => Tax::lines($i['taxes'] ?? $w['taxes'], $cur),
        'terms' => $s['book_terms'],
    ];
}
/** May a customer still move or cancel this themselves? */
function book_open(array $b): bool {
    return $b['lost'] || ($b['start'] > time() && $b['start'] - time() >= setting('book_notice') * 3600);
}
/**
 * A customer takes a time. $shown is the fee their page told them about. Returns the booking, and the page to pay on
 * if there is something to pay.
 */
function book_for(array $t, $start, $shown): array {
    $id = $t['id'];
    $books = ort_bookings();
    $pay = ort_payments();
    if (!setting('book_on')) {
        throw new UserError(tr('This shop is not taking bookings online.'), 409);
    }
    if ($t['archived'] || in_array($t['status'], Tickets::FINISHED, true)) {
        throw new UserError(tr('This repair is finished, so it cannot be booked in.'), 409);
    }
    if (!is_int($start)) {
        throw new UserError(tr('Choose a time.'));
    }
    $was = $books->get($id);
    $now = $was && Bookings::holds($was) && $was['end'] > time() ? $was : null;
    if ($now && !book_open($now)) {
        throw new UserError(tr('It is too late to change this online. Please send us a message instead.'), 409);
    }
    if ($was && $was['until'] > 0 && !$now && !$was['lost']) {
        // Their last half hour has run out. Close its payment link first, as the new one will have a new time on it.
        match (book_close($id, $was)) {
            'paid' => throw new UserError(tr('Your fee has just arrived. Please reload the page.'), 409),
            'busy' => throw new UserError(
                tr('Stripe did not answer, so nothing has changed. Please try again in a minute.'),
                503,
            ),
            default => null,
        };
    }
    // A time that is theirs already, such as one staff gave them, can be moved without paying.
    $fee = $now && !Bookings::waiting($now) ? null : book_fee($t);
    if ($fee && $shown !== $fee['total']) {
        throw new UserError(tr('The fee is now {0}. Please reload the page and check it.', $fee['shown']), 409);
    }
    // Moving a time that is being held does not give any longer to pay for it.
    $held = $fee && $now && Bookings::waiting($now) ? $now : null;
    $b = $books->take($id, $start, 'customer', [
        'offered' => true,
        'until' => $fee ? $held['until'] ?? time() + Bookings::HOLD : 0,
        'pid' => $held['pid'] ?? '',
    ]);
    if (!$b) {
        throw new UserError(tr('That time has just been taken. Please choose another.'), 409, 'taken');
    }
    if (!$fee) {
        if ($now) {
            book_close($id, $now); // it was waiting for a fee that is no longer asked for
        }
        return ['booking' => $b, 'url' => ''];
    }
    try {
        $i = $pay->fee($id, ['making', 'open']);
        $i ??= $pay->ask(
            $t,
            bin2hex(random_bytes(8)),
            'fee',
            [],
            $shown,
            tr('Pay by {0} to keep your time.', day_time($b['until'])),
        );
    } catch (UserError $e) {
        $books->undo($id, $was);
        book_settle($id); // the reason may be that it was paid a moment ago
        throw $e;
    }
    $books->waitFor($id, $i['id']);
    try {
        $i = $pay->build($id, $i['id']);
    } catch (PayError $e) {
        // The time is held all the same. Opening the payment link tries again.
        error_log(ORT_NAME . " payments: $id: " . $e->getMessage());
    }
    return ['booking' => ['pid' => $i['id']] + $b, 'url' => $pay->link($id, $i)];
}
/**
 * Close the payment link that was made for a held time. Says 'paid' if it turns out to have been paid, 'busy' if Stripe
 * did not answer, or 'closed'. A fee that staff had asked for anyway is looked up in the same way, but stays open.
 */
function book_close(string $id, array $b): string {
    $i = ort_payments()->get($id)['items'][$b['pid']] ?? null;
    if ($b['until'] === 0 || $b['lost'] || !$i || $i['state'] === 'void') {
        return 'closed';
    }
    $asked = ($i['memo'] ?? '') === '';
    try {
        $i = $asked ? ort_payments()->check($id, $b['pid']) : ort_payments()->cancel($id, $b['pid']);
    } catch (UserError $e) {
        error_log(ORT_NAME . " payments: $id: " . $e->getMessage());
        return 'busy';
    }
    return $i['state'] === 'paid' ? 'paid' : ($asked || $i['state'] === 'void' ? 'closed' : 'busy');
}
/** Something may have been paid: if a time was waiting for it, settle that and tell everybody. */
function book_settle(string $id): void {
    $b = ort_bookings()->get($id);
    if (!$b || $b['until'] === 0 || $b['lost'] || !ort_payments()->fee($id, ['paid'])) {
        return;
    }
    $what = ort_bookings()->keep($id);
    $b = ort_bookings()->get($id);
    $t = ort_tickets()->get($id);
    if ($what === '' || !$b || !$t) {
        return;
    }
    $at = day_time($b['start']);
    ort_tickets()->change($id, function (&$t) use ($what, $at) {
        Tickets::log(
            $t,
            'system',
            $what === 'kept'
                ? tr('Fee paid, booking confirmed: {0}', $at)
                : tr('Fee paid too late for {0}, which somebody else now has. The customer needs a new time.', $at),
            'customer',
        );
    });
    mail_booking($t, $b, $what === 'kept' ? 'booked' : 'lost');
    if ($what === 'lost') {
        mail_shop(
            tr('{0} needs a new time', $id),
            tr(
                'The customer paid after their half hour had run out, and somebody else has {0}. They have been asked to choose again.',
                $at,
            ),
        );
    }
}
/** Ask Stripe about the payment a held time is waiting for, at most every ten seconds. */
function book_check(string $id): void {
    $b = ort_bookings()->get($id);
    if (!$b || $b['until'] === 0 || $b['lost'] || $b['pid'] === '') {
        return;
    }
    $i = ort_payments()->get($id)['items'][$b['pid']] ?? null;
    if ($i && $i['state'] === 'open' && $i['checked'] < time() - 10) {
        try {
            ort_payments()->check($id, $b['pid']); // this settles the booking if it has been paid
        } catch (PayError $e) {
            error_log(ORT_NAME . " payments: $id: " . $e->getMessage());
        }
    }
}
/** Let go of held times whose half hour has run out: close the payment link, then tell the customer. */
function book_tidy(int $most = 3, string $only = ''): int {
    $n = 0;
    foreach (ort_bookings()->claimLate($most, $only) as $id => $b) {
        $id = (string) $id;
        $how = book_close($id, $b);
        // Paid at the last moment: closing it has read that back from Stripe and settled the booking.
        // If Stripe did not answer, try again later. Nobody is kept waiting, as the time is free already.
        if ($how === 'paid' || ($how === 'busy' && $b['until'] > time() - 86400)) {
            continue;
        }
        if (!ort_bookings()->drop($id, $b)) {
            continue;
        }
        $n++;
        $t = ort_tickets()->get($id);
        if ($t) {
            ort_tickets()->change($id, function (&$t) use ($b) {
                Tickets::log(
                    $t,
                    'system',
                    tr('The fee was not paid in time, so {0} is free again', day_time($b['start'])),
                    'customer',
                );
            });
            if (!$t['archived'] && !in_array($t['status'], Tickets::FINISHED, true)) {
                mail_booking($t, $b, 'released');
            }
        }
    }
    return $n;
}
/** Take a ticket's booking out, and close the payment link that only it was waiting for. */
function book_drop(string $id, ?array $b = null): ?array {
    $b ??= ort_bookings()->get($id);
    if (!$b) {
        return null;
    }
    match (book_close($id, $b)) {
        'paid' => throw new UserError(tr('The fee has just been paid, so the booking is confirmed. Reload the page.'), 409),
        'busy' => throw new UserError(tr('Stripe did not answer, so nothing has changed. Please try again in a minute.'), 503),
        default => null,
    };
    return ort_bookings()->drop($id);
}
/** What a customer may see of their booking, and whether they can book. */
function book_view(array $t): array {
    $s = setting();
    $id = $t['id'];
    $b = ort_bookings()->get($id);
    if ($b && $b['until'] > 0 && !$b['lost']) {
        book_check($id);
        book_settle($id);
        book_tidy(1, $id);
        $b = ort_bookings()->get($id);
    }
    if ($b && $b['until'] > 0 && !$b['lost'] && $b['until'] <= time()) {
        $b = null; // it has run out, and is waiting to be cleared away
    }
    $live = !in_array($t['status'], Tickets::FINISHED, true);
    $past = $b && $b['end'] <= time();
    $i = $b && $b['until'] > 0 ? ort_payments()->get($id)['items'][$b['pid']] ?? null : null;
    return [
        'booking' =>
            $b && !$past
                ? [
                    'start' => $b['start'],
                    'end' => $b['end'],
                    'state' => $b['lost'] ? 'lost' : ($b['until'] > 0 ? 'held' : 'booked'),
                    'until' => $b['lost'] ? 0 : $b['until'],
                    'pay' => $i && in_array($i['state'], ['making', 'open'], true) ? 'pay/?r=' . $id . '.' . $i['token'] : '',
                    'amount' => $i ? money($i['amount'], $i['currency']) : '',
                    'change' => $s['book_on'] && $live && book_open($b),
                    'note' => $s['book_note'],
                ]
                : null,
        'can' => $s['book_on'] && $live,
        'fee' => $s['book_on'] && $live && !($b && !$past && $b['until'] === 0) ? book_fee($t) : null,
    ];
}
/** What the pages need to show times. */
function book_boot(): array {
    return ['zone' => setting('timezone'), 'on' => setting('book_on')];
}

/* ---- telling people -------------------------------------------------------- */

/** A day and time in words, where the shop is, such as Tuesday 5 January 2027, 10:00. */
function day_time(int $ts): string {
    $day = [tr('Monday'), tr('Tuesday'), tr('Wednesday'), tr('Thursday'), tr('Friday'), tr('Saturday'), tr('Sunday')][
        (int) date('N', $ts) - 1
    ];
    // This goes inside sentences. English and German keep the capital there, most languages do not.
    $day = in_array(setting('language'), ['en', 'de'], true) ? $day : mb_strtolower($day, 'UTF-8');
    return tr('{0} {1}, {2}', $day, long_date(date('Y-m-d', $ts)), date('H:i', $ts));
}
/** The booking as a file that calendar apps open: https://www.rfc-editor.org/rfc/rfc5545 */
function book_ics(array $t, array $b): string {
    $esc = fn(string $s) => str_replace(['\\', ';', ',', "\r", "\n"], ['\\\\', '\;', '\,', '', '\n'], $s);
    $utc = fn(int $ts) => gmdate('Ymd\THis\Z', $ts);
    $host = preg_replace('/[^A-Za-z0-9.-]/', '', (string) parse_url(setting('url'), PHP_URL_HOST)) ?: 'localhost';
    $note = trim(setting('book_note') . "\n\n" . ort_url('?r=' . $t['id']));
    $out = '';
    foreach (
        [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Open Repair Tickets//EN',
            'METHOD:PUBLISH',
            'BEGIN:VEVENT',
            'UID:' . $t['id'] . '@' . $host,
            'SEQUENCE:' . $b['seq'],
            'DTSTAMP:' . $utc($b['made']),
            'DTSTART:' . $utc($b['start']),
            'DTEND:' . $utc($b['end']),
            'SUMMARY:' . $esc(tr('{0}: repair {1}', setting('shop_name'), $t['id'])),
            'DESCRIPTION:' . $esc($note),
            'BEGIN:VALARM',
            'ACTION:DISPLAY',
            'TRIGGER:-PT2H',
            'DESCRIPTION:' . $esc(tr('{0}: repair {1}', setting('shop_name'), $t['id'])),
            'END:VALARM',
            'END:VEVENT',
            'END:VCALENDAR',
        ]
        as $l
    ) {
        // A line can be 75 bytes at most. Longer ones carry on after a space, without cutting a letter in two.
        for ($first = true; $l !== ''; $first = false) {
            $part = mb_strcut($l, 0, $first ? 75 : 74, 'UTF-8');
            $out .= ($first ? '' : ' ') . $part . "\r\n";
            $l = substr($l, strlen($part));
        }
    }
    return $out;
}
function book_file(array $t, array $b): array {
    return [$t['id'] . '.ics', 'text/calendar; charset=UTF-8; method=PUBLISH', book_ics($t, $b)];
}
/** The lines about a booking in an email. */
function book_lines(array $b, string $what, string $url = '', string $amount = ''): array {
    $at = day_time($b['start']);
    $note = setting('book_note');
    $note = $note === '' ? [] : ['', $note];
    return match ($what) {
        'booked' => [tr('You are booked in: {0}', $at), ...$note],
        'moved' => [tr('Your booking has moved to: {0}', $at), ...$note],
        'cancelled' => [tr('Your booking for {0} has been cancelled.', $at)],
        'held' => [
            tr('We are holding this time for you: {0}', $at),
            '',
            tr('To keep it, pay the {0} fee by {1}:', $amount, date('H:i', $b['until'])),
            $url,
            ...setting('book_terms') === '' ? [] : ['', setting('book_terms')],
        ],
        'released' => [
            tr('We held {0} for you, but the fee was not paid in time, so others can book it again.', $at),
            '',
            tr('You have not been charged. You can choose another time on the page below.'),
        ],
        'lost' => [
            tr('Thank you, we have your fee.'),
            '',
            tr('It came after the half hour we could hold {0} for you, and somebody else has booked that time.', $at),
            '',
            tr('Please choose another time on the page below. There is nothing more to pay for it.'),
        ],
    };
}
function mail_booking(array $t, array $b, string $what, string $url = '', string $amount = ''): bool {
    $id = $t['id'];
    return mail_customer(
        $t,
        match ($what) {
            'booked' => tr('Your booking for repair {0}', $id),
            'moved' => tr('Your booking for repair {0} has moved', $id),
            'cancelled' => tr('Your booking for repair {0} is cancelled', $id),
            'held' => tr('Pay to keep your time for repair {0}', $id),
            'released' => tr('Your time for repair {0} was not kept', $id),
            'lost' => tr('Please choose a new time for repair {0}', $id),
        },
        book_lines($b, $what, $url, $amount),
        $t['source'] !== 'form', // a stranger may have typed the name
        in_array($what, ['booked', 'moved'], true) ? [book_file($t, $b)] : [],
    );
}

/* ---- reading opening hours ------------------------------------------------ */

/** Read opening hours somebody typed, such as 9-12:30, 13:30-17:00 or 9am to 5pm. */
function read_hours($v): array {
    $out = [];
    foreach (explode(',', line($v, 200)) as $part) {
        $part = trim($part);
        if ($part === '') {
            continue;
        }
        $one = '(\d{1,2})(?:[:.](\d\d))?\s*(am|pm)?';
        $bad = new UserError(tr('"{0}" is not a time the app can read. Write opening hours like 9:00-17:00.', $part));
        if (!preg_match("/^$one\s*(?:-|–|—|to)\s*$one$/iu", $part, $m)) {
            throw $bad;
        }
        $read = function (string $h, string $min, string $half) use ($bad): string {
            $h = (int) $h;
            if ($half !== '') {
                if ($h < 1 || $h > 12) {
                    throw $bad;
                }
                $h = ($h % 12) + (strtolower($half) === 'pm' ? 12 : 0);
            }
            if ($h > 23 || (int) $min > 59) {
                throw $bad;
            }
            return sprintf('%02d:%02d', $h, (int) $min);
        };
        $a = $read($m[1], $m[2] ?? '', $m[3] ?? '');
        $z = $read($m[4], $m[5] ?? '', $m[6] ?? '');
        if ($z <= $a) {
            throw new UserError(tr('"{0}" closes before it opens. Use the 24-hour clock, such as 9:00-17:00.', $part));
        }
        $out[] = [$a, $z];
    }
    sort($out);
    foreach ($out as $i => $x) {
        if ($i && $x[0] < $out[$i - 1][1]) {
            throw new UserError(tr('Two of the opening hours on one day overlap.'));
        }
    }
    if (count($out) > 4) {
        throw new UserError(tr('A day can have up to {0} opening hours.', 4));
    }
    return $out;
}
