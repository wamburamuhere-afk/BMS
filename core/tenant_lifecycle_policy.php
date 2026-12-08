<?php
require_once __DIR__ . '/i18n_boot.php'; // t() safety net (see core/i18n_boot.php)
/**
 * core/tenant_lifecycle_policy.php — how long a tenant gets, and who decides.
 *
 * ── What this replaces ──────────────────────────────────────────────────────
 *
 * The same two numbers were written into the code in three places, with no way
 * to change any of them without a deploy:
 *
 *   core/tenant_provisioner.php   trial = NOW() + 14 days   (inline)
 *   core/tenant_bootstrap.php     define('BMS_GRACE_PERIOD_DAYS', 7)
 *   api/cron/trial_enforcement.php define('GRACE_PERIOD_DAYS', 7)
 *
 * Two independent copies of the grace period, consulted by the two code paths
 * that enforce it — the live request and the nightly sweep. They agreed only
 * because nobody had edited one of them yet.
 *
 * Both numbers are now platform settings an operator can change from the panel,
 * and the grace period can additionally be set per tenant: "they have asked for
 * more time" is an ordinary thing to need, and it should not mean giving every
 * other customer more time too.
 *
 * ── Trial vs subscription ───────────────────────────────────────────────────
 *
 * A tenant's access ends on ONE date, but which column holds it depends on
 * status: `trial_ends_at` while they are on trial, `subscription_ends_at` once
 * they are paying. Everything that asked "when does this tenant run out?" had
 * to know that rule and get it right. tenantAccessEndsAt() answers it once.
 *
 * That split is also why extending access used to half-work: the only action
 * available, superadmin_extend_trial.php, moved `trial_ends_at` and restored a
 * suspended tenant to 'trial'. For an ACTIVE paying customer who asked for a
 * few more days, it did nothing useful at all. extendTenantAccess() moves
 * whichever date actually governs.
 */

require_once __DIR__ . '/control_db.php';
require_once __DIR__ . '/platform_settings.php';

if (!function_exists('tenantDefaultTrialDays')) {
    /** How long a brand-new tenant's trial runs. Operator-configurable. */
    function tenantDefaultTrialDays(): int
    {
        $v = (int)getPlatformSetting('default_trial_days', '14');
        return ($v >= 1 && $v <= 365) ? $v : 14;
    }
}

if (!function_exists('tenantDefaultGraceDays')) {
    /**
     * How long a tenant keeps working after their date passes.
     *
     * Zero is legitimate and means "cut them off the moment it expires", so the
     * range starts at 0 rather than 1.
     */
    function tenantDefaultGraceDays(): int
    {
        $raw = getPlatformSetting('default_grace_days', '7');
        $v   = (int)$raw;
        return ($raw !== '' && $v >= 0 && $v <= 90) ? $v : 7;
    }
}

if (!function_exists('tenantGraceDaysFor')) {
    /**
     * This tenant's grace period: their own override, else the platform default.
     *
     * @param array|null $tenant A tenants row (needs `grace_days`), or null.
     */
    function tenantGraceDaysFor(?array $tenant): int
    {
        if ($tenant !== null && isset($tenant['grace_days']) && $tenant['grace_days'] !== null
            && $tenant['grace_days'] !== '') {
            $v = (int)$tenant['grace_days'];
            if ($v >= 0 && $v <= 90) return $v;
        }
        return tenantDefaultGraceDays();
    }
}

if (!function_exists('tenantAccessEndsAt')) {
    /**
     * The date this tenant's access actually runs out, or null if it does not.
     *
     * NULL is a real answer, not a missing one: an operator-created tenant goes
     * in as 'active' with no subscription_ends_at and never expires. On the
     * live platform every active tenant was in exactly that state — the list
     * showed "Expires —" for all of them. They are flagged in the panel rather
     * than silently treated as paid up forever.
     *
     * @return string|null Y-m-d H:i:s (trial) or Y-m-d (subscription).
     */
    function tenantAccessEndsAt(?array $tenant): ?string
    {
        if (!$tenant) return null;
        $status = (string)($tenant['status'] ?? '');

        if ($status === 'trial') {
            return !empty($tenant['trial_ends_at']) ? (string)$tenant['trial_ends_at'] : null;
        }
        if ($status === 'active') {
            return !empty($tenant['subscription_ends_at']) ? (string)$tenant['subscription_ends_at'] : null;
        }
        return null;   // suspended / archived / deleted have no running clock
    }
}

