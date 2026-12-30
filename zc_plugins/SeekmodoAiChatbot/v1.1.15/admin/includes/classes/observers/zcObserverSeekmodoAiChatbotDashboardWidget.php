<?php
/**
 * Registers Support Tickets on Admin Home when the dashboard uses
 * NOTIFY_ADMIN_DASHBOARD_WIDGETS (avoids string-patching index_dashboard.php).
 */
if (!defined('IS_ADMIN_FLAG')) {
    die('Illegal Access');
}

// Admin copies + zc_plugins may both include this file; declare once.
if (!class_exists('zcObserverSeekmodoAiChatbotDashboardWidget', false)) {
class zcObserverSeekmodoAiChatbotDashboardWidget extends base
{
    public function __construct()
    {
        $this->attach($this, ['NOTIFY_ADMIN_DASHBOARD_WIDGETS']);
    }

    /**
     * Zen Cart 2.x calls:
     *   notify('NOTIFY_ADMIN_DASHBOARD_WIDGETS', null, $widgets)
     * so the mutable widget list is the notifier's third argument overall
     * ($param2 here). Older 1.5.x cores do not emit the notifier at all;
     * the observer simply stays dormant there rather than patching core.
     *
     * @param object $callingClass
     * @param string $eventID
     * @param mixed $unused
     * @param mixed $widgets
     */
    public function update(&$callingClass, $eventID, $unused = null, &$widgets = null)
    {
        if ($eventID !== 'NOTIFY_ADMIN_DASHBOARD_WIDGETS' || !is_array($widgets)) {
            return;
        }

        foreach ($widgets as $widget) {
            if (!is_array($widget)) {
                continue;
            }
            $path = (string) ($widget['path'] ?? '');
            if (basename(str_replace('\\', '/', $path)) === 'SupportTicketsDashboardWidget.php') {
                return;
            }
        }

        $pluginWidget = $this->resolvePluginWidgetPath();
        if ($pluginWidget === null) {
            return;
        }

        $widgets[] = [
            'column' => 1,
            'sort' => 25,
            'visible' => true,
            'path' => $pluginWidget,
        ];
    }

    private function resolvePluginWidgetPath(): ?string
    {
        if (!defined('DIR_FS_CATALOG')) {
            return null;
        }
        $base = rtrim((string) DIR_FS_CATALOG, '/\\') . '/zc_plugins/SeekmodoAiChatbot';
        $dirs = glob($base . '/v*/admin/includes/modules/dashboard_widgets', GLOB_ONLYDIR) ?: [];
        usort($dirs, static function ($a, $b) {
            $va = '0';
            $vb = '0';
            if (preg_match('#/SeekmodoAiChatbot/v([^/]+)/#', (string) $a, $m)) {
                $va = $m[1];
            }
            if (preg_match('#/SeekmodoAiChatbot/v([^/]+)/#', (string) $b, $m)) {
                $vb = $m[1];
            }
            return version_compare($vb, $va);
        });
        foreach ($dirs as $dir) {
            $file = $dir . '/SupportTicketsDashboardWidget.php';
            if (is_file($file)) {
                return $file;
            }
        }
        return null;
    }
}
}
