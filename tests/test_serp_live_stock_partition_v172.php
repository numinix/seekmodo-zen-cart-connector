<?php
/**
 * SERP/typeahead stock-policy regression coverage.
 *
 * v1.3.72 covered the slim live-stock partition query. The Plugins Library
 * remediation then removed the remote `stock_ranking_policy` push, so the
 * connector must apply the merchant-selected stock policy locally. This test
 * covers both the pure policy matrix and the DB-state query semantics.
 *
 *     php tests/test_serp_live_stock_partition_v172.php
 */
declare(strict_types=1);

if (!defined('TABLE_PRODUCTS')) {
    define('TABLE_PRODUCTS', 'products');
}
if (!defined('TABLE_PRODUCT_TYPES')) {
    define('TABLE_PRODUCT_TYPES', 'product_types');
}
if (!defined('STOCK_ALLOW_CHECKOUT')) {
    define('STOCK_ALLOW_CHECKOUT', 'true');
}
if (!defined('NUMINIX_SEEKMODO_UI_CONFIG')) {
    define('NUMINIX_SEEKMODO_UI_CONFIG', '{"serp":{"stock_policy":"exclude_all_oos"}}');
}

if (!function_exists('zen_get_products_stock')) {
    function zen_get_products_stock($productsId)
    {
        $overrides = isset($GLOBALS['sm_stock_override']) && is_array($GLOBALS['sm_stock_override'])
            ? $GLOBALS['sm_stock_override']
            : [];
        return array_key_exists((int) $productsId, $overrides)
            ? $overrides[(int) $productsId]
            : null;
    }
}

final class SmStockFakeRows implements Iterator
{
    /** @var list<array<string, mixed>> */
    private array $rows;
    private int $position = 0;

    /** @param list<array<string, mixed>> $rows */
    public function __construct(array $rows)
    {
        $this->rows = array_values($rows);
    }

    public function RecordCount(): int
    {
        return count($this->rows);
    }

    public function rewind(): void
    {
        $this->position = 0;
    }

    /** @return array<string, mixed> */
    public function current(): array
    {
        return $this->rows[$this->position];
    }

    public function key(): int
    {
        return $this->position;
    }

    public function next(): void
    {
        $this->position++;
    }

    public function valid(): bool
    {
        return isset($this->rows[$this->position]);
    }
}

final class SmStockFakeDb
{
    /** @var list<string> */
    public array $queries = [];

    /** @var array<int, array<string, mixed>> */
    private array $fixtures = [
        10 => ['products_id' => 10, 'products_quantity' => 5, 'product_is_call' => 0, 'allow_add_to_cart' => 'Y'],
        20 => ['products_id' => 20, 'products_quantity' => 0, 'product_is_call' => 0, 'allow_add_to_cart' => 'Y'],
        40 => ['products_id' => 40, 'products_quantity' => 5, 'product_is_call' => 0, 'allow_add_to_cart' => 'N'],
        50 => ['products_id' => 50, 'products_quantity' => 5, 'product_is_call' => 1, 'allow_add_to_cart' => 'Y'],
        60 => ['products_id' => 60, 'products_quantity' => 3, 'product_is_call' => 0, 'allow_add_to_cart' => 'Y'],
        70 => ['products_id' => 70, 'products_quantity' => 0, 'product_is_call' => 0, 'allow_add_to_cart' => 'Y'],
    ];

    public function Execute(string $sql): SmStockFakeRows
    {
        $this->queries[] = $sql;
        if (stripos($sql, 'SHOW COLUMNS') === 0) {
            return new SmStockFakeRows([]);
        }
        if (preg_match('/IN \(([^)]+)\)/i', $sql, $m) !== 1) {
            return new SmStockFakeRows([]);
        }
        $rows = [];
        foreach (explode(',', $m[1]) as $rawId) {
            $pid = (int) trim($rawId);
            if (isset($this->fixtures[$pid])) {
                $rows[] = $this->fixtures[$pid];
            }
        }
        return new SmStockFakeRows($rows);
    }
}

$repoRoot = dirname(__DIR__);
$base = $repoRoot . DIRECTORY_SEPARATOR . 'zc_plugins' . DIRECTORY_SEPARATOR . 'Seekmodo';
$best = null;
$bestParts = [-1, -1, -1];
foreach (glob($base . DIRECTORY_SEPARATOR . 'v1.3.*', GLOB_ONLYDIR) ?: [] as $dir) {
    $name = basename($dir);
    if (!preg_match('/^v(\d+)\.(\d+)\.(\d+)$/', $name, $m)) {
        continue;
    }
    $parts = [(int) $m[1], (int) $m[2], (int) $m[3]];
    if ($parts > $bestParts) {
        $bestParts = $parts;
        $best = $dir;
    }
}
if (!is_string($best)) {
    fwrite(STDERR, "FAIL: no zc_plugins/Seekmodo/v1.3.* tree\n");
    exit(1);
}

