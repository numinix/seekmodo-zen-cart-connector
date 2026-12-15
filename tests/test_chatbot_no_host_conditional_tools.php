<?php
declare(strict_types=1);

// Regression test for the moderation finding that extra chatbot tools were
// silently enabled only on Numinix-owned hostnames.

$chatbotTrees = glob(__DIR__ . '/../zc_plugins/SeekmodoAiChatbot/v*', GLOB_ONLYDIR);
usort($chatbotTrees, static function (string $a, string $b): int {
    return version_compare(basename($a), basename($b));
});
$chatbotTree = end($chatbotTrees);
$src = file_get_contents($chatbotTree . '/catalog/includes/library/SeekmodoAiChatbot/ChatAgent.php');
if (!is_string($src) || $src === '') {
    throw new RuntimeException('FAIL: cannot read ChatAgent.php');
}

function host_tool_check(bool $ok, string $what): void
{
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $what);
    }
    echo "PASS {$what}\n";
}

host_tool_check(strpos($src, 'numinixShopperToolsEnabled') === false, 'no hidden hostname-based tool gate');
host_tool_check(strpos($src, 'mcp_nx_order_summary') === false, 'Numinix-only order tool is not exposed');
host_tool_check(strpos($src, 'mcp_nx_license_status') === false, 'Numinix-only license tool is not exposed');
host_tool_check(strpos($src, 'mcp_nx_support_ticket_create') === false, 'Numinix-only ticket tool is not exposed');
host_tool_check(strpos($src, 'nx.order.summary') === false, 'Numinix-only backend order call removed');
host_tool_check(strpos($src, 'nx.license.status') === false, 'Numinix-only backend license call removed');
host_tool_check(strpos($src, 'nx.support.ticket.create') === false, 'Numinix-only backend ticket call removed');
host_tool_check(strpos($src, 'Numinix supports') === false, 'shopper prompt does not hard-code a merchant brand');
host_tool_check(strpos($src, 'strpos($toolName, "nx_support")') === false && strpos($src, "nx_support") === false, 'prompt capability detection is not brand-specific');
host_tool_check(strpos($src, 'tenantChatTools()->definitions()') !== false, 'merchant-configured tenant tools remain available generically');

echo "OK: no hidden host-conditional chatbot tools\n";
