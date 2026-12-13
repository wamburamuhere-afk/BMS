<?php
/**
 * core/geo_area.php — names the Tanzanian region + district of a position.
 *
 * Used for Login History's "Precise" location: the browser reports latitude/
 * longitude (with the person's consent) and this turns it into "Musoma Urban,
 * Mara". Nothing leaves the server: the boundaries are a local file,
 * data/geo/tz_admin_areas.json (170 district outlines, each with its region,
 * built by scripts/build_tz_geo_areas.php from the NBS boundaries on geoBoundaries).
 *
 * The IP-address location (ip-api) stays as it was; it often shows the
 * network operator's city (usually Dar es Salaam), never the person's, which
 * is why the device position is preferred whenever there is one.
 *
 * Self-contained on purpose (no roots.php / config): tenant migrations load it.
 */

/** Points this close to a boundary (lake shore, coast, islands) still count, km. */
if (!defined('GEO_AREA_SNAP_KM')) define('GEO_AREA_SNAP_KM', 5.0);

if (!function_exists('geoAreaInBbox')) {
    /** bbox = [minLng, minLat, maxLng, maxLat]; $pad in degrees. */
    function geoAreaInBbox(array $b, float $lng, float $lat, float $pad): bool
    {
        return $lng >= $b[0] - $pad && $lng <= $b[2] + $pad && $lat >= $b[1] - $pad && $lat <= $b[3] + $pad;
    }
}

if (!function_exists('geoAreaInRing')) {
    /** Ray casting on a flat [lng,lat,lng,lat,...] ring. */
    function geoAreaInRing(array $r, float $lng, float $lat): bool
    {
        $in = false;
        $n = count($r);
        for ($i = 0, $j = $n - 2; $i < $n; $j = $i, $i += 2) {
            $xi = $r[$i]; $yi = $r[$i + 1]; $xj = $r[$j]; $yj = $r[$j + 1];
            if ((($yi > $lat) !== ($yj > $lat)) && ($lng < ($xj - $xi) * ($lat - $yi) / (($yj - $yi) ?: 1e-12) + $xi)) {
                $in = !$in;
            }
        }
        return $in;
    }
}

if (!function_exists('geoAreaInPolys')) {
    /** Inside any polygon's outer ring and none of its holes. */
    function geoAreaInPolys(array $polys, float $lng, float $lat): bool
    {
        foreach ($polys as $rings) {
            if (!geoAreaInRing($rings[0], $lng, $lat)) continue;
            $inHole = false;
            for ($h = 1, $c = count($rings); $h < $c; $h++) {
                if (geoAreaInRing($rings[$h], $lng, $lat)) { $inHole = true; break; }
            }
            if (!$inHole) return true;
        }
        return false;
    }
}

if (!function_exists('geoAreaDistanceKm')) {
    /** Shortest distance from the point to the area's outline, km (flat-earth, fine at this scale). */
    function geoAreaDistanceKm(array $polys, float $lng, float $lat): float
    {
        $kx = 111.32 * cos(deg2rad($lat)); $ky = 110.57;
        $best = INF;
        foreach ($polys as $rings) {
            foreach ($rings as $r) {
                $n = count($r);
                for ($i = 0; $i + 3 < $n; $i += 2) {
                    $ax = ($r[$i] - $lng) * $kx;     $ay = ($r[$i + 1] - $lat) * $ky;
                    $bx = ($r[$i + 2] - $lng) * $kx; $by = ($r[$i + 3] - $lat) * $ky;
                    $dx = $bx - $ax; $dy = $by - $ay;
                    $len = $dx * $dx + $dy * $dy;
                    $t = $len > 0 ? max(0.0, min(1.0, -($ax * $dx + $ay * $dy) / $len)) : 0.0;
                    $px = $ax + $t * $dx; $py = $ay + $t * $dy;
                    $best = min($best, sqrt($px * $px + $py * $py));
                }
            }
        }
        return $best;
    }
}

if (!function_exists('geoAreaData')) {
    /** The boundaries file, loaded once per request; null when missing/broken. */
    function geoAreaData(): ?array
    {
        static $data = false;
        if ($data === false) {
            $file = __DIR__ . '/../data/geo/tz_admin_areas.json';
            $data = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
            if (!is_array($data) || empty($data['districts'])) $data = null;
        }
        return $data;
    }
}