$errors = [];
$passed = 0;
$assert = static function (bool $ok, string $label) use (&$errors, &$passed): void {
    if ($ok) {
        $passed++;
        echo "  PASS {$label}\n";
        return;
    }
    $errors[] = $label;
    echo "  FAIL {$label}\n";
};

$ver = basename($best);
echo "Using {$ver}\n";

$lib = $best . '/catalog/includes/functions/numinix_seekmodo_catalog_doc_lib.php';
$assert(is_file($lib), 'catalog_doc_lib present');
require_once $lib;

$assert(
    function_exists('numinix_seekmodo_catalog_partition_ids_by_stock_flags'),
    'partition_ids_by_stock_flags defined'
);
$assert(
    function_exists('numinix_seekmodo_catalog_live_stock_flags_for_ids'),
    'live_stock_flags_for_ids defined'
);
$assert(
    function_exists('numinix_seekmodo_catalog_apply_stock_policy_with_state'),
    'apply_stock_policy_with_state defined'
);
$assert(
    function_exists('numinix_seekmodo_catalog_live_stock_state_for_ids'),
    'live_stock_state_for_ids defined'
);

$ranked = [10, 20, 30, 40];
$flags = [
    10 => true,
    20 => false,
    30 => true,
    // 40 missing → demote
];
$assert(
    numinix_seekmodo_catalog_partition_ids_by_stock_flags($ranked, $flags) === [10, 30, 20, 40],
    'in-stock stay in relative order; OOS/missing demoted'
);
$assert(
    numinix_seekmodo_catalog_partition_ids_by_stock_flags([7, 8], []) === [7, 8],
    'empty flags demotes every id (keeps gateway order among demoted)'
);

$state = [
    10 => ['in_stock' => true, 'purchasable' => true],
    20 => ['in_stock' => false, 'purchasable' => true], // OOS but checkout allowed
    40 => ['in_stock' => false, 'purchasable' => false],
    60 => ['in_stock' => true, 'purchasable' => true],
    70 => ['in_stock' => true, 'purchasable' => true],
];
$policyIds = [10, 20, 40, 60, 70, 99];
$assert(
    numinix_seekmodo_catalog_apply_stock_policy_with_state($policyIds, $state, 'demote_unpurchasable') === [10, 20, 60, 70, 40, 99],
    'demote_unpurchasable keeps purchasable backorders ahead of unpurchasable/missing ids'
);
$assert(
    numinix_seekmodo_catalog_apply_stock_policy_with_state($policyIds, $state, 'demote_all_oos') === [10, 60, 70, 20, 40, 99],
    'demote_all_oos demotes every out-of-stock row even when checkout is allowed'
);
$assert(
    numinix_seekmodo_catalog_apply_stock_policy_with_state($policyIds, $state, 'exclude_unpurchasable') === [10, 20, 60, 70],
    'exclude_unpurchasable removes unpurchasable and missing rows'
);
$assert(
    numinix_seekmodo_catalog_apply_stock_policy_with_state($policyIds, $state, 'exclude_all_oos') === [10, 60, 70],
    'exclude_all_oos removes all out-of-stock rows'
);
$assert(
    numinix_seekmodo_catalog_apply_stock_policy_with_state([10, 20, 20, 0, 40], $state, 'off') === [10, 20, 40],
    'off preserves normalized gateway order without stock filtering'
);
$assert(
    numinix_seekmodo_stock_policy_normalize('bogus') === 'demote_unpurchasable',
    'invalid stored stock policy falls back to the Connect default'
);
$assert(
    numinix_seekmodo_stock_policy_current() === 'exclude_all_oos',
    'stock policy is read locally from NUMINIX_SEEKMODO_UI_CONFIG'
);

$GLOBALS['sm_stock_override'] = [70 => 2];
$db = new SmStockFakeDb();
$liveState = numinix_seekmodo_catalog_live_stock_state_for_ids([10, 20, 40, 50, 60, 70, 99]);
$assert(
    ($liveState[10]['in_stock'] ?? null) === true && ($liveState[10]['purchasable'] ?? null) === true,
    'qty-positive normal product is live in-stock and purchasable'
);
$assert(
    ($liveState[20]['in_stock'] ?? null) === false && ($liveState[20]['purchasable'] ?? null) === true,
    'qty-zero product remains purchasable when STOCK_ALLOW_CHECKOUT is true'
);
$assert(
    ($liveState[40]['in_stock'] ?? null) === false && ($liveState[40]['purchasable'] ?? null) === false,
    'product type disallowing cart is unpurchasable and forced out of stock like index docs'
);
$assert(
    ($liveState[50]['in_stock'] ?? null) === false && ($liveState[50]['purchasable'] ?? null) === false,
    'call-for-price product is unpurchasable and forced out of stock like index docs'
);
$assert(
    ($liveState[70]['in_stock'] ?? null) === true && ($liveState[70]['purchasable'] ?? null) === true,
    'zen_get_products_stock refines qty-zero parent/attribute rows'
);
$assert(
    ($liveState[99]['in_stock'] ?? null) === false && ($liveState[99]['purchasable'] ?? null) === false,
    'missing catalog rows are neither in-stock nor purchasable'
);
$stockSql = implode("\n", $db->queries);
$assert(
    strpos($stockSql, 'pt.allow_add_to_cart') !== false && strpos($stockSql, 'LEFT JOIN product_types') !== false,
    'live stock state bulk query joins product type cart policy'
);
$assert(
    strpos($stockSql, 'products_description') === false,
    'live stock state query does not hydrate catalog descriptions'
);

