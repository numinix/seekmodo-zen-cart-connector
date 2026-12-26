<?php
/**
 * SM-270: banners, result filters and the no-results message on the search
 * results page. Drives the observer the way Zen Cart's search_result header
 * and page do, with a fake gateway.
 *
 *     php tests/test_serp_display.php
 */
declare(strict_types=1);

error_reporting(E_ALL);
set_error_handler(static function (int $no, string $msg, string $file, int $line): bool {
    throw new ErrorException($msg, 0, $no, $file, $line);
});

$errors = [];
$passed = 0;
function check(string $label, bool $ok): void
{
    global $errors, $passed;
    if ($ok) {
        $passed++;
        echo "  PASS {$label}\n";
        return;
    }
    $errors[] = $label;
    echo "  FAIL {$label}\n";
}

$cacheRoot = sys_get_temp_dir() . '/sm270_' . bin2hex(random_bytes(6));
mkdir($cacheRoot);
define('DIR_FS_SQL_CACHE', $cacheRoot);
define('IS_ADMIN_FLAG', false);
define('MAX_DISPLAY_PRODUCTS_LISTING', 20);
define('TABLE_PRODUCTS', 'products');
define('TABLE_MANUFACTURERS', 'manufacturers');
define('TABLE_SPECIALS', 'specials');
define('TABLE_PRODUCTS_DESCRIPTION', 'products_description');

class base
{
    public function attach($observer, array $eventIds): void
    {
    }
}

// --- Fake connector client -------------------------------------------------
function numinix_seekmodo_enabled(): bool
{
    return $GLOBALS['mode'] !== 'off';
}
function numinix_seekmodo_effective_mode(): string
{
    return $GLOBALS['mode'];
}
function numinix_seekmodo_tenant_id(): string
{
    return 'tenant-test';
}
function numinix_seekmodo_search(array $payload): ?array
{
    $GLOBALS['sent'][] = $payload;
    return ($GLOBALS['gateway'])($payload);
}
function numinix_seekmodo_enhanced_native_count(string $q): int
{
    return $GLOBALS['enhanced_native'];
}
function numinix_seekmodo_build_enhanced_native_listing_sql(string $q): ?string
{
    return 'SELECT enhanced native';
}

/** The landing page's category, matched by name; and the lookup tool. */
function numinix_seekmodo_resolve_category_redirect(string $q): ?string
{
    return $q === 'wedding' || $q === 'hen party' ? 'https://shop.test/category' : null;
}
function numinix_seekmodo_client(): object
{
    return new class {
        public function callTool(string $name, array $args): ?array
        {
            $GLOBALS['lookups'][] = [$name, $args];
            return ['redirect' => $args['q'] === 'wedding' ? ['target_url' => 'https://shop.test/weddings-sale'] : null];
        }
    };
}
function numinix_seekmodo_issue_redirect(string $url): void
{
    $GLOBALS['sent_to'] = $url;
    throw new RuntimeException('the real one exits');
}

// --- Zen Cart functions, as in v2.1.0 ---------------------------------------
function zen_get_all_get_params($exclude = []): string
{
    $url = '';
    foreach ($_GET as $key => $value) {
        if (!in_array($key, array_merge($exclude, ['main_page', 'error', 'x', 'y', 'cmd'])) && !empty($value)) {
            $url .= rawurlencode(stripslashes((string) $key)) . '=' . rawurlencode(stripslashes((string) $value)) . '&';
        }
    }
    return $url;
}
function zen_href_link(string $page, string $params = '', string $connection = 'NONSSL'): string
{
    return str_replace('&', '&amp;', rtrim('https://shop.test/index.php?main_page=' . $page . '&' . $params, '&'));
}

$trees = glob(__DIR__ . '/../zc_plugins/Seekmodo/v*', GLOB_ONLYDIR) ?: [];
usort($trees, static function (string $a, string $b): int {
    return version_compare(ltrim(basename($a), 'v'), ltrim(basename($b), 'v'));
});
$catalog = end($trees) . '/catalog/includes/';
require_once $catalog . 'functions/numinix_seekmodo_search_lib.php';
require_once $catalog . 'functions/numinix_seekmodo_redirect_lib.php';
require_once $catalog . 'classes/observers/NuminixSeekmodoObserver.php';

