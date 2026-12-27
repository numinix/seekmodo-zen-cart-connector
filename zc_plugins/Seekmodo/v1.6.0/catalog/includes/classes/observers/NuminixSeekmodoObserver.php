<?php

require_once __DIR__ . '/../../functions/numinix_seekmodo_php74_polyfills.php';
if (!function_exists('numinix_seekmodo_log_append')) {
    $___smLogLib = dirname(__DIR__, 2) . '/functions/numinix_seekmodo_log_lib.php';
    if (is_file($___smLogLib)) {
        require_once $___smLogLib;
    }
}
/**
 * Numinix Seekmodo connector — Zen Cart notifier observer.
 *
 * v1.0.9 (Sprint 13). Zero-touch integration with stock Zen Cart so
 * a storefront does NOT need to hand-edit `class.search.php`,
 * `ajax/ajax_search.php`, the SERP page render, or the cart / checkout
 * pages to talk to mcp.seekmodo.com. Up to v1.0.8 every storefront
 * shipping the connector had to splice in `numinix_seekmodo_run_search`,
 * `numinix_seekmodo_mirror_serp_impression`, `numinix_seekmodo_mirror_click`,
 * `numinix_seekmodo_mirror_add_to_cart`, and `numinix_seekmodo_mirror_purchase`
 * by hand at the right callsites. That worked for the redlinestands fork
 * (which baked the swap-points into its `class.search.php`) but every
 * un-patched storefront — including numinix.com itself, where the
 * connector has been installed and paired since 2026-06-01 — silently
 * served stock LIKE search and never emitted a single gateway request.
 *
 * The observer hooks core notifiers so the integration becomes
 * automatic for supported v157 / v158 / v200 storefronts:
 *
 *   NOTIFY_SEARCH_RESULTS
 *     Fires from `includes/modules/pages/search_result/header_php.php`
 *     on Zen Cart 1.5.8/2.0.x after Zen Cart has built `$listing_sql`
 *     + the `splitPageResults` object. On Zen Cart 1.5.7, where this
 *     notifier does not exist, the observer uses the stock
 *     `NOTIFY_SEARCH_ORDERBY_STRING` hook immediately before the
 *     `splitPageResults` constructor and rewrites the global listing SQL
 *     there instead. In both cases we call `numinix_seekmodo_run_search()`,
 *     take the ordered products_id list back from the gateway, and produce a
 *     `SELECT ... WHERE products_id IN (...) ORDER BY FIELD(products_id, ...)`
 *     clause. On 1.5.8/2.0.x that clause is written to `$result->sql_query`
 *     and `$GLOBALS['listing_sql']`; on 1.5.7 it is written to the global
 *     before the real result object exists. The rest of the page render
 *     (header count, pagination, and product grid) then pulls from the
 *     gateway-ranked subset. On 1.5.8+ the same notifier covers
 *     `ajax/ajax_search.php` because that file `require`s the same
 *     header_php.php.
 *
 *   NOTIFY_HEADER_END_ADVANCED_SEARCH_RESULTS
 *     Fires at the bottom of the same header_php.php. We harvest the
 *     visible products_ids (best effort: the splitPageResults object's
 *     current page) and ship a SERP impression beacon, threaded
 *     through `numinix_seekmodo_current_search_event()` so the
 *     trainer can join impression -> originating search row precisely.
 *
 *   NOTIFY_HEADER_START_PRODUCT_INFO
 *     Fires at the top of the product detail page. When the HTTP
 *     Referer is the search page, treat the visit as a click on the
 *     SERP entry and call `numinix_seekmodo_mirror_click()`. The
 *     position (1-based rank in the SERP) is recovered from a
 *     short-lived session map populated by the search-results swap.
 *     Without a referer match (deep link, bookmarked product) we no-op.
 *
 *   NOTIFIER_CART_ADD_CART_END
 *     Fires when the cart object's add() method finishes. Routed to
 *     `numinix_seekmodo_mirror_add_to_cart()` (LTR-P6 graded label).
 *     Zen Cart spells this notifier with NOTIFIER_, not NOTIFY_.
 *
 *   NOTIFY_CHECKOUT_PROCESS_AFTER_ORDER_CREATE_ADD_PRODUCTS
 *     Fires once per line during checkout finalization. Routed to
 *     `numinix_seekmodo_mirror_purchase()` (LTR-P6 strongest label).
 *
 * The observer is fully idempotent against the legacy "edit
 * class.search.php by hand" integration: when a storefront's
 * `numinix_elastic_search_results()` already routed through the
 * gateway and produced a `WHERE products_id IN (...)` SQL clause,
 * the SEARCH_RESULTS hook detects that signature and skips the
 * second swap. Same for the click beacon — `mirror_click()` short-
 * circuits without a current search event, which is the common case
 * for shoppers landing directly on a product page.
 *
 * Failure posture: every hook is wrapped in a try/catch. Anything
 * that goes wrong inside the observer is swallowed and (when DEBUG
 * is on) logged to `logs/numinix_seekmodo.log`. The rest of the page
 * render proceeds with the stock Zen Cart behaviour. We must NEVER
 * 500 a storefront page because of a Seekmodo failure — same posture
 * as the existing `numinix_seekmodo_run_search()` -> null fallback.
 */

class NuminixSeekmodoObserver extends \base
{
    /**
     * Per-request memo: maps products_id -> 1-based position from the
     * last gateway-driven search. Used by the click hook to attribute
     * a product-info page view to its SERP rank without re-running
     * the search. Stashed in $_SESSION so it survives the redirect
     * from /index.php?main_page=advanced_search_result to /index.php
     * ?main_page=product_info.
     *
     * Truncated to the most recent search; the click beacon is only
     * meaningful within a single SERP -> click sequence, so we don't
     * carry a history.
     */
    private const SESSION_POSITION_MAP_KEY = '_numinix_seekmodo_serp_positions';

    /** Keyword stashed when category redirect 302s away from the SERP. */
    private const SESSION_CATEGORY_REDIRECT_KW = '_numinix_seekmodo_category_redirect_kw';

    /** Short-lived cookie mirror — survives 302 before session write flush. */
    private const COOKIE_CATEGORY_REDIRECT_KW = '_sm_rd_kw';

    /** Query param echoed on redirect landing pages for click beacon context. */
    private const QUERY_CATEGORY_REDIRECT_KW = 'sm_rd_kw';

    /**
     * Hard cap on how many products_ids we ever stash in the session
     * position map — protects $_SESSION growth on a 250-result SERP.
     */
    private const POSITION_MAP_LIMIT = 250;

    /**
     * Short-lived handshake cookie set by the SERP click beacon right
     * before it posts the click. The product-page PHP fallback reads it
     * and skips, so one click is not stored once by the beacon and again
     * by the page request. Value: "{products_id}:{search_event_id}".
     */
    private const CLICK_HANDSHAKE_COOKIE = 'numinix_sm_clk';

    /** @var array{0:array,1:bool}|null Gateway display data, and whether no products are listed. */
    private $serpDisplay = null;

    /** @var array{0:object,1:int}|null Result object and its real row count. */
    private $heldResult = null;

    /** @var int Output buffer level of the results page, 0 when not buffering. */
    private $serpBufferLevel = 0;

    public function __construct()
    {
        $this->attach($this, [
            // v1.0.19 (search-features-plan Sprint 6 PR 1) -- category
            // landing-page redirect. Fires as the FIRST line of
            // includes/modules/pages/advanced_search_result/header_php.php,
            // before any of Zen Cart's search SQL build / pagination.
            // When the resolver returns a non-null URL we 302 + exit
            // here so the rest of the page never runs (no SERP build,
            // no impression beacon, no swap-point work). Must be
            // listed before NOTIFY_SEARCH_RESULTS so the attach order
            // is intuitive in tail -f.
            'NOTIFY_HEADER_START_ADVANCED_SEARCH_RESULTS',
            'NOTIFY_SEARCH_RESULTS',
            'NOTIFY_HEADER_END_ADVANCED_SEARCH_RESULTS',
            'NOTIFY_HEADER_START_PRODUCT_INFO',
            // Numinix product-type templates (services, downloads, docs, music)
            // fire typed notifiers instead of NOTIFY_HEADER_START_PRODUCT_INFO.
            // Service/download are storefront extension hooks: stock cores do
            // not emit them, but listening for them is harmless and preserves
            // SERP→PDP click mirroring on Numinix SEO product URLs
            // (body=serviceproductinfoBody). The stock document/music/free-shipping
            // hooks remain unconditional.
            'NOTIFY_HEADER_START_SERVICE_PRODUCT_INFO',
            'NOTIFY_HEADER_START_DOWNLOAD_PRODUCT_INFO',
            'NOTIFY_HEADER_START_DOCUMENT_PRODUCT_INFO',
            'NOTIFY_HEADER_START_PRODUCT_MUSIC_INFO',
            'NOTIFY_HEADER_START_PRODUCT_FREE_SHIPPING_INFO',
            // Zen Cart 1.5.7 lacks NOTIFY_SEARCH_RESULTS, but its search
            // header fires NOTIFY_SEARCH_ORDERBY_STRING before constructing
            // splitPageResults. The handler below uses it only on 1.5.7.
            'NOTIFY_SEARCH_ORDERBY_STRING',
            // Stock Zen Cart spells the end-of-add-cart notifier NOTIFIER_*.
            // The similarly named NOTIFY_* variant does not exist in any
            // claimed core and is intentionally not attached.
            'NOTIFIER_CART_ADD_CART_END',
            'NOTIFY_CHECKOUT_PROCESS_AFTER_ORDER_CREATE_ADD_PRODUCTS',
            // Sprint 4 PR 6 — recommendations + bundle placement
            // injection. We hook the "end of product info template"
            // notifier on the PDP, the "end of shopping cart template"
            // on the cart page, and the body-end notifier (everywhere)
            // for trending placements on the homepage / category
            // listings. The hook only fires the markup when
            // NUMINIX_SEEKMODO_RECOMMENDATIONS_ENABLED='true', so
            // operators flip the whole feature at once.
            'NOTIFY_FOOTER_END',
            'NOTIFY_HEADER_END_SHOPPING_CART',
        ]);
    }

    /**
     * Zen Cart's notifier dispatcher calls `update($class, $eventID, $param1, ...)`
     * but for backwards compatibility a single `update()` method that
     * branches on $eventID is the standard pattern. We delegate to
     * per-event handlers so each hook is independently readable +
     * testable.
     *
     * @param object $class    The notifier emitter (ignored).
     * @param string $eventID  Notifier event name.
     * @param mixed  $param1   Event-specific (passed by reference where Zen Cart allows).
     * @param mixed  $param2   Event-specific.
     * @param mixed  $param3   Event-specific.
     */
    public function update(&$class, $eventID, &$param1, &$param2 = null, &$param3 = null)
    {
        try {
            switch ($eventID) {
                case 'NOTIFY_HEADER_START_ADVANCED_SEARCH_RESULTS':
                    // v1.0.19 -- category landing-page redirect.
                    // Header notifiers don't carry the query as a
                    // param; we read $_GET['keyword'] directly inside
                    // the handler. On a redirect the handler `exit`s
                    // before the rest of the page builds.
                    $this->onAdvancedSearchStart();
                    break;
                case 'NOTIFY_SEARCH_ORDERBY_STRING':
                    // zc157: notify($eventID, $listing_sql), before splitPageResults.
                    // zc158+/zc200 also fire this hook, but their later
                    // NOTIFY_SEARCH_RESULTS hook is the supported mutation point.
                    $this->onSearchOrderByString($param1);
                    break;
                case 'NOTIFY_SEARCH_RESULTS':
                    // header_php.php: notify($eventID, $listing_sql, $keywords, $result)
                    $this->onSearchResults($param1, $param2, $param3);
                    if (!empty($GLOBALS['_numinix_seekmodo_vehicle_unavailable'])
                        && $this->heldResult === null
                        && is_object($param3)
                        && (int) $param3->number_of_rows === 1
                        && $this->isSearchResultsPage($this->currentMainPage())
                    ) {
                        // Nobody checked that the only match fits the chosen
                        // vehicle. Stay on the results page, which says so.
                        $this->heldResult = [$param3, 1];
                        $param3->number_of_rows = -1;
                    }
                    break;
                case 'NOTIFY_HEADER_END_ADVANCED_SEARCH_RESULTS':
                    // header_php.php: notify($eventID, $keywords)
                    $this->releaseResultsPage();
                    $this->onSerpRendered($param1);
                    $this->startSerpDisplay();
                    break;
                case 'NOTIFY_HEADER_START_PRODUCT_INFO':
                case 'NOTIFY_HEADER_START_SERVICE_PRODUCT_INFO':
                case 'NOTIFY_HEADER_START_DOWNLOAD_PRODUCT_INFO':
                case 'NOTIFY_HEADER_START_DOCUMENT_PRODUCT_INFO':
                case 'NOTIFY_HEADER_START_PRODUCT_MUSIC_INFO':
                case 'NOTIFY_HEADER_START_PRODUCT_FREE_SHIPPING_INFO':
                    $this->onProductInfo();
                    break;
                case 'NOTIFIER_CART_ADD_CART_END':
                    // Stock Zen Cart passes (null, products_id, qty, attributes, notify).
                    // Some Numinix/KIP forks use the same notifier name with
                    // legacy (products_id, qty) positioning; resolve both shapes
                    // from the notifier arguments rather than SEO URL state.
                    $this->onCartAdd($param1, $param2, $param3);
                    break;
                case 'NOTIFY_CHECKOUT_PROCESS_AFTER_ORDER_CREATE_ADD_PRODUCTS':
                    // checkout_process.php signatures vary by fork:
                    //   stock ZC per-line: notify($event, $orders_id, $insert_id, $line)
                    //   Redline fork:      notify($event, $insert_id, $order)
                    $this->onCheckoutProductsAdded($param1, $param2, $param3);
                    break;
                case 'NOTIFY_FOOTER_END':
                    $this->emitSerpClickBeacon();
                    $this->emitSerpRelevanceSortUi();
                    // Sprint 4 PR 6 — page-end recommendation placement
                    // injection. We branch on the active main_page so
                    // PDP gets pdp-related/also_bought/also_viewed,
                    // home gets home-trending, category gets
                    // category-trending.
                    $this->onPageFooter();
                    $this->endSerpDisplay();
                    break;
                case 'NOTIFY_HEADER_END_SHOPPING_CART':
                    // Sprint 4 PR 6 — cart-page placement injection.
                    $this->onShoppingCartHeader();
                    break;
            }
        } catch (\Throwable $e) {
            $this->debug('observer_update_threw', [
                'event' => (string) $eventID,
                'msg'   => $e->getMessage(),
            ]);
        }
    }

