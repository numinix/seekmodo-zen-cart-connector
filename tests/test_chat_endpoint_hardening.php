<?php
declare(strict_types=1);

// Static regression checks for the public chat endpoint's request-size,
// action, input, and rate-limit boundaries.

$chatbotTrees = glob(__DIR__ . '/../zc_plugins/SeekmodoAiChatbot/v*', GLOB_ONLYDIR);
usort($chatbotTrees, static function (string $a, string $b): int {
    return version_compare(basename($a), basename($b));
});
$chatbotTree = end($chatbotTrees);
$file = $chatbotTree . '/catalog/seekmodo_ai_chat.php';
$src = file_get_contents($file);
if (!is_string($src) || $src === '') {
    throw new RuntimeException('FAIL: cannot read chat endpoint');
}

function endpoint_check(bool $ok, string $what): void
{
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $what);
    }
    echo "PASS {$what}\n";
}

endpoint_check(strpos($src, '$contentLength > 65536') !== false, 'Content-Length is bounded before decoding');
endpoint_check(strpos($src, 'strlen($raw) > 65536') !== false, 'raw JSON body is bounded');
endpoint_check(strpos($src, "'unknown_action'") !== false, 'action allowlist rejects unknown actions');
endpoint_check(strpos($src, 'strlen($sessionId) > 64') !== false, 'session ids are length-bounded');
endpoint_check(strpos($src, '$messageChars > 4000') !== false, 'chat messages have a character cap');
endpoint_check(strpos($src, 'strlen($candidateMessage) > 16000') !== false, 'chat messages have a byte cap');
endpoint_check(strpos($src, 'new \\SeekmodoAiChatbot\\ChatRateLimiter()') !== false, 'multi-dimensional rate limiter is used');
endpoint_check(strpos($src, 'seekmodo_ai_chat_check_rate_limit(') === false, 'legacy IP-only file counter was removed');
endpoint_check(strpos($src, "'global_per_day'") !== false, 'global daily LLM quota cap is enforced');
endpoint_check(strpos($src, "'session_per_day'") !== false, 'per-session daily quota cap is enforced');
endpoint_check(strpos($src, 'Retry-After:') !== false, 'rate-limit responses include Retry-After');
endpoint_check(strpos($src, 'LlmClient::configuredProvider()') !== false, 'chat endpoint resolves the configured LLM provider');
endpoint_check(strpos($src, 'LlmClient::apiKeyFor($llmProvider)') !== false, 'chat endpoint validates the selected provider API key');
endpoint_check(strpos($src, '$llmApiKey ===') !== false, 'missing-key guard uses the selected provider key');
endpoint_check(strpos($src, '$apiKey ===') === false, 'missing-key guard no longer requires OpenAI for every provider');

$ratePos = strpos($src, '$rateDecision = $rateLimiter->check(');
$agentPos = strpos($src, 'new \\SeekmodoAiChatbot\\ChatAgent(');
endpoint_check($ratePos !== false && $agentPos !== false && $ratePos < $agentPos, 'rate limiting runs before LLM agent construction');

echo "OK: chat endpoint hardening\n";
