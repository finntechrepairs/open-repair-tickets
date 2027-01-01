<?php
/**
 * Everything the staff page can ask for. Each request names one of the
 * functions below. All but "login" and "reset" need a login, and all that
 * change something must be a POST carrying that login's own code.
 */
if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit();
}

/** The largest upload this server accepts, in MB. */
function upload_limit(): int {
    $mb = fn(string $k) => ($v = trim((string) ini_get($k))) === '' || (int) $v === 0
        ? 1e6
        : (int) $v * (['k' => 1 / 1024, 'm' => 1, 'g' => 1024][strtolower(substr($v, -1))] ?? 1 / 1048576);
    return max(1, (int) min(30, $mb('upload_max_filesize'), $mb('post_max_size')));
}
/** What the staff page starts with. */
function staff_boot(array $me): array {
    $s = setting();
    return [
        'shop' => $s['shop_name'],
        'me' => ['name' => $me['name'], 'owner' => $me['role'] === 'owner', 'totp' => $me['totp']],
        'csrf' => $me['csrf'],
        'version' => ORT_VERSION,
        'symbol' => ORT_CURRENCIES[$s['currency']][0],
        'stages' => $s['labels'],
        'finished' => Tickets::FINISHED,
        'partStates' => Tickets::partStates(),
        'priorities' => Tickets::priorities(),
        'devices' => $s['devices'],
        'returns' => $s['returns'],
        'fee' => ['label' => $s['fee_label'], 'amount' => $s['fee_amount'], 'taxed' => $s['fee_taxed']],
        'tax' => ['on' => Tax::on(), 'mode' => $s['tax_mode'], 'rates' => $s['tax_rates']],
        'invoices' => $s['invoice_on'],
        'books' => $me['role'] === 'owner' && ($s['invoice_on'] || Tax::on()),
        'ways' => Invoices::ways(),
        'symbols' => array_map(fn($c) => $c[0], ORT_CURRENCIES),
        'maxMb' => upload_limit(),
        'dash' => $s['dash_on'],
        'assign' => $s['assign_on'],
        'stock' => $s['stock_on'],
        // Spain has rules for invoicing software that this app does not meet, so shops there are warned.
        'spain' => in_array($s['timezone'], ['Europe/Madrid', 'Atlantic/Canary', 'Africa/Ceuta'], true),
        'book' => book_boot() + ['length' => $s['book_length'], 'places' => $s['book_places']],
        'people' => $s['assign_on'] ? array_map('strval', array_keys(Auth::users())) : [],
    ];
}
/** The few facts the board and list show about a ticket. */
function summary(array $t, array $tags, ?array $b): array {
    $late = $t['due'] !== '' && $t['due'] < date('Y-m-d') && !in_array($t['status'], Tickets::FINISHED, true);
    $new = array_filter(array_slice($t['history'], $t['seen']), fn($x) => $x['kind'] === 'customer');
    $since = stage_since($t);
    return [
        'id' => $t['id'],
        'stage' => $t['status'],
        'priority' => $t['priority'],
        'name' => $t['customer']['name'],
        'device' => Tickets::device($t),
        'fault' => mb_substr($t['fault'], 0, 160),
        'due' => $t['due'],
        'late' => $late,
        'created' => $t['created'],
        'parts' => count($t['parts']),
        'files' => count($t['files']),
        'cost' => Tickets::cost($t),
        'archived' => $t['archived'],
        'decision' => $t['decision']['what'] ?? '',
        'waiting' => (bool) $new,
        'who' => $t['who'] ?? '',
        'since' => $since,
        'stuck' => is_stuck($t, $since),
        'pay' => $tags[$t['id']] ?? [],
        'book' =>
            $b && ($b['lost'] || $b['end'] > strtotime('today'))
                ? ['start' => $b['start'], 'end' => $b['end'], 'until' => $b['until'], 'lost' => $b['lost']]
                : null,
    ];
}
/** Read a list typed one per line. */
function read_list($v, int $most): array {
    return array_slice(
        array_values(array_unique(array_filter(array_map(fn($x) => line($x, 80), is_string($v) ? explode("\n", $v) : [])))),
        0,
        $most,
    );
}

/** Put parts from stock on a ticket. What is not on the shelf is added too, marked as needed. */
function add_from_stock(array &$t, array $wanted, callable $take, string $by): void {
    if (!setting('stock_on')) {
        throw new UserError(tr('Stock is switched off. The owner can switch it on in Settings.'), 409);
    }
    if (count($t['parts']) + count($wanted) > 100) {
        throw new UserError(tr('A ticket can have up to 100 parts.'));
    }
    $items = array_map(fn($w) => ort_stock()->item($w['item']), $wanted);
    if (in_array(null, $items, true)) {
        throw new UserError(tr('That item is not in your stock.'), 404);
    }
    foreach ($wanted as $k => $w) {
        $got = $take($w['item'], $w['qty']);
        $t['parts'][] = [
            'id' => bin2hex(random_bytes(6)),
            'name' => $items[$k]['name'],
            'cost' => $items[$k]['cost'],
            'qty' => $w['qty'],
            'state' => $got === $w['qty'] ? 'received' : 'needed',
            'stock' => $w['item'],
            'taken' => $got,
        ];
        Tickets::log($t, 'part', tr('Part added from stock: {0}', $items[$k]['name']), $by);
    }
}

