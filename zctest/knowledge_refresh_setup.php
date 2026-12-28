<?php
/**
 * zctest custom test (remote_php): setup for the knowledge.refresh triggers.
 *
 * Runs on the disposable testbed fixture only, never in a merchant store
 * (zctest/ is not part of the release zip). Writes a capture endpoint into
 * the fixture root that records every gateway POST and answers with a
 * configurable status, then points the chatbot's Seekmodo gateway URL,
 * tenant, and secret at it. zctest/knowledge_refresh_admin_flow.py drives
 * the admin saves against it.
 */
$context = json_decode((string) file_get_contents($argv[1]), true);
if (!is_array($context) || empty($context['fixture_root'])) {
    fwrite(STDERR, "missing context\n");
    exit(1);
}
$root = rtrim((string) $context['fixture_root'], '/');
$token = hash('sha256', 'kr|' . $context['run_id'] . '|' . $context['admin_password']);

$stateDir = $root . '/cache/zctest-kr';
if (!is_dir($stateDir) && !mkdir($stateDir, 0700, true)) {
    fwrite(STDERR, "cannot create state dir\n");
    exit(1);
}
file_put_contents($stateDir . '/mode', 'ok');
file_put_contents($stateDir . '/captures.jsonl', '');

$capture = <<<'PHP'
<?php
$state = __DIR__ . '/cache/zctest-kr';
$token = '__TOKEN__';
if (isset($_GET['token'])) {
    if (!hash_equals($token, (string) $_GET['token'])) {
        http_response_code(403);
        exit;
    }
    header('Content-Type: application/json');
    if (isset($_GET['mode'])) {
        file_put_contents($state . '/mode', preg_replace('/[^a-z0-9]/', '', (string) $_GET['mode']));
    }
    if (isset($_GET['clear'])) {
        file_put_contents($state . '/captures.jsonl', '');
    }
    $rows = [];
    foreach (file($state . '/captures.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $rows[] = json_decode($line, true);
    }
    echo json_encode(['mode' => trim((string) file_get_contents($state . '/mode')), 'captures' => $rows]);
    exit;
}
$mode = trim((string) @file_get_contents($state . '/mode'));
$body = (string) file_get_contents('php://input');
$status = 200;
if ($mode === 'error') {
    $status = 500;
} elseif ($mode === 'disabled') {
    $status = 409;
} elseif ($mode === 'slow') {
    sleep(12);
}
file_put_contents($state . '/captures.jsonl', json_encode([
    'at' => microtime(true),
    'method' => $_SERVER['REQUEST_METHOD'] ?? '',
    'path' => (string) ($_GET['p'] ?? ''),
    'tenant' => $_SERVER['HTTP_X_SEEKMODO_TENANT'] ?? '',
    'signature' => $_SERVER['HTTP_X_SEEKMODO_SIGNATURE'] ?? '',
    'timestamp' => $_SERVER['HTTP_X_SEEKMODO_TIMESTAMP'] ?? '',
    'body' => $body,
    'mode' => $mode,
    'answered' => $status,
]) . "\n", FILE_APPEND | LOCK_EX);
http_response_code($status);
header('Content-Type: application/json');
echo $status === 409 ? '{"error":"knowledge_crawl_disabled"}' : ($status === 500 ? '{"error":"boom"}' : '{"refreshed":1,"status":"ok"}');
PHP;
file_put_contents($root . '/zctest_kr_capture.php', str_replace('__TOKEN__', $token, $capture));

// Gateway URL: the capture endpoint, with the cell's basic auth in the URL
// so the admin's outbound curl gets through the fixture protection. The
// chatbot appends "/v1/knowledge.refresh", which lands in ?p=.
$parts = parse_url(rtrim((string) $context['base_url'], '/') . '/zctest_kr_capture.php');
$userinfo = '';
if ((string) $context['basic_user'] !== '') {
    $userinfo = rawurlencode((string) $context['basic_user']) . ':' . rawurlencode((string) $context['basic_password']) . '@';
}
$gateway = $parts['scheme'] . '://' . $userinfo . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . $parts['path'] . '?p=';

define('IS_ADMIN_FLAG', false);
require $root . '/includes/configure.php';
$db = new mysqli(DB_SERVER, DB_SERVER_USERNAME, DB_SERVER_PASSWORD, DB_DATABASE);
$table = DB_PREFIX . 'configuration';
$values = [
    'SEEKMODO_AI_CHATBOT_SEEKMODO_URL' => $gateway,
    'SEEKMODO_AI_CHATBOT_SEEKMODO_TENANT_ID' => 'zctest-kr',
    'SEEKMODO_AI_CHATBOT_SEEKMODO_SHARED_SECRET' => 'zctest-kr-secret',
];
$failed = 0;
foreach ($values as $key => $value) {
    $stmt = $db->prepare("UPDATE {$table} SET configuration_value = ? WHERE configuration_key = ?");
    $stmt->bind_param('ss', $value, $key);
    $stmt->execute();
    $check = $db->query("SELECT COUNT(*) AS n FROM {$table} WHERE configuration_key = '" . $db->real_escape_string($key) . "'")->fetch_assoc();
    $ok = (int) $check['n'] === 1;
    echo ($ok ? 'PASS' : 'FAIL') . ": configuration key {$key} present and set\n";
    $failed += $ok ? 0 : 1;
}
// With the default GPL key, Zen Cart 2.2 asks GitHub for the latest editor version
// on every editor page. A stalled answer would count as a slow admin save.
$db->query("UPDATE {$table} SET configuration_value = 'zctest' WHERE configuration_key = 'TINYMCE_EDITOR_API_KEY'");
echo "capture endpoint written: zctest_kr_capture.php\n";
exit($failed === 0 ? 0 : 1);
