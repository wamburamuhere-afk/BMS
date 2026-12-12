<?php
/**
 * core/company_profile_print.php — the printed Company Profile.
 *
 * Who sees it: admins only (Company Profile is admin-only), and only when the
 * company may use Projects (projectsModuleActive(): the superadmin grant AND the
 * company's own "Enable Projects" setting) AND at least one project is
 * registered. Without that, neither the print button, the extra profile fields
 * nor the print page itself is available — Smart POS shops never see any of it.
 *
 * Data:
 *   - company identity: the existing system_settings company_* keys;
 *   - extra profile text/lists: new system_settings keys (cppTextKeys/cppListSpecs);
 *   - key staff: company_profile_key_staff (employee + qualification/experience/reg.);
 *   - projects: the projects table (Overall Progress = projects.progress_percent,
 *     kept in step by syncProjectProgress());
 *   - equipment: the asset register (assets), grouped.
 *
 * Nothing here is required: every empty field, list or section is left out of
 * the printout so the pages close up with no blank lines or empty headings.
 */
// scope-audit: skip — admin-only Company Profile printout; admins see every project by design (isAdmin() gate on both pages).

require_once __DIR__ . '/project_scope.php';

if (!function_exists('cppEnsureSchema')) {
    /** The one new table. Idempotent; called by the tenant + legacy migrations. */
    function cppEnsureSchema(PDO $pdo, ?callable $log = null): void
    {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS company_profile_key_staff (
                id INT AUTO_INCREMENT PRIMARY KEY,
                employee_id INT NOT NULL,
                qualification VARCHAR(190) NULL,
                years_experience SMALLINT UNSIGNED NULL,
                professional_reg VARCHAR(120) NULL,
                sort_order INT NOT NULL DEFAULT 0,
                created_by INT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_cpks_employee (employee_id),
                KEY idx_cpks_sort (sort_order)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        if ($log) $log('  + company_profile_key_staff ready.');
    }
}

if (!function_exists('cppTextKeys')) {
    /** Free-text profile fields => label. */
    function cppTextKeys(): array
    {
        return [
            'company_tagline'         => 'Tagline',
            'company_registration_no' => 'Registration no. (BRELA)',
            'company_year_founded'    => 'Year founded',
            'company_about'           => 'About us',
            'company_mission'         => 'Mission',
            'company_vision'          => 'Vision',
        ];
    }
}

if (!function_exists('cppListSpecs')) {
    /** Repeatable lists => their fields (first field is the one that must be filled for a row to count). */
    function cppListSpecs(): array
    {
        return [
            'company_core_values'   => ['title', 'text'],
            'company_services'      => ['name', 'description'],
            'company_licences'      => ['body', 'category', 'number', 'valid_until'],
            'company_bank_accounts' => ['bank', 'account_no', 'account_name', 'branch', 'swift'],
        ];
    }
}

if (!function_exists('cppCleanList')) {
    /**
     * Rows as stored/posted => clean rows: only the known fields, trimmed, and a row
     * whose first field is empty is dropped (so a half-filled line never prints).
     */
    function cppCleanList($rows, array $fields, int $max = 30): array
    {
        if (is_string($rows)) $rows = json_decode($rows, true);
        if (!is_array($rows)) return [];
        $out = [];
        foreach ($rows as $r) {
            if (!is_array($r)) continue;
            $row = [];
            foreach ($fields as $f) $row[$f] = mb_substr(trim((string)($r[$f] ?? '')), 0, 500);
            if ($row[$fields[0]] === '') continue;
            $out[] = $row;
            if (count($out) >= $max) break;
        }
        return $out;
    }
}

if (!function_exists('cppListFromPost')) {
    /** Columns posted as name[field][] => rows. */
    function cppListFromPost(array $post, string $key, array $fields): array
    {
        $cols = $post[$key] ?? [];
        if (!is_array($cols)) return [];
        $n = 0;
        foreach ($fields as $f) $n = max($n, is_array($cols[$f] ?? null) ? count($cols[$f]) : 0);
        $rows = [];
        for ($i = 0; $i < $n; $i++) {
            $r = [];
            foreach ($fields as $f) $r[$f] = $cols[$f][$i] ?? '';
            $rows[] = $r;
        }
        return cppCleanList($rows, $fields);
    }
}

if (!function_exists('cppProjectsCount')) {
    function cppProjectsCount(PDO $pdo): int
    {
        try {
            return (int)$pdo->query("SELECT COUNT(*) FROM projects")->fetchColumn();
        } catch (Throwable $e) {
            return 0;
        }
    }
}

if (!function_exists('cppPrintAvailable')) {
    /** The print button and page: Projects usable AND at least one project registered. */
    function cppPrintAvailable(PDO $pdo): bool
    {
        return projectsModuleActive() && cppProjectsCount($pdo) > 0;
    }
}

if (!function_exists('cppSetSetting')) {
    function cppSetSetting(PDO $pdo, string $key, string $value): void
    {
        $chk = $pdo->prepare("SELECT COUNT(*) FROM system_settings WHERE setting_key = ?");
        $chk->execute([$key]);
        if ($chk->fetchColumn()) {
            $pdo->prepare("UPDATE system_settings SET setting_value = ?, updated_at = NOW() WHERE setting_key = ?")->execute([$value, $key]);
        } else {
            $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value, setting_group, is_public) VALUES (?, ?, 'company', 0)")->execute([$key, $value]);
        }
    }
}

