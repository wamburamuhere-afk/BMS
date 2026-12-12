<?php
/**
 * app/constant/settings/sms_settings.php — Settings → Admin → SMS Settings (core/sms_nav.php), Smart BMS and Smart POS.
 * Admin only, never granted to a role: the sender name and getting more SMS (requests to the provider), which
 * messages go to customers automatically, their texts, and customers who do not want SMS. The page itself is the
 * company SMS page in its setup mode (app/constant/communication/sms.php), with a "Send SMS" button to daily SMS
 * (Comms → SMS in Smart BMS, the "SMS" menu item in Smart POS).
 */
define('BMS_SMS_SETUP_PAGE', true);
require __DIR__ . '/../communication/sms.php';
