<?php

declare(strict_types=1);

namespace Numinix\Seekmodo;

require_once dirname(__DIR__, 3) . '/functions/numinix_seekmodo_php74_polyfills.php';

/**
 * Detects Seekmodo AI Chatbot on the storefront and builds a local
 * description of the encapsulated inbox endpoint. The probe performs no
 * network I/O. The Plugins Library build does not publish broad tenant
 * snapshots or accept remote settings; this metadata is only the narrow
 * endpoint/capability block used for explicit service registration.
 */
final class InboxProbe
{
    private const CAPABILITIES = [
        'list', 'get', 'poll', 'reply', 'claim', 'note',
        'resume_ai', 'resolve', 'reopen', 'archive', 'unarchive', 'presence',
        'assign', 'assignees', 'list_assignees',
        'create', 'open_from_session', 'mail_status', 'inbound_email',
        'shopper_list', 'shopper_get', 'shopper_reply',
    ];

    /**
     * @return array<string, mixed>|null Inbox payload, or null when
     *   the chatbot plugin is not installed / endpoint not found.
     */
    public static function current(): ?array
    {
        $plugin = self::detectChatbotPlugin();
        if ($plugin === null) {
            return null;
        }
        $apiUrl = self::absoluteCatalogUrl('index.php?seekmodo_ai_chatbot_endpoint=inbox-api');
        if ($apiUrl === '') {
            return null;
        }
        $mcpUrl = self::detectNuminixMcpUrl();
        return [
            'api_url' => $apiUrl,
            'mcp_url' => $mcpUrl !== '' ? $mcpUrl : null,
            'plugin_version' => $plugin['version'],
            'capabilities' => self::CAPABILITIES,
        ];
    }

    /**
     * @return array{version: string, path: string}|null
     */
    private static function detectChatbotPlugin(): ?array
    {
        $bases = [];
        if (defined('DIR_FS_CATALOG') && is_string(DIR_FS_CATALOG) && DIR_FS_CATALOG !== '') {
            $bases[] = rtrim(str_replace('\\', '/', DIR_FS_CATALOG), '/');
        }
        // Fall back relative to this library file:
        // …/zc_plugins/Seekmodo/vX/catalog/includes/library/Numinix/Seekmodo
        $here = str_replace('\\', '/', __DIR__);
        $guess = dirname($here, 8); // catalog root
        if ($guess !== '' && is_dir($guess)) {
            $bases[] = $guess;
        }
        $bases = array_values(array_unique($bases));
        $enabledVersion = self::enabledChatbotVersion();
        if ($enabledVersion === '') {
            return null;
        }
        foreach ($bases as $base) {
            $glob = glob($base . '/zc_plugins/SeekmodoAiChatbot/v*/catalog/includes/library/SeekmodoAiChatbot/TicketInboxService.php') ?: [];
            rsort($glob, SORT_NATURAL);
            foreach ($glob as $svc) {
                if (!is_file($svc)) {
                    continue;
                }
                if (preg_match('#/zc_plugins/SeekmodoAiChatbot/(v[^/]+)/#', $svc, $m) !== 1) {
                    continue;
                }
                // In a real Zen Cart boot the enabled-plugin list is
                // authoritative: files for an uploaded-but-not-installed
                // chatbot do not make its encapsulated endpoint live. Unit
                // fixtures do not boot Zen Cart, so absence of the list keeps
                // the file-system probe for isolated contract tests.
                if ($enabledVersion !== null && $m[1] !== $enabledVersion) {
                    continue;
                }
                $dispatcher = $base . '/zc_plugins/SeekmodoAiChatbot/' . $m[1]
                    . '/catalog/includes/init_includes/init_seekmodo_ai_chatbot_endpoints.php';
                if (!is_file($dispatcher)) {
                    continue;
                }
                return [
                    'version' => $m[1],
                    'path' => $svc,
                ];
            }
        }
        return null;
    }

    /**
     * Enabled chatbot version from Zen Cart's plugin-control boot state.
     * Returns null when this class is exercised outside a Zen Cart boot
     * (unit/static tests), and an empty string when Zen Cart booted and
     * the chatbot is not enabled.
     */
    private static function enabledChatbotVersion(): ?string
    {
        global $installedPlugins;
        if (!is_array($installedPlugins)) {
            return null;
        }
        $plugin = $installedPlugins['SeekmodoAiChatbot'] ?? null;
        // Zen Cart's catalog boot stores Laravel PluginControl models here.
        // They support array access but are not plain arrays; unit fixtures
        // commonly use arrays. Accept both shapes without treating an
        // unrelated/malformed value as an enabled chatbot.
        $version = '';
        if (is_array($plugin)) {
            $version = trim((string) ($plugin['version'] ?? ''));
        } elseif ($plugin instanceof \ArrayAccess) {
            $version = trim((string) ($plugin['version'] ?? ''));
        } elseif (is_object($plugin) && isset($plugin->version)) {
            $version = trim((string) $plugin->version);
        } else {
            return '';
        }
        return $version !== '' ? $version : '';
    }

