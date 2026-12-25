<?php
/**
 * v1.3.113 — Seekmodo calls this to run the catalog full push or the
 * delta indexer on the tenant's indexer schedule, so the store needs no
 * cron. See Numinix\Seekmodo\IndexTrigger for the request contract.
 *
 * The endpoint is routed through Zen Cart's encapsulated index.php
 * dispatcher as index.php?seekmodo_endpoint=index-trigger. Responds 202
 * once the script is forked in the background, never waiting for the push.
 */

declare(strict_types=1);

// Public endpoint implementations are include-only. Zen Cart's
// encapsulated index.php dispatcher defines this constant before
// requiring the file; direct execution under zc_plugins is forbidden
// so non-Apache hosts cannot bypass dispatcher routing/hardening.
if (!defined('NUMINIX_SEEKMODO_ENCAPSULATED_ENDPOINT')) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => 'direct_endpoint_access_forbidden']);
    return;
}


// Capture the exact method and raw body Seekmodo posted: the HMAC
// signature is verified over these bytes inside IndexTrigger::handle().
// No core sanitization concern applies here -- this endpoint never carries
// an `action` parameter, so Zen Cart's init_sanitize.php CSRF gate does
// not fire for it, and the encapsulated dispatcher only includes this
// file after the full catalog bootstrap has already run.
$___smMethod = (string) ($_SERVER['REQUEST_METHOD'] ?? '');
$___smRawBody = (string) (file_get_contents('php://input') ?: '');

if (!defined('IS_ADMIN_FLAG')) {
$applicationTopCandidates = [
    __DIR__ . '/includes/application_top.php',
    __DIR__ . '/../../../../includes/application_top.php',
];
$applicationTopPath = null;
foreach ($applicationTopCandidates as $candidate) {
    if (is_file($candidate)) {
        $applicationTopPath = $candidate;
        break;
    }
}
if ($applicationTopPath === null) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => 'application_top_not_found']);
    return;
}
chdir(dirname(dirname((string) realpath($applicationTopPath))));
require $applicationTopPath;
}

$ensureHelpers = [
    __DIR__ . '/includes/functions/numinix_seekmodo_ensure_plugin_init.php',
];
if (defined('DIR_FS_CATALOG') && is_string(DIR_FS_CATALOG) && DIR_FS_CATALOG !== '') {
    $ensureHelpers = array_merge(
        $ensureHelpers,
        glob(rtrim(str_replace('\\', '/', DIR_FS_CATALOG), '/') . '/zc_plugins/Seekmodo/v*/catalog/includes/functions/numinix_seekmodo_ensure_plugin_init.php') ?: []
    );
}
$ensureHelpers = array_values(array_unique(array_filter($ensureHelpers, 'is_file')));
usort($ensureHelpers, 'strnatcmp');
$ensureHelpers = array_reverse($ensureHelpers);
if ($ensureHelpers !== []) {
    require_once $ensureHelpers[0];
}
if (function_exists('numinix_seekmodo_ensure_plugin_init')) {
    numinix_seekmodo_ensure_plugin_init();
}

use Numinix\Seekmodo\AdminApi;
use Numinix\Seekmodo\IndexTrigger;
use Numinix\Seekmodo\Pairing;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

if (!class_exists(IndexTrigger::class) || !class_exists(Pairing::class)) {
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => 'seekmodo_plugin_init_missing']);
    return;
}
if (function_exists('numinix_seekmodo_can_index') && !numinix_seekmodo_can_index()) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'host_cannot_index']);
    return;
}

$headers = [];
foreach ($_SERVER as $k => $v) {
    if (is_string($v) && strncmp($k, 'HTTP_', 5) === 0) {
        $headers[strtolower(str_replace('_', '-', substr($k, 5)))] = $v;
    }
}

$result = IndexTrigger::handle(
    $___smMethod,
    $___smRawBody,
    $headers,
    defined('NUMINIX_SEEKMODO_TENANT_ID') ? trim((string) NUMINIX_SEEKMODO_TENANT_ID) : '',
    defined('NUMINIX_SEEKMODO_SHARED_SECRET') ? trim((string) NUMINIX_SEEKMODO_SHARED_SECRET) : '',
    static function (string $script, array $args): array {
        return Pairing::fork_cli_script($script, $args);
    }
);

if ($result['status'] === 202 && class_exists(AdminApi::class)) {
    AdminApi::upsertConfigValue(IndexTrigger::LAST_AT_KEY, (string) time());
    AdminApi::upsertConfigValue(IndexTrigger::LAST_ACTION_KEY, (string) $result['body']['action']);
}

http_response_code($result['status']);
echo json_encode($result['body'], JSON_UNESCAPED_SLASHES);
