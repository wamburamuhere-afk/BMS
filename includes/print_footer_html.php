<?php
require_once __DIR__ . '/../core/i18n_boot.php'; // t() safety net (see core/i18n_boot.php)
/* Standard print footer HTML — includes/print_footer_html.php
   Include once just before </body> in every standalone print page.
   Calling files may pre-set $printed_by / $printed_role / $printed_at;
   if not set, sensible defaults are derived from the session. */
if (empty($printed_by)) {
    $printed_by = trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? ''));
    if ($printed_by === '') $printed_by = $_SESSION['username'] ?? 'System';
}
if (empty($printed_role)) {
    $printed_role = $_SESSION['user_role'] ?? $_SESSION['role'] ?? 'User';
}
if (empty($printed_at)) {
    $printed_at = date('d M, Y') . ' at ' . date('H:i:s');
}
?>
<div class="footer-spacer"></div>
<div class="print-footer">
    <p><?= t('This document was Printed by') ?> <strong><?= caseFormat($printed_by) ?></strong> &mdash; <strong><?= htmlspecialchars(ucfirst($printed_role)) ?></strong> on <?= htmlspecialchars($printed_at) ?></p>
    <p class="brand"><?= t('Powered By BJP Technologies') ?> &copy; <?= date('Y') ?><?= t(', All Rights Reserved') ?></p>
</div>
