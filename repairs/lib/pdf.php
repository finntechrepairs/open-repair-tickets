<?php
/**
 * Writes PDF files: text, lines and boxes, in the fonts in lib/fonts. Only the
 * letters a file uses are put in it, so an invoice stays small.
 *
 * Arabic letters are joined up and right-to-left text is put in order here,
 * because a PDF holds letters as they are seen and not as they are typed.
 */
if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit();
}

/** Reads a TrueType font, and makes a smaller copy with only some of its letters. */
final class Font {
    private string $d;
    private array $at = [];
    private array $map = [];
    private array $used = [0 => ''];
    public int $ascent;
    public int $descent;
    public int $em;
    public int $glyphs;
    private int $wide;

    public function __construct(public string $name, string $file) {
        $this->d = (string) @file_get_contents($file);
        if (substr($this->d, 0, 4) !== "\0\1\0\0") {
            throw new RuntimeException("cannot read the font $name");
        }
        for ($i = 0, $n = $this->u16(4); $i < $n; $i++) {
            $p = 12 + 16 * $i;
            $this->at[substr($this->d, $p, 4)] = [$this->u32($p + 8), $this->u32($p + 12)];
        }
        $this->em = $this->u16($this->at['head'][0] + 18);
        $this->ascent = $this->s16($this->at['hhea'][0] + 4);
        $this->descent = $this->s16($this->at['hhea'][0] + 6);
        $this->wide = $this->u16($this->at['hhea'][0] + 34);
        $this->glyphs = $this->u16($this->at['maxp'][0] + 4);
        $this->readMap();
    }
    private function u16(int $p): int {
        return (ord($this->d[$p]) << 8) | ord($this->d[$p + 1]);
    }
    private function s16(int $p): int {
        $v = $this->u16($p);
        return $v > 32767 ? $v - 65536 : $v;
    }
    private function u32(int $p): int {
        return unpack('N', $this->d, $p)[1];
    }
    /** Which drawing each letter has. The fonts here keep this in one table, of the kind numbered 4. */
    private function readMap(): void {
        $c = $this->at['cmap'][0];
        for ($i = 0, $n = $this->u16($c + 2); $i < $n; $i++) {
            $t = $c + $this->u32($c + 8 + 8 * $i);
            if ($this->u16($t) !== 4) {
                continue;
            }
            $seg = $this->u16($t + 6); // twice the number of ranges
            for ($k = 0; $k < $seg; $k += 2) {
                $end = $this->u16($t + 14 + $k);
                $start = $this->u16($t + 16 + $seg + $k);
                $delta = $this->u16($t + 16 + 2 * $seg + $k);
                $ro = $t + 16 + 3 * $seg + $k;
                $off = $this->u16($ro);
                for ($u = $start; $u <= $end && $u < 0xffff; $u++) {
                    $g = $off === 0 ? $u : $this->u16($ro + $off + 2 * ($u - $start));
                    if ($off === 0 || $g !== 0) {
                        $g = ($g + $delta) & 0xffff;
                    }
                    if ($g !== 0) {
                        $this->map[$u] = $g;
                    }
                }
            }
            return;
        }
        throw new RuntimeException("the font {$this->name} has no letters this app can find");
    }
    public function has(int $u): bool {
        return isset($this->map[$u]);
    }
    /** How wide a letter is, in thousandths of its size. */
    public function width(int $u): float {
        return $this->glyphWidth($this->map[$u] ?? 0);
    }
    private function glyphWidth(int $g): float {
        return ($this->u16($this->at['hmtx'][0] + 4 * min($g, $this->wide - 1)) * 1000) / $this->em;
    }
    /** The middle of a letter's drawing, in thousandths of its size. */
    public function middle(int $u): float {
        $s = $this->glyf($this->map[$u] ?? 0);
        if (strlen($s) < 10) {
            return 0;
        }
        [$a, $z] = array_map(fn($v) => $v > 32767 ? $v - 65536 : $v, [unpack('n', $s, 2)[1], unpack('n', $s, 6)[1]]);
        return (($a + $z) * 500) / $this->em;
    }
    /** The number of a letter's drawing. $text is what somebody copying it out of the PDF should get. */
    public function glyph(int $u, string $text): int {
        $g = $this->map[$u] ?? 0;
        $this->used[$g] ??= $text;
        return $g;
    }
    private function glyf(int $g): string {
        $l = $this->at['loca'][0];
        $long = $this->u16($this->at['head'][0] + 50) === 1;
        $a = $long ? $this->u32($l + 4 * $g) : 2 * $this->u16($l + 2 * $g);
        $z = $long ? $this->u32($l + 4 * $g + 4) : 2 * $this->u16($l + 2 * $g + 2);
        return substr($this->d, $this->at['glyf'][0] + $a, $z - $a);
    }
    /** The font with every drawing that was not used left empty. */
    private function small(): string {
        $want = array_keys($this->used);
        $draw = [];
        while ($want) {
            $g = array_pop($want);
            if (isset($draw[$g])) {
                continue;
            }
            $s = $draw[$g] = $this->glyf($g);
            if ($s === '' || ord($s[0]) < 128) {
                continue;
            }
            // Made of other drawings, such as e and an accent. They are needed too.
            $p = 10;
            do {
                [$flags, $part] = array_values(unpack('n2', $s, $p));
                $want[] = $part;
                $p += 4 + ($flags & 1 ? 4 : 2) + ($flags & 8 ? 2 : ($flags & 64 ? 4 : ($flags & 128 ? 8 : 0)));
            } while ($flags & 32);
        }
        $glyf = '';
        $loca = '';
        for ($g = 0; $g < $this->glyphs; $g++) {
            $loca .= pack('N', strlen($glyf));
            $s = $draw[$g] ?? '';
            $glyf .= $s . str_repeat("\0", -strlen($s) & 3);
        }
        $t = ['glyf' => $glyf, 'loca' => $loca . pack('N', strlen($glyf))];
        foreach (['head', 'hhea', 'hmtx', 'maxp'] as $k) {
            $t[$k] = substr($this->d, $this->at[$k][0], $this->at[$k][1]);
        }
        $t['head'] = substr_replace($t['head'], "\0\0\0\0", 8, 4); // the sum of the whole file, worked out below
        $t['head'] = substr_replace($t['head'], "\0\1", 50, 2);
        ksort($t);
        $n = count($t);
        $p2 = 1 << (int) log($n, 2);
        $head = "\0\1\0\0" . pack('n4', $n, 16 * $p2, (int) log($p2, 2), 16 * ($n - $p2));
        $body = '';
        foreach ($t as $k => $s) {
            $head .= $k . pack('N3', self::sum($s), 12 + 16 * $n + strlen($body), strlen($s));
            $body .= $s . str_repeat("\0", -strlen($s) & 3);
        }
        $out = $head . $body;
        $at = strpos($head, 'head');
        return substr_replace(
            $out,
            pack('N', (0xb1b0afba - self::sum($out)) & 0xffffffff),
            unpack('N', $head, $at + 8)[1] + 8,
            4,
        );
    }
    private static function sum(string $s): int {
        return array_sum(unpack('N*', $s . str_repeat("\0", -strlen($s) & 3))) & 0xffffffff;
    }
    /** Put the font in a PDF and return its number there. */
    public function write(Pdf $pdf): int {
        ksort($this->used);
        $w = '';
        $names = [];
        foreach ($this->used as $g => $text) {
            $w .= $g . '[' . round($this->glyphWidth($g)) . ']';
            if ($text !== '') {
                $names[] = sprintf('<%04X><%s>', $g, strtoupper(bin2hex(mb_convert_encoding($text, 'UTF-16BE', 'UTF-8'))));
            }
        }
        $map =
            "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n/CMapName /Adobe-Identity-UCS def\n/CMapType 2 def\n" .
            "1 begincodespacerange\n<0000><FFFF>\nendcodespacerange\n";
        foreach (array_chunk($names, 100) as $part) {
            $map .= count($part) . " beginbfchar\n" . implode("\n", $part) . "\nendbfchar\n";
        }
        $map .= "endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend";
        // A name of six letters in front says that the font is only part of one.
        $name = strtr(
            substr(md5(implode(',', array_keys($this->used)) . $this->name), 0, 6),
            '0123456789abcdef',
            'ABCDEFGHIJKLMNOP',
        );
        $name .= '+' . $this->name;
        $s = $this->small();
        $file = $pdf->stream($s, '/Length1 ' . strlen($s));
        $k = 1000 / $this->em;
        $box = implode(' ', array_map(fn($p) => round($this->s16($this->at['head'][0] + $p) * $k), [36, 38, 40, 42]));
        $about = $pdf->object(
            "<</Type/FontDescriptor/FontName/$name/Flags 4/FontBBox[$box]/ItalicAngle 0/Ascent " .
                round($this->ascent * $k) .
                '/Descent ' .
                round($this->descent * $k) .
                '/CapHeight 714/StemV ' .
                (str_ends_with($name, 'Bold') ? 140 : 80) .
                "/FontFile2 $file 0 R>>",
        );
        $inner = $pdf->object(
            "<</Type/Font/Subtype/CIDFontType2/BaseFont/$name/CIDSystemInfo<</Registry(Adobe)/Ordering(Identity)/Supplement 0>>" .
                "/FontDescriptor $about 0 R/DW 1000/W[$w]/CIDToGIDMap/Identity>>",
        );
        return $pdf->object(
            "<</Type/Font/Subtype/Type0/BaseFont/$name/Encoding/Identity-H/DescendantFonts[$inner 0 R]/ToUnicode " .
                $pdf->stream($map) .
                ' 0 R>>',
        );
    }
}

