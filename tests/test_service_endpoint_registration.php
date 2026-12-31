<?php
declare(strict_types=1);

/**
 * Narrow service-endpoint registration contract.
 *
 * The centralized Seekmodo inbox and signed index-trigger dispatcher need
 * exact storefront URLs, including catalog-in-subdirectory installs. This
 * test pins the one-way payload shape so the Plugins Library build does not
 * regress into a broad tenant/environment/settings snapshot.
 */

$errors = 0;
$passed = 0;
function endpointRegistrationCheck(bool $ok, string $label): void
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

$fixture = sys_get_temp_dir() . '/seekmodo-endpoint-registration-' . getmypid();
@mkdir($fixture . '/zc_plugins/SeekmodoAiChatbot/v1.1.15/catalog/includes/init_includes', 0775, true);
@mkdir($fixture . '/zc_plugins/SeekmodoAiChatbot/v1.1.15/catalog/includes/library/SeekmodoAiChatbot', 0775, true);
file_put_contents($fixture . '/index.php', "<?php\n");
file_put_contents($fixture . '/zc_plugins/SeekmodoAiChatbot/v1.1.15/catalog/includes/init_includes/init_seekmodo_ai_chatbot_endpoints.php', "<?php\n");
file_put_contents($fixture . '/zc_plugins/SeekmodoAiChatbot/v1.1.15/catalog/includes/library/SeekmodoAiChatbot/TicketInboxService.php', "<?php\n");

if (!function_exists('numinix_seekmodo_can_index')) {
    function numinix_seekmodo_can_index(): bool
    {
        return true;
    }
}
if (!function_exists('numinix_seekmodo_endpoint_absolute_url')) {
    function numinix_seekmodo_endpoint_absolute_url(string $endpoint, array $params = []): string
    {
        if ($endpoint !== 'index-trigger') {
            return '';
        }
        return 'https://shop.example.com/shop/index.php?seekmodo_endpoint=index-trigger';
    }
}

define('DIR_FS_CATALOG', $fixture);
define('ENABLE_SSL_CATALOG', 'true');
define('HTTPS_SERVER', 'https://admin-host.example.com');
define('HTTPS_CATALOG_SERVER', 'https://shop.example.com');
define('DIR_WS_HTTPS_CATALOG', '/shop/');
define('NUMINIX_SEEKMODO_PLUGIN_VERSION', 'v1.6.0');
define('NUMINIX_SEEKMODO_SHARED_SECRET', str_repeat('a', 64));
define('SEEKMODO_AI_CHATBOT_SEEKMODO_SHARED_SECRET', str_repeat('b', 64));
define('SEEKMODO_AI_CHATBOT_MCP_URL', 'https://shop.example.com/shop/numinix_mcp.php');

$lib = 'zc_plugins/Seekmodo/v1.6.0/catalog/includes/library/Numinix/Seekmodo';
require_once $lib . '/InboxProbe.php';
require_once $lib . '/IndexTrigger.php';
require_once $lib . '/ServiceEndpointRegistration.php';

use Numinix\Seekmodo\ServiceEndpointRegistration;

$payload = ServiceEndpointRegistration::payload([
    'last_full_push_at' => 1777777777,
    'last_full_push_duration_s' => 42,
    'last_full_push_doc_count' => 123,
    'last_full_push_skipped_reason' => 'quota_window',
    'merchant_setting_should_never_ship' => 'secret',
]);

endpointRegistrationCheck(is_array($payload), 'payload is built for a paired chatbot storefront');
endpointRegistrationCheck(isset($payload['inbox']) && is_array($payload['inbox']), 'payload includes the inbox endpoint block');
endpointRegistrationCheck(
    ($payload['inbox']['api_url'] ?? '') === 'https://shop.example.com/shop/index.php?seekmodo_ai_chatbot_endpoint=inbox-api',
    'inbox endpoint preserves the catalog subdirectory and encapsulated route'
);
endpointRegistrationCheck(($payload['inbox']['plugin_version'] ?? '') === 'v1.1.15', 'inbox endpoint reports the chatbot plugin version');
endpointRegistrationCheck(($payload['inbox']['mcp_url'] ?? '') === 'https://shop.example.com/shop/numinix_mcp.php', 'inbox endpoint reports the configured store MCP endpoint');
endpointRegistrationCheck(
    is_array($payload['inbox']['capabilities'] ?? null)
    && in_array('reply', $payload['inbox']['capabilities'], true)
    && !in_array('admin_configure', $payload['inbox']['capabilities'], true),
    'inbox capabilities are service-facing and exclude admin configuration'
);
endpointRegistrationCheck(isset($payload['index_trigger']) && is_array($payload['index_trigger']), 'payload includes the signed index-trigger block');
endpointRegistrationCheck(
    ($payload['index_trigger']['url'] ?? '') === 'https://shop.example.com/shop/index.php?seekmodo_endpoint=index-trigger',
    'index-trigger endpoint preserves the catalog subdirectory and encapsulated route'
);
endpointRegistrationCheck(($payload['index_trigger']['plugin_version'] ?? '') === '1.6.0', 'index-trigger endpoint reports the connector version');
endpointRegistrationCheck(($payload['last_full_push_at'] ?? 0) === 1777777777, 'catalog push completion timestamp is included');
endpointRegistrationCheck(($payload['last_full_push_duration_s'] ?? 0) === 42, 'catalog push duration is included');
endpointRegistrationCheck(($payload['last_full_push_doc_count'] ?? 0) === 123, 'catalog push document count is included');
endpointRegistrationCheck(($payload['last_full_push_skipped_reason'] ?? '') === 'quota_window', 'catalog push skipped reason is included');
$clearSkipPayload = ServiceEndpointRegistration::payload(['last_full_push_skipped_reason' => null]);
endpointRegistrationCheck(
    array_key_exists('last_full_push_skipped_reason', $clearSkipPayload) && $clearSkipPayload['last_full_push_skipped_reason'] === null,
    'a successful catalog push can clear a previously reported skipped reason'
);

