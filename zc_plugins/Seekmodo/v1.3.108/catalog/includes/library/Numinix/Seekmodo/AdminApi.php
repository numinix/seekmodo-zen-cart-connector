<?php

declare(strict_types=1);

namespace Numinix\Seekmodo;

/**
 * Admin API & configuration manager for the SM-173 Concept 4 Zen Cart admin UI.
 *
 * PHP 7.4+ compatible. Keeps pure config-default / merge / gateway-proxy logic
 * testable without requiring a full Zen Cart admin bootstrap.
 */
final class AdminApi
{
    public const UI_CONFIG_KEY = 'NUMINIX_SEEKMODO_UI_CONFIG';

    /** @var array<string, array<string, string>> */
    private const MERCH_ENDPOINTS = [
        'synonyms'  => ['list' => '/v1/synonyms.list',  'save' => '/v1/synonyms.add',  'delete' => '/v1/synonyms.remove'],
        'pins'      => ['list' => '/v1/pins.list',      'save' => '/v1/pins.set',      'delete' => '/v1/pins.remove'],
        'deboosts'  => ['list' => '/v1/deboosts.list',  'save' => '/v1/deboosts.set',  'delete' => '/v1/deboosts.remove'],
        'redirects' => ['list' => '/v1/redirects.list', 'save' => '/v1/redirects.set', 'delete' => '/v1/redirects.remove'],
        'banners'   => ['list' => '/v1/banners.list',   'save' => '/v1/banners.set',   'delete' => '/v1/banners.remove'],
    ];

    /**
     * Full SM-169 / SM-173 default UI & widget configuration.
     *
     * @return array<string, mixed>
     */
    public static function defaultUiConfig(): array
    {
        return [
            'settings' => [
                'storefront_origin' => '',
                'mode'              => 'active',
                'auto_promote'      => true,
                'enhanced_native'   => true,
                'show_branding'     => true,
                'index_schedule'    => 'daily',
            ],
            'serp' => [
                'desktop_cols'      => 4,
                'mobile_cols'       => 2,
                'default_sort'      => 'relevance',
                'stock_policy'      => 'demote_unpurchasable',
                'typo_tolerance'    => true,
                'semantic_search'   => true,
                'price_filter'      => true,
                'show_more'         => true,
                'empty_headline'    => 'No matching products found',
                'empty_body'        => 'Try a different keyword, check your spelling, or browse our popular categories below.',
                'fallback_queries'  => 'best sellers, new arrivals, featured',
                'custom_css'        => '',
            ],
            'typeahead' => [
                'enabled'            => true,
                'layout'             => 'split-rail',
                'accent_color'       => '#10B981',
                'surface_color'      => '#FFFFFF',
                'border_radius'      => 12,
                'shadow'             => 'md',
                'placeholder'        => 'Search products, SKUs, categories...',
                'view_all_label'     => 'View all results',
                'header_products'    => 'Products',
                'header_categories'  => 'Categories',
                'header_popular'     => 'Popular Searches',
                'max_products'       => 8,
                'show_prices'        => true,
                'show_thumbnails'    => true,
                'show_sku'           => true,
                'show_categories'    => true,
                'show_popular'       => true,
                'show_recent'        => true,
                'show_branding'      => true,
            ],
            'recommendations' => [
                'enabled'      => false,
                'accent_color' => '#10B981',
                'exclude_oos'  => true,
                'placements'   => [
                    'pdp_related' => [
                        'enabled'      => true,
                        'heading'      => 'Related Products',
                        'max_items'    => 8,
                        'desktop_cols' => 4,
                        'mobile_cols'  => 2,
                    ],
                    'pdp_also_bought' => [
                        'enabled'      => true,
                        'heading'      => 'Frequently Bought Together',
                        'max_items'    => 4,
                        'desktop_cols' => 4,
                        'mobile_cols'  => 2,
                    ],
                    'pdp_also_viewed' => [
                        'enabled'      => false,
                        'heading'      => 'Customers Also Viewed',
                        'max_items'    => 8,
                        'desktop_cols' => 4,
                        'mobile_cols'  => 2,
                    ],
                    'cart_cross_sell' => [
                        'enabled'      => true,
                        'heading'      => 'Complete Your Order',
                        'max_items'    => 4,
                        'desktop_cols' => 4,
                        'mobile_cols'  => 2,
                    ],
                    'home_trending' => [
                        'enabled'      => false,
                        'heading'      => 'Trending Now',
                        'max_items'    => 8,
                        'desktop_cols' => 4,
                        'mobile_cols'  => 2,
                    ],
                ],
            ],
            'chat' => [
                'ask_ai_enabled'       => false,
                'shopper_chat_enabled' => false,
                'avatar_url'           => '',
                'launcher_color'       => '#111827',
                'accent_color'         => '#10B981',
                'corner'               => 'bottom-right',
                'greeting_text'        => 'Hi! Ask me anything about our products or your order.',
                'auto_open'            => 'off',
                'auto_open_seconds'    => 15,
                'store_context_brief'  => '',
                'escalation_email'     => '',
                'order_lookup_enabled' => true,
            ],
            'fitment' => [
                'enabled'          => false,
                'filter_mode'      => 'oem',
                'vin_lookup'       => false,
                'vlp_sitemap'      => false,
                'picker_placement' => 'header_bar',
                'label_year'       => 'Year',
                'label_make'       => 'Make',
                'label_model'      => 'Model',
                'label_submodel'   => 'Submodel',
            ],
        ];
    }

