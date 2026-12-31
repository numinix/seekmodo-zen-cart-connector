<?php
declare(strict_types=1);

// The inbox registration's mcp_url is the chatbot's configured store MCP
// endpoint. The standalone Numinix MCP configuration is only a fallback for
// older installs that have not configured the chatbot key yet.

define('SEEKMODO_AI_CHATBOT_MCP_URL', 'https://shop.example.com/numinix_mcp.php');
define('NUMINIX_MCP_URL', 'https://shop.example.com/legacy-mcp-endpoint.php');

$trees = glob(__DIR__ . '/../zc_plugins/Seekmodo/v*', GLOB_ONLYDIR);
usort($trees, static function (string $a, string $b): int {
    return version_compare(basename($a), basename($b));
});
$tree = end($trees);
require_once $tree . '/catalog/includes/library/Numinix/Seekmodo/InboxProbe.php';

$method = new ReflectionMethod(\Numinix\Seekmodo\InboxProbe::class, 'detectNuminixMcpUrl');
$method->setAccessible(true);
$actual = $method->invoke(null);
if ($actual !== 'https://shop.example.com/numinix_mcp.php') {
    fwrite(STDERR, 'FAIL: chatbot MCP endpoint wins over legacy fallback; got ' . var_export($actual, true) . PHP_EOL);
    exit(1);
}
echo "PASS: inbox registration uses the chatbot MCP endpoint before the legacy fallback\n";
