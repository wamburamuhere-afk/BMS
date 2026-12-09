<?php
/**
 * tests/helpers/make_test_stamps.php — draw made-up stamp photos for the
 * Digital Stamp tests (no real company's or person's stamp is ever used).
 *
 *   dstMakeTestStamps(string $dir): array  name => file path
 *
 * Cases (the hard parts of real stamp photos):
 *   round_blue.jpg      round seal, blue, phone photo with a shadow across it
 *   over_text.png       tilted rectangular blue stamp pressed OVER black printed
 *                       text and ruled lines, with a QR-like block and a black
 *                       pen signature across it, on off-white scanned paper
 *   black.png           black stamp on white (needs "coloured ink only" off)
 *   red_paid.png        red PAID stamp with patchy, uneven ink
 *   rotated_exif.jpg    portrait phone photo stored sideways (EXIF orientation 6)
 *   blank.jpg           plain paper, no stamp
 *   tiny.png            80 x 60 px
 *   not_image.png       a text file named .png
 */
if (!function_exists('dstMakeTestStamps')) {
    function dstMakeTestStamps(string $dir): array
    {
        if (!is_dir($dir)) mkdir($dir, 0777, true);
        $font  = dstTestFont();
        $files = [];

        // ── round_blue.jpg
        $im = dstTestPaper(1100, 1100, [250, 249, 245]);
        $ink = imagecolorallocate($im, 30, 55, 165);
        imagesetthickness($im, 9);
        imagearc($im, 550, 550, 900, 900, 0, 360, $ink);
        imagearc($im, 550, 550, 860, 860, 0, 360, $ink);
        imagearc($im, 550, 550, 520, 520, 0, 360, $ink);
        dstTestArcText($im, 'SAMPLE TRADING CO * DAR ES SALAAM * ', 550, 550, 360, 46, $ink, $font);
        imagettftext($im, 54, 0, 405, 540, $ink, $font, 'DATE');
        imageline($im, 360, 600, 740, 600, $ink);
        dstTestShadow($im, 0.55);
        imagejpeg($im, $files['round_blue.jpg'] = "$dir/round_blue.jpg", 88);
        imagedestroy($im);

        // ── over_text.png: printed page first, then the stamp on top (multiply-like)
        $im = dstTestPaper(1200, 900, [244, 242, 236]);
        $black = imagecolorallocate($im, 25, 25, 25);
        for ($y = 70; $y < 880; $y += 48) {
            imagettftext($im, 22, 0, 40, $y, $black, $font, 'This is printed body text of the scanned document line ' . (int)($y / 48));
            imageline($im, 40, $y + 12, 1160, $y + 12, imagecolorallocate($im, 150, 150, 150));
        }
        $st = imagecreatetruecolor(820, 420);
        imagefill($st, 0, 0, imagecolorallocate($st, 255, 255, 255));
        $blue = imagecolorallocate($st, 40, 70, 190);
        imagesetthickness($st, 7); imagerectangle($st, 8, 8, 811, 411, $blue);
        imagesetthickness($st, 3); imagerectangle($st, 22, 22, 797, 397, $blue);
        imagettftext($st, 34, 0, 230, 95, $blue, $font, 'Certified True Copy');
        imagettftext($st, 40, 0, 230, 160, $blue, $font, 'SAMPLE NAME HERE');
        imagettftext($st, 28, 0, 230, 215, $blue, $font, 'Officer of Example Office');
        imagettftext($st, 28, 0, 60, 360, $blue, $font, 'Date: ______  Sign: ________');
        mt_srand(7);
        for ($qy = 0; $qy < 15; $qy++) for ($qx = 0; $qx < 15; $qx++) if (mt_rand(0, 1)) imagefilledrectangle($st, 50 + $qx * 10, 60 + $qy * 10, 59 + $qx * 10, 69 + $qy * 10, $blue);
        $st = imagerotate($st, 14, imagecolorallocate($st, 255, 255, 255));
        dstTestMultiply($im, $st, 170, 230);
        imagedestroy($st);
        $pen = imagecolorallocate($im, 20, 20, 30);
        imagesetthickness($im, 4);
        $px = 640; $py = 610;
        for ($t = 0; $t < 60; $t++) { $nx = 640 + $t * 6; $ny = 610 + (int)(28 * sin($t / 3)); imageline($im, $px, $py, $nx, $ny, $pen); $px = $nx; $py = $ny; }
        imagepng($im, $files['over_text.png'] = "$dir/over_text.png");
        imagedestroy($im);

        // ── black.png
        $im = dstTestPaper(900, 600, [255, 255, 255]);
        $k = imagecolorallocate($im, 20, 20, 20);
        imagesetthickness($im, 8); imagerectangle($im, 60, 60, 840, 540, $k);
        imagettftext($im, 64, 0, 170, 270, $k, $font, 'RECEIVED');
        imagettftext($im, 36, 0, 170, 400, $k, $font, 'Date: __________');
        imagepng($im, $files['black.png'] = "$dir/black.png");
        imagedestroy($im);

        // ── red_paid.png (patchy ink)
        $im = dstTestPaper(900, 500, [252, 252, 250]);
        $red = imagecolorallocate($im, 200, 30, 40);
        imagesetthickness($im, 10); imagerectangle($im, 50, 50, 850, 450, $red);
        imagettftext($im, 150, -4, 170, 330, $red, $font, 'PAID');
        mt_srand(11);
        $paper = imagecolorallocate($im, 252, 252, 250);
        for ($n = 0; $n < 9000; $n++) imagefilledellipse($im, mt_rand(0, 899), mt_rand(0, 499), mt_rand(2, 6), mt_rand(2, 6), $paper);
        imagepng($im, $files['red_paid.png'] = "$dir/red_paid.png");
        imagedestroy($im);

        // ── rotated_exif.jpg: the stamp drawn sideways; EXIF says "rotate 90° clockwise"
        $im = dstTestPaper(1100, 1100, [250, 250, 250]);
        $ink = imagecolorallocate($im, 90, 40, 150);
        imagesetthickness($im, 9);
        imagerectangle($im, 300, 150, 800, 950, $ink);
        imagettftext($im, 70, 90, 600, 800, $ink, $font, 'APPROVED');
        imagejpeg($im, "$dir/_rot.jpg", 90);
        imagedestroy($im);
        dstTestAddExifOrientation("$dir/_rot.jpg", $files['rotated_exif.jpg'] = "$dir/rotated_exif.jpg", 6);
        @unlink("$dir/_rot.jpg");

        // ── blank.jpg, tiny.png, not_image.png
        $im = dstTestPaper(900, 900, [248, 247, 242]); dstTestShadow($im, 0.7);
        imagejpeg($im, $files['blank.jpg'] = "$dir/blank.jpg", 85); imagedestroy($im);
        $im = dstTestPaper(80, 60, [255, 255, 255]);
        imagepng($im, $files['tiny.png'] = "$dir/tiny.png"); imagedestroy($im);
        file_put_contents($files['not_image.png'] = "$dir/not_image.png", "this is not an image\n");

        return $files;
    }

    function dstTestFont(): string
    {
        foreach (['C:/Windows/Fonts/arialbd.ttf', '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf', '/usr/share/fonts/dejavu/DejaVuSans-Bold.ttf'] as $f) {
            if (is_file($f)) return $f;
        }
        $tc = glob(dirname(__DIR__, 2) . '/TCPDF/fonts/*.ttf') ?: [];
        if ($tc) return $tc[0];
        throw new RuntimeException('No TrueType font available to draw test stamps.');
    }

    function dstTestPaper(int $w, int $h, array $rgb)
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, $rgb[0], $rgb[1], $rgb[2]));
        mt_srand($w * 31 + $h);
        for ($n = 0; $n < (int)($w * $h / 60); $n++) {          // paper grain
            $v = max(0, min(255, $rgb[0] - mt_rand(0, 14)));
            imagesetpixel($im, mt_rand(0, $w - 1), mt_rand(0, $h - 1), imagecolorallocate($im, $v, $v, max(0, $v - 3)));
        }
        return $im;
    }

    function dstTestArcText($im, string $text, int $cx, int $cy, int $r, int $size, int $col, string $font): void
    {
        $n = mb_strlen($text);
        for ($i = 0; $i < $n; $i++) {
            $a = deg2rad(-90 + 360 * $i / $n);
            imagettftext($im, $size, -rad2deg($a) - 90, (int)($cx + $r * cos($a)), (int)($cy + $r * sin($a)), $col, $font, mb_substr($text, $i, 1));
        }
    }

    /** A soft diagonal shadow (phone held over the paper). $k = darkest factor. */
    function dstTestShadow($im, float $k): void
    {
        $w = imagesx($im); $h = imagesy($im);
        for ($y = 0; $y < $h; $y += 2) for ($x = 0; $x < $w; $x += 2) {
            $f = 1 - (1 - $k) * max(0, min(1, ($x + $y) / ($w + $h) * 1.6 - 0.3));
            $c = imagecolorat($im, $x, $y);
            $col = imagecolorallocate($im, (int)((($c >> 16) & 255) * $f), (int)((($c >> 8) & 255) * $f), (int)(($c & 255) * $f));
            imagefilledrectangle($im, $x, $y, $x + 1, $y + 1, $col);
        }
    }

    /** Lay $top onto $base like ink (multiply), at $ox,$oy. */
    function dstTestMultiply($base, $top, int $ox, int $oy): void
    {
        $tw = imagesx($top); $th = imagesy($top);
        for ($y = 0; $y < $th; $y++) for ($x = 0; $x < $tw; $x++) {
            $bx = $ox + $x; $by = $oy + $y;
            if ($bx >= imagesx($base) || $by >= imagesy($base)) continue;
            $t = imagecolorat($top, $x, $y);
            if (($t & 0xFFFFFF) === 0xFFFFFF) continue;
            $b = imagecolorat($base, $bx, $by);
            $r = (int)((($b >> 16) & 255) * (($t >> 16) & 255) / 255);
            $g = (int)((($b >> 8) & 255) * (($t >> 8) & 255) / 255);
            $bl = (int)(($b & 255) * ($t & 255) / 255);
            imagesetpixel($base, $bx, $by, imagecolorallocate($base, $r, $g, $bl));
        }
    }

    /** Copy a JPEG, inserting a minimal EXIF block with the given Orientation. */
    function dstTestAddExifOrientation(string $src, string $dest, int $orientation): void
    {
        $jpg = file_get_contents($src);
        // TIFF (little endian): header, IFD with 1 entry (0x0112 Orientation, SHORT, 1), next IFD = 0
        $tiff = "II" . pack('v', 42) . pack('V', 8) . pack('v', 1)
              . pack('v', 0x0112) . pack('v', 3) . pack('V', 1) . pack('v', $orientation) . pack('v', 0)
              . pack('V', 0);
        $app1 = "Exif\0\0" . $tiff;
        $seg  = "\xFF\xE1" . pack('n', strlen($app1) + 2) . $app1;
        file_put_contents($dest, substr($jpg, 0, 2) . $seg . substr($jpg, 2));
    }
}
