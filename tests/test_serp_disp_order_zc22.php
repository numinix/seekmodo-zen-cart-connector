<?php
/**
 * Zen Cart 2.2.x SERP display-order regressions.
 *
 * The 2.2 search template submits the shopper's choice as disp_order.
 * A connector-supplied result set must honor non-default choices instead of
 * staying locked to ORDER BY FIELD relevance, while the default/reset choice
 * remains relevance-ranked.
 */
declare(strict_types=1);

if (!defined('PRODUCT_LISTING_DEFAULT_SORT_ORDER')) {
    // Stock Zen Cart treats blank (and legacy two-character values such as
    // "2a") as disp_order default 8 in listing_display_order.php.
    define('PRODUCT_LISTING_DEFAULT_SORT_ORDER', '');
}

$root = dirname(__DIR__);
$seekmodoTrees = glob($root . '/zc_plugins/Seekmodo/v*', GLOB_ONLYDIR) ?: [];
usort($seekmodoTrees, static function (string $a, string $b): int {
    return version_compare(ltrim(basename($a), 'v'), ltrim(basename($b), 'v'));
});
$seekmodoTree = end($seekmodoTrees);
if (!is_string($seekmodoTree) || $seekmodoTree === '') {
    fwrite(STDERR, "FAIL: no Seekmodo plugin tree found\n");
    exit(1);
}
require_once $seekmodoTree . '/catalog/includes/functions/numinix_seekmodo_search_lib.php';
require_once $seekmodoTree . '/catalog/includes/functions/numinix_seekmodo_enhanced_native_lib.php';

$ids = [42, 17, 88];
$failures = 0;

function assert_contains(string $haystack, string $needle, string $label): void
{
    global $failures;
    if (strpos($haystack, $needle) === false) {
        fwrite(STDERR, "FAIL: $label\n  expected to contain: $needle\n  got: $haystack\n");
        $failures++;
        return;
    }
    echo "OK: $label\n";
}

function assert_not_contains(string $haystack, string $needle, string $label): void
{
    global $failures;
    if (strpos($haystack, $needle) !== false) {
        fwrite(STDERR, "FAIL: $label\n  expected NOT to contain: $needle\n  got: $haystack\n");
        $failures++;
        return;
    }
    echo "OK: $label\n";
}

function assert_same($expected, $actual, string $label): void
{
    global $failures;
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL: $label\n  expected: " . var_export($expected, true)
            . "\n  actual: " . var_export($actual, true) . "\n");
        $failures++;
        return;
    }
    echo "OK: $label\n";
}

function reset_disp_order_state(): void
{
    unset(
        $GLOBALS['numinix_seekmodo_shopper_sort_captured'],
        $GLOBALS['numinix_seekmodo_shopper_sort'],
        $GLOBALS['numinix_seekmodo_native_listing_order']
    );
    $_GET = [];
    $_SERVER['QUERY_STRING'] = '';
    $_SERVER['REQUEST_URI'] = '/index.php?main_page=advanced_search_result';
}

function set_disp_order_request(string $query, array $get): void
{
    reset_disp_order_state();
    $_SERVER['QUERY_STRING'] = $query;
    $_SERVER['REQUEST_URI'] = '/index.php?' . $query;
    $_GET = $get;
    _numinix_seekmodo_remember_shopper_sort_from_request(true);
}

assert_same(8, _numinix_seekmodo_zc_disp_order_default(), 'blank legacy default maps to Zen Cart recommended choice 8');

// No display-order choice: relevance ranking stays intact.
set_disp_order_request('keyword=dvd', ['keyword' => 'dvd']);
_numinix_seekmodo_capture_native_listing_order(
    'SELECT p.products_id FROM products p ORDER BY p.products_sort_order, pd.products_name'
);
$sql = _numinix_seekmodo_listing_order_sql($ids);
assert_contains($sql, 'ORDER BY FIELD(p.products_id, 42,17,88)', 'missing disp_order keeps FIELD relevance');

// Every non-default stock Zen Cart 2.2 dropdown choice is honored.
$cases = [
    '1' => 'ORDER BY pd.products_name ASC',
    '2' => 'ORDER BY pd.products_name DESC',
    '3' => 'ORDER BY p.products_price_sorter ASC, pd.products_name ASC',
    '4' => 'ORDER BY p.products_price_sorter DESC, pd.products_name ASC',
    '5' => 'ORDER BY p.products_model ASC, pd.products_name ASC',
    '6' => 'ORDER BY p.products_date_added DESC, pd.products_name ASC',
    '7' => 'ORDER BY p.products_date_added ASC, pd.products_name ASC',
];
foreach ($cases as $choice => $expected) {
    set_disp_order_request(
        'keyword=dvd&disp_order=' . $choice,
        ['keyword' => 'dvd', 'disp_order' => $choice]
    );
    $sql = _numinix_seekmodo_listing_order_sql($ids);
    assert_contains($sql, $expected, 'disp_order=' . $choice . ' uses Zen Cart ordering');
    assert_not_contains($sql, 'ORDER BY FIELD(', 'disp_order=' . $choice . ' leaves relevance ordering');
    assert_contains($sql, 'p.products_id ASC', 'disp_order=' . $choice . ' has a deterministic tie-breaker');
}