if (!function_exists('tenantDaysRemaining')) {
    /**
     * Whole days until access ends. Negative once it has passed, null when
     * there is no expiry at all.
     *
     * Counted in whole days from today, not in 24-hour blocks from now, so the
     * number matches what a person reading a date would say.
     */
    function tenantDaysRemaining(?array $tenant): ?int
    {
        $ends = tenantAccessEndsAt($tenant);
        if ($ends === null) return null;

        $endTs = strtotime(date('Y-m-d', strtotime($ends)));
        $today = strtotime(date('Y-m-d'));
        if ($endTs === false) return null;

        return (int)round(($endTs - $today) / 86400);
    }
}

if (!function_exists('tenantExpiryLabel')) {
    /**
     * A short human phrase for the panel's list: "12 days", "today",
     * "4 days ago", or "No expiry".
     *
     * @return array{text:string, tone:string} tone: ok | warn | danger | none
     */
    function tenantExpiryLabel(?array $tenant): array
    {
        $d = tenantDaysRemaining($tenant);
        if ($d === null) {
            $status = (string)($tenant['status'] ?? '');
            return in_array($status, ['trial', 'active'], true)
                ? ['text' => t('No expiry'), 'tone' => 'none']
                : ['text' => '—',         'tone' => 'none'];
        }
        if ($d < 0)   return ['text' => strtr(t('{0} day{1} ago'), ['{0}' => abs($d), '{1}' => ((abs($d)===1?'':'s'))]), 'tone' => 'danger'];
        if ($d === 0) return ['text' => t('today'), 'tone' => 'danger'];
        if ($d <= 7)  return ['text' => strtr(t('{0} day{1}'), ['{0}' => $d, '{1}' => ($d === 1 ? '' : 's')]), 'tone' => 'warn'];
        return ['text' => $d . ' days', 'tone' => 'ok'];
    }
}

