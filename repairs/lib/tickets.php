<?php
/**
 * Repair tickets: one JSON file each, plus a folder for each ticket's files.
 */
if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit();
}

final class Tickets {
    /** The stages, in board order. What they are called can be changed in Settings. */
    const STAGES = [
        'received' => 'Received',
        'diagnosing' => 'Diagnosing',
        'quote_sent' => 'Quote sent',
        'awaiting_parts' => 'Awaiting parts',
        'in_progress' => 'In progress',
        'ready' => 'Ready',
        'completed' => 'Completed',
        'cancelled' => 'Cancelled',
    ];
    const FINISHED = ['completed', 'cancelled'];
    const PART_STATES = ['needed' => 'Needed', 'ordered' => 'Ordered', 'received' => 'Received', 'fitted' => 'Fitted'];
    const PRIORITIES = ['low' => 'Low', 'normal' => 'Normal', 'high' => 'High', 'urgent' => 'Urgent'];
    /** The same lists in the shop's language. */
    public static function partStates(): array {
        return ['needed' => tr('Needed'), 'ordered' => tr('Ordered'), 'received' => tr('Received'), 'fitted' => tr('Fitted')];
    }
    public static function priorities(): array {
        return ['low' => tr('Low'), 'normal' => tr('Normal'), 'high' => tr('High'), 'urgent' => tr('Urgent')];
    }
    /** The names a new shop's stages start with. The shop can rename them in Settings. */
    public static function stages(): array {
        return [
            'received' => tr('Received'),
            'diagnosing' => tr('Diagnosing'),
            'quote_sent' => tr('Quote sent'),
            'awaiting_parts' => tr('Awaiting parts'),
            'in_progress' => tr('In progress'),
            'ready' => tr('Ready'),
            'completed' => tr('Completed'),
            'cancelled' => tr('Cancelled'),
        ];
    }
    /** Letters and numbers that are hard to mix up when read out. */
    const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    const PATTERN = '[A-Z0-9]{2,6}-[A-HJKMNP-Z2-9]{6}';

    public function __construct(private Files $files) {}

    public static function validId($id): bool {
        return is_string($id) && preg_match('/^' . self::PATTERN . '$/D', $id) === 1;
    }

    /** Turn what a customer typed ("fix 8k4q2m", "8K4Q2M") into a repair number. */
    public static function readId($typed, string $prefix): string {
        $s = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', is_string($typed) ? substr($typed, 0, 40) : ''));
        $id = (substr($s, 0, -6) ?: $prefix) . '-' . substr($s, -6);
        return self::validId($id) ? $id : '';
    }

