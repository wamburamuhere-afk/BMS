<?php
/**
 * core/digital_stamp_engine.php — stamping a document (digital_stamp_plan.md §8, §9.1).
 *
 * PHP decides everything: rights (fresh), the stamps this user may use, sizes,
 * pages, positions (core/digital_stamp_geom.php — the same rules the screen
 * uses), dates and signatures. scripts/stamp_pdf.cjs (Node + the bundled
 * pdf-lib) only reads the document, reports its pages, draws the plan and
 * saves. Then both files are kept with their SHA-256 fingerprints and the
 * record is written in one transaction; on any failure every written file is
 * removed again.
 *
 * Entry point: dstStampDocument($pdo, $_FILES['file'], $marksJson).
 * A refusal the user should read is thrown as DstRefusal (message + HTTP code).
 */

require_once __DIR__ . '/digital_stamp.php';
require_once __DIR__ . '/digital_stamp_geom.php';

if (!class_exists('DstRefusal')) {
    class DstRefusal extends RuntimeException
    {
        public int $http;
        public function __construct(string $message, int $http = 422)
        {
            parent::__construct($message);
            $this->http = $http;
        }
    }
}

if (!defined('DST_MAX_BYTES')) {
    define('DST_MAX_BYTES', 25 * 1024 * 1024);
    define('DST_MAX_PAGES', 300);
    define('DST_MAX_MARKS', 10);          // stamps placed on one document
    define('DST_MAX_DRAWS', 3000);        // stamps × pages
    define('DST_MAX_IMAGE_PX', 40000000); // a JPG/PNG to stamp: 40 megapixels
    define('DST_ENGINE_SECONDS', 180);
}

if (!function_exists('dstNodeBinary')) {
    /**
     * The Node program, or null when the server has none. BMS_NODE_BIN (env or
     * constant) wins — the value "none" switches stamping off; then the usual
     * places; then the PATH.
     */
    function dstNodeBinary(): ?string
    {
        static $found = false;
        if ($found !== false) return $found;
        $cands = [];
        if (defined('BMS_NODE_BIN')) $cands[] = (string)BMS_NODE_BIN;
        if (($e = getenv('BMS_NODE_BIN')) !== false && $e !== '') $cands[] = $e;
        if (($cands[0] ?? '') === 'none') return $found = null;
        if (DIRECTORY_SEPARATOR === '\\') {
            $cands[] = 'C:\\Program Files\\nodejs\\node.exe';
            foreach (explode(';', (string)getenv('PATH')) as $d) if ($d !== '') $cands[] = rtrim($d, '\\/') . '\\node.exe';
        } else {
            array_push($cands, '/usr/bin/node', '/usr/local/bin/node', '/opt/homebrew/bin/node');
            foreach (explode(':', (string)getenv('PATH')) as $d) if ($d !== '') $cands[] = rtrim($d, '/') . '/node';
        }
        foreach ($cands as $c) {
            if ($c !== '' && @is_file($c) && (DIRECTORY_SEPARATOR === '\\' || @is_executable($c))) return $found = $c;
        }
        return $found = null;
    }
}

if (!function_exists('dstOwnSignatureFile')) {
    /** A saved signature of this user → its file, or null. Signatures live under uploads/signatures/<user>/. */
    function dstOwnSignatureFile(PDO $pdo, int $id, int $me): ?string
    {
        if ($id <= 0 || $me <= 0) return null;
        $q = $pdo->prepare("SELECT file_path FROM user_signatures WHERE id = ? AND user_id = ? AND status = 'active'");
        $q->execute([$id, $me]);
        $rel = ltrim(str_replace('\\', '/', (string)$q->fetchColumn()), '/');
        if ($rel === '' || strpos($rel, '..') !== false || strpos($rel, 'uploads/signatures/' . $me . '/') !== 0) return null;
        $abs = (defined('ROOT_DIR') ? ROOT_DIR : dirname(__DIR__)) . '/' . $rel;
        return is_file($abs) ? $abs : null;
    }
}

if (!function_exists('dstSniffKind')) {
    /** What the bytes really are: pdf, jpg, png or null. */
    function dstSniffKind(string $file): ?string
    {
        $h = (string)@file_get_contents($file, false, null, 0, 1024);
        if (strncmp($h, "\xFF\xD8\xFF", 3) === 0) return 'jpg';
        if (strncmp($h, "\x89PNG\r\n\x1A\n", 8) === 0) return 'png';
        // A PDF may carry a little junk before its header (readers allow it within 1 KB).
        return strpos($h, '%PDF-') !== false ? 'pdf' : null;
    }
}