    /**
     * NOTIFY_SEARCH_RESULTS handler. Replaces `$result->sql_query`
     * with a gateway-driven `WHERE products_id IN (...)` clause so
     * Zen Cart's pagination + listing renderer pulls from the
     * Seekmodo-ranked subset.
     *
     * Skipped (and the stock listing_sql passes through unchanged) when:
     *   - the connector is not enabled (mode=off, missing tenant id,
     *     locked-domain mismatch, etc — `numinix_seekmodo_run_search`
     *     returns null in all those cases);
     *   - a legacy storefront has already routed through the gateway
     *     via its hand-patched `numinix_elastic_search_results()` and
     *     the incoming SQL already contains `WHERE products_id IN (...)`;
     *   - the gateway returned zero hits (we don't want to display an
     *     empty SERP when stock LIKE would have matched something — Zen
     *     Cart's "no results found" path also fires `NOTIFY_SEARCH_RESULTS`
     *     before showing the message; falling through is the safer
     *     default).
     *
     * Non-empty hits → we rewrite `$result->sql_query`, refresh the
     * splitPageResults pagination so `$result->number_of_rows`
     * matches the gateway's total, and stash the products_id ->
     * position map in $_SESSION for the click hook.
     *
     * @param string &$listingSql  Native SQL (read-only here; we mutate $result instead).
     * @param string  $keywords    Raw keyword string from $_GET['keyword'].
     * @param object &$result      splitPageResults instance (passed by ref by Zen Cart).
     */

    /**
     * Ensure $categories_filter_title exists for SERP templates that
     * echo it without isset() (Winchester Responsive, PHP 8+).
     */
    private function ensureCategoriesFilterTitle(): void
    {
        if (array_key_exists('categories_filter_title', $GLOBALS)
            && is_string($GLOBALS['categories_filter_title'])
        ) {
            return;
        }
        $title = '';
        $cid = numinix_seekmodo_input_int($_GET, 'categories_id');
        if ($cid > 0 && function_exists('zen_get_category_name')) {
            $langId = (int) ($_SESSION['languages_id'] ?? 1);
            try {
                $name = zen_get_category_name($cid, $langId);
                if (is_string($name) && $name !== '') {
                    $title = $name;
                }
            } catch (\Throwable $e) {
                // leave empty — warning avoidance only
            }
        }
        $GLOBALS['categories_filter_title'] = $title;
    }

    /**
     * NOTIFY_HEADER_START_ADVANCED_SEARCH_RESULTS handler. Klevu /
     * Algolia parity: if the shopper's query closely matches a single
     * storefront category, redirect to the category landing page
     * instead of rendering an advanced_search_result SERP.
     *
     * The resolver in numinix_seekmodo_category_redirect_lib.php owns
     * the matching logic and the kill-switch
     * (NUMINIX_SEEKMODO_CATEGORY_REDIRECT_ENABLED). This handler is
     * the thinnest possible glue: read the query, ask the resolver,
     * redirect on a hit, otherwise let the rest of the page render
     * normally.
     *
     * A redirect here also avoids the per-tenant
     * `numinix_seekmodo_run_search()` call that the swap-point below
     * would have made -- saves a gateway round-trip + a billed search
     * row when the shopper's intent was navigational, not exploratory.
     */
    private function onAdvancedSearchStart(): void
    {
        // Snapshot sort= BEFORE Zen Cart injects PRODUCT_LISTING_DEFAULT
        // into $_GET later in header_php.php. Trust $_GET here because
        // the injection has not run yet (Ticket #615985 / Cannapot).
        if (function_exists('_numinix_seekmodo_remember_shopper_sort_from_request')) {
            _numinix_seekmodo_remember_shopper_sort_from_request(true);
        }

        // Winchester Responsive (and similar custom themes) echo
        // $categories_filter_title in
        // tpl_modules_advanced_search_result_listing_display_order.php
        // without an isset() guard. Stock Zen Cart often leaves the
        // variable unset on keyword SERPs; PHP 8+ then floods the
        // error log. Define it early (before any early-return) so the
        // template always has a string — use the category name when
        // categories_id is present (NS-26042 Cannapot).
        $this->ensureCategoriesFilterTitle();

        $keyword = trim((string) numinix_seekmodo_input_scalar($_GET, 'keyword', ''));
        if ($keyword === '') {
            return;
        }
        if (!$this->mayRedirect()
            || (function_exists('numinix_seekmodo_display_requested') && numinix_seekmodo_display_requested())
        ) {
            return;
        }

        $url = null;
        if (function_exists('numinix_seekmodo_resolve_category_redirect')) {
            try {
                $url = numinix_seekmodo_resolve_category_redirect($keyword);
            } catch (\Throwable $e) {
                $this->debug('category_redirect_resolver_threw', [
                    'msg' => $e->getMessage(),
                ]);
            }
        }

        // v1.3.9 — merchandising keyword redirect beats auto category redirect.
        // Seekmodo is asked here only when a category would win otherwise;
        // for other searches its answer names the redirect (onSearchResults).
        if (function_exists('numinix_seekmodo_resolve_merchandising_redirect')) {
            try {
                $merchUrl = numinix_seekmodo_resolve_merchandising_redirect($keyword, (string) $url !== '');
            } catch (\Throwable $e) {
                $this->debug('merch_redirect_resolver_threw', [
                    'msg' => $e->getMessage(),
                ]);
                $merchUrl = null;
            }
            if ($merchUrl !== null && $merchUrl !== '') {
                $url = $merchUrl;
            }
        }
        if ($url === null || $url === '') {
            return;
        }

        $this->issueCategoryRedirect($url, $keyword);
    }

    /**
     * Whether this request may leave the results page for a landing page.
     */
    private function mayRedirect(): bool
    {
        // Already sent here by a redirect whose target is a search page.
        // Following another one could loop.
        if (isset($_GET[self::QUERY_CATEGORY_REDIRECT_KW])) {
            return false;
        }
        // v1.1.1 fix-pack #2 -- the `<seekmodo-suggest>` dropdown stamps
        // `seekmodo_skip_category_redirect=1` on the view-all URL it
        // navigates to when the shopper clicked a keyword-style row
        // (keywords / trending / recent / did_you_mean). The dropdown's
        // own Categories block is the route for "I want the category
        // landing page"; a click on a keyword row is "search the whole
        // catalog for this phrase" intent and should not be overridden
        // by the Klevu/Algolia-parity category redirect below. We honor
        // the marker BEFORE the structured-filter check so the SERP
        // renders even on the bare ?keyword=... shape the suggest
        // bundle emits.
        if (($_GET['seekmodo_skip_category_redirect'] ?? '') === '1') {
            return false;
        }
        // Don't redirect when the shopper has narrowed by structured
        // filter (category, manufacturer, price range, date range) --
        // they've expressed a more specific intent than a bare query
        // string and a redirect would silently drop those filters.
        $structuredKeys = [
            'categories_id', 'manufacturers_id', 'pfrom', 'pto',
            'dfrom', 'dto', 'inc_subcat',
        ];
        foreach ($structuredKeys as $k) {
            $structuredValue = numinix_seekmodo_input_scalar($_GET, $k, '');
            if ($structuredValue !== '' && $structuredValue !== '0') {
                return false;
            }
        }
        // A chosen vehicle narrows the search too.
        if ($this->searchVehicle() !== null) {
            return false;
        }
        // The same goes for the theme's own registered filters (?brand=12).
        return !function_exists('numinix_seekmodo_build_filter_by')
            || numinix_seekmodo_build_filter_by() === null;
    }

    /**
     * @return array{vehicle_id:int, label:string}|null
     */
    private function searchVehicle(): ?array
    {
        return function_exists('numinix_seekmodo_search_vehicle') ? numinix_seekmodo_search_vehicle() : null;
    }

    private function issueCategoryRedirect(string $url, string $keyword): void
    {
        $this->stashCategoryRedirectKeyword($keyword);
        $url = $this->redirectUrlWithKeywordContext($url, $keyword);
        if (function_exists('numinix_seekmodo_issue_redirect')) {
            numinix_seekmodo_issue_redirect($url);
        } elseif (!headers_sent()) {
            header('Location: ' . $url, true, 302);
            exit;
        }
        echo '<script>window.location.href=' . json_encode($url) . ';</script>';
        exit;
    }

