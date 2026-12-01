<?php
/**
 * tests/test_website_enquiries_cli.php — the website's Contact form, sign-in windows and language switch (2026-12-01).
 *
 *   php tests/test_website_enquiries_cli.php
 *
 * Starts its own `php -S` on this checkout and uses real pages with real Host headers and a real session:
 *   A. Contact page: the form posts to the system (CSRF, honeypot, timer, phone + email), no WhatsApp hand-off
 *   B. A real message end to end: saved, on the Superadmin bell, e-mailed (captured to a file, never sent)
 *      to the support address + every superadmin, with Reply-To the visitor; HTML in the message is escaped
 *   C. Guards: no CSRF token, honeypot, too fast, missing contact, bad email/phone, 5-an-hour limit, GET,
 *      a company's address and the Superadmin address (404) — and nothing of a refused message is stored
 *   D. Without script: plain form post → back to /contact with the thank-you shown once
 *   E. Superadmin: route, menu item, bell link, the Enquiries page itself, Mark answered / Move back to open
 *   F. Sign-in: no link to the platform's own /login on the website or the sign-up page; the sign-up page's
 *      "Sign in" opens "Sign in to your company"
 *   G. Language: from Kiswahili, the English link really switches back (cookie included), on every page
 * Needs multi-company mode on in includes/config.php (TENANT_MODE / TENANT_BASE_DOMAIN).
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
$root = dirname(__DIR__);
require_once "$root/roots.php";
require_once "$root/core/control_db.php";
require_once "$root/core/public_site.php";
require_once "$root/core/landing_content.php";
require_once "$root/core/tenant_registration.php";
require_once "$root/core/superadmin_auth.php";
require_once "$root/core/website_enquiries.php";

$pass = 0; $fail = 0;
function ok(bool $c, string $m): void { global $pass, $fail; if ($c) { $pass++; echo "  \033[32m✅\033[0m $m\n"; } else { $fail++; echo "  \033[31m❌ $m\033[0m\n"; } }
function section(string $t): void { echo "\n\033[1m── $t ──\033[0m\n"; }

$base = tenantBaseDomain();
if (!tenantModeEnabled() || !$base) { echo "  \033[33m⚠ multi-company mode is off here — nothing to test\033[0m\n"; exit(0); }
$cp = getControlPdo();
$company = (string)$cp->query("SELECT subdomain FROM tenants WHERE status IN ('active','trial') ORDER BY id LIMIT 1")->fetchColumn();
$saHost = superadminHostLabel() . '.' . $base;
$saId = (int)$cp->query('SELECT id FROM superadmins ORDER BY id LIMIT 1')->fetchColumn();
$MARK = 'ZZ enquiry test';

$cleanup = function () use ($cp, $MARK) {
    $cp->prepare("DELETE FROM website_enquiries WHERE name LIKE ? OR ip_address = '127.0.0.9'")->execute([$MARK . '%']);
    $cp->prepare("DELETE FROM superadmin_notifications WHERE type = 'website_enquiry' AND title LIKE ?")->execute(['%' . $MARK . '%']);
};
$cleanup();
// The per-address limit counts every message from this address in the last hour: start from none.
$cp->exec("DELETE FROM website_enquiries WHERE ip_address = '127.0.0.1' AND created_at >= NOW() - INTERVAL 1 HOUR AND name LIKE 'ZZ%'");
$preexisting127 = (int)$cp->query("SELECT COUNT(*) FROM website_enquiries WHERE ip_address = '127.0.0.1' AND created_at >= NOW() - INTERVAL 1 HOUR")->fetchColumn();

// ── own server; e-mail captured to a file ────────────────────────────────────
$capture = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zz_enquiry_mail_' . getmypid() . '.jsonl';
@unlink($capture);
$port = 18000 + random_int(0, 900);
$router = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "zz_enquiry_router_$port.php";
file_put_contents($router, '<?php
$root = ' . var_export($root, true) . ';
$uri = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
$f = $root . $uri;
if ($uri !== "/" && is_file($f) && !preg_match("/\\.php$/", $f)) return false;
chdir($root);
// Test-only: a signed-in superadmin for the Enquiries page (the real sign-in is not under test here).
if (!empty($_SERVER["HTTP_X_TEST_SA"])) { if (session_status() === PHP_SESSION_NONE) session_start(); $_SESSION["superadmin_id"] = (int)$_SERVER["HTTP_X_TEST_SA"]; }
if (preg_match("#^/(api|ajax|actions)/.+\\.php$#", $uri) && is_file($f)) { require $f; return; }
require $root . "/index.php";
');
$env = getenv() + ['WEBSITE_ENQUIRY_MAIL_CAPTURE_FILE' => $capture];
$env['WEBSITE_ENQUIRY_MAIL_CAPTURE_FILE'] = $capture;
$proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", $router], [1 => ['file', 'NUL', 'w'], 2 => ['file', 'NUL', 'w']], $pipes, $root, $env);
register_shutdown_function(function () use (&$proc, $router, $capture, $cleanup) {
    global $pass, $fail;
    if (is_resource($proc)) proc_terminate($proc);
    @unlink($router); @unlink($capture);
    $cleanup();
    echo "\nPasses:   \033[32m$pass\033[0m\nFailures: " . ($fail === 0 ? "\033[32m0\033[0m" : "\033[31m$fail\033[0m") . "\n";
    if ($fail > 0) exit(1);
});
for ($i = 0; $i < 30; $i++) { if (@fsockopen('127.0.0.1', $port)) break; usleep(200000); }

/** One request; $jar keeps cookies between calls like a browser. */
function req(string $host, string $path, array &$jar, string $method = 'GET', ?array $post = null, array $hdr = []): array
{
    global $port;
    $h = "Host: $host\r\n";
    if ($jar) $h .= 'Cookie: ' . implode('; ', array_map(fn($k, $v) => "$k=$v", array_keys($jar), $jar)) . "\r\n";
    foreach ($hdr as $k => $v) $h .= "$k: $v\r\n";
    $opt = ['method' => $method, 'header' => $h, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 60];
    if ($post !== null) { $opt['content'] = http_build_query($post); $opt['header'] .= "Content-Type: application/x-www-form-urlencoded\r\n"; }
    $body = @file_get_contents("http://127.0.0.1:$port$path", false, stream_context_create(['http' => $opt]));
    $lines = $http_response_header ?? [];
    preg_match('#HTTP/\S+\s+(\d+)#', $lines[0] ?? '', $m);
    $hh = [];
    foreach (array_slice($lines, 1) as $line) {
        $p = strpos($line, ':'); if (!$p) continue;
        $k = strtolower(trim(substr($line, 0, $p))); $v = trim(substr($line, $p + 1));
        if ($k === 'set-cookie' && preg_match('/^([^=;]+)=([^;]*)/', $v, $c)) $jar[$c[1]] = $c[2];
        $hh[$k] = $v;
    }
    return ['code' => (int)($m[1] ?? 0), 'h' => $hh, 'body' => (string)$body];
}
$J = ['Accept' => 'application/json'];
$count = fn(string $like) => (int)(function () use ($cp, $like) { $s = $cp->prepare('SELECT COUNT(*) FROM website_enquiries WHERE name LIKE ?'); $s->execute([$like]); return $s->fetchColumn(); })();
$mails = fn() => is_file($capture) ? array_map(fn($l) => json_decode($l, true), array_filter(explode("\n", (string)file_get_contents($capture)))) : [];

