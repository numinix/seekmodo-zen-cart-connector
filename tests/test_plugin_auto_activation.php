<?php
declare(strict_types=1);

/**
 * Managed git-sync activation regressions.
 *
 * Git-synced storefronts receive a new zc_plugins tree without a Plugin
 * Manager click. The opt-in activator must choose the newest already-local
 * version, activate one plugin per request through the core upgrade shape,
 * serialize concurrent requests, and throttle failures instead of looping.
 */

$errors = 0;
$passed = 0;
function activationCheck(bool $ok, string $label): void
{
    global $errors, $passed;
    if ($ok) {
        $passed++;
        echo "PASS: {$label}\n";
        return;
    }
    $errors++;
    echo "FAIL: {$label}\n";
}

final class ActivationFakeResult
{
    /** @var bool */
    public $EOF = false;

    /** @var array<string,mixed> */
    public $fields = [];
}

final class ActivationFakeDb
{
    /** @var array<int,string> */
    public array $sql = [];

    /** @var array<string,string> */
    public array $activeVersions;

    public int $lockValue = 1;

    /** @param array<string,string> $activeVersions */
    public function __construct(array $activeVersions)
    {
        $this->activeVersions = $activeVersions;
    }

    public function Execute(string $sql): ActivationFakeResult
    {
        $this->sql[] = $sql;
        $result = new ActivationFakeResult();

        if (strpos($sql, 'GET_LOCK(') !== false) {
            $result->fields['activation_lock'] = $this->lockValue;
            return $result;
        }
        if (strpos($sql, 'RELEASE_LOCK(') !== false) {
            return $result;
        }
        if (strpos($sql, 'SELECT page_key FROM admin_pages') !== false) {
            $result->EOF = true;
            return $result;
        }
        if (strpos($sql, 'SELECT version FROM plugin_control') !== false) {
            $key = $this->keyFromSql($sql);
            $version = $key !== null ? ($this->activeVersions[$key] ?? null) : null;
            if ($version === null) {
                $result->EOF = true;
                return $result;
            }
            $result->fields['version'] = $version;
            return $result;
        }
        if (strpos($sql, 'UPDATE plugin_control') !== false) {
            $key = $this->keyFromSql($sql);
            if ($key !== null && preg_match("/SET version = '([^']+)'/", $sql, $m) === 1) {
                $this->activeVersions[$key] = stripslashes($m[1]);
            }
        }
        return $result;
    }

    public function prepare_input(string $value): string
    {
        return addslashes($value);
    }

    private function keyFromSql(string $sql): ?string
    {
        if (preg_match("/unique_key = '([^']+)'/", $sql, $m) !== 1) {
            return null;
        }
        return stripslashes($m[1]);
    }
}

$root = dirname(__DIR__);
$pluginsRoot = $root . '/zc_plugins';
$activatorPath = $pluginsRoot . '/Seekmodo/v1.5.7/catalog/includes/library/Numinix/Seekmodo/PluginActivator.php';
activationCheck(is_file($activatorPath), 'PluginActivator exists in the v1.5.7 connector tree');
require_once $activatorPath;

activationCheck(!\Numinix\Seekmodo\PluginActivator::autoActivationEnabled(), 'auto activation defaults off when the configuration constant is absent');
activationCheck(
    \Numinix\Seekmodo\PluginActivator::activateDuePlugins(new stdClass(), ['Seekmodo' => ['version' => 'v1.3.117']], $pluginsRoot) === [],
    'no activation work runs while the opt-in constant is absent'
);

$runtimeRoot = sys_get_temp_dir() . '/sm-activation-' . bin2hex(random_bytes(5));
if (!mkdir($runtimeRoot, 0775, true) && !is_dir($runtimeRoot)) {
    activationCheck(false, 'runtime fixture root can be created');
    echo "\nPassed {$passed}; failed {$errors}\n";
    exit(1);
}
define('DIR_FS_CATALOG', $runtimeRoot . '/');
define('TABLE_PLUGIN_CONTROL', 'plugin_control');
define('TABLE_PLUGIN_CONTROL_VERSIONS', 'plugin_control_versions');
define('TABLE_ADMIN_PAGES', 'admin_pages');
if (!defined('IS_ADMIN_FLAG')) {
    define('IS_ADMIN_FLAG', false);
}
define('NUMINIX_SEEKMODO_AUTO_ACTIVATE', 'true');

activationCheck(\Numinix\Seekmodo\PluginActivator::autoActivationEnabled(), 'truthy configuration enables auto activation');

