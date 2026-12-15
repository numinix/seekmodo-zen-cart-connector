<?php
declare(strict_types=1);

namespace Numinix\Seekmodo;

/**
 * Activates plugin versions that UpdateApplier put on disk, through Zen
 * Cart's own Plugin Manager upgrade, so plugin_control names the new
 * version and its installer runs.
 *
 * - The connector: the `.pending-upgrade` sentinel names the version an
 *   update or rollback installed.
 * - The bundled Seekmodo AI Chatbot: the newest version folder on disk,
 *   when it is newer than the active one, or when the active folder is
 *   gone because a rollback removed it.
 *
 * Every Zen Cart plugin installer is the global class \ScriptedInstaller,
 * so one request can run one installer. The admin init runs next() once
 * per page load; the chatbot goes first and the connector follows on the
 * next page.
 */
final class PluginActivator
{
    public const CONNECTOR = 'Seekmodo';
    public const CHATBOT = 'SeekmodoAiChatbot';

    /**
     * @param array<string, array{version?: string}> $installedPlugins Zen Cart's enabled plugins
     * @param string $pluginsDir DIR_FS_CATALOG . 'zc_plugins'
     * @param string|null $pendingConnector version in the `.pending-upgrade` sentinel
     * @param list<string> $skip "key@version" pairs that already failed this session
     * @return array{0: string, 1: string, 2: string}|null [plugin key, version, active version]
     */
    public static function next(array $installedPlugins, string $pluginsDir, ?string $pendingConnector, array $skip = []): ?array
    {
        $pluginsDir = rtrim($pluginsDir, '/\\');
        $candidates = [];

        $chatbotActive = (string)($installedPlugins[self::CHATBOT]['version'] ?? '');
        if ($chatbotActive !== '') {
            $versions = [];
            foreach (glob($pluginsDir . '/' . self::CHATBOT . '/v*', GLOB_ONLYDIR) ?: [] as $dir) {
                $name = basename($dir);
                if (UpdateClient::parseVersion($name) !== null && is_file($dir . '/manifest.php')) {
                    $versions[] = $name;
                }
            }
            usort($versions, static fn(string $a, string $b): int => UpdateClient::parseVersion($a) <=> UpdateClient::parseVersion($b));
            $newest = end($versions);
            if ($newest !== false && $newest !== $chatbotActive
                && (UpdateClient::parseVersion($newest) > UpdateClient::parseVersion($chatbotActive)
                    || !is_dir($pluginsDir . '/' . self::CHATBOT . '/' . $chatbotActive))
            ) {
                $candidates[] = [self::CHATBOT, $newest, $chatbotActive];
            }
        }

        $connectorActive = (string)($installedPlugins[self::CONNECTOR]['version'] ?? '');
        if ($pendingConnector !== null && $connectorActive !== '' && $pendingConnector !== $connectorActive
            && UpdateClient::parseVersion($pendingConnector) !== null
            && is_file($pluginsDir . '/' . self::CONNECTOR . '/' . $pendingConnector . '/manifest.php')
        ) {
            $candidates[] = [self::CONNECTOR, $pendingConnector, $connectorActive];
        }

        foreach ($candidates as $candidate) {
            if (!in_array($candidate[0] . '@' . $candidate[1], $skip, true)) {
                return $candidate;
            }
        }
        return null;
    }

    /**
     * Run Plugin Manager's upgrade, as its Upgrade button does.
     *
     * @return bool|null null when this request cannot run an installer
     */
    public static function upgrade($db, string $pluginKey, string $version, string $oldVersion): ?bool
    {
        if (class_exists('ScriptedInstaller', false) || !class_exists('\\Zencart\\PluginSupport\\InstallerFactory')) {
            return null;
        }
        try {
            $errors = new \Zencart\PluginSupport\PluginErrorContainer();
            $installer = new \Zencart\PluginSupport\Installer(
                new \Zencart\PluginSupport\SqlPatchInstaller($db, $errors),
                new \Zencart\PluginSupport\ScriptedInstallerFactory($db, $errors),
                $errors
            );
            $factory = new \Zencart\PluginSupport\InstallerFactory($db, $installer, $errors);
            if ($factory->make($pluginKey, $version)->processUpgrade($pluginKey, $version, $oldVersion)) {
                return true;
            }
            error_log('numinix-seekmodo: upgrading ' . $pluginKey . ' to ' . $version . ' failed: '
                . implode('; ', array_map('strval', (array)$errors->getFriendlyErrors())));
        } catch (\Throwable $e) {
            error_log('numinix-seekmodo: upgrading ' . $pluginKey . ' to ' . $version . ' failed: ' . $e->getMessage());
        }
        return false;
    }
}