// ─────────────────────────────────────────────────────────────────────────────
section('A. Contact page');
$jar = [];
foreach (['en' => '/contact?lang=en', 'sw' => '/contact?lang=sw'] as $l => $p) {
    $b = req($base, $p, $jar)['body'];
    ok(preg_match('#<form id="msgForm" method="post" action="/actions/website_enquiry.php"#', $b) === 1, "[$l] the form posts to the system (actions/website_enquiry.php)");
    ok(preg_match('#name="_csrf" value="[0-9a-f]{64}"#', $b) && strpos($b, 'name="website"') !== false && preg_match('#name="t" value="\d+"#', $b)
       && strpos($b, 'name="lang" value="' . $l . '"') !== false, "[$l] CSRF token, hidden honeypot, form timer and language are in the form");
    ok(strpos($b, 'name="phone"') !== false && strpos($b, 'name="email"') !== false && strpos($b, 'name="business"') !== false && strpos($b, 'name="message"') !== false,
       "[$l] asks for phone, email, business type and message");
    ok(strpos($b, "wa.me/' + wa + '?text=") === false && strpos($b, 'data-wa=') === false, "[$l] the old WhatsApp-only hand-off is gone");
}
ok(strpos(req($base, '/contact?lang=sw', $jar)['body'], 'Tuma ujumbe') !== false && strpos(req($base, '/contact?lang=en', $jar)['body'], 'Send message') !== false, 'button text in each language');

