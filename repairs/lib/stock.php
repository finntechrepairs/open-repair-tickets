<?php
/**
 * Stock: the parts on the shelf, and repair types, which are lists of the
 * parts a kind of repair uses. Kept in one file, stock.json.
 */
if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit();
}

final class Stock {
    const MOST_ITEMS = 2000;
    const MOST_TYPES = 200;
    const MOST_PARTS = 30; // in one repair type
    const MOST_COUNT = 1000000;
    const KEEP_LOG = 20; // changes remembered for each item

    /** Items that have just run low, for alert(). */
    private array $ranLow = [];

    public function __construct(private Files $files) {}

    private function read(): array {
        return ($this->files->read('stock.json') ?? []) + ['items' => [], 'types' => []];
    }
    private function change(callable $fn) {
        return $this->files->change('stock.json', function (&$d) use ($fn) {
            $d += ['items' => [], 'types' => []];
            return $fn($d);
        });
    }
    public static function low(array $i): bool {
        return $i['low'] !== null && $i['qty'] <= $i['low'];
    }
    public function item($id): ?array {
        return is_string($id) ? $this->read()['items'][$id] ?? null : null;
    }
    public function type($id): ?array {
        return is_string($id) ? $this->read()['types'][$id] ?? null : null;
    }
    /** What the staff page shows. */
    public function lists(): array {
        $d = $this->read();
        $items = [];
        foreach ($d['items'] as $id => $i) {
            unset($i['log']);
            $items[] = ['id' => $id, 'is_low' => self::low($i)] + $i;
        }
        $types = [];
        foreach ($d['types'] as $id => $t) {
            $types[] = ['id' => $id] + $t;
        }
        $byName = fn($a, $b) => strnatcasecmp($a['name'], $b['name']);
        usort($items, $byName);
        usort($types, $byName);
        return ['items' => $items, 'types' => $types];
    }

    /** Every change to a count goes through here, so the history and the low-stock check never miss one. */
    private function count(array &$i, int $to, string $by, string $why): void {
        if ($to === $i['qty']) {
            return;
        }
        $was = self::low($i);
        array_unshift($i['log'], ['ts' => time(), 'by' => $by, 'change' => $to - $i['qty'], 'now' => $to, 'why' => $why]);
        $i['log'] = array_slice($i['log'], 0, self::KEEP_LOG);
        $i['qty'] = $to;
        if (!$was && self::low($i)) {
            $this->ranLow[] = [$i['name'], $to];
        }
    }
    private static function number($v, int $least, int $most): int {
        $v = is_int($v) ? (string) $v : (is_string($v) ? trim($v) : '');
        if (!preg_match('/^-?\d{1,7}$/D', $v) || (int) $v < $least || (int) $v > $most) {
            throw new UserError(tr('Enter a whole number from {0} to {1}.', $least, $most));
        }
        return (int) $v;
    }

    /** Add an item, or change its details. The count of an existing item changes only through setCount() and add(). */
    public function save(array $in, string $by): string {
        $name = line($in['name'] ?? '', 160);
        if ($name === '') {
            throw new UserError(tr('Give the part a name.'));
        }
        $blank = fn($k) => line((string) (is_scalar($in[$k] ?? '') ? $in[$k] ?? '' : ''), 20) === '';
        $cost = $blank('cost') ? 0 : read_money($in['cost']);
        if ($cost === null || $cost < 0) {
            throw new UserError(tr('The cost must be a number, such as 4 or 4.50.'));
        }
        $low = $blank('low') ? null : self::number($in['low'], 0, self::MOST_COUNT);
        $qty = $blank('qty') ? 0 : self::number($in['qty'], 0, self::MOST_COUNT);
        $facts = ['name' => $name, 'sku' => line($in['sku'] ?? '', 80), 'cost' => $cost, 'low' => $low];
        return $this->change(function (&$d) use ($in, $facts, $qty, $by) {
            $id = $in['item'] ?? '';
            if ($id !== '') {
                if (!is_string($id) || !isset($d['items'][$id])) {
                    throw new UserError(tr('That item is not in your stock.'), 404);
                }
                $d['items'][$id] = $facts + $d['items'][$id];
                return $id;
            }
            if (count($d['items']) >= self::MOST_ITEMS) {
                throw new UserError(tr('Your stock list is full. It holds {0} items.', self::MOST_ITEMS), 409);
            }
            $id = 's' . bin2hex(random_bytes(6)); // starts with a letter, as PHP would turn an all-digit key into a number
            $d['items'][$id] = $facts + ['qty' => 0, 'log' => []];
            $this->count($d['items'][$id], $qty, $by, tr('First count'));
            $this->ranLow = []; // nothing has run out: it has only just been listed
            return $id;
        });
    }
    /** What is really on the shelf, after counting it. */
    public function setCount($id, $qty, string $by): void {
        $qty = self::number($qty, 0, self::MOST_COUNT);
        $this->change(function (&$d) use ($id, $qty, $by) {
            if (!is_string($id) || !isset($d['items'][$id])) {
                throw new UserError(tr('That item is not in your stock.'), 404);
            }
            $this->count($d['items'][$id], $qty, $by, tr('Counted'));
        });
    }
    /** More has arrived. */
    public function add($id, $more, string $by): void {
        $more = self::number($more, 1, self::MOST_COUNT);
        $this->change(function (&$d) use ($id, $more, $by) {
            if (!is_string($id) || !isset($d['items'][$id])) {
                throw new UserError(tr('That item is not in your stock.'), 404);
            }
            $this->count($d['items'][$id], min(self::MOST_COUNT, $d['items'][$id]['qty'] + $more), $by, tr('Arrived'));
        });
    }
    /** Take up to $n for a ticket (or put $n back, if it is below zero). Returns how many really moved. */
    public function take(string $id, int $n, string $by, string $ticket): int {
        return $this->change(function (&$d) use ($id, $n, $by, $ticket) {
            if (!isset($d['items'][$id])) {
                return 0; // it has been deleted from the stock list since
            }
            $n = min($n, $d['items'][$id]['qty']);
            $this->count($d['items'][$id], $d['items'][$id]['qty'] - $n, $by, $ticket);
            return $n;
        });
    }
    public function log($id): array {
        return $this->item($id)['log'] ?? [];
    }
    public function remove($id): void {
        $this->change(function (&$d) use ($id) {
            if (is_string($id)) {
                unset($d['items'][$id]);
                foreach ($d['types'] as &$t) {
                    $t['parts'] = array_values(array_filter($t['parts'], fn($p) => $p['item'] !== $id));
                }
            }
        });
    }