    public static function absoluteCatalogUrl(string $relativePath): string
    {
        $relativePath = ltrim(str_replace('\\', '/', $relativePath), '/');
        $base = self::catalogBaseUrl();
        if ($base === '') {
            return '';
        }
        // Prefer flat catalog copy when present.
        if (defined('DIR_FS_CATALOG') && is_string(DIR_FS_CATALOG)) {
            $fsRelativePath = (string) preg_replace('/\?.*$/', '', $relativePath);
            $fs = rtrim(str_replace('\\', '/', DIR_FS_CATALOG), '/') . '/' . $fsRelativePath;
            if (!is_file($fs) && !str_contains($relativePath, 'zc_plugins/')) {
                return '';
            }
        }
        return rtrim($base, '/') . '/' . $relativePath;
    }

    private static function catalogBaseUrl(): string
    {
        // Zen Cart admin does not define HTTPS_SERVER; it defines the
        // storefront hosts as HTTP_CATALOG_SERVER/HTTPS_CATALOG_SERVER.
        // Prefer those when present so an admin-triggered registration
        // publishes the same catalog URL as a storefront/CLI registration.
        if (defined('ENABLE_SSL_CATALOG') && (string) ENABLE_SSL_CATALOG === 'true'
            && defined('HTTPS_CATALOG_SERVER') && defined('DIR_WS_HTTPS_CATALOG')
        ) {
            $httpsCatalog = trim((string) HTTPS_CATALOG_SERVER);
            if ($httpsCatalog !== '') {
                return rtrim($httpsCatalog, '/') . (string) DIR_WS_HTTPS_CATALOG;
            }
        }
        if (defined('HTTPS_SERVER') && defined('DIR_WS_HTTPS_CATALOG')
            && defined('ENABLE_SSL_CATALOG') && (string) ENABLE_SSL_CATALOG === 'true'
        ) {
            $https = trim((string) HTTPS_SERVER);
            if ($https !== '') {
                return rtrim($https, '/') . (string) DIR_WS_HTTPS_CATALOG;
            }
        }
        if (defined('HTTPS_CATALOG_SERVER') && defined('DIR_WS_CATALOG')) {
            $httpsCatalog = trim((string) HTTPS_CATALOG_SERVER);
            if ($httpsCatalog !== '') {
                return rtrim($httpsCatalog, '/') . (string) DIR_WS_CATALOG;
            }
        }
        if (defined('HTTPS_SERVER') && defined('DIR_WS_CATALOG')) {
            $https = trim((string) HTTPS_SERVER);
            if ($https !== '') {
                return rtrim($https, '/') . (string) DIR_WS_CATALOG;
            }
        }
        if (defined('HTTP_CATALOG_SERVER') && defined('DIR_WS_CATALOG')) {
            $httpCatalog = trim((string) HTTP_CATALOG_SERVER);
            if ($httpCatalog !== '') {
                return rtrim($httpCatalog, '/') . (string) DIR_WS_CATALOG;
            }
        }
        if (defined('HTTP_SERVER') && defined('DIR_WS_CATALOG')) {
            $http = trim((string) HTTP_SERVER);
            if ($http !== '') {
                return rtrim($http, '/') . (string) DIR_WS_CATALOG;
            }
        }
        return '';
    }

    private static function detectNuminixMcpUrl(): string
    {
        foreach (['SEEKMODO_AI_CHATBOT_MCP_URL', 'NUMINIX_MCP_URL'] as $constant) {
            if (defined($constant) && is_string(constant($constant)) && trim((string) constant($constant)) !== '') {
                return trim((string) constant($constant));
            }
        }
        // Common configuration keys used by the bundled chatbot and the
        // standalone Numinix MCP plugin when constants are not loaded in
        // the current endpoint context.
        if (function_exists('zen_get_configuration_key_value')) {
            foreach (['SEEKMODO_AI_CHATBOT_MCP_URL', 'NUMINIX_MCP_ENDPOINT'] as $key) {
                $v = (string) zen_get_configuration_key_value($key);
                if (trim($v) !== '') {
                    return trim($v);
                }
            }
        }
        return '';
    }
}
