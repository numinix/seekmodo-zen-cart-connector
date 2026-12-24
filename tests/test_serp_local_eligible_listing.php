<?php
/**
 * RED-1924 regression coverage: a hand-patched storefront's FIELD-ranked
 * numeric products_id IN (...) listing SQL is the authoritative local
 * result query. The observer must preserve its WHERE/count, treat legacy 20a
 * pagination as relevance, avoid reusing FIELD() as a shopper sort, and
 * add deterministic products_id tie-breakers to column sorts.
 *
 *     php tests/test_serp_local_eligible_listing.php
 */
declare(strict_types=1);

$errors = [];
$passed = 0;

function assertEq(string $label, $expected, $actual): void
{
    global $errors, $passed;
    if ($expected === $actual) {
        $passed++;
        echo "  PASS {$label}\n";
        return;
    }
    $errors[] = "  FAIL {$label}: expected " . var_export($expected, true)
        . ", got " . var_export($actual, true);
    echo end($errors) . "\n";
}

function assertTruthy(string $label, bool $cond): void
{
    global $errors, $passed;
    if ($cond) {
        $passed++;
        echo "  PASS {$label}\n";
        return;
    }
    $errors[] = "  FAIL {$label}";
    echo "  FAIL {$label}\n";
}

function resetSortState(): void
{
    unset(
        $GLOBALS['numinix_seekmodo_shopper_sort_captured'],
        $GLOBALS['numinix_seekmodo_shopper_sort'],
        $GLOBALS['numinix_seekmodo_native_listing_order']
    );
    $_GET = [];
    $_SERVER['QUERY_STRING'] = '';
    $_SERVER['REQUEST_URI'] = '/';
}

$trees = glob(__DIR__ . '/../zc_plugins/Seekmodo/v*', GLOB_ONLYDIR) ?: [];
usort($trees, static function (string $a, string $b): int {
    return version_compare(ltrim(basename($a), 'v'), ltrim(basename($b), 'v'));
});
$tree = end($trees);
assertTruthy('locates current Seekmodo plugin tree', is_string($tree) && $tree !== '');
if (!is_string($tree) || $tree === '') {
    exit(1);
}

if (!class_exists('base', false)) {
    class base
    {
        public function attach($observer, array $eventIds): void
        {
        }
    }
}

require_once $tree . '/catalog/includes/functions/numinix_seekmodo_search_lib.php';
require_once $tree . '/catalog/includes/functions/numinix_seekmodo_enhanced_native_lib.php';
require_once $tree . '/catalog/includes/classes/observers/NuminixSeekmodoObserver.php';

// --- RED's paginated relevance sentinel -----------------------------------
assertEq(
    '20a is relevance',
    true,
    _numinix_seekmodo_is_relevance_sort_value('20a')
);

// --- A captured FIELD() order is relevance, not a shopper column sort -----
resetSortState();
$_SERVER['QUERY_STRING'] = 'keyword=repp70&sort=2d';
$_SERVER['REQUEST_URI'] = '/index.php?keyword=repp70&sort=2d';
$_GET = ['keyword' => 'repp70', 'sort' => '2d'];
_numinix_seekmodo_remember_shopper_sort_from_request(true);
_numinix_seekmodo_capture_native_listing_order(
    'SELECT p.products_id FROM products p WHERE p.products_id IN (42,17,88) ORDER BY FIELD(p.products_id, 42,17,88), pd.products_name'
);
$orderSql = _numinix_seekmodo_listing_order_sql([42, 17, 88]);
assertTruthy(
    'FIELD order rejected for explicit sort',
    stripos($orderSql, 'FIELD(') === false
);
assertTruthy(
    'explicit 2d falls back to mapped name sort',
    stripos($orderSql, 'pd.products_name DESC') !== false
);
assertTruthy(
    'mapped name sort has products_id tie-breaker',
    substr(rtrim($orderSql), -strlen('p.products_id ASC')) === 'p.products_id ASC'
);
$_GET = ['sortby' => '4'];
$enSortSql = numinix_seekmodo_enhanced_native_listing_order_sql();
assertTruthy(
    'enhanced-native price sort has products_id tie-breaker',
    stripos($enSortSql, 'p.products_price_sorter ASC') !== false
        && substr(rtrim($enSortSql), -strlen('p.products_id ASC')) === 'p.products_id ASC'
);
unset($_GET['sortby']);
assertTruthy(
    'enhanced-native popularity order has products_id tie-breaker',
    substr(rtrim(numinix_seekmodo_enhanced_native_order_sql()), -strlen('p.products_id ASC')) === 'p.products_id ASC'
);

