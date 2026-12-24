<?php
declare(strict_types=1);

// Regression test for the chatbot inbox HMAC hardening: the v2 signature
// covers the timestamp and exact signed requests cannot be replayed.

$chatbotTrees = glob(__DIR__ . '/../zc_plugins/SeekmodoAiChatbot/v*', GLOB_ONLYDIR);
usort($chatbotTrees, static function (string $a, string $b): int {
    return version_compare(basename($a), basename($b));
});
$chatbotTree = end($chatbotTrees);
$endpoint = $chatbotTree . '/catalog/seekmodo_ai_chatbot_inbox_api.php';
$guard = $chatbotTree . '/catalog/includes/functions/seekmodo_ai_chatbot_replay_guard.php';
require_once $guard;

function inbox_replay_check(bool $ok, string $what): void
{
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $what);
    }
    echo "PASS {$what}\n";
}

$src = file_get_contents($endpoint);
inbox_replay_check(is_string($src) && strpos($src, 'HTTP_X_SEEKMODO_SIGNATURE_V2') !== false, 'endpoint reads the timestamp-covered v2 signature header');
inbox_replay_check(is_string($src) && strpos($src, '$tsHeader . "\\n" . $raw') !== false, 'endpoint signs timestamp plus raw body');
inbox_replay_check(is_string($src) && strpos($src, 'seekmodo_ai_chatbot_replay_claim(') !== false, 'endpoint claims each accepted signature in the replay cache');

$guardSrc = file_get_contents($guard);
inbox_replay_check(is_string($guardSrc) && strpos($guardSrc, 'seekmodo_ai_chatbot_installation_cache_key(') !== false, 'replay claims use an installation-scoped cache key');
inbox_replay_check(is_string($guardSrc) && strpos($guardSrc, 'DB_DATABASE') !== false && strpos($guardSrc, 'DB_PREFIX') !== false, 'chatbot installation scope includes database identity');
inbox_replay_check(is_string($guardSrc) && strpos($guardSrc, 'apcu_add($cacheKey') !== false, 'APCu replay claims use the scoped cache key');
$scopedReplayBase = seekmodo_ai_chatbot_installation_cache_key('sm_ai_inbox_replay_test');
inbox_replay_check(preg_match('/^sm_ai_inbox_replay_test\.[a-f0-9]{32}$/', $scopedReplayBase) === 1, 'chatbot installation scope appends a 32-character hash');

$key = 'test-' . bin2hex(random_bytes(8));
inbox_replay_check(seekmodo_ai_chatbot_replay_claim($key, 60), 'first claim succeeds');
inbox_replay_check(!seekmodo_ai_chatbot_replay_claim($key, 60), 'exact replay is rejected');
inbox_replay_check(seekmodo_ai_chatbot_replay_claim($key . '-different', 60), 'a different signature can be claimed');
inbox_replay_check(!seekmodo_ai_chatbot_replay_claim('', 60), 'empty replay keys are rejected');

echo "OK: chatbot inbox timestamp signature and replay guard\n";
