<?php
/**
 * Card payments through Stripe Invoicing. Optional, and off until a key is saved.
 *
 * A request belongs to one ticket: a fixed fee or the final bill. Each is a
 * Stripe invoice paid on Stripe's own page, so card details never reach this
 * server. Stripe is always the authority on what has been paid: every state
 * shown was read back from it.
 */
if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit();
}

/** $sure is true when Stripe answered (so it did not do it), false when nothing was heard back. */
final class PayError extends UserError {
    public function __construct(string $m, public int $status = 0, public bool $sure = true) {
        parent::__construct($m, 409);
    }
}

/** A small Stripe client: fixed API version, no redirects, repeats are safe. */
final class Stripe {
    const VERSION = '2026-12-16.endive';
    public function __construct(#[\SensitiveParameter] private string $key) {}
    public function get(string $path, array $q = []): array {
        return $this->call('GET', $path, $q);
    }
    public function post(string $path, array $p = [], string $once = ''): array {
        return $this->call('POST', $path, $p, $once);
    }
    public function delete(string $path): array {
        return $this->call('DELETE', $path);
    }

    /** Stripe wants true and false as words. */
    private static function flat(array $a): array {
        return array_map(fn($v) => is_array($v) ? self::flat($v) : (is_bool($v) ? ($v ? 'true' : 'false') : $v), $a);
    }

    /** $once: Stripe treats a second call with the same value as the first one again. */
    private function call(string $method, string $path, array $data = [], string $once = ''): array {
        $q = http_build_query(self::flat($data));
        $c = curl_init(
            (getenv('ORT_STRIPE') ?: 'https://api.stripe.com') . $path . ($method === 'GET' && $q !== '' ? '?' . $q : ''),
        );
        $head = ['Authorization: Bearer ' . $this->key, 'Stripe-Version: ' . self::VERSION];
        if ($once !== '') {
            $head[] = 'Idempotency-Key: ' . $once;
        }
        $opt = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => $head,
        ];
        if ($method === 'POST') {
            $opt[CURLOPT_POSTFIELDS] = $q;
        }
        curl_setopt_array($c, $opt);
        $raw = curl_exec($c);
        $code = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        if ($raw === false || $code === 0) {
            throw new PayError(tr('Stripe did not answer. Try again in a minute.'), 0, false);
        }
        $j = json_decode((string) $raw, true);
        if ($code >= 200 && $code < 300 && is_array($j)) {
            return $j;
        }
        $m = $j['error']['message'] ?? null;
        // Stripe can quote part of a wrong key back. Never pass one on.
        $m = is_string($m)
            ? (string) preg_replace('/\b(sk|rk|pk|whsec)_[A-Za-z0-9_*]+/', '(key)', $m)
            : tr('Stripe answered with an error ({0}).', $code);
        throw new PayError($m, $code, $code !== 409 && $code !== 429);
    }
}

final class Payments {
    const MAX = 10000000; // 100,000.00 in any currency: a guard against typing mistakes
    const EVENTS = [
        'invoice.paid',
        'invoice.voided',
        'invoice.marked_uncollectible',
        'invoice.updated',
        'charge.refunded',
        'refund.updated',
        'refund.failed',
        'charge.dispute.created',
        'charge.dispute.updated',
        'charge.dispute.closed',
    ];
    /** The only permissions the key needs, and a harmless way to test each: writing
     *  to something that does not exist changes nothing, and "not found" proves it was allowed. */
    const NEEDS = [
        'Customers: Write' => ['post', '/v1/customers/cus_ortcheck'],
        'Invoices: Write' => ['post', '/v1/invoices/in_ortcheck'],
        'Charges: Read' => ['get', '/v1/charges/ch_ortcheck'],
        'Webhook Endpoints: Write' => ['post', '/v1/webhook_endpoints/we_ortcheck'],
    ];

    public function __construct(private Files $files) {
        $files->folder('payments');
    }

    /* ---- keys, and which mode is on: stripe.json ------------------------- */