// ─────────────────────────────────────────────────────────────────────────────
section('B. A real message end to end');
$jar = [];
$page = req($base, '/contact?lang=en', $jar)['body'];
preg_match('#name="_csrf" value="([0-9a-f]{64})"#', $page, $tok);
$csrf = $tok[1] ?? '';
$good = ['_csrf' => $csrf, 'lang' => 'en', 't' => time() - 30, 'website' => '', 'name' => "$MARK One", 'phone' => '0712 345 678',
         'email' => 'visitor@example.test', 'business' => 'restaurant', 'message' => "Hello <script>alert(1)</script>\nWe need a POS."];
$r = req($base, '/actions/website_enquiry.php', $jar, 'POST', $good, $J);
$d = json_decode($r['body'], true);
ok($r['code'] === 200 && ($d['success'] ?? false) === true && ($d['message'] ?? '') === websiteEnquiryMessages(false)['thanks'], 'accepted, the visitor is thanked (' . $r['code'] . ')');
$row = $cp->query("SELECT * FROM website_enquiries WHERE name = " . $cp->quote("$MARK One"))->fetch(PDO::FETCH_ASSOC);
ok($row && $row['phone'] === '0712 345 678' && $row['email'] === 'visitor@example.test' && $row['business_type'] === 'restaurant' && $row['lang'] === 'en'
   && $row['handled_at'] === null && $row['ip_address'] === '127.0.0.1', 'saved with phone, email, business, language and address; open');
ok($row && strpos($row['message'], '<script>') !== false, 'message stored exactly as typed (escaped only when shown)');
$bell = $cp->query("SELECT * FROM superadmin_notifications WHERE type = 'website_enquiry' AND title = " . $cp->quote("Website enquiry — $MARK One"))->fetch(PDO::FETCH_ASSOC);
ok($bell && $bell['tenant_id'] === null && strpos($bell['body'], '0712 345 678') !== false && strpos($bell['body'], 'Restaurant') !== false && (int)$bell['is_read'] === 0,
   'the Superadmin bell rings (unread, with phone and business)');
usleep(300000);
$m = array_values(array_filter($mails(), fn($x) => strpos($x['subject'] ?? '', "$MARK One") !== false));
$expectTo = websiteEnquiryRecipients();
ok(count($m) === 1, 'one e-mail prepared (captured, not sent)');
ok($m && $m[0]['to'] === $expectTo && in_array(strtolower((string)$cp->query('SELECT email FROM superadmins ORDER BY id LIMIT 1')->fetchColumn()), $m[0]['to'], true),
   'sent to the support address + every superadmin (' . implode(', ', $expectTo) . ')');