if (!function_exists('dstJpegOrientation')) {
    /** EXIF orientation (1-8) of a JPEG, read straight from the file (no exif extension needed). */
    function dstJpegOrientation(string $file): int
    {
        $f = @fopen($file, 'rb');
        if (!$f) return 1;
        try {
            if (fread($f, 2) !== "\xFF\xD8") return 1;
            while (!feof($f)) {
                $m = fread($f, 4);
                if (strlen($m) < 4 || $m[0] !== "\xFF") return 1;
                $marker = ord($m[1]); $len = unpack('n', substr($m, 2))[1];
                if ($marker === 0xDA || $len < 2) return 1;              // image data: no EXIF before it
                if ($marker !== 0xE1) { fseek($f, $len - 2, SEEK_CUR); continue; }
                $d = fread($f, $len - 2);
                if (strncmp($d, "Exif\0\0", 6) !== 0) continue;
                $t = substr($d, 6); $le = substr($t, 0, 2) === 'II';
                $u16 = fn($o) => strlen($t) >= $o + 2 ? unpack($le ? 'v' : 'n', substr($t, $o, 2))[1] : 0;
                $u32 = fn($o) => strlen($t) >= $o + 4 ? unpack($le ? 'V' : 'N', substr($t, $o, 4))[1] : 0;
                $ifd = $u32(4); $n = $u16($ifd);
                for ($i = 0; $i < $n && $i < 200; $i++) {
                    $e = $ifd + 2 + $i * 12;
                    if ($u16($e) === 0x0112) { $o = $u16($e + 8); return ($o >= 1 && $o <= 8) ? $o : 1; }
                }
                return 1;
            }
            return 1;
        } finally {
            fclose($f);
        }
    }
}

if (!function_exists('dstUprightJpeg')) {
    /**
     * Phones save photos sideways with an "orientation" note; the browser shows
     * them upright, so the stamped page must too. Writes an upright copy and
     * returns [file, width, height] (the input when nothing needs turning).
     */
    function dstUprightJpeg(string $file, string $dest, int $w, int $h): array
    {
        $o = dstJpegOrientation($file);
        if ($o === 1) return [$file, $w, $h];
        $im = @imagecreatefromjpeg($file);
        if (!$im) throw new DstRefusal(t('This file could not be opened. It may be damaged.'));
        if (in_array($o, [2, 4, 5, 7], true)) imageflip($im, in_array($o, [2, 5, 7], true) ? IMG_FLIP_HORIZONTAL : IMG_FLIP_VERTICAL);
        // GD turns counter-clockwise: 6 = a quarter turn clockwise, 8 = anticlockwise; 5/7 = mirrored versions.
        $turn = [3 => 180, 5 => 90, 6 => 270, 7 => 270, 8 => 90][$o] ?? 0;
        if ($turn) { $r = imagerotate($im, $turn, 0); unset($im); $im = $r; }
        imagejpeg($im, $dest, 92);
        $out = [$dest, imagesx($im), imagesy($im)];
        unset($im);
        return $out;
    }
}

