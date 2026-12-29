<?php
/**
 * Encapsulated public endpoints for Seekmodo AI Chatbot.
 *
 * Runs before init_sanitize.php and dispatches index.php requests without
 * copying endpoint files into the catalog root.
 */
if (!defined('IS_ADMIN_FLAG') || IS_ADMIN_FLAG) {
    return;
}

$endpointRaw = $_GET['seekmodo_ai_chatbot_endpoint'] ?? '';
$endpoint = is_scalar($endpointRaw)
    ? strtolower(trim((string) $endpointRaw))
    : '';
unset($endpointRaw);
if ($endpoint === '') {
    return;
}

// Zen Cart stores a session as one record and saves all of it when a request
// ends. The chat runs beside the shopper's own page loads, so saving it here
// could undo what one of those just did, such as emptying the cart after an
// order. Chat requests only read the session; ChatAgent::openSession() is for
// the few that change it.
if (session_status() === PHP_SESSION_ACTIVE) {
    session_abort();
}

$map = [
    'chat' => 'seekmodo_ai_chat.php',
    'inbox-api' => 'seekmodo_ai_chatbot_inbox_api.php',
    'portal-token' => 'seekmodo_ai_chatbot_portal_token.php',
];
if (!isset($map[$endpoint])) {
    http_response_code(404);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, max-age=0');
    echo json_encode(['ok' => false, 'error' => 'unknown_chatbot_endpoint']);
    exit;
}

// Endpoint requests are API calls, not page renders. Remove routing inputs
// that would otherwise be meaningful to Zen Cart if execution ever continued.
unset($_GET['main_page'], $_REQUEST['main_page']);

$file = dirname(__DIR__, 2) . '/' . $map[$endpoint];
if (!is_file($file)) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => 'chatbot_endpoint_missing']);
    exit;
}

if (!defined('SEEKMODO_AI_CHATBOT_ENCAPSULATED_ENDPOINT')) {
    define('SEEKMODO_AI_CHATBOT_ENCAPSULATED_ENDPOINT', true);
}
require $file;
exit;