    /**
     * Deep-merge stored config onto defaults, dropping unknown top-level keys.
     *
     * @param array<string, mixed> $stored
     * @return array<string, mixed>
     */
    public static function mergeUiConfig(array $stored): array
    {
        $defaults = self::defaultUiConfig();
        return self::deepMergeKnown($defaults, $stored);
    }

    /**
     * @param array<string, mixed> $base
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    private static function deepMergeKnown(array $base, array $override): array
    {
        $out = $base;
        foreach ($base as $k => $v) {
            if (!array_key_exists($k, $override)) {
                continue;
            }
            if (is_array($v) && is_array($override[$k])) {
                $out[$k] = self::deepMergeKnown($v, $override[$k]);
            } elseif (is_bool($v)) {
                $out[$k] = (bool)$override[$k];
            } elseif (is_int($v)) {
                $out[$k] = (int)$override[$k];
            } elseif (is_string($v)) {
                $out[$k] = (string)$override[$k];
            } else {
                $out[$k] = $override[$k];
            }
        }
        return $out;
    }

    /**
     * Load UI config from Zen Cart configuration constants / DB.
     *
     * @return array<string, mixed>
     */
    public static function loadUiConfig(): array
    {
        $raw = '';
        if (isset($GLOBALS['db']) && defined('TABLE_CONFIGURATION')) {
            $res = $GLOBALS['db']->Execute(
                "SELECT configuration_value FROM " . TABLE_CONFIGURATION . " WHERE configuration_key = '" . self::UI_CONFIG_KEY . "' LIMIT 1"
            );
            if ($res && !$res->EOF) {
                $raw = (string)$res->fields['configuration_value'];
            }
        } elseif (defined(self::UI_CONFIG_KEY)) {
            $raw = (string)constant(self::UI_CONFIG_KEY);
        }

        $decoded = $raw !== '' ? json_decode($raw, true) : null;
        $cfg = self::mergeUiConfig(is_array($decoded) ? $decoded : []);

        // Overlay authoritative Zen Cart configuration constants
        if (defined('NUMINIX_SEEKMODO_MODE') && NUMINIX_SEEKMODO_MODE !== '') {
            $cfg['settings']['mode'] = (string)NUMINIX_SEEKMODO_MODE;
        }
        if (defined('NUMINIX_SEEKMODO_AUTO_PROMOTE')) {
            $cfg['settings']['auto_promote'] = strtolower((string)NUMINIX_SEEKMODO_AUTO_PROMOTE) === 'true';
        }
        if (defined('NUMINIX_SEEKMODO_INDEXER_SCHEDULE') && NUMINIX_SEEKMODO_INDEXER_SCHEDULE !== '') {
            $cfg['settings']['index_schedule'] = (string)NUMINIX_SEEKMODO_INDEXER_SCHEDULE;
        }
        if (defined('NUMINIX_SEEKMODO_SUGGEST_ENABLED')) {
            $cfg['typeahead']['enabled'] = strtolower((string)NUMINIX_SEEKMODO_SUGGEST_ENABLED) === 'true';
        }
        if (defined('NUMINIX_SEEKMODO_RECOMMENDATIONS_ENABLED')) {
            $cfg['recommendations']['enabled'] = strtolower((string)NUMINIX_SEEKMODO_RECOMMENDATIONS_ENABLED) === 'true';
        }
        if ($cfg['settings']['storefront_origin'] === '') {
            $origin = (defined('HTTPS_CATALOG_SERVER') && HTTPS_CATALOG_SERVER)
                ? HTTPS_CATALOG_SERVER
                : (defined('HTTP_CATALOG_SERVER') ? HTTP_CATALOG_SERVER : '');
            $cfg['settings']['storefront_origin'] = rtrim((string)$origin, '/');
        }

        return $cfg;
    }

