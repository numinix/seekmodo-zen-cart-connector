<?php
declare(strict_types=1);

/**
 * Plugins Library trust-boundary invariants for the shipping v1.6.0/v1.1.15 trees.
 * These are static regressions against the rejection findings: no dormant
 * third-party service client, no self-updater, no remote settings channel,
 * no external font/asset dependency, and no active core-file patch helper.
 */

$errors = 0;
$passed = 0;
function boundaryCheck(bool $ok, string $label): void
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

$shippingRoots = [
    'zc_plugins/Seekmodo/v1.6.0',
    'zc_plugins/SeekmodoAiChatbot/v1.1.15',
];

$allFiles = [];
foreach ($shippingRoots as $root) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if ($file->isFile()) {
            $allFiles[] = str_replace(chr(92), '/', $file->getPathname());
        }
    }
}

$updateLike = array_values(array_filter($allFiles, static function (string $file): bool {
    $base = basename($file);
    return stripos($base, 'update') !== false
        || stripos($base, 'remoteconfig') !== false
        || stripos($base, 'environmentreport') !== false
        || stripos($base, 'release-signing') !== false;
}));
boundaryCheck($updateLike === [], 'no self-updater/remote-config implementation files ship' . ($updateLike ? ': ' . implode(', ', $updateLike) : ''));

$codeText = '';
foreach ($allFiles as $file) {
    if (!preg_match('/\.(php|js|css|html?|json)$/i', $file)) {
        continue;
    }
    if (basename($file) === 'CHANGELOG.md' || basename($file) === 'manifest.php') {
        continue;
    }
    $codeText .= "\n/* {$file} */\n" . (string) file_get_contents($file);
}

$tenantSnapshotFiles = [];
foreach ($allFiles as $file) {
    if (!preg_match('/\.(php|js|css|html?|json)$/i', $file)) {
        continue;
    }
    if (basename($file) === 'CHANGELOG.md' || basename($file) === 'manifest.php') {
        continue;
    }
    if (strpos((string) file_get_contents($file), 'tenant.snapshot') !== false) {
        $tenantSnapshotFiles[] = $file;
    }
}
boundaryCheck(
    $tenantSnapshotFiles === ['zc_plugins/Seekmodo/v1.6.0/catalog/includes/library/Numinix/Seekmodo/ServiceEndpointRegistration.php'],
    'tenant.snapshot is confined to the narrow service-endpoint registration class' . ($tenantSnapshotFiles ? ': ' . implode(', ', $tenantSnapshotFiles) : '')
);
$registration = (string) file_get_contents('zc_plugins/Seekmodo/v1.6.0/catalog/includes/library/Numinix/Seekmodo/ServiceEndpointRegistration.php');
boundaryCheck(substr_count($registration, "'tenant.snapshot'") === 1, 'service endpoint registration uses tenant.snapshot exactly once');
foreach ([
    'auto_state' => 'service endpoint registration omits FSM auto_state',
    'observed_count' => 'service endpoint registration omits promotion observation counters',
    'EnvProbe' => 'service endpoint registration omits server environment diagnostics',
    'AutoPromoter' => 'service endpoint registration is independent of the local FSM promoter',
    'settings.write' => 'service endpoint registration never writes remote settings',
] as $needle => $label) {
    boundaryCheck(strpos($registration, $needle) === false, $label);
}

foreach ([
    'bot-check.numinix.com' => 'no dormant standalone bot-check endpoint',
    'numinix_bot_check_client.php' => 'no dormant bot-check client reference',
    'plugins/manifest.json' => 'no release-manifest polling reference',
    'fonts.googleapis.com' => 'no Google Fonts stylesheet dependency',
    'fonts.gstatic.com' => 'no Google Fonts static asset dependency',
    'ensureDashboardWidgetInclude' => 'no active dashboard core-file patch helper',
    'NOTIFY_NEW_PLUGIN_RELEASE' => 'no dead plugin-release updater observer hook',
] as $needle => $label) {
    boundaryCheck(strpos($codeText, $needle) === false, $label);
}

$init = (string) file_get_contents('zc_plugins/Seekmodo/v1.6.0/catalog/includes/init_includes/init_numinix_seekmodo.php');
boundaryCheck(strpos($init, 'numinix_bot_check_client.php') === false, 'connector init does not load dormant bot-check client');

