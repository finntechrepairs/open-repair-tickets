<?php
/** The shop's accent colour, as a small stylesheet. */
require dirname(__DIR__) . '/lib/boot.php';
$c = preg_match('/^#[0-9a-f]{6}$/Di', setting('accent')) ? setting('accent') : '#4aa3ff';
[$r, $g, $b] = array_map(
    fn($x) => ($v = hexdec($x) / 255) <= 0.04045 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4,
    str_split(substr($c, 1), 2),
);
header('Content-Type: text/css');
header('Cache-Control: public, max-age=86400');
header('X-Content-Type-Options: nosniff');
// Black or white text on the accent colour, whichever is easier to read.
echo ":root{--accent:$c;--on-accent:", 0.2126 * $r + 0.7152 * $g + 0.0722 * $b > 0.179 ? '#0b1218' : '#ffffff', '}';
