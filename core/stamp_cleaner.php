<?php
/**
 * core/stamp_cleaner.php — turn a photo/scan of a rubber stamp into a
 * transparent PNG that keeps the real ink (digital_stamp_plan.md §7.2).
 *
 * Differs from core/signature_cleaner.php on purpose:
 *   - keeps each pixel's own ink colour (blue/purple/red stamps stay that colour,
 *     with the natural uneven density of a real stamp), corrected for the paper;
 *   - works up to 1200 px (a 40 mm seal printed at ~600 dpi needs ~950 px);
 *   - no "too much ink" limit (a round seal is far denser than a signature);
 *   - a "coloured ink only" mode drops grey/black pixels, so a stamp pressed
 *     over printed black text comes out without the text. Chosen automatically
 *     when the ink is clearly coloured; can be forced on/off.
 *
 * Also writes the PREVIEW the browser is allowed to see: small, with fine gaps
 * cut through the ink, so a screenshot of it is not usable as a stamp.
 */

if (!function_exists('dstCleanerSupported')) {
    function dstCleanerSupported(): bool
    {
        return function_exists('imagecreatefromstring') && function_exists('imagepng')
            && function_exists('imagecolorallocatealpha') && function_exists('imagecopyresampled');
    }
}

if (!function_exists('dstCleanStamp')) {
    /**
     * @param string    $src        uploaded file (PNG/JPEG/WebP)
     * @param string    $imageDest  where to write the cleaned full PNG
     * @param string    $previewDest where to write the browser preview PNG
     * @param bool|null $colourOnly null = automatic
     * @return array|null ['w','h','ink','colour_only','ink_px'] or null with $error set
     */
    function dstCleanStamp(string $src, string $imageDest, string $previewDest, ?bool $colourOnly = null, ?string &$error = null): ?array
    {
        $error = null;
        if (!dstCleanerSupported()) { $error = t('Image processing (GD) is not available on this server.'); return null; }
        $info = @getimagesize($src);
        $mime = $info['mime'] ?? '';
        if (!in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)) {
            $error = t('Upload a JPG, PNG or WebP photo of the stamp.');
            return null;
        }
        $px = ($info[0] ?? 0) * ($info[1] ?? 0);
        if ($px > 30000000) { $error = t('The photo is too large. Use a photo under 30 megapixels.'); return null; }
        // GD holds the whole photo in memory (4 bytes a pixel, plus the decoder
        // and a crop). Make room for a big phone photo, or refuse clearly
        // instead of failing half-way.
        $need = (int)($px * 8) + 64 * 1024 * 1024;
        $limit = dstMemoryLimitBytes();
        if ($limit > 0 && $need > $limit && @ini_set('memory_limit', (string)min($need, 512 * 1024 * 1024)) === false) {
            $error = t('The photo is too large for this server. Use a smaller photo (for example 8 megapixels).');
            return null;
        }
        $raw = @file_get_contents($src);
        $img = $raw !== false ? @imagecreatefromstring($raw) : false;
        if (!$img) { $error = t('The file is not a readable image.'); return null; }

        // Phone photos: honour EXIF orientation so the stamp is upright.
        if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
            $exif = @exif_read_data($src);
            $rot  = [3 => 180, 6 => 270, 8 => 90][(int)($exif['Orientation'] ?? 1)] ?? 0;
            if ($rot) { $r = imagerotate($img, $rot, 0); if ($r) { imagedestroy($img); $img = $r; } }
        }
        unset($raw);

        $w = imagesx($img); $h = imagesy($img);
        if (min($w, $h) < 120) { imagedestroy($img); $error = t('The photo is too small. Take it closer, so the stamp fills most of the picture.'); return null; }

        // A phone photo often shows the stamp in only part of the frame: find it
        // first on a small copy, then clean just that area at full detail.
        if (max($w, $h) > 1200) {
            $rough = dstCleanGd($img, 600, $colourOnly, $err, true);
            if ($rough) {
                [$x0, $y0, $x1, $y1] = $rough['box'];
                $k = 1 / $rough['scale'];
                $mx = (int)(($x1 - $x0) * $k * 0.06) + 8; $my = (int)(($y1 - $y0) * $k * 0.06) + 8;
                $cx = max(0, (int)($x0 * $k) - $mx); $cy = max(0, (int)($y0 * $k) - $my);
                $cw = min($w - $cx, (int)(($x1 - $x0 + 1) * $k) + 2 * $mx); $ch = min($h - $cy, (int)(($y1 - $y0 + 1) * $k) + 2 * $my);
                if ($cw * $ch < $w * $h * 0.8) {
                    $crop = imagecrop($img, ['x' => $cx, 'y' => $cy, 'width' => $cw, 'height' => $ch]);
                    if ($crop) { imagedestroy($img); $img = $crop; }
                }
                $colourOnly = $rough['colour_only'];
            }
        }
        $res = dstCleanGd($img, 1200, $colourOnly, $error, false);
        imagedestroy($img);
        if (!$res) return null;
        $out = $res['out'];

        if (!@imagepng($out, $imageDest, 6)) { imagedestroy($out); $error = t('Could not save the stamp image.'); return null; }
        $ok = dstWritePreview($out, $previewDest);
        imagedestroy($out);
        if (!$ok) { @unlink($imageDest); $error = t('Could not save the stamp image.'); return null; }
        unset($res['out']);
        return $res;
    }
}