ok($m && $m[0]['subject'] === 'BMS: Website enquiry #' . (int)$row['id'] . " — $MARK One" && $m[0]['reply_to'] === 'visitor@example.test', 'subject names the message; Reply-To is the visitor');
ok($m && strpos($m[0]['html'], '&lt;script&gt;') !== false && strpos($m[0]['html'], '<script>') === false && strpos($m[0]['html'], '/enquiries') !== false,
   'e-mail escapes the message and links to Superadmin › Enquiries');
// Kiswahili message, phone only
$r = req($base, '/actions/website_enquiry.php', $jar, 'POST', ['lang' => 'sw', 'name' => "$MARK Two", 'email' => '', 'phone' => '+255 712 000 111', 'business' => ''] + $good, $J);
$d = json_decode($r['body'], true);
ok(($d['success'] ?? false) && $d['message'] === websiteEnquiryMessages(true)['thanks'] && $count("$MARK Two") === 1, 'Kiswahili visitor, phone only: saved and thanked in Kiswahili');

// ─────────────────────────────────────────────────────────────────────────────
section('C. Guards — refused messages are not stored');
$before = $count("$MARK%");
$cases = [
    'no CSRF token'          => [['_csrf' => ''], 419],
    'wrong CSRF token'       => [['_csrf' => str_repeat('a', 64)], 419],
    'honeypot filled'        => [['website' => 'http://spam.example'], 422],
    'sent in 1 second'       => [['t' => time()], 422],
    'no form time'           => [['t' => ''], 422],
    'page open for 2 days'   => [['t' => time() - 2 * 86400], 419],
    'no name'                => [['name' => ''], 422],
    'no message'             => [['message' => '   '], 422],
    'neither phone nor email'=> [['phone' => '', 'email' => ''], 422],
    'bad email'              => [['email' => 'not-an-email', 'phone' => ''], 422],
    'bad phone'              => [['phone' => 'call me', 'email' => ''], 422],
];
foreach ($cases as $label => [$over, $code]) {
    $p = array_merge($good, ['name' => "$MARK Refused"], $over);
    $r = req($base, '/actions/website_enquiry.php', $jar, 'POST', $p, $J);
    $d = json_decode($r['body'], true);
    ok($r['code'] === $code && ($d['success'] ?? null) === false && trim((string)($d['message'] ?? '')) !== '', "$label → $code with a message");
}
ok($count("$MARK%") === $before, 'none of the refused messages was stored');
$r = req($base, '/actions/website_enquiry.php', $jar, 'POST', ['_csrf' => ''] + $good + ['lang' => 'sw'], $J);
ok(json_decode($r['body'], true)['message'] === websiteEnquiryMessages(false)['reload'], 'expired session: told to reload, in the page language');
$r = req($base, '/actions/website_enquiry.php', $jar, 'POST', array_merge($good, ['_csrf' => '', 'lang' => 'sw']), $J);
ok(json_decode($r['body'], true)['message'] === websiteEnquiryMessages(true)['reload'], '…and in Kiswahili for a Kiswahili page');
ok(req($base, '/actions/website_enquiry.php', $jar)['code'] === 405, 'GET → 405');
if ($company !== '') {
    $cj = [];
    ok(req("$company.$base", '/actions/website_enquiry.php', $cj, 'POST', $good, $J)['code'] === 404, "a company's address ($company) → 404");
}
$sj = [];
ok(req($saHost, '/actions/website_enquiry.php', $sj, 'POST', $good, $J)['code'] === 404, 'the Superadmin address → 404');
// Limit: 5 an hour per address (2 already sent above + any from this address in the last hour).
$sentOk = 2 + $preexisting127;
$codes = [];
for ($i = $sentOk; $i < WEBSITE_ENQUIRY_PER_IP_HOUR + 1; $i++) {
    $codes[] = req($base, '/actions/website_enquiry.php', $jar, 'POST', array_merge($good, ['name' => "$MARK Limit $i"]), $J)['code'];
}
ok(array_slice($codes, 0, -1) === array_fill(0, count($codes) - 1, 200) && end($codes) === 429, 'the 6th message in an hour from one address → 429 (' . implode(',', $codes) . ')');
ok($count("$MARK Limit%") === WEBSITE_ENQUIRY_PER_IP_HOUR - $sentOk, 'the refused one was not stored');
$res = websiteEnquirySubmit($cp, array_merge($good, ['name' => "$MARK Direct"]), '127.0.0.9');
ok($res['ok'] && $res['code'] === 'ok', 'another address is not affected by that limit');