    public function keys(): array {
        return ($this->files->read('stripe.json') ?? []) + ['mode' => 'off', 'test' => [], 'live' => []];
    }
    private function changeKeys(callable $fn): void {
        $this->files->change('stripe.json', function (&$k) use ($fn) {
            $k += ['mode' => 'off', 'test' => [], 'live' => []];
            $fn($k);
        });
    }
    public function mode(): string {
        $k = $this->keys();
        return $k['mode'] !== 'off' && !empty($k[$k['mode']]['key']) ? $k['mode'] : 'off';
    }
    public function setMode(string $m): void {
        if ($m !== 'off' && empty($this->keys()[$m]['key'])) {
            throw new PayError(tr('Save the {0} key first.', $m));
        }
        $this->changeKeys(function (&$k) use ($m) {
            $k['mode'] = $m;
        });
    }
    public function stripe(bool $live): Stripe {
        $k = $this->keys()[$live ? 'live' : 'test']['key'] ?? '';
        if ($k === '') {
            throw new PayError(tr('There is no {0} Stripe key saved.', $live ? 'live' : 'test'));
        }
        return new Stripe($k);
    }
    /** What the settings page may know. Keys never leave the server. */
    public function setup(): array {
        $k = $this->keys();
        $o = ['mode' => $this->mode(), 'needs' => array_keys(self::NEEDS)];
        foreach (['test', 'live'] as $w) {
            $key = $k[$w]['key'] ?? '';
            $o[$w] = [
                'set' => $key !== '',
                'last4' => $key === '' ? '' : substr($key, -4),
                'heard' => $k[$w]['heard'] ?? 0,
                'moved' => $key !== '' && $k[$w]['hook_url'] !== ort_url('pay/webhook.php'),
            ];
        }
        return $o;
    }
    /** Check a key can do its job, tell Stripe where to send payment notices, and only then save it. */
    public function saveKey(string $which, #[\SensitiveParameter] string $key): void {
        $live = $which === 'live';
        if (!preg_match('/^(sk|rk)_(test|live)_[A-Za-z0-9_]{16,250}$/D', $key, $m)) {
            throw new PayError(tr('That does not look like a Stripe secret key. It should start with {0}', "rk_{$which}_"));
        }
        if (($m[2] === 'live') !== $live) {
            throw new PayError(tr('That is a {0} key. This box is for the {1} one.', $m[2], $which));
        }
        if ($live && $m[1] === 'sk') {
            throw new PayError(
                tr(
                    'That key can do everything in your Stripe account. Make a restricted key with only the four permissions listed.',
                ),
            );
        }
        $s = new Stripe($key);
        $missing = [];
        $url = ort_url('pay/webhook.php');
        foreach (self::NEEDS as $label => [$do, $path]) {
            try {
                $s->$do($path);
            } catch (PayError $e) {
                if ($e->status === 401) {
                    throw new PayError(tr('Stripe does not recognise that key. Check you copied all of it.'));
                }
                if ($e->status === 403) {
                    $missing[] = $label;
                } elseif ($e->status !== 404 && $e->status !== 400) {
                    throw $e;
                }
            }
        }
        if ($missing) {
            throw new PayError(
                tr('That key is missing: {0}. Change the key in Stripe, then save it here again.', implode(', ', $missing)),
            );
        }
        $this->dropHooks($s, [$url, $this->keys()[$which]['hook_url'] ?? $url]);
        $w = $s->post('/v1/webhook_endpoints', [
            'url' => $url,
            'enabled_events' => self::EVENTS,
            'api_version' => Stripe::VERSION,
            'description' => ORT_NAME,
        ]);
        if (empty($w['secret'])) {
            throw new PayError(tr('Stripe did not set up payment notices. Try again.'));
        }
        $this->changeKeys(function (&$k) use ($which, $key, $w, $url) {
            $k[$which] = ['key' => $key, 'hook' => $w['secret'], 'hook_url' => $url, 'heard' => 0];
            if ($which === 'test' && $k['mode'] === 'off') {
                $k['mode'] = 'test';
            }
        });
    }
    /** After the website's address has changed: point Stripe at the new one. */
    public function moveHook(string $which): void {
        $this->saveKey($which, $this->keys()[$which]['key'] ?? '');
    }
    public function removeKey(string $which): void {
        $k = $this->keys()[$which];
        if (!empty($k['key'])) {
            try {
                $this->dropHooks(new Stripe($k['key']), [$k['hook_url']]);
            } catch (PayError) {
                /* the key may already be gone from Stripe */
            }
        }
        $this->changeKeys(function (&$k) use ($which) {
            $k[$which] = [];
            if ($k['mode'] === $which) {
                $k['mode'] = 'off';
            }
        });
    }
    private function dropHooks(Stripe $s, array $urls): void {
        foreach ($s->get('/v1/webhook_endpoints', ['limit' => 100])['data'] as $w) {
            if (in_array($w['url'], $urls, true)) {
                $s->delete('/v1/webhook_endpoints/' . $w['id']);
            }
        }
    }

