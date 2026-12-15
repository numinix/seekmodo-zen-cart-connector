<?php
/**
 * Regression test for current-order purchase extraction in v1.3.114.
 * Verifies the observer hands the events layer canonical unit pricing,
 * quantity, currency, order id, and line metadata. Run:
 *
 *     php tests/PurchaseTelemetryObserverTest.php
 */

declare(strict_types=1);

$errors = [];
$passed = 0;

if (!class_exists('base')) {
    abstract class base
    {
        /** @var array<int, array{0:string}> */
        public array $attached = [];

        public function attach($observer, array $eventIDs): void
        {
            foreach ($eventIDs as $eventID) {
                $this->attached[] = [(string) $eventID];
            }
        }

        public function notify(string $eventID): void
        {
        }
    }
}

$GLOBALS['purchase_calls'] = [];
function numinix_seekmodo_mirror_purchase(int $productsId, array $opts = []): void
{
    $GLOBALS['purchase_calls'][] = ['products_id' => $productsId, 'opts' => $opts];
}

require_once __DIR__ . '/../zc_plugins/Seekmodo/v1.3.114/catalog/includes/classes/observers/NuminixSeekmodoObserver.php';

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

function fire_purchase_line(array $line, int $insertId = 0): void
{
    $observer = new NuminixSeekmodoObserver();
    $class = new stdClass();
    $ordersId = 12345;
    $insert = $insertId;
    $lineRef = $line;
    $observer->update(
        $class,
        'NOTIFY_CHECKOUT_PROCESS_AFTER_ORDER_CREATE_ADD_PRODUCTS',
        $ordersId,
        $insert,
        $lineRef
    );
}

$order = new stdClass();
$order->info = ['currency' => 'cad'];
$order->products = [];
$GLOBALS['order'] = $order;
$_SESSION = [];

fire_purchase_line([
    'products_id' => 99,
    'qty' => 2,
    'final_price' => 10.00,
    'onetime_charges' => 1.00,
], 456);

assert_true(count($GLOBALS['purchase_calls']) === 1, 'purchase observer emits one line', $errors, $passed);
$call = $GLOBALS['purchase_calls'][0];
assert_same(99, $call['products_id'], 'product id', $errors, $passed);
assert_same(2, $call['opts']['qty'] ?? null, 'quantity', $errors, $passed);
assert_same(10.5, $call['opts']['price'] ?? null, 'canonical effective unit price', $errors, $passed);
assert_same('12345', $call['opts']['order_id'] ?? null, 'order id', $errors, $passed);
assert_same('CAD', $call['opts']['currency'] ?? null, 'order currency normalized', $errors, $passed);
assert_same('456', $call['opts']['extra']['line_item_id'] ?? null, 'line item id', $errors, $passed);
assert_same('zencart_order_observer', $call['opts']['extra']['source'] ?? null, 'source marker', $errors, $passed);

$GLOBALS['purchase_calls'] = [];
fire_purchase_line([
    'products_id' => 100,
    'qty' => 3,
    'final_price' => 0.0,
], 457);

assert_true(count($GLOBALS['purchase_calls']) === 1, 'zero-priced purchase emits one line', $errors, $passed);
assert_true(array_key_exists('price', $GLOBALS['purchase_calls'][0]['opts']), 'explicit zero price key preserved', $errors, $passed);
assert_same(0.0, $GLOBALS['purchase_calls'][0]['opts']['price'], 'explicit zero price value', $errors, $passed);

if ($errors !== []) {
    fwrite(STDERR, "PurchaseTelemetryObserverTest failed:\n - " . implode("\n - ", $errors) . "\n");
    exit(1);
}

echo "PurchaseTelemetryObserverTest passed ({$passed} assertions)\n";