/** One PDF. Distances are in points, 72 to an inch, from the top and from the side reading starts on. */
final class Pdf {
    const FONTS = [['NotoSans-Regular', 'NotoSansArabic-Regular'], ['NotoSans-Bold', 'NotoSansArabic-Bold']];
    private array $objects = [];
    private array $pages = [];
    private array $fonts = [];
    private int $now = 0;

    public function __construct(
        public float $w,
        public float $h,
        public bool $rtl,
        private string $title,
        private string $lang,
    ) {}

    public function page(): void {
        $this->pages[] = '';
        $this->now = count($this->pages) - 1;
    }
    public function pages(): int {
        return count($this->pages);
    }
    /** Add something to every page once they are all there, such as its number. */
    public function onEach(callable $fn): void {
        foreach (array_keys($this->pages) as $k) {
            $this->now = $k;
            $fn($k + 1, count($this->pages));
        }
    }
    private function font(bool $bold, int $n): Font {
        $name = self::FONTS[(int) $bold][$n];
        return $this->fonts[$name] ??= new Font($name, __DIR__ . "/fonts/$name.ttf");
    }
    /** Which font has this letter, or null. */
    private function which(int $u, bool $bold): ?int {
        foreach (self::FONTS[(int) $bold] as $n => $_) {
            if ($this->font($bold, $n)->has($u)) {
                return $n;
            }
        }
        return null;
    }
    /** The characters in some text that none of the fonts can show. */
    public function missing(string $s): array {
        $out = [];
        foreach (Letters::shape($s) as [$u, $text]) {
            if ($u > 32 && $this->which($u, false) === null) {
                $out[$text] = true;
            }
        }
        return array_map('strval', array_keys($out));
    }
    public function width(string $s, float $size, bool $bold = false): float {
        $w = 0;
        foreach (Letters::shape($s) as [$u]) {
            $w += Letters::mark($u) ? 0 : $this->font($bold, $this->which($u, $bold) ?? 0)->width($u);
        }
        return ($w * $size) / 1000;
    }
    /** Cut text into lines that fit. */
    public function wrap(string $s, float $room, float $size, bool $bold = false): array {
        $out = [];
        foreach (explode("\n", $s) as $para) {
            $line = '';
            foreach (explode(' ', $para) as $word) {
                $try = $line === '' ? $word : "$line $word";
                if ($this->width($try, $size, $bold) <= $room) {
                    $line = $try;
                    continue;
                }
                if ($line !== '') {
                    $out[] = $line;
                }
                $line = $word;
                // One word that is wider than the line, such as a long part number.
                while ($this->width($line, $size, $bold) > $room && mb_strlen($line) > 1) {
                    $n = 1;
                    while ($this->width(mb_substr($line, 0, $n + 1), $size, $bold) <= $room) {
                        $n++;
                    }
                    $out[] = mb_substr($line, 0, $n);
                    $line = mb_substr($line, $n);
                }
            }
            $out[] = $line;
        }
        return $out;
    }
    /** Write one line of text with its foot at $y. $end puts its far end at $x instead of its near end. $rtl is which way
     *  the words run, for a line that is part of something longer. Otherwise its own first letter decides. */
    public function text(
        float $x,
        float $y,
        string $s,
        float $size,
        bool $bold = false,
        string $colour = '#1b232b',
        bool $end = false,
        ?bool $rtl = null,
    ): void {
        $w = $this->width($s, $size, $bold);
        // $x is measured from the side reading starts on. From here on, everything is from the left.
        $left = $this->rtl ? $this->w - $x - ($end ? 0 : $w) : $x - ($end ? $w : 0);
        $runs = [];
        $last = 0;
        foreach (Letters::order(Letters::shape($s), $rtl ?? Letters::rtl($s)) as [$u, $text]) {
            $n = $this->which($u, $bold) ?? 0;
            $k = count($runs) - 1;
            if ($k < 0 || $runs[$k][0] !== $n) {
                $runs[] = [$n, ''];
                $k++;
            }
            $f = $this->font($bold, $n);
            $hex = sprintf('<%04X>', $f->glyph($u, $text));
            if (Letters::mark($u)) {
                // Step back to the middle of the letter it sits on, and then forward again.
                $back = $last / 2 + $f->middle($u);
                $hex = $this->n($back) . $hex . $this->n($f->width($u) - $back);
            } else {
                $last = $f->width($u);
            }
            $runs[$k][1] .= $hex;
        }
        $out = 'BT ' . $this->colour($colour) . ' rg ' . $this->n($left) . ' ' . $this->n($this->h - $y) . ' Td';
        foreach ($runs as [$n, $hex]) {
            $out .= ' /F' . (2 * (int) $bold + $n) . ' ' . $this->n($size) . ' Tf [' . str_replace('><', '', $hex) . '] TJ';
        }
        $this->draw($out . ' ET');
    }
    public function box(float $x, float $y, float $w, float $h, string $colour): void {
        $left = $this->rtl ? $this->w - $x - $w : $x;
        $this->draw(
            $this->colour($colour) .
                ' rg ' .
                implode(' ', array_map(fn($v) => $this->n($v), [$left, $this->h - $y - $h, $w, $h])) .
                ' re f',
        );
    }
    private function draw(string $s): void {
        $this->pages[$this->now] .= $s . "\n";
    }
    /** Numbers in a PDF always use a full stop, whatever the server's language. */
    private function n(float $v): string {
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
    }
    private function colour(string $c): string {
        return implode(' ', array_map(fn($x) => $this->n(hexdec($x) / 255), str_split(substr($c, 1), 2)));
    }
    public function object(string $s): int {
        $this->objects[] = $s;
        return count($this->objects);
    }
    public function stream(string $s, string $more = ''): int {
        if (!function_exists('gzcompress')) {
            return $this->object("<<$more/Length " . strlen($s) . ">>\nstream\n$s\nendstream"); // larger, and it works the same
        }
        $z = (string) gzcompress($s, 9);
        return $this->object("<<$more/Filter/FlateDecode/Length " . strlen($z) . ">>\nstream\n$z\nendstream");
    }
    private static function words(string $s): string {
        return '<FEFF' . strtoupper(bin2hex(mb_convert_encoding($s, 'UTF-16BE', 'UTF-8'))) . '>';
    }
    public function output(): string {
        $tree = $this->object('');
        $fonts = '';
        foreach (self::FONTS as $b => $names) {
            foreach ($names as $n => $name) {
                if (isset($this->fonts[$name])) {
                    $fonts .= '/F' . (2 * $b + $n) . ' ' . $this->fonts[$name]->write($this) . ' 0 R';
                }
            }
        }
        $kids = [];
        foreach ($this->pages as $p) {
            $body = $this->stream($p);
            $kids[] =
                $this->object(
                    "<</Type/Page/Parent $tree 0 R/MediaBox[0 0 " .
                        $this->n($this->w) .
                        ' ' .
                        $this->n($this->h) .
                        "]/Resources<</Font<<$fonts>>>>/Contents $body 0 R>>",
                ) . ' 0 R';
        }
        $this->objects[$tree - 1] = '<</Type/Pages/Kids[' . implode(' ', $kids) . ']/Count ' . count($kids) . '>>';
        $info = $this->object('<</Title' . self::words($this->title) . '/Producer(Open Repair Tickets)>>');
        $root = $this->object(
            "<</Type/Catalog/Pages $tree 0 R/Lang({$this->lang})/ViewerPreferences<</DisplayDocTitle true" .
                ($this->rtl ? '/Direction/R2L' : '') .
                '>>>>',
        );
        $out = "%PDF-1.7\n%\xE2\xE3\xCF\xD3\n";
        $at = '';
        foreach ($this->objects as $i => $o) {
            $at .= sprintf("%010d 00000 n \n", strlen($out));
            $out .= $i + 1 . " 0 obj\n$o\nendobj\n";
        }
        $n = count($this->objects) + 1;
        $id = md5($out);
        return $out .
            "xref\n0 $n\n0000000000 65535 f \n$at" .
            "trailer\n<</Size $n/Root $root 0 R/Info $info 0 R/ID[<$id><$id>]>>\nstartxref\n" .
            strlen($out) .
            "\n%%EOF\n";
    }
}

