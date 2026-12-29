<?php
declare(strict_types=1);

/**
 * The chatbot's ticket tools must not stop the store when the Numinix MCP
 * plugin's files are on disk but the plugin is not active. Each case loads the
 * observer in its own PHP process, because the failure is a fatal error. Run:
 *
 *     php tests/test_chatbot_mcp_inactive.php
 */

$observer = dirname(__DIR__)
    . '/zc_plugins/SeekmodoAiChatbot/v1.1.14/catalog/includes/classes/observers/SeekmodoTicketMcpObserver.php';

$store = sys_get_temp_dir() . '/seekmodo-mcp-inactive-' . bin2hex(random_bytes(6));
$mcp = $store . '/zc_plugins/NuminixMcp/v1.0.16/catalog/includes/library/Numinix/Mcp';
mkdir($mcp, 0777, true);

$files = [
    $mcp . '/Tool.php' => '<?php namespace Numinix\Mcp; interface Tool {}',
    $mcp . '/AbstractExtensionObserver.php' => '<?php namespace Numinix\Mcp;'
        . ' abstract class AbstractExtensionObserver extends \base { abstract protected function tools(): array; }',
    $store . '/run.php' => <<<'PHP'
<?php
[, $observer, $store, $active] = $argv;
define('DIR_FS_CATALOG', $store . '/');
class base {}
if ($active === '1') {
    // What the MCP plugin's own init script does when the plugin is active.
    spl_autoload_register(static function ($class) use ($store) {
        $file = $store . '/zc_plugins/NuminixMcp/v1.0.16/catalog/includes/library/'
            . str_replace('\\', '/', $class) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    });
}
require $observer;
if (!class_exists('SeekmodoTicketMcpObserver', false)) {
    echo 'not registered';
    return;
}
$tools = (new ReflectionMethod('SeekmodoTicketMcpObserver', 'tools'))->invoke(new SeekmodoTicketMcpObserver());
echo count($tools) . ' tools, first ' . $tools[0]->name();
PHP,
];
foreach ($files as $path => $contents) {
    file_put_contents($path, $contents);
}

$cases = [
    'MCP on disk but inactive: the store keeps running without ticket tools' => ['0', 'not registered'],
    'MCP active: the ticket tools are registered' => ['1', '12 tools, first seekmodo.ticket.list'],
];

$errors = 0;
foreach ($cases as $label => [$active, $expected]) {
    $output = [];
    $exit = 0;
    exec(implode(' ', array_map('escapeshellarg', [
        PHP_BINARY,
        '-d',
        'display_errors=1',
        $store . '/run.php',
        $observer,
        $store,
        $active,
    ])) . ' 2>&1', $output, $exit);
    $actual = trim(implode("\n", $output));
    $ok = $exit === 0 && $actual === $expected;
    echo ($ok ? 'PASS: ' : 'FAIL: ') . $label . "\n";
    if (!$ok) {
        $errors++;
        echo "  exit {$exit}: {$actual}\n";
    }
}

foreach (array_keys($files) as $path) {
    unlink($path);
}
for ($dir = $mcp; strlen($dir) >= strlen($store); $dir = dirname($dir)) {
    rmdir($dir);
}

exit($errors === 0 ? 0 : 1);
