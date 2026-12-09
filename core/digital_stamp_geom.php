<?php
/**
 * core/digital_stamp_geom.php — placement geometry, the server's copy of
 * assets/js/digital_stamp_geom.js (same rules, same results; checked by
 * tests/test_digital_stamp_geom_cli.php). No database, no session.
 *
 * Units: millimetres. Origin: top-left of the page as it is SEEN (after the
 * PDF's own page rotation), y downwards. A stamp is kept as its centre
 * measured from the nearest page corner. Rotation: degrees, clockwise as seen.
 */

if (!defined('DSTG_MARGIN')) define('DSTG_MARGIN', 12);   // mm from the edge for the 9 position buttons

if (!function_exists('dstgRotBox')) {

    function dstgR4(float $v): float { return round($v, 4); }

    /** @return array{w: float, h: float} */
    function dstgRotBox(float $w, float $h, float $deg): array
    {
        $a = deg2rad(abs($deg)); $c = cos($a); $s = sin($a);
        return ['w' => $w * $c + $h * $s, 'h' => $w * $s + $h * $c];
    }

    function dstgFitScale(float $w, float $h, float $deg, float $pageW, float $pageH): float
    {
        $b = dstgRotBox($w, $h, $deg);
        return min(1, $pageW / $b['w'], $pageH / $b['h']);
    }

    /** @return array{cx: float, cy: float} */
    function dstgClampCentre(float $cx, float $cy, float $w, float $h, float $deg, float $pageW, float $pageH): array
    {
        $b = dstgRotBox($w, $h, $deg); $hw = $b['w'] / 2; $hh = $b['h'] / 2;
        return [
            'cx' => min(max($cx, $hw), max($hw, $pageW - $hw)),
            'cy' => min(max($cy, $hh), max($hh, $pageH - $hh)),
        ];
    }

    /** @return array{anchor: string, dx: float, dy: float} */
    function dstgToAnchor(float $cx, float $cy, float $pageW, float $pageH): array
    {
        $right = $cx > $pageW / 2; $bottom = $cy > $pageH / 2;
        return [
            'anchor' => ($bottom ? 'b' : 't') . ($right ? 'r' : 'l'),
            'dx' => dstgR4($right ? $pageW - $cx : $cx),
            'dy' => dstgR4($bottom ? $pageH - $cy : $cy),
        ];
    }

    /** @return array{cx: float, cy: float} */
    function dstgFromAnchor(string $anchor, float $dx, float $dy, float $pageW, float $pageH): array
    {
        return [
            'cx' => ($anchor[1] ?? 'l') === 'r' ? $pageW - $dx : $dx,
            'cy' => ($anchor[0] ?? 't') === 'b' ? $pageH - $dy : $dy,
        ];
    }

    /**
     * Where a placement lands on one page.
     * @param array{anchor: string, dx: float, dy: float, w: float, h: float, rot: float} $m
     * @return array{cx: float, cy: float, w: float, h: float, scale: float}
     */
    function dstgResolve(array $m, float $pageW, float $pageH): array
    {
        $s = dstgFitScale($m['w'], $m['h'], $m['rot'], $pageW, $pageH);
        $w = $m['w'] * $s; $h = $m['h'] * $s;
        $c = dstgFromAnchor($m['anchor'], $m['dx'], $m['dy'], $pageW, $pageH);
        $c = dstgClampCentre($c['cx'], $c['cy'], $w, $h, $m['rot'], $pageW, $pageH);
        return ['cx' => dstgR4($c['cx']), 'cy' => dstgR4($c['cy']), 'w' => dstgR4($w), 'h' => dstgR4($h), 'scale' => dstgR4($s)];
    }

    /** Centre for one of the 9 position buttons. @return array{cx: float, cy: float} */
    function dstgPreset(string $name, float $w, float $h, float $deg, float $pageW, float $pageH): array
    {
        $s = dstgFitScale($w, $h, $deg, $pageW, $pageH); $b = dstgRotBox($w * $s, $h * $s, $deg);
        $mx = min(DSTG_MARGIN, max(0, ($pageW - $b['w']) / 2)); $my = min(DSTG_MARGIN, max(0, ($pageH - $b['h']) / 2));
        $v = strlen($name) === 1 ? 'm' : $name[0]; $hz = strlen($name) === 1 ? 'c' : $name[1];
        $cx = $hz === 'l' ? $mx + $b['w'] / 2 : ($hz === 'r' ? $pageW - $mx - $b['w'] / 2 : $pageW / 2);
        $cy = $v === 't' ? $my + $b['h'] / 2 : ($v === 'b' ? $pageH - $my - $b['h'] / 2 : $pageH / 2);
        $c = dstgClampCentre($cx, $cy, $w * $s, $h * $s, $deg, $pageW, $pageH);
        return ['cx' => dstgR4($c['cx']), 'cy' => dstgR4($c['cy'])];
    }

    /**
     * Which pages a placement goes on.
     * @return array{pages: int[], error: ?string}  error: empty | format | range
     */
    function dstgParsePages(string $mode, ?string $custom, int $current, int $count): array
    {
        if ($count < 1) return ['pages' => [], 'error' => 'range'];
        if ($mode === 'all')   return ['pages' => range(1, $count), 'error' => null];
        if ($mode === 'first') return ['pages' => [1], 'error' => null];
        if ($mode === 'last')  return ['pages' => [$count], 'error' => null];
        if ($mode === 'this')  return $current >= 1 && $current <= $count ? ['pages' => [$current], 'error' => null] : ['pages' => [], 'error' => 'range'];
        if ($mode !== 'custom') return ['pages' => [], 'error' => 'format'];
        $txt = preg_replace('/\s+/', '', (string)$custom);
        if ($txt === '') return ['pages' => [], 'error' => 'empty'];
        if (strlen($txt) > 400 || !preg_match('/^\d+(-\d+)?(,\d+(-\d+)?)*,?$/', $txt)) return ['pages' => [], 'error' => 'format'];
        $seen = [];
        foreach (explode(',', rtrim($txt, ',')) as $part) {
            $ab = explode('-', $part); $a = (int)$ab[0]; $b = isset($ab[1]) ? (int)$ab[1] : $a;
            if ($a > $b) [$a, $b] = [$b, $a];
            if ($a < 1 || $b > $count) return ['pages' => [], 'error' => 'range'];
            for ($p = $a; $p <= $b; $p++) $seen[$p] = true;
        }
        $out = array_keys($seen); sort($out);
        return ['pages' => $out, 'error' => null];
    }

    function dstgInkOpacity(string $level, $def): int
    {
        $def = max(60, min(100, (int)$def ?: 90));
        if ($level === 'light') return max(50, $def - 20);
        if ($level === 'firm') return 100;
        return $def;
    }

    /** A JPG/PNG becomes one A4 page, picture fitted and centred. */
    function dstgImagePage(float $imgW, float $imgH): array
    {
        $land = $imgW > $imgH; $pw = $land ? 297.0 : 210.0; $ph = $land ? 210.0 : 297.0;
        $s = min($pw / $imgW, $ph / $imgH); $w = $imgW * $s; $h = $imgH * $s;
        return ['pageW' => $pw, 'pageH' => $ph, 'x' => dstgR4(($pw - $w) / 2), 'y' => dstgR4(($ph - $h) / 2), 'w' => dstgR4($w), 'h' => dstgR4($h)];
    }

    function dstgFormatDate(string $fmt, int $y, int $m, int $d): string
    {
        $ts = gmmktime(0, 0, 0, $m, $d, $y);
        return gmdate(in_array($fmt, ['d/m/Y', 'd-m-Y', 'd.m.Y', 'Y-m-d', 'd M Y'], true) ? $fmt : 'd/m/Y', $ts);
    }
}