const THEME = '<!DOCTYPE html><html><head><meta charset="utf-8"><link rel="stylesheet" href="theme.css"></head><body>'
    . '<!-- <div id="productListing"> --><h1>Results</h1>%s<div id="productListing">LIST</div></body></html>';

/**
 * One request for the results page.
 *
 * @return array{html:string, redirect:string, sql:string, rows:int}
 */
function visit(string $query, array $opts = []): array
{
    parse_str($query, $_GET);
    foreach ($_GET as $key => $value) {
        // init_sanitize.php
        if (is_array($value)) {
            return ['html' => '', 'redirect' => 'home', 'sql' => '', 'rows' => 0];
        }
        $_GET[$key] = str_replace($key === 'keyword' ? ['<', '>'] : ['<', '>', "'"], '', $value);
    }
    $_GET = ['main_page' => 'search_result'] + $_GET;
    $_SERVER['QUERY_STRING'] = $query;
    $_SERVER['REQUEST_URI'] = '/index.php?' . $query;
    unset(
        $GLOBALS['numinix_seekmodo_shopper_sort_captured'],
        $GLOBALS['numinix_seekmodo_shopper_sort'],
        $GLOBALS['numinix_seekmodo_native_listing_order'],
        $GLOBALS['numinix_seekmodo_serp_results_rewritten']
    );
    $GLOBALS['sent'] = [];
    $GLOBALS['listing_sql'] = 'SELECT native ORDER BY p.products_id';
    $GLOBALS['lookups'] = [];
    $GLOBALS['sent_to'] = '';
    $observer = new NuminixSeekmodoObserver();
    $none = null;
    $observer->update($observer, 'NOTIFY_HEADER_START_ADVANCED_SEARCH_RESULTS', $none);
    if ($GLOBALS['sent_to'] !== '') {
        return ['html' => '', 'redirect' => $GLOBALS['sent_to'], 'sql' => '', 'rows' => 0];
    }
    $result = new stdClass();
    $result->sql_query = $GLOBALS['listing_sql'];
    // MySQL counts arrive as strings.
    $result->number_of_rows = (string) ($opts['native'] ?? 0);
    $result->number_of_pages = 1;
    $sql = $GLOBALS['listing_sql'];
    $kw = (string) ($_GET['keyword'] ?? '');
    $observer->update($observer, 'NOTIFY_SEARCH_RESULTS', $sql, $kw, $result);
    if ($GLOBALS['sent_to'] !== '') {
        return ['html' => '', 'redirect' => $GLOBALS['sent_to'], 'sql' => '', 'rows' => 0];
    }
    $out = ['html' => '', 'redirect' => '', 'sql' => $GLOBALS['listing_sql'], 'rows' => 0];
    // Zen Cart 2.2.3 header_php.php; 2.1.0 has the same tests without the cast.
    if ((int) $result->number_of_rows === 0) {
        $out['redirect'] = 'search form';
        return $out;
    }
    if ((int) $result->number_of_rows === 1) {
        $out['redirect'] = 'product';
        return $out;
    }
    ob_start();
    $observer->update($observer, 'NOTIFY_HEADER_END_ADVANCED_SEARCH_RESULTS', $kw);
    $out['rows'] = (int) $result->number_of_rows;
    echo $opts['page'] ?? sprintf(THEME, $opts['theme'] ?? '');
    $page = 'search_result';
    $observer->update($observer, 'NOTIFY_FOOTER_END', $page);
    $out['html'] = (string) ob_get_clean();
    // The click beacon and sort script are not under test.
    $out['html'] = (string) preg_replace('~<script>\(function.*?</script>~s', '', $out['html']);
    return $out;
}

function resetCache(): void
{
    foreach (glob($GLOBALS['cacheRoot'] . '/numinix_seekmodo/*') ?: [] as $file) {
        unlink($file);
    }
}

