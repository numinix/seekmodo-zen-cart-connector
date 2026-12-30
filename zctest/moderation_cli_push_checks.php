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