$assert(
    numinix_seekmodo_catalog_apply_stock_policy_to_ids([10, 20, 40, 60, 70], 'demote_unpurchasable') === [10, 20, 60, 70, 40],
    'DB-backed demote_unpurchasable uses live purchasability'
);
$assert(
    numinix_seekmodo_catalog_apply_stock_policy_to_ids([10, 20, 40, 60, 70], 'demote_all_oos') === [10, 60, 70, 20, 40],
    'DB-backed demote_all_oos uses live stock rather than checkout permission'
);
$assert(
    numinix_seekmodo_catalog_apply_stock_policy_to_ids([10, 20, 40, 60, 70], 'exclude_unpurchasable') === [10, 20, 60, 70],
    'DB-backed exclude_unpurchasable filters cart-disallowed rows'
);
$assert(
    numinix_seekmodo_catalog_apply_stock_policy_to_ids([10, 20, 40, 60, 70], 'exclude_all_oos') === [10, 60, 70],
    'DB-backed exclude_all_oos filters all out-of-stock rows'
);
$assert(
    numinix_seekmodo_catalog_apply_stock_policy_to_ids([10, 20, 40, 60, 70]) === [10, 60, 70],
    'default local UI config policy is honored when no explicit policy is passed'
);

$src = (string) file_get_contents($lib);
$fnPos = strpos($src, 'function numinix_seekmodo_catalog_partition_product_ids_live_stock');
$assert($fnPos !== false, 'partition_product_ids_live_stock still defined');
$after = $fnPos === false ? '' : substr($src, $fnPos, 1200);
$assert(
    strpos($after, 'numinix_seekmodo_catalog_docs_for_ids') === false,
    'legacy partition no longer calls docs_for_ids'
);
$assert(
    strpos($after, 'numinix_seekmodo_catalog_live_stock_flags_for_ids') !== false,
    'legacy partition uses slim live_stock_flags helper'
);

$obs = $best . '/catalog/includes/classes/observers/NuminixSeekmodoObserver.php';
$obsSrc = is_file($obs) ? (string) file_get_contents($obs) : '';
$assert(
    strpos($obsSrc, 'numinix_seekmodo_catalog_apply_stock_policy_to_ids') !== false,
    'observer applies merchant stock policy to SERP ids'
);
$assert(
    strpos($obsSrc, "'exclude_unpurchasable'") !== false && strpos($obsSrc, "'exclude_all_oos'") !== false,
    'observer recognizes exclude stock policies'
);

$suggest = $best . '/catalog/numinix_seekmodo_suggest.php';
$suggestSrc = is_file($suggest) ? (string) file_get_contents($suggest) : '';
$assert(
    strpos($suggestSrc, 'numinix_seekmodo_catalog_apply_stock_policy_to_ids') !== false,
    'browser-direct suggest stock-order route applies merchant stock policy'
);

$typeahead = $best . '/catalog/includes/functions/numinix_seekmodo_typeahead_lib.php';
$typeaheadSrc = is_file($typeahead) ? (string) file_get_contents($typeahead) : '';
$assert(
    substr_count($typeaheadSrc, 'numinix_seekmodo_catalog_apply_stock_policy_to_typeahead_items') >= 2,
    'both connector typeahead conversion paths apply merchant stock policy'
);

$suggestObserver = $best . '/catalog/includes/classes/observers/NuminixSeekmodoSuggestObserver.php';
$suggestObserverSrc = is_file($suggestObserver) ? (string) file_get_contents($suggestObserver) : '';
$assert(
    strpos($suggestObserverSrc, 'hideMissing') !== false && strpos($suggestObserverSrc, "style.display") !== false,
    'browser-direct suggest hides rows omitted by exclude stock policies'
);

$searchLib = $best . '/catalog/includes/functions/numinix_seekmodo_search_lib.php';
$searchLibSrc = is_file($searchLib) ? (string) file_get_contents($searchLib) : '';
$assert(
    strpos($searchLibSrc, "'stock_policy'") !== false
        && strpos($searchLibSrc, 'numinix_seekmodo_stock_policy_current()') !== false,
    'server-side search sends the local stock policy as a request-level override'
);
$assert(
    strpos($searchLibSrc, 'sm_search_v5:') !== false && strpos($searchLibSrc, "'stock' =>") !== false,
    'search response cache key varies by local stock policy'
);

if ($errors !== []) {
    fwrite(STDERR, 'FAIL: ' . count($errors) . " assertion(s) against {$ver}\n");
    exit(1);
}
fwrite(STDOUT, "OK: {$passed} assertion(s) against {$ver}\n");
exit(0);