// --- Numeric local-list extraction ----------------------------------------
$localSql = 'SELECT p.products_id, pd.products_name'
    . ' FROM products p'
    . ' INNER JOIN products_description pd ON pd.products_id = p.products_id'
    . ' INNER JOIN products_to_categories p2c ON p.products_id = p2c.products_id'
    . ' INNER JOIN categories c ON c.categories_id = p2c.categories_id'
    . ' WHERE p.products_status = 1'
    . ' AND c.categories_status = 1'
    . ' AND p.products_id IN (42, 17,'
    . "\n"
    . '88) ORDER BY FIELD(p.products_id, 42,17,88), pd.products_name';
assertEq(
    'extracts ordered local ids',
    [42, 17, 88],
    _numinix_seekmodo_extract_listing_product_ids($localSql)
);
assertEq(
    'does not extract NOT IN ids',
    [],
    _numinix_seekmodo_extract_listing_product_ids('SELECT * FROM products p WHERE p.products_id NOT IN (42,17)')
);
assertEq(
    'does not extract subquery ids',
    [],
    _numinix_seekmodo_extract_listing_product_ids('SELECT * FROM products p WHERE p.products_id IN (SELECT products_id FROM x)')
);
assertEq(
    'detects authoritative empty local result sql',
    true,
    _numinix_seekmodo_listing_sql_is_empty_result('SELECT p.products_id FROM products p WHERE 1=0')
);
assertEq(
    'FIELD-ranked numeric listing is authoritative',
    true,
    _numinix_seekmodo_local_listing_sql_is_authoritative($localSql, [42, 17, 88])
);
assertEq(
    'unranked numeric filter alone is not authoritative',
    false,
    _numinix_seekmodo_local_listing_sql_is_authoritative(
        'SELECT p.products_id FROM products p WHERE p.products_id IN (42,17,88) AND pd.products_name LIKE \'%repp%\' ORDER BY pd.products_name',
        [42, 17, 88]
    )
);
assertEq(
    'explicit local-listing marker is authoritative',
    true,
    _numinix_seekmodo_local_listing_sql_is_authoritative(
        'SELECT /* numinix_seekmodo_local_listing */ p.products_id FROM products p WHERE p.products_id IN (42,17,88) ORDER BY pd.products_name',
        [42, 17, 88]
    )
);

// --- ORDER replacement preserves WHERE and trailing LIMIT ------------------
$limitSql = $localSql . ' LIMIT 20, 20';
$replacement = _numinix_seekmodo_replace_listing_order_clause(
    $limitSql,
    ' ORDER BY pd.products_name DESC, p.products_id ASC'
);
assertTruthy('order replacement returned SQL', is_string($replacement));
if (is_string($replacement)) {
    assertTruthy(
        'replacement preserves eligibility where clause',
        strpos($replacement, 'c.categories_status = 1') !== false
    );
    assertTruthy(
        'replacement removes FIELD relevance order',
        stripos($replacement, 'FIELD(') === false
    );
    assertTruthy(
        'replacement keeps trailing limit after order',
        preg_match('/products_id ASC\s+LIMIT 20, 20$/i', $replacement) === 1
    );
}

// --- Observer adoption: relevance leaves local SQL/count untouched ---------
resetSortState();
$_SERVER['QUERY_STRING'] = 'keyword=repp70';
$_SERVER['REQUEST_URI'] = '/index.php?keyword=repp70';
$_GET = ['keyword' => 'repp70'];
_numinix_seekmodo_remember_shopper_sort_from_request(true);
_numinix_seekmodo_capture_native_listing_order($localSql);

$GLOBALS['listing_sql'] = $localSql;
$result = new stdClass();
$result->sql_query = $localSql . ' LIMIT 20, 20';
$result->number_of_rows = 34;
$result->number_of_pages = 2;
$result->current_page_number = 2;

$observer = new NuminixSeekmodoObserver();
$adopt = new ReflectionMethod(NuminixSeekmodoObserver::class, 'adoptLocalIdListingSql');
$adopt->setAccessible(true);
$adopt->invoke($observer, $result, $localSql, [42, 17, 88]);

