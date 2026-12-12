<?php
/**
 * Receipt ledger posting by project and warehouse — CLI test
 *   php tests/test_receipt_ledger_dimensions_cli.php
 *
 * A Receive Payment receipt can pay invoices from different projects and warehouses.
 * Each invoice's share must reach the general ledger on THAT invoice's project and
 * warehouse (one Dr Bank / Cr AR entry per project+warehouse group), Record Payment and
 * advance applications must carry the invoice's warehouse too, and voiding must reverse
 * every part with its own project and warehouse.
 *
 *   1. STATIC  — files lint; save_receipt groups by project+warehouse; record_payment and
 *                apply_customer_advance pass the invoice's warehouse; reversal loops.
 *   2. RUNTIME — the real money_in_posting.php functions against an in-memory SQLite
 *                ledger (postLedgerEntry stubbed, balance enforced). No MySQL needed;
 *                skipped when pdo_sqlite is missing.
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
foreach (['core/money_in_posting.php', 'api/account/save_receipt.php', 'api/account/record_payment.php',
          'core/customer_advance.php', 'api/account/apply_customer_advance.php', 'api/account/void_payment.php'] as $f) {
    $o = []; $rc = 0; exec('php -l ' . escapeshellarg("$root/$f") . ' 2>&1', $o, $rc);
    ok($rc === 0, "$f lints clean");
}
$rcp = src('api/account/save_receipt.php');
ok(strpos($rcp, 'project_id, warehouse_id, currency') !== false, 'save_receipt reads each invoice\'s project and warehouse');
ok(strpos($rcp, 'postReceiptByDimension(') !== false, 'save_receipt posts via postReceiptByDimension');
ok(strpos($rcp, "throw new Exception(depositPostReasonMessage") !== false, 'save_receipt still fails loudly');
$rec = src('api/account/record_payment.php');
ok(strpos($rec, "\$invoice['warehouse_id']") !== false, 'record_payment passes the invoice\'s warehouse');
$adv = src('api/account/apply_customer_advance.php');
ok(strpos($adv, 'project_id, warehouse_id') !== false && strpos($adv, '$warehouse_id);') !== false, 'advance application passes the invoice\'s warehouse');
$mi = src('core/money_in_posting.php');
ok(strpos($mi, "entity_type='payment' AND entity_id=? AND status='posted' ORDER BY entry_id") !== false, 'reversal reads every payment entry, not just one');

// ── 2 ──
section('2. Runtime (in-memory ledger)');
if (!extension_loaded('pdo_sqlite')) { ok(true, 'pdo_sqlite not available — runtime section skipped'); exit; }

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec("CREATE TABLE journal_entries (entry_id INTEGER PRIMARY KEY AUTOINCREMENT, entity_type TEXT, entity_id INT, status TEXT, project_id INT, warehouse_id INT, entry_date TEXT, description TEXT)");
$pdo->exec("CREATE TABLE journal_entry_items (entry_id INT, account_id INT, type TEXT, amount REAL, description TEXT)");
// Stubs loaded BEFORE the real helper (ledger_post.php / gl_accounts.php are function_exists-guarded).
function postLedgerEntry($pdo, $d, $lines, $pid, $eid, $et, $date, $uid, $wh = null) {
    $dr = 0; $cr = 0;
    foreach ($lines as $l) { if ($l['type'] === 'debit') $dr += $l['amount']; else $cr += $l['amount']; }
    if (abs($dr - $cr) > 0.01) throw new Exception('unbalanced');
    $pdo->prepare("INSERT INTO journal_entries (entity_type,entity_id,status,project_id,warehouse_id,entry_date,description) VALUES (?,?,'posted',?,?,?,?)")
        ->execute([$et, $eid, $pid, $wh, $date, $d]);
    $id = (int)$pdo->lastInsertId();
    foreach ($lines as $l) $pdo->prepare("INSERT INTO journal_entry_items VALUES (?,?,?,?,?)")->execute([$id, $l['account_id'], $l['type'], $l['amount'], $l['description'] ?? null]);
    return $id;
}
function arAccountId($pdo) { return 1200; }
function gl_account_active($pdo, $id) { return $id > 0; }
require $root . '/core/money_in_posting.php';

const BANK = 1000; const AR = 1200;
$r = postReceiptByDimension($pdo, 55, BANK, [
    ['project_id' => 1, 'warehouse_id' => 1,    'amount' => 400, 'label' => 'INV-1'],
    ['project_id' => 2, 'warehouse_id' => null, 'amount' => 300, 'label' => 'INV-2'],
], '2026-12-12', 'Receipt RCP-1 — 2 invoice(s)', 7);
ok(!empty($r['posted']) && count($r['entry_ids']) === 2, 'a 700 receipt over two projects posts two entries');
$rows = $pdo->query("SELECT project_id, warehouse_id,
                            (SELECT SUM(amount) FROM journal_entry_items i WHERE i.entry_id=e.entry_id AND i.type='debit' AND i.account_id=" . BANK . ") d,
                            (SELECT SUM(amount) FROM journal_entry_items i WHERE i.entry_id=e.entry_id AND i.type='credit' AND i.account_id=" . AR . ") c
                       FROM journal_entries e WHERE entity_type='payment' AND entity_id=55 ORDER BY entry_id")->fetchAll(PDO::FETCH_ASSOC);
ok((int)$rows[0]['project_id'] === 1 && (int)$rows[0]['warehouse_id'] === 1 && (float)$rows[0]['d'] == 400 && (float)$rows[0]['c'] == 400, 'INV-1 share: Dr Bank / Cr AR 400 on project 1, warehouse 1');
ok((int)$rows[1]['project_id'] === 2 && $rows[1]['warehouse_id'] === null && (float)$rows[1]['d'] == 300 && (float)$rows[1]['c'] == 300, 'INV-2 share: Dr Bank / Cr AR 300 on project 2, no warehouse');
$again = postReceiptByDimension($pdo, 55, BANK, [['project_id' => 1, 'warehouse_id' => 1, 'amount' => 700, 'label' => '']], '2026-12-12', 'x', 7);
ok(empty($again['posted']) && ($again['reason'] ?? '') === 'already_posted', 're-posting the same receipt does nothing');

$one = postReceiptByDimension($pdo, 56, BANK, [['project_id' => 3, 'warehouse_id' => 4, 'amount' => 250, 'label' => 'INV-3']], '2026-12-12', 'Receipt RCP-2 — 1 invoice(s)', 7);
$h = $pdo->query("SELECT description, warehouse_id FROM journal_entries WHERE entity_id=56")->fetch(PDO::FETCH_ASSOC);
ok(count($one['entry_ids']) === 1 && $h['description'] === 'Receipt RCP-2 — 1 invoice(s)' && (int)$h['warehouse_id'] === 4, 'one project+warehouse still posts one plain entry, now with its warehouse');

$v = reversePaymentReceived($pdo, 55, 7);
ok(!empty($v['reversed']) && count($v['entry_ids']) === 2, 'void posts a contra for each part');
$net = $pdo->query("SELECT e.project_id, ROUND(SUM(CASE WHEN i.type='debit' THEN i.amount ELSE -i.amount END),2)
                      FROM journal_entry_items i JOIN journal_entries e ON e.entry_id=i.entry_id
                     WHERE e.entity_id=55 AND i.account_id=" . BANK . " GROUP BY e.project_id")->fetchAll(PDO::FETCH_KEY_PAIR);
ok(abs((float)$net[1]) < 0.001 && abs((float)$net[2]) < 0.001, 'after void the bank nets to zero on each project');
ok((int)$pdo->query("SELECT warehouse_id FROM journal_entries WHERE entity_type='payment_void' AND entity_id=55 AND project_id=1")->fetchColumn() === 1, 'the contra keeps its warehouse');
$v2 = reversePaymentReceived($pdo, 55, 7);
ok(($v2['reason'] ?? '') === 'already_reversed', 'voiding twice does nothing more');

$p = postPaymentReceived($pdo, 57, BANK, 1000, '2026-12-12', 'R', 'Payment', 5, 7, 50, 1300, 9);
$h = $pdo->query("SELECT project_id, warehouse_id FROM journal_entries WHERE entity_type='payment' AND entity_id=57")->fetch(PDO::FETCH_ASSOC);
ok(!empty($p['posted']) && (int)$h['project_id'] === 5 && (int)$h['warehouse_id'] === 9, 'Record Payment (with withholding tax) posts on the invoice\'s project and warehouse');
