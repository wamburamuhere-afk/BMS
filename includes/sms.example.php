<?php
/**
 * includes/sms.example.php — the SHAPE of the platform SMS server file (sms_plan.md A9).
 *
 * Do NOT put a token here or anywhere in git. On each server, as root:
 *
 *     sudo mkdir -p /etc/bms
 *     sudo cp includes/sms.example.php /etc/bms/sms.php
 *     sudo nano /etc/bms/sms.php                  # paste the NextSMS token; demo keeps mode 'test'
 *     sudo chown root:www-data /etc/bms/sms.php
 *     sudo chmod 0640 /etc/bms/sms.php
 *     php scripts/sms_check.php --to=2557XXXXXXXX  # checks everything without sending
 *
 * Another location: set BMS_SMS_CONFIG=/path/to/sms.php for PHP-FPM and the cron user.
 */
return [
    'token'       => 'PASTE-THE-NEXTSMS-API-TOKEN-HERE',  // NextSMS: Customer Profile > Customization > API Keys
    'mode'        => 'test',                              // only the exact word 'live' sends real SMS
    'alert_email' => '',                                  // extra address for token / balance alerts
    'low_balance' => 20000,                               // TZS: alert when NextSMS holds less than this
    'ref_prefix'  => '',                                  // e.g. 'PROD' / 'DEMO'; default from the control DB name
];
