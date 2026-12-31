<?php
/**
 * zctest custom test (remote_php): connector service-endpoint registration
 * with the sibling chatbot installed.
 *
 * The connector-only matrix must not publish an inbox endpoint. This chatbot
 * matrix cell installs both plugins, so a real catalog push must republish the
 * narrow payload the centralized Seekmodo inbox and index-trigger dispatcher
 * consume: exact encapsulated URLs, plugin versions, capabilities, and push
 * completion metadata only — no settings, environment inventory, FSM state,
 * or secrets.
 */
$context = json_decode((string) file_get_contents($argv[1]), true);
if (!is_array($context) || empty($context['fixture_root']) || empty($context['base_url'])) {
    fwrite(STDERR, "missing context\n");
    exit(1);
}
$root = rtrim((string) $context['fixture_root'], '/');
$failures = 0;

function zc_reg_check(bool $ok, string $message): void
{
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL') . ': ' . $message . "\n";
    if (!$ok) {
        $failures++;
    }
}

function zc_reg_read_captures(string $path): array
{
    $rows = [];
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $decoded = json_decode($line, true);
        if (is_array($decoded)) {
            $rows[] = $decoded;
        }
    }
    return $rows;
}

function zc_reg_paths(array $rows, string $path): array
{
    return array_values(array_filter($rows, static function ($row) use ($path): bool {
        return is_array($row) && ($row['path'] ?? '') === $path;
    }));
}

function zc_reg_body(array $capture): array
{
    $decoded = json_decode((string) ($capture['body'] ?? ''), true);
    return is_array($decoded) ? $decoded : [];
}

function zc_reg_config_set(mysqli $db, string $prefix, string $key, string $value): bool
{
    $table = $prefix . 'configuration';
    $stmt = $db->prepare("SELECT configuration_key FROM {$table} WHERE configuration_key = ? LIMIT 1");
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('s', $key);
    $stmt->execute();
    $exists = (bool) $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($exists) {
        $stmt = $db->prepare("UPDATE {$table} SET configuration_value = ? WHERE configuration_key = ?");
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('ss', $value, $key);
    } else {
        $stmt = $db->prepare(
            "INSERT INTO {$table} (configuration_key, configuration_value, configuration_title,"
            . " configuration_description, configuration_group_id, sort_order, date_added)"
            . " VALUES (?, ?, 'zctest fixture value', 'Disposable zctest fixture configuration row.', 6, 1, NOW())"
        );
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('ss', $key, $value);
    }
    $ok = $stmt->execute();
    $stmt->close();
    return $ok;
}

function zc_reg_config_value(mysqli $db, string $prefix, string $key): ?string
{
    $stmt = $db->prepare('SELECT configuration_value FROM ' . $prefix . 'configuration WHERE configuration_key = ? LIMIT 1');
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('s', $key);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return is_array($row) ? (string) $row['configuration_value'] : null;
}

$token = hash('sha256', 'sm-reg|' . (string) ($context['run_id'] ?? '') . '|' . (string) ($context['admin_password'] ?? ''));
$stateDir = $root . '/cache/zctest-sm';
if (!is_dir($stateDir) && !mkdir($stateDir, 0700, true)) {
    zc_reg_check(false, 'capture state directory created');
    exit(1);
}
file_put_contents($stateDir . '/mode', 'ok');
file_put_contents($stateDir . '/captures.jsonl', '');
$templatePath = __DIR__ . '/moderation_capture_endpoint.php';
$template = is_file($templatePath) ? file_get_contents($templatePath) : false;
zc_reg_check(is_string($template) && strpos($template, '__ZCTEST_TOKEN__') !== false, 'capture endpoint template available');
if (!is_string($template)) {
    exit(1);
}
file_put_contents($root . '/zctest_sm_capture.php', str_replace('__ZCTEST_TOKEN__', $token, $template));
zc_reg_check(is_file($root . '/zctest_sm_capture.php'), 'capture endpoint written to fixture root');

