<?php
/**
 * tests/test_company_profile_print_cli.php — printable Company Profile.
 *
 *   php tests/test_company_profile_print_cli.php
 *
 * Part 1: pure helpers (lists, options, org chart, months).
 * Part 2: gating — the print page belongs to the Projects module.
 * Part 3: real page runs through tests/helpers/company_profile_print_harness.php
 *         (each run is one rolled-back transaction, so nothing local changes):
 *         full profile, empty profile (no gaps), Projects off, no projects,
 *         non-admin, the Company Profile button/card, and a real save.
 */
if (PHP_SAPI !== 'cli') exit;
$root = dirname(__DIR__);
require_once "$root/roots.php";
require_once "$root/core/company_profile_print.php";

$pass = 0; $fail = 0;
function ok(bool $c, string $label): void {
    global $pass, $fail;
    if ($c) { $pass++; echo "  PASS  $label\n"; } else { $fail++; echo "  FAIL  $label\n"; }
}

/** Run the harness; returns [html, json|null]. */
function runPage(array $cfg): array {
    global $root;
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$root/tests/helpers/company_profile_print_harness.php") . ' ' . escapeshellarg('b64:' . base64_encode(json_encode($cfg)));
    $out = (string)shell_exec($cmd . ' 2>&1');
    $pos = strpos($out, "<<<CPP-OUT>>>");
    $pre = $pos === false ? $out : substr($out, 0, $pos);
    $body = $pos === false ? '' : substr($out, $pos + 13);
    $json = null;
    if (preg_match('/<<<CPP-JSON>>>(.*)<<<CPP-END>>>/s', $body, $m)) $json = json_decode($m[1], true);
    if (preg_match('/(Fatal error|Warning:|Notice:|Uncaught)/', $pre . $body, $e)) echo "        (php said: {$e[1]})\n" . substr($pre . $body, 0, 600) . "\n";
    return [$body, $json];
}
function heads(string $html): array {
    preg_match_all('/<h([123])[^>]*>(.*?)<\/h\1>/s', $html, $m);
    return array_map(fn($s) => html_entity_decode(trim(strip_tags($s))), $m[2]);
}

echo "\n== 1. Pure helpers ==\n";
$f = ['name', 'description'];
ok(cppCleanList('not json', $f) === [], 'cppCleanList: bad JSON gives no rows');
ok(cppCleanList([['name' => '', 'description' => 'x'], ['name' => ' A ', 'description' => ' d ', 'junk' => 1]], $f)
   === [['name' => 'A', 'description' => 'd']], 'cppCleanList: row without its first field dropped, values trimmed, unknown keys gone');
ok(count(cppCleanList(array_fill(0, 40, ['name' => 'x']), $f)) === 30, 'cppCleanList: at most 30 rows');
ok(mb_strlen(cppCleanList([['name' => str_repeat('é', 900)]], $f)[0]['name']) === 500, 'cppCleanList: values cut at 500 characters');
ok(cppListFromPost(['company_services' => ['name' => ['Roads', '', 'Water'], 'description' => ['R', 'orphan']]], 'company_services', $f)
   === [['name' => 'Roads', 'description' => 'R'], ['name' => 'Water', 'description' => '']], 'cppListFromPost: columns become rows, empty name dropped');
ok(cppListFromPost(['company_services' => 'x'], 'company_services', $f) === [], 'cppListFromPost: non-array post ignored');

$o = cppParseOptions([]);
ok(!isset($o['sections']['onhold']) && isset($o['sections']['current']) && isset($o['sections']['company']) && $o['paper'] === 'a4',
   'cppParseOptions: direct link = everything except on-hold, A4');
$o = cppParseOptions(['s' => 'company,onhold,bogus', 'paper' => 'LETTER']);
ok(array_keys($o['sections']) === ['company', 'onhold'] && $o['paper'] === 'letter', 'cppParseOptions: only ticked known sections; Letter');
$o = cppParseOptions(['s' => '', 'paper' => 'a3']);
ok($o['sections'] === [] && $o['paper'] === 'a4', 'cppParseOptions: nothing ticked = nothing; unknown paper = A4');

