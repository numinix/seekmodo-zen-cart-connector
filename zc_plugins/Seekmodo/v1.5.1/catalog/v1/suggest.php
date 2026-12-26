<?php
/**
 * Same-origin rich suggest proxy for `<seekmodo-suggest>` (proxy-first).
 *
 * The stock SDK builds `{seekmodo:gateway}/v1/suggest` internally; the
 * `seekmodo:suggest` meta emitted by the suggest observer hands the
 * bundle this dispatcher route (`index.php?seekmodo_endpoint=
 * rich-suggest`) so the POST stays same-origin without any PHP file at
 * the storefront root. Keeping the endpoint inside `zc_plugins` also
 * avoids the Apache DirectorySlash / ErrorDocument problem a literal
 * `v1/suggest/` directory caused (browsers dropped the JSON body →
 * empty dropdown).
 *
 * Body: JSON `{ q, limit?, session_id?, … }` — returns the gateway
 * rich envelope (or an empty envelope on failure). Authorization is
 * ignored; HMAC to mcp is server-side via Client::suggest().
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


// Read the raw JSON body up front: this endpoint never uses $_POST form
// fields -- the SDK POSTs a JSON document, while simple probes may use
// the ?q= query string. No core sanitization concern applies: the
// endpoint never carries an `action` parameter, so Zen Cart's
// init_sanitize.php CSRF gate (which only fires for POSTs that do) does
// not fire for it, and the encapsulated dispatcher only includes this
// file after the full catalog bootstrap has already run.
$rawInput = file_get_contents('php://input');
if (!is_string($rawInput)) {
    $rawInput = '';
}

if (!defined('IS_ADMIN_FLAG')) {
$applicationTopCandidates = [
    // catalog/v1/suggest.php or catalog/v1/suggest (file shim)
    __DIR__ . '/../includes/application_top.php',
    // catalog/v1/suggest/index.php (legacy directory shim)
    __DIR__ . '/../../includes/application_top.php',
    // zc_plugins tree during local/plugin-path includes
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
    echo json_encode(['error' => 'application_top_not_found']);
    return;
}

$catalogRoot = dirname($applicationTopPath, 2);
if (is_dir($catalogRoot)) {
    chdir($catalogRoot);
}
require $applicationTopPath;
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$empty = [
    'keywords'     => [],
    'products'     => [],
    'categories'   => [],
    'recent'       => [],
    'trending'     => [],
    'did_you_mean' => null,
    'meta'         => [
        'surface_id' => 'suggest',
        'total'      => 0,
        'counts'     => new stdClass(),
    ],
];

$params = [];
if ($rawInput !== '') {
    $decoded = json_decode($rawInput, true);
    if (is_array($decoded)) {
        $params = $decoded;
    }
}
if ($params === []) {
    $qGet = trim((string) numinix_seekmodo_input_scalar($_GET, 'q', ''));
    if ($qGet !== '') {
        $params['q'] = $qGet;
        if (isset($_GET['limit'])) {
            $params['limit'] = numinix_seekmodo_input_int($_GET, 'limit');
        } elseif (isset($_GET['max'])) {
            $params['limit'] = numinix_seekmodo_input_int($_GET, 'max');
        }
    }
}

$q = trim((string) numinix_seekmodo_input_scalar($params, 'q', ''));
if ($q === '' || mb_strlen($q) < 2) {
    echo json_encode($empty, JSON_UNESCAPED_SLASHES);
    return;
}

$limit = numinix_seekmodo_input_int($params, 'limit', numinix_seekmodo_input_int($params, 'max', 8));
$limit = max(1, min(25, $limit));

if (function_exists('numinix_seekmodo_ensure_plugin_init')) {
    numinix_seekmodo_ensure_plugin_init();
}

if (!function_exists('numinix_seekmodo_suggest')) {
    echo json_encode($empty, JSON_UNESCAPED_SLASHES);
    return;
}

$body = [
    'q'     => $q,
    'limit' => $limit,
];
foreach (['filter_by', 'lang', 'language', 'vertical'] as $key) {
    if (isset($params[$key]) && $params[$key] !== '' && $params[$key] !== null) {
        $body[$key] = $params[$key];
    }
}

// Identity and request-attestation fields are server-side only. Accepting
// them from the public JSON body would let any visitor mint arbitrary
// shopper/session identities or spoof bot-check signals on a request the
// gateway trusts as connector-attested.
$body['session_id'] = function_exists('_numinix_seekmodo_session_id')
    ? _numinix_seekmodo_session_id()
    : '';
$body['ua'] = function_exists('numinix_seekmodo_privacy_user_agent')
    ? numinix_seekmodo_privacy_user_agent(isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : '')
    : '';
$body['ip'] = function_exists('_numinix_seekmodo_client_ip')
    ? _numinix_seekmodo_client_ip()
    : (function_exists('numinix_seekmodo_privacy_ip_token') ? numinix_seekmodo_privacy_ip_token() : '');
$privacyReferer = function_exists('numinix_seekmodo_privacy_referer')
    ? numinix_seekmodo_privacy_referer(isset($_SERVER['HTTP_REFERER']) ? (string) $_SERVER['HTTP_REFERER'] : '')
    : '';
if ($privacyReferer !== '') {
    $body['referer'] = $privacyReferer;
}
if (function_exists('numinix_seekmodo_shopper_context')) {
    $body['shopper_context'] = numinix_seekmodo_shopper_context();
}

// Every request reaches the gateway. The answer carries a per-request
// meta.search_event_id that click attribution joins on, and the
// shopper's own recent searches, so one shopper's envelope must never
// serve another.
$envelope = numinix_seekmodo_suggest($body);
if (!is_array($envelope)) {
    echo json_encode($empty, JSON_UNESCAPED_SLASHES);
    return;
}

echo json_encode($envelope, JSON_UNESCAPED_SLASHES);