assertEq('relevance preserves global listing sql', $localSql, $GLOBALS['listing_sql']);
assertEq('relevance preserves limited result sql', $localSql . ' LIMIT 20, 20', $result->sql_query);
assertEq('relevance preserves local count', 34, $result->number_of_rows);
assertEq('relevance is exposed for later link building', 'relevance', $_GET['sort'] ?? null);

// --- Observer adoption: explicit column sort only replaces ORDER BY --------
resetSortState();
$_SERVER['QUERY_STRING'] = 'keyword=repp70&sort=2d&page=2';
$_SERVER['REQUEST_URI'] = '/index.php?keyword=repp70&sort=2d&page=2';
$_GET = ['keyword' => 'repp70', 'sort' => '2d', 'page' => '2'];
_numinix_seekmodo_remember_shopper_sort_from_request(true);
_numinix_seekmodo_capture_native_listing_order($localSql);

$GLOBALS['listing_sql'] = $localSql;
$result = new stdClass();
$result->sql_query = $localSql . ' LIMIT 20, 20';
$result->number_of_rows = 34;
$result->number_of_pages = 2;
$result->current_page_number = 2;
$adopt->invoke($observer, $result, $localSql, [42, 17, 88]);

assertTruthy(
    'explicit sort replaces global FIELD order',
    stripos((string) $GLOBALS['listing_sql'], 'FIELD(') === false
);
assertTruthy(
    'explicit sort uses deterministic name ordering',
    preg_match('/ORDER BY pd\.products_name DESC, p\.products_id ASC/i', (string) $GLOBALS['listing_sql']) === 1
);
assertTruthy(
    'explicit sort preserves eligibility predicates',
    strpos((string) $GLOBALS['listing_sql'], 'c.categories_status = 1') !== false
);
assertEq('explicit sort preserves local count', 34, $result->number_of_rows);
assertTruthy(
    'explicit sort preserves result-page LIMIT',
    preg_match('/products_id ASC\s+LIMIT 20, 20$/i', (string) $result->sql_query) === 1
);

// --- sortby dropdown selection wins over the relevance early return -------
resetSortState();
$_SERVER['QUERY_STRING'] = 'keyword=repp70&sortby=4';
$_SERVER['REQUEST_URI'] = '/index.php?keyword=repp70&sortby=4';
$_GET = ['keyword' => 'repp70', 'sortby' => '4'];
_numinix_seekmodo_remember_shopper_sort_from_request(true);
_numinix_seekmodo_capture_native_listing_order($localSql);
$GLOBALS['listing_sql'] = $localSql;
$result = new stdClass();
$result->sql_query = $localSql . ' LIMIT 0, 20';
$result->number_of_rows = 34;
$adopt->invoke($observer, $result, $localSql, [42, 17, 88]);
assertTruthy(
    'sortby price choice rewrites adopted relevance SQL',
    preg_match('/ORDER BY p\.products_price_sorter ASC, pd\.products_name ASC, p\.products_id ASC/i', (string) $GLOBALS['listing_sql']) === 1
);
assertEq('sortby price choice preserves local count', 34, $result->number_of_rows);

resetSortState();
$_SERVER['QUERY_STRING'] = 'keyword=repp70&sort=relevance&sortby=4&page=2';
$_SERVER['REQUEST_URI'] = '/index.php?keyword=repp70&sort=relevance&sortby=4&page=2';
$_GET = ['keyword' => 'repp70', 'sort' => 'relevance', 'sortby' => '4', 'page' => '2'];
_numinix_seekmodo_remember_shopper_sort_from_request(true);
_numinix_seekmodo_capture_native_listing_order($localSql);
$GLOBALS['listing_sql'] = $localSql;
$result = new stdClass();
$result->sql_query = $localSql . ' LIMIT 20, 20';
$result->number_of_rows = 34;
$adopt->invoke($observer, $result, $localSql, [42, 17, 88]);
assertTruthy(
    'sortby beats paginated relevance sentinel',
    stripos((string) $GLOBALS['listing_sql'], 'p.products_price_sorter ASC') !== false
);