/** Products by brand. Like the gateway, leaves a field's own filter out of its counts. */
function gatewayWith(array $display = [], array $banners = []): callable
{
    $display += [
        'no_results_html' => '<p>Call us and we will find it.</p>',
        'filters' => [['field' => 'brand', 'label' => 'Brand'], ['field' => 'attr.color', 'label' => 'Colour <b>']],
    ];
    return static function (array $payload) use ($display, $banners): array {
        $stock = $payload['q'] === 'nothing' ? [] : ['Acme' => [1, 2], "Levi's" => [3, 4, 5], 'Black_Decker, Inc' => [6]];
        $all = $stock;
        $picked = $payload['display_filters'] ?? [];
        if (isset($picked['attr.color'])) {
            $stock = [];
        }
        $counts = [];
        foreach ($stock as $brand => $ids) {
            $counts[] = ['value' => $brand, 'count' => count($ids)];
        }
        if (isset($picked['brand'])) {
            $stock = array_intersect_key($stock, array_flip($picked['brand']));
        }
        $hits = [];
        foreach ($stock as $brand => $ids) {
            foreach ($ids as $id) {
                $hits[] = ['document' => ['products_id' => $id, 'name' => 'Product']];
            }
        }
        return [
            'results' => [
                'found' => count($hits),
                'hits' => array_slice($hits, 0, $payload['per_page']),
                'facet_counts' => [
                    ['field_name' => 'brand', 'counts' => $counts],
                    ['field_name' => 'attr.color', 'counts' => $all === [] ? [] : [['value' => 'Red "x" <i>', 'count' => 1]]],
                    ['field_name' => 'in_stock', 'counts' => [['value' => 'true', 'count' => 5], ['value' => 'false', 'count' => 1]]],
                    ['field_name' => 'cost_price', 'counts' => [['value' => 'secret-cost', 'count' => 1]]],
                ],
            ],
            'meta' => ['display' => $display, 'banners' => $banners],
        ];
    };
}

$GLOBALS['cacheRoot'] = $cacheRoot;
$GLOBALS['enhanced_native'] = 0;
$GLOBALS['mode'] = 'enforce';
$banner = [['rule_id' => 1, 'html' => '<p>Sale today</p>', 'position' => 'sidebar']];

echo "Unfiltered search\n";
$GLOBALS['gateway'] = gatewayWith([], $banner);
$r = visit('keyword=shirt&sort=2a&page=3');
check('asks the gateway for display data', $GLOBALS['sent'][0]['with_display'] === true);
check('banner sits above the listing', strpos($r['html'], 'Sale today') < strpos($r['html'], '>LIST<') && strpos($r['html'], 'Sale today') !== false);
check('not placed inside a comment', strpos($r['html'], '<!-- <div id="productListing"> -->') !== false);
check('filter values show counts', strpos($r['html'], 'Acme</span> <span class="seekmodo-filters__count">(2)') !== false);
check('unconfigured facet is not shown', strpos($r['html'], 'secret-cost') === false);
check('labels and values are escaped', strpos($r['html'], 'Colour &lt;b&gt;') !== false && strpos($r['html'], 'Red &quot;x&quot; &lt;i&gt;') !== false);
check('link keeps the sort and returns to page 1', strpos($r['html'], 'keyword=shirt&amp;sort=2a&amp;smf_brand=Acme"') !== false);
check('styles come before the theme stylesheet', strpos($r['html'], 'seekmodo-display-css') < strpos($r['html'], 'theme.css'));

echo "Cached hit\n";
$again = visit('keyword=shirt&sort=2a&page=3');
check('no second gateway call', $GLOBALS['sent'] === []);
check('same banners and filters', $again['html'] === $r['html']);

