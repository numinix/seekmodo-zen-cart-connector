<?php
/**
 * Contract test for the canonical event arrays emitted by the current
 * v1.3.115 events library. Run:
 *
 *     php tests/test_purchase_event_contract.php
 */

declare(strict_types=1);

$errors = [];
$passed = 0;
$GLOBALS['captured_events'] = [];

function numinix_seekmodo_enabled(): bool
{
    return true;
}

function numinix_seekmodo_can_events(): bool
{
    return true;
}

function numinix_seekmodo_current_search_event(): ?array
{
    return null;
}

function _numinix_seekmodo_is_automation_ua(?string $ua = null): bool
{
    return false;
}

function _numinix_seekmodo_event_session_id(): string
{
    return 'sess-contract';
}

function numinix_seekmodo_event(array $event): ?array
{
    $GLOBALS['captured_events'][] = $event;
    return ['ok' => true, 'recorded' => 1];
}

require_once __DIR__ . '/../zc_plugins/Seekmodo/v1.3.116/catalog/includes/functions/numinix_seekmodo_events_lib.php';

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

$_SERVER['HTTP_USER_AGENT'] = 'contract-test';
$_SERVER['REMOTE_ADDR'] = '203.0.113.20';
$_SESSION = [];

numinix_seekmodo_mirror_purchase(99, [
    'keyword' => 'shoes',
    'qty' => 2,
    'price' => 10.5,
    'currency' => 'cad',
    'order_id' => 12345,
    'extra' => [
        'line_item_id' => '456',
        'source' => 'zencart_order_observer',
    ],
]);

assert_true(count($GLOBALS['captured_events']) === 1, 'purchase emits one event', $errors, $passed);
$purchase = $GLOBALS['captured_events'][0];
assert_same('purchase', $purchase['event_type'] ?? null, 'purchase event_type', $errors, $passed);
assert_same(99, $purchase['product_id'] ?? null, 'purchase product_id', $errors, $passed);
assert_same('shoes', $purchase['keyword'] ?? null, 'purchase keyword', $errors, $passed);
assert_same(2, $purchase['qty'] ?? null, 'purchase canonical qty', $errors, $passed);
assert_same(10.5, $purchase['price'] ?? null, 'purchase canonical unit price', $errors, $passed);
assert_same('CAD', $purchase['currency'] ?? null, 'purchase canonical currency', $errors, $passed);
assert_same('12345', $purchase['order_id'] ?? null, 'purchase canonical order id', $errors, $passed);
assert_same('456', $purchase['extra']['line_item_id'] ?? null, 'line item metadata', $errors, $passed);
assert_same('zencart_order_observer', $purchase['extra']['source'] ?? null, 'source metadata', $errors, $passed);
assert_true(!array_key_exists('kind', $purchase), 'legacy kind omitted', $errors, $passed);
assert_true(!array_key_exists('products_id', $purchase), 'legacy products_id omitted', $errors, $passed);
assert_true(!array_key_exists('qty', $purchase['extra']), 'qty not duplicated in extra', $errors, $passed);
assert_true(!array_key_exists('price', $purchase['extra']), 'price not duplicated in extra', $errors, $passed);
assert_true(!array_key_exists('currency', $purchase['extra']), 'currency not duplicated in extra', $errors, $passed);
assert_true(!array_key_exists('order_id', $purchase['extra']), 'order id not duplicated in extra', $errors, $passed);

$GLOBALS['captured_events'] = [];
numinix_seekmodo_mirror_purchase(100, [
    'qty' => 1,
    'price' => 0.0,
    'currency' => 'USD',
    'order_id' => '12346',
]);
assert_true(count($GLOBALS['captured_events']) === 1, 'zero-price purchase emits one event', $errors, $passed);
assert_true(array_key_exists('price', $GLOBALS['captured_events'][0]), 'explicit zero price key preserved', $errors, $passed);
assert_same(0.0, $GLOBALS['captured_events'][0]['price'], 'explicit zero price value', $errors, $passed);

$GLOBALS['captured_events'] = [];
numinix_seekmodo_mirror_click('shoes', 42, 3, null, ['surface' => 'results']);
assert_true(count($GLOBALS['captured_events']) === 1, 'click emits one event', $errors, $passed);
$click = $GLOBALS['captured_events'][0];
assert_same('click', $click['event_type'] ?? null, 'click event_type', $errors, $passed);
assert_same(42, $click['product_id'] ?? null, 'click product_id', $errors, $passed);
assert_true(!array_key_exists('kind', $click), 'click legacy kind omitted', $errors, $passed);
assert_true(!array_key_exists('products_id', $click), 'click legacy products_id omitted', $errors, $passed);

$GLOBALS['captured_events'] = [];
numinix_seekmodo_mirror_impression('shoes', [42, 43], ['surface' => 'results']);
assert_true(count($GLOBALS['captured_events']) === 1, 'impression emits one event', $errors, $passed);
$impression = $GLOBALS['captured_events'][0];
assert_same('impression', $impression['event_type'] ?? null, 'impression event_type', $errors, $passed);
assert_same([42, 43], $impression['extra']['products_ids'] ?? null, 'impression products in extra', $errors, $passed);
assert_true(!array_key_exists('products_ids', $impression), 'impression legacy products_ids omitted', $errors, $passed);

if ($errors !== []) {
    fwrite(STDERR, "purchase event contract failed:\n - " . implode("\n - ", $errors) . "\n");
    exit(1);
}

echo "purchase event contract passed ({$passed} assertions)\n";
