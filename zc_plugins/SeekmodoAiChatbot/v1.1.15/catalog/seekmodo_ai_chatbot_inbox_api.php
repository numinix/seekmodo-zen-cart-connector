<?php
/**
 * Seekmodo cloud Inbox HMAC API.
 *
 * Gateway admin.seekmodo.com proxies agent actions here. Auth matches the
 * connector envelope, plus a timestamp-covered v2 signature and replay cache.
 *
 *   POST index.php?seekmodo_ai_chatbot_endpoint=inbox-api
 *   Headers:
 *     X-Seekmodo-Tenant: <tenant_id>
 *     X-Seekmodo-Signature-V2: <hex hmac of timestamp + LF + raw body>
 *     X-Seekmodo-Timestamp: <unix seconds>
 *   Body JSON: { "action": "list|get|poll|reply|…", … }
 */

declare(strict_types=1);

// Public endpoint implementations are include-only. Zen Cart's
// encapsulated index.php dispatcher defines this constant before
// requiring the file; direct execution under zc_plugins is forbidden
// so non-Apache hosts cannot bypass dispatcher routing/hardening.
if (!defined('SEEKMODO_AI_CHATBOT_ENCAPSULATED_ENDPOINT')) {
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

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'method_not_allowed']);
    return;
}

$raw = file_get_contents('php://input');
if ($raw === false || $raw === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'empty_body']);
    return;
}

$tenantHeader = (string) ($_SERVER['HTTP_X_SEEKMODO_TENANT'] ?? '');
$sigHeader = strtolower((string) ($_SERVER['HTTP_X_SEEKMODO_SIGNATURE_V2'] ?? ''));
$tsHeader = (string) ($_SERVER['HTTP_X_SEEKMODO_TIMESTAMP'] ?? '');

// Prefer the chatbot's Seekmodo pairing (cloud Inbox is a chatbot feature).
// Fall back to the Seekmodo connector pair — some stores use different
// tenant ids for search (e.g. store-dev) vs chatbot (e.g. store).
$authCandidates = [];
$chatbotTenant = defined('SEEKMODO_AI_CHATBOT_SEEKMODO_TENANT_ID')
    ? trim((string) SEEKMODO_AI_CHATBOT_SEEKMODO_TENANT_ID) : '';
$chatbotSecret = defined('SEEKMODO_AI_CHATBOT_SEEKMODO_SHARED_SECRET')
    ? trim((string) SEEKMODO_AI_CHATBOT_SEEKMODO_SHARED_SECRET) : '';
if ($chatbotTenant !== '' && $chatbotSecret !== '') {
    $authCandidates[] = [$chatbotTenant, $chatbotSecret];
}
$connectorTenant = defined('NUMINIX_SEEKMODO_TENANT_ID')
    ? trim((string) NUMINIX_SEEKMODO_TENANT_ID) : '';
$connectorSecret = defined('NUMINIX_SEEKMODO_SHARED_SECRET')
    ? trim((string) NUMINIX_SEEKMODO_SHARED_SECRET) : '';
if (
    $connectorTenant !== ''
    && $connectorSecret !== ''
    && ($chatbotTenant === '' || !hash_equals($chatbotTenant, $connectorTenant))
) {
    $authCandidates[] = [$connectorTenant, $connectorSecret];
}

if ($authCandidates === []) {
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => 'not_paired']);
    return;
}
if ($tenantHeader === '') {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'missing_tenant']);
    return;
}
$secret = '';
foreach ($authCandidates as [$candidateTenant, $candidateSecret]) {
    if (hash_equals($candidateTenant, $tenantHeader)) {
        $secret = $candidateSecret;
        break;
    }
}
if ($secret === '') {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'tenant_mismatch']);
    return;
}
if ($sigHeader === '' || !ctype_xdigit($sigHeader) || strlen($sigHeader) !== 64) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'bad_signature_format']);
    return;
}
if ($tsHeader === '' || !ctype_digit($tsHeader)) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'missing_timestamp']);
    return;
}
if (abs(time() - (int) $tsHeader) > 300) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'timestamp_out_of_window']);
    return;
}
$expected = hash_hmac('sha256', $tsHeader . "\n" . $raw, $secret);
if (!hash_equals($expected, $sigHeader)) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'signature_mismatch']);
    return;
}

$replayGuard = __DIR__ . '/includes/functions/seekmodo_ai_chatbot_replay_guard.php';
if (!is_file($replayGuard) && defined('DIR_FS_CATALOG')) {
    $guardCandidates = glob(rtrim(str_replace('\\', '/', (string) DIR_FS_CATALOG), '/') . '/zc_plugins/SeekmodoAiChatbot/v*/catalog/includes/functions/seekmodo_ai_chatbot_replay_guard.php') ?: [];
    rsort($guardCandidates, SORT_NATURAL);
    $replayGuard = (string) ($guardCandidates[0] ?? $replayGuard);
}
if (is_file($replayGuard)) {
    require_once $replayGuard;
}
if (!function_exists('seekmodo_ai_chatbot_replay_claim')
    || !seekmodo_ai_chatbot_replay_claim($tenantHeader . '|' . $sigHeader, 600)
) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'replay_detected']);
    return;
}

$payload = json_decode($raw, true);
if (!is_array($payload)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'invalid_json']);
    return;
}

$libBase = null;
$candidates = [__DIR__ . '/includes/library/SeekmodoAiChatbot'];
if (defined('DIR_FS_CATALOG') && is_string(DIR_FS_CATALOG) && DIR_FS_CATALOG !== '') {
    $installed = glob(rtrim(str_replace('\\', '/', DIR_FS_CATALOG), '/') . '/zc_plugins/SeekmodoAiChatbot/v*/catalog/includes/library/SeekmodoAiChatbot') ?: [];
    rsort($installed, SORT_NATURAL);
    $candidates = array_merge($candidates, $installed);
}
$candidates[] = __DIR__ . '/../includes/library/SeekmodoAiChatbot';
foreach ($candidates as $dir) {
    if (is_dir($dir) && is_file($dir . '/TicketInboxService.php')) {
        $libBase = $dir . '/';
        break;
    }
}
if ($libBase === null) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'library_not_found']);
    return;
}

spl_autoload_register(static function (string $class) use ($libBase): void {
    $prefix = 'SeekmodoAiChatbot\\';
    $len = strlen($prefix);
    if (strncmp($prefix, $class, $len) !== 0) {
        return;
    }
    $relative = substr($class, $len);
    $file = $libBase . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

use SeekmodoAiChatbot\TicketInboxService;

$actionRaw = $payload['action'] ?? '';
$action = is_scalar($actionRaw) ? (string) $actionRaw : '';
unset($actionRaw);
try {
    $svc = new TicketInboxService();
    $result = $svc->dispatch($action, $payload);
    if (!isset($result['ok'])) {
        $result = array_merge(['ok' => true], $result);
    }
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (\InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => $e->getMessage() !== '' ? $e->getMessage() : 'server_error']);
}

// Let resume_ai (and similar) finish LLM work after the gateway has the JSON.
if (function_exists('fastcgi_finish_request')) {
    @fastcgi_finish_request();
} else {
    if (function_exists('session_write_close')) {
        @session_write_close();
    }
    @ob_end_flush();
    @flush();
}