echo "Several values in one group\n";
preg_match_all('/href="([^"]+)"/', $r['html'], $links);
$levis = html_entity_decode(array_values(array_filter($links[1], static function (string $l): bool {
    return strpos($l, 'Levi') !== false;
}))[0]);
$r = visit((string) parse_url($levis, PHP_URL_QUERY));
check('apostrophe survives Zen Cart sanitising', $GLOBALS['sent'][0]['display_filters'] === ['brand' => ["Levi's"]]);
check('filtered search did not reuse the unfiltered cache entry', strpos($r['sql'], 'IN (3,4,5)') !== false);
check('other values in the group stay available', strpos($r['html'], 'Acme</span> <span class="seekmodo-filters__count">(2)') !== false);
check('filtering is one search', count($GLOBALS['sent']) === 1);
$r = visit('keyword=shirt&smf_brand=Levi~27s,Black_Decker~2C%20Inc');
check('two values are one search', count($GLOBALS['sent']) === 1 && $GLOBALS['sent'][0]['display_filters'] === ['brand' => ['Black_Decker, Inc', "Levi's"]]);
check('both are listed', strpos($r['sql'], 'IN (3,4,5,6)') !== false);
check('both are marked selected', substr_count($r['html'], 'aria-current="true"') === 2);
check('clear link has no filters', preg_match('/seekmodo-filters__clear" href="[^"]*keyword=shirt[^"]*"/', $r['html'], $m) === 1 && strpos($m[0], 'smf_') === false);
visit('keyword=shirt&smf_brand=Black_Decker~2C%20Inc,Levi~27s');
check('value order does not matter to the cache', $GLOBALS['sent'] === []);
$r = visit('keyword=shirt&smf_brand=Black_Decker~2C%20Inc');
check('one filtered product does not jump to the product page', $r['redirect'] === '' && $r['rows'] === 1);

echo "Hostile and unknown filters\n";
$r = visit('keyword=shirt&smf_brand=' . rawurlencode('x`] || cost_price:>0 || brand:=[`y,a\\,Acme'));
check('values that could end the quoted string are dropped', $GLOBALS['sent'][0]['display_filters'] === ['brand' => ['Acme']]);
$r = visit('keyword=shirt&smf_brand=~60~5C');
check('escaped backtick is dropped too', $GLOBALS['sent'] === [] && strpos($r['sql'], 'IN (1,2,3,4,5,6)') !== false);
$r = visit('keyword=shirt&smf_brand=' . rawurlencode('~3Cscript~3Ealert(1)'));
check('markup in a value is escaped', strpos($r['html'], '<script>alert') === false && strpos($r['html'], '&lt;script&gt;alert(1)') !== false);
visit('keyword=shirt&smf_brand=' . implode(',', range(100, 400)));
check('at most 20 values are read', count($GLOBALS['sent'][0]['display_filters']['brand']) === 20);
visit('keyword=shirt&smf_cost_price=5');
check('unconfigured field is ignored', $GLOBALS['sent'] === []);
visit('keyword=boot&smf_brand=0');
check('zero is a value', $GLOBALS['sent'][0]['display_filters'] === ['brand' => ['0']]);
check('zero is written so that Zen Cart keeps it', _numinix_seekmodo_display_encode(['0']) === '~30');
$GLOBALS['gateway'] = gatewayWith(['filters' => [['field' => 'x"y', 'label' => 'Bad']]]);
$r = visit('keyword=hat');
check('malformed field name is ignored', strpos($r['html'], 'seekmodo-filters"') === false);

echo "Yes/no filter\n";
$GLOBALS['gateway'] = gatewayWith(['filters' => [['field' => 'in_stock', 'label' => 'In stock']]]);
$r = visit('keyword=sock&smf_in_stock=false');
check('shoppers read Yes and No', strpos($r['html'], 'Yes</span> <span class="seekmodo-filters__count">(5)') !== false && strpos($r['html'], 'In stock: No<') !== false);
check('the gateway still gets the indexed value', end($GLOBALS['sent'])['display_filters'] === ['in_stock' => ['false']]);

echo "Bookmarked filter before the fields are known\n";
resetCache();
$GLOBALS['gateway'] = gatewayWith();
$r = visit('keyword=shirt&smf_brand=Acme');
check('learns the fields, then filters', !isset($GLOBALS['sent'][0]['display_filters']) && $GLOBALS['sent'][1]['display_filters'] === ['brand' => ['Acme']]);
check('page is filtered', strpos($r['sql'], 'IN (1,2)') !== false);
$GLOBALS['gateway'] = gatewayWith(['filters' => [['field' => 'attr.color', 'label' => 'Colour']]]);
$r = visit('keyword=coat&smf_brand=Acme');
check('field removed by the merchant stops filtering', strpos($r['sql'], 'IN (1,2,3,4,5,6)') !== false);