    /* ---- requests: one file per ticket ----------------------------------- */

    public function get(string $t): array {
        return (Tickets::validId($t) ? $this->files->read("payments/$t.json") : null) ?? [
            'ticket' => $t,
            'customers' => [],
            'items' => [],
        ];
    }
    public function all(): array {
        return array_map(fn($f) => $this->get(basename($f, '.json')), glob($this->files->path('payments/*.json')) ?: []);
    }
    /** Change a ticket's requests. $fn also gets save(), to keep each id as soon as Stripe returns it. */
    private function change(string $t, callable $fn) {
        if (!Tickets::validId($t)) {
            throw new PayError(tr('That ticket was not found.'));
        }
        return $this->files->locked("pay-$t", function () use ($t, $fn) {
            $r = $this->get($t);
            $save = function () use (&$r, $t) {
                $this->files->write("payments/$t.json", $r);
            };
            $out = $fn($r, $save);
            $save();
            return $out;
        });
    }
    /** For a ticket that is being deleted. What was paid stays in Stripe. */
    public function forget(string $t): void {
        foreach ($this->get($t)['items'] as $i) {
            if (in_array($i['state'], ['making', 'open'], true)) {
                throw new PayError(tr('This ticket has a payment waiting. Cancel that first.'));
            }
        }
        $this->files->remove("payments/$t.json");
        $this->files->remove("locks/pay-$t.lock");
    }
    /** The request a customer's link points to. The long code is the permission; the repair number alone opens nothing. */
    public function fromLink($raw): ?array {
        if (!is_string($raw) || !preg_match('/^(' . Tickets::PATTERN . ')\.([a-f0-9]{32})$/D', $raw, $m)) {
            return null;
        }
        foreach ($this->get($m[1])['items'] as $i) {
            if (hash_equals($i['token'], $m[2])) {
                return [$m[1], $i];
            }
        }
        return null;
    }
    /** Is this repair billed through Stripe? A test does not count, and nor does a bill that was refunded in full. */
    public function hasBill(string $t): bool {
        foreach ($this->get($t)['items'] as $i) {
            if (
                $i['kind'] === 'bill' &&
                $i['live'] &&
                (in_array($i['state'], ['making', 'open'], true) || ($i['state'] === 'paid' && $i['refunded'] < $i['amount']))
            ) {
                return true;
            }
        }
        return false;
    }
    public function link(string $t, array $i): string {
        return ort_url('pay/?r=' . $t . '.' . $i['token']);
    }
    private function find(string $field, $value, bool $live): ?array {
        if (!is_string($value) || $value === '') {
            return null;
        }
        foreach ($this->all() as $r) {
            foreach ($r['items'] as $i) {
                if ($i[$field] === $value && $i['live'] === $live) {
                    return [$r['ticket'], $i];
                }
            }
        }
        return null;
    }
    public function markEmailed(string $t, string $pid): void {
        $this->change($t, function (&$r) use ($pid) {
            $r['items'][$pid]['emailed'] = time();
        });
    }