if (!function_exists('dstInkVariant')) {
    /**
     * A copy of the stamp with slightly uneven ink, like a rubber stamp pressed
     * by hand: soft patches (85-100 %), one side a touch lighter, fine grain.
     * Made once per stamp per document, so no two stamped documents are
     * pixel-identical; the shape and colour never change.
     */
    function dstInkVariant(string $src, string $dest): void
    {
        $im = @imagecreatefrompng($src);
        if (!$im) throw new RuntimeException('stamp image unreadable');
        imagealphablending($im, false);
        imagesavealpha($im, true);
        $W = imagesx($im); $H = imagesy($im);
        $gx = 12; $gy = max(3, (int)round($gx * $H / max(1, $W)));
        $grid = [];
        for ($j = 0; $j <= $gy; $j++) for ($i = 0; $i <= $gx; $i++) $grid[$j][$i] = 0.95 + 0.05 * mt_rand() / mt_getrandmax();
        $ang = mt_rand(0, 359) * M_PI / 180; $ca = cos($ang); $sa = sin($ang);
        $maxR = mt_getrandmax();
        for ($y = 0; $y < $H; $y++) {
            $fy = $y / max(1, $H - 1) * $gy; $j = min($gy - 1, (int)$fy); $ty = $fy - $j;
            for ($x = 0; $x < $W; $x++) {
                $c = imagecolorat($im, $x, $y);
                $a = ($c >> 24) & 0x7F;
                if ($a >= 127) continue;
                $fx = $x / max(1, $W - 1) * $gx; $i = min($gx - 1, (int)$fx); $tx = $fx - $i;
                $patch = ($grid[$j][$i] * (1 - $tx) + $grid[$j][$i + 1] * $tx) * (1 - $ty)
                       + ($grid[$j + 1][$i] * (1 - $tx) + $grid[$j + 1][$i + 1] * $tx) * $ty;
                $side = 1 - 0.03 * ((($x / $W - 0.5) * $ca + ($y / $H - 0.5) * $sa) + 0.5);
                $f = $patch * $side * (0.98 + 0.02 * mt_rand() / $maxR);
                $na = 127 - (int)round((127 - $a) * $f);
                imagesetpixel($im, $x, $y, ($c & 0xFFFFFF) | (max(0, min(127, $na)) << 24));
            }
        }
        $ok = imagepng($im, $dest, 6);
        unset($im);
        if (!$ok) throw new RuntimeException('could not write stamp copy');
    }
}

if (!function_exists('dstPngCopy')) {
    /** pdf-lib reads PNG and JPG only: other pictures (a WebP/GIF signature) become PNG. */
    function dstPngCopy(string $file, string $dest): string
    {
        $mime = (string)(@getimagesize($file)['mime'] ?? '');
        if ($mime === 'image/png' || $mime === 'image/jpeg') return $file;
        $im = $mime === 'image/webp' && function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($file)
            : ($mime === 'image/gif' ? @imagecreatefromgif($file) : false);
        if (!$im) throw new DstRefusal(t('Your signature picture could not be read. Save it again in E-Signature.'));
        imagesavealpha($im, true);
        imagepng($im, $dest);
        unset($im);
        return $dest;
    }
}

