<?php
/**
 * Seekmodo — admin Tools menu registration (self-healing).
 *
 * Zen Cart 1.5.7 exposes zen_register_admin_page() (singular); 1.5.8+
 * plugin manager adds zen_register_admin_pages() (plural). Earlier
 * connector releases only called the plural API, so installs on 1.5.7
 * that never completed Plugin Manager → Install silently missed the
 * admin_pages rows and "Connect to Seekmodo" never appeared under Tools.
 *
 * Loaded on every admin request via extra_configures/numinix_seekmodo_bootstrap.php
 * and invoked from ScriptedInstaller::ensureAdminPage() during install/upgrade.
 */
if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}

if (!function_exists('numinix_seekmodo_ensure_admin_pages')) {
    function numinix_seekmodo_ensure_admin_pages(): void
    {
        if (!defined('FILENAME_NUMINIX_SEEKMODO_CONNECT')) {
            define('FILENAME_NUMINIX_SEEKMODO_CONNECT', 'numinix_seekmodo_connect');
        }
        // Deliberately do not define BOX_TOOLS_NUMINIX_SEEKMODO_CONNECT here.
        // extra_configures load before the admin language definitions; an
        // English fallback at this point would pre-empt the packaged German,
        // French, and Spanish labels. zen_register_admin_pages() stores the
        // constant *name*, so registration does not need the value defined.

        $pages = [
            [
                'page_key' => 'numinixSeekmodoConnect',
                'language_key' => 'BOX_TOOLS_NUMINIX_SEEKMODO_CONNECT',
                'main_page' => 'FILENAME_NUMINIX_SEEKMODO_CONNECT',
                'page_params' => '',
                'menu_key' => 'tools',
                'display_on_menu' => 'Y',
                'sort_order' => 500,
            ],
        ];

        if (function_exists('zen_register_admin_pages')) {
            foreach ($pages as $page) {
                zen_register_admin_pages(
                    $page['page_key'],
                    $page['language_key'],
                    $page['main_page'],
                    $page['page_params'],
                    $page['menu_key'],
                    $page['display_on_menu'],
                    $page['sort_order']
                );
            }
            return;
        }

        if (function_exists('zen_register_admin_page')) {
            foreach ($pages as $page) {
                if (function_exists('zen_page_key_exists') && zen_page_key_exists($page['page_key'])) {
                    continue;
                }
                zen_register_admin_page(
                    $page['page_key'],
                    $page['language_key'],
                    $page['main_page'],
                    $page['page_params'],
                    $page['menu_key'],
                    $page['display_on_menu'],
                    $page['sort_order']
                );
            }
            return;
        }

        // Managed auto-activation can run the scripted installer from a catalog
        // request, where Zen Cart's admin-page registration functions are not
        // loaded. Keep the same NOT-EXISTS-gated write shape here so the Connect
        // page is still back-filled; normal admin installs continue to prefer
        // the core registration APIs above.
        if (!defined('TABLE_ADMIN_PAGES') || !isset($GLOBALS['db']) || !is_object($GLOBALS['db'])) {
            return;
        }
        $db = $GLOBALS['db'];
        $escape = static function (string $value) use ($db): string {
            if (method_exists($db, 'prepare_input')) {
                return (string) $db->prepare_input($value);
            }
            if (method_exists($db, 'prepareInput')) {
                return (string) $db->prepareInput($value);
            }
            return addslashes($value);
        };
        foreach ($pages as $page) {
            $exists = $db->Execute(
                'SELECT page_key FROM ' . TABLE_ADMIN_PAGES
                . " WHERE page_key = '" . $escape($page['page_key']) . "' LIMIT 1"
            );
            if ($exists && !$exists->EOF) {
                continue;
            }
            $db->Execute(
                'INSERT INTO ' . TABLE_ADMIN_PAGES . ' (
                    page_key, language_key, main_page, page_params, menu_key, display_on_menu, sort_order
                 ) VALUES (
                    ' . "'" . $escape($page['page_key']) . "',
                    '" . $escape($page['language_key']) . "',
                    '" . $escape($page['main_page']) . "',
                    '" . $escape($page['page_params']) . "',
                    '" . $escape($page['menu_key']) . "',
                    '" . $escape($page['display_on_menu']) . "',
                    " . (int) $page['sort_order'] . '
                 )'
            );
        }
    }
}
