<?php
/**
 * Search banners, result filters and the no-results message on the
 * search results page. See docs/SEARCH_DISPLAY.md.
 *
 * The gateway decides what to show (`meta.display`, `meta.banners`,
 * `results.facet_counts`). This file reads the shopper's filter choices
 * from the URL, builds the HTML, and places it in the finished page.
 *
 * Why these filters do not use the registry in the search library: the
 * registry splits values on "_" and "," and strips non-Latin text, which
 * is right for option ids but breaks exact facet values such as
 * "Black_Decker". Registered filters still apply alongside these.
 */

if (!function_exists('numinix_seekmodo_display_param')) {
    /** URL parameter for a gateway field: `brand` => `smf_brand`. */
    function numinix_seekmodo_display_param(string $field): string
    {
        // PHP turns "." into "_" in parameter names, so do the same here.
        return 'smf_' . preg_replace('/[^A-Za-z0-9_]/', '_', $field);
    }
}

if (!function_exists('_numinix_seekmodo_display_value_ok')) {
    /**
     * The gateway ignores a value with a backtick or backslash, because it
     * could end the quoted search value. Refuse it here too, so the page
     * never shows a filter as active that was not applied.
     */
    function _numinix_seekmodo_display_value_ok(string $value): bool
    {
        return $value !== ''
            && strlen($value) <= 200
            && mb_check_encoding($value, 'UTF-8')
            && preg_match('/[`\\\\\x00-\x1F\x7F]/', $value) !== 1;
    }
}

if (!function_exists('_numinix_seekmodo_display_encode')) {
    /**
     * Join values into one parameter: `Acme,Levi~27s`.
     *
     * Zen Cart redirects to the home page when a GET parameter is an
     * array, removes ' < > from every value, and drops a value of "0"
     * from its paging links. Those characters are therefore written as
     * ~XX, as are the comma separator and the tilde itself.
     *
     * @param string[] $values
     */
    function _numinix_seekmodo_display_encode(array $values): string
    {
        $out = [];
        foreach ($values as $value) {
            $out[] = $value === '0' ? '~30' : preg_replace_callback(
                '/[\'"<>,~%&]/',
                static function (array $m): string {
                    return '~' . strtoupper(bin2hex($m[0]));
                },
                $value
            );
        }
        return implode(',', $out);
    }
}

if (!function_exists('numinix_seekmodo_display_selected')) {
    /**
     * Read the selected values from the URL, for configured fields only.
     * At most 20 values per field and 2,000 bytes per parameter are read.
     *
     * @param string[] $fields
     * @return array<string, string[]> field => sorted unique values
     */
    function numinix_seekmodo_display_selected(array $fields): array
    {
        $selected = [];
        foreach ($fields as $field) {
            $raw = (string) numinix_seekmodo_input_scalar($_GET, numinix_seekmodo_display_param($field), '');
            if ($raw === '' || strlen($raw) > 2000) {
                continue;
            }
            $values = [];
            foreach (array_slice(explode(',', $raw), 0, 20) as $token) {
                $value = preg_replace_callback(
                    '/~([0-9A-Fa-f]{2})/',
                    static function (array $m): string {
                        return chr((int) hexdec($m[1]));
                    },
                    $token
                );
                if (is_string($value) && _numinix_seekmodo_display_value_ok($value) && !in_array($value, $values, true)) {
                    $values[] = $value;
                }
            }
            if ($values !== []) {
                sort($values, SORT_STRING);
                $selected[$field] = $values;
            }
        }
        return $selected;
    }
}

