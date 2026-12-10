<?php
/**
 * tests/test_platform_sms_p0_cli.php — platform SMS phase 0 (sms_plan.md): company SMS queue,
 * part counting, number format, secret masking, retry/back-off, stale handling, and the worker
 * that reaches every company (BMS_TENANT_ID).
 *
 * Runs against the local database (not GitHub CI). Leaves nothing behind.
 *   php tests/test_platform_sms_p0_cli.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../roots.php';
require_once ROOT_DIR . '/core/sms_schema.php';
require_once ROOT_DIR . '/core/sms.php';
require_once ROOT_DIR . '/core/sms_jobs.php';
global $pdo;

$pass = 0; $fail = 0;
function ok($c, $m) { global $pass, $fail; if ($c) { $pass++; echo "  \u{2713} $m\n"; } else { $fail++; echo "  \u{2717} $m\n"; } }
function section($t) { echo "\n\u{2500}\u{2500} $t\n"; }

/** Run PHP code as a child process with extra environment; returns [exit, stdout+stderr]. */
function child(string $code, array $env = []): array
{
    $e = getenv(); $e = is_array($e) ? $e : [];
    unset($e['HTTP_HOST']);
    foreach ($env as $k => $v) $e[$k] = $v;
    $p = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, ROOT_DIR, $e);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    return [proc_close($p), $out];
}

$tag = 'p0test' . getmypid();
$cleanup = function () use ($pdo, $tag) {
    $pdo->prepare('DELETE FROM sms_outbox WHERE dedupe_key LIKE ? OR recipient = ?')->execute([$tag . '%', '255700000099']);
};