    private function redirectUrlWithKeywordContext(string $url, string $keyword): string
    {
        $keyword = trim($keyword);
        if ($keyword === '') {
            return $url;
        }
        $fragment = '';
        $hashPos = strpos($url, '#');
        if ($hashPos !== false) {
            $fragment = substr($url, $hashPos);
            $url = substr($url, 0, $hashPos);
        }
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return $url . $fragment;
        }
        $query = [];
        if (!empty($parts['query'])) {
            parse_str((string) $parts['query'], $query);
        }
        $query[self::QUERY_CATEGORY_REDIRECT_KW] = $keyword;
        $path = (string) ($parts['path'] ?? '');
        $built = $path !== '' ? $path : '/';
        $queryString = http_build_query($query);
        if ($queryString !== '') {
            $built .= '?' . $queryString;
        }
        if (!empty($parts['scheme']) && !empty($parts['host'])) {
            $host = (string) $parts['host'];
            if (isset($parts['port'])) {
                $host .= ':' . (int) $parts['port'];
            }
            $built = $parts['scheme'] . '://' . $host . $built;
        }
        return $built . $fragment;
    }

    private function onSearchResults(&$listingSql, $keywords, &$result): void
    {
        if (!is_object($result)) {
            return;
        }
        // Idempotency guard: if a hand-patched storefront already
        // rewrote the SQL to a gateway-driven IN(...) clause, leave
        // it alone. Belt-and-suspenders for redlinestands; harmless
        // on stock Zen Cart where the native LIKE clause never
        // contains both `products_id IN` and a Seekmodo marker.
        $existingSql = isset($result->sql_query) ? (string) $result->sql_query : (string) $listingSql;
        if ($existingSql !== '' && stripos($existingSql, '/* numinix_seekmodo_observer */') !== false) {
            return;
        }
        // Capture shopper sort from raw QS if HEADER_START was skipped;
        // never trust post-injection $_GET here ($trustGetSort=false).
        if (function_exists('_numinix_seekmodo_remember_shopper_sort_from_request')) {
            _numinix_seekmodo_remember_shopper_sort_from_request(false);
        }
        // Theme/native ORDER BY (Cannapot hardcodes 3=price, 5=date_added).
        if (function_exists('_numinix_seekmodo_capture_native_listing_order')) {
            _numinix_seekmodo_capture_native_listing_order((string) $listingSql);
        }
        $kw = is_string($keywords) ? trim($keywords) : '';
        if ($kw === '') {
            $kw = trim((string) numinix_seekmodo_input_scalar($_GET, 'keyword', ''));
        }
        if ($kw === '') {
            return;
        }

        // Hand-patched integrations (notably Redline's class.search.php)
        // already run the Seekmodo search, apply storefront-specific
        // eligibility rules, and express the final ordered result as a
        // numeric `p.products_id IN (...)` list in the listing SQL. Do
        // not rebuild that set from the raw gateway envelope: doing so
        // drops discontinued/category/title exclusions and makes the
        // observer total disagree with the rows SQL can actually return.
        // Preserve the local SQL/count as authoritative; only replace its
        // ORDER BY when the shopper deliberately chose a column sort.
        if (function_exists('_numinix_seekmodo_extract_listing_product_ids')) {
            $localListingIds = _numinix_seekmodo_extract_listing_product_ids((string) $listingSql);
            if (function_exists('_numinix_seekmodo_local_listing_sql_is_authoritative')
                && _numinix_seekmodo_local_listing_sql_is_authoritative((string) $listingSql, $localListingIds)
            ) {
                $this->adoptLocalIdListingSql($result, (string) $listingSql, $localListingIds);
                return;
            }
        }

        $params = [
            'keyword'                => $kw,
            'search_in_description'  => (string) numinix_seekmodo_input_scalar($_GET, 'search_in_description', ''),
            'categories_id'          => numinix_seekmodo_input_int($_GET, 'categories_id'),
            'manufacturers_id'       => numinix_seekmodo_input_int($_GET, 'manufacturers_id'),
            // Missing pfrom/pto must stay unbound. Defaulting to 0 made
            // every unfiltered SERP `price:>=0 && price:<=0` (STRIN: 3
            // free "guitar" hits vs suggest meta.total ~10k).
            'pfrom'                  => function_exists('numinix_seekmodo_parse_price_bound')
                ? numinix_seekmodo_parse_price_bound($_GET['pfrom'] ?? null)
                : null,
            'pto'                    => function_exists('numinix_seekmodo_parse_price_bound')
                ? numinix_seekmodo_parse_price_bound($_GET['pto'] ?? null)
                : null,
        ];
        if (!$this->mayRedirect()) {
            $params['skip_merchandising_redirect'] = true;
        }

        // Gateway path only when paired / not sticky-unpaid. Enhanced
        // Native must still rewrite the SERP when:
        //   - unpaired / mode=off / missing credentials
        //     (`numinix_seekmodo_enabled()` false)
        //   - sticky trial_expired / over_quota / cancelled
        //     (`Client::shouldPreferLocalSuggest()`)
        //   - gateway null (shadow / breaker / 402 / transport)
        // Typeahead already had this split (v1.1.6 + v1.3.51); SERP
        // wrongly early-returned on !enabled and left Zen Cart's
        // native LIKE + default name sort.
        $envelope = null;
        // Only Seekmodo can filter by vehicle, so then a prefetch asks it too.
        $attemptGateway = !($this->searchVehicle() === null
                && function_exists('numinix_seekmodo_is_http_prefetch_request')
                && numinix_seekmodo_is_http_prefetch_request())
            && (function_exists('numinix_seekmodo_should_attempt_gateway_search')
            ? numinix_seekmodo_should_attempt_gateway_search()
            : (
                function_exists('numinix_seekmodo_enabled')
                && numinix_seekmodo_enabled()
            ));
        if ($attemptGateway && function_exists('numinix_seekmodo_run_search')) {
            $envelope = numinix_seekmodo_run_search($params);
        }
        if (is_array($envelope) && isset($envelope['redirect'])
            && $this->isSearchResultsPage($this->currentMainPage())
        ) {
            $this->issueCategoryRedirect($envelope['redirect'], $kw);
        }
        $display = is_array($envelope) ? ($envelope['display'] ?? null) : null;
        $vehicle = $this->searchVehicle();
        if ($vehicle !== null && !is_array($envelope)) {
            // Seekmodo did not answer. The store's own search cannot tell what
            // fits, so list everything; the picker says so.
            $GLOBALS['_numinix_seekmodo_vehicle_unavailable'] = true;
            $vehicle = null;
        }
        if ($vehicle !== null) {
            $display = ($display ?? []) + ['selected' => [], 'banners' => [], 'filters' => [], 'facets' => [], 'no_results_html' => ''];
            if ($display['selected'] === [] && empty($envelope['products'])) {
                $display['no_results_html'] = '<p>' . sprintf(
                    _numinix_seekmodo_display_text('TEXT_SEEKMODO_VEHICLE_NO_RESULTS', 'No parts in this search fit your %s.'),
                    htmlspecialchars($vehicle['label'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                ) . '</p>';
                $this->rewriteSplitPageResults($result, (string) $this->buildListingSql([0]), 0);
                $this->syncLegacyEsSerpTotal(0, [], true);
                $this->queueSerpDisplay($result, $display);
                return;
            }
        }
        if (is_array($display) && $display['selected'] !== [] && empty($envelope['products'])) {
            // The shopper's filters match nothing. List no products instead
            // of falling back to a search that ignores the filters.
            $this->rewriteSplitPageResults($result, (string) $this->buildListingSql([0]), 0);
            $this->syncLegacyEsSerpTotal(0, [], true);
            $this->queueSerpDisplay($result, $display);
            return;
        }
        // Null / empty / unpaid sticky / unpaired — Enhanced Native.
        // Prefer WHERE-based listing SQL (no ID-list cap) so SERP totals
        // and pagination match the full SQL match set.
        if (!is_array($envelope) || empty($envelope['products']) || !is_array($envelope['products'])) {
            if (
                function_exists('numinix_seekmodo_build_enhanced_native_listing_sql')
                && function_exists('numinix_seekmodo_enhanced_native_count')
            ) {
                $enTotal = numinix_seekmodo_enhanced_native_count($kw);
                $enSql = $enTotal > 0 ? numinix_seekmodo_build_enhanced_native_listing_sql($kw) : null;
                if ($enSql !== null && $enTotal > 0) {
                    if (function_exists('_numinix_seekmodo_mark_serp_relevance_sort')) {
                        _numinix_seekmodo_mark_serp_relevance_sort();
                    }
                    $enPageIds = [];
                    // Stash only the current page for click-position beacons.
                    // Listing SQL already demotes qty=0 (see EN order SQL);
                    // do not re-partition here or beacon ranks diverge from
                    // the rendered listing. Gateway ID-list path still runs
                    // live stock (zen_get_products_stock) before rewrite.
                    if (function_exists('numinix_seekmodo_run_enhanced_native_search')) {
                        $page = max(1, numinix_seekmodo_input_int($_GET, 'page', 1));
                        $perPage = defined('MAX_DISPLAY_PRODUCTS_LISTING')
                            ? (int) constant('MAX_DISPLAY_PRODUCTS_LISTING')
                            : 20;
                        if ($perPage <= 0) {
                            $perPage = 20;
                        }
                        $pageHits = numinix_seekmodo_run_enhanced_native_search($kw, $page, $perPage);
                        if (is_array($pageHits) && !empty($pageHits['product_ids'])) {
                            $enPageIds = $pageHits['product_ids'];
                            $this->stashPositionMap($enPageIds);
                        }
                    }
                    $this->rewriteSplitPageResults($result, $enSql, $enTotal, $enPageIds);
                    return;
                }
            }
            // Legacy fallback: id-list rewrite (older builds / unexpected nulls).
            if (function_exists('numinix_seekmodo_run_enhanced_native_search')) {
                $enhanced = numinix_seekmodo_run_enhanced_native_search($kw, 1, 12500);
                if (is_array($enhanced) && !empty($enhanced['product_ids'])) {
                    $envelope = [
                        'products' => $enhanced['product_ids'],
                        'total' => (int) ($enhanced['total'] ?? count($enhanced['product_ids'])),
                    ];
                }
            }
        }
        if (!is_array($envelope) || empty($envelope['products']) || !is_array($envelope['products'])) {
            // Gateway and Enhanced Native found nothing. Zen Cart's own
            // search may still have; then its page stays as it is.
            if (is_array($display) && isset($result->number_of_rows) && (int) $result->number_of_rows === 0
                && ($display['no_results_html'] !== '' || $display['banners'] !== [])
            ) {
                $this->queueSerpDisplay($result, $display);
            }
            return;
        }
        if ($vehicle === null) {
            $display = $envelope['display'] ?? null;
        }
        $productIds = [];
        foreach ($envelope['products'] as $pid) {
            $intPid = (int) $pid;
            if ($intPid > 0) {
                $productIds[] = $intPid;
            }
        }
        if ($productIds === []) {
            return;
        }
        $stockPolicy = function_exists('numinix_seekmodo_stock_policy_current')
            ? numinix_seekmodo_stock_policy_current()
            : 'demote_unpurchasable';
        $stockPolicyExcludes = in_array($stockPolicy, ['exclude_unpurchasable', 'exclude_all_oos'], true);
        if (function_exists('numinix_seekmodo_catalog_apply_stock_policy_to_ids')) {
            $productIds = numinix_seekmodo_catalog_apply_stock_policy_to_ids($productIds);
        } elseif (function_exists('numinix_seekmodo_catalog_partition_product_ids_live_stock')) {
            $productIds = numinix_seekmodo_catalog_partition_product_ids_live_stock($productIds);
        }
        // An exclude policy can legitimately filter the gateway result set to
        // zero. Use a never-matching IN() predicate rather than returning to
        // Zen Cart's original unfiltered search SQL in that case.
        $sqlIds = $productIds === [] && $stockPolicyExcludes ? [0] : $productIds;
        $rewritten = $this->buildListingSql($sqlIds);
        if ($rewritten === null) {
            return;
        }
        if (function_exists('_numinix_seekmodo_mark_serp_relevance_sort')) {
            _numinix_seekmodo_mark_serp_relevance_sort();
        }
        // Pagination SQL is built from $productIds. Prefer the ID-list
        // length over Typesense `found` when they disagree — a lower
        // forced total (legacy es_products bag / narrow query_by) with a
        // longer IN-list makes the last page return a full page of rows
        // while display_count says "21–34 of 34", and infinite-scroll
        // themes then show "40 of 34".
        $idCount = count($productIds);
        $total = $stockPolicyExcludes
            ? $idCount
            : (isset($envelope['total']) ? (int) $envelope['total'] : $idCount);
        if (!$stockPolicyExcludes && $idCount > $total) {
            $total = $idCount;
        }
        $this->rewriteSplitPageResults($result, $rewritten, $total, $productIds);
        $this->stashPositionMap($productIds);
        if (is_array($display)) {
            $this->queueSerpDisplay($result, $display);
        }
    }

    /**
     * Remember what to show on this results page, and keep Zen Cart on it.
     *
     * Right after NOTIFY_SEARCH_RESULTS the core redirects to the search
     * form when the row count is 0, and may redirect to the product when it
     * is 1. Neither may happen when there is something to show for no
     * results, or a filter the shopper must be able to remove. The core
     * only compares the count with 0 and 1, so it reads -1 until
     * NOTIFY_HEADER_END_ADVANCED_SEARCH_RESULTS restores the real number.
     */
    private function queueSerpDisplay($result, array $display): void
    {
        if (!$this->isSearchResultsPage($this->currentMainPage()) || $this->requiresZenCart157SearchFallback()) {
            return;
        }
        $rows = (int) $result->number_of_rows;
        $this->serpDisplay = [$display, $rows === 0];
        if ($rows === 0) {
            // Otherwise the impression beacon would report the previous search.
            $this->stashPositionMap([]);
        }
        $hasContent = $display['selected'] !== [] || $display['banners'] !== [] || $display['no_results_html'] !== '';
        if (($rows === 0 && $hasContent)
            || ($rows === 1 && ($display['selected'] !== [] || $this->searchVehicle() !== null))
        ) {
            $this->heldResult = [$result, $rows];
            $result->number_of_rows = -1;
        }
    }

    private function releaseResultsPage(): void
    {
        if ($this->heldResult === null) {
            return;
        }
        [$result, $rows] = $this->heldResult;
        $this->heldResult = null;
        $result->number_of_rows = $rows;
        // Zen Cart 2.2.1+ copies the count for its page script.
        if (isset($GLOBALS['search_result_number_of_rows'])) {
            $GLOBALS['search_result_number_of_rows'] = $rows;
        }
    }

    /**
     * Buffer the page from here, before any theme output, so the blocks can
     * be placed on the server in any theme: no script, no layout jump.
     */
    private function startSerpDisplay(): void
    {
        if ($this->serpDisplay === null || $this->serpBufferLevel > 0) {
            return;
        }
        [$display, $empty] = $this->serpDisplay;
        // Built now: an output callback may not start buffers of its own.
        $parts = numinix_seekmodo_display_parts($display, $empty);
        if ($parts === []) {
            return;
        }
        $level = &$this->serpBufferLevel;
        $held = '';
        ob_start(static function (string $chunk, int $phase) use ($parts, &$held, &$level): string {
            // Discarded output (ob_clean) must stay discarded.
            $held = ($phase & PHP_OUTPUT_HANDLER_CLEAN) !== 0 ? '' : $held . $chunk;
            if (($phase & PHP_OUTPUT_HANDLER_FINAL) === 0) {
                // An early flush: keep it until the page is complete.
                return '';
            }
            $level = 0;
            try {
                return numinix_seekmodo_display_place($held, $parts);
            } catch (\Throwable $e) {
                return $held;
            }
        });
        $this->serpBufferLevel = ob_get_level();
    }

    private function endSerpDisplay(): void
    {
        // When the theme has its own buffer open, PHP ends ours later.
        if ($this->serpBufferLevel > 0 && ob_get_level() === $this->serpBufferLevel) {
            ob_end_flush();
        }
    }

    /**
     * NOTIFY_HEADER_END_ADVANCED_SEARCH_RESULTS handler. Best-effort
     * SERP impression beacon. We have access to the keyword param
     * and read the position-map we just stashed in $_SESSION (only
     * populated when the gateway swap actually fired) to recover the
     * visible products_ids.
     */
    private function onSerpRendered($keywords): void
    {
        // HEADER_END is after Zen Cart's PRODUCT_LISTING_DEFAULT_SORT_ORDER
        // injection (and after ZC 2.2 restores $_GET['sort'] from its own
        // SearchOptions). Reassert relevance only when this request's SERP
        // was actually supplied by the connector; marking a stock-native
        // result set would make page 2 use a different order from page 1.
        if (!empty($GLOBALS['numinix_seekmodo_serp_results_rewritten'])
            && function_exists('_numinix_seekmodo_mark_serp_relevance_sort')
        ) {
            _numinix_seekmodo_mark_serp_relevance_sort();
        }

        // The click beacon is emitted only from NOTIFY_FOOTER_END. Header
        // hooks run before the template's doctype; printing script output
        // here forces quirks mode and prevents Zen Cart from sending headers.
        if (!function_exists('numinix_seekmodo_mirror_serp_impression')) {
            return;
        }
        $positions = $_SESSION[self::SESSION_POSITION_MAP_KEY] ?? null;
        if (!is_array($positions) || $positions === []) {
            return;
        }
        $kw = is_string($keywords) ? trim($keywords) : '';
        if ($kw === '') {
            $kw = trim((string) numinix_seekmodo_input_scalar($_GET, 'keyword', ''));
        }
        if ($kw === '') {
            return;
        }
        // Stable rank order: positions map values are 1-based ranks;
        // sort by value asc to recover the original SERP order.
        asort($positions, SORT_NUMERIC);
        $productIds = array_map('intval', array_keys($positions));
        // Trim to the rendered page size — splitPageResults' default
        // is MAX_DISPLAY_PRODUCTS_LISTING but reading that constant
        // is an extra coupling; we cap at the position-map limit.
        if (count($productIds) > self::POSITION_MAP_LIMIT) {
            $productIds = array_slice($productIds, 0, self::POSITION_MAP_LIMIT);
        }
        numinix_seekmodo_mirror_serp_impression($kw, $productIds, [
            'surface' => 'results',
        ]);
    }

    /**
     * NOTIFY_HEADER_START_PRODUCT_INFO handler. When the shopper
     * arrives on a product page from one of our gateway-driven
     * surfaces (search results page OR ajax search suggest dropdown),
     * fire a click beacon with the right `surface` label.
     *
     * Detection has two arms:
     *
     *   surface=results — the canonical SERP click. Both must hold:
     *     1. Session position-map has the products_id.
     *     2. HTTP_REFERER points at the search-results page on this
     *        storefront (advanced_search_result / FILENAME_SEARCH).
     *
     *   surface=suggest — the ajax suggest dropdown click. The
     *     dropdown is rendered from `ajax/ajax_search.php` which
     *     also hits `pages/search_result/header_php.php` and fires
     *     `NOTIFY_SEARCH_RESULTS`, so the same SQL-rewrite path
     *     stashes a position-map for the ajax response. When the
     *     shopper clicks an item the navigation comes from whatever
     *     page hosted the search bar (homepage, category, cart…),
     *     NOT from a SERP — so the local-SERP referer check fails.
     *     We light the suggest path when:
     *       1. Position-map has the products_id.
     *       2. Referer is the same storefront BUT NOT the SERP
     *          (i.e. the shopper came from an in-site page that
     *          contained the search bar, which is the only place
     *          ajax suggest results are shown).
     *
     * A shopper deep-linking into a product or arriving from an
     * external search engine has no position-map for that products_id
     * and falls through both arms — no click is recorded.
     *
     * The `surface` field flows through into the trainer's graded-
     * label data so search clicks and suggest clicks can be valued
     * differently in LTR. (See `numinix_seekmodo_events_lib.php`
     * `numinix_seekmodo_mirror_click()` — the meta array is forwarded
     * to the gateway's `/v1/events click` body.)
     */
    private function onProductInfo(): void
    {
        if (!function_exists('numinix_seekmodo_mirror_click')) {
            return;
        }
        $productsId = $this->productsIdFromRequest();
        if ($productsId <= 0) {
            return;
        }
        // The SERP beacon already posted this click (see
        // emitSerpClickBeacon). Recording it again here would double it.
        if ($this->serpBeaconAlreadyRecordedClick($productsId)) {
            return;
        }
        $isLocalSerp = $this->referrerIsLocalSerp();
        $isLocalReferer = $this->referrerIsSameHost();
        $current = function_exists('numinix_seekmodo_current_search_event')
            ? numinix_seekmodo_current_search_event()
            : null;
        $kw = is_array($current) && isset($current['keyword'])
            ? (string) $current['keyword']
            : '';
        if ($kw === '') {
            $kw = $this->keywordFromReferer();
        }
        $positions = $_SESSION[self::SESSION_POSITION_MAP_KEY] ?? null;
        $hasPosition = is_array($positions) && isset($positions[$productsId]);

        // Competitor-rendered SERP (Klevu / legacy search UI): attribute
        // when the referer is our search-results page and we have a
        // gateway search context from the shadow or enforce pass.
        if ($isLocalSerp && $kw !== '') {
            $position = $hasPosition ? (int) $positions[$productsId] : 0;
            $surface = $hasPosition ? 'results' : 'competitor_serp';
            numinix_seekmodo_mirror_click(
                $kw,
                $productsId,
                $position,
                null,
                ['surface' => $surface]
            );
            return;
        }

        if (!$hasPosition || !$isLocalReferer || $kw === '') {
            return;
        }
        $position = (int) $positions[$productsId];
        $surface = $isLocalSerp ? 'results' : 'suggest';
        numinix_seekmodo_mirror_click(
            $kw,
            $productsId,
            $position,
            null,
            ['surface' => $surface]
        );
    }

    /**
     * True when the SERP click beacon set the handshake cookie for this
     * products_id within the last minute, i.e. it already mirrored the
     * click for this navigation.
     */
    private function serpBeaconAlreadyRecordedClick(int $productsId): bool
    {
        $raw = (string) numinix_seekmodo_input_scalar($_COOKIE, self::CLICK_HANDSHAKE_COOKIE, '');
        if ($raw === '') {
            return false;
        }
        $parts = explode(':', $raw, 2);

        return count($parts) === 2 && (int) $parts[0] === $productsId;
    }

    /**
     * Recover the search keyword from HTTP_REFERER when the session
     * search-event row has expired between SERP render and click.
     */
    private function keywordFromReferer(): string
    {
        $referer = isset($_SERVER['HTTP_REFERER']) ? (string) $_SERVER['HTTP_REFERER'] : '';
        if ($referer === '') {
            return '';
        }
        $parts = parse_url($referer);
        if (!is_array($parts) || empty($parts['query'])) {
            return '';
        }
        parse_str((string) $parts['query'], $query);
        foreach (['keyword', 'search_query', 'q'] as $key) {
            if (!isset($query[$key])) {
                continue;
            }
            $kw = trim((string) numinix_seekmodo_input_scalar($query, $key, ''));
            if ($kw !== '') {
                return $kw;
            }
        }
        return '';
    }

    /**
     * Resolve products_id from query string or SEO slug paths
     * (Numinix-style `/product-name-921` URLs without ?products_id=).
     */
    private function productsIdFromRequest(): int
    {
        $productsIdRaw = numinix_seekmodo_input_scalar($_GET, 'products_id');
        if ($productsIdRaw !== null && is_numeric($productsIdRaw)) {
            $id = (int) $productsIdRaw;
            if ($id > 0) {
                return $id;
            }
        }
        $uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';
        if ($uri === '') {
            return 0;
        }
        if (preg_match('#/(\d+)(?:\.html|/|$|\?)#', $uri, $m)) {
            return (int) $m[1];
        }
        if (preg_match('#-(\d+)(?:\?|\#|/|$)#', $uri, $m)) {
            return (int) $m[1];
        }
        return 0;
    }

    /**
     * Zen Cart 1.5.7 search fallback. Core 1.5.7 does not fire
     * NOTIFY_SEARCH_RESULTS; it fires NOTIFY_SEARCH_ORDERBY_STRING just
     * before constructing splitPageResults. header_php.php is required in
     * index.php's global scope, so rewriting $GLOBALS['listing_sql'] here
     * changes the query the constructor is about to receive. Reuse the
     * normal search handler with a lightweight result placeholder; the real
     * splitPageResults object then paginates the rewritten query itself.
     */
    private function onSearchOrderByString($listingSql): void
    {
        if (!$this->requiresZenCart157SearchFallback() || !is_string($listingSql) || $listingSql === '') {
            return;
        }
        $placeholder = new \stdClass();
        $placeholder->sql_query = $listingSql;
        $placeholder->number_of_rows = 0;
        $placeholder->number_of_pages = 1;
        $placeholder->current_page_number = 1;
        $keywords = trim((string) numinix_seekmodo_input_scalar($_GET, 'keyword', ''));
        $this->onSearchResults($listingSql, $keywords, $placeholder);
    }

    /**
     * True only for the Zen Cart 1.5.7 series, whose stock search header
     * lacks NOTIFY_SEARCH_RESULTS. Later cores use that later hook instead.
     */
    private function requiresZenCart157SearchFallback(): bool
    {
        if (!defined('PROJECT_VERSION_MAJOR') || !defined('PROJECT_VERSION_MINOR')) {
            return false;
        }
        if ((string) constant('PROJECT_VERSION_MAJOR') !== '1') {
            return false;
        }
        return preg_match('/^5\.7(?:\D|$)/', (string) constant('PROJECT_VERSION_MINOR')) === 1;
    }

    /**
     * NOTIFIER_CART_ADD_CART_END handler. Stock Zen Cart passes
     * (null, products_id, qty); Numinix/KIP forks may preserve the older
     * (products_id, qty) positioning or add via multi-add request shapes.
     */
    private function onCartAdd($param1, $param2 = null, $param3 = null): void
    {
        if (!function_exists('numinix_seekmodo_mirror_add_to_cart')) {
            return;
        }
        [$productsRaw, $qtyRaw] = $this->resolveCartNotifierPayload($param1, $param2, $param3);
        $productsId = $this->resolveCartProductsId($productsRaw);
        if ($productsId <= 0) {
            return;
        }
        $opts = [];
        $qty = 0;
        $postQty = numinix_seekmodo_input_scalar($_POST, 'cart_quantity');
        $getQty = numinix_seekmodo_input_scalar($_GET, 'cart_quantity');
        if ($qtyRaw !== null && is_numeric($qtyRaw)) {
            $qty = (int) $qtyRaw;
        } elseif ($postQty !== null && is_numeric($postQty)) {
            $qty = (int) $postQty;
        } elseif ($getQty !== null && is_numeric($getQty)) {
            $qty = (int) $getQty;
        }
        if ($qty > 0) {
            $opts['qty'] = $qty;
        }
        numinix_seekmodo_mirror_add_to_cart($productsId, $opts);
    }

    /**
     * Map cart notifier args to (products_id/uprid, qty). Stock Zen Cart
     * reserves $param1 for a null params value; products_id is $param2.
     * Resolve only notifier arguments here because SEO product URLs always
     * carry a request products_id that is unrelated to the notifier arity.
     *
     * @return array{0:mixed,1:mixed}
     */
    private function resolveCartNotifierPayload($param1, $param2, $param3): array
    {
        if ($this->normalizeProductsId($param1) > 0) {
            return [$param1, $param2];
        }
        if ($param2 !== null && $this->normalizeProductsId($param2) > 0) {
            return [$param2, $param3];
        }
        return [$param1, $param2];
    }

    /**
     * Resolve a numeric products_id from the cart notifier arg and request
     * fallbacks. Handles attribute uprids via zen_get_prid() when available.
     */
    private function resolveCartProductsId($param): int
    {
        $fromParam = $this->normalizeProductsId($param);
        if ($fromParam > 0) {
            return $fromParam;
        }
        foreach (['products_id', 'pid'] as $key) {
            $getId = numinix_seekmodo_input_scalar($_GET, $key);
            if ($getId !== null && is_numeric($getId)) {
                $id = (int) $getId;
                if ($id > 0) {
                    return $id;
                }
            }
        }
        $postId = numinix_seekmodo_input_scalar($_POST, 'products_id');
        if ($postId !== null && is_numeric($postId)) {
            $id = (int) $postId;
            if ($id > 0) {
                return $id;
            }
        }
        if (isset($_POST['products_id']) && is_array($_POST['products_id'])) {
            foreach ($_POST['products_id'] as $key => $val) {
                if (!is_numeric($val) || (float) $val <= 0) {
                    continue;
                }
                $id = $this->normalizeProductsId($key);
                if ($id > 0) {
                    return $id;
                }
            }
        }
        if (isset($_POST['cart']) && is_array($_POST['cart'])) {
            foreach (array_keys($_POST['cart']) as $key) {
                $id = $this->normalizeProductsId($key);
                if ($id > 0) {
                    return $id;
                }
            }
        }
        return 0;
    }

    /**
     * @param mixed $raw products_id int, uprid string, or line array
     */
    private function normalizeProductsId($raw): int
    {
        if (is_array($raw)) {
            if (isset($raw['products_id'])) {
                return $this->normalizeProductsId($raw['products_id']);
            }
            if (isset($raw['id'])) {
                return $this->normalizeProductsId($raw['id']);
            }
            return 0;
        }
        if (is_int($raw)) {
            return $raw > 0 ? $raw : 0;
        }
        if (is_float($raw)) {
            $n = (int) $raw;
            return $n > 0 ? $n : 0;
        }
        if (!is_string($raw) && !is_numeric($raw)) {
            return 0;
        }
        $s = trim((string) $raw);
        if ($s === '' || !preg_match('/^[0-9a-f:.]+$/i', $s)) {
            return 0;
        }
        if (function_exists('zen_get_prid')) {
            return (int) zen_get_prid($s);
        }
        if (preg_match('/^(\d+)/', $s, $m)) {
            return (int) $m[1];
        }
        return is_numeric($s) ? (int) $s : 0;
    }

    /**
     * NOTIFY_CHECKOUT_PROCESS_AFTER_ORDER_CREATE_ADD_PRODUCTS dispatcher.
     * Zen Cart cores and Numinix forks disagree on notifier arity — accept
     * every shape we've seen in production so purchase events actually fire.
     */
    private function onCheckoutProductsAdded($param1, $param2, $param3 = null): void
    {
        // Stock ZC per-line notify: ($orders_id, $insert_id, $lineArray)
        if (is_array($param3) && (isset($param3['products_id']) || isset($param3['id']))) {
            $lineItemId = is_numeric($param2) ? (int) $param2 : 0;
            $this->onPurchaseLine($param1, $param3, '', $lineItemId);
            return;
        }
        // Per-line with the product row in param2.
        if (is_array($param2) && (isset($param2['products_id']) || isset($param2['id']))) {
            $this->onPurchaseLine($param1, $param2);
            return;
        }
        // Redline / fork: single notify($insert_id, $order) after create_add_products().
        if (is_object($param2) && isset($param2->products) && is_array($param2->products)) {
            $orderId = 0;
            if (isset($param2->orderId) && is_numeric($param2->orderId)) {
                $orderId = (int) $param2->orderId;
            } elseif (isset($param2->info['order_id']) && is_numeric($param2->info['order_id'])) {
                $orderId = (int) $param2->info['order_id'];
            } elseif (is_numeric($param1)) {
                $orderId = (int) $param1;
            }
            $currency = $this->resolveOrderCurrency($param2);
            $currencyValue = $this->resolveOrderCurrencyValue($param2, $currency);
            foreach ($param2->products as $line) {
                if (!is_array($line)) {
                    continue;
                }
                $this->onPurchaseLine($orderId, $line, $currency, 0, $currencyValue);
            }
            return;
        }

        // PayPal saved-card recurring and some fork cores fire
        // NOTIFY_CHECKOUT_PROCESS_AFTER_ORDER_CREATE_ADD_PRODUCTS with
        // zero args after create_add_products() — recover from $order.
        global $order;
        if (!is_object($order) || !isset($order->products) || !is_array($order->products)) {
            return;
        }
        $orderId = 0;
        if (isset($_SESSION['order_number_created']) && is_numeric($_SESSION['order_number_created'])) {
            $orderId = (int) $_SESSION['order_number_created'];
        } elseif (isset($order->orderId) && is_numeric($order->orderId)) {
            $orderId = (int) $order->orderId;
        } elseif (is_numeric($param1)) {
            $orderId = (int) $param1;
        }
        $currency = $this->resolveOrderCurrency($order);
        $currencyValue = $this->resolveOrderCurrencyValue($order, $currency);
        foreach ($order->products as $line) {
            if (!is_array($line)) {
                continue;
            }
            $this->onPurchaseLine($orderId, $line, $currency, 0, $currencyValue);
        }
    }

    /**
     * Ship one purchase graded-label event for a single order line.
     *
     * @param int   $ordersId
     * @param array $orderProductsArray  Zen Cart line tuple (`products_id`
     *                                   or cart-style `id`).
     */
    private function onPurchaseLine($ordersId, $orderProductsArray, string $currency = '', int $lineItemId = 0, float $currencyValue = 0.0): void
    {
        if (!function_exists('numinix_seekmodo_mirror_purchase')) {
            return;
        }
        if (!is_array($orderProductsArray)) {
            return;
        }
        $productsId = 0;
        if (isset($orderProductsArray['products_id'])) {
            $productsId = (int) $orderProductsArray['products_id'];
        } elseif (isset($orderProductsArray['id'])) {
            $productsId = (int) $orderProductsArray['id'];
        }
        if ($productsId <= 0) {
            return;
        }
        $opts = [];
        $qty = 1.0;
        if (isset($orderProductsArray['qty']) && is_numeric($orderProductsArray['qty']) && (float) $orderProductsArray['qty'] > 0) {
            $qty = (float) $orderProductsArray['qty'];
        } elseif (isset($orderProductsArray['products_quantity']) && is_numeric($orderProductsArray['products_quantity']) && (float) $orderProductsArray['products_quantity'] > 0) {
            $qty = (float) $orderProductsArray['products_quantity'];
        }
        $qtyInt = max(1, (int) round($qty));
        $opts['qty'] = $qtyInt;
        if ($lineItemId <= 0 && isset($orderProductsArray['orders_products_id']) && is_numeric($orderProductsArray['orders_products_id'])) {
            $lineItemId = (int) $orderProductsArray['orders_products_id'];
        }
        if ($currency === '') {
            $currency = $this->resolveOrderCurrency();
        }
        if ($currencyValue <= 0.0) {
            $currencyValue = $this->resolveOrderCurrencyValue(null, $currency);
        }

        $unitPrice = null;
        if (isset($orderProductsArray['final_price']) && is_numeric($orderProductsArray['final_price'])) {
            $unitPrice = (float) $orderProductsArray['final_price'];
        } elseif (isset($orderProductsArray['price']) && is_numeric($orderProductsArray['price'])) {
            $unitPrice = (float) $orderProductsArray['price'];
        }
        if ($unitPrice !== null) {
            $onetime = (isset($orderProductsArray['onetime_charges']) && is_numeric($orderProductsArray['onetime_charges']))
                ? (float) $orderProductsArray['onetime_charges']
                : 0.0;
            // Canonical top-level price is unit-priced: the gateway
            // multiplies it by qty before storing the line total. Fold
            // one-time line charges into the effective unit price so the
            // stored line total still matches what the shopper paid.
            $lineTotal = ($unitPrice * $qty) + $onetime;
            if ($currencyValue > 0.0) {
                $lineTotal *= $currencyValue;
            } else {
                // Zen Cart stores product/final_price in the shop's base
                // currency. If the order rate is unavailable we must not
                // label that base amount with the shopper's display currency.
                $baseCurrency = defined('DEFAULT_CURRENCY') ? strtoupper(trim((string) DEFAULT_CURRENCY)) : '';
                $currency = preg_match('/^[A-Z]{3}$/', $baseCurrency) === 1 ? $baseCurrency : '';
            }
            $opts['price'] = round($lineTotal / $qtyInt, 6);
        }
        if ($ordersId > 0) {
            $orderToken = function_exists('numinix_seekmodo_order_token')
                ? numinix_seekmodo_order_token((int) $ordersId)
                : '';
            if ($orderToken !== '') {
                $opts['order_id'] = $orderToken;
            }
        }
        if ($currency !== '') {
            $opts['currency'] = $currency;
        }
        $opts['extra'] = ['source' => 'zencart_order_observer'];
        if ($lineItemId > 0) {
            $opts['extra']['line_item_id'] = (string) $lineItemId;
        }
        numinix_seekmodo_mirror_purchase($productsId, $opts);
    }

    /**
     * Best-effort order currency exchange-rate lookup. Zen Cart keeps
     * product prices and orders_products.final_price in the store base
     * currency; info.currency_value is the multiplier used when displaying
     * the shopper's selected currency.
     *
     * @param object|null $orderObj
     */
    private function resolveOrderCurrencyValue($orderObj = null, string $currency = ''): float
    {
        if ($orderObj === null) {
            global $order;
            $orderObj = $order ?? null;
        }
        $candidates = [];
        if (is_object($orderObj)) {
            if (isset($orderObj->info) && is_array($orderObj->info)) {
                $candidates[] = $orderObj->info['currency_value'] ?? null;
            }
            $candidates[] = $orderObj->currency_value ?? null;
        }
        if ($currency !== '') {
            global $currencies;
            if (isset($currencies) && is_object($currencies) && isset($currencies->currencies) && is_array($currencies->currencies)) {
                $row = $currencies->currencies[$currency] ?? null;
                if (is_array($row)) {
                    $candidates[] = $row['value'] ?? null;
                }
            }
        }
        foreach ($candidates as $candidate) {
            if (is_numeric($candidate) && (float) $candidate > 0.0) {
                return (float) $candidate;
            }
        }
        return 0.0;
    }

    /**
     * Best-effort order currency lookup across stock Zen Cart and the
     * fork order object shapes that reach the checkout notifier.
     *
     * @param object|null $orderObj
     */
    private function resolveOrderCurrency($orderObj = null): string
    {
        if ($orderObj === null) {
            global $order;
            $orderObj = $order ?? null;
        }
        $candidates = [];
        if (is_object($orderObj)) {
            if (isset($orderObj->info) && is_array($orderObj->info)) {
                $candidates[] = $orderObj->info['currency'] ?? null;
                $candidates[] = $orderObj->info['order_currency'] ?? null;
            }
            $candidates[] = $orderObj->currency ?? null;
        }
        if (isset($_SESSION['currency'])) {
            $candidates[] = $_SESSION['currency'];
        }
        if (defined('DEFAULT_CURRENCY')) {
            $candidates[] = DEFAULT_CURRENCY;
        }
        foreach ($candidates as $candidate) {
            if (!is_scalar($candidate)) {
                continue;
            }
            $currency = strtoupper(trim((string) $candidate));
            if (preg_match('/^[A-Z]{3}$/', $currency) === 1) {
                return $currency;
            }
        }
        return '';
    }

    /**
     * Adopt a hand-patched storefront's numeric-ID listing SQL instead of
     * rebuilding the result from the raw gateway envelope.
     *
     * The incoming SQL is the authoritative local result set: stores that
     * integrate Seekmodo inside class.search.php have already applied their
     * legacy eligibility rules (discontinued products/categories, hidden or
     * empty categories, title-match supplements, attribute intersections)
     * before constructing `p.products_id IN (...)`. Rebuilding from the
     * gateway envelope loses those rules and can make the observer total
     * larger than the rows the DB is eligible to return, which reshuffles
     * or repeats page boundaries.
     *
     * Relevance leaves both SQL and count untouched. A deliberate shopper
     * column sort only replaces the trailing ORDER BY, preserving every
     * JOIN/WHERE constraint and the splitPageResults count that was
     * calculated from that same SQL.
     *
     * @param int[] $productIds Ordered candidate ids from the local IN list.
     */
    private function adoptLocalIdListingSql($result, string $listingSql, array $productIds): void
    {
        $GLOBALS['numinix_seekmodo_serp_results_rewritten'] = true;
        $this->stashPositionMap($productIds);
        if (isset($result->number_of_rows) && is_numeric($result->number_of_rows)) {
            $this->syncLegacyEsSerpTotal((int) $result->number_of_rows, $productIds, true);
        }
        if ($productIds === []) {
            // A never-matching local filter intersection is authoritative;
            // no sort rewrite or gateway refill is needed.
            return;
        }

        if (!function_exists('_numinix_seekmodo_query_sort_value')
            || !function_exists('_numinix_seekmodo_is_relevance_sort_value')
            || !function_exists('_numinix_seekmodo_listing_order_sql')
            || !function_exists('_numinix_seekmodo_replace_listing_order_clause')
        ) {
            return;
        }

        $requested = _numinix_seekmodo_query_sort_value();
        $explicitSortby = function_exists('_numinix_seekmodo_explicit_sortby_order_requested')
            && _numinix_seekmodo_explicit_sortby_order_requested();
        $explicitDisplayOrder = function_exists('_numinix_seekmodo_explicit_display_order_requested')
            && _numinix_seekmodo_explicit_display_order_requested();
        if (!$explicitSortby && !$explicitDisplayOrder && _numinix_seekmodo_is_relevance_sort_value($requested)) {
            if (function_exists('_numinix_seekmodo_mark_serp_relevance_sort')) {
                _numinix_seekmodo_mark_serp_relevance_sort();
            }
            return;
        }

        $orderSql = _numinix_seekmodo_listing_order_sql($productIds);
        if ($orderSql === ''
            || (function_exists('_numinix_seekmodo_order_uses_field_products_id')
                && _numinix_seekmodo_order_uses_field_products_id($orderSql))
        ) {
            // The source query is already relevance ordered; an unmapped or
            // invalid sort falls back to that ordering rather than breaking
            // the locally eligible set.
            return;
        }

        $rewritten = _numinix_seekmodo_replace_listing_order_clause($listingSql, $orderSql);
        if ($rewritten === null || $rewritten === $listingSql) {
            return;
        }
        // product_listing.php re-splits from this global. The split object
        // keeps its original number_of_rows / number_of_pages because ORDER
        // BY cannot change the cardinality of the preserved WHERE set.
        $GLOBALS['listing_sql'] = $rewritten;
        if (isset($result->sql_query)) {
            $resultSql = _numinix_seekmodo_replace_listing_order_clause((string) $result->sql_query, $orderSql);
            $result->sql_query = $resultSql !== null ? $resultSql : $rewritten;
        }
    }

    /**
     * Build a `SELECT ... FROM products p ... WHERE p.products_id IN (...)
     * ORDER BY FIELD(p.products_id, ...)` clause that mirrors the column
     * shape Zen Cart's stock listing template expects.
     *
     * The stock listing module (`includes/modules/product_listing.php`)
     * iterates `$listing` row-at-a-time and dereferences:
     *
     *   p.products_id, p.products_image, p.products_type, p.master_categories_id,
     *   p.products_quantity, p.products_quantity_order_min,
     *   p.products_quantity_order_units, pd.products_name,
     *   pd.products_description, p.products_model, p.products_price,
     *   p.products_tax_class_id, p.products_priced_by_attribute,
     *   p.product_is_call, p.product_is_always_free_shipping,
     *   p.products_qty_box_status, p.manufacturers_id, m.manufacturers_name,
     *   p.products_date_added, p.products_status, p.products_sort_order,
     *   p.final_price (alias)
     *
     * Producing exactly that envelope keeps us drop-in compatible with
     * any storefront template the operator has customised. We also
     * bind `language_id = (int) $_SESSION['languages_id']` so multi-
     * language sites stay sane.
     *
     * Returns null when the products list is empty or oversized
     * (defensive — a runaway list would blow the SQL parser anyway).
     *
     * @param int[] $productIds  Already-validated, ordered.
     */
    private function buildListingSql(array $productIds): ?string
    {
        if (function_exists('numinix_seekmodo_build_listing_sql')) {
            return numinix_seekmodo_build_listing_sql($productIds);
        }
        if ($productIds === []) {
            return null;
        }
        // Hard cap matches the gateway connector's max_pages * page_size
        // ceiling (50 * 250 = 12,500). MariaDB's max_allowed_packet
        // and ORDER BY FIELD() arg count both stay comfortably under
        // their defaults at this size.
        if (count($productIds) > 12500) {
            $productIds = array_slice($productIds, 0, 12500);
        }
        $idCsv = implode(',', $productIds);
        $langId = isset($_SESSION['languages_id']) ? (int) $_SESSION['languages_id'] : 1;
        $sql = "SELECT /* numinix_seekmodo_observer */"
            . " p.products_id, p.products_image, p.products_type, p.master_categories_id,"
            . " p.products_quantity, p.products_quantity_order_min,"
            . " p.products_quantity_order_units, pd.products_name,"
            . " pd.products_description, p.products_model, p.products_price,"
            . " p.products_tax_class_id, p.products_priced_by_attribute,"
            . " p.product_is_call, p.product_is_always_free_shipping,"
            . " p.products_qty_box_status, p.manufacturers_id, m.manufacturers_name,"
            . " p.products_date_added, p.products_status, p.products_sort_order,"
            . " IF(s.status = 1, s.specials_new_products_price, p.products_price) AS final_price"
            . " FROM " . TABLE_PRODUCTS . " p"
            . " LEFT JOIN " . TABLE_MANUFACTURERS . " m ON p.manufacturers_id = m.manufacturers_id"
            . " LEFT JOIN " . TABLE_SPECIALS . " s ON s.products_id = p.products_id"
            . " INNER JOIN " . TABLE_PRODUCTS_DESCRIPTION . " pd ON pd.products_id = p.products_id"
            . " WHERE p.products_status = 1"
            . " AND pd.language_id = " . $langId
            . " AND p.products_id IN (" . $idCsv . ")"
            . (function_exists('_numinix_seekmodo_listing_order_sql')
                ? _numinix_seekmodo_listing_order_sql($productIds)
                : " ORDER BY FIELD(p.products_id, " . $idCsv . ")");
        return $sql;
    }

    /**
     * Push the rewritten SQL into the splitPageResults instance and
     * refresh the pagination so number_of_rows reflects the gateway's
     * total. We deliberately don't re-execute the count query —
     * splitPageResults' constructor would otherwise issue a `SELECT
     * COUNT(...)` against the rewritten clause, which we already know
     * the answer to.
     *
     * splitPageResults exposes `sql_query`, `number_of_rows`,
     * `number_of_pages`, and `current_page_number` as public
     * properties on every Zen Cart version that has the class (which
     * is all of v1.5.x and v2.x). We update them in place so the SERP
     * header templates that read `$result->number_of_rows` stay in sync.
     *
     * IMPORTANT: product_listing.php (stock + most custom themes)
     * rebuilds a *second* splitPageResults from the global
     * `$listing_sql` string, not from `$result`. NOTIFY_SEARCH_RESULTS
     * passes `$listing_sql` as notifier param1 (by-value), so assigning
     * it in the observer cannot update the caller's local. We must
     * rewrite `$GLOBALS['listing_sql']` so the listing grid +
     * "1 – N of M items" pagination use Seekmodo's ORDER BY FIELD SQL.
     */
    /**
     * @param int[] $productIds Ordered gateway ids when available.
     */
    private function rewriteSplitPageResults($result, string $sql, int $total, array $productIds = []): void
    {
        $GLOBALS['numinix_seekmodo_serp_results_rewritten'] = true;
        $result->sql_query = $sql;
        $result->number_of_rows = $total;
        // See method docblock — listing module re-splits from this global.
        $GLOBALS['listing_sql'] = $sql;
        $this->syncLegacyEsSerpTotal($total, $productIds);
        $perPage = 0;
        if (defined('MAX_DISPLAY_PRODUCTS_LISTING')) {
            $perPage = (int) MAX_DISPLAY_PRODUCTS_LISTING;
        }
        if ($perPage <= 0) {
            $perPage = 20;
        }
        $result->number_of_pages = (int) max(1, ceil($total / $perPage));
        // current_page_number was already initialised by the
        // splitPageResults constructor from the `page` GET param;
        // leave it.
    }

    /**
     * Keep legacy Typesense/elasticsearch SERP bags aligned with the
     * Seekmodo swap so custom product_listing modules that pass
     * `['total' => $es_products_id_2['total']]` into splitPageResults
     * do not clobber the gateway count.
     *
     * @param int[] $productIds
     */
    private function syncLegacyEsSerpTotal(int $total, array $productIds, bool $syncEmptyProducts = false): void
    {
        global $es_products_id_2;
        $bags = [];
        if (isset($GLOBALS['es_products_id_2']) && is_array($GLOBALS['es_products_id_2'])) {
            $bags[] =& $GLOBALS['es_products_id_2'];
        }
        if (isset($es_products_id_2) && is_array($es_products_id_2)) {
            $bags[] =& $es_products_id_2;
        }
        foreach ($bags as &$bag) {
            $bag['total'] = $total;
            if ($productIds !== [] || $syncEmptyProducts) {
                $bag['products'] = $productIds;
            }
        }
        unset($bag);
    }

    /**
     * Stash the products_id -> 1-based position map in $_SESSION so
     * the click hook can attribute a product-info page view to its
     * SERP rank. Capped at POSITION_MAP_LIMIT to bound session
     * growth.
     *
     * @param int[] $productIds  Ordered (rank 1 first).
     */
    private function stashPositionMap(array $productIds): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }
        $map = [];
        $rank = 0;
        foreach ($productIds as $pid) {
            $rank++;
            if ($rank > self::POSITION_MAP_LIMIT) {
                break;
            }
            $map[(int) $pid] = $rank;
        }
        $_SESSION[self::SESSION_POSITION_MAP_KEY] = $map;
    }

    /**
     * True when HTTP_REFERER points at this same storefront's
     * hostname. Looser than `referrerIsLocalSerp()` — used as the
     * "click came from somewhere on our site" signal for the
     * suggest-dropdown attribution arm. Like the SERP check, this
     * is best-effort and not a security boundary.
     */
    private function referrerIsSameHost(): bool
    {
        $referer = isset($_SERVER['HTTP_REFERER']) ? (string) $_SERVER['HTTP_REFERER'] : '';
        if ($referer === '') {
            return false;
        }
        $parts = parse_url($referer);
        if (!is_array($parts) || empty($parts['host'])) {
            return false;
        }
        $refHost = strtolower((string) $parts['host']);
        $localHost = '';
        if (isset($_SERVER['HTTP_HOST']) && is_string($_SERVER['HTTP_HOST'])) {
            $localHost = strtolower((string) $_SERVER['HTTP_HOST']);
            if (str_contains($localHost, ':')) {
                $localHost = (string) strstr($localHost, ':', true);
            }
        }
        if ($localHost === '') {
            return false;
        }
        return $refHost === $localHost;
    }

    /**
     * True when HTTP_REFERER (best-effort) points at the search
     * results page on this same storefront. We don't trust the
     * referer for security decisions; this is purely a "did the
     * shopper just come from a SERP we rendered" attribution heuristic.
     */
    private function referrerIsLocalSerp(): bool
    {
        $referer = isset($_SERVER['HTTP_REFERER']) ? (string) $_SERVER['HTTP_REFERER'] : '';
        if ($referer === '') {
            return false;
        }
        $parts = parse_url($referer);
        if (!is_array($parts) || empty($parts['host'])) {
            return false;
        }
        $refHost = strtolower((string) $parts['host']);
        $localHost = '';
        if (isset($_SERVER['HTTP_HOST']) && is_string($_SERVER['HTTP_HOST'])) {
            $localHost = strtolower((string) $_SERVER['HTTP_HOST']);
            if (str_contains($localHost, ':')) {
                $localHost = (string) strstr($localHost, ':', true);
            }
        }
        if ($localHost === '' || $refHost !== $localHost) {
            return false;
        }
        $path = isset($parts['path']) ? (string) $parts['path'] : '';
        $query = isset($parts['query']) ? (string) $parts['query'] : '';
        return $this->refererLooksLikeSearchResults($path, $query);
    }

    /**
     * True when the current request is rendering a search-results page.
     * Zen Cart 1.5.8+ uses `search_result`; older stores used
     * `advanced_search_result`.
     */
    private function isSearchResultsPage(string $mainPage): bool
    {
        if ($mainPage === 'advanced_search_result' || $mainPage === 'search_result') {
            return true;
        }
        if (defined('FILENAME_SEARCH_RESULT') && $mainPage === strtolower((string) FILENAME_SEARCH_RESULT)) {
            return true;
        }
        return false;
    }

    /**
     * @param string $path  Referer path component.
     * @param string $query Referer query string.
     */
    private function refererLooksLikeSearchResults(string $path, string $query): bool
    {
        // ?main_page=advanced_search_result OR ?main_page=search_result
        // (ZC 1.5.8+ alias — live on www.numinix.com).
        if (stripos($query, 'main_page=advanced_search_result') !== false) {
            return true;
        }
        if (stripos($query, 'main_page=search_result') !== false) {
            return true;
        }
        if (defined('FILENAME_SEARCH') && stripos($path, (string) FILENAME_SEARCH) !== false) {
            return true;
        }
        if (defined('FILENAME_SEARCH_RESULT') && stripos($path, (string) FILENAME_SEARCH_RESULT) !== false) {
            return true;
        }
        return false;
    }

    /**
     * Emit a lightweight click beacon on search-results pages so
     * competitor-rendered SERPs (Klevu) still feed LTR when the
     * shopper clicks before navigating to product_info.
     */
    private function stashCategoryRedirectKeyword(string $keyword): void
    {
        $keyword = trim($keyword);
        if ($keyword === '') {
            return;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION[self::SESSION_CATEGORY_REDIRECT_KW] = $keyword;
        }
        if (headers_sent()) {
            return;
        }
        $params = [
            'expires' => time() + 600,
            'path' => '/',
            'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
            'httponly' => true,
            'samesite' => 'Lax',
        ];
        if (defined('COOKIE_SAMESITE')) {
            $sameSite = (string) COOKIE_SAMESITE;
            if (in_array($sameSite, ['lax', 'strict', 'none'], true)) {
                $params['samesite'] = ucfirst($sameSite);
            }
        }
        setcookie(self::COOKIE_CATEGORY_REDIRECT_KW, $keyword, $params);
    }

    private function readCategoryRedirectKeyword(): string
    {
        $queryKey = self::QUERY_CATEGORY_REDIRECT_KW;
        $keyword = trim((string) numinix_seekmodo_input_scalar($_GET, $queryKey, ''));
        if ($keyword !== '') {
            return $keyword;
        }
        $keyword = trim((string) numinix_seekmodo_input_scalar($_GET, 'keyword', ''));
        if ($keyword !== '') {
            return $keyword;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            $keyword = trim((string) ($_SESSION[self::SESSION_CATEGORY_REDIRECT_KW] ?? ''));
            if ($keyword !== '') {
                return $keyword;
            }
        }
        return trim((string) numinix_seekmodo_input_scalar($_COOKIE, self::COOKIE_CATEGORY_REDIRECT_KW, ''));
    }

    private function hasCategoryRedirectKeyword(): bool
    {
        return $this->readCategoryRedirectKeyword() !== '';
    }

    private function emitSerpClickBeacon(): void
    {
        static $emitted = false;
        if ($emitted) {
            return;
        }
        if (function_exists('numinix_seekmodo_is_http_prefetch_request')
            && numinix_seekmodo_is_http_prefetch_request()) {
            return;
        }
        if (!function_exists('numinix_seekmodo_enabled') || !numinix_seekmodo_enabled()) {
            return;
        }
        $mainPage = $this->currentMainPage();
        $onSerp = $this->isSearchResultsPage($mainPage);
        $keyword = $this->readCategoryRedirectKeyword();
        if ($keyword === '') {
            return;
        }
        if (!$onSerp && !$this->hasCategoryRedirectKeyword()) {
            return;
        }
        $clickUrl = function_exists('numinix_seekmodo_endpoint_url')
            ? numinix_seekmodo_endpoint_url('click')
            : '';
        $event = function_exists('numinix_seekmodo_current_search_event')
            ? numinix_seekmodo_current_search_event()
            : null;
        $searchEventId = is_array($event) && isset($event['search_event_id'])
            ? (int) $event['search_event_id']
            : 0;
        $positions = $_SESSION[self::SESSION_POSITION_MAP_KEY] ?? null;
        $posMap = is_array($positions) ? $positions : [];
        $kwJson = json_encode($keyword, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $urlJson = json_encode($clickUrl, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $posJson = json_encode($posMap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $nonceJson = json_encode(
            function_exists('numinix_seekmodo_click_nonce') ? numinix_seekmodo_click_nonce() : '',
            JSON_UNESCAPED_SLASHES
        );
        $emitted = true;
        echo '<script>(function(){'
            . 'var kw=' . $kwJson . ',url=' . $urlJson . ',seid=' . $searchEventId . ',posMap=' . $posJson . ',clickNonce=' . $nonceJson . ';'
            . 'function pidFromHref(href){'
            . 'if(!href)return null;'
            . 'try{href=String(href);}catch(e){return null;}'
            // Category-only URLs: -c-N slugs (Klevu / some SEO packs).
            // Do NOT reject every href that merely *contains* cPath —
            // Numinix (and other zen_href_link listings) append
            // ?cPath=... as a breadcrumb on *product* links like
            // /tableau-for-woocommerce-1172?cPath=403_407_462, which
            // v1.3.59's blanket cPath check dropped so SERP beacons
            // never fired (jlew-00e070bd tracking_clicks_missing).
            . 'if(/-c-\\d+/i.test(href))return null;'
            . 'var m=href.match(/[?&]products_id=(\\d+)/);if(m)return m[1];'
            . 'm=href.match(/-p-(\\d+)(?:\\.html|[\\/?#]|$)/i);if(m)return m[1];'
            . 'm=href.match(/-(\\d+)\\.html(?:\\?|#|$)/i);if(m)return m[1];'
            // Numinix listing: /slug-{id}?cPath=breadcrumb. Only use the
            // slug-{id}? query form when cPath/categories_id is present
            // AND the captured id is not a cPath segment (category
            // landings). Bare /slug-{id} without query stays unmatched
            // so category SEO URLs are not stamped as products.
            . 'var c=href.match(/[?&](?:cPath|categories_id)=([\\d_]+)/i);if(!c)return null;'
            . 'm=href.match(/-(\\d+)(?:\\?|#|$)/);if(!m)return null;'
            . 'if(c[1].split("_").indexOf(m[1])!==-1)return null;'
            . 'return m[1];'
            . '}'
            . 'document.addEventListener("click",function(ev){'
            . 'var a=ev.target&&ev.target.closest?ev.target.closest("a[href]"):null;'
            . 'if(!a||!a.href)return;'
            . 'var pid=pidFromHref(a.href);if(!pid)return;'
            . 'var pos=posMap&&posMap[pid]?parseInt(posMap[pid],10):0;'
            . 'var surface=pos>0?"results":(seid>0?"category_redirect_js":"competitor_serp_js");'
            . 'var fd=new FormData();fd.append("keyword",kw);fd.append("products_id",pid);'
            . 'fd.append("position",String(pos||0));fd.append("surface",surface);fd.append("click_nonce",clickNonce);'
            . 'if(seid>0)fd.append("search_event_id",String(seid));'
            // Handshake for the product-page fallback (see onProductInfo).
            . 'try{document.cookie="' . self::CLICK_HANDSHAKE_COOKIE . '="+pid+":"+seid+";path=/;max-age=60;SameSite=Lax";}catch(e){}'
            . 'if(navigator.sendBeacon){navigator.sendBeacon(url,fd);}'
            . 'else{fetch(url,{method:"POST",body:fd,keepalive:true,credentials:"same-origin"});}'
            . '},true);})();</script>';
    }

    /**
     * Inject a "Relevance" option into SERP sort menus and label the
     * control when Seekmodo ranking is active.
     *
     * Themes (e.g. Cannapot) ship Artikelname / price / date menus with
     * no Relevance choice. Zen Cart also injects the store default
     * name sort into $_GET, so shoppers never see that results are
     * relevance-ranked. This lightweight DOM patch prepends a
     * sort=relevance link next to existing sort=Xd anchors / options.
     *
     * Ticket #615985: only touch real sort menus (2+ distinct sort=
     * values). Pagination and header lang/currency ULs often preserve
     * a single sort=2a in every link — injecting Relevanz there made
     * the listing header / top bar show Relevanz while Artikelname was
     * already selected and results were name-sorted.
     */
    private function emitSerpRelevanceSortUi(): void
    {
        static $emitted = false;
        if ($emitted) {
            return;
        }
        // Only a SERP the connector actually rewrote is relevance-ranked.
        // A paired-but-fallback/native page must keep Zen Cart's own sort
        // links unchanged or pagination can switch ordering after page 1.
        if (empty($GLOBALS['numinix_seekmodo_serp_results_rewritten'])) {
            return;
        }
        // Show Relevance/Relevanz on gateway OR Enhanced Native SERPs.
        $cloudOrEn = (
            function_exists('numinix_seekmodo_enabled')
            && numinix_seekmodo_enabled()
        ) || (
            function_exists('numinix_seekmodo_enhanced_native_enabled')
            && numinix_seekmodo_enhanced_native_enabled()
        );
        if (!$cloudOrEn) {
            return;
        }
        if (!$this->isSearchResultsPage($this->currentMainPage())) {
            return;
        }
        if (!function_exists('_numinix_seekmodo_is_relevance_sort_value')
            || !function_exists('_numinix_seekmodo_query_sort_value')
        ) {
            return;
        }
        $activeRelevance = _numinix_seekmodo_is_relevance_sort_value(
            _numinix_seekmodo_query_sort_value()
        );
        $label = defined('TEXT_SEEKMODO_SORT_RELEVANCE')
            ? (string) TEXT_SEEKMODO_SORT_RELEVANCE
            : 'Relevance';
        $labelJson = json_encode($label, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $activeJson = $activeRelevance ? 'true' : 'false';
        $emitted = true;
        echo '<script>(function(){'
            . 'var LABEL=' . $labelJson . ',ACTIVE=' . $activeJson . ';'
            . 'function withSort(href,sortVal){'
            . 'try{var u=new URL(href,window.location.href);'
            . 'u.searchParams.set("sort",sortVal);u.searchParams.delete("page");'
            . 'return u.pathname+u.search+u.hash;}catch(e){return href;}'
            . '}'
            . 'function distinctSortCount(root){'
            . 'var seen={},n=0;'
            . 'if(!root||!root.querySelectorAll)return 0;'
            . 'root.querySelectorAll("a[href*=\\"sort=\\"]").forEach(function(a){'
            . 'try{var u=new URL(a.getAttribute("href")||"",window.location.href);'
            . 'var v=(u.searchParams.get("sort")||"").toLowerCase();'
            . 'if(v&&!seen[v]){seen[v]=1;n++;}}catch(e){}'
            . '});'
            . 'return n;'
            . '}'
            . 'function isSortMenu(ul){'
            . 'if(!ul)return false;'
            . 'if(ul.classList&&ul.classList.contains("pagination"))return false;'
            . 'if(ul.closest&&ul.closest(".pagination,nav.pagination,.navSplitPagesLinks,.navSplitPagesResult"))return false;'
            // Real sort menus expose multiple sort= codes (2a/2d/3a/…).
            // Pagination + header lang/currency only preserve one.
            . 'return distinctSortCount(ul)>=2;'
            . '}'
            . 'function isSortSelect(sel){'
            . 'if(!sel||!sel.options)return false;'
            . 'var seen={},n=0,i,o,v,m;'
            . 'for(i=0;i<sel.options.length;i++){'
            . 'o=sel.options[i];v=((o&&o.value)||"").toLowerCase().trim();'
            . 'm=v.match(/^(\\d[ad]|relevance|sm|seekmodo)$/);'
            . 'if(!m){m=(v.match(/sort=(\\d[ad]|relevance)/i)||[]);}'
            . 'if(m&&m[1]&&!seen[m[1].toLowerCase()]){seen[m[1].toLowerCase()]=1;n++;}'
            . 'else if(m&&m[0]&&!m[1]&&!seen[m[0]]){seen[m[0]]=1;n++;}'
            . '}'
            . 'if(n<2){'
            . 'var all=((sel.innerHTML||"").match(/sort=\\d[ad]/gi)||[]);'
            . 'var u={};all.forEach(function(s){u[s.toLowerCase()]=1;});'
            . 'n=Object.keys(u).length;'
            . '}'
            . 'return n>=2;'
            . '}'
            . 'function ensureAnchor(menu){'
            . 'if(!menu||menu.querySelector("a[data-seekmodo-relevance]"))return;'
            . 'var sample=menu.querySelector("a[href*=\\"sort=\\"]");if(!sample)return;'
            . 'var li=document.createElement("li");'
            . 'var a=document.createElement("a");'
            . 'a.setAttribute("data-seekmodo-relevance","1");'
            . 'a.href=withSort(sample.href,"relevance");'
            . 'a.textContent=LABEL;'
            . 'li.appendChild(a);'
            . 'menu.insertBefore(li,menu.firstChild);'
            . '}'
            . 'function ensureSelect(sel){'
            . 'if(!sel||sel.querySelector("option[data-seekmodo-relevance]"))return;'
            . 'var prev=sel.value;'
            . 'var opt=document.createElement("option");'
            . 'opt.setAttribute("data-seekmodo-relevance","1");'
            . 'opt.value="relevance";opt.textContent=LABEL;'
            . 'sel.insertBefore(opt,sel.firstChild);'
            . 'if(ACTIVE){opt.selected=true;}'
            . 'else if(prev){sel.value=prev;}'
            . '}'
            . 'document.querySelectorAll("ul").forEach(function(ul){'
            . 'if(isSortMenu(ul))ensureAnchor(ul);'
            . '});'
            . 'document.querySelectorAll("select").forEach(function(sel){'
            . 'if(isSortSelect(sel))ensureSelect(sel);'
            . '});'
            . 'if(ACTIVE){'
            // Only label toggles that wrap a real multi-option sort menu.
            // Do not use a broad /Name/i match — that rewrote unrelated UI.
            . 'document.querySelectorAll(".menu-wrapper").forEach(function(wrap){'
            . 'var ul=wrap.querySelector("ul");'
            . 'if(!isSortMenu(ul))return;'
            . 'var btn=wrap.querySelector(".menu-toggle-btn,button");'
            . 'if(!btn)return;'
            . 'btn.childNodes.forEach(function(n){if(n.nodeType===3)n.textContent=LABEL+" ";});'
            . '});'
            . '}'
            . '})();</script>';
    }

    /**
     * Sprint 4 PR 6 — emit the recommendations placement markup at
     * the bottom of the active page. Branches on `main_page` (PDP /
     * home / category) and prints empty divs that the recommendations
     * JS module fills in via AJAX. The JS is itself auto-included
     * by Zen Cart's `jscript_loader` (any file matching
     * `jscript_*.js` in the active template's `jscript/` folder).
     *
     * Gated by the NUMINIX_SEEKMODO_RECOMMENDATIONS_ENABLED config
     * key — operators flip the whole feature at once during a rollout.
     */
    private function onPageFooter(): void
    {
        if (!$this->recommendationsEnabled()) {
            return;
        }
        $page = $this->currentMainPage();
        if ($page === 'product_info') {
            $productsId = numinix_seekmodo_input_int($_GET, 'products_id');
            if ($productsId <= 0) {
                return;
            }
            $this->emitPlacements([
                ['key' => 'pdp-cascade', 'doc_id' => $productsId, 'limit' => 8],
            ]);
            return;
        }
        if ($page === 'index') {
            // index covers both the homepage AND category landing
            // pages. We emit different placements depending on
            // whether a category id is present.
            $categoryId = (string) numinix_seekmodo_input_scalar($_GET, 'cPath', '');
            if ($categoryId === '') {
                $this->emitPlacements([
                    ['key' => 'home-trending', 'limit' => 8],
                ]);
            } else {
                $this->emitPlacements([
                    ['key' => 'category-trending', 'limit' => 8],
                ]);
            }
        }
    }

    /**
     * Sprint 4 PR 6 — emit cart-page placement divs above the cart
     * subtotal so add-on suggestions appear inline.
     */
    private function onShoppingCartHeader(): void
    {
        if (!$this->recommendationsEnabled()) {
            return;
        }
        // Cart cascade: pass all line ids as excludes and up to three
        // anchors (most-recent-first when PHP preserves insert order).
        $ids = [];
        if (isset($GLOBALS['cart']) && is_object($GLOBALS['cart'])
            && isset($GLOBALS['cart']->contents) && is_array($GLOBALS['cart']->contents)) {
            foreach ($GLOBALS['cart']->contents as $pid => $_row) {
                $pid = (int) $pid;
                if ($pid > 0) {
                    $ids[] = $pid;
                }
            }
        }
        if ($ids === []) {
            return;
        }
        $anchors = array_slice($ids, 0, 3);
        $this->emitPlacements([
            [
                'key' => 'cart',
                'doc_id' => $anchors[0],
                'doc_ids' => $anchors,
                'exclude_doc_ids' => $ids,
                'limit' => 12,
            ],
        ]);
    }

    /**
     * Echo a `<div data-seekmodo-placement="...">` placeholder per
     * entry. The JS module picks them up on DOMContentLoaded; each
     * placeholder is filled with one fetch.
     *
     * @param array<int, array{key: string, doc_id?: int, limit?: int, bundle_size?: int}> $rows
     */
    private function emitPlacements(array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $this->emitRecoLabelsOnce();
        foreach ($rows as $row) {
            $key = isset($row['key']) ? (string) $row['key'] : '';
            if ($key === '') {
                continue;
            }
            $attrs = ['data-seekmodo-placement="' . htmlspecialchars($key, ENT_QUOTES, 'UTF-8') . '"'];
            if (!empty($row['doc_id'])) {
                $attrs[] = 'data-seekmodo-doc-id="' . (int) $row['doc_id'] . '"';
            }
            if (!empty($row['doc_ids']) && is_array($row['doc_ids'])) {
                $ids = array_map('intval', $row['doc_ids']);
                $ids = array_values(array_filter($ids, static fn ($id) => $id > 0));
                if ($ids !== []) {
                    $attrs[] = 'data-seekmodo-doc-ids="' . htmlspecialchars(implode(',', $ids), ENT_QUOTES, 'UTF-8') . '"';
                }
            }
            if (!empty($row['exclude_doc_ids']) && is_array($row['exclude_doc_ids'])) {
                $ex = array_map('intval', $row['exclude_doc_ids']);
                $ex = array_values(array_filter($ex, static fn ($id) => $id > 0));
                if ($ex !== []) {
                    $attrs[] = 'data-seekmodo-exclude-doc-ids="' . htmlspecialchars(implode(',', $ex), ENT_QUOTES, 'UTF-8') . '"';
                }
            }
            if (!empty($row['limit'])) {
                $attrs[] = 'data-seekmodo-limit="' . (int) $row['limit'] . '"';
            }
            if (!empty($row['bundle_size'])) {
                $attrs[] = 'data-seekmodo-bundle-size="' . (int) $row['bundle_size'] . '"';
            }
            echo '<div ' . implode(' ', $attrs) . '></div>' . "\n";
        }
    }


    /** @var bool */
    private $recoLabelsEmitted = false;

    /**
     * Emit storefront recommendation headings once per request so
     * jscript_seekmodo_recommendations.js can localize section titles.
     */
    private function emitRecoLabelsOnce(): void
    {
        if ($this->recoLabelsEmitted) {
            return;
        }
        $this->recoLabelsEmitted = true;
        $labels = $this->recoLabels();
        $json = json_encode($labels, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json) || $json === '') {
            return;
        }
        $endpoint = function_exists('numinix_seekmodo_endpoint_url')
            ? numinix_seekmodo_endpoint_url('recommend')
            : 'index.php?seekmodo_endpoint=recommend';
        echo '<script>window.SeekmodoRecoLabels=' . $json
            . ';window.SeekmodoRecommendationsEndpoint=' . json_encode($endpoint, JSON_UNESCAPED_SLASHES)
            . ';</script>' . "\n";
    }

    /**
     * @return array<string, string>
     */
    private function recoLabels(): array
    {
        $defaults = [
            'pdp-related'       => 'Related products',
            'pdp-also-bought'   => 'Customers also bought',
            'pdp-also-viewed'   => 'Customers also viewed',
            'pdp-bundle'        => 'Frequently bought together',
            'cart'              => 'Add to your cart',
            'cart_below'        => 'Add to your cart',
            'cart-also-bought'  => 'Add to your cart',
            'cart-bundle'       => 'Complete your bundle',
            'home-trending'     => 'Trending now',
            'category-trending' => 'Trending in this category',
            'bought'            => 'Customers also bought',
            'related'           => 'Related products',
            'popular'           => 'Popular in this category',
        ];
        $map = [
            'pdp-related'       => 'TEXT_SEEKMODO_RECO_PDP_RELATED',
            'pdp-also-bought'   => 'TEXT_SEEKMODO_RECO_PDP_ALSO_BOUGHT',
            'pdp-also-viewed'   => 'TEXT_SEEKMODO_RECO_PDP_ALSO_VIEWED',
            'pdp-bundle'        => 'TEXT_SEEKMODO_RECO_PDP_BUNDLE',
            'cart'              => 'TEXT_SEEKMODO_RECO_CART',
            'cart_below'        => 'TEXT_SEEKMODO_RECO_CART',
            'cart-also-bought'  => 'TEXT_SEEKMODO_RECO_CART',
            'cart-bundle'       => 'TEXT_SEEKMODO_RECO_CART_BUNDLE',
            'home-trending'     => 'TEXT_SEEKMODO_RECO_HOME_TRENDING',
            'category-trending' => 'TEXT_SEEKMODO_RECO_CATEGORY_TRENDING',
            'bought'            => 'TEXT_SEEKMODO_RECO_PDP_ALSO_BOUGHT',
            'related'           => 'TEXT_SEEKMODO_RECO_PDP_RELATED',
            'popular'           => 'TEXT_SEEKMODO_RECO_POPULAR',
        ];
        $out = [];
        foreach ($map as $key => $const) {
            if (defined($const)) {
                $val = (string) constant($const);
                if ($val !== '') {
                    $out[$key] = $val;
                    continue;
                }
            }
            $out[$key] = $defaults[$key];
        }
        return $out;
    }

    private function recommendationsEnabled(): bool
    {
        if (!function_exists('numinix_seekmodo_enabled') || !numinix_seekmodo_enabled()) {
            return false;
        }
        if (!function_exists('_numinix_seekmodo_cfg')) {
            return false;
        }
        return ((string) _numinix_seekmodo_cfg(
            'NUMINIX_SEEKMODO_RECOMMENDATIONS_ENABLED',
            'false'
        )) === 'true';
    }

    private function currentMainPage(): string
    {
        if (isset($_GET['main_page']) && is_string($_GET['main_page'])) {
            return strtolower($_GET['main_page']);
        }
        if (defined('SCRIPT_NAME')) {
            return strtolower((string) SCRIPT_NAME);
        }
        return '';
    }

    /**
     * Append a structured debug line to logs/numinix_seekmodo.log
     * when NUMINIX_SEEKMODO_DEBUG=true. Failures swallowed.
     *
     * @param array<string, mixed> $ctx
     */
    private function debug(string $msg, array $ctx = []): void
    {
        if (
            !defined('NUMINIX_SEEKMODO_DEBUG')
            || strtolower((string) NUMINIX_SEEKMODO_DEBUG) !== 'true'
        ) {
            return;
        }
        $logDir = null;
        if (defined('DIR_FS_LOGS')) {
            $logDir = rtrim(DIR_FS_LOGS, '/\\');
        } elseif (defined('DIR_FS_CATALOG')) {
            $logDir = rtrim(DIR_FS_CATALOG, '/\\') . '/logs';
        }
        if ($logDir === null || !is_dir($logDir)) {
            return;
        }
        $line = json_encode(
            [
                'ts'    => date('c'),
                'level' => 'debug',
                'msg'   => $msg,
                'ctx'   => $ctx,
            ],
            JSON_UNESCAPED_SLASHES
        );
        if ($line === false) {
            return;
        }
        if (function_exists('numinix_seekmodo_log_append')) {
            numinix_seekmodo_log_append($line);
        } else {
            @file_put_contents(
                $logDir . '/numinix_seekmodo.log',
                $line . PHP_EOL,
                FILE_APPEND
            );
        }
    }
}
