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
                'text_color'         => '#111827',
                'border_radius'      => 12,
                'shadow'             => true,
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
                'auto_open'            => false,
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
        // Normalize legacy stored values before type-casting (SM-173 QA #4 & #9).
        if (isset($stored['chat']['auto_open']) && is_string($stored['chat']['auto_open'])) {
            $ao = strtolower(trim($stored['chat']['auto_open']));
            $stored['chat']['auto_open'] = !in_array($ao, ['', '0', 'off', 'false', 'no'], true);
        }
        if (isset($stored['typeahead']['shadow']) && is_string($stored['typeahead']['shadow'])) {
            $sh = strtolower(trim($stored['typeahead']['shadow']));
            $stored['typeahead']['shadow'] = !in_array($sh, ['', '0', 'off', 'none', 'false'], true);
        }
        if (isset($stored['typeahead']['layout']) && is_string($stored['typeahead']['layout'])) {
            $layoutMap = [
                'grid-cards'     => 'cinema-grid',
                'minimal-bar'    => 'command-bar',
                'visual-gallery' => 'magazine',
                'compact-list'   => 'classic',
            ];
            $l = $stored['typeahead']['layout'];
            if (isset($layoutMap[$l])) {
                $stored['typeahead']['layout'] = $layoutMap[$l];
            }
        }
        if (isset($stored['serp']['default_sort']) && !in_array((string) $stored['serp']['default_sort'], ['relevance', 'price_asc', 'price_desc', 'popular'], true)) {
            $stored['serp']['default_sort'] = 'relevance';
        }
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
        if (defined('NUMINIX_SEEKMODO_SUGGEST_LAYOUT') && trim((string)NUMINIX_SEEKMODO_SUGGEST_LAYOUT) !== '') {
            $cfg['typeahead']['layout'] = trim((string)NUMINIX_SEEKMODO_SUGGEST_LAYOUT);
        }
        if (defined('NUMINIX_SEEKMODO_RECOMMENDATIONS_ENABLED')) {
            $cfg['recommendations']['enabled'] = strtolower((string)NUMINIX_SEEKMODO_RECOMMENDATIONS_ENABLED) === 'true';
        }
        $isPaired = defined('NUMINIX_SEEKMODO_TENANT_ID') && trim((string)NUMINIX_SEEKMODO_TENANT_ID) !== ''
            && defined('NUMINIX_SEEKMODO_SHARED_SECRET') && trim((string)NUMINIX_SEEKMODO_SHARED_SECRET) !== '';
        $seeded = self::isGatewaySeeded();
        if ($isPaired && !$seeded) {
            $seeded = self::seedGatewayOwnedKeysOnce($cfg);
        }
        $launcherOverlayApplied = false;
        if ($seeded && class_exists('Numinix\\Seekmodo\\RemoteConfig')) {
            $snap = \Numinix\Seekmodo\RemoteConfig::cachedSnapshotOrNull();
            if (is_array($snap)) {
                if (array_key_exists('show_seekmodo_branding', $snap)) {
                    $cfg['settings']['show_branding'] = (bool) $snap['show_seekmodo_branding'];
                }
                if (isset($snap['stock_ranking_policy']) && is_string($snap['stock_ranking_policy']) && $snap['stock_ranking_policy'] !== '') {
                    $cfg['serp']['stock_policy'] = $snap['stock_ranking_policy'];
                }
                if (array_key_exists('ask_ai_enabled', $snap)) {
                    $cfg['chat']['ask_ai_enabled'] = (bool) $snap['ask_ai_enabled'];
                }
                if (isset($snap['chat_launcher']) && is_array($snap['chat_launcher']) && !empty($snap['chat_launcher']['icon_color'])) {
                    $cfg['chat']['accent_color'] = (string) $snap['chat_launcher']['icon_color'];
                    $launcherOverlayApplied = true;
                }
            }
        }
        if ($isPaired && !$launcherOverlayApplied && defined('SEEKMODO_AI_CHATBOT_LAUNCHER_JSON') && trim((string) SEEKMODO_AI_CHATBOT_LAUNCHER_JSON) !== '') {
            $decLauncher = json_decode((string) SEEKMODO_AI_CHATBOT_LAUNCHER_JSON, true);
            if (is_array($decLauncher) && !empty($decLauncher['icon_color'])) {
                $cfg['chat']['accent_color'] = (string) $decLauncher['icon_color'];
            }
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
    /**
     * Validate incoming section values against allow-lists, hex regex, and ranges (SM-173 QA #9).
     *
     * @param string               $section
     * @param array<string, mixed> $data
     * @return array<string, string> Map of field => error message (empty when valid).
     */
    public static function validateSection(string $section, array $data): array
    {
        $errors = [];
        $checkHex = static function ($v, string $field) use (&$errors): void {
            if ($v !== null && !preg_match('/^#[0-9a-fA-F]{6}$/', trim((string) $v))) {
                $errors[$field] = 'Must be a valid #RRGGBB hex color.';
            }
        };
        $checkEnum = static function ($v, array $allowed, string $field) use (&$errors): void {
            if ($v !== null && !in_array((string) $v, $allowed, true)) {
                $errors[$field] = 'Invalid option selected.';
            }
        };
        $checkRange = static function ($v, int $min, int $max, string $field) use (&$errors): void {
            if ($v !== null && (!is_numeric($v) || (int) $v < $min || (int) $v > $max)) {
                $errors[$field] = 'Must be between ' . $min . ' and ' . $max . '.';
            }
        };

        if ($section === 'settings') {
            $checkEnum($data['mode'] ?? null, ['off', 'shadow', 'active', 'enforce'], 'mode');
            $checkEnum($data['index_schedule'] ?? null, ['hourly', 'every_4h', 'every_12h', 'daily', 'manual'], 'index_schedule');
            if (!empty($data['storefront_origin']) && !filter_var((string) $data['storefront_origin'], FILTER_VALIDATE_URL)) {
                $errors['storefront_origin'] = 'Must be a valid URL (https://...).';
            }
        } elseif ($section === 'serp') {
            $checkEnum($data['stock_policy'] ?? null, ['demote_unpurchasable', 'demote_all_oos', 'exclude_unpurchasable', 'exclude_all_oos', 'off'], 'stock_policy');
            $checkEnum($data['default_sort'] ?? null, ['relevance', 'price_asc', 'price_desc', 'popular'], 'default_sort');
            $checkRange($data['desktop_cols'] ?? null, 1, 6, 'desktop_cols');
            $checkRange($data['mobile_cols'] ?? null, 1, 4, 'mobile_cols');
            if (isset($data['custom_css']) && strpos((string) $data['custom_css'], '<') !== false) {
                $errors['custom_css'] = 'HTML tags (<) are not allowed in Custom CSS.';
            }
        } elseif ($section === 'typeahead') {
            $checkEnum($data['layout'] ?? null, ['split-rail', 'cinema-grid', 'command-bar', 'magazine', 'classic'], 'layout');
            $checkHex($data['surface_color'] ?? null, 'surface_color');
            $checkHex($data['accent_color'] ?? null, 'accent_color');
            $checkHex($data['text_color'] ?? null, 'text_color');
            $checkRange($data['border_radius'] ?? null, 0, 24, 'border_radius');
            $checkRange($data['max_products'] ?? null, 2, 15, 'max_products');
        } elseif ($section === 'recommendations') {
            $checkHex($data['accent_color'] ?? null, 'accent_color');
            $placements = isset($data['placements']) && is_array($data['placements']) ? $data['placements'] : [];
            foreach (['pdp_related', 'pdp_also_bought', 'pdp_also_viewed', 'cart_cross_sell', 'home_trending'] as $pl) {
                if (isset($placements[$pl]) && is_array($placements[$pl])) {
                    $checkRange($placements[$pl]['max_items'] ?? null, 1, 24, 'placements.' . $pl . '.max_items');
                    $checkRange($placements[$pl]['desktop_cols'] ?? null, 1, 6, 'placements.' . $pl . '.desktop_cols');
                    $checkRange($placements[$pl]['mobile_cols'] ?? null, 1, 4, 'placements.' . $pl . '.mobile_cols');
                }
            }
        } elseif ($section === 'chat') {
            $checkHex($data['accent_color'] ?? null, 'accent_color');
            $checkEnum($data['corner'] ?? null, ['bottom-right', 'bottom-left'], 'corner');
            $checkRange($data['auto_open_seconds'] ?? null, 0, 300, 'auto_open_seconds');
            if (!empty($data['escalation_email']) && !filter_var((string) $data['escalation_email'], FILTER_VALIDATE_EMAIL)) {
                $errors['escalation_email'] = 'Must be a valid email address.';
            }
            if (!empty($data['avatar_url'])) {
                $av = trim((string) $data['avatar_url']);
                if (!preg_match('#^(https?://|/)#i', $av)) {
                    $errors['avatar_url'] = 'Must be an https:// URL or site-relative /path.';
                }
            }
        } elseif ($section === 'fitment') {
            $checkEnum($data['filter_mode'] ?? null, ['oem', 'strict', 'boost', 'warn'], 'filter_mode');
            $checkEnum($data['picker_placement'] ?? null, ['header_bar', 'below_nav', 'sidebar', 'custom'], 'picker_placement');
        }

        return $errors;
    }

    /**
     * Save UI config JSON back to `NUMINIX_SEEKMODO_UI_CONFIG` and mirror
     * core scalar keys to their canonical `NUMINIX_SEEKMODO_*` rows.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public static function saveUiConfig(array $config): array
    {
        $merged = self::mergeUiConfig($config);
        $allowedModes = ['off', 'shadow', 'active', 'enforce'];
        $mode = in_array($merged['settings']['mode'], $allowedModes, true) ? $merged['settings']['mode'] : 'active';
        $merged['settings']['mode'] = $mode;

        $allowedSchedules = ['hourly', 'every_4h', 'every_12h', 'daily', 'manual'];
        $sched = in_array($merged['settings']['index_schedule'], $allowedSchedules, true)
            ? $merged['settings']['index_schedule']
            : 'daily';
        $merged['settings']['index_schedule'] = $sched;

        $json = json_encode($merged, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            return $merged;
        }

        self::upsertConfigValue(self::UI_CONFIG_KEY, $json);

        // Mirror core keys back to standard NUMINIX_SEEKMODO_* rows
        self::upsertConfigValue('NUMINIX_SEEKMODO_MODE', $mode);
        self::upsertConfigValue('NUMINIX_SEEKMODO_AUTO_PROMOTE', $merged['settings']['auto_promote'] ? 'true' : 'false');
        self::upsertConfigValue('NUMINIX_SEEKMODO_INDEXER_SCHEDULE', $sched);
        self::upsertConfigValue('NUMINIX_SEEKMODO_SUGGEST_ENABLED', $merged['typeahead']['enabled'] ? 'true' : 'false');
        self::upsertConfigValue('NUMINIX_SEEKMODO_SUGGEST_LAYOUT', (string) ($merged['typeahead']['layout'] ?? 'split-rail'));
        self::upsertConfigValue('NUMINIX_SEEKMODO_SUGGEST_SHOW_BRANDING', !empty($merged['settings']['show_branding']) ? 'true' : 'false');
        self::upsertConfigValue('NUMINIX_SEEKMODO_RECOMMENDATIONS_ENABLED', $merged['recommendations']['enabled'] ? 'true' : 'false');

        return $merged;
    }

    private static function isGatewaySeeded(): bool
    {
        $tenantId = defined('NUMINIX_SEEKMODO_TENANT_ID') ? trim((string) NUMINIX_SEEKMODO_TENANT_ID) : '';
        if ($tenantId === '') {
            return false;
        }
        if (isset($GLOBALS['db']) && defined('TABLE_CONFIGURATION')) {
            $res = $GLOBALS['db']->Execute(
                "SELECT configuration_value FROM " . TABLE_CONFIGURATION . " WHERE configuration_key = 'NUMINIX_SEEKMODO_GATEWAY_SEEDED' LIMIT 1"
            );
            if ($res && !$res->EOF) {
                return trim((string) $res->fields['configuration_value']) === $tenantId;
            }
            return false;
        }
        return defined('NUMINIX_SEEKMODO_GATEWAY_SEEDED') && trim((string) constant('NUMINIX_SEEKMODO_GATEWAY_SEEDED')) === $tenantId;
    }

    /**
     * Push local owned keys once per paired tenant_id before overlaying gateway defaults.
     *
     * @param array<string, mixed> $cfg
     */
    private static function seedGatewayOwnedKeysOnce(array $cfg): bool
    {
        static $attempted = false;
        if ($attempted) {
            return false;
        }
        $attempted = true;
        $tenantId = defined('NUMINIX_SEEKMODO_TENANT_ID') ? trim((string) NUMINIX_SEEKMODO_TENANT_ID) : '';
        if ($tenantId === '') {
            return false;
        }
        $patch = [
            'show_seekmodo_branding' => (bool) ($cfg['settings']['show_branding'] ?? true),
            'stock_ranking_policy'   => (string) ($cfg['serp']['stock_policy'] ?? 'demote_unpurchasable'),
            'suggest_layout'         => (string) ($cfg['typeahead']['layout'] ?? 'split-rail'),
        ];
        $res = self::gatewayPost('/v1/tenant.connector_config.set', $patch, 1500);
        if (!$res['ok']) {
            if (function_exists('error_log')) {
                @error_log('Seekmodo AdminApi: seedGatewayOwnedKeysOnce failed for tenant ' . $tenantId . ': ' . (string) ($res['error'] ?? 'unknown'));
            }
            return false;
        }
        self::upsertConfigValue('NUMINIX_SEEKMODO_GATEWAY_SEEDED', $tenantId);
        if (class_exists('Numinix\\Seekmodo\\RemoteConfig')) {
            $rc = \Numinix\Seekmodo\RemoteConfig::fromConfiguration();
            if ($rc !== null) {
                $rc->invalidate();
            }
        }
        return true;
    }

    /**
     * Load the full current gateway chat_launcher from a fresh pull() (after invalidate)
     * or, ONLY when pull() fails, from stored SEEKMODO_AI_CHATBOT_LAUNCHER_JSON.
     *
     * Returns an array ([] when gateway has no launcher yet), or null when pull() failed
     * and no stored launcher is available.
     *
     * @return array<string, mixed>|null
     */
    private static function loadFullGatewayChatLauncher(): ?array
    {
        if (class_exists('Numinix\\Seekmodo\\RemoteConfig')) {
            $rc = \Numinix\Seekmodo\RemoteConfig::fromConfiguration();
            if ($rc !== null) {
                $rc->invalidate();
                $row = $rc->pull();
                if (is_array($row)) {
                    // Pull succeeded: null chat_launcher means "no launcher on gateway yet",
                    // so return [] rather than falling back to stale local JSON.
                    return (isset($row['chat_launcher']) && is_array($row['chat_launcher']))
                        ? $row['chat_launcher']
                        : [];
                }
            }
        }
        // Only fall back to stored JSON when pull() failed.
        if (defined('SEEKMODO_AI_CHATBOT_LAUNCHER_JSON') && trim((string) SEEKMODO_AI_CHATBOT_LAUNCHER_JSON) !== '') {
            $dec = json_decode((string) SEEKMODO_AI_CHATBOT_LAUNCHER_JSON, true);
            if (is_array($dec) && !empty($dec)) {
                return $dec;
            }
        }
        return null;
    }

    /**
     * SM-177: Push gateway-owned connector settings via POST /v1/tenant.connector_config.set
     * using store HMAC, and apply the returned effective config locally.
     *
     * @param array<string, mixed> $saved
     * @param string               $section
     * @return array{ok:bool,config:array<string,mixed>,error:?string,field_errors:array<string,string>}
     */
    private static function syncConnectorConfigToGateway(array $saved, string $section = '', bool $includeChatAccent = true): array
    {
        $patch = [];
        if ($section === '' || $section === 'settings') {
            $patch['mode'] = (string) ($saved['settings']['mode'] ?? 'active');
            $patch['auto_promote'] = (bool) ($saved['settings']['auto_promote'] ?? true);
            $patch['indexer_schedule'] = (string) ($saved['settings']['index_schedule'] ?? 'daily');
            $patch['show_seekmodo_branding'] = (bool) ($saved['settings']['show_branding'] ?? true);
        }
        if ($section === '' || $section === 'serp') {
            $patch['stock_ranking_policy'] = (string) ($saved['serp']['stock_policy'] ?? 'demote_unpurchasable');
        }
        if ($section === '' || $section === 'typeahead') {
            $patch['suggest_layout'] = (string) ($saved['typeahead']['layout'] ?? 'split-rail');
        }
        if (($section === '' || $section === 'chat') && $includeChatAccent) {
            // Never send chat_store_context (no UI field in Zen Cart admin).
            // Only send chat_launcher when accent_color actually changed vs the live gateway launcher.
            $newColor = trim((string) ($saved['chat']['accent_color'] ?? '#10B981'));
            $existingLauncher = self::loadFullGatewayChatLauncher();
            $currentColor = (is_array($existingLauncher) && !empty($existingLauncher['icon_color']))
                ? trim((string) $existingLauncher['icon_color'])
                : '';
            if ($existingLauncher === null) {
                // Only block if we were explicitly saving chat and could not verify the gateway launcher.
                if ($section === 'chat') {
                    return [
                        'ok'           => false,
                        'config'       => $saved,
                        'error'        => 'Could not load current Seekmodo Chat Launcher from gateway; aborting to preserve Cloud launcher settings.',
                        'field_errors' => [],
                    ];
                }
            } elseif (strcasecmp($newColor, $currentColor) !== 0) {
                $existingLauncher['icon_color'] = $newColor;
                $patch['chat_launcher'] = $existingLauncher;
            }
        }
        if (empty($patch)) {
            $saved = self::saveUiConfig($saved);
            return ['ok' => true, 'config' => $saved, 'error' => null, 'field_errors' => []];
        }

        $res = self::gatewayPost('/v1/tenant.connector_config.set', $patch, 5000);
        if (!$res['ok'] || !is_array($res['data'])) {
            $rawFe = [];
            if (is_array($res['data'])) {
                if (isset($res['data']['detail']['field_errors']) && is_array($res['data']['detail']['field_errors'])) {
                    $rawFe = $res['data']['detail']['field_errors'];
                } elseif (isset($res['data']['field_errors']) && is_array($res['data']['field_errors'])) {
                    $rawFe = $res['data']['field_errors'];
                }
            }
            $keyMap = [
                'stock_ranking_policy'   => 'stock_policy',
                'show_seekmodo_branding' => 'show_branding',
                'indexer_schedule'       => 'index_schedule',
                'suggest_layout'         => 'layout',
                'chat_launcher'          => 'accent_color',
            ];
            $fieldErrors = [];
            $errParts = [];
            foreach ($rawFe as $k => $msg) {
                $localKey = $keyMap[(string) $k] ?? (string) $k;
                $msgStr = is_string($msg) ? $msg : json_encode($msg);
                $fieldErrors[$localKey] = (string) $msgStr;
                $errParts[] = $localKey . ': ' . $msgStr;
            }
            $baseErr = (string) ($res['error'] ?? 'Gateway sync failed');
            if (!empty($errParts)) {
                $fullErr = $baseErr . ' (' . implode('; ', $errParts) . ')';
            } elseif (is_array($res['data']) && !empty($res['data']['detail']['reason'])) {
                $fullErr = $baseErr . ': ' . (string) $res['data']['detail']['reason'];
            } else {
                $fullErr = $baseErr;
            }
            return [
                'ok'           => false,
                'config'       => $saved,
                'error'        => $fullErr,
                'field_errors' => $fieldErrors,
            ];
        }
        $eff = $res['data'];
        if (isset($eff['mode'])) {
            $saved['settings']['mode'] = (string) $eff['mode'];
        }
        if (array_key_exists('auto_promote', $eff)) {
            $saved['settings']['auto_promote'] = (bool) $eff['auto_promote'];
        }
        if (isset($eff['indexer_schedule'])) {
            $saved['settings']['index_schedule'] = (string) $eff['indexer_schedule'];
        }
        if (array_key_exists('show_seekmodo_branding', $eff)) {
            $saved['settings']['show_branding'] = (bool) $eff['show_seekmodo_branding'];
        }
        if (isset($eff['stock_ranking_policy'])) {
            $saved['serp']['stock_policy'] = (string) $eff['stock_ranking_policy'];
        }
        if (isset($eff['suggest_layout'])) {
            $saved['typeahead']['layout'] = (string) $eff['suggest_layout'];
        }
        $saved = self::saveUiConfig($saved);
        if (class_exists('Numinix\\Seekmodo\\RemoteConfig')) {
            $rc = \Numinix\Seekmodo\RemoteConfig::fromConfiguration();
            if ($rc !== null) {
                $rc->invalidate();
            }
        }
        return ['ok' => true, 'config' => $saved, 'error' => null];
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
        $url = Client::serverGatewayUrl(defined('NUMINIX_SEEKMODO_URL') ? (string)NUMINIX_SEEKMODO_URL : 'https://mcp.seekmodo.com');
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
            'numinix_seekmodo_index_trigger.php',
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
        $gatewayUnauthorized = false;
        if ($isPaired) {
            $ping = self::gatewayPost('/v1/tenant.snapshot', [], 3000);
            $gatewayOk = $ping['ok'];
            $gatewayUnauthorized = ((int) ($ping['status'] ?? 0) === 401);
            $gatewayDetail = $ping['ok']
                ? 'Connected & authenticated'
                : ($gatewayUnauthorized ? 'Unauthorized (401) — re-pair store to refresh credentials.' : ('Gateway unreachable: ' . ($ping['error'] ?? 'unknown')));
        }

        // Real Catalog Index & Observer health check (SM-173 QA #11)
        $indexOk = false;
        $lastIndexed = defined('NUMINIX_TYPESENSE_LAST_INDEXED_AT') ? trim((string) NUMINIX_TYPESENSE_LAST_INDEXED_AT) : '';
        $obsDir = dirname(__DIR__, 3) . '/classes/observers';
        $obsPresent = is_file($obsDir . '/NuminixSeekmodoObserver.php') && is_file($obsDir . '/NuminixSeekmodoSuggestObserver.php');
        $indexDetail = $obsPresent ? 'Observers installed' : 'Observer files missing';
        if ($isPaired && $gatewayOk) {
            $statsRes = self::gatewayPost('/v1/catalog.stats', [], 3000);
            $docCount = isset($statsRes['data']['doc_count']) ? (int) $statsRes['data']['doc_count']
                : (isset($statsRes['data']['num_documents']) ? (int) $statsRes['data']['num_documents']
                : (isset($statsRes['data']['documents']) ? (int) $statsRes['data']['documents'] : null));
            if ($statsRes['ok'] && $docCount !== null) {
                $indexOk = $obsPresent && $docCount > 0;
                $indexDetail = number_format($docCount) . ' indexed products'
                    . ($lastIndexed !== '' ? (' · last indexed ' . $lastIndexed) : '')
                    . ($obsPresent ? ' · observers OK' : ' · observers missing');
            } else {
                $indexOk = $obsPresent && $lastIndexed !== '';
                $indexDetail = ($lastIndexed !== '' ? ('Last indexed ' . $lastIndexed) : 'No index push recorded yet')
                    . ($obsPresent ? ' · observers OK' : ' · observers missing');
            }
        } elseif (!$isPaired) {
            $indexDetail = 'Pair your store to index products into Seekmodo.';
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
                    'title'  => 'Catalog Index & Observers',
                    'status' => $isPaired ? ($indexOk ? 'ok' : 'warn') : 'warn',
                    'detail' => $indexDetail,
                ],
                self::catalogSyncCheck(
                    $isPaired,
                    defined('NUMINIX_SEEKMODO_INDEXER_SCHEDULE') ? (string) NUMINIX_SEEKMODO_INDEXER_SCHEDULE : 'daily',
                    defined('NUMINIX_SEEKMODO_LAST_FULL_PUSH_AT') ? (int) NUMINIX_SEEKMODO_LAST_FULL_PUSH_AT : 0,
                    defined(IndexTrigger::LAST_AT_KEY) ? (int) constant(IndexTrigger::LAST_AT_KEY) : 0,
                    defined('NUMINIX_SEEKMODO_CRON_NOTICE') ? (string) NUMINIX_SEEKMODO_CRON_NOTICE : '',
                    time()
                ),
            ],
            'present_shims'   => $presentShims,
            'missing_shims'   => $missingShims,
            'last_indexed_at' => defined('NUMINIX_TYPESENSE_LAST_INDEXED_AT') ? (string) NUMINIX_TYPESENSE_LAST_INDEXED_AT : '',
            'unauthorized'    => $gatewayUnauthorized,
        ];
    }

    /**
     * v1.3.113 — "Catalog Sync" health row: whether full pushes are
     * current and who schedules them (Seekmodo's index trigger or a
     * store cron). Warns once the last full push is older than 26 hours
     * on any automated schedule.
     *
     * @return array{id: string, title: string, status: string, detail: string}
     */
    public static function catalogSyncCheck(
        bool $isPaired,
        string $schedule,
        int $lastFullPushAt,
        int $lastTriggerAt,
        string $cronNotice,
        int $now
    ): array {
        $row = ['id' => 'catalog_sync', 'title' => 'Catalog Sync Schedule'];
        if (!$isPaired) {
            return $row + ['status' => 'warn', 'detail' => 'Pair your store to schedule catalog pushes.'];
        }
        $schedule = strtolower(trim($schedule)) !== '' ? strtolower(trim($schedule)) : 'daily';
        $ago = static function (int $ts) use ($now): string {
            $s = max(0, $now - $ts);
            if ($s < 3600) {
                return max(1, intdiv($s, 60)) . 'm ago';
            }
            if ($s < 172800) {
                return intdiv($s, 3600) . 'h ago';
            }
            return intdiv($s, 86400) . ' days ago';
        };
        $triggered = $lastTriggerAt > 0 && ($now - $lastTriggerAt) < 26 * 3600;
        $fresh = $lastFullPushAt > 0 && ($now - $lastFullPushAt) < 26 * 3600;
        $lastPush = $lastFullPushAt > 0 ? ('Last full push ' . $ago($lastFullPushAt) . '.') : 'No full push recorded yet.';

        if ($fresh || $schedule === 'manual') {
            $who = $triggered
                ? ('Seekmodo schedules pushes (' . $schedule . '; last trigger ' . $ago($lastTriggerAt) . ').')
                : ($schedule === 'manual' ? 'Schedule is manual.' : 'Pushes run from a store cron.');
            return $row + ['status' => 'ok', 'detail' => $lastPush . ' ' . $who];
        }
        if ($triggered) {
            return $row + [
                'status' => 'warn',
                'detail' => $lastPush . ' Seekmodo triggered a push ' . $ago($lastTriggerAt)
                    . ' but it did not finish. Check logs/numinix_seekmodo_indexer.log.',
            ];
        }
        $cronLines = [];
        foreach (preg_split("/\r\n|\n|\r/", $cronNotice) ?: [] as $line) {
            $line = trim($line);
            if (preg_match('/^(?:[0-9*,\/-]+\s+){5}\S/', $line) === 1) {
                $cronLines[] = $line;
            }
        }
        return $row + [
            'status' => 'warn',
            'detail' => $lastPush . ' Seekmodo has not reached this store\'s index trigger'
                . ' (numinix_seekmodo_index_trigger.php) in the last 26 hours.'
                . ($cronLines !== [] ? (' Until it does, add this cron: ' . implode(' | ', $cronLines)) : ''),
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
                $h = self::checkInstallHealth($isPaired);
                return ['ok' => true, 'health' => $h, 'unauthorized' => !empty($h['unauthorized'])];

            case 'install_status':
                $h = self::checkInstallHealth($isPaired);
                return ['ok' => true, 'health' => $h, 'unauthorized' => !empty($h['unauthorized'])];

            case 'settings_save':
                $section = isset($payload['section']) ? (string) $payload['section'] : '';
                if ($section !== '' && isset($payload['data']) && is_array($payload['data'])) {
                    $errors = self::validateSection($section, $payload['data']);
                    if (!empty($errors)) {
                        return ['ok' => false, 'error' => 'Please fix the highlighted fields.', 'errors' => $errors];
                    }
                    $candidate = self::loadUiConfig();
                    $candidate[$section] = array_replace_recursive($candidate[$section] ?? [], $payload['data']);
                } else {
                    $incoming = isset($payload['config']) && is_array($payload['config']) ? $payload['config'] : [];
                    foreach ($incoming as $secKey => $secVal) {
                        if (is_array($secVal)) {
                            $errors = self::validateSection((string) $secKey, $secVal);
                            if (!empty($errors)) {
                                return ['ok' => false, 'error' => 'Please fix the highlighted fields.', 'errors' => $errors];
                            }
                        }
                    }
                    $candidate = self::mergeUiConfig($incoming);
                }
                $hasGatewayKeys = in_array($section, ['', 'settings', 'serp', 'typeahead', 'chat'], true);
                $includeChatAccent = ($section !== 'chat') || (isset($payload['data']) && is_array($payload['data']) && array_key_exists('accent_color', $payload['data']));
                if ($isPaired && $hasGatewayKeys) {
                    $syncRes = self::syncConnectorConfigToGateway($candidate, $section, $includeChatAccent);
                    if (!$syncRes['ok']) {
                        return [
                            'ok'             => false,
                            'error'          => 'Failed to sync to Seekmodo Gateway: ' . (string) ($syncRes['error'] ?? 'unknown error'),
                            'errors'         => $syncRes['field_errors'] ?? [],
                            'gateway_synced' => false,
                        ];
                    }
                    return ['ok' => true, 'config' => $syncRes['config'], 'gateway_synced' => true, 'sync_error' => null];
                }
                $saved = self::saveUiConfig($candidate);
                return ['ok' => true, 'config' => $saved, 'gateway_synced' => $hasGatewayKeys ? false : null, 'sync_error' => null];

            case 'settings_restore_default':
                $section = isset($payload['section']) ? (string) $payload['section'] : '';
                $defaults = self::defaultUiConfig();
                $current = self::loadUiConfig();
                $preserved = [];
                if ($section !== '' && isset($defaults[$section])) {
                    $restored = $defaults[$section];
                    // SM-173 QA #2: Never silently flip live Search Mode or auto_promote on Settings restore.
                    if ($section === 'settings') {
                        $restored['mode'] = $current['settings']['mode'] ?? 'active';
                        $restored['auto_promote'] = $current['settings']['auto_promote'] ?? true;
                        $preserved = ['mode', 'auto_promote'];
                    }
                    $current[$section] = $restored;
                } else {
                    $modeKeep = $current['settings']['mode'] ?? 'active';
                    $autoKeep = $current['settings']['auto_promote'] ?? true;
                    $current = $defaults;
                    $current['settings']['mode'] = $modeKeep;
                    $current['settings']['auto_promote'] = $autoKeep;
                    $preserved = ['mode', 'auto_promote'];
                }
                $hasGatewayKeys = in_array($section, ['', 'settings', 'serp', 'typeahead', 'chat'], true);
                if ($isPaired && $hasGatewayKeys) {
                    $syncRes = self::syncConnectorConfigToGateway($current, $section);
                    if (!$syncRes['ok']) {
                        return [
                            'ok'             => false,
                            'error'          => 'Failed to sync defaults to Seekmodo Gateway: ' . (string) ($syncRes['error'] ?? 'unknown error'),
                            'errors'         => $syncRes['field_errors'] ?? [],
                            'gateway_synced' => false,
                        ];
                    }
                    return ['ok' => true, 'config' => $syncRes['config'], 'gateway_synced' => true, 'preserved' => $preserved];
                }
                $saved = self::saveUiConfig($current);
                return ['ok' => true, 'config' => $saved, 'gateway_synced' => $hasGatewayKeys ? false : null, 'preserved' => $preserved];

            case 'mode_set':
                $mode = isset($payload['mode']) ? (string) $payload['mode'] : 'active';
                if (!in_array($mode, ['off', 'shadow', 'active', 'enforce'], true)) {
                    return ['ok' => false, 'error' => 'Invalid search mode.'];
                }
                $cfg = self::loadUiConfig();
                $cfg['settings']['mode'] = $mode;
                if ($isPaired) {
                    $res = self::gatewayPost('/v1/tenant.connector_config.set', ['mode' => $mode], 5000);
                    if (!$res['ok'] || !is_array($res['data'])) {
                        return ['ok' => false, 'error' => 'Failed to sync mode to Seekmodo Gateway: ' . (string) ($res['error'] ?? 'unknown error')];
                    }
                    $effMode = isset($res['data']['mode']) ? (string) $res['data']['mode'] : $mode;
                    $cfg['settings']['mode'] = $effMode;
                    $saved = self::saveUiConfig($cfg);
                    if (class_exists('Numinix\\Seekmodo\\RemoteConfig')) {
                        $rc = \Numinix\Seekmodo\RemoteConfig::fromConfiguration();
                        if ($rc !== null) {
                            $rc->invalidate();
                        }
                    }
                    return ['ok' => true, 'mode' => $effMode, 'config' => $saved, 'gateway_synced' => true];
                }
                $saved = self::saveUiConfig($cfg);
                return ['ok' => true, 'mode' => $mode, 'config' => $saved, 'gateway_synced' => false];

            case 'reindex_trigger':
                if (!$isPaired) {
                    return ['ok' => false, 'error' => 'Pair your store with Seekmodo before running a catalog push.'];
                }
                if (!class_exists('Numinix\\Seekmodo\\Pairing')) {
                    return ['ok' => false, 'error' => 'Pairing helper not available.'];
                }
                // Respect throttle (force = false) to prevent concurrent full pushes (SM-173 QA #4 & #6).
                $res = \Numinix\Seekmodo\Pairing::request_catalog_push(false);
                $forked = !empty($res['forked']);
                $lastIndexed = defined('NUMINIX_TYPESENSE_LAST_INDEXED_AT') ? (string) NUMINIX_TYPESENSE_LAST_INDEXED_AT : '';
                return [
                    'ok'              => $forked,
                    'message'         => $forked
                        ? 'Catalog push started in the background.'
                        : ('Catalog push did not start: ' . (string) ($res['err'] ?? 'throttled or already running')),
                    'last_indexed_at' => $lastIndexed,
                ];

            case 'snapshot_refresh':
                if (!$isPaired || !class_exists('Numinix\\Seekmodo\\RemoteConfig')) {
                    return ['ok' => false, 'error' => 'Store is not paired.'];
                }
                $rc = \Numinix\Seekmodo\RemoteConfig::fromConfiguration();
                if ($rc === null) {
                    return ['ok' => false, 'error' => 'RemoteConfig is not configured.'];
                }
                $rc->invalidate();
                $row = $rc->pull();
                if (class_exists('Numinix\\Seekmodo\\Client')) {
                    \Numinix\Seekmodo\Client::applyBillingSnapshot($row);
                }
                if (class_exists('Numinix\\Seekmodo\\AutoPromoter')) {
                    (new \Numinix\Seekmodo\AutoPromoter())->pushSnapshot('admin_refresh');
                }
                return ['ok' => is_array($row), 'message' => is_array($row) ? 'Gateway snapshot refreshed.' : 'Snapshot refresh failed.'];

            case 'analytics':
                $window = isset($payload['window']) && in_array($payload['window'], ['7d', '30d', '90d'], true)
                    ? (string) $payload['window']
                    : '30d';
                if (!$isPaired) {
                    return ['ok' => true, 'paired' => false, 'window' => $window, 'data' => [], 'errors' => []];
                }
                $params = ['window' => $window, 'limit' => 20];
                $calls = [
                    'top_queries'  => self::gatewayPost('/v1/analytics.top_queries', $params),
                    'zero_results' => self::gatewayPost('/v1/analytics.zero_results', $params),
                    'top_products' => self::gatewayPost('/v1/analytics.top_clicked_products', $params),
                    'search_types' => self::gatewayPost('/v1/analytics.search_types', ['window' => $window]),
                    'ctr_trend'    => self::gatewayPost('/v1/analytics.ctr_trend', ['window' => $window]),
                    'revenue'      => self::gatewayPost('/v1/analytics.revenue_by_query', $params),
                ];
                $data = [];
                $errors = [];
                $unauthorized = false;
                foreach ($calls as $k => $r) {
                    $data[$k] = $r['data'] ?? [];
                    if (empty($r['ok'])) {
                        $errors[$k] = (string) ($r['error'] ?? 'Gateway error');
                        if ((int) ($r['status'] ?? 0) === 401) {
                            $unauthorized = true;
                        }
                    }
                }
                return [
                    'ok'           => count($errors) < count($calls),
                    'paired'       => true,
                    'unauthorized' => $unauthorized,
                    'window'       => $window,
                    'data'         => $data,
                    'errors'       => $errors,
                    'error'        => count($errors) === count($calls) ? 'All analytics gateway calls failed.' : null,
                ];

            case 'fitment_stats':
                if (!$isPaired) {
                    return ['ok' => true, 'paired' => false, 'coverage' => null, 'orphans' => []];
                }
                $cov = self::gatewayPost('/v1/fitment.coverage', []);
                $orp = self::gatewayPost('/v1/fitment.orphans', ['limit' => 20]);
                $ok = !empty($cov['ok']) && !empty($orp['ok']);
                $err = !$ok ? (string) ($cov['error'] ?? $orp['error'] ?? 'Failed to load fitment stats from gateway.') : null;
                return [
                    'ok'       => $ok,
                    'paired'   => true,
                    'coverage' => $cov['data'] ?? null,
                    'orphans'  => $orp['data'] ?? [],
                    'error'    => $err,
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