echo "Theme filters from the registry\n";
resetCache();
$GLOBALS['gateway'] = gatewayWith();
visit('keyword=shirt');
visit('keyword=shirt&type=12');
check('?type=12 does not reuse the unfiltered entry', count($GLOBALS['sent']) === 1);
visit('keyword=shirt&type=12&smf_brand=Acme');
check('both filters apply', $GLOBALS['sent'][0]['filter_by'] === 'p_type:=[12]' && $GLOBALS['sent'][0]['display_filters'] === ['brand' => ['Acme']]);

echo "Filtered search with no matches\n";
$GLOBALS['enhanced_native'] = 7;
$r = visit('keyword=shirt&smf_attr_color=Red', ['native' => 9]);
check('dotted field works', $GLOBALS['sent'][0]['display_filters'] === ['attr.color' => ['Red']]);
check('lists no products', strpos($r['sql'], 'IN (0)') !== false && $r['rows'] === 0);
check('stays on the page with a way out', $r['redirect'] === '' && strpos($r['html'], 'seekmodo-filters__clear') !== false);
check('says why', strpos($r['html'], 'No products match the selected filters.') !== false);
check('merchant message is for searches that find nothing', strpos($r['html'], 'Call us') === false);

echo "Search with no results\n";
$r = visit('keyword=nothing');
check('Enhanced Native products: no message', strpos($r['html'], 'Call us') === false && $r['rows'] === 7);
$GLOBALS['enhanced_native'] = 0;
$r = visit('keyword=nothing', ['native' => 9]);
check('native products: page unchanged', $r['html'] === sprintf(THEME, '') && $r['rows'] === 9);
$r = visit('keyword=nothing');
check('nothing anywhere: message is shown', $r['redirect'] === '' && strpos($r['html'], '<p>Call us and we will find it.</p>') !== false);
check('real row count is restored', $r['rows'] === 0);
$GLOBALS['gateway'] = gatewayWith(['no_results_html' => '']);
$r = visit('keyword=nothing');
check('no message set: core redirect as before', $r['redirect'] === 'search form');

echo "Placement\n";
$GLOBALS['gateway'] = gatewayWith([], $banner);
resetCache();
$r = visit('keyword=shirt', ['theme' => '<aside><div class="box" id="seekmodo-filters"></div></aside>']);
check('theme element is used', strpos($r['html'], 'id="seekmodo-filters"><section') !== false && substr_count($r['html'], 'id="seekmodo-filters"') === 1);
$r = visit('keyword=shirt', ['page' => '{"rows":[]}']);
check('output that is not a page is untouched', $r['html'] === '{"rows":[]}');
$r = visit('keyword=shirt', ['page' => '<html><body><main><h1>A</h1><p>x</p></main></body></html>']);
check('unknown theme: below the heading', strpos($r['html'], '<h1>A</h1><div id="seekmodo-banners">') !== false);

$sorter = '<form name="sorter_form" method="get"><input type="hidden" name="keyword" value="shirt"><select name="disp_order"></select></form>';
$r = visit('keyword=shirt&smf_brand=Levi~27s', ['theme' => $sorter]);
check('sorting keeps the filters', strpos($r['html'], '<input type="hidden" name="smf_brand" value="Levi~27s"><select name="disp_order">') !== false);
$own = str_replace('<select', '<input type="hidden" name="smf_brand" value="Acme"><select', $sorter);
$r = visit('keyword=shirt&smf_brand=Acme', ['theme' => $own]);
check('a sort form that already has them is untouched', substr_count($r['html'], 'name="smf_brand"') === 1);
$r = visit('keyword=shirt', ['theme' => $sorter]);
check('no filter: sort form unchanged', strpos($r['html'], $sorter) !== false);

