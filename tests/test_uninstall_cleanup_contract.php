<?php
declare(strict_types=1);

// Static regression contract for the Plugins Library uninstall rule: every
// runtime artifact family created by the shipping plugins has a corresponding
// exact-path cleanup in the installers, and the packaged readme documents the
// destructive transcript-table behavior before a merchant uninstalls.

$connectorTrees = glob(__DIR__ . '/../zc_plugins/Seekmodo/v*', GLOB_ONLYDIR);
usort($connectorTrees, static function (string $a, string $b): int {
    return version_compare(basename($a), basename($b));
});
$connectorTree = end($connectorTrees);
$chatbotTrees = glob(__DIR__ . '/../zc_plugins/SeekmodoAiChatbot/v*', GLOB_ONLYDIR);
usort($chatbotTrees, static function (string $a, string $b): int {
    return version_compare(basename($a), basename($b));
});
$chatbotTree = end($chatbotTrees);

function uninstall_check(bool $ok, string $what): void
{
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $what);
    }
    echo "PASS {$what}\n";
}

$connector = (string) file_get_contents($connectorTree . '/Installer/ScriptedInstaller.php');
foreach ([
    'numinix_seekmodo.log' => 'connector debug log cleanup',
    'numinix_seekmodo_indexer.log' => 'connector full-indexer log cleanup',
    'numinix_seekmodo_delta.log' => 'connector delta-indexer log cleanup',
    'numinix_seekmodo_push_catalog.lock' => 'connector full-indexer lock cleanup',
    'numinix_seekmodo_index_delta.lock' => 'connector delta-indexer lock cleanup',
    '.numinix_seekmodo_promotion_observed' => 'connector promotion observed fallback cleanup',
    '.numinix_seekmodo_promotion_errors' => 'connector promotion error fallback cleanup',
    "cache/numinix_seekmodo" => 'connector cache tree cleanup',
    'DIR_FS_SQL_CACHE' => 'connector sql-cache tree cleanup',
    'sys_get_temp_dir()' => 'connector temporary fallback cache cleanup',
    "DELETE FROM ' . TABLE_CONFIGURATION" => 'connector configuration cleanup',
    'zen_deregister_admin_pages' => 'connector admin-page deregistration',
] as $needle => $label) {
    uninstall_check(strpos($connector, $needle) !== false, $label);
}

$chatbot = (string) file_get_contents($chatbotTree . '/Installer/ScriptedInstaller.php');
foreach ([
    'DROP TABLE IF EXISTS' => 'chatbot drops transcript/dedupe tables',
    'seekmodo_ai_chatbot_chats' => 'chatbot transcript table cleanup',
    'seekmodo_ai_chatbot_inbound_uid' => 'chatbot inbound-dedupe table cleanup',
    'seekmodo_ai_chatbot_rate_limiter.json' => 'chatbot rate-limiter state cleanup',
    "removeTreeSafely(\$catalog . '/cache/seekmodo_ai_chatbot')" => 'chatbot cache tree cleanup',
    "removeTreeSafely(\$catalog . '/cache/seekmodo_ai_chatbot_sessions')" => 'chatbot session cache cleanup',
    "removeTreeSafely(\$tempDir . '/seekmodo_ai_chatbot_sessions')" => 'chatbot temporary session cache cleanup',
    'seekmodo-chat-mcp-' => 'chatbot legacy tenant-tool cache cleanup',
    'agent-icon.' => 'chatbot uploaded widget icon cleanup',
    'removeLegacyDashboardEdit' => 'chatbot legacy dashboard edit cleanup',
    'email_template_seekmodo_ai_chatbot_reply.html' => 'chatbot legacy reply template cleanup',
    'seekmodo_ai_chatbot_inbox_api.php' => 'chatbot legacy inbox endpoint cleanup',
] as $needle => $label) {
    uninstall_check(strpos($chatbot, $needle) !== false, $label);
}

$tenantTools = (string) file_get_contents($chatbotTree . '/catalog/includes/library/SeekmodoAiChatbot/SeekmodoTenantChatTools.php');
uninstall_check(strpos($tenantTools, '/cache/seekmodo_ai_chatbot/mcp-tools.json') !== false, 'tenant-tool cache stays inside the cleaned chatbot cache tree');

$docs = (string) file_get_contents(__DIR__ . '/../connector-docs/zen-cart.yaml');
uninstall_check(strpos($docs, 'text: Uninstall') !== false, 'packaged readme has an uninstall section');
uninstall_check(strpos($docs, 'drops its transcript tables') !== false, 'packaged readme warns before transcript deletion');
uninstall_check(strpos($docs, 'zc_plugins/Seekmodo/') !== false, 'packaged readme explains package-tree removal');

echo "OK: uninstall cleanup contract\n";
