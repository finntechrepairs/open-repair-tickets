<?php
/**
 * Reading and writing the data folder.
 *
 * Everything is a JSON file. A file is written under a temporary name and
 * then renamed, so a half-written one is never seen, and changes to the same
 * thing wait for each other, so two people cannot overwrite one another.
 */
if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit();
}

final class Files {
    public function __construct(private string $base) {}

    public function path(string $name): string {
        return $this->base . '/' . $name;
    }

    /** Make sure a folder inside the data folder exists. */
    public function folder(string $name): string {
        $d = $this->path($name);
        if (!is_dir($d) && !@mkdir($d, 0700, true) && !is_dir($d)) {
            throw new RuntimeException("cannot create the data folder '$name'");
        }
        return $d;
    }
    public function read(string $name): ?array {
        $raw = @file_get_contents($this->path($name));
        $j = $raw === false ? null : json_decode($raw, true);
        return is_array($j) ? $j : null;
    }
    public function write(string $name, array $data): void {
        $path = $this->path($name);
        $tmp = $path . '.' . bin2hex(random_bytes(5)) . '.tmp';
        $raw = json_encode(
            $data,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT,
        );
        if ($raw === false || @file_put_contents($tmp, $raw) !== strlen($raw) || !@rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException("cannot write '$name' in the data folder");
        }
    }
    public function remove(string $name): bool {
        return @unlink($this->path($name));
    }

    /** Run $fn while nobody else can use the same lock. */
    public function locked(string $lock, callable $fn) {
        $h = @fopen($this->folder('locks') . '/' . preg_replace('/[^A-Za-z0-9._-]/', '_', $lock) . '.lock', 'c');
        if (!$h || !flock($h, LOCK_EX)) {
            throw new RuntimeException("cannot lock '$lock' in the data folder");
        }
        try {
            return $fn();
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
    }
    /** Change one file safely: $fn gets its contents by reference. */
    public function change(string $name, callable $fn) {
        return $this->locked($name, function () use ($name, $fn) {
            $d = $this->read($name) ?? [];
            $out = $fn($d);
            $this->write($name, $d);
            return $out;
        });
    }
}
