<?php
declare(strict_types=1);

// Regression test: tenant snapshots must publish the encapsulated inbox
// route, never a direct zc_plugins implementation-file URL.

$root = __DIR__ . '/../.tmp/inboxprobe-fixture';
@mkdir($root . '/zc_plugins/SeekmodoAiChatbot/v1.1.1/catalog/includes/library/SeekmodoAiChatbot', 0775, true);
@mkdir($root . '/zc_plugins/SeekmodoAiChatbot/v1.1.2/catalog/includes/library/SeekmodoAiChatbot', 0775, true);
@mkdir($root . '/zc_plugins/SeekmodoAiChatbot/v1.1.2/catalog/includes/init_includes', 0775, true);
file_put_contents($root . '/index.php', "<?php\n");
file_put_contents($root . '/zc_plugins/SeekmodoAiChatbot/v1.1.1/catalog/includes/library/SeekmodoAiChatbot/TicketInboxService.php', "<?php\n");
file_put_contents($root . '/zc_plugins/SeekmodoAiChatbot/v1.1.2/catalog/includes/library/SeekmodoAiChatbot/TicketInboxService.php', "<?php\n");
file_put_contents($root . '/zc_plugins/SeekmodoAiChatbot/v1.1.2/catalog/includes/init_includes/init_seekmodo_ai_chatbot_endpoints.php', "<?php\n");

if (!defined('DIR_FS_CATALOG')) {
    define('DIR_FS_CATALOG', $root . '/');
}
if (!defined('HTTP_SERVER')) {
    define('HTTP_SERVER', 'https://store.example.com');
}
if (!defined('DIR_WS_CATALOG')) {
    define('DIR_WS_CATALOG', '/');
}

$trees = glob(__DIR__ . '/../zc_plugins/Seekmodo/v*', GLOB_ONLYDIR);
usort($trees, static function (string $a, string $b): int {
    return version_compare(basename($a), basename($b));
});
$tree = end($trees);
require_once $tree . '/catalog/includes/library/Numinix/Seekmodo/InboxProbe.php';

function inbox_probe_check(bool $ok, string $what): void
{
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $what);
    }
    echo "PASS {$what}\n";
}

$probe = \Numinix\Seekmodo\InboxProbe::current();
inbox_probe_check(is_array($probe), 'chatbot with encapsulated dispatcher is detected');
inbox_probe_check(is_array($probe) && ($probe['plugin_version'] ?? '') === 'v1.1.2', 'newest dispatcher-capable chatbot version is selected');
$apiUrl = is_array($probe) ? (string) ($probe['api_url'] ?? '') : '';
inbox_probe_check($apiUrl === 'https://store.example.com/index.php?seekmodo_ai_chatbot_endpoint=inbox-api', 'published inbox URL uses index.php endpoint route');
inbox_probe_check(strpos($apiUrl, 'zc_plugins/') === false, 'published inbox URL does not expose the plugin implementation path');

$src = file_get_contents($tree . '/catalog/includes/library/Numinix/Seekmodo/InboxProbe.php');
inbox_probe_check(is_string($src) && strpos($src, '/catalog/seekmodo_ai_chatbot_inbox_api.php') === false, 'direct implementation-file fallback is removed');

echo "OK: inbox probe publishes encapsulated endpoint URL\n";