if (!function_exists('dstValidateMarks')) {
    /**
     * Check the placements sent by the screen. Everything that does not need the
     * document's pages is decided here. Returns clean marks.
     * Tampering (another stamp, a resize without the right, odd values) is refused.
     */
    function dstValidateMarks(PDO $pdo, $raw, int $me): array
    {
        $list = is_string($raw) ? json_decode($raw, true) : $raw;
        if (!is_array($list) || !$list || !array_is_list($list)) throw new DstRefusal(t('Add at least one stamp.'));
        if (count($list) > DST_MAX_MARKS) throw new DstRefusal(sprintf(t('At most %d stamps can be placed on one document.'), DST_MAX_MARKS));
        $canResize = dstCanResize();
        $stamps = [];
        $out = [];
        foreach ($list as $i => $m) {
            $n = $i + 1;
            if (!is_array($m)) throw new DstRefusal(sprintf(t('Stamp %d is not valid.'), $n));
            $sid = (int)($m['stamp_id'] ?? 0);
            if (!isset($stamps[$sid])) $stamps[$sid] = $sid > 0 ? dstGetStamp($pdo, $sid) : null;
            $s = $stamps[$sid];
            if (!$s) throw new DstRefusal(t('This stamp was not found.'), 404);
            if ($s['status'] !== 'active') throw new DstRefusal(sprintf(t('The stamp "%s" is no longer in use.'), $s['name']), 409);
            if (!dstUserMayUse($pdo, $s)) throw new DstRefusal(sprintf(t('You may not use the stamp "%s".'), $s['name']), 403);
            $abs = dstAbsPath((string)$s['image_path']);
            if ($abs === null) throw new DstRefusal(sprintf(t('The picture of the stamp "%s" is missing. Ask an administrator to add it again.'), $s['name']), 409);

            $mode = (string)($m['pages_mode'] ?? '');
            if (!in_array($mode, ['this', 'all', 'first', 'last', 'custom'], true)) throw new DstRefusal(sprintf(t('Check the pages of stamp %d.'), $n));
            $custom = $mode === 'custom' ? trim((string)($m['pages_custom'] ?? '')) : '';
            if (mb_strlen($custom) > 200) throw new DstRefusal(sprintf(t('Check the pages of stamp %d.'), $n));
            $cur = filter_var($m['page_current'] ?? null, FILTER_VALIDATE_INT);
            if ($cur === false || $cur < 1) throw new DstRefusal(sprintf(t('Check the pages of stamp %d.'), $n));

            $anchor = (string)($m['anchor'] ?? '');
            $num = static fn($v) => (is_int($v) || is_float($v) || (is_string($v) && is_numeric($v))) ? (float)$v : null;
            $dx = $num($m['dx_mm'] ?? null); $dy = $num($m['dy_mm'] ?? null);
            if (!in_array($anchor, ['tl', 'tr', 'bl', 'br'], true) || $dx === null || $dy === null
                || !is_finite($dx) || !is_finite($dy) || $dx < 0 || $dy < 0 || $dx > 5000 || $dy > 5000) {
                throw new DstRefusal(sprintf(t('The position of stamp %d is not valid.'), $n));
            }

            $defW = (float)$s['width_mm'];
            $w = $num($m['width_mm'] ?? null);
            if ($w === null || !is_finite($w)) throw new DstRefusal(sprintf(t('The size of stamp %d is not valid.'), $n));
            if (abs($w - $defW) > 0.01) {
                if (!$canResize) throw new DstRefusal(t('Only stamp managers can change a stamp\'s size. Use its real size.'), 403);
                if ($w < 10 || $w > 200) throw new DstRefusal(t('A stamp must be between 10 and 200 mm wide.'));
                $sharp = dstMaxSharpWidthMm((int)$s['image_w_px']);
                if ($w > $sharp) throw new DstRefusal(sprintf(t('Stamp %d is only sharp up to %s mm wide. Make it smaller.'), $n, rtrim(rtrim(number_format($sharp, 1, '.', ''), '0'), '.')));
            } else {
                $w = $defW;
            }
            $h = $w * (float)$s['height_mm'] / max(0.01, $defW);

            $rot = $num($m['rotation_deg'] ?? 0);
            if ($rot === null || !is_finite($rot) || $rot < -10 || $rot > 10) throw new DstRefusal(sprintf(t('The tilt of stamp %d must be between -10° and 10°.'), $n));
            $ink = (string)($m['ink'] ?? 'normal');
            if (!in_array($ink, ['light', 'normal', 'firm'], true)) throw new DstRefusal(sprintf(t('Stamp %d is not valid.'), $n));

            $date = null;
            if (($m['date'] ?? null) !== null && $m['date'] !== '') {
                if ($s['date_box_w'] === null || (float)$s['date_box_w'] <= 0) throw new DstRefusal(sprintf(t('The stamp "%s" has no place for a date.'), $s['name']));
                if (!is_string($m['date']) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $m['date'], $dm)
                    || !checkdate((int)$dm[2], (int)$dm[3], (int)$dm[1]) || (int)$dm[1] < 1900 || (int)$dm[1] > 2100) {
                    throw new DstRefusal(sprintf(t('Choose the date for stamp %d.'), $n));
                }
                $date = dstgFormatDate((string)$s['date_format'], (int)$dm[1], (int)$dm[2], (int)$dm[3]);
            }

            $sigId = null; $sigFile = null;
            if (($m['signature_id'] ?? null) !== null && $m['signature_id'] !== '' && $m['signature_id'] !== 0) {
                $sigId = (int)$m['signature_id'];
                $sigFile = dstOwnSignatureFile($pdo, $sigId, $me);
                if ($sigFile === null) throw new DstRefusal(t('This signature was not found. Choose one of your saved signatures.'), 404);
            }

            $out[] = [
                'n' => $n, 'stamp' => $s, 'image' => $abs, 'mode' => $mode, 'custom' => $custom, 'current' => (int)$cur,
                'anchor' => $anchor, 'dx' => $dx, 'dy' => $dy, 'w' => $w, 'h' => $h, 'rot' => (float)$rot,
                'opacity' => dstgInkOpacity($ink, $s['default_opacity']), 'date' => $date,
                'sig_id' => $sigId, 'sig_file' => $sigFile,
            ];
        }
        return $out;
    }
}

