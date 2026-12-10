<?php
// CLI test: the Purchase Returns Supplier cell must keep its markup.
// api/get_purchase_returns.php already sends supplier_name as safe HTML
// (<strong>name</strong><br><small>company</small>); the table script must not run
// caseFormatJs() over that whole string (it escapes the tags, so the page printed
// "<Strong>Fine</Strong><Br>…" as text).
$pass = 0; $fail = 0;
function check(string $label, bool $ok): void { global $pass, $fail; echo ($ok ? '  PASS  ' : '  FAIL  ') . $label . "\n"; $ok ? $pass++ : $fail++; }

$root = dirname(__DIR__);
$js  = file_get_contents($root . '/assets/js/tables/bms-purchase-returns-table.js');
$api = file_get_contents($root . '/api/get_purchase_returns.php');

check('API still sends supplier_name as <strong> HTML', strpos($api, "'<strong>' . htmlspecialchars(\$row['supplier_name'])") !== false);
check('API escapes the company name', strpos($api, "htmlspecialchars(\$row['company_name'])") !== false);
check('table script defines htmlCase()', strpos($js, 'function htmlCase(') !== false);
check('supplier column renders through htmlCase', (bool)preg_match("/data: 'supplier_name', render: function \(d\) \{ return htmlCase\(d\); \}/", $js));
check('card view renders supplier through htmlCase', strpos($js, 'htmlCase(row.supplier_name)') !== false);
check('caseFormatJs is never applied to supplier_name', !preg_match('/caseFormatJs\(\s*(d|row\.supplier_name)\s*\)/', $js));
check('htmlCase changes text nodes only (TreeWalker)', strpos($js, 'createTreeWalker') !== false && strpos($js, 'nodeValue') !== false);

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