// 1 <- 2 <- 3 (direct), 5 reports to non-key 9 who reports to 1 (skip level), 7 <-> 8 loop.
$tree = cppOrgTree([1, 2, 3, 5, 7, 8], [2 => 1, 3 => 2, 5 => 9, 9 => 1, 7 => 8, 8 => 7]);
$ids = fn($nodes) => array_map(fn($n) => $n['id'], $nodes);
ok($ids($tree) === [1, 7], 'cppOrgTree: tops are 1 and the loop broken at its first member (7)');
ok($ids($tree[0]['children']) === [2, 5], 'cppOrgTree: 5 hangs under 1 through a manager not on the list');
ok($ids($tree[0]['children'][0]['children']) === [3], 'cppOrgTree: 3 under 2');
ok($ids($tree[1]['children']) === [8], 'cppOrgTree: loop member 8 still shown, under 7');
ok($ids(cppOrgTree([4, 6], [])) === [4, 6], 'cppOrgTree: nobody reporting = all top boxes');

ok(cppMonths('2020-01-10', '2020-09-30') === 9, 'cppMonths: Jan 10 → Sep 30 = 9 months');
ok(cppMonths('2020-01-10', '2020-01-12') === 1, 'cppMonths: a few days = 1 month');
ok(cppMonths(null, '2020-01-01') === null && cppMonths('2021-01-01', '2020-01-01') === null, 'cppMonths: missing/backwards dates = none');

echo "\n== 2. Gating ==\n";
ok(featureForPath('app/constant/settings/company_profile_print.php') === 'projects', 'print page belongs to the Projects module');
ok(featureForPath('app/constant/settings/company_profile.php') !== 'projects', 'Company Profile itself does not');
require_once "$root/core/permissions.php";
$map = function_exists('getPageKeyForFile') ? getPageKeyForFile('company_profile_print.php') : null;
if ($map !== null) ok($map === 'company_profile', 'print page uses the company_profile permission');
ok(($routes['company_profile_print'] ?? '') !== '' && is_file($routes['company_profile_print']), 'route company_profile_print points at a real file');

echo "\n== 3. Real page runs ==\n";
// 3a. Everything filled.
[$h] = runPage(['mode' => 'print', 'fill' => true]);
$H = heads($h);
foreach (['Who we are', 'Core values', 'Company information', 'Licences & registrations', 'Bank details', 'Our services',
          'Experience at a glance', 'Management & key staff', 'Completed projects', 'Current projects', 'Clients we have served'] as $want) {
    ok(in_array($want, $H, true), "full: section \"$want\" printed");
}
ok(strpos($h, 'Harness Project 1') !== false && strpos($h, 'Harness Project 4') !== false, 'full: completed and current projects listed');
ok(strpos($h, 'Harness Project 5') === false, 'full: on-hold project left out by default');
ok(strpos($h, '43%') !== false, 'full: Overall Progress percent shown for a current project');
ok(strpos($h, '10 Jan 2023') !== false && strpos($h, '30 Sep 2023') !== false, 'full: project period start → deadline shown');
ok(strpos($h, 'Mission text here.') !== false && strpos($h, 'BRELA 999') !== false && strpos($h, 'TESTTZTZ') !== false, 'full: mission, registration no., SWIFT printed');
ok(strpos($h, 'class="orgchart"') !== false || strpos($h, 'org-chart') !== false || substr_count($h, 'Wambura') + substr_count($h, 'James') >= 2,
   'full: org chart drawn for a reporting line');
