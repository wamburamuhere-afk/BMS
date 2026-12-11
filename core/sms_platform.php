<?php
/**
 * core/sms_platform.php — BJP's one NextSMS account, shared by every BMS company (sms_plan.md phase 1).
 * ------------------------------------------------------------------------------------------------
 * The token lives in a SERVER FILE, never in git, a database, a backup, a log or a page (A9):
 *
 *     /etc/bms/sms.php            (another path: BMS_SMS_CONFIG=/path/to/sms.php)
 *     <?php return [
 *         'token'       => '...',          // NextSMS: Customer Profile > Customization > API Keys
 *         'mode'        => 'test',         // only the exact word 'live' sends for real
 *         'alert_email' => 'ops@example',  // extra address for token / balance alerts (every superadmin gets them too)
 *         'low_balance' => 20000,          // TZS: alert below this
 *         'ref_prefix'  => 'PROD',         // optional: tells servers apart in references (default: from the control DB name)
 *     ];
 *
 * Owner root, group the web user, mode 0640. Demo keeps 'test' for good. includes/sms.example.php shows the shape.
 *
 * TEST MODE is the default: NextSMS's test addresses (/api/sms/v2/test/...) answer the same and send, store and
 * charge nothing.
 *
 * A WRONG TOKEN STOPS SENDING. NextSMS blocks a server's address after repeated failed sign-ins, so the first 401 is
 * recorded (control database, with a fingerprint of the token — never the token), every later platform call is
 * refused without contacting NextSMS, and the operators are alerted. A new token in the file lifts the stop by itself.
 *
 * The account is shared with LMS and Vikundi; Vikundi empties the NextSMS report inbox, so BMS never reads it: it
 * asks per message (core/sms_delivery.php). References are BMS.<PREFIX>.<company>.<message> — LMS and Vikundi ignore them.
 */

declare(strict_types=1);

require_once __DIR__ . '/control_db.php';

const BMS_NEXTSMS_BASE = 'https://messaging-service.co.tz';
/** NextSMS: up to 100 numbers per single-text request, 500 messages per multi request. */
const BMS_NEXTSMS_SINGLE_CHUNK = 100;
const BMS_NEXTSMS_MULTI_CHUNK  = 500;
/** The approved sender used until a company has its own (A7). */
const BMS_SMS_DEFAULT_SENDER = 'BJP TECH';

// ─────────────────────────────────────────────────────────────── the account ──

if (!function_exists('smsPlatformConfigFile')) {
    function smsPlatformConfigFile(): string
    {
        $f = trim((string)getenv('BMS_SMS_CONFIG'));
        return $f !== '' ? $f : '/etc/bms/sms.php';
    }
}

if (!function_exists('smsPlatformAccount')) {
    /**
     * The server file's settings. Missing or unreadable file = not configured (token ''). Never throws.
     *
     * @return array{token:string, mode:string, alert_email:string, low_balance:float, ref_prefix:string, file:string, readable:bool}
     */
    function smsPlatformAccount(bool $reload = false): array
    {
        static $acc = null, $forFile = null;
        $file = smsPlatformConfigFile();
        if ($acc !== null && !$reload && $forFile === $file) return $acc;
        $raw = [];
        $readable = is_file($file) && is_readable($file);
        if ($readable) {
            try {
                $raw = (static function (string $__f) { return require $__f; })($file);
            } catch (Throwable $e) {
                error_log('smsPlatformAccount: the SMS config file could not be read');
                $raw = [];
            }
        }
        $raw = is_array($raw) ? $raw : [];
        $forFile = $file;
        return $acc = [
            'token'       => trim((string)($raw['token'] ?? '')),
            'mode'        => strtolower(trim((string)($raw['mode'] ?? ''))) === 'live' ? 'live' : 'test',
            'alert_email' => trim((string)($raw['alert_email'] ?? '')),
            'low_balance' => (float)($raw['low_balance'] ?? 20000),
            'ref_prefix'  => strtoupper((string)preg_replace('/[^A-Za-z0-9]/', '', (string)($raw['ref_prefix'] ?? ''))),
            'file'        => $file,
            'readable'    => $readable,
        ];
    }
}

if (!function_exists('smsPlatformConfigured')) {
    function smsPlatformConfigured(): bool
    {
        $t = smsPlatformAccount()['token'];
        return $t !== '' && stripos($t, 'PASTE') === false;
    }
}