$installer = (string) file_get_contents('zc_plugins/Seekmodo/v1.6.0/Installer/ScriptedInstaller.php');
boundaryCheck(strpos($installer, "addConfigurationKeyCompat('NUMINIX_BOT_CHECK_BACKEND'") === false, 'installer does not seed dormant bot-check backend setting');
boundaryCheck(strpos($installer, "configuration_key = 'NUMINIX_BOT_CHECK_BACKEND'") !== false, 'uninstall still removes legacy bot-check backend setting');
$autoActivateInstallerBlock = strpos($installer, 'NUMINIX_SEEKMODO_AUTO_ACTIVATE') === false
    ? ''
    : substr($installer, strpos($installer, 'NUMINIX_SEEKMODO_AUTO_ACTIVATE'), 500);
boundaryCheck(strpos($autoActivateInstallerBlock, "'configuration_value' => 'false'") !== false, 'managed auto-activation opt-in is seeded off by default');

$activator = (string) file_get_contents('zc_plugins/Seekmodo/v1.6.0/catalog/includes/library/Numinix/Seekmodo/PluginActivator.php');
foreach ([
    'plugins/manifest.json' => 'managed activation does not poll a release manifest',
    'copy(' => 'managed activation does not copy replacement code',
    'curl_exec' => 'managed activation does not download replacement code',
    'file_get_contents(\'http' => 'managed activation does not fetch remote code over HTTP',
] as $needle => $label) {
    boundaryCheck(strpos($activator, $needle) === false, $label);
}
boundaryCheck(strpos($activator, 'processUpgrade(') !== false, 'managed activation uses Zen Cart\'s scripted upgrade path');

boundaryCheck(strpos($init, 'ajax_search.php') === false, 'connector init does not short-circuit legacy ajax_search.php');
$pairing = (string) file_get_contents('zc_plugins/Seekmodo/v1.6.0/catalog/includes/library/Numinix/Seekmodo/Pairing.php');
boundaryCheck(strpos($pairing, 'AJAX_SEARCH_ENABLED') === false, 'pairing does not mutate legacy Ajax Search setting');

$client = (string) file_get_contents('zc_plugins/Seekmodo/v1.6.0/catalog/includes/library/Numinix/Seekmodo/Client.php');
foreach ([
    'EnvProbe' => 'gateway client does not read environment diagnostics',
    'get_loaded_extensions' => 'gateway client does not collect loaded extensions',
    'php_sapi' => 'gateway client does not transmit the PHP SAPI',
    'SERVER_SOFTWARE' => 'gateway client does not transmit server software details',
] as $needle => $label) {
    boundaryCheck(strpos($client, $needle) === false, $label);
}

$assetDir = 'zc_plugins/Seekmodo/v1.6.0/catalog/includes/templates/template_default/jscript';
$bundleFile = $assetDir . '/seekmodo_suggest.bundle.js';
$mapFile = $assetDir . '/suggest.global.js.map';
$provenanceFile = $assetDir . '/seekmodo_suggest.bundle.provenance.json';
$bundle = is_file($bundleFile) ? (string) file_get_contents($bundleFile) : '';
boundaryCheck(
    $bundle !== '' && strpos($bundle, 'https://seekmodo.com/email-assets/seekmodo-lockup.png') === false,
    'suggest bundle has no hosted brand-logo fallback'
);
$map = is_file($mapFile) ? json_decode((string) file_get_contents($mapFile), true) : null;
boundaryCheck(
    is_array($map)
    && isset($map['sources'], $map['sourcesContent'])
    && count($map['sources']) > 0
    && count($map['sources']) === count($map['sourcesContent']),
    'suggest source map ships complete embedded TypeScript sources'
);
$provenance = is_file($provenanceFile) ? json_decode((string) file_get_contents($provenanceFile), true) : null;
boundaryCheck(
    is_array($provenance)
    && ($provenance['copy_mode'] ?? '') === 'byte-for-byte'
    && preg_match('/^[0-9a-f]{40}$/', (string) ($provenance['upstream_revision'] ?? '')) === 1
    && ($provenance['bundle_sha256'] ?? '') === hash_file('sha256', $bundleFile)
    && ($provenance['source_map_sha256'] ?? '') === hash_file('sha256', $mapFile),
    'suggest bundle provenance identifies upstream revision and artifact hashes'
);

echo "\n{$passed} passed, {$errors} failed\n";
exit($errors === 0 ? 0 : 1);
