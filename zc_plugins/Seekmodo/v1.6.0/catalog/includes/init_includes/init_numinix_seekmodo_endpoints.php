<?php
/**
 * Encapsulated public endpoint dispatcher.
 *
 * Runs at autoload breakpoint 179, after sessions/database/catalog boot,
 * init_sanitize.php, language/template initialization, currencies, customer
 * authorization, and cart handling, but before init_header.php and normal
 * page rendering. Requests are addressed as:
 *
 *   index.php?seekmodo_endpoint=<name>
 *
 * Every routed endpoint either performs a read-only public action or uses
 * endpoint-specific authentication (tenant HMAC/JWT, shopper session, or a
 * Zen Cart CSRF token). Unknown names are a plain 404; non-endpoint requests
 * cost one small string check.
 */

$___seekmodoEndpointRaw = $_GET['seekmodo_endpoint'] ?? '';
$___seekmodoEndpoint = is_scalar($___seekmodoEndpointRaw) ? (string) $___seekmodoEndpointRaw : '';
if ($___seekmodoEndpoint !== '') {
    // The forget-me form is a page the shopper opens, and a new visitor's form
    // token has to be saved with it. The others run beside the shopper's pages.
    // Their answer is held back until the session is saved, which sends headers.
    if (!in_array($___seekmodoEndpoint, ['forget-me', 'forget_me'], true)) {
        numinix_seekmodo_endpoint_session();
        ob_start();
    }
    if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,48}$/', $___seekmodoEndpoint)) {
        numinix_seekmodo_endpoint_json(['ok' => false, 'error' => 'not_found'], 404);
    }

    $___seekmodoCatalogDir = dirname(__DIR__, 2);
    $___seekmodoRoutes = [
        'suggest' => $___seekmodoCatalogDir . '/numinix_seekmodo_suggest.php',
        'rich-suggest' => $___seekmodoCatalogDir . '/v1/suggest.php',
        'click' => $___seekmodoCatalogDir . '/numinix_seekmodo_click.php',
        'recommend' => $___seekmodoCatalogDir . '/numinix_seekmodo_recommend.php',
        'forget-me' => $___seekmodoCatalogDir . '/numinix_seekmodo_forget_me.php',
        'pair-callback' => $___seekmodoCatalogDir . '/numinix_seekmodo_pair_callback.php',
        'index-trigger' => $___seekmodoCatalogDir . '/numinix_seekmodo_index_trigger.php',
        'vehicle' => $___seekmodoCatalogDir . '/numinix_seekmodo_vehicle.php',
    ];

    // Backwards-compatible aliases for URLs generated during the transition.
    $___seekmodoRoutes['rich_suggest'] = $___seekmodoRoutes['rich-suggest'];
    $___seekmodoRoutes['forget_me'] = $___seekmodoRoutes['forget-me'];
    $___seekmodoRoutes['pair_callback'] = $___seekmodoRoutes['pair-callback'];
    $___seekmodoRoutes['index_trigger'] = $___seekmodoRoutes['index-trigger'];

    if (!isset($___seekmodoRoutes[$___seekmodoEndpoint])) {
        numinix_seekmodo_endpoint_json(['ok' => false, 'error' => 'not_found'], 404);
    }

    $___seekmodoEndpointFile = $___seekmodoRoutes[$___seekmodoEndpoint];
    if (!is_file($___seekmodoEndpointFile)) {
        numinix_seekmodo_endpoint_json(['ok' => false, 'error' => 'endpoint_unavailable'], 503);
    }

    if (!defined('NUMINIX_SEEKMODO_ENCAPSULATED_ENDPOINT')) {
        define('NUMINIX_SEEKMODO_ENCAPSULATED_ENDPOINT', true);
    }
    require $___seekmodoEndpointFile;
    numinix_seekmodo_endpoint_session();
    // Endpoint scripts return after emitting their response. If one falls
    // through without output, do not continue into a storefront page render.
    exit;
}
unset($___seekmodoEndpointRaw, $___seekmodoEndpoint, $___seekmodoCatalogDir, $___seekmodoRoutes, $___seekmodoEndpointFile);