    /** What the shop's fee is made of for this ticket, ready for Tax::work(). */
    public function feeLines(array $ticket): array {
        $s = setting();
        return [['d' => $s['fee_label'], 'p' => $s['fee_amount'], 't' => $s['fee_taxed'] && ($ticket['taxed'] ?? null) !== 0]];
    }
    /** A ticket's real fee in one of these states, or null. One that was refunded in full does not count as paid. */
    public function fee(string $t, array $states): ?array {
        foreach ($this->get($t)['items'] as $i) {
            if ($i['kind'] === 'fee' && $i['live'] && in_array($i['state'], $states, true) && $i['refunded'] < $i['amount']) {
                return $i;
            }
        }
        return null;
    }
    /** Record a new request. Repeating the same $pid returns the first one, so a double tap cannot make two.
     *  $memo is a line for the top of the invoice, when a booking is waiting for it. */
    public function ask(array $ticket, $pid, $kind, array $lines, $shown = null, string $memo = ''): array {
        $live = $this->mode();
        if ($live === 'off') {
            throw new PayError(tr('Card payments are not switched on.'));
        }
        $live = $live === 'live';
        if (!is_string($pid) || !preg_match('/^[a-f0-9]{16}$/D', $pid) || !in_array($kind, ['fee', 'bill'], true)) {
            throw new PayError(tr('That request was not understood.'));
        }
        $s = setting();
        $cur = $s['currency'];
        $min = ORT_CURRENCIES[$cur][1];
        if ($kind === 'fee') {
            $lines = $this->feeLines($ticket);
            if ($s['fee_amount'] < 1) {
                throw new PayError(tr('Set your fee in Settings first.'));
            }
        }
        if (!$lines || count($lines) > 20) {
            throw new PayError(tr('A bill needs between 1 and 20 lines.'));
        }
        $w = Tax::work($lines);
        check_total($w, $shown);
        $total = $w['total'];
        foreach ($w['mode'] === 'on' ? $w['taxes'] : [] as $x) {
            if ($x['amount'] !== 0) {
                $lines[] = ['d' => Tax::name($x), 'p' => $x['amount']];
            }
        }
        if ($total < $min || $total > self::MAX) {
            throw new PayError(tr('The total must be between {0} and {1}.', money($min), money(self::MAX)));
        }
        if ($ticket['customer']['email'] === '') {
            throw new PayError(tr('Add the customer\'s email address first.'));
        }
        return $this->change($ticket['id'], function (&$r) use (
            $pid,
            $kind,
            $lines,
            $ticket,
            $live,
            $total,
            $cur,
            $s,
            $w,
            $memo,
        ) {
            if (isset($r['items'][$pid])) {
                return $r['items'][$pid];
            }
            foreach ($r['items'] as $i) {
                if ($i['kind'] !== $kind || $i['live'] !== $live) {
                    continue;
                }
                if (in_array($i['state'], ['making', 'open'], true)) {
                    throw new PayError(tr('There is already one waiting to be paid. Cancel it first.'));
                }
                if ($kind === 'fee' && $i['state'] === 'paid' && $i['refunded'] < $i['amount']) {
                    throw new PayError(tr('That fee has already been paid.'));
                }
            }
            if ($kind === 'bill' && $live && ort_invoices()->current($ticket['id'])) {
                throw new PayError(tr('This repair already has an invoice. Cancel it first to bill through Stripe instead.'));
            }
            return $r['items'][$pid] = [
                'id' => $pid,
                'token' => bin2hex(random_bytes(16)),
                'kind' => $kind,
                'label' => $kind === 'fee' ? $s['fee_label'] : tr('Repair bill'),
                'live' => $live,
                'currency' => $cur,
                'amount' => $total,
                'lines' => $lines,
                'net' => $w['net'],
                'tax' => $w['tax'],
                'taxes' => $w['taxes'],
                'tax_mode' => $w['mode'],
                'memo' => $memo,
                'state' => 'making',
                'error' => '',
                'created' => time(),
                'checked' => time(),
                'invoice' => '',
                'number' => '',
                'intent' => '',
                'paid_at' => 0,
                'refunded' => 0,
                'disputed' => false,
                'emailed' => 0,
                'told' => false,
                'told_dispute' => false,
                'build' => [
                    'name' => $ticket['customer']['name'] ?: tr('Customer'),
                    'email' => $ticket['customer']['email'],
                    'done' => 0,
                    'try' => ['c' => 0, 'i' => 0, 'l' => 0, 'f' => 0],
                ],
            ];
        });
    }

