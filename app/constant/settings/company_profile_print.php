<?php
/**
 * Printed Company Profile — app/constant/settings/company_profile_print.php
 *
 * Admin only. Available only when Projects is usable (superadmin grant AND the
 * company's own setting) and at least one project is registered — see
 * core/company_profile_print.php. One flowing A4/Letter document: every empty
 * field, list or section is left out and the pages close up (no blank lines,
 * no empty headings, no empty pages). Opened from Company Profile › Print.
 */
// scope-audit: skip — admin-only printout; admins see every project by design.
ob_start();
require_once __DIR__ . '/../../../roots.php';
require_once __DIR__ . '/../../../includes/config.php';
require_once __DIR__ . '/../../../core/permissions.php';
require_once __DIR__ . '/../../../core/company_profile_print.php';

autoEnforcePermission('company_profile');
if (!isAdmin()) {
    header('Location: ' . getUrl('unauthorized'));
    exit;
}
global $pdo;
if (!cppPrintAvailable($pdo)) {
    header('Location: ' . getUrl('company_profile'));
    exit;
}

$opt  = cppParseOptions($_GET);
$on   = $opt['sections'];
$S    = cppSettings($pdo);
$cur  = bmsCompanyCurrency();
$e    = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$d    = fn($v) => $v ? date('d M Y', strtotime($v)) : '';
$m    = fn($v) => number_format((float)$v, 0);
$short = function ($v) { $v = (float)$v; return $v >= 1e9 ? number_format($v / 1e9, 2) . ' B' : ($v >= 1e6 ? number_format($v / 1e6, 1) . ' M' : number_format($v, 0)); };

$company = $S['company_name'] !== '' ? $S['company_name'] : t('Company Profile');
$projects  = cppProjects($pdo, !empty($on['onhold']));
$completed = array_values(array_filter($projects, fn($p) => $p['status'] === 'completed'));
$current   = array_values(array_filter($projects, fn($p) => $p['status'] !== 'completed'));
$staff     = (!empty($on['staff']) && tenantFeatureEnabled('hr')) ? cppKeyStaff($pdo) : [];
$equipment = !empty($on['equipment']) ? cppEquipment($pdo) : [];

// Totals over the projects this printout lists (amounts in the company currency only).
$valueOf = fn($p) => (strtoupper((string)($p['budget_currency'] ?: $cur)) === $cur) ? (float)$p['contract_sum'] : 0.0;
$total   = array_sum(array_map($valueOf, $projects));
$clients = [];
foreach ($projects as $p) {
    $c = trim((string)$p['client']);
    if ($c === '') continue;
    $clients[$c] ??= ['n' => 0, 'value' => 0.0, 'years' => []];
    $clients[$c]['n']++;
    $clients[$c]['value'] += $valueOf($p);
    if ($p['start_date']) $clients[$c]['years'][] = (int)substr($p['start_date'], 0, 4);
}
uasort($clients, fn($a, $b) => [$b['n'], $b['value']] <=> [$a['n'], $a['value']]);

$firstYear = (int)$S['company_year_founded'];
if (!$firstYear) {
    $starts = array_filter(array_map(fn($p) => (int)substr((string)$p['start_date'], 0, 4), $projects));
    $firstYear = $starts ? min($starts) : 0;
}
$years = $firstYear ? max(0, (int)date('Y') - $firstYear) : 0;   // 0 = tile left out

$disc = [];
foreach ($projects as $p) {
    $k = $p['discipline_label'] !== '' ? $p['discipline_label'] : t('Other');
    $disc[$k] ??= ['n' => 0, 'done' => 0, 'cur' => 0, 'value' => 0.0];
    $disc[$k]['n']++;
    $disc[$k][$p['status'] === 'completed' ? 'done' : 'cur']++;
    $disc[$k]['value'] += $valueOf($p);
}
uasort($disc, fn($a, $b) => $b['value'] <=> $a['value']);
$perYear = [];
foreach ($projects as $p) if ($p['start_date']) { $y = (int)substr($p['start_date'], 0, 4); $perYear[$y] = ($perYear[$y] ?? 0) + 1; }
ksort($perYear);

// Company information rows — only what is filled in.
$info = array_filter([
    t('Registered name')  => $S['company_name'],
    t('Registration no.') => $S['company_registration_no'],
    t('Year founded')     => $S['company_year_founded'],
    t('TIN')              => $S['company_tin'],
    t('VRN')              => $S['company_vrn'],
    t('Phone')            => $S['company_phone'],
    t('Email')            => $S['company_email'],
    t('Website')          => $S['company_website'],
    t('Postal address')   => $S['company_postal_address'],
    t('Physical address') => $S['company_physical_address'],
], fn($v) => trim((string)$v) !== '');

