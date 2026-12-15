<?php
/**
 * SM-223: numinix_seekmodo_shopper_context() adds banded profile signals
 * for a signed-in shopper, skips them under Do-Not-Personalize, caches
 * per customer in the session, and merges storefront extras safely.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$versions = [];
foreach (glob($root . '/zc_plugins/Seekmodo/v1.3.*', GLOB_ONLYDIR) ?: [] as $dir) {
    $versions[] = basename($dir);
}
usort($versions, 'version_compare');
$version = (string) end($versions);

define('TABLE_ORDERS', 'orders');
define('TABLE_CUSTOMERS', 'customers');
define('TABLE_GROUP_PRICING', 'group_pricing');
define('TABLE_ADDRESS_BOOK', 'address_book');
define('TABLE_COUNTRIES', 'countries');

final class FakeResult
{
    public array $fields;
    public bool $EOF;
    public function __construct(array $fields) { $this->fields = $fields; $this->EOF = $fields === []; }
}
final class FakeDb
{
    public int $queries = 0;
    public array $orders = [];
    public array $customer = [];
    public function Execute(string $sql): FakeResult
    {
        $this->queries++;
        return new FakeResult(strpos($sql, 'FROM orders') !== false ? $this->orders : $this->customer);
    }
}

function numinix_seekmodo_shopper_profile_extra(int $cid): array
{
    return [
        'owned_product_ids' => ['p1', 'p2'],
        'license_expiring_30d' => true,
        'customer_id' => 'spoofed',
        'Bad Key' => 'x',
    ];
}

require $root . '/zc_plugins/Seekmodo/' . $version . '/catalog/includes/functions/numinix_seekmodo_shopper_lib.php';

$failures = 0;
$eq = static function (string $label, $expected, $actual) use (&$failures): void {
    if ($expected === $actual) {
        fwrite(STDOUT, "OK: {$label}\n");
        return;
    }
    $failures++;
    fwrite(STDERR, "FAIL: {$label}: expected " . var_export($expected, true) . ', got ' . var_export($actual, true) . "\n");
};

$db = new FakeDb();
$db->orders = ['n' => '3', 'total' => '612.40', 'last_at' => date('Y-m-d H:i:s', time() - 45 * 86400)];
$db->customer = ['group_name' => 'Wholesale Tier 2', 'countries_iso_code_2' => 'ca'];

session_start();
$_SESSION['customer_id'] = 24149;

$ctx = numinix_seekmodo_shopper_context();
$eq('customer id pseudonymised', numinix_seekmodo_customer_token(24149), $ctx['customer_id'] ?? null);
$eq('order count', 3, $ctx['order_count'] ?? null);
$eq('ltv band 500_1999', '500_1999', $ctx['ltv_band'] ?? null);
$eq('last order band 90d', '90d', $ctx['last_order_band'] ?? null);
$eq('group slug', 'wholesale_tier_2', $ctx['customer_group'] ?? null);
$eq('country upper-cased', 'CA', $ctx['country'] ?? null);
$eq('storefront extra merged', ['p1', 'p2'], $ctx['owned_product_ids'] ?? null);
$eq('extra cannot override customer_id', numinix_seekmodo_customer_token(24149), $ctx['customer_id']);
$eq('extra with bad key dropped', false, array_key_exists('Bad Key', $ctx));

$before = $db->queries;
numinix_seekmodo_shopper_context();
$eq('second call served from session cache', $before, $db->queries);

$_SESSION['customer_id'] = 7;
$db->orders = ['n' => '0', 'total' => null, 'last_at' => null];
$db->customer = ['group_name' => '', 'countries_iso_code_2' => ''];
$ctx = numinix_seekmodo_shopper_context();
$eq('cache keyed by customer', 0, $ctx['order_count'] ?? null);
$eq('no orders band', 'never', $ctx['last_order_band'] ?? null);
$eq('no spend band', 'none', $ctx['ltv_band'] ?? null);
$eq('empty group omitted', false, array_key_exists('customer_group', $ctx));

$_SERVER['HTTP_DO_NOT_PERSONALIZE'] = '1';
unset($_SESSION['numinix_seekmodo_profile']);
$ctx = numinix_seekmodo_shopper_context();
$eq('DNP sends no profile', false, array_key_exists('order_count', $ctx) || array_key_exists('owned_product_ids', $ctx));
unset($_SERVER['HTTP_DO_NOT_PERSONALIZE']);

unset($_SESSION['customer_id']);
$ctx = numinix_seekmodo_shopper_context();
$eq('anonymous shopper sends no profile', false, array_key_exists('order_count', $ctx));

exit($failures > 0 ? 1 : 0);
