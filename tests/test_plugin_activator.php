<?php
declare(strict_types=1);

// After an in-admin update, the admin must activate the connector version
// named in .pending-upgrade and the newest bundled chatbot version through
// Plugin Manager, one plugin per request, chatbot first.

$trees = glob(__DIR__ . '/../zc_plugins/Seekmodo/v*', GLOB_ONLYDIR);
usort($trees, static fn (string $a, string $b): int => version_compare(basename($a), basename($b)));
$lib = end($trees) . '/catalog/includes/library/Numinix/Seekmodo/';
require_once $lib . 'UpdateClient.php';
require_once $lib . 'PluginActivator.php';
use Numinix\Seekmodo\PluginActivator;

function check(bool $ok, string $what): void
{
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $what);
    }
}

$tmp = sys_get_temp_dir() . '/seekmodo-activator-' . bin2hex(random_bytes(6));
$plugins = $tmp . '/zc_plugins';
foreach (['Seekmodo/v1.3.9', 'Seekmodo/v1.3.10', 'SeekmodoAiChatbot/v1.1.1', 'SeekmodoAiChatbot/v1.10.0', 'SeekmodoAiChatbot/v1.2.0'] as $dir) {
    @mkdir($plugins . '/' . $dir, 0775, true);
    file_put_contents($plugins . '/' . $dir . '/manifest.php', '<?php return [];');
}
@mkdir($plugins . '/SeekmodoAiChatbot/v9.9.9', 0775, true); // no manifest: not a version

try {
    $installed = ['Seekmodo' => ['version' => 'v1.3.9'], 'SeekmodoAiChatbot' => ['version' => 'v1.1.1']];

    // Numeric order: v1.10.0 beats v1.2.0, and the chatbot goes first.
    check(PluginActivator::next($installed, $plugins, 'v1.3.10') === ['SeekmodoAiChatbot', 'v1.10.0', 'v1.1.1'], 'chatbot upgrades first, to the numerically newest version');
    check(PluginActivator::next($installed, $plugins, 'v1.3.10', ['SeekmodoAiChatbot@v1.10.0']) === ['Seekmodo', 'v1.3.10', 'v1.3.9'], 'connector follows; a failed chatbot upgrade is skipped');

    $installed['SeekmodoAiChatbot']['version'] = 'v1.10.0';
    check(PluginActivator::next($installed, $plugins, 'v1.3.10') === ['Seekmodo', 'v1.3.10', 'v1.3.9'], 'active newest chatbot needs nothing');
    check(PluginActivator::next($installed, $plugins, null) === null, 'no sentinel, nothing to do');
    check(PluginActivator::next($installed, $plugins, 'v1.3.11') === null, 'sentinel for a version not on disk is ignored');
    check(PluginActivator::next(['Seekmodo' => ['version' => 'v1.3.10']] + $installed, $plugins, 'v1.3.10') === null, 'sentinel naming the active version is ignored');

    // Rollback to v1.3.9 removed the chatbot version the update added.
    $installed = ['Seekmodo' => ['version' => 'v1.3.10'], 'SeekmodoAiChatbot' => ['version' => 'v1.11.0']];
    check(PluginActivator::next($installed, $plugins, 'v1.3.9') === ['SeekmodoAiChatbot', 'v1.10.0', 'v1.11.0'], 'missing active chatbot folder moves back to the newest on disk');
    check(PluginActivator::next($installed, $plugins, 'v1.3.9', ['SeekmodoAiChatbot@v1.10.0']) === ['Seekmodo', 'v1.3.9', 'v1.3.10'], 'connector rollback is activated too');

    // Stores without the chatbot never get it.
    check(PluginActivator::next(['Seekmodo' => ['version' => 'v1.3.9']], $plugins, null) === null, 'chatbot not installed: left alone');

    echo "PASS: PluginActivator picks the plugin versions to activate\n";
} finally {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() ? rmdir((string) $f) : unlink((string) $f);
    }
    rmdir($tmp);
}