    public function get($id): ?array {
        $t = self::validId($id) ? $this->files->read("tickets/$id.json") : null;
        return $t && ($t['id'] ?? '') === $id ? $t : null;
    }
    /** Every ticket, newest first. */
    public function all(): array {
        $out = [];
        foreach (glob($this->files->folder('tickets') . '/*.json') ?: [] as $f) {
            $t = $this->get(basename($f, '.json'));
            if ($t) {
                $out[] = $t;
            }
        }
        usort($out, fn($a, $b) => $b['created'] <=> $a['created']);
        return $out;
    }
    /** Save a new ticket under a number nobody else has. */
    public function create(string $prefix, array $details, string $by): array {
        $this->files->folder('tickets');
        return $this->files->locked('ticket-numbers', function () use ($prefix, $details, $by) {
            do {
                $id = $prefix . '-';
                for ($i = 0; $i < 6; $i++) {
                    $id .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
                }
                // Invoices outlive a ticket that is deleted, so its number must not be given to somebody else's repair.
            } while (is_file($this->files->path("tickets/$id.json")) || is_file($this->files->path("invoices/$id.json")));
            $t = array_replace_recursive(
                [
                    'id' => $id,
                    'created' => time(),
                    'updated' => time(),
                    'source' => 'staff',
                    'archived' => false,
                    'customer' => ['name' => '', 'email' => '', 'phone' => ''],
                    'device' => ['type' => '', 'model' => '', 'serial' => ''],
                    'fault' => '',
                    'value' => null,
                    'return' => '',
                    'status' => 'received',
                    'priority' => 'normal',
                    'who' => '',
                    'due' => '',
                    'private_note' => '',
                    'quote' => null,
                    'taxed' => null, // how much of the quote is taxed: null is all of it
                    'price' => null, // the quote with its tax worked out, by the rates there were then
                    'labour' => null,
                    'postage' => null,
                    'decision' => null,
                    'parts' => [],
                    'files' => [],
                    'history' => [],
                    'seen' => 0,
                ],
                $details,
            );
            self::log($t, 'system', $t['source'] === 'form' ? tr('Sent in by the customer') : tr('Ticket created'), $by);
            $this->files->write("tickets/$id.json", $t);
            return $t;
        });
    }
    /** Change a ticket. $fn gets it by reference; throw from inside $fn to change nothing. */
    public function change($id, callable $fn): array {
        if (!self::validId($id)) {
            throw new UserError(tr('That ticket was not found'), 404);
        }
        return $this->files->locked("ticket-$id", function () use ($id, $fn) {
            $t = $this->get($id);
            if (!$t) {
                throw new UserError(tr('That ticket was not found'), 404);
            }
            $before = $t;
            $fn($t);
            if ($t !== $before) {
                $t['updated'] = time();
                $this->files->write("tickets/$id.json", $t);
            }
            return $t;
        });
    }
    /** Remove a ticket and its files for good. */
    public function destroy(string $id): void {
        if (!self::validId($id)) {
            return;
        }
        $this->files->locked("ticket-$id", function () use ($id) {
            foreach (glob($this->files->path("files/$id/*")) ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($this->files->path("files/$id"));
            if (!$this->files->remove("tickets/$id.json")) {
                throw new RuntimeException("cannot delete ticket $id");
            }
        });
        $this->files->remove("locks/ticket-$id.lock");
    }

    /** Add to a ticket's history. $kind: system, stage, note (private), reply (to the customer), customer (from them), part. */
    public static function log(array &$t, string $kind, string $text, string $by, array $extra = []): string {
        $id = bin2hex(random_bytes(5));
        $t['history'][] =
            ['id' => $id, 'ts' => time(), 'kind' => $kind, 'text' => $text, 'stage' => $t['status'], 'by' => $by] + $extra;
        return $id;
    }
    /** Note on a history entry whether its email went. */
    public function markEmailed(string $id, string $entry, bool $ok): array {
        return $this->change($id, function (&$t) use ($entry, $ok) {
            foreach ($t['history'] as &$x) {
                if ($x['id'] === $entry) {
                    $x['emailed'] = $ok;
                }
            }
        });
    }

    public static function device(array $t): string {
        return trim($t['device']['type'] . ' ' . $t['device']['model']);
    }
    /** What the customer pays for the quote: with tax, if the shop charges it. */
    public static function total(array $t): ?int {
        return $t['price']['total'] ?? $t['quote'];
    }
    public static function tax(array $t): int {
        return $t['quote'] === null ? 0 : $t['price']['tax'] ?? 0;
    }
    public static function cost(array $t): int {
        $sum = (int) $t['labour'] + (int) $t['postage'];
        foreach ($t['parts'] as $p) {
            $sum += $p['cost'] * $p['qty'];
        }
        return $sum;
    }

    /** What a customer may see. Built up from nothing, so a field added to a
     *  ticket later stays private until somebody lists it here. */
    public static function forCustomer(array $t): array {
        $history = [];
        foreach ($t['history'] as $x) {
            if (in_array($x['kind'], ['stage', 'reply', 'customer'], true)) {
                $history[] = [
                    'ts' => $x['ts'],
                    'text' => $x['text'],
                    'stage' => $x['kind'] === 'stage' ? $x['stage'] : '',
                    'mine' => $x['kind'] === 'customer',
                ];
            }
        }
        $photos = array_values(
            array_map(
                fn($f) => ['id' => $f['id'], 'name' => $f['name'], 'thumb' => $f['thumb']],
                array_filter($t['files'], fn($f) => $f['from'] === 'customer'),
            ),
        );
        $open = $t['status'] === 'quote_sent' && $t['quote'] !== null && !$t['decision'];
        $now = self::total($t);
        return [
            'id' => $t['id'],
            'device' => self::device($t),
            'stage' => $t['status'],
            'history' => $history,
            'photos' => $photos,
            'quote' =>
                $open || $t['decision']
                    ? [
                        'amount' => $t['decision']['amount'] ?? $now,
                        'taxes' => Tax::lines(
                            $t['decision'] && $t['decision']['amount'] !== $now ? [] : $t['price']['taxes'] ?? [],
                        ),
                        'open' => $open,
                        'decision' => $t['decision']['what'] ?? '',
                    ]
                    : null,
        ];
    }

    /* ---- photos and files ------------------------------------------------ */

    public function filePath(array $t, array $f, bool $thumb = false): string {
        return $this->files->path("files/{$t['id']}/" . basename($f['stored']) . ($thumb ? '.thumb' : ''));
    }

    /** Check an uploaded file by what is in it, and store it under a made-up name. */
    private function store(string $id, $up, string $from, int $maxMb): array {
        if (!is_array($up) || is_array($up['error'] ?? null)) {
            throw new UserError(tr('No file arrived. It may be larger than this website allows.'), 413);
        }
        if (in_array($up['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $up['size'] > $maxMb * 1048576) {
            throw new UserError(tr('That file is too big. The limit is {0} MB.', $maxMb), 413);
        }
        if ($up['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($up['tmp_name'])) {
            throw new UserError(tr('The file did not arrive in one piece. Please try again.'));
        }
        // Some hosts switch this function off. Then there is nothing to check.
        $free = function_exists('disk_free_space') ? (@disk_free_space($this->files->path('')) ?: PHP_INT_MAX) : PHP_INT_MAX;
        if ($free < 200 * 1048576) {
            throw new UserError(tr('This website is almost out of space, so it cannot take files at the moment.'), 507);
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($up['tmp_name']) ?: '';
        $images = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/heic' => 'heic',
            'image/heif' => 'heif',
        ];
        $others = [
            'image/gif' => 'gif',
            'image/bmp' => 'bmp',
            'application/pdf' => 'pdf',
            'text/plain' => 'txt',
            'application/zip' => 'zip',
            'application/octet-stream' => 'bin',
        ];
        $ext = $images[$mime] ?? ($from === 'staff' ? $others[$mime] ?? null : null);
        if (!$ext) {
            throw new UserError(
                $from === 'staff'
                    ? tr('That kind of file is not allowed. Use photos, PDF, text or zip files.')
                    : tr('Please send photos only: JPEG, PNG, WebP or HEIC.'),
                415,
            );
        }
        $stored = bin2hex(random_bytes(12)) . '.' . $ext;
        $dest = $this->files->folder("files/$id") . '/' . $stored;
        if (!move_uploaded_file($up['tmp_name'], $dest)) {
            throw new RuntimeException('cannot store an uploaded file');
        }
        @chmod($dest, 0600);
        $name = line(preg_replace('/[^\p{L}\p{N}._ -]+/u', '_', mb_scrub((string) $up['name'], 'UTF-8')), 120) ?: "file.$ext";
        return [
            'id' => bin2hex(random_bytes(6)),
            'name' => $name,
            'stored' => $stored,
            'mime' => $mime,
            'size' => (int) $up['size'],
            // One at a time, so several big photos at once cannot use up the server's memory.
            'thumb' => $this->files->locked('thumbnail', fn() => self::thumb($dest, $mime)),
            'from' => $from,
            'added' => time(),
        ];
    }
    /** Store an uploaded file and note it on the ticket. */
    public function attach(string $id, $up, string $from, int $maxMb, string $note, string $by, int $most = 0): array {
        $f = $this->store($id, $up, $from, $maxMb);
        try {
            return $this->change($id, function (&$t) use ($f, $from, $note, $by, $most) {
                // Counted here, while nobody else can change the ticket, so several at once cannot pass the limit.
                if ($most && count(array_filter($t['files'], fn($x) => $x['from'] === $from)) >= $most) {
                    throw new UserError(tr('You have reached the limit of {0} photos for this repair.', $most), 409, 'full');
                }
                $t['files'][] = $f;
                self::log($t, $from === 'customer' ? 'customer' : 'system', $note . $f['name'], $by);
            });
        } catch (Throwable $e) {
            // The ticket could not be changed, so do not leave a file nobody can see.
            $here = ['id' => $id];
            @unlink($this->filePath($here, $f));
            @unlink($this->filePath($here, $f, true));
            throw $e;
        }
    }
    /** Make a small copy to show in lists. Returns false when that is not possible. */
    private static function thumb(string $path, string $mime): bool {
        $open =
            [
                'image/jpeg' => 'imagecreatefromjpeg',
                'image/png' => 'imagecreatefrompng',
                'image/webp' => 'imagecreatefromwebp',
                'image/gif' => 'imagecreatefromgif',
            ][$mime] ?? '';
        if ($open === '' || !function_exists($open)) {
            return false;
        }
        [$w, $h] = @getimagesize($path) ?: [0, 0];
        // A photo needs about five bytes a pixel once opened. Never let a huge one use up the memory.
        $limit = ini_get('memory_limit');
        $bytes = (int) $limit * (['k' => 1024, 'm' => 1048576, 'g' => 1073741824][strtolower(substr($limit, -1))] ?? 1);
        if ($w < 1 || $h < 1 || $w * $h > 40e6 || ($bytes > 0 && $w * $h * 5 > $bytes - memory_get_usage() - 8e6)) {
            return false;
        }
        $img = @$open($path);
        if (!$img) {
            return false;
        }
        $scale = min(1, 480 / max($w, $h));
        $nw = max(1, (int) ($w * $scale));
        $nh = max(1, (int) ($h * $scale));
        $small = imagecreatetruecolor($nw, $nh);
        imagefill($small, 0, 0, imagecolorallocate($small, 255, 255, 255));
        imagecopyresampled($small, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
        $turn =
            function_exists('exif_read_data') && $mime === 'image/jpeg'
                ? [3 => 180, 6 => 270, 8 => 90][@exif_read_data($path)['Orientation'] ?? 1] ?? 0
                : 0;
        if ($turn) {
            $small = imagerotate($small, $turn, 0) ?: $small;
        }
        return @imagejpeg($small, $path . '.thumb', 80);
    }
    /** Send a stored file to the browser. Only pictures open in the page; anything else downloads. */
    public function send(array $t, array $f, bool $thumb): never {
        $path = $this->filePath($t, $f, $thumb && $f['thumb']);
        if (!is_file($path)) {
            http_response_code(404);
            exit();
        }
        $show =
            $thumb && $f['thumb']
                ? 'image/jpeg'
                : (in_array($f['mime'], ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)
                    ? $f['mime']
                    : '');
        header('Content-Type: ' . ($show ?: 'application/octet-stream'));
        header('Content-Disposition: ' . ($show ? 'inline' : 'attachment') . "; filename*=UTF-8''" . rawurlencode($f['name']));
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, max-age=600');
        header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox");
        readfile($path);
        exit();
    }
}
