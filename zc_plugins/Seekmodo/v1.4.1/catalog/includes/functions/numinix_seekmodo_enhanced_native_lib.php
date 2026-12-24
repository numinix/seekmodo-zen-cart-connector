<?php

if (!function_exists('numinix_seekmodo_input_scalar')) {
    require_once __DIR__ . '/numinix_seekmodo_log_lib.php';
}

/**
 * Enhanced Native search for Zen Cart — connector-owned SQL retrieval.
 */


if (!function_exists('_numinix_seekmodo_stable_listing_order_sql')) {
    /**
     * Standalone fallback for direct Enhanced Native tests / includes. The
     * canonical implementation lives in numinix_seekmodo_search_lib.php and
     * is loaded first in normal storefront boot.
     */
    function _numinix_seekmodo_stable_listing_order_sql(string $orderSql): string
    {
        if (!preg_match('/^\s*ORDER\s+BY\b/i', $orderSql)) {
            return $orderSql;
        }
        if (preg_match('/\b(?:p\.)?products_id\b/i', $orderSql)) {
            return rtrim($orderSql);
        }
        return rtrim($orderSql) . ', p.products_id ASC';
    }
}

if (!function_exists('numinix_seekmodo_href_link_raw')) {
    /**
     * zen_href_link() emits HTML-safe &amp; for template use. JSON / Location
     * headers need a raw URL with &.
     */
    function numinix_seekmodo_href_link_raw(string $page, string $parameters = '', string $connection = 'NONSSL'): string
    {
        if (!function_exists('zen_href_link')) {
            return '';
        }
        $url = (string) zen_href_link($page, $parameters, $connection);
        return htmlspecialchars_decode($url, ENT_QUOTES);
    }
}

if (!function_exists('numinix_seekmodo_enhanced_native_enabled')) {
    function numinix_seekmodo_enhanced_native_enabled(): bool
    {
        if (defined('NUMINIX_SEEKMODO_UI_CONFIG') && NUMINIX_SEEKMODO_UI_CONFIG !== '') {
            $decoded = json_decode((string)NUMINIX_SEEKMODO_UI_CONFIG, true);
            if (is_array($decoded) && isset($decoded['settings']['enhanced_native'])) {
                $value = $decoded['settings']['enhanced_native'];
                if (is_bool($value)) {
                    return $value;
                }
                return in_array(strtolower((string) $value), ['1', 'true', 'yes', 'on'], true);
            }
        }
        return false;
    }
}

if (!function_exists('numinix_seekmodo_gateway_enabled')) {
    function numinix_seekmodo_gateway_enabled(): bool
    {
        return function_exists('numinix_seekmodo_enabled') && numinix_seekmodo_enabled();
    }
}

if (!function_exists('numinix_seekmodo_should_attempt_gateway_search')) {
    /**
     * Whether the SERP observer should call the Seekmodo gateway first.
     *
     * False when unpaired / mode=off / locked-out, or when sticky unpaid
     * (trial_expired / over_quota / cancelled) says prefer Enhanced Native
     * locally — matching typeahead's Client::shouldPreferLocalSuggest().
     */
    function numinix_seekmodo_should_attempt_gateway_search(): bool
    {
        if (!function_exists('numinix_seekmodo_enabled') || !numinix_seekmodo_enabled()) {
            return false;
        }
        if (
            class_exists('\\Numinix\\Seekmodo\\Client')
            && \Numinix\Seekmodo\Client::shouldPreferLocalSuggest()
        ) {
            return false;
        }

        return true;
    }
}

if (!function_exists('numinix_seekmodo_enhanced_native_order_sql')) {
    /**
     * Popularity ORDER BY for Enhanced Native retrieval.
     *
     * In-stock (qty > 0) always leads OOS — matches gateway
     * demote_all_oos / live-stock partition so unpaid / EN fallback
     * SERPs do not surface sold-out SKUs first.
     *
     * Forks disagree on where `products_viewed` lives (core ZC: products
     * table on some builds; Numinix: products_description). Probe once per
     * request lifecycle and cache in a static.
     */
    function numinix_seekmodo_enhanced_native_order_sql(): string
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }

        // Qty proxy for SQL (no per-row zen_get_products_stock). Live
        // stock partition on the ID-list path still uses the storefront
        // stock helper for attribute / NPF accuracy.
        $parts = ['(CASE WHEN p.products_quantity > 0 THEN 1 ELSE 0 END) DESC', 'p.products_ordered DESC'];
        global $db;
        if (isset($db) && is_object($db) && method_exists($db, 'Execute')) {
            $descViewed = $db->Execute(
                'SHOW COLUMNS FROM ' . TABLE_PRODUCTS_DESCRIPTION . ' LIKE \'products_viewed\''
            );
            if ($descViewed && !$descViewed->EOF) {
                $parts[] = 'pd.products_viewed DESC';
            } else {
                $productsViewed = $db->Execute(
                    'SHOW COLUMNS FROM ' . TABLE_PRODUCTS . ' LIKE \'products_viewed\''
                );
                if ($productsViewed && !$productsViewed->EOF) {
                    $parts[] = 'p.products_viewed DESC';
                }
            }
        }
        $parts[] = 'p.products_date_added DESC';
        // Unique final tie-breaker: popularity/date ties must not move
        // across page boundaries between queries.
        $parts[] = 'p.products_id ASC';
        $cached = implode(', ', $parts);

        return $cached;
    }
}