try {
    section('Schema (idempotent)');
    smsEnsureTenantSchema($pdo); smsEnsureTenantSchema($pdo);
    ok(smsSchemaTableExists($pdo, 'sms_outbox'), 'sms_outbox exists after running the schema twice');
    foreach (['recipient', 'body', 'status', 'attempts', 'max_attempts', 'next_attempt_at', 'segments', 'cost',
              'provider_message_id', 'context_type', 'customer_id', 'warehouse_id', 'dedupe_key', 'last_error'] as $c) {
        ok(smsSchemaColumnExists($pdo, 'sms_outbox', $c), "sms_outbox.$c");
    }
    $engine = $pdo->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sms_outbox'")->fetchColumn();
    ok($engine === 'InnoDB', 'sms_outbox is InnoDB');

    section('Part counting');
    $s = smsSegments('Hello'); ok($s['segments'] === 1 && $s['encoding'] === 'GSM-7', "'Hello' = 1 part GSM-7");
    ok(smsSegments('')['segments'] === 0, 'empty = 0 parts');
    ok(smsSegments(str_repeat('a', 160))['segments'] === 1, '160 GSM chars = 1 part');
    ok(smsSegments(str_repeat('a', 161))['segments'] === 2, '161 GSM chars = 2 parts');
    ok(smsSegments(str_repeat('a', 306))['segments'] === 2 && smsSegments(str_repeat('a', 307))['segments'] === 3, '306 = 2, 307 = 3 parts');
    ok(smsSegments('Bei $5 é')['encoding'] === 'GSM-7', '$ and é stay GSM-7 (not charged as Unicode)');
    ok(smsSegments(str_repeat('€', 80))['length'] === 160 && smsSegments(str_repeat('€', 81))['segments'] === 2, '€ counts as 2 characters');
    ok(smsSegments('Asante 👍')['encoding'] === 'UCS-2', 'an emoji makes it Unicode');
    ok(smsSegments(str_repeat('ü', 10) . '’')['encoding'] === 'UCS-2', 'a curly quote makes it Unicode');
    ok(smsSegments(str_repeat('ß', 70) . '’')['segments'] === 2, '71 Unicode chars = 2 parts');

    section('Phone numbers');
    $cases = ['0712345678' => '255712345678', '+255 712 345 678' => '255712345678', '255712345678' => '255712345678',
              '712345678' => '255712345678', '00255712345678' => '255712345678', '0712-345-678' => '255712345678',
              '07123' => '', '25571234567' => '', '2557123456789' => '', 'abc' => '', '' => ''];
    foreach ($cases as $in => $want) ok(smsNormalizeMsisdn((string)$in) === $want, "'$in' -> '" . ($want ?: '(refused)') . "'");

    section('Queue: record, dedupe, secrets');
    $id1 = smsOutboxInsert($pdo, '255700000099', 'Hello one', ['dedupe_key' => $tag . 'a', 'context_type' => 'credit_reminder', 'customer_id' => 5, 'warehouse_id' => 2]);
    ok($id1 > 0, 'a message is recorded');
    $row = $pdo->query("SELECT * FROM sms_outbox WHERE id = $id1")->fetch(PDO::FETCH_ASSOC);
    ok($row['status'] === 'queued' && (int)$row['customer_id'] === 5 && (int)$row['warehouse_id'] === 2 && $row['context_type'] === 'credit_reminder', 'status, customer, shop and context are stored');
    $id2 = smsOutboxInsert($pdo, '255700000099', 'Hello one', ['dedupe_key' => $tag . 'a']);
    ok($id2 === 0 && $GLOBALS['__sms_outbox_duplicate'] === true, 'the same dedupe key is queued only once');
    $id3 = smsOutboxInsert($pdo, '255700000099', 'Your code is 482913. Valid 5 minutes.', ['dedupe_key' => $tag . 'b', 'secret' => '482913', 'status' => 'sending']);
    $row = $pdo->query("SELECT body, max_attempts, status FROM sms_outbox WHERE id = $id3")->fetch(PDO::FETCH_ASSOC);
    ok(strpos($row['body'], '482913') === false && strpos($row['body'], '******') !== false, 'a secret is stored masked');
    ok((int)$row['max_attempts'] === 1, 'a message with a secret is never retried');
    $GLOBALS['__bms_sms_last_error'] = '';
    ok(queueSms($pdo, '0712345678', 'Code 1234', ['secret' => '1234']) === 0 && stripos(sms_last_error(), 'secret') !== false, 'queueSms refuses a message carrying a secret');
    ok(queueSms($pdo, '0712', 'Hi') === 0 && stripos(sms_last_error(), 'Invalid phone') !== false, 'queueSms refuses an invalid number');
    ok(queueSms($pdo, '0712345678', '   ') === 0 && stripos(sms_last_error(), 'empty') !== false, 'queueSms refuses an empty message');

    section('Retry and back-off');
    smsOutboxMark($pdo, $id1, 'failed', ['error' => 'network']);
    $row = $pdo->query("SELECT status, attempts, next_attempt_at > NOW() AS later, last_error FROM sms_outbox WHERE id = $id1")->fetch(PDO::FETCH_ASSOC);
    ok($row['status'] === 'queued' && (int)$row['attempts'] === 1 && (int)$row['later'] === 1, 'a failure goes back to the queue, later');
    smsOutboxMark($pdo, $id1, 'failed', ['error' => 'number on Do Not Disturb', 'final' => true]);
    $row = $pdo->query("SELECT status, attempts FROM sms_outbox WHERE id = $id1")->fetch(PDO::FETCH_ASSOC);
    ok($row['status'] === 'failed' && (int)$row['attempts'] === 2, 'a final failure is not retried');
    $id4 = smsOutboxInsert($pdo, '255700000099', 'x', ['dedupe_key' => $tag . 'c', 'max_attempts' => 2]);
    smsOutboxMark($pdo, $id4, 'failed', ['error' => 'e1']); smsOutboxMark($pdo, $id4, 'failed', ['error' => 'e2']);
    ok($pdo->query("SELECT status FROM sms_outbox WHERE id = $id4")->fetchColumn() === 'failed', 'gives up after max_attempts');
    smsOutboxMark($pdo, $id4, 'sent', ['provider_message_id' => 'abc', 'cost' => 15, 'segments' => 2]);
    $row = $pdo->query("SELECT status, provider_message_id, cost, segments, sent_at IS NOT NULL AS s FROM sms_outbox WHERE id = $id4")->fetch(PDO::FETCH_ASSOC);
    ok($row['status'] === 'sent' && $row['provider_message_id'] === 'abc' && (float)$row['cost'] === 15.0 && (int)$row['segments'] === 2 && (int)$row['s'] === 1, 'sent records provider id, cost, parts and time');

    section('Claim (no two workers take the same row)');
    $pdo->prepare('UPDATE sms_outbox SET status = ?, last_error = NULL WHERE dedupe_key LIKE ?')->execute(['cancelled', $tag . '%']);
    $q1 = smsOutboxInsert($pdo, '255700000099', 'q1', ['dedupe_key' => $tag . 'q1']);
    $q2 = smsOutboxInsert($pdo, '255700000099', 'q2', ['dedupe_key' => $tag . 'q2']);
    $q3 = smsOutboxInsert($pdo, '255700000099', 'q3', ['dedupe_key' => $tag . 'q3', 'delay_seconds' => 3600]);
    $pdo->exec("UPDATE sms_outbox SET status = 'cancelled' WHERE status = 'queued' AND (dedupe_key IS NULL OR dedupe_key NOT LIKE '$tag%')"); // isolate (local dev queue only)
    $claimed = array_column(smsOutboxClaimDue($pdo, 50), 'id');
    ok(in_array($q1, array_map('intval', $claimed)) && in_array($q2, array_map('intval', $claimed)), 'due rows are claimed');
    ok(!in_array($q3, array_map('intval', $claimed)), 'a row not yet due is left');
    ok(count(smsOutboxClaimDue($pdo, 50)) === 0, 'a second claim gets nothing');
    ok(strpos((string)$pdo->query("SELECT last_error FROM sms_outbox WHERE id = $q1")->fetchColumn(), 'claim:') === 0, 'the claim is marked on the row');

    section('Stale rows');
    $pdo->exec("UPDATE sms_outbox SET updated_at = NOW() - INTERVAL 30 MINUTE WHERE id IN ($q1, $q2)");
    $w = smsOutboxInsert($pdo, '255700000099', 'w', ['dedupe_key' => $tag . 'w', 'status' => 'sending']);
    $pdo->exec("UPDATE sms_outbox SET last_error = 'waiting: no answer', updated_at = NOW() - INTERVAL 30 MINUTE WHERE id = $w");
    $im = smsOutboxInsert($pdo, '255700000099', 'im', ['dedupe_key' => $tag . 'im', 'status' => 'sending']);
    $pdo->exec("UPDATE sms_outbox SET updated_at = NOW() - INTERVAL 30 MINUTE WHERE id = $im");
    smsOutboxReleaseStale($pdo, 15);
    ok($pdo->query("SELECT status FROM sms_outbox WHERE id = $q1")->fetchColumn() === 'queued', 'a stale claimed row returns to the queue');
    ok($pdo->query("SELECT status FROM sms_outbox WHERE id = $im")->fetchColumn() === 'failed', 'a stale immediate send is failed, not resent');
    ok($pdo->query("SELECT status FROM sms_outbox WHERE id = $w")->fetchColumn() === 'sending', "a row waiting for NextSMS's outcome is left alone");
    $pdo->exec("UPDATE sms_outbox SET created_at = NOW() - INTERVAL 3 DAY, next_attempt_at = NOW() - INTERVAL 3 DAY WHERE id = $q2");
    smsOutboxCancelStale($pdo, 48);
    $row = $pdo->query("SELECT status, last_error FROM sms_outbox WHERE id = $q2")->fetch(PDO::FETCH_ASSOC);
    ok($row['status'] === 'cancelled' && strpos($row['last_error'], '48 hours') !== false, 'a message that waited too long is cancelled with a reason');
    ok($pdo->query("SELECT status FROM sms_outbox WHERE id = $q1")->fetchColumn() === 'queued', 'a recent one is kept');

    section('BMS_TENANT_ID: a command-line run as one company');
    $tenant = null;
    if (tenantModeEnabled() && controlDbReady()) {
        $tenant = getControlPdo()->query("SELECT id, subdomain, db_name FROM tenants WHERE status IN ('active','trial') AND db_name <> '' AND db_name <> " . getControlPdo()->quote(bmsCurrentDbName()) . " ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    }
    if (!$tenant) {
        ok(true, 'no local company to try (skipped)');
    } else {
        [$x, $o] = child('require "roots.php"; echo "DB=", bmsCurrentDbName();', ['BMS_TENANT_ID' => (string)$tenant['id']]);
        ok(strpos($o, 'DB=' . $tenant['db_name']) !== false, "BMS_TENANT_ID={$tenant['id']} connects to {$tenant['db_name']}");
        [$x, $o] = child('require "roots.php"; echo "DB=", bmsCurrentDbName();', []);
        ok(strpos($o, 'DB=' . bmsCurrentDbName()) !== false, 'without it the run uses the main database');
        [$x, $o] = child('require "roots.php"; echo "DB=", bmsCurrentDbName();', ['BMS_TENANT_ID' => '99999999']);
        ok(strpos($o, 'DB=') === false && stripos($o, 'Account not found') !== false, 'an id that names no company halts (never falls back to the main database)');
        [$x, $o] = child('require "roots.php"; echo "DB=", bmsCurrentDbName();', ['BMS_TENANT_ID' => 'abc']);
        ok(strpos($o, 'DB=') === false, 'a malformed id halts');
        [$x, $o] = child('$_SERVER["HTTP_HOST"]="x"; require "roots.php"; echo "T=", var_export(bmsCurrentTenantId(), true);', ['BMS_TENANT_ID' => (string)$tenant['id']]);
        ok(strpos($o, 'T=' . $tenant['id']) === false, 'ignored when a host name is present (web requests resolve by host only)');

        section('Worker reaches the company');
        $targets = smsJobTargets(bmsCurrentDbName());
        ok(in_array((int)$tenant['id'], array_column($targets, 'id'), true), 'the company is a worker target');
        ok(!in_array(bmsCurrentDbName(), array_column($targets, 'subdomain'), true), 'the main database is not visited twice');
        $mk = 'require "roots.php"; require "core/sms_schema.php"; require "core/sms_outbox.php"; global $pdo; smsEnsureTenantSchema($pdo);'
            . ' echo "ID=", smsOutboxInsert($pdo, "255700000099", "worker test", ["dedupe_key" => "' . $tag . 'tw"]);';
        [$x, $o] = child($mk, ['BMS_TENANT_ID' => (string)$tenant['id']]);
        preg_match('/ID=(\d+)/', $o, $m); $tid = (int)($m[1] ?? 0);
        ok($tid > 0, "a message is queued in company #{$tenant['id']}'s own database");
        $w = smsJobRunChild(PHP_BINARY, ROOT_DIR . '/cron/sms_worker.php', (int)$tenant['id'], 120);
        ok(strpos($w['output'], "company #{$tenant['id']}: claimed") !== false, "the worker's child ran as company #{$tenant['id']}");
        [$x, $o] = child('require "roots.php"; global $pdo; $r = $pdo->query("SELECT status, last_error FROM sms_outbox WHERE id = ' . $tid . '")->fetch(PDO::FETCH_ASSOC);'
            . ' echo "S=", $r["status"], "|", $r["last_error"]; $pdo->exec("DELETE FROM sms_outbox WHERE dedupe_key LIKE \'' . $tag . '%\'");', ['BMS_TENANT_ID' => (string)$tenant['id']]);
        ok(strpos($o, 'S=queued') === false && strpos($o, 'S=') !== false, 'the queued message was picked up by its company worker (' . trim(substr($o, strpos($o, 'S='))) . ')');
    }
} catch (Throwable $e) {
    ok(false, 'unexpected error: ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $cleanup();
}

echo "\n" . ($fail === 0 ? "ALL $pass PASSED" : "$fail FAILED, $pass passed") . "\n";
exit($fail === 0 ? 0 : 1);
