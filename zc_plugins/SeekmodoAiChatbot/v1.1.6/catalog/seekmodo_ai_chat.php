<?php
/**
 * Seekmodo AI Chatbot API endpoint.
 *
 * Served only through Zen Cart's encapsulated index.php dispatcher. Direct
 * execution under zc_plugins is forbidden; installation never copies this file
 * outside zc_plugins.
 *
 * POST {message, session_id} → {reply} | {error}
 *
 * Supports the same PHP versions as the plugin manifest.
 */

declare(strict_types=1);

if (!function_exists('seekmodo_ai_chat_input_scalar')) {
    /**
     * Read one scalar JSON field without casting hostile array values.
     *
     * @param array<string,mixed> $source
     */
    function seekmodo_ai_chat_input_scalar(array $source, string $key, ?string $default = null): ?string
    {
        if (!array_key_exists($key, $source)) {
            return $default;
        }
        $value = $source[$key];
        if (!is_scalar($value)) {
            return $default;
        }
        return (string) $value;
    }
}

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


// Health probes (Better Stack chat_health_ok) GET this endpoint. Answer before
// preloading the plugin library so one PHP-8-only helper cannot 500 the probe
// when MultiPHP has the vhost on ea-php74 (2026-11-19 KIP staging outage).
$seekmodoAiChatMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($seekmodoAiChatMethod === 'GET' || $seekmodoAiChatMethod === 'HEAD') {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(405);
    echo json_encode(['error' => 'method_not_allowed']);
    exit;
}

if (!defined('IS_ADMIN_FLAG')) {
    $catalogRoot = __DIR__;
    $pluginCatalog = null;
    $normalized = str_replace('\\', '/', $catalogRoot);

    if (strpos($normalized, '/zc_plugins/') !== false) {
        // Running from plugin tree during development.
        $pluginCatalog = $catalogRoot;
        $resolved = realpath($catalogRoot . '/../../../..');
        $catalogRoot = $resolved !== false ? $resolved : dirname($catalogRoot, 4);
    } else {
        $pluginCatalog = seekmodo_ai_chat_find_plugin_catalog($catalogRoot);
    }

    // Prefer the highest filesystem plugin version's library even when Plugin Manager
    // still points at an older installed version (undefined-method fatals otherwise).
    if (is_string($pluginCatalog) && $pluginCatalog !== '') {
        seekmodo_ai_chat_preload_plugin_library($pluginCatalog);
    }

    chdir($catalogRoot);
    require $catalogRoot . '/includes/application_top.php';

    $initFile = null;
    if (is_string($pluginCatalog) && $pluginCatalog !== '') {
        $initFile = $pluginCatalog . '/includes/init_includes/init_seekmodo_ai_chatbot.php';
    }
    if (!is_string($initFile) || !is_file($initFile)) {
        // application_top should already have registered the plugin autoloader;
        // fall back to scanning installed plugin versions.
        $initFile = seekmodo_ai_chat_find_plugin_init($catalogRoot);
    }
    // Avoid re-including a newer init after Plugin Manager already loaded an older
    // observer class (different file path → fatal "Cannot redeclare class").
    if (
        is_string($initFile)
        && is_file($initFile)
        && !class_exists('\\SeekmodoAiChatbot\\Observers\\ChatbotWidgetObserver', false)
    ) {
        require_once $initFile;
    }
    if (!class_exists('\\SeekmodoAiChatbot\\ChatAgent', false) && is_string($pluginCatalog) && $pluginCatalog !== '') {
        seekmodo_ai_chat_preload_plugin_library($pluginCatalog);
    }

}

header('Content-Type: application/json; charset=utf-8');
seekmodo_ai_chat_send_cors_headers();

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'method_not_allowed']);
    exit;
}

if (!defined('SEEKMODO_AI_CHATBOT_ENABLED') || SEEKMODO_AI_CHATBOT_ENABLED !== 'true') {
    http_response_code(503);
    echo json_encode(['error' => 'chatbot_disabled']);
    exit;
}

$seekmodoGate = class_exists('\\SeekmodoAiChatbot\\SeekmodoEntitlementGate')
    ? \SeekmodoAiChatbot\SeekmodoEntitlementGate::evaluate()
    : ['ok' => false, 'reason' => 'gate_missing', 'message' => 'Seekmodo entitlement gate unavailable.'];