    /** Make the Stripe invoice one step at a time. Each finished step is saved before the
     *  next, and each call is marked so Stripe knows a repeat, so this can be run again at any time. */
    public function build(string $t, $pid): array {
        return $this->change($t, function (&$r, $save) use ($t, $pid) {
            if (!is_string($pid) || !isset($r['items'][$pid])) {
                throw new PayError(tr('That payment was not found.'));
            }
            $i = &$r['items'][$pid];
            if ($i['state'] !== 'making') {
                return $i;
            }
            // Stripe remembers repeats for 24 hours. After that, starting again is safer.
            if ($i['created'] < time() - 20 * 3600) {
                throw new PayError(tr('This request is too old to finish. Cancel it and make a new one.'));
            }
            $s = $this->stripe($i['live']);
            $b = &$i['build'];
            $cur = $i['currency'];
            $wallet = ($i['live'] ? 'live-' : 'test-') . $cur;
            $step = function (string $k, callable $fn) use (&$i, &$b, $save, $pid) {
                try {
                    return $fn($pid . '-' . $k . $b['try'][$k[0]]);
                } catch (PayError $e) {
                    if ($e->sure) {
                        $b['try'][$k[0]]++;
                    }
                    $i['error'] = $e->getMessage();
                    $save();
                    throw $e;
                } // Stripe said no: trying again is a new call
            };
            $hash = hash('sha256', strtolower($b['email']));
            if (($r['customers'][$wallet]['email'] ?? '') !== $hash) {
                $c = $step(
                    'c',
                    fn($k) => $s->post(
                        '/v1/customers',
                        ['name' => $b['name'], 'email' => $b['email'], 'metadata' => ['ort_ticket' => $t]],
                        $k,
                    ),
                );
                $r['customers'][$wallet] = ['id' => $c['id'], 'email' => $hash];
                $save();
            }
            $customer = $r['customers'][$wallet]['id'];
            if ($i['invoice'] === '') {
                // Tax on top is a line of its own. Tax that is already in the prices is said at the bottom.
                $foot = implode("\n", ($i['tax_mode'] ?? '') === 'in' ? Tax::lines($i['taxes'], $cur) : []);
                $foot = trim($foot . "\n\n" . setting('invoice_footer'));
                $facts = [['name' => tr('Repair number'), 'value' => $t]];
                if (!empty($i['taxes']) && setting('tax_id') !== '') {
                    $facts[] = ['name' => tr('Tax number'), 'value' => setting('tax_id')];
                }
                $inv = $step(
                    'i',
                    fn($k) => $s->post(
                        '/v1/invoices',
                        [
                            'customer' => $customer,
                            'currency' => $cur,
                            'collection_method' => 'send_invoice',
                            'days_until_due' => setting('due_days'),
                            'auto_advance' => false,
                            'pending_invoice_items_behavior' => 'exclude',
                            'custom_fields' => $facts,
                            'metadata' => ['ort_ticket' => $t, 'ort_payment' => $pid],
                            'rendering' => [
                                'pdf' => ['page_size' => in_array($cur, ['usd', 'cad', 'mxn'], true) ? 'letter' : 'a4'],
                            ],
                        ] +
                            ($foot !== '' ? ['footer' => $foot] : []) +
                            (($i['memo'] ?? '') !== '' ? ['description' => $i['memo']] : []),
                        $k,
                    ),
                );
                $i['invoice'] = $inv['id'];
                $save();
            }
            while ($b['done'] < count($i['lines'])) {
                $l = $i['lines'][$b['done']];
                $step(
                    'l' . $b['done'] . '-',
                    fn($k) => $s->post(
                        '/v1/invoiceitems',
                        [
                            'customer' => $customer,
                            'invoice' => $i['invoice'],
                            'currency' => $cur,
                            'amount' => $l['p'],
                            'description' => $l['d'],
                        ],
                        $k,
                    ),
                );
                $b['done']++;
                $save();
            }
            // Never let an invoice out that is not exactly what was asked for.
            $now = $step('f', fn($k) => $s->get('/v1/invoices/' . $i['invoice']));
            if ($now['total'] !== $i['amount'] || $now['currency'] !== $cur || $now['livemode'] !== $i['live']) {
                $i['error'] = tr('The invoice total did not match, so it was not sent.');
                $save();
                throw new PayError($i['error']);
            }
            if ($now['status'] === 'draft') {
                $now = $step(
                    'f',
                    fn($k) => $s->post('/v1/invoices/' . $i['invoice'] . '/finalize', ['auto_advance' => false], $k),
                );
            }
            unset($i['build']);
            $i['number'] = (string) $now['number'];
            $i['error'] = '';
            if ($now['status'] !== 'open') {
                $i['state'] = 'void';
                $i['error'] = tr(
                    'Stripe closed this invoice without charging anyone. That happens when the amount is below its minimum.',
                );
                $save();
                throw new PayError($i['error']);
            }
            $i['state'] = 'open';
            return $i;
        });
    }