$adminPageHelper = $pluginsRoot . '/Seekmodo/v1.5.7/admin/includes/functions/extra_functions/numinix_seekmodo_admin_pages.php';
require_once $adminPageHelper;
$adminPageDb = new ActivationFakeDb([]);
$GLOBALS['db'] = $adminPageDb;
numinix_seekmodo_ensure_admin_pages();
$adminPageSql = implode("\n", $adminPageDb->sql);
activationCheck(strpos($adminPageSql, 'SELECT page_key FROM admin_pages') !== false, 'catalog-context admin-page backfill checks for an existing row');
activationCheck(strpos($adminPageSql, 'INSERT INTO admin_pages') !== false, 'catalog-context admin-page backfill works without admin-only registration functions');
unset($GLOBALS['db']);
activationCheck(\Numinix\Seekmodo\PluginActivator::compareVersions('v1.3.9', 'v1.3.10') < 0, 'version ordering compares patch numbers numerically');
activationCheck(\Numinix\Seekmodo\PluginActivator::compareVersions('v1.5.7', 'v1.3.118') > 0, 'version ordering compares minor numbers numerically');
activationCheck(\Numinix\Seekmodo\PluginActivator::upgrade(new stdClass(), 'Seekmodo', 'v1.5.7', 'v1.3.117') === null, 'direct upgrade is inert when Zen Cart installer classes are unavailable');

$versions = \Numinix\Seekmodo\PluginActivator::scanVersions($pluginsRoot . '/Seekmodo');
$versionNames = array_keys($versions);
activationCheck(in_array('v1.5.7', $versionNames, true), 'scanner sees the v1.5.7 connector tree');
activationCheck(end($versionNames) === 'v1.5.7', 'scanner sorts v1.5.7 as the newest connector tree');
activationCheck(isset($versions['v1.5.7']['manifest']['pluginAuthor']), 'scanner loads the newest candidate manifest');

$fixturePlugin = $runtimeRoot . '/fixture/Seekmodo';
mkdir($fixturePlugin . '/v1.0.0', 0775, true);
mkdir($fixturePlugin . '/v1.5.7', 0775, true);
mkdir($fixturePlugin . '/v1.5.8', 0775, true);
$sideEffectMarker = $runtimeRoot . '/old-manifest-included';
file_put_contents(
    $fixturePlugin . '/v1.0.0/manifest.php',
    '<?php file_put_contents(' . var_export($sideEffectMarker, true) . ', \'loaded\'); return [];'
);
file_put_contents($fixturePlugin . '/v1.5.7/manifest.php', '<?php return [\'pluginAuthor\' => \'Fixture\'];');
$fixtureVersions = \Numinix\Seekmodo\PluginActivator::scanVersions($fixturePlugin);
activationCheck(!file_exists($sideEffectMarker), 'scanner does not include every historical manifest on a storefront request');
activationCheck(isset($fixtureVersions['v1.5.7']['manifest']['pluginAuthor']), 'scanner falls back to the newest valid manifest');
activationCheck(!isset($fixtureVersions['v1.5.8']), 'scanner ignores a newest directory with no usable manifest');

$initialInstalled = [
    'Seekmodo' => ['version' => 'v1.3.117'],
    'SeekmodoAiChatbot' => ['version' => 'v1.1.3'],
];
$candidates = \Numinix\Seekmodo\PluginActivator::dueCandidates($initialInstalled, $pluginsRoot);
activationCheck(count($candidates) === 2, 'stale connector and chatbot are both detected as activation candidates');
activationCheck(($candidates[0]['plugin'] ?? '') === 'Seekmodo' && ($candidates[0]['version'] ?? '') === 'v1.5.7', 'connector activation is first and targets v1.5.7');
activationCheck(($candidates[1]['plugin'] ?? '') === 'SeekmodoAiChatbot' && ($candidates[1]['version'] ?? '') === 'v1.1.14', 'bundled chatbot activation targets v1.1.14');
activationCheck(
    \Numinix\Seekmodo\PluginActivator::dueCandidates(['Seekmodo' => ['version' => 'v1.5.7']], $pluginsRoot) === [],
    'an already-current connector is not reactivated'
);

$db = new ActivationFakeDb([
    'Seekmodo' => 'v1.3.117',
    'SeekmodoAiChatbot' => 'v1.1.3',
]);
$calls = [];
$runner = static function ($dbConn, string $plugin, string $version, string $oldVersion) use (&$calls): bool {
    $calls[] = [$plugin, $version, $oldVersion];
    return true;
};
$first = \Numinix\Seekmodo\PluginActivator::activateDuePlugins($db, $initialInstalled, $pluginsRoot, $runner);
activationCheck(count($first) === 1 && ($first[0]['ok'] ?? null) === true, 'first activation succeeds through the injected core-upgrade runner');
activationCheck($calls === [['Seekmodo', 'v1.5.7', 'v1.3.117']], 'first activation passes the target and previous connector versions');
activationCheck($db->activeVersions['Seekmodo'] === 'v1.5.7', 'successful activation moves plugin_control to the target connector version');
$sqlText = implode("\n", $db->sql);
activationCheck(strpos($sqlText, 'GET_LOCK(') !== false && strpos($sqlText, 'RELEASE_LOCK(') !== false, 'activation acquires and releases the database lock');
activationCheck(strpos($sqlText, 'INSERT INTO plugin_control_versions') !== false, 'activation seeds the zc2.2 version-scan metadata row');
activationCheck(strpos($sqlText, 'UPDATE plugin_control') !== false, 'successful activation performs the core plugin_control update');