// Choosing the default itself is the relevance/default state, not a column sort.
set_disp_order_request('keyword=dvd&disp_order=8', ['keyword' => 'dvd', 'disp_order' => '8']);
$sql = _numinix_seekmodo_listing_order_sql($ids);
assert_contains($sql, 'ORDER BY FIELD(p.products_id, 42,17,88)', 'disp_order equal to store default keeps relevance');

// A choice that matches a non-blank store default is still the shopper's choice.
foreach ($cases as $choice => $expected) {
    set_disp_order_request('keyword=dvd&disp_order=' . $choice, ['keyword' => 'dvd', 'disp_order' => $choice]);
    $GLOBALS['disp_order_default'] = $choice;
    assert_contains(_numinix_seekmodo_listing_order_sql($ids), $expected, 'disp_order=' . $choice . ' is honored when it is the store default');
}
set_disp_order_request('keyword=dvd&disp_order=8', ['keyword' => 'dvd', 'disp_order' => '8']);
$GLOBALS['disp_order_default'] = '3';
assert_contains(_numinix_seekmodo_listing_order_sql($ids), 'ORDER BY p.products_sort_order ASC', 'disp_order=8 is honored when the store default is 3');
unset($GLOBALS['disp_order_default']);

// Zen Cart treats zero as reset/default.
set_disp_order_request('keyword=dvd&disp_order=0', ['keyword' => 'dvd', 'disp_order' => '0']);
$sql = _numinix_seekmodo_listing_order_sql($ids);
assert_contains($sql, 'ORDER BY FIELD(p.products_id, 42,17,88)', 'disp_order=0 reset keeps relevance');

// Invalid numeric input follows core's default branch rather than relevance.
set_disp_order_request('keyword=dvd&disp_order=99', ['keyword' => 'dvd', 'disp_order' => '99']);
$sql = _numinix_seekmodo_listing_order_sql($ids);
assert_contains($sql, 'ORDER BY p.products_sort_order ASC, pd.products_name ASC', 'invalid disp_order uses core products_sort_order fallback');

// Hostile array input is ignored without an Array-to-string warning.
set_disp_order_request('keyword=dvd', ['keyword' => 'dvd', 'disp_order' => ['3']]);
$sql = _numinix_seekmodo_listing_order_sql($ids);
assert_contains($sql, 'ORDER BY FIELD(p.products_id, 42,17,88)', 'array disp_order probe is ignored safely');

// Zen Cart gives disp_order precedence over a stale legacy sort parameter.
set_disp_order_request(
    'keyword=dvd&disp_order=4&sort=relevance',
    ['keyword' => 'dvd', 'disp_order' => '4', 'sort' => 'relevance']
);
$sql = _numinix_seekmodo_listing_order_sql($ids);
assert_contains($sql, 'ORDER BY p.products_price_sorter DESC, pd.products_name ASC', 'disp_order wins over sort=relevance');

set_disp_order_request(
    'keyword=dvd&disp_order=2&sort=3d',
    ['keyword' => 'dvd', 'disp_order' => '2', 'sort' => '3d']
);
$sql = _numinix_seekmodo_listing_order_sql($ids);
assert_contains($sql, 'ORDER BY pd.products_name DESC', 'disp_order wins over legacy column sort');

// The captured core ORDER BY is preferred, preserving template/core notifier
// customizations; the fixed map is only a fallback.
set_disp_order_request('keyword=dvd&disp_order=3', ['keyword' => 'dvd', 'disp_order' => '3']);
_numinix_seekmodo_capture_native_listing_order(
    'SELECT p.products_id FROM products p ORDER BY p.products_price_sorter, pd.products_name'
);
$sql = _numinix_seekmodo_listing_order_sql($ids);
assert_contains($sql, 'ORDER BY p.products_price_sorter, pd.products_name', 'disp_order reuses captured core ORDER BY');

// An intentional display order prevents the relevance marker from mutating $_GET.
set_disp_order_request('keyword=dvd&disp_order=3', ['keyword' => 'dvd', 'disp_order' => '3']);
_numinix_seekmodo_mark_serp_relevance_sort();
assert_same(null, $_GET['sort'] ?? null, 'explicit disp_order blocks sort=relevance marking');

// Default/reset display order still allows the relevance marker.
set_disp_order_request('keyword=dvd&disp_order=8', ['keyword' => 'dvd', 'disp_order' => '8']);
_numinix_seekmodo_mark_serp_relevance_sort();
assert_same('relevance', $_GET['sort'] ?? null, 'default disp_order permits sort=relevance marking');

// Enhanced Native uses the same shopper-selected ordering rather than its
// popularity ranking.
set_disp_order_request('keyword=dvd&disp_order=4', ['keyword' => 'dvd', 'disp_order' => '4']);
$sql = numinix_seekmodo_enhanced_native_listing_order_sql();
assert_contains($sql, 'ORDER BY p.products_price_sorter DESC, pd.products_name ASC', 'Enhanced Native honors disp_order=4');
assert_not_contains($sql, 'products_ordered DESC', 'Enhanced Native disp_order does not fall back to popularity');

set_disp_order_request('keyword=dvd', ['keyword' => 'dvd']);
$sql = numinix_seekmodo_enhanced_native_listing_order_sql();
assert_contains($sql, 'products_ordered DESC', 'Enhanced Native keeps popularity ranking without a shopper order');

if ($failures > 0) {
    exit(1);
}
echo "All assertions passed.\n";
