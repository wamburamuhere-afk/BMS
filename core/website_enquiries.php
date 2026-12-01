<?php
/**
 * core/website_enquiries.php — messages sent from the public website's Contact page (2026-12-01).
 *
 * Before this, the Contact form only opened WhatsApp with the text ready: nothing reached BJP unless the
 * visitor also pressed Send there, and nothing was recorded. Now every message is:
 *   1. saved in the control database (`website_enquiries`),
 *   2. shown in Superadmin › Enquiries (with a count in the menu) until someone marks it answered,
 *   3. announced on the Superadmin bell, and
 *   4. e-mailed to the support address (Superadmin › Support) and to every superadmin.
 * Same design as the LMS website (actions/landing_contact.php + app/superadmin/enquiries.php there).
 *
 * Protection, because the form is public: platform address only, CSRF token, a hidden honeypot field,
 * a form timer (sent in under 3 seconds = a bot), at most 5 messages an hour per address and 60 an hour
 * for the whole platform. Bots are told nothing useful and nothing of theirs is stored.
 *
 * Tests set WEBSITE_ENQUIRY_MAIL_CAPTURE_FILE (constant or environment) so the e-mail is written to a
 * file instead of being sent — the local platform SMTP is real.
 *
 * Control database only; never opens a company's database.
 *
 * Public API:
 *   websiteEnquiriesSchema(PDO $admin, string $controlDb): array
 *   websiteEnquiryBusinessTypes(bool $sw = false): array
 *   websiteEnquiryMessages(bool $sw): array
 *   websiteEnquirySubmit(PDO $ctl, array $in, string $ip): array
 *   websiteEnquiryNotify(int $id): void
 *   websiteEnquiryRecipients(): array
 *   websiteEnquiryOpenCount(): int
 *   websiteEnquiryList(string $filter = 'open', int $limit = 200): array
 *   websiteEnquirySetAnswered(int $id, bool $answered, string $by): array
 */

require_once __DIR__ . '/control_db.php';

if (!defined('WEBSITE_ENQUIRY_PER_IP_HOUR'))   define('WEBSITE_ENQUIRY_PER_IP_HOUR', 5);
if (!defined('WEBSITE_ENQUIRY_PLATFORM_HOUR')) define('WEBSITE_ENQUIRY_PLATFORM_HOUR', 60);
if (!defined('WEBSITE_ENQUIRY_MIN_SECONDS'))   define('WEBSITE_ENQUIRY_MIN_SECONDS', 3);

