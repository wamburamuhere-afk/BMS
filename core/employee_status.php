<?php
require_once __DIR__ . '/i18n_boot.php'; // t() safety net (see core/i18n_boot.php)
/**
 * Employee status — direct inactivate/reactivate actions.
 *
 * Phase 1 of employee_inactivation_plan.md (decision D1): these are the
 * quick, direct actions available straight from the employees list and
 * inactive_employees.php — distinct from core/lifecycle_effects.php, which
 * applies the effect of an APPROVED HR Action event (a formal, audited
 * approval workflow). Both converge on the same status='inactive' signal.
 *
 * Never deletes any row. Payroll, attendance, leaves and lifecycle-event
 * history all stay linked by employee_id and remain fully visible via their
 * own (unfiltered) views/detail pages regardless of the employee's status.
 */

if (!function_exists('inactivateEmployee')) {
    /**
     * @param string  $outcome 'terminated' | 'resigned' | 'failed_probation'
     *                         (failed_probation maps to employment_status
     *                         'terminated' — D4: a reason, not a distinct
     *                         mechanism)
     * @param ?string $reason  free-text note, shown on inactive_employees.php
     * @return array{old: array, new: array} for audit logging
     */
    function inactivateEmployee(PDO $pdo, int $employee_id, int $actor, string $outcome, ?string $reason = null): array
    {
        $employmentStatus = ($outcome === 'resigned') ? 'resigned' : 'terminated';
        $reason = ($reason !== null && trim($reason) !== '') ? trim($reason) : null;

        $cur = $pdo->prepare("SELECT status, employment_status, inactivation_reason FROM employees WHERE employee_id = ?");
        $cur->execute([$employee_id]);
        $before = $cur->fetch(PDO::FETCH_ASSOC);
        if (!$before) {
            throw new InvalidArgumentException(t('Employee not found.'));
        }

        $pdo->prepare("UPDATE employees SET status = 'inactive', employment_status = ?, inactivation_reason = ?, updated_by = ? WHERE employee_id = ?")
            ->execute([$employmentStatus, $reason, $actor, $employee_id]);

        return [
            'old' => ['status' => $before['status'], 'employment_status' => $before['employment_status'], 'inactivation_reason' => $before['inactivation_reason']],
            'new' => ['status' => 'inactive', 'employment_status' => $employmentStatus, 'inactivation_reason' => $reason],
        ];
    }
}

if (!function_exists('assertEmployeeActive')) {
    /**
     * Phase 3 — server-side enforcement. UI dropdowns already exclude
     * inactive employees, but that's not a safe boundary on its own (a
     * crafted/direct POST bypasses it entirely) — every write endpoint that
     * acts FOR or ON BEHALF OF an employee (marking their attendance,
     * applying for their leave, naming them as a handover contact) must
     * re-check status itself.
     *
     * @param string $label  used in the error message, e.g. "Employee" or
     *                       "Handover contact"
     * @throws InvalidArgumentException if not found or not active
     */
    function assertEmployeeActive(PDO $pdo, int $employee_id, string $label = 'Employee'): void
    {
        $stmt = $pdo->prepare("SELECT status FROM employees WHERE employee_id = ?");
        $stmt->execute([$employee_id]);
        $status = $stmt->fetchColumn();
        if ($status === false) {
            throw new InvalidArgumentException(strtr(t('{0} not found.'), ['{0}' => $label]));
        }
        if ($status !== 'active') {
            throw new InvalidArgumentException(strtr(t('{0} is inactive and cannot be selected for this action.'), ['{0}' => $label]));
        }
    }
}

if (!function_exists('reactivateEmployee')) {
    /**
     * D3: auto-sets both fields to 'active', no prompt for the new
     * employment_status.
     *
     * Reactivation never touches employee_contracts — it's a separate
     * concern (someone reactivated for an unrelated reason may not need a
     * fresh contract right now). But since attendance/payroll/leave/
     * Operations all key off status='active' alone, reactivating without a
     * live contract silently recreates the exact "active but not really
     * employed under any contract" gap the contract-termination cascade
     * (api/change_contract_status.php, cron/check_hr_expiry.php) exists to
     * close. So the caller is always told, via 'has_live_contract', whether
     * this employee has zero draft/active contracts after reactivation —
     * baked in here rather than left to each call site to remember to check.
     *
     * @return array{old: array, new: array, has_live_contract: bool} for audit logging + caller warning
     */
    function reactivateEmployee(PDO $pdo, int $employee_id, int $actor): array
    {
        $cur = $pdo->prepare("SELECT status, employment_status FROM employees WHERE employee_id = ?");
        $cur->execute([$employee_id]);
        $before = $cur->fetch(PDO::FETCH_ASSOC);
        if (!$before) {
            throw new InvalidArgumentException(t('Employee not found.'));
        }

        $pdo->prepare("UPDATE employees SET status = 'active', employment_status = 'active', inactivation_reason = NULL, updated_by = ? WHERE employee_id = ?")
            ->execute([$actor, $employee_id]);

        $hasContract = false;
        $tableExists = $pdo->query("SHOW TABLES LIKE 'employee_contracts'")->fetch();
        if ($tableExists) {
            $c = $pdo->prepare("SELECT COUNT(*) FROM employee_contracts WHERE employee_id = ? AND status IN ('draft', 'active')");
            $c->execute([$employee_id]);
            $hasContract = (int)$c->fetchColumn() > 0;
        }

        return [
            'old' => ['status' => $before['status'], 'employment_status' => $before['employment_status']],
            'new' => ['status' => 'active', 'employment_status' => 'active'],
            'has_live_contract' => $hasContract,
        ];
    }
}