ok(strpos($h, '<svg') !== false && strpos($h, 'Scan to visit') !== false, 'full: QR code for the website');
ok(strpos($h, 'Powered By BJP Technologies') !== false, 'full: standard footer wording kept');
ok(preg_match('/-CP-\d{4}-\d{2}/', $h) === 1, 'full: document number PREFIX-CP-YYYY-MM');
ok(preg_match('~<h2>Current projects</h2>.*?<table class="t">.*?<th[^>]*>S/No</th>~s', $h) === 1, 'full: current projects printed as a table starting with S/No');
ok(strpos($h, 'Contact us') === false, 'full: no "Contact us" box (Company information lists the contacts)');
ok(strpos($h, '@bottom-center { content: url("data:image/svg+xml,') !== false && strpos($h, rawurlencode('#3498db')) !== false, 'full: standard one-line footer in the bottom margin of every page');
ok(strpos($h, '<strong>') !== false && strpos($h, 'class="brand"') !== false, 'full: cover footer uses the standard look (bold name and role, blue brand line)');

[$h] = runPage(['mode' => 'print', 'fill' => true, 'get' => ['s' => 'company,current,onhold', 'paper' => 'letter']]);
$H = heads($h);
ok(in_array('Company information', $H, true) && !in_array('Bank details', $H, true) && !in_array('Completed projects', $H, true) && !in_array('Clients we have served', $H, true), 'options: only ticked sections print');
ok(strpos($h, 'Harness Project 5') !== false, 'options: on-hold ticked → on-hold project printed');
ok(stripos($h, 'size: letter') !== false || stripos($h, 'size: Letter') !== false, 'options: Letter paper size used');

// 3b. Nothing extra filled: no empty headings, no empty labels.
[$h] = runPage(['mode' => 'print', 'fill' => false]);
$H = heads($h);
foreach (['Who we are', 'Core values', 'Licences & registrations', 'Bank details', 'Our services', 'Management & key staff'] as $gone) {
    ok(!in_array($gone, $H, true), "empty: \"$gone\" left out");
}
ok(in_array('Experience at a glance', $H, true) && in_array('Current projects', $H, true), 'empty: project sections still print (they come from real data)');
ok(!preg_match('/<h[123][^>]*>\s*<\/h[123]>/', $h), 'empty: no empty heading');
foreach (['VRN', 'Website', 'Registration no.', 'Year founded', 'Scan to visit', 'OUR MISSION'] as $lbl) {
    ok(strpos($h, $lbl) === false, "empty: label \"$lbl\" not printed without a value");
}
ok(!preg_match('/<(td|dd|span|div)[^>]*class="[^"]*\bv\b[^"]*"[^>]*>\s*<\/\1>/', $h), 'empty: no blank value cells');

// 3c. Projects switched off for the company, or not granted by the superadmin, or no projects.
[$h] = runPage(['mode' => 'print', 'enable_projects' => '0']);
ok(strpos($h, 'COMPANY PROFILE') === false && heads($h) === [], 'Projects setting off: print page refuses (redirects)');
[$h] = runPage(['mode' => 'print', 'features' => ['projects' => false]]);
ok(heads($h) === [], 'Projects not granted by superadmin: print page refuses');
[$h] = runPage(['mode' => 'print', 'wipe_projects' => true]);
ok(heads($h) === [], 'Projects on but no project registered: print page refuses');
[$h] = runPage(['mode' => 'print', 'admin' => false]);
ok(strpos($h, 'Experience at a glance') === false && strpos($h, 'Current projects') === false, 'non-admin: print page refuses');

// 3d. Company Profile page: button and card.
[$h] = runPage(['mode' => 'profile']);
ok(strpos($h, 'cppPrintModal') !== false, 'profile: Print button + options shown (Projects on, projects exist)');
ok(strpos($h, 'id="print-details"') !== false, 'profile: print details card shown');
ok(strpos($h, 'value="onhold"') !== false && !preg_match('/value="onhold"[^>]*checked/', $h), 'profile: on-hold tick present but not ticked');
[$h] = runPage(['mode' => 'profile', 'wipe_projects' => true]);
ok(strpos($h, 'cppPrintModal') === false && strpos($h, 'id="print-details"') !== false, 'profile: no projects → no Print button, card still there');
[$h] = runPage(['mode' => 'profile', 'enable_projects' => '0']);
ok(strpos($h, 'cppPrintModal') === false && strpos($h, 'id="print-details"') === false, 'profile: Projects off → neither button nor card');
[$h] = runPage(['mode' => 'profile', 'features' => ['projects' => false]]);
ok(strpos($h, 'cppPrintModal') === false && strpos($h, 'id="print-details"') === false, 'profile: Projects not granted → neither button nor card');
ok(strpos($h, 'Company Profile') !== false || strpos($h, 'company_name') !== false, 'profile: page itself still renders');