if (!function_exists('smsPlatformMode')) {
    /** 'live' or 'test'. */
    function smsPlatformMode(): string
    {
        return smsPlatformAccount()['mode'];
    }
}

if (!function_exists('smsPlatformTokenFingerprint')) {
    /** A short one-way fingerprint: tells two tokens apart without revealing either. */
    function smsPlatformTokenFingerprint(?string $token = null): string
    {
        $token = $token ?? smsPlatformAccount()['token'];
        return $token === '' ? '' : substr(hash('sha256', 'bms-sms|' . $token), 0, 16);
    }
}

if (!function_exists('smsPlatformSettingGet')) {
    /** One platform_settings value (control database), or null. Never throws. */
    function smsPlatformSettingGet(string $key): ?string
    {
        try {
            $st = getControlPdo()->prepare('SELECT setting_value FROM platform_settings WHERE setting_key = ?');
            $st->execute([$key]);
            $v = $st->fetchColumn();
            return $v === false ? null : (string)$v;
        } catch (Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('smsPlatformSettingPut')) {
    function smsPlatformSettingPut(string $key, string $value): void
    {
        getControlPdo()->prepare('INSERT INTO platform_settings (setting_key, setting_value) VALUES (?, ?)
                                  ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([$key, $value]);
    }
}

if (!function_exists('smsPlatformTokenBlocked')) {
    /** Why sending is stopped because NextSMS refused THIS token, or null. Lifts when the token in the file changes. */
    function smsPlatformTokenBlocked(): ?string
    {
        $v = json_decode((string)smsPlatformSettingGet('sms_token_rejected'), true);
        if (!is_array($v) || ($v['fp'] ?? '') === '' || ($v['fp'] ?? '') !== smsPlatformTokenFingerprint()) return null;
        return 'NextSMS refused the platform token on ' . ($v['at'] ?? '?')
             . '. Sending is stopped until a new token is put in ' . smsPlatformConfigFile() . '.';
    }
}

if (!function_exists('smsPlatformMarkTokenRejected')) {
    /** Record the 401 (fingerprint only) and alert the operators, once per token. */
    function smsPlatformMarkTokenRejected(): void
    {
        $fp = smsPlatformTokenFingerprint();
        try {
            if ($fp === '' || smsPlatformTokenBlocked() !== null) return;
            $at = (string)getControlPdo()->query('SELECT NOW()')->fetchColumn();
            smsPlatformSettingPut('sms_token_rejected', (string)json_encode(['fp' => $fp, 'at' => $at]));
            smsPlatformAlert('NextSMS refused the platform SMS token',
                'Every platform SMS is stopped (NextSMS blocks a server after repeated failed sign-ins). '
              . 'Put a valid token in ' . smsPlatformConfigFile() . ' on this server; sending resumes by itself.');
        } catch (Throwable $e) {
            error_log('smsPlatformMarkTokenRejected: ' . $e->getMessage());
        }
    }
}

if (!function_exists('smsPlatformAlert')) {
    /**
     * Operator alert: the superadmin bell (one per title per day) and, when the platform mail account works, e-mail
     * to every superadmin and the file's alert_email. Tests capture the e-mail (BMS_SMS_ALERT_CAPTURE_FILE) — never
     * sent from a test (tests never send mail). Fail-silent.
     */
    function smsPlatformAlert(string $title, string $body, ?int $tenantId = null): void
    {
        $title = mb_substr($title, 0, 200);
        try {
            $ctl = getControlPdo();
            $dup = $ctl->prepare("SELECT 1 FROM superadmin_notifications WHERE type = 'sms_alert' AND title = ? AND DATE(created_at) = CURDATE() LIMIT 1");
            $dup->execute([$title]);
            if ($dup->fetchColumn()) return;   // the same alert today: bell and e-mail once
            $name = null; $sub = null;
            if ($tenantId) {
                $t = $ctl->prepare('SELECT company_name, subdomain FROM tenants WHERE id = ?');
                $t->execute([$tenantId]);
                if ($r = $t->fetch(PDO::FETCH_ASSOC)) { $name = $r['company_name']; $sub = $r['subdomain']; }
            }
            $ctl->prepare("INSERT INTO superadmin_notifications (type, title, body, tenant_id, tenant_name, subdomain)
                           VALUES ('sms_alert', ?, ?, ?, ?, ?)")
                ->execute([$title, mb_substr($body, 0, 500), $tenantId, $name, $sub]);
        } catch (Throwable $e) {
            error_log('smsPlatformAlert (bell): ' . $e->getMessage());
        }
        smsPlatformAlertMail($title, $body);
    }
}

if (!function_exists('smsPlatformAlertMail')) {
    /**
     * The e-mail half of an operator alert: every superadmin and the server file's alert_email, through the platform
     * mail account. Used by smsPlatformAlert and by company requests (more SMS, sender name), which ring the bell
     * themselves. Tests capture it (BMS_SMS_ALERT_CAPTURE_FILE), never send. Fail-silent.
     */
    function smsPlatformAlertMail(string $title, string $body): void
    {
        $title = mb_substr($title, 0, 200);
        try {
            $html = '<p>' . htmlspecialchars($body, ENT_QUOTES, 'UTF-8') . '</p>'
                  . '<p>Open <strong>Platform Administration → SMS</strong> for details.</p>';
            $capture = trim((string)getenv('BMS_SMS_ALERT_CAPTURE_FILE'));
            if ($capture !== '') {
                file_put_contents($capture, json_encode(['subject' => 'BMS: ' . $title, 'html' => $html]) . "\n", FILE_APPEND);
                return;
            }
            require_once __DIR__ . '/platform_settings.php';
            require_once __DIR__ . '/mailer.php';
            $mailer = platformMailerOpts();
            if (!$mailer['configured']) return;
            $to = [];
            $extra = smsPlatformAccount()['alert_email'];
            if ($extra !== '' && filter_var($extra, FILTER_VALIDATE_EMAIL)) $to[] = $extra;
            foreach (getControlPdo()->query('SELECT email FROM superadmins')->fetchAll(PDO::FETCH_COLUMN) as $e) {
                if (filter_var((string)$e, FILTER_VALIDATE_EMAIL)) $to[] = (string)$e;
            }
            foreach (array_unique($to) as $addr) sendEmail($addr, 'BMS: ' . $title, $html, $mailer['opts']);
        } catch (Throwable $e) {
            error_log('smsPlatformAlertMail: ' . $e->getMessage());
        }
    }
}

if (!function_exists('smsPlatformRefPrefix')) {
    /** Tells servers (demo, production) apart in references: the file's ref_prefix, else the control DB name. */
    function smsPlatformRefPrefix(): string
    {
        $p = smsPlatformAccount()['ref_prefix'];
        if ($p === '') {
            try { $p = strtoupper((string)preg_replace('/[^A-Za-z0-9]/', '', controlDbName())); } catch (Throwable $e) { $p = ''; }
        }
        return substr($p !== '' ? $p : 'BMS', 0, 20);
    }
}

if (!function_exists('smsPlatformReference')) {
    /** BMS.<PREFIX>.<company>.<message>: capitals and dots (LMS and Vikundi ignore it), at most 50 characters. */
    function smsPlatformReference(int $tenantId, int $messageId): string
    {
        return substr('BMS.' . smsPlatformRefPrefix() . '.' . max(0, $tenantId) . '.' . max(0, $messageId), 0, 50);
    }
}

if (!function_exists('smsPlatformParseReference')) {
    /** ['prefix', 'tenant_id', 'message_id'] from one of our references, or null for anyone else's. */
    function smsPlatformParseReference(?string $ref): ?array
    {
        return preg_match('/^BMS\.([A-Z0-9]{1,20})\.(\d{1,10})\.(\d{1,12})$/', (string)$ref, $m)
            ? ['prefix' => $m[1], 'tenant_id' => (int)$m[2], 'message_id' => (int)$m[3]] : null;
    }
}

// ───────────────────────────────────────────────────────────── NextSMS API v2 ──

if (!function_exists('nextsmsBaseUrl')) {
    /**
     * https://messaging-service.co.tz, or a stand-in server for tests (BMS_NEXTSMS_BASE). The stand-in is accepted
     * only on this machine (127.0.0.1 / localhost), so a stray variable can never send the token anywhere else.
     */
    function nextsmsBaseUrl(): string
    {
        $o = rtrim(trim((string)getenv('BMS_NEXTSMS_BASE')), '/');
        if ($o !== '' && preg_match('#^http://(127\.0\.0\.1|localhost)(:\d+)?$#', $o)) return $o;
        return BMS_NEXTSMS_BASE;
    }
}

if (!function_exists('nextsmsRequest')) {
    /**
     * One NextSMS v2 call with a Bearer token. Never throws.
     *
     * @return array{0:int, 1:?array, 2:?string} HTTP code (0 = no answer), decoded JSON (big ids kept as strings), error
     */
    function nextsmsRequest(string $token, string $method, string $path, ?array $body = null, int $timeout = 30): array
    {
        if (!function_exists('curl_init')) return [0, null, 'PHP cURL extension is not installed'];
        $ch = curl_init(nextsmsBaseUrl() . $path);
        $headers = ['Accept: application/json', 'Authorization: Bearer ' . $token];
        $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 10,
                 CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_CUSTOMREQUEST => $method];
        $ca = __DIR__ . '/../includes/cacert.pem';
        if (is_file($ca)) $opts[CURLOPT_CAINFO] = $ca;
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $opts[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $opts);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        if ($resp === false) return [0, null, 'NextSMS did not answer: ' . ($err ?: 'no response')];
        $json = json_decode((string)$resp, true, 512, JSON_BIGINT_AS_STRING);
        if ($code < 200 || $code >= 300) {
            $msg = is_array($json) ? (string)($json['message'] ?? $json['error'] ?? '') : '';
            return [$code, is_array($json) ? $json : null, 'NextSMS HTTP ' . $code . ($msg !== '' ? ': ' . $msg : '')];
        }
        return [$code, is_array($json) ? $json : null, is_array($json) ? null : 'NextSMS sent an unreadable answer'];
    }
}

if (!function_exists('nextsmsPlainReason')) {
    /** A NextSMS refusal in plain words ("number on Do Not Disturb"). */
    function nextsmsPlainReason(string $group, string $name, string $description = ''): string
    {
        $all = strtoupper($group . ' ' . $name . ' ' . $description);
        $map = [
            'NOT_ENOUGH_CREDIT' => 'the SMS account has no credit left',
            'CREDIT'            => 'the SMS account has no credit left',
            'DND'               => 'number on Do Not Disturb',
            'DO NOT DISTURB'    => 'number on Do Not Disturb',
            'SENDER'            => 'sender name not approved for this message',
            'DESTINATION'       => 'invalid or unsupported phone number',
            'PREFIX'            => 'invalid or unsupported phone number',
            'INVALID'           => 'invalid or unsupported phone number',
            'BLACKLIST'         => 'number blocked from receiving SMS',
            'BLOCKED'           => 'number blocked from receiving SMS',
            'DUPLICATE'         => 'same message sent to this number too recently',
            'EXPIRED'           => 'not delivered in time (phone off or out of coverage)',
            'NETWORK'           => 'the mobile network refused it',
        ];
        foreach ($map as $needle => $words) if (strpos($all, $needle) !== false) return $words;
        $d = trim($description !== '' ? $description : $name);
        return $d !== '' ? $d : 'refused by NextSMS';
    }
}

if (!function_exists('nextsmsResults')) {
    /**
     * Per-number results: '255…' => [ok, message_id, status, group, price, parts, reason]. Accepted unless the status
     * group is REJECTED, UNDELIVERABLE or FAILED_*. `parts` is NextSMS's own smsCount — what is charged (A11).
     */
    function nextsmsResults(?array $json): array
    {
        $out = [];
        foreach ((array)($json['messages'] ?? []) as $m) {
            if (!is_array($m)) continue;
            $to    = (string)preg_replace('/\D/', '', (string)($m['to'] ?? ''));
            $group = strtoupper((string)($m['status']['groupName'] ?? ''));
            $name  = (string)($m['status']['name'] ?? '');
            $desc  = (string)($m['status']['description'] ?? '');
            $bad = $group === '' || $group === 'REJECTED' || $group === 'UNDELIVERABLE'
                || str_starts_with($group, 'FAILED') || str_starts_with(strtoupper($name), 'FAILED')
                || str_starts_with(strtoupper($name), 'REJECTED');
            $out[$to] = [
                'ok'         => !$bad,
                'message_id' => isset($m['messageId']) ? (string)$m['messageId'] : null,
                'status'     => $name !== '' ? $name : $group,
                'group'      => $group,
                'price'      => isset($m['price']) && is_numeric($m['price']) ? (float)$m['price'] : null,
                'parts'      => isset($m['smsCount']) && is_numeric($m['smsCount']) ? (int)$m['smsCount'] : null,
                'reason'     => $bad ? nextsmsPlainReason($group, $name, $desc) : null,
            ];
        }
        return $out;
    }
}

if (!function_exists('nextsmsSendSingle')) {
    /**
     * One text to many numbers, in chunks of 100. $test uses the test address (nothing sent or charged).
     * Stops at the first chunk that fails as a whole: later numbers are reported as unsent, never assumed sent.
     *
     * @return array{results:array, error:?string, http:int, unsent:array}
     */
    function nextsmsSendSingle(string $token, string $from, array $to, string $text, string $reference = '', bool $test = true): array
    {
        $to = array_values(array_unique(array_filter(array_map(fn($n) => (string)preg_replace('/\D/', '', (string)$n), $to))));
        $res = ['results' => [], 'error' => null, 'http' => 200, 'unsent' => []];
        foreach (array_chunk($to, BMS_NEXTSMS_SINGLE_CHUNK) as $chunk) {
            if ($res['error'] !== null) { $res['unsent'] = array_merge($res['unsent'], $chunk); continue; }
            $body = ['from' => $from, 'to' => array_map('strval', $chunk), 'text' => $text];
            if ($reference !== '') $body['reference'] = $reference;
            [$code, $json, $err] = nextsmsRequest($token, 'POST', '/api/sms/v2/' . ($test ? 'test/' : '') . 'text/single', $body);
            if ($err !== null) {
                $res['error'] = $err; $res['http'] = $code; $res['unsent'] = array_merge($res['unsent'], $chunk);
                continue;
            }
            $res['results'] += nextsmsResults($json);
        }
        return $res;
    }
}

if (!function_exists('nextsmsSendMulti')) {
    /**
     * A different text per number: [['to' => '255…', 'text' => '…'], …], up to 500 per request.
     *
     * @return array{results:array, error:?string, http:int, unsent:array}
     */
    function nextsmsSendMulti(string $token, string $from, array $messages, string $reference = '', bool $test = true): array
    {
        $res = ['results' => [], 'error' => null, 'http' => 200, 'unsent' => []];
        foreach (array_chunk(array_values($messages), BMS_NEXTSMS_MULTI_CHUNK) as $chunk) {
            $nums = array_map(fn($m) => (string)preg_replace('/\D/', '', (string)$m['to']), $chunk);
            if ($res['error'] !== null) { $res['unsent'] = array_merge($res['unsent'], $nums); continue; }
            $body = ['messages' => array_map(fn($m) => ['from' => $from, 'to' => (string)preg_replace('/\D/', '', (string)$m['to']),
                                                        'text' => (string)$m['text']], $chunk)];
            if ($reference !== '') $body['reference'] = $reference;
            [$code, $json, $err] = nextsmsRequest($token, 'POST', '/api/sms/v2/' . ($test ? 'test/' : '') . 'text/multi', $body);
            if ($err !== null) {
                $res['error'] = $err; $res['http'] = $code; $res['unsent'] = array_merge($res['unsent'], $nums);
                continue;
            }
            $res['results'] += nextsmsResults($json);
        }
        return $res;
    }
}

// ───────────────────────────────────────────────── the platform account's calls ──

if (!function_exists('smsPlatformRefusal')) {
    /** Why the platform account cannot be used right now (no token, token refused), or null. */
    function smsPlatformRefusal(): ?string
    {
        if (!smsPlatformConfigured()) {
            return 'Platform SMS is not set up on this server yet (no token in ' . smsPlatformConfigFile() . ').';
        }
        return smsPlatformTokenBlocked();
    }
}

if (!function_exists('smsPlatformAfterCall')) {
    /** A 401 means the token is wrong: stop everything. */
    function smsPlatformAfterCall(int $http): void
    {
        if ($http === 401) smsPlatformMarkTokenRejected();
    }
}

if (!function_exists('smsPlatformSend')) {
    /**
     * One text to many numbers through the platform account, in its configured mode.
     *
     * @return array{results:array, error:?string, http:int, unsent:array, mode:string}
     */
    function smsPlatformSend(string $from, array $to, string $text, string $reference = ''): array
    {
        $mode = smsPlatformMode();
        if ($why = smsPlatformRefusal()) {
            return ['results' => [], 'error' => $why, 'http' => 0, 'unsent' => array_values($to), 'mode' => $mode, 'refused' => true];
        }
        $r = nextsmsSendSingle(smsPlatformAccount()['token'], $from, $to, $text, $reference, $mode !== 'live');
        smsPlatformAfterCall($r['http']);
        return $r + ['mode' => $mode, 'refused' => false];
    }
}

if (!function_exists('smsPlatformSendMulti')) {
    /** @return array{results:array, error:?string, http:int, unsent:array, mode:string} */
    function smsPlatformSendMulti(string $from, array $messages, string $reference = ''): array
    {
        $mode = smsPlatformMode();
        if ($why = smsPlatformRefusal()) {
            return ['results' => [], 'error' => $why, 'http' => 0,
                    'unsent' => array_map(fn($m) => (string)$m['to'], $messages), 'mode' => $mode, 'refused' => true];
        }
        $r = nextsmsSendMulti(smsPlatformAccount()['token'], $from, $messages, $reference, $mode !== 'live');
        smsPlatformAfterCall($r['http']);
        return $r + ['mode' => $mode, 'refused' => false];
    }
}

if (!function_exists('smsPlatformBalance')) {
    /**
     * The NextSMS account's balance, live (works in test mode too: it is a read).
     *
     * @return array{amount:?float, display:string, error:?string}
     */
    function smsPlatformBalance(): array
    {
        if ($why = smsPlatformRefusal()) return ['amount' => null, 'display' => '', 'error' => $why];
        [$code, $json, $err] = nextsmsRequest(smsPlatformAccount()['token'], 'GET', '/api/v2/balance', null, 20);
        smsPlatformAfterCall($code);
        if ($err !== null) return ['amount' => null, 'display' => '', 'error' => $err];
        $amount = isset($json['sms_balance']) && is_numeric($json['sms_balance']) ? (float)$json['sms_balance'] : null;
        return ['amount' => $amount, 'display' => (string)($json['display'] ?? ''),
                'error' => $amount === null ? 'NextSMS did not say the balance' : null];
    }
}

if (!function_exists('smsPlatformLogsByReference')) {
    /**
     * NextSMS's log for one of OUR references (GET /api/v2/logs?reference=…), used to settle a send whose answer was
     * lost. Repeatable and takes nothing from anyone else (unlike the report inbox).
     *
     * @return array{found:bool, results:array, error:?string}
     */
    function smsPlatformLogsByReference(string $reference): array
    {
        if ($why = smsPlatformRefusal()) return ['found' => false, 'results' => [], 'error' => $why];
        if (smsPlatformMode() !== 'live') return ['found' => false, 'results' => [], 'error' => null]; // test sends are never logged
        [$code, $json, $err] = nextsmsRequest(smsPlatformAccount()['token'], 'GET', '/api/v2/logs?reference=' . rawurlencode($reference), null, 20);
        smsPlatformAfterCall($code);
        if ($err !== null) return ['found' => false, 'results' => [], 'error' => $err];
        $rows = (array)($json['results'] ?? $json['messages'] ?? []);
        $res = nextsmsResults(['messages' => $rows]);
        return ['found' => count($res) > 0, 'results' => $res, 'error' => null];
    }
}

if (!function_exists('smsPlatformReportByMessageId')) {
    /**
     * Delivery report for one message id (GET /api/v2/reports?messageId=…): asking by id is repeatable and does not
     * empty the shared inbox. Returns [state 'delivered'|'undelivered'|'pending'|null, reason].
     */
    function smsPlatformReportByMessageId(string $messageId): array
    {
        if ($why = smsPlatformRefusal()) return [null, $why];
        [$code, $json, $err] = nextsmsRequest(smsPlatformAccount()['token'], 'GET', '/api/v2/reports?messageId=' . rawurlencode($messageId), null, 20);
        smsPlatformAfterCall($code);
        if ($err !== null) return [null, $err];
        $row = null;
        foreach ((array)($json['results'] ?? []) as $r) {
            if (is_array($r) && (string)($r['messageId'] ?? '') === $messageId) { $row = $r; break; }
        }
        if ($row === null) return ['pending', null];
        $group = strtoupper((string)($row['status']['groupName'] ?? ''));
        $name  = (string)($row['status']['name'] ?? '');
        if ($group === 'DELIVERED') return ['delivered', null];
        if (in_array($group, ['UNDELIVERABLE', 'EXPIRED', 'REJECTED'], true) || str_starts_with($group, 'FAILED')) {
            return ['undelivered', nextsmsPlainReason($group, $name, (string)($row['status']['description'] ?? ''))];
        }
        return ['pending', null];
    }
}
