<?php
/**
 * scripts/build_tz_geo_areas.php — builds data/geo/tz_admin_areas.json, the
 * Tanzania region + district boundaries core/geo_area.php uses to name the
 * area of a device-reported position (Login History "Precise" location).
 *
 *   php scripts/build_tz_geo_areas.php <ADM2.geojson>
 *
 * Input: geoBoundaries gbOpen TZA ADM2, simplified geometry (170 districts, 2021,
 * Tanzania NBS / UN OCHA ROSA, CC BY 3.0 IGO):
 *   https://www.geoboundaries.org/api/current/gbOpen/TZA/ADM2/
 * The region of each district comes from the fixed list below (checked against
 * the system's own `districts` table), NOT from the geoBoundaries ADM1 file:
 * that file labels Geita as "Dodoma", five Mwanza districts (Mwanza city
 * included) as "Mtwara" and Igunga as "Shinyanga".
 * Output: district names tidied, region names as in the `regions` table,
 * coordinates rounded to 4 decimals (~11 m), a bounding box per district.
 * Run only when the boundaries change; the output file is committed.
 */
if (PHP_SAPI !== 'cli') exit;
$adm2 = $argv[1] ?? null;
if (!$adm2 || !is_file($adm2)) {
    fwrite(STDERR, "usage: php scripts/build_tz_geo_areas.php <ADM2.geojson>\n");
    exit(1);
}

// Region => its districts (names after tidying below). Every district must be listed once.
$regionOf = [];
foreach ([
    'Arusha' => ['Arusha', 'Arusha Urban', 'Karatu', 'Longido', 'Meru', 'Monduli', 'Ngorongoro'],
    'Dar es Salaam' => ['Ilala', 'Kinondoni', 'Temeke'],
    'Dodoma' => ['Bahi', 'Chamwino', 'Chemba', 'Dodoma Urban', 'Kondoa', 'Kongwa', 'Mpwapwa'],
    'Geita' => ['Bukombe', 'Chato', 'Geita', 'Mbogwe', 'Nyang\'hwale'],
    'Iringa' => ['Iringa', 'Iringa Urban', 'Kilolo', 'Mafinga Town', 'Mufindi'],
    'Kagera' => ['Biharamulo', 'Bukoba', 'Bukoba Urban', 'Karagwe', 'Kyerwa', 'Missenyi', 'Muleba', 'Ngara'],
    'Katavi' => ['Mlele', 'Mpanda', 'Mpanda Urban'],
    'Kigoma' => ['Buhigwe', 'Kakonko', 'Kasulu', 'Kasulu Town', 'Kibondo', 'Kigoma', 'Kigoma Urban', 'Uvinza'],
    'Kilimanjaro' => ['Hai', 'Moshi', 'Moshi Urban', 'Mwanga', 'Rombo', 'Same', 'Siha'],
    'Lindi' => ['Kilwa', 'Lindi', 'Lindi Urban', 'Liwale', 'Nachingwea', 'Ruangwa'],
    'Manyara' => ['Babati', 'Babati Urban', 'Hanang', 'Kiteto', 'Mbulu', 'Simanjiro'],
    'Mara' => ['Bunda', 'Butiama', 'Musoma', 'Musoma Urban', 'Rorya', 'Serengeti', 'Tarime'],
    'Mbeya' => ['Chunya', 'Kyela', 'Mbarali', 'Mbeya', 'Mbeya Urban', 'Rungwe'],
    'Mjini Magharibi' => ['Magharibi', 'Mjini'],
    'Morogoro' => ['Gairo', 'Kilombero', 'Kilosa', 'Morogoro', 'Morogoro Urban', 'Mvomero', 'Ulanga'],
    'Mtwara' => ['Masasi', 'Masasi Town', 'Mtwara', 'Mtwara Urban', 'Nanyumbu', 'Newala', 'Tandahimba'],
    'Mwanza' => ['Ilemela', 'Kwimba', 'Magu', 'Misungwi', 'Nyamagana', 'Sengerema', 'Ukerewe'],
    'Njombe' => ['Ludewa', 'Makambako Town', 'Makete', 'Njombe', 'Njombe Urban', 'Wanging\'ombe'],
    'Pemba North' => ['Micheweni', 'Wete'],
    'Pemba South' => ['Chake Chake', 'Mkoani'],
    'Pwani' => ['Bagamoyo', 'Kibaha', 'Kibaha Urban', 'Kisarawe', 'Mafia', 'Mkuranga', 'Rufiji'],
    'Rukwa' => ['Kalambo', 'Nkasi', 'Sumbawanga', 'Sumbawanga Urban'],
    'Ruvuma' => ['Mbinga', 'Namtumbo', 'Nyasa', 'Songea', 'Songea Urban', 'Tunduru'],
    'Shinyanga' => ['Kahama', 'Kahama Town', 'Kishapu', 'Shinyanga', 'Shinyanga Urban'],
    'Simiyu' => ['Bariadi', 'Busega', 'Itilima', 'Maswa', 'Meatu'],
    'Singida' => ['Ikungi', 'Iramba', 'Manyoni', 'Mkalama', 'Singida', 'Singida Urban'],
    'Songwe' => ['Ileje', 'Mbozi', 'Momba', 'Songwe', 'Tunduma'],
    'Tabora' => ['Igunga', 'Kaliua', 'Nzega', 'Sikonge', 'Tabora Urban', 'Urambo', 'Uyui'],
    'Tanga' => ['Handeni', 'Handeni Mji', 'Kilindi', 'Korogwe', 'Korogwe Town', 'Lushoto', 'Mkinga', 'Muheza', 'Pangani', 'Tanga Urban'],
    'Zanzibar North' => ['Kaskazini A', 'Kaskazini B'],
    'Zanzibar South' => ['Kati', 'Kusini'],
] as $region => $list) {
    foreach ($list as $d) $regionOf[$d] = $region;
}
$districtNames = [
    'Babati UrbanBabati Urban' => 'Babati Urban',
    'Butiam'                   => 'Butiama',
];
$tidyDistrict = function (string $n) use ($districtNames): string {
    $n = trim(preg_replace('/\s+/', ' ', $n));
    $n = $districtNames[$n] ?? $n;
    return preg_replace('/ Township Authority$/', ' Town', $n);
};

