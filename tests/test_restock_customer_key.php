<?php
/**
 * Restock order history uses the gateway's opaque 64-hex customer_key
 * contract rather than the shorter zcc_ personalization token.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$versions = [];
foreach (glob($root . '/zc_plugins/Seekmodo/v*', GLOB_ONLYDIR) ?: [] as $dir) {
    $versions[] = basename($dir);
}
usort($versions, 'version_compare');
$version = (string) end($versions);

define('NUMINIX_SEEKMODO_TENANT_ID', 'fixture-tenant');
define('NUMINIX_SEEKMODO_SHARED_SECRET', 'fixture-secret');
define('TABLE_ORDERS', 'orders');
define('TABLE_CUSTOMERS', 'customers');
define('TABLE_GROUP_PRICING', 'group_pricing');
define('TABLE_ADDRESS_BOOK', 'address_book');
define('TABLE_COUNTRIES', 'countries');

require $root . '/zc_plugins/Seekmodo/' . $version . '/catalog/includes/functions/numinix_seekmodo_shopper_lib.php';

$failures = 0;
$check = static function (string $label, bool $ok, string $detail = '') use (&$failures): void {
    if ($ok) {
        fwrite(STDOUT, "OK: {$label}\n");
        return;
    }
    $failures++;
    fwrite(STDERR, "FAIL: {$label}" . ($detail !== '' ? " -- {$detail}" : '') . "\n");
};

$key = numinix_seekmodo_restock_customer_key(24149);
$expected = hash_hmac('sha256', 'zen-cart-restock-customer|fixture-tenant|24149', 'fixture-secret');
$check('customer key is the tenant-bound HMAC', $key === $expected, $key);
$check('customer key is exactly 64 lowercase hex characters', preg_match('/^[a-f0-9]{64}$/', $key) === 1, $key);
$check('customer key is stable', $key === numinix_seekmodo_restock_customer_key(24149));
$check('customer key is not the personalization token format', strpos($key, 'zcc_') !== 0 && $key !== numinix_seekmodo_customer_token(24149));
$check('guest or missing customer id has no key', numinix_seekmodo_restock_customer_key(0) === '');

$source = file_get_contents($root . '/zc_plugins/Seekmodo/' . $version . '/catalog/numinix_seekmodo_push_restock.php');
$check('restock pusher loads the shopper library explicitly', is_string($source) && strpos($source, 'numinix_seekmodo_shopper_lib.php') !== false);
$check('restock pusher uses the restock key function', is_string($source) && strpos($source, 'numinix_seekmodo_restock_customer_key($customerId)') !== false);
$check('restock pusher no longer sends zcc_ tokens as customer_key', is_string($source) && strpos($source, "'customer_key' =>") !== false && strpos($source, "numinix_seekmodo_customer_token(\$customerId)") === false);

exit($failures > 0 ? 1 : 0);