// ─────────────────────────────────────────────────────────────────────────────
section('D. Without script (plain form post)');
$cp->exec("DELETE FROM website_enquiries WHERE name LIKE " . $cp->quote("$MARK Limit%"));   // room under the limit again (keeps "One" for section E)
$jar2 = [];
$pg = req($base, '/contact?lang=sw', $jar2)['body'];
preg_match('#name="_csrf" value="([0-9a-f]{64})"#', $pg, $tk);
$r = req($base, '/actions/website_enquiry.php', $jar2, 'POST', array_merge($good, ['_csrf' => $tk[1] ?? '', 'lang' => 'sw', 'name' => "$MARK NoJS"]));
ok($r['code'] === 303 && ($r['h']['location'] ?? '') === '/contact?lang=sw', 'redirects back to /contact (Kiswahili kept)');
$after = req($base, '/contact?lang=sw', $jar2)['body'];
ok(preg_match('#<div class="okmsg" id="m-ok" role="status">\s*<strong id="m-ok-text">' . preg_quote(htmlspecialchars(websiteEnquiryMessages(true)['thanks'], ENT_QUOTES), '#') . '#', $after) === 1
   && preg_match('#<form id="msgForm"[^>]* hidden>#', $after) === 1, 'the thank-you shows and the form is hidden');
ok(preg_match('#<div class="okmsg" id="m-ok" role="status" hidden>#', req($base, '/contact?lang=sw', $jar2)['body']) === 1, '…only once (next visit shows the form again)');
$r = req($base, '/actions/website_enquiry.php', $jar2, 'POST', array_merge($good, ['_csrf' => $tk[1] ?? '', 'name' => "$MARK NoJS2", 'phone' => '', 'email' => '']));
$e = req($base, '/contact', $jar2)['body'];
ok($r['code'] === 303 && strpos($e, htmlspecialchars(websiteEnquiryMessages(false)['either'], ENT_QUOTES)) !== false, 'a refusal shows its reason on the page');

