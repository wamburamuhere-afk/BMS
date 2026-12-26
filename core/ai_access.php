<?php
/**
 * core/ai_access.php — who may ask the assistant about what.
 *
 * One rule per data question (core/ai_insights.php). Every quick question, every
 * typed question and every answer goes through aiInsightStatus(), so they can
 * never disagree. Checked in this order:
 *
 *   1. module_off     the area is off for this company: its module is not on the
 *                     plan (Superadmin), or the company switched it off itself
 *                     (e.g. "Enable Projects"). Nobody sees it, not even the admin.
 *   2. no_permission  the area is on, but this person's role may not open the page
 *                     that shows the same figures.
 *   3. ok             (an administrator reaches ok for every area that is on)
 *
 * Which ROWS a person sees (their projects and shops) is applied inside each
 * question, with the same scope filters as the matching page.
 */
require_once __DIR__ . '/feature_registry.php';
require_once __DIR__ . '/permissions.php';
require_once __DIR__ . '/project_scope.php';

if (!function_exists('aiInsightRules')) {
    /**
     * name => [
     *   'area'    => name of the area, for messages,
     *   'modules' => any one of these must be on for the company ([] = part of every plan),
     *   'pages'   => the person must be able to open any one of these ('a+b' = both),
     *   'when'    => extra company-level switch (false = off for everyone),
     *   'or'      => another way in for this person,  'and' => an extra condition for this person,
     *   'on'      => help keys of the screens this question belongs to ]
     */
    function aiInsightRules(): array
    {
        $sell = ['sales', 'pos', 'restaurant_pos'];
        $projects = fn() => projectsModuleActive();
        $expenses = fn() => tenantModuleAllowsPage('expenses');
        $rest = fn() => _aiRestaurantOn();
        $debts = fn() => _aiSeesShopDebts();
        return [
            'revenue'                 => ['area' => 'Sales', 'modules' => $sell, 'pages' => ['invoices', 'sales_report', 'income_statement']],
            'sales_trend'             => ['area' => 'Sales', 'modules' => $sell, 'pages' => ['sales_report']],
            'top_products'            => ['area' => 'Sales', 'modules' => $sell, 'pages' => ['sales_report', 'product_analysis']],
            'sales_by_shop'           => ['area' => 'Sales', 'modules' => $sell, 'pages' => ['sales_report'], 'on' => ['warehouses']],
            'sales_by_staff'          => ['area' => 'Sales', 'modules' => ['pos', 'restaurant_pos'], 'pages' => ['pos+pos_user_sales_report']],
            'top_customers'           => ['area' => 'Sales', 'modules' => $sell, 'pages' => ['customers+invoices', 'sales_report'], 'on' => ['customers']],
            'expenses_total'          => ['area' => 'Expenses', 'modules' => [], 'when' => $expenses, 'pages' => ['expenses', 'expense_report']],
            'profit'                  => ['area' => 'Profit', 'modules' => [], 'pages' => ['income_statement', 'pos+pos_profit_report']],
            'outstanding_receivables' => ['area' => 'Customer debts', 'modules' => $sell, 'pages' => ['invoices', 'financial_reports'], 'or' => $debts, 'on' => ['customers']],
            'top_debtors'             => ['area' => 'Customer debts', 'modules' => $sell, 'pages' => ['invoices', 'financial_reports'], 'or' => $debts, 'on' => ['customers']],
            'ar_aging_summary'        => ['area' => 'Customer debts', 'modules' => ['sales'], 'pages' => ['financial_reports']],
            'invoice_status_counts'   => ['area' => 'Invoices', 'modules' => ['sales'], 'pages' => ['invoices']],
            'quotations_summary'      => ['area' => 'Quotations and orders', 'modules' => ['sales'], 'pages' => ['quotations']],
            'sales_orders_summary'    => ['area' => 'Quotations and orders', 'modules' => ['sales'], 'pages' => ['sales_orders']],
            'customer_info'           => ['area' => 'Customers', 'modules' => [], 'pages' => ['customers']],
            'cash_position'           => ['area' => 'Cash and bank', 'modules' => ['finance'], 'pages' => ['bank_accounts', 'cash_register']],
            'payment_vouchers_summary' => ['area' => 'Payment vouchers', 'modules' => ['finance', 'projects'], 'pages' => ['payment_vouchers']],
            'low_stock'               => ['area' => 'Stock', 'modules' => [], 'pages' => ['products', 'inventory_report'], 'on' => ['warehouses', 'restock']],
            'stock_value'             => ['area' => 'Stock', 'modules' => [], 'pages' => ['inventory_report', 'inventory_valuation']],
            'product_info'            => ['area' => 'Stock', 'modules' => [], 'pages' => ['products']],
            'projects_summary'        => ['area' => 'Projects', 'modules' => ['projects'], 'when' => $projects, 'pages' => ['projects']],
            'project_expenses'        => ['area' => 'Projects', 'modules' => ['projects'], 'when' => $projects, 'pages' => ['projects']],
            'project_details'         => ['area' => 'Projects', 'modules' => ['projects'], 'when' => $projects, 'pages' => ['projects']],
            'purchase_orders_summary' => ['area' => 'Purchasing', 'modules' => ['procurement'], 'pages' => ['purchase_orders']],
            'payables'                => ['area' => 'Supplier bills', 'modules' => ['procurement'], 'pages' => ['received_invoices', 'ap_aging'], 'on' => ['suppliers']],
            'suppliers_count'         => ['area' => 'Suppliers', 'modules' => [], 'pages' => ['suppliers']],
            'supplier_info'           => ['area' => 'Suppliers', 'modules' => [], 'pages' => ['suppliers']],
            'employees_summary'       => ['area' => 'Staff', 'modules' => ['hr'], 'pages' => ['employees'], 'on' => ['hr_dashboard']],
            'employee_info'           => ['area' => 'Staff', 'modules' => ['hr'], 'pages' => ['employees']],
            'attendance_today'        => ['area' => 'Attendance', 'modules' => ['hr'], 'pages' => ['attendance'], 'on' => ['hr_dashboard']],
            'staff_on_leave'          => ['area' => 'Leave', 'modules' => ['hr'], 'pages' => ['leaves']],
            'pending_leaves'          => ['area' => 'Leave', 'modules' => ['hr'], 'pages' => ['leaves']],
            'payroll_summary'         => ['area' => 'Payroll', 'modules' => ['hr'], 'pages' => ['payroll']],
            'contracts_expiring'      => ['area' => 'Staff contracts', 'modules' => ['hr'], 'pages' => ['employee_contracts']],
            'assets_summary'          => ['area' => 'Assets', 'modules' => ['assets'], 'pages' => ['assets']],
            'tenders_summary'         => ['area' => 'Tenders', 'modules' => ['tenders'], 'pages' => ['tenders']],
            'crm_summary'             => ['area' => 'CRM leads', 'modules' => ['crm'], 'pages' => ['crm_leads', 'crm_dashboard', 'crm_pipeline']],
            'compliance_expiring'     => ['area' => 'Compliance documents', 'modules' => ['compliance'], 'pages' => ['compliance_documents']],
            'meetings_upcoming'       => ['area' => 'Meetings', 'modules' => ['hr'], 'pages' => ['meetings']],
            'field_visits_summary'    => ['area' => 'Customer visits', 'modules' => ['field_reports'], 'pages' => ['field_visits']],
            'restaurant_open_orders'  => ['area' => 'Restaurant orders', 'modules' => ['restaurant_pos'], 'when' => $rest, 'pages' => ['restaurant_pos'], 'and' => fn() => raCanTables(), 'on' => ['rest_tables']],
            'restaurant_reservations' => ['area' => 'Reservations', 'modules' => ['restaurant_pos'], 'when' => $rest, 'pages' => ['restaurant_pos'], 'and' => fn() => raCanTables(), 'on' => ['rest_reservations', 'rest_tables']],
            'restaurant_kitchen'      => ['area' => 'Kitchen', 'modules' => ['restaurant_pos'], 'when' => $rest, 'pages' => ['restaurant_pos'], 'and' => fn() => raCanKitchen($GLOBALS['pdo']), 'on' => ['rest_kitchen']],
            'restaurant_best_dishes'  => ['area' => 'Restaurant menu', 'modules' => ['restaurant_pos'], 'when' => $rest, 'pages' => ['restaurant_pos'], 'and' => fn() => raCanSalesReport(), 'on' => ['rest_menu']],
            'restaurant_waste'        => ['area' => 'Restaurant waste', 'modules' => ['restaurant_pos'], 'when' => $rest, 'pages' => ['restaurant_pos'], 'and' => fn() => raCanWasteReport($GLOBALS['pdo']), 'on' => ['rest_cooking']],
            'pending_approvals'       => ['area' => 'Approvals', 'modules' => [], 'pages' => null, 'and' => fn() => (bool)aiApprovalAreas(), 'on' => ['dashboard']],
            'search_help'             => ['area' => 'Help', 'modules' => [], 'pages' => null],
        ];
    }
}