if (!function_exists('websiteEnquiriesSchema')) {
    /** Creates the table (scripts/setup_control_db.php, run on every deploy). Idempotent. */
    function websiteEnquiriesSchema(PDO $admin, string $controlDb): array
    {
        $admin->exec("
            CREATE TABLE IF NOT EXISTS `{$controlDb}`.`website_enquiries` (
                `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `name`          VARCHAR(100) NOT NULL,
                `phone`         VARCHAR(40)  NULL,
                `email`         VARCHAR(120) NULL,
                `business_type` VARCHAR(20)  NULL,
                `message`       TEXT         NOT NULL,
                `lang`          CHAR(2)      NOT NULL DEFAULT 'en',
                `ip_address`    VARCHAR(45)  NULL,
                `handled_at`    DATETIME     NULL,
                `handled_by`    VARCHAR(191) NULL,
                `created_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_wenq_open` (`handled_at`, `id`),
                KEY `idx_wenq_ip_time` (`ip_address`, `created_at`),
                KEY `idx_wenq_time` (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
        ");
        return ['website_enquiries'];
    }
}

if (!function_exists('websiteEnquiryBusinessTypes')) {
    /** The "Type of business" choices: stored key => label. */
    function websiteEnquiryBusinessTypes(bool $sw = false): array
    {
        return $sw
            ? ['shop' => 'Duka', 'restaurant' => 'Mgahawa', 'company' => 'Kampuni', 'other' => 'Nyingine']
            : ['shop' => 'Shop', 'restaurant' => 'Restaurant', 'company' => 'Company', 'other' => 'Other'];
    }
}

if (!function_exists('websiteEnquiryMessages')) {
    /** What the visitor is told — one source for the server and the page's own checks. */
    function websiteEnquiryMessages(bool $sw): array
    {
        return $sw ? [
            'need'      => 'Andika jina lako na ujumbe.',
            'either'    => 'Weka namba ya simu au barua pepe ili tukujibu.',
            'email_bad' => 'Barua pepe si sahihi.',
            'phone_bad' => 'Namba ya simu si sahihi.',
            'too_many'  => 'Ujumbe mwingi kwa sasa. Tafadhali jaribu tena baada ya saa moja.',
            'reload'    => 'Ukurasa huu umekaa muda mrefu. Tafadhali fungua upya kisha ujaribu tena.',
            'failed'    => 'Ujumbe haukutumwa. Tafadhali jaribu tena.',
            'thanks'    => 'Asante! Tumepokea ujumbe wako na tutawasiliana nawe hivi karibuni.',
        ] : [
            'need'      => 'Please enter your name and a message.',
            'either'    => 'Give a phone number or an email so we can reply.',
            'email_bad' => 'The email address is not valid.',
            'phone_bad' => 'The phone number is not valid.',
            'too_many'  => 'Too many messages right now. Please try again in an hour.',
            'reload'    => 'This page has been open a long time. Please reload it and try again.',
            'failed'    => 'Your message could not be sent. Please try again.',
            'thanks'    => 'Thank you! We received your message and will get back to you soon.',
        ];
    }
}

if (!function_exists('websiteEnquirySubmit')) {
    /**
     * Checks and saves one message from the Contact form. Does not notify (see websiteEnquiryNotify()),
     * so the caller can answer the visitor first.
     *
     * @param array  $in  name, phone, email, business, message, lang, website (honeypot), t (page time)
     * @return array{ok:bool, code:string, message:string, id:?int}
     *   code: ok | invalid | bot | stale | throttled | error
     */
    function websiteEnquirySubmit(PDO $ctl, array $in, string $ip): array
    {
        $sw  = ($in['lang'] ?? '') === 'sw';
        $M   = websiteEnquiryMessages($sw);
        $out = fn(bool $ok, string $code, string $msg, ?int $id = null) => ['ok' => $ok, 'code' => $code, 'message' => $msg, 'id' => $id];
        $s   = static fn(string $k, int $max): string
            => mb_substr(trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', is_string($in[$k] ?? null) ? (string)$in[$k] : '') ?? ''), 0, $max);

        // Bots: the hidden field is filled, or the form came back faster than a person can type.
        $t   = (string)($in['t'] ?? '');
        $age = ctype_digit($t) ? time() - (int)$t : -1;
        if ($s('website', 200) !== '' || $age < WEBSITE_ENQUIRY_MIN_SECONDS) {
            return $out(false, 'bot', $M['failed']);
        }
        if ($age > 86400) return $out(false, 'stale', $M['reload']);

        $name  = $s('name', 100);
        $phone = $s('phone', 40);
        $email = $s('email', 120);
        $msg   = $s('message', 2000);
        $biz   = $s('business', 20);
        if (!array_key_exists($biz, websiteEnquiryBusinessTypes())) $biz = '';

        if ($name === '' || $msg === '')                                          return $out(false, 'invalid', $M['need']);
        if ($phone === '' && $email === '')                                       return $out(false, 'invalid', $M['either']);
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL))          return $out(false, 'invalid', $M['email_bad']);
        if ($phone !== '' && !preg_match('/^\+?[0-9 ()-]{7,40}$/', $phone)
            || $phone !== '' && strlen(preg_replace('/\D/', '', $phone)) < 7)     return $out(false, 'invalid', $M['phone_bad']);

        $ip = substr($ip, 0, 45);
        try {
            $q = $ctl->prepare('SELECT COUNT(*) FROM website_enquiries WHERE ip_address = ? AND created_at >= NOW() - INTERVAL 1 HOUR');
            $q->execute([$ip]);
            $perIp = (int)$q->fetchColumn();
            $all   = (int)$ctl->query('SELECT COUNT(*) FROM website_enquiries WHERE created_at >= NOW() - INTERVAL 1 HOUR')->fetchColumn();
            if ($perIp >= WEBSITE_ENQUIRY_PER_IP_HOUR || $all >= WEBSITE_ENQUIRY_PLATFORM_HOUR) {
                return $out(false, 'throttled', $M['too_many']);
            }
            $ctl->prepare('INSERT INTO website_enquiries (name, phone, email, business_type, message, lang, ip_address) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([$name, $phone !== '' ? $phone : null, $email !== '' ? $email : null, $biz !== '' ? $biz : null, $msg, $sw ? 'sw' : 'en', $ip]);
            return $out(true, 'ok', $M['thanks'], (int)$ctl->lastInsertId());
        } catch (Throwable $e) {
            error_log('websiteEnquirySubmit: ' . $e->getMessage());
            return $out(false, 'error', $M['failed']);
        }
    }
}

if (!function_exists('websiteEnquiryRecipients')) {
    /** Who is e-mailed: the support address (Superadmin › Support) and every superadmin, once each. */
    function websiteEnquiryRecipients(): array
    {
        $list = [];
        try {
            require_once __DIR__ . '/support.php';
            $list[] = (string)(supportSettings()['support_email'] ?? '');
        } catch (Throwable $e) { /* no support settings yet */ }
        try {
            foreach (getControlPdo()->query('SELECT email FROM superadmins')->fetchAll(PDO::FETCH_COLUMN) as $e) $list[] = (string)$e;
        } catch (Throwable $e) {
            error_log('websiteEnquiryRecipients: ' . $e->getMessage());
        }
        $out = [];
        foreach ($list as $e) {
            $e = strtolower(trim($e));
            if ($e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL) && !in_array($e, $out, true)) $out[] = $e;
        }
        return $out;
    }
}

if (!function_exists('websiteEnquiryNotify')) {
    /** Bell + e-mail for one saved message. Never throws: the message is already saved. */
    function websiteEnquiryNotify(int $id): void
    {
        try {
            $st = getControlPdo()->prepare('SELECT * FROM website_enquiries WHERE id = ?');
            $st->execute([$id]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            error_log('websiteEnquiryNotify read: ' . $e->getMessage());
            return;
        }
        if (!$r) return;

        $types   = websiteEnquiryBusinessTypes();
        $biz     = $types[$r['business_type'] ?? ''] ?? '';
        $contact = trim(($r['phone'] ?? '') . (($r['phone'] ?? '') !== '' && ($r['email'] ?? '') !== '' ? ' · ' : '') . ($r['email'] ?? ''));

        // 1. The bell (platform-wide, not one company's: tenant_id stays NULL).
        try {
            getControlPdo()->prepare("
                INSERT INTO superadmin_notifications (type, title, body, tenant_id, tenant_name, subdomain)
                VALUES ('website_enquiry', ?, ?, NULL, NULL, NULL)
            ")->execute([
                mb_substr('Website enquiry — ' . $r['name'], 0, 255),
                mb_substr($contact . ($biz !== '' ? ' · ' . $biz : '') . ' — ' . preg_replace('/\s+/', ' ', (string)$r['message']), 0, 500),
            ]);
        } catch (Throwable $e) {
            error_log('websiteEnquiryNotify bell: ' . $e->getMessage());
        }

        // 2. The e-mail.
        $h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $link = '';
        try {
            require_once __DIR__ . '/superadmin_auth.php';
            $base = function_exists('tenantBaseDomain') ? (string)tenantBaseDomain() : '';
            if ($base !== '') $link = 'https://' . superadminHostLabel() . '.' . $base . '/enquiries';
        } catch (Throwable $e) { $link = ''; }
        $rows = '<tr><td style="padding:4px 12px 4px 0;color:#64748b">Name</td><td><strong>' . $h($r['name']) . '</strong></td></tr>';
        if (($r['phone'] ?? '') !== '' && $r['phone'] !== null) $rows .= '<tr><td style="padding:4px 12px 4px 0;color:#64748b">Phone</td><td>' . $h($r['phone']) . '</td></tr>';
        if (($r['email'] ?? '') !== '' && $r['email'] !== null) $rows .= '<tr><td style="padding:4px 12px 4px 0;color:#64748b">Email</td><td>' . $h($r['email']) . '</td></tr>';
        if ($biz !== '') $rows .= '<tr><td style="padding:4px 12px 4px 0;color:#64748b">Business</td><td>' . $h($biz) . '</td></tr>';
        $rows .= '<tr><td style="padding:4px 12px 4px 0;color:#64748b">Language</td><td>' . ($r['lang'] === 'sw' ? 'Kiswahili' : 'English') . '</td></tr>';
        $html = '<p>A new message was sent from the Contact page of the website.</p>'
              . '<table style="border-collapse:collapse;font-size:14px">' . $rows . '</table>'
              . '<p style="margin-top:14px;padding:12px 14px;background:#f1f5f9;border-radius:8px;white-space:pre-line">' . $h($r['message']) . '</p>'
              . ($link !== '' ? '<p>Open <a href="' . $h($link) . '">Platform Administration → Enquiries</a> and mark it answered once you have replied.</p>'
                              : '<p>Open <strong>Platform Administration → Enquiries</strong> and mark it answered once you have replied.</p>');
        $subject = 'BMS: Website enquiry #' . (int)$r['id'] . ' — ' . $r['name'];
        $to      = websiteEnquiryRecipients();
        if (!$to) return;

        $capture = defined('WEBSITE_ENQUIRY_MAIL_CAPTURE_FILE') ? (string)WEBSITE_ENQUIRY_MAIL_CAPTURE_FILE : (string)getenv('WEBSITE_ENQUIRY_MAIL_CAPTURE_FILE');
        if ($capture !== '') {
            @file_put_contents($capture, json_encode(['to' => $to, 'subject' => $subject, 'html' => $html,
                'reply_to' => ($r['email'] ?? '') ?: null], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
            return;
        }
        try {
            require_once __DIR__ . '/platform_settings.php';
            require_once __DIR__ . '/mailer.php';
            $mailer = platformMailerOpts();
            if (!$mailer['configured']) return;
            $opts = $mailer['opts'];
            if (($r['email'] ?? '') !== '' && $r['email'] !== null) $opts['reply_to'] = (string)$r['email'];
            foreach ($to as $email) {
                if (!sendEmail($email, $subject, $html, $opts)) {
                    error_log('websiteEnquiryNotify mail to ' . $email . ': ' . ($GLOBALS['__bms_mailer_last_error'] ?? 'failed'));
                }
            }
        } catch (Throwable $e) {
            error_log('websiteEnquiryNotify mail: ' . $e->getMessage());
        }
    }
}

if (!function_exists('websiteEnquiryOpenCount')) {
    /** Messages nobody has marked answered yet (the menu badge). 0 on any error — never breaks a page. */
    function websiteEnquiryOpenCount(): int
    {
        try {
            return (int)getControlPdo()->query('SELECT COUNT(*) FROM website_enquiries WHERE handled_at IS NULL')->fetchColumn();
        } catch (Throwable $e) {
            return 0;
        }
    }
}

if (!function_exists('websiteEnquiryList')) {
    /**
     * @param string $filter open | answered | all
     * @return array|null rows (open first, newest first), or null when the table is not set up yet
     */
    function websiteEnquiryList(string $filter = 'open', int $limit = 200): ?array
    {
        $where = ['open' => 'WHERE handled_at IS NULL', 'answered' => 'WHERE handled_at IS NOT NULL', 'all' => ''][$filter] ?? 'WHERE handled_at IS NULL';
        $limit = max(1, min(500, $limit));
        try {
            return getControlPdo()->query("SELECT * FROM website_enquiries $where ORDER BY handled_at IS NULL DESC, id DESC LIMIT $limit")
                ->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            error_log('websiteEnquiryList: ' . $e->getMessage());
            return null;
        }
    }
}

if (!function_exists('websiteEnquirySetAnswered')) {
    /** Marks a message answered (or open again, if marked by mistake). @return array{ok:bool, message:string} */
    function websiteEnquirySetAnswered(int $id, bool $answered, string $by): array
    {
        if ($id <= 0) return ['ok' => false, 'message' => 'Invalid message.'];
        try {
            $u = $answered
                ? getControlPdo()->prepare('UPDATE website_enquiries SET handled_at = NOW(), handled_by = ? WHERE id = ? AND handled_at IS NULL')
                : getControlPdo()->prepare('UPDATE website_enquiries SET handled_at = NULL, handled_by = NULL WHERE id = ? AND handled_at IS NOT NULL');
            $u->execute($answered ? [mb_substr($by, 0, 191), $id] : [$id]);
            if ($u->rowCount() === 1) return ['ok' => true, 'message' => $answered ? 'Marked as answered.' : 'Moved back to open.'];
            return ['ok' => false, 'message' => $answered ? 'This message is already answered, or no longer exists.' : 'This message is already open, or no longer exists.'];
        } catch (Throwable $e) {
            error_log('websiteEnquirySetAnswered: ' . $e->getMessage());
            return ['ok' => false, 'message' => 'Website messages are not set up on this server yet.'];
        }
    }
}