if (!function_exists('dstPlan')) {
    /**
     * Where every stamp goes, page by page, using the document's real pages
     * (as seen). Returns ['draws' => for Node, 'rows' => for the database,
     * 'assets' => key => file still to prepare].
     */
    function dstPlan(array $marks, array $pages): array
    {
        $count = count($pages);
        if ($count < 1) throw new DstRefusal(t('This file could not be opened. It may be damaged.'));
        if ($count > DST_MAX_PAGES) throw new DstRefusal(t('The document has more than 300 pages. Split it, then stamp each part.'));
        $draws = []; $rows = []; $assets = [];
        foreach ($marks as $m) {
            $p = dstgParsePages($m['mode'], $m['custom'], $m['current'], $count);
            if ($p['error'] !== null || !$p['pages']) {
                throw new DstRefusal($p['error'] === 'range'
                    ? sprintf(t('Stamp %1$d is set for a page this document does not have (it has %2$d pages).'), $m['n'], $count)
                    : sprintf(t('Check the pages of stamp %d.'), $m['n']));
            }
            $key = 'stamp' . (int)$m['stamp']['stamp_id'];
            $assets[$key] = ['stamp', $m['image']];
            $sigKey = null; $sigRatio = 1.0;
            if ($m['sig_file']) {
                $sigKey = 'sig' . (int)$m['sig_id'];
                $assets[$sigKey] = ['sig', $m['sig_file']];
                $sz = @getimagesize($m['sig_file']);
                $sigRatio = ($sz && $sz[0] > 0) ? $sz[1] / $sz[0] : 0.35;
            }
            $s = $m['stamp'];
            foreach ($p['pages'] as $pg) {
                [$pw, $ph] = $pages[$pg - 1];
                $r = dstgResolve(['anchor' => $m['anchor'], 'dx' => $m['dx'], 'dy' => $m['dy'], 'w' => $m['w'], 'h' => $m['h'], 'rot' => $m['rot']], (float)$pw, (float)$ph);
                $d = [
                    'p' => $pg - 1, 'cx' => $r['cx'], 'cy' => $r['cy'], 'w' => $r['w'], 'h' => $r['h'],
                    'rot' => $m['rot'], 'opacity' => $m['opacity'], 'img' => $key, 'date' => null, 'sig' => null,
                ];
                if ($m['date'] !== null) {
                    $bx = (float)$s['date_box_x']; $by = (float)$s['date_box_y']; $bw = (float)$s['date_box_w']; $bh = (float)$s['date_box_h'];
                    $d['date'] = [
                        'text' => $m['date'], 'color' => (string)$s['ink_color'],
                        'dx' => round(($bx + $bw / 2 - 0.5) * $r['w'], 4), 'dy' => round(($by + $bh / 2 - 0.5) * $r['h'], 4),
                        'bw' => round($bw * $r['w'], 4), 'bh' => round($bh * $r['h'], 4),
                    ];
                }
                if ($sigKey) {
                    $sw = $r['w'] * 0.6;
                    $d['sig'] = ['img' => $sigKey, 'w' => round($sw, 4), 'h' => round($sw * $sigRatio, 4)];
                }
                $draws[] = $d;
                $rows[] = [
                    'stamp_id' => (int)$s['stamp_id'], 'page_no' => $pg, 'x_mm' => $r['cx'], 'y_mm' => $r['cy'],
                    'width_mm' => $r['w'], 'height_mm' => $r['h'], 'rotation_deg' => $m['rot'], 'opacity' => $m['opacity'],
                    'date_text' => $m['date'], 'signature_id' => $m['sig_id'],
                ];
                if (count($draws) > DST_MAX_DRAWS) throw new DstRefusal(t('Too many stamps for one document. Stamp fewer pages at a time.'));
            }
        }
        return ['draws' => $draws, 'rows' => $rows, 'assets' => $assets];
    }
}

