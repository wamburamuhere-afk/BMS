<?php
/**
 * tests/_sms_alloc_helper.php — SMS tests give SMS to companies, and a give now needs SMS allocated to BMS first
 * (sms_allocations, core/sms_wallet.php). smsTestAllocate() writes an allocation line straight into the table
 * (the tests fake NextSMS's balance, so the live cover check of smsAllocationRecord is tested on its own in
 * tests/test_platform_sms_allocation_cli.php). smsTestAllocationsCleanup() removes every line it added: call it
 * from the test's own shutdown function before its exit() (an exit there skips later shutdown functions); it is
 * also registered as a shutdown function for tests that end without one.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

if (!function_exists('smsTestAllocate')) {
    /** @var int[] ids of allocation lines this test added */
    $GLOBALS['__smsTestAllocIds'] = [];

    function smsTestAllocate(int $parts): void
    {
        static $registered = false;
        if (!$registered) { $registered = true; register_shutdown_function('smsTestAllocationsCleanup'); }
        $ctl = getControlPdo();
        $ctl->prepare("INSERT INTO sms_allocations (type, parts, note, created_by) VALUES ('allocate', ?, 'test allocation', 'test')")
            ->execute([$parts]);
        $GLOBALS['__smsTestAllocIds'][] = (int)$ctl->lastInsertId();
    }

    function smsTestAllocationsCleanup(): void
    {
        $ids = array_map('intval', $GLOBALS['__smsTestAllocIds'] ?? []);
        $GLOBALS['__smsTestAllocIds'] = [];
        if ($ids) { try { getControlPdo()->exec('DELETE FROM sms_allocations WHERE id IN (' . implode(',', $ids) . ')'); } catch (Throwable $e) {} }
    }
}