if (!function_exists('numinix_seekmodo_display_requested')) {
    /** True when the URL carries any filter parameter of ours. */
    function numinix_seekmodo_display_requested(): bool
    {
        foreach (array_keys($_GET) as $key) {
            if (strncmp((string) $key, 'smf_', 4) === 0) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('_numinix_seekmodo_display_fields')) {
    /**
     * The fields the merchant configured, as last reported by the gateway.
     * Kept for a week so a filter in the URL can be checked before the
     * search is sent. Pass a list to store it.
     *
     * @param string[]|null $store
     * @return string[]
     */
    function _numinix_seekmodo_display_fields(string $tenant, ?array $store = null): array
    {
        $key = numinix_seekmodo_installation_cache_key('sm_display_fields_v1:' . $tenant);
        if ($store !== null) {
            _numinix_seekmodo_search_cache_put($key, ['fields' => $store], 604800);
            return $store;
        }
        $cached = _numinix_seekmodo_search_cache_get($key, 604800);
        return is_array($cached) && isset($cached['fields']) && is_array($cached['fields'])
            ? $cached['fields']
            : [];
    }
}

if (!function_exists('_numinix_seekmodo_display_facet_values')) {
    /**
     * @param array<string,mixed> $resp Gateway search response.
     * @return array<int, array{value:string, count:int}>
     */
    function _numinix_seekmodo_display_facet_values(array $resp, string $field): array
    {
        $out = [];
        $facets = $resp['results']['facet_counts'] ?? null;
        foreach (is_array($facets) ? $facets : [] as $facet) {
            if (!is_array($facet) || ($facet['field_name'] ?? null) !== $field || !is_array($facet['counts'] ?? null)) {
                continue;
            }
            foreach (array_slice($facet['counts'], 0, 100) as $row) {
                $value = is_array($row) ? ($row['value'] ?? null) : null;
                if (is_bool($value)) {
                    $value = $value ? 'true' : 'false';
                }
                if (is_scalar($value) && _numinix_seekmodo_display_value_ok((string) $value)) {
                    $out[] = ['value' => (string) $value, 'count' => (int) ($row['count'] ?? 0)];
                }
            }
        }
        return $out;
    }
}

if (!function_exists('_numinix_seekmodo_display_from_response')) {
    /**
     * Reduce a gateway response to what the page shows. Null when the
     * gateway sent neither banners nor display settings (older gateways).
     *
     * @param array<string,mixed>     $resp
     * @param array<string, string[]> $selected
     * @return array<string,mixed>|null
     */
    function _numinix_seekmodo_display_from_response(array $resp, array $selected): ?array
    {
        $meta = isset($resp['meta']) && is_array($resp['meta']) ? $resp['meta'] : [];
        $config = isset($meta['display']) && is_array($meta['display']) ? $meta['display'] : [];
        $banners = [];
        foreach (isset($meta['banners']) && is_array($meta['banners']) ? $meta['banners'] : [] as $banner) {
            if (is_array($banner) && is_string($banner['html'] ?? null) && trim($banner['html']) !== '') {
                $banners[] = [
                    'html' => $banner['html'],
                    'position' => is_string($banner['position'] ?? null) ? $banner['position'] : 'top',
                ];
            }
        }
        $filters = [];
        $facets = [];
        $params = [];
        foreach (isset($config['filters']) && is_array($config['filters']) ? $config['filters'] : [] as $filter) {
            $field = is_array($filter) ? ($filter['field'] ?? null) : null;
            if (!is_string($field) || preg_match('/^[A-Za-z_][A-Za-z0-9_.\-]{0,63}$/', $field) !== 1) {
                continue;
            }
            $param = numinix_seekmodo_display_param($field);
            if (isset($params[$param])) {
                continue;
            }
            $params[$param] = true;
            $label = is_string($filter['label'] ?? null) ? trim($filter['label']) : '';
            $filters[] = ['field' => $field, 'label' => $label !== '' ? $label : $field];
            $facets[$field] = _numinix_seekmodo_display_facet_values($resp, $field);
        }
        if ($config === [] && $banners === []) {
            return null;
        }
        return [
            'no_results_html' => is_string($config['no_results_html'] ?? null) ? trim($config['no_results_html']) : '',
            'banners' => $banners,
            'filters' => $filters,
            'facets' => $facets,
            'selected' => $selected,
        ];
    }
}

if (!function_exists('_numinix_seekmodo_display_text')) {
    function _numinix_seekmodo_display_text(string $key, string $default): string
    {
        $text = defined($key) ? (string) constant($key) : $default;
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('_numinix_seekmodo_display_url')) {
    /**
     * Current results page with exactly these filters, back on page 1.
     *
     * @param array<string, string[]> $selected
     */
    function _numinix_seekmodo_display_url(array $selected): string
    {
        $drop = ['page', 'action'];
        foreach (array_keys($_GET) as $key) {
            if (strncmp((string) $key, 'smf_', 4) === 0) {
                $drop[] = $key;
            }
        }
        $query = zen_get_all_get_params($drop);
        foreach ($selected as $field => $values) {
            if ($values !== []) {
                $query .= numinix_seekmodo_display_param($field) . '='
                    . rawurlencode(_numinix_seekmodo_display_encode($values)) . '&';
            }
        }
        $url = zen_href_link(
            (string) numinix_seekmodo_input_scalar($_GET, 'main_page', ''),
            rtrim($query, '&'),
            $GLOBALS['request_type'] ?? 'NONSSL'
        );
        return htmlspecialchars((string) $url, ENT_QUOTES, 'UTF-8', false);
    }
}

if (!function_exists('_numinix_seekmodo_display_filters_html')) {
    /** @param array<string,mixed> $display */
    function _numinix_seekmodo_display_filters_html(array $display, bool $empty): string
    {
        $selected = $display['selected'];
        $chips = '';
        $groups = '';
        foreach ($display['filters'] as $filter) {
            $field = $filter['field'];
            $label = htmlspecialchars($filter['label'], ENT_QUOTES, 'UTF-8');
            $chosen = $selected[$field] ?? [];
            $rows = $display['facets'][$field] ?? [];
            $listed = array_column($rows, 'value');
            foreach ($chosen as $value) {
                // Keep a selected value visible when it no longer matches.
                if (!in_array($value, $listed, true)) {
                    $rows[] = ['value' => $value, 'count' => 0];
                }
            }
            $options = '';
            foreach ($rows as $row) {
                $value = $row['value'];
                $on = in_array($value, $chosen, true);
                $next = $selected;
                $next[$field] = $on ? array_values(array_diff($chosen, [$value])) : array_merge($chosen, [$value]);
                $href = _numinix_seekmodo_display_url($next);
                if ($value === 'true') {
                    $text = _numinix_seekmodo_display_text('TEXT_SEEKMODO_FILTERS_YES', 'Yes');
                } elseif ($value === 'false') {
                    $text = _numinix_seekmodo_display_text('TEXT_SEEKMODO_FILTERS_NO', 'No');
                } else {
                    $text = htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
                }
                $remove = '<span class="seekmodo-sr-only"> ('
                    . _numinix_seekmodo_display_text('TEXT_SEEKMODO_FILTERS_REMOVE', 'Remove filter') . ')</span>';
                $options .= '<li><a class="seekmodo-filters__option' . ($on ? ' is-selected" aria-current="true' : '')
                    . '" href="' . $href . '" rel="nofollow"><span class="seekmodo-filters__value">' . $text . '</span>'
                    . ' <span class="seekmodo-filters__count">(' . $row['count'] . ')</span>' . ($on ? $remove : '') . '</a></li>';
                if ($on) {
                    $chips .= '<li><a class="seekmodo-filters__chip" href="' . $href . '" rel="nofollow">'
                        . $label . ': ' . $text . $remove . '<span aria-hidden="true"> &times;</span></a></li>';
                }
            }
            if ($options !== '') {
                $groups .= '<details class="seekmodo-filters__group" data-field="' . htmlspecialchars($field, ENT_QUOTES, 'UTF-8') . '"'
                    . ($chosen !== [] ? ' open' : '') . '><summary class="seekmodo-filters__label">' . $label
                    . ($chosen !== [] ? ' <span class="seekmodo-filters__count">(' . count($chosen) . ')</span>' : '')
                    . '</summary><ul class="seekmodo-filters__list">' . $options . '</ul></details>';
            }
        }
        if ($groups === '') {
            return '';
        }
        $html = '<section class="seekmodo-filters" aria-label="'
            . _numinix_seekmodo_display_text('TEXT_SEEKMODO_FILTERS_HEADING', 'Filter results') . '">';
        if ($empty && $chips !== '') {
            $html .= '<p class="seekmodo-filters__empty" role="status">'
                . _numinix_seekmodo_display_text('TEXT_SEEKMODO_FILTERS_NO_MATCH', 'No products match the selected filters.') . '</p>';
        }
        if ($chips !== '') {
            $html .= '<div class="seekmodo-filters__active"><ul class="seekmodo-filters__chips" aria-label="'
                . _numinix_seekmodo_display_text('TEXT_SEEKMODO_FILTERS_SELECTED', 'Selected filters') . '">' . $chips
                . '</ul><a class="seekmodo-filters__clear" href="' . _numinix_seekmodo_display_url([]) . '" rel="nofollow">'
                . _numinix_seekmodo_display_text('TEXT_SEEKMODO_FILTERS_CLEAR', 'Clear all filters') . '</a></div>';
        }
        return $html . '<div class="seekmodo-filters__groups">' . $groups . '</div></section>';
    }
}

if (!function_exists('numinix_seekmodo_display_parts')) {
    /**
     * HTML for each block, keyed by the element id it is placed in.
     *
     * @param array<string,mixed> $display
     * @param bool                $empty   The page lists no products.
     * @return array<string,string>
     */
    function numinix_seekmodo_display_parts(array $display, bool $empty): array
    {
        $banners = '';
        foreach ($display['banners'] as $banner) {
            // Sidebar and inline positions differ in every theme, so all
            // banners go on top. The class keeps the requested position.
            $position = preg_match('/^(sidebar|inline)/', $banner['position'], $m) === 1 ? $m[1] : 'top';
            $banners .= '<div class="seekmodo-banner seekmodo-banner--' . $position . '">' . $banner['html'] . '</div>';
        }
        // A filter that matches nothing has its own text and a clear link.
        $message = $empty && $display['selected'] === [] && $display['no_results_html'] !== ''
            ? '<div class="seekmodo-no-results" role="status">' . $display['no_results_html'] . '</div>'
            : '';
        return array_filter([
            'seekmodo-banners' => $banners,
            'seekmodo-no-results' => $message,
            'seekmodo-filters' => _numinix_seekmodo_display_filters_html($display, $empty),
        ], 'strlen');
    }
}

if (!function_exists('_numinix_seekmodo_display_css')) {
    /**
     * Placed before the theme's own stylesheets, so a theme rule with the
     * same selector wins. Colours and fonts come from the page.
     */
    function _numinix_seekmodo_display_css(): string
    {
        return '<style id="seekmodo-display-css">'
            . '#seekmodo-banners,#seekmodo-no-results,#seekmodo-filters{box-sizing:border-box;max-width:100%}'
            . '.seekmodo-banner,.seekmodo-no-results,.seekmodo-filters{margin:0 0 var(--seekmodo-gap,1rem);text-align:left}'
            . '.seekmodo-banner img,.seekmodo-no-results img{max-width:100%;height:auto}'
            . '.seekmodo-filters ul{list-style:none;margin:0;padding:0}'
            . '.seekmodo-filters li{margin:0;padding:0}'
            . '.seekmodo-filters__groups{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,13rem),1fr));gap:.5rem;align-items:start}'
            . '.seekmodo-filters__group{min-width:0;border:1px solid var(--seekmodo-border,rgba(128,128,128,.45));border-radius:var(--seekmodo-radius,4px)}'
            . '.seekmodo-filters__label{padding:.25rem .75rem;line-height:2.25rem;font-weight:bold;cursor:pointer}'
            . '.seekmodo-filters__list{max-height:var(--seekmodo-list-height,16rem);overflow-y:auto}'
            . '.seekmodo-filters .seekmodo-filters__option{display:flex;align-items:center;gap:.5rem;min-height:2.75rem;padding:.25rem .75rem;box-sizing:border-box;color:inherit;text-decoration:none}'
            . '.seekmodo-filters__option:hover .seekmodo-filters__value{text-decoration:underline}'
            . '.seekmodo-filters__option::before{content:"";flex:none;width:.9rem;height:.9rem;border:1px solid currentColor;border-radius:min(2px,var(--seekmodo-radius,2px));box-sizing:border-box}'
            . '.seekmodo-filters__option.is-selected::before{background:var(--seekmodo-accent,currentColor);box-shadow:inset 0 0 0 2px var(--seekmodo-background,#fff)}'
            . '.seekmodo-filters__option.is-selected{font-weight:bold}'
            . '.seekmodo-filters__value{min-width:0;overflow-wrap:anywhere}'
            . '.seekmodo-filters__count{font-weight:normal}'
            . '.seekmodo-filters__active{display:flex;flex-wrap:wrap;align-items:center;gap:.5rem 1rem;margin:0 0 .75rem}'
            . '.seekmodo-filters .seekmodo-filters__chips{display:flex;flex-wrap:wrap;gap:.5rem}'
            . '.seekmodo-filters .seekmodo-filters__chip span{color:inherit}'
            . '.seekmodo-filters .seekmodo-filters__chip{display:inline-flex;align-items:center;min-height:2.75rem;padding:.25rem .75rem;box-sizing:border-box;gap:.25rem;border:1px solid var(--seekmodo-accent,currentColor);border-radius:var(--seekmodo-radius,4px);color:inherit;text-decoration:none;overflow-wrap:anywhere}'
            . '.seekmodo-filters__clear{display:inline-flex;align-items:center;min-height:2.75rem}'
            . '.seekmodo-sr-only{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%);white-space:nowrap}'
            . '</style>';
    }
}

if (!function_exists('_numinix_seekmodo_display_anchor')) {
    /**
     * Where the blocks go when the theme has no element for them: above
     * the product list, or the closest thing to it the theme has.
     */
    function _numinix_seekmodo_display_anchor(string $page, int $from): int
    {
        if (preg_match('/<[a-z][^>]*\sid=["\']?productListing\b(?!-)[^>]*>/i', $page, $m, PREG_OFFSET_CAPTURE, $from) === 1) {
            $at = $m[0][1];
            // The multiple add-to-cart form opens just before the list.
            if (preg_match('/<form\b[^>]*\sname=["\']?multiple_products_cart_quantity\b/i', $page, $f, PREG_OFFSET_CAPTURE, $from) === 1) {
                $at = min($at, $f[0][1]);
            }
            return $at;
        }
        foreach ([
            '/<[a-z][^>]*\sid=["\']?(?:searchResultsDefault|advSearchResultsDefault)\b(?!-)[^>]*>/i',
            '/<[a-z][^>]*\sclass=["\'][^"\']*\bcenterColumn\b[^>]*>/i',
            '/<main\b[^>]*>/i',
        ] as $pattern) {
            if (preg_match($pattern, $page, $m, PREG_OFFSET_CAPTURE, $from) === 1) {
                $at = $m[0][1] + strlen($m[0][0]);
                return preg_match('/\G\s*<h1\b[^>]*>.*?<\/h1>/is', $page, $h, 0, $at) === 1 ? $at + strlen($h[0]) : $at;
            }
        }
        return strlen($page);
    }
}

if (!function_exists('numinix_seekmodo_display_place')) {
    /**
     * Put the blocks into the finished page. A block goes inside the
     * theme's element with the same id when there is one, otherwise above
     * the product list. Output that is not an HTML page is left alone.
     *
     * @param array<string,string> $parts Element id => HTML.
     */
    function numinix_seekmodo_display_place(string $html, array $parts): string
    {
        if ($parts === []) {
            return $html;
        }
        // Blank out comments and scripts so nothing is placed inside them.
        // Byte lengths stay equal, so offsets are valid for $html too.
        $page = preg_replace_callback(
            '~<!--.*?-->|<(script|style|textarea|template|noscript)\b.*?</\1\s*>~is',
            static function (array $m): string {
                return str_repeat(' ', strlen($m[0]));
            },
            $html
        );
        if (!is_string($page)) {
            $page = $html;
        }
        if (preg_match('/<body\b[^>]*>/i', $page, $body, PREG_OFFSET_CAPTURE) !== 1) {
            return $html;
        }
        $bodyAt = $body[0][1] + strlen($body[0][0]);
        $inserts = [];
        $loose = '';
        foreach ($parts as $id => $part) {
            if (preg_match('/<[a-z][^>]*\sid=(["\']?)' . $id . '\1(?=[\s>])[^>]*>/i', $page, $m, PREG_OFFSET_CAPTURE, $bodyAt) === 1) {
                $inserts[] = [$m[0][1] + strlen($m[0][0]), $part];
            } else {
                $loose .= '<div id="' . $id . '">' . $part . '</div>';
            }
        }
        if ($loose !== '') {
            $inserts[] = [_numinix_seekmodo_display_anchor($page, $bodyAt), $loose];
        }
        // Zen Cart's "Sort by" form resubmits a fixed list of fields, which
        // would drop the shopper's filters.
        $keep = '';
        foreach ($_GET as $key => $value) {
            if (is_string($value) && (strncmp((string) $key, 'smf_', 4) === 0 || $key === 'seekmodo_skip_category_redirect')) {
                $keep .= '<input type="hidden" name="' . htmlspecialchars((string) $key, ENT_QUOTES, 'UTF-8')
                    . '" value="' . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '">';
            }
        }
        if ($keep !== '' && preg_match('/<select\b[^>]*\sname=["\']?disp_order\b[^>]*>/i', $page, $m, PREG_OFFSET_CAPTURE, $bodyAt) === 1) {
            $form = strripos(substr($page, 0, $m[0][1]), '<form');
            if ($form !== false && strpos(substr($page, $form, $m[0][1] - $form), 'smf_') === false) {
                $inserts[] = [$m[0][1], $keep];
            }
        }
        $cssAt = $bodyAt;
        if (preg_match('/<link\b[^>]*\brel=["\']?stylesheet|<\/head>/i', $page, $m, PREG_OFFSET_CAPTURE) === 1 && $m[0][1] < $bodyAt) {
            $cssAt = $m[0][1];
        }
        $inserts[] = [$cssAt, _numinix_seekmodo_display_css()];
        usort($inserts, static function (array $a, array $b): int {
            return $b[0] <=> $a[0];
        });
        foreach ($inserts as $insert) {
            $html = substr_replace($html, $insert[1], $insert[0], 0);
        }
        return $html;
    }
}