if (!function_exists('dstRunEngine')) {
    /**
     * Run scripts/stamp_pdf.cjs in $work. $planner(array $pages) returns the plan
     * (or throws). Returns Node's result. The process is stopped after DST_ENGINE_SECONDS.
     */
    function dstRunEngine(string $work, array $job, callable $planner): array
    {
        $node = dstNodeBinary();
        if ($node === null) {
            error_log('[digital_stamp] Node.js not found: stamping needs it on this server.');
            throw new DstRefusal(isAdmin()
                ? t('Stamping needs Node.js on the server, and it is not installed. Ask whoever runs your server to install it (server setup needed).')
                : t('Stamping is not available right now. Please tell your administrator.'), 503);
        }
        if (!function_exists('proc_open')) throw new DstRefusal(t('Stamping is not available right now. Please tell your administrator.'), 503);

        file_put_contents($work . 'job.json', json_encode($job, JSON_UNESCAPED_SLASHES));
        $script = (defined('ROOT_DIR') ? ROOT_DIR : dirname(__DIR__)) . '/scripts/stamp_pdf.cjs';
        $proc = proc_open([$node, $script, $work], [
            0 => ['file', DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null', 'r'],
            1 => ['file', $work . 'stdout.txt', 'w'],
            2 => ['file', $work . 'stderr.txt', 'w'],
        ], $pipes, $work, null, ['bypass_shell' => true]);
        if (!is_resource($proc)) throw new RuntimeException('could not start the stamping engine');

        $deadline = microtime(true) + DST_ENGINE_SECONDS;
        $planned = false;
        $result = null;
        try {
            while (true) {
                clearstatcache();
                if (is_file($work . 'result.json')) {
                    $result = json_decode((string)file_get_contents($work . 'result.json'), true);
                    break;
                }
                if (!$planned && is_file($work . 'info.json')) {
                    $info = json_decode((string)file_get_contents($work . 'info.json'), true);
                    try {
                        $plan = $planner(is_array($info['pages'] ?? null) ? $info['pages'] : []);
                    } catch (Throwable $e) {
                        @file_put_contents($work . 'plan.json', '{"cancel":true}');
                        throw $e;
                    }
                    file_put_contents($work . 'plan.json.part', json_encode($plan, JSON_UNESCAPED_SLASHES));
                    rename($work . 'plan.json.part', $work . 'plan.json');
                    $planned = true;
                    continue;
                }
                $st = proc_get_status($proc);
                if (!$st['running']) {
                    clearstatcache();
                    if (is_file($work . 'result.json')) continue;      // written just before it ended
                    error_log('[digital_stamp] engine stopped: ' . substr((string)@file_get_contents($work . 'stderr.txt'), 0, 500));
                    throw new RuntimeException('the stamping engine stopped unexpectedly');
                }
                if (microtime(true) > $deadline) {
                    throw new DstRefusal(t('Stamping took too long. Try a smaller document, or fewer pages at a time.'), 504);
                }
                usleep(30000);
            }
        } finally {
            $st = proc_get_status($proc);
            if ($st['running']) proc_terminate($proc);
            proc_close($proc);
        }
        if (!is_array($result)) throw new RuntimeException('the stamping engine gave no answer');
        if (empty($result['ok'])) {
            $err = (string)($result['error'] ?? '');
            if ($err === 'encrypted') throw new DstRefusal(t('This PDF is protected or locked against changes. Save an unlocked copy (for example with Print to PDF), then upload it.'));
            if ($err === 'damaged') throw new DstRefusal(t('This file could not be opened. It may be damaged.'));
            error_log('[digital_stamp] engine error ' . $err . ': ' . (string)($result['detail'] ?? ''));
            throw new RuntimeException('stamping failed (' . $err . ')');
        }
        return $result;
    }
}

if (!function_exists('dstRemoveTree')) {
    function dstRemoveTree(string $dir): void
    {
        if ($dir === '' || !is_dir($dir)) return;
        foreach (scandir($dir) ?: [] as $n) {
            if ($n === '.' || $n === '..') continue;
            $f = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $n;
            is_dir($f) && !is_link($f) ? dstRemoveTree($f) : @unlink($f);
        }
        @rmdir($dir);
    }
}

if (!function_exists('dstCleanupWorkDirs')) {
    /** Work folders left by a stamping that was killed half-way (server restart): removed after two hours. */
    function dstCleanupWorkDirs(string $docs): void
    {
        foreach (scandir($docs) ?: [] as $n) {
            if (strncmp($n, 'tmp_', 4) === 0 && is_dir($docs . $n) && filemtime($docs . $n) < time() - 7200) dstRemoveTree($docs . $n);
        }
    }
}

if (!function_exists('dstCleanTitle')) {
    /** The document's name as shown and downloaded: no path, no control characters, at most 200 characters. */
    function dstCleanTitle(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = trim(preg_replace('/[\x00-\x1F\x7F]+/u', '', $name) ?? '');
        if ($name === '' || !mb_check_encoding($name, 'UTF-8')) $name = 'document';
        return mb_substr($name, 0, 200);
    }
}

if (!function_exists('dstStampDocument')) {
    /**
     * Stamp an uploaded document. $file = one $_FILES entry; $marksJson = the
     * screen's placements. Returns ['id', 'reference', 'title', 'pages'].
     */
    function dstStampDocument(PDO $pdo, array $file, $marksJson): array
    {
        $me = (int)($_SESSION['user_id'] ?? 0);
        if (!dstCanStamp() || $me <= 0) throw new DstRefusal(t('Permission denied'), 403);

        // ── The file ──
        $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) throw new DstRefusal(t('The file is larger than 25 MB.'), 413);
        if ($err !== UPLOAD_ERR_OK || empty($file['tmp_name'])) throw new DstRefusal(t('Choose the document to stamp'));
        $title = dstCleanTitle((string)($file['name'] ?? ''));
        $size = (int)@filesize($file['tmp_name']);
        if ($size <= 0) throw new DstRefusal(t('This file could not be opened. It may be damaged.'));
        if ($size > DST_MAX_BYTES) throw new DstRefusal(t('The file is larger than 25 MB.'), 413);
        $kind = dstSniffKind($file['tmp_name']);
        if ($kind === null) {
            throw new DstRefusal(preg_match('/\.(docx?|xlsx?|odt|ods|rtf|pptx?)$/i', $title)
                ? t('Word and Excel files cannot be stamped. Save the document as PDF first.')
                : t('Choose a PDF, JPG or PNG file.'));
        }

        // ── The placements (everything that does not need the pages) ──
        $marks = dstValidateMarks($pdo, $marksJson, $me);

        // ── Room in the company's storage (original + stamped copy, estimated) ──
        if (function_exists('bmsCurrentTenant') && bmsCurrentTenant() !== null && function_exists('tenantWithinStorageLimit')
            && !tenantWithinStorageLimit($pdo, $size * 2 + 1048576)) {
            throw new DstRefusal(t('Storage limit exceeded. Please delete files or ask the platform to raise your limit.'), 422);
        }

        @set_time_limit(DST_ENGINE_SECONDS + 60);
        $docs = dstStorageDir('documents');
        dstCleanupWorkDirs($docs);
        $work = $docs . 'tmp_' . bin2hex(random_bytes(12)) . '/';
        if (!@mkdir($work, 0700) && !is_dir($work)) throw new RuntimeException('could not create a work folder');
        $keep = [];        // files written to storage, removed again on failure
        try {
            $ext = $kind === 'jpg' ? 'jpg' : $kind;
            $input = $work . 'input.' . $ext;
            if (!dstAcceptUpload($file['tmp_name'], $input)) throw new RuntimeException('upload could not be moved');

            $job = ['input' => $input, 'output' => $work . 'stamped.pdf', 'kind' => $kind];
            if ($kind !== 'pdf') {
                $sz = @getimagesize($input);
                if (!$sz || $sz[0] < 1 || $sz[1] < 1) throw new DstRefusal(t('This file could not be opened. It may be damaged.'));
                if ($sz[0] * $sz[1] > DST_MAX_IMAGE_PX) throw new DstRefusal(t('This picture is too large. Use a smaller photo (at most 40 megapixels).'));
                [$pic, $iw, $ih] = $kind === 'jpg' ? dstUprightJpeg($input, $work . 'upright.jpg', $sz[0], $sz[1]) : [$input, $sz[0], $sz[1]];
                $job['input'] = $pic;
                $job['image'] = dstgImagePage((float)$iw, (float)$ih);
            }

            $rows = [];
            $result = dstRunEngine($work, $job, static function (array $pages) use ($marks, $work, &$rows): array {
                $plan = dstPlan($marks, $pages);
                $rows = $plan['rows'];
                $assets = [];
                foreach ($plan['assets'] as $key => [$type, $src]) {
                    if ($type === 'stamp') { dstInkVariant($src, $work . $key . '.png'); $assets[$key] = $work . $key . '.png'; }
                    else $assets[$key] = dstPngCopy($src, $work . $key . '.png');
                }
                return ['assets' => $assets, 'draws' => $plan['draws']];
            });

            $out = $work . 'stamped.pdf';
            clearstatcache();
            if (!is_file($out) || (string)@file_get_contents($out, false, null, 0, 5) !== '%PDF-') throw new RuntimeException('no stamped file');

            // ── Keep both files with their fingerprints ──
            $base = date('Ymd') . '_' . bin2hex(random_bytes(10));
            $origName = $base . '_original.' . $ext;
            $stampName = $base . '_stamped.pdf';
            if (!@rename($input, $docs . $origName)) throw new RuntimeException('could not keep the original');
            $keep[] = $docs . $origName;
            if (!@rename($out, $docs . $stampName)) throw new RuntimeException('could not keep the stamped copy');
            $keep[] = $docs . $stampName;
            $origHash = hash_file('sha256', $docs . $origName);
            $stampHash = hash_file('sha256', $docs . $stampName);
            $origSize = (int)filesize($docs . $origName);
            $stampSize = (int)filesize($docs . $stampName);
            $pageCount = (int)($result['pages'] ?? 0);

            require_once __DIR__ . '/code_generator.php';
            $pdo->beginTransaction();
            try {
                $ref = nextCode($pdo, 'STP');
                $pdo->prepare("
                    INSERT INTO stamped_documents
                        (reference, title, original_path, original_hash, stamped_path, stamped_hash, hash_algorithm,
                         page_count, original_size, stamped_size, file_size, stamped_by, stamped_at, ip_address, user_agent)
                    VALUES (?, ?, ?, ?, ?, ?, 'sha256', ?, ?, ?, ?, ?, NOW(), ?, ?)
                ")->execute([
                    $ref, $title, dstStorageRel('documents', $origName), $origHash, dstStorageRel('documents', $stampName), $stampHash,
                    $pageCount, $origSize, $stampSize, $origSize + $stampSize, $me,
                    substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45) ?: null,
                    mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255) ?: null,
                ]);
                $id = (int)$pdo->lastInsertId();
                $ins = $pdo->prepare("
                    INSERT INTO stamped_document_marks
                        (stamped_id, stamp_id, page_no, x_mm, y_mm, width_mm, height_mm, rotation_deg, opacity, date_text, signature_id)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                foreach ($rows as $r) {
                    $ins->execute([$id, $r['stamp_id'], $r['page_no'], round($r['x_mm'], 2), round($r['y_mm'], 2), round($r['width_mm'], 2),
                        round($r['height_mm'], 2), round($r['rotation_deg'], 2), $r['opacity'], $r['date_text'], $r['signature_id']]);
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
            $keep = [];    // safely recorded
        } catch (Throwable $e) {
            foreach ($keep as $f) @unlink($f);
            throw $e;
        } finally {
            dstRemoveTree($work);
        }

        // ── After the record is safe: log, and tell the admins when a non-admin stamped ──
        $names = implode(', ', array_unique(array_map(fn($m) => (string)$m['stamp']['name'], $marks)));
        try {
            if (function_exists('logActivity')) logActivity($pdo, $me, 'Digital Stamp', "Stamped $ref \"$title\" ($pageCount pages) with: $names");
        } catch (Throwable $e) { error_log('[digital_stamp] activity log: ' . $e->getMessage()); }
        if (!isAdmin()) {
            try {
                require_once __DIR__ . '/notify.php';
                $q = $pdo->prepare("SELECT TRIM(CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,''))) AS n, username FROM users WHERE user_id = ?");
                $q->execute([$me]);
                $u = $q->fetch(PDO::FETCH_ASSOC) ?: [];
                $who = trim((string)($u['n'] ?? '')) ?: (string)($u['username'] ?? ('#' . $me));
                dispatchEvent($pdo, 'digital_stamp.used', [
                    'title' => 'Document stamped',
                    'message' => sprintf('%s stamped "%s" (%s) with: %s', $who, $title, $ref, $names),
                    'i18n' => [
                        'title' => 'Document stamped',
                        'message' => ['%1$s stamped "%2$s" (%3$s) with: %4$s', [$who, $title, $ref, $names]],
                    ],
                    'action_url' => function_exists('buildUrl') ? buildUrl('digital_stamp') . '?tab=history' : null,
                    'entity_type' => 'stamped_document', 'entity_id' => $id, 'dedupe_suffix' => (string)$id,
                ]);
            } catch (Throwable $e) { error_log('[digital_stamp] notify: ' . $e->getMessage()); }
        }

        return ['id' => $id, 'reference' => $ref, 'title' => $title, 'pages' => $pageCount];
    }
}