// 3e. Real save through the page's POST.
$pdo = $GLOBALS['pdo'];
$emp = $pdo->query("SELECT employee_id FROM employees WHERE status = 'active' ORDER BY employee_id LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);
$post = [
    '_csrf' => 'test-csrf',
    'company_tagline' => '  Quality first  ', 'company_year_founded' => '1850', 'company_mission' => 'Saved mission',
    'company_registration_no' => 'REG-7', 'company_about' => '', 'company_vision' => 'V',
    'company_services' => ['name' => ['Roads', ''], 'description' => ['Tarmac', 'orphan']],
    'company_core_values' => ['title' => ['Safety'], 'text' => ['Always']],
    'company_licences' => ['body' => [''], 'category' => ['x'], 'number' => ['y'], 'valid_until' => ['']],
    'company_bank_accounts' => ['bank' => ['NMB'], 'account_no' => ['123'], 'account_name' => [''], 'branch' => [''], 'swift' => ['']],
    'key_staff' => ['employee_id' => [$emp[0] ?? 0, $emp[0] ?? 0, '', $emp[1] ?? 0],
                    'qualification' => ['PhD', 'dup', '', ''], 'years_experience' => ['120', '3', '', 'abc'], 'professional_reg' => ['', '', '', 'R-2']],
];
[, $j] = runPage(['mode' => 'post', 'fill' => false, 'post' => $post]);
ok(is_array($j), 'save: page ran and reported back');
$S = $j['settings'] ?? [];
ok(($j['success'] ?? null) !== null && ($j['error'] ?? null) === null, 'save: success message, no error');
ok(($S['company_tagline'] ?? '') === 'Quality first' && ($S['company_mission'] ?? '') === 'Saved mission' && ($S['company_registration_no'] ?? '') === 'REG-7', 'save: text fields stored trimmed');
ok(($S['company_year_founded'] ?? 'x') === '', 'save: impossible year founded (1850) not stored');
ok(($S['company_services'] ?? null) === [['name' => 'Roads', 'description' => 'Tarmac']], 'save: services list stored, blank row dropped');
ok(($S['company_licences'] ?? null) === [], 'save: licence without a body dropped');
ok(($S['company_bank_accounts'][0]['bank'] ?? '') === 'NMB', 'save: bank account stored');
$st = $j['staff'] ?? [];
ok(count($st) === 2, 'save: key staff stored once each (duplicate + blank rows skipped)');
ok((int)($st[0]['years_experience'] ?? 0) === 80 && ($st[0]['qualification'] ?? '') === 'PhD', 'save: years capped at 80, first pick kept');
ok(array_key_exists('years_experience', $st[1] ?? []) && $st[1]['years_experience'] === null && ($st[1]['professional_reg'] ?? '') === 'R-2', 'save: non-number years left empty');

[, $j] = runPage(['mode' => 'post', 'post' => ['_csrf' => 'wrong'] + $post]);
ok(($j['error'] ?? null) !== null && (($j['settings']['company_mission'] ?? '') !== 'Saved mission'), 'save: wrong CSRF token refused, nothing stored');
[, $j] = runPage(['mode' => 'post', 'enable_projects' => '0', 'post' => $post]);
ok(($j['error'] ?? null) !== null && (($j['settings']['company_mission'] ?? '') !== 'Saved mission'), 'save: refused while Projects is off');

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
