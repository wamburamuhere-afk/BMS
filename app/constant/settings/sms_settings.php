<?php
/**
 * app/constant/settings/sms_settings.php — Smart POS: Settings → Admin → SMS Settings (core/sms_nav.php).
 * Admin only, never granted to a role: the sender name and getting more SMS (requests to the provider), which
 * messages go to customers automatically, their texts, and customers who do not want SMS. The page itself is the
 * company SMS page in its setup mode (app/constant/communication/sms.php); daily SMS is the "SMS" menu item.
 * Smart BMS is sent to its SMS page's Settings tab, where its setup has always been.
 */
define('BMS_SMS_SETUP_PAGE', true);
require __DIR__ . '/../communication/sms.php';
