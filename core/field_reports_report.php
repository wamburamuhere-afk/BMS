<?php
/**
 * core/field_reports_report.php — the report's columns and rows, shared by the
 * print page and the Excel (CSV) export so both always say the same thing.
 * Call after loadLanguage($reportLang): every label goes through t().
 */
require_once __DIR__ . '/field_reports.php';

if (!function_exists('frReportColumns')) {
    /**
     * [key => label]; Date only for multi-day ranges, Staff only for an all-staff report.
     * $compact (print): short headings for the narrow Yes/No columns, so a heading never
     * has to break inside a word on A4 ("Kadi" not "Kadi ya biasha|ra").
     * $merged (A4 portrait): card / trial / training become ONE "Given" column
     * ("Kadi, Majaribio") — 14 columns cannot fit upright without breaking words.
     */
    function frReportColumns(bool $multiDay, bool $allStaff, bool $compact = false, bool $merged = false): array
    {
        $c = ['sno' => t('S/No')];
        if ($multiDay) $c['date'] = t('Date');
        $c['time'] = t('Time');
        if ($allStaff) $c['staff'] = t('Staff');
        $c += [
            'location' => t('Place visited'),
            'client'   => t('Client name'),
            'phone'    => t('Phone'),
            'business' => t('Business'),
            'services' => t('Services offered'),
        ];
        if ($merged) {
            $c['given'] = t('Given');
        } else {
            $c['card']     = $compact ? t('Card') : t('Business card');
            $c['trial']    = $compact ? t('Trial') : t('Free trial link');
            $c['training'] = t('Training');
        }
        $c += [
            'interest' => t('Response'),   // same word as the page ("Mwitikio")
            'joined'   => t('Joined'),
            'follow_up' => t('Follow-up'),
            'notes'    => t('Notes'),
        ];
        return $c;
    }

    /** Plain-text cells per column key (the print page escapes them). */
    function frReportRows(array $visits, array $columns): array
    {
        $yes = t('Yes'); $no = t('No');
        $interest = frInterestLabels();
        $out = [];
        foreach (array_values($visits) as $i => $v) {
            $cells = [
                'sno'      => (string)($i + 1),
                'date'     => date('d/m/Y', strtotime($v['visit_date'])),
                'time'     => $v['visit_time'] ? substr($v['visit_time'], 0, 5) : '—',
                'staff'    => $v['staff_name'] ?? '',
                // "(GPS)" = position captured with ±100 m or better (customer_visits_ux_plan 3.4)
                'location' => $v['location'] . (frGpsVerified($v) ? ' (GPS ✓)' : ''),
                'client'   => $v['client_name'],
                'phone'    => trim((string)$v['client_phone']) !== '' ? $v['client_phone'] : '—',   // optional
                'business' => frBusinessLabel($v),
                'services' => implode(', ', array_map(fn($s) => $s['name'], $v['services'] ?? [])) ?: '—',
                'card'     => (int)$v['gave_business_card'] ? $yes : $no,
                'trial'    => (int)$v['gave_trial_link'] ? $yes : $no,
                'training' => (int)$v['gave_training'] ? $yes : $no,
                'given'    => implode(', ', array_filter([
                                  (int)$v['gave_business_card'] ? t('Card') : null,
                                  (int)$v['gave_trial_link'] ? t('Trial') : null,
                                  (int)$v['gave_training'] ? t('Training') : null,
                              ])) ?: '—',
                'interest' => $v['interest'] ? t($interest[$v['interest']] ?? '') : '—',
                'joined'   => (int)$v['joined'] ? $yes : $no,
                'follow_up' => !empty($v['follow_up_date'])
                    ? date('d/m/Y', strtotime($v['follow_up_date'])) . (!empty($v['follow_up_done_at']) ? ' ✓' : '')
                    : '—',
                'notes'    => trim((string)($v['notes'] ?? '')) !== '' ? trim($v['notes']) : '—',
            ];
            $out[] = array_intersect_key($cells, $columns);
        }
        return $out;
    }

    /**
     * Relative column widths for A4 landscape (all columns) — shared by the print page
     * and the downloadable PDF so both lay the table out the same way. Yes/No columns
     * must fit "Hapana"; the long-text columns give way.
     */
    function frReportLandscapeWeights(): array
    {
        return ['sno' => 3, 'date' => 7, 'time' => 5, 'staff' => 10, 'location' => 14, 'client' => 11, 'phone' => 10,
                'business' => 10, 'services' => 12, 'card' => 7, 'trial' => 8, 'training' => 8, 'interest' => 8, 'joined' => 8, 'follow_up' => 9, 'notes' => 12];
    }

    /** "Report submitted at 15:20 — updated after it was submitted" / "not submitted yet"; null when not one person's day. */
    function frReportStatusText(?array $day): string
    {
        if (!$day) return t('This report has not been submitted yet.');
        $s = sprintf(t('Report submitted at %s'), date('H:i', strtotime($day['submitted_at'])));
        return (int)$day['changed_after_submit'] ? $s . ' — ' . t('updated after it was submitted') : $s;
    }

    /** Summary line items [label => value] in report order. */
    function frReportSummary(array $stats): array
    {
        return [
            t('Visits')               => $stats['visits'],
            t('People visited')       => $stats['people'],
            t('Places')               => $stats['places'],
            t('Business cards given') => $stats['cards'],
            t('Trial links given')    => $stats['trials'],
            t('Trainings given')      => $stats['trainings'],
            t('Joined our system')    => $stats['joined'],
        ];
    }

    /**
     * The print / PDF table (2026-12-22): the visits page's own columns — S/No, Date, Time,
     * Staff, Place visited, Client name, Phone, Business, Services offered, Card, Trial,
     * Training, Response, Follow-up. Joined is in the cards and the chart (and marked after
     * the client's name); Notes stay in the Excel export. Date only for a multi-day range,
     * Staff only for an all-staff report, as before.
     */
    function frReportPrintColumns(bool $multiDay, bool $allStaff): array
    {
        return array_diff_key(frReportColumns($multiDay, $allStaff, true), ['joined' => 1, 'notes' => 1]);
    }

    /** frReportRows() for the print / PDF table: a joined client is marked "(Joined)". */
    function frReportPrintRows(array $visits, array $columns): array
    {
        $rows = frReportRows($visits, $columns);
        if (!isset($columns['client'])) return $rows;
        $mark = ' (' . t('Joined') . ')';
        foreach (array_values($visits) as $i => $v) {
            if ((int)$v['joined'] === 1) $rows[$i]['client'] .= $mark;
        }
        return $rows;
    }

    /**
     * The report's five cards [label => value], in the order the user asked for (2026-12-22).
     * People visited and Joined count a client once (same phone), as frStats() does.
     */
    function frReportCards(array $stats): array
    {
        return [
            t('People visited')       => $stats['people'],
            t('Business cards given') => $stats['cards'],
            t('Trainings given')      => $stats['trainings'],
            t('Trial links given')    => $stats['trials'],
            t('Joined (count)', 'Joined') => $stats['joined'],
        ];
    }

    /**
     * Follow-ups DONE in [from, to] (by the day they were marked done), per staff member who
     * owns the visit: [user_id => ['staff_name' => ..., 'count' => n]]. Same scope as the
     * visits: $userId (null = every staff member) and, for admins, only submitted days.
     * A follow-up re-opened later is 'pending' again and no longer counts.
     */
    function frFollowUpsDone(PDO $pdo, string $from, string $to, ?int $userId): array
    {
        $sql = "SELECT v.user_id, u.first_name, u.last_name, u.username, COUNT(*) AS n
                  FROM field_visit_follow_ups f
                  JOIN field_visits v ON v.visit_id = f.visit_id
                  LEFT JOIN users u ON u.user_id = v.user_id
                 WHERE f.status = 'done' AND v.status = 'active'
                   AND f.done_at >= ? AND f.done_at < DATE_ADD(?, INTERVAL 1 DAY)";
        $params = [$from . ' 00:00:00', $to];
        if ($userId !== null) { $sql .= " AND v.user_id = ?"; $params[] = $userId; }
        $sql .= frSubmittedOnlySql('v', $params);
        $sql .= " GROUP BY v.user_id, u.first_name, u.last_name, u.username";
        try {
            $s = $pdo->prepare($sql);
            $s->execute($params);
            $rows = $s->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            return [];   // follow-ups table not created yet on this tenant
        }
        $out = [];
        foreach ($rows as $r) $out[(int)$r['user_id']] = ['staff_name' => frStaffName($r), 'count' => (int)$r['n']];
        return $out;
    }

    /**
     * The chart: one line per staff member — customers visited (a client once), joined,
     * follow-ups done — most visited first. A staff member with follow-ups but no visits in
     * the range is still listed.
     */
    function frReportStaffChart(array $visits, array $followUps): array
    {
        $out = [];
        foreach (frStaffSummary($visits) as $s) {
            $uid = (int)$s['user_id'];
            $out[$uid] = ['staff_name' => $s['staff_name'], 'visited' => (int)$s['people'], 'joined' => (int)$s['joined'],
                          'follow_ups' => (int)($followUps[$uid]['count'] ?? 0)];
        }
        foreach ($followUps as $uid => $f) {
            if (!isset($out[$uid])) $out[$uid] = ['staff_name' => $f['staff_name'], 'visited' => 0, 'joined' => 0, 'follow_ups' => (int)$f['count']];
        }
        $out = array_values($out);
        usort($out, fn($a, $b) => $b['visited'] <=> $a['visited'] ?: $b['follow_ups'] <=> $a['follow_ups'] ?: strcasecmp($a['staff_name'], $b['staff_name']));
        return $out;
    }

    /** The chart's title and its three series' names (shared by the print page and the PDF). */
    function frReportChartLabels(): array
    {
        return [
            'title'      => t('Customers visited, joined and follow-ups by staff'),
            'visited'    => t('Customers visited'),
            'joined'     => t('Joined (count)', 'Joined'),
            'follow_ups' => t('Follow-ups done'),
            'empty'      => t('No visits or follow-ups for this period.'),
        ];
    }

    /** Who the report is about: "Asha Juma" or "All staff". */
    function frReportSubject(PDO $pdo, ?int $userId): string
    {
        if ($userId === null) return t('All staff');
        $s = $pdo->prepare("SELECT first_name, last_name, username FROM users WHERE user_id = ?");
        $s->execute([$userId]);
        $u = $s->fetch(PDO::FETCH_ASSOC);
        return $u ? frStaffName($u) : '—';
    }

    /** The PDF's file name: "Ripoti_ya_Ziara_Asha_Juma_2026-10-13.pdf" / "Customer_Visits_Report_...". */
    function frReportFilename(string $subject, string $lang, string $from, string $to): string
    {
        $slug = trim(preg_replace('/[^A-Za-z0-9]+/', '_', $subject), '_') ?: 'staff';
        return ($lang === 'sw' ? 'Ripoti_ya_Ziara_' : 'Customer_Visits_Report_') . $slug . '_' . $from . ($from !== $to ? '_to_' . $to : '') . '.pdf';
    }

    /** Report language from the request: 'sw' | 'en', else the user's own language. */
    function frReportLang($requested): string
    {
        $requested = is_string($requested) ? strtolower($requested) : '';
        if (in_array($requested, ['sw', 'en'], true)) return $requested;
        return function_exists('currentLanguage') ? (currentLanguage() === 'sw' ? 'sw' : 'en') : 'en';
    }
}