    public function saveType(array $in): string {
        $name = line($in['name'] ?? '', 120);
        if ($name === '') {
            throw new UserError(tr('Give the repair type a name.'));
        }
        $parts = [];
        foreach (is_array($in['parts'] ?? null) ? $in['parts'] : [] as $p) {
            $item = is_array($p) ? $p['item'] ?? '' : '';
            if (!is_string($item) || $item === '') {
                continue;
            }
            $parts[$item] = ['item' => $item, 'qty' => self::number($p['qty'] ?? 1, 1, 999)];
        }
        if (!$parts) {
            throw new UserError(tr('Choose at least one part.'));
        }
        if (count($parts) > self::MOST_PARTS) {
            throw new UserError(tr('A repair type can have up to {0} parts.', self::MOST_PARTS));
        }
        return $this->change(function (&$d) use ($in, $name, $parts) {
            foreach ($parts as $item => $p) {
                if (!isset($d['items'][$item])) {
                    throw new UserError(tr('That item is not in your stock.'), 404);
                }
            }
            $id = $in['type'] ?? '';
            if ($id === '') {
                if (count($d['types']) >= self::MOST_TYPES) {
                    throw new UserError(tr('You already have {0} repair types.', self::MOST_TYPES), 409);
                }
                $id = 't' . bin2hex(random_bytes(6));
            } elseif (!is_string($id) || !isset($d['types'][$id])) {
                throw new UserError(tr('That repair type was not found.'), 404);
            }
            $d['types'][$id] = ['name' => $name, 'parts' => array_values($parts)];
            return $id;
        });
    }
    public function removeType($id): void {
        $this->change(function (&$d) use ($id) {
            if (is_string($id)) {
                unset($d['types'][$id]);
            }
        });
    }

    /** Email the shop about anything that has just run low. Call it once the change is safely saved. */
    public function alert(): void {
        $low = $this->ranLow;
        $this->ranLow = [];
        if ($low && setting('stock_mail')) {
            mail_shop(
                count($low) === 1 ? tr('Running low: {0}', $low[0][0]) : tr('{0} parts are running low', count($low)),
                implode("\n", array_map(fn($x) => tr('{0}: {1} left', $x[0], $x[1]), $low)),
            );
        }
    }
}
function ort_stock(): Stock {
    static $s = null;
    return $s ??= new Stock(ort_files());
}

/**
 * Change a ticket and the stock together. $fn gets the ticket by reference and take($item, $n), which takes
 * up to $n from stock (or puts back, below zero) and says how many moved. If the ticket cannot be saved, the
 * stock goes back to how it was. The ticket is always locked before the stock, so two changes cannot block each other.
 */
function change_with_stock(string $id, string $by, callable $fn): array {
    $stock = ort_stock();
    $moved = [];
    $take = function (string $item, int $n) use ($stock, $by, $id, &$moved): int {
        $got = setting('stock_on') && $n !== 0 ? $stock->take($item, $n, $by, $id) : 0;
        $moved[] = [$item, $got];
        return $got;
    };
    try {
        $t = ort_tickets()->change($id, function (&$t) use ($fn, $take) {
            $fn($t, $take);
        });
    } catch (Throwable $e) {
        foreach ($moved as [$item, $n]) {
            if ($n !== 0) {
                $stock->take($item, -$n, $by, $id);
            }
        }
        throw $e;
    }
    $stock->alert();
    return $t;
}