$parts = parse_url(rtrim((string) $context['base_url'], '/') . '/zctest_sm_capture.php');
$userinfo = '';
if ((string) ($context['basic_user'] ?? '') !== '') {
    $userinfo = rawurlencode((string) $context['basic_user']) . ':' . rawurlencode((string) ($context['basic_password'] ?? '')) . '@';
}
$gateway = $parts['scheme'] . '://' . $userinfo . $parts['host']
    . (isset($parts['port']) ? ':' . $parts['port'] : '')
    . $parts['path'] . '?p=';

if (!defined('IS_ADMIN_FLAG')) {
    define('IS_ADMIN_FLAG', false);
}
require $root . '/includes/configure.php';
$db = new mysqli(DB_SERVER, DB_SERVER_USERNAME, DB_SERVER_PASSWORD, DB_DATABASE);
zc_reg_check(!$db->connect_errno, 'fixture database connection opened');
if ($db->connect_errno) {
    exit(1);
}
foreach ([
    'NUMINIX_SEEKMODO_URL' => $gateway,
    'NUMINIX_SEEKMODO_TENANT_ID' => 'zctest-sm',
    'NUMINIX_SEEKMODO_SHARED_SECRET' => 'zctest-sm-secret',
    'NUMINIX_SEEKMODO_MODE' => 'enforce',
    'NUMINIX_SEEKMODO_LOCKED_DOMAIN' => '',
] as $key => $value) {
    zc_reg_check(zc_reg_config_set($db, DB_PREFIX, $key, $value), 'configuration ' . $key . ' set');
}

$pluginDirs = glob($root . '/zc_plugins/Seekmodo/v*/catalog/numinix_seekmodo_push_catalog.php') ?: [];
usort($pluginDirs, 'strnatcmp');
$catalogScript = end($pluginDirs);
zc_reg_check(is_string($catalogScript) && is_file($catalogScript), 'versioned catalog push script found');
if (!is_string($catalogScript) || !is_file($catalogScript)) {
    exit(1);
}

$command = 'timeout -k 10 240 ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($catalogScript) . ' --verbose --batch=500 2>&1';
$output = [];
$exit = 1;
exec($command, $output, $exit);
$text = implode("\n", $output);
zc_reg_check($exit === 0, 'catalog push CLI exited 0 (exit=' . $exit . ')');
zc_reg_check(!preg_match('/TypeError|Fatal error|Uncaught error|mysqli_result/i', $text), 'catalog push CLI has no fatal output');
if ($exit !== 0 || preg_match('/TypeError|Fatal error|Uncaught error/i', $text)) {
    echo "--- catalog push output ---\n" . substr($text, -4000) . "\n--- end output ---\n";
}

$rows = zc_reg_read_captures($stateDir . '/captures.jsonl');
$hmacValid = $rows !== [];
foreach ($rows as $row) {
    $expected = hash_hmac('sha256', (string) ($row['body'] ?? ''), 'zctest-sm-secret');
    if (($row['tenant'] ?? '') !== 'zctest-sm' || !hash_equals($expected, (string) ($row['signature'] ?? ''))) {
        $hmacValid = false;
    }
}
zc_reg_check($hmacValid, 'all catalog-push gateway captures carry the fixture tenant and valid HMAC');
zc_reg_check(zc_reg_paths($rows, '/v1/index') !== [], 'catalog push sent at least one index batch');