if (!function_exists('extendTenantAccess')) {
    /**
     * Give a tenant more time — whichever clock is actually running.
     *
     * Replaces the half-feature this had before: the old action moved
     * `trial_ends_at` only, so for an active paying customer who asked for a
     * few more days it changed nothing they would ever notice.
     *
     * Rules:
     *   - trial (or a tenant suspended from an expired trial) → trial_ends_at
     *   - active (or suspended from an expired subscription)  → subscription_ends_at
     *   - extends from the LATER of today and the existing date, so a lapsed
     *     tenant genuinely gets the days asked for rather than losing some of
     *     them to the past
     *   - a tenant suspended BY the expiry is restored to service; one an
     *     operator suspended by hand is left suspended, because more time was
     *     not the reason they were cut off
     *   - grace_until is cleared: the clock has moved, so the old grace window
     *     is stale
     *
     * @return array{ok:bool, error:?string, ends_at:?string, field:?string, resumed:bool}
     */
    function extendTenantAccess(int $tenantId, int $days): array
    {
        $fail = fn(string $m): array =>
            ['ok' => false, 'error' => $m, 'ends_at' => null, 'field' => null, 'resumed' => false];

        if ($days < 1 || $days > 365) return $fail('Days must be between 1 and 365.');

        try {
            $ctrl = getControlPdo();
            $st = $ctrl->prepare("SELECT id, subdomain, status, suspension_reason,
                                         trial_ends_at, subscription_ends_at
                                    FROM tenants WHERE id = ? LIMIT 1");
            $st->execute([$tenantId]);
            $t = $st->fetch(PDO::FETCH_ASSOC);
            if (!$t) return $fail('Tenant not found.');

            $status = (string)$t['status'];
            if (in_array($status, ['deleted', 'archived'], true)) {
                return $fail('This tenant is closed. Reactivate it before extending access.');
            }

            // Which clock governs? For a suspended tenant, the reason it was
            // suspended says which one ran out.
            if ($status === 'trial') {
                $field = 'trial_ends_at';
            } elseif ($status === 'active') {
                $field = 'subscription_ends_at';
            } elseif ($status === 'suspended') {
                $field = ((string)$t['suspension_reason'] === 'trial_expired')
                    ? 'trial_ends_at' : 'subscription_ends_at';
            } else {
                return $fail('This tenant has no access period to extend.');
            }

            $current = $t[$field] ?? null;
            $base    = (!empty($current) && strtotime((string)$current) > time())
                ? strtotime((string)$current)
                : time();
            $newTs   = strtotime('+' . $days . ' days', $base);
            $newVal  = $field === 'trial_ends_at'
                ? date('Y-m-d 23:59:59', $newTs)
                : date('Y-m-d', $newTs);

            // Who granted it. The column name says "extended BY", and the only
            // writer before this put the operator's id in it — so that is what
            // it means. The number of days lives in the audit log, which is
            // where a history belongs.
            $operatorId = function_exists('currentSuperadmin')
                ? (int)(currentSuperadmin()['id'] ?? 0) : 0;
            $operatorId = $operatorId > 0 ? $operatorId : null;

            // Resume service only when the expiry is what stopped it. A manual
            // suspension is a decision, not a clock, and more days do not undo it.
            $autoSuspended = $status === 'suspended'
                && in_array((string)$t['suspension_reason'], ['trial_expired', 'subscription_expired'], true);
            $resumed = false;

            if ($autoSuspended) {
                $newStatus = $field === 'trial_ends_at' ? 'trial' : 'active';
                $ctrl->prepare("
                    UPDATE tenants
                       SET `$field` = ?, status = ?, suspended_at = NULL,
                           suspension_reason = NULL, grace_until = NULL,
                           trial_extended_by = ?
                     WHERE id = ?
                ")->execute([$newVal, $newStatus, $operatorId, $tenantId]);
                $resumed = true;
            } else {
                $ctrl->prepare("
                    UPDATE tenants
                       SET `$field` = ?, grace_until = NULL,
                           trial_extended_by = ?
                     WHERE id = ?
                ")->execute([$newVal, $operatorId, $tenantId]);
            }

            if (function_exists('logTenantAdminAction')) {
                logTenantAdminAction($tenantId, (string)$t['subdomain'], 'extend_access',
                    "+{$days} day(s) on {$field} → {$newVal}" . ($resumed ? ' (service resumed)' : ''));
            }

            return ['ok' => true, 'error' => null, 'ends_at' => $newVal,
                    'field' => $field, 'resumed' => $resumed];
        } catch (Throwable $e) {
            error_log('extendTenantAccess(' . $tenantId . '): ' . $e->getMessage());
            return $fail('Could not extend access. Please try again.');
        }
    }
}

if (!function_exists('tenantLifecycleLog')) {
    /**
     * Write to tenant_admin_log from either side: the superadmin panel (uses its
     * own logTenantAdminAction, which records the operator) or BJP's own install
     * (no superadmin session — the acting BJP user is named in actor_email).
     */
    function tenantLifecycleLog(int $tenantId, string $subdomain, string $action, string $detail, ?string $actor = null): void
    {
        if (function_exists('logTenantAdminAction') && function_exists('currentSuperadmin') && currentSuperadmin() !== null) {
            logTenantAdminAction($tenantId, $subdomain, $action, $detail);
            return;
        }
        try {
            getControlPdo()->prepare("INSERT INTO tenant_admin_log (superadmin_id, actor_email, tenant_id, subdomain, action, detail, ip_address)
                                      VALUES (NULL, ?, ?, ?, ?, ?, ?)")
                ->execute([$actor !== null ? mb_substr($actor, 0, 191) : 'system', $tenantId, $subdomain, $action,
                           mb_substr($detail, 0, 500), substr((string)($_SERVER['REMOTE_ADDR'] ?? 'cli'), 0, 45)]);
        } catch (Throwable $e) {
            error_log('tenantLifecycleLog: ' . $e->getMessage());
        }
    }
}

if (!function_exists('controlColumnExists')) {
    /**
     * Control-DB schema is applied by an operator (scripts/setup_control_db.php),
     * not by deploy, so code shipped ahead of that run must check before using a
     * newer column. Cached per request.
     */
    function controlColumnExists(string $table, string $column): bool
    {
        static $cache = [];
        $key = "$table.$column";
        if (!array_key_exists($key, $cache)) {
            try {
                $st = getControlPdo()->query("SHOW COLUMNS FROM `" . str_replace('`', '', $table) . "` LIKE "
                    . getControlPdo()->quote($column));
                $cache[$key] = (bool)($st && $st->fetch());
            } catch (Throwable $e) {
                $cache[$key] = false;
            }
        }
        return $cache[$key];
    }
}

if (!function_exists('applySubscriptionPayment')) {
    /**
     * Record a paid subscription period for one tenant — the ONE code path used
     * by the operator's Record Payment form and by the BJP invoice bridge.
     *
     * Rules:
     *   - the period starts at the LATER of $startsAt (default today) and the
     *     date the tenant's access currently runs to, so paying early never
     *     loses days already paid for (or still left on the trial)
     *   - trial → active; suspended BY an expiry → active; suspended by an
     *     operator stays suspended unless $resumeManual
     *   - grace window cleared; payment_status = current
     *   - ($source, $sourceRef) is unique: the same invoice can never extend twice
     *
     * @return array{ok:bool, error:?string, starts_at:?string, ends_at:?string, activated:bool, duplicate:bool}
     */
    function applySubscriptionPayment(
        int $tenantId, int $months, int $amountTzs, string $source = 'manual', ?string $sourceRef = null,
        ?string $notes = null, ?int $recordedBy = null, ?string $startsAt = null, bool $resumeManual = false
    ): array {
        $res = ['ok' => false, 'error' => null, 'starts_at' => null, 'ends_at' => null, 'activated' => false, 'duplicate' => false];
        $fail = function (string $m) use (&$res): array { $res['error'] = $m; return $res; };

        if ($months < 1 || $months > 120)   return $fail('Duration must be between 1 and 120 months.');
        if ($amountTzs < 0)                 return $fail('Amount cannot be negative.');
        if (!in_array($source, ['manual', 'vendor_invoice'], true)) return $fail('Unknown payment source.');
        if ($startsAt !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $startsAt)) return $fail('Invalid start date.');

        $hasSource = controlColumnExists('tenant_payments', 'source') && controlColumnExists('tenant_payments', 'source_ref');
        if ($source !== 'manual' && (!$hasSource || $sourceRef === null || $sourceRef === '')) {
            return $fail('The control database has not been upgraded for automatic payments (run scripts/setup_control_db.php).');
        }

        $ctrl = getControlPdo();
        $ownTxn = !$ctrl->inTransaction();
        try {
            if ($ownTxn) $ctrl->beginTransaction();

            $st = $ctrl->prepare("SELECT * FROM tenants WHERE id = ? FOR UPDATE");
            $st->execute([$tenantId]);
            $t = $st->fetch(PDO::FETCH_ASSOC);
            if (!$t) throw new RuntimeException(t('Tenant not found.'));
            $status = (string)$t['status'];
            if (in_array($status, ['deleted', 'archived'], true)) {
                throw new RuntimeException(t('This tenant is closed. Reactivate it before recording a payment.'));
            }

            if ($source !== 'manual') {
                $dup = $ctrl->prepare("SELECT ends_at FROM tenant_payments WHERE source = ? AND source_ref = ? LIMIT 1");
                $dup->execute([$source, $sourceRef]);
                $prevEnd = $dup->fetchColumn();
                if ($prevEnd !== false) {
                    if ($ownTxn) $ctrl->commit();
                    $res['ok'] = true; $res['duplicate'] = true; $res['ends_at'] = (string)$prevEnd;
                    return $res;
                }
            }

            // The date access currently runs to: paid period first, then any trial left.
            $today = date('Y-m-d');
            $base  = $startsAt ?? $today;
            $governing = [$t['subscription_ends_at'] ?? null];
            // A self-registered company starts 'active' (so the owner can sign in) on
            // its trial; until its first payment that trial is still its clock.
            if ($status === 'trial' || empty($t['subscription_ends_at'])) $governing[] = $t['trial_ends_at'] ?? null;
            foreach ($governing as $d) {
                if (!empty($d)) {
                    $d = substr((string)$d, 0, 10);
                    if ($d > $base) $base = $d;
                }
            }
            $endsAt = date('Y-m-d', strtotime("$base +$months months"));

            $autoSuspended = $status === 'suspended'
                && in_array((string)($t['suspension_reason'] ?? ''), ['trial_expired', 'subscription_expired'], true);
            $activate = $status === 'trial' || $autoSuspended || ($status === 'suspended' && $resumeManual);

            $cycleMap = [1 => 'monthly', 3 => 'quarterly', 6 => 'biannual', 12 => 'annual'];
            $set = "subscription_ends_at = ?, billing_amount_tzs = ?, next_billing_date = ?,
                    payment_status = 'current', grace_until = NULL";
            $params = [$endsAt, $amountTzs, $endsAt];
            if (isset($cycleMap[$months])) { $set .= ", billing_cycle = ?"; $params[] = $cycleMap[$months]; }
            if ($activate) {
                $set .= ", status = 'active', suspended_at = NULL, suspension_reason = NULL,
                          activated_at = IFNULL(activated_at, NOW())";
            }
            $params[] = $tenantId;
            $ctrl->prepare("UPDATE tenants SET $set WHERE id = ?")->execute($params);

            $cols = "tenant_id, amount_tzs, duration_months, starts_at, ends_at, notes, recorded_by, recorded_at";
            $vals = "?, ?, ?, ?, ?, ?, ?, NOW()";
            $p = [$tenantId, $amountTzs, $months, $base, $endsAt, $notes !== null && $notes !== '' ? mb_substr($notes, 0, 500) : null, $recordedBy];
            if ($hasSource) { $cols .= ", source, source_ref"; $vals .= ", ?, ?"; $p[] = $source; $p[] = $sourceRef; }
            $ctrl->prepare("INSERT INTO tenant_payments ($cols) VALUES ($vals)")->execute($p);

            tenantLifecycleLog($tenantId, (string)$t['subdomain'], 'payment_recorded',
                number_format($amountTzs) . " TZS for {$months} month(s); runs {$base} → {$endsAt}"
                . ($source !== 'manual' ? " (from {$sourceRef})" : '')
                . ($activate && $status !== 'active' ? '; tenant activated' : ''),
                $source !== 'manual' ? 'BJP invoice bridge' : null);

            if ($ownTxn) $ctrl->commit();
            $res['ok'] = true; $res['starts_at'] = $base; $res['ends_at'] = $endsAt;
            $res['activated'] = $activate && $status !== 'active';
            return $res;
        } catch (Throwable $e) {
            if ($ownTxn && $ctrl->inTransaction()) { try { $ctrl->rollBack(); } catch (Throwable $_) {} }
            if ($e instanceof PDOException && (int)($e->errorInfo[1] ?? 0) === 1062 && $source !== 'manual') {
                $res['ok'] = true; $res['duplicate'] = true;   // a concurrent run recorded it first
                return $res;
            }
            if ($e instanceof RuntimeException) return $fail($e->getMessage());
            error_log("applySubscriptionPayment($tenantId): " . $e->getMessage());
            return $fail('Could not record the payment. Please try again.');
        }
    }
}

if (!function_exists('tenantTrialStartsAt')) {
    /**
     * When the free trial began: the date an operator set (trial_starts_at),
     * else when the account was created. Y-m-d, or null when unknown.
     */
    function tenantTrialStartsAt(array $tenant): ?string
    {
        foreach (['trial_starts_at', 'created_at'] as $k) {
            if (!empty($tenant[$k])) return substr((string)$tenant[$k], 0, 10);
        }
        return null;
    }
}

if (!function_exists('setTenantTrial')) {
    /**
     * Put a company on a free trial from $start to $end (Y-m-d), or to
     * $start + the default trial length when $end is blank. For a company
     * that was created Active by mistake, or one that needs a fresh trial
     * after a problem on their side.
     *
     * Rules:
     *   - refused for closed tenants, for a company an operator suspended by
     *     hand (activate it first), and for one with recorded payments — a
     *     paying customer gets more days with Extend access, never a trial
     *   - start: a real date within the last year and not in the future
     *   - end: after the start, at most 365 days after it, and not already past
     *   - the company becomes status 'trial'; the paid-until date, grace window
     *     and an expiry suspension are cleared, so service resumes
     *
     * @return array{ok:bool, error:?string, starts_at:?string, ends_at:?string, resumed:bool}
     */
    function setTenantTrial(int $tenantId, string $start, string $end = ''): array
    {
        $fail = fn(string $m): array => ['ok' => false, 'error' => $m, 'starts_at' => null, 'ends_at' => null, 'resumed' => false];
        $day = function (string $v): ?int {
            $v = trim($v);
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) return null;
            [$y, $m, $d] = array_map('intval', explode('-', $v));
            return checkdate($m, $d, $y) ? (int)strtotime($v) : null;
        };

        $startTs = $day($start);
        if ($startTs === null) return $fail('Choose a valid trial start date.');
        $today = (int)strtotime(date('Y-m-d'));
        if ($startTs > $today) return $fail('The trial start date cannot be in the future.');
        if ($startTs < strtotime('-365 days', $today)) return $fail('The trial start date cannot be more than a year ago.');

        if (trim($end) === '') {
            $endTs = (int)strtotime('+' . tenantDefaultTrialDays() . ' days', $startTs);
        } else {
            $endTs = $day($end);
            if ($endTs === null) return $fail('Choose a valid trial end date.');
        }
        if ($endTs <= $startTs) return $fail('The trial must end after it starts.');
        if ($endTs > strtotime('+365 days', $startTs)) return $fail('A trial can be at most 365 days long.');
        if ($endTs < $today) return $fail('That trial would already have ended on ' . date('d M Y', $endTs) . '. Choose a later end date.');

        try {
            if (!controlColumnExists('tenants', 'trial_starts_at')) {
                return $fail('The platform database needs updating first (run scripts/setup_control_db.php).');
            }
            $ctrl = getControlPdo();
            $st = $ctrl->prepare("SELECT id, subdomain, status, suspension_reason FROM tenants WHERE id = ? LIMIT 1");
            $st->execute([$tenantId]);
            $t = $st->fetch(PDO::FETCH_ASSOC);
            if (!$t) return $fail('Tenant not found.');

            $status = (string)$t['status'];
            $reason = (string)($t['suspension_reason'] ?? '');
            if (in_array($status, ['deleted', 'archived'], true)) return $fail('This tenant is closed. Reactivate it first.');
            if ($status === 'suspended' && !in_array($reason, ['trial_expired', 'subscription_expired'], true)) {
                return $fail($reason === 'awaiting_approval'
                    ? t('This company is waiting for approval. Approve it instead — its trial starts that day.')
                    : t('This company was suspended by hand. Activate it first, then set the trial.'));
            }
            $paid = $ctrl->prepare("SELECT COUNT(*) FROM tenant_payments WHERE tenant_id = ?");
            $paid->execute([$tenantId]);
            if ((int)$paid->fetchColumn() > 0) {
                return $fail('This company has recorded payments, so it is a paying customer. Use Extend access to give it more days instead.');
            }

            $startVal = date('Y-m-d 00:00:00', $startTs);
            $endVal   = date('Y-m-d 23:59:59', $endTs);
            $operator = function_exists('currentSuperadmin') ? (int)(currentSuperadmin()['id'] ?? 0) : 0;
            $resumed  = $status === 'suspended';

            $ctrl->prepare("
                UPDATE tenants
                   SET status = 'trial', trial_starts_at = ?, trial_ends_at = ?, subscription_ends_at = NULL,
                       grace_until = NULL, suspended_at = NULL, suspension_reason = NULL, trial_extended_by = ?
                 WHERE id = ?
            ")->execute([$startVal, $endVal, $operator > 0 ? $operator : null, $tenantId]);

            if (function_exists('logTenantAdminAction')) {
                logTenantAdminAction($tenantId, (string)$t['subdomain'], 'set_trial',
                    'Free trial ' . date('Y-m-d', $startTs) . ' → ' . date('Y-m-d', $endTs)
                    . ' (' . (int)round(($endTs - $startTs) / 86400) . ' days; was ' . $status . ')' . ($resumed ? ' (service resumed)' : ''));
            }
            return ['ok' => true, 'error' => null, 'starts_at' => $startVal, 'ends_at' => $endVal, 'resumed' => $resumed];
        } catch (Throwable $e) {
            error_log('setTenantTrial(' . $tenantId . '): ' . $e->getMessage());
            return $fail('Could not set the free trial. Please try again.');
        }
    }
}

if (!function_exists('setTenantGraceDays')) {
    /**
     * Give one tenant their own grace period, or clear it back to the platform
     * default. NULL means "follow the default", which is not the same as 0.
     *
     * @return array{ok:bool, error:?string}
     */
    function setTenantGraceDays(int $tenantId, ?int $days): array
    {
        if ($days !== null && ($days < 0 || $days > 90)) {
            return ['ok' => false, 'error' => t('Grace days must be between 0 and 90, or left blank to use the default.')];
        }
        try {
            $ctrl = getControlPdo();
            $st = $ctrl->prepare("SELECT subdomain FROM tenants WHERE id = ? LIMIT 1");
            $st->execute([$tenantId]);
            $sub = $st->fetchColumn();
            if ($sub === false) return ['ok' => false, 'error' => t('Tenant not found.')];

            $ctrl->prepare("UPDATE tenants SET grace_days = ? WHERE id = ?")->execute([$days, $tenantId]);

            if (function_exists('logTenantAdminAction')) {
                logTenantAdminAction($tenantId, (string)$sub, 'set_grace_days',
                    $days === null ? 'cleared — follows the platform default' : $days . ' day(s)');
            }
            return ['ok' => true, 'error' => null];
        } catch (Throwable $e) {
            error_log('setTenantGraceDays(' . $tenantId . '): ' . $e->getMessage());
            return ['ok' => false, 'error' => t('Could not save the grace period.')];
        }
    }
}