if (!function_exists('cppKeyStaffReady')) {
    function cppKeyStaffReady(PDO $pdo): bool
    {
        try { return (bool)$pdo->query("SHOW TABLES LIKE 'company_profile_key_staff'")->fetch(); }
        catch (Throwable $e) { return false; }
    }
}

if (!function_exists('cppSaveDetails')) {
    /**
     * Save the print details posted from Company Profile. The caller has already
     * checked admin + CSRF + projectsModuleActive(). One transaction.
     */
    function cppSaveDetails(PDO $pdo, array $post, ?int $userId): void
    {
        $pdo->beginTransaction();
        try {
            foreach (cppTextKeys() as $key => $_) {
                $val = trim((string)($post[$key] ?? ''));
                if ($key === 'company_year_founded') {
                    $y = (int)$val;
                    $val = ($y >= 1900 && $y <= (int)date('Y')) ? (string)$y : '';
                }
                cppSetSetting($pdo, $key, mb_substr($val, 0, 4000));
            }
            foreach (cppListSpecs() as $key => $fields) {
                cppSetSetting($pdo, $key, json_encode(cppListFromPost($post, $key, $fields), JSON_UNESCAPED_UNICODE));
            }
            if (cppKeyStaffReady($pdo)) {
                $ks = $post['key_staff'] ?? [];
                $ids = is_array($ks['employee_id'] ?? null) ? $ks['employee_id'] : [];
                $pdo->exec("DELETE FROM company_profile_key_staff");
                $ins = $pdo->prepare("INSERT INTO company_profile_key_staff
                    (employee_id, qualification, years_experience, professional_reg, sort_order, created_by) VALUES (?, ?, ?, ?, ?, ?)");
                $seen = [];
                foreach ($ids as $i => $eid) {
                    $eid = (int)$eid;
                    if ($eid <= 0 || isset($seen[$eid])) continue;
                    $seen[$eid] = true;
                    $yrs = trim((string)($ks['years_experience'][$i] ?? ''));
                    $ins->execute([
                        $eid,
                        mb_substr(trim((string)($ks['qualification'][$i] ?? '')), 0, 190) ?: null,
                        ($yrs !== '' && ctype_digit($yrs)) ? min(80, (int)$yrs) : null,
                        mb_substr(trim((string)($ks['professional_reg'][$i] ?? '')), 0, 120) ?: null,
                        count($seen),
                        $userId,
                    ]);
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }
}

if (!function_exists('cppSettings')) {
    /** Every company value the profile prints: text as strings, lists as clean rows. */
    function cppSettings(PDO $pdo): array
    {
        $keys = array_merge(
            ['company_name', 'company_email', 'company_phone', 'company_website', 'company_logo', 'company_tin', 'company_vrn',
             'company_postal_address', 'company_physical_address', 'company_address', 'company_code_prefix'],
            array_keys(cppTextKeys()),
            array_keys(cppListSpecs())
        );
        $in = implode(',', array_fill(0, count($keys), '?'));
        $st = $pdo->prepare("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ($in)");
        $st->execute($keys);
        $raw = $st->fetchAll(PDO::FETCH_KEY_PAIR);
        $s = [];
        foreach ($keys as $k) $s[$k] = trim((string)($raw[$k] ?? ''));
        foreach (cppListSpecs() as $k => $fields) $s[$k] = cppCleanList($s[$k], $fields);
        if ($s['company_physical_address'] === '' && $s['company_address'] !== '') $s['company_physical_address'] = $s['company_address'];
        return $s;
    }
}

if (!function_exists('cppKeyStaffRows')) {
    /** Saved key staff for the form (inactive employees kept so the admin can see and remove them). */
    function cppKeyStaffRows(PDO $pdo): array
    {
        if (!cppKeyStaffReady($pdo)) return [];
        return $pdo->query("
            SELECT ks.*, CONCAT(e.first_name, ' ', e.last_name) AS name, e.employee_number, e.status AS employee_status
              FROM company_profile_key_staff ks
              JOIN employees e ON e.employee_id = ks.employee_id
          ORDER BY ks.sort_order, ks.id")->fetchAll(PDO::FETCH_ASSOC);
    }
}

if (!function_exists('cppKeyStaff')) {
    /** Key staff for printing: active employees only, with position and manager. */
    function cppKeyStaff(PDO $pdo): array
    {
        if (!cppKeyStaffReady($pdo)) return [];
        return $pdo->query("
            SELECT ks.employee_id, ks.qualification, ks.years_experience, ks.professional_reg,
                   TRIM(CONCAT(COALESCE(e.first_name,''), ' ', COALESCE(e.last_name,''))) AS name,
                   e.reporting_to_id, des.designation_name AS position
              FROM company_profile_key_staff ks
              JOIN employees e ON e.employee_id = ks.employee_id AND e.status = 'active'
         LEFT JOIN designations des ON des.designation_id = e.designation_id
          ORDER BY ks.sort_order, ks.id")->fetchAll(PDO::FETCH_ASSOC);
    }
}

if (!function_exists('cppOrgTree')) {
    /**
     * Org chart of the key staff only. Each person hangs under their nearest manager
     * who is ALSO key staff (walking up employees.reporting_to_id); nobody above them
     * on the list → a top box. $managerOf = [employee_id => reporting_to_id] for
     * all employees. Returns nested [['id'=>..,'children'=>[...]], ...] in list order.
     */
    function cppOrgTree(array $staffIds, array $managerOf): array
    {
        $in = array_flip($staffIds);
        $parent = [];
        foreach ($staffIds as $id) {
            $p = $managerOf[$id] ?? null;
            $guard = 0;
            while ($p && !isset($in[$p]) && $guard++ < 50) $p = $managerOf[$p] ?? null;
            $parent[$id] = ($p && isset($in[$p]) && $p != $id) ? (int)$p : null;
        }
        // A loop in reporting lines must not hide people: break it at the first one seen.
        foreach ($staffIds as $id) {
            $seen = [$id => true]; $p = $parent[$id];
            while ($p !== null) {
                if (isset($seen[$p])) { $parent[$id] = null; break; }
                $seen[$p] = true; $p = $parent[$p] ?? null;
            }
        }
        $build = function ($pid) use (&$build, $staffIds, $parent) {
            $out = [];
            foreach ($staffIds as $id) if ($parent[$id] === $pid) $out[] = ['id' => (int)$id, 'children' => $build((int)$id)];
            return $out;
        };
        return $build(null);
    }
}

if (!function_exists('cppHeadcount')) {
    function cppHeadcount(PDO $pdo): array
    {
        try {
            $n = (int)$pdo->query("SELECT COUNT(*) FROM employees WHERE status = 'active'")->fetchColumn();
            $d = (int)$pdo->query("SELECT COUNT(DISTINCT department_id) FROM employees WHERE status = 'active' AND department_id IS NOT NULL")->fetchColumn();
            return ['employees' => $n, 'departments' => $d];
        } catch (Throwable $e) {
            return ['employees' => 0, 'departments' => 0];
        }
    }
}

if (!function_exists('cppProjects')) {
    /**
     * Projects that belong in a company profile: completed and in progress (active),
     * plus on hold when asked. Drafts, planning, cancelled and archived never print.
     * Newest start first.
     */
    function cppProjects(PDO $pdo, bool $includeOnHold = false): array
    {
        $statuses = $includeOnHold ? "'active','completed','on_hold'" : "'active','completed'";
        // budget_currency was added in a later migration; fall back gracefully when absent.
        try {
            $rows = $pdo->query("
                SELECT p.project_id, p.project_name, p.contract_number, p.contract_sum, p.status, p.start_date, p.deadline,
                       p.discipline, p.discipline_other, p.role_position, p.role_position_other, p.project_manager,
                       p.description, p.progress_percent, p.budget_currency,
                       COALESCE(NULLIF(TRIM(c.company_name), ''), NULLIF(TRIM(c.customer_name), ''), NULLIF(TRIM(p.client_name), '')) AS client
                  FROM projects p
             LEFT JOIN customers c ON c.customer_id = p.customer_id
                 WHERE p.status IN ($statuses)
              ORDER BY p.start_date IS NULL, p.start_date DESC, p.project_id DESC")->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            if (strpos($e->getMessage(), 'budget_currency') === false) throw $e;
            // Column not yet in this tenant's schema — query without it (values treated as company currency).
            $rows = $pdo->query("
                SELECT p.project_id, p.project_name, p.contract_number, p.contract_sum, p.status, p.start_date, p.deadline,
                       p.discipline, p.discipline_other, p.role_position, p.role_position_other, p.project_manager,
                       p.description, p.progress_percent, NULL AS budget_currency,
                       COALESCE(NULLIF(TRIM(c.company_name), ''), NULLIF(TRIM(c.customer_name), ''), NULLIF(TRIM(p.client_name), '')) AS client
                  FROM projects p
             LEFT JOIN customers c ON c.customer_id = p.customer_id
                 WHERE p.status IN ($statuses)
              ORDER BY p.start_date IS NULL, p.start_date DESC, p.project_id DESC")->fetchAll(PDO::FETCH_ASSOC);
        }
        foreach ($rows as &$r) {
            $r['discipline_label'] = ($r['discipline'] === 'Other' && trim((string)$r['discipline_other']) !== '') ? trim($r['discipline_other']) : trim((string)$r['discipline']);
            $r['role_label']       = ($r['role_position'] === 'Other' && trim((string)$r['role_position_other']) !== '') ? trim($r['role_position_other']) : trim((string)$r['role_position']);
            $r['progress']         = max(0, min(100, (float)$r['progress_percent']));
        }
        unset($r);
        return $rows;
    }
}

if (!function_exists('cppEquipment')) {
    /** Major equipment from the asset register (in use or under maintenance), grouped by item. */
    function cppEquipment(PDO $pdo): array
    {
        if (!tenantFeatureEnabled('assets')) return [];
        try {
            $hasCat = (bool)$pdo->query("SHOW TABLES LIKE 'asset_categories'")->fetch();
            $cat = $hasCat ? "COALESCE(NULLIF(TRIM(ac.category_name), ''), NULLIF(TRIM(a.category), ''))" : "NULLIF(TRIM(a.category), '')";
            $join = $hasCat ? "LEFT JOIN asset_categories ac ON ac.category_id = a.category_id" : "";
            return $pdo->query("
                SELECT TRIM(a.asset_name) AS item, NULLIF(TRIM(a.make), '') AS make, $cat AS category,
                       COUNT(*) AS qty,
                       GROUP_CONCAT(DISTINCT NULLIF(a.`condition`, '') ORDER BY a.`condition` SEPARATOR ', ') AS conditions
                  FROM assets a $join
                 WHERE a.status IN ('active', 'maintenance') AND TRIM(COALESCE(a.asset_name, '')) <> ''
              GROUP BY TRIM(a.asset_name), NULLIF(TRIM(a.make), ''), category
              ORDER BY category, item")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            error_log('cppEquipment: ' . $e->getMessage());
            return [];
        }
    }
}

if (!function_exists('cppSections')) {
    /** Print-options ticks, in print order. [key => label]. */
    function cppSections(): array
    {
        return [
            'company'   => 'Company information & licences',
            'bank'      => 'Bank details',
            'services'  => 'Services & experience',
            'staff'     => 'Management & key staff',
            'equipment' => 'Major equipment',
            'completed' => 'Completed projects',
            'current'   => 'Current projects',
            'onhold'    => 'Include on-hold projects',
            'clients'   => 'Clients served',
        ];
    }
}

if (!function_exists('cppParseOptions')) {
    /**
     * $_GET => which sections print. No `s` given (a direct link) = every section
     * except on-hold projects; given = exactly the ticked ones.
     */
    function cppParseOptions(array $get): array
    {
        $all = array_keys(cppSections());
        if (!isset($get['s'])) {
            $on = array_values(array_diff($all, ['onhold']));
        } else {
            $s = is_array($get['s']) ? $get['s'] : explode(',', (string)$get['s']);
            $on = array_values(array_intersect($all, array_map('strval', $s)));
        }
        $paper = strtolower((string)($get['paper'] ?? 'a4')) === 'letter' ? 'letter' : 'a4';
        return ['sections' => array_fill_keys($on, true), 'paper' => $paper];
    }
}

if (!function_exists('cppMonths')) {
    function cppMonths(?string $from, ?string $to): ?int
    {
        if (!$from || !$to) return null;
        $a = strtotime($from); $b = strtotime($to);
        if (!$a || !$b || $b < $a) return null;
        return max(1, (int)round(($b - $a) / 86400 / 30.44));
    }
}
