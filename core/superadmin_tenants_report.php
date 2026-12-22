<?php
require_once __DIR__ . '/i18n_boot.php'; // t() safety net (see core/i18n_boot.php)
/**
 * core/superadmin_tenants_report.php — data for the super admin "Download PDF" of
 * the tenants list (app/superadmin/tenants.php, 2026-12-22).
 *
 * The PDF itself is drawn in the browser (jsPDF + AutoTable, the same approach as the
 * Customer Visits report) so it follows exactly the filters and search on screen.
 * This file only turns each control-database tenant row into plain text values the
 * PDF can print — no HTML, no badges — so the page and the tests share one shape.
 *
 * Reads the control database only (plan names). Never opens a tenant's database.
 *
 * Public API:
 *   saTenantPlanNames(): array                         plan_key => plan name
 *   saTenantLastActive(?string $at, ?int $now): array  ['text' => ..., 'days' => int|null]
 *   saTenantReportRow(array $t, array $planNames, string $expiresText, ?int $now): array
 */

if (!function_exists('saTenantPlanNames')) {
    /** plan_key => display name. Empty on any error, so the PDF falls back to the key. */
    function saTenantPlanNames(): array
    {
        $out = [];
        try {
            foreach (getControlPdo()->query("SELECT plan_key, name FROM plans") as $r) {
                $out[(string)$r['plan_key']] = (string)$r['name'];
            }
        } catch (Throwable $e) {
            error_log('saTenantPlanNames: ' . $e->getMessage());
        }
        return $out;
    }
}

if (!function_exists('saTenantLastActive')) {
    /**
     * Last-active as printed: the date plus how long ago, the same day counts the
     * page's Last Active badge uses (lastActiveBadge in tenants.php).
     */
    function saTenantLastActive(?string $lastActiveAt, ?int $now = null): array
    {
        $now = $now ?? time();
        if ($lastActiveAt === null || $lastActiveAt === '' || strtotime($lastActiveAt) === false) {
            return ['text' => t('Never'), 'days' => null];
        }
        $ts   = strtotime($lastActiveAt);
        $days = max(0, (int)floor(($now - $ts) / 86400));
        $ago  = $days === 0 ? t('today') : $days . 'd ' . t('ago');
        return ['text' => date('d M Y', $ts) . ' (' . $ago . ')', 'days' => $days];
    }
}

if (!function_exists('saTenantReportRow')) {
    /**
     * One tenant as plain text for the PDF.
     *
     * @param array  $t            a listTenants() row
     * @param array  $planNames    saTenantPlanNames()
     * @param string $expiresText  the page's Expires badge as text (so the PDF and the
     *                             screen always say the same thing)
     */
    function saTenantReportRow(array $t, array $planNames, string $expiresText, ?int $now = null): array
    {
        $now     = $now ?? time();
        $status  = (string)($t['status'] ?? '');
        $planKey = trim((string)($t['plan'] ?? ''));
        $plan    = ($planKey === '' || $planKey === 'blank')
                 ? t('No plan')
                 : ($planNames[$planKey] ?? ucwords(str_replace(['_', '-'], ' ', $planKey)));
        $owner   = trim(($t['owner_first_name'] ?? '') . ' ' . ($t['owner_last_name'] ?? ''));
        $created = (string)($t['created_at'] ?? '');
        $createdTs = $created !== '' ? strtotime($created) : false;
        $last    = saTenantLastActive($t['last_active_at'] ?? null, $now);
        $statusLabels = [
            'active' => t('Active'), 'trial' => t('Trial'), 'suspended' => t('Suspended'),
            'archived' => t('Archived'), 'deleted' => t('Closed'),
        ];
        $expires = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($expiresText), ENT_QUOTES, 'UTF-8')));

        return [
            'id'          => (int)($t['id'] ?? 0),
            'company'     => (string)($t['company_name'] ?? ''),
            'industry'    => (string)($t['industry'] ?? ''),
            'subdomain'   => (string)($t['subdomain'] ?? ''),
            'plan'        => $plan,
            'plan_key'    => $planKey === '' ? 'blank' : $planKey,
            'status'      => $status,
            'status_text' => $statusLabels[$status] ?? ucfirst($status),
            'owner'       => $owner,
            'email'       => (string)($t['owner_email'] ?? ''),
            'phone'       => (string)($t['owner_phone'] ?? ''),
            'country'     => (string)($t['country'] ?? ''),
            'expires'     => $expires === '—' ? '-' : $expires,
            'last_active' => $last['text'],
            'idle_days'   => $last['days'],
            'created'     => $createdTs ? date('d M Y', $createdTs) : '',
            'created_ym'  => $createdTs ? date('Y-m', $createdTs) : '',
        ];
    }
}