/** GeoJSON geometry => list of polygons, each a list of flat [lng,lat,...] rings, rounded. */
$polys = function (array $geom): array {
    $list = $geom['type'] === 'Polygon' ? [$geom['coordinates']] : ($geom['type'] === 'MultiPolygon' ? $geom['coordinates'] : []);
    $out = [];
    foreach ($list as $poly) {
        $rings = [];
        foreach ($poly as $ring) {
            $flat = [];
            foreach ($ring as $pt) { $flat[] = round((float)$pt[0], 4); $flat[] = round((float)$pt[1], 4); }
            if (count($flat) >= 8) $rings[] = $flat;
        }
        if ($rings) $out[] = $rings;
    }
    return $out;
};
$bbox = function (array $polys): array {
    $b = [INF, INF, -INF, -INF];   // minLng, minLat, maxLng, maxLat
    foreach ($polys as $p) {
        $r = $p[0];
        for ($i = 0, $n = count($r); $i < $n; $i += 2) {
            $b[0] = min($b[0], $r[$i]); $b[2] = max($b[2], $r[$i]);
            $b[1] = min($b[1], $r[$i + 1]); $b[3] = max($b[3], $r[$i + 1]);
        }
    }
    return $b;
};

$districts = []; $unmapped = [];
foreach (json_decode(file_get_contents($adm2), true)['features'] as $f) {
    $name = $tidyDistrict($f['properties']['shapeName']);
    if (!isset($regionOf[$name])) { $unmapped[] = $name; continue; }
    $p = $polys($f['geometry']);
    $districts[] = ['name' => $name, 'region' => $regionOf[$name], 'bbox' => $bbox($p), 'polys' => $p];
}
if ($unmapped) {
    fwrite(STDERR, "No region listed for: " . implode(', ', $unmapped) . "\n");
    exit(1);
}

$out = [
    'source'    => 'geoBoundaries gbOpen TZA ADM2 2021 (Tanzania NBS / UN OCHA ROSA, CC BY 3.0 IGO), simplified; regions per district from the regions/districts tables',
    'country'   => 'Tanzania',
    'districts' => $districts,
];
$dir = __DIR__ . '/../data/geo';
if (!is_dir($dir)) mkdir($dir, 0775, true);
file_put_contents("$dir/tz_admin_areas.json", json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
echo count(array_unique(array_column($districts, 'region'))) . " regions, " . count($districts) . " districts; "
   . round(filesize("$dir/tz_admin_areas.json") / 1024) . " KB\n";