$allowedTopLevel = [
    'last_full_push_at',
    'last_full_push_duration_s',
    'last_full_push_doc_count',
    'last_full_push_skipped_reason',
    'inbox',
    'index_trigger',
];
sort($allowedTopLevel);
$actualTopLevel = array_keys($payload);
sort($actualTopLevel);
endpointRegistrationCheck($actualTopLevel === $allowedTopLevel, 'payload top-level keys are limited to endpoint registration and catalog-sync state');

foreach (['auto_state', 'observed_count', 'count', 'settings', 'env', 'php_version', 'server_software', 'merchant_setting_should_never_ship'] as $forbidden) {
    endpointRegistrationCheck(!array_key_exists($forbidden, $payload), 'payload omits broad snapshot field ' . $forbidden);
}
$json = json_encode($payload, JSON_UNESCAPED_SLASHES);
endpointRegistrationCheck(is_string($json) && strpos($json, str_repeat('a', 64)) === false, 'payload does not contain the connector HMAC secret');
endpointRegistrationCheck(is_string($json) && strpos($json, str_repeat('b', 64)) === false, 'payload does not contain the chatbot inbox HMAC secret');

$source = (string) file_get_contents($lib . '/ServiceEndpointRegistration.php');
endpointRegistrationCheck(substr_count($source, "'tenant.snapshot'") === 1, 'registration uses the tenant-authenticated endpoint exactly once');
endpointRegistrationCheck(strpos($source, 'installation-scoped') !== false || strpos($source, 'InstallationScope') !== false, 'registration throttling is installation-scoped');
endpointRegistrationCheck(strpos($source, 'settings.write') === false && strpos($source, 'config.write') === false, 'registration never writes remote settings');
$deltaSource = (string) file_get_contents('zc_plugins/Seekmodo/v1.6.0/catalog/numinix_seekmodo_index_delta.php');
endpointRegistrationCheck(strpos($deltaSource, 'ServiceEndpointRegistration::push(\'indexer_run\')') !== false, 'delta indexer refreshes service endpoint registration');
endpointRegistrationCheck(strpos($deltaSource, 'pushSnapshot(') === false, 'delta indexer no longer uses the retired AutoPromoter snapshot hook');

foreach (['index.php', 'zc_plugins/SeekmodoAiChatbot/v1.1.15/catalog/includes/init_includes/init_seekmodo_ai_chatbot_endpoints.php', 'zc_plugins/SeekmodoAiChatbot/v1.1.15/catalog/includes/library/SeekmodoAiChatbot/TicketInboxService.php'] as $file) {
    @unlink($fixture . '/' . $file);
}
@rmdir($fixture . '/zc_plugins/SeekmodoAiChatbot/v1.1.15/catalog/includes/library/SeekmodoAiChatbot');
@rmdir($fixture . '/zc_plugins/SeekmodoAiChatbot/v1.1.15/catalog/includes/library');
@rmdir($fixture . '/zc_plugins/SeekmodoAiChatbot/v1.1.15/catalog/includes/init_includes');
@rmdir($fixture . '/zc_plugins/SeekmodoAiChatbot/v1.1.15/catalog/includes');
@rmdir($fixture . '/zc_plugins/SeekmodoAiChatbot/v1.1.15/catalog');
@rmdir($fixture . '/zc_plugins/SeekmodoAiChatbot/v1.1.15');
@rmdir($fixture . '/zc_plugins/SeekmodoAiChatbot');
@rmdir($fixture . '/zc_plugins');
@rmdir($fixture);

echo "\n{$passed} passed, {$errors} failed\n";
exit($errors === 0 ? 0 : 1);
