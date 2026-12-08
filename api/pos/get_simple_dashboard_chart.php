<?php
// scope-audit: skip — reads pos_sales via scopeFilterSqlNullable('project','ps') / ('warehouse','ps') below
/**
 * API: Simple Mode dashboard chart — Bought vs Sold.
 * ----------------------------------------------------------------------------
 * Feeds app/dashboard.php's Performance Overview chart when a tenant has
 * turned on POS Settings > Simple Mode (core/pos_nav.php::posSimpleModeEnabled()).
 * Deliberately reads pos_sales/pos_sale_items + products.cost_price, never
 * the ledger — see core/pos_dashboard_metrics.php::posSimpleBuySellSeries().
 *
 * Response {period, revenue, expense, profit} still matches
 * api/get_performance_data.php's contract (revenue = sold, expense = bought
 * cost — unchanged meaning, only the on-screen labels differ, set in
 * app/dashboard.php based on posSimpleModeEnabled()). 2026-09-15 adds two
 * Simple-Mode-only fields consumed by a dedicated 3-line chart there:
 * operating_expenses (real `expenses` table spend, warehouse-scoped) and
 * net_profit (sold - bought - operating_expenses, the shop owner's actual
 * bottom line, not just gross margin).
 *
 * GET: period = daily|weekly|monthly|quarterly|yearly (default monthly)
 *      fill_gaps = 1 (optional) — one row per period in the window, zeros
 *      where nothing happened (the dashboard's bar chart).
 * Permission: canView('pos')
 */
require_once __DIR__ . '/../../roots.php';
require_once __DIR__ . '/../../core/mobile_auth.php'; mobileBearerAuth();
if (isset($_SESSION['user_lang'])) {
    loadLanguage($_SESSION['user_lang']);
}

require_once __DIR__ . '/../../core/permissions.php';   // loads core/project_scope.php
require_once __DIR__ . '/../../core/warehouse_scope.php';
require_once __DIR__ . '/../../core/pos_dashboard_metrics.php';

header('Content-Type: application/json');

if (!isAuthenticated()) { http_response_code(401); echo json_encode(['success' => false, 'message' => t('Unauthorized')]); exit; }
if (!canView('pos'))    { http_response_code(403); echo json_encode(['success' => false, 'message' => t('Permission denied')]); exit; }

$period = $_GET['period'] ?? 'monthly';
if (!in_array($period, ['daily', 'weekly', 'monthly', 'quarterly', 'yearly'], true)) {
    $period = 'monthly';
}

try {
    global $pdo;

    $endDate = date('Y-m-d');
    switch ($period) {
        case 'daily':     $startDate = date('Y-m-d', strtotime('-29 days'));  break;
        case 'weekly':    $startDate = date('Y-m-d', strtotime('-12 weeks')); break;
        case 'quarterly': $startDate = date('Y-m-d', strtotime('-2 years'));  break;
        case 'yearly':    $startDate = date('Y-m-d', strtotime('-10 years')); break;
        default:          $startDate = date('Y-m-d', strtotime('-11 months'));break;
    }

    $scope = scopeFilterSqlNullable('project', 'ps')
           . scopeFilterSqlNullable('warehouse', 'ps');

    // Expenses series (2026-09-15) — own scope clause, alias 'e', same
    // project/warehouse discipline as the sales scope above.
    $expenseScope = scopeFilterSqlNullable('project', 'e')
                  . scopeFilterSqlNullable('warehouse', 'e');

    // posSimpleBuySellSeries() treats an EMPTY $expenseScopeSql as "caller
    // didn't opt into the expenses series" (its documented default). But
    // scopeFilterSqlNullable() also legitimately returns '' for an admin /
    // fully-unrestricted user (no filter needed) — those two meanings
    // collided, so an admin viewing their own Simple POS dashboard silently
    // got no expense line at all, regardless of how many expenses existed.
    // ' AND 1=1' is a no-op filter that keeps the string non-empty either
    // way, decoupling "opt in" from "no restriction needed".
    if ($expenseScope === '') { $expenseScope = ' AND 1=1'; }

    $rows = posSimpleBuySellSeries($pdo, $startDate, $endDate, $period, $scope, $expenseScope);

    // fill_gaps=1 (the dashboard's bar chart asks for it): every period in the
    // window gets a row, zeros where nothing was sold, so a day without sales
    // shows as an empty slot instead of vanishing and making two distant days
    // look like neighbours. Opt-in — any other caller keeps today's rows.
    if (!empty($_GET['fill_gaps'])) {
        $byKey = [];
        foreach ($rows as $r) $byKey[(string)$r['period']] = $r;
        $filled = [];
        $seen   = [];
        $cursor = new DateTime($startDate);
        $last   = new DateTime($endDate);
        while ($cursor <= $last) {
            switch ($period) {
                case 'daily':     $k = $cursor->format('Y-m-d'); break;
                case 'weekly':    $k = $cursor->format('o-W'); break;   // = MySQL '%x-%v'
                case 'quarterly': $k = $cursor->format('Y') . '-Q' . (int)ceil((int)$cursor->format('n') / 3); break;
                case 'yearly':    $k = $cursor->format('Y'); break;
                default:          $k = $cursor->format('Y-m'); break;
            }
            if (!isset($seen[$k])) {
                $seen[$k] = true;
                $filled[] = $byKey[$k] ?? ['period' => $k, 'sold' => 0.0, 'bought' => 0.0, 'expenses' => 0.0, 'profit' => 0.0, 'net_profit' => 0.0];
            }
            $cursor->modify('+1 day');
        }
        $rows = $filled;
    }

    $data = [];
    foreach ($rows as $row) {
        $label = $row['period'];
        if ($period === 'daily') {
            $label = date('M d', strtotime($row['period']));
        } elseif ($period === 'monthly') {
            $label = date('M Y', strtotime($row['period'] . '-01'));
        } elseif ($period === 'weekly') {
            $parts = explode('-', $row['period']);
            $label = (count($parts) === 2) ? "Wk {$parts[1]}, {$parts[0]}" : "Wk " . $row['period'];
        }
        $data[] = [
            'period'             => $label,
            'revenue'            => $row['sold'],       // "Sold" — displayed label set client-side
            'expense'            => $row['bought'],     // "Bought" (COGS) — displayed label set client-side; UNCHANGED, kept for back-compat with any other consumer of this contract
            'profit'             => $row['profit'],      // gross margin (sold - bought), unchanged meaning
            'operating_expenses' => $row['expenses'],    // NEW — real Expenses module spend (approved/paid), warehouse-scoped
            'net_profit'         => $row['net_profit'],  // NEW — sold - bought - operating_expenses, the shop owner's real bottom line
        ];
    }

    echo json_encode(['success' => true, 'data' => $data]);

} catch (Exception $e) {
    error_log("Simple Dashboard Chart API Error: " . $e->getMessage());
    echo json_encode(['success' => false, 'error' => t('Server error')]);
}
