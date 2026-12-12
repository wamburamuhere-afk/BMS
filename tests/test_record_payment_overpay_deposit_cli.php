<?php
/**
 * Record Payment: no overpayment; customer deposit card on Record Payment and Receive Payment — CLI test
 *   php tests/test_record_payment_overpay_deposit_cli.php
 *
 *   1. STATIC  — files lint; record_payment.php refuses an amount above the invoice's
 *                balance (row-locked, before the payment row is written); the Record
 *                Payment form blocks Save and no longer says an overpayment "will be
 *                recorded as credit"; both forms show the deposit card only when the
 *                customer's unused deposit is above zero and use the existing
 *                apply_customer_advance.php; the new strings have Swahili text.
 *   2. RUNTIME — (SQLite, no MySQL needed) the balance the server check uses counts a
 *                single payment, a split-receipt share and an applied deposit, so a
 *                Record Payment after a deposit was used is capped at what is really left.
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
foreach (['api/account/record_payment.php', 'app/bms/invoice/payment_create.php',
          'app/constant/accounts/receive_payment.php', 'lang/sw.php'] as $f) {
    $o = []; $rc = 0; exec('php -l ' . escapeshellarg("$root/$f") . ' 2>&1', $o, $rc);
    ok($rc === 0, "$f lints");
}

$rp = src('api/account/record_payment.php');
$posCheck  = strpos($rp, 'NO OVERPAYMENT');
$posInsert = strpos($rp, 'INSERT INTO payments');
$posBegin  = strpos($rp, '$pdo->beginTransaction();');
ok($posCheck !== false, 'record_payment.php has the overpayment check');
ok($posCheck !== false && $posInsert !== false && $posCheck < $posInsert, 'the check runs before the payment row is written');
ok($posBegin !== false && $posCheck > $posBegin, 'the check runs inside the transaction');
ok(strpos($rp, 'SELECT grand_total FROM invoices WHERE invoice_id = ? FOR UPDATE') !== false, 'the invoice row is locked while checking');
ok((bool)preg_match('/\$outstanding\s*=\s*round\(.*invoicePaidTotal\(\$pdo/', $rp), 'balance = grand total − invoicePaidTotal (all shares)');
ok(strpos($rp, 'if ($amount > $outstanding + 0.01)') !== false, 'amount above the balance is refused');

$pc = src('app/bms/invoice/payment_create.php');
ok(strpos($pc, 'overpayment will be recorded as credit') === false, 'Record Payment no longer says overpayment becomes credit');
ok(strpos($pc, "function isOverpaid(amt)") !== false, 'Record Payment has an overpayment test');
ok(strpos($pc, "$('#btn-save-payment').prop('disabled', over)") !== false, 'Save is disabled while the amount is above the balance');
ok((bool)preg_match("/on\('submit'.*?isOverpaid\(payAmt\).*?return;/s", $pc), 'submit is stopped with a message when overpaid');
ok(strpos($pc, "core/customer_advance.php") !== false, 'Record Payment loads the deposit helpers');
ok(strpos($pc, '$deposit_available = canEdit(\'invoices\') ? customerAdvanceAvailable(') !== false, 'Record Payment reads the customer deposit left');
ok(strpos($pc, '<?php if ($deposit_available > 0.004 && $deposit_apply_max > 0.004): ?>') !== false, 'deposit card renders only when the deposit is above zero');
ok(strpos($pc, 'min($deposit_available, (float)$invoice[\'balance_due\'])') !== false, 'deposit amount is capped at the lower of deposit left and balance');
ok(strpos($pc, "api/account/apply_customer_advance.php") !== false, 'Record Payment applies through apply_customer_advance.php');

$rv = src('app/constant/accounts/receive_payment.php');
ok(strpos($rv, 'id="depositCard" class="card border shadow-sm mb-3 d-none"') !== false, 'Receive Payment deposit card starts hidden');
ok(strpos($rv, "api/account/get_customer_advances.php") !== false, 'Receive Payment reads the customer deposit');
ok(strpos($rv, 'if (avail <= 0.004) return;') !== false, 'Receive Payment keeps the card hidden at zero');
ok(strpos($rv, 'Math.min(depositAvailable, bal)') !== false, 'Receive Payment caps at the lower of deposit left and invoice balance');
ok(strpos($rv, "api/account/apply_customer_advance.php") !== false, 'Receive Payment applies through apply_customer_advance.php');
ok(substr_count($rv, 'hideDeposit();') >= 3, 'the card is hidden again on clear / no customer / reload');

$sw = include "$root/lang/sw.php";
foreach (['Customer deposit available', 'Use deposit for this invoice', 'Amount to use from deposit',
          'The amount ({0}) is more than the balance due on this invoice ({1}). Enter {1} or less.',
          'This amount is more than the balance due. Payment cannot be more than the balance due. Lower the amount to save.'] as $k) {
    ok(isset($sw[$k]) && $sw[$k] !== '', "Swahili: $k");
}

// ── 2 ──
section('2. Runtime (SQLite)');
if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) { echo "  SKIP: no pdo_sqlite\n"; exit; }
require_once "$root/core/invoice_payments.php";
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE TABLE invoices (invoice_id INTEGER PRIMARY KEY, grand_total REAL)");
$pdo->exec("CREATE TABLE payments (payment_id INTEGER PRIMARY KEY, invoice_id INTEGER, amount REAL, status TEXT, payment_date TEXT)");
$pdo->exec("CREATE TABLE payment_allocations (id INTEGER PRIMARY KEY, payment_id INTEGER, target_type TEXT, target_id INTEGER, allocated_amount REAL)");
$pdo->exec("INSERT INTO invoices VALUES (1, 1000)");
// single Record Payment 200
$pdo->exec("INSERT INTO payments VALUES (10, 1, 200, 'completed', '2026-12-01')");
// split receipt 500: 150 to invoice 1, 350 to another invoice
$pdo->exec("INSERT INTO payments VALUES (11, 1, 500, 'completed', '2026-12-02')");
$pdo->exec("INSERT INTO payment_allocations (payment_id, target_type, target_id, allocated_amount) VALUES (11,'invoice',1,150),(11,'invoice',2,350)");
// customer deposit 400 (advance), 300 of it applied to invoice 1
$pdo->exec("INSERT INTO payments VALUES (12, NULL, 400, 'completed', '2026-12-03')");
$pdo->exec("INSERT INTO payment_allocations (payment_id, target_type, target_id, allocated_amount) VALUES (12,'advance',7,400),(12,'invoice',1,300)");
// a voided payment must not count
$pdo->exec("INSERT INTO payments VALUES (13, 1, 999, 'cancelled', '2026-12-04')");

$outstanding = round(1000 - invoicePaidTotal($pdo, 1), 2);
ok(abs($outstanding - 350.0) < 0.001, "balance left = 1000 − (200 + 150 + 300 deposit) = 350 (got $outstanding)");
$refuse = fn(float $amt) => $amt > $outstanding + 0.01;
ok(!$refuse(350.00), 'paying exactly the balance (350) is allowed');
ok(!$refuse(100.00), 'paying part of it (100) is allowed');
ok($refuse(350.02), 'paying 350.02 is refused');
ok($refuse(1000.00), 'paying the full grand total again is refused');
