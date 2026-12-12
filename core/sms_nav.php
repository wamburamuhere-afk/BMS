<?php
/**
 * core/sms_nav.php — where the company's SMS pages show in the menus (sms_plan.md, Smart POS split 2026-12-11).
 *
 * Smart POS (retail and restaurant):
 *   - "SMS" (daily work: balance, send, bulk, messages) is its own menu item after Subscription, shown only once
 *     the super admin has switched SMS on for the company, to users with the SMS view right (the owner can grant
 *     it to any role).
 *   - SMS setup (automatic messages, texts, sender name, getting more SMS, customers who do not want SMS) is only
 *     in Settings → Admin → SMS Settings, admin only; it is never granted.
 * Smart BMS (2026-12-12): the daily SMS page stays in Comms → SMS; its setup moved to Settings → Admin → SMS Settings
 * too, admin only, the same page Smart POS uses.
 *
 * Light on purpose: header.php calls it on every page, so it reads one row from the control database and keeps
 * the answer in the session for two minutes.
 */

if (!function_exists('smsNavSwitchedOn')) {
    /** True when the super admin has switched SMS on for this company. Cached in the session for 120 s. */
    function smsNavSwitchedOn(): bool
    {
        $tid = function_exists('bmsCurrentTenantId') ? bmsCurrentTenantId() : null;
        if ($tid === null || !function_exists('getControlPdo')) return false;
        $c = $_SESSION['__sms_nav_on'] ?? null;
        if (is_array($c) && (int)($c['t'] ?? 0) === (int)$tid && (time() - (int)($c['at'] ?? 0)) < 120) return (bool)$c['on'];
        $on = false;
        try {
            $st = getControlPdo()->prepare('SELECT enabled FROM sms_accounts WHERE tenant_id = ?');
            $st->execute([(int)$tid]);
            $on = (int)$st->fetchColumn() === 1;
        } catch (Throwable $e) {
            $on = false;   // control database unreachable or not set up yet: no menu item
        }
        $_SESSION['__sms_nav_on'] = ['t' => (int)$tid, 'on' => $on, 'at' => time()];
        return $on;
    }
}

if (!function_exists('smsNavDailyVisible')) {
    /** Smart POS: show the daily "SMS" menu item. */
    function smsNavDailyVisible(): bool
    {
        return function_exists('posSimpleModeEnabled') && posSimpleModeEnabled()
            && function_exists('canView') && canView('sms_alerts')
            && smsNavSwitchedOn();
    }
}

if (!function_exists('smsNavSetupKey')) {
    /** The Settings → Admin entry: the SMS setup page, in Smart BMS and Smart POS alike. */
    function smsNavSetupKey(): string
    {
        return 'sms_settings';
    }
}
