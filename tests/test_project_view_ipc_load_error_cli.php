<?php
/**
 * BMS — Project details page, IPC tab never stuck on "Loading..." (2026-12-14).
 *
 * ipcLoadTable() returned quietly when get_ipcs.php failed (an error page, a
 * 403, an empty answer or success:false), and a script error while drawing
 * the rows did the same, so the tab kept showing "Loading..." with no way out.
 * It now shows the reason in the table and the phone cards, with a Retry
 * button. get_ipcs.php answers with a JSON message on a database error and
 * keeps one badly encoded character from emptying the whole answer.
 *
 * Run: php tests/test_project_view_ipc_load_error_cli.php   Exit 0 = pass.
 */
$root = dirname(__DIR__);
$passes = 0; $failures = 0;
function ok(bool $c, string $m): void { global $passes, $failures; if ($c) { $passes++; echo "  ✅ $m\n"; } else { $failures++; echo "  ❌ $m\n"; } }

$js  = (string) file_get_contents("$root/assets/js/project_view/pv_js_14.js");
$api = (string) file_get_contents("$root/api/operations/get_ipcs.php");

$fn = substr($js, (int) strpos($js, 'function ipcLoadTable()'), 9000);
ok(strpos($js, 'function ipcShowLoadError(message)') !== false, 'ipcShowLoadError() exists');
ok(strpos($fn, "if (!res || !res.success) { ipcShowLoadError(res && res.message); return; }") !== false, 'success:false shows the message');
ok(strpos($fn, '}).fail(function(xhr) {') !== false && strpos($fn, 'xhr.responseJSON.message') !== false, 'a failed request (403, 500, bad answer) shows a message');
ok(strpos($fn, '} catch (err) {') !== false && strpos($fn, "ipcShowLoadError('Could not show IPCs: '") !== false, 'an error while drawing the rows shows a message');
$err = substr($js, (int) strpos($js, 'function ipcShowLoadError'), 1200);
ok(strpos($err, 'ipcEscHtml(message') !== false, 'the message is escaped');
ok(strpos($err, 'onclick="ipcLoadTable()"') !== false, 'Retry loads the list again');
ok(strpos($err, "#proj-ipc-table tbody") !== false && strpos($err, "#proj-ipc-cards") !== false, 'shown in the table and the phone cards');
ok(strpos($err, 'ipcTable.destroy(); ipcTable = null;') !== false, 'an old table is cleared first');
ok(strpos($fn, "ipcTable = $('#proj-ipc-table').DataTable({ pageLength: 25, autoWidth: false, dom: 'frtip', columnDefs: [{ orderable: false, targets: [0, 8] }] });") !== false, 'the table itself is built as before');
ok(strpos($js, "$(document).on('shown.bs.tab', '#proj-ipc-tab', function() { ipcLoadTable(); });") !== false
   || strpos((string) file_get_contents("$root/assets/js/project_view/pv_js_15.js"), "$(document).on('shown.bs.tab', '#proj-ipc-tab', function() { ipcLoadTable(); });") !== false, 'opening the tab still loads the list');

ok(strpos($api, "assertScopeForRecord('projects', 'project_id', intval(\$project_id));") !== false, 'access check unchanged');
ok(strpos($api, '} catch (Throwable $e) {') !== false && strpos($api, "'success'=>false") !== false, 'a database error answers with a JSON message');
ok(strpos($api, 'JSON_INVALID_UTF8_SUBSTITUTE') !== false, 'one badly encoded character no longer empties the answer');
ok(strpos($api, "isAdmin() ? ' ' . \$e->getMessage() : ''") !== false, 'the technical detail is shown to admins only');

echo "\nPasses: $passes\nFailures: $failures\n";
exit($failures === 0 ? 0 : 1);
