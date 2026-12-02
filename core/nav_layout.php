<?php
// core/nav_layout.php
// Menu layout for full BMS (Company Profile › Appearance): the top bar (default for new tenants)
// or the side menu (opt-in via Company Profile › Appearance). Smart POS (retail and restaurant) always keeps its own menu,
// bottom bar and phone side menu — this file never changes it.
// The side menu is the SAME header markup laid out by assets/css/bms-sidebar.css +
// assets/js/bms-sidebar.js, so permissions, features and modes are identical in both layouts.

if (!function_exists('bmsNavLayout')) {
    /** 'side' or 'top'. Smart POS is always 'top' (its menu is left exactly as it is). New tenants default to 'top'. */
    function bmsNavLayout(): string
    {
        if (function_exists('posSimpleModeEnabled') && posSimpleModeEnabled()) return 'top';
        return getSetting('nav_layout', 'top') === 'side' ? 'side' : 'top';
    }
}

if (!function_exists('bmsNavPrefs')) {
    /** The "More" settings of Company Profile › Appearance (company-wide defaults). */
    function bmsNavPrefs(): array
    {
        return [
            'start_folded' => getSetting('nav_start_folded', '0') === '1',
            'show_counts'  => getSetting('nav_show_counts', '1') !== '0',
            'allow_pins'   => getSetting('nav_allow_pins', '1') !== '0',
        ];
    }
}

if (!function_exists('bmsNavCounts')) {
    /**
     * What is waiting, shown as a red count on the side menu. Keyed by the menu link's
     * href; each count also carries the link that opens exactly those rows.
     * Only for pages this user can open; project-scoped like the pages themselves.
     * @return array<string, array{n:int, href:string, label:string}>
     */
    function bmsNavCounts(PDO $pdo): array
    {
        $out = [];
        $scope = function_exists('scopeFilterSqlNullable') ? scopeFilterSqlNullable('project', 'e') : '';
        try {
            if (canView('leaves')) {
                $r = $pdo->query("SELECT COUNT(*) AS n, MIN(l.start_date) AS mn, MAX(l.start_date) AS mx
                                    FROM leaves l JOIN employees e ON e.employee_id = l.employee_id
                                   WHERE l.status = 'pending' $scope")->fetch(PDO::FETCH_ASSOC);
                if ((int)$r['n'] > 0) {
                    $out[getUrl('leaves')] = ['n' => (int)$r['n'], 'label' => t('leave requests waiting'),
                        'href' => getUrl('leaves') . '?' . http_build_query(['status' => 'pending', 'start_date' => $r['mn'], 'end_date' => $r['mx']])];
                }
            }
            if (canView('hr_actions')) {
                $n = (int)$pdo->query("SELECT COUNT(*) FROM employee_lifecycle_events ele JOIN employees e ON e.employee_id = ele.employee_id
                                        WHERE ele.status = 'pending' $scope")->fetchColumn();
                if ($n > 0) {
                    $out[getUrl('hr_actions')] = ['n' => $n, 'label' => t('HR actions waiting approval'),
                        'href' => getUrl('hr_actions') . '?status=pending'];
                }
            }
            if (canView('notification_center')) {
                $st = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
                $st->execute([(int)($_SESSION['user_id'] ?? 0)]);
                $n = (int)$st->fetchColumn();
                if ($n > 0) {
                    $out[getUrl('notification_center')] = ['n' => $n, 'label' => t('unread notifications'), 'href' => getUrl('notification_center')];
                }
            }
        } catch (Throwable $e) {
            error_log('bmsNavCounts: ' . $e->getMessage());
        }
        return $out;
    }
}