/** Arabic letters joined up, and right-to-left text in the order it is seen. */
final class Letters {
    /** Each letter's four shapes: alone, at the end, at the start, in the middle. A letter with two never joins the next. */
    // prettier-ignore
    const SHAPES = [
        0x0621 => [0xfe80], 0x0622 => [0xfe81, 0xfe82], 0x0623 => [0xfe83, 0xfe84], 0x0624 => [0xfe85, 0xfe86],
        0x0625 => [0xfe87, 0xfe88], 0x0626 => [0xfe89, 0xfe8a, 0xfe8b, 0xfe8c], 0x0627 => [0xfe8d, 0xfe8e],
        0x0628 => [0xfe8f, 0xfe90, 0xfe91, 0xfe92], 0x0629 => [0xfe93, 0xfe94], 0x062a => [0xfe95, 0xfe96, 0xfe97, 0xfe98],
        0x062b => [0xfe99, 0xfe9a, 0xfe9b, 0xfe9c], 0x062c => [0xfe9d, 0xfe9e, 0xfe9f, 0xfea0],
        0x062d => [0xfea1, 0xfea2, 0xfea3, 0xfea4], 0x062e => [0xfea5, 0xfea6, 0xfea7, 0xfea8], 0x062f => [0xfea9, 0xfeaa],
        0x0630 => [0xfeab, 0xfeac], 0x0631 => [0xfead, 0xfeae], 0x0632 => [0xfeaf, 0xfeb0],
        0x0633 => [0xfeb1, 0xfeb2, 0xfeb3, 0xfeb4], 0x0634 => [0xfeb5, 0xfeb6, 0xfeb7, 0xfeb8],
        0x0635 => [0xfeb9, 0xfeba, 0xfebb, 0xfebc], 0x0636 => [0xfebd, 0xfebe, 0xfebf, 0xfec0],
        0x0637 => [0xfec1, 0xfec2, 0xfec3, 0xfec4], 0x0638 => [0xfec5, 0xfec6, 0xfec7, 0xfec8],
        0x0639 => [0xfec9, 0xfeca, 0xfecb, 0xfecc], 0x063a => [0xfecd, 0xfece, 0xfecf, 0xfed0],
        0x0640 => [0x0640, 0x0640, 0x0640, 0x0640], 0x0641 => [0xfed1, 0xfed2, 0xfed3, 0xfed4],
        0x0642 => [0xfed5, 0xfed6, 0xfed7, 0xfed8], 0x0643 => [0xfed9, 0xfeda, 0xfedb, 0xfedc],
        0x0644 => [0xfedd, 0xfede, 0xfedf, 0xfee0], 0x0645 => [0xfee1, 0xfee2, 0xfee3, 0xfee4],
        0x0646 => [0xfee5, 0xfee6, 0xfee7, 0xfee8], 0x0647 => [0xfee9, 0xfeea, 0xfeeb, 0xfeec], 0x0648 => [0xfeed, 0xfeee],
        0x0649 => [0xfeef, 0xfef0, 0xfbe8, 0xfbe9], 0x064a => [0xfef1, 0xfef2, 0xfef3, 0xfef4], 0x0671 => [0xfb50, 0xfb51],
        0x0679 => [0xfb66, 0xfb67, 0xfb68, 0xfb69], 0x067e => [0xfb56, 0xfb57, 0xfb58, 0xfb59],
        0x0686 => [0xfb7a, 0xfb7b, 0xfb7c, 0xfb7d], 0x0688 => [0xfb88, 0xfb89], 0x0691 => [0xfb8c, 0xfb8d],
        0x0698 => [0xfb8a, 0xfb8b], 0x06a4 => [0xfb6a, 0xfb6b, 0xfb6c, 0xfb6d], 0x06a9 => [0xfb8e, 0xfb8f, 0xfb90, 0xfb91],
        0x06af => [0xfb92, 0xfb93, 0xfb94, 0xfb95], 0x06ba => [0xfb9e, 0xfb9f], 0x06be => [0xfbaa, 0xfbab, 0xfbac, 0xfbad],
        0x06c1 => [0xfba6, 0xfba7, 0xfba8, 0xfba9], 0x06cc => [0xfbfc, 0xfbfd, 0xfbfe, 0xfbff], 0x06d2 => [0xfbae, 0xfbaf],
    ];
    /** Lam followed by an alef is written as one letter: alone, and after a letter that joins it. */
    const LAM_ALEF = [
        0x0622 => [0xfef5, 0xfef6],
        0x0623 => [0xfef7, 0xfef8],
        0x0625 => [0xfef9, 0xfefa],
        0x0627 => [0xfefb, 0xfefc],
    ];
    const MIRROR = [
        '(' => ')',
        ')' => '(',
        '[' => ']',
        ']' => '[',
        '{' => '}',
        '}' => '{',
        '<' => '>',
        '>' => '<',
        '«' => '»',
        '»' => '«',
    ];

