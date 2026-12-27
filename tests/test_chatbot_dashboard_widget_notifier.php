<?php
declare(strict_types=1);

/** Dashboard widget registration must use Zen Cart 2.x notifier arguments. */

$errors = 0;
$passed = 0;
function dashCheck(bool $ok, string $label): void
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

if (!defined('IS_ADMIN_FLAG')) {
    define('IS_ADMIN_FLAG', true);
}
if (!defined('DIR_FS_CATALOG')) {
    define('DIR_FS_CATALOG', rtrim(str_replace(chr(92), '/', getcwd()), '/') . '/');
}
if (!class_exists('base', false)) {
    class base
    {
        public function attach($observer, array $events): void
        {
            // Test stub: Zen Cart's real base records the observer.
        }
    }
}

require_once 'zc_plugins/SeekmodoAiChatbot/v1.1.12/admin/includes/classes/observers/zcObserverSeekmodoAiChatbotDashboardWidget.php';

$observer = new zcObserverSeekmodoAiChatbotDashboardWidget();
$calling = new stdClass();
$widgets = [];
$unused = null;
$observer->update($calling, 'NOTIFY_ADMIN_DASHBOARD_WIDGETS', $unused, $widgets);

dashCheck(count($widgets) === 1, 'notifier invocation appends one widget');
$path = is_array($widgets[0] ?? null) ? (string)($widgets[0]['path'] ?? '') : '';
dashCheck($path !== '' && is_file($path), 'registered widget path exists inside plugin tree');
dashCheck(basename($path) === 'SupportTicketsDashboardWidget.php', 'registered widget is SupportTicketsDashboardWidget.php');

$before = count($widgets);
$observer->update($calling, 'NOTIFY_ADMIN_DASHBOARD_WIDGETS', $unused, $widgets);
dashCheck(count($widgets) === $before, 'second notifier invocation does not duplicate widget');

$observer->update($calling, 'NOTIFY_SOME_OTHER_EVENT', $unused, $widgets);
dashCheck(count($widgets) === $before, 'unrelated notifier event is ignored');

echo "\n{$passed} passed, {$errors} failed\n";
exit($errors === 0 ? 0 : 1);