    /**
     * Persist UI config to Zen Cart DB and sync core configuration keys.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public static function saveUiConfig(array $config): array
    {
        $merged = self::mergeUiConfig($config);
        $json = json_encode($merged, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            return $merged;
        }

        self::upsertConfigValue(self::UI_CONFIG_KEY, $json);

        // Mirror core keys back to standard NUMINIX_SEEKMODO_* rows
        $allowedModes = ['off', 'shadow', 'active', 'enforce'];
        $mode = in_array($merged['settings']['mode'], $allowedModes, true) ? $merged['settings']['mode'] : 'active';
        self::upsertConfigValue('NUMINIX_SEEKMODO_MODE', $mode);
        self::upsertConfigValue('NUMINIX_SEEKMODO_AUTO_PROMOTE', $merged['settings']['auto_promote'] ? 'true' : 'false');

        $allowedSchedules = ['hourly', 'every_4h', 'every_12h', 'daily', 'manual'];
        $sched = in_array($merged['settings']['index_schedule'], $allowedSchedules, true)
            ? $merged['settings']['index_schedule']
            : 'daily';
        self::upsertConfigValue('NUMINIX_SEEKMODO_INDEXER_SCHEDULE', $sched);
        self::upsertConfigValue('NUMINIX_SEEKMODO_SUGGEST_ENABLED', $merged['typeahead']['enabled'] ? 'true' : 'false');
        self::upsertConfigValue('NUMINIX_SEEKMODO_RECOMMENDATIONS_ENABLED', $merged['recommendations']['enabled'] ? 'true' : 'false');

        return $merged;
    }

    public static function upsertConfigValue(string $key, string $value): void
    {
        if (!isset($GLOBALS['db']) || !defined('TABLE_CONFIGURATION')) {
            return;
        }
        $db = $GLOBALS['db'];
        $escKey = function_exists('zen_db_input') ? zen_db_input($key) : addslashes($key);
        $escVal = function_exists('zen_db_input') ? zen_db_input($value) : addslashes($value);

        $exists = $db->Execute(
            "SELECT configuration_id FROM " . TABLE_CONFIGURATION . " WHERE configuration_key = '" . $escKey . "' LIMIT 1"
        );
        if ($exists && !$exists->EOF) {
            $db->Execute(
                "UPDATE " . TABLE_CONFIGURATION
                . " SET configuration_value = '" . $escVal . "', last_modified = NOW()"
                . " WHERE configuration_key = '" . $escKey . "'"
            );
        } else {
            $db->Execute(
                "INSERT INTO " . TABLE_CONFIGURATION
                . " (configuration_title, configuration_key, configuration_value, configuration_description, configuration_group_id, sort_order, date_added)"
                . " VALUES ('" . $escKey . "', '" . $escKey . "', '" . $escVal . "', 'Managed by Seekmodo Admin UI', 0, 999, NOW())"
            );
        }
    }

    /**
     * Send an HMAC-SHA256 signed JSON POST to the Seekmodo Gateway.
     *
     * @param array<string, mixed> $payload
     * @return array{ok:bool,status:int,data:array<string,mixed>|null,error:?string}
     */
    public static function gatewayPost(string $path, array $payload = [], int $timeoutMs = 5000): array
    {
        $url = defined('NUMINIX_SEEKMODO_URL') ? rtrim((string)NUMINIX_SEEKMODO_URL, '/') : 'https://mcp.seekmodo.com';
        $tenant = defined('NUMINIX_SEEKMODO_TENANT_ID') ? trim((string)NUMINIX_SEEKMODO_TENANT_ID) : '';
        $secret = defined('NUMINIX_SEEKMODO_SHARED_SECRET') ? trim((string)NUMINIX_SEEKMODO_SHARED_SECRET) : '';

        if ($tenant === '' || $secret === '') {
            return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'Store is not paired with Seekmodo.'];
        }
        if (!function_exists('curl_init')) {
            return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'PHP cURL extension is not available.'];
        }

        $body = json_encode($payload === [] ? new \stdClass() : $payload, JSON_UNESCAPED_SLASHES);
        if ($body === false) {
            return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'Failed to encode request payload.'];
        }

        $ts = (string)time();
        $sig = hash_hmac('sha256', $body, $secret);
        $endpoint = $url . '/' . ltrim($path, '/');

        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT_MS     => $timeoutMs,
            CURLOPT_CONNECTTIMEOUT_MS => min($timeoutMs, 3000),
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Accept: application/json',
                'X-Seekmodo-Tenant: ' . $tenant,
                'X-Seekmodo-Timestamp: ' . $ts,
                'X-Seekmodo-Signature: ' . $sig,
            ],
        ]);

        $resp = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($resp === false) {
            return ['ok' => false, 'status' => 0, 'data' => null, 'error' => $curlErr !== '' ? $curlErr : 'Gateway request failed.'];
        }

        $decoded = json_decode((string)$resp, true);
        if ($status >= 200 && $status < 300) {
            return ['ok' => true, 'status' => $status, 'data' => is_array($decoded) ? $decoded : [], 'error' => null];
        }

        $errMsg = is_array($decoded) && isset($decoded['error'])
            ? (is_string($decoded['error']) ? $decoded['error'] : json_encode($decoded['error']))
            : ('HTTP ' . $status);
        return ['ok' => false, 'status' => $status, 'data' => is_array($decoded) ? $decoded : null, 'error' => (string)$errMsg];
    }

    /**
     * Check Zen Cart storefront installation health (shims, sodium, APCu, pairing).
     *
     * @return array<string, mixed>
     */
    public static function checkInstallHealth(bool $isPaired): array
    {
        $catalogRoot = defined('DIR_FS_CATALOG') ? rtrim((string)DIR_FS_CATALOG, '/\\') : '';
        $expectedShims = [
            'numinix_seekmodo_suggest.php',
            'numinix_seekmodo_recommend.php',
            'numinix_seekmodo_pair_callback.php',
            'numinix_seekmodo_push_catalog.php',
        ];
        $presentShims = [];
        $missingShims = [];
        foreach ($expectedShims as $shim) {
            if ($catalogRoot !== '' && is_file($catalogRoot . DIRECTORY_SEPARATOR . $shim)) {
                $presentShims[] = $shim;
            } else {
                $missingShims[] = $shim;
            }
        }

        $sodiumOk = function_exists('sodium_crypto_sign_verify_detached');
        $env = class_exists(EnvProbe::class) ? EnvProbe::current() : [];
        $apcuOk = !empty($env['apcu_loaded']);
        $opcacheOk = !empty($env['opcache_enabled']);

        $gatewayOk = false;
        $gatewayDetail = 'Not paired yet';
        if ($isPaired) {
            $ping = self::gatewayPost('/v1/tenant.snapshot', [], 3000);
            $gatewayOk = $ping['ok'];
            $gatewayDetail = $ping['ok'] ? 'Connected & authenticated' : ('Gateway unreachable: ' . ($ping['error'] ?? 'unknown'));
        }

        return [
            'checks' => [
                [
                    'id'     => 'php_env',
                    'title'  => 'PHP Runtime & Extensions',
                    'status' => $sodiumOk ? ($apcuOk ? 'ok' : 'warn') : 'error',
                    'detail' => $sodiumOk
                        ? ('PHP ' . PHP_VERSION . ' · sodium OK' . ($apcuOk ? ' · APCu OK' : ' · APCu not loaded (recommended)') . ($opcacheOk ? ' · OPcache OK' : ''))
                        : 'PHP sodium extension is missing (required for pairing).',
                ],
                [
                    'id'     => 'gateway_pairing',
                    'title'  => 'Seekmodo Gateway Pairing',
                    'status' => $isPaired ? ($gatewayOk ? 'ok' : 'error') : 'warn',
                    'detail' => $gatewayDetail,
                ],
                [
                    'id'     => 'catalog_shims',
                    'title'  => 'Storefront Endpoint Shims',
                    'status' => count($missingShims) === 0 ? 'ok' : 'warn',
                    'detail' => count($missingShims) === 0
                        ? ('All ' . count($presentShims) . ' storefront shims present in catalog root.')
                        : ('Missing shims: ' . implode(', ', $missingShims)),
                ],
                [
                    'id'     => 'search_hooks',
                    'title'  => 'Zen Cart Search & Suggest Observers',
                    'status' => 'ok',
                    'detail' => 'Auto-loaded via zc_plugins/Seekmodo observers (zero core template edits required).',
                ],
            ],
            'present_shims' => $presentShims,
            'missing_shims' => $missingShims,
        ];
    }

    /**
     * Dispatch an admin JSON API action.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    public static function handleAction(string $action, array $payload, array $ctx): array
    {
        $isPaired = !empty($ctx['is_paired']);

        switch ($action) {
            case 'connection_check':
                return ['ok' => true, 'health' => self::checkInstallHealth($isPaired)];

            case 'install_status':
                return ['ok' => true, 'health' => self::checkInstallHealth($isPaired)];

            case 'settings_save':
                $incoming = isset($payload['config']) && is_array($payload['config']) ? $payload['config'] : [];
                $saved = self::saveUiConfig($incoming);
                $synced = false;
                if ($isPaired) {
                    $res = self::gatewayPost('/v1/tenant.config_set', [
                        'mode'           => $saved['settings']['mode'],
                        'auto_promote'   => $saved['settings']['auto_promote'],
                        'index_schedule' => $saved['settings']['index_schedule'],
                        'ui_config'      => $saved,
                    ], 4000);
                    $synced = $res['ok'];
                }
                return ['ok' => true, 'config' => $saved, 'gateway_synced' => $synced];

            case 'settings_restore_default':
                $section = isset($payload['section']) ? (string)$payload['section'] : '';
                $defaults = self::defaultUiConfig();
                $current = self::loadUiConfig();
                if ($section !== '' && isset($defaults[$section])) {
                    $current[$section] = $defaults[$section];
                } else {
                    $current = $defaults;
                }
                $saved = self::saveUiConfig($current);
                $synced = false;
                if ($isPaired) {
                    $res = self::gatewayPost('/v1/tenant.config_set', [
                        'mode'           => $saved['settings']['mode'],
                        'auto_promote'   => $saved['settings']['auto_promote'],
                        'index_schedule' => $saved['settings']['index_schedule'],
                        'ui_config'      => $saved,
                    ], 4000);
                    $synced = $res['ok'];
                }
                return ['ok' => true, 'config' => $saved, 'gateway_synced' => $synced];

            case 'mode_set':
                $mode = isset($payload['mode']) ? (string)$payload['mode'] : 'active';
                if (!in_array($mode, ['off', 'shadow', 'active', 'enforce'], true)) {
                    return ['ok' => false, 'error' => 'Invalid search mode.'];
                }
                $cfg = self::loadUiConfig();
                $cfg['settings']['mode'] = $mode;
                $saved = self::saveUiConfig($cfg);
                if ($isPaired) {
                    self::gatewayPost('/v1/tenant.config_set', ['mode' => $mode], 4000);
                }
                return ['ok' => true, 'mode' => $mode, 'config' => $saved];

            case 'analytics':
                $window = isset($payload['window']) && in_array($payload['window'], ['7d', '30d', '90d'], true)
                    ? (string)$payload['window']
                    : '30d';
                if (!$isPaired) {
                    return ['ok' => true, 'paired' => false, 'window' => $window, 'data' => []];
                }
                $params = ['window' => $window, 'limit' => 20];
                $topQueries  = self::gatewayPost('/v1/analytics.top_queries', $params);
                $zeroResults = self::gatewayPost('/v1/analytics.zero_results', $params);
                $topProducts = self::gatewayPost('/v1/analytics.top_clicked_products', $params);
                $searchTypes = self::gatewayPost('/v1/analytics.search_types', ['window' => $window]);
                $ctrTrend    = self::gatewayPost('/v1/analytics.ctr_trend', ['window' => $window]);
                $revenue     = self::gatewayPost('/v1/analytics.revenue_by_query', $params);
                return [
                    'ok'     => true,
                    'paired' => true,
                    'window' => $window,
                    'data'   => [
                        'top_queries'  => $topQueries['data'] ?? [],
                        'zero_results' => $zeroResults['data'] ?? [],
                        'top_products' => $topProducts['data'] ?? [],
                        'search_types' => $searchTypes['data'] ?? [],
                        'ctr_trend'    => $ctrTrend['data'] ?? [],
                        'revenue'      => $revenue['data'] ?? [],
                    ],
                ];

            case 'fitment_stats':
                if (!$isPaired) {
                    return ['ok' => true, 'paired' => false, 'coverage' => null, 'orphans' => []];
                }
                $cov = self::gatewayPost('/v1/fitment.coverage', []);
                $orp = self::gatewayPost('/v1/fitment.orphans', ['limit' => 20]);
                return [
                    'ok'       => true,
                    'paired'   => true,
                    'coverage' => $cov['data'] ?? null,
                    'orphans'  => $orp['data'] ?? [],
                ];

            case 'merchandising_list':
            case 'merchandising_save':
            case 'merchandising_delete':
                $kind = isset($payload['kind']) ? (string)$payload['kind'] : '';
                if (!isset(self::MERCH_ENDPOINTS[$kind])) {
                    return ['ok' => false, 'error' => 'Unknown merchandising type.'];
                }
                if (!$isPaired) {
                    return ['ok' => false, 'error' => 'Pair your store with Seekmodo to manage merchandising rules.'];
                }
                $op = str_replace('merchandising_', '', $action);
                $body = isset($payload['item']) && is_array($payload['item']) ? $payload['item'] : [];
                $res = self::gatewayPost(self::MERCH_ENDPOINTS[$kind][$op], $body);
                return ['ok' => $res['ok'], 'data' => $res['data'], 'error' => $res['error']];

            case 'disconnect':
                self::upsertConfigValue('NUMINIX_SEEKMODO_TENANT_ID', '');
                self::upsertConfigValue('NUMINIX_SEEKMODO_SHARED_SECRET', '');
                self::upsertConfigValue('NUMINIX_SEEKMODO_MODE', 'off');
                return ['ok' => true];

            default:
                return ['ok' => false, 'error' => 'Unknown action: ' . $action];
        }
    }
}
