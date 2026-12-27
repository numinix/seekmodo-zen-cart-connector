<?php
/**
 * Pre-sanitize capture for encapsulated public endpoints.
 *
 * Zen Cart's init_sanitize.php (breakpoint 96) rewrites product URLs for
 * any GET request carrying products_id without a main_page. Click beacons
 * intentionally carry products_id back to index.php?seekmodo_endpoint=click,
 * so capture those scalar beacon fields here at breakpoint 95 and remove the
 * core-routing trigger. The actual endpoint still dispatches at breakpoint
 * 179, after language/template/currency/customer bootstrap.
 *
 * This script never emits a response and never exits; non-endpoint traffic
 * costs one small string check.
 */

$___seekmodoEndpointRaw = $_GET['seekmodo_endpoint'] ?? '';
$___seekmodoEndpoint = is_scalar($___seekmodoEndpointRaw) ? (string) $___seekmodoEndpointRaw : '';
if ($___seekmodoEndpoint === 'click') {
    $___seekmodoClickSrc = (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') ? $_POST : $_GET;
    $___seekmodoClickCaptured = [];
    foreach ([
        'keyword',
        'products_id',
        'position',
        'surface',
        'search_event_id',
        'click_nonce',
    ] as $___seekmodoClickKey) {
        if (array_key_exists($___seekmodoClickKey, $___seekmodoClickSrc) && !is_array($___seekmodoClickSrc[$___seekmodoClickKey])) {
            $___seekmodoClickCaptured[$___seekmodoClickKey] = $___seekmodoClickSrc[$___seekmodoClickKey];
        }
    }
    $GLOBALS['_numinix_seekmodo_endpoint_presanitized'] = [
        'click' => $___seekmodoClickCaptured,
    ];

    // init_sanitize.php validates GET products_id as a storefront product URL
    // and redirects before the late endpoint dispatcher can run. POST is not
    // part of that redirect, but remove both copies so no later core cart /
    // product handler can mistake beacon traffic for catalog navigation.
    unset($_GET['products_id'], $_POST['products_id'], $_REQUEST['products_id']);
}
unset(
    $___seekmodoEndpointRaw,
    $___seekmodoEndpoint,
    $___seekmodoClickSrc,
    $___seekmodoClickCaptured,
    $___seekmodoClickKey
);