resetSortState();
$_SERVER['QUERY_STRING'] = 'keyword=repp70&sortby=relevance';
$_SERVER['REQUEST_URI'] = '/index.php?keyword=repp70&sortby=relevance';
$_GET = ['keyword' => 'repp70', 'sortby' => 'relevance'];
_numinix_seekmodo_remember_shopper_sort_from_request(true);
_numinix_seekmodo_capture_native_listing_order($localSql);
$GLOBALS['listing_sql'] = $localSql;
$result = new stdClass();
$result->sql_query = $localSql . ' LIMIT 0, 20';
$result->number_of_rows = 34;
$adopt->invoke($observer, $result, $localSql, [42, 17, 88]);
assertEq('sortby relevance keeps local relevance sql', $localSql, $GLOBALS['listing_sql']);

// --- Full NOTIFY_SEARCH_RESULTS path adopts the local SQL before gateway ---
resetSortState();
$_SERVER['QUERY_STRING'] = 'keyword=repp70&sort=20a&page=2';
$_SERVER['REQUEST_URI'] = '/index.php?keyword=repp70&sort=20a&page=2';
$_GET = ['keyword' => 'repp70', 'sort' => '20a', 'page' => '2'];
$listingParam = $localSql;
$GLOBALS['listing_sql'] = $localSql;
$result = new stdClass();
$result->sql_query = $localSql . ' LIMIT 20, 20';
$result->number_of_rows = 34;
$result->number_of_pages = 2;
$result->current_page_number = 2;
$onSearchResults = new ReflectionMethod(NuminixSeekmodoObserver::class, 'onSearchResults');
$onSearchResults->setAccessible(true);
$onSearchResults->invokeArgs($observer, [&$listingParam, 'repp70', &$result]);
assertEq('full observer path keeps 20a page on local relevance sql', $localSql, $GLOBALS['listing_sql']);
assertEq('full observer path keeps local count for 20a', 34, $result->number_of_rows);

// --- A zero-result local intersection is not refilled by the gateway ------
$emptySql = 'SELECT DISTINCT p.products_id FROM products p WHERE 1=0';
$GLOBALS['listing_sql'] = $emptySql;
$GLOBALS['es_products_id_2'] = ['total' => 43, 'products' => [42, 17, 88]];
$result = new stdClass();
$result->sql_query = $emptySql . ' LIMIT 0, 20';
$result->number_of_rows = 0;
$result->number_of_pages = 1;
$result->current_page_number = 1;
$adopt->invoke($observer, $result, $emptySql, []);
assertEq('empty local sql remains authoritative', $emptySql, $GLOBALS['listing_sql']);
assertEq('empty local count is preserved', 0, $result->number_of_rows);
assertEq('empty local result syncs legacy total', 0, $GLOBALS['es_products_id_2']['total'] ?? null);
assertEq('empty local result syncs legacy products', [], $GLOBALS['es_products_id_2']['products'] ?? null);
unset($GLOBALS['es_products_id_2']);

// --- End-of-header hook marks relevance after Zen Cart's injection ---------
// The beacon itself is footer output: header hooks run before the doctype.
$observerSource = file_get_contents($tree . '/catalog/includes/classes/observers/NuminixSeekmodoObserver.php');
$serpRenderedPos = is_string($observerSource)
    ? strpos($observerSource, 'private function onSerpRendered')
    : false;
$serpRenderedBody = is_string($observerSource) && $serpRenderedPos !== false
    ? substr($observerSource, $serpRenderedPos, 1800)
    : '';
$footerCasePos = is_string($observerSource)
    ? strpos($observerSource, "case 'NOTIFY_FOOTER_END':")
    : false;
$footerCaseBody = is_string($observerSource) && $footerCasePos !== false
    ? substr($observerSource, $footerCasePos, 180)
    : '';
assertTruthy(
    'HEADER_END handler marks relevance without printing the beacon',
    $serpRenderedPos !== false
        && strpos($serpRenderedBody, '_numinix_seekmodo_mark_serp_relevance_sort();') !== false
        && strpos($serpRenderedBody, '$this->emitSerpClickBeacon();') === false
);
assertTruthy(
    'FOOTER_END handler emits the beacon after the template head',
    $footerCasePos !== false
        && strpos($footerCaseBody, '$this->emitSerpClickBeacon();') !== false
);

echo "\n";
if ($errors !== []) {
    echo 'test_serp_local_eligible_listing: ' . count($errors) . " failure(s), {$passed} passed.\n";
    exit(1);
}
echo "test_serp_local_eligible_listing: {$passed} assertion(s) passed.\n";
exit(0);
