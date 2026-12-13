<?php
/**
 * BMS — Project details page: tab-only lists load after the page shows (2026-12-13).
 *
 * The first request (get_project.php?part=summary) carries everything the page
 * needs on open. The nine lists that only their own tab shows (sales orders,
 * invoices, purchase orders, RFQs, GRNs, delivery notes, delivery orders,
 * purchase returns, debit notes) come from ?part=lists and are drawn when one
 * of those tabs is first shown. get_project.php with no part is unchanged.
 *
 * Part 1 (static, runs in CI): the server split and the page wiring.
 * Part 2 (node, skipped without it): the loading order, played through open,
 *         tab switch, save, deep link, failure and print.
 * Part 3 (needs includes/config.php and a database, so WAMP): for each project
 *         id given (default: up to 20 projects), the summary + lists answers
 *         must equal the full answer: same totals, counts and rows.
 *
 * Run:  php tests/test_project_view_tab_loading_cli.php            (CI)
 *       php tests/test_project_view_tab_loading_cli.php 3 16       (WAMP, projects 3 and 16)
 * Exit 0 = all checks pass.
 */
$root = dirname(__DIR__);

if (($argv[1] ?? '') === '__ids') {
    // Child process: the first 20 project ids (roots.php must load before any output).
    require_once "$root/roots.php";
    echo json_encode(array_map('intval', $pdo->query("SELECT project_id FROM projects ORDER BY project_id LIMIT 20")->fetchAll(PDO::FETCH_COLUMN)));
    exit;
}
if (($argv[1] ?? '') === '__api') {
    // Child process: one get_project.php answer as an admin.
    if (session_status() === PHP_SESSION_NONE) session_start();
    $_SESSION['user_id'] = 4; $_SESSION['username'] = 'admin'; $_SESSION['is_admin'] = true; $_SESSION['role_id'] = 1; $_SESSION['role'] = 'admin'; $_SESSION['user_role'] = 'Admin';
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_GET['id'] = (int)$argv[2];
    if ($argv[3] !== '-') $_GET['part'] = $argv[3];
    require "$root/api/operations/get_project.php";
    exit;
}

$passes = 0; $failures = 0;
function ok(bool $c, string $m): void { global $passes, $failures; if ($c) { $passes++; echo "  \033[32m✅\033[0m $m\n"; } else { $failures++; echo "  \033[31m❌\033[0m $m\n"; } }
function squash(string $s): string { return preg_replace('/\s+/', ' ', $s); }
$LISTS = ['sales_orders', 'invoices', 'rfqs', 'purchase_orders', 'grns', 'dns', 'dos', 'purchase_returns', 'debit_notes'];

echo "\n── 1. get_project.php: ?part=summary / ?part=lists ──\n";
$gp = (string) file_get_contents("$root/api/operations/get_project.php");
$gpS = squash($gp);
$gate = strpos($gp, "if (!userCan('project', (int)\$id))");
ok($gate !== false, 'access check userCan(project) is still there');
ok(strpos($gp, "if (\$part !== 'summary' && \$part !== 'lists') \$part = '';") !== false, 'any other part value means the full answer, as before');
ok(strpos($gpS, "SELECT \" . (\$part === 'summary' ? \"so.status, so.grand_total\" : \"so.*, c.customer_name, c.company_name\") . \" FROM sales_orders so LEFT JOIN customers c ON so.customer_id = c.customer_id WHERE so.project_id = ? AND so.is_quote = 0\" . scopeFilterSqlNullable('warehouse', 'so')") !== false,
   'sales orders: summary reads status + grand_total with the same WHERE and warehouse filter');
ok(strpos($gpS, "SELECT \" . (\$part === 'summary' ? \"i.status, i.grand_total, i.paid_amount\" : \"i.*, c.customer_name, c.company_name\") . \" FROM invoices i LEFT JOIN customers c ON i.customer_id = c.customer_id WHERE i.project_id = ?\" . scopeFilterSqlNullable('warehouse', 'i')") !== false,
   'invoices: summary reads status, grand_total, paid_amount with the same WHERE and warehouse filter');
