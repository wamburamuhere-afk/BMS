<?php
/**
 * core/sms_jobs.php — run a command-line script once per company (sms_plan.md phase 0, B8).
 *
 * A CLI run has no host name, so on its own it only ever reaches the main database. This starts
 * the script again as a child process with BMS_TENANT_ID=<id>; core/tenant_resolver.php turns that
 * into the company's own connection — the same $pdo a web request at the company's address gets,
 * through the same suspension and expiry gates. One child per company: one company's broken data,
 * fatal error or slow provider can never stop the others.
 *
 * Only companies that may work today (status active or trial, with a database) are visited:
 * nothing is sent for a suspended, archived or deleted company. The main database is run by the
 * parent itself and is never visited twice.
 */

declare(strict_types=1);

require_once __DIR__ . '/control_db.php';

if (!function_exists('smsJobTargets')) {
    /**
     * Companies to visit: [['id' => int, 'subdomain' => string], …]. Empty when multi-tenancy is off
     * or the registry cannot be read.
     */
    function smsJobTargets(?string $mainDbName = null): array
    {
        if (!function_exists('tenantModeEnabled') || !tenantModeEnabled() || !controlDbReady()) return [];
        $sql = "SELECT id, subdomain FROM tenants WHERE status IN ('active','trial') AND db_name IS NOT NULL AND db_name <> ''";
        $args = [];
        if ($mainDbName !== null && $mainDbName !== '') { $sql .= ' AND db_name <> ?'; $args[] = $mainDbName; }
        $st = getControlPdo()->prepare($sql . ' ORDER BY id');
        $st->execute($args);
        return array_map(static fn($r) => ['id' => (int)$r['id'], 'subdomain' => (string)$r['subdomain']],
                         $st->fetchAll(PDO::FETCH_ASSOC));
    }
}

if (!function_exists('smsJobRunChild')) {
    /**
     * Run $script once as company $tenantId. Never throws.
     *
     * @return array{exit:int, output:string, error:string}
     */
    function smsJobRunChild(string $php, string $script, int $tenantId, int $timeout = 600, array $args = []): array
    {
        $env = getenv();
        $env = is_array($env) ? $env : [];
        unset($env['HTTP_HOST']);
        $env['BMS_TENANT_ID'] = (string)$tenantId;
        $cmd = array_merge([$php, $script], $args);
        $p = @proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname($script), $env);
        if (!is_resource($p)) return ['exit' => 1, 'output' => '', 'error' => 'could not start the child process'];
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out = ''; $err = ''; $start = time();
        while (true) {
            $out .= (string)stream_get_contents($pipes[1]);
            $err .= (string)stream_get_contents($pipes[2]);
            $st = proc_get_status($p);
            if (!$st['running']) {
                $out .= (string)stream_get_contents($pipes[1]);
                $err .= (string)stream_get_contents($pipes[2]);
                fclose($pipes[1]); fclose($pipes[2]);
                proc_close($p);
                return ['exit' => (int)$st['exitcode'], 'output' => $out, 'error' => $err];
            }
            if (time() - $start > $timeout) {
                proc_terminate($p);
                fclose($pipes[1]); fclose($pipes[2]);
                proc_close($p);
                return ['exit' => 124, 'output' => $out, 'error' => $err . "\nstopped after {$timeout}s"];
            }
            usleep(100000);
        }
    }
}

if (!function_exists('smsJobRunAll')) {
    /**
     * Run $script once per company, one after another.
     *
     * @return array<int, array{id:int, subdomain:string, exit:int, output:string, error:string}>
     */
    function smsJobRunAll(string $script, array $targets, int $timeout = 600, array $args = []): array
    {
        $out = [];
        foreach ($targets as $t) {
            $out[] = ['id' => $t['id'], 'subdomain' => $t['subdomain']] + smsJobRunChild(PHP_BINARY, $script, $t['id'], $timeout, $args);
        }
        return $out;
    }
}

if (!function_exists('smsJobIsChild')) {
    /** True inside a per-company child run. */
    function smsJobIsChild(): bool
    {
        return trim((string)getenv('BMS_TENANT_ID')) !== '';
    }
}
