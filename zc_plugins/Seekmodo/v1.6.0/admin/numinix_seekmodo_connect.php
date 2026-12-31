<?php
/**
 * Seekmodo for Zen Cart — Concept 4 Admin Interface (SM-173 / SM-169 Parity).
 *
 * Provides 100% in-admin customizability across all 11 screens:
 *   Workspace:          Overview, Analytics, Settings
 *   Search & Discovery: Search & Ranking (SERP), Typeahead / Suggest,
 *                       Recommendations, Ask AI & Chat, Vehicle Fitment,
 *                       Merchandising (Synonyms, Pins, Deboosts, Redirects, Banners)
 *   Manage:             Installation Setup, Indexing & Sync
 *
 * Legacy embedded Chat Inbox & Tickets screens are intentionally absent;
 * merchants launch centralized Seekmodo Chat Inbox & Tickets on admin.seekmodo.com.
 */

require 'includes/application_top.php';

use Numinix\Seekmodo\AdminApi;
use Numinix\Seekmodo\Client;
use Numinix\Seekmodo\EnvProbe;
use Numinix\Seekmodo\Pairing;
use Numinix\Seekmodo\ServiceEndpointRegistration;

if (!defined('IS_ADMIN_FLAG') || !IS_ADMIN_FLAG) {
    die('Illegal Access');
}

// Ensure AdminApi is loaded even on older Zen Cart autoloaders
if (!class_exists(AdminApi::class)) {
    $adminApiPath = dirname(__DIR__) . '/catalog/includes/library/Numinix/Seekmodo/AdminApi.php';
    if (is_file($adminApiPath)) {
        require_once $adminApiPath;
    }
}

$tenantId = defined('NUMINIX_SEEKMODO_TENANT_ID') ? (string)NUMINIX_SEEKMODO_TENANT_ID : '';
$isPaired = (bool)preg_match('~^[a-z0-9][a-z0-9_\-]{1,63}$~', $tenantId);

// Opening the store's own integration admin is a merchant-initiated repair
// point for already-paired stores. Keep the automatic call short and let the
// registration class's installation-scoped payload/failure throttle prevent
// repeated network work.
if ($isPaired && class_exists(ServiceEndpointRegistration::class)) {
    try {
        ServiceEndpointRegistration::push('admin_connect_open', [], false, 1500);
    } catch (\Throwable $e) {
        // Best-effort; the Connect page must render even when the gateway is down.
    }
}

function _seekmodo_check_csrf(?string $token = null): bool
{
    $tok = $token !== null ? $token : (string) numinix_seekmodo_input_scalar($_POST, 'securityToken', '');
    $sessionToken = isset($_SESSION['securityToken']) && is_scalar($_SESSION['securityToken'])
        ? (string) $_SESSION['securityToken']
        : '';
    if ($tok === '' || $sessionToken === '') {
        return false;
    }
    return hash_equals($sessionToken, $tok);
}