if (!function_exists('numinix_seekmodo_enhanced_native_normalize_query')) {
    function numinix_seekmodo_enhanced_native_normalize_query(string $q): string
    {
        return trim(preg_replace('/\s+/u', ' ', $q) ?? '');
    }
}

if (!function_exists('numinix_seekmodo_enhanced_native_token_clauses')) {
    /**
     * Multi-word: each token must match name/description/model/brand (AND).
     *
     * @return list<string>|null
     */
    function numinix_seekmodo_enhanced_native_token_clauses(string $q): ?array
    {
        $q = numinix_seekmodo_enhanced_native_normalize_query($q);
        if ($q === '' || mb_strlen($q) < 2) {
            return null;
        }
        if (!class_exists(\Numinix\SeekmodoSdk\Search\MeasurementNormalizer::class)) {
            $normalizer = __DIR__ . '/../library/Numinix/SeekmodoSdk/Search/MeasurementNormalizer.php';
            if (is_file($normalizer)) {
                require_once $normalizer;
            }
        }
        $groups = class_exists(\Numinix\SeekmodoSdk\Search\MeasurementNormalizer::class)
            ? \Numinix\SeekmodoSdk\Search\MeasurementNormalizer::andGroups($q)
            : null;
        if ($groups === null) {
            $tokens = preg_split('/\s+/u', $q, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $groups = [];
            foreach ($tokens as $tok) {
                $groups[] = [trim((string) $tok)];
            }
        }
        $tokenClauses = [];
        foreach ($groups as $forms) {
            $formClauses = [];
            foreach ($forms as $tok) {
                $tok = trim((string) $tok);
                if ($tok === '') {
                    continue;
                }
                $like = '%' . zen_db_input($tok) . '%';
                $formClauses[] = '(pd.products_name LIKE \'' . $like
                    . '\' OR pd.products_description LIKE \'' . $like
                    . '\' OR p.products_model LIKE \'' . $like
                    . '\' OR IFNULL(m.manufacturers_name, \'\') LIKE \'' . $like . '\')';
            }
            if ($formClauses !== []) {
                $tokenClauses[] = '(' . implode(' OR ', $formClauses) . ')';
            }
        }

        return $tokenClauses === [] ? null : $tokenClauses;
    }
}

if (!function_exists('numinix_seekmodo_enhanced_native_from_where')) {
    /**
     * Shared FROM/JOIN/WHERE for EN count + id paging (products + description + mfr).
     */
    function numinix_seekmodo_enhanced_native_from_where(string $q): ?string
    {
        $clauses = numinix_seekmodo_enhanced_native_token_clauses($q);
        if ($clauses === null) {
            return null;
        }
        $lang = isset($_SESSION['languages_id']) ? (int) $_SESSION['languages_id'] : 1;

        return ' FROM ' . TABLE_PRODUCTS . ' p '
            . 'LEFT JOIN ' . TABLE_PRODUCTS_DESCRIPTION . ' pd ON p.products_id = pd.products_id AND pd.language_id = ' . $lang . ' '
            . 'LEFT JOIN ' . TABLE_MANUFACTURERS . ' m ON p.manufacturers_id = m.manufacturers_id '
            . 'WHERE p.products_status = 1 '
            . 'AND ' . implode(' AND ', $clauses);
    }
}

if (!function_exists('numinix_seekmodo_enhanced_native_count')) {
    function numinix_seekmodo_enhanced_native_count(string $q): int
    {
        if (!numinix_seekmodo_enhanced_native_enabled()) {
            return 0;
        }
        global $db;
        if (!isset($db) || !is_object($db)) {
            return 0;
        }
        $fromWhere = numinix_seekmodo_enhanced_native_from_where($q);
        if ($fromWhere === null) {
            return 0;
        }
        $sql = 'SELECT COUNT(DISTINCT p.products_id) AS c' . $fromWhere;
        $row = $db->Execute($sql);
        if (!$row || $row->EOF) {
            return 0;
        }

        return (int) $row->fields['c'];
    }
}


if (!function_exists('numinix_seekmodo_enhanced_native_listing_order_sql')) {
    /**
     * SERP ORDER BY for Enhanced Native listing SQL.
     *
     * Uses the Numinix Reloaded / SBM sortby codes (shared by many ZC
     * storefronts): 1=newest, 2=popular, 3=price high, 4=price low,
     * 5=name, 8/default=SBM sort_order. Falls back to EN popularity.
     *
     * Relevance / popularity sorts demote OOS first. Explicit price /
     * name / newest / catalog-order sorts keep the shopper's chosen key
     * as primary so "price low→high" is not rewritten.
     */
    function numinix_seekmodo_enhanced_native_listing_order_sql(): string
    {
        $inStockFirst = '(CASE WHEN p.products_quantity > 0 THEN 1 ELSE 0 END) DESC';
        if (function_exists('_numinix_seekmodo_display_order_listing_sql')) {
            $displayOrderSql = _numinix_seekmodo_display_order_listing_sql();
            if ($displayOrderSql !== null) {
                return $displayOrderSql;
            }
        }
        $sortbyRaw = (string) numinix_seekmodo_input_scalar($_GET, 'sortby', '');
        if ($sortbyRaw !== '') {
            switch ((int) $sortbyRaw) {
                case 1:
                    return _numinix_seekmodo_stable_listing_order_sql(' ORDER BY p.products_date_added DESC, pd.products_name ASC');
                case 2:
                    return _numinix_seekmodo_stable_listing_order_sql(' ORDER BY ' . $inStockFirst . ', p.products_ordered DESC, pd.products_name ASC');
                case 3:
                    return _numinix_seekmodo_stable_listing_order_sql(' ORDER BY p.products_price_sorter DESC, pd.products_name ASC');
                case 4:
                    return _numinix_seekmodo_stable_listing_order_sql(' ORDER BY p.products_price_sorter ASC, pd.products_name ASC');
                case 5:
                    return _numinix_seekmodo_stable_listing_order_sql(' ORDER BY pd.products_name ASC');
                case 6:
                    return _numinix_seekmodo_stable_listing_order_sql(' ORDER BY pd.products_name DESC');
                case 8:
                case 0:
                    return _numinix_seekmodo_stable_listing_order_sql(' ORDER BY p.products_sort_order ASC, pd.products_name ASC');
            }
        }
        // Zen Cart / custom-theme sort=Xd (Cannapot Winchester, stock ZC).
        if (function_exists('_numinix_seekmodo_query_sort_value')
            && function_exists('_numinix_seekmodo_is_relevance_sort_value')
        ) {
            $requested = _numinix_seekmodo_query_sort_value();
            if (!_numinix_seekmodo_is_relevance_sort_value($requested) && is_string($requested)) {
                if (function_exists('_numinix_seekmodo_get_native_listing_order')) {
                    $native = _numinix_seekmodo_get_native_listing_order();
                    if ($native !== null
                        && function_exists('_numinix_seekmodo_order_uses_field_products_id')
                        && !_numinix_seekmodo_order_uses_field_products_id($native)
                    ) {
                        return _numinix_seekmodo_stable_listing_order_sql($native);
                    }
                }
                if (function_exists('_numinix_seekmodo_map_zc_sort_param')) {
                    $mapped = _numinix_seekmodo_map_zc_sort_param($requested);
                    if ($mapped !== null) {
                        return _numinix_seekmodo_stable_listing_order_sql($mapped);
                    }
                }
            }
        }
        // No shopper sort (or "best match") — EN popularity ranking.
        return ' ORDER BY ' . numinix_seekmodo_enhanced_native_order_sql();
    }
}

if (!function_exists('numinix_seekmodo_build_enhanced_native_listing_sql')) {
    /**
     * Full listing SQL for EN SERPs — no ID list / no artificial result-count
     * cap. Zen Cart splitPageResults paginates this query natively.
     */
    function numinix_seekmodo_build_enhanced_native_listing_sql(string $q): ?string
    {
        if (!numinix_seekmodo_enhanced_native_enabled()) {
            return null;
        }
        $clauses = numinix_seekmodo_enhanced_native_token_clauses($q);
        if ($clauses === null) {
            return null;
        }
        $lang = isset($_SESSION['languages_id']) ? (int) $_SESSION['languages_id'] : 1;

        return 'SELECT /* numinix_seekmodo_enhanced_native */'
            . ' p.products_id, p.products_image, p.products_type, p.master_categories_id,'
            . ' p.products_quantity, p.products_quantity_order_min,'
            . ' p.products_quantity_order_units, pd.products_name,'
            . ' pd.products_description, p.products_model, p.products_price,'
            . ' p.products_tax_class_id, p.products_priced_by_attribute,'
            . ' p.product_is_call, p.product_is_always_free_shipping,'
            . ' p.products_qty_box_status, p.manufacturers_id, m.manufacturers_name,'
            . ' p.products_date_added, p.products_status, p.products_sort_order,'
            . ' p.products_price_sorter, p.products_ordered,'
            . ' IF(s.status = 1, s.specials_new_products_price, p.products_price) AS final_price'
            . ' FROM ' . TABLE_PRODUCTS . ' p'
            . ' LEFT JOIN ' . TABLE_MANUFACTURERS . ' m ON p.manufacturers_id = m.manufacturers_id'
            . ' LEFT JOIN ' . TABLE_SPECIALS . ' s ON s.products_id = p.products_id'
            . ' INNER JOIN ' . TABLE_PRODUCTS_DESCRIPTION . ' pd ON pd.products_id = p.products_id'
            . ' WHERE p.products_status = 1'
            . ' AND pd.language_id = ' . $lang
            . ' AND ' . implode(' AND ', $clauses)
            . numinix_seekmodo_enhanced_native_listing_order_sql();
    }
}

if (!function_exists('numinix_seekmodo_run_enhanced_native_search')) {
    /**
     * Paged id retrieval for typeahead / position maps.
     * `total` is always the full matching count (not the page size).
     *
     * @return array{product_ids: array<int>, total: int, source: string}|null
     */
    function numinix_seekmodo_run_enhanced_native_search(string $q, int $page = 1, int $perPage = 20): ?array
    {
        if (!numinix_seekmodo_enhanced_native_enabled()) {
            return null;
        }
        global $db;
        if (!isset($db) || !is_object($db)) {
            return null;
        }
        $fromWhere = numinix_seekmodo_enhanced_native_from_where($q);
        if ($fromWhere === null) {
            return null;
        }

        $total = numinix_seekmodo_enhanced_native_count($q);
        $perPage = max(1, $perPage);
        $offset = max(0, ($page - 1) * $perPage);

        $sql = 'SELECT DISTINCT p.products_id' . $fromWhere
            . ' ORDER BY ' . numinix_seekmodo_enhanced_native_order_sql() . ' '
            . 'LIMIT ' . (int) $perPage . ' OFFSET ' . (int) $offset;

        $ids = [];
        $rows = $db->Execute($sql);
        if ($rows && !$rows->EOF) {
            while (!$rows->EOF) {
                $ids[] = (int) $rows->fields['products_id'];
                $rows->MoveNext();
            }
        }

        return [
            'product_ids' => $ids,
            'total' => $total,
            'source' => 'enhanced_native',
        ];
    }
}


if (!function_exists('numinix_seekmodo_run_typeahead_local')) {
    /**
     * Local typeahead (Enhanced Native Tier 1).
     *
     * @return array{q: string, items: array<int, array<string, mixed>>, keywords: array, categories: array, total: int}|null
     */
    function numinix_seekmodo_run_typeahead_local(string $q, int $max = 8): ?array
    {
        if (!numinix_seekmodo_enhanced_native_enabled()) {
            return null;
        }
        $search = numinix_seekmodo_run_enhanced_native_search($q, 1, max(1, min(15, $max)));
        if ($search === null) {
            return [
                'q' => $q,
                'items' => [],
                'keywords' => [],
                'categories' => [],
                'total' => 0,
            ];
        }
        $items = [];
        foreach ($search['product_ids'] as $pid) {
            $name = '';
            if (function_exists('zen_get_products_name')) {
                $name = (string) zen_get_products_name((int) $pid);
            }
            $url = '';
            if (function_exists('numinix_seekmodo_href_link_raw')) {
                $url = numinix_seekmodo_href_link_raw(FILENAME_PRODUCT_INFO, 'products_id=' . (int) $pid);
            } elseif (function_exists('zen_href_link')) {
                $url = htmlspecialchars_decode(
                    (string) zen_href_link(FILENAME_PRODUCT_INFO, 'products_id=' . (int) $pid),
                    ENT_QUOTES
                );
            }
            $item = [
                'products_id' => (int) $pid,
                'id' => (string) (int) $pid,
                'value' => $name,
                'name' => $name,
                'url' => $url,
            ];
            if (function_exists('numinix_seekmodo_plain_display_price')) {
                $item['price'] = numinix_seekmodo_plain_display_price((int) $pid);
            }
            if (function_exists('_numinix_seekmodo_typeahead_attach_image_url')) {
                _numinix_seekmodo_typeahead_attach_image_url($item, (int) $pid, null);
            } elseif (function_exists('numinix_seekmodo_suggest_product_image_url')) {
                $imageUrl = numinix_seekmodo_suggest_product_image_url((int) $pid);
                if ($imageUrl !== '') {
                    $item['image_url'] = $imageUrl;
                }
            }
            $items[] = $item;
        }

        return [
            'q' => $q,
            'items' => $items,
            'keywords' => [],
            'categories' => [],
            'total' => (int) ($search['total'] ?? count($items)),
        ];
    }
}