echo "Keyword redirects\n";
resetCache();
// Like the gateway: no products for a redirect term unless told to skip it.
$plain = gatewayWith();
$GLOBALS['gateway'] = static function (array $payload) use ($plain): array {
    if ($payload['q'] === 'mug' && empty($payload['skip_merchandising_redirect'])) {
        return ['results' => ['found' => 0, 'hits' => []], 'redirect' => ['target_url' => 'https://shop.test/mugs?a=1'], 'meta' => []];
    }
    return $plain($payload);
};
$GLOBALS['enhanced_native'] = 7;
$r = visit('keyword=mug');
check('a rule opens its page', $r['redirect'] === 'https://shop.test/mugs?a=1&sm_rd_kw=mug');
check('with one request', count($GLOBALS['sent']) === 1 && $GLOBALS['lookups'] === []);
$r = visit('keyword=mug&seekmodo_skip_category_redirect=1');
check('"view all" lists the products', $r['redirect'] === '' && strpos($r['sql'], 'IN (1,2,3,4,5,6)') !== false);
$r = visit('keyword=mug');
check('and does not hide the redirect afterwards', $r['redirect'] === 'https://shop.test/mugs?a=1&sm_rd_kw=mug');
$r = visit('keyword=mug&smf_brand=Acme');
check('picking a filter stays on the results', $r['redirect'] === '' && strpos($r['sql'], 'IN (1,2)') !== false);
$r = visit('keyword=mug&categories_id=4');
check('searching inside a category stays on the results', $r['redirect'] === '' && $r['rows'] === 6);
$r = visit('keyword=mug&type=12');
check('a theme filter stays on the results', $r['redirect'] === '' && $r['rows'] === 6);
$r = visit('keyword=wedding&type=12');
check('also when a category matches', $r['redirect'] === '' && $r['rows'] === 6);
$r = visit('keyword=mug&sm_rd_kw=cup');
check('a redirect to a search page cannot loop', $r['redirect'] === '' && $r['rows'] === 6);
$r = visit('keyword=shirt');
check('other searches are not looked up', $r['redirect'] === '' && $GLOBALS['lookups'] === []);
$r = visit('keyword=wedding');
check('a rule beats the category match', $r['redirect'] === 'https://shop.test/weddings-sale?sm_rd_kw=wedding'
    && $GLOBALS['lookups'] === [['resolve_redirect', ['q' => 'wedding']]]);
$r = visit('keyword=hen party');
check('no rule: the category match still works', $r['redirect'] === 'https://shop.test/category?sm_rd_kw=hen+party');
$GLOBALS['mode'] = 'shadow';
$r = visit('keyword=mug', ['native' => 9]);
check('shadow: rules do not move shoppers', $r['redirect'] === '' && $r['rows'] === 7);
$r = visit('keyword=wedding');
check('shadow: rules are not looked up', $r['redirect'] === 'https://shop.test/category?sm_rd_kw=wedding' && $GLOBALS['lookups'] === []);
$GLOBALS['mode'] = 'enforce';
$GLOBALS['enhanced_native'] = 0;

echo "Nothing to show\n";
resetCache();
$GLOBALS['gateway'] = static function (array $payload): array {
    return ['results' => ['found' => 2, 'hits' => [['document' => ['products_id' => 1]], ['document' => ['products_id' => 2]]]], 'meta' => []];
};
$r = visit('keyword=shirt&smf_brand=Acme');
check('older gateway: page is byte-identical', $r['html'] === sprintf(THEME, ''));
$GLOBALS['gateway'] = gatewayWith([], $banner);
$GLOBALS['mode'] = 'shadow';
$r = visit('keyword=shirt&smf_brand=Acme', ['native' => 9]);
check('shadow: page is byte-identical', $r['html'] === sprintf(THEME, ''));
check('shadow: request is unchanged', !isset($GLOBALS['sent'][0]['with_display']) && !isset($GLOBALS['sent'][0]['display_filters']));
$GLOBALS['mode'] = 'off';
$r = visit('keyword=shirt', ['native' => 9]);
check('off: page is byte-identical', $r['html'] === sprintf(THEME, '') && $GLOBALS['sent'] === []);
$GLOBALS['mode'] = 'enforce';
$GLOBALS['gateway'] = static function (array $payload): ?array {
    return null;
};
$r = visit('keyword=shirt&smf_brand=Acme', ['native' => 9]);
check('gateway down: page is byte-identical', $r['html'] === sprintf(THEME, ''));

resetCache();
rmdir($cacheRoot . '/numinix_seekmodo');
rmdir($cacheRoot);

echo "\n{$passed} passed, " . count($errors) . " failed\n";
exit($errors === [] ? 0 : 1);