if (!function_exists('_aiRestaurantOn')) {
    /** Company level: Restaurant POS on the plan, Smart POS, tables ready, and at least one restaurant shop. */
    function _aiRestaurantOn(): bool
    {
        static $on = null;
        if ($on !== null) return $on;
        global $pdo;
        require_once __DIR__ . '/pos_nav.php';
        require_once __DIR__ . '/restaurant_access.php';
        if (!tenantFeatureEnabled('restaurant_pos') || !posSimpleModeEnabled() || !restaurantSchemaReady($pdo) || !restaurantMenuSchemaReady($pdo)) return $on = false;
        try {
            return $on = (int)$pdo->query("SELECT COUNT(*) FROM warehouses WHERE status = 'active' AND pos_mode <> 'retail'")->fetchColumn() > 0;
        } catch (Throwable $e) { return $on = false; }
    }
}

if (!function_exists('_aiSeesShopDebts')) {
    /** Smart POS "Who Owes Me": the same rule as that page (api/pos/get_credit_aging.php). */
    function _aiSeesShopDebts(): bool
    {
        global $pdo;
        require_once __DIR__ . '/pos_nav.php';
        if (!posSimpleModeEnabled() || !canView('pos')) return false;
        require_once __DIR__ . '/restaurant_access.php';
        return !(canView('restaurant_pos') && restaurantOnlyCompany($pdo)) || raCanCredit();
    }
}