    /** Read the real state back from Stripe and keep it. Returns the request, the page to pay on
     *  (if it is open) and any news. $claim is false for a caller that cannot pass the news on. */
    public function sync(string $t, $pid, bool $claim = true): array {
        return $this->change($t, function (&$r) use ($t, $pid, $claim) {
            if (!is_string($pid) || !isset($r['items'][$pid])) {
                throw new PayError(tr('That payment was not found.'));
            }
            $i = &$r['items'][$pid];
            if ($i['invoice'] === '' || in_array($i['state'], ['making', 'void'], true)) {
                return ['item' => $i, 'url' => '', 'news' => []];
            }
            $s = $this->stripe($i['live']);
            $inv = $s->get('/v1/invoices/' . $i['invoice'], ['expand' => ['payments']]);
            if (
                ($inv['metadata']['ort_payment'] ?? '') !== $pid ||
                ($inv['metadata']['ort_ticket'] ?? '') !== $t ||
                $inv['livemode'] !== $i['live'] ||
                $inv['total'] !== $i['amount']
            ) {
                throw new PayError(tr('Stripe\'s invoice does not match this request.'));
            }
            $i['state'] =
                ['paid' => 'paid', 'void' => 'void', 'open' => 'open', 'uncollectible' => 'open'][$inv['status']] ?? $i['state'];
            $i['checked'] = time();
            if ($i['state'] === 'paid') {
                $i['paid_at'] = (int) ($inv['status_transitions']['paid_at'] ?? 0) ?: ($i['paid_at'] ?: time());
                foreach ($inv['payments']['data'] ?? [] as $p) {
                    if ($p['status'] === 'paid' && is_string($p['payment']['payment_intent'] ?? null)) {
                        $i['intent'] = $p['payment']['payment_intent'];
                    }
                }
                if ($i['intent'] !== '') {
                    $back = 0;
                    $disputed = false;
                    foreach ($s->get('/v1/charges', ['payment_intent' => $i['intent'], 'limit' => 10])['data'] as $c) {
                        $back += (int) $c['amount_refunded'];
                        $disputed = $disputed || !empty($c['disputed']);
                    }
                    $i['refunded'] = $back;
                    $i['disputed'] = $disputed;
                }
            }
            $news = []; // claimed here, while nobody else can, so each piece is told once
            if ($claim && $i['state'] === 'paid' && !$i['told']) {
                $i['told'] = true;
                $news[] = 'paid';
            }
            if ($claim && $i['disputed'] && !$i['told_dispute']) {
                $i['told_dispute'] = true;
                $news[] = 'disputed';
            }
            $url =
                $inv['status'] === 'open' && preg_match('#^https://invoice\.stripe\.com/#', (string) $inv['hosted_invoice_url'])
                    ? $inv['hosted_invoice_url']
                    : '';
            return ['item' => $i, 'url' => $url, 'news' => $news];
        });
    }
    /** Check with Stripe, and email the shop if something has happened. */
    public function check(string $t, $pid): array {
        $r = $this->sync($t, $pid);
        foreach ($r['news'] as $n) {
            $this->tell($t, $r['item'], $n);
        }
        if ($r['item']['kind'] === 'fee' && $r['item']['state'] === 'paid') {
            book_settle($t); // a booking may have been waiting for it
        }
        return $r['item'];
    }

    public function cancel(string $t, $pid): array {
        $this->change($t, function (&$r) use ($pid) {
            if (!is_string($pid) || !isset($r['items'][$pid])) {
                throw new PayError(tr('That payment was not found.'));
            }
            $i = &$r['items'][$pid];
            if (!in_array($i['state'], ['making', 'open'], true)) {
                return;
            }
            if ($i['invoice'] !== '') {
                try {
                    $s = $this->stripe($i['live']);
                    $now = $s->get('/v1/invoices/' . $i['invoice'])['status'];
                    if ($now === 'draft') {
                        $s->delete('/v1/invoices/' . $i['invoice']);
                    } elseif ($now === 'open' || $now === 'uncollectible') {
                        $s->post('/v1/invoices/' . $i['invoice'] . '/void', [], $pid . '-v');
                    } elseif ($now === 'paid' && $i['state'] === 'open') {
                        return;
                    } // paid a moment ago: check() below says so
                } catch (PayError $e) {
                    if ($e->status !== 404 && $e->status !== 400) {
                        throw $e;
                    }
                    if ($e->status === 400) {
                        return;
                    }
                }
            }
            $i['state'] = 'void';
            unset($i['build']);
        });
        return $this->check($t, $pid);
    }

