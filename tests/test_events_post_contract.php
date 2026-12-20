<?php
/**
 * End-to-end connector wire test: Client::events() must POST the
 * canonical `/v1/events` envelope, not a legacy flat event object.
 * Uses PHP's built-in server as a local capture endpoint. Run:
 *
 *     php tests/test_events_post_contract.php
 */

declare(strict_types=1);

$errors = [];
$passed = 0;

require_once __DIR__ . '/../zc_plugins/Seekmodo/v1.3.116/catalog/includes/library/Numinix/Seekmodo/CircuitBreakerStore.php';
require_once __DIR__ . '/../zc_plugins/Seekmodo/v1.3.116/catalog/includes/library/Numinix/Seekmodo/ApcuCircuitBreakerStore.php';
require_once __DIR__ . '/../zc_plugins/Seekmodo/v1.3.116/catalog/includes/library/Numinix/Seekmodo/Client.php';

function assert_same($expected, $actual, string $label, array &$errors, int &$passed): void
{
    if ($expected === $actual) {
        $passed++;
        return;
    }
    $errors[] = $label . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true);
}

function assert_true(bool $condition, string $label, array &$errors, int &$passed): void
{
    if ($condition) {
        $passed++;
        return;
    }
    $errors[] = $label;
}

$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'seekmodo-events-contract-' . getmypid();
if (!is_dir($tmpDir) && !mkdir($tmpDir, 0777, true) && !is_dir($tmpDir)) {
    fwrite(STDERR, "unable to create temp dir\n");
    exit(1);
}
$captureFile = $tmpDir . DIRECTORY_SEPARATOR . 'capture.json';
$routerFile = $tmpDir . DIRECTORY_SEPARATOR . 'router.php';
file_put_contents($routerFile, '<?php
file_put_contents(' . var_export($captureFile, true) . ', file_get_contents("php://input"));
header("Content-Type: application/json");
echo json_encode(["ok" => true, "recorded" => 1]);
');

$port = random_int(21000, 26000);
$server = null;
// Pass an array so proc_open starts PHP directly instead of a shell
// wrapper. A terminated shell would otherwise orphan the built-in server
// on Windows, keep this test's stdout pipe open, and make batch test runs
// appear to hang.
$cmd = [PHP_BINARY, '-S', '127.0.0.1:' . $port, $routerFile];
$descriptors = [
    0 => ['pipe', 'r'],
    1 => ['pipe', 'w'],
    2 => ['pipe', 'w'],
];
$server = proc_open($cmd, $descriptors, $pipes);
if (!is_resource($server)) {
    fwrite(STDERR, "unable to start PHP capture server\n");
    exit(1);
}
fclose($pipes[0]);

$ready = false;
for ($i = 0; $i < 50; $i++) {
    $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
    if (is_resource($fp)) {
        fclose($fp);
        $ready = true;
        break;
    }
    usleep(100000);
}

$body = null;
if ($ready) {
    $client = new \Numinix\Seekmodo\Client(
        'http://127.0.0.1:' . $port,
        'contract-tenant',
        'contract-secret',
        \Numinix\Seekmodo\Client::MODE_ENFORCE,
        1500,
        false
    );
    $response = $client->events([
        'event_type' => 'purchase',
        'keyword' => 'shoes',
        'product_id' => 99,
        'qty' => 2,
        'price' => 10.5,
        'currency' => 'CAD',
        'order_id' => '12345',
        'session_id' => 'sess-contract',
        'extra' => [
            'line_item_id' => '456',
            'source' => 'zencart_order_observer',
        ],
    ]);
    usleep(100000);
    if (is_file($captureFile)) {
        $body = json_decode((string) file_get_contents($captureFile), true);
    }
    if (!is_array($response) || ($response['ok'] ?? false) !== true) {
        $errors[] = 'capture server did not return ok response';
    }
} else {
    $errors[] = 'capture server did not become ready';
}

proc_terminate($server, 9);
foreach ([$pipes[1], $pipes[2]] as $pipe) {
    if (is_resource($pipe)) {
        fclose($pipe);
    }
}
proc_close($server);

if ($ready && is_array($body)) {
    assert_true(isset($body['events']) && is_array($body['events']), 'body has canonical events envelope', $errors, $passed);
    assert_true(count($body['events']) === 1, 'body contains one event', $errors, $passed);
    $event = $body['events'][0] ?? [];
    assert_same('purchase', $event['event_type'] ?? null, 'event_type in POST body', $errors, $passed);
    assert_same(99, $event['product_id'] ?? null, 'product_id in POST body', $errors, $passed);
    assert_same(2, $event['qty'] ?? null, 'qty in POST body', $errors, $passed);
    assert_same(10.5, $event['price'] ?? null, 'unit price in POST body', $errors, $passed);
    assert_same('CAD', $event['currency'] ?? null, 'currency in POST body', $errors, $passed);
    assert_same('12345', $event['order_id'] ?? null, 'order id in POST body', $errors, $passed);
    assert_same('456', $event['extra']['line_item_id'] ?? null, 'line item metadata in POST body', $errors, $passed);
    assert_true(!array_key_exists('kind', $event), 'legacy kind absent from POST body', $errors, $passed);
    assert_true(!array_key_exists('products_id', $event), 'legacy products_id absent from POST body', $errors, $passed);
} elseif ($ready) {
    $errors[] = 'capture file was missing or invalid JSON';
}

foreach ([$captureFile, $routerFile] as $file) {
    if (is_file($file)) {
        unlink($file);
    }
}
if (is_dir($tmpDir)) {
    rmdir($tmpDir);
}

if ($errors !== []) {
    fwrite(STDERR, "events POST contract failed:\n - " . implode("\n - ", $errors) . "\n");
    exit(1);
}

echo "events POST contract passed ({$passed} assertions)\n";