if (!function_exists('dstCleanGd')) {
    /**
     * The cleaning itself, on a GD image (left untouched). With $boxOnly it
     * returns just where the ink is: ['box' => [x0,y0,x1,y1], 'scale', 'colour_only'].
     * Otherwise ['out' => GD image, 'w', 'h', 'ink', 'colour_only', 'ink_px'].
     */
    function dstCleanGd($img, int $maxSide, ?bool $colourOnly, ?string &$error, bool $boxOnly)
    {
        $error = null;
        $w = imagesx($img); $h = imagesy($img);
        $scale = min(1, $maxSide / max($w, $h));
        $W = max(1, (int)round($w * $scale)); $H = max(1, (int)round($h * $scale));
        $flat = imagecreatetruecolor($W, $H);
        imagefill($flat, 0, 0, imagecolorallocate($flat, 255, 255, 255));   // transparent areas → paper
        imagealphablending($flat, true);
        imagecopyresampled($flat, $img, 0, 0, 0, 0, $W, $H, $w, $h);

        // Paper brightness per area (90th percentile of each 32 px block), smoothed
        // to full size, so shadows and uneven light are not taken for ink.
        $B = 32; $gx = (int)ceil($W / $B); $gy = (int)ceil($H / $B);
        $grid = imagecreatetruecolor($gx, $gy);
        for ($by = 0; $by < $gy; $by++) {
            for ($bx = 0; $bx < $gx; $bx++) {
                $vals = [];
                for ($y = $by * $B; $y < min($H, ($by + 1) * $B); $y += 2) {
                    for ($x = $bx * $B; $x < min($W, ($bx + 1) * $B); $x += 2) {
                        $c = imagecolorat($flat, $x, $y);
                        $vals[] = max(($c >> 16) & 255, ($c >> 8) & 255, $c & 255);
                    }
                }
                sort($vals);
                $p = $vals[(int)floor(count($vals) * 0.9)] ?? 255;
                imagesetpixel($grid, $bx, $by, imagecolorallocate($grid, $p, $p, $p));
            }
        }
        $map = imagecreatetruecolor($W, $H);
        imagecopyresampled($map, $grid, 0, 0, 0, 0, $W, $H, $gx, $gy);
        imagedestroy($grid);

        // Per-pixel ink strength is kept as a byte string (1 byte per pixel), not
        // a PHP array: a 1200 x 1200 photo needs ~1.5 MB instead of >30 MB, so
        // the usual 128 MB memory limit is enough.
        $N = $W * $H;

        // Pass A (every 2nd pixel): how much is coloured vs just dark — decides
        // the mode when it is automatic.
        if ($colourOnly === null) {
            $darkPx = 0; $colourPx = 0;
            for ($y = 0; $y < $H; $y += 2) {
                for ($x = 0; $x < $W; $x += 2) {
                    $c = imagecolorat($flat, $x, $y);
                    $r = ($c >> 16) & 255; $g = ($c >> 8) & 255; $b = $c & 255;
                    $mx = $r > $g ? ($r > $b ? $r : $b) : ($g > $b ? $g : $b);
                    $mn = $r < $g ? ($r < $b ? $r : $b) : ($g < $b ? $g : $b);
                    $paper = imagecolorat($map, $x, $y) & 255;
                    if ($paper < 60) $paper = 60;
                    $ch = $mx - $mn;
                    if ($ch > 45) { $colourPx++; $darkPx++; }
                    elseif (255 - 255 * $mx / $paper > 25) $darkPx++;
                }
            }
            // Coloured mode when there is a real amount of coloured ink, even if
            // black print around/under the stamp outweighs it (a stamp pressed
            // over a printed page). A black stamp has almost no colour.
            $colourOnly = $colourPx * 4 >= 1500 && $colourPx >= 0.12 * $darkPx;
        }

        // Pass B: ink strength per pixel. Coloured mode: colourfulness decides, so
        // grey/black print under the stamp disappears. Neutral mode: darkness
        // decides. The paper-corrected ink colour is written back into $flat.
        $As = str_repeat(" ", $N);
        for ($y = 0; $y < $H; $y++) {
            $row = $y * $W;
            for ($x = 0; $x < $W; $x++) {
                $c = imagecolorat($flat, $x, $y);
                $r = ($c >> 16) & 255; $g = ($c >> 8) & 255; $b = $c & 255;
                $mx = $r > $g ? ($r > $b ? $r : $b) : ($g > $b ? $g : $b);
                $paper = imagecolorat($map, $x, $y) & 255;
                if ($paper < 60) $paper = 60;
                $d = 255 - 255 * $mx / $paper;          // darkness 0..255
                if ($colourOnly) {
                    $mn = $r < $g ? ($r < $b ? $r : $b) : ($g < $b ? $g : $b);
                    $ch = $mx - $mn;
                    if ($ch <= 30 || $d < 8) continue;
                    $a = $ch >= 80 ? 255 : (int)(($ch - 30) * 5.1);
                } else {
                    if ($d <= 31) continue;             // 0.12
                    $a = $d >= 82 ? 255 : (int)(($d - 31) * 5);   // up to 0.32
                }
                $As[$row + $x] = chr($a);
                $k = 255 / $paper;
                $r = (int)($r * $k); $g = (int)($g * $k); $b = (int)($b * $k);
                imagesetpixel($flat, $x, $y, (($r > 255 ? 255 : $r) << 16) | (($g > 255 ? 255 : $g) << 8) | ($b > 255 ? 255 : $b));
            }
        }
        imagedestroy($map);

        // Drop isolated specks (paper grain, dust): a pixel needs 2+ marked neighbours.
        $keep = $As;
        for ($y = 1; $y < $H - 1; $y++) {
            for ($x = 1; $x < $W - 1; $x++) {
                $i = $y * $W + $x;
                if ($As[$i] === "\0") continue;
                $nb = ($As[$i - 1] !== "\0") + ($As[$i + 1] !== "\0") + ($As[$i - $W] !== "\0") + ($As[$i + $W] !== "\0")
                    + ($As[$i - $W - 1] !== "\0") + ($As[$i - $W + 1] !== "\0") + ($As[$i + $W - 1] !== "\0") + ($As[$i + $W + 1] !== "\0");
                if ($nb < 2) $keep[$i] = "\0";
            }
        }
        $As = $keep; unset($keep);

        // Trim to the ink with a small margin; rows/columns with a lone pixel do not stretch it.
        $rows = array_fill(0, $H, 0); $cols = array_fill(0, $W, 0); $ink = 0;
        for ($y = 0; $y < $H; $y++) {
            $row = $y * $W;
            for ($x = 0; $x < $W; $x++) if (ord($As[$row + $x]) >= 128) { $rows[$y]++; $cols[$x]++; $ink++; }
        }
        if ($ink < ($boxOnly ? 80 : 300)) {
            imagedestroy($flat);
            $error = $colourOnly
                ? t('No coloured stamp ink was found. If the stamp is black, turn off "Coloured ink only" and try again.')
                : t('No stamp was found in the photo. Stamp firmly on plain white paper and take the photo straight on.');
            return null;
        }
        $minY = 0; while ($minY < $H - 1 && $rows[$minY] < 3) $minY++;
        $maxY = $H - 1; while ($maxY > $minY && $rows[$maxY] < 3) $maxY--;
        $minX = 0; while ($minX < $W - 1 && $cols[$minX] < 3) $minX++;
        $maxX = $W - 1; while ($maxX > $minX && $cols[$maxX] < 3) $maxX--;
        $pad = max(4, (int)round(max($maxX - $minX, $maxY - $minY) * 0.02));
        $minX = max(0, $minX - $pad); $minY = max(0, $minY - $pad);
        $maxX = min($W - 1, $maxX + $pad); $maxY = min($H - 1, $maxY + $pad);
        $ow = $maxX - $minX + 1; $oh = $maxY - $minY + 1;
        if ($boxOnly) { imagedestroy($flat); return ['box' => [$minX, $minY, $maxX, $maxY], 'scale' => $scale, 'colour_only' => $colourOnly]; }
        if (min($ow, $oh) < 80) { imagedestroy($flat); $error = t('The stamp is too small in the photo. Take it closer, so the stamp fills most of the picture.'); return null; }
        if ($ink / ($ow * $oh) > 0.75) { imagedestroy($flat); $error = t('Almost the whole picture is ink. Crop the photo to the stamp and use plain white paper.'); return null; }

        // Write the cleaned image; collect the typical ink colour (strong pixels).
        $out = imagecreatetruecolor($ow, $oh);
        imagealphablending($out, false); imagesavealpha($out, true);
        imagefill($out, 0, 0, 0x7F000000);
        $sr = $sg = $sb = 0; $sn = 0;
        for ($y = 0; $y < $oh; $y++) {
            for ($x = 0; $x < $ow; $x++) {
                $a = ord($As[($y + $minY) * $W + ($x + $minX)]);
                if (!$a) continue;
                $c = imagecolorat($flat, $x + $minX, $y + $minY);
                $r = ($c >> 16) & 255; $g = ($c >> 8) & 255; $b = $c & 255;
                // Faint edge pixels carry the paper's whiteness: darken them toward
                // the ink so edges don't halo when blended onto a page.
                if ($a < 255) { $f = 0.5 + 0.5 * $a / 255; $r = (int)($r * $f); $g = (int)($g * $f); $b = (int)($b * $f); }
                imagesetpixel($out, $x, $y, ((127 - ($a >> 1)) << 24) | ($r << 16) | ($g << 8) | $b);
                if ($a >= 230) { $sr += $r; $sg += $g; $sb += $b; $sn++; }
            }
        }
        imagedestroy($flat); unset($As);
        $inkHex = $sn ? sprintf('#%02x%02x%02x', (int)($sr / $sn), (int)($sg / $sn), (int)($sb / $sn)) : '#1c3aa0';
        return ['out' => $out, 'w' => $ow, 'h' => $oh, 'ink' => $inkHex, 'colour_only' => $colourOnly, 'ink_px' => $ink];
    }
}