ok(strpos($gpS, "SELECT \" . (\$part === 'summary' ? \"po.status, po.grand_total\" : \"po.*, s.supplier_name\") . \" FROM purchase_orders po LEFT JOIN suppliers s ON po.supplier_id = s.supplier_id WHERE po.project_id = ?\" . scopeFilterSqlNullable('warehouse', 'po')") !== false,
   'purchase orders: summary reads status + grand_total with the same WHERE and warehouse filter');
foreach (["'warehouse', 'r'", "'warehouse', 'pr'", "'warehouse', 'd'", "'warehouse', 'do'"] as $f) ok(strpos($gp, "scopeFilterSqlNullable($f)") !== false, "warehouse filter scopeFilterSqlNullable($f) unchanged");
$listsExit = strpos($gp, "if (\$part === 'lists') {");
$sync = strpos($gp, 'syncProjectProgress(');
$budgets = strpos($gp, 'FROM budgets b');
ok($listsExit !== false && $listsExit < $budgets && $listsExit < $sync, 'part=lists answers before budgets and the progress sync (no progress write)');
ok($gate < strpos($gp, '$part === ') || $gate < $listsExit, 'the access check runs before any part');
foreach ($LISTS as $k) ok(strpos($gp, "\"$k\" => \$$k") !== false || strpos($gp, "\"$k\"  => \$$k") !== false, "part=lists returns $k");
ok(strpos($gp, "unset(\$response[\$k]);") !== false && strpos($gp, "'sales_orders' => count(\$sales_orders)") !== false
   && strpos($gp, "'invoices' => count(\$invoices)") !== false && strpos($gp, "'purchase_orders' => count(\$purchase_orders)") !== false,
   'part=summary drops the nine lists and sends their counts');
ok(strpos($gp, "\$total_revenue += \$inv['grand_total'];") !== false && strpos($gp, "\$total_committed += \$po['grand_total'];") !== false,
   'totals are still summed in PHP from the same rows (no separate SUM query that could drift)');

echo "\n── 2. Page wiring ──\n";
$js1 = (string) file_get_contents("$root/assets/js/project_view/pv_js_01.js");
$js2 = (string) file_get_contents("$root/assets/js/project_view/pv_js_02.js");
$pv  = (string) file_get_contents("$root/app/bms/operations/project_view.php");
ok(strpos($js1, "data: { id: projectId, part: 'summary' }") !== false, 'opening the page asks for part=summary');
ok(strpos($js1, "data: { id: projectId, part: 'lists' }") !== false, 'the lists come from part=lists');
$order = ['renderSalesOrdersFull(d.sales_orders)', 'renderInvoicesFull(d.invoices)', 'renderPurchasesFull(d.purchase_orders)', 'renderPurchases(d.purchase_orders)', 'renderGRNs(d.grns)', 'renderDNs(d.dns || [])', 'renderDOs(d.dos || [])', 'renderReturns(d.purchase_returns)', 'renderProjectDebitNotes(d.debit_notes || [])', 'renderRFQs(d.rfqs || [])'];
$pos = array_map(fn($c) => strpos($js1, $c), $order);
ok(!in_array(false, $pos, true) && $pos === array_values(array_unique($pos)) && $pos == (function ($p) { sort($p); return $p; })($pos), 'the nine lists are drawn by the same functions, in the old order');
foreach (['renderSalesOrdersFull(data.', 'renderInvoicesFull(data.', 'renderPurchasesFull(data.', 'renderPurchases(data.', 'renderGRNs(data.', 'renderDNs(data.', 'renderDOs(data.', 'renderReturns(data.', 'renderProjectDebitNotes(data.', 'renderRFQs(data.'] as $c) ok(strpos($js2, $c) === false, "renderTables() no longer draws {$c}…)");
ok(strpos($js2, "renderVouchersFull(data.payment_vouchers);") !== false && strpos($js2, "renderExpenses(data.expenses);") !== false && strpos($js2, 'renderDocs(data)') !== false, 'vouchers, expenses and documents still draw on open');
ok(strpos($js2, "\$('#countSalesOrders').text(listCount('sales_orders'));") !== false && strpos($js2, "data.counts[k]") !== false, 'overview counts read the summary counts');
preg_match("/const PV_LIST_BOXES = '([^']+)'/", $js1, $m);
$boxes = isset($m[1]) ? array_map(fn($b) => ltrim(trim($b), '#'), explode(',', $m[1])) : [];
ok(count($boxes) === 10, 'ten list containers are watched');
foreach ($boxes as $b) ok(strpos($pv, "id=\"$b\"") !== false, "#$b exists on the page");
ok(strpos($pv, "if (typeof pvWhenListsReady === 'function' && !pvWhenListsReady(smartPrint)) return;") !== false, 'Print waits for a list tab still loading');
foreach (['readers: projectData.sales_orders', 'readers: projectData.invoices', 'readers: projectData.purchase_orders', 'readers: projectData.grns', 'readers: projectData.rfqs'] as $r) {
    $k = substr($r, strlen('readers: projectData.'));
    $hits = 0;
    foreach (glob("$root/assets/js/project_view/pv_js_*.js") as $f) $hits += preg_match_all('/projectData\.' . $k . '\b/', (string) file_get_contents($f));
    ok($hits === 0, "no script reads projectData.$k (it arrives later)");
}

