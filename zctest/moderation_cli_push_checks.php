<?php
/**
 * zctest custom test (remote_php): run the connector's real CLI indexers
 * against the disposable capture gateway.
 *
 * This covers the v1.3.117 rejection that only appeared on Zen Cart 2.2.3:
 * the catalog/restock SQL pagination path must complete without the
 * mysqli_result null-assignment TypeError, and the resulting traffic must
 * be signed and shaped like real /v1/index and /v1/restock.* calls.
 */
$context = json_decode((string) file_get_contents($argv[1]), true);
if (!is_array($context) || empty($context['fixture_root'])) {
    fwrite(STDERR, "missing context\n");
    exit(1);
}
$root = rtrim((string) $context['fixture_root'], '/');
$stateDir = $root . '/cache/zctest-sm';
$capturesPath = $stateDir . '/captures.jsonl';
$failures = 0;

function zc_cli_check(bool $ok, string $message): void
{
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL') . ': ' . $message . "\n";
    if (!$ok) {
        $failures++;
    }
}

function zc_cli_read_captures(string $path): array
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

function zc_cli_paths(array $rows, string $path): array
{
    return array_values(array_filter($rows, static function ($row) use ($path): bool {
        return is_array($row) && ($row['path'] ?? '') === $path;
    }));
}

function zc_cli_body(array $capture): array
{
    $decoded = json_decode((string) ($capture['body'] ?? ''), true);
    return is_array($decoded) ? $decoded : [];
}

function zc_cli_config_value(mysqli $db, string $prefix, string $key): ?string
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

function zc_cli_docs(array $capture): array
{
    $decoded = json_decode((string) ($capture['body'] ?? ''), true);
    if (!is_array($decoded) || !isset($decoded['documents']) || !is_array($decoded['documents'])) {
        return [];
    }
    return $decoded['documents'];
}

function zc_cli_validate_hmac(array $rows, string $label): void
{
    $allValid = true;
    foreach ($rows as $i => $row) {
        $tenant = (string) ($row['tenant'] ?? '');
        $signature = (string) ($row['signature'] ?? '');
        $body = (string) ($row['body'] ?? '');
        $expected = hash_hmac('sha256', $body, 'zctest-sm-secret');
        if ($tenant !== 'zctest-sm' || !hash_equals($expected, $signature) || strpos((string) ($row['path'] ?? ''), '/v1/') !== 0) {
            $allValid = false;
            echo "invalid capture {$label}[{$i}]: path=" . ($row['path'] ?? '?') . " tenant={$tenant}\n";
        }
    }
    zc_cli_check($allValid && $rows !== [], "{$label}: all gateway captures carry the fixture tenant and valid HMAC");
}

function zc_cli_run_script(string $script, array $args, int $timeoutSeconds, string $label): array
{
    $parts = ['timeout', '-k', '10', (string) $timeoutSeconds, escapeshellarg(PHP_BINARY), escapeshellarg($script)];
    foreach ($args as $arg) {
        $parts[] = escapeshellarg($arg);
    }
    $command = implode(' ', $parts) . ' 2>&1';
    $output = [];
    $exit = 1;
    exec($command, $output, $exit);
    $text = implode("\n", $output);
    zc_cli_check($exit === 0, "{$label}: CLI exited 0 (exit={$exit})");
    zc_cli_check(!preg_match('/TypeError|Fatal error|Uncaught error|mysqli_result/i', $text), "{$label}: no fatal mysqli_result/TypeError output");
    if ($exit !== 0 || preg_match('/TypeError|Fatal error|Uncaught error/i', $text)) {
        echo "--- {$label} output ---\n" . substr($text, -4000) . "\n--- end output ---\n";
    }
    return ['exit' => $exit, 'output' => $text];
}

$metaRaw = is_file($stateDir . '/meta.json') ? file_get_contents($stateDir . '/meta.json') : '';
$meta = is_string($metaRaw) && $metaRaw !== '' ? json_decode($metaRaw, true) : null;
zc_cli_check(is_array($meta) && isset($meta['products']['alpha']['id']), 'moderation fixture metadata available');
if (!is_array($meta) || !isset($meta['products']['alpha']['id'])) {
    exit(1);
}

if (!defined('IS_ADMIN_FLAG')) {
    define('IS_ADMIN_FLAG', false);
}
require $root . '/includes/configure.php';
$fixtureDb = new mysqli(DB_SERVER, DB_SERVER_USERNAME, DB_SERVER_PASSWORD, DB_DATABASE);
zc_cli_check(!$fixtureDb->connect_errno, 'fixture database connection opened for indexer state assertions');
if ($fixtureDb->connect_errno) {
    exit(1);
}
$targetIds = [];
foreach (['alpha', 'zeta', 'beta'] as $label) {
    $targetIds[$label] = (int) ($meta['products'][$label]['id'] ?? 0);
}