if (!function_exists('dstMemoryLimitBytes')) {
    /** PHP memory_limit in bytes; -1 / 0 = unlimited. */
    function dstMemoryLimitBytes(): int
    {
        $v = trim((string)ini_get('memory_limit'));
        if ($v === '' || $v === '-1') return -1;
        $n = (int)$v; $u = strtolower(substr($v, -1));
        return $u === 'g' ? $n << 30 : ($u === 'm' ? $n << 20 : ($u === 'k' ? $n << 10 : $n));
    }
}

if (!function_exists('dstWritePreview')) {
    /**
     * The only stamp image a browser ever receives: at most 260 px, with thin
     * transparent diagonal gaps cut through the ink every few pixels. On screen
     * it reads clearly; printed, it is visibly broken and low resolution.
     */
    function dstWritePreview($full, string $dest): bool
    {
        $w = imagesx($full); $h = imagesy($full);
        $s = min(1, 260 / max($w, $h));
        $pw = max(1, (int)round($w * $s)); $ph = max(1, (int)round($h * $s));
        $p = imagecreatetruecolor($pw, $ph);
        imagealphablending($p, false); imagesavealpha($p, true);
        imagefill($p, 0, 0, imagecolorallocatealpha($p, 0, 0, 0, 127));
        imagecopyresampled($p, $full, 0, 0, 0, 0, $pw, $ph, $w, $h);
        $clear = imagecolorallocatealpha($p, 0, 0, 0, 127);
        for ($y = 0; $y < $ph; $y++) {
            for ($x = 0; $x < $pw; $x++) {
                if ((($x + $y) % 7) === 0) imagesetpixel($p, $x, $y, $clear);
            }
        }
        $ok = @imagepng($p, $dest, 6);
        imagedestroy($p);
        return $ok;
    }
}