// JSON AJAX API endpoint (?sm_api=1)
if (!empty($_GET['sm_api'])) {
    header('Content-Type: application/json; charset=utf-8');
    $rawBody = file_get_contents('php://input');
    $req = is_string($rawBody) && $rawBody !== '' ? json_decode($rawBody, true) : [];
    if (!is_array($req)) {
        $req = [];
    }
    $tok = (string) numinix_seekmodo_input_scalar($req, 'securityToken', '');
    if (!_seekmodo_check_csrf($tok)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Invalid CSRF security token. Refresh the page and try again.']);
        exit;
    }
    $apiAction = trim((string) numinix_seekmodo_input_scalar($req, 'action', ''));
    $apiPayload = isset($req['payload']) && is_array($req['payload']) ? $req['payload'] : [];
    $resp = AdminApi::handleAction($apiAction, $apiPayload, ['is_paired' => $isPaired]);
    echo json_encode($resp, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

$action = trim((string) numinix_seekmodo_input_scalar($_POST, 'action', ''));
$gatewayBase = defined('NUMINIX_SEEKMODO_URL') ? (string)NUMINIX_SEEKMODO_URL : 'https://mcp.seekmodo.com';
$marketingBase = preg_replace('~^https?://(?:mcp\.|admin\.)?~i', 'https://', rtrim($gatewayBase, '/'));
$marketingBase = preg_replace('~/v1.*$~', '', (string)$marketingBase);
$portalBase = preg_replace('~^https?://(?:www\.)?~i', 'https://admin.', (string)$marketingBase);

$messages = [];

$pluginVersionDir = realpath(__DIR__ . '/../');
if ($pluginVersionDir === false) {
    $pluginVersionDir = dirname(__DIR__);
}
$currentVersion = '';
$manifestPhpPath = $pluginVersionDir . DIRECTORY_SEPARATOR . 'manifest.php';
if (is_file($manifestPhpPath)) {
    $localManifest = include $manifestPhpPath;
    if (is_array($localManifest) && isset($localManifest['pluginVersion'])) {
        $currentVersion = (string)$localManifest['pluginVersion'];
    }
}

$sodiumOk = function_exists('sodium_crypto_sign_verify_detached');
$env = class_exists(EnvProbe::class) ? EnvProbe::current() : [];
$apcuOk = !empty($env['apcu_loaded']);

if ($action === 'pair' && _seekmodo_check_csrf()) {
    if (!$sodiumOk) {
        $messages[] = ['type' => 'error', 'text' => 'Cannot start pairing: PHP sodium extension is missing on this server.'];
    } else {
        $callbackUrl = function_exists('numinix_seekmodo_endpoint_absolute_url')
            ? numinix_seekmodo_endpoint_absolute_url('pair-callback')
            : '';
        try {
            $url = Pairing::mint_install_token((string)$marketingBase, $callbackUrl);
            zen_redirect($url);
        } catch (\Throwable $e) {
            $messages[] = ['type' => 'error', 'text' => 'Failed to mint install token: ' . $e->getMessage()];
        }
    }
}

if ($action === 'push_catalog' && _seekmodo_check_csrf() && $isPaired) {
    if (!class_exists(Pairing::class) || !method_exists(Pairing::class, 'request_catalog_push')) {
        $messages[] = ['type' => 'error', 'text' => 'This connector build cannot fork a catalog push from admin.'];
    } else {
        // Respect APCu throttle (force = false) to prevent concurrent full pushes (SM-173 QA #4).
        $result = Pairing::request_catalog_push(false);
        if (!empty($result['forked'])) {
            $messages[] = ['type' => 'success', 'text' => 'Catalog push started in the background.'];
        } else {
            $messages[] = ['type' => 'error', 'text' => 'Catalog push did not start: ' . (string)($result['err'] ?? 'throttled or already running')];
        }
    }
}

// Post/Redirect/Get (PRG) so F5 never resubmits destructive or heavy POST actions (SM-173 QA #4).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($action, ['push_catalog'], true)) {
    $_SESSION['sm_flash_messages'] = $messages;
    zen_redirect(zen_href_link(FILENAME_NUMINIX_SEEKMODO_CONNECT, '', 'SSL'));
}
if (!empty($_SESSION['sm_flash_messages']) && is_array($_SESSION['sm_flash_messages'])) {
    $messages = array_merge($messages, $_SESSION['sm_flash_messages']);
    unset($_SESSION['sm_flash_messages']);
}

$uiConfig = AdminApi::loadUiConfig();
$mode = defined('NUMINIX_SEEKMODO_MODE') ? (string)NUMINIX_SEEKMODO_MODE : ($uiConfig['settings']['mode'] ?? 'off');
$autoState = defined('NUMINIX_SEEKMODO_AUTO_STATE') ? (string)NUMINIX_SEEKMODO_AUTO_STATE : 'bootstrap';
$storeName = defined('STORE_NAME') ? (string)STORE_NAME : 'Zen Cart Store';
$securityToken = isset($_SESSION['securityToken']) ? (string)$_SESSION['securityToken'] : '';
$apiUrl = zen_href_link(FILENAME_NUMINIX_SEEKMODO_CONNECT, 'sm_api=1', 'SSL');

$installHealth = AdminApi::checkInstallHealth($isPaired);
$subState = function_exists('numinix_seekmodo_subscription_state') ? numinix_seekmodo_subscription_state() : 'unknown';
$planLabel = defined('NUMINIX_SEEKMODO_PLAN') && trim((string) NUMINIX_SEEKMODO_PLAN) !== ''
    ? ucfirst((string) NUMINIX_SEEKMODO_PLAN)
    : ($subState === 'cancelled' ? 'Paused' : ($isPaired ? 'Active' : 'Unpaired'));
$lastIndexedAt = defined('NUMINIX_TYPESENSE_LAST_INDEXED_AT') ? (string) NUMINIX_TYPESENSE_LAST_INDEXED_AT : '';

$bootData = [
    'apiUrl'           => html_entity_decode((string)$apiUrl, ENT_QUOTES, 'UTF-8'),
    'securityToken'    => $securityToken,
    'isPaired'         => $isPaired,
    'tenantId'         => $tenantId,
    'storeName'        => $storeName,
    'mode'             => $mode,
    'autoState'        => $autoState,
    'plan'             => $planLabel,
    'billingStatus'    => $subState,
    'lastIndexedAt'    => $lastIndexedAt,
    'installHealth'    => $installHealth,
    'unauthorized'     => !empty($installHealth['unauthorized']),
    'flashMessages'    => $messages,
    'currentVersion'   => $currentVersion,
    'sodiumOk'         => $sodiumOk,
    'apcuOk'           => $apcuOk,
    'portalUrl'        => rtrim((string)$portalBase, '/'),
    'portalInboxUrl'   => rtrim((string)$portalBase, '/') . '/inbox',
    'portalTicketsUrl' => rtrim((string)$portalBase, '/') . '/tickets',
    'config'           => $uiConfig,
];

$cssPath = __DIR__ . '/includes/seekmodo/admin.css';
$jsPath  = __DIR__ . '/includes/seekmodo/admin.js';
$inlineCss = is_file($cssPath) ? (string)file_get_contents($cssPath) : '';
$inlineJs  = is_file($jsPath) ? (string)file_get_contents($jsPath) : '';

?>
<!doctype html>
<html <?php echo HTML_PARAMS; ?>>
<head>
<?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?>
</head>
<body>
<?php require DIR_WS_INCLUDES . 'header.php'; ?>
<style><?php echo $inlineCss; ?></style>
<?php if (!empty($messages)): ?>
  <div class="sm-admin-app" style="min-height:auto;padding:12px 24px 0">
    <?php foreach ($messages as $m): ?>
      <div class="sm-banner <?php echo $m['type'] === 'error' ? 'err' : 'ok'; ?>">
        <div><?php echo htmlspecialchars($m['text'], ENT_QUOTES, 'UTF-8'); ?></div>
      </div>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
<div id="sm-admin-root" class="sm-admin-app"></div>
<script>
window.__SEEKMODO_ADMIN__ = <?php echo json_encode($bootData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP); ?>;
</script>
<script><?php echo $inlineJs; ?></script>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body>
</html>
<?php require DIR_WS_INCLUDES . 'application_bottom.php'; ?>
