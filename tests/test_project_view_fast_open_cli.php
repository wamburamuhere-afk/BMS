<?php
/**
 * BMS — Project details page (project_view.php) opens faster (2026-12-13).
 * Static checks, no MySQL needed — runs in CI.
 *
 * Proves:
 *   A. the six project_id / budget_id indexes ship in BOTH migration folders
 *      (main-database mirror + tenant), through one shared guarded helper that
 *      skips a missing table/column and any column that is already indexed;
 *   B. get_project.php sums budget spending ONCE (grouped by budget_id) with the
 *      same rule as before (budget_id, approved + paid), and
 *      get_project_budgets.php does ONE grouped query with its own unchanged
 *      rule (category + project, approved + paid) instead of one per row;
 *   C. the progress sync on open passes the stored value, and
 *      syncProjectProgress() skips the UPDATE only when nothing changed;
 *   E. no SHOW TABLES / SHOW COLUMNS on every open, the Projects list's Edit
 *      and View modals use the light get_project_summary endpoint (same
 *      userCan() gate, read-only), and the grand-total refresh is debounced;
 *   +  the Performance tab reads the cumulative report total it already loaded.
 *   Access checks stay: userCan('project', $id) and the warehouse scope filters.
 *
 * Run:  php tests/test_project_view_fast_open_cli.php     Exit 0 = all checks pass.
 */
$root = dirname(__DIR__);
$passes = 0; $failures = 0;
function ok(bool $c, string $m): void { global $passes, $failures; if ($c) { $passes++; echo "  \033[32m✅\033[0m $m\n"; } else { $failures++; echo "  \033[31m❌\033[0m $m\n"; } }
function codeOnly(string $src): string {
    $out = '';
    foreach (token_get_all($src) as $t) {
        if (is_array($t)) { if ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) continue; $out .= $t[1]; }
        else $out .= $t;
    }
    return $out;
}
function squash(string $s): string { return preg_replace('/\s+/', ' ', $s); }

echo "\n── A. Indexes (core/project_view_indexes.php + both migrations) ──\n";
require_once "$root/core/project_view_indexes.php";
$list = bmsProjectViewIndexList();
$want = [
    ['expenses', 'project_id'], ['expenses', 'budget_id'], ['payment_vouchers', 'project_id'],
    ['budgets', 'project_id'], ['purchase_returns', 'project_id'], ['suppliers', 'project_id'],
];
foreach ($want as [$t, $c]) {
    $found = false;
    foreach ($list as $row) { if ($row[0] === $t && $row[2] === $c) { $found = true; break; } }
    ok($found, "index on $t.$c is in the list");
}
$names = array_column($list, 1);
ok(count($names) === count(array_unique($names)), 'index names are unique');
$idx = codeOnly(file_get_contents("$root/core/project_view_indexes.php"));
ok(strpos($idx, "Seq_in_index") !== false, 'skips a column that already leads an index (no duplicates)');
ok(stripos($idx, "SHOW TABLES") !== false && stripos($idx, "SHOW COLUMNS") !== false, 'skips a missing table or column');
ok(stripos($idx, 'DROP ') === false, 'never drops anything');
$main = "$root/migrations/2026_12_13_project_view_indexes_legacy_db.php";
$ten  = "$root/migrations/tenant/2026_12_13_project_view_indexes.php";
ok(is_file($main) && strpos(file_get_contents($main), 'bmsEnsureProjectViewIndexes($pdo') !== false, 'main-database migration calls the helper');
ok(is_file($ten) && strpos(file_get_contents($ten), 'bmsEnsureProjectViewIndexes($pdo') !== false, 'tenant migration calls the helper');
$tenSrc = codeOnly((string)@file_get_contents($ten));
ok(strpos($tenSrc, 'tenant_migration_bootstrap.php') !== false && strpos($tenSrc, 'roots.php') === false, 'tenant migration uses the tenant bootstrap, not roots.php');

echo "\n── B. Budget spending summed once (same rules) ──\n";
$gp = codeOnly(file_get_contents("$root/api/operations/get_project.php"));
$gpS = squash($gp);
ok(strpos($gpS, "(SELECT COALESCE(SUM(amount), 0) FROM expenses WHERE budget_id = b.budget_id") === false, 'get_project.php: per-budget-row subquery is gone');
ok(strpos($gpS, "COALESCE(spent.spent_total, 0) AS actual_amount") !== false, 'get_project.php: no expenses still gives 0');
ok(preg_match("/SUM\(e\.amount\) AS spent_total FROM expenses e WHERE e\.status IN \('approved','paid'\) AND e\.budget_id IN \(SELECT bb\.budget_id FROM budgets bb WHERE bb\.project_id = \?\) GROUP BY e\.budget_id/", $gpS) === 1,
   'get_project.php: same rule (budget_id, approved + paid), this project only');
