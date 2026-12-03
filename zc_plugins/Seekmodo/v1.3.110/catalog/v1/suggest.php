<?php
/**
 * Same-origin rich suggest proxy for `<seekmodo-suggest>` (proxy-first).
 *
 * The stock SDK POSTs to `{seekmodo:gateway}/v1/suggest` (no trailing
 * slash). A directory named `suggest/` makes Apache DirectorySlash /
 * ErrorDocument eat that POST (browsers drop the JSON body → empty
 * dropdown). This file is the catalog-root shim; ScriptedInstaller also
 * copies it to an extensionless `v1/suggest` sibling so the no-slash
 * URL hits PHP directly.
 *
 * Body: JSON `{ q, limit?, session_id?, … }` — returns the gateway
 * rich envelope (or an empty envelope on failure). Authorization is
 * ignored; HMAC to mcp is server-side via Client::suggest().
 */

declare(strict_types=1);

// Capture JSON before mutating REQUEST_METHOD. On LiteSpeed / EA-PHP,
// flipping POST→GET first empties php://input, so the SDK's JSON POST
// (no query string) returns an empty envelope while ?q= still works.
$rawInput = file_get_contents('php://input');
if (!is_string($rawInput)) {
    $rawInput = '';
}

// Zen Cart CSRF: init_sanitize rejects POSTs without securityToken.
// This shim only reads the raw JSON body (never $_POST form fields).
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_POST = [];
}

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
    $qGet = isset($_GET['q']) ? trim((string) $_GET['q']) : '';
    if ($qGet !== '') {
        $params['q'] = $qGet;
        if (isset($_GET['limit'])) {
            $params['limit'] = (int) $_GET['limit'];
        } elseif (isset($_GET['max'])) {
            $params['limit'] = (int) $_GET['max'];
        }
    }
}

$q = isset($params['q']) ? trim((string) $params['q']) : '';
if ($q === '' || mb_strlen($q) < 2) {
    echo json_encode($empty, JSON_UNESCAPED_SLASHES);
    return;
}

$limit = isset($params['limit']) ? (int) $params['limit'] : (isset($params['max']) ? (int) $params['max'] : 8);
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
foreach (['session_id', 'ua', 'ip', 'referer', 'filter_by', 'lang', 'language', 'vertical'] as $key) {
    if (isset($params[$key]) && $params[$key] !== '' && $params[$key] !== null) {
        $body[$key] = $params[$key];
    }
}
if (!isset($body['ua']) || $body['ua'] === '') {
    $ua = isset($_SERVER['HTTP_USER_AGENT']) ? trim((string) $_SERVER['HTTP_USER_AGENT']) : '';
    if ($ua !== '') {
        $body['ua'] = $ua;
    }
}

// Share the gateway envelope across shoppers for 5 minutes. The widget's
// own cache is per page load, so every reload paid a full gateway round
// trip for a query asked seconds earlier. The key leaves out shopper
// context. Envelopes with `recent` rows are per-session; empty or
// bot-flagged envelopes would blank a query for real shoppers. None of
// those are stored.
$suggestCacheTtlS = 300;
$suggestCacheKey = null;
$envelope = null;
if (function_exists('_numinix_seekmodo_search_cache_get') && function_exists('_numinix_seekmodo_search_cache_put')) {
    $shared = array_diff_key($body, array_flip(['session_id', 'ua', 'ip', 'referer']));
    ksort($shared);
    $tenant = defined('NUMINIX_SEEKMODO_TENANT_ID') ? trim((string) NUMINIX_SEEKMODO_TENANT_ID) : '';
    $suggestCacheKey = 'sm_suggest_v1:' . $tenant . ':'
        . sha1((string) json_encode($shared, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    $hit = _numinix_seekmodo_search_cache_get($suggestCacheKey, $suggestCacheTtlS);
    if (is_array($hit)) {
        $envelope = $hit;
    }
}
if ($envelope === null) {
    $envelope = numinix_seekmodo_suggest($body);
    if ($suggestCacheKey !== null
        && is_array($envelope)
        && empty($envelope['recent'])
        && empty($envelope['bot_check']['is_bot'])
        && (!empty($envelope['products']) || !empty($envelope['keywords']))
    ) {
        _numinix_seekmodo_search_cache_put($suggestCacheKey, $envelope, $suggestCacheTtlS);
    }
}
if (!is_array($envelope)) {
    echo json_encode($empty, JSON_UNESCAPED_SLASHES);
    return;
}

echo json_encode($envelope, JSON_UNESCAPED_SLASHES);