    public static function mark(int $u): bool {
        return ($u >= 0x064b && $u <= 0x065f) ||
            $u === 0x0670 ||
            ($u >= 0x0610 && $u <= 0x061a) ||
            ($u >= 0x0300 && $u <= 0x036f);
    }
    /** Text as a list of [the shape to draw, the letters it stands for], still in the order it is read. */
    public static function shape(string $s): array {
        // Invisible signs that steer the direction of text have no shape. The order below is worked out without them.
        $s = (string) preg_replace(
            '/[\x{200B}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2060}\x{2066}-\x{2069}\x{FEFF}\x{FE0E}\x{FE0F}]/u',
            '',
            $s,
        );
        $c = array_map(fn($x) => [mb_ord($x, 'UTF-8'), $x], mb_str_split($s, 1, 'UTF-8'));
        if (!preg_match('/[\x{0600}-\x{06FF}]/u', $s)) {
            return $c;
        }
        $near = function (int $i, int $by) use ($c): int {
            for ($i += $by; isset($c[$i]) && self::mark($c[$i][0]); $i += $by);
            return $i;
        };
        $joinsNext = fn(int $u) => count(self::SHAPES[$u] ?? []) === 4 || $u === 0x200d;
        $joinsLast = fn(int $u) => count(self::SHAPES[$u] ?? []) > 1 || $u === 0x200d;
        $out = [];
        $skip = -1;
        foreach ($c as $i => [$u, $x]) {
            if ($i === $skip || $u === 0x200c || $u === 0x200d) {
                continue;
            }
            $to = self::SHAPES[$u] ?? null;
            if (!$to) {
                $out[] = [$u, $x];
                continue;
            }
            $before = $joinsNext($c[$near($i, -1)][0] ?? 0) && count($to) > 1;
            $n = $near($i, 1);
            $next = $c[$n][0] ?? 0;
            if ($u === 0x0644 && isset(self::LAM_ALEF[$next])) {
                $skip = $n;
                $out[] = [self::LAM_ALEF[$next][(int) $before], $x . $c[$n][1]];
                continue;
            }
            $after = count($to) === 4 && $joinsLast($next);
            $out[] = [$to[($after ? 2 : 0) + (int) $before], $x];
        }
        return $out;
    }