$pluginDirs = glob($root . '/zc_plugins/Seekmodo/v*/catalog/numinix_seekmodo_push_catalog.php') ?: [];
usort($pluginDirs, 'strnatcmp');
$catalogScript = end($pluginDirs);
zc_cli_check(is_string($catalogScript) && is_file($catalogScript), 'versioned catalog push script found');
if (!is_string($catalogScript) || !is_file($catalogScript)) {
    exit(1);
}
$catalogDir = dirname($catalogScript);
$deltaScript = $catalogDir . '/numinix_seekmodo_index_delta.php';
$restockScript = $catalogDir . '/numinix_seekmodo_push_restock.php';
zc_cli_check(is_file($deltaScript), 'versioned delta indexer script found');
zc_cli_check(is_file($restockScript), 'versioned restock push script found');

// --- Full catalog push --------------------------------------------------
file_put_contents($capturesPath, '');
$catalog = zc_cli_run_script($catalogScript, ['--verbose', '--batch=200'], 360, 'catalog push');
$rows = zc_cli_read_captures($capturesPath);
zc_cli_validate_hmac($rows, 'catalog push');
$indexRows = zc_cli_paths($rows, '/v1/index');
zc_cli_check($indexRows !== [], 'catalog push sent at least one /v1/index batch');
$registrationRows = zc_cli_paths($rows, '/v1/tenant.snapshot');
zc_cli_check($registrationRows !== [], 'catalog push published narrow service endpoint registration');
$completedRegistration = null;
$registrationPayloadsValid = true;
foreach ($registrationRows as $registrationRow) {
    $registrationBody = zc_cli_body($registrationRow);
    $push = isset($registrationBody['push']) && is_array($registrationBody['push']) ? $registrationBody['push'] : [];
    if ($push === []) {
        $registrationPayloadsValid = false;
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
            $registrationPayloadsValid = false;
            echo 'unexpected service registration key: ' . $key . "\n";
        }
    }
    $rawRegistration = json_encode($push);
    if (!is_string($rawRegistration)
        || strpos($rawRegistration, 'zctest-sm-secret') !== false
        || array_key_exists('auto_state', $push)
        || array_key_exists('observed_count', $push)
        || array_key_exists('settings', $push)
        || array_key_exists('env', $push)) {
        $registrationPayloadsValid = false;
    }
    if (isset($push['last_full_push_at'])) {
        $completedRegistration = $push;
    }
}
zc_cli_check($registrationPayloadsValid, 'service endpoint registration payloads contain no broad settings/environment/FSM data or secrets');
zc_cli_check(is_array($completedRegistration), 'completed catalog push republishes endpoint registration with completion metadata');
if (is_array($completedRegistration)) {
    zc_cli_check(
        !array_key_exists('inbox', $completedRegistration),
        'connector-only registration does not publish a chatbot inbox endpoint'
    );
    $trigger = isset($completedRegistration['index_trigger']) && is_array($completedRegistration['index_trigger']) ? $completedRegistration['index_trigger'] : [];
    zc_cli_check(
        strpos((string) ($trigger['url'] ?? ''), 'index.php?seekmodo_endpoint=index-trigger') !== false,
        'service registration publishes the exact encapsulated index-trigger endpoint'
    );
    zc_cli_check(
        isset($completedRegistration['last_full_push_duration_s'], $completedRegistration['last_full_push_doc_count']),
        'service registration publishes full-push duration and document count'
    );
}
$totalDocs = 0;
$seenIds = [];
foreach ($indexRows as $row) {
    $docs = zc_cli_docs($row);
    $totalDocs += count($docs);
    foreach ($docs as $doc) {
        if (!is_array($doc)) {
            continue;
        }
        $id = (int) ($doc['products_id'] ?? $doc['id'] ?? 0);
        if ($id > 0) {
            $seenIds[$id] = true;
        }
    }
}
zc_cli_check($totalDocs >= 100, "catalog push uploaded the demo catalog ({$totalDocs} docs)");
foreach ($targetIds as $label => $id) {
    zc_cli_check(isset($seenIds[$id]), "catalog push included controlled {$label} product {$id}");
}
zc_cli_check(zc_cli_paths($rows, '/v1/catalog.prune') !== [], 'catalog push completed its prune/reconcile call');
$lastPushAt = zc_cli_config_value($fixtureDb, DB_PREFIX, 'NUMINIX_SEEKMODO_LAST_FULL_PUSH_AT');
$lastPushDuration = zc_cli_config_value($fixtureDb, DB_PREFIX, 'NUMINIX_SEEKMODO_LAST_FULL_PUSH_DURATION_S');
$lastPushDocs = zc_cli_config_value($fixtureDb, DB_PREFIX, 'NUMINIX_SEEKMODO_LAST_FULL_PUSH_DOC_COUNT');
zc_cli_check($lastPushAt !== null && (int) $lastPushAt >= time() - 3600, 'catalog push persisted its completion timestamp locally');
zc_cli_check($lastPushDuration !== null && is_numeric($lastPushDuration) && (int) $lastPushDuration >= 0, 'catalog push persisted its duration locally');
zc_cli_check($lastPushDocs !== null && (int) $lastPushDocs >= 100, 'catalog push persisted its document count locally');
if (preg_match('/docs_failed=([0-9]+)/', $catalog['output'], $m)) {
    zc_cli_check((int) $m[1] === 0, 'catalog push final summary reports zero failed docs');
}

