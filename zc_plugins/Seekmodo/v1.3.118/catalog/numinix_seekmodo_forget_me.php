<?php
/**
 * Shopper "forget me" endpoint.
 *
 * The destructive gateway call is strictly bound to the shopper's current
 * Zen Cart session. Request-supplied shopper ids are intentionally ignored:
 * a visitor must never be able to erase another shopper's data by guessing
 * a sequential customer id. A GET renders a small confirmation form carrying
 * Zen Cart's session CSRF token; only a POST with that token performs the
 * erasure.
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

if (function_exists('numinix_seekmodo_ensure_plugin_init')) {
    numinix_seekmodo_ensure_plugin_init();
}

header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');

// Core's init_sanitize.php (init breakpoint 96) seeds
// $_SESSION['securityToken'] on every request, well before the
// encapsulated dispatcher includes this file (breakpoint 179). The
// confirmation form below therefore reuses the same session token every
// other Zen Cart form uses, and the POST handler validates it manually
// because core's CSRF gate only fires for requests carrying an `action`
// parameter, which this endpoint intentionally never uses.

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method !== 'GET' && $method !== 'POST') {
    if (function_exists('numinix_seekmodo_endpoint_json')) {
        numinix_seekmodo_endpoint_json(['ok' => false, 'reason' => 'method_not_allowed'], 405);
    }
    http_response_code(405);
    echo json_encode(['ok' => false, 'reason' => 'method_not_allowed']);
    return;
}

if (function_exists('numinix_seekmodo_is_locked_out') && numinix_seekmodo_is_locked_out()) {
    if (function_exists('numinix_seekmodo_endpoint_json')) {
        numinix_seekmodo_endpoint_json(['ok' => false, 'reason' => 'locked_out'], 403);
    }
    echo json_encode(['ok' => false, 'reason' => 'locked_out']);
    return;
}

/**
 * Resolve only server-side identities belonging to the current browser
 * session. Do not mint a new personalization cookie here.
 */
function numinix_seekmodo_forget_current_shoppers(): array
{
    return function_exists('numinix_seekmodo_forget_identity_candidates')
        ? numinix_seekmodo_forget_identity_candidates()
        : [];
}

function numinix_seekmodo_forget_json(array $payload, int $status = 200): void
{
    if (function_exists('numinix_seekmodo_endpoint_json')) {
        numinix_seekmodo_endpoint_json($payload, $status);
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

if ($method === 'GET') {
    $token = isset($_SESSION['securityToken']) ? (string) $_SESSION['securityToken'] : '';
    $action = function_exists('numinix_seekmodo_endpoint_url')
        ? numinix_seekmodo_endpoint_url('forget-me')
        : 'index.php?seekmodo_endpoint=forget-me';
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html><head><meta charset="utf-8"><title>Forget me</title>'
        . '<meta name="robots" content="noindex,nofollow"></head><body>'
        . '<h1>Forget my Seekmodo search personalization data</h1>'
        . '<p>This removes Seekmodo personalization data associated with your current shopping session. It does not affect your store account or order history.</p>'
        . '<form method="post" action="' . htmlspecialchars($action, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">'
        . '<input type="hidden" name="securityToken" value="' . htmlspecialchars($token, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">'
        . '<button type="submit">Forget my Seekmodo data</button>'
        . '</form></body></html>';
    return;
}

$postedToken = isset($_POST['securityToken']) ? (string) $_POST['securityToken'] : '';
$sessionToken = isset($_SESSION['securityToken']) ? (string) $_SESSION['securityToken'] : '';
if ($postedToken === '' || $sessionToken === '' || !hash_equals($sessionToken, $postedToken)) {
    numinix_seekmodo_forget_json(['ok' => false, 'reason' => 'csrf_token_invalid'], 403);
}

$identities = numinix_seekmodo_forget_current_shoppers();
if ($identities === []) {
    numinix_seekmodo_forget_json(['ok' => false, 'reason' => 'no_shopper_id'], 400);
}

try {
    if (!class_exists(\Numinix\Seekmodo\Client::class, true)) {
        numinix_seekmodo_forget_json(['ok' => false, 'reason' => 'connector_unavailable'], 503);
    }
    $client = \Numinix\Seekmodo\Client::fromConfiguration();
    if (!is_object($client) || !$client->isEnabled()) {
        numinix_seekmodo_forget_json(['ok' => false, 'reason' => 'not_paired'], 503);
    }
} catch (\Throwable $e) {
    error_log('[seekmodo-forget-me] ' . $e->getMessage());
    numinix_seekmodo_forget_json(['ok' => false, 'reason' => 'gateway_failure'], 502);
}

$erasures = [];
$completedSources = [];
$failedSources = [];
foreach ($identities as $identity) {
    $shopperId = substr((string) $identity['shopper_id'], 0, 128);
    $source = (string) $identity['source'];
    try {
        $resp = $client->callTool('tenant.shopper.forget', [
            'shopper_id' => $shopperId,
            'actor_kind' => 'self_serve',
            'reason' => 'shopper_self_serve_forget_me',
        ]);
    } catch (\Throwable $e) {
        error_log('[seekmodo-forget-me] ' . $source . ': ' . $e->getMessage());
        $resp = null;
    }
    if (!is_array($resp)) {
        $failedSources[] = $source;
        continue;
    }
    $completedSources[] = $source;
    $erasures[] = [
        'shopper_source' => $source,
        'result' => $resp,
    ];
}

if ($failedSources !== []) {
    numinix_seekmodo_forget_json([
        'ok' => false,
        'reason' => 'gateway_failure',
        'completed_sources' => $completedSources,
        'failed_sources' => $failedSources,
    ], 502);
}

if (function_exists('numinix_seekmodo_clear_pid')) {
    numinix_seekmodo_clear_pid();
}

numinix_seekmodo_forget_json([
    'ok' => true,
    'shopper_sources' => $completedSources,
    'erasures' => $erasures,
]);