    /** A safety net for notices that never arrive. Runs while the ticket board is open: looks at
     *  a few requests each time, unpaid ones every ten minutes and paid ones daily for refunds. */
    public function sweep(): int {
        $due = [];
        $now = time();
        $keys = $this->keys();
        foreach ($this->all() as $r) {
            foreach ($r['items'] as $i) {
                if (empty($keys[$i['live'] ? 'live' : 'test']['key'])) {
                    continue;
                }
                if (
                    ($i['state'] === 'open' && $i['checked'] < $now - 600 && $i['created'] > $now - 120 * 86400) ||
                    ($i['state'] === 'paid' && $i['checked'] < $now - 86400 && $i['paid_at'] > $now - 180 * 86400)
                ) {
                    $due[] = [$i['checked'], $r['ticket'], $i['id']];
                }
            }
        }
        sort($due);
        $due = array_slice($due, 0, 5);
        foreach ($due as [, $t, $pid]) {
            try {
                $this->check($t, $pid);
            } catch (PayError $e) {
                error_log(ORT_NAME . " payments: $t: " . $e->getMessage());
            }
        }
        return count($due);
    }

    /** Check that a notice really came from Stripe: its signature, its age, and that it is for the right mode. */
    public function verify(string $raw, string $header): ?array {
        $time = 0;
        $signed = [];
        foreach (explode(',', $header) as $p) {
            [$k, $v] = explode('=', trim($p), 2) + ['', ''];
            if ($k === 't') {
                $time = (int) $v;
            } elseif ($k === 'v1') {
                $signed[] = $v;
            }
        }
        if (!$time || abs(time() - $time) > 300 || !$signed || count($signed) > 10) {
            return null;
        }
        foreach (['test' => false, 'live' => true] as $which => $live) {
            $secret = $this->keys()[$which]['hook'] ?? '';
            if ($secret === '') {
                continue;
            }
            $want = hash_hmac('sha256', $time . '.' . $raw, $secret);
            foreach ($signed as $s) {
                if (hash_equals($want, $s)) {
                    $e = json_decode($raw, true);
                    return is_array($e) && ($e['livemode'] ?? null) === $live ? $e : null;
                }
            }
        }
        return null;
    }
    /** Act on a notice. It is only a nudge: the invoice is read fresh from Stripe,
     *  so notices that arrive late, twice or out of order cannot leave a ticket wrong. */
    public function heard(array $e): string {
        $live = $e['livemode'];
        $this->changeKeys(function (&$k) use ($live) {
            $k[$live ? 'live' : 'test']['heard'] = time();
        });
        $o = $e['data']['object'] ?? null;
        if (!in_array($e['type'] ?? '', self::EVENTS, true) || !is_array($o)) {
            return 'ignored';
        }
        $f =
            ($o['object'] ?? '') === 'invoice'
                ? $this->find('invoice', $o['id'] ?? '', $live)
                : $this->find('intent', $o['payment_intent'] ?? '', $live);
        if (!$f) {
            return 'not one of ours';
        } // such as an invoice made by hand in Stripe
        $this->check($f[0], $f[1]['id']);
        return 'ok';
    }

    /* ---- emails ----------------------------------------------------------- */