/** A ticket's booking, and the times it could have. */
function staff_booking(string $id): array {
    $b = ort_bookings()->get($id);
    return [
        'booking' => $b ? array_diff_key($b, ['tried' => 1, 'pid' => 1, 'seq' => 1]) + ['holds' => Bookings::holds($b)] : null,
        'times' => setting('book_on') ? ort_bookings()->times($id, true) : [],
    ];
}
/** Seven days of the calendar: when the shop is open, and what is booked. */
function calendar(string $from): array {
    $days = [];
    for ($i = 0; $i < 7; $i++) {
        $date = date('Y-m-d', (int) strtotime("$from 12:00 +$i days"));
        $days[$date] = ['open' => Bookings::hours($date), 'items' => []];
    }
    foreach (ort_bookings()->all() as $id => $b) {
        $id = (string) $id;
        $date = date('Y-m-d', $b['start']);
        if (!isset($days[$date]) || (!Bookings::holds($b) && !$b['lost'])) {
            continue;
        }
        $t = Tickets::validId($id) ? ort_tickets()->get($id) : null;
        $days[$date]['items'][] = [
            'id' => $id,
            'ticket' => (bool) $t,
            'start' => $b['start'],
            'end' => $b['end'],
            'free' => $b['end'] + $b['buffer'],
            'label' => $b['label'],
            'all' => $b['all'],
            'until' => $b['until'],
            'lost' => $b['lost'],
            'device' => $t ? Tickets::device($t) : '',
            'name' => $t['customer']['name'] ?? '',
            'who' => $t['who'] ?? '',
        ];
    }
    foreach ($days as &$d) {
        usort($d['items'], fn($a, $b) => [$a['start'], $a['id']] <=> [$b['start'], $b['id']]);
    }
    return ['days' => $days, 'today' => date('Y-m-d')];
}
/** A repair that is cancelled or archived gives back a time it has not used. */
function end_booking(array $t, string $by): array {
    $b = ort_bookings()->get($t['id']);
    if (!$b || $b['end'] <= time()) {
        return $t;
    }
    book_close($t['id'], $b); // if Stripe does not answer, staff can still cancel it in the ticket
    ort_bookings()->drop($t['id']);
    return ort_tickets()->change($t['id'], function (&$t) use ($b, $by) {
        Tickets::log($t, 'system', tr('Cancelled the booking for {0}', day_time($b['start'])), $by);
    });
}

