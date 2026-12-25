<?php
declare(strict_types=1);

namespace Numinix\Seekmodo;

require_once __DIR__ . '/InstallationScope.php';

/**
 * Opt-in activation for plugin versions already present on disk.
 *
 * Zen Cart intentionally leaves version activation to Plugin Manager. That
 * is the correct default for merchant-uploaded plugins, but managed
 * git-synced storefronts deploy a new zc_plugins tree without an admin
 * click. When NUMINIX_SEEKMODO_AUTO_ACTIVATE is true, activate the newest
 * bundled connector/chatbot tree through the same installer machinery the
 * Plugin Manager uses. The setting defaults off and must only be enabled
 * for managed deployments.
 */
final class PluginActivator
{
    public const CONNECTOR = 'Seekmodo';
    public const CHATBOT = 'SeekmodoAiChatbot';
    public const CONFIG_ENABLE = 'NUMINIX_SEEKMODO_AUTO_ACTIVATE';

    private const FAILURE_COOLDOWN_SECONDS = 900;

    public static function autoActivationEnabled(): bool
    {
        if (!defined(self::CONFIG_ENABLE)) {
            return false;
        }
        $value = strtolower(trim((string)constant(self::CONFIG_ENABLE)));
        return in_array($value, ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * @param array<string, array{version?: string}> $installedPlugins
     * @return array<int, array{plugin:string,version:string,ok:?bool,reason:string}>
     */
    public static function activateDuePlugins($db, array $installedPlugins, string $pluginsRoot, ?callable $runner = null): array
    {
        if (!self::autoActivationEnabled() || !is_object($db) || class_exists('ScriptedInstaller', false)) {
            return [];
        }

        $candidates = self::dueCandidates($installedPlugins, $pluginsRoot);
        $candidate = null;
        foreach ($candidates as $possible) {
            if (!self::failureCooldownActive($possible['plugin'], $possible['version'])) {
                $candidate = $possible;
                break;
            }
        }
        if ($candidate === null) {
            return [];
        }

        if (!self::acquireLock($db)) {
            return [[
                'plugin' => $candidate['plugin'],
                'version' => $candidate['version'],
                'ok' => null,
                'reason' => 'lock_busy',
            ]];
        }

        try {
            $pluginKey = $candidate['plugin'];
            $activeNow = self::currentPluginVersion($db, $pluginKey);
            if ($activeNow !== null && $activeNow !== $candidate['active_version']) {
                $fresh = self::dueCandidates([$pluginKey => ['version' => $activeNow]], $pluginsRoot);
                $stillDue = false;
                foreach ($fresh as $freshCandidate) {
                    if ($freshCandidate['plugin'] === $pluginKey && $freshCandidate['version'] === $candidate['version']) {
                        $stillDue = true;
                        break;
                    }
                }
                if (!$stillDue) {
                    return [[
                        'plugin' => $pluginKey,
                        'version' => $candidate['version'],
                        'ok' => null,
                        'reason' => 'already_changed',
                    ]];
                }
                $candidate['active_version'] = $activeNow;
            }

            self::upsertPluginVersion($db, $candidate);
            if ($runner === null) {
                $runner = static function ($dbConn, string $key, string $version, string $oldVersion): ?bool {
                    return self::upgrade($dbConn, $key, $version, $oldVersion);
                };
            }

            try {
                $runnerResult = $runner($db, $pluginKey, $candidate['version'], $candidate['active_version']);
                $ok = $runnerResult !== null && (bool)$runnerResult;
            } catch (\Throwable $e) {
                $runnerResult = false;
                $ok = false;
                self::logFailure($pluginKey, $candidate['version'], $e->getMessage());
            }

            if ($runnerResult === null) {
                self::logFailure($pluginKey, $candidate['version'], 'Zen Cart plugin installer classes unavailable');
                self::recordFailure($pluginKey, $candidate['version']);
                return [[
                    'plugin' => $pluginKey,
                    'version' => $candidate['version'],
                    'ok' => null,
                    'reason' => 'installer_unavailable',
                ]];
            }

            if ($ok) {
                self::markPluginActive($db, $pluginKey, $candidate['version']);
                self::clearFailure($pluginKey, $candidate['version']);
            } else {
                self::recordFailure($pluginKey, $candidate['version']);
            }

            return [[
                'plugin' => $pluginKey,
                'version' => $candidate['version'],
                'ok' => $ok,
                'reason' => $ok ? 'activated' : 'installer_failed',
            ]];
        } finally {
            self::releaseLock($db);
        }
    }

    /**
     * @param array<string, array{version?: string}> $installedPlugins
     * @return array<int, array{plugin:string,version:string,active_version:string,path:string,manifest:array<string,mixed>}>
     */
    public static function dueCandidates(array $installedPlugins, string $pluginsRoot): array
    {
        $pluginsRoot = rtrim($pluginsRoot, '/\\');
        $out = [];
        foreach ([self::CONNECTOR, self::CHATBOT] as $pluginKey) {
            $active = trim((string)($installedPlugins[$pluginKey]['version'] ?? ''));
            if ($active === '') {
                continue;
            }
            $versions = self::scanVersions($pluginsRoot . '/' . $pluginKey);
            if ($versions === []) {
                continue;
            }
            $newest = end($versions);
            if (!is_array($newest)) {
                continue;
            }
            $newestVersion = (string)$newest['version'];
            if ($newestVersion === $active) {
                continue;
            }
            $activeOnDisk = isset($versions[$active]);
            if (self::compareVersions($newestVersion, $active) > 0 || !$activeOnDisk) {
                $out[] = [
                    'plugin' => $pluginKey,
                    'version' => $newestVersion,
                    'active_version' => $active,
                    'path' => (string)$newest['path'],
                    'manifest' => $newest['manifest'],
                ];
            }
        }
        return $out;
    }

    /**
     * @return array<string, array{version:string,path:string,manifest:array<string,mixed>}>
     */
    public static function scanVersions(string $pluginDir): array
    {
        $pluginDir = rtrim($pluginDir, '/\\');
        if (!is_dir($pluginDir)) {
            return [];
        }
        $entries = scandir($pluginDir);
        if ($entries === false) {
            return [];
        }
        $names = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || self::versionParts($entry) === null) {
                continue;
            }
            if (is_dir($pluginDir . '/' . $entry)) {
                $names[] = $entry;
            }
        }
        usort($names, static function (string $a, string $b): int {
            return self::compareVersions($a, $b);
        });

        // The connector package carries its upgrade history (100+ version
        // directories). Storefront requests must not include every manifest
        // just to learn that the active version is current, so non-newest
        // entries keep an empty manifest and only candidate newest directories
        // are validated/loaded.
        $versions = [];
        foreach ($names as $name) {
            $versions[$name] = [
                'version' => $name,
                'path' => $pluginDir . '/' . $name,
                'manifest' => [],
            ];
        }
        for ($i = count($names) - 1; $i >= 0; $i--) {
            $name = $names[$i];
            $path = $pluginDir . '/' . $name;
            $manifestPath = $path . '/manifest.php';
            if (!is_file($manifestPath)) {
                unset($versions[$name]);
                continue;
            }
            $manifest = include $manifestPath;
            if (!is_array($manifest)) {
                unset($versions[$name]);
                continue;
            }
            $versions[$name]['manifest'] = $manifest;
            break;
        }
        return $versions;
    }

