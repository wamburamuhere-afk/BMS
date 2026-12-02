<?php
/**
 * One table/card switch per page on desktop.
 * Pages with their own switch mark their table data-bms-toggle="off" so
 * assets/js/bms-mobile-cards.js does not add a second one.
 *
 * Run: php tests/test_single_view_toggle_cli.php
 */
$root = dirname(__DIR__);
$pass = 0; $fail = 0;
function ok($cond, $label) {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  $label\n"; } else { $fail++; echo "  FAIL  $label\n"; }
}
$src = function ($f) use ($root) { return (string) file_get_contents("$root/$f"); };

$pages = [
    'app/bms/operations/projects.php'          => 'projectsTable',
    'app/bms/operations/sub_contractors.php'   => 'scTable',
    'app/constant/accounts/payment_vouchers.php' => 'vouchersTable',
    'app/constant/accounts/petty_cash.php'     => 'transactionsTable',
    'app/constant/document/document_library.php' => 'documentsTable',
    'app/constant/settings/login_history.php'  => 'loginTable',
];
foreach ($pages as $file => $id) {
    preg_match('/<table[^\n]*id="' . $id . '"[^\n]*>/', $src($file), $m);
    ok(isset($m[0]) && strpos($m[0], 'data-bms-toggle="off"') !== false, "$file: #$id has its own switch only");
}

ok(preg_match("/'own_toggle'\s*=>\s*true/", $src('app/bms/purchase/purchase_returns.php')) === 1, 'Purchase Returns asks the shared table for its own switch only');
$shared = $src('includes/tables/purchase_returns_table.php');
ok(preg_match("/'own_toggle'\s*=>\s*false/", $shared) === 1, 'Shared returns table keeps the automatic switch by default (Supplier Details)');
ok(strpos($shared, 'data-bms-toggle="off"') !== false, 'Shared returns table can turn the automatic switch off');

$js = $src('assets/js/bms-mobile-cards.js');
ok(strpos($js, "getAttribute('data-bms-toggle') === 'off'") !== false, 'Script reads data-bms-toggle');
ok(strpos($js, 'if (hasOwnToggle(tableEl)) return;') !== false, 'No second set of buttons is added');
ok(strpos($js, '!isMobile() && hasOwnToggle(table)') !== false, 'An old saved card choice cannot hide the table on desktop');

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