$registrationRows = zc_reg_paths($rows, '/v1/tenant.snapshot');
zc_reg_check($registrationRows !== [], 'catalog push published service endpoint registration');
$completed = null;
$payloadsValid = true;
foreach ($registrationRows as $row) {
    $body = zc_reg_body($row);
    $push = isset($body['push']) && is_array($body['push']) ? $body['push'] : [];
    if ($push === []) {
        $payloadsValid = false;
        continue;
    }
    foreach ($push as $key => $value) {
        if (!in_array($key, [
            'inbox',
            'index_trigger',
            'last_full_push_at',
            'last_full_push_duration_s',
            'last_full_push_doc_count',
            'last_full_push_skipped_reason',
        ], true)) {
            $payloadsValid = false;
            echo 'unexpected service registration key: ' . $key . "\n";
        }
    }
    $raw = json_encode($push, JSON_UNESCAPED_SLASHES);
    if (!is_string($raw)
        || strpos($raw, 'zctest-sm-secret') !== false
        || array_key_exists('settings', $push)
        || array_key_exists('env', $push)
        || array_key_exists('auto_state', $push)
        || array_key_exists('observed_count', $push)) {
        $payloadsValid = false;
    }
    if (isset($push['last_full_push_at'])) {
        $completed = $push;
    }
}
zc_reg_check($payloadsValid, 'service registration payloads are narrow and contain no secrets');
zc_reg_check(is_array($completed), 'completed catalog push republishes registration with completion metadata');

if (is_array($completed)) {
    $base = rtrim((string) $context['base_url'], '/');
    $inbox = isset($completed['inbox']) && is_array($completed['inbox']) ? $completed['inbox'] : [];
    zc_reg_check(($inbox['api_url'] ?? '') === $base . '/index.php?seekmodo_ai_chatbot_endpoint=inbox-api', 'inbox registration preserves the exact encapsulated catalog route');
    zc_reg_check(($inbox['plugin_version'] ?? '') === 'v1.1.15', 'inbox registration reports chatbot v1.1.15');
    zc_reg_check(
        is_array($inbox['capabilities'] ?? null)
        && in_array('reply', $inbox['capabilities'], true)
        && in_array('open_from_session', $inbox['capabilities'], true),
        'inbox registration advertises centralized staff workflow capabilities'
    );
    zc_reg_check(array_key_exists('mcp_url', $inbox), 'inbox registration carries the mcp_url field or explicit null');
    zc_reg_check(strpos((string) ($inbox['api_url'] ?? ''), 'zc_plugins/') === false, 'inbox registration does not expose the plugin implementation path');

    $trigger = isset($completed['index_trigger']) && is_array($completed['index_trigger']) ? $completed['index_trigger'] : [];
    zc_reg_check(($trigger['url'] ?? '') === $base . '/index.php?seekmodo_endpoint=index-trigger', 'index-trigger registration preserves the exact encapsulated catalog route');
    zc_reg_check(($trigger['plugin_version'] ?? '') === '1.6.0', 'index-trigger registration reports connector v1.6.0');
    zc_reg_check(isset($completed['last_full_push_duration_s'], $completed['last_full_push_doc_count']), 'registration includes full-push duration and document count');
    zc_reg_check(array_key_exists('last_full_push_skipped_reason', $completed) && $completed['last_full_push_skipped_reason'] === null, 'successful full push explicitly clears any skipped reason');
}

$lastPushAt = zc_reg_config_value($db, DB_PREFIX, 'NUMINIX_SEEKMODO_LAST_FULL_PUSH_AT');
$lastPushDuration = zc_reg_config_value($db, DB_PREFIX, 'NUMINIX_SEEKMODO_LAST_FULL_PUSH_DURATION_S');
$lastPushDocs = zc_reg_config_value($db, DB_PREFIX, 'NUMINIX_SEEKMODO_LAST_FULL_PUSH_DOC_COUNT');
zc_reg_check($lastPushAt !== null && (int) $lastPushAt >= time() - 3600, 'catalog push persisted its completion timestamp locally');
zc_reg_check($lastPushDuration !== null && is_numeric($lastPushDuration) && (int) $lastPushDuration >= 0, 'catalog push persisted its duration locally');
zc_reg_check($lastPushDocs !== null && (int) $lastPushDocs >= 100, 'catalog push persisted its document count locally');

$db->close();
exit($failures === 0 ? 0 : 1);
