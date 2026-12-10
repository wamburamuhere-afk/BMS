<?php
/**
 * tests/_nextsms_stub.php  -  a stand-in for NextSMS v2, for tests only. Not a test itself.
 *
 *   php -S 127.0.0.1:PORT tests/_nextsms_stub.php      (NEXTSMS_STUB_LOG=<file> records each request as JSON)
 *
 * Token 'bad-token' -> 401. A number ending 0000 is REJECTED (DND); ending 9999 is FAILED. smsCount follows the
 * text length (GSM: 160 / 153). NEXTSMS_STUB_DOWN=1 -> 503 for sends. Nothing leaves this machine.
 *
 * With NEXTSMS_STUB_LOG set, it also keeps state next to the log (phase 6), switched by files the test creates:
 *   <log>.state     every accepted message (messageId => to, reference, smsCount, price)
 *   <log>.balance   the balance it reports (TZS), instead of 66036
 *   <log>.down      sends answer 503 and send nothing
 *   <log>.lost      sends are accepted and stored, then answer 503 (the answer is lost)
 *   GET /api/v2/reports?messageId=   delivery report: a number ending 8888 is UNDELIVERABLE (expired), others
 *                                     DELIVERED; a message not in the state = no results
 *   GET /api/v2/logs?reference=      the stored messages with that reference
 */

if (PHP_SAPI !== 'cli-server') { http_response_code(404); exit; }   // only under `php -S`, never on a real site

$log = getenv('NEXTSMS_STUB_LOG') ?: '';
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
$token = preg_match('/^Bearer\s+(.+)$/', $auth, $m) ? $m[1] : '';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$raw = file_get_contents('php://input');
$body = json_decode((string)$raw, true);

if ($log !== '') {
    file_put_contents($log, json_encode(['method' => $_SERVER['REQUEST_METHOD'], 'path' => $path,
        'query' => $_SERVER['QUERY_STRING'] ?? '', 'token' => $token, 'body' => $body]) . "\n", FILE_APPEND | LOCK_EX);
}
header('Content-Type: application/json');

if ($token === '' || $token === 'bad-token') {
    http_response_code(401);
    echo json_encode(['message' => 'Unauthenticated.']);
    return;
}

$stateFile = $log !== '' ? $log . '.state' : '';
$state = static function () use ($stateFile): array {
    return $stateFile !== '' && is_file($stateFile) ? (json_decode((string)file_get_contents($stateFile), true) ?: []) : [];
};

if ($path === '/api/v2/balance') {
    $bal = $log !== '' && is_file($log . '.balance') ? (float)trim((string)file_get_contents($log . '.balance')) : 66036;
    echo json_encode(['sms_balance' => $bal, 'display' => 'TZS ' . number_format($bal)]);
    return;
}

if ($path === '/api/v2/reports' || $path === '/api/v2/logs') {
    parse_str($_SERVER['QUERY_STRING'] ?? '', $q);
    $out = [];
    foreach ($state() as $id => $m) {
        if ($path === '/api/v2/reports' && (string)($q['messageId'] ?? '') !== (string)$id) continue;
        if ($path === '/api/v2/logs' && (string)($q['reference'] ?? '') !== (string)($m['reference'] ?? '')) continue;
        $undeliv = substr((string)$m['to'], -4) === '8888';
        $row = ['messageId' => (string)$id, 'to' => $m['to'], 'smsCount' => $m['smsCount'], 'sentAt' => date('Y-m-d H:i:s'),
                'doneAt' => date('Y-m-d H:i:s'),
                'status' => $undeliv ? ['groupId' => 4, 'groupName' => 'EXPIRED', 'id' => 15, 'name' => 'EXPIRED_EXPIRED', 'description' => 'Message expired']
                                     : ['groupId' => 3, 'groupName' => 'DELIVERED', 'id' => 5, 'name' => 'DELIVERED_TO_HANDSET', 'description' => 'Message delivered to handset']];
        if ($path === '/api/v2/logs') { $row['reference'] = $m['reference']; $row['price'] = ['pricePerMessage' => 11, 'currency' => 'TZS']; }
        $out[] = $row;
    }
    echo json_encode(['results' => $out]);
    return;
}

$parts = static function (string $t): int {
    $n = mb_strlen($t);
    return $n <= 160 ? 1 : (int)ceil($n / 153);
};
$one = static function (string $to, string $text) use ($parts): array {
    $to = preg_replace('/\D/', '', $to);
    // A fresh id per message (each request is a new process, so a counter would repeat across requests).
    $msg = ['to' => $to, 'messageId' => '2808' . random_int(100000000000000, 999999999999999), 'smsCount' => $parts($text), 'price' => 11 * $parts($text)];
    if (substr($to, -4) === '0000') {
        $msg['status'] = ['groupId' => 5, 'groupName' => 'REJECTED', 'id' => 52, 'name' => 'REJECTED_DND', 'description' => 'Number on DND list'];
    } elseif (substr($to, -4) === '9999') {
        $msg['status'] = ['groupId' => 2, 'groupName' => 'UNDELIVERABLE', 'id' => 9, 'name' => 'UNDELIVERABLE_NOT_DELIVERED', 'description' => 'Message sent not delivered'];
    } else {
        $msg['status'] = ['groupId' => 1, 'groupName' => 'PENDING', 'id' => 7, 'name' => 'PENDING_ENROUTE', 'description' => 'Message sent to next instance'];
    }
    return $msg;
};

if (preg_match('#^/api/sms/v2/(test/)?text/(single|multi)$#', $path, $pm)) {
    if (getenv('NEXTSMS_STUB_DOWN') === '1' || ($log !== '' && is_file($log . '.down'))) { http_response_code(503); echo json_encode(['message' => 'Service Unavailable']); return; }
    $out = [];
    if ($pm[2] === 'single') {
        foreach ((array)($body['to'] ?? []) as $to) $out[] = $one((string)$to, (string)($body['text'] ?? ''));
    } else {
        foreach ((array)($body['messages'] ?? []) as $msg) $out[] = $one((string)($msg['to'] ?? ''), (string)($msg['text'] ?? ''));
    }
    if ($stateFile !== '') {   // remember what was accepted, for reports and logs
        $all = $state();
        foreach ($out as $m) {
            if (($m['status']['groupName'] ?? '') !== 'PENDING') continue;
            $all[$m['messageId']] = ['to' => $m['to'], 'reference' => (string)($body['reference'] ?? ''), 'smsCount' => $m['smsCount'], 'price' => $m['price']];
        }
        file_put_contents($stateFile, json_encode($all), LOCK_EX);
    }
    if ($log !== '' && is_file($log . '.lost')) { http_response_code(503); echo json_encode(['message' => 'Gateway Timeout']); return; }
    echo json_encode(['messages' => $out]);
    return;
}

http_response_code(404);
echo json_encode(['message' => 'Not found']);