// --- Delta indexer ------------------------------------------------------
file_put_contents($capturesPath, '');
$delta = zc_cli_run_script($deltaScript, ['--verbose', '--batch=10'], 180, 'delta indexer');
$rows = zc_cli_read_captures($capturesPath);
zc_cli_validate_hmac($rows, 'delta indexer');
$indexRows = zc_cli_paths($rows, '/v1/index');
zc_cli_check($indexRows !== [], 'delta indexer flushed at least one dirty product batch');
$deltaSawAlpha = false;
$deltaDocs = 0;
foreach ($indexRows as $row) {
    foreach (zc_cli_docs($row) as $doc) {
        if (!is_array($doc)) {
            continue;
        }
        $deltaDocs++;
        $id = (int) ($doc['products_id'] ?? $doc['id'] ?? 0);
        if ($id === $targetIds['alpha']) {
            $deltaSawAlpha = true;
        }
    }
}
zc_cli_check($deltaSawAlpha, 'delta indexer uploaded the queued controlled alpha product');
zc_cli_check($deltaDocs > 0 && $deltaDocs <= 10, "delta indexer respected its small batch boundary ({$deltaDocs} docs)");
if (strpos($delta['output'], 'dirty flushed=0') !== false) {
    zc_cli_check(false, 'delta indexer verbose summary reports a nonzero dirty flush');
} else {
    zc_cli_check(true, 'delta indexer verbose summary did not report a zero dirty flush');
}

// --- Restock push -------------------------------------------------------
file_put_contents($capturesPath, '');
$restock = zc_cli_run_script($restockScript, [], 240, 'restock push');
$rows = zc_cli_read_captures($capturesPath);
zc_cli_validate_hmac($rows, 'restock push');
zc_cli_check(zc_cli_paths($rows, '/v1/restock.inventory.upsert') !== [], 'restock push sent inventory rows');
zc_cli_check(zc_cli_paths($rows, '/v1/restock.inventory.finalize') !== [], 'restock push finalized its inventory snapshot');
if (preg_match('/inventory_rows=([0-9]+)/', $restock['output'], $m)) {
    zc_cli_check((int) $m[1] >= 100, 'restock push enumerated the demo inventory rows');
}
if (preg_match('/inventory_batches=([0-9]+)/', $restock['output'], $m)) {
    zc_cli_check((int) $m[1] >= 1, 'restock push sent at least one inventory batch');
}
$orderRows = zc_cli_paths($rows, '/v1/restock.orders.upsert');
zc_cli_check($orderRows !== [], 'restock push sent recent order lines');
$orderCount = 0;
$sawIdentifiedCustomer = false;
$sawGuestOrder = false;
$customerKeysValid = true;
$orderPayloadsMinimised = true;
foreach ($orderRows as $row) {
    $body = zc_cli_body($row);
    $orders = $body['orders'] ?? [];
    if (!is_array($orders)) {
        $customerKeysValid = false;
        continue;
    }
    foreach ($orders as $order) {
        if (!is_array($order)) {
            $customerKeysValid = false;
            continue;
        }
        $orderCount++;
        $customerKey = $order['customer_key'] ?? null;
        if ($customerKey === null) {
            $sawGuestOrder = true;
        } elseif (is_string($customerKey) && preg_match('/^[a-f0-9]{64}$/', $customerKey) === 1) {
            $sawIdentifiedCustomer = true;
        } else {
            $customerKeysValid = false;
            echo 'invalid restock customer_key: ' . var_export($customerKey, true) . "\n";
        }
        $raw = json_encode($order);
        if (!is_string($raw)
            || strpos($raw, 'zctest-restock@example.invalid') !== false
            || strpos($raw, 'zctest-restock-guest@example.invalid') !== false
            || strpos($raw, 'ZCTest Restock') !== false
            || strpos($raw, 'ZCTest Guest') !== false) {
            $orderPayloadsMinimised = false;
        }
    }
}
zc_cli_check($orderCount >= 2, "restock push uploaded the controlled signed-in and guest orders ({$orderCount} orders)");
zc_cli_check($customerKeysValid && $sawIdentifiedCustomer, 'identified restock customer keys are exactly 64 lowercase hex characters');
zc_cli_check($sawGuestOrder, 'guest restock orders omit customer_key rather than inventing one');
zc_cli_check($orderPayloadsMinimised, 'restock order payloads contain no customer name or email address');

echo 'controlled product ids: alpha=' . $targetIds['alpha']
    . ' zeta=' . $targetIds['zeta']
    . ' beta=' . $targetIds['beta'] . "\n";
exit($failures === 0 ? 0 : 1);
