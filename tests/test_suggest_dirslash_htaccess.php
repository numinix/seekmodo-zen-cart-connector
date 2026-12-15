<?php
/**
 * Guard: the encapsulated suggest proxy must not be recopied into catalog
 * root v1/ paths. The pre-remediation Apache DirectorySlash shim design is
 * intentionally retired; deployment helpers may only remove marker-verified
 * legacy copies.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$versions = [];
foreach (glob($root . '/zc_plugins/Seekmodo/v1.3.*', GLOB_ONLYDIR) ?: [] as $dir) {
    $versions[] = basename($dir);
}
usort($versions, 'version_compare');
$version = (string) end($versions);
$base = $root . '/zc_plugins/Seekmodo/' . $version . '/catalog';

$failures = 0;
function sdh_check(bool $ok, string $label): void
{
    global $failures;
    if ($ok) {
        fwrite(STDOUT, "OK: {$label}\n");
        return;
    }
    fwrite(STDERR, "FAIL: {$label}\n");
    $failures++;
}

$suggestPhp = $base . '/v1/suggest.php';
$php = is_file($suggestPhp) ? (string) file_get_contents($suggestPhp) : '';
sdh_check($php !== '', "{$version}/catalog/v1/suggest.php exists inside zc_plugins");
sdh_check(
    strpos($php, 'NUMINIX_SEEKMODO_ENCAPSULATED_ENDPOINT') !== false,
    'plugin-local v1 suggest proxy requires the encapsulated dispatcher'
);
sdh_check(
    strpos($php, 'direct_endpoint_access_forbidden') !== false,
    'plugin-local v1 suggest proxy blocks direct web execution'
);
sdh_check(
    !is_dir($base . '/v1/suggest'),
    'legacy v1/suggest directory does not ship'
);

$installer = (string) file_get_contents($root . '/zc_plugins/Seekmodo/' . $version . '/Installer/ScriptedInstaller.php');
sdh_check(
    strpos($installer, "copy(") === false || strpos($installer, 'DIR_FS_CATALOG .') === false,
    'installer does not copy endpoint files toward catalog root'
);
sdh_check(
    strpos($installer, "root . '/v1/' .") !== false,
    'installer cleanup still knows legacy v1 endpoint artifacts'
);

$sync = (string) file_get_contents($root . '/tools/sync_catalog_shims.php');
sdh_check(
    strpos($sync, 'encapsulated state instead of recreating rejected root shims') !== false,
    'sync tool documents no-copy encapsulated behavior'
);
sdh_check(
    strpos($sync, 'copy($src') === false && strpos($sync, 'copy($suggestSrc') === false,
    'sync tool never recreates catalog-root suggest shims'
);
sdh_check(
    strpos($sync, "['/Seekmodo', 'numinix_seekmodo']") !== false || strpos($sync, "['Seekmodo', 'numinix_seekmodo']") !== false,
    'sync tool marker-gates legacy v1 cleanup'
);

exit($failures === 0 ? 0 : 1);
