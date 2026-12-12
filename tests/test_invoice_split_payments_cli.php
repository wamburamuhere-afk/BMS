<?php
/**
 * Split receipts counted per invoice — CLI test
 *   php tests/test_invoice_split_payments_cli.php
 *
 * One Receive Payment receipt can pay several invoices of one customer. Its payments
 * row stores only the FIRST invoice in payments.invoice_id; each invoice's share is a
 * payment_allocations row. core/invoice_payments.php counts every invoice's own share.
 *
 *   1. STATIC  — files lint; the places that summed payments.invoice_id now use the
 *                helpers; the Finance menu no longer lists Invoices / Receive Payment /
 *                Purchase Orders; the Invoices page has the Receive Payment button.
 *   2. RUNTIME — (only where includes/config.php exists) a 700 receipt split 400 + 300
 *                across two invoices, plus a later 100 single payment on the second:
 *                each invoice shows its own amount and the bank account, a later
 *                Record Payment no longer over-counts the first invoice, and the
 *                delete/cancel guard sees the second invoice's payment. Rolled back.
 */
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__);

$pass = 0; $fail = 0;
function ok(bool $c, string $m): void { global $pass, $fail; if ($c) { $pass++; echo "  \033[32m✅\033[0m $m\n"; } else { $fail++; echo "  \033[31m❌ $m\033[0m\n"; } }
function section(string $t): void { echo "\n\033[1m── $t ──\033[0m\n"; }
function src(string $rel): string { global $root; $p = "$root/$rel"; return is_file($p) ? (string)file_get_contents($p) : ''; }
register_shutdown_function(function () {
    global $pass, $fail; static $done = false; if ($done) return; $done = true;
    echo "\nPasses:   \033[32m$pass\033[0m\nFailures: " . ($fail === 0 ? "\033[32m0\033[0m" : "\033[31m$fail\033[0m") . "\n";
    if ($fail > 0) exit(1);
});

// ── 1 ──
section('1. Static');
$files = ['core/invoice_payments.php', 'api/account/record_payment.php', 'api/account/save_receipt.php',
          'app/bms/invoice/invoice_view.php', 'app/bms/invoice/invoices.php', 'app/constant/accounts/receive_payment.php',
          'api/account/delete_invoice.php', 'api/account/update_invoice_status.php', 'api/account/revert_invoice_to_pending.php',
          'app/bms/sales/sales_orders.php', 'app/bms/sales/sales_order_view.php', 'api/account/get_sales_orders.php',
          'core/customer_documents.php', 'api/account/get_customer_statement.php', 'header.php'];
foreach ($files as $f) {
    $o = []; $rc = 0; exec('php -l ' . escapeshellarg("$root/$f") . ' 2>&1', $o, $rc);
    ok($rc === 0, "$f lints clean");
}

ok(strpos(src('api/account/record_payment.php'), 'invoicePaidTotal($pdo') !== false
    && strpos(src('api/account/record_payment.php'), "SUM(amount), 0) FROM payments WHERE invoice_id") === false,
    'record_payment: paid total = this invoice\'s share (no longer SUM of payments.invoice_id)');
ok(strpos(src('api/account/save_receipt.php'), 'recalcInvoicePaid($pdo') !== false && strpos(src('api/account/save_receipt.php'), "'applied'") !== false,
    'save_receipt: recomputes each invoice via the helper and returns the per-invoice split');
ok(strpos(src('app/bms/invoice/invoice_view.php'), 'invoicePaymentRows($pdo') !== false && strpos(src('app/bms/invoice/invoice_view.php'), "WHERE p.invoice_id = ?") === false,
    'invoice_view: payment history lists every payment with money on this invoice, by its share');
foreach (['api/account/delete_invoice.php', 'api/account/update_invoice_status.php', 'api/account/revert_invoice_to_pending.php'] as $f) {
    ok(strpos(src($f), 'invoiceHasPayments($pdo') !== false, "$f: payment guard sees split receipts too");
}
foreach (['app/bms/sales/sales_orders.php', 'app/bms/sales/sales_order_view.php', 'api/account/get_sales_orders.php', 'core/customer_documents.php'] as $f) {
    ok(strpos(src($f), 'invoiceAppliedPaymentsSql()') !== false, "$f: totals use each invoice's share");
}

$hdr = src('header.php');
$fs = strpos($hdr, 'aria-labelledby="financeDropdown"');
$fin = $fs !== false ? substr($hdr, $fs, strpos($hdr, '</ul>', $fs) - $fs) : '';
ok($fin !== '' && strpos($fin, "getUrl('invoices')") === false && strpos($fin, "getUrl('receive_payment')") === false
    && strpos($fin, "getUrl('purchase_orders')") === false && strpos($fin, "getUrl('payment_vouchers')") !== false && strpos($fin, "getUrl('revenue')") !== false,
    'Finance menu: no Invoices / Receive Payment / Purchase Orders; Payment Vouchers and Revenue stay');
$ps = strpos($hdr, 'aria-labelledby="purchasesDropdown"');
ok($ps !== false && strpos(substr($hdr, $ps, strpos($hdr, '</ul>', $ps) - $ps), "getUrl('purchase_orders')") !== false, 'Purchase Orders still under Procurement');
$inv = src('app/bms/invoice/invoices.php');
ok(strpos($inv, "getUrl('receive_payment')") !== false && strpos($inv, 'id="btnReceivePayment"') !== false, 'Invoices page has the Receive Payment button');
ok(strpos(src('app/constant/accounts/receive_payment.php'), "getUrl('customer_deposits')") !== false, 'Receive Payment still links Customer Deposits');

