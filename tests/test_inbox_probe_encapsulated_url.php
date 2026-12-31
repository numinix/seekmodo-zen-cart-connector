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

// In a real Zen Cart boot the enabled-plugin list is authoritative. Files
// can exist immediately after upload before the merchant clicks install;
// they must not make the endpoint appear live.
$installedPlugins = ['SeekmodoAiChatbot' => ['version' => 'v1.1.1']];
inbox_probe_check(\Numinix\Seekmodo\InboxProbe::current() === null, 'enabled older chatbot without the encapsulated dispatcher is not published');
$installedPlugins = ['SeekmodoAiChatbot' => ['version' => 'v1.1.2']];
$enabledProbe = \Numinix\Seekmodo\InboxProbe::current();
inbox_probe_check(is_array($enabledProbe) && ($enabledProbe['plugin_version'] ?? '') === 'v1.1.2', 'enabled dispatcher-capable chatbot version is published');
// Zen Cart's real boot stores PluginControl model objects, not plain arrays;
// they expose array-style access through ArrayAccess.
$installedPlugins = ['SeekmodoAiChatbot' => new ArrayObject(['version' => 'v1.1.2'])];
$modelProbe = \Numinix\Seekmodo\InboxProbe::current();
inbox_probe_check(is_array($modelProbe) && ($modelProbe['plugin_version'] ?? '') === 'v1.1.2', 'Zen Cart PluginControl model-shaped enabled row is published');
$installedPlugins = [];
inbox_probe_check(\Numinix\Seekmodo\InboxProbe::current() === null, 'uploaded but not installed chatbot is not published');
unset($installedPlugins);

// Keep the connector's advertised capability contract in lockstep with the
// chatbot service it describes; the central ChatTool uses open_from_session
// when a hosted chat failure becomes a store ticket.
$probeReflection = new ReflectionClass(\Numinix\Seekmodo\InboxProbe::class);
$probeCaps = $probeReflection->getConstant('CAPABILITIES');
$serviceFile = $tree . '/../..' . '/SeekmodoAiChatbot/v1.1.15/catalog/includes/library/SeekmodoAiChatbot/TicketInboxService.php';
if (!is_file($serviceFile)) {
    $serviceFile = dirname(__DIR__) . '/zc_plugins/SeekmodoAiChatbot/v1.1.15/catalog/includes/library/SeekmodoAiChatbot/TicketInboxService.php';
}
require_once $serviceFile;
$serviceCaps = \SeekmodoAiChatbot\TicketInboxService::CAPABILITIES;
inbox_probe_check(is_array($probeCaps) && array_values($probeCaps) === array_values($serviceCaps), 'advertised inbox capabilities match TicketInboxService exactly');

$src = file_get_contents($tree . '/catalog/includes/library/Numinix/Seekmodo/InboxProbe.php');
inbox_probe_check(is_string($src) && strpos($src, '/catalog/seekmodo_ai_chatbot_inbox_api.php') === false, 'direct implementation-file fallback is removed');

echo "OK: inbox probe publishes encapsulated endpoint URL\n";