    public static function compareVersions(string $a, string $b): int
    {
        $partsA = self::versionParts($a);
        $partsB = self::versionParts($b);
        if ($partsA === null && $partsB === null) {
            return strcmp($a, $b);
        }
        if ($partsA === null) {
            return -1;
        }
        if ($partsB === null) {
            return 1;
        }
        for ($i = 0; $i < 3; $i++) {
            if ($partsA[$i] === $partsB[$i]) {
                continue;
            }
            return $partsA[$i] < $partsB[$i] ? -1 : 1;
        }
        return 0;
    }

    /**
     * Run the same upgrade path as Plugin Manager's Upgrade button.
     *
     * @return bool|null null when this request cannot run an installer
     */
    public static function upgrade($db, string $pluginKey, string $version, string $oldVersion): ?bool
    {
        if (class_exists('ScriptedInstaller', false)) {
            return null;
        }
        foreach ([
            'Zencart\\PluginSupport\\PluginErrorContainer',
            'Zencart\\PluginSupport\\SqlPatchInstaller',
            'Zencart\\PluginSupport\\ScriptedInstallerFactory',
            'Zencart\\PluginSupport\\Installer',
            'Zencart\\PluginSupport\\BasePluginInstaller',
        ] as $class) {
            if (!class_exists($class)) {
                return null;
            }
        }

        try {
            $errors = new \Zencart\PluginSupport\PluginErrorContainer();
            $patchInstaller = new \Zencart\PluginSupport\SqlPatchInstaller($db, $errors);
            $scriptedFactory = new \Zencart\PluginSupport\ScriptedInstallerFactory($db, $errors);
            $pluginInstaller = new \Zencart\PluginSupport\Installer($patchInstaller, $scriptedFactory, $errors);
            $installer = new \Zencart\PluginSupport\BasePluginInstaller($db, $pluginInstaller, $errors);

            $hadLanguage = isset($_SESSION['language']) && is_string($_SESSION['language']) && $_SESSION['language'] !== '';
            $previousLanguage = $hadLanguage ? (string)$_SESSION['language'] : '';
            if (!$hadLanguage) {
                $_SESSION['language'] = defined('DEFAULT_LANGUAGE') ? (string)constant('DEFAULT_LANGUAGE') : 'english';
            }
            try {
                $upgraded = $installer->processUpgrade($pluginKey, $version, $oldVersion);
            } finally {
                if ($hadLanguage) {
                    $_SESSION['language'] = $previousLanguage;
                } else {
                    unset($_SESSION['language']);
                }
            }

            if ($upgraded) {
                return true;
            }
            $details = array_merge(
                array_map('strval', (array)$errors->getFriendlyErrors()),
                array_map('strval', (array)$errors->getLogErrors())
            );
            self::logFailure($pluginKey, $version, implode('; ', $details));
        } catch (\Throwable $e) {
            self::logFailure($pluginKey, $version, $e->getMessage());
        }
        return false;
    }

