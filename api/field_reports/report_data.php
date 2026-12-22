<?php
require_once __DIR__ . '/../../core/i18n_boot.php'; // t() safety net (see core/i18n_boot.php)
// GET date_from, date_to (or date), user_id (admins only), lang (sw|en) — the report as
// data, for the downloadable / shareable PDF (includes/field_reports/report_share.php).
// Same rows, columns, cards, chart and wording as the print page.
require_once __DIR__ . '/_common.php';
require_once ROOT_DIR . '/core/field_reports_report.php';

[$from, $to] = frRequestRange($_GET);
$userId = frScopeUserId($_GET['user_id'] ?? null);   // non-admin => always self
$lang = frReportLang($_GET['lang'] ?? null);

try {
    $visits = frFetchVisits($pdo, $from, $to, $userId);
    $day = ($from === $to && $userId !== null) ? frDayStatus($pdo, $userId, $from) : null;
    $subject = frReportSubject($pdo, $userId);
    $followUps = frFollowUpsDone($pdo, $from, $to, $userId);
} catch (PDOException $e) {
    error_log('field_reports/report_data: ' . $e->getMessage());
    frJson(['success' => false, 'message' => t('Server error')], 500);
}

loadLanguage($lang);   // everything below is in the report's language
$columns = frReportPrintColumns($from !== $to, $userId === null);   // the visits page's columns
$invoiced = frInvoicedAfterTrial($pdo, $visits);   // trial clients given an invoice afterwards
$rows    = frReportPrintRows($visits, $columns, $invoiced['visit_ids']);
$cards   = frReportCards(frStats($visits), count($invoiced['clients']));
$weights = frReportLandscapeWeights();
$chart   = frReportStaffChart($visits, $followUps, $invoiced['by_staff']);

$company = getSetting('company_name', 'BUSINESS MANAGEMENT SYSTEM');
$logo    = getSetting('company_logo', '');
$printedBy = trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? '')) ?: ($_SESSION['username'] ?? 'System');
$role      = ucfirst((string)($_SESSION['user_role'] ?? $_SESSION['role'] ?? 'User'));
$at        = frDateLabel(date('Y-m-d'), $lang) . ' ' . ($lang === 'sw' ? 'saa' : 'at') . ' ' . date('H:i');
$footer    = $lang === 'sw'
    ? t('Ripoti hii imechapishwa na ') . caseFormat($printedBy) . ' — ' . $role . ' ' . $at
    : t('This document was Printed by ') . caseFormat($printedBy) . ' — ' . $role . ' on ' . $at;
$rangeLabel = frRangeLabel($from, $to, $lang);

$filename = frReportFilename($subject, $lang, $from, $to);

frJson([
    'success'  => true,
    'lang'     => $lang,
    'company'  => [
        'name'    => $company,
        'address' => getSetting('company_physical_address', getSetting('company_address', '')),
        'phone'   => getSetting('company_phone', ''),
        'email'   => getSetting('company_email', ''),
        'logo'    => $logo !== '' ? getUrl($logo) : '',
    ],
    'labels'   => [
        'title' => t('CUSTOMER VISITS REPORT'), 'staff' => t('Staff'), 'date' => t('Date'),
        'phone' => t('Phone'), 'email' => t('Email'), 'page' => t('Page'), 'of' => t('of'),
        'empty' => t('No visits recorded for this period.'), 'done' => t('done'),
    ],
    'subject'  => $subject,
    'range'    => $rangeLabel,
    'status'   => ($from === $to && $userId !== null) ? frReportStatusText($day) : '',
    'cards'    => array_map(fn($l, $v) => [$l, (int)$v], array_keys($cards), array_values($cards)),
    // Per staff: [name, customers visited, invoiced after trial, follow-ups done] (frReportStaffChart)
    'chart'    => ['labels' => frReportChartLabels(),
                   'rows'   => array_map(fn($r) => [$r['staff_name'], $r['visited'], $r['invoiced'], $r['follow_ups']], $chart)],
    'columns'  => array_map(fn($k, $l) => ['key' => $k, 'label' => $l, 'weight' => $weights[$k] ?? 8], array_keys($columns), array_values($columns)),
    'rows'     => array_map('array_values', $rows),
    'footer'   => $footer,
    'brand'    => 'Powered By BJP Technologies © ' . date('Y') . ', All Rights Reserved',
    'filename' => $filename,
]);