$afterConnector = [
    'Seekmodo' => ['version' => 'v1.5.7'],
    'SeekmodoAiChatbot' => ['version' => 'v1.1.3'],
];
$calls = [];
$second = \Numinix\Seekmodo\PluginActivator::activateDuePlugins($db, $afterConnector, $pluginsRoot, $runner);
activationCheck(count($second) === 1 && ($second[0]['ok'] ?? null) === true, 'next request activates the bundled chatbot');
activationCheck($calls === [['SeekmodoAiChatbot', 'v1.1.14', 'v1.1.3']], 'chatbot activation receives its own version pair');
activationCheck($db->activeVersions['SeekmodoAiChatbot'] === 'v1.1.14', 'successful activation moves chatbot plugin_control');

$lockyDb = new ActivationFakeDb(['Seekmodo' => 'v1.3.117']);
$lockyDb->lockValue = 0;
$calls = [];
$locked = \Numinix\Seekmodo\PluginActivator::activateDuePlugins($lockyDb, ['Seekmodo' => ['version' => 'v1.3.117']], $pluginsRoot, $runner);
activationCheck(($locked[0]['reason'] ?? '') === 'lock_busy' && $calls === [], 'a busy database lock skips activation without running the installer');

$failureDb = new ActivationFakeDb(['Seekmodo' => 'v1.3.117']);
$failureRunner = static function (): bool {
    return false;
};
$failed = \Numinix\Seekmodo\PluginActivator::activateDuePlugins($failureDb, ['Seekmodo' => ['version' => 'v1.3.117']], $pluginsRoot, $failureRunner);
activationCheck(count($failed) === 1 && ($failed[0]['ok'] ?? null) === false, 'installer failure is reported as a failed activation');
$failureFiles = glob($runtimeRoot . '/cache/numinix_seekmodo/.plugin_activation_failures_*.json') ?: [];
activationCheck(count($failureFiles) === 1, 'installer failure writes installation-scoped cooldown state');
$retry = \Numinix\Seekmodo\PluginActivator::activateDuePlugins($failureDb, ['Seekmodo' => ['version' => 'v1.3.117']], $pluginsRoot, $failureRunner);
activationCheck($retry === [], 'a failed target is throttled instead of retried on the very next request');

foreach ($failureFiles as $file) {
    if (is_file($file)) {
        unlink($file);
    }
}
$unavailableDb = new ActivationFakeDb(['Seekmodo' => 'v1.3.117']);
$nullRunner = static function () {
    return null;
};
$unavailable = \Numinix\Seekmodo\PluginActivator::activateDuePlugins($unavailableDb, ['Seekmodo' => ['version' => 'v1.3.117']], $pluginsRoot, $nullRunner);
activationCheck(($unavailable[0]['reason'] ?? '') === 'installer_unavailable' && array_key_exists('ok', $unavailable[0]) && $unavailable[0]['ok'] === null, 'missing core installer support is reported without being treated as a successful activation');
$unavailableRetry = \Numinix\Seekmodo\PluginActivator::activateDuePlugins($unavailableDb, ['Seekmodo' => ['version' => 'v1.3.117']], $pluginsRoot, $nullRunner);
activationCheck($unavailableRetry === [], 'missing core installer support is throttled like other installer failures');
$failureFiles = glob($runtimeRoot . '/cache/numinix_seekmodo/.plugin_activation_failures_*.json') ?: [];

foreach ($failureFiles as $file) {
    if (is_file($file)) {
        unlink($file);
    }
}
@unlink($fixturePlugin . '/v1.0.0/manifest.php');
@unlink($fixturePlugin . '/v1.5.7/manifest.php');
@rmdir($fixturePlugin . '/v1.0.0');
@rmdir($fixturePlugin . '/v1.5.7');
@rmdir($fixturePlugin . '/v1.5.8');
@rmdir($fixturePlugin);
@rmdir($runtimeRoot . '/fixture');
@rmdir($runtimeRoot . '/cache/numinix_seekmodo');
@rmdir($runtimeRoot . '/cache');
@rmdir($runtimeRoot);

echo "\nPassed {$passed}; failed {$errors}\n";
exit($errors === 0 ? 0 : 1);