ok(strpos($gpS, 'execute([$id, $id])') !== false, 'get_project.php: both placeholders bound to the project id');
$gpb = squash(codeOnly(file_get_contents("$root/api/operations/get_project_budgets.php")));
ok(strpos($gpb, 'WHERE ecm.category_id = ?') === false, 'get_project_budgets.php: per-row query is gone');
ok(preg_match("/WHERE e\.status IN \('approved','paid'\) AND e\.project_id = \? GROUP BY ecm\.category_id/", $gpb) === 1,
   'get_project_budgets.php: same rule (category + project, approved + paid), one grouped query');
ok(strpos($gpb, "\$spent_by_category[\$b['category_id']] ?? 0") !== false, 'get_project_budgets.php: a category with no spending shows 0');

echo "\n── C. Progress saved only when it changed ──\n";
ok(strpos($gp, "syncProjectProgress(\$pdo, \$id, \$project['progress_percent'] ?? null, \$progress_computed)") !== false,
   'get_project.php passes the stored progress to the sync');
require_once "$root/helpers.php";
$rf = new ReflectionFunction('syncProjectProgress');
ok($rf->getNumberOfParameters() === 4 && $rf->getNumberOfRequiredParameters() === 2, 'syncProjectProgress: new arguments are optional (other callers unchanged)');
$helpers = squash(codeOnly(file_get_contents("$root/helpers.php")));
ok(strpos($helpers, 'round((float)$storedValue, 2) === (float)$finalP') !== false, 'skips the UPDATE only when the stored value equals the new one');
ok(strpos($helpers, 'UPDATE projects SET progress_percent = ? WHERE project_id = ?') !== false, 'still writes when progress changed');
$spr = (string)@file_get_contents("$root/api/operations/save_progress_report.php");
ok($spr === '' || preg_match('/syncProjectProgress\(\$pdo,\s*\$[a-z_]+\)/i', $spr) === 1, 'save_progress_report.php keeps the always-write call');

echo "\n── E. Lighter calls ──\n";
ok(stripos($gp, "SHOW TABLES LIKE 'debit_notes'") === false && stripos($gp, "SHOW COLUMNS FROM debit_notes") === false, 'get_project.php: no table checks on every open');
ok(strpos($gpS, 'COALESCE(dn.project_id, pr.project_id) = ?') !== false, 'debit notes still match by their own project or their return\'s');
ok(substr_count($gp, "scopeFilterSqlNullable('warehouse'") >= 1 && strpos($gpS, "AND COALESCE(dn.project_id, pr.project_id) = ?\" . scopeFilterSqlNullable('warehouse', 'pr')") !== false,
   'debit notes keep the warehouse scope filter');
ok(strpos($gp, "userCan('project', (int)\$id)") !== false, "get_project.php keeps its userCan('project', ...) gate");
$sum = codeOnly((string)@file_get_contents("$root/api/operations/get_project_summary.php"));
ok($sum !== '', 'get_project_summary.php exists');
ok(strpos($sum, "userCan('project', \$id)") !== false && strpos($sum, 'http_response_code(403)') !== false, 'summary endpoint has the same 403 project gate');
ok(stripos($sum, 'UPDATE ') === false && stripos($sum, 'INSERT ') === false && strpos($sum, 'syncProjectProgress') === false, 'summary endpoint is read-only');
ok(strpos($sum, "form_contract_sum") !== false, 'summary endpoint returns form_contract_sum for the Edit form');
$roots = file_get_contents("$root/roots.php");
ok(strpos($roots, "'api/operations/get_project_summary'") !== false && strpos($roots, "'api/operations/get_project_summary.php'") !== false, 'roots.php routes the summary endpoint');
$pl = file_get_contents("$root/app/bms/operations/projects.php");
ok(substr_count($pl, "buildUrl('api/operations/get_project_summary.php')") === 2, 'Projects list Edit and View modals use the summary endpoint');
ok(strpos($pl, "buildUrl('api/operations/get_project.php')") === false, 'Projects list no longer loads the whole details page data for a modal');
$js11 = file_get_contents("$root/includes/project_view/scripts/pv_js_11.php");
ok(strpos($js11, '_projectGrandTotalTimer') !== false && strpos($js11, 'function refreshProjectGrandTotalNow') !== false, 'grand-total refresh is debounced');

echo "\n── Performance tab total ──\n";
$js08 = file_get_contents("$root/includes/project_view/scripts/pv_js_08.php");
ok(strpos($js08, 'let perfCumulativeReportTotal') !== false, 'cumulative report total is declared');
ok(strpos($js08, 'perfCumulativeReportTotal = pRes.cumulative_total') !== false, 'it is set from the progress reports it already loaded');

echo "\nPasses: $passes\nFailures: $failures\n";
exit($failures === 0 ? 0 : 1);
