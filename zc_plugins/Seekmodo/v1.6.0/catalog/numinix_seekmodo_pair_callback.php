<?php
/**
 * Storefront-side callback for the M5 plugin pairing flow.
 *
 * seekmodo.com POSTs a JSON body of the shape `{token, install_token}`
 * to this URL after the merchant confirms the pairing on
 * seekmodo.com/connect. We verify the JWT against seekmodo.com's
 * published JWKS, cross-check the X-Seekmodo-Install-Token header,
 * and on success write `NUMINIX_SEEKMODO_TENANT_ID` +
 * `NUMINIX_SEEKMODO_SHARED_SECRET` into the configuration table.
 *
 * The response body includes a `platform` field so the marketing-site
 * can stamp `tenants.connector_platform = 'zen-cart'` after a
 * successful pair. CORS is not required — this is a server-to-server
 * POST; the browser is on seekmodo.com when this fires.
 */

declare(strict_types=1);

// Public endpoint implementations are include-only. Zen Cart's
// encapsulated index.php dispatcher defines this constant before
// requiring the file; direct execution under zc_plugins is forbidden
// so non-Apache hosts cannot bypass dispatcher routing/hardening.
if (!defined('NUMINIX_SEEKMODO_ENCAPSULATED_ENDPOINT')) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => 'direct_endpoint_access_forbidden']);
    return;
}


// v1.0.22: see numinix_seekmodo_suggest.php for the why — resolve
// `includes/application_top.php` via __DIR__ so the shim works whether
// it's served from the live catalog root or the plugin's versioned
// dir under `/catalog/zc_plugins/Seekmodo/v<version>/catalog/`.
if (!defined('IS_ADMIN_FLAG')) {
$applicationTopCandidates = [
    __DIR__ . '/includes/application_top.php',
    __DIR__ . '/../../../../includes/application_top.php',
];
$applicationTopPath = null;
foreach ($applicationTopCandidates as $candidate) {
    if (is_file($candidate)) {
        $applicationTopPath = $candidate;
        break;
    }
}
if ($applicationTopPath === null) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => 'application_top_not_found']);
    return;
}
$includesDir = dirname((string) realpath($applicationTopPath));
$catalogRoot = dirname($includesDir);
if ($catalogRoot !== '' && is_dir($catalogRoot)) {
    chdir($catalogRoot);
}
require $applicationTopPath;
}

use Numinix\Seekmodo\Pairing;
use Numinix\Seekmodo\ServiceEndpointRegistration;

// v1.3.24 — Zen Cart 1.5.7 / file-only installs often boot application_top
// without merging zc_plugins auto_loaders. Load catalog init explicitly so
// Numinix\Seekmodo\Pairing is available (otherwise pair POSTs return
// Class "…\Pairing" not found while the shim itself is live).
$ensureHelpers = [
    __DIR__ . '/includes/functions/numinix_seekmodo_ensure_plugin_init.php',
];
if (defined('DIR_FS_CATALOG') && is_string(DIR_FS_CATALOG) && DIR_FS_CATALOG !== '') {
    $ensureHelpers = array_merge(
        $ensureHelpers,
        glob(rtrim(str_replace('\\', '/', DIR_FS_CATALOG), '/') . '/zc_plugins/Seekmodo/v*/catalog/includes/functions/numinix_seekmodo_ensure_plugin_init.php') ?: []
    );
}
$ensureHelpers = array_values(array_unique(array_filter($ensureHelpers, 'is_file')));
usort($ensureHelpers, 'strnatcmp');
$ensureHelpers = array_reverse($ensureHelpers);
if ($ensureHelpers !== []) {
    require_once $ensureHelpers[0];
}
if (function_exists('numinix_seekmodo_ensure_plugin_init')) {
    numinix_seekmodo_ensure_plugin_init();
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

if (!class_exists(Pairing::class)) {
    http_response_code(503);
    echo json_encode([
        'ok' => false,
        'error' => 'seekmodo_plugin_init_missing',
        'hint' => 'Install/Upgrade Seekmodo via Plugin Manager, or ensure zc_plugins/Seekmodo/v*/catalog is present.',
    ]);
    return;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'method not allowed']);
    return;
}

// Determine where to fetch JWKS from. Default to the public marketing
// site. The configured gateway base is mcp.<root> in production; we
// strip the `mcp.` prefix to get back to the apex.
$gatewayBase = defined('NUMINIX_SEEKMODO_URL') ? NUMINIX_SEEKMODO_URL : 'https://mcp.seekmodo.com';
$jwksHost = preg_replace('~^https?://(?:mcp\.|admin\.)?~i', 'https://', rtrim((string)$gatewayBase, '/'));
$jwksHost = preg_replace('~/v1.*$~', '', (string)$jwksHost);
$jwksUrl = rtrim((string)$jwksHost, '/') . '/.well-known/jwks.json';

try {
    $claims = Pairing::verify_pair_callback($jwksUrl);
} catch (\Throwable $e) {
    // Pairing probes are unauthenticated and Internet-facing. Do not write
    // their validation failures to the store error log; the refusal is
    // already conveyed in this JSON response.
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    return;
}

try {
    Pairing::persist_credentials($claims);
} catch (\Throwable $e) {
    error_log('[seekmodo-pair-callback] persist_credentials: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'pairing_persist_failed']);
    return;
}

// v1.0.13 — activate the connector immediately after pairing so
// the storefront is searchable without a separate operator step.
// Forks an initial catalog push and flips local mode to enforce.
// Best-effort: a failure here is logged but does NOT 4xx the pair
// (credentials are already persisted). No remote settings snapshot is
// pulled; runtime settings remain merchant-local.
$activation = ['mode_set' => false, 'first_push_forked' => false, 'snapshot_pulled' => false, 'errors' => ['skipped (activate_after_pair threw)']];
try {
    $activation = Pairing::activate_after_pair($claims);
} catch (\Throwable $e) {
    error_log('[seekmodo-pair-callback] activate_after_pair: ' . $e->getMessage());
    $activation['errors'][] = $e->getMessage();
}


// Pairing is merchant-initiated service setup. Publish the narrow endpoint
// registration immediately because Zen Cart cannot redefine the just-written
// credential constants during this request; the initial catalog push and later
// index runs refresh the same metadata without broad settings/environment data.
$serviceRegistration = ['attempted' => false, 'accepted' => false];
try {
    if (class_exists(ServiceEndpointRegistration::class)) {
        $serviceRegistration['attempted'] = true;
        $serviceRegistration['accepted'] = ServiceEndpointRegistration::push(
            'pairing',
            [],
            true,
            1500,
            $claims
        );
    }
} catch (\Throwable $e) {
    $serviceRegistration['error'] = 'registration_failed';
}

http_response_code(200);
echo json_encode([
    'ok' => true,
    'platform' => 'zen-cart',
    'tenant_id' => $claims['sub'] ?? null,
    // v1.0.13 — surface the activation report so the
    // marketing-site /connect page can show "Search live in 1-2
    // minutes" with a confidence indicator. Not load-bearing.
    'activation' => $activation,
    'service_registration' => $serviceRegistration,
]);
