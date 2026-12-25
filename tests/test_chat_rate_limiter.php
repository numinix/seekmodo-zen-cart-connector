<?php
declare(strict_types=1);

// Regression test for cost-aware, multi-dimensional public chat rate limiting.

$chatbotTrees = glob(__DIR__ . '/../zc_plugins/SeekmodoAiChatbot/v*', GLOB_ONLYDIR);
usort($chatbotTrees, static function (string $a, string $b): int {
    return version_compare(basename($a), basename($b));
});
$chatbotTree = end($chatbotTrees);
require_once $chatbotTree . '/catalog/includes/library/SeekmodoAiChatbot/ChatRateLimiter.php';

use SeekmodoAiChatbot\ChatRateLimiter;

function chat_rate_check(bool $ok, string $what): void
{
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $what);
    }
    echo "PASS {$what}\n";
}

$tmpDir = __DIR__ . '/../.tmp';
if (!is_dir($tmpDir)) {
    mkdir($tmpDir, 0777, true);
}
$file = $tmpDir . '/chat-rate-limiter-test-' . bin2hex(random_bytes(4)) . '.json';
$limiter = new ChatRateLimiter($file);
$now = 1800000000;

$limits = [
    'ip_per_minute' => 2,
    'session_per_minute' => 100,
    'session_per_day' => 1000,
    'global_per_minute' => 100,
    'global_per_day' => 1000,
];
chat_rate_check($limiter->check('203.0.113.10', 's1', 'message', $limits, $now)['ok'], 'first IP allowance passes');
chat_rate_check($limiter->check('203.0.113.10', 's2', 'message', $limits, $now + 1)['ok'], 'second IP allowance passes');
$r = $limiter->check('203.0.113.10', 's3', 'message', $limits, $now + 2);
chat_rate_check(!$r['ok'] && $r['reason'] === 'ip_rate_limit_exceeded', 'third same-IP message in minute is rejected');
chat_rate_check($limiter->check('203.0.113.10', 's4', 'message', $limits, $now + 62)['ok'], 'IP minute window expires');

$file2 = $tmpDir . '/chat-rate-limiter-test-' . bin2hex(random_bytes(4)) . '.json';
$limiter = new ChatRateLimiter($file2);
$limits['ip_per_minute'] = 100;
$limits['session_per_minute'] = 2;
chat_rate_check($limiter->check('203.0.113.11', 'same-session', 'message', $limits, $now)['ok'], 'first session allowance passes');
chat_rate_check($limiter->check('203.0.113.12', 'same-session', 'message', $limits, $now + 1)['ok'], 'session bucket is independent of source IP');
$r = $limiter->check('203.0.113.13', 'same-session', 'message', $limits, $now + 2);
chat_rate_check(!$r['ok'] && $r['reason'] === 'session_rate_limit_exceeded', 'same session cannot rotate IPs to bypass its minute bucket');

$file3 = $tmpDir . '/chat-rate-limiter-test-' . bin2hex(random_bytes(4)) . '.json';
$limiter = new ChatRateLimiter($file3);
$limits['session_per_minute'] = 100;
$limits['session_per_day'] = 2;
chat_rate_check($limiter->check('203.0.113.20', 'daily-session', 'message', $limits, $now)['ok'], 'daily first pass');
chat_rate_check($limiter->check('203.0.113.20', 'daily-session', 'message', $limits, $now + 70)['ok'], 'daily second pass');
$r = $limiter->check('203.0.113.20', 'daily-session', 'message', $limits, $now + 140);
chat_rate_check(!$r['ok'] && $r['reason'] === 'session_daily_limit_exceeded', 'session daily cap is enforced');

$file4 = $tmpDir . '/chat-rate-limiter-test-' . bin2hex(random_bytes(4)) . '.json';
$limiter = new ChatRateLimiter($file4);
$limits['session_per_day'] = 1000;
$limits['global_per_day'] = 2;
chat_rate_check($limiter->check('203.0.113.30', 'g1', 'message', $limits, $now)['ok'], 'global daily first pass');
chat_rate_check($limiter->check('203.0.113.31', 'g2', 'message', $limits, $now + 1)['ok'], 'global daily second pass');
$r = $limiter->check('203.0.113.32', 'g3', 'message', $limits, $now + 2);
chat_rate_check(!$r['ok'] && $r['reason'] === 'global_daily_limit_exceeded', 'global daily cap stops rotating IP/session LLM spend');

$file5 = $tmpDir . '/chat-rate-limiter-test-' . bin2hex(random_bytes(4)) . '.json';
$limiter = new ChatRateLimiter($file5);
$limits = [
    'ip_per_minute' => 1000,
    'session_per_minute' => 1000,
    'session_per_day' => 1,
    'global_per_minute' => 1000,
    'global_per_day' => 1000,
];
chat_rate_check($limiter->check('203.0.113.40', 'polling-session', 'read', $limits, $now)['ok'], 'read-only status poll passes');
chat_rate_check($limiter->check('203.0.113.40', 'polling-session', 'message', $limits, $now + 1)['ok'], 'read-only polling does not consume the message allowance');
$r = $limiter->check('203.0.113.40', 'polling-session', 'message', $limits, $now + 2);
chat_rate_check(!$r['ok'] && $r['reason'] === 'session_daily_limit_exceeded', 'message allowance itself is still enforced');

$file6 = $tmpDir . '/chat-rate-limiter-test-' . bin2hex(random_bytes(4)) . '.json';
$limiter = new ChatRateLimiter($file6);
chat_rate_check($limiter->check('203.0.113.50', 'default', 'read', $limits, $now)['ok'], 'a request without a chat id passes');
for ($i = 1; $i < 30; $i++) {
    $limiter->check('203.0.113.50', 'default', 'read', $limits, $now + $i);
}
$r = $limiter->check('203.0.113.50', 'default', 'read', $limits, $now + 30);
chat_rate_check(!$r['ok'] && $r['reason'] === 'session_daily_limit_exceeded', 'requests without a chat id are still limited per IP');
chat_rate_check($limiter->check('203.0.113.51', 'default', 'read', $limits, $now + 31)['ok'], 'one shopper without a chat id does not use up the allowance of another');

$server = [
    'REMOTE_ADDR' => '10.0.0.8',
    'HTTP_CF_CONNECTING_IP' => '203.0.113.99',
    'HTTP_X_FORWARDED_FOR' => '198.51.100.20, 10.0.0.8',
];
chat_rate_check(ChatRateLimiter::clientIpKey($server, false) === '10.0.0.8', 'proxy headers are ignored by default');
chat_rate_check(ChatRateLimiter::clientIpKey($server, true) === '203.0.113.99', 'opt-in trusted proxy mode uses Cloudflare client IP');
unset($server['HTTP_CF_CONNECTING_IP']);
chat_rate_check(ChatRateLimiter::clientIpKey($server, true) === '198.51.100.20', 'opt-in trusted proxy mode uses leftmost XFF IP');

$installer = (string) file_get_contents($chatbotTree . '/Installer/ScriptedInstaller.php');
chat_rate_check(strpos($installer, 'seekmodo_ai_chatbot_rate_limiter.json') !== false, 'uninstall removes the actual rate-limiter state file');

echo "OK: chat rate limiter\n";
