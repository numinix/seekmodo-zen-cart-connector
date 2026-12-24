<?php
/**
 * zctest custom test (remote_php): real catalog-context managed activation.
 *
 * The generic lifecycle intentionally exercises Plugin Manager upgrades.
 * Managed git/rsync storefronts have the opposite shape: the new versioned
 * tree appears beside the active tree and ordinary storefront traffic must
 * activate it. This test builds a disposable next-patch copy inside the
 * run-owned fixture, enables the explicit opt-in, loads the storefront over
 * HTTP, and verifies plugin_control plus the catalog-context admin-page
 * backfill. The copied tree never leaves the disposable fixture.
 */
$context = json_decode((string) file_get_contents($argv[1]), true);
if (!is_array($context) || empty($context['fixture_root'])) {
    fwrite(STDERR, "missing context\n");
    exit(1);
}
$root = rtrim((string) $context['fixture_root'], '/');
$failures = 0;

function zc_act_check(bool $ok, string $message): void
{
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL') . ': ' . $message . "\n";
    if (!$ok) {
        $failures++;
    }
}

function zc_act_copy_tree(string $source, string $target): bool
{
    if (!is_dir($source) || file_exists($target)) {
        return false;
    }
    if (!mkdir($target, 0775, true)) {
        return false;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iterator as $item) {
        $relative = substr($item->getPathname(), strlen($source));
        $destination = $target . $relative;
        if ($item->isDir()) {
            if (!is_dir($destination) && !mkdir($destination, 0775, true)) {
                return false;
            }
            continue;
        }
        if (!$item->isFile()) {
            continue;
        }
        if (!is_dir(dirname($destination)) && !mkdir(dirname($destination), 0775, true)) {
            return false;
        }
        if (!copy($item->getPathname(), $destination)) {
            return false;
        }
    }
    return true;
}

function zc_act_config_set(mysqli $db, string $prefix, string $key, string $value): bool
{
    $table = '`' . str_replace('`', '``', $prefix . 'configuration') . '`';
    $stmt = $db->prepare("SELECT configuration_key FROM {$table} WHERE configuration_key = ? LIMIT 1");
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('s', $key);
    $stmt->execute();
    $exists = (bool) $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($exists) {
        $stmt = $db->prepare("UPDATE {$table} SET configuration_value = ? WHERE configuration_key = ?");
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('ss', $value, $key);
    } else {
        $title = 'zctest auto activation opt-in';
        $description = 'Disposable zctest fixture row.';
        $stmt = $db->prepare(
            "INSERT INTO {$table} (configuration_key, configuration_value, configuration_title,"
            . " configuration_description, configuration_group_id, sort_order, date_added)"
            . " VALUES (?, ?, ?, ?, 6, 1, NOW())"
        );
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('ssss', $key, $value, $title, $description);
    }
    $ok = $stmt->execute();
    $stmt->close();
    return $ok;
}

function zc_act_storefront_get(string $baseUrl, string $path, string $user, string $password): array
{
    $headers = "User-Agent: numinix-zctest-auto-activation/1.0\r\n";
    if ($user !== '') {
        $headers .= 'Authorization: Basic ' . base64_encode($user . ':' . $password) . "\r\n";
    }
    $stream = stream_context_create([
        'http' => [
            'method' => 'GET',
            'header' => $headers,
            'timeout' => 30,
            'ignore_errors' => true,
        ],
    ]);
    $body = @file_get_contents(rtrim($baseUrl, '/') . $path, false, $stream);
    $status = 0;
    foreach ($http_response_header ?: [] as $line) {
        if (preg_match('~^HTTP/\S+\s+(\d{3})~', $line, $m) === 1) {
            $status = (int) $m[1];
        }
    }
    return ['status' => $status, 'body' => is_string($body) ? $body : ''];
}

if (!is_file($root . '/includes/configure.php')) {
    zc_act_check(false, 'fixture configure.php exists');
    exit(1);
}
define('IS_ADMIN_FLAG', false);
require $root . '/includes/configure.php';

$db = new mysqli(DB_SERVER, DB_SERVER_USERNAME, DB_SERVER_PASSWORD, DB_DATABASE);
zc_act_check(!$db->connect_errno, 'fixture database connection opened');
if ($db->connect_errno) {
    exit(1);
}
$prefix = DB_PREFIX;
$controlTable = '`' . str_replace('`', '``', $prefix . 'plugin_control') . '`';
$adminPagesTable = '`' . str_replace('`', '``', $prefix . 'admin_pages') . '`';

