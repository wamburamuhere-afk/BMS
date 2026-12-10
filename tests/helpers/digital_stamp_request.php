<?php
/**
 * tests/helpers/digital_stamp_request.php — run ONE Digital Stamp page or API
 * file as a given user, in its own PHP process, and print its output.
 * Used by tests/test_digital_stamp_cli.php only. CLI-only.
 *
 *   php digital_stamp_request.php <file> <user_id> <GET|POST> <params-json> [features-json] [files-json]
 *
 * The user's admin flag and rights come from their real role in the database,
 * exactly as after a login (header.php reloads them on every page anyway).
 * features-json: {"esignature":false} to switch the module off ('' = all on)
 * files-json:    {"field":{"path":"C:/x.pdf","name":"x.pdf","type":"application/pdf"}}
 *
 * params "__badcsrf": send a wrong CSRF token.
 *
 * Env DST_TEST_SESSION=<file>: the 'dst_tmp' part of the session is loaded
 * from / saved to that file, so an upload processed in one call can be saved
 * in the next (as one browser session would).
 *
 * The session is forged (no login). The HTTP status and any redirect are
 * written to STDERR as "HTTP_CODE=<n>" and "LOCATION=<url>".
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

[, $file, $uid, $method, $params] = $argv + array_fill(0, 5, '');
$features = $argv[5] ?? '';
$files    = $argv[6] ?? '';
$root = dirname(__DIR__, 2);

$_SERVER['REQUEST_METHOD'] = $method ?: 'GET';
$_SERVER['HTTP_HOST']   = $_SERVER['HTTP_HOST'] ?? 'localhost';
$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/index.php';
$_SERVER['REQUEST_URI'] = '/' . ltrim(strtr($file, ['\\' => '/']), '/');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'digital-stamp-test';

register_shutdown_function(static function () {
    $loc = '';
    foreach (headers_list() as $h) if (stripos($h, 'Location:') === 0) $loc = trim(substr($h, 9));
    fwrite(STDERR, "\nHTTP_CODE=" . (http_response_code() ?: 200) . "\nLOCATION=" . $loc . "\n");
});

require $root . '/roots.php';

$u = $pdo->prepare("SELECT u.user_id, u.username, u.first_name, u.last_name, u.role_id, COALESCE(r.is_admin, 0) AS is_admin
                       FROM users u LEFT JOIN roles r ON r.role_id = u.role_id WHERE u.user_id = ?");
$u->execute([(int)$uid]);
$user = $u->fetch(PDO::FETCH_ASSOC);
if (!$user) { fwrite(STDERR, 'unknown test user ' . $uid . PHP_EOL); exit(2); }

$_SESSION = [
    'user_id'     => (int)$uid,
    'username'    => $user['username'],
    'first_name'  => $user['first_name'],
    'last_name'   => $user['last_name'],
    'role_id'     => (int)$user['role_id'],
    'user_role'   => (int)$user['is_admin'] ? 'Admin' : 'Staff',
    'is_admin'    => (bool)(int)$user['is_admin'],
    'permissions' => [],
    'csrf_token'  => 'test-csrf',
    'user_lang'   => 'en',
];
if (function_exists('loadUserPermissions')) loadUserPermissions((int)$user['role_id']);
$__sessFile = getenv('DST_TEST_SESSION') ?: '';
if ($__sessFile !== '' && is_file($__sessFile)) $_SESSION['dst_tmp'] = json_decode(file_get_contents($__sessFile), true) ?: [];
if ($__sessFile !== '') register_shutdown_function(static function () use ($__sessFile) {
    file_put_contents($__sessFile, json_encode($_SESSION['dst_tmp'] ?? []));
});
if ($features !== '') $GLOBALS['__bms_features'] = json_decode($features, true);

$p = json_decode($params, true) ?: [];
if (isset($p['__lang'])) { $_SESSION['user_lang'] = $p['__lang']; unset($p['__lang']); }
if ($_SERVER['REQUEST_METHOD'] === 'POST') { $_POST = $p; $_POST['csrf_token'] = $_POST['csrf_token'] ?? 'test-csrf'; }
else { $_GET = $p; }
$_REQUEST = array_merge($_GET, $_POST);
$_SERVER['HTTP_X_CSRF_TOKEN'] = isset($p['__badcsrf']) ? 'wrong-token' : 'test-csrf';
unset($_POST['__badcsrf'], $_GET['__badcsrf'], $_REQUEST['__badcsrf']);

// Simulated uploads: copied to a temp file so the endpoint may move it.
foreach ((json_decode($files, true) ?: []) as $field => $f) {
    $tmp = tempnam(sys_get_temp_dir(), 'dst');
    copy($f['path'], $tmp);
    $_FILES[$field] = ['name' => $f['name'], 'type' => $f['type'] ?? 'application/octet-stream',
                       'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp)];
    $GLOBALS['__dst_test_upload'] = true;   // move_uploaded_file() refuses CLI temp files
}

require $root . '/' . ltrim($file, '/');