    /** Does some text run from right to left? Its first letter decides, and numbers alone do not. */
    public static function rtl(string $s): bool {
        return preg_match('/\p{L}/u', $s, $m) === 1 && in_array(self::kind(mb_ord($m[0], 'UTF-8'), $m[0]), ['R', 'AL'], true);
    }
    /** What kind of character this is, by the names in the Unicode rules for two-way text. */
    private static function kind(int $u, string $x): string {
        return match (true) {
            $u >= 0x30 && $u <= 0x39, $u >= 0x06f0 && $u <= 0x06f9 => 'EN',
            $u >= 0x0660 && $u <= 0x0669, $u === 0x066b, $u === 0x066c => 'AN',
            $x === '+', $x === '-', $u === 0x2212 => 'ES',
            str_contains('#$%£€¢¤¥°±', $x), $u >= 0x20a0 && $u <= 0x20cf, $u === 0x066a, $u >= 0x2030 && $u <= 0x2034 => 'ET',
            str_contains(',./:', $x), $u === 0xa0, $u === 0x060c, $u === 0x2044 => 'CS',
            self::mark($u) => 'NSM',
            $u >= 0x0600 && $u <= 0x07bf,
            $u >= 0x08a0 && $u <= 0x08ff,
            $u >= 0xfb50 && $u <= 0xfdff,
            $u >= 0xfe70 && $u <= 0xfefe
                => 'AL',
            $u >= 0x0590 && $u <= 0x05ff, $u >= 0xfb1d && $u <= 0xfb4f => 'R',
            preg_match('/^\s/u', $x) === 1 => 'WS',
            preg_match('/^\p{L}/u', $x) === 1 => 'L',
            default => 'ON',
        };
    }
    /** Put shaped letters in the order they are seen, left to right: https://www.unicode.org/reports/tr9/ without its
     *  special signs and its rule for pairs of brackets. */
    public static function order(array $c, bool $rtl): array {
        $n = count($c);
        $t = [];
        $any = $rtl;
        foreach ($c as [$u, $x]) {
            $t[] = $k = self::kind($u, mb_substr($x, 0, 1, 'UTF-8'));
            $any = $any || in_array($k, ['R', 'AL', 'AN'], true);
        }
        if (!$any || !$n) {
            return $c;
        }
        $base = (int) $rtl;
        $side = $rtl ? 'R' : 'L';
        $strong = $side;
        $raw = $t;
        for ($i = 0; $i < $n; $i++) {
            if ($t[$i] === 'NSM') {
                $t[$i] = $i ? $t[$i - 1] : $side; // W1
            }
        }
        for ($i = 0; $i < $n; $i++) {
            if (in_array($t[$i], ['L', 'R', 'AL'], true)) {
                $strong = $t[$i];
            } elseif ($t[$i] === 'EN' && $strong === 'AL') {
                $t[$i] = 'AN'; // W2
            }
        }
        $t = array_map(fn($k) => $k === 'AL' ? 'R' : $k, $t); // W3
        for ($i = 1; $i < $n - 1; $i++) {
            $a = $t[$i - 1];
            if ($a === $t[$i + 1] && (($t[$i] === 'ES' && $a === 'EN') || ($t[$i] === 'CS' && ($a === 'EN' || $a === 'AN')))) {
                $t[$i] = $a; // W4
            }
        }
        for ($i = 0; $i < $n; $i++) {
            if ($t[$i] !== 'ET') {
                continue;
            }
            for ($z = $i; $z < $n && $t[$z] === 'ET'; $z++);
            if (($i && $t[$i - 1] === 'EN') || ($z < $n && $t[$z] === 'EN')) {
                array_splice($t, $i, $z - $i, array_fill(0, $z - $i, 'EN')); // W5
            }
            $i = $z - 1;
        }
        $strong = $side;
        for ($i = 0; $i < $n; $i++) {
            if (in_array($t[$i], ['ES', 'ET', 'CS', 'WS'], true)) {
                $t[$i] = 'ON'; // W6
            } elseif ($t[$i] === 'L' || $t[$i] === 'R') {
                $strong = $t[$i];
            } elseif ($t[$i] === 'EN' && $strong === 'L') {
                $t[$i] = 'L'; // W7
            }
        }
        $way = fn(string $k) => $k === 'L' ? 'L' : 'R'; // numbers count as right to left here
        for ($i = 0; $i < $n; $i++) {
            if ($t[$i] !== 'ON') {
                continue;
            }
            for ($z = $i; $z < $n && $t[$z] === 'ON'; $z++);
            $a = $i ? $way($t[$i - 1]) : $side;
            $b = $z < $n ? $way($t[$z]) : $side;
            array_splice($t, $i, $z - $i, array_fill(0, $z - $i, $a === $b ? $a : $side)); // N1, N2
            $i = $z - 1;
        }
        $level = array_map(fn($k) => $base ? ($k === 'R' ? 1 : 2) : ['L' => 0, 'R' => 1][$k] ?? 2, $t); // I1, I2
        for ($i = $n - 1; $i >= 0 && $raw[$i] === 'WS'; $i--) {
            $level[$i] = $base; // L1
        }
        foreach ($c as $i => [$u, $x]) {
            if ($level[$i] & 1 && isset(self::MIRROR[$x])) {
                $c[$i] = [mb_ord(self::MIRROR[$x], 'UTF-8'), $x]; // L4
            }
        }
        $seen = range(0, $n - 1);
        for ($l = max($level); $l >= 1; $l--) {
            for ($i = 0; $i < $n; $i++) {
                if ($level[$seen[$i]] < $l) {
                    continue;
                }
                for ($z = $i; $z < $n && $level[$seen[$z]] >= $l; $z++);
                array_splice($seen, $i, $z - $i, array_reverse(array_slice($seen, $i, $z - $i))); // L2
                $i = $z;
            }
        }
        // L3: a vowel sign belongs after the letter it sits on, which text() then centres it over.
        $out = [];
        $marks = [];
        foreach ($seen as $i) {
            if ($level[$i] & 1 && self::mark($c[$i][0])) {
                array_unshift($marks, $c[$i]);
                continue;
            }
            array_push($out, $c[$i], ...$marks);
            $marks = [];
        }
        return [...$out, ...$marks];
    }
}
