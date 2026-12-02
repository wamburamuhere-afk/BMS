<?php
// core/mm_account_cleanup.php
// Mobile Money left BMS (2026-10-13) but the 9 GL accounts its setup created stayed in the
// Chart of Accounts. Remove them: an account is deleted only when nothing was ever posted to it
// and nothing hangs under it; otherwise it is set inactive so history and reports stay intact.
// Matched on code AND the exact name the old setup used, so a company's own account is never touched.
// Standalone on purpose: tenant migrations must not load roots.php / notify.php.

if (!function_exists('mmLeftoverAccountNames')) {
    function mmLeftoverAccountNames(): array
    {
        return [
            'MM-1001' => 'E-Float — M-Pesa',
            'MM-1002' => 'E-Float — Airtel Money',
            'MM-1003' => 'E-Float — Tigo Pesa',
            'MM-1004' => 'E-Float — HaloPesa',
            'MM-1005' => 'E-Float — T-Pesa',
            'MM-1050' => 'MM Cash at Outlets',
            'MM-1000' => 'Mobile Money Float',     // the parent last: its children go first
            'MM-4100' => 'MM Commission Income',
            'MM-5100' => 'MM Agent Expenses',
        ];
    }
}

if (!function_exists('mmRemoveLeftoverAccounts')) {
    /** @return array{deleted:int, deactivated:int, settings:int} */
    function mmRemoveLeftoverAccounts(PDO $pdo): array
    {
        $out = ['deleted' => 0, 'deactivated' => 0, 'settings' => 0];
        $has = fn(string $t): bool => (bool)$pdo->query("SHOW TABLES LIKE " . $pdo->quote($t))->fetch();
        if (!$has('accounts')) return $out;
        $hasLines = $has('journal_entry_items');

        $find     = $pdo->prepare("SELECT account_id, status FROM accounts WHERE account_code = ? AND account_name = ?");
        $lines    = $hasLines ? $pdo->prepare("SELECT COUNT(*) FROM journal_entry_items WHERE account_id = ?") : null;
        $children = $pdo->prepare("SELECT COUNT(*) FROM accounts WHERE parent_account_id = ?");
        $delete   = $pdo->prepare("DELETE FROM accounts WHERE account_id = ?");
        $retire   = $pdo->prepare("UPDATE accounts SET status = 'inactive' WHERE account_id = ? AND status <> 'inactive'");

        foreach (mmLeftoverAccountNames() as $code => $name) {
            $find->execute([$code, $name]);
            $row = $find->fetch(PDO::FETCH_ASSOC);
            if (!$row) continue;
            $id = (int)$row['account_id'];

            $used = false;
            if ($lines) { $lines->execute([$id]); $used = (int)$lines->fetchColumn() > 0; }
            $children->execute([$id]);
            $used = $used || (int)$children->fetchColumn() > 0;

            if (!$used) {
                try {
                    $delete->execute([$id]);
                    $out['deleted'] += $delete->rowCount();
                    continue;
                } catch (PDOException $e) {
                    // another table still points at it (foreign key): keep it, switched off
                }
            }
            $retire->execute([$id]);
            $out['deactivated'] += $retire->rowCount();
        }

        if ($has('system_settings')) {
            $st = $pdo->prepare("DELETE FROM system_settings WHERE setting_key LIKE 'mm\\_gl\\_%'");
            $st->execute();
            $out['settings'] = $st->rowCount();
        }
        return $out;
    }
}