    /** @return array{0:int,1:int,2:int}|null */
    private static function versionParts(string $version): ?array
    {
        if (preg_match('/^v?(\d+)\.(\d+)\.(\d+)$/', trim($version), $m) !== 1) {
            return null;
        }
        return [(int)$m[1], (int)$m[2], (int)$m[3]];
    }

    private static function acquireLock($db): bool
    {
        try {
            $result = $db->Execute(
                "SELECT GET_LOCK('" . self::sqlString($db, self::lockName()) . "', 0) AS activation_lock"
            );
            return is_object($result)
                && empty($result->EOF)
                && (int)($result->fields['activation_lock'] ?? 0) === 1;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private static function releaseLock($db): void
    {
        try {
            $db->Execute("SELECT RELEASE_LOCK('" . self::sqlString($db, self::lockName()) . "')");
        } catch (\Throwable $e) {
            // MySQL releases the lock when the connection closes.
        }
    }

    private static function lockName(): string
    {
        return substr('sm_act_' . InstallationScope::scopeHash(), 0, 64);
    }

    private static function currentPluginVersion($db, string $pluginKey): ?string
    {
        if (!defined('TABLE_PLUGIN_CONTROL')) {
            return null;
        }
        try {
            $result = $db->Execute(
                'SELECT version FROM ' . TABLE_PLUGIN_CONTROL
                . " WHERE unique_key = '" . self::sqlString($db, $pluginKey) . "' AND status = 1 LIMIT 1"
            );
            if (!is_object($result) || !empty($result->EOF)) {
                return null;
            }
            $version = trim((string)($result->fields['version'] ?? ''));
            return $version === '' ? null : $version;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** @param array{plugin:string,version:string,manifest:array<string,mixed>} $candidate */
    private static function upsertPluginVersion($db, array $candidate): void
    {
        if (!defined('TABLE_PLUGIN_CONTROL_VERSIONS')) {
            return;
        }
        $manifest = $candidate['manifest'];
        $author = (string)($manifest['pluginAuthor'] ?? '');
        $zcVersions = json_encode(is_array($manifest['zcVersions'] ?? null) ? $manifest['zcVersions'] : []);
        try {
            $db->Execute(
                'INSERT INTO ' . TABLE_PLUGIN_CONTROL_VERSIONS
                . ' (unique_key, author, version, zc_versions, infs) VALUES ('
                . "'" . self::sqlString($db, $candidate['plugin']) . "', "
                . "'" . self::sqlString($db, $author) . "', "
                . "'" . self::sqlString($db, $candidate['version']) . "', "
                . "'" . self::sqlString($db, is_string($zcVersions) ? $zcVersions : '[]') . "', 1)"
                . ' ON DUPLICATE KEY UPDATE author = VALUES(author), zc_versions = VALUES(zc_versions), infs = 1'
            );
        } catch (\Throwable $e) {
            // The installer machinery does not require the scan metadata row.
        }
    }

    private static function markPluginActive($db, string $pluginKey, string $version): void
    {
        if (!defined('TABLE_PLUGIN_CONTROL')) {
            return;
        }
        try {
            $db->Execute(
                'UPDATE ' . TABLE_PLUGIN_CONTROL
                . " SET version = '" . self::sqlString($db, $version) . "', status = 1"
                . " WHERE unique_key = '" . self::sqlString($db, $pluginKey) . "'"
            );
        } catch (\Throwable $e) {
            // Plugin Manager's own processUpgrade already performed this write.
        }
    }

    private static function sqlString($db, string $value): string
    {
        if (is_object($db) && method_exists($db, 'prepare_input')) {
            return (string)$db->prepare_input($value);
        }
        if (is_object($db) && method_exists($db, 'prepareInput')) {
            return (string)$db->prepareInput($value);
        }
        return addslashes($value);
    }

    private static function failureCooldownActive(string $pluginKey, string $version): bool
    {
        $failures = self::readFailures();
        $key = self::failureKey($pluginKey, $version);
        $at = (int)($failures[$key] ?? 0);
        return $at > 0 && (time() - $at) < self::FAILURE_COOLDOWN_SECONDS;
    }

    private static function recordFailure(string $pluginKey, string $version): void
    {
        $failures = self::readFailures();
        $failures[self::failureKey($pluginKey, $version)] = time();
        self::writeFailures($failures);
    }

    private static function clearFailure(string $pluginKey, string $version): void
    {
        $failures = self::readFailures();
        unset($failures[self::failureKey($pluginKey, $version)]);
        self::writeFailures($failures);
    }

    private static function failureKey(string $pluginKey, string $version): string
    {
        return $pluginKey . '@' . $version;
    }

    /** @return array<string, int> */
    private static function readFailures(): array
    {
        $path = self::failureStatePath();
        if ($path === null || !is_file($path)) {
            return [];
        }
        $decoded = json_decode((string)file_get_contents($path), true);
        return is_array($decoded) ? $decoded : [];
    }

    /** @param array<string, int> $failures */
    private static function writeFailures(array $failures): void
    {
        $path = self::failureStatePath();
        if ($path === null) {
            return;
        }
        file_put_contents($path, json_encode($failures), LOCK_EX);
    }

    private static function failureStatePath(): ?string
    {
        if (!defined('DIR_FS_CATALOG')) {
            return null;
        }
        $base = rtrim((string)constant('DIR_FS_CATALOG'), '/\\') . '/cache/numinix_seekmodo';
        if (!is_dir($base) && !@mkdir($base, 0775, true)) {
            return null;
        }
        if (!is_writable($base)) {
            return null;
        }
        return $base . '/.plugin_activation_failures_' . InstallationScope::scopeHash() . '.json';
    }

    private static function logFailure(string $pluginKey, string $version, string $detail): void
    {
        $detail = trim(preg_replace('/\s+/', ' ', $detail) ?: '');
        if (strlen($detail) > 300) {
            $detail = substr($detail, 0, 300);
        }
        error_log('numinix-seekmodo: automatic activation of ' . $pluginKey . ' ' . $version . ' failed' . ($detail !== '' ? ': ' . $detail : ''));
    }
}