function staff_api(string $api): void {
    /* ---- before logging in ---- */
    if ($api === 'login' || $api === 'reset') {
        if (method() !== 'POST' || !isset($_SERVER['HTTP_X_ORT'])) {
            throw new UserError(tr('Not found'), 404);
        }
        $in = body();
        if ($api === 'reset') {
            // Being able to put a file in the data folder proves this is the owner of the website.
            limit('reset', visitor(), 10, 900);
            $want = trim((string) @file_get_contents(ort_data('reset-login.txt'), false, null, 0, 200));
            if (strlen($want) < 16 || !hash_equals($want, trim((string) ($in['code'] ?? '')))) {
                throw new UserError(
                    tr(
                        'That does not match. Check that reset-login.txt is in the data folder and holds a code of at least 16 characters.',
                    ),
                    403,
                );
            }
            $name = Auth::readName($in['name'] ?? '');
            if (!isset(Auth::users()[$name])) {
                throw new UserError(tr('There is no login with that name.'), 404);
            }
            $hash = Auth::checkPassword($in['pass'] ?? '');
            if (!ort_files()->remove('reset-login.txt')) {
                throw new UserError(tr('reset-login.txt could not be deleted, so nothing was changed.'), 500);
            }
            $v = Auth::save($name, ['hash' => $hash, 'totp' => '', 'totp_last' => 0]);
            Auth::endAll($name);
            Auth::start($name, $v);
            reply([]);
        }
        Auth::start(...Auth::login($in['name'] ?? '', $in['pass'] ?? '', $in['code'] ?? ''));
        reply([]);
    }

    $me = Auth::current();
    if (!$me) {
        throw new UserError(tr('You have been logged out. Please log in again.'), 401, 'login');
    }
    $board = ort_tickets();
    $by = $me['name'];

    /* ---- looking ---- */
    if ($api === 'list') {
        $tags = array_merge_recursive(ort_payments()->tags(), ort_invoices()->tags());
        $books = ort_bookings()->all();
        reply([
            'tickets' => array_map(fn($t) => summary($t, $tags, $books[$t['id']] ?? null), $board->all()),
            'csrf' => $me['csrf'],
            'late' => (bool) array_filter(
                $books,
                fn($b) => $b['until'] > 0 && !$b['lost'] && $b['until'] < time() - Bookings::GRACE,
            ),
        ]);
    }
    if ($api === 'get') {
        $t = $board->get($_GET['id'] ?? '');
        if (!$t) {
            throw new UserError(tr('That ticket was not found.'), 404);
        }
        reply(['ticket' => $t]);
    }
    if ($api === 'book_show') {
        $tid = is_string($_GET['id'] ?? null) ? $_GET['id'] : '';
        reply(staff_booking($tid));
    }
    if ($api === 'book_week') {
        $from = $_GET['from'] ?? '';
        $monday = date('Y-m-d', (int) strtotime('monday this week'));
        $from = is_string($from) && Bookings::at($from, '12:00') !== null ? $from : $monday;
        reply(calendar($from));
    }
    if ($api === 'stock') {
        reply(setting('stock_on') ? ort_stock()->lists() : ['items' => [], 'types' => []]);
    }
    if ($api === 'stock_log') {
        reply(['log' => ort_stock()->log($_GET['item'] ?? '')]);
    }
    if ($api === 'months') {
        if ($me['role'] !== 'owner') {
            throw new UserError(tr('Only the owner can do that.'), 403);
        }
        reply(month_figures());
    }
    if ($api === 'inv_pdf') {
        $tid = is_string($_GET['id'] ?? null) ? $_GET['id'] : '';
        $i = ort_invoices()->find($tid, $_GET['n'] ?? '');
        if (!$i) {
            http_response_code(404);
            exit();
        }
        send_invoice($tid, $i);
    }
    if ($api === 'inv_list' || $api === 'inv_csv') {
        if ($me['role'] !== 'owner') {
            throw new UserError(tr('Only the owner can do that.'), 403);
        }
        if ($api === 'inv_list') {
            reply(['items' => ort_invoices()->list()]);
        }
        $m = $_GET['m'] ?? '';
        $m = is_string($m) && preg_match('/^\d{4}-\d\d$/D', $m) ? $m : '';
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="invoices' . ($m === '' ? '' : "-$m") . '.csv"');
        echo ort_invoices()->csv($m);
        exit();
    }
    if ($api === 'file') {
        $t = $board->get($_GET['id'] ?? '');
        foreach ($t['files'] ?? [] as $f) {
            if ($f['id'] === ($_GET['f'] ?? '')) {
                $board->send($t, $f, !empty($_GET['thumb']));
            }
        }
        http_response_code(404);
        exit();
    }

    /* ---- changing: a POST with this login's code ---- */
    if (method() !== 'POST') {
        throw new UserError(tr('Not found'), 404);
    }
    if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0 && $api === 'upload' && !$_POST && !$_FILES) {
        throw new UserError(tr('That file is too big for this server. The limit is {0} MB.', upload_limit()), 413);
    }
    if (!hash_equals($me['csrf'], (string) ($_SERVER['HTTP_X_ORT'] ?? ''))) {
        throw new UserError(tr('This page is out of date. Please reload it.'), 403, 'login');
    }
    $in = $api === 'upload' ? $_POST : body();
    $id = is_string($in['id'] ?? null) ? $in['id'] : '';

    $details = function (array &$t) use ($in): void {
        foreach (['name' => 120, 'phone' => 40] as $k => $max) {
            if (isset($in[$k])) {
                $t['customer'][$k] = line($in[$k], $max);
            }
        }
        foreach (['type' => 80, 'model' => 160, 'serial' => 80] as $k => $max) {
            if (isset($in[$k])) {
                $t['device'][$k] = line($in[$k], $max);
            }
        }
        if (isset($in['email'])) {
            $m = email($in['email']);
            if ($m === '' && line($in['email'], 10) !== '') {
                throw new UserError(tr('That email address does not look right.'));
            }
            $t['customer']['email'] = $m;
        }
        if (isset($in['fault'])) {
            $t['fault'] = text($in['fault'], 5000);
        }
        if (isset($in['return'])) {
            $t['return'] = line($in['return'], 80);
        }
        if (isset($in['private_note'])) {
            $t['private_note'] = text($in['private_note'], 5000);
        }
        if (isset($in['priority'], Tickets::PRIORITIES[$in['priority']])) {
            $t['priority'] = $in['priority'];
        }
        if (isset($in['who']) && setting('assign_on')) {
            $w = line($in['who'], 60);
            // Somebody whose login has been removed can stay on a ticket, but cannot be put on one.
            if ($w !== '' && $w !== ($t['who'] ?? '') && !isset(Auth::users()[$w])) {
                throw new UserError(tr('There is no login with that name.'), 404);
            }
            $t['who'] = $w;
        }
        if (isset($in['due'])) {
            $t['due'] = preg_match('/^\d{4}-\d\d-\d\d$/D', (string) $in['due']) ? $in['due'] : '';
        }
        $was = [$t['quote'] ?? null, $t['taxed'] ?? null, Tickets::total($t + ['quote' => null])];
        foreach (['quote', 'taxed', 'labour', 'postage', 'value'] as $k) {
            if (!array_key_exists($k, $in)) {
                continue;
            }
            $v = read_money($in[$k]);
            if (($v === null || $v < 0) && line((string) $in[$k], 20) !== '') {
                throw new UserError(tr('Amounts must be numbers, such as 45 or 45.50.'));
            }
            $t[$k] = $v;
        }
        $quote = $t['quote'] ?? null;
        $taxed = $t['taxed'] ?? null;
        if ($taxed !== null && $taxed > (int) $quote) {
            throw new UserError(tr('The taxed part cannot be more than the price.'));
        }
        // The tax is worked out when the price is set, and kept. A rate that changes later must not
        // quietly change a price that the customer has already been given.
        if ([$quote, $taxed] !== [$was[0], $was[1]] || !empty($in['retax'])) {
            $t['price'] = Tax::quote($quote, $taxed);
        }
        if (Tickets::total($t + ['quote' => null]) !== $was[2]) {
            $t['decision'] = null; // a new price needs a new answer
        }
    };

    if ($api === 'create') {
        $t = [
            'customer' => ['name' => '', 'email' => '', 'phone' => ''],
            'device' => ['type' => '', 'model' => '', 'serial' => ''],
        ];
        $details($t);
        $t = $board->create(setting('prefix'), $t, $by);
        reply([
            'ticket' => $t,
            'emailed' => empty($in['welcome']) || $t['customer']['email'] === '' ? null : mail_welcome($t, false),
        ]);
    }
    if ($api === 'save') {
        reply([
            'ticket' => $board->change($id, function (&$t) use ($details, $by) {
                $b = $t;
                $details($t);
                if (($b['who'] ?? '') !== ($t['who'] ?? '')) {
                    Tickets::log(
                        $t,
                        'system',
                        $t['who'] === '' ? tr('No longer assigned to anybody') : tr('Assigned to {0}', $t['who']),
                        $by,
                    );
                }
                $quiet = ['priority' => 1, 'private_note' => 1, 'who' => 1, 'history' => 1];
                if (array_diff_key($b, $quiet) !== array_diff_key($t, $quiet)) {
                    Tickets::log($t, 'system', tr('Details updated'), $by);
                }
            }),
        ]);
    }
    // Opening a ticket clears its "new from customer" mark.
    if ($api === 'seen') {
        $board->change($id, function (&$t) {
            $t['seen'] = count($t['history']);
        });
        reply([]);
    }
    if ($api === 'move') {
        $to = $in['stage'] ?? '';
        $note = text($in['note'] ?? '', 2000);
        $entry = '';
        if (!is_string($to) || !isset(Tickets::STAGES[$to])) {
            throw new UserError(tr('That stage was not found.'));
        }
        $t = $board->change($id, function (&$t) use ($to, $note, $by, $in, &$entry) {
            if ($t['status'] === $to) {
                return;
            }
            if ($to === 'quote_sent') {
                if ($t['quote'] === null) {
                    throw new UserError(tr('Fill in the quoted price first, under Parts and cost.'));
                }
                $t['decision'] = null;
                $t['price'] = Tax::quote($t['quote'], $t['taxed'] ?? null);
            }
            $t['status'] = $to;
            $entry = Tickets::log($t, 'stage', $note, $by, ['emailed' => null]);
        });
        if ($entry !== '' && $to === 'cancelled') {
            $t = end_booking($t, $by);
        }
        if ($entry !== '' && !empty($in['email']) && $t['customer']['email'] !== '') {
            $t = $board->markEmailed($id, $entry, mail_stage($t, $note));
        }
        reply(['ticket' => $t]);
    }
    if ($api === 'note') {
        $text = text($in['text'] ?? '', 5000);
        $reply = !empty($in['reply']);
        $entry = '';
        if ($text === '') {
            throw new UserError(tr('Write something first.'));
        }
        $t = $board->change($id, function (&$t) use ($text, $reply, $by, &$entry) {
            if ($reply && $t['customer']['email'] === '') {
                throw new UserError(tr('This ticket has no customer email address.'));
            }
            $entry = Tickets::log($t, $reply ? 'reply' : 'note', $text, $by, $reply ? ['emailed' => null] : []);
        });
        if ($reply) {
            $t = $board->markEmailed($id, $entry, mail_message($t, $text));
        }
        reply(['ticket' => $t]);
    }
    if ($api === 'part') {
        reply([
            'ticket' => change_with_stock($id, $by, function (&$t, callable $take) use ($in, $by) {
                $n = null;
                foreach ($t['parts'] as $k => $p) {
                    if ($p['id'] === ($in['part'] ?? '')) {
                        $n = $k;
                    }
                }
                if (!empty($in['remove'])) {
                    if ($n !== null) {
                        $p = $t['parts'][$n];
                        Tickets::log($t, 'part', tr('Part removed: {0}', $p['name']), $by);
                        array_splice($t['parts'], $n, 1);
                        if (!empty($in['restock']) && !empty($p['taken'])) {
                            $take($p['stock'], -$p['taken']);
                        }
                    }
                    return;
                }
                if ($n === null) {
                    if (!empty($in['stock'])) {
                        add_from_stock(
                            $t,
                            [['item' => $in['stock'], 'qty' => max(1, min(999, (int) ($in['qty'] ?? 1)))]],
                            $take,
                            $by,
                        );
                        return;
                    }
                    if (count($t['parts']) >= 100) {
                        throw new UserError(tr('This ticket already has 100 parts.'));
                    }
                    $t['parts'][] = [
                        'id' => bin2hex(random_bytes(6)),
                        'name' => '',
                        'cost' => 0,
                        'qty' => 1,
                        'state' => 'needed',
                    ];
                    $n = array_key_last($t['parts']);
                }
                $p = &$t['parts'][$n];
                $new = $p['name'] === '';
                if (isset($in['name'])) {
                    $p['name'] = line($in['name'], 160);
                }
                if (isset($in['cost'])) {
                    $c = $in['cost'] === '' ? 0 : read_money($in['cost']);
                    if ($c === null || $c < 0) {
                        throw new UserError(tr('The cost must be a number, such as 4 or 4.50.'));
                    }
                    $p['cost'] = $c;
                }
                if (isset($in['qty'])) {
                    $p['qty'] = max(1, min(999, (int) $in['qty']));
                }
                if (isset($in['state'], Tickets::PART_STATES[$in['state']])) {
                    $p['state'] = $in['state'];
                }
                if ($p['name'] === '') {
                    throw new UserError(tr('Give the part a name.'));
                }
                if ($new) {
                    Tickets::log($t, 'part', tr('Part added: {0}', $p['name']), $by);
                }
                // Last, when nothing above can refuse the change any more.
                if (!empty($p['stock'])) {
                    if ($p['taken'] > $p['qty']) {
                        $p['taken'] += $take($p['stock'], $p['qty'] - $p['taken']);
                    } elseif (!empty($in['take'])) {
                        $p['taken'] += $take($p['stock'], $p['qty'] - $p['taken']);
                        if ($p['taken'] === $p['qty'] && in_array($p['state'], ['needed', 'ordered'], true)) {
                            $p['state'] = 'received';
                        }
                    }
                }
            }),
        ]);
    }
    // All the parts of a repair type at once.
    if ($api === 'part_type') {
        $type = setting('stock_on') ? ort_stock()->type($in['type'] ?? '') : null;
        if (!$type) {
            throw new UserError(tr('That repair type was not found.'), 404);
        }
        if (!$type['parts']) {
            throw new UserError(tr('That repair type has no parts.'));
        }
        reply([
            'ticket' => change_with_stock($id, $by, function (&$t, callable $take) use ($type, $by) {
                add_from_stock($t, $type['parts'], $take, $by);
            }),
        ]);
    }
    if ($api === 'upload') {
        if (!$board->get($id)) {
            throw new UserError(tr('That ticket was not found.'), 404);
        }
        reply([
            'ticket' => $board->attach($id, $_FILES['file'] ?? null, 'staff', upload_limit(), tr('Added a file:') . ' ', $by),
        ]);
    }
    if ($api === 'unfile') {
        $gone = null;
        $t = $board->change($id, function (&$t) use ($in, $by, &$gone) {
            foreach ($t['files'] as $k => $f) {
                if ($f['id'] === ($in['file'] ?? '')) {
                    $gone = $f;
                    array_splice($t['files'], $k, 1);
                    Tickets::log($t, 'system', tr('Deleted a file: {0}', $f['name']), $by);
                    break;
                }
            }
        });
        if ($gone) {
            @unlink($board->filePath($t, $gone));
            @unlink($board->filePath($t, $gone, true));
        }
        reply(['ticket' => $t]);
    }
    if ($api === 'archive') {
        $on = !empty($in['on']);
        $t = $board->change($id, function (&$t) use ($on, $by) {
            if ($t['archived'] !== $on) {
                $t['archived'] = $on;
                Tickets::log($t, 'system', $on ? tr('Archived') : tr('Taken out of the archive'), $by);
            }
        });
        reply(['ticket' => $on ? end_booking($t, $by) : $t]);
    }

    /* ---- payments on a ticket ---- */
    $pay = ort_payments();
    $payments = fn(array $more = []) => reply(['mode' => $pay->mode(), 'items' => $pay->forStaff($id)] + $more);
    if ($api === 'pay_list') {
        $payments();
    }
    if ($api === 'pay_sweep') {
        // At most one check with Stripe a minute, however many people have the board open.
        $go = ort_files()->change('sweep.json', function (&$d) {
            if (($d['ts'] ?? 0) > time() - 60) {
                return false;
            }
            $d['ts'] = time();
            return true;
        });
        if ($go) {
            tidy_up();
        }
        reply(['checked' => $go && $pay->keys()['mode'] !== 'off' ? $pay->sweep() : 0]);
    }
    if ($api === 'pay_ask' || $api === 'pay_retry') {
        $t = $board->get($id);
        if (!$t) {
            throw new UserError(tr('That ticket was not found.'), 404);
        }
        if ($api === 'pay_ask') {
            $lines = [];
            foreach (array_slice(is_array($in['lines'] ?? null) ? $in['lines'] : [], 0, 21) as $x) {
                $d = line($x['d'] ?? '', 200);
                $p = is_array($x) ? $x['p'] ?? null : null;
                if ($d === '' || !is_int($p) || $p === 0 || abs($p) > Payments::MAX) {
                    throw new PayError(tr('Every line needs a description and an amount.'));
                }
                $lines[] = ['d' => $d, 'p' => $p, 't' => ($x['t'] ?? true) === true];
            }
            $pay->ask($t, $in['pid'] ?? '', $in['kind'] ?? '', $lines, $in['total'] ?? null);
        }
        $i = $pay->build($id, $in['pid'] ?? '');
        $payments(['emailed' => $i['emailed'] ? true : $pay->mailLink($t, $i)]);
    }
    if ($api === 'pay_email') {
        $t = $board->get($id);
        $i = $pay->check($id, $in['pid'] ?? '');
        if ($i['state'] !== 'open' || !$t) {
            $payments(['note' => tr('It is no longer waiting to be paid.')]);
        }
        if ($i['live'] && $t['customer']['email'] === '') {
            throw new PayError(tr('This ticket has no customer email address.'));
        }
        if (!$pay->mailLink($t, $i)) {
            throw new PayError(tr('The email did not send. Check your email settings.'));
        }
        $payments(['emailed' => true]);
    }
    if ($api === 'pay_link') {
        foreach ($pay->get($id)['items'] as $i) {
            if ($i['id'] === ($in['pid'] ?? '') && $i['state'] === 'open') {
                reply(['link' => $pay->link($id, $i)]);
            }
        }
        throw new PayError(tr('It is not waiting to be paid.'));
    }
    if ($api === 'pay_cancel') {
        $pay->cancel($id, $in['pid'] ?? '');
        $payments();
    }
    if ($api === 'pay_check') {
        $pay->check($id, $in['pid'] ?? '');
        $payments();
    }

    /* ---- bookings ---- */
    if ($api === 'book_tidy') {
        reply(['freed' => book_tidy()]);
    }
    if (str_starts_with($api, 'book_')) {
        if (!setting('book_on') && !in_array($api, ['book_drop', 'book_unblock'], true)) {
            throw new UserError(tr('Bookings are switched off. The owner can switch them on in Settings.'), 409);
        }
        $books = ort_bookings();
        if ($api === 'book_unblock') {
            $block = is_string($in['block'] ?? null) ? $in['block'] : '';
            if (str_starts_with($block, 'block-')) {
                $books->drop($block);
            }
            reply([]);
        }
        if (in_array($api, ['book_set', 'book_block'], true)) {
            $start = is_int($in['start'] ?? null) ? $in['start'] : Bookings::at($in['date'] ?? null, $in['time'] ?? null);
            $length = $in['length'] ?? setting('book_length');
            if ($start === null || $start < strtotime('today') || $start > time() + 730 * 86400) {
                throw new UserError(tr('Choose a day from today on, and a time.'));
            }
            if (!is_int($length) || $length < 5 || $length > 1440) {
                throw new UserError(tr('Enter a whole number from {0} to {1}.', 5, 1440));
            }
            $o = ['length' => $length, 'force' => !empty($in['force'])];
        }
        if ($api === 'book_block') {
            // Time that nobody can book: one place, or the whole shop.
            $o = ['length' => $length, 'buffer' => 0, 'force' => true];
            $o += ['label' => line($in['label'] ?? '', 80), 'all' => !empty($in['all'])];
            $books->take('block-' . bin2hex(random_bytes(6)), $start, $by, $o);
            reply([]);
        }
        $t = $board->get($id);
        if (!$t) {
            throw new UserError(tr('That ticket was not found.'), 404);
        }
        $tell = !empty($in['email']) && $t['customer']['email'] !== '';
        $was = $books->get($id);
        $sent = null;
        if ($api === 'book_set') {
            if ($t['archived']) {
                throw new UserError(tr('Take it out of the archive first.'), 409);
            }
            // A time that staff give is booked at once. It does not wait for a fee.
            $b = $books->take($id, $start, $by, $o);
            if (!$b) {
                throw new UserError(tr('That overlaps another booking.'), 409, 'clash');
            }
            if ($was) {
                book_close($id, $was);
            }
            $moved = $was && Bookings::holds($was) && $was['end'] > time();
            $say = $moved ? tr('Moved the booking to {0}', day_time($start)) : tr('Booked {0}', day_time($start));
            $sent = $tell ? mail_booking($t, $b, $moved ? 'moved' : 'booked') : null;
        } elseif ($api === 'book_drop') {
            if (!$was) {
                reply(staff_booking($id));
            }
            book_drop($id, $was);
            $say = tr('Cancelled the booking for {0}', day_time($was['start']));
            $sent = $tell && Bookings::holds($was) ? mail_booking($t, $was, 'cancelled') : null;
        } elseif ($api === 'book_keep') {
            if ($books->keep($id, true) === '') {
                reply(staff_booking($id));
            }
            book_close($id, $was);
            $say = tr('Confirmed without the fee: {0}', day_time($was['start']));
            $sent = $tell ? mail_booking($t, $books->get($id), 'booked') : null;
        } else {
            throw new UserError(tr('Not found'), 404);
        }
        $t = $board->change($id, function (&$t) use ($say, $by) {
            Tickets::log($t, 'system', $say, $by);
        });
        reply(staff_booking($id) + ['ticket' => $t] + ($sent === null ? [] : ['emailed' => $sent]));
    }

    /* ---- the app's own invoices ---- */
    if (str_starts_with($api, 'inv_') && $api !== 'inv_next') {
        $inv = ort_invoices();
        $t = $board->get($id);
        if (!$t) {
            throw new UserError(tr('That ticket was not found.'), 404);
        }
        $n = $in['n'] ?? null;
        $sent = null;
        $log = fn(string $s) => $board->change($id, function (&$t) use ($s, $by) {
            Tickets::log($t, 'system', $s, $by);
        });
        if ($api === 'inv_make') {
            $before = $inv->current($id);
            $i = $inv->make($t, $in);
            if (!$before) {
                $log(tr('Invoice {0} made for {1}', $i['number'], money($i['total'])));
            }
            $sent = !empty($in['email']) && !$i['emailed'] ? $inv->mail($t, $i) : null;
        } elseif ($api === 'inv_cancel') {
            $c = $inv->cancel($id, $n);
            $log(tr('Invoice {0} cancelled by credit note {1}', $c['other'], $c['number']));
        } elseif ($api === 'inv_paid') {
            $i = $inv->paid($id, $n, $in['how'] ?? '', $in['on'] ?? '');
            $log(
                $i['state'] === 'paid'
                    ? tr('Invoice {0} marked as paid', $i['number'])
                    : tr('Invoice {0} marked as not paid', $i['number']),
            );
        } elseif ($api === 'inv_email') {
            $i = $inv->find($id, $n);
            if (!$i) {
                throw new UserError(tr('That invoice was not found.'), 404);
            }
            if ($t['customer']['email'] === '') {
                throw new UserError(tr('This ticket has no customer email address.'));
            }
            $sent = $inv->mail($t, $i);
        } elseif ($api !== 'inv_show') {
            throw new UserError(tr('Not found'), 404);
        }
        reply(
            ['items' => $inv->forStaff($id), 'billed' => $pay->hasBill($id), 'ticket' => $board->get($id)] +
                ($sent === null ? [] : ['emailed' => $sent]),
        );
    }

    /* ---- stock ---- */
    if (str_starts_with($api, 'stock_')) {
        if (!setting('stock_on')) {
            throw new UserError(tr('Stock is switched off. The owner can switch it on in Settings.'), 409);
        }
        $stock = ort_stock();
        $made = '';
        if ($api === 'stock_save') {
            $made = $stock->save($in, $by);
        } elseif ($api === 'stock_add') {
            $stock->add($in['item'] ?? '', $in['n'] ?? '', $by);
        } elseif ($api === 'stock_count') {
            $stock->setCount($in['item'] ?? '', $in['n'] ?? '', $by);
        } elseif ($api === 'stock_type') {
            $made = $stock->saveType($in);
        } elseif ($api === 'stock_type_remove') {
            $stock->removeType($in['type'] ?? '');
        } elseif ($api === 'stock_remove') {
            if ($me['role'] !== 'owner') {
                throw new UserError(tr('Only the owner can do that.'), 403);
            }
            $stock->remove($in['item'] ?? '');
        } else {
            throw new UserError(tr('Not found'), 404);
        }
        $stock->alert();
        reply(['made' => $made] + $stock->lists());
    }

    /* ---- your own login ---- */
    if ($api === 'logout') {
        Auth::end();
        reply([]);
    }
    if ($api === 'my_password' || $api === 'totp_off') {
        Auth::confirm($by, $in['now'] ?? '');
        if ($api === 'totp_off') {
            Auth::keep($me['file'], $by, Auth::save($by, ['totp' => '', 'totp_last' => 0]));
            reply([]);
        }
        Auth::keep($me['file'], $by, Auth::save($by, ['hash' => Auth::checkPassword($in['new'] ?? '')]));
        Auth::endAll($by, $me['file']);
        reply([]);
    }
    if ($api === 'totp_new') {
        $k = Auth::newTotp();
        reply([
            'key' => $k,
            'link' =>
                'otpauth://totp/' .
                rawurlencode(setting('shop_name') . ':' . $by) .
                '?secret=' .
                $k .
                '&issuer=' .
                rawurlencode(setting('shop_name')),
        ]);
    }
    if ($api === 'totp_on') {
        $k = (string) ($in['key'] ?? '');
        if (!preg_match('/^[A-Z2-7]{32}$/D', $k)) {
            throw new UserError(tr('Please start again.'));
        }
        if ($me['totp']) {
            throw new UserError(tr('Two-step login is already on. Turn it off first.'), 409);
        }
        Auth::confirm($by, $in['now'] ?? '');
        $step = Auth::totpStep($k, (string) ($in['code'] ?? ''));
        if ($step === null) {
            throw new UserError(
                tr('That code is not right. Check the key in your app, and that the clock on your phone is set automatically.'),
            );
        }
        Auth::keep($me['file'], $by, Auth::save($by, ['totp' => $k, 'totp_last' => $step]));
        Auth::endAll($by, $me['file']);
        reply([]);
    }

    /* ---- the owner only ---- */
    if ($me['role'] !== 'owner') {
        throw new UserError(tr('Only the owner can do that.'), 403);
    }
    if ($api === 'destroy') {
        $t = $board->get($id);
        if (!$t) {
            throw new UserError(tr('That ticket was not found.'), 404);
        }
        if (!$t['archived']) {
            throw new UserError(tr('Archive it first.'), 409);
        }
        $pay->forget($id);
        ort_bookings()->drop($id);
        $board->destroy($id);
        reply([]);
    }
    if ($api === 'settings') {
        reply(owner_settings($pay));
    }
    if ($api === 'settings_save') {
        save_settings($in, $by);
        reply(owner_settings($pay) + ['boot' => staff_boot($me)]);
    }
    if ($api === 'mail_test') {
        limit('mail-test', $by, 20, 3600);
        if (
            !send_mail(
                setting('shop_email'),
                tr('Test email from {0}', setting('shop_name')),
                tr('This is a test from your repair tickets.') .
                    "\n\n" .
                    tr('If you can read it, email is working. If it went to your spam folder, read the email page of the guide.'),
            )
        ) {
            throw new UserError(ort_files()->read('mail-status.json')['error'] ?? tr('It did not send.'), 502);
        }
        reply(['to' => setting('shop_email')]);
    }
    if ($api === 'user_add') {
        Auth::confirm($by, $in['now'] ?? '');
        $n = Auth::readName($in['name'] ?? '');
        Auth::add($n, Auth::checkPassword($in['pass'] ?? ''), ($in['role'] ?? '') === 'owner' ? 'owner' : 'staff');
        reply(owner_settings($pay));
    }
    if ($api === 'user_remove') {
        $n = strtolower((string) ($in['name'] ?? ''));
        if ($n === $by) {
            throw new UserError(tr('You cannot remove your own login.'), 409);
        }
        ort_files()->change('users.json', function (&$u) use ($n) {
            unset($u[$n]);
        });
        Auth::endAll($n);
        reply(owner_settings($pay));
    }
    if ($api === 'inv_next') {
        ort_invoices()->startAt($in['next'] ?? '');
        reply(owner_settings($pay));
    }
    $which = in_array($in['which'] ?? '', ['test', 'live'], true) ? $in['which'] : '';
    if ($api === 'pay_key' && $which) {
        Auth::confirm($by, $in['now'] ?? ''); // a different key would send customers' payments to somebody else
        $pay->saveKey($which, trim((string) ($in['key'] ?? '')));
        reply(owner_settings($pay));
    }
    if ($api === 'pay_key_remove' && $which) {
        $pay->removeKey($which);
        reply(owner_settings($pay));
    }
    if ($api === 'pay_move' && $which) {
        $pay->moveHook($which);
        reply(owner_settings($pay));
    }
    if ($api === 'pay_mode' && in_array($in['mode'] ?? '', ['off', 'test', 'live'], true)) {
        $pay->setMode($in['mode']);
        reply(owner_settings($pay));
    }
}

