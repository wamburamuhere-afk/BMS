<?php
/**
 * Deploy of 2026-12-13: two overlapping deploys + the failure alert that could not read its secret
 *   php tests/test_deploy_overlap_and_app_secret_cli.php
 *
 * A: deploy.yml — the deploy job runs one at a time (concurrency group, never cancels a
 *    running deploy).
 * B: deploy.yml — every host gives the SSH user read access to includes/ai_app_secret.php
 *    before the tenant migrations, guarded so it can never stop a deploy. The real line is
 *    run in bash with sudo stubbed: 0600 → 0640, group = the user's own group; no file → no-op.
 * C: core/crypto.php — a secret file that exists but cannot be read gives a clear
 *    RuntimeException (callers catch it) instead of a fatal require_once, and never a new or
 *    derived key. Runtime part runs a copy of crypto.php as a non-root user; skipped as root
 *    (root reads any file) or where posix/bash is missing.
 * No database needed. Exit 0 = pass.
 */
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__);

$pass = 0; $fail = 0;
function ok($c, $m) { global $pass, $fail; if ($c) { $pass++; echo "  ✅ $m\n"; } else { $fail++; echo "  ❌ $m\n"; } }
function section($t) { echo "\n── $t ──\n"; }
register_shutdown_function(function () {
    global $pass, $fail;
    echo "\nPasses: $pass\nFailures: $fail\n";
    exit($fail === 0 ? 0 : 1);
});

$yml = (string)file_get_contents("$root/.github/workflows/deploy.yml");

section('A. one deploy at a time');
$deployJob = (string)substr($yml, (int)strpos($yml, "\n  deploy:"));
$beforeSteps = (string)substr($deployJob, 0, (int)strpos($deployJob, "\n    steps:"));
ok((bool)preg_match('/^    concurrency:\s*\n      group: deploy-production\s*\n      cancel-in-progress: false\s*$/m', $beforeSteps),
   'deploy job has concurrency group deploy-production with cancel-in-progress: false');
ok(!preg_match('/cancel-in-progress:\s*true/', $yml), 'no running deploy is ever cancelled');
ok(str_contains($yml, 'script_stop: true'), 'script_stop: true is still in place');

section('B. app secret readable by the deploy user');
preg_match('/for h in \$HOSTS; do (.*); done[ \t]*\r?$/m', $yml, $loop);
$body = $loop[1] ?? '';
preg_match('/(\{ \[ ! -f includes\/ai_app_secret\.php \] \|\| .*?; \} \|\| echo "[^"]*")/', $body, $m);
$line = $m[1] ?? '';
ok($line !== '', 'the host loop sets read access on includes/ai_app_secret.php, guarded with || echo');
ok(str_contains($line, 'sudo chgrp "$(id -gn)" includes/ai_app_secret.php') && str_contains($line, 'sudo chmod 0640 includes/ai_app_secret.php'),
   'group = the SSH user\'s own group, mode 0640 (owner kept, nothing for others)');
ok(!str_contains($line, 'chown'), 'the owner is never changed (the web server keeps reading it)');
ok($line !== '' && strpos($body, $line) < strpos($body, 'php core/tenant_migration_runner.php'), 'runs before the tenant migrations (their failure email needs it)');

$bash = trim((string)@shell_exec('command -v bash 2>/dev/null'));
if ($bash === '' || $line === '' || DIRECTORY_SEPARATOR === '\\') {
    echo "  (runtime part skipped: no bash)\n";
} else {
    $dir = sys_get_temp_dir() . '/bms_secret_' . bin2hex(random_bytes(4));
    mkdir("$dir/includes", 0700, true);
    $run = function () use ($bash, $dir, $line) {
        $script = 'sudo() { "$@"; }; h=test.host; set -e; ' . $line . '; echo DONE';
        return (string)shell_exec('cd ' . escapeshellarg($dir) . ' && ' . escapeshellarg($bash) . ' -c ' . escapeshellarg($script) . ' 2>&1');
    };
    $out = $run();
    ok(str_contains($out, 'DONE') && !str_contains($out, '⚠️'), 'no secret file yet → nothing to do, no warning');
    file_put_contents("$dir/includes/ai_app_secret.php", "<?php\n");
    chmod("$dir/includes/ai_app_secret.php", 0600);
    $out = $run();
    clearstatcache();
    $st = stat("$dir/includes/ai_app_secret.php");
    ok(str_contains($out, 'DONE') && ($st['mode'] & 0777) === 0640, 'a 0600 file becomes 0640');
    ok(function_exists('posix_getegid') ? $st['gid'] === posix_getegid() : true, 'its group becomes the user\'s own group');
    @unlink("$dir/includes/ai_app_secret.php"); @rmdir("$dir/includes"); @rmdir($dir);
}

section('C. crypto.php: unreadable secret → clear exception, never another key');
$src = (string)file_get_contents("$root/core/crypto.php");
$pRead = strpos($src, 'if (!is_readable($file))');
$pReq  = strpos($src, 'require_once $file;');
ok($pRead !== false && $pReq !== false && $pRead < $pReq, 'checks is_readable() before require_once');
ok((bool)preg_match('/if \(!is_readable\(\$file\)\) \{.*?throw new RuntimeException/s', $src), 'an unreadable file throws a RuntimeException');

$canRuntime = function_exists('posix_geteuid') && $bash !== '' && DIRECTORY_SEPARATOR !== '\\';
if (!$canRuntime || posix_geteuid() === 0) {
    echo "  (runtime part skipped: " . ($canRuntime ? 'running as root, which reads any file' : 'no posix/bash') . ")\n";
} else {
    $dir = sys_get_temp_dir() . '/bms_crypto_' . bin2hex(random_bytes(4));
    mkdir("$dir/core", 0700, true); mkdir("$dir/includes", 0700, true);
    copy("$root/core/crypto.php", "$dir/core/crypto.php");
    $secret = "$dir/includes/ai_app_secret.php";
    file_put_contents($secret, "<?php define('AI_APP_SECRET', '" . str_repeat('ab', 32) . "');\n");
    chmod($secret, 0000);
    $probe = '<?php require ' . var_export("$dir/core/crypto.php", true) . ';'
           . ' try { aiAppSecret(); echo "NO_EXCEPTION"; } catch (RuntimeException $e) { echo "RTE:" . $e->getMessage(); }';
    file_put_contents("$dir/probe.php", $probe);
    $out = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$dir/probe.php") . ' 2>&1');
    clearstatcache();
    ok(str_starts_with(trim($out), 'RTE:') && str_contains($out, 'not readable'), 'aiAppSecret() throws "not readable" (no fatal error)');
    chmod($secret, 0600);
    ok(str_contains((string)file_get_contents($secret), str_repeat('ab', 32)), 'the existing secret file is left exactly as it was');
    @unlink($secret); @unlink("$dir/probe.php"); @unlink("$dir/core/crypto.php");
    @rmdir("$dir/core"); @rmdir("$dir/includes"); @rmdir($dir);
}