    private function tell(string $t, array $i, string $news): void {
        $tag = $i['live'] ? '' : '[TEST] ';
        $amt = money($i['amount'], $i['currency']);
        if ($news === 'paid') {
            mail_shop(
                $tag . tr('Paid: {0} for {1}', $amt, $t),
                tr('{0} for {1} has been paid.', $i['label'], $t) .
                    "\n\n" .
                    tr('Amount: {0}', $amt) .
                    "\n" .
                    tr('Invoice: {0}', $i['number']) .
                    ($i['live'] ? '' : "\n\n" . tr('This was a test. No real money has moved.')),
            );
        } else {
            mail_shop(
                $tag . tr('Payment disputed: {0}', $t),
                tr('A customer has asked their bank to reverse the {0} payment for {1} (invoice {2}).', $amt, $t, $i['number']) .
                    "\n\n" .
                    tr('Stripe gives you a deadline to reply. Open Disputes in your Stripe dashboard to see it.'),
            );
        }
    }
    /** Send the customer their link. In test mode it goes to the shop instead. */
    public function mailLink(array $t, array $i): bool {
        $amt = money($i['amount'], $i['currency']);
        $note = setting($i['kind'] === 'fee' ? 'fee_note' : 'bill_note');
        $dev = Tickets::device($t);
        $l = [
            $t['customer']['name'] !== '' ? tr('Hello {0},', $t['customer']['name']) : tr('Hello,'),
            '',
            $i['kind'] === 'fee'
                ? ($dev !== ''
                    ? tr('{0} for repair {1} ({2}) is ready to pay.', $i['label'], $t['id'], $dev)
                    : tr('{0} for repair {1} is ready to pay.', $i['label'], $t['id']))
                : ($dev !== ''
                    ? tr('The bill for repair {0} ({1}) is ready to pay.', $t['id'], $dev)
                    : tr('The bill for repair {0} is ready to pay.', $t['id'])),
            '',
        ];
        if ($i['kind'] === 'bill') {
            foreach ($i['lines'] as $x) {
                $l[] = $x['d'] . ': ' . money($x['p'], $i['currency']);
            }
        }
        array_push(
            $l,
            tr('Total: {0}', $amt),
            ...Tax::lines($i['taxes'] ?? [], $i['currency']),
            ...[
                '',
                tr('Pay here:'),
                $this->link($t['id'], $i),
                '',
                tr(
                    'The link opens a secure payment page run by Stripe, where you can also download your invoice. Our website never sees your card details.',
                ),
                '',
            ],
        );
        if ($note !== '') {
            array_push($l, $note, '');
        }
        array_push($l, tr('If you have any questions, reply to this email.'), '', setting('shop_name'));
        $subject = tr('{0} for {1}: {2}', $i['kind'] === 'fee' ? $i['label'] : tr('Your repair bill'), $t['id'], $amt);
        $to = $t['customer']['email'];
        if (!$i['live']) {
            array_unshift(
                $l,
                tr('TEST: this is what the customer would get. It was sent only to you, and no real money can move.'),
                '',
            );
            $subject = "[TEST] $subject";
            $to = setting('shop_email');
        }
        $ok = send_mail($to, $subject, implode("\n", $l));
        if ($ok) {
            $this->markEmailed($t['id'], $i['id']);
        }
        return $ok;
    }

    /* ---- what the pages show ---------------------------------------------- */

    /** For staff: no link code, and only tests while testing. */
    public function forStaff(string $t): array {
        $test = $this->mode() === 'test';
        $out = [];
        foreach ($this->get($t)['items'] as $i) {
            if ($i['live'] !== $test) {
                $out[] = array_diff_key($i, array_flip(['token', 'build', 'intent', 'told', 'told_dispute', 'checked'])) + [
                    'symbol' => ORT_CURRENCIES[$i['currency']][0],
                ];
            }
        }
        return $out;
    }
    /** For customers: real requests only, never tests. */
    public function forCustomer(string $t): array {
        $out = [];
        foreach ($this->get($t)['items'] as $i) {
            if ($i['live'] && in_array($i['state'], ['open', 'paid'], true)) {
                $out[] = [
                    'label' => $i['label'],
                    'amount' => money($i['amount'], $i['currency']),
                    'state' => $i['state'],
                    'paid_at' => $i['paid_at'],
                    'refunded' => $i['refunded']
                        ? ($i['refunded'] >= $i['amount']
                            ? 'all'
                            : money($i['refunded'], $i['currency']))
                        : '',
                    'url' => $i['state'] === 'open' ? 'pay/?r=' . $t . '.' . $i['token'] : '',
                ];
            }
        }
        return $out;
    }
    /** For the board: [text, is it paid?] by ticket. */
    public function tags(): array {
        $test = $this->mode() === 'test';
        $out = [];
        foreach ($this->all() as $r) {
            foreach ($r['items'] as $i) {
                if ($i['live'] === $test || !in_array($i['state'], ['open', 'paid'], true)) {
                    continue;
                }
                $amt = money($i['amount'], $i['currency']);
                $word = $i['disputed']
                    ? tr('{0} disputed', $amt)
                    : ($i['state'] === 'open'
                        ? tr('{0} unpaid', $amt)
                        : ($i['refunded'] >= $i['amount']
                            ? tr('{0} refunded', $amt)
                            : ($i['refunded']
                                ? tr('{0} part refunded', $amt)
                                : tr('{0} paid', $amt))));
                $out[$r['ticket']][] = [$word, !$i['disputed'] && $i['state'] === 'paid' && !$i['refunded']];
            }
        }
        return $out;
    }
}
function ort_payments(): Payments {
    static $p = null;
    return $p ??= new Payments(ort_files());
}