if (!function_exists('aiApprovalAreas')) {
    /** Documents this person may review or approve, in modules that are on. @return string[] page keys */
    function aiApprovalAreas(): array
    {
        $out = [];
        foreach (['purchase_orders', 'sales_orders', 'leaves', 'expenses', 'payment_vouchers', 'quotations', 'received_invoices'] as $k) {
            if (_aiNoUser() || canApprove($k) || canReview($k)) $out[] = $k;   // both check the module before the admin
        }
        return $out;
    }
}

if (!function_exists('_aiNoUser')) {
    /** Command-line tools and tests with nobody signed in. */
    function _aiNoUser(): bool { return PHP_SAPI === 'cli' && empty($_SESSION['user_id']); }
}

if (!function_exists('aiInsightStatus')) {
    /** 'ok' | 'module_off' | 'no_permission' | 'unknown' for the signed-in person. */
    function aiInsightStatus(string $name): string
    {
        $r = aiInsightRules()[$name] ?? null;
        if ($r === null) return 'unknown';
        if (_aiNoUser()) return 'ok';

        if ($r['modules'] && !array_filter($r['modules'], 'tenantFeatureEnabled')) return 'module_off';
        if (isset($r['when']) && !$r['when']()) return 'module_off';
        if ($r['pages'] !== null) {
            $sets = array_map(fn($p) => explode('+', $p), $r['pages']);
            $open = array_filter($sets, fn($s) => !array_filter($s, fn($k) => !tenantModuleAllowsPage($k)));
            $may  = (bool)array_filter($open, fn($s) => !array_filter($s, fn($k) => !canView($k)));
            if (!$may && isset($r['or'])) $may = (bool)$r['or']();
            if (!$may) return $open || isset($r['or']) ? 'no_permission' : 'module_off';
        }
        if (isset($r['and']) && !$r['and']()) return 'no_permission';
        return 'ok';
    }
}

if (!function_exists('aiInsightAllowed')) {
    /** May the signed-in person use this data question? Unknown names never. */
    function aiInsightAllowed(string $name): bool { return aiInsightStatus($name) === 'ok'; }
}

if (!function_exists('aiAccessMessage')) {
    /** The plain reason for a refusal, in the reader's language. */
    function aiAccessMessage(string $status, string $area = ''): string
    {
        $area = $area !== '' ? t($area) : t('This area');
        if ($status === 'module_off') return strtr(t('{0}: this area is switched off for your company, so there is nothing to show.'), ['{0}' => $area]);
        return strtr(t('{0}: this is not available to your role. Please ask your administrator for access.'), ['{0}' => $area]);
    }
}

if (!function_exists('aiAreaSummary')) {
    /**
     * Areas this person cannot ask about, split by the real reason, so the assistant can
     * tell "switched off" from "not permitted" from "I cannot answer that yet".
     * @return array{off:string[],denied:string[]}
     */
    function aiAreaSummary(): array
    {
        $by = [];
        foreach (aiInsightRules() as $name => $r) $by[$r['area']][] = aiInsightStatus($name);
        $off = $denied = [];
        foreach ($by as $area => $st) {
            if (in_array('ok', $st, true)) continue;
            if (in_array('no_permission', $st, true)) $denied[] = $area; else $off[] = $area;
        }
        foreach (bmsFeatureRegistry() as $k => $f) {   // modules with no data question of their own
            if (!tenantFeatureEnabled($k) && !isset($by[$f['label']])) $off[] = $f['label'];
        }
        return ['off' => array_values(array_unique($off)), 'denied' => $denied];
    }
}