// ── 2 ──
if (!is_file("$root/includes/config.php")) {
    section('2. Runtime');
    ok(true, 'no includes/config.php here — runtime section skipped');
    exit;
}
require_once "$root/roots.php";
require_once "$root/core/invoice_payments.php";
global $pdo;

section('2. Runtime — 700 receipt split 400 + 300, then 100 single (rolled back)');
try {
    $bank = (int)$pdo->query("SELECT account_id FROM accounts WHERE status='active' AND account_type='asset' AND cash_flow_category='cash' ORDER BY account_id LIMIT 1")->fetchColumn();
    $cust = (int)$pdo->query("SELECT customer_id FROM customers WHERE status='active' ORDER BY customer_id LIMIT 1")->fetchColumn();
    if ($bank <= 0 || $cust <= 0) { ok(false, 'need a cash account + a customer'); exit; }
    $pdo->beginTransaction();
    $uid = substr(uniqid('', true), -8);
    $mk = function (string $num, float $total) use ($pdo, $cust) {
        $pdo->prepare("INSERT INTO invoices (invoice_number, customer_id, invoice_date, due_date, subtotal, grand_total, paid_amount, balance_due, status, currency, created_by)
                       VALUES (?, ?, CURDATE(), CURDATE(), ?, ?, 0, ?, 'approved', 'TZS', 4)")->execute([$num, $cust, $total, $total, $total]);
        return (int)$pdo->lastInsertId();
    };
    $i1 = $mk("__SPL-A-$uid", 400.00);
    $i2 = $mk("__SPL-B-$uid", 600.00);
    $i3 = $mk("__SPL-C-$uid", 500.00);

    $pdo->prepare("INSERT INTO payments (payment_number, invoice_id, customer_id, payment_date, amount, currency, payment_method, received_into_account_id, status, received_by, created_by)
                   VALUES (?, ?, ?, CURDATE(), 700.00, 'TZS', 'bank_transfer', ?, 'completed', 4, 4)")->execute(["__RCP-$uid", $i1, $cust, $bank]);
    $pid = (int)$pdo->lastInsertId();
    $al = $pdo->prepare("INSERT INTO payment_allocations (payment_id, payment_kind, target_type, target_id, allocated_amount) VALUES (?, 'customer', 'invoice', ?, ?)");
    $al->execute([$pid, $i1, 400.00]);
    $al->execute([$pid, $i2, 300.00]);
    recalcInvoicePaid($pdo, $i1, date('Y-m-d'));
    recalcInvoicePaid($pdo, $i2, date('Y-m-d'));

    ok(abs(invoicePaidTotal($pdo, $i1) - 400) < 0.01, 'first invoice paid 400 (not the whole 700)');
    ok(abs(invoicePaidTotal($pdo, $i2) - 300) < 0.01, 'second invoice paid 300');
    ok(abs(invoicePaidTotal($pdo, $i3)) < 0.01 && !invoiceHasPayments($pdo, $i3), 'third invoice, left out of the receipt, stays unpaid');
    $st = $pdo->query("SELECT status, balance_due FROM invoices WHERE invoice_id IN ($i1,$i2) ORDER BY invoice_id")->fetchAll(PDO::FETCH_ASSOC);
    ok($st[0]['status'] === 'paid' && $st[1]['status'] === 'partial' && abs((float)$st[1]['balance_due'] - 300) < 0.01, 'statuses: paid / partial (balance 300)');
    ok(invoiceHasPayments($pdo, $i2), 'second invoice counts as paid for the delete/cancel guard (its id is not in payments.invoice_id)');

    $rows = invoicePaymentRows($pdo, $i2);
    ok(count($rows) === 1 && abs((float)$rows[0]['applied_amount'] - 300) < 0.01 && (int)$rows[0]['split_count'] === 2
        && (int)$rows[0]['received_into_account_id'] === $bank && $rows[0]['received_account_name'] !== null,
        'second invoice\'s history: the receipt, its 300 share, split across 2, with the bank account');

    // A later single-invoice payment (Record Payment) on the second invoice.
    $pdo->prepare("INSERT INTO payments (payment_number, invoice_id, customer_id, payment_date, amount, currency, payment_method, received_into_account_id, status, received_by, created_by)
                   VALUES (?, ?, ?, CURDATE(), 100.00, 'TZS', 'cash', ?, 'completed', 4, 4)")->execute(["__PAY-$uid", $i2, $cust, $bank]);
    recalcInvoicePaid($pdo, $i2, date('Y-m-d'));
    ok(abs(invoicePaidTotal($pdo, $i2) - 400) < 0.01, 'second invoice: 300 share + 100 single = 400');
    ok(abs(invoicePaidTotal($pdo, $i1) - 400) < 0.01, 'first invoice unchanged at 400');

    $shares = paymentInvoiceShares($pdo, $pid);
    ok(count($shares) === 2 && abs($shares[0]['amount'] + $shares[1]['amount'] - 700) < 0.01, 'receipt shares list both invoices, totalling 700');

    $pdo->rollBack();
    ok(true, 'rolled back');
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    ok(false, 'runtime error: ' . $e->getMessage());
}