$row = null;
$result = $db->query("SELECT version, status FROM {$controlTable} WHERE unique_key = 'Seekmodo' LIMIT 1");
if ($result) {
    $row = $result->fetch_assoc();
}
zc_act_check(is_array($row) && (int) $row['status'] === 1, 'connector is active before managed activation simulation');
if (!is_array($row)) {
    exit(1);
}
$currentVersion = trim((string) $row['version']);
zc_act_check(preg_match('/^v(\d+)\.(\d+)\.(\d+)$/', $currentVersion, $versionMatch) === 1, 'active connector version is numeric: ' . $currentVersion);
if (preg_match('/^v(\d+)\.(\d+)\.(\d+)$/', $currentVersion, $versionMatch) !== 1) {
    exit(1);
}
$targetVersion = 'v' . $versionMatch[1] . '.' . $versionMatch[2] . '.' . ((int) $versionMatch[3] + 1);
$sourceTree = $root . '/zc_plugins/Seekmodo/' . $currentVersion;
$targetTree = $root . '/zc_plugins/Seekmodo/' . $targetVersion;
zc_act_check(is_dir($sourceTree), 'active connector tree exists beside the fixture');
zc_act_check(!file_exists($targetTree), 'simulated next-patch tree does not already exist');
zc_act_check(zc_act_copy_tree($sourceTree, $targetTree), 'simulated managed deploy copies the next-patch tree alongside the active tree');

$manifestPath = $targetTree . '/manifest.php';
$manifest = is_file($manifestPath) ? file_get_contents($manifestPath) : false;
zc_act_check(is_string($manifest), 'simulated target manifest exists');
if (is_string($manifest)) {
    $updatedManifest = preg_replace(
        "/'pluginVersion'\s*=>\s*'[^']+'/",
        "'pluginVersion' => '" . $targetVersion . "'",
        $manifest,
        1
    );
    zc_act_check(is_string($updatedManifest) && $updatedManifest !== $manifest && file_put_contents($manifestPath, $updatedManifest) !== false, 'simulated target manifest carries the next-patch version');
}
$versionFile = $targetTree . '/VERSION.txt';
if (is_file($versionFile)) {
    file_put_contents($versionFile, ltrim($targetVersion, 'v'));
}

zc_act_check(zc_act_config_set($db, $prefix, 'NUMINIX_SEEKMODO_AUTO_ACTIVATE', 'true'), 'managed activation opt-in is explicitly enabled');

$response = zc_act_storefront_get(
    (string) ($context['base_url'] ?? ''),
    '/index.php?main_page=index',
    (string) ($context['basic_user'] ?? ''),
    (string) ($context['basic_password'] ?? '')
);
zc_act_check($response['status'] === 200, 'storefront request that should trigger activation returns HTTP 200 (actual ' . $response['status'] . ')');
zc_act_check(!preg_match('/Fatal error|Uncaught|TypeError|automatic activation of Seekmodo .* failed/i', $response['body']), 'activation-triggering storefront response has no fatal or activation failure text');

$after = null;
$result = $db->query("SELECT version, status FROM {$controlTable} WHERE unique_key = 'Seekmodo' LIMIT 1");
if ($result) {
    $after = $result->fetch_assoc();
}
zc_act_check(is_array($after) && (string) $after['version'] === $targetVersion && (int) $after['status'] === 1, 'storefront traffic activates the simulated deployed version ' . $targetVersion . ' (actual ' . (string) ($after['version'] ?? 'missing') . ')');

$adminPage = null;
$result = $db->query("SELECT page_key FROM {$adminPagesTable} WHERE page_key = 'numinixSeekmodoConnect' LIMIT 1");
if ($result) {
    $adminPage = $result->fetch_assoc();
}
zc_act_check(is_array($adminPage), 'catalog-context activation back-fills the Connect admin page row');

$scanRow = null;
$versionsTable = '`' . str_replace('`', '``', $prefix . 'plugin_control_versions') . '`';
$result = $db->query("SELECT version, infs FROM {$versionsTable} WHERE unique_key = 'Seekmodo' AND version = '{$db->real_escape_string($targetVersion)}' LIMIT 1");
if ($result) {
    $scanRow = $result->fetch_assoc();
}
zc_act_check(is_array($scanRow) && (int) $scanRow['infs'] === 1, 'activation seeds plugin-control scan metadata for the target version');

$second = zc_act_storefront_get(
    (string) ($context['base_url'] ?? ''),
    '/index.php?main_page=index',
    (string) ($context['basic_user'] ?? ''),
    (string) ($context['basic_password'] ?? '')
);
zc_act_check($second['status'] === 200, 'storefront remains available on the request after activation');

$db->close();
exit($failures === 0 ? 0 : 1);