// QR code to the website (drawn on the server, no network).
$qr = '';
if ($S['company_website'] !== '') {
    $url = preg_match('~^https?://~i', $S['company_website']) ? $S['company_website'] : 'https://' . $S['company_website'];
    require_once ROOT_DIR . '/TCPDF/tcpdf_barcodes_2d.php';
    $svg = (new TCPDF2DBarcode($url, 'QRCODE,M'))->getBarcodeSVGcode(1, 1, '#1A1F29');
    if (preg_match('~<svg width="([\d.]+)" height="([\d.]+)"~', $svg, $mm)) {
        $svg = preg_replace('~^.*?(<svg )~s', '$1', $svg);
        $svg = preg_replace('~<svg width="[\d.]+" height="[\d.]+"~', '<svg viewBox="0 0 ' . $mm[1] . ' ' . $mm[2] . '" width="84" height="84" role="img" aria-label="' . $e(t('QR code to the company website')) . '" shape-rendering="crispEdges"', $svg, 1);
        $qr = preg_replace('~<desc>.*?</desc>~s', '', $svg);
    }
}

require_once ROOT_DIR . '/core/code_generator.php';
$prefix = companyCodePrefix($pdo);
$docNo  = ($prefix !== '' ? $prefix . '-' : '') . 'CP-' . date('Y-m');
$logo   = ($S['company_logo'] !== '' && is_file(ROOT_DIR . '/' . ltrim($S['company_logo'], '/'))) ? getUrl($S['company_logo']) : '';