/** The settings, with passwords and keys replaced by whether there is one. */
function owner_settings(Payments $pay): array {
    $s = setting(null, true);
    foreach (['mail_pass', 'turnstile_secret'] as $k) {
        $s[$k] = $s[$k] !== '';
    }
    unset($s['secret']);
    $users = [];
    foreach (Auth::users() as $n => $u) {
        $users[] = ['name' => (string) $n, 'role' => $u['role'], 'totp' => $u['totp'] !== ''];
    }
    return [
        'settings' => $s,
        'users' => $users,
        'stripe' => $pay->setup(),
        'next' => ort_invoices()->next(),
        'currencies' => array_map(fn($c) => trim($c[0]), ORT_CURRENCIES),
        'languages' => ort_languages(),
        'mail' => ort_files()->read('mail-status.json') ?? ['ts' => 0, 'error' => ''],
    ];
}

/** Check and keep changed settings. Anything not mentioned stays as it is. */
function save_settings(array $in, string $by): void {
    $n = [];
    foreach (
        ['shop_name' => 80, 'fee_label' => 60, 'tax_id' => 60, 'mail_host' => 200, 'mail_user' => 200, 'turnstile_site' => 100]
        as $k => $max
    ) {
        if (isset($in[$k])) {
            $n[$k] = line($in[$k], $max);
        }
    }
    foreach (
        [
            'request_intro' => 3000,
            'fee_note' => 3000,
            'bill_note' => 3000,
            'invoice_footer' => 1000,
            'invoice_from' => 400,
            'invoice_pay' => 600,
            'book_note' => 1000,
            'book_terms' => 1000,
        ]
        as $k => $max
    ) {
        if (isset($in[$k])) {
            $n[$k] = text($in[$k], $max);
        }
    }
    foreach (
        [
            'photos_on',
            'request_on',
            'dash_on',
            'assign_on',
            'stock_on',
            'stock_mail',
            'tax_on',
            'fee_taxed',
            'invoice_on',
            'book_on',
            'book_must',
            'book_fee',
        ]
        as $k
    ) {
        if (isset($in[$k])) {
            $n[$k] = (bool) $in[$k];
        }
    }
    foreach (['mail_pass' => 200, 'turnstile_secret' => 200] as $k => $max) {
        if (isset($in[$k]) && is_string($in[$k]) && $in[$k] !== '') {
            $n[$k] = mb_substr(trim($in[$k]), 0, $max);
        }
    }
    if (($in['turnstile_site'] ?? null) === '') {
        $n['turnstile_secret'] = '';
    }
    if (($in['mail_user'] ?? null) === '') {
        $n['mail_pass'] = '';
    }
    foreach (
        [
            'theme' => ['dark', 'light'],
            'proxy' => ['none', 'cloudflare'],
            'tax_mode' => ['in', 'on'],
            'paper' => ['a4', 'letter'],
            'mail_how' => ['php', 'smtp'],
            'mail_secure' => ['starttls', 'tls', 'none'],
            'currency' => array_keys(ORT_CURRENCIES),
            'language' => array_keys(ort_languages()),
            'timezone' => DateTimeZone::listIdentifiers(),
        ]
        as $k => $ok
    ) {
        if (isset($in[$k])) {
            if (!in_array($in[$k], $ok, true)) {
                throw new UserError(tr('That is not one of the choices for {0}.', $k));
            }
            $n[$k] = $in[$k];
        }
    }
    foreach (['home_url', 'privacy_url', 'url'] as $k) {
        if (isset($in[$k])) {
            $n[$k] = web_address($in[$k]);
            if ($n[$k] === '' && line($in[$k], 10) !== '') {
                throw new UserError(tr('Web addresses should start with https://'));
            }
        }
    }
    if (isset($n['url'])) {
        $n['url'] = rtrim($n['url'], '/');
        if ($n['url'] === '') {
            throw new UserError(tr('The address of this app cannot be empty. Your emails link to it.'));
        }
    }
    foreach (['shop_email', 'mail_from'] as $k) {
        if (isset($in[$k])) {
            $n[$k] = email($in[$k]);
            if ($n[$k] === '' && ($k === 'shop_email' || line($in[$k], 10) !== '')) {
                throw new UserError(tr('That email address does not look right.'));
            }
        }
    }
    if (isset($n['shop_name']) && $n['shop_name'] === '') {
        throw new UserError(tr('Your shop needs a name.'));
    }
    if (isset($in['prefix'])) {
        $n['prefix'] = strtoupper(line($in['prefix'], 10));
        if (!preg_match('/^[A-Z0-9]{2,6}$/D', $n['prefix'])) {
            throw new UserError(tr('Repair numbers start with 2 to 6 letters or numbers.'));
        }
    }
    if (isset($in['invoice_prefix'])) {
        $n['invoice_prefix'] = line($in['invoice_prefix'], 20);
        if (!preg_match('~^[A-Za-z0-9/_-]{0,12}$~D', $n['invoice_prefix'])) {
            throw new UserError(tr('Invoice numbers can start with up to 12 letters, numbers and dashes.'));
        }
    }
    if (is_array($in['tax_rates'] ?? null)) {
        $n['tax_rates'] = [];
        foreach ($in['tax_rates'] as $x) {
            $name = line(is_array($x) ? $x['name'] ?? '' : '', 24);
            $rate = is_array($x) ? $x['rate'] ?? '' : '';
            if ($name === '' && ($rate === '' || $rate === null)) {
                continue;
            }
            $rate = Tax::read($rate);
            if ($name === '' || $rate === null) {
                throw new UserError(tr('Each tax needs a name and a rate, such as VAT and 20.'));
            }
            $n['tax_rates'][] = ['name' => $name, 'rate' => $rate];
        }
        if (count($n['tax_rates']) > Tax::MOST) {
            throw new UserError(tr('You can have up to {0} taxes.', Tax::MOST));
        }
    }
    if (($n['tax_on'] ?? setting('tax_on')) && !($n['tax_rates'] ?? setting('tax_rates'))) {
        throw new UserError(tr('Add at least one tax and its rate before you switch tax on.'));
    }
    if (($n['invoice_on'] ?? setting('invoice_on')) && ($n['invoice_from'] ?? setting('invoice_from')) === '') {
        throw new UserError(tr('Fill in your business name and address first. They have to be on an invoice.'));
    }
    foreach (
        [
            'book_length' => [15, 480],
            'book_buffer' => [0, 240],
            'book_places' => [1, 20],
            'book_notice' => [0, 336],
            'book_ahead' => [1, 90],
        ]
        as $k => [$least, $most]
    ) {
        if (isset($in[$k])) {
            $v = is_scalar($in[$k]) ? trim((string) $in[$k]) : '';
            if (!preg_match('/^\d{1,4}$/D', $v) || (int) $v < $least || (int) $v > $most) {
                throw new UserError(tr('Enter a whole number from {0} to {1}.', $least, $most));
            }
            $n[$k] = (int) $v;
        }
    }
    if (is_array($in['book_hours'] ?? null)) {
        foreach (Bookings::DAYS as $d) {
            $n['book_hours'][$d] = read_hours($in['book_hours'][$d] ?? '');
        }
    }
    if (is_array($in['book_closed'] ?? null)) {
        $n['book_closed'] = [];
        foreach ($in['book_closed'] as $x) {
            $a = is_array($x) && is_string($x['from'] ?? null) ? $x['from'] : '';
            $z = is_array($x) && is_string($x['to'] ?? null) && $x['to'] !== '' ? $x['to'] : $a;
            if ($a === '' && $z === '') {
                continue;
            }
            if (Bookings::at($a, '12:00') === null || Bookings::at($z, '12:00') === null || $z < $a) {
                throw new UserError(tr('Check the days you are closed. The last day cannot be before the first.'));
            }
            $n['book_closed'][] = [$a, $z];
        }
        sort($n['book_closed']);
        if (count($n['book_closed']) > 100) {
            throw new UserError(tr('You can list up to {0} closures.', 100));
        }
    }
    if (($n['book_on'] ?? setting('book_on')) && !array_filter($n['book_hours'] ?? setting('book_hours'))) {
        throw new UserError(tr('Fill in when you are open on at least one day.'));
    }
    if (($n['book_fee'] ?? setting('book_fee')) && ($n['book_terms'] ?? setting('book_terms')) === '') {
        throw new UserError(tr('Say what happens to the fee if somebody cancels. Customers see this before they pay.'));
    }
    if (isset($in['accent'])) {
        if (!preg_match('/^#[0-9a-f]{6}$/Di', (string) $in['accent'])) {
            throw new UserError(tr('Choose a colour.'));
        }
        $n['accent'] = strtolower($in['accent']);
    }
    if (isset($in['mail_port'])) {
        $n['mail_port'] = (int) $in['mail_port'];
        if ($n['mail_port'] < 1 || $n['mail_port'] > 65535) {
            throw new UserError(tr('The port is a number, usually 587 or 465.'));
        }
    }
    if (isset($in['due_days'])) {
        $n['due_days'] = max(1, min(90, (int) $in['due_days']));
    }
    if (isset($in['fee_amount'])) {
        $n['fee_amount'] = line((string) $in['fee_amount'], 20) === '' ? 0 : read_money($in['fee_amount']) ?? -1;
        $min = ORT_CURRENCIES[$n['currency'] ?? setting('currency')][1];
        if ($n['fee_amount'] !== 0 && ($n['fee_amount'] < $min || $n['fee_amount'] > Payments::MAX)) {
            throw new UserError(
                tr('The fee must be a number of at least {0}, or empty for no fee.', number_format($min / 100, 2)),
            );
        }
    }
    if (isset($n['fee_label']) && $n['fee_label'] === '') {
        $n['fee_label'] = tr('Diagnostic fee');
    }
    if (isset($in['devices'])) {
        $n['devices'] = read_list($in['devices'], 40);
        if (!$n['devices']) {
            throw new UserError(tr('List at least one kind of device.'));
        }
    }
    if (isset($in['returns'])) {
        $n['returns'] = read_list($in['returns'], 10);
    }
    if (is_array($in['labels'] ?? null)) {
        foreach (Tickets::stages() as $k => $was) {
            $n['labels'][$k] = line($in['labels'][$k] ?? '', 30) ?: $was;
        }
    }
    if (is_array($in['stuck'] ?? null)) {
        foreach (ort_defaults()['stuck'] as $k => $was) {
            $v = $in['stuck'][$k] ?? setting('stuck')[$k];
            $n['stuck'][$k] = is_numeric($v) ? max(0, min(365, (int) $v)) : 0;
        }
    }
    // Changes that would outlast a borrowed login need the password: where emails link to, where
    // alerts go, where invoices ask for money to be sent, and sending the saved email password to a different server.
    $moved = array_filter(['url', 'shop_email', 'invoice_pay'], fn($k) => isset($n[$k]) && $n[$k] !== setting($k));
    $host = isset($n['mail_host']) && $n['mail_host'] !== setting('mail_host') && setting('mail_pass') !== '';
    if ($moved || ($host && !isset($n['mail_pass']))) {
        Auth::confirm($by, $in['now'] ?? '');
    }
    // A new language: the lists the shop has never changed (stage names, devices, ways to get it back and
    // the fee's name) follow it. Any list the shop has changed is left as it is.
    if (isset($n['language']) && $n['language'] !== ort_language()) {
        $old = ort_starting_lists();
        ort_language($n['language']);
        foreach (ort_starting_lists() as $k => $new) {
            if (($n[$k] ?? setting($k)) == $old[$k]) {
                $n[$k] = $new;
            }
        }
    }
    ort_files()->change('settings.json', function (&$s) use ($n) {
        $s = $n + $s;
    });
    setting(null, true);
}