if (!function_exists('geoAreaPick')) {
    /** The area containing the point, else the nearest one within GEO_AREA_SNAP_KM; null if none. */
    function geoAreaPick(array $areas, float $lng, float $lat): ?array
    {
        foreach ($areas as $a) {
            if (geoAreaInBbox($a['bbox'], $lng, $lat, 0.0) && geoAreaInPolys($a['polys'], $lng, $lat)) return $a;
        }
        $pad = GEO_AREA_SNAP_KM / 100;   // ~degrees, generous
        $best = null; $bestKm = GEO_AREA_SNAP_KM;
        foreach ($areas as $a) {
            if (!geoAreaInBbox($a['bbox'], $lng, $lat, $pad)) continue;
            $km = geoAreaDistanceKm($a['polys'], $lng, $lat);
            if ($km <= $bestKm) { $bestKm = $km; $best = $a; }
        }
        return $best;
    }
}

if (!function_exists('geoAreaFor')) {
    /**
     * ['country' => 'Tanzania', 'region' => 'Mara', 'district' => 'Musoma Urban']
     * for a point in Tanzania (or within GEO_AREA_SNAP_KM of its border/shore);
     * null outside Tanzania, for impossible coordinates, or without the data file.
     */
    function geoAreaFor(float $lat, float $lng): ?array
    {
        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) return null;
        $data = geoAreaData();
        if (!$data) return null;
        $district = geoAreaPick($data['districts'], $lng, $lat);
        if (!$district) return null;
        return ['country' => $data['country'] ?? 'Tanzania', 'region' => $district['region'], 'district' => $district['name']];
    }
}

if (!function_exists('geoAreaEnsureColumns')) {
    /**
     * user_sessions.precise_country / precise_region / precise_district.
     * precise_country = '' means "looked up, not in Tanzania"; NULL = not looked up yet.
     */
    function geoAreaEnsureColumns(PDO $pdo, ?callable $log = null): void
    {
        $log = $log ?: function ($m) {};
        if (!$pdo->query("SHOW TABLES LIKE 'user_sessions'")->fetch()) { $log('  · user_sessions missing — skipped.'); return; }
        $cols = $pdo->query("SHOW COLUMNS FROM user_sessions")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('precise_lat', $cols, true)) { $log('  · precise_lat missing (older schema) — skipped.'); return; }
        $add = [
            'precise_country'  => "precise_country VARCHAR(60) NULL AFTER precise_captured_at",
            'precise_region'   => "precise_region VARCHAR(100) NULL AFTER precise_country",
            'precise_district' => "precise_district VARCHAR(100) NULL AFTER precise_region",
        ];
        foreach ($add as $name => $ddl) {
            if (in_array($name, $cols, true)) { $log("  · $name already exists — skipped."); continue; }
            $pdo->exec("ALTER TABLE user_sessions ADD COLUMN $ddl");
            $log("  + $name added.");
        }
    }
}

if (!function_exists('geoAreaBackfill')) {
    /** Names the area of every saved device position not looked up yet. Idempotent. */
    function geoAreaBackfill(PDO $pdo, ?callable $log = null): int
    {
        $log = $log ?: function ($m) {};
        if (!geoAreaData()) { $log('  · data/geo/tz_admin_areas.json missing — backfill skipped.'); return 0; }
        $rows = $pdo->query("SELECT id, precise_lat, precise_lng FROM user_sessions
                              WHERE precise_lat IS NOT NULL AND precise_lng IS NOT NULL AND precise_country IS NULL")->fetchAll(PDO::FETCH_ASSOC);
        $upd = $pdo->prepare("UPDATE user_sessions SET precise_country = ?, precise_region = ?, precise_district = ? WHERE id = ?");
        foreach ($rows as $r) {
            $a = geoAreaFor((float)$r['precise_lat'], (float)$r['precise_lng']);
            $upd->execute([$a['country'] ?? '', $a['region'] ?? null, $a['district'] ?? null, $r['id']]);
        }
        $log('  + area named for ' . count($rows) . ' saved device position(s).');
        return count($rows);
    }
}