// ─────────────────────────────────────────────────────────────────────────────
section('E. Superadmin › Enquiries');
ok((superadminRouteMap()['enquiries'] ?? '') === "$root/app/superadmin/enquiries.php" && !is_dir("$root/enquiries"), 'route /enquiries → app/superadmin/enquiries.php (no folder of that name)');
$ui = (string)file_get_contents("$root/core/superadmin_ui.php");
ok(strpos($ui, "saUrl('enquiries')") !== false && strpos($ui, 'websiteEnquiryOpenCount()') !== false, 'menu item "Enquiries" with the open count');
ok(strpos($ui, "\$nType === 'website_enquiry') { \$tenantUrl = saUrl('enquiries')") !== false, 'a website_enquiry bell item opens Enquiries (not a company)');
$open = websiteEnquiryOpenCount();
ok($open >= 2, "open count includes the new messages ($open)");
if ($saId > 0) {
    $aj = [];
    $pgE = req($saHost, '/enquiries', $aj, 'GET', null, ['X-Test-SA' => (string)$saId]);
    ok($pgE['code'] === 200 && strpos($pgE['body'], 'Website enquiries') !== false && strpos($pgE['body'], htmlspecialchars("$MARK One", ENT_QUOTES)) !== false,
       'the page lists the new message (' . $pgE['code'] . ')');
    ok(strpos($pgE['body'], '&lt;script&gt;alert(1)&lt;/script&gt;') !== false && strpos($pgE['body'], '<script>alert(1)') === false, 'the message is escaped on the page');
    ok(strpos($pgE['body'], 'https://wa.me/255712345678') !== false && strpos($pgE['body'], 'mailto:visitor@example.test') !== false, 'reply links: WhatsApp (07… → 2557…) and email');
    ok(strpos($pgE['body'], 'Mark answered') !== false && strpos($pgE['body'], 'Enquiries') !== false, 'Mark answered button and the menu item are shown');
    // The action, over HTTP with the real CSRF token of that session
    preg_match("#SA_CSRF_TOKEN = '([0-9a-f]{64})'#", $pgE['body'], $st);
    $id = (int)$row['id'];
    $a = req($saHost, '/actions/superadmin_enquiries.php', $aj, 'POST', ['action' => 'answered', 'id' => $id, '_csrf' => $st[1] ?? ''], ['X-Test-SA' => (string)$saId]);
    $done = $cp->query("SELECT handled_at, handled_by FROM website_enquiries WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
    ok($a['code'] === 200 && json_decode($a['body'], true)['success'] === true && $done['handled_at'] !== null && $done['handled_by'] !== '', 'Mark answered → saved with who and when');
    $a2 = req($saHost, '/actions/superadmin_enquiries.php', $aj, 'POST', ['action' => 'answered', 'id' => $id, '_csrf' => $st[1] ?? ''], ['X-Test-SA' => (string)$saId]);
    ok($a2['code'] === 422 && json_decode($a2['body'], true)['success'] === false, 'marking it twice → refused, nothing changes');
    ok(websiteEnquiryOpenCount() === $open - 1, 'open count drops by one');
    $ans = req($saHost, '/enquiries?show=answered', $aj, 'GET', null, ['X-Test-SA' => (string)$saId])['body'];
    ok(strpos($ans, htmlspecialchars("$MARK One", ENT_QUOTES)) !== false && strpos($ans, 'Move back to open') !== false, 'it moves to the Answered list');
    $a3 = req($saHost, '/actions/superadmin_enquiries.php', $aj, 'POST', ['action' => 'open', 'id' => $id, '_csrf' => $st[1] ?? ''], ['X-Test-SA' => (string)$saId]);
    ok($a3['code'] === 200 && $cp->query("SELECT handled_at FROM website_enquiries WHERE id = $id")->fetchColumn() === null, 'Move back to open works');
    $a4 = req($saHost, '/actions/superadmin_enquiries.php', $aj, 'POST', ['action' => 'answered', 'id' => $id, '_csrf' => 'bad'], ['X-Test-SA' => (string)$saId]);
    ok($a4['code'] === 419, 'wrong CSRF token → 419');
} else {
    ok(false, 'a local superadmin to test the page with');
}
$nj = [];
$anon = req($saHost, '/actions/superadmin_enquiries.php', $nj, 'POST', ['action' => 'answered', 'id' => (int)$row['id']]);
ok(in_array($anon['code'], [401, 419], true) && $cp->query('SELECT handled_at FROM website_enquiries WHERE id = ' . (int)$row['id'])->fetchColumn() === null, 'not signed in → refused (' . $anon['code'] . ')');
$pj = [];
ok(req($base, '/actions/superadmin_enquiries.php', $pj, 'POST', ['action' => 'answered', 'id' => (int)$row['id']])['code'] >= 400, 'from the public address → refused');
ok(in_array(req($saHost, '/enquiries', $nj)['code'], [302, 303], true), 'Enquiries page without signing in → sent to sign-in');

// ─────────────────────────────────────────────────────────────────────────────
section('F. Sign-in: never the platform\'s own /login on public pages');
$jj = [];
foreach (['en', 'sw'] as $l) {
    foreach (array_keys(publicSitePages()) as $p) {
        $b = req($base, '/' . $p . '?lang=' . $l, $jj)['body'];
        if (preg_match('#href="/login"#', $b) || preg_match('#BJP staff|Wafanyakazi wa BJP#', $b)) { ok(false, "/$p [$l] still links to /login"); continue 2; }
    }
    ok(true, "[$l] no website page links to /login or shows a staff sign-in");
    $b = req($base, '/?lang=' . $l, $jj)['body'];
    $T = landingCopy($l === 'sw', 0);
    ok(preg_match('#id="loginDlg".*?' . preg_quote(htmlspecialchars($T['co_title'], ENT_QUOTES), '#') . '.*?' . preg_quote(htmlspecialchars($T['co_sub'], ENT_QUOTES), '#') . '.*?id="findCo"#s', $b) === 1,
       "[$l] Log in window: \"{$T['co_title']}\" / \"{$T['co_sub']}\" with the address box");
    $rg = req($base, '/register?lang=' . $l, $jj)['body'];
    ok(!preg_match('#href="/login"#', $rg), "[$l] sign-up page has no link to /login");
    ok(preg_match('#id="signinLine">[^<]+<a href="\#" role="button" data-open-find>#', $rg) === 1 && strpos($rg, 'data-open-find>' . htmlspecialchars($l === 'sw' ? '← Nina akaunti tayari: ingia' : '← I already have an account: sign in', ENT_QUOTES)) !== false,
       "[$l] \"Already have an account? Sign in\" and the first step's button open the company window");
    ok(preg_match('#<dialog class="find-dlg" id="findDlg".*?' . preg_quote($l === 'sw' ? 'Ingia kwenye kampuni yako' : 'Sign in to your company', '#') . '.*?id="findSub".*?\.' . preg_quote($base, '#') . '<#s', $rg) === 1,
       "[$l] sign-up page has the \"Sign in to your company\" window with .$base");
    ok(strpos($rg, "fetch('/api/mobile/tenant_info.php?subdomain='") !== false, "[$l] it finds the company with the same lookup as the website");
}
$ti = json_decode(req($base, '/api/mobile/tenant_info.php?subdomain=' . rawurlencode($company), $jj)['body'], true);
ok($company === '' || (($ti['success'] ?? false) && str_contains((string)$ti['tenant_url'], $company)), "the lookup finds a real company ($company)");
$ti2 = json_decode(req($base, '/api/mobile/tenant_info.php?subdomain=zz-no-such-company-x', $jj)['body'], true);
ok(($ti2['success'] ?? null) === false, 'an unknown address → not found');

// ─────────────────────────────────────────────────────────────────────────────
section('G. Language: English really switches back from Kiswahili');
foreach (array_keys(publicSitePages()) as $p) {
    $lj = [];
    $sw = req($base, '/' . $p . '?lang=sw', $lj)['body'];
    preg_match('#<a href="([^"]+)" hreflang="en" lang="en"#', $sw, $en);
    $href = html_entity_decode($en[1] ?? '', ENT_QUOTES);
    $after = req($base, $href, $lj);
    ok(str_contains($href, 'lang=en') && strpos($after['body'], '<html lang="en"') !== false && ($lj['bms_lang'] ?? '') === 'en',
       "/$p: Kiswahili → English link ($href) shows English and remembers it");
    ok(strpos(req($base, '/' . $p, $lj)['body'], '<html lang="en"') !== false, "/$p: the next plain visit stays English");
}
$lj = ['bms_lang' => 'sw'];
ok(strpos(req($base, '/register', $lj)['body'], '<html lang="sw"') !== false, 'sign-up: a remembered Kiswahili choice opens in Kiswahili');
$rgSw = req($base, '/register?lang=sw', $lj)['body'];
preg_match('#<a href="(\?[^"]*lang=en[^"]*)"#', $rgSw, $re);
ok(!empty($re[1]) && strpos(req($base, '/register' . html_entity_decode($re[1]), $lj)['body'], '<html lang="en"') !== false && ($lj['bms_lang'] ?? '') === 'en',
   'sign-up: its English link switches back and remembers it');