if (empty($seekmodoGate['ok'])) {
    http_response_code(403);
    echo json_encode([
        'error' => 'seekmodo_required',
        'reason' => (string) ($seekmodoGate['reason'] ?? 'unpaired'),
        'message' => (string) ($seekmodoGate['message'] ?? 'A paired paid Seekmodo account is required.'),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// Bound request size before decoding so a guest cannot make the endpoint
// allocate or parse arbitrarily large JSON bodies.
$contentLength = isset($_SERVER['CONTENT_LENGTH']) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
if ($contentLength > 65536) {
    http_response_code(413);
    echo json_encode(['error' => 'request_too_large']);
    exit;
}
$raw = file_get_contents('php://input') ?: '';
if (strlen($raw) > 65536) {
    http_response_code(413);
    echo json_encode(['error' => 'request_too_large']);
    exit;
}
$body = json_decode($raw, true);
if (!is_array($body)) {
    http_response_code(400);
    echo json_encode(['error' => 'invalid_json']);
    exit;
}

$action = trim((string) seekmodo_ai_chat_input_scalar($body, 'action', 'message'));
$validActions = [
    'message',
    'list_chats',
    'list_tickets',
    'chat_status',
    'resolve_chat',
    'reopen_chat',
    'leave_contact_send',
    'leave_contact_verify',
    'confirm_offline_ticket',
    'decline_offline_ticket',
];
if (!in_array($action, $validActions, true)) {
    http_response_code(400);
    echo json_encode(['error' => 'unknown_action']);
    exit;
}
$sessionId = (string) seekmodo_ai_chat_input_scalar($body, 'session_id', 'default');
if (strlen($sessionId) > 64 || !preg_match('/^[a-zA-Z0-9_-]+$/', $sessionId)) {
    $sessionId = 'default';
}
if (array_key_exists('message', $body)) {
    $candidateMessage = (string) seekmodo_ai_chat_input_scalar($body, 'message', '');
    $messageChars = function_exists('mb_strlen') ? mb_strlen($candidateMessage, 'UTF-8') : strlen($candidateMessage);
    if ($messageChars > 4000 || strlen($candidateMessage) > 16000) {
        http_response_code(400);
        echo json_encode(['error' => 'message_too_long', 'max_chars' => 4000]);
        exit;
    }
}
if (array_key_exists('email', $body) && strlen((string) seekmodo_ai_chat_input_scalar($body, 'email', '')) > 254) {
    http_response_code(400);
    echo json_encode(['error' => 'invalid_email']);
    exit;
}
if (array_key_exists('code', $body) && strlen(trim((string) seekmodo_ai_chat_input_scalar($body, 'code', ''))) > 12) {
    http_response_code(400);
    echo json_encode(['error' => 'invalid_code_or_email']);
    exit;
}

// Rate limiting is cost-aware: read-only widget polls get a larger bucket,
// while LLM-backed messages stay inside per-IP, per-session and global caps.
$readOnlyActions = ['list_chats', 'list_tickets', 'chat_status'];
$contactActions = ['leave_contact_send', 'leave_contact_verify', 'confirm_offline_ticket', 'decline_offline_ticket'];
$controlActions = ['resolve_chat', 'reopen_chat'];
$rateProfile = in_array($action, $readOnlyActions, true)
    ? 'read'
    : (in_array($action, $contactActions, true) ? 'contact' : (in_array($action, $controlActions, true) ? 'control' : 'message'));
$trustProxyHeaders = defined('SEEKMODO_AI_CHATBOT_TRUST_PROXY_HEADERS')
    && in_array(strtolower((string) constant('SEEKMODO_AI_CHATBOT_TRUST_PROXY_HEADERS')), ['1', 'true', 'yes', 'on'], true);
$rateLimits = [
    'ip_per_minute' => defined('SEEKMODO_AI_CHATBOT_RATE_LIMIT_RPM') ? max(1, (int) SEEKMODO_AI_CHATBOT_RATE_LIMIT_RPM) : 30,
    'session_per_minute' => defined('SEEKMODO_AI_CHATBOT_RATE_LIMIT_SESSION_RPM') ? max(1, (int) SEEKMODO_AI_CHATBOT_RATE_LIMIT_SESSION_RPM) : 8,
    'session_per_day' => defined('SEEKMODO_AI_CHATBOT_RATE_LIMIT_SESSION_DAILY') ? max(1, (int) SEEKMODO_AI_CHATBOT_RATE_LIMIT_SESSION_DAILY) : 120,
    'global_per_minute' => defined('SEEKMODO_AI_CHATBOT_RATE_LIMIT_GLOBAL_RPM') ? max(1, (int) SEEKMODO_AI_CHATBOT_RATE_LIMIT_GLOBAL_RPM) : 120,
    'global_per_day' => defined('SEEKMODO_AI_CHATBOT_RATE_LIMIT_GLOBAL_DAILY') ? max(1, (int) SEEKMODO_AI_CHATBOT_RATE_LIMIT_GLOBAL_DAILY) : 500,
];
$rateLimiter = new \SeekmodoAiChatbot\ChatRateLimiter();
$rateDecision = $rateLimiter->check(
    \SeekmodoAiChatbot\ChatRateLimiter::clientIpKey($_SERVER, $trustProxyHeaders),
    $sessionId,
    $rateProfile,
    $rateLimits
);
if (empty($rateDecision['ok'])) {
    http_response_code(429);
    header('Retry-After: ' . max(1, (int) ($rateDecision['retry_after'] ?? 30)));
    echo json_encode([
        'error' => 'rate_limit_exceeded',
        'reason' => (string) ($rateDecision['reason'] ?? 'rate_limit_exceeded'),
    ]);
    exit;
}

$shopper = seekmodo_ai_chat_resolve_shopper();

// Read-only chat calls run on every page view. Release the storefront
// session before the archive lookup so a slow chat request cannot block
// the next page load from this browser.
if (in_array($action, ['list_chats', 'list_tickets'], true) && function_exists('session_write_close')) {
    session_write_close();
}

if ($action === 'list_chats') {
    $rows = \SeekmodoAiChatbot\ChatArchive::listForShopper(
        (int) ($shopper['customers_id'] ?? 0),
        (string) ($shopper['email'] ?? '')
    );
    $chats = [];
    foreach ($rows as $row) {
        $chats[] = seekmodo_ai_chat_public_chat_row($row);
    }
    echo json_encode(['chats' => $chats], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'list_tickets') {
    $rows = \SeekmodoAiChatbot\ChatArchive::listTicketsForShopper(
        (int) ($shopper['customers_id'] ?? 0),
        (string) ($shopper['email'] ?? '')
    );
    $tickets = [];
    foreach ($rows as $row) {
        $tickets[] = seekmodo_ai_chat_public_chat_row($row);
    }
    echo json_encode(['tickets' => $tickets], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'chat_status') {
    $chat = seekmodo_ai_chat_verify_session_owner($sessionId, $shopper);
    if (function_exists('session_write_close')) {
        session_write_close();
    }
    if ($chat === null) {
        // A new chat has no archive row until the shopper's first
        // message, and the open widget polls before that. Answer 200 so
        // routine polls do not show up as thousands of 404s.
        echo json_encode(['chat_found' => false]);
        exit;
    }
    $chatId = (int) ($chat['chat_id'] ?? 0);
    if ($chatId > 0) {
        \SeekmodoAiChatbot\ChatArchive::touchShopperPresence($chatId);
        $chat['shopper_presence_at'] = date('Y-m-d H:i:s');
    }
    $recovery = \SeekmodoAiChatbot\ChatAgent::recoverTimedOutEscalationForSession($sessionId);
    if ($recovery !== null && !empty($recovery['recovered'])) {
        $chat = \SeekmodoAiChatbot\ChatArchive::getBySessionId($sessionId) ?? $chat;
    }
    $payload = seekmodo_ai_chat_public_chat_row($chat);
    if ($recovery !== null && !empty($recovery['recovered'])) {
        $payload['escalation_timed_out'] = true;
        $payload['needs_ticket_confirm'] = !empty($recovery['needs_ticket_confirm']);
        $payload['needs_email'] = !empty($recovery['needs_email']);
        $payload['recovery_message'] = (string) ($recovery['recovery_message'] ?? '');
        $payload['contact_email'] = (string) ($recovery['contact_email'] ?? '');
        $payload['status'] = 'open';
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'resolve_chat') {
    $chat = seekmodo_ai_chat_verify_session_owner($sessionId, $shopper);
    if ($chat === null) {
        http_response_code(404);
        echo json_encode(['error' => 'chat_not_found']);
        exit;
    }
    $chatId = (int) ($chat['chat_id'] ?? 0);
    if ($chatId < 1 || !\SeekmodoAiChatbot\ChatArchive::setStatus($chatId, 'resolved', 0)) {
        http_response_code(500);
        echo json_encode(['error' => 'resolve_failed']);
        exit;
    }
    \SeekmodoAiChatbot\ChatAgent::stampSessionResolved($sessionId);
    echo json_encode([
        'ok' => true,
        'session_id' => $sessionId,
        'status' => 'resolved',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'reopen_chat') {
    $chat = seekmodo_ai_chat_verify_session_owner($sessionId, $shopper);
    if ($chat === null) {
        http_response_code(404);
        echo json_encode(['error' => 'chat_not_found']);
        exit;
    }
    $chatId = (int) ($chat['chat_id'] ?? 0);
    $newStatus = $chatId > 0 ? \SeekmodoAiChatbot\ChatArchive::reopenChat($chatId, 0) : false;
    if ($newStatus === false) {
        http_response_code(400);
        echo json_encode(['error' => 'reopen_failed']);
        exit;
    }
    if ($newStatus === 'handed_off') {
        \SeekmodoAiChatbot\ChatAgent::stampSessionHandedOff($sessionId);
    } else {
        \SeekmodoAiChatbot\ChatAgent::stampSessionOpen($sessionId);
    }
    echo json_encode([
        'ok' => true,
        'session_id' => $sessionId,
        'chat_id' => $chatId,
        'status' => $newStatus,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// Message / offline-handoff actions: never continue another shopper's archived session.
$sessionGuard = seekmodo_ai_chat_ensure_owned_session($sessionId, $shopper);
$sessionId = $sessionGuard['session_id'];
$sessionForcedReset = !empty($sessionGuard['session_reset']);
// Ownership is recorded. The reply can take up to the MCP timeout, and
// that must not keep the shopper's page loads waiting on this session.
if (function_exists('session_write_close')) {
    session_write_close();
}

$llmProvider = \SeekmodoAiChatbot\Llm\LlmClient::configuredProvider();
$llmApiKey = \SeekmodoAiChatbot\Llm\LlmClient::apiKeyFor($llmProvider);
$model = \SeekmodoAiChatbot\Llm\LlmClient::configuredModel($llmProvider);
$mcpUrl = defined('SEEKMODO_AI_CHATBOT_MCP_URL') ? SEEKMODO_AI_CHATBOT_MCP_URL : '';
$mcpToken = defined('SEEKMODO_AI_CHATBOT_MCP_TOKEN') ? SEEKMODO_AI_CHATBOT_MCP_TOKEN : '';
$systemPrompt = defined('SEEKMODO_AI_CHATBOT_SYSTEM_PROMPT') ? SEEKMODO_AI_CHATBOT_SYSTEM_PROMPT : '';
$additionalRules = defined('SEEKMODO_AI_CHATBOT_ADDITIONAL_RULES') ? SEEKMODO_AI_CHATBOT_ADDITIONAL_RULES : '';
$maxToolRounds = defined('SEEKMODO_AI_CHATBOT_MAX_TOOL_ROUNDS') ? (int) SEEKMODO_AI_CHATBOT_MAX_TOOL_ROUNDS : 10;
$kbPath = defined('SEEKMODO_AI_CHATBOT_KB_PATH') ? SEEKMODO_AI_CHATBOT_KB_PATH : '';

$mcpTimeout = defined('SEEKMODO_AI_CHATBOT_MCP_TIMEOUT')
    ? (int) SEEKMODO_AI_CHATBOT_MCP_TIMEOUT
    : 120;
$mcpClient = new \SeekmodoAiChatbot\McpClient($mcpUrl, $mcpToken, $mcpTimeout);
$kbStore = new \SeekmodoAiChatbot\KbStore($kbPath !== '' ? $kbPath : null);
$sitemapIndex = new \SeekmodoAiChatbot\SitemapProductIndex($kbPath !== '' ? $kbPath : null);
$agent = new \SeekmodoAiChatbot\ChatAgent(
    $llmApiKey !== '' ? $llmApiKey : 'unavailable',
    $model,
    $systemPrompt,
    $mcpClient,
    $kbStore,
    $sitemapIndex,
    $maxToolRounds,
    $kbPath,
    null,
    $shopper,
    $additionalRules
);

// Contact capture while AI is unavailable (OTP via MCP — does not call OpenAI).
if ($action === 'leave_contact_send') {
    $email = strtolower(trim((string) seekmodo_ai_chat_input_scalar($body, 'email', '')));
    $result = $agent->leaveContactSend($sessionId, $email);
    if (empty($result['ok'])) {
        http_response_code(400);
    }
    echo json_encode(array_merge($result, [
        'session_id' => $sessionId,
        'session_reset' => $sessionForcedReset,
    ]), JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'leave_contact_verify') {
    $email = strtolower(trim((string) seekmodo_ai_chat_input_scalar($body, 'email', '')));
    $code = trim((string) seekmodo_ai_chat_input_scalar($body, 'code', ''));
    $result = $agent->leaveContactVerify($sessionId, $email, $code);
    if (empty($result['ok'])) {
        http_response_code(400);
    }
    echo json_encode(array_merge($result, [
        'session_id' => $sessionId,
        'assistant_unavailable' => true,
        'session_reset' => $sessionForcedReset,
    ]), JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'confirm_offline_ticket') {
    $result = $agent->confirmOfflineTicket($sessionId, trim((string) seekmodo_ai_chat_input_scalar($body, 'message', '')));
    if (empty($result['ok'])) {
        http_response_code(400);
    }
    echo json_encode(array_merge($result, [
        'session_id' => $sessionId,
        'session_reset' => $sessionForcedReset,
    ]), JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'decline_offline_ticket') {
    $result = $agent->declineOfflineTicket($sessionId);
    if (empty($result['ok'])) {
        http_response_code(400);
    }
    echo json_encode(array_merge($result, [
        'session_id' => $sessionId,
        'session_reset' => $sessionForcedReset,
    ]), JSON_UNESCAPED_UNICODE);
    exit;
}

$message = trim((string) seekmodo_ai_chat_input_scalar($body, 'message', ''));
if ($message === '') {
    http_response_code(400);
    echo json_encode(['error' => 'message_required']);
    exit;
}

// Opportunistic cleanup of abandoned session files (approx 1 in 40 requests).
if (mt_rand(1, 40) === 1) {
    try {
        \SeekmodoAiChatbot\ChatAgent::gcExpiredSessions();
    } catch (\Throwable $e) {
        // ignore GC failures
    }
}

try {
    // Engraving updates re-export Customily PDFs and can exceed 15–30s.
    @set_time_limit(180);

    if ($llmApiKey === '') {
        throw new \SeekmodoAiChatbot\ChatbotException('api_key_not_configured');
    }

    $result = $agent->processMessage($sessionId, $message);

    $payload = [
        'reply' => $result['reply'],
        'session_id' => $sessionId,
        'tools_called' => $result['tools_called'] ?? [],
        'session_reset' => !empty($result['session_reset']) || $sessionForcedReset,
    ];
    if (!empty($result['live_agent']) || (($result['status'] ?? '') === 'live')) {
        $payload['live_agent'] = true;
        $payload['status'] = 'live';
    } elseif (!empty($result['status'])) {
        $payload['status'] = (string) $result['status'];
    }
    if (!empty($result['suppressed'])) {
        $payload['suppressed'] = true;
    }
    if (!empty($result['assistant_unavailable'])) {
        $payload['assistant_unavailable'] = true;
        $payload['needs_email'] = !empty($result['needs_email']);
        $payload['needs_ticket_confirm'] = !empty($result['needs_ticket_confirm']);
        $payload['ticket_opened'] = !empty($result['ticket_opened']);
        $payload['has_contact'] = !empty($result['has_contact']);
        $payload['contact_email'] = (string) ($result['contact_email'] ?? '');
    }
    if (!empty($result['escalation_timed_out']) || !empty($result['recovered'])) {
        $payload['escalation_timed_out'] = true;
        $payload['needs_ticket_confirm'] = !empty($result['needs_ticket_confirm']);
        $payload['needs_email'] = !empty($result['needs_email']);
        if (!empty($result['recovery_message'])) {
            $payload['recovery_message'] = (string) $result['recovery_message'];
        }
        if (!empty($result['contact_email'])) {
            $payload['contact_email'] = (string) $result['contact_email'];
        }
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
} catch (\SeekmodoAiChatbot\ChatbotException $e) {
    try {
        $fallback = $agent->handleAssistantUnavailable($sessionId, $message);
        echo json_encode([
            'assistant_unavailable' => true,
            'reply' => $fallback['reply'],
            'needs_email' => !empty($fallback['needs_email']),
            'needs_ticket_confirm' => !empty($fallback['needs_ticket_confirm']),
            'ticket_opened' => !empty($fallback['ticket_opened']),
            'has_contact' => !empty($fallback['has_contact']),
            'contact_email' => (string) ($fallback['contact_email'] ?? ''),
            'session_id' => $sessionId,
            'session_reset' => !empty($fallback['session_reset']) || $sessionForcedReset,
            'error_code' => $e->getMessage(),
        ], JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $fallbackError) {
        http_response_code(500);
        echo json_encode([
            'error' => 'assistant_unavailable',
        ]);
    }
} catch (\Throwable $e) {
    try {
        $fallback = $agent->handleAssistantUnavailable($sessionId, $message);
        echo json_encode([
            'assistant_unavailable' => true,
            'reply' => $fallback['reply'],
            'needs_email' => !empty($fallback['needs_email']),
            'needs_ticket_confirm' => !empty($fallback['needs_ticket_confirm']),
            'ticket_opened' => !empty($fallback['ticket_opened']),
            'has_contact' => !empty($fallback['has_contact']),
            'contact_email' => (string) ($fallback['contact_email'] ?? ''),
            'session_id' => $sessionId,
            'session_reset' => !empty($fallback['session_reset']) || $sessionForcedReset,
            'error_code' => 'internal_error',
        ], JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $fallbackError) {
        http_response_code(500);
        echo json_encode([
            'error' => 'internal_error',
        ]);
    }
}

/**
 * Allow CORS only for same-host origins so session cookies can be used safely.
 */
function seekmodo_ai_chat_send_cors_headers(): void
{
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin === '') {
        return;
    }
    $originHost = parse_url($origin, PHP_URL_HOST);
    $requestHost = (string) ($_SERVER['HTTP_HOST'] ?? '');
    $requestHost = preg_replace('/:\d+$/', '', $requestHost) ?: $requestHost;
    if (!is_string($originHost) || strcasecmp($originHost, $requestHost) !== 0) {
        return;
    }
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Access-Control-Allow-Credentials: true');
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
    header('Vary: Origin');
}

/**
 * Resolve the storefront shopper from the Zen Cart session (never from request body).
 *
 * @return array{logged_in: bool, customers_id: int, email: string, first_name: string, last_name: string}
 */
function seekmodo_ai_chat_resolve_shopper(): array
{
    $guest = [
        'logged_in' => false,
        'customers_id' => 0,
        'email' => '',
        'first_name' => '',
        'last_name' => '',
    ];
    $customersId = (int) ($_SESSION['customer_id'] ?? 0);
    if ($customersId <= 0) {
        return $guest;
    }

    global $db;
    $email = '';
    $firstName = '';
    $lastName = '';
    if (isset($db) && is_object($db) && defined('TABLE_CUSTOMERS')) {
        $row = $db->Execute(
            'SELECT customers_email_address, customers_firstname, customers_lastname
               FROM ' . TABLE_CUSTOMERS . '
              WHERE customers_id = ' . $customersId . '
              LIMIT 1'
        );
        if ($row && !$row->EOF) {
            $email = strtolower(trim((string) $row->fields['customers_email_address']));
            $firstName = trim((string) $row->fields['customers_firstname']);
            $lastName = trim((string) ($row->fields['customers_lastname'] ?? ''));
        }
    }

    // Session claims login but email is missing — treat as guest (no private lookups).
    if ($email === '') {
        return $guest;
    }

    return [
        'logged_in' => true,
        'customers_id' => $customersId,
        'email' => $email,
        'first_name' => $firstName,
        'last_name' => $lastName,
    ];
}

/**
 * Locate the newest SeekmodoAiChatbot catalog directory on disk.
 */
function seekmodo_ai_chat_find_plugin_catalog(string $catalogRoot): ?string
{
    $base = rtrim($catalogRoot, '/\\') . '/zc_plugins/SeekmodoAiChatbot';
    if (!is_dir($base)) {
        return null;
    }
    $versions = glob($base . '/v*', GLOB_ONLYDIR) ?: [];
    rsort($versions, SORT_NATURAL);
    foreach ($versions as $versionDir) {
        $candidate = $versionDir . '/catalog';
        if (is_dir($candidate . '/includes/library/SeekmodoAiChatbot')) {
            return $candidate;
        }
    }
    return null;
}

/**
 * Load library classes from a plugin catalog path before Plugin Manager autoload
 * can bind an older version (e.g. confirmOfflineTicket missing → HTTP 500).
 */
function seekmodo_ai_chat_preload_plugin_library(string $pluginCatalog): void
{
    $lib = rtrim($pluginCatalog, '/\\') . '/includes/library/SeekmodoAiChatbot';
    if (!is_dir($lib)) {
        return;
    }
    $order = [
        'ChatbotException.php',
        'McpClient.php',
        'KbStore.php',
        'SitemapProductIndex.php',
        'SeekmodoProductSearch.php',
        'SeekmodoTenantChatTools.php',
        'SeekmodoEntitlementGate.php',
        'ModelCatalog.php',
        'StoreContext.php',
        'ChatArchive.php',
        'ChatAgent.php',
    ];
    foreach ($order as $file) {
        $path = $lib . '/' . $file;
        if (is_file($path)) {
            require_once $path;
        }
    }
    $llmDir = $lib . '/Llm';
    if (is_dir($llmDir)) {
        foreach ([
            'LlmResult.php',
            'ProviderAdapter.php',
            'OpenAiCompatibleAdapter.php',
            'AnthropicAdapter.php',
            'LlmClient.php',
        ] as $file) {
            $path = $llmDir . '/' . $file;
            if (is_file($path)) {
                require_once $path;
            }
        }
    }
    // Cron/CLI-only helpers — do not eager-load on the shopper request path.
    $skip = ['PostChatAnalyzer.php' => true];
    foreach (glob($lib . '/*.php') ?: [] as $path) {
        if (isset($skip[basename($path)])) {
            continue;
        }
        require_once $path;
    }
}

function seekmodo_ai_chat_find_plugin_init(string $catalogRoot): ?string
{
    $catalog = seekmodo_ai_chat_find_plugin_catalog($catalogRoot);
    if ($catalog === null) {
        return null;
    }
    $init = $catalog . '/includes/init_includes/init_seekmodo_ai_chatbot.php';
    return is_file($init) ? $init : null;
}

/**
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function seekmodo_ai_chat_public_chat_row(array $row): array
{
    $messages = [];
    foreach (($row['messages'] ?? []) as $m) {
        if (!is_array($m)) {
            continue;
        }
        $role = (string) ($m['role'] ?? '');
        $content = trim((string) ($m['content'] ?? ''));
        if ($content === '' || !in_array($role, ['user', 'assistant', 'admin'], true)) {
            continue;
        }
        $entry = ['role' => $role, 'content' => $content];
        if ($role === 'admin' && !empty($m['date'])) {
            $entry['date'] = (string) $m['date'];
        }
        $messages[] = $entry;
    }

    $status = (string) ($row['status'] ?? 'open');
    $agentName = '';
    if ($status === 'live') {
        $agentName = \SeekmodoAiChatbot\ChatArchive::assigneeDisplayName((int) ($row['assigned_admin_id'] ?? 0));
    }

    return [
        'chat_id' => (int) ($row['chat_id'] ?? 0),
        'session_id' => (string) ($row['session_id'] ?? ''),
        'status' => $status,
        'preview' => (string) ($row['preview'] ?? ''),
        'updated_at' => (string) ($row['date_updated'] ?? ''),
        'agent_name' => $agentName,
        'awaiting_human' => !empty($row['awaiting_human'])
            || \SeekmodoAiChatbot\ChatArchive::isAwaitingHuman($row),
        'messages' => $messages,
    ];
}

function seekmodo_ai_chat_session_claim(string $sessionId): void
{
    if ($sessionId === '') {
        return;
    }
    if (!isset($_SESSION['seekmodo_ai_owned_sessions']) || !is_array($_SESSION['seekmodo_ai_owned_sessions'])) {
        $_SESSION['seekmodo_ai_owned_sessions'] = [];
    }
    $_SESSION['seekmodo_ai_owned_sessions'][$sessionId] = time();
}

function seekmodo_ai_chat_session_claimed(string $sessionId): bool
{
    return $sessionId !== '' && !empty($_SESSION['seekmodo_ai_owned_sessions'][$sessionId]);
}

function seekmodo_ai_chat_session_file_exists(string $sessionId): bool
{
    $safe = preg_replace('/[^a-zA-Z0-9_-]/', '', $sessionId) ?: '';
    if ($safe === '' || !class_exists('\\SeekmodoAiChatbot\\ChatAgent')) {
        return false;
    }
    try {
        $file = \SeekmodoAiChatbot\ChatAgent::sessionsDirectory() . '/' . $safe . '.json';
    } catch (\Throwable $e) {
        return false;
    }
    return is_file($file);
}

function seekmodo_ai_chat_new_session_id(): string
{
    try {
        return 'sess_' . bin2hex(random_bytes(16));
    } catch (\Throwable $e) {
        return 'sess_' . md5(uniqid((string) mt_rand(), true));
    }
}

/**
 * @param array{logged_in?: bool, customers_id?: int, email?: string} $shopper
 * @return array<string, mixed>|null
 */
function seekmodo_ai_chat_verify_session_owner(string $sessionId, array $shopper): ?array
{
    try {
        $chat = \SeekmodoAiChatbot\ChatArchive::getBySessionId($sessionId);
    } catch (\Throwable $e) {
        return null;
    }
    if ($chat === null) {
        return null;
    }

    $shopperId = (int) ($shopper['customers_id'] ?? 0);
    $shopperEmail = strtolower(trim((string) ($shopper['email'] ?? '')));
    $chatId = (int) ($chat['customers_id'] ?? 0);
    $chatEmail = strtolower(trim((string) ($chat['customer_email'] ?? '')));

    if ($shopperId > 0) {
        if ($chatId === $shopperId) {
            return $chat;
        }
        if ($chatId < 1 && $chatEmail !== '' && $chatEmail === $shopperEmail && !empty($chat['email_verified'])) {
            return $chat;
        }
        // Guest started this chat in the same PHP session, then logged in.
        // Only bridge when the archive has no contact email yet, or it matches.
        if ($chatId < 1 && seekmodo_ai_chat_session_claimed($sessionId)
            && ($chatEmail === '' || $chatEmail === $shopperEmail)
        ) {
            return $chat;
        }
        return null;
    }

    // Anonymous: never adopt a logged-in customer's archive.
    if ($chatId > 0) {
        return null;
    }
    // Verified guest email match, or this PHP session already claimed the id.
    if ($chatEmail !== '' && $shopperEmail !== '' && $chatEmail === $shopperEmail) {
        return $chat;
    }
    if (seekmodo_ai_chat_session_claimed($sessionId)) {
        return $chat;
    }

    return null;
}

/**
 * Keep message/handoff flows on a session the current shopper may use.
 * Unknown sessions are allowed (first message creates history); foreign
 * archive rows or unclaimed history files are rotated so localStorage
 * leftovers cannot leak transcripts between shoppers.
 *
 * @param array{logged_in?: bool, customers_id?: int, email?: string} $shopper
 * @return array{session_id: string, session_reset: bool}
 */
function seekmodo_ai_chat_ensure_owned_session(string $sessionId, array $shopper): array
{
    $archiveLookupFailed = false;
    try {
        $chat = \SeekmodoAiChatbot\ChatArchive::getBySessionId($sessionId);
    } catch (\Throwable $e) {
        // Do not claim the caller-supplied id when ownership cannot be verified.
        $chat = null;
        $archiveLookupFailed = true;
    }

    if ($archiveLookupFailed) {
        if (seekmodo_ai_chat_session_claimed($sessionId)) {
            return ['session_id' => $sessionId, 'session_reset' => false];
        }
        $newId = seekmodo_ai_chat_new_session_id();
        seekmodo_ai_chat_session_claim($newId);
        return ['session_id' => $newId, 'session_reset' => true];
    }

    if ($chat !== null) {
        if (seekmodo_ai_chat_verify_session_owner($sessionId, $shopper) !== null) {
            seekmodo_ai_chat_session_claim($sessionId);
            return ['session_id' => $sessionId, 'session_reset' => false];
        }
        $newId = seekmodo_ai_chat_new_session_id();
        seekmodo_ai_chat_session_claim($newId);
        return ['session_id' => $newId, 'session_reset' => true];
    }

    // No archive row: allow only if unused, or already claimed by this PHP session.
    if (seekmodo_ai_chat_session_file_exists($sessionId)) {
        if (seekmodo_ai_chat_session_claimed($sessionId)) {
            return ['session_id' => $sessionId, 'session_reset' => false];
        }
        $newId = seekmodo_ai_chat_new_session_id();
        seekmodo_ai_chat_session_claim($newId);
        return ['session_id' => $newId, 'session_reset' => true];
    }

    seekmodo_ai_chat_session_claim($sessionId);
    return ['session_id' => $sessionId, 'session_reset' => false];
}