echo "\n── 3. Loading order (node) ──\n";
$node = trim((string) @shell_exec(stripos(PHP_OS, 'WIN') === 0 ? 'where node 2>NUL' : 'command -v node 2>/dev/null'));
if ($node === '') {
    echo "  SKIP  node not installed\n";
} else {
    $out = []; $rc = 0;
    exec('node ' . escapeshellarg(__DIR__ . '/project_view_tab_loading_sim.js') . ' 2>&1', $out, $rc);
    foreach ($out as $line) if (strpos($line, 'PASS ') === 0 || strpos($line, 'FAIL ') === 0) ok(strpos($line, 'PASS ') === 0, substr($line, 5));
    ok($rc === 0, 'simulation finished');
}

echo "\n── 4. Same data as before (needs the database) ──\n";
if (!is_file("$root/includes/config.php")) {
    echo "  SKIP  no includes/config.php (run on WAMP: php tests/test_project_view_tab_loading_cli.php 3 16)\n";
} else {
    $ids = array_map('intval', array_slice($argv, 1));
    if (!$ids) $ids = (array) json_decode((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' __ids 2>&1'), true);
    ok(count($ids) > 0, 'projects to compare: ' . implode(', ', $ids));
    $call = function (int $id, string $part) use ($root) {
        $raw = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . " __api $id " . escapeshellarg($part) . ' 2>&1');
        return [json_decode($raw, true), $raw];
    };
    foreach ($ids as $id) {
        $call($id, '-'); // first open may save a changed progress; compare from the second
        [$full, $rawF] = $call($id, '-');
        [$sum] = $call($id, 'summary');
        [$lists] = $call($id, 'lists');
        if (!is_array($full) || empty($full['success'])) { ok(is_array($full), "project $id: full answer is JSON (" . substr(trim($rawF), 0, 80) . ')'); continue; }
        $rest = $full; foreach ($LISTS as $k) unset($rest[$k]);
        $s2 = $sum; unset($s2['counts']);
        ok($s2 === $rest, "project $id: summary equals the full answer without the nine lists");
        ok(($sum['financial_summary'] ?? null) === $full['financial_summary'], "project $id: header totals identical (revenue " . $full['financial_summary']['total_revenue'] . ', expense ' . $full['financial_summary']['total_expense'] . ')');
        ok(($sum['progress_analysis'] ?? null) === $full['progress_analysis'] && ($sum['data']['progress_percent'] ?? null) === $full['data']['progress_percent'], "project $id: progress identical (" . $full['data']['progress_percent'] . ')');
        ok(($sum['counts'] ?? null) === ['sales_orders' => count($full['sales_orders']), 'invoices' => count($full['invoices']), 'purchase_orders' => count($full['purchase_orders'])], "project $id: counts equal the list lengths");
        $same = is_array($lists) && !empty($lists['success']);
        foreach ($LISTS as $k) $same = $same && ($lists[$k] ?? null) === $full[$k];
        ok($same, "project $id: the nine lists are row for row the same (" . implode(', ', array_map(fn($k) => "$k " . count($full[$k]), $LISTS)) . ')');
    }
}

echo "\nPasses: $passes\nFailures: $failures\n";
exit($failures === 0 ? 0 : 1);