// The standard print footer (includes/print_footer_html.php + print_footer_css.php,
// as on Sales and Procurement prints): same wording, 7px, centred, grey top rule,
// dark first line with the name and role in bold, blue bold "Powered By" line.
// Printed in the page's bottom margin, not position:fixed: a fixed footer lands
// mid-page in a multi-page document whose cover has different margins, covering
// tables and headings. A margin box takes one colour, so the two-colour footer is
// drawn as a small SVG image there. The cover keeps it as HTML (.cover .foot).
$printed_by = trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? ''));
if ($printed_by === '') $printed_by = $_SESSION['username'] ?? 'System';
$printed_role = $_SESSION['user_role'] ?? $_SESSION['role'] ?? 'User';
$printed_at   = date('d M, Y') . ' at ' . date('H:i:s');
$fpBy    = t('This document was Printed by') . ' ';
$fpName  = caseFormat($printed_by);
$fpRole  = ucfirst((string)$printed_role);
$fpOn    = ' on ' . $printed_at;
$brandLine = t('Powered By BJP Technologies') . ' © ' . date('Y') . t(', All Rights Reserved');
$footerSvg = function (float $widthMm) use ($fpBy, $fpName, $fpRole, $fpOn, $brandLine): string {
    $x = fn($v) => htmlspecialchars((string)$v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $w = round($widthMm * 96 / 25.4, 1);
    $c = round($w / 2, 1);
    $font = "font-family=\"'Segoe UI', Tahoma, Geneva, Verdana, sans-serif\" font-size=\"7\" text-anchor=\"middle\"";
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' . $w . '" height="17" viewBox="0 0 ' . $w . ' 17">'
         . '<line x1="0" y1="0.5" x2="' . $w . '" y2="0.5" stroke="#dee2e6" stroke-width="1"/>'
         // One line (2026-12-22): printed-by and brand side by side, not stacked.
         . '<text x="' . $c . '" y="12" ' . $font . ' fill="#2c3e50">' . $x($fpBy)
         . '<tspan font-weight="700">' . $x($fpName) . '</tspan> — <tspan font-weight="700">' . $x($fpRole) . '</tspan>' . $x($fpOn)
         . '<tspan fill="#adb5bd" dx="5">|</tspan>'
         . '<tspan font-weight="600" fill="#3498db" dx="5">' . $x($brandLine) . '</tspan></text>'
         . '</svg>';
    return 'url("data:image/svg+xml,' . rawurlencode($svg) . '")';
};

$showWho      = $S['company_about'] !== '' || $S['company_mission'] !== '' || $S['company_vision'] !== '' || $S['company_core_values'];
$showCompany  = !empty($on['company']) && ($info || $S['company_licences']);
$showBank     = !empty($on['bank']) && $S['company_bank_accounts'];
$showServices = !empty($on['services']) && ($S['company_services'] || $projects);
$showStaff    = (bool)$staff;
$showEquip    = (bool)$equipment;
$showDone     = !empty($on['completed']) && $completed;
$showCurrent  = !empty($on['current']) && $current;
$showClients  = !empty($on['clients']) && $clients;

$paperH = $opt['paper'] === 'letter' ? '279.4mm' : '297mm';
$paperW = $opt['paper'] === 'letter' ? '215.9mm' : '210mm';
$cssStr = fn($s) => '"' . str_replace(['\\', '"', "\n"], ['\\\\', '\\"', ' '], $s) . '"';

?>
<!DOCTYPE html>
<html lang="<?= $e(function_exists('currentLang') ? currentLang() : 'en') ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $e($company) ?> — <?= $e(t('Company Profile')) ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Source+Serif+4:opsz,wght@8..60,600;8..60,700&display=swap" rel="stylesheet">
<style>
    :root { --navy: #1F3A5F; --gold: #E8B54A; --goldt: #9A6B12; --green: #1E6B45; --muted: #4A5363; --line: #E3E7ED; --soft: #F4F6F9; }
    @page {
        size: <?= $opt['paper'] === 'letter' ? 'letter' : 'A4' ?>;
        margin: 16mm 15mm 18mm;
        @top-left    { content: <?= $cssStr($company) ?>; font: 700 9pt Inter, Arial, sans-serif; color: #1F3A5F; }
        @top-right   { content: <?= $cssStr(t('Company Profile')) ?> "  ·  " <?= $cssStr(t('Page')) ?> " " counter(page) " " <?= $cssStr(t('of')) ?> " " counter(pages); font: 600 8pt Inter, Arial, sans-serif; color: #9A6B12; letter-spacing: .08em; text-transform: uppercase; }
        @bottom-center { content: <?= $footerSvg($opt['paper'] === 'letter' ? 185.9 : 180) ?>; vertical-align: bottom; text-align: center; padding-bottom: 6mm; }
    }
    @page :first { margin: 0; @top-left { content: none; } @top-right { content: none; } @bottom-center { content: none; } }
    * { box-sizing: border-box; }
    html, body { margin: 0; background: #fff; }
    body { font-family: Inter, "Segoe UI", Arial, sans-serif; color: #1A1F29; font-size: 10pt; line-height: 1.5; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    .serif { font-family: "Source Serif 4", Georgia, serif; }
    .k { color: var(--muted); }
    h2 { font-family: "Source Serif 4", Georgia, serif; color: var(--navy); font-size: 18pt; margin: 22px 0 8px; break-after: avoid; page-break-after: avoid; }
    h3 { font-family: "Source Serif 4", Georgia, serif; color: var(--navy); font-size: 13pt; margin: 16px 0 6px; break-after: avoid; page-break-after: avoid; }
    .sub { margin: -4px 0 10px; color: var(--muted); font-size: 9.5pt; }
    .section { break-inside: auto; }
    .grid { display: grid; gap: 10px; }
    .g2 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .g3 { grid-template-columns: repeat(3, minmax(0, 1fr)); }
    .g4 { grid-template-columns: repeat(4, minmax(0, 1fr)); }
    .card { border: 1px solid #D9DEE6; border-radius: 8px; padding: 9px 11px; break-inside: avoid; page-break-inside: avoid; }
    .card b { color: var(--navy); }
    .stat { background: var(--soft); border-radius: 8px; padding: 9px 11px; break-inside: avoid; }
    .stat .n { font-size: 15pt; font-weight: 700; color: var(--navy); }
    .stat .l { font-size: 8.5pt; color: var(--muted); }
    .navybox { background: var(--navy); color: #fff; border-radius: 10px; padding: 14px 16px; break-inside: avoid; }
    .navybox .cap { font-size: 8pt; letter-spacing: .1em; text-transform: uppercase; font-weight: 700; color: var(--gold); }
    .navybox p { margin: 6px 0 0; font-family: "Source Serif 4", Georgia, serif; font-size: 12pt; line-height: 1.4; }
    .kv { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); column-gap: 24px; }
    .kv div { display: flex; gap: 10px; padding: 5px 0; border-bottom: 1px solid var(--line); break-inside: avoid; }
    .kv span:first-child { width: 120px; flex: none; color: var(--muted); }
    .kv span:last-child { font-weight: 600; }
    table.t { width: 100%; border-collapse: collapse; font-size: 9pt; line-height: 1.4; }
    table.t th { background: var(--navy); color: #fff; text-align: left; font-weight: 600; padding: 6px; }
    table.t td { padding: 6px; vertical-align: top; border-bottom: 1px solid var(--line); }
    table.t tr { break-inside: avoid; page-break-inside: avoid; }
    table.t thead { display: table-header-group; }
    .r { text-align: right; }
    .bar { height: 5px; background: var(--line); border-radius: 3px; flex: 1; }
    .bar i { display: block; height: 5px; border-radius: 3px; background: #C98A12; }
    .chart { display: flex; gap: 6px; align-items: flex-end; border-bottom: 1px solid #9AA3B2; height: 110px; break-inside: avoid; }
    .chart div { flex: 1; display: flex; flex-direction: column; align-items: center; justify-content: flex-end; gap: 3px; height: 100%; font-size: 8pt; }
    .chart s { display: block; width: 100%; max-width: 26px; background: var(--navy); border-radius: 2px 2px 0 0; text-decoration: none; }
    .sign { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 36px; margin-top: 26px; break-inside: avoid; }
    .sign div > div:first-child { height: 46px; border-bottom: 1px solid #1A1F29; }
    /* Org chart (key staff) */
    .org { break-inside: avoid; page-break-inside: avoid; margin: 4px 0 14px; }
    .org ul { display: flex; justify-content: center; margin: 0; padding: 14px 0 0; position: relative; }
    .org > ul { padding-top: 0; }
    .org li { list-style: none; position: relative; padding: 14px 4px 0; flex: 1 1 0; min-width: 0; max-width: 200px; text-align: center; }
    .org li::before, .org li::after { content: ''; position: absolute; top: 0; right: 50%; width: 50%; height: 14px; border-top: 1.5px solid #9AA3B2; }
    .org li::after { right: auto; left: 50%; border-left: 1.5px solid #9AA3B2; }
    .org li:only-child::before, .org li:only-child::after { display: none; }
    .org li:only-child { padding-top: 0; }
    .org li:first-child::before, .org li:last-child::after { border: 0 none; }
    .org li:last-child::before { border-right: 1.5px solid #9AA3B2; }
    .org ul ul::before { content: ''; position: absolute; top: 0; left: 50%; height: 14px; border-left: 1.5px solid #9AA3B2; }
    .org .box { display: inline-block; width: 100%; border: 1px solid var(--navy); border-radius: 6px; padding: 5px 6px; background: #fff; font-size: 8.5pt; line-height: 1.3; }
    .org > ul > li > .box { background: var(--navy); color: #fff; }
    .org > ul > li > .box .k { color: #D6DEEA; }
    /* Cover: exactly one sheet */
    .cover { height: <?= $paperH ?>; width: <?= $paperW ?>; display: flex; flex-direction: column; break-after: page; page-break-after: always; overflow: hidden; }
    .cover .top { background: var(--navy); color: #fff; padding: 22mm 18mm 18mm; height: 57%; display: flex; flex-direction: column; }
    .cover .logo { width: 34mm; height: 34mm; background: #fff; border-radius: 10px; display: flex; align-items: center; justify-content: center; padding: 4mm; }
    .cover .logo img { max-width: 100%; max-height: 100%; }
    .cover h1 { font-family: "Source Serif 4", Georgia, serif; font-size: 34pt; line-height: 1.08; margin: 0; }
    .cover .body { padding: 12mm 18mm 0; display: flex; flex-direction: column; gap: 9mm; }
    .cover .stats .n { font-family: "Source Serif 4", Georgia, serif; font-size: 22pt; }
    .cover .foot { margin-top: auto; padding: 0 18mm 9mm; text-align: center; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; font-size: 7px; line-height: 1; color: #2c3e50; border-top: 1px solid #dee2e6; margin-left: 18mm; margin-right: 18mm; padding-left: 0; padding-right: 0; padding-top: 2mm; }
    .cover .foot > div + div { margin-top: 1px; }
    .cover .foot .brand { color: #3498db; font-weight: 600; }
    .cover .foot { white-space: nowrap; }
    .cover .foot .sep { color: #adb5bd; margin: 0 5px; }
    .closing { break-inside: avoid; page-break-inside: avoid; }
    .toolbar { position: sticky; top: 0; background: #F4F6F9; border-bottom: 1px solid #D9DEE6; padding: 10px 16px; display: flex; gap: 8px; justify-content: flex-end; z-index: 10; }
    .toolbar a, .toolbar button { font: 600 13px Inter, Arial, sans-serif; border-radius: 6px; padding: 9px 16px; cursor: pointer; text-decoration: none; }
    .toolbar button { background: #0D6EFD; color: #fff; border: 0; }
    .toolbar a { background: #fff; color: #495057; border: 1px solid #ADB5BD; }
    @media screen {
        body { background: #E9ECEF; }
        .sheet { width: <?= $paperW ?>; margin: 16px auto; background: #fff; box-shadow: 0 2px 14px rgba(0,0,0,.12); }
        .flow { padding: 14mm 15mm 10mm; }
    }
    @media print { .toolbar { display: none !important; } .sheet { margin: 0; } }
</style>
</head>
<body>
<div class="toolbar">
    <a href="<?= $e(getUrl('company_profile')) ?>"><?= $e(t('Back')) ?></a>
    <button type="button" onclick="window.print()"><?= $e(t('Print / Save as PDF')) ?></button>
</div>

<div class="sheet">
<!-- ═════ COVER ═════ -->
<section class="cover">
    <div class="top">
        <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 16px">
            <?php if ($logo): ?><div class="logo"><img src="<?= $e($logo) ?>" alt="<?= $e($company) ?>"></div><?php else: ?><div></div><?php endif; ?>
            <div style="text-align: right; font-size: 8.5pt; line-height: 1.7; color: #D6DEEA">
                <div style="letter-spacing: .12em; text-transform: uppercase; font-weight: 600; color: var(--gold)"><?= $e(t('Company Profile')) ?></div>
                <div><?= $e(t('Edition')) ?> <?= $e(date('F Y')) ?></div>
                <div><?= $e(t('Doc. no.')) ?> <?= $e($docNo) ?></div>
            </div>
        </div>
        <div style="margin-top: auto; display: flex; flex-direction: column; gap: 12px">
            <div style="width: 48px; height: 4px; background: var(--gold)"></div>
            <h1><?= $e($company) ?></h1>
            <?php if ($S['company_tagline'] !== ''): ?><p style="margin: 0; font-size: 13pt; color: #D6DEEA; max-width: 150mm"><?= $e($S['company_tagline']) ?></p><?php endif; ?>
        </div>
    </div>
    <div class="body">
        <?php
        $coverStats = array_filter([
            [$years, $years === 1 ? t('Year of experience') : t('Years of experience')],
            [count($projects), t('Projects carried out')],
            [count($clients), t('Clients served')],
            [$total > 0 ? $short($total) : 0, $cur . ' ' . t('contract value')],
        ], fn($x) => !empty($x[0]));
        if ($coverStats): ?>
        <div class="grid stats" style="grid-template-columns: repeat(<?= count($coverStats) ?>, minmax(0, 1fr))">
            <?php foreach ($coverStats as [$n, $l]): ?>
            <div class="card"><div class="n serif" style="font-weight: 700; color: var(--navy)"><?= $e($n) ?></div><div class="k" style="font-size: 8.5pt"><?= $e($l) ?></div></div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <?php if ($qr): ?>
        <div style="display: flex; justify-content: flex-end">
            <div style="text-align: center; flex: none"><?= $qr ?><div class="k" style="font-size: 8pt"><?= $e(t('Scan to visit')) ?></div></div>
        </div>
        <?php endif; ?>
    </div>
    <div class="foot"><span><?= $e($fpBy) ?><strong><?= $e($fpName) ?></strong> — <strong><?= $e($fpRole) ?></strong><?= $e($fpOn) ?></span><span class="sep">|</span><span class="brand"><?= $e($brandLine) ?></span></div>
</section>

<div class="flow">

<?php if ($showWho): ?>
<!-- ═════ WHO WE ARE ═════ -->
<div class="section">
    <h2 style="margin-top: 0"><?= $e(t('Who we are')) ?></h2>
    <?php if ($S['company_about'] !== ''): ?><p style="margin: 0 0 12px; font-size: 10.5pt; line-height: 1.65; white-space: pre-line"><?= $e($S['company_about']) ?></p><?php endif; ?>
    <?php $mv = array_filter([t('Our mission') => $S['company_mission'], t('Our vision') => $S['company_vision']]); if ($mv): ?>
    <div class="grid <?= count($mv) > 1 ? 'g2' : '' ?>" style="margin-bottom: 4px">
        <?php foreach ($mv as $cap => $txt): ?><div class="navybox"><div class="cap"><?= $e($cap) ?></div><p><?= $e($txt) ?></p></div><?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php if ($S['company_core_values']): ?>
    <h3><?= $e(t('Core values')) ?></h3>
    <div class="grid g2">
        <?php foreach ($S['company_core_values'] as $v): ?><div class="card"><b><?= $e($v['title']) ?></b><?php if ($v['text'] !== ''): ?><div style="font-size: 9pt; margin-top: 2px"><?= $e($v['text']) ?></div><?php endif; ?></div><?php endforeach; ?>
    </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php if ($showCompany || $showBank): ?>
<!-- ═════ COMPANY INFORMATION ═════ -->
<div class="section">
    <?php if ($showCompany && $info): ?>
    <h2><?= $e(t('Company information')) ?></h2>
    <div class="kv"><?php foreach ($info as $l => $v): ?><div><span><?= $e($l) ?></span><span><?= $e($v) ?></span></div><?php endforeach; ?></div>
    <?php endif; ?>
    <?php if ($showCompany && $S['company_licences']): ?>
    <h3><?= $e(t('Licences & registrations')) ?></h3>
    <table class="t">
        <thead><tr><th><?= $e(t('Body')) ?></th><th><?= $e(t('Category / class')) ?></th><th><?= $e(t('Number')) ?></th><th><?= $e(t('Valid until')) ?></th></tr></thead>
        <tbody><?php foreach ($S['company_licences'] as $l): ?><tr><td><?= $e($l['body']) ?></td><td><?= $e($l['category']) ?></td><td><?= $e($l['number']) ?></td><td><?= $e($l['valid_until'] !== '' && strtotime($l['valid_until']) ? $d($l['valid_until']) : $l['valid_until']) ?></td></tr><?php endforeach; ?></tbody>
    </table>
    <?php endif; ?>
    <?php if ($showBank): ?>
    <h3><?= $e(t('Bank details')) ?></h3>
    <div class="grid g2">
        <?php foreach ($S['company_bank_accounts'] as $b): ?>
        <div class="card" style="font-size: 9pt; line-height: 1.7">
            <b style="font-size: 10.5pt"><?= $e($b['bank']) ?></b>
            <?php foreach ([t('Account name') => $b['account_name'] !== '' ? $b['account_name'] : $S['company_name'], t('Account no.') => $b['account_no'], t('Branch') => $b['branch'], t('SWIFT') => $b['swift']] as $l => $v): if (trim((string)$v) === '') continue; ?>
            <div><span class="k"><?= $e($l) ?></span> <?= $l === t('Account no.') ? '<b>' . $e($v) . '</b>' : $e($v) ?></div>
            <?php endforeach; ?>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php if ($showServices): ?>
<!-- ═════ SERVICES & EXPERIENCE ═════ -->
<div class="section">
    <?php if ($S['company_services']): ?>
    <h2><?= $e(t('Our services')) ?></h2>
    <div class="grid g3">
        <?php foreach ($S['company_services'] as $sv): ?><div class="card"><b><?= $e($sv['name']) ?></b><?php if ($sv['description'] !== ''): ?><div style="font-size: 8.5pt; margin-top: 2px"><?= $e($sv['description']) ?></div><?php endif; ?></div><?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php if ($projects): ?>
    <h<?= $S['company_services'] ? '3' : '2' ?>><?= $e(t('Experience at a glance')) ?></h<?= $S['company_services'] ? '3' : '2' ?>>
    <div class="grid g4" style="margin-bottom: 10px">
        <div class="stat"><div class="n"><?= count($projects) ?></div><div class="l"><?= $e(t('Projects')) ?></div></div>
        <div class="stat"><div class="n" style="color: var(--green)"><?= count($completed) ?></div><div class="l"><?= $e(t('Completed')) ?></div></div>
        <div class="stat"><div class="n" style="color: var(--goldt)"><?= count($current) ?></div><div class="l"><?= $e(t('In progress')) ?></div></div>
        <div class="stat"><div class="n"><?= $e($short($total)) ?></div><div class="l"><?= $e(t('Contract value')) ?> (<?= $e($cur) ?>)</div></div>
    </div>
    <?php if (count($disc) > 1 || array_key_first($disc) !== t('Other')): ?>
    <table class="t" style="margin-bottom: 12px">
        <thead><tr><th><?= $e(t('Discipline')) ?></th><th class="r"><?= $e(t('Projects')) ?></th><th class="r"><?= $e(t('Completed')) ?></th><th class="r"><?= $e(t('In progress')) ?></th><th class="r"><?= $e(t('Contract value')) ?> (<?= $e($cur) ?>)</th></tr></thead>
        <tbody>
        <?php foreach ($disc as $k => $r): ?><tr><td><?= $e($k) ?></td><td class="r"><?= $r['n'] ?></td><td class="r"><?= $r['done'] ?></td><td class="r"><?= $r['cur'] ?></td><td class="r"><?= $m($r['value']) ?></td></tr><?php endforeach; ?>
        <tr style="font-weight: 700; background: var(--soft)"><td><?= $e(t('Total')) ?></td><td class="r"><?= count($projects) ?></td><td class="r"><?= count($completed) ?></td><td class="r"><?= count($current) ?></td><td class="r"><?= $m($total) ?></td></tr>
        </tbody>
    </table>
    <?php endif; ?>
    <?php if (count($perYear) > 1): $mx = max($perYear); $y0 = min(array_keys($perYear)); $y1 = (int)date('Y'); ?>
    <div style="font-weight: 600; color: var(--navy); font-size: 9.5pt; margin-bottom: 6px; break-after: avoid"><?= $e(t('Projects started per year')) ?></div>
    <div class="chart">
        <?php for ($y = $y0; $y <= $y1; $y++): $n = $perYear[$y] ?? 0; ?>
        <div><span style="font-weight: 600"><?= $n ?: '' ?></span><s style="height: <?= $n ? max(3, round(78 * $n / $mx)) : 0 ?>px"></s><span class="k"><?= substr((string)$y, 2) ?></span></div>
        <?php endfor; ?>
    </div>
    <?php endif; ?>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php if ($showStaff): $hc = cppHeadcount($pdo); ?>
<!-- ═════ MANAGEMENT & KEY STAFF ═════ -->
<div class="section">
    <h2><?= $e(t('Management & key staff')) ?></h2>
    <?php if ($hc['employees'] > 0): ?>
    <p class="sub"><?= $e($hc['departments'] > 1
        ? strtr(t('{n} employees across {d} departments.'), ['{n}' => $hc['employees'], '{d}' => $hc['departments']])
        : strtr(t('{n} employees.'), ['{n}' => $hc['employees']])) ?></p>
    <?php endif; ?>
    <?php
    if (count($staff) > 1) {
        $byId = [];
        foreach ($staff as $s) $byId[(int)$s['employee_id']] = $s;
        $managerOf = $pdo->query("SELECT employee_id, reporting_to_id FROM employees WHERE reporting_to_id IS NOT NULL")->fetchAll(PDO::FETCH_KEY_PAIR);
        $tree = cppOrgTree(array_keys($byId), $managerOf);
        $draw = function (array $nodes) use (&$draw, $byId, $e) {
            $h = '<ul>';
            foreach ($nodes as $n) {
                $s = $byId[$n['id']];
                $h .= '<li><div class="box"><b>' . $e(caseFormat($s['name'], '')) . '</b>'
                    . ($s['position'] ? '<div class="k">' . $e($s['position']) . '</div>' : '') . '</div>'
                    . ($n['children'] ? $draw($n['children']) : '') . '</li>';
            }
            return $h . '</ul>';
        };
        // A chart only helps when someone reports to someone else on the list.
        $hasLinks = count($tree) < count($staff);
        if ($hasLinks) echo '<div class="org">' . $draw($tree) . '</div>';
    }
    $hasQual = array_filter($staff, fn($s) => trim((string)$s['qualification']) !== '');
    $hasYrs  = array_filter($staff, fn($s) => $s['years_experience'] !== null && $s['years_experience'] !== '');
    $hasReg  = array_filter($staff, fn($s) => trim((string)$s['professional_reg']) !== '');
    ?>
    <table class="t">
        <thead><tr><th><?= $e(t('Name & position')) ?></th><?php if ($hasQual): ?><th><?= $e(t('Qualification')) ?></th><?php endif; ?><?php if ($hasYrs): ?><th class="r"><?= $e(t('Experience')) ?></th><?php endif; ?><?php if ($hasReg): ?><th><?= $e(t('Professional reg.')) ?></th><?php endif; ?></tr></thead>
        <tbody>
        <?php foreach ($staff as $s): ?>
        <tr>
            <td><b><?= $e(caseFormat($s['name'], '')) ?></b><?php if ($s['position']): ?><br><span class="k"><?= $e($s['position']) ?></span><?php endif; ?></td>
            <?php if ($hasQual): ?><td><?= $e($s['qualification']) ?></td><?php endif; ?>
            <?php if ($hasYrs): ?><td class="r"><?= ($s['years_experience'] !== null && $s['years_experience'] !== '') ? $e($s['years_experience'] . ' ' . t('yrs')) : '' ?></td><?php endif; ?>
            <?php if ($hasReg): ?><td><?= $e($s['professional_reg']) ?></td><?php endif; ?>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>

<?php if ($showEquip): ?>
<!-- ═════ MAJOR EQUIPMENT ═════ -->
<div class="section">
    <h2><?= $e(t('Major equipment')) ?></h2>
    <p class="sub"><?= $e(t('Owned equipment from the company asset register.')) ?></p>
    <?php
    $cats = [];
    foreach ($equipment as $q) { $c = $q['category'] ?: t('Other'); $cats[$c] = ($cats[$c] ?? 0) + (int)$q['qty']; }
    arsort($cats);
    $tiles = array_slice($cats, 0, 3, true);
    ?>
    <div class="grid" style="grid-template-columns: repeat(<?= count($tiles) + 1 ?>, minmax(0, 1fr)); margin-bottom: 10px">
        <div class="stat"><div class="n"><?= array_sum($cats) ?></div><div class="l"><?= $e(t('Major items')) ?></div></div>
        <?php foreach ($tiles as $c => $n): ?><div class="stat"><div class="n"><?= $n ?></div><div class="l"><?= $e($c) ?></div></div><?php endforeach; ?>
    </div>
    <?php $hasMake = array_filter($equipment, fn($q) => $q['make']); $hasCond = array_filter($equipment, fn($q) => $q['conditions']); ?>
    <table class="t">
        <thead><tr><th><?= $e(t('Item')) ?></th><th><?= $e(t('Category')) ?></th><?php if ($hasMake): ?><th><?= $e(t('Make / model')) ?></th><?php endif; ?><th class="r"><?= $e(t('Qty')) ?></th><th><?= $e(t('Ownership')) ?></th><?php if ($hasCond): ?><th><?= $e(t('Condition')) ?></th><?php endif; ?></tr></thead>
        <tbody>
        <?php foreach ($equipment as $q): ?>
        <tr><td><b><?= $e($q['item']) ?></b></td><td><?= $e($q['category'] ?: t('Other')) ?></td><?php if ($hasMake): ?><td><?= $e($q['make']) ?></td><?php endif; ?><td class="r"><?= (int)$q['qty'] ?></td><td><?= $e(t('Owned')) ?></td><?php if ($hasCond): ?><td><?= $e(implode(', ', array_map(fn($c) => t(ucfirst($c === 'eol' ? 'End of life' : $c)), array_filter(explode(', ', (string)$q['conditions']))))) ?></td><?php endif; ?></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>

<?php if ($showDone): ?>
<!-- ═════ COMPLETED PROJECTS ═════ -->
<div class="section">
    <h2><?= $e(t('Completed projects')) ?></h2>
    <p class="sub"><?= $e(strtr(t('All {n} completed projects, newest first.'), ['{n}' => count($completed)])) ?></p>
    <table class="t">
        <thead><tr><th style="width: 16px">#</th><th><?= $e(t('Project & client')) ?></th><th style="width: 92px"><?= $e(t('Discipline · role')) ?></th><th class="r" style="width: 96px"><?= $e(t('Value')) ?> (<?= $e($cur) ?>)</th><th style="width: 100px"><?= $e(t('Period')) ?></th><th style="width: 70px"><?= $e(t('Duration')) ?></th></tr></thead>
        <tbody>
        <?php foreach ($completed as $i => $p): $mo = cppMonths($p['start_date'], $p['deadline']); $pc = strtoupper((string)($p['budget_currency'] ?: $cur)); ?>
        <tr>
            <td><?= $i + 1 ?></td>
            <td><b><?= $e($p['project_name']) ?></b><?php if ($p['client'] !== null && $p['client'] !== ''): ?><br><span class="k"><?= $e($p['client']) ?></span><?php endif; ?></td>
            <td><?= $e($p['discipline_label']) ?><?php if ($p['role_label'] !== ''): ?><br><span class="k"><?= $e($p['role_label']) ?></span><?php endif; ?></td>
            <td class="r"><?= (float)$p['contract_sum'] > 0 ? ($pc !== $cur ? $e($pc) . ' ' : '') . $m($p['contract_sum']) : '' ?><?php if ($p['contract_number']): ?><br><span class="k"><?= $e($p['contract_number']) ?></span><?php endif; ?></td>
            <td><?= $e($d($p['start_date'])) ?><?php if ($p['deadline']): ?><br><span class="k">→ <?= $e($d($p['deadline'])) ?></span><?php endif; ?></td>
            <td><?= $mo ? $e($mo . ' ' . ($mo === 1 ? t('month') : t('months'))) . '<br>' : '' ?><span style="color: var(--green); font-weight: 600"><?= $e(t('Completed')) ?></span></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>

<?php if ($showCurrent): ?>
<!-- ═════ CURRENT PROJECTS ═════ -->
<div class="section">
    <h2><?= $e(t('Current projects')) ?></h2>
    <p class="sub"><?= $e(t("Percentages are each project's Overall Progress from its reports.")) ?></p>
    <?php $hasMgr = array_filter($current, fn($p) => trim((string)$p['project_manager']) !== ''); ?>
    <table class="t">
        <thead><tr><th style="width: 30px"><?= $e(t('S/No')) ?></th><th><?= $e(t('Project & client')) ?></th><th style="width: 92px"><?= $e(t('Discipline · role')) ?></th><th class="r" style="width: 96px"><?= $e(t('Value')) ?> (<?= $e($cur) ?>)</th><th style="width: 100px"><?= $e(t('Period')) ?></th><?php if ($hasMgr): ?><th style="width: 84px"><?= $e(t('Manager')) ?></th><?php endif; ?><th style="width: 74px"><?= $e(t('Progress')) ?></th></tr></thead>
        <tbody>
        <?php foreach ($current as $i => $p): $hold = $p['status'] === 'on_hold'; $pc = strtoupper((string)($p['budget_currency'] ?: $cur)); ?>
        <tr>
            <td><?= $i + 1 ?></td>
            <td><b><?= $e($p['project_name']) ?></b><?php if ($p['client']): ?><br><span class="k"><?= $e($p['client']) ?></span><?php endif; ?><?php if (trim((string)$p['description']) !== ''): ?><div style="font-size: 8.5pt; line-height: 1.4; margin-top: 2px"><?= $e(mb_strimwidth(trim($p['description']), 0, 220, '…')) ?></div><?php endif; ?></td>
            <td><?= $e($p['discipline_label']) ?><?php if ($p['role_label'] !== ''): ?><br><span class="k"><?= $e($p['role_label']) ?></span><?php endif; ?></td>
            <td class="r"><?= (float)$p['contract_sum'] > 0 ? ($pc !== $cur ? $e($pc) . ' ' : '') . $m($p['contract_sum']) : '' ?><?php if ($p['contract_number']): ?><br><span class="k"><?= $e($p['contract_number']) ?></span><?php endif; ?></td>
            <td><?= $e($d($p['start_date'])) ?><?php if ($p['deadline']): ?><br><span class="k">→ <?= $e($d($p['deadline'])) ?></span><?php endif; ?></td>
            <?php if ($hasMgr): ?><td><?= $e($p['project_manager']) ?></td><?php endif; ?>
            <td><span style="font-weight: 700; color: <?= $hold ? 'var(--muted)' : 'var(--goldt)' ?>; white-space: nowrap"><?= rtrim(rtrim(number_format($p['progress'], 2), '0'), '.') ?>%</span><?php if ($hold): ?><br><span class="k"><?= $e(t('On hold')) ?></span><?php endif; ?><div class="bar" style="margin-top: 3px"><i style="width: <?= $p['progress'] ?>%; <?= $hold ? 'background: #6B7686' : '' ?>"></i></div></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>

<!-- ═════ CLIENTS & SIGNATURE ═════ -->
<div class="section">
    <?php if ($showClients): ?>
    <h2><?= $e(t('Clients we have served')) ?></h2>
    <table class="t" style="margin-bottom: 14px">
        <thead><tr><th><?= $e(t('Client')) ?></th><th class="r"><?= $e(t('Projects')) ?></th><th><?= $e(t('Years')) ?></th><th class="r"><?= $e(t('Contract value')) ?> (<?= $e($cur) ?>)</th></tr></thead>
        <tbody>
        <?php foreach ($clients as $c => $r): $ys = $r['years']; $span = $ys ? (min($ys) === max($ys) ? min($ys) : min($ys) . '–' . max($ys)) : ''; ?>
        <tr><td><b><?= $e($c) ?></b></td><td class="r"><?= $r['n'] ?></td><td><?= $e($span) ?></td><td class="r"><?= $r['value'] > 0 ? $m($r['value']) : '' ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>
    <div class="closing">
    <div class="sign">
        <div><div></div><div style="margin-top: 4px; font-weight: 600"><?= $e(t('Authorised signature')) ?></div><div class="k"><?= $e(t('Name & title')) ?></div></div>
        <div><div></div><div style="margin-top: 4px; font-weight: 600"><?= $e(t('Company stamp')) ?></div><div class="k"><?= $e(t('Date')) ?></div></div>
    </div>
    </div>
</div>

</div>
</div>

<?php if (!empty($_GET['autoprint'])): ?>
<script>
    window.addEventListener('load', function () {
        var go = function () { setTimeout(function () { window.print(); }, 250); };
        if (document.fonts && document.fonts.ready) document.fonts.ready.then(go); else go();
    });
</script>
<?php endif; ?>
</body>
</html>
<?php ob_end_flush(); ?>
